<?php
/**
 * One pre-close check.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\DayClose;

use InvalidArgumentException;

/**
 * What a ledger source found before a close (ADR-003 §3, from Plattivo ADR-061 §1): a blocking check stops the
 * close unless its override option is set (Plattivo's `carry_forward`); a warning never stops it. `items` holds
 * ids, numbers and states only; the plugin words them.
 */
final class Check {

	public const BLOCK = 'block';
	public const WARN  = 'warn';

	/**
	 * Creates the check.
	 *
	 * @param string                     $id       Stable id, e.g. "unfinished_orders".
	 * @param string                     $severity BLOCK or WARN.
	 * @param int                        $count    How many things it found.
	 * @param list<array<string, mixed>> $items    What it found.
	 * @param string|null                $override Close option that lets a blocking check pass, e.g. "carry_forward".
	 * @throws InvalidArgumentException On an invalid id, severity or override name.
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $severity,
		public readonly int $count,
		public readonly array $items = array(),
		public readonly ?string $override = null,
	) {
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{0,47}$/', $id ) ) {
			throw new InvalidArgumentException( 'Invalid check id.' );
		}
		if ( ! in_array( $severity, array( self::BLOCK, self::WARN ), true ) ) {
			throw new InvalidArgumentException( 'Invalid check severity.' );
		}
		if ( null !== $override && 1 !== preg_match( '/^[a-z][a-z0-9_]{0,47}$/', $override ) ) {
			throw new InvalidArgumentException( 'Invalid check override.' );
		}
	}

	/**
	 * Whether it stops a close with these options.
	 *
	 * @param array<string, mixed> $options Close options.
	 */
	public function blocks( array $options ): bool {
		return self::BLOCK === $this->severity && $this->count > 0 && ! ( null !== $this->override && true === ( $options[ $this->override ] ?? false ) );
	}

	/**
	 * Shape for the plugin's response.
	 *
	 * @return array{id: string, severity: string, count: int, items: list<array<string, mixed>>, override: string|null}
	 */
	public function to_array(): array {
		return array(
			'id'       => $this->id,
			'severity' => $this->severity,
			'count'    => $this->count,
			'items'    => $this->items,
			'override' => $this->override,
		);
	}
}
