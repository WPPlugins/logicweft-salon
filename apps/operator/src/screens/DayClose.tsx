import { Alert, Badge, Button, Field, useClasses } from '@logicweft/wc-ops-core-ui/components';
import { DaySections, type DaySection } from '../extensions';
import { useCallback, useEffect, useState } from 'react';
import { api } from '../api';
import { t, type Config } from '../config';
import { Slot } from '../addons/Slot';

export interface DayCheck {
  id: string;
  severity: 'block' | 'warn';
  count: number;
  label: string;
  items: { id: number; client: string; time: string; dueText: string }[];
  override: string | null;
  /** An add-on's check (`addon_` ids, ADR-067): a line under the label. */
  detail?: string;
}
export interface Day {
  date: string;
  dateText: string;
  today: string;
  state: 'open' | 'closed';
  counts: { total: number; done: number; no_show: number; cancelled: number; open: number; walk_ins: number };
  salesText: string;
  outstandingText: string;
  refundsText: string;
  payments: { label: string; orders: number; amountText: string }[];
  checks: DayCheck[];
  sections?: DaySection[];
  emailed?: boolean;
  tipsText?: string;
  tips?: { staff: string; amountText: string }[];
  /** A closed day this user may reopen with a reason. */
  canReopen?: boolean;
}

const fill = (text: string, ...values: (string | number)[]) => {
  let i = 0;
  return text.replace(/%(\d)\$[sd]|%[sd]/g, (match, n?: string) => String(values[n ? Number(n) - 1 : i++] ?? match));
};

