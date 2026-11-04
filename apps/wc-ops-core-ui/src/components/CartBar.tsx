import type { ReactNode } from 'react';
import { useClasses } from './prefix';

/** Sticky summary button at the foot of the page (`.{prefix}-cartbar`), e.g. the cart or a booking's services. */
export function CartBar({
  count,
  total,
  label,
  ariaLabel,
  note,
  onClick,
  inline = false,
}: {
  count: number;
  /** Formatted total, from the server. */
  total: string;
  /** The plugin's translated label, e.g. "View cart". */
  label: string;
  /** The whole button read as one phrase, e.g. "View cart, 2 items, ₹1,800" (the plugin's `_n()`). */
  ariaLabel: string;
  /** A second line under the label. */
  note?: ReactNode;
  onClick: () => void;
  /** In the page flow instead of fixed to the foot (`--static`), e.g. in the preview. */
  inline?: boolean;
}) {
  const cx = useClasses();
  return (
    <div className={cx('cartbar', inline && 'cartbar--static')}>
      <button type="button" className={cx('cartbar__btn')} onClick={onClick} aria-label={ariaLabel}>
        <span className={cx('cartbar__count')}>{count}</span>
        <span className={cx('cartbar__label')}>
          {label}
          {note !== undefined && <span className={cx('cartbar__note')}>{note}</span>}
        </span>
        <span className={cx('cartbar__total')}>{total}</span>
      </button>
    </div>
  );
}
