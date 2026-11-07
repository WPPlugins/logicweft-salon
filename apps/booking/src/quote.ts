import type { BasketLine } from './menu';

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

/** `GET logicweft-salon/v1/public/quote` (QuoteController, ADR-056): no client detail is sent. */
export interface Quote {
  subtotal: string;
  subtotalText: string;
  options: PayOption[];
  policy: string[];
}

/** The salon's own options, which keep the widget's own words. */
export const OWN = ['online', 'salon'];

export async function fetchQuote(restRoot: string, basket: BasketLine[], staff: number, start: string, signal?: AbortSignal): Promise<Quote> {
  const url = new URL('public/quote', restRoot);
  url.searchParams.set('basket', JSON.stringify(basket.map((line) => ({ service: line.service, variant: line.variant, addons: line.addons }))));
  url.searchParams.set('staff', String(staff));
  url.searchParams.set('start', start);
  const response = await fetch(url, { signal, credentials: 'same-origin' });
  if (!response.ok) throw new Error(String(response.status));
  return (await response.json()) as Quote;
}

/** Whether the client has to choose: more than one option, or one an add-on offered. */
export function mustChoose(options: PayOption[]): boolean {
  return options.length > 1 || (options.length === 1 && !OWN.includes(options[0]?.id ?? ''));
}