/** Day close (ADR-038): totals, payments by method, open tickets, then lock the day. */
export function DayClose({ config }: { config: Config }) {
  const cx = useClasses();
  const [date, setDate] = useState('');
  const [day, setDay] = useState<Day | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [markDue, setMarkDue] = useState(false);
  const [busy, setBusy] = useState(false);
  const [notice, setNotice] = useState<{ tone: 'info' | 'danger'; text: string } | null>(null);
  const [online, setOnline] = useState(() => navigator.onLine);
  const [input, setInputs] = useState<Record<string, string>>({});
  const [reopening, setReopening] = useState(false);
  const [reason, setReason] = useState('');
  const setInput = useCallback((key: string, value: string) => setInputs((current) => ({ ...current, [key]: value })), []);

  const load = useCallback(async () => {
    try {
      const next = await api<Day>(config, `logicweft-salon/v1/day-close${date ? `?date=${encodeURIComponent(date)}` : ''}`);
      if (next) setDay(next);
      setError(null);
    } catch (e) {
      setError(e instanceof Error ? e.message : String(e));
    }
  }, [config, date]);

  useEffect(() => {
    void load();
  }, [load]);

  useEffect(() => {
    const on = () => setOnline(true);
    const off = () => setOnline(false);
    window.addEventListener('online', on);
    window.addEventListener('offline', off);
    return () => {
      window.removeEventListener('online', on);
      window.removeEventListener('offline', off);
    };
  }, []);

  const close = async () => {
    if (!day) return;
    setBusy(true);
    setNotice(null);
    try {
      const pairs = Object.entries(input).map(([key, value]) => ({ key, value }));
      const body = { date: day.date, mark_due: markDue, ...(pairs.length > 0 ? { input: pairs } : {}) };
      const next = await api<Day>(config, 'logicweft-salon/v1/day-close', { method: 'POST', body });
      if (next) setDay(next);
      setNotice({ tone: 'info', text: t(config, next?.emailed ? 'dcEmailed' : 'dcClosedNotice') });
    } catch (e) {
      setNotice({ tone: 'danger', text: `${t(config, 'dcCloseFailed')}: ${e instanceof Error ? e.message : String(e)}` });
      void load();
    } finally {
      setBusy(false);
    }
  };

  const reopen = async () => {
    if (!day) return;
    setBusy(true);
    setNotice(null);
    try {
      const next = await api<Day>(config, 'logicweft-salon/v1/day-close/reopen', { method: 'POST', body: { date: day.date, reason: reason.trim() } });
      if (next) setDay(next);
      setReopening(false);
      setReason('');
      setNotice({ tone: 'info', text: t(config, 'dcReopened') });
    } catch (e) {
      setNotice({ tone: 'danger', text: `${t(config, 'dcReopenFailed')}: ${e instanceof Error ? e.message : String(e)}` });
    } finally {
      setBusy(false);
    }
  };

  if (!day) {
    return (
      <section className="lws-op-screen lws-dayclose" aria-busy={!error}>
        <h1 className="lws-display lws-op-title">{t(config, 'dcTitle')}</h1>
        {error ? (
          <Alert
            tone="danger"
            title={t(config, 'dcLoadError')}
            description={error}
            actions={
              <Button size="staff" onClick={() => void load()}>
                {t(config, 'retry')}
              </Button>
            }
          />
        ) : (
          <p className="lws-muted">{t(config, 'dcLoading')}</p>
        )}
      </section>
    );
  }

  const closed = day.state === 'closed';
  // Add-on checks are judged again on what the screen sends (ADR-067), so only Free's own block the button here.
  const blocked = day.checks.some((c) => !c.id.startsWith('addon_') && c.severity === 'block' && c.count > 0 && !(c.override === 'mark_due' && markDue));
  const fillProps = { config, day, reload: () => void load(), setInput };
  const hasUnpaid = day.checks.some((c) => c.override === 'mark_due' && c.count > 0);

  return (
    <section className="lws-op-screen lws-dayclose" aria-labelledby="lws-dayclose-title">
      <header className="lws-dayclose-head">
        <h1 id="lws-dayclose-title" className="lws-display lws-op-title">
          {fill(t(config, closed ? 'dcClosedHeading' : 'dcHeading'), day.dateText)}
        </h1>
        <Field label={t(config, 'dcDate')}>
          <input className={cx('input')} type="date" max={day.today} value={date || day.date} onChange={(e) => setDate(e.target.value)} />
        </Field>
      </header>

      {closed && <Alert tone="info" title={t(config, 'dcLocked')} />}
      {notice && <Alert tone={notice.tone} title={notice.text} />}

      <div className="lws-dayclose-tiles">
        <div className="lws-dayclose-tile">
          <span className="lws-muted">{t(config, 'dcSales')}</span>
          <strong className="lws-display">{day.salesText}</strong>
        </div>
        <div className="lws-dayclose-tile">
          <span className="lws-muted">{t(config, 'dcAppointments')}</span>
          <strong className="lws-display">{day.counts.total}</strong>
          <span className="lws-muted">{fill(t(config, 'dcApptDetail'), day.counts.done, day.counts.no_show, day.counts.cancelled)}</span>
        </div>
        <div className="lws-dayclose-tile">
          <span className="lws-muted">{t(config, 'dcWalkIns')}</span>
          <strong className="lws-display">{day.counts.walk_ins}</strong>
        </div>
        <div className="lws-dayclose-tile">
          <span className="lws-muted">{t(config, 'dcOutstanding')}</span>
          <strong className="lws-display">{day.outstandingText}</strong>
        </div>
      </div>

      <h2 className="lws-dayclose-sub">{t(config, 'dcPayments')}</h2>
      {day.payments.length === 0 ? (
        <p className="lws-muted">{t(config, 'dcNoPayments')}</p>
      ) : (
        <table className="lws-checkout-lines">
          <thead>
            <tr>
              <th scope="col">{t(config, 'dcMethod')}</th>
              <th scope="col" className="lws-checkout-num">
                {t(config, 'dcOrders')}
              </th>
              <th scope="col" className="lws-checkout-num">
                {t(config, 'dcAmount')}
              </th>
            </tr>
          </thead>
          <tbody>
            {day.payments.map((p) => (
              <tr key={p.label}>
                <td>{p.label}</td>
                <td className="lws-checkout-num">{p.orders}</td>
                <td className="lws-checkout-num">{p.amountText}</td>
              </tr>
            ))}
          </tbody>
        </table>
      )}

      <Slot name="dayClose.payments" props={fillProps} />

      {day.tipsText && (day.tips?.length ?? 0) > 0 && (
        <>
          <h2 className="lws-dayclose-sub">{t(config, 'dcTips')}</h2>
          <table className="lws-checkout-lines">
            <tbody>
              {day.tips?.map((tip) => (
                <tr key={tip.staff}>
                  <td>{tip.staff}</td>
                  <td className="lws-checkout-num">{tip.amountText}</td>
                </tr>
              ))}
            </tbody>
            <tfoot>
              <tr>
                <th scope="row">{t(config, 'koTotal')}</th>
                <td className="lws-checkout-num">{day.tipsText}</td>
              </tr>
            </tfoot>
          </table>
        </>
      )}

      <DaySections sections={day.sections} />

      {!closed && (
        <>
          <h2 className="lws-dayclose-sub">{t(config, 'dcBefore')}</h2>
          <ul className="lws-dayclose-checks">
            {day.checks.map((c) => (
              <li key={c.id}>
                <Badge tone={c.count === 0 ? 'success' : c.severity === 'block' ? 'danger' : 'warn'}>{c.label}</Badge>
                {c.detail && <p className="lws-muted">{c.detail}</p>}
                {c.items.length > 0 && (
                  <ul className="lws-muted">
                    {c.items.map((item) => (
                      <li key={item.id}>{[item.time, item.client || t(config, 'walkInClient'), c.id === 'unpaid' ? item.dueText : ''].filter(Boolean).join(' · ')}</li>
                    ))}
                  </ul>
                )}
              </li>
            ))}
          </ul>
          <Slot name="dayClose.checks" props={fillProps} />
          {hasUnpaid && (
            <label className="lws-dayclose-due">
              <input type="checkbox" checked={markDue} onChange={(e) => setMarkDue(e.target.checked)} /> {t(config, 'dcMarkDue')}
            </label>
          )}
          {!online && <Alert tone="warn" title={t(config, 'dcOffline')} />}
          <Button size="staff" block disabled={busy || !online || blocked} onClick={() => void close()}>
            {t(config, 'dcClose')}
          </Button>
          <p className="lws-muted">{t(config, 'dcLocks')}</p>
        </>
      )}

      {closed && day.canReopen && !reopening && (
        <Button variant="secondary" size="staff" onClick={() => setReopening(true)}>
          {t(config, 'dcReopen')}
        </Button>
      )}
      {closed && reopening && (
        <div className="lws-dayclose-reopen">
          <Field label={t(config, 'dcReopenReason')} hint={t(config, 'dcReopenHint')} required>
            <input className={cx('input')} maxLength={250} value={reason} onChange={(e) => setReason(e.target.value)} />
          </Field>
          <Button variant="ghost" size="staff" onClick={() => setReopening(false)}>
            {t(config, 'calCancel')}
          </Button>
          <Button size="staff" disabled={busy || !online || !reason.trim()} onClick={() => void reopen()}>
            {t(config, 'dcReopen')}
          </Button>
        </div>
      )}
    </section>
  );
}
