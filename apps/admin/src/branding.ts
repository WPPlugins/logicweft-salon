import { contrast, darken, lighten, mix } from './color';

/** Twin of src/Appearance/Branding.php (Plattivo's deriveBranding() plus the brand guard, ADR-043). */
export const MIN_CONTRAST = 4.5;
export const DARK_ON_BRAND = '#0b1f17';

export interface ThemeColours {
  brand: string;
  brandStrong: string;
  brandSoft: string;
  onBrand: string;
  brandText: string;
  ratios: { onBrand: number; text: number };
}

export interface Derived {
  brand: string;
  corrected: boolean;
  fallback: boolean;
  light: ThemeColours;
  dark: ThemeColours;
}

export interface DeriveOptions {
  surfaceLight?: string;
  surfaceDark?: string;
  inkLight?: string;
  inkDark?: string;
}

const round2 = (n: number): number => +n.toFixed(2);

export function deriveBranding(input: string, opts: DeriveOptions = {}): Derived {
  const surfaces = { light: opts.surfaceLight ?? '#faf7f2', dark: opts.surfaceDark ?? '#151311' };
  const inks = { light: opts.inkLight ?? '#1e1a16', dark: opts.inkDark ?? '#f2ece4' };

  let brand = input.toLowerCase();
  const asked = brand;
  let guard = 0;
  while (Math.max(contrast('#ffffff', brand), contrast(inks.light, brand)) < MIN_CONTRAST && guard++ < 20) {
    brand = darken(brand, 0.06);
  }

  let darkBrand = lighten(brand, 0.3);
  guard = 0;
  while (contrast(DARK_ON_BRAND, darkBrand) < MIN_CONTRAST && guard++ < 12) {
    darkBrand = lighten(darkBrand, 0.06);
  }

  let fallback = false;
  const derive = (theme: 'light' | 'dark'): ThemeColours => {
    const isDark = theme === 'dark';
    const b = isDark ? darkBrand : brand;
    const surface = surfaces[theme];
    const ink = inks[theme];
    const onBrand = contrast('#ffffff', b) >= MIN_CONTRAST ? '#ffffff' : isDark ? DARK_ON_BRAND : ink;
    let text = b;
    let steps = 0;
    while (contrast(text, surface) < MIN_CONTRAST && steps++ < 12) {
      text = isDark ? lighten(text, 0.04) : darken(text, 0.04);
    }
    if (contrast(text, surface) < MIN_CONTRAST) {
      text = ink;
      fallback = true;
    }
    return {
      brand: b,
      brandStrong: isDark ? lighten(b, 0.12) : darken(b, 0.12),
      brandSoft: mix(b, surface, 0.12),
      onBrand,
      brandText: text,
      ratios: { onBrand: round2(contrast(onBrand, b)), text: round2(contrast(text, surface)) },
    };
  };

  const light = derive('light');
  const dark = derive('dark');
  return { brand, corrected: asked !== brand, fallback, light, dark };
}
