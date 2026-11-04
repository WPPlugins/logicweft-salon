<?php
/**
 * Demo part: services, their categories and rooms.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Setup\Demo;

use RuntimeException;
use LogicWeft\Salon\Locations\LocationRepository;
use LogicWeft\Salon\Resources\ResourceRepository;
use LogicWeft\Salon\Setup\Setup;
use LogicWeft\Salon\Setup\Steps\ServicesStep;
use WC_Product;
use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\AuditContext;
use LogicWeft\Salon\Vendor\WcOpsCore\Demo\DemoPart;
use LogicWeft\Salon\Vendor\WcOpsCore\Demo\DemoRecorder;

/**
 * Luma Hair & Spa's 40 services in five categories, and three rooms (ADR-042). A category that already exists is
 * used and kept.
 */
final class ServicesPart implements DemoPart {

	/**
	 * Category => [name, minutes, price] rows.
	 *
	 * @return array<string, array<int, array{0: string, 1: int, 2: string}>>
	 */
	public static function menu(): array {
		return array(
			__( 'Hair', 'logicweft-salon' )   => array(
				array( __( 'Women\'s haircut', 'logicweft-salon' ), 45, '40.00' ),
				array( __( 'Men\'s haircut', 'logicweft-salon' ), 30, '25.00' ),
				array( __( 'Kids\' haircut', 'logicweft-salon' ), 20, '15.00' ),
				array( __( 'Blow-dry', 'logicweft-salon' ), 30, '25.00' ),
				array( __( 'Fringe trim', 'logicweft-salon' ), 10, '8.00' ),
				array( __( 'Updo', 'logicweft-salon' ), 60, '55.00' ),
				array( __( 'Keratin smoothing', 'logicweft-salon' ), 120, '150.00' ),
				array( __( 'Beard trim', 'logicweft-salon' ), 15, '12.00' ),
			),
			__( 'Colour', 'logicweft-salon' ) => array(
				array( __( 'Root touch-up', 'logicweft-salon' ), 60, '50.00' ),
				array( __( 'Full colour', 'logicweft-salon' ), 90, '80.00' ),
				array( __( 'Half-head highlights', 'logicweft-salon' ), 90, '85.00' ),
				array( __( 'Full-head highlights', 'logicweft-salon' ), 120, '110.00' ),
				array( __( 'Balayage', 'logicweft-salon' ), 150, '140.00' ),
				array( __( 'Toner', 'logicweft-salon' ), 30, '25.00' ),
				array( __( 'Colour correction', 'logicweft-salon' ), 180, '180.00' ),
				array( __( 'Grey blending', 'logicweft-salon' ), 60, '55.00' ),
			),
			__( 'Skin', 'logicweft-salon' )   => array(
				array( __( 'Classic facial', 'logicweft-salon' ), 60, '60.00' ),
				array( __( 'Express facial', 'logicweft-salon' ), 30, '35.00' ),
				array( __( 'Hydrating facial', 'logicweft-salon' ), 75, '75.00' ),
				array( __( 'Brow shaping', 'logicweft-salon' ), 15, '15.00' ),
				array( __( 'Brow tint', 'logicweft-salon' ), 15, '12.00' ),
				array( __( 'Lash tint', 'logicweft-salon' ), 20, '15.00' ),
				array( __( 'Lash lift', 'logicweft-salon' ), 45, '50.00' ),
				array( __( 'Upper lip wax', 'logicweft-salon' ), 10, '8.00' ),
			),
			__( 'Nails', 'logicweft-salon' )  => array(
				array( __( 'Classic manicure', 'logicweft-salon' ), 30, '25.00' ),
				array( __( 'Gel manicure', 'logicweft-salon' ), 45, '35.00' ),
				array( __( 'Classic pedicure', 'logicweft-salon' ), 45, '35.00' ),
				array( __( 'Gel pedicure', 'logicweft-salon' ), 60, '45.00' ),
				array( __( 'Gel removal', 'logicweft-salon' ), 15, '10.00' ),
				array( __( 'Nail art (per hand)', 'logicweft-salon' ), 20, '15.00' ),
				array( __( 'Acrylic full set', 'logicweft-salon' ), 90, '60.00' ),
				array( __( 'Acrylic infill', 'logicweft-salon' ), 60, '40.00' ),
			),
			__( 'Spa', 'logicweft-salon' )    => array(
				array( __( 'Swedish massage (60 min)', 'logicweft-salon' ), 60, '70.00' ),
				array( __( 'Swedish massage (90 min)', 'logicweft-salon' ), 90, '95.00' ),
				array( __( 'Deep tissue massage', 'logicweft-salon' ), 60, '80.00' ),
				array( __( 'Hot stone massage', 'logicweft-salon' ), 75, '90.00' ),
				array( __( 'Head massage', 'logicweft-salon' ), 20, '20.00' ),
				array( __( 'Body scrub', 'logicweft-salon' ), 45, '55.00' ),
				array( __( 'Back massage', 'logicweft-salon' ), 30, '40.00' ),
				array( __( 'Foot reflexology', 'logicweft-salon' ), 45, '50.00' ),
			),
		);
	}

