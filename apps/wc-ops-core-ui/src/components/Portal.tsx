import { createContext, useContext, useEffect, useState, type ReactNode } from 'react';
import { createPortal } from 'react-dom';
import { usePrefix } from './prefix';

/**
 * The app's mount element. Overlays portal into a `div.{prefix}-app.{prefix}-portal` on <body> that copies the
 * mount's colour scheme and font mode, so tokens, resets and the theme's font (match-theme mode) apply outside
 * the theme's content area.
 */
export const PortalRootContext = createContext<HTMLElement | null>(null);

export function Portal({ children }: { children: ReactNode }) {
  const prefix = usePrefix();
  const mount = useContext(PortalRootContext);
  const [host, setHost] = useState<HTMLElement | null>(null);

  useEffect(() => {
    const element = document.createElement('div');
    element.className = `${prefix}-app ${prefix}-portal`;
    if (mount) {
      const theme = mount.getAttribute('data-theme');
      if (theme) element.setAttribute('data-theme', theme);
      const modes = Array.from(mount.classList).filter((cls) => cls.startsWith(`${prefix}-font-`));
      modes.forEach((cls) => element.classList.add(cls));
      // Font mode classes; without one the app matches the theme's font.
      const fontModes = [`${prefix}-font-${prefix}`, `${prefix}-font-system`];
      if (!modes.some((cls) => fontModes.includes(cls))) {
        // Match theme: the portal sits outside the theme's content, so carry the computed family over.
        element.style.fontFamily = getComputedStyle(mount).fontFamily;
      }
    }
    document.body.appendChild(element);
    setHost(element);
    return () => {
      element.remove();
    };
  }, [mount, prefix]);

  return host ? createPortal(children, host) : null;
}
