import type { ReactNode } from 'react';
import { useClasses } from './prefix';

/** Toggle chip (`.{prefix}-chip`), e.g. a category filter. */
export function Chip({
  selected = false,
  count,
  children,
  onClick,
}: {
  selected?: boolean;
  count?: number;
  children: ReactNode;
  onClick?: () => void;
}) {
  const cx = useClasses();
  return (
    <button type="button" className={cx('chip')} aria-pressed={selected} onClick={onClick}>
      {children}
      {count !== undefined && <span className={cx('tnum')}>{count}</span>}
    </button>
  );
}
