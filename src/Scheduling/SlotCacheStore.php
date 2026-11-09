<?php
/**
 * Where cached location-day slots live (plan 1.12, ADR-036).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Scheduling;

/**
 * A key-value store plus the version counter that every schedule write bumps. LogicWeft\Salon\Storage\SlotCacheStore
 * implements it with transients; tests use an in-memory one.
 */
interface SlotCacheStore {

	/**
	 * The current version; a write bumps it, so keys built on an older one are never read again.
	 */
	public function version(): int;

	/**
	 * A cached value, or null on a miss.
	 *
	 * @param string $key Key.
	 * @return array<int, array{start: int, end: int, staff: int[], resources?: int[]}>|null
	 */
	public function get( string $key ): ?array;

	/**
	 * Stores a value.
	 *
	 * @param string                                                                   $key   Key.
	 * @param array<int, array{start: int, end: int, staff: int[], resources?: int[]}> $value Rows.
	 */
	public function set( string $key, array $value ): void;
}
