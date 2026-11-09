import { FeedPoller, memoryQueue, replay, runner, type FeedEvent, type FeedPage, type QueuedOp } from '@logicweft/wc-ops-core-ui';
import { ExtraActions, Flags, MoneyNote, type ExtraAction, type Flag, type Money } from '../extensions';
import { opId } from '../opId';
import { TakePayment } from './Checkout';
import { Alert, Badge, Button, Field, Sheet, useClasses, type Tone } from '@logicweft/wc-ops-core-ui/components';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { api } from '../api';
import { chime } from '../chime';
import { t, type Config } from '../config';
import { PushChannel } from '../push';

export interface Card {
  id: number;
  orderId: number;
  status: string;
  column: 'confirmed' | 'arrived' | 'in_chair' | 'finished';
  source: string;
  start: string;
  time: string;
  minutes: number;
  client: string;
  services: string[];
  /** The stylist, or every stylist of a team service ("Priya and Dev"). */
  staff: string;
  /** The room or device the booking holds, or '' (ADR-069). */
  room?: string;
  allergy: boolean;
  late: number;
  total: string;
  totalText: string;
  actions: string[];
  money?: Money;
  extra?: ExtraAction[];
  flags?: Flag[];
}

export interface Board {
  date: string;
  dateLabel: string;
  timeLabel: string;
  now: string;
  location: { id: number; name: string };
  latestSeq: number;
  tiles: {
    sales: string;
    salesDisplay: string;
    appointments: number;
    done: number;
    inChair: number;
    late: number;
    unpaid: number;
    online: number;
  };
  cards: Card[];
}

const COLUMNS: { id: Card['column']; word: string }[] = [
  { id: 'confirmed', word: 'colConfirmed' },
  { id: 'arrived', word: 'colArrived' },
  { id: 'in_chair', word: 'colInChair' },
  { id: 'finished', word: 'colFinished' },
];

const ACTION_WORDS: Record<string, string> = {
  confirmed: 'doConfirmed',
  cancelled: 'doCancelled',
  arrived: 'doArrived',
  no_show: 'doNoShow',
  in_chair: 'doInChair',
  finished: 'doFinished',
};

const fill = (text: string, ...values: (string | number)[]) => {
  let i = 0;
  return text.replace(/%(\d)\$[sd]|%[sd]/g, (match, n?: string) => String(values[n ? Number(n) - 1 : i++] ?? match));
};

const hm = (minutes: number) => `${Math.floor(minutes / 60)}:${String(Math.max(0, minutes) % 60).padStart(2, '0')}`;

/** The badge at the top right of a card: colour plus word. */
function badge(config: Config, card: Card, now: number): { tone: Tone; text: string } {
  if (card.late > 0) return { tone: 'danger', text: fill(t(config, 'lateBy'), card.late) };
  switch (card.status) {
    case 'requested':
      return { tone: 'info-soft', text: t(config, 'stRequested') };
    case 'arrived':
      return { tone: 'success-soft', text: t(config, 'stArrived') };
    case 'in_chair': {
      const elapsed = Math.floor((now - Date.parse(card.start)) / 60000);
      return { tone: 'warn', text: fill(t(config, 'elapsed'), hm(Math.min(elapsed, 600)), hm(card.minutes)) };
    }
    case 'finished':
      return { tone: 'unpaid', text: `${t(config, 'stUnpaid')} ${card.totalText}` };
    case 'paid':
      return { tone: 'success-soft', text: t(config, 'stPaid') };
    default:
      return card.source === 'walk_in'
        ? { tone: 'neutral', text: t(config, 'srcWalkIn') }
        : card.source === 'phone'
          ? { tone: 'neutral', text: t(config, 'srcPhone') }
          : { tone: 'info-soft', text: t(config, 'srcOnline') };
  }
}

type Run = (request: { path: string; method: 'POST'; body: Record<string, unknown> }) => Promise<unknown>;

/**
 * Today board (plan C2, ADR-016): tiles, four status columns, card actions through the status machine,
 * live through the core change feed, with a banner and chime for new online bookings.
 */
