/**
 * @logicweft/wc-ops-core-ui: the Operator App shell's client side (core ADR-001 §6). The shared React
 * components are the separate `./components` entry, so the shell needs no React, and the service worker builder
 * is `./sw`, since it needs the WebWorker types. Each plugin compiles its tokens.css and components.css with the
 * `wc-ops-ui` CLI (ADR-007).
 */
export { delay, FeedPoller, HIDDEN_MS, LIVE_MS, MAX_MS, PAGE, VISIBLE_MS } from './feed/poller';
export type { FeedEvent, FeedPage, PollerOptions } from './feed/poller';
export { staleKeys } from './feed/stale';
export type { QueryKey, StaleMap } from './feed/stale';
export { memoryQueue, refused, REFUSED, replay, runner, statusOf, tableQueue } from './offline/queue';
export type { QueuedOp, QueuedRequest, QueueStore, ReplayResult, RunnerOptions, Send } from './offline/queue';
export { forgetOfflineData, warmWhenControlled } from './offline/warm';
export type { ForgetOptions } from './offline/warm';
export { canOpen, fromServer, MAX_BAR, tabsFor } from './screens/tabs';
export type { Placement, ServerScreen, TabScreen } from './screens/tabs';
export { screenComponents, screensKey } from './screens/registry';
export type { ScreenComponents } from './screens/registry';
export { workerNames } from './sw/names';
export type { WorkerNames } from './sw/names';
export { isShell, NAVIGATION_TIMEOUT_MS, networkFirstShell } from './sw/shell';
export type { NavigationDeps } from './sw/shell';

/**
 * Custom-property and class prefix each consuming plugin gets when the build renames tokens
 * (`--ros-*` → `--lws-*`), so both plugins can run on one site without clashing.
 */
export const TOKEN_PREFIXES = {
  plattivo: 'ros',
  logicweftSalon: 'lws',
} as const;

export type Consumer = keyof typeof TOKEN_PREFIXES;
