import { FeedPoller, type FeedPage } from '@logicweft/wc-ops-core-ui';
import { MoneyNote, type Money } from '../extensions';
import { Alert, Button, Field, SegmentedControl, Sheet, useClasses } from '@logicweft/wc-ops-core-ui/components';
import { useCallback, useEffect, useRef, useState, type PointerEvent as ReactPointerEvent } from 'react';
import { api } from '../api';
import { t, type Config } from '../config';
import { PushChannel } from '../push';

type Span = [number, number];

export interface DayHours {
  work: Span[];
  breaks: Span[];
  leave: Span[];
  blocked: Span[];
}

export interface Stylist {
  id: number;
  name: string;
  initials: string;
  days: Record<string, DayHours>;
  services: { id: number; name: string; minutes: number }[];
}

export interface Block {
  id: number;
  staffId: number | null;
  /** Every stylist of a team service, lead first (ADR-069). */
  staffIds?: number[];
  /** The room or device the booking holds, and its name. */
  resourceId?: number | null;
  room?: string;
  team?: string[];
  status: string;
  source: string;
  date: string;
  start: number;
  end: number;
  time: string;
  client: string;
  services: string[];
  movable: boolean;
  /** Only when an add-on describes payments (Payment::summary). */
  money?: Money | null;
}

export interface CalendarData {
  date: string;
  days: number;
  today: string;
  nowMinute: number;
  prev: string;
  next: string;
  dates: { date: string; label: string; title: string }[];
  open: number;
  close: number;
  location: { id: number; name: string };
  latestSeq: number;
  staff: Stylist[];
  /** Time an add-on holds (a class session), drawn read-only (ADR-070 §6). */
  extraBlocks?: HeldBlock[];
  /** Active rooms and devices; the Rooms view is offered only when there are some. */
  resources?: { id: number; name: string; type: string }[];
  appointments: Block[];
}

export interface HeldBlock {
  id: string;
  date: string;
  start: number;
  end: number;
  staffIds: number[];
  resourceId: number | null;
  title: string;
  meta: string;
  tone: 'info' | 'success' | 'warning' | 'danger';
}

/** An add-on's read-only block in a column. */
function Held({ block, top }: { block: HeldBlock; top: (minute: number) => number }) {
  return (
    <span
      className={`lws-cal-appt lws-cal-held lws-cal-held--${block.tone}`}
      style={{ top: top(block.start), height: Math.max(24, (block.end - block.start) * PX - 2) }}
      role="note"
    >
      <span className="lws-cal-appt-time">{block.title}</span>
      {block.meta && <span className="lws-cal-appt-meta">{block.meta}</span>}
    </span>
  );
}

/** Whether a stylist works on a booking: they lead it or assist on it. */
export const worksOn = (block: Block, staff: number): boolean => block.staffId === staff || (block.staffIds ?? []).includes(staff);

/** A block's second line: its services and, when it holds one, its room. */
const meta = (block: Block): string => [block.services.join(', '), block.room ?? ''].filter(Boolean).join(' · ');

/** Pixels per minute in the day grid (an hour is 96px, so a 15-minute slot is a 24px band). */
export const PX = 1.6;
/** Drops and taps snap to this many minutes. */
export const SNAP = 15;

const fill = (text: string, ...values: (string | number)[]) => {
  let i = 0;
  return text.replace(/%(\d)\$[sd]|%[sd]/g, (match, n?: string) => String(values[n ? Number(n) - 1 : i++] ?? match));
};

/** A wall-clock minute in the user's locale, e.g. 2:15 pm. */
export function clock(locale: string, minute: number): string {
  const d = new Date(2000, 0, 1, Math.floor(minute / 60), minute % 60);
  return d.toLocaleTimeString(locale, { hour: 'numeric', minute: '2-digit' });
}

/** The minute at a y offset in a day column, snapped and kept inside the grid. */
export function minuteAt(y: number, open: number, close: number, length = SNAP): number {
  const raw = open + y / PX;
  const snapped = Math.round(raw / SNAP) * SNAP;
  return Math.max(open, Math.min(close - length, snapped));
}

/** Whether a stylist's free time on a date covers [start, end) (the server checks again). */
export function isFree(hours: DayHours | undefined, start: number, end: number, others: Block[]): boolean {
  if (!hours) return false;
  const inWork = hours.work.some(([a, b]) => a <= start && end <= b);
  const hit = (spans: Span[]) => spans.some(([a, b]) => a < end && start < b);
  if (!inWork || hit(hours.breaks) || hit(hours.leave) || hit(hours.blocked)) return false;
  return !others.some((o) => o.start < end && start < o.end);
}

