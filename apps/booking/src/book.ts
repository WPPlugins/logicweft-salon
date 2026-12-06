import type { PaymentMethod } from './config';
import type { Options } from './addons/registry';
import type { BasketLine } from './menu';

/** What the client types in step 3. */
export interface Guest {
  name: string;
  phone: string;
  email: string;
  notes: string;
  policy: boolean;
  payment: PaymentMethod;
}

/** The appointment the Store API answers with (`extensions['logicweft-salon'].booking`, StoreApiBooking). */
export interface Booked {
  id: number;
  number: string;
  start: string;
  end: string;
  staff: string;
  services: string[];
  total: string;
  status: string;
  /** What the server settled on (plan B5). */
  payment: PaymentMethod;
  /** The WooCommerce order pay page for a prepaying client, else ''. */
  payUrl: string;
  /** Plan B6: the signed manage link, the calendar file and the Google Calendar link. */
  manageUrl: string;
  ics: string;
  googleUrl: string;
  canChange: boolean;
  /** A course's next session, when an add-on suggests one (ADR-062): empty `text` shows nothing. */
  next?: NextSession;
}

/** `next` on a booking: the suggested day (Y-m-d) or '', a plain line, and a link on this site or ''. */
export interface NextSession {
  date: string;
  text: string;
  url: string;
}

/** A refusal: the Store API error code (e.g. `logicweft_salon_slot_taken`) and the server's translated message. */
export class BookingError extends Error {
  constructor(
    readonly code: string,
    message: string,
  ) {
    super(message);
  }
}

/** Which form field a refusal code belongs to, or null for the form as a whole. */
export function fieldOf(code: string): keyof Guest | null {
  if (code === 'logicweft_salon_name_required' || code === 'logicweft_salon_invalid_name') return 'name';
  if (code === 'logicweft_salon_bad_phone' || code === 'logicweft_salon_invalid_phone') return 'phone';
  if (code === 'logicweft_salon_bad_email' || code === 'logicweft_salon_invalid_email') return 'email';
  if (code === 'logicweft_salon_invalid_notes') return 'notes';
  if (code === 'logicweft_salon_policy_required' || code === 'logicweft_salon_invalid_policy') return 'policy';
  return null;
}

/**
 * The Store API's refusals of its own nonce: missing, or no longer valid because a page cache served the page after
 * the nonce printed into it had expired.
 */
const NONCE_REFUSALS = ['woocommerce_rest_missing_nonce', 'woocommerce_rest_invalid_nonce'];

/**
 * Books through the Store API (`POST cart/extensions`, namespace `logicweft-salon`) with its nonce, so nothing reaches the
 * server without one (CLAUDE.md). When the Store API refuses the nonce, its answer carries a fresh one in the `Nonce`
 * header: the booking is sent once more with that, so a guest on a cached page can still book.
 */
export async function book(
  storeApi: string,
  nonce: string,
  basket: BasketLine[],
  staff: number,
  start: string,
  guest: Guest,
  locale = '',
  options: Options = {},
): Promise<Booked> {
  const payload = JSON.stringify({
    namespace: 'logicweft-salon',
    data: {
      basket: basket.map((line) => ({ service: line.service, variant: line.variant, addons: line.addons })),
      staff,
      start,
      name: guest.name.trim(),
      phone: guest.phone.trim(),
      email: guest.email.trim(),
      notes: guest.notes.trim(),
      policy: guest.policy,
      payment: guest.payment,
      // The manage link comes back to this page (ADR-028); the server keeps it only when it is on the site.
      page: window.location.href.split('#')[0],
      // Answers and emails in the page's language (ADR-046).
      locale,
      // An add-on's choices, sanitized by the schema it declared (ADR-070).
      ...(Object.keys(options).length > 0 ? { options } : {}),
    },
  });
  const send = async (value: string): Promise<{ response: Response; record: Record<string, unknown> }> => {
    const response = await fetch(`${storeApi}cart/extensions`, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', Nonce: value },
      body: payload,
    });
    const body: unknown = await response.json().catch(() => null);
    return { response, record: body && typeof body === 'object' ? (body as Record<string, unknown>) : {} };
  };
  let { response, record } = await send(nonce);
  if (!response.ok && typeof record.code === 'string' && NONCE_REFUSALS.includes(record.code)) {
    const fresh = response.headers.get('Nonce');
    if (fresh && fresh !== nonce) ({ response, record } = await send(fresh));
  }
  if (!response.ok) {
    throw new BookingError(
      typeof record.code === 'string' ? record.code : 'logicweft_salon_not_saved',
      typeof record.message === 'string' ? record.message : '',
    );
  }
  const extensions = record.extensions as Record<string, { booking?: Booked | null }> | undefined;
  const booked = extensions?.['logicweft-salon']?.booking;
  if (!booked) throw new BookingError('logicweft_salon_not_saved', '');
  return booked;
}
