import type { Options } from './addons/registry';
import type { BasketLine } from './menu';
import { endpoint } from './rest';

/** `GET logicweft-salon/v1/public/slots` (SlotFinder, ADR-019). Times are UTC ISO 8601; `timezone` is the location's. */
export interface Stylist {
  id: number;
  name: string;
  level: string;
  photo: string;
}

export interface Slot {
  start: string;
  end: string;
  /** One service: everyone who can take it. A chain: the stylist per service, in chain order. */
  staff: number[];
}

export interface Day {
  date: string;
  slots: Slot[];
}

export interface Slots {
  timezone: string;
  today: string;
  staff: Stylist[];
  processing: boolean;
  next: string | null;
  days: Day[];
  /** Plain data an add-on returned with its own search (ADR-070 §2), for its slots. */
  extra?: Record<string, unknown> | unknown[];
}

export const WEEK = 7;

export async function fetchSlots(
  restRoot: string,
  basket: BasketLine[],
  staff: number,
  date: string,
  signal?: AbortSignal,
  options: Options = {},
): Promise<Slots> {
  const url = endpoint(restRoot, 'public/slots');
  url.searchParams.set('basket', JSON.stringify(basket));
  url.searchParams.set('staff', String(staff));
  if (date) url.searchParams.set('date', date);
  url.searchParams.set('days', String(WEEK));
  // An add-on's choices (party, repeat, session), only when there are some (ADR-070).
  if (Object.keys(options).length > 0) url.searchParams.set('options', JSON.stringify(options));
  const response = await fetch(url, { signal, credentials: 'same-origin' });
  if (!response.ok) throw new Error(`Slots ${response.status}`);
  return (await response.json()) as Slots;
}

/** "Y-m-d" plus whole days, by the calendar (no time zone involved). */
export function addDays(date: string, days: number): string {
  const d = new Date(`${date}T12:00:00Z`);
  d.setUTCDate(d.getUTCDate() + days);
  return d.toISOString().slice(0, 10);
}

/** A location date ("Y-m-d") in words, e.g. { weekday: 'short' } → "Thu". */
export function formatDate(date: string, locale: string, options: Intl.DateTimeFormatOptions): string {
  return new Intl.DateTimeFormat(locale, { ...options, timeZone: 'UTC' }).format(new Date(`${date}T12:00:00Z`));
}

/** A UTC instant as wall-clock time at the location, e.g. "11:30 AM". */
export function formatTime(iso: string, locale: string, timeZone: string, options?: Intl.DateTimeFormatOptions): string {
  return new Intl.DateTimeFormat(locale, { hour: 'numeric', minute: '2-digit', ...options, timeZone }).format(
    new Date(iso),
  );
}

/** "PR" for Priya, "MS" for Maya Singh. */
export function initials(name: string): string {
  const words = name.trim().split(/\s+/).filter(Boolean);
  if (words.length === 0) return '?';
  const first = words[0] ?? '';
  const last = words[words.length - 1] ?? '';
  const letters = words.length > 1 ? (first[0] ?? '') + (last[0] ?? '') : first.slice(0, 2);
  return letters.toUpperCase();
}
