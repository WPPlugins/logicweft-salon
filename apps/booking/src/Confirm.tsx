import { useEffect, useState, type FormEvent } from 'react';
import { Alert, Button, Field, useClasses } from '@logicweft/wc-ops-core-ui/components';
import { book, BookingError, fieldOf, type Booked, type Guest } from './book';
import { format, type ConfirmLabels, type ManageLabels, type PaymentMethod } from './config';
import { CalendarButtons, NextSessionNote } from './Manage';
import type { BasketLine, Menu } from './menu';
import { formatAmount, toMinor } from './money';
import { fetchQuote, mustChoose, OWN, type PayOption } from './quote';
import { formatTime } from './slots';
import type { Choice } from './Time';
import type { Options } from './addons/registry';
import { Slot } from './addons/Slot';


/**
 * Step 3 (plan B4): what is being booked, the guest's phone, name and optional email, notes and the policy, then
 * the booking through the Store API. A refusal lands on its field; a taken time sends the client back to step 2.
 */
export function Confirm({
  restRoot,
  storeApi,
  nonce,
  quoteNonce = '',
  locale,
  payments,
  payable,
  labels,
  menu,
  basket,
  choice,
  total,
  totalMinor = -1,
  onBooked,
  onTaken,
  addonOptions = {},
  setAddonOptions = () => undefined,
}: {
  restRoot: string;
  storeApi: string;
  nonce: string;
  /** The REST nonce, sent with the quote when the visitor is signed in ('' otherwise). */
  quoteNonce?: string;
  locale: string;
  payments: PaymentMethod[];
  payable: boolean;
  labels: ConfirmLabels;
  menu: Menu;
  basket: BasketLine[];
  choice: Choice;
  total: string;
  /** The basket's total in minor units, to tell when the quote's differs. */
  totalMinor?: number;
  onBooked: (booked: Booked, name: string) => void;
  onTaken: () => void;
  /** An add-on's choices for this booking (ADR-070 §7). */
  addonOptions?: Options;
  setAddonOptions?: (change: Options) => void;
}) {
  const cx = useClasses();
  const [guest, setGuest] = useState<Guest>({ name: '', phone: '', email: '', notes: '', policy: false, payment: payments[0] ?? 'salon' });
  const [errors, setErrors] = useState<Partial<Record<keyof Guest, string>>>({});
  const [failure, setFailure] = useState<{ code: string; message: string } | null>(null);
  const [busy, setBusy] = useState(false);
  // The payment options with amounts (ADR-056); until they arrive, or if they cannot, the salon's own methods.
  const [options, setOptions] = useState<PayOption[] | null>(null);
  const [policy, setPolicy] = useState<string[]>(labels.policyText);
  // The quote's total when an add-on's options change it (a party of three); else the basket's own.
  const [quoted, setQuoted] = useState<string | null>(null);
  const optionsKey = JSON.stringify(addonOptions);

  useEffect(() => {
    const controller = new AbortController();
    fetchQuote(restRoot, basket, choice.staff, choice.slot.start, controller.signal, quoteNonce, JSON.parse(optionsKey) as Options)
      .then((quote) => {
        setQuoted(typeof quote.subtotal === 'string' && toMinor(quote.subtotal, menu.currency.decimals) !== totalMinor ? quote.subtotalText : null);
        if (!Array.isArray(quote.options) || quote.options.length === 0) return;
        setOptions(quote.options);
        setPolicy(quote.policy);
        setGuest((g) => (quote.options.some((o) => o.id === g.payment) ? g : { ...g, payment: quote.options[0]?.id ?? g.payment }));
      })
      .catch(() => undefined);
    return () => controller.abort();
    // The basket by value, not by reference.
  }, [restRoot, quoteNonce, JSON.stringify(basket), choice.staff, choice.slot.start, optionsKey]);

  const offered: PayOption[] =
    options ??
    payments.map((id) => ({ id, label: '', amount: '0', amountText: '', balance: '0', balanceText: '', notes: [] }));
  const chosen = offered.find((o) => o.id === guest.payment);
  const paysNow = guest.payment === 'online' || (!!chosen && !OWN.includes(chosen.id) && /[1-9]/.test(chosen.amount));

  const set = <K extends keyof Guest>(key: K, value: Guest[K]) => {
    setGuest((g) => ({ ...g, [key]: value }));
    setErrors((e) => ({ ...e, [key]: undefined }));
  };

  const submit = (event: FormEvent) => {
    event.preventDefault();
    const missing: Partial<Record<keyof Guest, string>> = {};
    if (!guest.name.trim()) missing.name = labels.required;
    if (!guest.phone.trim()) missing.phone = labels.required;
    if (!guest.policy) missing.policy = labels.accept;
    setErrors(missing);
    setFailure(null);
    if (Object.keys(missing).length > 0) return;
    setBusy(true);
    book(storeApi, nonce, basket, choice.staff, choice.slot.start, guest, locale, addonOptions)
      .then((booked) => onBooked(booked, guest.name.trim()))
      .catch((error: unknown) => {
        const code = error instanceof BookingError ? error.code : 'logicweft_salon_not_saved';
        const message = error instanceof BookingError && error.message ? error.message : labels.error;
        const field = fieldOf(code);
        if (field) setErrors({ [field]: message });
        else setFailure({ code, message: code === 'logicweft_salon_slot_taken' ? labels.taken : message });
      })
      .finally(() => setBusy(false));
  };

  const when = `${new Intl.DateTimeFormat(locale, { weekday: 'short', day: 'numeric', month: 'short', timeZone: choice.timezone }).format(
    new Date(choice.slot.start),
  )}, ${formatTime(choice.slot.start, locale, choice.timezone)}`;
  const names = basket.map((line) => menu.services.find((s) => s.id === line.service)?.name ?? '');

  return (
    <form className={cx('booking__confirm')} onSubmit={submit} noValidate>
      <dl className={cx('booking__recap')}>
        <dt>{labels.when}</dt>
        <dd>{when}</dd>
        <dt>{labels.stylist}</dt>
        <dd>{choice.staff > 0 ? choice.staffName : labels.anyone}</dd>
        <dt>{labels.services}</dt>
        <dd>{names.join(', ')}</dd>
        <dt>{labels.total}</dt>
        <dd className={cx('tnum')}>{quoted ?? total}</dd>
      </dl>
      <Slot name="confirm.summary" props={{ basket, choice, options: addonOptions, setOptions: setAddonOptions, locale }} />
      <fieldset className={cx('booking__details')}>
        <legend className={cx('subtitle')}>{labels.details}</legend>
        <Field label={labels.phone} hint={labels.phoneHint} error={errors.phone} required>
          <input
            className={cx('input')}
            type="tel"
            autoComplete="tel"
            inputMode="tel"
            maxLength={30}
            value={guest.phone}
            onChange={(e) => set('phone', e.target.value)}
          />
        </Field>
        <Field label={labels.name} error={errors.name} required>
          <input
            className={cx('input')}
            type="text"
            autoComplete="name"
            maxLength={100}
            value={guest.name}
            onChange={(e) => set('name', e.target.value)}
          />
        </Field>
        <Field label={labels.email} hint={labels.emailHint} error={errors.email}>
          <input
            className={cx('input')}
            type="email"
            autoComplete="email"
            maxLength={254}
            value={guest.email}
            onChange={(e) => set('email', e.target.value)}
          />
        </Field>
        <Field label={labels.notes} hint={labels.notesHint} error={errors.notes}>
          <textarea
            className={cx('input')}
            rows={3}
            maxLength={500}
            value={guest.notes}
            onChange={(e) => set('notes', e.target.value)}
          />
        </Field>
      </fieldset>
      {payable && mustChoose(offered) && (
        <fieldset className={cx('booking__payment')}>
          <legend className={cx('subtitle')}>{labels.payment}</legend>
          {offered.map((option) => (
            <label key={option.id} className={cx('booking__pay')}>
              <input
                type="radio"
                name="lws-booking-payment"
                value={option.id}
                checked={guest.payment === option.id}
                onChange={() => set('payment', option.id)}
              />
              <span>
                <span className={cx('body')}>
                  {option.id === 'online' ? labels.payOnline : option.id === 'salon' ? labels.paySalon : option.label}
                </span>
                <span className={cx('caption', 'muted')}>
                  {option.id === 'online'
                    ? labels.payOnlineHint
                    : option.id === 'salon'
                      ? labels.paySalonHint
                      : format(labels.payNowLater, option.amountText, option.balanceText)}
                </span>
                {option.notes.map((note) => (
                  <span key={note} className={cx('caption', 'muted')}>
                    {note}
                  </span>
                ))}
              </span>
            </label>
          ))}
        </fieldset>
      )}
      <fieldset className={cx('booking__policy')}>
        <legend className={cx('subtitle')}>{labels.policy}</legend>
        {policy.map((line) => (
          <p key={line} className={cx('body', 'muted')}>
            {line}
          </p>
        ))}
        <label className={cx('booking__accept')}>
          <input
            type="checkbox"
            checked={guest.policy}
            aria-invalid={errors.policy ? true : undefined}
            aria-describedby={errors.policy ? 'lws-booking-policy-error' : undefined}
            onChange={(e) => set('policy', e.target.checked)}
          />
          <span>{labels.accept}</span>
        </label>
        {errors.policy && (
          <span id="lws-booking-policy-error" className={cx('field__error')} role="alert">
            {errors.policy}
          </span>
        )}
      </fieldset>
      {failure && (
        <Alert
          tone="danger"
          title={failure.message}
          actions={
            failure.code === 'logicweft_salon_slot_taken' ? (
              <Button variant="secondary" onClick={onTaken}>
                {labels.chooseAgain}
              </Button>
            ) : undefined
          }
        />
      )}
      <Button type="submit" block disabled={busy}>
        {busy ? labels.booking : payable && paysNow ? labels.bookAndPay : labels.book}
      </Button>
    </form>
  );
}

