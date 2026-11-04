import { useClasses } from './prefix';

export interface SegmentedItem {
  id: string;
  label: string;
  count?: number;
}

/**
 * Single choice shown as segments (`.{prefix}-segmented`): a labelled group of toggle buttons (aria-pressed).
 * It switches content in place, so it is not a tablist.
 */
export function SegmentedControl({
  items,
  value,
  onChange,
  label,
}: {
  items: SegmentedItem[];
  value: string;
  onChange: (id: string) => void;
  /** Accessible name of the group; give it whenever there is no visible heading. */
  label?: string | undefined;
}) {
  const cx = useClasses();
  return (
    <div className={cx('segmented')} role="group" aria-label={label}>
      {items.map((item) => (
        <button
          key={item.id}
          type="button"
          className={cx('segmented__btn')}
          aria-pressed={item.id === value}
          onClick={() => onChange(item.id)}
        >
          {item.label}
          {item.count !== undefined && <span className={cx('segmented__count')}>{item.count}</span>}
        </button>
      ))}
    </div>
  );
}
