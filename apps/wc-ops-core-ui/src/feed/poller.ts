/**
 * The change-feed client (core ADR-001 §6, from Plattivo ADR-004 and ADR-051 §4): polls the plugin's
 * `/changes` every 3 s while visible and 15 s while hidden, doubles the wait after each error up to 60 s,
 * asks again at once after a full page, and sends `If-None-Match: "<position>"` so an unchanged feed
 * costs a 304. While the plugin's live updates are connected (a push transport that only says "poll now",
 * ADR-001 §5) it waits 30 s as a safety net and the plugin pokes it on each push (Plattivo ADR-092 §4).
 */
export interface FeedEvent {
  seq: number;
  type: string;
  entity: string;
  entity_id: number;
  payload: Record<string, unknown>;
  created_at: string;
}

export interface FeedPage {
  events: FeedEvent[];
  latest_seq: number;
  reset: boolean;
}

export const VISIBLE_MS = 3_000;
export const HIDDEN_MS = 15_000;
export const MAX_MS = 60_000;
/** The safety-net wait while live updates are connected. */
export const LIVE_MS = 30_000;
/** Events per page (the server's `ChangeFeed::PAGE`). */
export const PAGE = 200;

export interface PollerOptions {
  /** `/changes?since=` with the ETag; null for a 304. */
  fetch: (since: number, etag: string) => Promise<FeedPage | null>;
  /** New events (in order), or `reset` when the feed was pruned past `since`. */
  onEvents: (events: FeedEvent[], reset: boolean) => void;
  visible: () => boolean;
  /** Whether live updates are connected (then the poll is only a safety net). */
  live?: () => boolean;
  schedule?: (run: () => void, ms: number) => unknown;
  cancel?: (handle: unknown) => void;
}

/** The wait before the next poll. */
export function delay(visible: boolean, failures: number, live = false): number {
  const base = live ? LIVE_MS : visible ? VISIBLE_MS : HIDDEN_MS;
  return failures === 0 ? base : Math.min(MAX_MS, base * 2 ** failures);
}

export class FeedPoller {
  private since = 0;
  private failures = 0;
  private handle: unknown = null;
  private running = false;
  private busy = false;
  private readonly schedule: (run: () => void, ms: number) => unknown;
  private readonly cancel: (handle: unknown) => void;

  constructor(private readonly options: PollerOptions) {
    this.schedule = options.schedule ?? ((run, ms) => setTimeout(run, ms));
    this.cancel =
      options.cancel ?? ((handle) => clearTimeout(handle as ReturnType<typeof setTimeout>));
  }

  start(since: number): void {
    this.since = since;
    this.running = true;
    this.next(0);
  }

  stop(): void {
    this.running = false;
    if (this.handle !== null) this.cancel(this.handle);
    this.handle = null;
  }

  /** Poll now (tab shown again, back online). */
  poke(): void {
    if (!this.running) return;
    this.failures = 0;
    this.next(0);
  }

  get position(): number {
    return this.since;
  }

  private next(ms: number): void {
    if (this.handle !== null) this.cancel(this.handle);
    this.handle = this.schedule(() => {
      this.handle = null;
      void this.tick();
    }, ms);
  }

  async tick(): Promise<void> {
    if (!this.running || this.busy) return;
    this.busy = true;
    let full = false;
    try {
      const page = await this.options.fetch(this.since, `"${this.since}"`);
      this.failures = 0;
      if (page) {
        if (page.reset) {
          this.since = page.latest_seq;
          this.options.onEvents([], true);
        } else if (page.events.length > 0) {
          full = page.events.length >= PAGE;
          this.since = full ? (page.events.at(-1)?.seq ?? page.latest_seq) : page.latest_seq;
          this.options.onEvents(page.events, false);
        } else {
          this.since = Math.max(this.since, page.latest_seq);
        }
      }
    } catch {
      this.failures++;
    } finally {
      this.busy = false;
    }
    if (this.running)
      this.next(full ? 0 : delay(this.options.visible(), this.failures, this.options.live?.() ?? false));
  }
}
