<?php
/**
 * Reads and writes the salon's location.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Locations;

use InvalidArgumentException;
use LogicWeft\Salon\Install\Schema;
use LogicWeft\Salon\Scheduling\BusinessHours;
use LogicWeft\Salon\Settings\LocationDefaults;
use LogicWeft\Salon\Settings\Schema as SettingsSchema;
use LogicWeft\Salon\Settings\Settings;
use LogicWeft\Salon\Storage\SlotCacheStore;

/**
 * The `logicweft_salon_locations` table. Free is single-location: primary() returns the first active row and creates it
 * from the General defaults when there is none (ADR-007). Writes fire `logicweft_salon/location/updated`.
 */
final class LocationRepository {

	/**
	 * The location table's name.
	 */
	private static function table(): string {
		global $wpdb;
		return Schema::names( $wpdb->prefix )['locations'];
	}

	/**
	 * The salon's location, created from the defaults on first use.
	 */
	public static function primary(): Location {
		global $wpdb;
		$table = self::table();
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE status = %s ORDER BY id ASC LIMIT 1', $table, 'active' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; one small row.
		if ( is_array( $row ) ) {
			return self::hydrate( $row );
		}
		$name = (string) Settings::get( LocationDefaults::NAME );
		try {
			$hours = BusinessHours::from_array( array( 'weekly' => Settings::get( LocationDefaults::HOURS ) ) );
		} catch ( InvalidArgumentException ) {
			$hours = self::fallback_hours();
		}
		$now = current_time( 'mysql', true );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table.
			$table,
			array(
				'name'       => '' === $name ? wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) : $name, // Plain text, like a name saved on the Location screen.
				'address'    => '',
				'timezone'   => (string) Settings::get( LocationDefaults::TIMEZONE ),
				'tax_class'  => '',
				'hours_json' => (string) wp_json_encode( $hours->to_array() ),
				'status'     => 'active',
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		return self::find( (int) $wpdb->insert_id ) ?? self::hydrate( array() );
	}

	/**
	 * A location by id.
	 *
	 * @param int $id Row id.
	 */
	public static function find( int $id ): ?Location {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/**
	 * Saves a location's fields, then fires `logicweft_salon/location/updated`.
	 *
	 * @param Location $location The location, its id an existing row.
	 * @return bool Whether the row was written.
	 */
	public static function save( Location $location ): bool {
		global $wpdb;
		$written = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			self::table(),
			array(
				'name'       => $location->name,
				'address'    => $location->address,
				'timezone'   => $location->timezone,
				'tax_class'  => $location->tax_class,
				'hours_json' => (string) wp_json_encode( $location->hours->to_array() ),
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $location->id )
		);
		if ( false === $written ) {
			return false;
		}
		SlotCacheStore::bump();
		/**
		 * Fires after a location's settings, hours, closures or holidays are saved (slot caches key off it).
		 *
		 * @since 1.0.0
		 *
		 * @param Location $location The saved location.
		 */
		do_action( 'logicweft_salon/location/updated', $location );
		return true;
	}

	/**
	 * A row as a Location; malformed stored hours fall back to the default template.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	private static function hydrate( array $row ): Location {
		$decoded = json_decode( (string) ( $row['hours_json'] ?? '' ), true );
		try {
			$hours = BusinessHours::from_array( is_array( $decoded ) ? $decoded : array() );
		} catch ( InvalidArgumentException ) {
			$hours = self::fallback_hours();
		}
		return new Location(
			(int) ( $row['id'] ?? 0 ),
			(string) ( $row['name'] ?? '' ),
			(string) ( $row['address'] ?? '' ),
			(string) ( $row['timezone'] ?? '' ),
			(string) ( $row['tax_class'] ?? '' ),
			$hours
		);
	}

	/**
	 * The built-in weekly template, for when a stored or filtered one is malformed.
	 */
	private static function fallback_hours(): BusinessHours {
		return BusinessHours::from_array( array( 'weekly' => SettingsSchema::fields()[ LocationDefaults::HOURS ]['default'] ) );
	}
}
