/**
 * LogicWeft Salon → Appearance (ADR-043): the live preview and the image pickers. The preview re-derives the colours with
 * the twin of Branding and sets them as custom properties on the preview root; nothing is stored until Save.
 */
import '@logicweft-salon/ui/tokens.css';
import '@logicweft-salon/ui/components.css';
import './fonts.css';
import { contrast, mix } from './color';
import { deriveBranding } from './branding';

export interface AppearanceConfig {
  presets: Record<string, [string, string]>;
  themeSurface: string | null;
  themeRadius: number | null;
  labels: Record<string, string>;
}

const INK = '#1e1a16';
const SHAPES: Record<string, number> = { rounded: 10, pill: 999, square: 2 };
const FONTS: Record<string, string> = { theme: 'lws-font-theme', bundled: 'lws-font-lws', system: 'lws-font-system' };

export interface Look {
  preset: string;
  brand: string;
  surface: string;
  shape: string;
  cards: string;
  fonts: string;
}

/** The light surface for a choice, as Appearance::from_settings() picks it. */
export function surfaceFor(look: Look, config: AppearanceConfig): string {
  const tint = (config.presets[look.preset] ?? config.presets.sage)![1];
  if (look.surface === 'white') return '#ffffff';
  if (look.surface === 'theme' && config.themeSurface && contrast(INK, config.themeSurface) >= 4.5) return config.themeSurface;
  return tint;
}

/** The custom properties the preview root gets: the same values Appearance::css() prints. */
export function previewVars(look: Look, config: AppearanceConfig): Record<string, string> {
  const brand = look.preset === 'custom' ? look.brand : (config.presets[look.preset] ?? config.presets.sage)![0];
  const surface = surfaceFor(look, config);
  const d = deriveBranding(brand, { surfaceLight: surface }).light;
  const radius = SHAPES[look.shape] ?? config.themeRadius ?? 10;
  return {
    '--lws-brand': d.brand,
    '--lws-brand-strong': d.brandStrong,
    '--lws-brand-soft': d.brandSoft,
    '--lws-on-brand': d.onBrand,
    '--lws-brand-text': d.brandText,
    '--lws-surface': surface,
    '--lws-surface-sunken': mix(INK, surface, 0.06),
    '--lws-line': mix(INK, surface, 0.12),
    '--lws-line-strong': mix(INK, surface, 0.28),
    '--lws-focus': d.brandText,
    '--lws-radius-ctl': `${radius}px`,
  };
}

function value(form: HTMLFormElement, name: string): string {
  const field = form.elements.namedItem(name);
  if (field instanceof RadioNodeList) return field.value;
  return field instanceof HTMLInputElement || field instanceof HTMLSelectElement ? field.value : '';
}

export function readLook(form: HTMLFormElement): Look {
  return {
    preset: value(form, 'appearance_preset') || 'sage',
    brand: value(form, 'appearance_brand') || '#1e6b4f',
    surface: value(form, 'appearance_surface'),
    shape: value(form, 'appearance_shape'),
    cards: value(form, 'appearance_cards'),
    fonts: value(form, 'appearance_fonts'),
  };
}

const format = (pattern: string, arg: string): string => pattern.replace('%s', arg);

/** Applies the form's look to the preview and the derived swatches. */
export function render(form: HTMLFormElement, config: AppearanceConfig): void {
  const look = readLook(form);
  const preview = form.querySelector<HTMLElement>('[data-lws-preview]');
  if (preview) {
    for (const [name, v] of Object.entries(previewVars(look, config))) preview.style.setProperty(name, v);
    preview.classList.remove(...Object.values(FONTS));
    preview.classList.add(FONTS[look.fonts] ?? 'lws-font-theme');
    // Inline, so the preview wins over the saved card style in the appearance CSS.
    preview.querySelectorAll<HTMLElement>('.lws-card').forEach((card) => {
      card.style.borderColor = look.cards === 'bordered' ? 'var(--lws-line)' : 'transparent';
      card.style.boxShadow = look.cards === 'soft' ? 'var(--lws-shadow-sm)' : 'none';
      card.style.background = look.cards === 'flat' ? 'var(--lws-surface-sunken)' : 'var(--lws-surface-raised)';
    });
  }
  const brand = look.preset === 'custom' ? look.brand : (config.presets[look.preset] ?? config.presets.sage)![0];
  const d = deriveBranding(brand, { surfaceLight: surfaceFor(look, config) });
  const swatches = form.querySelector<HTMLElement>('[data-lws-derived]');
  if (swatches) {
    const l = config.labels;
    const items: [string, string][] = [
      [l.button ?? '', d.light.brand],
      [l.pressed ?? '', d.light.brandStrong],
      [l.soft ?? '', d.light.brandSoft],
      [`${l.text ?? ''} ${d.light.ratios.text.toFixed(1)}:1`, d.light.brandText],
    ];
    swatches.replaceChildren(
      ...items.map(([label, hex]) => {
        const figure = document.createElement('figure');
        const chip = document.createElement('span');
        chip.style.background = hex;
        const caption = document.createElement('figcaption');
        const code = document.createElement('code');
        code.textContent = hex;
        caption.append(label, document.createElement('br'), code);
        figure.append(chip, caption);
        return figure;
      }),
    );
  }
  const message = form.querySelector<HTMLElement>('[data-lws-contrast]');
  if (message) {
    message.textContent = d.corrected
      ? format(config.labels.corrected ?? '%s', d.brand)
      : d.fallback
        ? config.labels.fallback ?? ''
        : config.labels.passes ?? '';
  }
}

