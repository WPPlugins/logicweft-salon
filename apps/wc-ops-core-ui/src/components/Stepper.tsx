import { useClasses } from './prefix';

/**
 * Quantity stepper; `label` names what is counted ("Quantity of Hair spa"). `disabled` holds both buttons, e.g.
 * while the quantity is about to change on the server; they stay focusable (aria-disabled), so a keyboard
 * user's focus is not dropped.
 */
export function Stepper({
  value,
  min = 0,
  max,
  size = 'md',
  onChange,
  label,
  decreaseLabel,
  increaseLabel,
  disabled = false,
}: {
  value: number;
  min?: number;
  max?: number | undefined;
  size?: 'sm' | 'md';
  onChange: (value: number) => void;
  label: string;
  /** The plugin's translated "Decrease" and "Increase". */
  decreaseLabel: string;
  increaseLabel: string;
  disabled?: boolean;
}) {
  const cx = useClasses();
  const atMax = max !== undefined && value >= max;
  return (
    <span className={cx('stepper', size === 'sm' && 'stepper--sm')} role="group" aria-label={label}>
      <button
        type="button"
        className={cx('stepper__btn')}
        aria-label={decreaseLabel}
        disabled={value <= min}
        aria-disabled={disabled || undefined}
        onClick={() => {
          if (!disabled) onChange(Math.max(min, value - 1));
        }}
      >
        −
      </button>
      <span className={cx('stepper__val')} aria-live="polite">
        {value}
      </span>
      <button
        type="button"
        className={cx('stepper__btn')}
        aria-label={increaseLabel}
        disabled={atMax}
        aria-disabled={disabled || undefined}
        onClick={() => {
          if (!disabled && !atMax) onChange(value + 1);
        }}
      >
        +
      </button>
    </span>
  );
}
