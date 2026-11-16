import { FeedPoller, memoryQueue, replay, runner, type FeedPage, type QueuedOp } from '@logicweft/wc-ops-core-ui';
import { opId } from '../opId';
import { TakePayment } from './Checkout';
import { Alert, Badge, Button, Field, Sheet, useClasses, type Tone } from '@logicweft/wc-ops-core-ui/components';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { api } from '../api';
import { t, type Config } from '../config';
import { Slot } from '../addons/Slot';
import { PushChannel } from '../push';

export interface Row {
  id: number;
  status: string;
  source: string;
  start: string;
  time: string;
  minutes: number;
  client: string;
  /** The client card's id, null for a walk-in without one. */
  clientId?: number | null;
  services: string[];
  /** The other stylists of a team service ("Dev and Maya"), or '' (ADR-069). */
  with?: string;
  /** The room or device the booking holds, or ''. */
  room?: string;
  action: 'start' | 'finish' | null;
}
export interface Current extends Row {
  end: string;
  startedAt: string | null;
  allergies: string;
  notes: { id: number; kind: string; body: string; date: string }[];
  retail: { name: string; quantity: number; total: string }[];
  canRetail: boolean;
}
export interface Day {
  staff: { id: number; name: string } | null;
  date?: string;
  dateLabel?: string;
  now?: string;
  location?: number;
  latestSeq?: number;
  total?: number;
  done?: number;
  current?: Current | null;
  next?: Row[];
}
export interface Product {
  id: number;
  name: string;
  sku: string;
  price: string;
  priceText: string;
}

const fill = (text: string, ...values: (string | number)[]) => {
  let i = 0;
  return text.replace(/%(\d)\$[sd]|%[sd]/g, (match, n?: string) => String(values[n ? Number(n) - 1 : i++] ?? match));
};

/** h:mm from minutes. */
export const hm = (minutes: number) => `${Math.floor(minutes / 60)}:${String(minutes % 60).padStart(2, '0')}`;

const statusBadge: Record<string, { tone: Tone; key: string }> = {
  confirmed: { tone: 'info', key: 'colConfirmed' },
  reminded: { tone: 'info', key: 'stReminded' },
  arrived: { tone: 'success', key: 'colArrived' },
  in_chair: { tone: 'warn', key: 'mInChair' },
};

type Run = (request: { path: string; method: 'POST'; body: Record<string, unknown> }) => Promise<unknown>;

/**
 * Stylist My day (plan C6, ADR-029, design Stylist-MyDay): the current client with a timer, allergy banner and
 * last notes, one-tap Start and Finish, retail onto the ticket, and who is up next.
 */
