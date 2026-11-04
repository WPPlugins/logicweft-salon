import type { ButtonHTMLAttributes, ReactNode } from 'react';
import { useClasses } from './prefix';

export interface ButtonProps extends Omit<ButtonHTMLAttributes<HTMLButtonElement>, 'children'> {
  variant?: 'primary' | 'secondary' | 'ghost' | 'danger' | 'danger-filled';
  /** `md` is the 44px customer target, `staff` the 56px staff action. */
  size?: 'sm' | 'md' | 'staff';
  block?: boolean;
  icon?: ReactNode;
  /** Right-aligned extra, e.g. the price on "Book · ₹1,800". */
  meta?: ReactNode;
  children: ReactNode;
}

/** Button (`.{prefix}-btn`). One brand-filled (primary) button per view. */
export function Button({
  variant = 'primary',
  size = 'md',
  block = false,
  icon,
  meta,
  children,
  className,
  type = 'button',
  ...rest
}: ButtonProps) {
  const cx = useClasses();
  const classes = cx('btn', `btn--${variant}`, size !== 'md' && `btn--${size}`, block && 'btn--block');
  return (
    <button type={type} className={className ? `${classes} ${className}` : classes} {...rest}>
      {icon}
      <span>{children}</span>
      {meta !== undefined && <span className={cx('btn__meta')}>{meta}</span>}
    </button>
  );
}
