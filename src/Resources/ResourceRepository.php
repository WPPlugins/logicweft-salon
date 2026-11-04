<?php
/**
 * Rooms and equipment in the database.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Resources;

use RuntimeException;
use LogicWeft\Salon\Install\Schema;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table; this class is its writer.

/**
 * Writes `logicweft_salon_resources` (rooms); the scheduling repository reads it.
 */
final class ResourceRepository {

	public const ROOM = 'room';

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
		$now = gmdate( 'Y-m-d H:i:s' );
		$ok  = $wpdb->insert(
			self::table(),
			array(
				'location_id' => $location_id,
				'name'        => $name,
				'type'        => $type,
				'capacity'    => $capacity,
				'status'      => 'active',
				'created_at'  => $now,
				'updated_at'  => $now,
			)
		);
		if ( false === $ok ) {
			$error = new RuntimeException( 'The resource could not be saved.' );
			throw $error;
		}
		return (int) $wpdb->insert_id;
	}

	/**
	 * Whether a resource exists.
	 *
	 * @param int $id Id.
	 */
	public function exists( int $id ): bool {
		global $wpdb;
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d', self::table(), $id ) );
	}

	/**
	 * Deletes a resource.
	 *
	 * @param int $id Id.
	 */
	public function delete( int $id ): bool {
		global $wpdb;
		return 1 === $wpdb->delete( self::table(), array( 'id' => $id ) );
	}
}
