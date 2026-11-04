import { useEffect, useState } from 'react';

/** The Operator App's colour mode (ADR-043): follows the device by default, or is fixed light or dark. */
export function useScheme(mode: string | undefined): 'light' | 'dark' {
  const [query] = useState(() => (typeof window.matchMedia === 'function' ? window.matchMedia('(prefers-color-scheme: dark)') : null));
  const [prefersDark, setPrefersDark] = useState(query?.matches ?? false);
  useEffect(() => {
    if (!query || (mode && mode !== 'auto')) return;
    const change = (event: MediaQueryListEvent) => setPrefersDark(event.matches);
    query.addEventListener?.('change', change);
    return () => query.removeEventListener?.('change', change);
  }, [query, mode]);
  if (mode === 'dark' || mode === 'light') return mode;
  return prefersDark ? 'dark' : 'light';
}
