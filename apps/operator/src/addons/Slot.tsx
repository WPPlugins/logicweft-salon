import { Component, useSyncExternalStore, type ReactNode } from 'react';
import { fillsFor, snapshot, subscribe, type SlotName } from './registry';

/**
 * A slot's fills, each in its own error boundary so a broken add-on never takes the screen down; `fallback` when
 * nothing fills it (Free's own UI for `checkout.payment`, nothing for the others).
 */
export function Slot({ name, props, fallback = null }: { name: SlotName; props: Record<string, unknown>; fallback?: ReactNode }) {
  useSyncExternalStore(subscribe, snapshot, snapshot);
  const list = fillsFor(name);
  if (list.length === 0) return <>{fallback}</>;
  return (
    <>
      {list.map((Fill, i) => (
        <FillBoundary key={i}>
          <Fill {...props} />
        </FillBoundary>
      ))}
    </>
  );
}

class FillBoundary extends Component<{ children: ReactNode }, { failed: boolean }> {
  state = { failed: false };

  static getDerivedStateFromError(): { failed: boolean } {
    return { failed: true };
  }

  componentDidCatch(error: unknown): void {
    console.error(error);
  }

  render(): ReactNode {
    return this.state.failed ? null : this.props.children;
  }
}
