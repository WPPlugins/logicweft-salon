import type { Currency } from './menu';

/**
 * Money arrives as decimal strings (ADR-017). Sums happen in integer minor units of the store's decimals, so no
 * float ever touches a price.
 */
export function toMinor(amount: string, decimals: number): number {
  const match = /^(\d+)(?:\.(\d+))?$/.exec(amount.trim());
  if (!match) return 0;
  const fraction = (match[2] ?? '').padEnd(decimals, '0').slice(0, decimals);
  return Number(match[1]) * 10 ** decimals + (decimals > 0 ? Number(fraction) : 0);
}

/** "$1,234.50", "1.234,50 €", by the store's symbol position and separators. */
export function formatMoney(minor: number, currency: Currency): string {
  const { decimals } = currency;
  const whole = Math.floor(minor / 10 ** decimals);
  const fraction = decimals > 0 ? String(minor % 10 ** decimals).padStart(decimals, '0') : '';
  const grouped = String(whole).replace(/\B(?=(\d{3})+(?!\d))/g, currency.thousandSeparator);
  const number = fraction ? `${grouped}${currency.decimalSeparator}${fraction}` : grouped;
  switch (currency.position) {
    case 'right':
      return `${number}${currency.symbol}`;
    case 'left_space':
      return `${currency.symbol} ${number}`;
    case 'right_space':
      return `${number} ${currency.symbol}`;
    default:
      return `${currency.symbol}${number}`;
  }
}

export function formatAmount(amount: string, currency: Currency): string {
  return formatMoney(toMinor(amount, currency.decimals), currency);
}
