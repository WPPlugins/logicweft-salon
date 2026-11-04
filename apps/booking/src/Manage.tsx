import { useCallback, useEffect, useState } from 'react';
import { Alert, Button, useClasses } from '@logicweft/wc-ops-core-ui/components';
import { format, type ManageLabels, type TimeLabels } from './config';
import { change, downloadIcs, fetchManage, ManageError, type ManageKey, type ManageView } from './manageLink';
import type { Currency } from './menu';
import { formatAmount } from './money';
import { formatTime } from './slots';
import { Time, type Choice } from './Time';

/** "Thu 22 Oct, 11:30 AM" at the location. */
export function when(iso: string, locale: string, timezone: string): string {
  const date = new Intl.DateTimeFormat(locale, { weekday: 'short', day: 'numeric', month: 'short', timeZone: timezone }).format(
    new Date(iso),
  );
  return `${date}, ${formatTime(iso, locale, timezone)}`;
}

/** Add to calendar: the ICS file (Apple, Outlook) and a Google Calendar link (no API, ADR-028). */
export function CalendarButtons({ ics, googleUrl, number, labels }: { ics: string; googleUrl: string; number: string; labels: ManageLabels }) {
  const cx = useClasses();
  return (
    <div className={cx('booking__calendar')} role="group" aria-label={labels.addToCalendar}>
      <p className={cx('subtitle')}>{labels.addToCalendar}</p>
      <div className={cx('booking__actions')}>
        <Button variant="secondary" onClick={() => downloadIcs(ics, `booking-${number}.ics`)}>
          {labels.ics}
        </Button>
        <a className={cx('btn', 'btn--secondary')} href={googleUrl} target="_blank" rel="noopener noreferrer">
          {labels.google}
        </a>
      </div>
    </div>
  );
}

/**
 * The manage screen behind a signed link (plan B6): the booking, add-to-calendar, and cancel or reschedule while
 * the cancellation window is open; after it closes, a note to call the salon.
 */
export function Manage({
  restRoot,
  nonce,
  locale,
  manageKey,
  labels,
  timeLabels,
  currency,
  onBookAgain,
}: {
  restRoot: string;
  nonce: string;
  locale: string;
  manageKey: ManageKey;
  labels: ManageLabels;
  timeLabels: TimeLabels;
  currency: Currency | null;
  onBookAgain: () => void;
}) {
  const cx = useClasses();
  const [view, setView] = useState<ManageView | null>(null);
  const [failure, setFailure] = useState<ManageError | null>(null);
  const [mode, setMode] = useState<'view' | 'cancel' | 'move'>('view');
  const [choice, setChoice] = useState<Choice | null>(null);
  const [busy, setBusy] = useState(false);
  const [done, setDone] = useState('');

  const load = useCallback(
    (signal?: AbortSignal) => {
      setFailure(null);
      fetchManage(restRoot, manageKey, signal)
        .then(setView)
        .catch((error: unknown) => {
          if (error instanceof DOMException && error.name === 'AbortError') return;
          setFailure(error instanceof ManageError ? error : new ManageError('logicweft_salon_not_found', ''));
        });
    },
    [restRoot, manageKey],
  );
  useEffect(() => {
    const controller = new AbortController();
    load(controller.signal);
    return () => controller.abort();
  }, [load]);

  const run = (action: 'cancel' | 'reschedule') => {
    setBusy(true);
    setFailure(null);
    change(
      restRoot,
      nonce,
      manageKey,
      action,
      action === 'reschedule' && choice ? { start: choice.slot.start, staff: choice.staff } : {},
    )
      .then((next) => {
        setView(next);
        setMode('view');
        setChoice(null);
        setDone(action === 'cancel' ? labels.cancelled : labels.moved);
      })
      .catch((error: unknown) => {
        const refusal = error instanceof ManageError ? error : new ManageError('logicweft_salon_not_saved', '');
        setFailure(refusal);
        if (refusal.code === 'logicweft_salon_slot_taken') setChoice(null);
      })
      .finally(() => setBusy(false));
  };

  if (!view) {
    return failure ? (
      <Alert tone="danger" title={failure.message || labels.badLink} />
    ) : (
      <p className={cx('body', 'muted')}>{labels.loading}</p>
    );
  }

  const cancelled = view.status === 'cancelled';
  const closed = !view.canChange && !cancelled;
  return (
    <div className={cx('booking__manage')}>
      <p className={cx('body', 'muted')}>{format(labels.number, view.number)}</p>
      {done && <Alert tone="info" title={done} />}
      <dl className={cx('booking__recap')}>
        <dt>{labels.when}</dt>
        <dd>{when(view.start, locale, view.timezone)}</dd>
        <dt>{labels.stylist}</dt>
        <dd>{view.staff}</dd>
        <dt>{labels.services}</dt>
        <dd>{view.services.join(', ')}</dd>
        {currency && (
          <>
            <dt>{labels.total}</dt>
            <dd className={cx('tnum')}>{formatAmount(view.total, currency)}</dd>
          </>
        )}
        <dt>{labels.status}</dt>
        <dd>{labels.statuses[view.status] ?? view.status}</dd>
      </dl>
      {!cancelled && <CalendarButtons ics={view.ics} googleUrl={view.googleUrl} number={view.number} labels={labels} />}
      {failure && <Alert tone="danger" title={failure.message || labels.error} />}
      {closed && <p className={cx('body', 'muted')}>{labels.windowClosed}</p>}
      {view.canChange && mode === 'view' && (
        <>
          {view.window > 0 && (
            <p className={cx('caption', 'muted')}>{format(labels.changeUntil, when(view.deadline, locale, view.timezone))}</p>
          )}
          <div className={cx('booking__actions')}>
            <Button onClick={() => setMode('move')}>{labels.reschedule}</Button>
            <Button variant="secondary" onClick={() => setMode('cancel')}>
              {labels.cancel}
            </Button>
          </div>
        </>
      )}
      {view.canChange && mode === 'cancel' && (
        <div className={cx('booking__confirm-cancel')} role="group" aria-label={labels.cancelQuestion}>
          <p className={cx('body')}>{labels.cancelQuestion}</p>
          <div className={cx('booking__actions')}>
            <Button variant="danger" disabled={busy} onClick={() => run('cancel')}>
              {busy ? labels.saving : labels.cancelConfirm}
            </Button>
            <Button variant="secondary" disabled={busy} onClick={() => setMode('view')}>
              {labels.keep}
            </Button>
          </div>
        </div>
      )}
      {view.canChange && mode === 'move' && (
        <div className={cx('booking__move')}>
          <h3 className={cx('subtitle')}>{labels.pickNew}</h3>
          <Time
            restRoot={restRoot}
            locale={locale}
            labels={timeLabels}
            basket={view.basket}
            choice={choice}
            onChoice={setChoice}
          />
          <div className={cx('booking__actions')}>
            <Button disabled={busy || !choice} onClick={() => run('reschedule')}>
              {busy ? labels.saving : choice ? labels.moveConfirm : timeLabels.pickTime}
            </Button>
            <Button variant="secondary" disabled={busy} onClick={() => setMode('view')}>
              {labels.keep}
            </Button>
          </div>
        </div>
      )}
      {cancelled && (
        <Button variant="secondary" onClick={onBookAgain}>
          {labels.bookAgain}
        </Button>
      )}
    </div>
  );
}