	/**
	 * Part id.
	 */
	public function id(): string {
		return 'services';
	}

	/**
	 * Manifest kinds.
	 *
	 * @return list<string>
	 */
	public function kinds(): array {
		return array( 'products', 'terms', 'rooms' );
	}

	/**
	 * Creates the services and rooms.
	 *
	 * @param AuditContext $context  Context.
	 * @param DemoRecorder $recorder Recorder.
	 * @throws RuntimeException When a category cannot be created.
	 */
	public function seed( AuditContext $context, DemoRecorder $recorder ): void {
		foreach ( self::menu() as $category => $rows ) {
			$existing = term_exists( $category, 'product_cat' );
			if ( is_array( $existing ) ) {
				$term = (int) $existing['term_id'];
			} else {
				$created = wp_insert_term( $category, 'product_cat' );
				if ( is_wp_error( $created ) ) {
					$error = new RuntimeException( $created->get_error_message() );
					throw $error;
				}
				$term = (int) $created['term_id'];
				$recorder->flag( 'terms', 'term', $term );
			}
			foreach ( $rows as $row ) {
				$recorder->flag_object( 'products', ServicesStep::create( $row[0], $row[1], $row[2], array( $term ) ) );
			}
		}
		$rooms    = new ResourceRepository();
		$location = LocationRepository::primary()->id;
		foreach ( array( __( 'Treatment room 1', 'logicweft-salon' ), __( 'Treatment room 2', 'logicweft-salon' ), __( 'Nail bar', 'logicweft-salon' ) ) as $name ) {
			$recorder->record( 'rooms', $rooms->create( $location, $name ) );
		}
	}

	/**
	 * Deletes flagged services and categories, and the rooms.
	 *
	 * @param AuditContext             $context Context.
	 * @param array<string, list<int>> $ids     Ids.
	 */
	public function remove( AuditContext $context, array $ids ): void {
		$flag = Setup::demo()->flag();
		foreach ( $ids['products'] ?? array() as $id ) {
			$product = wc_get_product( $id );
			if ( $product instanceof WC_Product && $flag->is_object( $product ) ) {
				$product->delete( true );
			}
		}
		foreach ( $ids['terms'] ?? array() as $id ) {
			if ( $flag->is( 'term', $id ) ) {
				wp_delete_term( $id, 'product_cat' );
			}
		}
		$rooms = new ResourceRepository();
		foreach ( $ids['rooms'] ?? array() as $id ) {
			$rooms->delete( $id );
		}
	}

	/**
	 * How many are left.
	 *
	 * @param array<string, list<int>> $ids Ids.
	 */
	public function remaining( array $ids ): int {
		$rooms = new ResourceRepository();
		return count( array_filter( $ids['products'] ?? array(), static fn( int $id ): bool => null !== get_post( $id ) ) )
			+ count( array_filter( $ids['terms'] ?? array(), static fn( int $id ): bool => null !== term_exists( $id, 'product_cat' ) ) )
			+ count( array_filter( $ids['rooms'] ?? array(), array( $rooms, 'exists' ) ) );
	}
}
