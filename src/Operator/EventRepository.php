<?php
/**
 * The Operator App's change feed: `logicweft_salon_events`.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Operator;

use LogicWeft\Salon\Appointments\Appointment;
use LogicWeft\Salon\Appointments\StatusMachine;
use LogicWeft\Salon\Install\Schema;
use LogicWeft\Salon\Operator\Push\Push;
use LogicWeft\Salon\Vendor\WcOpsCore\Operator\Feed\FeedSource;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table; this class is its only reader and writer.

/**
 * Writes one event per appointment action and serves them to the core's ChangeFeed (ADR-016). Scope is the
 * location id; payloads hold ids, states and codes only.
 */
final class EventRepository implements FeedSource {

	public const CREATED = 'appointment.created';
	public const STATUS  = 'appointment.status';

	/**
	 * Hooks every appointment status action.
	 */
	public static function register(): void {
		$events = new self();
		foreach ( StatusMachine::statuses() as $status ) {
			add_action( StatusMachine::action( $status ), array( $events, 'on_appointment' ), 10, 3 );
		}
	}

	/**
	 * Full table name.
	 */
	private static function table(): string {
		global $wpdb;
		return Schema::names( $wpdb->prefix )['events'];
	}

	/**
	 * Records an appointment entering a status.
	 *
	 * @param Appointment          $appointment Appointment in its new status.
	 * @param string               $from        Previous status, '' when new.
	 * @param array<string, mixed> $context     Action context; a rescheduled row (`rescheduled_from`) is a status event, not a new booking (ADR-020).
	 */
	public function on_appointment( Appointment $appointment, string $from, array $context = array() ): void {
		$this->record(
			'' === $from && ! isset( $context['rescheduled_from'] ) ? self::CREATED : self::STATUS,
			'appointment',
			$appointment->id,
			$appointment->location_id,
			array(
				'status' => $appointment->status,
				'from'   => $from,
				'source' => $appointment->source,
			)
		);
	}

	/**
	 * Stores one event and returns its sequence number.
	 *
	 * @param string               $type      `domain.action`.
	 * @param string               $entity    Entity name.
	 * @param int                  $entity_id Entity id.
	 * @param int                  $scope     Location id.
	 * @param array<string, mixed> $payload   Ids, states and codes only.
	 */
	public function record( string $type, string $entity, int $entity_id, int $scope, array $payload ): int {
		global $wpdb;
		$user = get_current_user_id();
		$wpdb->insert(
			self::table(),
			array(
				'type'          => $type,
				'entity'        => $entity,
				'entity_id'     => $entity_id,
				'scope_id'      => $scope,
				'payload_json'  => (string) wp_json_encode( $payload ),
				'actor_user_id' => $user > 0 ? $user : null,
				'created_at'    => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$seq = (int) $wpdb->insert_id;
		if ( $seq > 0 ) {
			Push::transport()->publish(
				$scope,
				array(
					'seq'       => $seq,
					'type'      => $type,
					'entity'    => $entity,
					'entity_id' => $entity_id,
					'payload'   => $payload,
				)
			);
		}
		return $seq;
	}

	/**
	 * The highest sequence number in a scope.
	 *
	 * @param int $scope Location id.
	 */
	public function latest_seq( int $scope ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(seq) FROM %i WHERE scope_id = %d', self::table(), $scope ) );
	}

	/**
	 * Events after a sequence number, oldest first.
	 *
	 * @param int      $scope Location id.
	 * @param int      $since Sequence number to start after.
	 * @param string[] $types Only these types; empty for all.
	 * @param int      $limit At most this many.
	 * @return array<int, array<string, mixed>>
	 */
	public function since( int $scope, int $since, array $types, int $limit ): array {
		global $wpdb;
		$rows   = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE scope_id = %d AND seq > %d ORDER BY seq ASC LIMIT %d', self::table(), $scope, $since, $limit ),
			ARRAY_A
		);
		$events = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( array() !== $types && ! in_array( $row['type'], $types, true ) ) {
				continue;
			}
			$payload  = json_decode( (string) $row['payload_json'], true );
			$events[] = array(
				'seq'        => (int) $row['seq'],
				'type'       => (string) $row['type'],
				'entity'     => (string) $row['entity'],
				'entity_id'  => (int) $row['entity_id'],
				'payload'    => is_array( $payload ) ? $payload : array(),
				'created_at' => (string) $row['created_at'],
			);
		}
		return $events;
	}

	/**
	 * Nothing is pruned until day close does it (ADR-016).
	 */
	public function pruned_seq(): int {
		return 0;
	}
}
