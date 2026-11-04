import { useClasses } from './prefix';

export interface BillLine {
  label: string;
  /** Formatted amount, from the server. */
  amount: string;
  muted?: boolean;
  negative?: boolean;
}

/** Every charge on its own line, then the total (`.{prefix}-bill`). */
export function Bill({
  lines,
  total,
  totalLabel,
}: {
  lines: BillLine[];
  total: string;
  /** The plugin's translated "Total". */
  totalLabel: string;
}) {
  const cx = useClasses();
  return (
    <dl className={cx('bill')}>
      {lines.map((line, index) => (
        <div key={`${line.label}-${index}`} className={cx('bill__row')}>
          <dt className={line.muted ? cx('muted') : undefined}>{line.label}</dt>
          <dd className={cx('money', line.negative && 'money--neg')}>{line.amount}</dd>
        </div>
      ))}
      <div className={cx('bill__total')}>
        <dt>{totalLabel}</dt>
        <dd className={cx('money')}>{total}</dd>
      </div>
    </dl>
  );
}
