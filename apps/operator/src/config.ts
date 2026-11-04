import type { ServerScreen } from '@logicweft/wc-ops-core-ui';

/** `LOGICWEFT_SALON_CONFIG`, printed by the shell (core keys plus LogicWeft\Salon\Operator\App::config()). */
export interface Config {
  siteUrl: string;
  restRoot: string;
  nonce: string;
  appPath: string;
  appUrl: string;
  swUrl: string | null;
  version: string;
  screens: ServerScreen[];
  user: { id: number; name: string; role: string };
  caps: string[];
  logoutUrl: string;
  locale: string;
  /** Play the new-booking sound (setting operator_new_booking_sound). */
  sound?: boolean;
  /** LogicWeft Salon → Appearance (ADR-043): colour mode (auto, light, dark) and the font class for the root. */
  appearance?: { mode: string; fontClass: string };
  /** SSE live updates (ADR-041); null when the app only polls. */
  push?: { url: string } | null;
  /** Words, translated on the server in the user's locale. */
  strings: Record<string, string>;
}

export function readConfig(host: object = window): Config {
  const config = (host as { LOGICWEFT_SALON_CONFIG?: Config }).LOGICWEFT_SALON_CONFIG;
  if (!config) throw new Error('LOGICWEFT_SALON_CONFIG is missing.');
  return config;
}

/** A translated word; the key itself when the server sent none. */
export function t(config: Pick<Config, 'strings'>, key: string): string {
  return config.strings[key] ?? key;
}

/** The app route of a URL path: `/salon-app/account` → `/account`; the app root → `/`. */
export function routeOf(pathname: string, appPath: string): string {
  if (!pathname.startsWith(appPath)) return '/';
  const rest = pathname.slice(appPath.length).replace(/\/+$/, '');
  return `/${rest}`;
}
