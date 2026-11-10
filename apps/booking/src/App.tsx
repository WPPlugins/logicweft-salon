import { useCallback, useEffect, useState } from 'react';
import { Button, CartBar, UiPrefix, useClasses } from '@logicweft/wc-ops-core-ui/components';
import { format, parseQuery, type MountConfig, type PageConfig, type ServiceLabels } from './config';
import { basketTotals, fetchMenu, type BasketLine, type Menu } from './menu';
import { formatMoney, toMinor } from './money';
import { Services } from './Services';
import type { Booked } from './book';
import { Confirm, Done } from './Confirm';
import { Time, type Choice } from './Time';
import { Manage } from './Manage';
import { parseFragment, parseRebook, type ManageKey } from './manageLink';
import { mergeOptions, type Options } from './addons/registry';

/**
 * The booking widget's frame (plan B1): three-step header and the step body. B2–B4 fill the steps (services,
 * stylist and time, confirm); the layout switches between phone and desktop by the container's width, not the
 * viewport's, so it also works in a theme sidebar (styles.css).
 */
export function App({ page, mount }: { page: PageConfig; mount: MountConfig }) {
  return (
    <UiPrefix value="lws">
      <Booking page={page} mount={mount} />
    </UiPrefix>
  );
}

function Booking({ page, mount }: { page: PageConfig; mount: MountConfig }) {
  const cx = useClasses();
  const [step, setStep] = useState(0);
  const [menu, setMenu] = useState<Menu | null>(null);
  const [failed, setFailed] = useState(false);
  const [category, setCategory] = useState(mount.category);
  const [basket, setBasket] = useState<BasketLine[]>([]);
  const [choice, setChoice] = useState<Choice | null>(null);
  // An add-on's choices for this booking (ADR-070 §7), sent with the search and the booking.
  const [addonOptions, setAddonOptions] = useState<Options>({});
  const changeOptions = useCallback((change: Options) => setAddonOptions((current) => mergeOptions(current, change)), []);
  const [booked, setBooked] = useState<{ booked: Booked; name: string; timezone: string } | null>(null);
  const [query] = useState(() => parseQuery(window.location.search));
  const [rebookStaff, setRebookStaff] = useState(query.staff);
  const [manageKey, setManageKey] = useState<ManageKey | null>(() => parseFragment(window.location.hash));
  const { labels } = page;
  const last = labels.steps.length - 1;

  const load = useCallback(
    (signal?: AbortSignal) => {
      setFailed(false);
      fetchMenu(page.restRoot, mount.category, signal)
        .then((data) => {
          setMenu(data);
          // A rebooking from My Account: the last visit's services and stylist, straight to the time step.
          const rebook = parseRebook(window.location.hash);
          const known = rebook?.basket.filter((line) => data.services.some((s) => s.id === line.service)) ?? [];
          if (rebook && known.length) {
            window.history.replaceState(null, '', window.location.pathname + window.location.search);
            setBasket(known);
            setRebookStaff(rebook.staff);
            setStep(1);
            return;
          }
          const start = mount.service || query.service;
          if (start && data.services.some((s) => s.id === start)) {
            const service = data.services.find((s) => s.id === start);
            setBasket([{ service: start, variant: service?.variants[0]?.id ?? 0, addons: [] }]);
          }
        })
        .catch((error: unknown) => {
          if (!(error instanceof DOMException && error.name === 'AbortError')) setFailed(true);
        });
    },
    [page.restRoot, mount.category, mount.service, query.service],
  );
  useEffect(() => {
    const controller = new AbortController();
    load(controller.signal);
    return () => controller.abort();
  }, [load]);

  // A manage link opened on this page, or followed from the booked screen (same page, new fragment).
  useEffect(() => {
    const read = () => setManageKey(parseFragment(window.location.hash));
    window.addEventListener('hashchange', read);
    return () => window.removeEventListener('hashchange', read);
  }, []);

  const s = labels.services;
  if (manageKey) {
    return (
      <div className={cx('booking__frame', 'booking__frame--manage')}>
        <section className={cx('booking__body')} aria-labelledby="lws-booking-heading">
          <h2 id="lws-booking-heading" className={cx('title')}>
            {labels.manage.heading}
          </h2>
          <Manage
            restRoot={page.restRoot}
            nonce={page.restNonce}
            locale={page.locale}
            manageKey={manageKey}
            labels={labels.manage}
            timeLabels={labels.time}
            currency={menu?.currency ?? null}
            onBookAgain={() => {
              window.history.replaceState(null, '', window.location.pathname + window.location.search);
              setManageKey(null);
              setBooked(null);
              setBasket([]);
              setAddonOptions({});
              setChoice(null);
              setStep(0);
            }}
          />
        </section>
      </div>
    );
  }
  const totals = menu ? basketTotals(basket, menu, (a) => toMinor(a, menu.currency.decimals)) : null;

  return (
    <div className={cx('booking__frame')} data-service={mount.service || undefined}>
      {(page.coverUrl || page.logoUrl) && (
        <div className={cx('booking__brand')}>
          {page.coverUrl && <img className={cx('booking__cover')} src={page.coverUrl} alt="" />}
          {page.logoUrl && <img className={cx('booking__logo')} src={page.logoUrl} alt={page.salonName ?? ''} />}
        </div>
      )}
      <header className={cx('booking__header')}>
        <p className={cx('caption', 'muted')}>{format(labels.stepOf, step + 1, labels.steps.length)}</p>
        <ol className={cx('booking__steps')}>
          {labels.steps.map((name, i) => (
            <li
              key={name}
              className={cx('booking__step', i === step && 'booking__step--current', i < step && 'booking__step--done')}
              aria-current={i === step ? 'step' : undefined}
            >
              {name}
            </li>
          ))}
        </ol>
      </header>
      <section className={cx('booking__body')} aria-labelledby="lws-booking-heading">
        <h2 id="lws-booking-heading" className={cx('title')}>
          {booked ? format(labels.confirm.booked, booked.name) : labels.stepHeadings[step]}
        </h2>
        {step === 0 && failed && (
          <div className={cx('booking__state')} role="alert">
            <p className={cx('body')}>{s.loadError}</p>
            <Button variant="secondary" onClick={() => load()}>
              {s.retry}
            </Button>
          </div>
        )}
        {step === 0 && !failed && !menu && <p className={cx('body', 'muted')}>{labels.loading}</p>}
        {step === 0 && menu && menu.services.length === 0 && <p className={cx('body', 'muted')}>{s.noServices}</p>}
        {step === 0 && menu && menu.services.length > 0 && (
          <Services
            menu={menu}
            labels={s}
            category={category}
            onCategory={setCategory}
            basket={basket}
            onBasket={(next) => {
              setBasket(next);
              setChoice(null);
              setAddonOptions({});
            }}
          />
        )}
        {step === 1 && (
          <Time
            restRoot={page.restRoot}
            locale={page.locale}
            labels={labels.time}
            basket={basket}
            choice={choice}
            onChoice={setChoice}
            initialStaff={rebookStaff}
            addonOptions={addonOptions}
            setAddonOptions={changeOptions}
          />
        )}
        {step === 2 && menu && totals && choice && !booked && (
          <Confirm
            restRoot={page.restRoot}
            storeApi={page.storeApi}
            nonce={page.nonce}
            quoteNonce={page.signedIn ? page.restNonce : ''}
            locale={page.locale}
            payments={page.payments ?? ['salon']}
            payable={totals.minor > 0}
            labels={labels.confirm}
            menu={menu}
            basket={basket}
            choice={choice}
            total={formatMoney(totals.minor, menu.currency)}
            totalMinor={totals.minor}
            onBooked={(result, name) => {
              setBooked({ booked: result, name, timezone: choice.timezone });
              // Prepay goes straight to the WooCommerce pay page; the booked screen keeps a link if it does not.
              if (result.payUrl) window.location.assign(result.payUrl);
            }}
            onTaken={() => {
              setChoice(null);
              setStep(1);
            }}
            addonOptions={addonOptions}
            setAddonOptions={changeOptions}
          />
        )}
        {step === 2 && menu && booked && (
          <Done
            booked={booked.booked}
            locale={page.locale}
            timezone={booked.timezone}
            labels={labels.confirm}
            manage={labels.manage}
            menu={menu}
            onAgain={() => {
              setBooked(null);
              setBasket([]);
              setAddonOptions({});
              setChoice(null);
              setStep(0);
            }}
          />
        )}
      </section>
      <aside className={cx('booking__summary')}>
        {step === 0 && menu && totals && basket.length > 0 && (
          <CartBar
            count={basket.length}
            total={formatMoney(totals.minor, menu.currency)}
            label={s.chooseTime}
            ariaLabel={format(s.chooseTimeAria, basket.length, formatMoney(totals.minor, menu.currency))}
            note={basketNote(s, basket.length, totals.addons, totals.minutes)}
            onClick={() => setStep(1)}
          />
        )}
        {step >= 1 && !booked && menu && totals && (
          <dl className={cx('booking__total')}>
            <dt>{labels.time.total}</dt>
            <dd className={cx('tnum')}>{formatMoney(totals.minor, menu.currency)}</dd>
          </dl>
        )}
        {step > 0 && !booked && (
          <Button variant="secondary" onClick={() => setStep(step - 1)}>
            {labels.back}
          </Button>
        )}
        {step > 0 && step < last && (
          <Button block disabled={step === 1 && !choice} onClick={() => setStep(step + 1)}>
            {step === 1 && !choice ? labels.time.pickTime : labels.next}
          </Button>
        )}
      </aside>
    </div>
  );
}

/** "2 services · 1 add-on · Approx. 2 h 30 min". */
export function basketNote(s: ServiceLabels, services: number, addons: number, minutes: number): string {
  const parts = [format(services === 1 ? s.serviceCount : s.servicesCount, services)];
  if (addons > 0) parts.push(format(addons === 1 ? s.addonCount : s.addonsCount, addons));
  parts.push(
    minutes >= 60 ? format(s.approxHours, Math.floor(minutes / 60), minutes % 60) : format(s.approxMinutes, minutes),
  );
  return parts.join(' · ');
}