const tone = (status: string) =>
  status === 'in_chair' ? 'chair' : status === 'arrived' ? 'arrived' : status === 'requested' ? 'new' : ['finished', 'paid', 'closed'].includes(status) ? 'done' : 'confirmed';

interface Draft {
  stylist: Stylist;
  date: string;
  minute: number;
}

interface Drag {
  block: Block;
  x: number;
  y: number;
  offset: number;
  moved: boolean;
  target: { staff: number; minute: number } | null;
}

/**
 * Calendar (plan C3, ADR-020): day by stylist with work hours, breaks, leave and blocked time; drag a booking
 * to move it (a reschedule through the server's fit check); tap free time for a phone or walk-in booking; week
 * view as seven compact days. Live through the core change feed; read-only while offline.
 */
export function Calendar({ config }: { config: Config }) {
  const [view, setView] = useState<'day' | 'week' | 'rooms'>('day');
  const [date, setDate] = useState<string | null>(null);
  const [data, setData] = useState<CalendarData | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<{ tone: 'info' | 'danger'; text: string } | null>(null);
  const [online, setOnline] = useState(() => navigator.onLine);
  const [draft, setDraft] = useState<Draft | null>(null);
  const [drag, setDrag] = useState<Drag | null>(null);
  const [selected, setSelected] = useState<Block | null>(null);
  const days = view === 'week' ? 7 : 1;

  const load = useCallback(async () => {
    try {
      const query = new URLSearchParams({ days: String(days) });
      if (date) query.set('date', date);
      const next = await api<CalendarData>(config, `logicweft-salon/v1/calendar?${query.toString()}`);
      if (next) {
        setData(next);
        setError(null);
      }
    } catch (e) {
      setError(e instanceof Error ? e.message : String(e));
    }
  }, [config, date, days]);

  useEffect(() => {
    void load();
    const clockTimer = window.setInterval(() => void load(), 60_000);
    return () => window.clearInterval(clockTimer);
  }, [load]);

  useEffect(() => {
    const up = () => setOnline(true);
    const down = () => setOnline(false);
    window.addEventListener('online', up);
    window.addEventListener('offline', down);
    return () => {
      window.removeEventListener('online', up);
      window.removeEventListener('offline', down);
    };
  }, []);

  const location = data?.location.id;
  const started = data !== null;
  const loadRef = useRef(load);
  loadRef.current = load;
  useEffect(() => {
    if (!started || location === undefined) return;
    const push = new PushChannel({ url: config.push?.url, location, since: (): number => poller.position });
    const poller: FeedPoller = new FeedPoller({
      schedule: push.schedule,
      fetch: (since, etag) =>
        api<FeedPage>(config, `logicweft-salon/v1/changes?location=${location}&since=${since}`, { headers: { 'If-None-Match': etag } }),
      onEvents: () => void loadRef.current(),
      visible: () => document.visibilityState === 'visible',
    });
    poller.start(data?.latestSeq ?? 0);
    push.start(poller);
    return () => {
      poller.stop();
      push.stop();
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps -- start once per location; the poller keeps its own position.
  }, [started, location, config]);

  const move = async (block: Block, staff: number, minute: number, on = block.date) => {
    setNotice(null);
    try {
      await api(config, `logicweft-salon/v1/appointments/${block.id}/move`, {
        method: 'POST',
        body: { from: block.status, date: on, minute, staff },
      });
      setNotice({ tone: 'info', text: t(config, 'calMoved') });
    } catch (e) {
      setNotice({ tone: 'danger', text: `${t(config, 'calMoveFailed')}: ${e instanceof Error ? e.message : String(e)}` });
    }
    setSelected(null);
    await load();
  };

  const title = (
    <h1 id="lws-cal-title" className="lws-display lws-op-title">
      {data ? (view === 'day' ? data.dates[0]?.title : `${data.dates[0]?.label} – ${data.dates[data.dates.length - 1]?.label}`) : t(config, 'calendar')}
    </h1>
  );

  const head = (
    <header className="lws-cal-head">
      <div className="lws-cal-nav">
        <Button
          variant="secondary"
          size="staff"
          aria-label={t(config, view === 'day' ? 'calPrevDay' : 'calPrevWeek')}
          disabled={!data}
          onClick={() => data && setDate(data.prev)}
        >
          ‹
        </Button>
        {title}
        <Button
          variant="secondary"
          size="staff"
          aria-label={t(config, view === 'day' ? 'calNextDay' : 'calNextWeek')}
          disabled={!data}
          onClick={() => data && setDate(data.next)}
        >
          ›
        </Button>
        <Button variant="ghost" size="staff" onClick={() => setDate(null)}>
          {t(config, 'calToday')}
        </Button>
      </div>
      <SegmentedControl
        label={t(config, 'calView')}
        value={view}
        onChange={(id) => setView(id === 'week' ? 'week' : id === 'rooms' ? 'rooms' : 'day')}
        items={[
          { id: 'day', label: t(config, 'calDay') },
          { id: 'week', label: t(config, 'calWeek') },
          ...((data?.resources ?? []).length > 0 ? [{ id: 'rooms', label: t(config, 'calRooms') }] : []),
        ]}
      />
    </header>
  );

  if (!data) {
    return (
      <section className="lws-op-screen lws-cal" aria-labelledby="lws-cal-title" aria-busy={!error}>
        {head}
        {error ? (
          <Alert
            tone="danger"
            title={t(config, 'calLoadError')}
            description={online ? error : t(config, 'offline')}
            actions={
              <Button variant="secondary" size="staff" onClick={() => void load()}>
                {t(config, 'retry')}
              </Button>
            }
          />
        ) : (
          <p className="lws-muted">{t(config, 'calLoading')}</p>
        )}
      </section>
    );
  }

  const editable = online;

  return (
    <section className="lws-op-screen lws-cal" aria-labelledby="lws-cal-title">
      {head}
      {!online && <Alert tone="warn" title={t(config, 'offline')} description={t(config, 'calOfflineHint')} />}
      {notice && <Alert tone={notice.tone} title={notice.text} />}
      {error && online && <Alert tone="danger" title={t(config, 'calLoadError')} description={error} />}
      {view === 'rooms' && (data.resources ?? []).length > 0 ? (
        <RoomGrid config={config} data={data} onSelect={setSelected} />
      ) : data.staff.length === 0 ? (
        <Alert title={t(config, 'calNoStaff')} description={t(config, 'calNoStaffText')} />
      ) : view !== 'week' ? (
        <DayGrid
          config={config}
          data={data}
          editable={editable}
          drag={drag}
          setDrag={setDrag}
          onMove={(block, staff, minute) => void move(block, staff, minute)}
          onAdd={(stylist, minute) => setDraft({ stylist, date: data.date, minute })}
          onSelect={setSelected}
        />
      ) : (
        <WeekGrid
          config={config}
          data={data}
          onOpen={(d) => {
            setDate(d);
            setView('day');
          }}
        />
      )}
      {view !== 'week' && data.staff.length > 0 && <p className="lws-muted lws-cal-hint">{t(config, editable ? 'calHint' : 'calOfflineHint')}</p>}
      {draft && (
        <BookingSheet
          config={config}
          draft={draft}
          onClose={() => setDraft(null)}
          onSaved={() => {
            setDraft(null);
            setNotice({ tone: 'info', text: t(config, 'calBooked1') });
            void load();
          }}
        />
      )}
      {selected && (
        <MoveSheet
          config={config}
          data={data}
          block={selected}
          editable={editable}
          onClose={() => setSelected(null)}
          onMove={(staff, minute) => void move(selected, staff, minute)}
        />
      )}
    </section>
  );
}

function DayGrid({
  config,
  data,
  editable,
  drag,
  setDrag,
  onMove,
  onAdd,
  onSelect,
}: {
  config: Config;
  data: CalendarData;
  editable: boolean;
  drag: Drag | null;
  setDrag: (drag: Drag | null) => void;
  onMove: (block: Block, staff: number, minute: number) => void;
  onAdd: (stylist: Stylist, minute: number) => void;
  onSelect: (block: Block) => void;
}) {
  const { open, close, date } = data;
  const height = (close - open) * PX;
  const hours: number[] = [];
  for (let m = Math.ceil(open / 60) * 60; m < close; m += 60) hours.push(m);
  const top = (minute: number) => (minute - open) * PX;
  const blocks = data.appointments.filter((a) => a.date === date);

  const targetAt = (x: number, y: number, block: Block) => {
    const el = document.elementFromPoint(x, y)?.closest<HTMLElement>('[data-staff]');
    if (!el) return null;
    const rect = el.getBoundingClientRect();
    const length = block.end - block.start;
    return { staff: Number(el.dataset.staff), minute: minuteAt(y - rect.top - (drag?.offset ?? 0), open, close, length) };
  };

  const down = (event: ReactPointerEvent<HTMLElement>, block: Block) => {
    if (!editable || !block.movable) return;
    const rect = event.currentTarget.getBoundingClientRect();
    event.currentTarget.setPointerCapture?.(event.pointerId);
    setDrag({ block, x: event.clientX, y: event.clientY, offset: event.clientY - rect.top, moved: false, target: null });
  };
  const moveTo = (event: ReactPointerEvent<HTMLElement>) => {
    if (!drag) return;
    const moved = drag.moved || Math.abs(event.clientX - drag.x) + Math.abs(event.clientY - drag.y) > 6;
    if (!moved) return;
    const el = document.elementFromPoint(event.clientX, event.clientY)?.closest<HTMLElement>('[data-staff]');
    const target = el
      ? {
          staff: Number(el.dataset.staff),
          minute: minuteAt(event.clientY - el.getBoundingClientRect().top - drag.offset, open, close, drag.block.end - drag.block.start),
        }
      : null;
    setDrag({ ...drag, moved, target });
  };
  const up = (event: ReactPointerEvent<HTMLElement>, block: Block) => {
    const current = drag;
    setDrag(null);
    if (!current || !current.moved) {
      onSelect(block);
      return;
    }
    const target = current.target ?? targetAt(event.clientX, event.clientY, block);
    if (target && (target.staff !== block.staffId || target.minute !== block.start)) onMove(block, target.staff, target.minute);
  };

  return (
    <div className="lws-cal-scroll">
      <div className="lws-cal-grid" style={{ gridTemplateColumns: `76px repeat(${data.staff.length}, minmax(160px, 1fr))` }}>
        <div className="lws-cal-corner" />
        {data.staff.map((s) => {
          const count = blocks.filter((b) => worksOn(b, s.id)).length;
          const off = (s.days[date]?.work.length ?? 0) === 0;
          return (
            <div key={s.id} className="lws-cal-staff">
              <span className="lws-cal-avatar" aria-hidden="true">
                {s.initials}
              </span>
              <span>
                <span className="lws-cal-name">{s.name}</span>
                <br />
                <span className="lws-muted">{off ? t(config, 'calOff') : fill(t(config, 'calBooked'), count)}</span>
              </span>
            </div>
          );
        })}
        <div className="lws-cal-hours" style={{ height }} aria-hidden="true">
          {hours.map((m) => (
            <span key={m} className="lws-cal-hour" style={{ top: top(m) }}>
              {clock(config.locale, m)}
            </span>
          ))}
        </div>
        {data.staff.map((s) => {
          const day = s.days[date];
          const mine = blocks.filter((b) => worksOn(b, s.id));
          const preview = drag?.moved && drag.target?.staff === s.id ? drag.target : null;
          return (
            <div
              key={s.id}
              className="lws-cal-col"
              style={{ height }}
              data-staff={s.id}
              aria-label={s.name}
              role="group"
              onClick={(event) => {
                if (!editable || event.target !== event.currentTarget) return;
                const minute = minuteAt(event.clientY - event.currentTarget.getBoundingClientRect().top - (SNAP * PX) / 2, open, close);
                onAdd(s, minute);
              }}
            >
              {hours.map((m) => (
                <span key={m} className="lws-cal-line" style={{ top: top(m) }} aria-hidden="true" />
              ))}
              {offSpans(day, open, close).map(([a, b]) => (
                <span key={`off${a}`} className="lws-cal-off" style={{ top: top(a), height: (b - a) * PX }} aria-hidden="true" />
              ))}
              {(['breaks', 'leave', 'blocked'] as const).flatMap((kind) =>
                (day?.[kind] ?? []).map(([a, b]) => (
                  <span
                    key={`${kind}${a}`}
                    className={`lws-cal-band lws-cal-band--${kind}`}
                    style={{ top: top(Math.max(a, open)), height: (Math.min(b, close) - Math.max(a, open)) * PX }}
                  >
                    {clock(config.locale, a)} {t(config, kind === 'breaks' ? 'calBreak' : kind === 'leave' ? 'calLeave' : 'calBlocked')}
                  </span>
                )),
              )}
              {data.today === date && data.nowMinute >= open && data.nowMinute < close && (
                <span className="lws-cal-now" style={{ top: top(data.nowMinute) }} aria-hidden="true" />
              )}
              {(data.extraBlocks ?? [])
                .filter((x) => x.date === date && x.staffIds.includes(s.id))
                .map((x) => (
                  <Held key={x.id} block={x} top={top} />
                ))}
              {mine.map((b) => (
                <button
                  key={b.id}
                  type="button"
                  className={`lws-cal-appt lws-cal-appt--${tone(b.status)}`}
                  data-dragging={drag?.block.id === b.id && drag.moved ? 'true' : undefined}
                  data-movable={editable && b.movable && b.staffId === s.id ? 'true' : undefined}
                  style={{ top: top(b.start), height: Math.max(24, (b.end - b.start) * PX - 2) }}
                  onPointerDown={(event) => (b.staffId === s.id ? down(event, b) : undefined)}
                  onPointerMove={moveTo}
                  onPointerUp={(event) => up(event, b)}
                  onPointerCancel={() => setDrag(null)}
                  onKeyDown={(event) => {
                    if (event.key === 'Enter' || event.key === ' ') {
                      event.preventDefault();
                      onSelect(b);
                    }
                  }}
                >
                  <span className="lws-cal-appt-time">
                    {b.time} {b.client || t(config, 'walkInClient')}
                  </span>
                  <span className="lws-cal-appt-meta">{meta(b)}</span>
                </button>
              ))}
              {preview && drag && (
                <span
                  className="lws-cal-ghost"
                  style={{ top: top(preview.minute), height: (drag.block.end - drag.block.start) * PX }}
                  aria-hidden="true"
                >
                  {clock(config.locale, preview.minute)}
                </span>
              )}
            </div>
          );
        })}
      </div>
    </div>
  );
}

/**
 * Rooms view (ADR-069): one column per active room or device for the day, with the bookings that hold it. Moving and
 * adding stay in the stylists' view, where the fit check runs; a tap opens the booking.
 */
function RoomGrid({ config, data, onSelect }: { config: Config; data: CalendarData; onSelect: (block: Block) => void }) {
  const { open, close, date } = data;
  const rooms = data.resources ?? [];
  const height = (close - open) * PX;
  const hours: number[] = [];
  for (let m = Math.ceil(open / 60) * 60; m < close; m += 60) hours.push(m);
  const top = (minute: number) => (minute - open) * PX;
  const blocks = data.appointments.filter((a) => a.date === date);
  return (
    <div className="lws-cal-scroll">
      <div className="lws-cal-grid" style={{ gridTemplateColumns: `76px repeat(${rooms.length}, minmax(160px, 1fr))` }}>
        <div className="lws-cal-corner" />
        {rooms.map((r) => (
          <div key={r.id} className="lws-cal-staff">
            <span>
              <span className="lws-cal-name">{r.name}</span>
              <br />
              <span className="lws-muted">{fill(t(config, 'calBooked'), blocks.filter((b) => b.resourceId === r.id).length)}</span>
            </span>
          </div>
        ))}
        <div className="lws-cal-hours" style={{ height }} aria-hidden="true">
          {hours.map((m) => (
            <span key={m} className="lws-cal-hour" style={{ top: top(m) }}>
              {clock(config.locale, m)}
            </span>
          ))}
        </div>
        {rooms.map((r) => (
          <div key={r.id} className="lws-cal-col" style={{ height }} data-resource={r.id} aria-label={r.name} role="group">
            {hours.map((m) => (
              <span key={m} className="lws-cal-line" style={{ top: top(m) }} aria-hidden="true" />
            ))}
            {data.today === date && data.nowMinute >= open && data.nowMinute < close && (
              <span className="lws-cal-now" style={{ top: top(data.nowMinute) }} aria-hidden="true" />
            )}
            {(data.extraBlocks ?? [])
              .filter((x) => x.date === date && x.resourceId === r.id)
              .map((x) => (
                <Held key={x.id} block={x} top={top} />
              ))}
            {blocks
              .filter((b) => b.resourceId === r.id)
              .map((b) => (
                <button
                  key={b.id}
                  type="button"
                  className={`lws-cal-appt lws-cal-appt--${tone(b.status)}`}
                  style={{ top: top(b.start), height: Math.max(24, (b.end - b.start) * PX - 2) }}
                  onClick={() => onSelect(b)}
                >
                  <span className="lws-cal-appt-time">
                    {b.time} {b.client || t(config, 'walkInClient')}
                  </span>
                  <span className="lws-cal-appt-meta">{[b.services.join(', '), (b.team ?? []).join(', ')].filter(Boolean).join(' · ')}</span>
                </button>
              ))}
          </div>
        ))}
      </div>
    </div>
  );
}

/** The grid's time outside a stylist's work hours. */
function offSpans(day: DayHours | undefined, open: number, close: number): Span[] {
  const work = [...(day?.work ?? [])].sort((a, b) => a[0] - b[0]);
  const out: Span[] = [];
  let at = open;
  for (const [a, b] of work) {
    if (a > at) out.push([at, Math.min(a, close)]);
    at = Math.max(at, b);
  }
  if (at < close) out.push([at, close]);
  return out.filter(([a, b]) => b > a);
}

function WeekGrid({ config, data, onOpen }: { config: Config; data: CalendarData; onOpen: (date: string) => void }) {
  return (
    <div className="lws-cal-scroll">
      <div className="lws-cal-week">
        {data.dates.map((d) => {
          const list = data.appointments.filter((a) => a.date === d.date);
          return (
            <section key={d.date} className="lws-cal-weekday" aria-label={d.title} data-today={d.date === data.today ? 'true' : undefined}>
              <Button variant="ghost" size="staff" block aria-label={`${t(config, 'calOpenDay')}: ${d.title}`} onClick={() => onOpen(d.date)}>
                {d.label}
              </Button>
              {data.staff.map((s) => {
                const hours = s.days[d.date];
                const mine = list.filter((a) => worksOn(a, s.id));
                const off = (hours?.work.length ?? 0) === 0;
                const away = (hours?.leave.length ?? 0) > 0;
                return (
                  <div key={s.id} className="lws-cal-weekstaff">
                    <span className="lws-cal-weekname">
                      {s.initials} · {off ? t(config, 'calOff') : [fill(t(config, 'calBooked'), mine.length), away ? t(config, 'calLeave') : ''].filter(Boolean).join(' · ')}
                    </span>
                    {mine.map((b) => (
                      <span key={b.id} className={`lws-cal-weekappt lws-cal-appt--${tone(b.status)}`}>
                        {b.time} {b.client || t(config, 'walkInClient')}
                      </span>
                    ))}
                  </div>
                );
              })}
            </section>
          );
        })}
      </div>
    </div>
  );
}

function BookingSheet({
  config,
  draft,
  onClose,
  onSaved,
}: {
  config: Config;
  draft: Draft;
  onClose: () => void;
  onSaved: () => void;
}) {
  const cx = useClasses();
  const [source, setSource] = useState<'phone' | 'walk_in'>('phone');
  const [service, setService] = useState<number>(draft.stylist.services[0]?.id ?? 0);
  const [phone, setPhone] = useState('');
  const [name, setName] = useState('');
  const [problem, setProblem] = useState<{ field: 'service' | 'phone' | 'form'; text: string } | null>(null);
  const [saving, setSaving] = useState(false);
  const chosen = draft.stylist.services.find((s) => s.id === service);

  const save = async () => {
    if (!chosen) return setProblem({ field: 'service', text: t(config, 'calNeedService') });
    if (source === 'phone' && phone.trim() === '') return setProblem({ field: 'phone', text: t(config, 'calNeedPhone') });
    setSaving(true);
    setProblem(null);
    try {
      await api(config, 'logicweft-salon/v1/appointments', {
        method: 'POST',
        body: { staff: draft.stylist.id, service, date: draft.date, minute: draft.minute, source, phone: phone.trim(), name: name.trim() },
      });
      onSaved();
    } catch (e) {
      setProblem({ field: 'form', text: e instanceof Error ? e.message : String(e) });
    } finally {
      setSaving(false);
    }
  };

  return (
    <Sheet
      open
      title={t(config, 'calNewBooking')}
      closeLabel={t(config, 'calClose')}
      onClose={onClose}
      footer={
        <>
          <Button variant="ghost" size="staff" onClick={onClose}>
            {t(config, 'calCancel')}
          </Button>
          <Button size="staff" disabled={saving} onClick={() => void save()}>
            {t(config, 'calSave')}
          </Button>
        </>
      }
    >
      <p className="lws-cal-sheet-lead">{fill(t(config, 'calBookingFor'), draft.stylist.name, clock(config.locale, draft.minute))}</p>
      {problem?.field === 'form' && <Alert tone="danger" title={problem.text} />}
      <SegmentedControl
        label={t(config, 'calSource')}
        value={source}
        onChange={(id) => setSource(id === 'walk_in' ? 'walk_in' : 'phone')}
        items={[
          { id: 'phone', label: t(config, 'srcPhone') },
          { id: 'walk_in', label: t(config, 'srcWalkIn') },
        ]}
      />
      {draft.stylist.services.length === 0 ? (
        <Alert tone="warn" title={t(config, 'calNoServices')} />
      ) : (
        <Field label={t(config, 'calService')} error={problem?.field === 'service' ? problem.text : undefined} required>
          <select className={cx('input')} value={service} onChange={(e) => setService(Number(e.target.value))}>
            {draft.stylist.services.map((s) => (
              <option key={s.id} value={s.id}>
                {`${s.name} · ${fill(t(config, 'minutes'), s.minutes)}`}
              </option>
            ))}
          </select>
        </Field>
      )}
      <Field
        label={t(config, 'calPhone')}
        hint={source === 'walk_in' ? t(config, 'calPhoneHint') : undefined}
        error={problem?.field === 'phone' ? problem.text : undefined}
        required={source === 'phone'}
      >
        <input className={cx('input')} type="tel" autoComplete="off" value={phone} onChange={(e) => setPhone(e.target.value)} />
      </Field>
      <Field label={t(config, 'calName')}>
        <input className={cx('input')} type="text" autoComplete="off" value={name} onChange={(e) => setName(e.target.value)} />
      </Field>
    </Sheet>
  );
}

/** Tap or Enter on a booking: details, and a keyboard-friendly move (stylist and time) for movable ones. */
function MoveSheet({
  config,
  data,
  block,
  editable,
  onClose,
  onMove,
}: {
  config: Config;
  data: CalendarData;
  block: Block;
  editable: boolean;
  onClose: () => void;
  onMove: (staff: number, minute: number) => void;
}) {
  const cx = useClasses();
  const length = block.end - block.start;
  const [staff, setStaff] = useState(block.staffId ?? data.staff[0]?.id ?? 0);
  const [minute, setMinute] = useState(block.start);
  const times: number[] = [];
  for (let m = data.open; m + length <= data.close; m += SNAP) times.push(m);
  const stylist = data.staff.find((s) => s.id === staff);
  const others = data.appointments.filter((a) => worksOn(a, staff) && a.date === block.date && a.id !== block.id);
  const canMove = editable && block.movable;
  return (
    <Sheet
      open
      title={`${block.time} ${block.client || t(config, 'walkInClient')}`}
      closeLabel={t(config, 'calClose')}
      onClose={onClose}
      footer={
        canMove ? (
          <Button
            size="staff"
            disabled={(staff === block.staffId && minute === block.start) || !isFree(stylist?.days[block.date], minute, minute + length, others)}
            onClick={() => onMove(staff, minute)}
          >
            {fill(t(config, 'calMoveTo'), stylist?.name ?? '', clock(config.locale, minute))}
          </Button>
        ) : undefined
      }
    >
      <p className="lws-cal-sheet-lead">{block.services.join(', ')}</p>
      <MoneyNote config={config} money={block.money} />
      {canMove && (
        <>
          <Field label={t(config, 'calStylist')}>
            <select className={cx('input')} value={staff} onChange={(e) => setStaff(Number(e.target.value))}>
              {data.staff.map((s) => (
                <option key={s.id} value={s.id}>
                  {s.name}
                </option>
              ))}
            </select>
          </Field>
          <Field label={t(config, 'calTime')}>
            <select className={cx('input')} value={minute} onChange={(e) => setMinute(Number(e.target.value))}>
              {times.map((m) => (
                <option key={m} value={m} disabled={!isFree(stylist?.days[block.date], m, m + length, others)}>
                  {clock(config.locale, m)}
                </option>
              ))}
            </select>
          </Field>
        </>
      )}
    </Sheet>
  );
}
