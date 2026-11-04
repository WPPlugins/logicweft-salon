import react from '@vitejs/plugin-react';
import { fileURLToPath } from 'node:url';
import { defineConfig } from 'vite';
import { VitePWA } from 'vite-plugin-pwa';

// Built into assets/operator; wc-ops-core's shell reads .vite/manifest.json and prints the entry (ADR-014).
// The web manifest is a REST route, so the plugin only builds the service worker (src/sw.ts → sw.js).
export default defineConfig({
  base: './',
  plugins: [
    react(),
    VitePWA({
      strategies: 'injectManifest',
      srcDir: 'src',
      filename: 'sw.ts',
      injectRegister: false,
      manifest: false,
      // Classic script: module workers are not supported everywhere the app runs.
      injectManifest: { globPatterns: ['**/*.{js,css,png,woff2}'], rollupFormat: 'iife' },
    }),
  ],
  build: {
    outDir: fileURLToPath(new URL('../../assets/operator', import.meta.url)),
    emptyOutDir: true,
    manifest: true,
    rollupOptions: { input: fileURLToPath(new URL('./src/main.tsx', import.meta.url)) },
  },
  test: { environment: 'jsdom' },
});
