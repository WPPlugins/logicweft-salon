import { useState } from 'react';
import { Alert, Badge, Button, Field, Sheet, useClasses, type Tone } from '@logicweft/wc-ops-core-ui/components';
import { api } from './api';
import { t, type Config } from './config';

/**
 * Renderers for the data add-ons describe through the plugin's extension hooks (ADR-056). The server has already
 * cleaned it (Extensions\ExtensionData): money comes as decimal strings with display text, words as plain text,
 * and each action names a versioned REST route of the site. Nothing here knows which add-on sent it.
 */

export interface MoneyLine {
  label: string;
  amount: string;
  amountText: string;
}

/** `money` on cards, tickets and the calendar: Payment::summary(). */
export interface Money {
  paid: string;
  paidText: string;
  due: string;
  dueText: string;
  lines: MoneyLine[];
  notes: string[];
  payUrl: string;
}

/** `extra` on Today cards. */
export interface ExtraAction {
  id: string;
  label: string;
  path: string;
  confirm: string;
  reason: boolean;
  tone: 'info' | 'success' | 'warning' | 'danger';
}

/** What a ticket action asks for before it posts. */
export interface ActionInput {
  type: 'none' | 'code' | 'amount';
  label: string;
  hint: string;
  max: string;
  maxText: string;
  /** A code's keyboard: 'numeric' (the default) or 'text' when it has letters (a gift card). */
  mode?: 'numeric' | 'text';
}

/** `actions` on a checkout ticket. */
export interface TicketAction {
  id: string;
  label: string;
  path: string;
  confirm: string;
  tone: 'info' | 'success' | 'warning' | 'danger';
  input: ActionInput;
}

/** `balances` on a client card. */
export interface Balance {
  id: string;
  label: string;
  value: string;
  note: string;
  tone: 'info' | 'success' | 'warning' | 'danger';
}

/** `flags` on clients. */
export interface Flag {
  id: string;
  label: string;
  tone: 'info' | 'success' | 'warning' | 'danger';
}

/** `sections` in the day close. */
export interface DaySection {
  id: string;
  label: string;
  rows: MoneyLine[];
  note: string;
}

const TONES: Record<Flag['tone'], Tone> = { info: 'info-soft', success: 'success-soft', warning: 'warn', danger: 'danger' };

/** Whether an add-on described anything beyond the order's own paid or due. */
export function hasMoneyDetail(money: Money | null | undefined): money is Money {
  return !!money && (money.lines.length > 0 || money.notes.length > 0);
}

export function Flags({ flags }: { flags: Flag[] | undefined }) {
  if (!flags || flags.length === 0) return null;
  return (
    <p className="lws-ext-flags">
      {flags.map((flag) => (
        <Badge key={flag.id} tone={TONES[flag.tone] ?? 'info-soft'}>
          {flag.label}
        </Badge>
      ))}
    </p>
  );
}

/** One muted line on a card: "Deposit paid $15 · Due $45", then the notes. */
export function MoneyNote({ config, money }: { config: Config; money: Money | null | undefined }) {
  if (!hasMoneyDetail(money)) return null;
  const parts = money.lines.map((line) => `${line.label} ${line.amountText}`);
  if (/[1-9]/.test(money.due)) parts.push(`${t(config, 'exDue')} ${money.dueText}`);
  return (
    <div className="lws-ext-money">
      {parts.length > 0 && <p className="lws-muted">{parts.join(' · ')}</p>}
      {money.notes.map((note) => (
        <p key={note} className="lws-muted">
          {note}
        </p>
      ))}
    </div>
  );
}

/** Buttons for an add-on's actions; each asks first (and for a reason when it must) in a sheet. */
export function ExtraActions({ config, actions, onDone }: { config: Config; actions: ExtraAction[] | undefined; onDone: () => void }) {
  const [open, setOpen] = useState<ExtraAction | null>(null);
  if (!actions || actions.length === 0) return null;
  return (
    <div className="lws-today-actions lws-ext-actions">
      {actions.map((action) => (
        <Button key={action.id} size="staff" block variant={action.tone === 'danger' ? 'danger' : 'secondary'} onClick={() => setOpen(action)}>
          {action.label}
        </Button>
      ))}
      {open && (
        <ActionSheet
          config={config}
          action={open}
          onClose={() => setOpen(null)}
          onDone={() => {
            setOpen(null);
            onDone();
          }}
        />
      )}
    </div>
  );
}

