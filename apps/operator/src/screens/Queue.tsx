import { Alert, Badge, Button, Field, Sheet, useClasses, type Tone } from '@logicweft/wc-ops-core-ui/components';
import { useCallback, useEffect, useState } from 'react';
import { api } from '../api';
import { t, type Config } from '../config';

export interface Entry {
  id: number;
  position: number;
  status: 'waiting' | 'called';
  name: string;
  phone: string;
  service: string;
  preferred: string | null;
  staff: string | null;
  wait: number | null;
  at: string | null;
  joined: string;
  appointment: number | null;
}

export interface QueueData {
  date: string;
  now: string;
  location: { id: number; name: string };
  waiting: number;
  entries: Entry[];
  services: { id: number; name: string }[];
  staff: { id: number; name: string; services: number[] }[];
}

const fill = (text: string, ...values: (string | number)[]) => {
  let i = 0;
  return text.replace(/%(\d)\$[sd]|%[sd]/g, (match, n?: string) => String(values[n ? Number(n) - 1 : i++] ?? match));
};

/** The wait badge: colour plus word. */
function waitBadge(config: Config, entry: Entry): { tone: Tone; text: string } {
  if (entry.status === 'called') return { tone: 'success', text: t(config, 'qChairReady') };
  if (entry.wait === null) return { tone: 'danger', text: t(config, 'qNoChair') };
  if (entry.wait === 0) return { tone: 'success-soft', text: t(config, 'qWaitNow') };
  return { tone: 'warn', text: fill(t(config, 'qWaitMin'), entry.wait) };
}

/**
 * Walk-in queue (plan C4, ADR-023): add a walk-in, see each one's estimated wait on the shared stylist
 * timeline, and seat those the server has given a chair. Polls every 30 seconds; read-only offline.
 */
export function Queue({ config }: { config: Config }) {
  const [data, setData] = useState<QueueData | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<{ tone: 'info' | 'danger'; text: string } | null>(null);
  const [adding, setAdding] = useState(false);
  const [busy, setBusy] = useState<number | null>(null);
  const [online, setOnline] = useState(() => navigator.onLine);

  const load = useCallback(async () => {
    try {
      const next = await api<QueueData>(config, 'logicweft-salon/v1/queue');
      if (next) setData(next);
      setError(null);
    } catch (e) {
      setError(e instanceof Error ? e.message : String(e));
    }
  }, [config]);

  useEffect(() => {
    void load();
    const timer = window.setInterval(() => void load(), 30_000);
    const up = () => setOnline(true);
    const down = () => setOnline(false);
    window.addEventListener('online', up);
    window.addEventListener('offline', down);
    return () => {
      window.clearInterval(timer);
      window.removeEventListener('online', up);
      window.removeEventListener('offline', down);
    };
  }, [load]);

  const act = async (entry: Entry, action: 'seat' | 'leave') => {
    setBusy(entry.id);
    try {
      const next = await api<QueueData>(config, `logicweft-salon/v1/queue/${entry.id}/${action}`, { method: 'POST', body: {} });
      if (next) setData(next);
      setNotice(null);
    } catch (e) {
      setNotice({ tone: 'danger', text: `${t(config, 'qActionFailed')}: ${e instanceof Error ? e.message : String(e)}` });
      void load();
    } finally {
      setBusy(null);
    }
  };

  const title = (
    <h1 id="lws-queue-title" className="lws-display lws-op-title">
      {t(config, 'qTitle')}
    </h1>
  );

  if (!data) {
    return (
      <section className="lws-op-screen lws-queue" aria-labelledby="lws-queue-title" aria-busy={!error}>
        {title}
        {error ? (
          <Alert
            tone="danger"
            title={t(config, 'qLoadError')}
            description={error}
            actions={
              <Button size="staff" onClick={() => void load()}>
                {t(config, 'retry')}
              </Button>
            }
          />
        ) : (
          <p className="lws-muted">{t(config, 'qLoading')}</p>
        )}
      </section>
    );
  }

  return (
    <section className="lws-op-screen lws-queue" aria-labelledby="lws-queue-title">
      <header className="lws-queue-head">
        <div>
          {title}
          <p className="lws-muted">
            {data.location.name} · {fill(t(config, 'qWaitingCount'), data.waiting)}
          </p>
        </div>
        <Button size="staff" disabled={!online} onClick={() => setAdding(true)}>
          {t(config, 'qAdd')}
        </Button>
      </header>
      {!online && <Alert tone="warn" title={t(config, 'qOfflineHint')} />}
      {notice && <Alert tone={notice.tone} title={notice.text} />}

      {data.entries.length === 0 ? (
        <Alert title={t(config, 'qEmpty')} description={t(config, 'qEmptyText')} />
      ) : (
        <ol className="lws-queue-list">
          {data.entries.map((entry) => {
            const tag = waitBadge(config, entry);
            return (
              <li key={entry.id} className="lws-queue-item" data-status={entry.status}>
                <span className="lws-queue-pos" aria-hidden="true">
                  {entry.status === 'called' ? '✓' : entry.position}
                </span>
                <div className="lws-queue-body">
                  <div className="lws-queue-top">
                    <span className="lws-queue-name">{entry.name}</span>
                    <Badge tone={tag.tone}>{tag.text}</Badge>
                  </div>
                  <p className="lws-muted">
                    {[
                      entry.service,
                      entry.staff && entry.staff !== entry.preferred ? fill(t(config, 'qWith'), entry.staff) : null,
                      entry.status === 'waiting' && entry.preferred ? fill(t(config, 'qPrefers'), entry.preferred) : null,
                      entry.status === 'waiting' && entry.at && entry.wait ? fill(t(config, 'qAround'), entry.at) : null,
                      fill(t(config, 'qJoined'), entry.joined),
                    ]
                      .filter(Boolean)
                      .join(' · ')}
                  </p>
                </div>
                <div className="lws-queue-actions">
                  {entry.status === 'called' && (
                    <Button size="staff" disabled={!online || busy === entry.id} onClick={() => void act(entry, 'seat')}>
                      {t(config, 'qSeat')}
                    </Button>
                  )}
                  <Button variant="ghost" size="staff" disabled={!online || busy === entry.id} onClick={() => void act(entry, 'leave')}>
                    {t(config, 'qRemove')}
                  </Button>
                </div>
              </li>
            );
          })}
        </ol>
      )}

      {adding && (
        <AddSheet
          config={config}
          data={data}
          onClose={() => setAdding(false)}
          onAdded={(next) => {
            setData(next);
            setAdding(false);
            setNotice({ tone: 'info', text: t(config, 'qAdded') });
          }}
        />
      )}
    </section>
  );
}

