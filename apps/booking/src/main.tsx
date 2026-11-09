/** Booking widget entry: mounts on every [data-lws-booking] (block, shortcode or Elementor widget). */
import '@logicweft-salon/ui/tokens.css';
import '@logicweft-salon/ui/components.css';
import './fonts.css';
import './styles.css';
import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { App } from './App';
import { pageConfig, parseMount } from './config';
import { applyScheme } from './scheme';
import { installApi } from './addons/registry';

let installed = false;

export function mountAll(root: ParentNode = document): number {
  const page = pageConfig();
  if (!page) return 0;
  // Add-on slots (ADR-070 §7): published once, before any widget renders.
  if (!installed) {
    installApi(page);
    installed = true;
  }
  const mounts = Array.from(root.querySelectorAll<HTMLElement>('[data-lws-booking]:not([data-lws-mounted])'));
  mounts.forEach((el) => {
    el.dataset.lwsMounted = '1';
    applyScheme(el);
    createRoot(el).render(
      <StrictMode>
        <App page={page} mount={parseMount(el.dataset.lwsBooking)} />
      </StrictMode>,
    );
  });
  return mounts.length;
}

mountAll();
// Elementor's editor renders widgets after the page loads; mount those as they appear.
if (typeof MutationObserver !== 'undefined' && document.body) {
  new MutationObserver(() => mountAll()).observe(document.body, { childList: true, subtree: true });
}
