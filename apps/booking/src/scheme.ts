/**
 * Colour mode of a booking mount (ADR-043): PHP sets `data-lws-mode` (light, dark, auto, theme) and, for dark,
 * `data-theme` already. Auto follows the device; theme reads the page: a `dark` class or `data-theme`/`data-mode`
 * on html or body, else the luminance of the body's background.
 */
export type Mode = 'light' | 'dark' | 'auto' | 'theme';

export function luminance(color: string): number | null {
  const m = color.match(/rgba?\(\s*(\d+)[,\s]+(\d+)[,\s]+(\d+)(?:[,\s/]+([\d.]+))?/);
  if (!m || (m[4] !== undefined && Number(m[4]) === 0)) return null;
  const [r = 0, g = 0, b = 0] = [m[1], m[2], m[3]].map((c) => {
    const v = Number(c) / 255;
    return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4;
  });
  return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

export function themeIsDark(doc: Document = document): boolean {
  for (const el of [doc.documentElement, doc.body]) {
    if (!el) continue;
    if (el.classList.contains('dark') || el.classList.contains('is-dark-theme')) return true;
    if (['dark'].includes(el.getAttribute('data-theme') ?? '') || el.getAttribute('data-mode') === 'dark') return true;
  }
  const lum = doc.body ? luminance(getComputedStyle(doc.body).backgroundColor) : null;
  return lum !== null && lum < 0.2;
}

export function resolveScheme(mode: string | undefined, prefersDark: boolean, doc: Document = document): 'light' | 'dark' {
  if (mode === 'dark') return 'dark';
  if (mode === 'auto') return prefersDark ? 'dark' : 'light';
  if (mode === 'theme') return themeIsDark(doc) ? 'dark' : 'light';
  return 'light';
}

/** Sets `data-theme` on the mount and keeps it current when the device or the theme switches. */
export function applyScheme(el: HTMLElement): void {
  const mode = el.dataset.lwsMode;
  if (mode !== 'auto' && mode !== 'theme') return;
  const media = typeof window.matchMedia === 'function' ? window.matchMedia('(prefers-color-scheme: dark)') : null;
  const apply = () => {
    if (resolveScheme(mode, media?.matches ?? false) === 'dark') el.setAttribute('data-theme', 'dark');
    else el.removeAttribute('data-theme');
  };
  apply();
  if (mode === 'auto') media?.addEventListener?.('change', apply);
  if (mode === 'theme' && typeof MutationObserver !== 'undefined') {
    const watch = new MutationObserver(apply);
    for (const target of [document.documentElement, document.body]) {
      if (target) watch.observe(target, { attributes: true, attributeFilter: ['class', 'data-theme', 'data-mode'] });
    }
  }
}
