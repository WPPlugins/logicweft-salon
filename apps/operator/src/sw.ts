/// <reference lib="webworker" />
/**
 * LogicWeft Salon's service worker: the core's Operator App worker (core ADR-001 §6) with LogicWeft Salon's cache prefix.
 * `self.__WB_MANIFEST` is written out here because Workbox's injectManifest replaces only this literal text.
 */
import { createOperatorWorker } from '@logicweft/wc-ops-core-ui/sw';
import type { PrecacheEntry } from 'workbox-precaching';

declare const self: ServiceWorkerGlobalScope & { __WB_MANIFEST: Array<PrecacheEntry | string> };

createOperatorWorker(self, self.__WB_MANIFEST, {
  prefix: 'logicweft-salon',
  // No offline snapshots yet: the screens that show data (C2 onwards) name theirs.
  isSnapshot: () => false,
});
