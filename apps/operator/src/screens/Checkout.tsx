import { Alert, Badge, Button, Field, SegmentedControl, useClasses } from '@logicweft/wc-ops-core-ui/components';
import { hasMoneyDetail, MoneyNote, TicketActions, type Money, type TicketAction } from '../extensions';
import { useCallback, useEffect, useState } from 'react';
import { api } from '../api';
import { t, type Config } from '../config';
import { Slot } from '../addons/Slot';
import { AddSheet, Coupons, LineControls } from './TicketEdit';

export interface OpenTicket {
  id: number;
  client: string;
  staff: string;
  time: string;
  dueText: string;
}
export interface Ticket {
  id: number;
  orderId: number;
  orderNumber: string;
  status: string;
  client: string;
  staff: string;
  time: string;
  lines: { id: number; name: string; quantity: number; totalText: string; kind: '' | 'service' | 'addon' | 'retail'; counter: boolean }[];
  subtotalText: string;
  taxText: string;
  totalText: string;
  paid: boolean;
  paidOnline: boolean;
  method: string;
  dueText: string;
  money?: Money;
  actions?: TicketAction[];
  email: string;
  methods: { id: string; label: string }[];
  /** Whether the counter can still change it (ADR-064). */
  editable: boolean;
  coupons: string[];
}

const fill = (text: string, ...values: (string | number)[]) => {
  let i = 0;
  return text.replace(/%(\d)\$[sd]|%[sd]/g, (match, n?: string) => String(values[n ? Number(n) - 1 : i++] ?? match));
};

const ticketFromUrl = () => {
  const id = Number(new URLSearchParams(window.location.search).get('appointment'));
  return id > 0 ? id : null;
};

/** The checkout URL of an appointment, for Today and My day. */
export const checkoutHref = (config: Pick<Config, 'appPath'>, id: number) => `${config.appPath}checkout?appointment=${id}`;

/** Counter checkout (ADR-035): today's unpaid tickets, then one ticket at `?appointment=<id>`. */
export function Checkout({ config }: { config: Config }) {
  const [open, setOpen] = useState<number | null>(ticketFromUrl);

  useEffect(() => {
    const onPop = () => setOpen(ticketFromUrl());
    window.addEventListener('popstate', onPop);
    return () => window.removeEventListener('popstate', onPop);
  }, []);

  const go = (id: number | null) => {
    const url = new URL(window.location.href);
    if (id) url.searchParams.set('appointment', String(id));
    else url.searchParams.delete('appointment');
    window.history.pushState(null, '', url.toString());
    setOpen(id);
  };

  return open ? <TicketView config={config} id={open} onBack={() => go(null)} /> : <OpenTickets config={config} onOpen={go} />;
}

function OpenTickets({ config, onOpen }: { config: Config; onOpen: (id: number) => void }) {
  const [tickets, setTickets] = useState<OpenTicket[] | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    api<{ tickets: OpenTicket[] }>(config, 'logicweft-salon/v1/checkout')
      .then((r) => setTickets(r?.tickets ?? []))
      .catch((e: unknown) => setError(e instanceof Error ? e.message : String(e)));
  }, [config]);

  return (
    <section className="lws-op-screen lws-checkout" aria-labelledby="lws-checkout-title" aria-busy={tickets === null && !error}>
      <h1 id="lws-checkout-title" className="lws-display lws-op-title">
        {t(config, 'koTitle')}
      </h1>
      {error ? (
        <Alert tone="danger" title={t(config, 'koLoadError')} description={error} />
      ) : tickets === null ? (
        <p className="lws-muted">{t(config, 'koLoading')}</p>
      ) : tickets.length === 0 ? (
        <Alert title={t(config, 'koEmpty')} description={t(config, 'koEmptyText')} />
      ) : (
        <ul className="lws-clients-list">
          {tickets.map((ticket) => (
            <li key={ticket.id}>
              <a
                className="lws-clients-row"
                href={`?appointment=${ticket.id}`}
                onClick={(e) => {
                  e.preventDefault();
                  onOpen(ticket.id);
                }}
              >
                <span className="lws-clients-name">{ticket.client || t(config, 'walkInClient')}</span>
                <span className="lws-muted">{[ticket.time, ticket.staff].filter(Boolean).join(' · ')}</span>
                <Badge tone="warn">{`${t(config, 'stUnpaid')} ${ticket.dueText}`}</Badge>
              </a>
            </li>
          ))}
        </ul>
      )}
    </section>
  );
}

