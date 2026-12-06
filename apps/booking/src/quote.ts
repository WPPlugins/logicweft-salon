import type { Options } from './addons/registry';
import type { BasketLine } from './menu';
import { endpoint } from './rest';

/** One way to pay (`Payment::options()`): what is paid now and what is left, with plain-text notes. */
export interface PayOption {
  id: string;
  label: string;
  amount: string;
  amountText: string;
  balance: string;
  balanceText: string;
  notes: string[];
}

/** `GET logicweft-salon/v1/public/quote` (QuoteController, ADR-056): no client detail is sent or returned. */
export interface Quote {
  subtotal: string;
  subtotalText: string;
  options: PayOption[];
  policy: string[];
}

/** The salon's own options, which keep the widget's own words. */
export const OWN = ['online', 'salon'];

/**
 * Asks for the quote. A signed-in visitor sends the REST nonce (`restNonce`), so WordPress knows who is asking and an
 * add-on can offer them their own options (their packages, their wallet); without it they are asked as a guest. A
 * nonce gone stale on a cached page is refused (403): the quote is then asked again without it.
 */
export async function fetchQuote(
  restRoot: string,
  basket: BasketLine[],
  staff: number,
  start: string,
  signal?: AbortSignal,
  restNonce = '',
  options: Options = {},
): Promise<Quote> {
  const url = endpoint(restRoot, 'public/quote');
  url.searchParams.set('basket', JSON.stringify(basket.map((line) => ({ service: line.service, variant: line.variant, addons: line.addons }))));
  url.searchParams.set('staff', String(staff));
  url.searchParams.set('start', start);
  // An add-on's choices (a party, places in a class) can change the price (1.5.1).
  if (Object.keys(options).length > 0) url.searchParams.set('options', JSON.stringify(options));
  let response = await fetch(url, { signal, credentials: 'same-origin', headers: restNonce ? { 'X-WP-Nonce': restNonce } : {} });
  if (restNonce && response.status === 403) response = await fetch(url, { signal, credentials: 'same-origin' });
  if (!response.ok) throw new Error(String(response.status));
  return (await response.json()) as Quote;
}

/** Whether the client has to choose: more than one option, or one an add-on offered. */
export function mustChoose(options: PayOption[]): boolean {
  return options.length > 1 || (options.length === 1 && !OWN.includes(options[0]?.id ?? ''));
}