export function MyDay({ config }: { config: Config }) {
  const [day, setDay] = useState<Day | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<{ tone: 'info' | 'danger' | 'warn'; text: string } | null>(null);
  const [busy, setBusy] = useState(false);
  const [now, setNow] = useState(() => Date.now());
  const [retail, setRetail] = useState(false);
  const [online, setOnline] = useState(() => navigator.onLine);

  const load = useCallback(async () => {
    try {
      const next = await api<Day>(config, 'logicweft-salon/v1/my-day');
      if (next) setDay(next);
      setError(null);
    } catch (e) {
      setError(e instanceof Error ? e.message : String(e));
    }
  }, [config]);

  useEffect(() => {
    void load();
    const tick = window.setInterval(() => setNow(Date.now()), 15_000);
    return () => window.clearInterval(tick);
  }, [load]);

  // Live updates: reload on appointment events from the core change feed.
  const location = day?.location;
  const started = day !== null;
  useEffect(() => {
    if (!started || location === undefined) return;
    const push = new PushChannel({ url: config.push?.url, location, since: (): number => poller.position });
    const poller: FeedPoller = new FeedPoller({
      schedule: push.schedule,
      fetch: (since, etag) =>
        api<FeedPage>(config, `logicweft-salon/v1/changes?location=${location}&since=${since}`, { headers: { 'If-None-Match': etag } }),
      onEvents: () => void load(),
      visible: () => document.visibilityState === 'visible',
    });
    poller.start(day?.latestSeq ?? 0);
    push.start(poller);
    return () => {
      poller.stop();
      push.stop();
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps -- start once per location; the poller keeps its own position.
  }, [started, location, config, load]);

  // Offline: Start and Finish queue with an op id and replay on reconnect (core queue); the server replays idempotently.
  const store = useMemo(() => memoryQueue(), []);
  const send = useCallback((op: QueuedOp) => api(config, op.request.path, { method: op.request.method, body: op.request.body }), [config]);
  const run: Run = useMemo(() => runner({ store, send, online: () => navigator.onLine, newId: opId }), [store, send]);
  useEffect(() => {
    const up = () => {
      setOnline(true);
      void replay(store, send).then((result) => {
        if (result.dropped.length > 0) setNotice({ tone: 'danger', text: t(config, 'mFailed') });
        void load();
      });
    };
    const down = () => setOnline(false);
    window.addEventListener('online', up);
    window.addEventListener('offline', down);
    return () => {
      window.removeEventListener('online', up);
      window.removeEventListener('offline', down);
    };
  }, [store, send, load, config]);

  const [finished, setFinished] = useState<number | null>(null);

  const act = async (row: Row) => {
    if (!row.action) return;
    setBusy(true);
    setNotice(null);
    try {
      const result = await run({ path: `logicweft-salon/v1/my-day/${row.id}/${row.action}`, method: 'POST', body: { from: row.status } });
      if ((result as { queued?: boolean } | null)?.queued) {
        setNotice({ tone: 'warn', text: t(config, 'queued') });
      } else {
        if (result) setDay(result as Day);
        if (row.action === 'finish') {
          setNotice({ tone: 'info', text: t(config, 'mFinished') });
          setFinished(row.id);
        }
      }
    } catch (e) {
      setNotice({ tone: 'danger', text: `${t(config, 'mFailed')}: ${e instanceof Error ? e.message : String(e)}` });
      await load();
    } finally {
      setBusy(false);
    }
  };

  const title = (
    <h1 id="lws-myday-title" className="lws-display lws-op-title">
      {t(config, 'mTitle')}
    </h1>
  );

  if (!day) {
    return (
      <section className="lws-op-screen lws-myday" aria-labelledby="lws-myday-title" aria-busy={!error}>
        {title}
        {error ? (
          <Alert
            tone="danger"
            title={t(config, 'mLoadError')}
            description={online ? error : t(config, 'offline')}
            actions={
              <Button size="staff" onClick={() => void load()}>
                {t(config, 'retry')}
              </Button>
            }
          />
        ) : (
          <p className="lws-muted">{t(config, 'mLoading')}</p>
        )}
      </section>
    );
  }

  if (!day.staff) {
    return (
      <section className="lws-op-screen lws-myday" aria-labelledby="lws-myday-title">
        {title}
        <Alert tone="info" title={t(config, 'mNoProfile')} description={t(config, 'mNoProfileText')} />
      </section>
    );
  }

  const current = day.current ?? null;
  const next = day.next ?? [];

  return (
    <section className="lws-op-screen lws-myday" aria-labelledby="lws-myday-title">
      <header>
        {title}
        <p className="lws-muted">{fill(t(config, 'mSummary'), day.dateLabel ?? '', day.staff.name, day.total ?? 0, day.done ?? 0)}</p>
      </header>
      {!online && <Alert tone="warn" title={t(config, 'offline')} />}
      {notice && <Alert tone={notice.tone} title={notice.text} />}
      {finished !== null && notice?.tone === 'info' && <TakePayment config={config} id={finished} />}

      {current ? (
        <CurrentCard config={config} card={current} now={now} busy={busy} onAct={() => void act(current)} onRetail={() => setRetail(true)} reload={() => void load()} />
      ) : (
        <Alert tone="info" title={t(config, 'mEmpty')} description={t(config, 'mEmptyText')} />
      )}

      <section aria-labelledby="lws-myday-next">
        <h2 id="lws-myday-next" className="lws-myday-h">
          {t(config, 'mUpNext')}
        </h2>
        {next.length === 0 ? (
          <p className="lws-muted">{t(config, 'mNothingNext')}</p>
        ) : (
          <ul className="lws-myday-list">
            {next.map((row) => {
              const badge = statusBadge[row.status];
              return (
                <li key={row.id} className="lws-myday-row">
                  <span className="lws-myday-time">{row.time}</span>
                  <span className="lws-myday-who">
                    <span className="lws-myday-name">{row.client || t(config, 'walkInClient')}</span>
                    <span className="lws-muted">
                      {[
                        row.services.join(', '),
                        fill(t(config, 'minutes'), row.minutes),
                        row.room ?? '',
                        row.with ? fill(t(config, 'mWith'), row.with) : '',
                        row.source === 'walk_in' ? t(config, 'srcWalkIn') : '',
                      ]
                        .filter(Boolean)
                        .join(' · ')}
                    </span>
                  </span>
                  {badge && <Badge tone={badge.tone}>{t(config, badge.key)}</Badge>}
                </li>
              );
            })}
          </ul>
        )}
      </section>

      {retail && current && (
        <RetailSheet
          config={config}
          card={current}
          onClose={() => setRetail(false)}
          onAdded={(next) => {
            setDay(next);
            setRetail(false);
            setNotice({ tone: 'info', text: t(config, 'mAdded') });
          }}
        />
      )}
    </section>
  );
}

function CurrentCard({
  config,
  card,
  now,
  busy,
  onAct,
  onRetail,
  reload,
}: {
  config: Config;
  card: Current;
  now: number;
  busy: boolean;
  onAct: () => void;
  onRetail: () => void;
  reload: () => void;
}) {
  const inChair = card.status === 'in_chair';
  const elapsed = card.startedAt ? Math.max(0, Math.floor((now - Date.parse(card.startedAt)) / 60_000)) : 0;
  const over = inChair && elapsed > card.minutes;
  return (
    <article className="lws-myday-card" aria-labelledby="lws-myday-client" data-status={card.status}>
      <div className="lws-myday-card-top">
        <Badge tone={inChair ? 'warn' : 'info'}>{inChair ? t(config, 'mInChair') : t(config, 'mNext')}</Badge>
        <span className="lws-muted">
          {card.time} – {card.end}
        </span>
      </div>
      <div className="lws-myday-card-main">
        <div>
          <h2 id="lws-myday-client" className="lws-myday-client">
            {card.client || t(config, 'walkInClient')}
          </h2>
          <p className="lws-muted">
            {[card.services.join(', '), card.room ?? '', card.with ? fill(t(config, 'mWith'), card.with) : ''].filter(Boolean).join(' · ')}
          </p>
        </div>
        {inChair && (
          <p className="lws-myday-timer" data-over={over ? 'true' : undefined} role="timer" aria-live="off">
            <span className="lws-myday-clock">{hm(elapsed)}</span>
            <span className="lws-muted">{fill(t(config, 'mOf'), hm(card.minutes))}</span>
          </p>
        )}
      </div>
      {card.allergies && (
        <p className="lws-myday-allergy" role="alert">
          {fill(t(config, 'mAllergy'), card.allergies)}
        </p>
      )}
      {card.notes.length > 0 && (
        <section className="lws-myday-notes" aria-label={t(config, 'mNotes')}>
          {card.notes.map((note) => (
            <div key={note.id} className="lws-myday-note">
              <p className="lws-myday-note-head">
                {note.kind === 'formula' ? t(config, 'mFormula') : t(config, 'mNote')} · {note.date}
              </p>
              <p className="lws-myday-note-body">{note.body}</p>
            </div>
          ))}
        </section>
      )}
      <Slot name="myDay.client" props={{ config, appointment: card, clientId: card.clientId ?? null, reload }} />
      {card.retail.length > 0 && (
        <p className="lws-muted">
          {t(config, 'mOnTicket')}: {card.retail.map((r) => `${r.quantity} × ${r.name}`).join(', ')}
        </p>
      )}
      <div className="lws-myday-actions">
        {card.canRetail && (
          <Button variant="secondary" size="staff" onClick={onRetail}>
            {t(config, 'mAddRetail')}
          </Button>
        )}
        {card.action && (
          <Button size="staff" disabled={busy} onClick={onAct}>
            {card.action === 'finish' ? t(config, 'mFinish') : t(config, 'mStart')}
          </Button>
        )}
      </div>
    </article>
  );
}

function RetailSheet({ config, card, onClose, onAdded }: { config: Config; card: Current; onClose: () => void; onAdded: (day: Day) => void }) {
  const cx = useClasses();
  const [search, setSearch] = useState('');
  const [products, setProducts] = useState<Product[] | null>(null);
  const [quantity, setQuantity] = useState(1);
  const [problem, setProblem] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    const timer = window.setTimeout(() => {
      api<{ products: Product[] }>(config, `logicweft-salon/v1/my-day/products?search=${encodeURIComponent(search)}`)
        .then((r) => setProducts(r?.products ?? []))
        .catch((e: unknown) => setProblem(e instanceof Error ? e.message : String(e)));
    }, 250);
    return () => window.clearTimeout(timer);
  }, [config, search]);

  const add = async (product: Product) => {
    setSaving(true);
    setProblem(null);
    try {
      const next = await api<Day>(config, `logicweft-salon/v1/my-day/${card.id}/retail`, { method: 'POST', body: { product: product.id, quantity } });
      if (next) onAdded(next);
    } catch (e) {
      setProblem(`${t(config, 'mFailed')}: ${e instanceof Error ? e.message : String(e)}`);
    } finally {
      setSaving(false);
    }
  };

  return (
    <Sheet open title={t(config, 'mRetailTitle')} closeLabel={t(config, 'mClose')} onClose={onClose}>
      {problem && <Alert tone="danger" title={problem} />}
      <Field label={t(config, 'mSearch')}>
        <input className={cx('input')} type="search" value={search} onChange={(e) => setSearch(e.target.value)} />
      </Field>
      <Field label={t(config, 'mQuantity')}>
        <input
          className={cx('input')}
          type="number"
          min={1}
          max={20}
          value={quantity}
          onChange={(e) => setQuantity(Math.min(20, Math.max(1, Number(e.target.value) || 1)))}
        />
      </Field>
      {products === null ? (
        <p className="lws-muted">{t(config, 'mLoading')}</p>
      ) : products.length === 0 ? (
        <p className="lws-muted">{t(config, 'mNoProducts')}</p>
      ) : (
        <ul className="lws-myday-list">
          {products.map((p) => (
            <li key={p.id} className="lws-myday-row">
              <span className="lws-myday-who">
                <span className="lws-myday-name">{p.name}</span>
                <span className="lws-muted">{[p.sku, p.priceText].filter(Boolean).join(' · ')}</span>
              </span>
              <Button size="staff" variant="secondary" disabled={saving} aria-label={`${t(config, 'mAdd')} ${p.name}`} onClick={() => void add(p)}>
                {t(config, 'mAdd')}
              </Button>
            </li>
          ))}
        </ul>
      )}
    </Sheet>
  );
}