interface MediaFrame {
  on(event: string, callback: () => void): void;
  open(): void;
  state(): { get(key: string): { first(): { toJSON(): { id: number; url: string; sizes?: Record<string, { url: string }> } } } };
}

function pickers(form: HTMLFormElement, config: AppearanceConfig): void {
  const wp = (window as unknown as { wp?: { media?: (options: object) => MediaFrame } }).wp;
  form.querySelectorAll<HTMLElement>('[data-lws-media]').forEach((box) => {
    const input = box.querySelector<HTMLInputElement>('input[type=hidden]');
    const img = box.querySelector<HTMLImageElement>('img');
    const remove = box.querySelector<HTMLButtonElement>('[data-lws-media-remove]');
    box.querySelector('[data-lws-media-choose]')?.addEventListener('click', () => {
      if (!wp?.media || !input) return;
      const frame = wp.media({ title: config.labels.choose, button: { text: config.labels.use }, library: { type: 'image' }, multiple: false });
      frame.on('select', () => {
        const file = frame.state().get('selection').first().toJSON();
        input.value = String(file.id);
        if (img) {
          img.src = file.sizes?.thumbnail?.url ?? file.url;
          img.hidden = false;
        }
        if (remove) remove.hidden = false;
      });
      frame.open();
    });
    remove?.addEventListener('click', () => {
      if (input) input.value = '0';
      if (img) img.hidden = true;
      remove.hidden = true;
    });
  });
}

export function init(form: HTMLFormElement, config: AppearanceConfig): void {
  const color = form.querySelector<HTMLInputElement>('[data-lws-brand]');
  const choose = (preset: string) => {
    const radio = form.querySelector<HTMLInputElement>(`input[name=appearance_preset][value="${preset}"]`);
    if (radio) radio.checked = true;
  };
  form.addEventListener('change', (event) => {
    const target = event.target;
    if (target instanceof HTMLInputElement && target.name === 'appearance_preset' && target.value !== 'custom' && color) {
      color.value = config.presets[target.value]?.[0] ?? color.value;
    }
    render(form, config);
  });
  color?.addEventListener('input', () => {
    choose('custom');
    render(form, config);
  });
  form.querySelectorAll<HTMLButtonElement>('[data-lws-take]').forEach((button) =>
    button.addEventListener('click', () => {
      if (!color) return;
      color.value = button.dataset.lwsTake ?? color.value;
      choose('custom');
      render(form, config);
    }),
  );
  form.querySelector('[data-lws-reset]')?.addEventListener('click', () => reset(form, config));
  pickers(form, config);
  render(form, config);
}

/** Reset to preset: the preset's colour (Sage for custom) and every look control at its default; CSS and images stay. */
export const DEFAULTS: Record<string, string> = {
  appearance_surface: 'cream',
  appearance_mode: 'light',
  appearance_operator_mode: 'auto',
  appearance_shape: 'rounded',
  appearance_cards: 'bordered',
  appearance_fonts: 'theme',
  appearance_density: 'comfortable',
};

export function reset(form: HTMLFormElement, config: AppearanceConfig): void {
  let preset = value(form, 'appearance_preset');
  if (!config.presets[preset]) {
    preset = 'sage';
    const radio = form.querySelector<HTMLInputElement>('input[name=appearance_preset][value="sage"]');
    if (radio) radio.checked = true;
  }
  const color = form.querySelector<HTMLInputElement>('[data-lws-brand]');
  if (color) color.value = config.presets[preset]![0];
  for (const [name, v] of Object.entries(DEFAULTS)) {
    const field = form.elements.namedItem(name);
    if (field instanceof HTMLSelectElement) field.value = v;
  }
  render(form, config);
}

const config = (window as unknown as { LOGICWEFT_SALON_APPEARANCE?: AppearanceConfig }).LOGICWEFT_SALON_APPEARANCE;
const form = document.querySelector('[data-lws-preview]')?.closest('form');
if (config && form) init(form, config);
