/**
 * Tab selection (core ADR-001 §4, Plattivo ADR-022): capabilities only, in the given (priority) order; the
 * first four bar screens go in the bar, the other bar screens and every More screen under More. The server
 * applies the same rule to the screens it registers (ScreenRegistry::for_user), which arrive with a slot.
 */
export type Placement = 'bar' | 'more';

export interface TabScreen {
  id: string;
  capability: string;
  /** Default 'bar'. */
  placement?: Placement;
  /** False while the screen is not built: hidden, never a placeholder. */
  ready?: boolean;
}

/** A screen as the shell config sends it (`screens`). */
export interface ServerScreen {
  id: string;
  path: string;
  label: string;
  capability: string;
  slot: Placement;
  module: string | null;
}

export const MAX_BAR = 4;

export function canOpen(screen: Pick<TabScreen, 'capability' | 'ready'>, caps: readonly string[]): boolean {
  return screen.ready !== false && caps.includes(screen.capability);
}

export function tabsFor<T extends TabScreen>(
  screens: readonly T[],
  caps: readonly string[],
  max: number = MAX_BAR,
): { bar: T[]; more: T[] } {
  const visible = screens.filter((screen) => canOpen(screen, caps));
  const candidates = visible.filter((screen) => screen.placement !== 'more');
  return {
    bar: candidates.slice(0, max),
    more: [...candidates.slice(max), ...visible.filter((screen) => screen.placement === 'more')],
  };
}

/** The server's screens split by the slot it chose. */
export function fromServer<T extends Pick<ServerScreen, 'slot'>>(
  screens: readonly T[],
): { bar: T[]; more: T[] } {
  return {
    bar: screens.filter((screen) => screen.slot === 'bar'),
    more: screens.filter((screen) => screen.slot === 'more'),
  };
}
