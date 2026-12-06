import type { Booked } from './book';
import type { BasketLine } from './menu';
import { endpoint } from './rest';

/** `GET logicweft-salon/v1/public/appointment` (ManageController, ADR-028): the booking behind a signed link. */
export interface ManageView extends Omit<Booked, 'payment' | 'payUrl'> {
  staffId: number;
  timezone: string;
  /** Whether the client may still cancel or reschedule online (status open and before the window closes). */
  canChange: boolean;
  /** The last moment to change online, UTC ISO 8601. */
  deadline: string;
  /** Cancellation window in hours, 0 for none. */
  window: number;
  basket: BasketLine[];
  manageUrl: string;
  /** The calendar file (RFC 5545 text). */
  ics: string;
  googleUrl: string;
  /** What is paid and due (Payment::summary, ADR-056). */
  money?: Money;
  /** After the window: whether a late cancellation is allowed online and at what fee (ADR-056). */
  late?: { allowed: boolean; feeText: string; note: string };
}

/** Payment::summary(): decimal strings with display text, money lines, notes and a pay link. */
export interface Money {
  paid: string;
  paidText: string;
  due: string;
  dueText: string;
  lines: { label: string; amount: string; amountText: string }[];
  notes: string[];
  payUrl: string;
}

/** The link's order and token, from `#logicweft-salon-manage=<order>.<token>`. */
export interface ManageKey {
  order: number;
  token: string;
}

export const FRAGMENT = 'logicweft-salon-manage';

export function parseFragment(hash: string): ManageKey | null {
  const match = new RegExp(`(?:^#|&)${FRAGMENT}=(\\d+)\\.([a-f0-9]{32})(?:&|$)`).exec(hash);
  if (!match) return null;
  return { order: Number(match[1]), token: match[2] ?? '' };
}

/** A rebooking from My Account (plan B7, ADR-031): `#logicweft-salon-rebook=<staff>:<service>.<variant>.<addon,addon>;…`. */
export interface Rebook {
  staff: number;
  basket: BasketLine[];
}

export const REBOOK_FRAGMENT = 'logicweft-salon-rebook';

export function parseRebook(hash: string): Rebook | null {
  const match = new RegExp(`(?:^#|&)${REBOOK_FRAGMENT}=(\\d+):([\\d.,;]+)(?:&|$)`).exec(hash);
  if (!match) return null;
  const basket: BasketLine[] = [];
  for (const line of (match[2] ?? '').split(';')) {
    const [service, variant, addons] = line.split('.');
    if (!service || !/^\d+$/.test(service)) continue;
    basket.push({
      service: Number(service),
      variant: Number(variant || 0),
      addons: (addons ?? '').split(',').filter((a) => /^\d+$/.test(a)).map(Number),
    });
  }
  return basket.length ? { staff: Number(match[1]), basket } : null;
}

/** A refusal from the manage routes: code (e.g. `logicweft_salon_window_closed`) and the server's message. */
export class ManageError extends Error {
  constructor(
    readonly code: string,
    message: string,
  ) {
    super(message);
  }
}

async function answer(response: Response): Promise<ManageView> {
  const body: unknown = await response.json().catch(() => null);
  const record = body && typeof body === 'object' ? (body as Record<string, unknown>) : {};
  if (!response.ok) {
    throw new ManageError(
      typeof record.code === 'string' ? record.code : 'logicweft_salon_not_saved',
      typeof record.message === 'string' ? record.message : '',
    );
  }
  return record as unknown as ManageView;
}

export async function fetchManage(restRoot: string, key: ManageKey, signal?: AbortSignal): Promise<ManageView> {
  const url = endpoint(restRoot, 'public/appointment');
  url.searchParams.set('order', String(key.order));
  url.searchParams.set('token', key.token);
  return answer(await fetch(url, { signal, credentials: 'same-origin' }));
}

/** Cancel or reschedule, with the REST nonce so no change is nonce-less (CLAUDE.md). */
export async function change(
  restRoot: string,
  nonce: string,
  key: ManageKey,
  action: 'cancel' | 'reschedule',
  extra: { start?: string; staff?: number; acceptFee?: boolean } = {},
): Promise<ManageView> {
  const response = await fetch(endpoint(restRoot, `public/appointment/${action}`), {
    method: 'POST',
    credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': nonce },
    body: JSON.stringify({ order: key.order, token: key.token, ...extra }),
  });
  return answer(response);
}

/** Saves the calendar file through a Blob link (Apple Calendar, Outlook and any ICS app). */
export function downloadIcs(ics: string, name: string): void {
  const url = URL.createObjectURL(new Blob([ics], { type: 'text/calendar;charset=utf-8' }));
  const link = document.createElement('a');
  link.href = url;
  link.download = name;
  document.body.appendChild(link);
  link.click();
  link.remove();
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}
