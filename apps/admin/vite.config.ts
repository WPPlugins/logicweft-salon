import { fileURLToPath } from 'node:url';
import { defineConfig } from 'vitest/config';

// Built into assets/admin; AppearancePage enqueues it through the core's Assets (ADR-043).
export default defineConfig({
  base: './',
  build: {
    outDir: fileURLToPath(new URL('../../assets/admin', import.meta.url)),
    emptyOutDir: true,
    manifest: true,
    rollupOptions: { input: fileURLToPath(new URL('./src/appearance.ts', import.meta.url)) },
  },
  test: { environment: 'jsdom' },
});