export function ActionSheet({ config, action, onClose, onDone }: { config: Config; action: ExtraAction; onClose: () => void; onDone: () => void }) {
  const cx = useClasses();
  const [reason, setReason] = useState('');
  const [problem, setProblem] = useState<{ field: 'reason' | 'form'; text: string } | null>(null);
  const [saving, setSaving] = useState(false);

  const send = async () => {
    if (action.reason && reason.trim() === '') return setProblem({ field: 'reason', text: t(config, 'exNeedReason') });
    setSaving(true);
    setProblem(null);
    try {
      await api(config, action.path, { method: 'POST', body: action.reason ? { reason: reason.trim() } : {} });
      onDone();
    } catch (e) {
      setProblem({ field: 'form', text: `${t(config, 'exFailed')}: ${e instanceof Error ? e.message : String(e)}` });
    } finally {
      setSaving(false);
    }
  };

  return (
    <Sheet
      open
      title={action.label}
      closeLabel={t(config, 'calClose')}
      onClose={onClose}
      footer={
        <>
          <Button variant="ghost" size="staff" onClick={onClose}>
            {t(config, 'calCancel')}
          </Button>
          <Button size="staff" variant={action.tone === 'danger' ? 'danger' : 'primary'} disabled={saving} onClick={() => void send()}>
            {action.label}
          </Button>
        </>
      }
    >
      {problem?.field === 'form' && <Alert tone="danger" title={problem.text} />}
      {action.confirm && <p className={cx('body')}>{action.confirm}</p>}
      {action.reason && (
        <Field label={t(config, 'exReason')} hint={t(config, 'exReasonHint')} error={problem?.field === 'reason' ? problem.text : undefined} required>
          <textarea className={cx('input')} rows={3} maxLength={500} value={reason} onChange={(e) => setReason(e.target.value)} />
        </Field>
      )}
    </Sheet>
  );
}

