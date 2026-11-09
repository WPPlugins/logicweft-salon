<?php
/**
 * Location-day slot cache in transients, with the write version in an option (plan 1.12, ADR-036).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Storage;

use LogicWeft\Salon\Scheduling\SlotCacheStore as Store;

/**
 * Transients go to the object cache when there is one, else to the options table; entries under an old version
 * are never read again and expire after a day.
 */
final class SlotCacheStore implements Store {

	public const VERSION_OPTION = 'logicweft_salon_slot_cache_version';

	private const PREFIX = 'logicweft_salon_slots_';

	/**
	 * Bumps the version on writes Pro or another plugin makes (resources, for one).
	 */
	public static function register(): void {
		add_action( 'logicweft_salon/schedule/changed', array( self::class, 'bump' ), 10, 0 );
	}

	/**
	 * Marks every cached location-day stale. Call after any write that changes free time: appointments, staff
	 * hours, leave, pauses and run-late, location hours, resources.
	 */
	public static function bump(): void {
		update_option( self::VERSION_OPTION, self::current() + 1, true ); // Autoloaded: read on every slot search.
	}

	/**
	 * The stored version.
	 */
	private static function current(): int {
		$version = get_option( self::VERSION_OPTION, 0 );
		return is_numeric( $version ) ? (int) $version : 0;
	}

	/**
	 * The current version.
	 */
	public function version(): int {
		return self::current();
	}

	/**
	 * A cached day, or null.
	 *
	 * @param string $key Key.
	 * @return array<int, array{start: int, end: int, staff: int[], resources?: int[]}>|null
	 */
	public function get( string $key ): ?array {
		$value = get_transient( self::PREFIX . md5( $key ) );
		return is_array( $value ) ? $value : null;
	}

	/**
	 * Caches a day for a day at most.
	 *
	 * @param string                                                                   $key   Key.
	 * @param array<int, array{start: int, end: int, staff: int[], resources?: int[]}> $value Rows.
	 */
	public function set( string $key, array $value ): void {
		set_transient( self::PREFIX . md5( $key ), $value, DAY_IN_SECONDS );
	}
}
