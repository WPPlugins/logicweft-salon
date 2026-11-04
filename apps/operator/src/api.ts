import type { Config } from './config';

/** An error the server answered with; `status` lets the core offline queue tell refusals from network failures. */
export class ApiError extends Error {
  constructor(
    message: string,
    readonly status: number,
  ) {
    super(message);
  }
}

/** A `logicweft-salon/v1` request with the REST nonce. Resolves null for a 304. */
export async function api<T>(
  config: Pick<Config, 'restRoot' | 'nonce'>,
  path: string,
  init: { method?: string; body?: unknown; headers?: Record<string, string> } = {},
): Promise<T | null> {
  const url = new URL(config.restRoot + path.replace(/^\//, ''), window.location.href);
  const response = await fetch(url.toString(), {
    method: init.method ?? 'GET',
    credentials: 'same-origin',
    headers: {
      'X-WP-Nonce': config.nonce,
      ...(init.body === undefined ? {} : { 'Content-Type': 'application/json' }),
      ...init.headers,
    },
    body: init.body === undefined ? undefined : JSON.stringify(init.body),
  });
  if (response.status === 304) return null;
  const json = (await response.json().catch(() => null)) as { message?: string } | null;
  if (!response.ok) throw new ApiError(json?.message ?? response.statusText, response.status);
  return json as T;
}
