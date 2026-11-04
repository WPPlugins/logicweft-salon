/**
 * Builds a plugin's Operator App service worker (core ADR-001 §6, from Plattivo's sw.ts): precache the
 * bundle; network-first shell with one stored copy per scope; cache-first images; stale-while-revalidate
 * snapshots (the requests the plugin names); forget on log out; take control at once.
 *
 * The plugin's own `sw.ts` calls it with `self.__WB_MANIFEST` written out, because Workbox's injectManifest
 * replaces that literal text in the plugin's entry and nowhere else:
 *
 *     createOperatorWorker(self, self.__WB_MANIFEST, { prefix: 'plattivo', isSnapshot });
 *
 * The worker is served from `/{slug}/sw.js?base=<asset URL>`; precache entries are relative to the built
 * assets, so they are resolved against `base` rather than the worker's own URL.
 */
import { ExpirationPlugin } from 'workbox-expiration';
import { cleanupOutdatedCaches, precacheAndRoute, type PrecacheEntry } from 'workbox-precaching';
import { NavigationRoute, registerRoute } from 'workbox-routing';
import { CacheFirst, StaleWhileRevalidate } from 'workbox-strategies';
import { workerNames, type WorkerNames } from './names';
import { isShell, networkFirstShell } from './shell';

export interface OperatorWorkerOptions {
  /** Cache and message prefix (`plattivo` for Plattivo, `logicweft-salon` for LogicWeft Salon). */
  prefix: string;
  /** Whether a REST path and query may be served from the snapshot cache (e.g. `/me`). */
  isSnapshot: (pathAndQuery: string) => boolean;
  /** Navigation timeout before the stored shell is used. */
  timeoutMs?: number;
  images?: { maxEntries: number; maxAgeSeconds: number };
}

export interface OperatorWorker {
  names: WorkerNames;
  /** Whether a log out stopped cache writes (until a signed-in shell loads again). */
  forgotten: () => boolean;
}

export function createOperatorWorker(
  scope: ServiceWorkerGlobalScope,
  manifest: ReadonlyArray<PrecacheEntry | string>,
  options: OperatorWorkerOptions,
): OperatorWorker {
  const names = workerNames(options.prefix);
  const base = new URL(scope.location.href).searchParams.get('base') ?? scope.location.href;

  precacheAndRoute(
    manifest.map((entry) =>
      typeof entry === 'string'
        ? new URL(entry, base).href
        : { ...entry, url: new URL(entry.url, base).href },
    ),
  );
  cleanupOutdatedCaches();

  /** The app's one shell copy, keyed by the scope (the app is a single page). */
  const shellKey = (): string => scope.registration.scope;

  /**
   * Set by a log out: nothing is written to the app caches until a signed-in shell loads again, so a
   * response still in flight cannot put the user's data back.
   */
  let forgotten = false;

  /**
   * Counts log outs. A shell is kept only when its request started after the last one: a shell fetched
   * before a log out and arriving after it must not undo it (and with it re-enable the snapshots).
   */
  let generation = 0;

  const keepShell = async (response: Response, startedAt: number): Promise<void> => {
    if (!isShell(response) || startedAt !== generation) return;
    forgotten = false;
    await (await scope.caches.open(names.shellCache)).put(shellKey(), response.clone());
  };

  /** The stored shell; reading never creates the cache (a log out may have just deleted it). */
  const cachedShell = async (): Promise<Response | undefined> =>
    scope.caches.match(shellKey(), { cacheName: names.shellCache });

  registerRoute(
    new NavigationRoute(({ request }) => {
      const startedAt = generation;
      return networkFirstShell({
        fetch: () => scope.fetch(request),
        keep: (response) => keepShell(response, startedAt),
        cached: cachedShell,
        ...(options.timeoutMs === undefined ? {} : { timeoutMs: options.timeoutMs }),
      });
    }),
  );

  /** The page asks for a shell copy once this worker controls it, or to forget everything. */
  scope.addEventListener('message', (event: ExtendableMessageEvent) => {
    const type = (event.data as { type?: unknown } | null)?.type;
    if (type === names.forgetMessage) {
      forgotten = true;
      generation += 1;
      event.waitUntil(Promise.all(names.caches.map((name) => scope.caches.delete(name))));
      return;
    }
    if (type !== names.cacheShellMessage) return;
    const startedAt = generation;
    event.waitUntil(
      scope
        .fetch(shellKey(), { credentials: 'include' })
        .then((response) => keepShell(response, startedAt))
        .catch(() => undefined),
    );
  });

  registerRoute(
    ({ request }) => request.destination === 'image',
    new CacheFirst({
      cacheName: names.imageCache,
      plugins: [new ExpirationPlugin(options.images ?? { maxEntries: 200, maxAgeSeconds: 30 * 86400 })],
    }),
  );

  registerRoute(
    ({ url }) => options.isSnapshot(decodeURIComponent(url.pathname + url.search)),
    new StaleWhileRevalidate({
      cacheName: names.snapshotCache,
      plugins: [{ cacheWillUpdate: async ({ response }) => (forgotten ? null : response) }],
    }),
  );

  scope.addEventListener('install', () => void scope.skipWaiting());
  scope.addEventListener('activate', (event: ExtendableEvent) => event.waitUntil(scope.clients.claim()));

  return { names, forgotten: () => forgotten };
}