function AddSheet({ config, data, onClose, onAdded }: { config: Config; data: QueueData; onClose: () => void; onAdded: (next: QueueData) => void }) {
  const cx = useClasses();
  const [name, setName] = useState('');
  const [phone, setPhone] = useState('');
  const [service, setService] = useState(0);
  const [staff, setStaff] = useState(0);
  const [problem, setProblem] = useState<{ field: string; text: string } | null>(null);
  const [saving, setSaving] = useState(false);
  const stylists = service > 0 ? data.staff.filter((s) => s.services.includes(service)) : data.staff;

  const save = async () => {
    if (name.trim() === '') return setProblem({ field: 'name', text: t(config, 'qNeedName') });
    if (service === 0) return setProblem({ field: 'service', text: t(config, 'qNeedService') });
    setSaving(true);
    try {
      const next = await api<QueueData>(config, 'logicweft-salon/v1/queue', {
        method: 'POST',
        body: { name: name.trim(), phone: phone.trim(), service, staff: stylists.some((s) => s.id === staff) ? staff : 0 },
      });
      if (next) onAdded(next);
    } catch (e) {
      setProblem({ field: 'form', text: `${t(config, 'qAddFailed')}: ${e instanceof Error ? e.message : String(e)}` });
    } finally {
      setSaving(false);
    }
  };

  return (
    <Sheet
      open
      title={t(config, 'qAdd')}
      closeLabel={t(config, 'calClose')}
      onClose={onClose}
      footer={
        <>
          <Button variant="ghost" size="staff" onClick={onClose}>
            {t(config, 'calCancel')}
          </Button>
          <Button size="staff" disabled={saving} onClick={() => void save()}>
            {t(config, 'qAdd')}
          </Button>
        </>
      }
    >
      {problem?.field === 'form' && <Alert tone="danger" title={problem.text} />}
      <Field label={t(config, 'qName')} error={problem?.field === 'name' ? problem.text : undefined} required>
        <input className={cx('input')} type="text" autoComplete="off" value={name} onChange={(e) => setName(e.target.value)} />
      </Field>
      <Field label={t(config, 'qPhone')} hint={t(config, 'qPhoneHint')}>
        <input className={cx('input')} type="tel" autoComplete="off" value={phone} onChange={(e) => setPhone(e.target.value)} />
      </Field>
      <Field label={t(config, 'qService')} error={problem?.field === 'service' ? problem.text : undefined} required>
        <select className={cx('input')} value={service} onChange={(e) => setService(Number(e.target.value))}>
          <option value={0}>{t(config, 'qChooseService')}</option>
          {data.services.map((s) => (
            <option key={s.id} value={s.id}>
              {s.name}
            </option>
          ))}
        </select>
      </Field>
      <Field label={t(config, 'qStylist')}>
        <select className={cx('input')} value={staff} onChange={(e) => setStaff(Number(e.target.value))}>
          <option value={0}>{t(config, 'qAnyone')}</option>
          {stylists.map((s) => (
            <option key={s.id} value={s.id}>
              {s.name}
            </option>
          ))}
        </select>
      </Field>
    </Sheet>
  );
}
