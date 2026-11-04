import { Alert, Badge, Button, Field, useClasses } from '@logicweft/wc-ops-core-ui/components';
import { useCallback, useEffect, useState } from 'react';
import { api } from '../api';
import { t, type Config } from '../config';

export type Kind = 'salon' | 'staff' | 'service' | 'addon';
export interface Hold {
  until: string | null;
}
export interface Held {
  id: number;
  name: string;
  hold: Hold | null;
}
export interface BusyStaff extends Held {
  late: { minutes: number; from: string; to: string } | null;
}
export interface BusyData {
  date: string;
  now: string;
  location: { id: number; name: string };
  presets: number[];
  salon: Hold | null;
  staff: BusyStaff[];
  services: Held[];
  addons: Held[];
  notified?: number;
}

const fill = (text: string, ...values: (string | number)[]) => {
  let i = 0;
  return text.replace(/%(\d)\$[sd]|%[sd]/g, (match, n?: string) => String(values[n ? Number(n) - 1 : i++] ?? match));
};

/**
 * Run late & pause (plan C5, ADR-026): push one stylist's or everyone's day by X minutes and tell their clients;
 * pause online booking for the salon, a stylist, a service or an add-on, or 86 it until a date. Online only.
 */
export function Busy({ config }: { config: Config }) {
  const cx = useClasses();
  const [data, setData] = useState<BusyData | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<{ tone: 'info' | 'danger'; text: string } | null>(null);
  const [who, setWho] = useState(0);
  const [saving, setSaving] = useState(false);
  const [until, setUntil] = useState<Record<string, string>>({});

  const load = useCallback(async () => {
    try {
      const next = await api<BusyData>(config, 'logicweft-salon/v1/busy');
      if (next) setData(next);
      setError(null);
    } catch (e) {
      setError(e instanceof Error ? e.message : String(e));
    }
  }, [config]);

  useEffect(() => {
    void load();
  }, [load]);

  const post = async (path: string, body: Record<string, unknown>, done?: (next: BusyData) => string) => {
    setSaving(true);
    try {
      const next = await api<BusyData>(config, `logicweft-salon/v1/busy/${path}`, { method: 'POST', body });
      if (next) {
        setData(next);
        setNotice(done ? { tone: 'info', text: done(next) } : null);
      }
    } catch (e) {
      setNotice({ tone: 'danger', text: `${t(config, 'bFailed')}: ${e instanceof Error ? e.message : String(e)}` });
    } finally {
      setSaving(false);
    }
  };

  const title = (
    <h1 id="lws-busy-title" className="lws-display lws-op-title">
      {t(config, 'bTitle')}
    </h1>
  );

  if (!data) {
    return (
      <section className="lws-op-screen lws-busy" aria-labelledby="lws-busy-title" aria-busy={!error}>
        {title}
        {error ? (
          <Alert
            tone="danger"
            title={t(config, 'bLoadError')}
            description={error}
            actions={
              <Button size="staff" onClick={() => void load()}>
                {t(config, 'retry')}
              </Button>
            }
          />
        ) : (
          <p className="lws-muted">{t(config, 'bLoading')}</p>
        )}
      </section>
    );
  }

  const late = data.staff.filter((s) => s.late);
  const holdText = (hold: Hold) => (hold.until ? fill(t(config, 'bUntil'), hold.until) : t(config, 'bPaused'));

  const holdRow = (kind: Kind, item: Held) => {
    const key = `${kind}-${item.id}`;
    return (
      <li key={key} className="lws-busy-row" data-held={item.hold ? 'true' : 'false'}>
        <span className="lws-busy-name">{item.name}</span>
        {item.hold ? (
          <>
            <Badge tone="danger">{holdText(item.hold)}</Badge>
            <Button variant="ghost" size="staff" disabled={saving} onClick={() => void post('release', { kind, id: item.id })}>
              {t(config, 'bResume')}
            </Button>
          </>
        ) : (
          <>
            <input
              className={cx('input')}
              type="date"
              min={data.date}
              aria-label={fill(t(config, 'bUntilFor'), item.name)}
              value={until[key] ?? ''}
              onChange={(e) => setUntil({ ...until, [key]: e.target.value })}
            />
            <Button variant="secondary" size="staff" disabled={saving} onClick={() => void post('hold', { kind, id: item.id, until: until[key] ?? '' })}>
              {until[key] ? t(config, 'b86') : t(config, 'bPause')}
            </Button>
          </>
        )}
      </li>
    );
  };

  return (
    <section className="lws-op-screen lws-busy" aria-labelledby="lws-busy-title">
      <header>
        {title}
        <p className="lws-muted">
          {data.location.name} · {data.now}
        </p>
      </header>
      {notice && <Alert tone={notice.tone} title={notice.text} />}

      <section className="lws-busy-card" aria-labelledby="lws-busy-late">
        <h2 id="lws-busy-late" className="lws-busy-h">
          {t(config, 'bRunLate')}
        </h2>
        <Field label={t(config, 'bWho')}>
          <select className={cx('input')} value={who} onChange={(e) => setWho(Number(e.target.value))}>
            <option value={0}>{t(config, 'bEveryone')}</option>
            {data.staff.map((s) => (
              <option key={s.id} value={s.id}>
                {s.name}
              </option>
            ))}
          </select>
        </Field>
        <div className="lws-busy-presets">
          {data.presets.map((minutes) => (
            <Button key={minutes} size="staff" disabled={saving} onClick={() => void post('run-late', { staff: who, minutes })}>
              {fill(t(config, 'bPlus'), minutes)}
            </Button>
          ))}
        </div>
        {late.length > 0 && (
          <>
            <ul className="lws-busy-list">
              {late.map((s) => (
                <li key={s.id} className="lws-busy-row">
                  <span className="lws-busy-name">{s.name}</span>
                  <Badge tone="warn">{fill(t(config, 'bLateBy'), s.late!.minutes, s.late!.to)}</Badge>
                  <Button variant="ghost" size="staff" disabled={saving} onClick={() => void post('run-late', { staff: s.id, minutes: 0 })}>
                    {t(config, 'bOnTime')}
                  </Button>
                </li>
              ))}
            </ul>
            <Button
              size="staff"
              disabled={saving}
              onClick={() => void post('notify', { staff: who }, (next) => fill(t(config, 'bNotified'), next.notified ?? 0))}
            >
              {t(config, 'bNotify')}
            </Button>
          </>
        )}
      </section>

      <section className="lws-busy-card" aria-labelledby="lws-busy-online">
        <h2 id="lws-busy-online" className="lws-busy-h">
          {t(config, 'bOnline')}
        </h2>
        <p className="lws-muted">{t(config, 'bOnlineHint')}</p>
        {data.salon ? (
          <Alert
            tone="warn"
            title={t(config, 'bSalonPaused')}
            actions={
              <Button size="staff" disabled={saving} onClick={() => void post('release', { kind: 'salon', id: 0 })}>
                {t(config, 'bResumeSalon')}
              </Button>
            }
          />
        ) : (
          <Button variant="danger" size="staff" disabled={saving} onClick={() => void post('hold', { kind: 'salon', id: 0 })}>
            {t(config, 'bPauseSalon')}
          </Button>
        )}
        <h3 className="lws-busy-sub">{t(config, 'bStylists')}</h3>
        <ul className="lws-busy-list">{data.staff.map((s) => holdRow('staff', s))}</ul>
        <h3 className="lws-busy-sub">{t(config, 'bServices')}</h3>
        <ul className="lws-busy-list">{data.services.map((s) => holdRow('service', s))}</ul>
        {data.addons.length > 0 && (
          <>
            <h3 className="lws-busy-sub">{t(config, 'bAddons')}</h3>
            <ul className="lws-busy-list">{data.addons.map((s) => holdRow('addon', s))}</ul>
          </>
        )}
      </section>
    </section>
  );
}
