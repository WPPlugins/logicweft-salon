import { useCallback, useEffect, useId, useRef, type ReactNode, type Ref } from 'react';
import { Portal } from './Portal';
import { useClasses } from './prefix';

const FOCUSABLE =
  'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

/** Open sheets (top last), so only the top one handles keys; the scroll lock lifts with the last one. */
const stack: object[] = [];
let openCount = 0;
let savedOverflow = '';

export interface SheetPanelProps {
  title: string;
  /** The plugin's translated "Close". */
  closeLabel: string;
  onClose: () => void;
  footer?: ReactNode;
  children: ReactNode;
  /** In the page flow instead of fixed (`--static`), e.g. in the preview. */
  inline?: boolean;
  titleId?: string;
  panelRef?: Ref<HTMLDivElement>;
}

/** The sheet's panel without the modal behaviour: head with title and close button, body, footer. */
export function SheetPanel({
  title,
  closeLabel,
  onClose,
  footer,
  children,
  inline = false,
  titleId,
  panelRef,
}: SheetPanelProps) {
  const cx = useClasses();
  const ownId = useId();
  const labelId = titleId ?? ownId;
  return (
    <div
      ref={panelRef}
      className={cx('sheet', inline && 'sheet--static')}
      role="dialog"
      aria-modal={inline ? undefined : true}
      aria-labelledby={labelId}
      tabIndex={-1}
    >
      <div className={cx('sheet__grab')} aria-hidden="true" />
      <div className={cx('sheet__head')}>
        <h2 id={labelId} className={cx('sheet__title')}>
          {title}
        </h2>
        <button
          type="button"
          className={cx('btn', 'btn--ghost', 'btn--icon')}
          aria-label={closeLabel}
          onClick={onClose}
        >
          <svg
            width="24"
            height="24"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            strokeWidth="2"
            strokeLinecap="round"
            strokeLinejoin="round"
            aria-hidden="true"
          >
            <path d="M18 6 6 18" />
            <path d="m6 6 12 12" />
          </svg>
        </button>
      </div>
      <div className={cx('sheet__body')}>{children}</div>
      {footer && <div className={cx('sheet__foot')}>{footer}</div>}
    </div>
  );
}

/**
 * Bottom sheet on phones, centred dialog from 600px (`.{prefix}-sheet`). Modal: focus is trapped, Escape and the
 * overlay close it, page scroll is locked while any sheet is open, focus returns to the opener. The effect
 * depends on `open` only; `onClose` is read through a ref so parent re-renders do not re-run it (which would
 * move focus). The sheet takes keys from the moment it opens; its panel renders in a portal a render later,
 * and focus moves into it when it mounts.
 */
export function Sheet({
  open,
  onClose,
  ...panel
}: Omit<SheetPanelProps, 'inline' | 'titleId' | 'panelRef'> & { open: boolean }) {
  const cx = useClasses();
  const titleId = useId();
  const element = useRef<HTMLDivElement | null>(null);
  const close = useRef(onClose);
  close.current = onClose;

  // Focus the first control when the panel mounts (it renders inside the portal, after the effect).
  const attach = useCallback((node: HTMLDivElement | null) => {
    element.current = node;
    if (node && !node.contains(document.activeElement)) {
      (node.querySelector<HTMLElement>(FOCUSABLE) ?? node).focus();
    }
  }, []);

  useEffect(() => {
    if (!open) return;
    const opener = document.activeElement as HTMLElement | null;
    const self = {};
    stack.push(self);
    if (openCount++ === 0) {
      savedOverflow = document.documentElement.style.overflow;
      document.documentElement.style.overflow = 'hidden';
    }

    const onKey = (event: KeyboardEvent) => {
      if (stack[stack.length - 1] !== self) return;
      if (event.key === 'Escape') {
        event.stopPropagation();
        close.current();
        return;
      }
      if (event.key !== 'Tab' || !element.current) return;
      const items = Array.from(element.current.querySelectorAll<HTMLElement>(FOCUSABLE));
      if (items.length === 0) {
        event.preventDefault();
        element.current.focus();
        return;
      }
      const first = items[0] as HTMLElement;
      const last = items[items.length - 1] as HTMLElement;
      const active = document.activeElement;
      if (!active || !element.current.contains(active)) {
        event.preventDefault();
        (event.shiftKey ? last : first).focus();
      } else if (event.shiftKey && (active === first || active === element.current)) {
        event.preventDefault();
        last.focus();
      } else if (!event.shiftKey && active === last) {
        event.preventDefault();
        first.focus();
      }
    };
    document.addEventListener('keydown', onKey, true);
    return () => {
      document.removeEventListener('keydown', onKey, true);
      const index = stack.indexOf(self);
      if (index >= 0) stack.splice(index, 1);
      if (--openCount === 0) document.documentElement.style.overflow = savedOverflow;
      if (opener && document.contains(opener)) opener.focus();
    };
  }, [open]);

  if (!open) return null;
  return (
    <Portal>
      <div className={cx('overlay')} onClick={() => close.current()} aria-hidden="true" />
      <SheetPanel {...panel} onClose={() => close.current()} titleId={titleId} panelRef={attach} />
    </Portal>
  );
}