/** The booked screen (the step heading greets the client): when, who, what, and the booking number. */
export function Done({
  booked,
  locale,
  timezone,
  labels,
  manage,
  menu,
  onAgain,
}: {
  booked: Booked;
  locale: string;
  timezone: string;
  labels: ConfirmLabels;
  manage: ManageLabels;
  menu: Menu;
  onAgain: () => void;
}) {
  const cx = useClasses();
  const date = new Intl.DateTimeFormat(locale, { weekday: 'short', day: 'numeric', month: 'short', timeZone: timezone }).format(
    new Date(booked.start),
  );
  return (
    <div className={cx('booking__done')} role="status">
      <p className={cx('body', 'muted')}>{format(labels.number, booked.number)}</p>
      <dl className={cx('booking__recap')}>
        <dt>{labels.when}</dt>
        <dd>{`${date}, ${formatTime(booked.start, locale, timezone)}`}</dd>
        <dt>{labels.stylist}</dt>
        <dd>{booked.staff}</dd>
        <dt>{labels.services}</dt>
        <dd>{booked.services.join(', ')}</dd>
        <dt>{labels.total}</dt>
        <dd className={cx('tnum')}>{formatAmount(booked.total, menu.currency)}</dd>
      </dl>
      {booked.payUrl ? (
        <>
          <p className={cx('body', 'muted')}>{labels.payPending}</p>
          <a className={cx('btn', 'btn--primary', 'btn--block')} href={booked.payUrl}>
            {labels.toPayment}
          </a>
        </>
      ) : (
        <p className={cx('body', 'muted')}>{`${labels.paidAtSalon} ${labels.bookedNote}`}</p>
      )}
      {booked.ics && <CalendarButtons ics={booked.ics} googleUrl={booked.googleUrl} number={booked.number} labels={manage} />}
      {labels.policyText.slice(1).map((line) => (
        <p key={line} className={cx('caption', 'muted')}>
          {line}
        </p>
      ))}
      <NextSessionNote next={booked.next} label={labels.bookNext} />
      {booked.manageUrl && (
        <a className={cx('body')} href={booked.manageUrl}>
          {manage.manage}
        </a>
      )}
      <Button variant="secondary" onClick={onAgain}>
        {labels.bookAnother}
      </Button>
    </div>
  );
}

