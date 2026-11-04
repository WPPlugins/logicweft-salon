<?php
/**
 * Demo part: clients.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Setup\Demo;

use LogicWeft\Salon\Clients\Client;
use LogicWeft\Salon\Clients\ClientRepository;
use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\AuditContext;
use LogicWeft\Salon\Vendor\WcOpsCore\Demo\DemoPart;
use LogicWeft\Salon\Vendor\WcOpsCore\Demo\DemoRecorder;

/**
 * Sixty phone-only clients (no email, so no message reaches anyone); a phone a real client has is skipped.
 */
final class ClientsPart implements DemoPart {

	public const COUNT = 60;

	private const FIRST = array( 'Aisha', 'Ben', 'Chloe', 'Dev', 'Emma', 'Farah', 'George', 'Hana', 'Ivan', 'Julia', 'Kiran', 'Lucia' );

	private const LAST = array( 'Patel', 'Smith', 'Okafor', 'Garcia', 'Kim' );

	/**
	 * Part id.
	 */
	public function id(): string {
		return 'clients';
	}

	/**
	 * Manifest kinds.
	 *
	 * @return list<string>
	 */
	public function kinds(): array {
		return array( 'clients' );
	}

	/**
	 * The demo phone of client $i.
	 *
	 * @param int $i Index.
	 */
	public static function phone( int $i ): string {
		return '+1555010' . sprintf( '%04d', $i );
	}

	/**
	 * Creates the clients.
	 *
	 * @param AuditContext $context  Context.
	 * @param DemoRecorder $recorder Recorder.
	 */
	public function seed( AuditContext $context, DemoRecorder $recorder ): void {
		$repository = new ClientRepository();
		for ( $i = 0; $i < self::COUNT; $i++ ) {
			$phone = self::phone( $i );
			if ( null !== $repository->find_by_phone( $phone ) ) {
				continue;
			}
			$name = self::FIRST[ $i % count( self::FIRST ) ] . ' ' . self::LAST[ intdiv( $i, count( self::FIRST ) ) % count( self::LAST ) ];
			$recorder->record( 'clients', $repository->save( new Client( 0, $phone, $name ) )->id );
		}
	}

	/**
	 * Deletes the clients.
	 *
	 * @param AuditContext             $context Context.
	 * @param array<string, list<int>> $ids     Ids.
	 */
	public function remove( AuditContext $context, array $ids ): void {
		$repository = new ClientRepository();
		foreach ( $ids['clients'] ?? array() as $id ) {
			$repository->delete( $id );
		}
	}

	/**
	 * How many are left.
	 *
	 * @param array<string, list<int>> $ids Ids.
	 */
	public function remaining( array $ids ): int {
		$repository = new ClientRepository();
		return count( array_filter( $ids['clients'] ?? array(), static fn( int $id ): bool => null !== $repository->find( $id ) ) );
	}
}
