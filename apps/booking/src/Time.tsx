import { useCallback, useEffect, useState } from 'react';
import { Button, useClasses } from '@logicweft/wc-ops-core-ui/components';
import { format, type TimeLabels } from './config';
import type { BasketLine } from './menu';
import { addDays, fetchSlots, formatDate, formatTime, initials, type Slot, type Slots, WEEK } from './slots';
import type { Options } from './addons/registry';
import { Slot as AddonSlot } from './addons/Slot';

/** The client's pick in step 2: a slot and the stylist it shows for. */
export interface Choice {
  slot: Slot;
  date: string;
  staffName: string;
  /** The stylist asked for, 0 for anyone. */
  staff: number;
  /** The location's IANA zone, for showing the time. */
  timezone: string;
  /** An add-on's data from its own search (ADR-070), for its confirm-step slot. */
  extra?: Slots['extra'];
}

/**
 * Step 2 (plan B3, design Booking · Stylist and time): stylist picker, a week strip, the day's slot grid from
 * `GET logicweft-salon/v1/public/slots`, and when the client leaves (with the processing note when a service has a gap).
 */
export function Time({
  restRoot,
  locale,
  labels,
  basket,
  choice,
  onChoice,
  initialStaff = 0,
  addonOptions = {},
  setAddonOptions = () => undefined,
}: {
  restRoot: string;
  locale: string;
  labels: TimeLabels;
  basket: BasketLine[];
  choice: Choice | null;
  onChoice: (choice: Choice | null) => void;
  /** Stylist picked up front (a rebooking); 0 for anyone. */
  initialStaff?: number;
  /** An add-on's choices, sent with the search (ADR-070 §7). */
  addonOptions?: Options;
  setAddonOptions?: (change: Options) => void;
}) {
  const cx = useClasses();
  const [staff, setStaff] = useState(initialStaff);
  const [from, setFrom] = useState('');
  const [day, setDay] = useState('');
  const [data, setData] = useState<Slots | null>(null);
  const [failed, setFailed] = useState(false);
  const optionsKey = JSON.stringify(addonOptions);
  // A choice made before the options changed may no longer be offered.
  const changeOptions = (change: Options) => {
    setAddonOptions(change);
    onChoice(null);
  };

  const load = useCallback(
    (signal?: AbortSignal) => {
      setFailed(false);
      setData(null);
      fetchSlots(restRoot, basket, staff, from, signal, JSON.parse(optionsKey) as Options)
        .then((slots) => {
          setData(slots);
          const first = slots.days.find((d) => d.slots.length > 0);
          setDay((current) =>
            slots.days.some((d) => d.date === current && d.slots.length > 0) ? current : (first?.date ?? slots.days[0]?.date ?? ''),
          );
        })
        .catch((error: unknown) => {
          if (!(error instanceof DOMException && error.name === 'AbortError')) setFailed(true);
        });
    },
    [restRoot, basket, staff, from, optionsKey],
  );
  useEffect(() => {
    const controller = new AbortController();
    load(controller.signal);
    return () => controller.abort();
  }, [load]);

  const pickStaff = (id: number) => {
    setStaff(id);
    onChoice(null);
  };
  const shift = (days: number) => {
    if (!data) return;
    setFrom(addDays(data.days[0]?.date ?? data.today, days));
    onChoice(null);
  };

  const stylist = data?.staff.find((s) => s.id === staff);
  const nameOf = (slot: Slot) => stylist?.name ?? data?.staff.find((s) => s.id === slot.staff[0])?.name ?? labels.anyone;
  const labelOf = (slot: Slot) => (stylist || basket.length > 1 ? nameOf(slot) : labels.anyone);
  const current = data?.days.find((d) => d.date === day);
  const firstDate = data?.days[0]?.date ?? '';
  // The day's times; an add-on's time.picker fill gets them as `grid`, to show for the services it does not handle.
  const grid =
    data && current ? (
      <div className={cx('booking__slots')} role="group" aria-labelledby="lws-booking-times">
        {current.slots.map((slot) => {
          const time = formatTime(slot.start, locale, data.timezone);
          return (
            <button
              key={slot.start}
              type="button"
              className={cx('booking__slot', 'tnum')}
              aria-pressed={choice?.slot.start === slot.start}
              // One service with "Anyone": the slot lists everyone free, and the server picks one by the
              // salon's rule when it books (ADR-018), so the label names no one.
              aria-label={format(labels.slotWith, time, labelOf(slot))}
              onClick={() => onChoice({ slot, date: current.date, staffName: nameOf(slot), staff, timezone: data.timezone, extra: data.extra })}
            >
              {time}
            </button>
          );
        })}
      </div>
    ) : null;

  return (
    <div className={cx('booking__time')}>
      <section className={cx('booking__group')} aria-labelledby="lws-booking-stylist">
        <h3 id="lws-booking-stylist" className={cx('heading')}>
          {labels.stylist}
        </h3>
        <div className={cx('booking__stylists')} role="group" aria-labelledby="lws-booking-stylist">
          <button
            type="button"
            className={cx('booking__stylist')}
            aria-pressed={staff === 0}
            onClick={() => pickStaff(0)}
          >
            <span className={cx('booking__avatar')} aria-hidden="true">
              ★
            </span>
            {labels.anyone}
          </button>
          {(data?.staff ?? []).map((s) => (
            <button
              key={s.id}
              type="button"
              className={cx('booking__stylist')}
              aria-pressed={staff === s.id}
              onClick={() => pickStaff(s.id)}
            >
              {s.photo ? (
                <img className={cx('booking__avatar')} src={s.photo} alt="" />
              ) : (
                <span className={cx('booking__avatar')} aria-hidden="true">
                  {initials(s.name)}
                </span>
              )}
              {s.name}
            </button>
          ))}
        </div>
        <p className={cx('caption', 'muted')}>
          {stylist ? [stylist.name, labels.levels[stylist.level]].filter(Boolean).join(' · ') : labels.anyoneNote}
        </p>
      </section>

      <AddonSlot name="time.options" props={{ basket, options: addonOptions, setOptions: changeOptions, locale }} />
      {failed && (
        <div className={cx('booking__state')} role="alert">
          <p className={cx('body')}>{labels.loadError}</p>
          <Button variant="secondary" onClick={() => load()}>
            {labels.retry}
          </Button>
        </div>
      )}

      {data && (
        <section className={cx('booking__group')} aria-labelledby="lws-booking-dates">
          <div className={cx('booking__week-head')}>
            <h3 id="lws-booking-dates" className={cx('heading')}>
              {formatDate(day || firstDate, locale, { month: 'long', year: 'numeric' })}
            </h3>
            <p className={cx('caption', 'booking__next')}>
              {data.next
                ? format(
                    labels.nextAvailable,
                    `${formatTime(data.next, locale, data.timezone, { weekday: 'short', hour: undefined, minute: undefined })} ${formatTime(data.next, locale, data.timezone)}`,
                  )
                : labels.noneThisWeek}
            </p>
          </div>
          <div className={cx('booking__days')} role="group" aria-label={labels.dates}>
            {data.days.map((d) => (
              <button
                key={d.date}
                type="button"
                className={cx('booking__day')}
                aria-pressed={d.date === day}
                aria-label={formatDate(d.date, locale, { weekday: 'long', day: 'numeric', month: 'long' })}
                disabled={d.slots.length === 0}
                onClick={() => {
                  setDay(d.date);
                  onChoice(null);
                }}
              >
                <span>{formatDate(d.date, locale, { weekday: 'short' })}</span>
                <span className={cx('booking__day-num', 'tnum')}>{formatDate(d.date, locale, { day: 'numeric' })}</span>
              </button>
            ))}
          </div>
          <div className={cx('booking__week-nav')}>
            <Button variant="ghost" disabled={firstDate <= data.today} onClick={() => shift(-WEEK)}>
              {labels.earlier}
            </Button>
            <Button variant="ghost" onClick={() => shift(WEEK)}>
              {labels.later}
            </Button>
          </div>
        </section>
      )}

      {data && current && (
        <section className={cx('booking__group')} aria-labelledby="lws-booking-times">
          <h3 id="lws-booking-times" className={cx('heading')}>
            {format(
              labels.dayWith,
              formatDate(current.date, locale, { weekday: 'long', month: 'short', day: 'numeric' }),
              stylist?.name ?? labels.anyone,
            )}
          </h3>
          {current.slots.length === 0 ? (
            <>
              <p className={cx('body', 'muted')}>{labels.noSlots}</p>
              <AddonSlot name="time.empty" props={{ basket, options: addonOptions, setOptions: changeOptions, locale, slots: data, day: current }} />
            </>
          ) : (
            <AddonSlot
              name="time.picker"
              props={{
                basket,
                options: addonOptions,
                setOptions: setAddonOptions,
                locale,
                slots: data,
                day: current,
                choice,
                choose: (slot: Slot) => onChoice({ slot, date: current.date, staffName: nameOf(slot), staff, timezone: data.timezone, extra: data.extra }),
                // Free's own grid, for a fill that only replaces it for some services (a class).
                grid,
              }}
              fallback={grid}
            />
          )}
          {choice && (
            <p className={cx('caption', 'muted')} aria-live="polite">
              {finishNote(labels, choice, locale, data)}
            </p>
          )}
        </section>
      )}
    </div>
  );
}

/** "Finishes about 2:00 pm · your colour processes while Priya takes a short service". */
export function finishNote(labels: TimeLabels, choice: Choice, locale: string, data: Slots): string {
  const parts = [format(labels.finishes, formatTime(choice.slot.end, locale, data.timezone))];
  if (data.processing) parts.push(format(labels.processing, choice.staffName));
  return parts.join(' · ');
}
