import { endpoint } from './rest';

/** `GET logicweft-salon/v1/public/services` (ServiceMenu, ADR-017). Money is a decimal string. */
export interface Currency {
  code: string;
  symbol: string;
  position: 'left' | 'right' | 'left_space' | 'right_space';
  decimals: number;
  decimalSeparator: string;
  thousandSeparator: string;
}

export interface Variant {
  id: number;
  name: string;
  duration: number;
  price: string;
}

export interface Service {
  id: number;
  name: string;
  description: string;
  categories: string[];
  duration: number;
  price: string;
  fromPrice: string;
  from: boolean;
  staff: string[];
  image: string;
  variants: Variant[];
  addons: number[];
  /** Booked on its own: it needs a team or a room, and the engine chains neither (ADR-069 §6). */
  alone?: boolean;
}

export interface Addon {
  id: number;
  name: string;
  minutes: number;
  price: string;
  services: number[];
}

export interface Menu {
  currency: Currency;
  categories: Array<{ slug: string; name: string }>;
  services: Service[];
  addons: Addon[];
}

/** A service in the basket: its variant (when it has variants) and the add-ons ticked under it. */
export interface BasketLine {
  service: number;
  variant: number;
  addons: number[];
}

export async function fetchMenu(restRoot: string, category: string, signal?: AbortSignal): Promise<Menu> {
  const url = endpoint(restRoot, 'public/services');
  if (category) url.searchParams.set('category', category);
  const response = await fetch(url, { signal, credentials: 'same-origin' });
  if (!response.ok) throw new Error(`Menu ${response.status}`);
  return (await response.json()) as Menu;
}

/** Duration and price of one line, in minutes and minor units. */
export function lineTotals(
  line: BasketLine,
  menu: Menu,
  toMinor: (amount: string) => number,
): { minutes: number; minor: number; addons: number } {
  const service = menu.services.find((s) => s.id === line.service);
  if (!service) return { minutes: 0, minor: 0, addons: 0 };
  const variant = service.variants.find((v) => v.id === line.variant);
  let minutes = variant ? variant.duration : service.duration;
  let minor = toMinor(variant ? variant.price : service.price);
  let addons = 0;
  for (const id of line.addons) {
    const addon = menu.addons.find((a) => a.id === id);
    if (!addon || !service.addons.includes(id)) continue;
    minutes += addon.minutes;
    minor += toMinor(addon.price);
    addons += 1;
  }
  return { minutes, minor, addons };
}

export function basketTotals(basket: BasketLine[], menu: Menu, toMinor: (amount: string) => number) {
  return basket.reduce(
    (sum, line) => {
      const t = lineTotals(line, menu, toMinor);
      return { minutes: sum.minutes + t.minutes, minor: sum.minor + t.minor, addons: sum.addons + t.addons };
    },
    { minutes: 0, minor: 0, addons: 0 },
  );
}
