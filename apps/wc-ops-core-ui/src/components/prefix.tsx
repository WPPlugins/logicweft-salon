import { createContext, useContext, type ReactNode } from 'react';
import { assertPrefix } from '../prefix';

const PrefixContext = createContext<string | null>(null);

/**
 * The plugin's class prefix for every shared component below it (core ADR-007 §4), e.g.
 * `<UiPrefix value="lws">` gives `lws-btn`. Put it at the app root, beside the `.lws-app` element.
 */
export function UiPrefix({ value, children }: { value: string; children: ReactNode }) {
  return <PrefixContext.Provider value={assertPrefix(value)}>{children}</PrefixContext.Provider>;
}

/** The prefix from the nearest `UiPrefix`. Throws without one, rather than render unstyled. */
export function usePrefix(): string {
  const prefix = useContext(PrefixContext);
  if (prefix === null) throw new Error('Shared components need a <UiPrefix value="…"> above them.');
  return prefix;
}

export type ClassName = string | false | null | undefined;

/** Prefixed class names: `cx('btn', 'btn--primary')` → `lws-btn lws-btn--primary`; falsy entries are skipped. */
export function useClasses(): (...names: ClassName[]) => string {
  const prefix = usePrefix();
  return (...names) =>
    names
      .filter((name): name is string => Boolean(name))
      .map((name) => `${prefix}-${name}`)
      .join(' ');
}
