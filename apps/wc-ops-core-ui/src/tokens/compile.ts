/**
 * Compiles ui/design/tokens.json into the scoped tokens.css and the Tailwind v4 theme (core ADR-007), ported
 * from Plattivo's apps/ui/src/tokens/compile.ts. Pure: JSON in, CSS strings out, with the `wco` source prefix;
 * `buildCss()` renames it per plugin.
 */

export type ThemeId = 'light' | 'dark' | 'admin';

export const THEMES: readonly ThemeId[] = ['light', 'dark', 'admin'];

/**
 * Root classes that scope the tokens: the customer app inside a theme, the Operator App shell and wp-admin
 * panels. Tokens are never declared on `:root`.
 */
export const TOKEN_SCOPES = ['.wco-app', '.wco-shell', '.wco-admin'] as const;

type Themed = Record<ThemeId, string>;

interface Token<V> {
  name: string;
  value: V;
}

interface TypeStyle {
  name: string;
  family?: 'display' | 'sans' | 'mono';
  fontSize: string;
  lineHeight: string;
  fontWeight: number;
  letterSpacing?: string;
}

export interface TokensJson {
  color: { tokens: Token<Themed>[] };
  type: {
    families: Record<'display' | 'sans' | 'mono', string>;
    groups: { name: string; family: 'display' | 'sans' | 'mono'; styles: TypeStyle[] }[];
  };
  spacing: { tokens: Token<string>[] };
  radius: { tokens: Token<string>[] };
  shadow: { tokens: Token<Themed>[] };
  zIndex: { tokens: Token<string>[] };
}

export const TOKENS_HEADER =
  '/* Tokens compiled by wc-ops-core (ADR-007) from ui/design/tokens.json; scoped to the three roots, never :root. Do not edit. */';

export const THEME_HEADER =
  '/* Tailwind v4 theme compiled by wc-ops-core (ADR-007) from ui/design/tokens.json. Do not edit. */';

/** `{wco-brand}` references become `var(--wco-brand)`. */
function value(raw: string): string {
  return raw.replace(/\{(wco-[a-z0-9-]+)\}/g, 'var(--$1)');
}

function block(selector: string, declarations: [string, string][]): string {
  return `${selector} {\n${declarations.map(([name, v]) => `  --${name}: ${v};`).join('\n')}\n}`;
}

function themeSelector(theme: ThemeId): string {
  return theme === 'light'
    ? TOKEN_SCOPES.join(', ')
    : TOKEN_SCOPES.map((scope) => `${scope}[data-theme="${theme}"]`).join(', ');
}

/** tokens.css: one block per theme (colours + shadows), one static block, then the type classes. */
export function compileTokensCss(tokens: TokensJson): string {
  const themed = [...tokens.color.tokens, ...tokens.shadow.tokens];
  const themeBlocks = THEMES.map((theme) =>
    block(
      themeSelector(theme),
      themed.map((t): [string, string] => [t.name, value(t.value[theme])]),
    ),
  );

  const fonts = (['display', 'sans', 'mono'] as const).map((family): [string, string] => [
    `wco-font-${family}`,
    tokens.type.families[family],
  ]);
  // The font modes in components.css read the unprefixed stacks (`.wco-font-wco { --wco-font-sans: var(--font-sans) }`);
  // they are declared on the roots, not :root.
  const fontStacks = (['display', 'sans', 'mono'] as const).map((family): [string, string] => [
    `font-${family}`,
    tokens.type.families[family],
  ]);
  const staticBlock = block(TOKEN_SCOPES.join(', '), [
    ...[...tokens.spacing.tokens, ...tokens.radius.tokens, ...tokens.zIndex.tokens].map(
      (t): [string, string] => [t.name, t.value],
    ),
    ...fonts,
    ...fontStacks,
  ]);

  const typeClasses = tokens.type.groups.flatMap((group) =>
    group.styles.map((style) => {
      const parts = [
        `font-family: var(--wco-font-${style.family ?? group.family})`,
        `font-size: ${style.fontSize}`,
        `line-height: ${style.lineHeight}`,
        `font-weight: ${style.fontWeight}`,
        ...(style.letterSpacing ? [`letter-spacing: ${style.letterSpacing}`] : []),
      ];
      return `.${style.name} { ${parts.join('; ')}; }`;
    }),
  );

  return [TOKENS_HEADER, ...themeBlocks, staticBlock, ...typeClasses].join('\n\n') + '\n';
}

/** Tailwind name for a token: wco-brand-soft → brand-soft, wco-radius-ctl → ctl. */
function short(name: string, prefix: string): string {
  return name.replace(new RegExp(`^wco-${prefix}`), '');
}

/**
 * Tailwind v4 theme. `@theme inline` makes utilities reference `var(--wco-*)` at the use site, so per-root
 * theme values (light/dark/admin, the plugin's brand) apply. Default palettes, fonts, radii, shadows and text
 * sizes are reset so no component can use a hex colour or a rem size that a theme could shrink.
 */
export function compileTailwindTheme(tokens: TokensJson): string {
  const lines: string[] = [
    THEME_HEADER,
    '@theme inline {',
    '  --color-*: initial;',
    '  --font-*: initial;',
    '  --radius-*: initial;',
    '  --shadow-*: initial;',
    // Type comes from the type classes; rem-based text sizes would follow a theme's html font-size.
    '  --text-*: initial;',
    // 4px grid in px, not 0.25rem: some themes set html { font-size: 62.5% }.
    '  --spacing: 4px;',
  ];
  for (const t of tokens.color.tokens) lines.push(`  --color-${short(t.name, '')}: var(--${t.name});`);
  for (const family of ['display', 'sans', 'mono'] as const) {
    lines.push(`  --font-${family}: var(--wco-font-${family});`);
  }
  for (const t of tokens.radius.tokens) {
    lines.push(`  --radius-${short(t.name, 'radius-')}: var(--${t.name});`);
  }
  for (const t of tokens.shadow.tokens) {
    lines.push(`  --shadow-${short(t.name, 'shadow-')}: var(--${t.name});`);
  }
  for (const t of tokens.spacing.tokens) {
    if (!t.name.startsWith('wco-space-')) {
      lines.push(`  --spacing-${short(t.name, '')}: var(--${t.name});`);
    }
  }
  lines.push('}', '');
  return lines.join('\n');
}
