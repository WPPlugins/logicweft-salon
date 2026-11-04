import type { ReactNode } from 'react';
import { useClasses } from './prefix';

export type Tone =
  | 'neutral'
  | 'info'
  | 'info-soft'
  | 'success'
  | 'success-soft'
  | 'warn'
  | 'warn-filled'
  | 'danger'
  | 'danger-soft'
  | 'unpaid'
  | 'outline';

/** Badge: colour plus word, never colour alone. Status hues are fixed in every palette. */
export function Badge({
  tone = 'neutral',
  type = false,
  children,
}: {
  tone?: Tone;
  type?: boolean;
  children: ReactNode;
}) {
  const cx = useClasses();
  return (
    <span
      className={cx('badge', type && 'badge--type')}
      {...(tone === 'neutral' ? {} : { 'data-tone': tone })}
    >
      {children}
    </span>
  );
}
