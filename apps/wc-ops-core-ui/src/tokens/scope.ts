/**
 * Scopes the component CSS for pages the plugin does not own (core ADR-007, from Plattivo's ADR-037 §1):
 * every component selector becomes `body :is(.wco-app,.wco-shell,.wco-admin) <selector>`, so it outranks theme
 * rules like `.entry-content button` or `input[type=search]` while keeping the stylesheet's relative order
 * (all rules gain the same specificity). Root rules (`.wco-app…`, `:is(.wco-app…`, `.wco-font-*`,
 * `.wco-portal`) and at-rule preludes are left as they are.
 */

export const SCOPE = 'body :is(.wco-app,.wco-shell,.wco-admin)';

const ROOT = /^(\.wco-app|\.wco-shell|\.wco-admin|:is\(\.wco-app|\.wco-font-|\.wco-portal)/;

/** Splits a selector list on commas outside parentheses / brackets. */
export function splitSelectors(list: string): string[] {
  const parts: string[] = [];
  let depth = 0;
  let current = '';
  for (const ch of list) {
    if (ch === '(' || ch === '[') depth++;
    if (ch === ')' || ch === ']') depth--;
    if (ch === ',' && depth === 0) {
      parts.push(current.trim());
      current = '';
    } else {
      current += ch;
    }
  }
  if (current.trim() !== '') parts.push(current.trim());
  return parts;
}

export function scopeSelector(selector: string): string {
  return ROOT.test(selector) ? selector : `${SCOPE} ${selector}`;
}

/** Index of the brace that closes the block opened at `open`. */
function closing(css: string, open: number): number {
  let depth = 0;
  for (let i = open; i < css.length; i++) {
    if (css[i] === '{') depth++;
    else if (css[i] === '}') {
      depth--;
      if (depth === 0) return i;
    }
  }
  throw new SyntaxError('Unbalanced braces in CSS');
}

/** Scopes a stylesheet (comments dropped, one rule per line). */
export function scopeCss(input: string): string {
  const css = input.replace(/\/\*[\s\S]*?\*\//g, '');
  const out: string[] = [];
  let i = 0;
  while (i < css.length) {
    const open = css.indexOf('{', i);
    if (open === -1) break;
    const prelude = css.slice(i, open).trim();
    const end = closing(css, open);
    const body = css.slice(open + 1, end);
    if (prelude.startsWith('@')) {
      out.push(`${prelude}{${scopeCss(body).trim()}}`);
    } else if (prelude !== '') {
      out.push(`${splitSelectors(prelude).map(scopeSelector).join(',')}{${body.trim()}}`);
    }
    i = end + 1;
  }
  return out.join('\n') + '\n';
}

/** The type-scale classes of tokens.css (`.wco-heading { … }` lines), to scope with the components. */
export function typeClasses(tokensCss: string): string {
  return tokensCss
    .split('\n')
    .filter((line) => /^\.wco-[a-z0-9-]+ \{/.test(line))
    .join('\n');
}
