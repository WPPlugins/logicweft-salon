import * as React from 'react';
import * as components from '@logicweft/wc-ops-core-ui/components';
import type { ComponentType } from 'react';
import { format, type PageConfig } from '../config';
import { endpoint } from '../rest';

/**
 * Add-on UI in the booking widget (ADR-070 §7), as the Operator App has (ADR-065): named slots in Free's steps that
 * an add-on's script module fills. The add-on never imports Free or the core: it pushes a callback onto
 * `window.logicweftSalonBooking`, and Free calls it with this API, whichever loads first.
 *
 *   (window.logicweftSalonBooking = window.logicweftSalonBooking || []).push((api) => {
 *     api.registerFill('time.options', PartySize);
 *   });
 *
 * A fill keeps its choices in the booking's `options` with `setOptions({ key: value })` (merged; `null` removes a
 * key). Free sends them with the slot search and the booking; the server keeps only the keys the add-on declared
 * with `logicweft_salon/booking/options`.
 */

/** The slots, and what each fill receives. Every fill also gets `basket`, `options`, `setOptions`, `locale`. */
export const SLOTS = [
  /** Above the dates in step 2 (a party size, a repeat rule). */
  'time.options',
  /**
   * Replaces the day's time grid when filled (class sessions). Props: `slots`, `day`, `choice`, `choose(slot)`, and
   * `grid`, Free's own grid, which a fill renders for the services it does not handle (1.5.2).
   */
  'time.picker',
  /** Under "no times" for a day (join the waitlist). Props: `slots`, `day`. */
  'time.empty',
  /** At the top of step 3 (the dates of a series, the guests of a party). Props: `choice`. */
  'confirm.summary',
] as const;

export type SlotName = (typeof SLOTS)[number];

// eslint-disable-next-line @typescript-eslint/no-explicit-any -- each slot passes its own props.
export type Fill = ComponentType<any>;

/** What a fill may keep: plain JSON values. */
export type OptionValue = string | number | boolean | null | OptionValue[] | { [key: string]: OptionValue };
export type Options = Record<string, OptionValue>;

export interface BookingApi {
  version: 1;
  slots: readonly string[];
  React: typeof React;
  components: typeof components;
  registerFill: (slot: string, component: Fill) => void;
  /** A GET or POST to this site's REST API (`path` under `wp-json/`), with the REST nonce when signed in. */
  request: <T>(path: string, init?: { method?: string; body?: unknown }) => Promise<T>;
  /** Fills `%s`, `%d` and `%1$s` placeholders. */
  format: (pattern: string, ...values: Array<string | number>) => string;
}

type Callback = (booking: BookingApi) => void;

const fills = new Map<SlotName, Fill[]>();
const listeners = new Set<() => void>();
let changes = 0;

const isSlot = (slot: string): slot is SlotName => (SLOTS as readonly string[]).includes(slot);

/** Adds a component to a slot; an unknown slot or a non-component is ignored. */
export function registerFill(slot: string, component: Fill): void {
  if (!isSlot(slot) || (typeof component !== 'function' && typeof component !== 'object')) return;
  fills.set(slot, [...(fills.get(slot) ?? []), component]);
  changes++;
  listeners.forEach((listener) => listener());
}

/** A slot's fills, in the order they were registered. */
export function fillsFor(slot: SlotName): Fill[] {
  return fills.get(slot) ?? [];
}

export function subscribe(listener: () => void): () => void {
  listeners.add(listener);
  return () => listeners.delete(listener);
}

export function snapshot(): number {
  return changes;
}

/** Forgets every fill (tests). */
export function resetFills(): void {
  fills.clear();
  changes++;
  listeners.forEach((listener) => listener());
}

/** Options merged with a change: `null` removes a key. */
export function mergeOptions(current: Options, change: Options): Options {
  const next: Options = { ...current };
  Object.entries(change).forEach(([key, value]) => {
    if (value === null) delete next[key];
    else next[key] = value;
  });
  return next;
}

/**
 * Publishes the API on `window.logicweftSalonBooking` and runs the callbacks add-ons queued there before the widget
 * loaded; later pushes run at once. A failing callback is logged and the others still run.
 */
export function installApi(page: Pick<PageConfig, 'restRoot' | 'restNonce' | 'signedIn'>, host: object = window): BookingApi {
  const booking: BookingApi = {
    version: 1,
    slots: SLOTS,
    React,
    components,
    registerFill,
    request: async <T,>(path: string, init?: { method?: string; body?: unknown }): Promise<T> => {
      const root = page.restRoot.replace(/logicweft-salon\/v1\/?$/, '');
      const headers: Record<string, string> = { Accept: 'application/json' };
      if (init?.body !== undefined) headers['Content-Type'] = 'application/json';
      if (page.signedIn && page.restNonce) headers['X-WP-Nonce'] = page.restNonce;
      const response = await fetch(endpoint(root, path), {
        method: init?.method ?? 'GET',
        credentials: 'same-origin',
        headers,
        body: init?.body === undefined ? undefined : JSON.stringify(init.body),
      });
      const body: unknown = await response.json().catch(() => null);
      if (!response.ok) {
        const message = body && typeof body === 'object' && typeof (body as { message?: unknown }).message === 'string' ? (body as { message: string }).message : '';
        throw new Error(message || `Request ${response.status}`);
      }
      return body as T;
    },
    format,
  };
  const run = (callback: unknown) => {
    if (typeof callback !== 'function') return;
    try {
      (callback as Callback)(booking);
    } catch (error) {
      console.error(error);
    }
  };
  const target = host as { logicweftSalonBooking?: unknown };
  const pending = Array.isArray(target.logicweftSalonBooking) ? (target.logicweftSalonBooking as unknown[]) : [];
  target.logicweftSalonBooking = { api: booking, push: run };
  pending.forEach(run);
  return booking;
}
