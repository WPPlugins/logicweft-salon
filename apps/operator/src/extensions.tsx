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
