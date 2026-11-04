<?php
/**
 * One Action Center alert.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Alerts;

use InvalidArgumentException;

/**
 * What a rule found (Plattivo ADR-055, ADR-003 §4). `data` holds ids, counts and times only; the app words it.
 */
final class Alert {

	public const INFO   = 'info';
	public const WARN   = 'warn';
	public const DANGER = 'danger';

	/**
	 * Creates the alert.
	 *
	 * @param string               $rule     Rule id.
	 * @param string               $severity INFO, WARN or DANGER.
	 * @param int                  $count    How many things.
	 * @param string               $link     App path, e.g. "/today?close=2026-10-21".
	 * @param array<string, mixed> $data     Ids, counts, times.
	 * @throws InvalidArgumentException On an unknown severity or a link that is not an app path.
	 */
	public function __construct(
		public readonly string $rule,
		public readonly string $severity,
		public readonly int $count,
		public readonly string $link,
		public readonly array $data = array(),
	) {
		if ( ! in_array( $severity, array( self::INFO, self::WARN, self::DANGER ), true ) ) {
			throw new InvalidArgumentException( 'Invalid alert severity.' );
		}
		if ( ! str_starts_with( $link, '/' ) || str_starts_with( $link, '//' ) ) {
			throw new InvalidArgumentException( 'An alert link is an app path starting with "/".' );
		}
	}

	/**
	 * The response shape.
	 *
	 * @return array{id: string, rule: string, severity: string, count: int, link: string, data: array<string, mixed>}
	 */
	public function to_array(): array {
		return array(
			'id'       => $this->rule,
			'rule'     => $this->rule,
			'severity' => $this->severity,
			'count'    => $this->count,
			'link'     => $this->link,
			'data'     => $this->data,
		);
	}
}
