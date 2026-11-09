/** What PHP puts on each mount (`data-lws-booking`, BookingApp::render) and on the page (`window.LOGICWEFT_SALON_BOOKING`). */

/** Page-wide: the same for every mount, so a page with two widgets shares one. */
export interface PageConfig {
  restRoot: string;
  storeApi: string;
  /** Store API nonce (`wc_store_api`). */
  nonce: string;
  /** REST nonce (`wp_rest`) for the manage link's changes (ADR-028), and the quote of a signed-in client. */
  restNonce: string;
  /** Whether the visitor is signed in: the quote is then asked with the nonce, so an add-on can offer them their own options. */
  signedIn?: boolean;
  version: string;
  /** BCP 47 locale for dates and times (`determine_locale()`). */
  locale: string;
  /** Payment choices the salon allows, in order (Payment::methods, plan B5). */
  payments: PaymentMethod[];
  /** Brand assets from LogicWeft Salon → Appearance ('' when not set; ADR-043). */
  logoUrl?: string;
  coverUrl?: string;
  salonName?: string;
  /** Every word the widget shows, translated by PHP (`__()`, text domain `logicweft-salon`). */
  labels: Labels;
}

/** `online` and `salon` are the salon's own; an add-on may offer others (e.g. a deposit) through the quote. */
export type PaymentMethod = string;

export interface Labels {
  steps: [string, string, string];
  /** "Step %1$d of %2$d" with the numbers already in place is built here, so PHP sends the pattern. */
  stepOf: string;
  stepHeadings: [string, string, string];
  loading: string;
  empty: string;
  back: string;
  next: string;
  services: ServiceLabels;
  time: TimeLabels;
  confirm: ConfirmLabels;
  manage: ManageLabels;
}

/** The confirmation's calendar links and the manage screen (plan B6, ADR-028). */
export interface ManageLabels {
  heading: string;
  loading: string;
  badLink: string;
  error: string;
  number: string;
  when: string;
  stylist: string;
  services: string;
  total: string;
  status: string;
  statuses: Record<string, string>;
  addToCalendar: string;
  ics: string;
  google: string;
  manage: string;
  reschedule: string;
  cancel: string;
  /** "You can change or cancel online until %s." */
  changeUntil: string;
  windowClosed: string;
  cancelQuestion: string;
  cancelConfirm: string;
  keep: string;
  pickNew: string;
  moveConfirm: string;
  saving: string;
  cancelled: string;
  moved: string;
  bookAgain: string;
  paid: string;
  due: string;
  payBalance: string;
  /** A course's next session (ADR-062). */
  bookNext: string;
  lateCancel: string;
  lateQuestion: string;
  lateConfirm: string;
}

/** Step 3 (plan B4). */
export interface ConfirmLabels {
  when: string;
  stylist: string;
  anyone: string;
  services: string;
  total: string;
  details: string;
  name: string;
  phone: string;
  phoneHint: string;
  email: string;
  emailHint: string;
  notes: string;
  notesHint: string;
  policy: string;
  /** One paragraph each: the salon's text, the cancellation window, late-cancel and no-show wording. */
  policyText: string[];
  payment: string;
  payOnline: string;
  payOnlineHint: string;
  paySalon: string;
  paySalonHint: string;
  payNowLater: string;
  bookAndPay: string;
  toPayment: string;
  payPending: string;
  paidAtSalon: string;
  accept: string;
  book: string;
  booking: string;
  required: string;
  error: string;
  taken: string;
  chooseAgain: string;
  booked: string;
  bookedNote: string;
  number: string;
  bookAnother: string;
  /** A course's next session (ADR-062). */
  bookNext: string;
}

/** Step 2 (plan B3). */
export interface TimeLabels {
  stylist: string;
  anyone: string;
  anyoneNote: string;
  levels: Record<string, string>;
  dates: string;
  times: string;
  earlier: string;
  later: string;
  nextAvailable: string;
  noneThisWeek: string;
  dayWith: string;
  noSlots: string;
  finishes: string;
  processing: string;
  slotWith: string;
  total: string;
  pickTime: string;
  loadError: string;
  retry: string;
}

/** Step 1 (plan B2). Patterns carry `%s`/`%d` placeholders that `format()` fills. */
export interface ServiceLabels {
  /** Team and room services are booked on their own (ADR-069 §6). */
  alone?: string;
  aloneBlocked?: string;
  aloneInBasket?: string;
  categories: string;
  all: string;
  add: string;
  added: string;
  addLabel: string;
  removeLabel: string;
  addons: string;
  variant: string;
  minutes: string;
  plusMinutes: string;
  fromPrice: string;
  withStaff: string;
  anyStylist: string;
  serviceCount: string;
  servicesCount: string;
  addonCount: string;
  addonsCount: string;
  approxHours: string;
  approxMinutes: string;
  chooseTime: string;
  chooseTimeAria: string;
  basketEmpty: string;
  noServices: string;
  loadError: string;
  retry: string;
}

/** Per mount: block, shortcode and Elementor attributes. */
export interface MountConfig {
  /** Start on this service (product ID), or 0 for the menu. */
  service: number;
  /** Show only this category (product_cat slug), or ''. */
  category: string;
}

declare global {
  interface Window {
    LOGICWEFT_SALON_BOOKING?: PageConfig;
  }
}

export function pageConfig(): PageConfig | null {
  const config = window.LOGICWEFT_SALON_BOOKING;
  return config && typeof config === 'object' && config.labels ? config : null;
}

/** Reads a mount's JSON; anything malformed gives the defaults rather than no widget. */
export function parseMount(raw: string | undefined): MountConfig {
  let data: unknown = null;
  try {
    data = raw ? JSON.parse(raw) : null;
  } catch {
    data = null;
  }
  const record = data && typeof data === 'object' ? (data as Record<string, unknown>) : {};
  const service = Number(record.service);
  return {
    service: Number.isInteger(service) && service > 0 ? service : 0,
    category: typeof record.category === 'string' ? record.category : '',
  };
}

/**
 * A showcase link's choice (Showcase::QUERY_SERVICE / QUERY_STAFF, ADR-045): `?logicweft_salon_service=` starts on that
 * service, `?logicweft_salon_staff=` preselects that stylist. Read only here, never by PHP.
 */
export function parseQuery(search: string): { service: number; staff: number } {
  const params = new URLSearchParams(search);
  const id = (key: string) => {
    const value = Number(params.get(key));
    return Number.isInteger(value) && value > 0 ? value : 0;
  };
  return { service: id('logicweft_salon_service'), staff: id('logicweft_salon_staff') };
}

/** sprintf for the two placeholders PHP's translators use: `%1$d`/`%2$d` (and plain `%d` in order). */
export function format(pattern: string, ...values: Array<string | number>): string {
  let next = 0;
  return pattern.replace(/%(?:(\d+)\$)?[ds]/g, (_, index?: string) =>
    String(values[index ? Number(index) - 1 : next++] ?? ''),
  );
}
