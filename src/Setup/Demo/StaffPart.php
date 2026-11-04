<?php
/**
 * Demo part: the team.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Setup\Demo;

use LogicWeft\Salon\Setup\Setup;
use LogicWeft\Salon\Setup\Team;
use LogicWeft\Salon\Staff\StaffRepository;
use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\AuditContext;
use LogicWeft\Salon\Vendor\WcOpsCore\Demo\DemoPart;
use LogicWeft\Salon\Vendor\WcOpsCore\Demo\DemoRecorder;

/**
 * Six stylists without logins (the plugin never creates users, ADR-051), working the salon's hours, each doing the
 * demo services of their categories. They are booked and shown like anyone else; a public demo site links its own
 * logins to them outside the plugin.
 */
final class StaffPart implements DemoPart {

	/**
	 * [name, level, category indexes] rows.
	 *
	 * @return array<int, array{0: string, 1: string, 2: int[]}>
	 */
	public static function team(): array {
		return array(
			array( 'Maya Fernandes', 'director', array( 0, 1 ) ),
			array( 'Arjun Rao', 'senior', array( 0, 1 ) ),
			array( 'Sofia Lindqvist', 'senior', array( 0, 2 ) ),
			array( 'Kwame Mensah', 'junior', array( 0 ) ),
			array( 'Priya Nair', 'senior', array( 3, 2 ) ),
			array( 'Lena Hoffmann', 'senior', array( 4, 2 ) ),
		);
	}

	/**
	 * Part id.
	 */
	public function id(): string {
		return 'staff';
	}

	/**
	 * Manifest kinds.
	 *
	 * @return list<string>
	 */
	public function kinds(): array {
		return array( 'staff' );
	}

	/**
	 * Creates the team.
	 *
	 * @param AuditContext $context  Context.
	 * @param DemoRecorder $recorder Recorder.
	 */
	public function seed( AuditContext $context, DemoRecorder $recorder ): void {
		$products = Setup::demo_ids( 'products' );
		Setup::quietly(
			static function () use ( $recorder, $products ): void {
				foreach ( self::team() as $order => $member ) {
					$services = array();
					foreach ( $member[2] as $category ) {
						$services = array_merge( $services, array_slice( $products, $category * 8, 8 ) );
					}
					$added = Team::add( $member[0], '', $member[1], true, true, $services, $order );
					$recorder->record( 'staff', $added['profile']->id );
				}
			}
		);
	}

	/**
	 * Deletes the profiles; no WordPress user is touched.
	 *
	 * @param AuditContext             $context Context.
	 * @param array<string, list<int>> $ids     Ids.
	 */
	public function remove( AuditContext $context, array $ids ): void {
		$repository = new StaffRepository();
		foreach ( $ids['staff'] ?? array() as $id ) {
			$repository->delete( $id );
		}
	}

	/**
	 * How many are left.
	 *
	 * @param array<string, list<int>> $ids Ids.
	 */
	public function remaining( array $ids ): int {
		$repository = new StaffRepository();
		return count( array_filter( $ids['staff'] ?? array(), static fn( int $id ): bool => null !== $repository->find( $id ) ) );
	}
}
