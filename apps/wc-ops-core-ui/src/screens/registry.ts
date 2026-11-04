/**
 * Screen components by id (core ADR-001 §4). An add-on plugin's script module registers its screens before
 * the app module runs (the server enqueues it first); both are built separately, so each carries its own
 * copy of this file, and the registry lives on a global symbol instead of in module state. The symbol is
 * named from the plugin's prefix, `Symbol.for('<prefix>.screens')`, as the worker's names are, so the core
 * adds no global name of its own (Plattivo 073f).
 */
export interface ScreenComponents<C> {
  register(id: string, component: C): void;
  get(id: string): C | undefined;
  ids(): string[];
}

/** The global symbol a plugin's registry lives on, e.g. `Symbol.for('plattivo.screens')`. */
export function screensKey(namespace: string): symbol {
  if (!/^[a-z][a-z0-9_-]*$/.test(namespace)) throw new Error('Invalid screen namespace.');
  return Symbol.for(`${namespace}.screens`);
}

/**
 * The registry of one plugin's app.
 *
 * @param namespace The plugin's prefix, e.g. `plattivo`.
 * @param host      Where the registry lives (tests pass their own).
 */
export function screenComponents<C>(namespace: string, host: object = globalThis): ScreenComponents<C> {
  const key = screensKey(namespace);
  const target = host as Record<symbol, Map<string, unknown> | undefined>;
  const screens = (target[key] ??= new Map<string, unknown>());
  return {
    register: (id, component) => void screens.set(id, component),
    get: (id) => screens.get(id) as C | undefined,
    ids: () => [...screens.keys()],
  };
}
