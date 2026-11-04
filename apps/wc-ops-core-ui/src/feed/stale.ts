/**
 * Which cached queries feed events make stale (core ADR-001 §6). The plugin knows its domains; the core
 * only walks the events and removes duplicates, keeping the first-seen order.
 */
import type { FeedEvent } from './poller';

export type QueryKey = readonly unknown[];

export interface StaleMap {
  /** Keys a single event makes stale; `domain` is the part of `type` before the dot. */
  forEvent: (domain: string, event: FeedEvent) => readonly QueryKey[];
  /** Everything to refetch after a reset (the client missed pruned events). */
  onReset: readonly QueryKey[];
}

export function staleKeys(events: readonly FeedEvent[], reset: boolean, map: StaleMap): QueryKey[] {
  const keys = new Map<string, QueryKey>();
  const add = (key: QueryKey) => {
    const id = JSON.stringify(key);
    if (!keys.has(id)) keys.set(id, key);
  };
  if (reset) {
    map.onReset.forEach(add);
    return [...keys.values()];
  }
  for (const event of events) {
    const [domain = ''] = event.type.split('.');
    map.forEvent(domain, event).forEach(add);
  }
  return [...keys.values()];
}
