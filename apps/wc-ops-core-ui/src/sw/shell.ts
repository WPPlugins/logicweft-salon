/**
 * The service worker's rules for the app shell (core ADR-001 §6, from Plattivo ADR-015 and its 4.6
 * amendment): navigations are network first; one signed-in shell copy per scope is kept and served for
 * every app URL when the network fails or is slow.
 */

/**
 * A shell response worth keeping: a 200 HTML page served at the app URL itself, not a redirect to the
 * login page or an error.
 */
export function isShell(
  response: Pick<Response, 'ok' | 'redirected' | 'status' | 'headers'>,
): boolean {
  return (
    response.ok &&
    response.status === 200 &&
    !response.redirected &&
    (response.headers.get('content-type') ?? '').includes('text/html')
  );
}

export const NAVIGATION_TIMEOUT_MS = 4_000;

export interface NavigationDeps {
  /** The navigation request over the network. */
  fetch: () => Promise<Response>;
  /** Stores a response when it is a shell. */
  keep: (response: Response) => Promise<void>;
  /** The stored shell copy, if any. */
  cached: () => Promise<Response | undefined>;
  timeoutMs?: number;
  sleep?: (ms: number) => Promise<void>;
}

/**
 * Network first: the network's answer (kept when it is a shell), the stored copy when the network takes
 * longer than the timeout and a copy exists, or the stored copy when the network fails.
 */
export async function networkFirstShell(deps: NavigationDeps): Promise<Response> {
  const sleep = deps.sleep ?? ((ms: number) => new Promise<void>((done) => setTimeout(done, ms)));
  const network = deps.fetch().then(async (response) => {
    await deps.keep(response);
    return response;
  });
  // When the stored copy wins the race, a later network failure is nobody's error.
  network.catch(() => undefined);
  const slow = sleep(deps.timeoutMs ?? NAVIGATION_TIMEOUT_MS).then(deps.cached);
  try {
    const first = await Promise.race([network, slow]);
    return first ?? (await network);
  } catch (error) {
    const shell = await deps.cached();
    if (shell) return shell;
    throw error;
  }
}
