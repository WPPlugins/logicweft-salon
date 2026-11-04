/**
 * Optional SSE live updates (ADR-041). The stream only says "poll now": a `changes` message pokes the core
 * poller, and while the stream is connected the poller waits at least 30 s (the safety net). No `hello`
 * within 5 s, or an error, closes the stream and the normal 3 s / 15 s polling resumes; after three failures
 * in a row the page stops trying.
 */
import type { FeedPoller } from '@logicweft/wc-ops-core-ui';

export const SAFETY_NET_MS = 30_000;
export const HELLO_MS = 5_000;
export const MAX_FAILURES = 3;

interface Source {
  addEventListener(type: string, listener: (event: { data?: unknown }) => void): void;
  close(): void;
  onerror: (() => void) | null;
}

export interface PushOptions {
  /** `push.url` from the config; null or undefined when SSE is off. */
  url: string | null | undefined;
  location: number;
  since: () => number;
  open?: (url: string) => Source;
  setTimer?: (run: () => void, ms: number) => unknown;
  clearTimer?: (handle: unknown) => void;
}

export class PushChannel {
  private source: Source | null = null;
  private connected = false;
  private failures = 0;
  private timer: unknown = null;
  private retry: unknown = null;
  private stopped = false;
  private poller: Pick<FeedPoller, 'poke'> | null = null;
  private readonly open: (url: string) => Source;
  private readonly setTimer: (run: () => void, ms: number) => unknown;
  private readonly clearTimer: (handle: unknown) => void;

  constructor(private readonly options: PushOptions) {
    this.open = options.open ?? ((url) => new EventSource(url, { withCredentials: true }) as unknown as Source);
    this.setTimer = options.setTimer ?? ((run, ms) => setTimeout(run, ms));
    this.clearTimer = options.clearTimer ?? ((h) => clearTimeout(h as ReturnType<typeof setTimeout>));
  }

  /** The poller's `schedule`: stretched to the safety net while the stream is up. */
  readonly schedule = (run: () => void, ms: number): unknown =>
    this.setTimer(run, this.connected ? Math.max(ms, SAFETY_NET_MS) : ms);

  get live(): boolean {
    return this.connected;
  }

  start(poller: Pick<FeedPoller, 'poke'>): void {
    this.poller = poller;
    if (this.options.url) this.connect();
  }

  stop(): void {
    this.stopped = true;
    this.close();
    if (this.retry !== null) this.clearTimer(this.retry);
    this.retry = null;
  }

  private connect(): void {
    if (this.stopped || !this.options.url) return;
    const url = new URL(this.options.url, window.location.href);
    url.searchParams.set('location', String(this.options.location));
    url.searchParams.set('since', String(this.options.since()));
    const source = this.open(url.toString());
    this.source = source;
    this.timer = this.setTimer(() => this.fail(), HELLO_MS);
    source.addEventListener('hello', () => {
      if (this.timer !== null) this.clearTimer(this.timer);
      this.timer = null;
      this.connected = true;
      this.failures = 0;
    });
    // EventSource reconnects with the URL's first `since`, so poke only when the feed is ahead of the poller.
    source.addEventListener('changes', (event) => {
      if (Number(event.data) > this.options.since()) this.poller?.poke();
    });
    // The server closes each stream after ~25 s; EventSource reconnects by itself and sends hello again.
    source.onerror = () => {
      if (!this.connected) {
        if (this.timer === null) this.fail();
        return;
      }
      this.connected = false;
      this.timer = this.setTimer(() => this.fail(), HELLO_MS + 3_000);
    };
  }

  private fail(): void {
    const wasLive = this.connected;
    this.close();
    this.failures++;
    if (wasLive) this.poller?.poke();
    if (this.failures < MAX_FAILURES && !this.stopped) {
      this.retry = this.setTimer(() => {
        this.retry = null;
        this.connect();
      }, SAFETY_NET_MS);
    }
  }

  private close(): void {
    if (this.timer !== null) this.clearTimer(this.timer);
    this.timer = null;
    this.source?.close();
    this.source = null;
    this.connected = false;
  }
}
