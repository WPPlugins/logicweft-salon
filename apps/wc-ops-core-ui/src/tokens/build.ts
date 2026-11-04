/**
 * The stylesheets one plugin ships (core ADR-007 §2): tokens.css, theme.css (Tailwind v4) and components.css
 * (the component contract and the type classes, scoped under the roots), compiled from the `wco` sources and
 * renamed to the plugin's prefix. Node only: reads ui/design/tokens.json and ui/src/css/components.css.
 */
import { readFileSync } from 'node:fs';
import { renamePrefix } from '../prefix';
import { compileTailwindTheme, compileTokensCss, type TokensJson } from './compile';
import { scopeCss, typeClasses } from './scope';

export const CSS_FILES = ['tokens.css', 'theme.css', 'components.css'] as const;

export type CssFile = (typeof CSS_FILES)[number];

const COMPONENTS_HEADER =
  '/* Component CSS compiled by wc-ops-core (ADR-007) from ui/src/css/components.css and the type classes, scoped under the roots. Do not edit. */\n';

const read = (path: string): string => readFileSync(new URL(path, import.meta.url), 'utf8');

export function sourceTokens(): TokensJson {
  return JSON.parse(read('../../design/tokens.json')) as TokensJson;
}

export function buildCss(prefix: string): Record<CssFile, string> {
  const tokens = sourceTokens();
  const tokensCss = compileTokensCss(tokens);
  const files: Record<CssFile, string> = {
    'tokens.css': tokensCss,
    'theme.css': compileTailwindTheme(tokens),
    'components.css':
      COMPONENTS_HEADER + scopeCss([read('../css/components.css'), typeClasses(tokensCss)].join('\n')),
  };
  for (const file of CSS_FILES) files[file] = renamePrefix(files[file], prefix);
  return files;
}
