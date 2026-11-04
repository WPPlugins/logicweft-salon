import type { ReactNode } from 'react';
import { useClasses } from './prefix';

/** Alert (`.{prefix}-alert`). Actions, such as a snooze button, are the plugin's. */
export function Alert({
  tone = 'neutral',
  title,
  description,
  actions,
}: {
  tone?: 'neutral' | 'info' | 'warn' | 'danger';
  title: string;
  description?: ReactNode;
  actions?: ReactNode;
}) {
  const cx = useClasses();
  return (
    <div
      className={cx('alert')}
      {...(tone === 'neutral' ? {} : { 'data-tone': tone })}
      role={tone === 'danger' ? 'alert' : 'status'}
    >
      <div className={cx('alert__body')}>
        <p className={cx('alert__title')}>{title}</p>
        {description && <div className={cx('alert__desc')}>{description}</div>}
        {actions && <div className={cx('alert__actions')}>{actions}</div>}
      </div>
    </div>
  );
}
