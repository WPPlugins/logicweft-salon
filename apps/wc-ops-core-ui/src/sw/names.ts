/**
 * Cache and message names of a plugin's service worker (core ADR-001 §7), derived from one prefix so two
 * plugins' apps never share a cache. Plattivo's prefix `plattivo` gives the names its installed apps already use
 * (`plattivo-shell`, `plattivo-snapshots`, `plattivo-images`, `plattivo:cache-shell`, `plattivo:forget`).
 */
export interface WorkerNames {
  shellCache: string;
  snapshotCache: string;
  imageCache: string;
  /** Caches holding the user's data, deleted on log out (images are not). */
  caches: readonly string[];
  /** Page → worker: store the shell now. */
  cacheShellMessage: string;
  /** Page → worker: delete the user's caches and stop writing them. */
  forgetMessage: string;
}

export function workerNames(prefix: string): WorkerNames {
  if (!/^[a-z][a-z0-9-]*$/.test(prefix)) throw new Error('Invalid worker prefix.');
  const shellCache = `${prefix}-shell`;
  const snapshotCache = `${prefix}-snapshots`;
  return {
    shellCache,
    snapshotCache,
    imageCache: `${prefix}-images`,
    caches: [shellCache, snapshotCache],
    cacheShellMessage: `${prefix}:cache-shell`,
    forgetMessage: `${prefix}:forget`,
  };
}