function TicketView({ config, id, onBack }: { config: Config; id: number; onBack: () => void }) {
  const cx = useClasses();
  const [ticket, setTicket] = useState<Ticket | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [method, setMethod] = useState<string>('');
  const [busy, setBusy] = useState(false);
  const [notice, setNotice] = useState<{ tone: 'info' | 'danger'; text: string } | null>(null);
  const [email, setEmail] = useState('');
  const [online, setOnline] = useState(() => navigator.onLine);
  const [adding, setAdding] = useState(false);

  const load = useCallback(async () => {
    try {
      const next = await api<Ticket>(config, `logicweft-salon/v1/checkout/${id}`);
      if (next) {
        setTicket(next);
        setMethod((m) => m || next.methods[0]?.id || '');
      }
      setError(null);
    } catch (e) {
      setError(e instanceof Error ? e.message : String(e));
    }
  }, [config, id]);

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

  const back = (
    <Button variant="secondary" size="staff" onClick={onBack} className="lws-noprint">
      {t(config, 'koBack')}
    </Button>
  );

  if (!ticket) {
    return (
      <section className="lws-op-screen lws-checkout" aria-busy={!error}>
        {back}
        {error ? (
          <Alert
            tone="danger"
            title={t(config, 'koLoadError')}
            description={error}
            actions={
              <Button size="staff" onClick={() => void load()}>
                {t(config, 'retry')}
              </Button>
            }
          />
        ) : (
          <p className="lws-muted">{t(config, 'koLoading')}</p>
        )}
      </section>
    );
  }

  const pay = async () => {
    setBusy(true);
    setNotice(null);
    try {
      const next = await api<Ticket>(config, `logicweft-salon/v1/checkout/${id}/pay`, { method: 'POST', body: { method, from: ticket.status } });
      if (next) setTicket(next);
      setNotice({ tone: 'info', text: t(config, 'koPaidNotice') });
    } catch (e) {
      setNotice({ tone: 'danger', text: `${t(config, 'koPayFailed')}: ${e instanceof Error ? e.message : String(e)}` });
      void load();
    } finally {
      setBusy(false);
    }
  };

  const receipt = async () => {
    setBusy(true);
    setNotice(null);
    try {
      const r = await api<{ sent: string }>(config, `logicweft-salon/v1/checkout/${id}/receipt`, {
        method: 'POST',
        body: ticket.email ? {} : { email },
      });
      setNotice({ tone: 'info', text: fill(t(config, 'koReceiptSent'), r?.sent ?? '') });
      if (!ticket.email && r?.sent) setTicket({ ...ticket, email: r.sent });
    } catch (e) {
      setNotice({ tone: 'danger', text: `${t(config, 'koReceiptFailed')}: ${e instanceof Error ? e.message : String(e)}` });
    } finally {
      setBusy(false);
    }
  };

  // Paid online (ADR-035): the order is left alone and only the appointment moves to paid.
  const payable = ticket.status === 'finished';
  const done = ticket.status === 'paid' || ticket.status === 'closed';

  return (
    <section className="lws-op-screen lws-checkout" aria-labelledby="lws-ticket-title">
      {back}
      <header className="lws-checkout-head">
        <h1 id="lws-ticket-title" className="lws-display lws-op-title">
          {ticket.client || t(config, 'walkInClient')}
        </h1>
        <p className="lws-muted">
          {[fill(t(config, 'koOrder'), ticket.orderNumber), ticket.time, ticket.staff].filter(Boolean).join(' · ')}
        </p>
      </header>

      <table className="lws-checkout-lines">
        <thead>
          <tr>
            <th scope="col">{t(config, 'koItem')}</th>
            <th scope="col" className="lws-checkout-num">
              {t(config, 'koPrice')}
            </th>
          </tr>
        </thead>
        <tbody>
          {ticket.lines.map((line, i) => (
            <tr key={line.id || i}>
              <td>
                {line.quantity > 1 ? `${line.name} × ${line.quantity}` : line.name}
                {ticket.editable && line.counter && (
                  <LineControls
                    config={config}
                    ticket={ticket}
                    line={line}
                    onChanged={setTicket}
                    onProblem={(text) => setNotice({ tone: 'danger', text })}
                  />
                )}
              </td>
              <td className="lws-checkout-num">{line.totalText}</td>
            </tr>
          ))}
        </tbody>
        <tfoot>
          {ticket.taxText && (
            <tr>
              <th scope="row">{t(config, 'koTax')}</th>
              <td className="lws-checkout-num">{ticket.taxText}</td>
            </tr>
          )}
          <tr>
            <th scope="row">{t(config, 'koTotal')}</th>
            <td className="lws-checkout-num">{ticket.totalText}</td>
          </tr>
          {hasMoneyDetail(ticket.money) &&
            ticket.money.lines.map((line, i) => (
              <tr key={`money-${i}`}>
                <th scope="row">{line.label}</th>
                <td className="lws-checkout-num">{line.amountText}</td>
              </tr>
            ))}
          <tr className="lws-checkout-due">
            <th scope="row">{t(config, 'koDue')}</th>
            <td className="lws-checkout-num">{hasMoneyDetail(ticket.money) ? ticket.money.dueText : ticket.dueText}</td>
          </tr>
        </tfoot>
      </table>

      {ticket.editable && (
        <div className="lws-checkout-edit lws-noprint">
          <Button variant="secondary" size="staff" onClick={() => setAdding(true)}>
            {t(config, 'koAdd')}
          </Button>
          <Coupons config={config} ticket={ticket} onChanged={setTicket} onProblem={(text) => setNotice({ tone: 'danger', text })} />
        </div>
      )}
      {adding && (
        <AddSheet
          config={config}
          ticket={ticket}
          onClose={() => setAdding(false)}
          onChanged={(next, name) => {
            setTicket(next);
            setNotice({ tone: 'info', text: fill(t(config, 'koAdded'), name) });
          }}
        />
      )}

      <Slot name="checkout.summary" props={{ config, ticket, reload: () => void load() }} />

      {hasMoneyDetail(ticket.money) && ticket.money.notes.length > 0 && <MoneyNote config={config} money={{ ...ticket.money, lines: [], due: '0' }} />}
      {notice && <Alert tone={notice.tone} title={notice.text} />}

      {ticket.paid && (
        <p>
          <Badge tone="success">{ticket.paidOnline ? t(config, 'koPaidOnline') : fill(t(config, 'koPaidBy'), ticket.method)}</Badge>
        </p>
      )}

      {/* Add-ons decide what fits the ticket's state: credits while unpaid, a refund once paid (1.4.0). */}
      {(ticket.actions?.length ?? 0) > 0 && (
        <TicketActions
          config={config}
          actions={ticket.actions}
          onDone={() => {
            setNotice({ tone: 'info', text: t(config, 'exApplied') });
            void load();
          }}
        />
      )}

      {payable && (
        <Slot
          name="checkout.payment"
          props={{ config, ticket, reload: () => void load(), setTicket }}
          fallback={
            <div className="lws-checkout-pay lws-noprint">
              {!ticket.paid && (
                <SegmentedControl
                  label={t(config, 'koMethod')}
                  value={method}
                  onChange={(next) => setMethod(next)}
                  items={ticket.methods.map((m) => ({ id: m.id, label: m.label }))}
                />
              )}
              {!online && <Alert tone="warn" title={t(config, 'koOffline')} />}
              <Button size="staff" block disabled={busy || !online || !method} onClick={() => void pay()}>
                {ticket.paid ? t(config, 'koMarkPaid') : fill(t(config, 'koTakePayment'), ticket.dueText)}
              </Button>
            </div>
          }
        />
      )}

      {ticket.status !== 'finished' && !done && <Alert tone="warn" title={t(config, 'koNotFinished')} />}

      {(done || ticket.paid) && (
        <div className="lws-checkout-receipt lws-noprint">
          {!ticket.email && (
            <Field label={t(config, 'koEmail')}>
              <input className={cx('input')} type="email" value={email} onChange={(e) => setEmail(e.target.value)} />
            </Field>
          )}
          <Button size="staff" variant="secondary" disabled={busy || (!ticket.email && !email)} onClick={() => void receipt()}>
            {t(config, 'koEmailReceipt')}
          </Button>
          <Button size="staff" variant="secondary" onClick={() => window.print()}>
            {t(config, 'koPrintReceipt')}
          </Button>
          <Slot name="checkout.paid" props={{ config, ticket, reload: () => void load() }} />
        </div>
      )}
    </section>
  );
}

/** "Take payment" for a finished appointment, shown when the user can open the checkout screen. */
export function TakePayment({ config, id }: { config: Config; id: number }) {
  const cx = useClasses();
  if (!config.screens.some((screen) => screen.id === 'checkout')) return null;
  const href = checkoutHref(config, id);
  return (
    <a
      className={cx('btn', 'btn--primary', 'btn--staff', 'btn--block')}
      href={href}
      onClick={(e) => {
        e.preventDefault();
        window.history.pushState(null, '', href);
        window.dispatchEvent(new PopStateEvent('popstate'));
      }}
    >
      {t(config, 'koTakePay')}
    </a>
  );
}
