import * as React from 'react';
import * as components from '@logicweft/wc-ops-core-ui/components';
import type { ComponentType } from 'react';
import { api } from '../api';
import { t, type Config } from '../config';

/**
 * Add-on UI in the Operator App (ADR-065): named slots in Free's screens that an add-on's script module fills. The
 * add-on never imports Free or the core: it pushes a callback onto `window.logicweftSalonOperator`, and Free calls it
 * with this API (React, the shared components, a REST helper, the words), whichever loads first.
 *
 *   (window.logicweftSalonOperator = window.logicweftSalonOperator || []).push((api) => {
 *     api.registerFill('checkout.payment', MyPaymentPanel);
 *   });
 */

/** The slots, and what each fill receives besides `config`. */
export const SLOTS = [
  /** Under the ticket's totals. Props: `ticket`, `reload()`. */
  'checkout.summary',
  /** Replaces Free's payment step when filled. Props: `ticket`, `reload()`, `setTicket(ticket)`. */
  'checkout.payment',
  /** With the receipt buttons of a paid ticket. Props: `ticket`, `reload()`. */
  'checkout.paid',
  /** Under the day's payments by method. Props: `day`, `reload()`, `setInput(key, value)`. */
  'dayClose.payments',
  /** With the checks before closing. Props: `day`, `reload()`, `setInput(key, value)`. */
  'dayClose.checks',
  /** On the client card, under Forms on file (ADR-075). Props: `card`, `reload()`. */
  'client.panels',
  /**
   * The panels of add-on tabs on the client card. The tabs themselves (`{id, label, count}`) come with the card from
   * the `logicweft_salon/client/tabs` filter; every fill gets the open tab's id and draws only its own.
   * Props: `card`, `tab`, `reload()`.
   */
  'client.tabs',
  /** Replaces the list on the card's Formulas tab when filled; Free's free-text add stays. Props: `card`, `reload()`. */
  'client.formulas',
  /** On the current client in My day. Props: `appointment` (the current card), `clientId` (or null), `reload()`. */
  'myDay.client',
] as const;

export type SlotName = (typeof SLOTS)[number];

// eslint-disable-next-line @typescript-eslint/no-explicit-any -- each slot passes its own props.
export type Fill = ComponentType<any>;

export interface OperatorApi {
  version: 1;
  slots: readonly string[];
  React: typeof React;
  components: typeof components;
  registerFill: (slot: string, component: Fill) => void;
  request: <T>(path: string, init?: { method?: string; body?: unknown; headers?: Record<string, string> }) => Promise<T | null>;
  t: (key: string) => string;
}

type Callback = (operator: OperatorApi) => void;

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

/**
 * Publishes the API on `window.logicweftSalonOperator` and runs the callbacks add-ons queued there before the app
 * loaded; later pushes run at once. A failing callback is logged and the others still run.
 */
export function installApi(config: Config, host: object = window): OperatorApi {
  const operator: OperatorApi = {
    version: 1,
    slots: SLOTS,
    React,
    components,
    registerFill,
    request: (path, init) => api(config, path, init),
    t: (key) => t(config, key),
  };
  const run = (callback: unknown) => {
    if (typeof callback !== 'function') return;
    try {
      (callback as Callback)(operator);
    } catch (error) {
      console.error(error);
    }
  };
  const target = host as { logicweftSalonOperator?: unknown };
  const pending = Array.isArray(target.logicweftSalonOperator) ? (target.logicweftSalonOperator as unknown[]) : [];
  target.logicweftSalonOperator = { api: operator, push: run };
  pending.forEach(run);
  return operator;
}
