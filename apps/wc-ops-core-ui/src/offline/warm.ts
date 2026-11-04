/**
 * Offline readiness on the page side (core ADR-001 §6, from Plattivo ADR-015's 4.6 amendment). On a first
 * visit the shell and `/me` load before the service worker controls the page, so nothing is cached; once it
 * takes control the page asks it to store the shell and requests `/me` again through it (a request of its
 * own: a query refetch would join the first, uncontrolled request when that is still running). Logging out
 * deletes the caches and the stored data, so the next person on a shared device does not see them.
 */
import type { WorkerNames } from '../sw/names';

type Container = Pick<ServiceWorkerContainer, 'controller' | 'addEventListener'>;

export function warmWhenControlled(
  container: Container,
  names: Pick<WorkerNames, 'cacheShellMessage'>,
  requestMe: () => void,
): void {
  const warm = () => {
    container.controller?.postMessage({ type: names.cacheShellMessage });
    requestMe();
  };
  if (container.controller) {
    warm();
    return;
  }
  container.addEventListener('controllerchange', warm, { once: true });
}

export interface ForgetOptions {
  names: Pick<WorkerNames, 'forgetMessage' | 'caches'>;
  container?: Pick<ServiceWorkerContainer, 'controller'> | undefined;
  caches?: Pick<CacheStorage, 'delete'> | undefined;
  /** The plugin's stored data: the offline queue, snapshots. */
  stores?: readonly { clear(): Promise<unknown> }[];
}

/** Forget this user's offline data before logging out. Never throws. */
export async function forgetOfflineData(options: ForgetOptions): Promise<void> {
  try {
    // The worker also stops writing, so a response still in flight cannot refill the caches.
    options.container?.controller?.postMessage({ type: options.names.forgetMessage });
    if (options.caches) {
      const storage = options.caches;
      await Promise.all(options.names.caches.map((name) => storage.delete(name)));
    }
    await Promise.all((options.stores ?? []).map((store) => store.clear()));
  } catch {
    // Logging out must still work.
  }
}
