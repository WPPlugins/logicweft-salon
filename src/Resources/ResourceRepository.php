<?php
/**
 * Rooms and equipment in the database.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Resources;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use LogicWeft\Salon\Install\Schema;
use LogicWeft\Salon\Storage\SlotCacheStore;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table; this class is its writer.

/**
 * Reads and writes `logicweft_salon_resources` (rooms, chairs, beds, devices); the scheduling repository reads it for
 * free units. Every write clears the slot cache, since rooms change which times are free (ADR-069). An add-on's
 * Resources screen (Pro) uses this class; Free creates resources only for the demo.
 */
final class ResourceRepository {

	public const ROOM = 'room';

	private const DATETIME = 'Y-m-d H:i:s';

	/**
	 * Rows read in this request, by id.
	 *
	 * @var array<int, ResourceRow|null>
	 */
	private static array $found = array();

	/**
	 * Full table name.
	 */
	private static function table(): string {
		global $wpdb;
		return Schema::names( $wpdb->prefix )['resources'];
	}

	/**
	 * Adds an active resource and returns its id.
	 *
	 * @param int    $location_id Location id.
	 * @param string $name        Name.
	 * @param string $type        Type, e.g. "room".
	 * @param int    $capacity    How many at once.
	 * @throws RuntimeException When the write fails.
	 */
	public function create( int $location_id, string $name, string $type = self::ROOM, int $capacity = 1 ): int {
		global $wpdb;
		$now = gmdate( self::DATETIME );
		$ok  = $wpdb->insert(
			self::table(),
			array(
				'location_id' => $location_id,
				'name'        => $name,
				'type'        => self::type( $type ),
				'capacity'    => max( 1, $capacity ),
				'status'      => ResourceRow::ACTIVE,
				'created_at'  => $now,
				'updated_at'  => $now,
			)
		);
		if ( false === $ok ) {
			$error = new RuntimeException( 'The resource could not be saved.' );
			throw $error;
		}
		self::changed();
		return (int) $wpdb->insert_id;
	}

	/**
	 * A resource by id, or null.
	 *
	 * @param int $id Id.
	 */
	public function find( int $id ): ?ResourceRow {
		global $wpdb;
		if ( ! array_key_exists( $id, self::$found ) ) {
			$row                = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A );
			self::$found[ $id ] = is_array( $row ) ? self::hydrate( $row ) : null;
		}
		return self::$found[ $id ];
	}

	/**
	 * A location's resources by name.
	 *
	 * @param int  $location_id Location.
	 * @param bool $active_only Only active ones.
	 * @return ResourceRow[]
	 */
	public function for_location( int $location_id, bool $active_only = false ): array {
		global $wpdb;
		$rows = $active_only
			? $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE location_id = %d AND status = %s ORDER BY name, id', self::table(), $location_id, ResourceRow::ACTIVE ), ARRAY_A )
			: $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE location_id = %d ORDER BY name, id', self::table(), $location_id ), ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$item                     = self::hydrate( $row );
			self::$found[ $item->id ] = $item;
			$out[]                    = $item;
		}
		return $out;
	}

	/**
	 * The types in use at a location (or at every location), sorted.
	 *
	 * @param int $location_id Location, or 0 for all.
	 * @return string[]
	 */
	public function types( int $location_id = 0 ): array {
		global $wpdb;
		$types = $location_id > 0
			? $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT type FROM %i WHERE location_id = %d ORDER BY type', self::table(), $location_id ) )
			: $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT type FROM %i ORDER BY type', self::table() ) );
		return array_values( array_map( 'strval', is_array( $types ) ? $types : array() ) );
	}

	/**
	 * Changes a resource. Unknown keys are ignored; `unavailable_until` takes a UTC instant, or null to clear it.
	 *
	 * @param int                  $id      Id.
	 * @param array<string, mixed> $changes Any of name, type, capacity, status, location_id, unavailable_until.
	 * @throws RuntimeException When the write fails.
	 */
	public function update( int $id, array $changes ): ?ResourceRow {
		global $wpdb;
		$data = array();
		if ( isset( $changes['name'] ) && is_string( $changes['name'] ) && '' !== trim( $changes['name'] ) ) {
			$data['name'] = trim( $changes['name'] );
		}
		if ( isset( $changes['type'] ) && is_string( $changes['type'] ) && '' !== self::type( $changes['type'] ) ) {
			$data['type'] = self::type( $changes['type'] );
		}
		if ( isset( $changes['capacity'] ) && is_numeric( $changes['capacity'] ) ) {
			$data['capacity'] = max( 1, min( 999, (int) $changes['capacity'] ) );
		}
		if ( isset( $changes['status'] ) && in_array( $changes['status'], array( ResourceRow::ACTIVE, ResourceRow::INACTIVE ), true ) ) {
			$data['status'] = $changes['status'];
		}
		if ( isset( $changes['location_id'] ) && is_numeric( $changes['location_id'] ) && (int) $changes['location_id'] > 0 ) {
			$data['location_id'] = (int) $changes['location_id'];
		}
		if ( array_key_exists( 'unavailable_until', $changes ) ) {
			$until                     = $changes['unavailable_until'];
			$data['unavailable_until'] = $until instanceof DateTimeImmutable ? $until->setTimezone( new DateTimeZone( 'UTC' ) )->format( self::DATETIME ) : null;
		}
		if ( array() !== $data ) {
			$data['updated_at'] = gmdate( self::DATETIME );
			if ( false === $wpdb->update( self::table(), $data, array( 'id' => $id ) ) ) {
				$error = new RuntimeException( 'The resource could not be saved.' );
				throw $error;
			}
			self::changed();
		}
		return $this->find( $id );
	}

	/**
	 * Whether a resource exists.
	 *
	 * @param int $id Id.
	 */
	public function exists( int $id ): bool {
		return null !== $this->find( $id );
	}

	/**
	 * Deletes a resource.
	 *
	 * @param int $id Id.
	 */
	public function delete( int $id ): bool {
		global $wpdb;
		$deleted = 1 === $wpdb->delete( self::table(), array( 'id' => $id ) );
		self::changed();
		return $deleted;
	}

	/**
	 * A type slug: lowercase letters, digits, "-" and "_", at most 32 characters.
	 *
	 * @param string $type Typed type.
	 */
	public static function type( string $type ): string {
		return substr( sanitize_key( $type ), 0, 32 );
	}

	/**
	 * Forgets rows read in this request and clears the slot cache.
	 */
	private static function changed(): void {
		self::$found = array();
		SlotCacheStore::bump();
	}

	/**
	 * Builds a resource from its row.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	private static function hydrate( array $row ): ResourceRow {
		$until = isset( $row['unavailable_until'] ) && is_string( $row['unavailable_until'] ) && '' !== $row['unavailable_until']
			? new DateTimeImmutable( $row['unavailable_until'], new DateTimeZone( 'UTC' ) )
			: null;
		return new ResourceRow(
			(int) $row['id'],
			(int) $row['location_id'],
			(string) $row['name'],
			(string) $row['type'],
			max( 1, (int) $row['capacity'] ),
			ResourceRow::INACTIVE === $row['status'] ? ResourceRow::INACTIVE : ResourceRow::ACTIVE,
			$until
		);
	}
}