export function Today({ config }: { config: Config }) {
  const [board, setBoard] = useState<Board | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [online, setOnline] = useState(() => navigator.onLine);
  const [notice, setNotice] = useState<string | null>(null);
  const [fresh, setFresh] = useState<Card | null>(null);
  const [busy, setBusy] = useState<number | null>(null);
  const [declining, setDeclining] = useState<Card | null>(null);
  const [now, setNow] = useState(() => Date.now());
  const pending = useRef<number | null>(null);
  const location = board?.location.id;

  const load = useCallback(async () => {
    try {
      const next = await api<Board>(config, 'logicweft-salon/v1/today');
      if (next) {
        setBoard(next);
        setError(null);
        if (pending.current !== null) {
          const card = next.cards.find((c) => c.id === pending.current);
          if (card) {
            setFresh(card);
            pending.current = null;
          }
        }
      }
      return next;
    } catch (e) {
      setError(e instanceof Error ? e.message : String(e));
      return null;
    }
  }, [config]);

  useEffect(() => {
    void load();
    const clock = window.setInterval(() => {
      setNow(Date.now());
      void load();
    }, 60_000);
    return () => window.clearInterval(clock);
  }, [load]);

  // Live updates: the core poller on logicweft-salon/v1/changes, starting at the snapshot's position.
  const started = board !== null;
  useEffect(() => {
    if (!started || location === undefined) return;
    const push = new PushChannel({ url: config.push?.url, location, since: (): number => poller.position });
    const poller: FeedPoller = new FeedPoller({
      schedule: push.schedule,
      fetch: (since, etag) =>
        api<FeedPage>(config, `logicweft-salon/v1/changes?location=${location}&since=${since}`, {
          headers: { 'If-None-Match': etag },
        }),
      onEvents: (events: FeedEvent[]) => {
        const booking = events.find((e) => e.type === 'appointment.created' && e.payload.source === 'online');
        if (booking) {
          pending.current = booking.entity_id;
          if (config.sound !== false) chime();
        }
        void load();
      },
      visible: () => document.visibilityState === 'visible',
    });
    poller.start(board?.latestSeq ?? 0);
    push.start(poller);
    const poke = () => poller.poke();
    document.addEventListener('visibilitychange', poke);
    return () => {
      poller.stop();
      push.stop();
      document.removeEventListener('visibilitychange', poke);
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps -- start once per location; the poller keeps its own position.
  }, [started, location, config, load]);

  // Offline: status bumps queue with an op id and replay in order on reconnect (core queue).
  const store = useMemo(() => memoryQueue(), []);
  const send = useCallback(
    (op: QueuedOp) =>
      api(config, op.request.path, { method: op.request.method, body: op.request.body }),
    [config],
  );
  const run: Run = useMemo(() => runner({ store, send, online: () => navigator.onLine, newId: opId }), [store, send]);
  useEffect(() => {
    const up = () => {
      setOnline(true);
      void replay(store, send).then((result) => {
        if (result.dropped.length > 0) setNotice(t(config, 'actionFailed'));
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

  const act = async (card: Card, to: string, reason = '') => {
    setBusy(card.id);
    setNotice(null);
    try {
      const result = await run({
        path: `logicweft-salon/v1/appointments/${card.id}/status`,
        method: 'POST',
        body: reason ? { from: card.status, to, by: 'salon', reason } : { from: card.status, to },
      });
      if ((result as { queued?: boolean } | null)?.queued) {
        setNotice(t(config, 'queued'));
        setBoard((b) => (b ? { ...b, cards: b.cards.map((c) => (c.id === card.id ? { ...c, actions: [] } : c)) } : b));
      } else {
        await load();
      }
    } catch (e) {
      setNotice(`${t(config, 'actionFailed')}: ${e instanceof Error ? e.message : String(e)}`);
      await load();
    } finally {
      setBusy(null);
    }
  };

  const header = (
    <header className="lws-today-head">
      <h1 id="lws-today-title" className="lws-display lws-op-title">
        {t(config, 'today')}
      </h1>
      {board && (
        <p className="lws-muted">
          {[board.dateLabel, board.location.name, board.timeLabel].filter(Boolean).join(' · ')}
        </p>
      )}
    </header>
  );

  if (!board) {
    return (
      <section className="lws-op-screen lws-today" aria-labelledby="lws-today-title" aria-busy={!error}>
        {header}
        {error ? (
          <Alert
            tone="danger"
            title={t(config, 'loadError')}
            description={online ? error : t(config, 'offline')}
            actions={
              <Button variant="secondary" size="staff" onClick={() => void load()}>
                {t(config, 'retry')}
              </Button>
            }
          />
        ) : (
          <p className="lws-muted">{t(config, 'loading')}</p>
        )}
      </section>
    );
  }

  const { tiles } = board;
  const attention = tiles.late + tiles.unpaid;
  return (
    <section className="lws-op-screen lws-today" aria-labelledby="lws-today-title">
      {header}
      {!online && <Alert tone="warn" title={t(config, 'offline')} />}
      {notice && <Alert tone={notice === t(config, 'queued') ? 'info' : 'danger'} title={notice} />}
      {error && online && <Alert tone="danger" title={t(config, 'loadError')} description={error} />}

      <div className="lws-today-tiles">
        <Tile label={t(config, 'tileSales')} value={tiles.salesDisplay} />
        <Tile label={t(config, 'tileAppointments')} value={tiles.appointments} meta={fill(t(config, 'done'), tiles.done)} />
        <Tile label={t(config, 'tileInChair')} value={tiles.inChair} />
        <Tile
          label={t(config, 'tileAttention')}
          value={attention}
          meta={`${fill(t(config, 'lateCount'), tiles.late)} · ${fill(t(config, 'unpaidCount'), tiles.unpaid)}`}
          alert={attention > 0}
        />
        <Tile label={t(config, 'tileOnline')} value={tiles.online} />
      </div>

      {fresh && (
        <Alert
          tone="info"
          title={[t(config, 'newBooking'), fresh.client, fresh.services.join(', '), [fresh.time, fresh.staff].filter(Boolean).join(' · ')]
            .filter(Boolean)
            .join(' · ')}
          actions={
            <>
              <Button
                variant="secondary"
                size="staff"
                onClick={() => {
                  document.getElementById(`lws-card-${fresh.id}`)?.scrollIntoView({ behavior: 'smooth', block: 'center' });
                  document.getElementById(`lws-card-${fresh.id}`)?.focus();
                  setFresh(null);
                }}
              >
                {t(config, 'view')}
              </Button>
              <Button variant="ghost" size="staff" onClick={() => setFresh(null)}>
                {t(config, 'dismiss')}
              </Button>
            </>
          }
        />
      )}

      {board.cards.length === 0 ? (
        <Alert title={t(config, 'empty')} description={t(config, 'emptyText')} />
      ) : (
        <div className="lws-today-board">
          {COLUMNS.map((column) => {
            const cards = board.cards.filter((c) => c.column === column.id);
            return (
              <section key={column.id} className="lws-today-col" aria-label={t(config, column.word)}>
                <h2 className="lws-today-col-head">
                  <span>{t(config, column.word)}</span>
                  <span className="lws-muted">{cards.length}</span>
                </h2>
                {cards.length === 0 && <p className="lws-muted lws-today-none">{t(config, 'colEmpty')}</p>}
                {cards.map((card) => {
                  const tag = badge(config, card, now);
                  return (
                    <article
                      key={card.id}
                      id={`lws-card-${card.id}`}
                      tabIndex={-1}
                      className="lws-today-card"
                      data-alert={card.late > 0 ? 'late' : card.status === 'finished' ? 'unpaid' : undefined}
                    >
                      <div className="lws-today-card-top">
                        <span className="lws-today-time">{card.time}</span>
                        <Badge tone={tag.tone}>{tag.text}</Badge>
                      </div>
                      <p className="lws-today-client">{card.client || t(config, 'walkInClient')}</p>
                      <p className="lws-muted">
                        {[card.services.join(', '), fill(t(config, 'minutes'), card.minutes), card.room ?? '', card.staff].filter(Boolean).join(' · ')}
                      </p>
                      {card.allergy && <p className="lws-today-allergy">{t(config, 'allergy')}</p>}
                      <Flags flags={card.flags} />
                      <MoneyNote config={config} money={card.money} />
                      {card.status === 'finished' && <TakePayment config={config} id={card.id} />}
                      {card.actions.length > 0 && (
                        <div className="lws-today-actions">
                          {card.actions.map((to, i) => (
                            <Button
                              key={to}
                              size="staff"
                              block
                              variant={i === 0 ? 'primary' : to === 'no_show' || to === 'cancelled' ? 'danger' : 'secondary'}
                              disabled={busy === card.id}
                              // Declining a request asks for an optional reason for the client (ADR-071).
                              onClick={() => (card.status === 'requested' && to === 'cancelled' ? setDeclining(card) : void act(card, to))}
                            >
                              {t(config, ACTION_WORDS[to] ?? to)}
                            </Button>
                          ))}
                        </div>
                      )}
                      <ExtraActions config={config} actions={card.extra} onDone={() => void load()} />
                    </article>
                  );
                })}
              </section>
            );
          })}
        </div>
      )}
      {declining && (
        <DeclineSheet
          config={config}
          card={declining}
          onClose={() => setDeclining(null)}
          onDecline={(reason) => {
            const card = declining;
            setDeclining(null);
            void act(card, 'cancelled', reason);
          }}
        />
      )}
    </section>
  );
}

/** Declining a requested booking: an optional reason, sent in the client's email (ADR-071). */
function DeclineSheet({ config, card, onClose, onDecline }: { config: Config; card: Card; onClose: () => void; onDecline: (reason: string) => void }) {
  const cx = useClasses();
  const [reason, setReason] = useState('');
  return (
    <Sheet
      open
      title={t(config, 'declineTitle')}
      closeLabel={t(config, 'declineClose')}
      onClose={onClose}
      footer={
        <>
          <Button variant="ghost" size="staff" onClick={onClose}>
            {t(config, 'declineKeep')}
          </Button>
          <Button variant="danger" size="staff" onClick={() => onDecline(reason.trim())}>
            {t(config, 'declineDo')}
          </Button>
        </>
      }
    >
      <p className="lws-muted">{[card.client || t(config, 'walkInClient'), card.services.join(', '), card.time].filter(Boolean).join(' · ')}</p>
      <Field label={t(config, 'declineReason')} hint={t(config, 'declineHint')}>
        <textarea className={cx('input')} rows={3} maxLength={200} value={reason} onChange={(e) => setReason(e.target.value)} />
      </Field>
    </Sheet>
  );
}

function Tile({ label, value, meta, alert }: { label: string; value: string | number; meta?: string; alert?: boolean }) {
  return (
    <div className="lws-today-tile" data-alert={alert ? 'true' : undefined}>
      <span className="lws-today-tile-label">{label}</span>
      <span className="lws-today-tile-value">
        {value}
        {meta && <span className="lws-today-tile-meta"> · {meta}</span>}
      </span>
    </div>
  );
}