/** An add-on's day-close sections: a heading, money rows and a note. */
export function DaySections({ sections }: { sections: DaySection[] | undefined }) {
  if (!sections || sections.length === 0) return null;
  return (
    <>
      {sections.map((section) => (
        <section key={section.id} className="lws-ext-section" aria-labelledby={`lws-ext-${section.id}`}>
          <h2 id={`lws-ext-${section.id}`} className="lws-dayclose-sub">
            {section.label}
          </h2>
          {section.rows.length > 0 && (
            <table className="lws-checkout-lines">
              <tbody>
                {section.rows.map((row, i) => (
                  <tr key={i}>
                    <td>{row.label}</td>
                    <td className="lws-checkout-num">{row.amountText}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
          {section.note && <p className="lws-muted">{section.note}</p>}
        </section>
      ))}
    </>
  );
}

/** Minor units of a decimal string (two decimals are enough to compare against a maximum), or null. */
function cents(amount: string): number | null {
  const m = /^(\d+)(?:\.(\d{1,4}))?$/.exec(amount.trim());
  if (!m) return null;
  return Number(m[1]) * 10000 + Number(((m[2] ?? '') + '0000').slice(0, 4));
}

/** Whether a route's answer names another action to open next (send a code, then ask for it). */
function nextAction(answer: unknown): TicketAction | null {
  const next = (answer as { next?: Partial<TicketAction> } | null)?.next;
  if (!next || typeof next.id !== 'string' || typeof next.label !== 'string' || typeof next.path !== 'string') return null;
  if (!/^[a-z0-9-]+\/v\d+(\/[A-Za-z0-9_-]+)+$/.test(next.path)) return null;
  const input = next.input;
  return {
    id: next.id,
    label: next.label,
    path: next.path,
    confirm: typeof next.confirm === 'string' ? next.confirm : '',
    tone: next.tone ?? 'info',
    input: {
      type: input?.type === 'code' || input?.type === 'amount' ? input.type : 'none',
      label: input?.label ?? '',
      hint: input?.hint ?? '',
      max: input?.max ?? '',
      maxText: input?.maxText ?? '',
      mode: input?.mode === 'text' ? 'text' : 'numeric',
    },
  };
}

/** An add-on's actions on a checkout ticket; each opens a sheet that may ask for a code or an amount. */
export function TicketActions({ config, actions, onDone }: { config: Config; actions: TicketAction[] | undefined; onDone: () => void }) {
  const [open, setOpen] = useState<TicketAction | null>(null);
  if (!actions || actions.length === 0) return null;
  return (
    <div className="lws-ext-ticket lws-noprint" aria-label={t(config, 'exApply')} role="group">
      {actions.map((action) => (
        <Button key={action.id} size="staff" block variant={action.tone === 'danger' ? 'danger' : 'secondary'} onClick={() => setOpen(action)}>
          {action.label}
        </Button>
      ))}
      {open && (
        <TicketActionSheet
          key={open.id + open.path}
          config={config}
          action={open}
          onClose={() => setOpen(null)}
          onNext={(next) => setOpen(next)}
          onDone={() => {
            setOpen(null);
            onDone();
          }}
        />
      )}
    </div>
  );
}

export function TicketActionSheet({
  config,
  action,
  onClose,
  onNext,
  onDone,
}: {
  config: Config;
  action: TicketAction;
  onClose: () => void;
  onNext: (next: TicketAction) => void;
  onDone: () => void;
}) {
  const cx = useClasses();
  const [value, setValue] = useState('');
  const [problem, setProblem] = useState<{ field: 'input' | 'form'; text: string } | null>(null);
  const [saving, setSaving] = useState(false);
  const { type } = action.input;

  const check = (): string | null => {
    if (type === 'code' && value.trim() === '') return t(config, 'exNeedCode');
    if (type === 'amount') {
      const amount = cents(value);
      if (amount === null || amount <= 0) return t(config, 'exNeedAmount');
      const max = action.input.max === '' ? null : cents(action.input.max);
      if (max !== null && amount > max) return t(config, 'exTooMuch').replace('%s', action.input.maxText);
    }
    return null;
  };

  const send = async () => {
    const wrong = check();
    if (wrong) return setProblem({ field: 'input', text: wrong });
    setSaving(true);
    setProblem(null);
    try {
      const body = type === 'code' ? { code: value.trim() } : type === 'amount' ? { amount: value.trim() } : {};
      const answer = await api<unknown>(config, action.path, { method: 'POST', body });
      const next = nextAction(answer);
      if (next) onNext(next);
      else onDone();
    } catch (e) {
      setProblem({ field: 'form', text: `${t(config, 'exFailed')}: ${e instanceof Error ? e.message : String(e)}` });
    } finally {
      setSaving(false);
    }
  };

  const label = action.input.label || t(config, type === 'code' ? 'exCode' : 'exAmount');
  const hint = [action.input.hint, type === 'amount' && action.input.maxText ? t(config, 'exUpTo').replace('%s', action.input.maxText) : '']
    .filter(Boolean)
    .join(' ');

  return (
    <Sheet
      open
      title={action.label}
      closeLabel={t(config, 'calClose')}
      onClose={onClose}
      footer={
        <>
          <Button variant="ghost" size="staff" onClick={onClose}>
            {t(config, 'calCancel')}
          </Button>
          <Button size="staff" variant={action.tone === 'danger' ? 'danger' : 'primary'} disabled={saving} onClick={() => void send()}>
            {action.label}
          </Button>
        </>
      }
    >
      {problem?.field === 'form' && <Alert tone="danger" title={problem.text} />}
      {action.confirm && <p className={cx('body')}>{action.confirm}</p>}
      {type !== 'none' && (
        <Field label={label} hint={hint || undefined} error={problem?.field === 'input' ? problem.text : undefined} required>
          <input
            className={cx('input')}
            inputMode={type === 'code' ? (action.input.mode === 'text' ? 'text' : 'numeric') : 'decimal'}
            autoCapitalize={type === 'code' && action.input.mode === 'text' ? 'characters' : undefined}
            autoComplete={type === 'code' ? 'one-time-code' : 'off'}
            maxLength={type === 'code' ? 32 : 16}
            value={value}
            onChange={(e) => setValue(e.target.value)}
          />
        </Field>
      )}
    </Sheet>
  );
}

/** An add-on's balances on the client card: package credits, a membership, a gift card, points. */
export function Balances({ config, balances }: { config: Config; balances: Balance[] | undefined }) {
  if (!balances || balances.length === 0) return null;
  return (
    <section className="lws-client-panel lws-ext-balances" aria-labelledby="lws-client-balances">
      <h2 id="lws-client-balances" className="lws-client-h">
        {t(config, 'exBalances')}
      </h2>
      <dl className="lws-client-dl">
        {balances.map((row) => (
          <div key={row.id} className="lws-client-dl-row">
            <dt>{row.label}</dt>
            <dd>
              {row.tone === 'info' ? row.value : <Badge tone={TONES[row.tone] ?? 'info-soft'}>{row.value}</Badge>}
              {row.note && <span className="lws-muted lws-ext-note">{row.note}</span>}
            </dd>
          </div>
        ))}
      </dl>
    </section>
  );
}
