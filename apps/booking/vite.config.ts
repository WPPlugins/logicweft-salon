import react from '@vitejs/plugin-react';
import { fileURLToPath } from 'node:url';
import { defineConfig } from 'vitest/config';

// Built into assets/booking; PHP enqueues the module and CSS from .vite/manifest.json through the core's Assets
// (wc-ops-core ADR-005, LogicWeft Salon ADR-013).
export default defineConfig({
  base: './',
  plugins: [react()],
  build: {
    outDir: fileURLToPath(new URL('../../assets/booking', import.meta.url)),
    emptyOutDir: true,
    manifest: true,
    rollupOptions: { input: fileURLToPath(new URL('./src/main.tsx', import.meta.url)) },
  },
  test: { environment: 'jsdom' },
});
