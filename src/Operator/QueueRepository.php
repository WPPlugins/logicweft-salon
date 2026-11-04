<?php
/**
 * Walk-in queue storage.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Operator;

use LogicWeft\Salon\Install\Schema;

/**
 * Rows of `logicweft_salon_queue` (ADR-023). Every status change is conditional on the status read, so two devices
 * cannot both call or seat one entry.
 *
 * @phpstan-type Entry array{id: int, location_id: int, business_date: string, client_id: int|null, name: string, phone: string, product_id: int|null, preferred_staff_id: int|null, assigned_staff_id: int|null, appointment_id: int|null, status: string, joined_at: string, called_at: string|null}
 */
final class QueueRepository {

	private const DATETIME = 'Y-m-d H:i:s';

	/**
	 * Full table name.
	 */
	private static function table(): string {
		global $wpdb;
		return Schema::names( $wpdb->prefix )['queue'];
	}

	/**
	 * Adds a waiting entry and returns its id (0 on failure).
	 *
	 * @param int      $location_id Location.
	 * @param string   $date        Business date, Y-m-d in location time.
	 * @param string   $name        Name.
	 * @param string   $phone       Phone as normalised.
	 * @param int|null $client_id   Client.
	 * @param int      $product_id  Service.
	 * @param int|null $preferred   Preferred stylist.
	 */
	public function add( int $location_id, string $date, string $name, string $phone, ?int $client_id, int $product_id, ?int $preferred ): int {
		global $wpdb;
		$now = gmdate( self::DATETIME );
		$ok  = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			self::table(),
			array(
				'location_id'        => $location_id,
				'business_date'      => $date,
				'client_id'          => $client_id,
				'name'               => $name,
				'phone'              => $phone,
				'product_id'         => $product_id,
				'preferred_staff_id' => $preferred,
				'status'             => QueueRules::WAITING,
				'joined_at'          => $now,
				'created_at'         => $now,
				'updated_at'         => $now,
			)
		);
		return false === $ok ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * An entry by id.
	 *
	 * @param int $id Entry id.
	 * @return Entry|null
	 */
	public function find( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/**
	 * A day's waiting and called entries, in join order.
	 *
	 * @param int    $location_id Location.
	 * @param string $date        Business date.
	 * @return array<Entry>
	 */
	public function open( int $location_id, string $date ): array {
		global $wpdb;
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			$wpdb->prepare(
				'SELECT * FROM %i WHERE location_id = %d AND business_date = %s AND status IN (%s, %s) ORDER BY joined_at, id',
				self::table(),
				$location_id,
				$date,
				QueueRules::WAITING,
				QueueRules::CALLED
			),
			ARRAY_A
		);
		return array_map( array( self::class, 'hydrate' ), is_array( $rows ) ? array_values( $rows ) : array() );
	}

	/**
	 * Moves an entry from one status to another; false when it was no longer in $from.
	 *
	 * @param int                  $id     Entry id.
	 * @param string               $from   Status read.
	 * @param string               $to     New status.
	 * @param array<string, mixed> $fields Other columns to set.
	 */
	public function move( int $id, string $from, string $to, array $fields = array() ): bool {
		global $wpdb;
		$changed = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			self::table(),
			array(
				'status'     => $to,
				'updated_at' => gmdate( self::DATETIME ),
			) + $fields,
			array(
				'id'     => $id,
				'status' => $from,
			)
		);
		return 1 === $changed;
	}

	/**
	 * Sets columns without a status change.
	 *
	 * @param int                  $id     Entry id.
	 * @param array<string, mixed> $fields Columns.
	 */
	public function update( int $id, array $fields ): void {
		global $wpdb;
		$wpdb->update( self::table(), $fields + array( 'updated_at' => gmdate( self::DATETIME ) ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
	}

	/**
	 * A row with typed columns.
	 *
	 * @param array<string, mixed> $row Database row.
	 * @return Entry
	 */
	private static function hydrate( array $row ): array {
		$id = static fn( mixed $v ): ?int => null === $v || '' === $v || 0 === (int) $v ? null : (int) $v;
		return array(
			'id'                 => (int) $row['id'],
			'location_id'        => (int) $row['location_id'],
			'business_date'      => (string) $row['business_date'],
			'client_id'          => $id( $row['client_id'] ),
			'name'               => (string) $row['name'],
			'phone'              => (string) $row['phone'],
			'product_id'         => $id( $row['product_id'] ),
			'preferred_staff_id' => $id( $row['preferred_staff_id'] ),
			'assigned_staff_id'  => $id( $row['assigned_staff_id'] ),
			'appointment_id'     => $id( $row['appointment_id'] ),
			'status'             => (string) $row['status'],
			'joined_at'          => (string) $row['joined_at'],
			'called_at'          => null === $row['called_at'] ? null : (string) $row['called_at'],
		);
	}
}
