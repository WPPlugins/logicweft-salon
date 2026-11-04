import { cloneElement, isValidElement, useId, type ReactElement, type ReactNode } from 'react';
import { useClasses } from './prefix';

type Control = ReactElement<{
  id?: string;
  'aria-describedby'?: string;
  'aria-invalid'?: boolean;
  required?: boolean;
}>;

/**
 * Label, control, then hint or error. A single element child is the control and gets id, aria-describedby,
 * aria-invalid and required; other children are shown as they are, and wire their own control. Style an
 * input with `cx('input')` from `useClasses()`.
 */
export function Field({
  label,
  hint,
  error,
  required = false,
  children,
}: {
  label: string;
  hint?: string | undefined;
  error?: string | undefined;
  required?: boolean;
  children: ReactNode;
}) {
  const cx = useClasses();
  const id = useId();
  const describedBy = error || hint ? `${id}-desc` : undefined;
  return (
    <div className={cx('field', Boolean(error) && 'field--error')}>
      <label className={cx('field__label')} htmlFor={id}>
        {label}
      </label>
      {isValidElement(children)
        ? cloneElement(children as Control, {
            id,
            ...(describedBy ? { 'aria-describedby': describedBy } : {}),
            ...(error ? { 'aria-invalid': true } : {}),
            ...(required ? { required: true } : {}),
          })
        : children}
      {error ? (
        <span id={describedBy} className={cx('field__error')} role="alert">
          {error}
        </span>
      ) : hint ? (
        <span id={describedBy} className={cx('field__hint')}>
          {hint}
        </span>
      ) : null}
    </div>
  );
}
