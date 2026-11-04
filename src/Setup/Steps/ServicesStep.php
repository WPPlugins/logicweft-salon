<?php
/**
 * Setup step: the first services.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Setup\Steps;

use LogicWeft\Salon\Products\Minutes;
use LogicWeft\Salon\Products\ServiceProduct;
use LogicWeft\Salon\Settings\Settings;
use LogicWeft\Salon\Setup\Team;
use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\AuditContext;
use LogicWeft\Salon\Vendor\WcOpsCore\Setup\SetupRefusal;
use LogicWeft\Salon\Vendor\WcOpsCore\Setup\SetupStep;

/**
 * Up to ROWS published `salon_service` products (A3), each given to every active stylist. Adds, never replaces.
 * May be skipped.
 */
final class ServicesStep implements SetupStep {

	public const ROWS = 5;

	/**
	 * A price: a decimal string (empty rows may leave it blank, so it is checked per named row).
	 */
	private const DECIMAL = '/^\d{1,12}(\.\d{1,4})?$/';

	/**
	 * Step id.
	 */
	public function id(): string {
		return 'services';
	}

	/**
	 * Capability on top of the setup one.
	 */
	public function capability(): string {
		return 'edit_products';
	}

	/**
	 * Setup can finish without it.
	 */
	public function required(): bool {
		return false;
	}

	/**
	 * Fields.
	 *
	 * @return array<string, string|array<string, mixed>>
	 */
	public function args(): array {
		return array(
			'services' => array(
				'type'  => 'list',
				'max'   => self::ROWS,
				'items' => array(
					'type'       => 'object',
					'properties' => array(
						'name'    => array(
							'type' => 'text',
							'max'  => 191,
						),
						'minutes' => array(
							'type' => 'int',
							'min'  => 1,
							'max'  => Minutes::MAX,
						),
						'price'   => array(
							'type' => 'text',
							'max'  => 17,
						),
					),
				),
			),
		);
	}

	/**
	 * Current values: the services there are.
	 *
	 * @param int $scope Location id.
	 * @return array<string, mixed>
	 */
	public function values( int $scope ): array {
		$names = array();
		foreach ( Team::service_ids() as $id ) {
			$product = wc_get_product( $id );
			if ( $product ) {
				$names[] = $product->get_name();
			}
		}
		return array(
			'existing' => $names,
			'minutes'  => (int) Settings::get( Settings::SERVICE_DURATION ),
		);
	}

	/**
	 * Creates the services with a name and gives them to the staff.
	 *
	 * @param AuditContext         $context Context.
	 * @param array<string, mixed> $data    Sanitized data.
	 * @throws SetupRefusal When no service is named.
	 */
	public function save( AuditContext $context, array $data ): void {
		$rows = array_values(
			array_filter(
				is_array( $data['services'] ?? null ) ? $data['services'] : array(),
				static fn( mixed $row ): bool => is_array( $row ) && '' !== trim( (string) ( $row['name'] ?? '' ) )
			)
		);
		if ( array() === $rows ) {
			$refusal = new SetupRefusal( SetupRefusal::INVALID, array( 'errors' => array( 'services' => 'required' ) ) );
			throw $refusal;
		}
		foreach ( $rows as $i => $row ) {
			$price = trim( (string) ( $row['price'] ?? '' ) );
			if ( '' !== $price && 1 !== preg_match( self::DECIMAL, $price ) ) {
				$refusal = new SetupRefusal( SetupRefusal::INVALID, array( 'errors' => array( 'services.' . $i . '.price' => 'format' ) ) );
				throw $refusal;
			}
		}
		$ids = array();
		foreach ( $rows as $row ) {
			$ids[] = self::create( trim( (string) $row['name'] ), (int) ( $row['minutes'] ?? Settings::get( Settings::SERVICE_DURATION ) ), trim( (string) ( $row['price'] ?? '' ) ) )->get_id();
		}
		Team::give_services( $ids );
	}

	/**
	 * A new published service with the Booking settings' defaults.
	 *
	 * @param string $name    Name.
	 * @param int    $minutes Duration.
	 * @param string $price   Decimal string, or empty.
	 * @param int[]  $terms   Product category ids.
	 */
	public static function create( string $name, int $minutes, string $price, array $terms = array() ): ServiceProduct {
		$product = new ServiceProduct();
		$product->set_name( $name );
		$product->set_status( 'publish' );
		$product->set_regular_price( $price );
		$product->set_duration( max( 1, min( Minutes::MAX, $minutes ) ) );
		$product->set_buffer_before( (int) Settings::get( Settings::SERVICE_BUFFER_BEFORE ) );
		$product->set_buffer_after( (int) Settings::get( Settings::SERVICE_BUFFER_AFTER ) );
		$product->set_online_bookable( (bool) Settings::get( Settings::SERVICE_ONLINE_BOOKABLE ) );
		if ( array() !== $terms ) {
			$product->set_category_ids( $terms );
		}
		$product->save();
		return $product;
	}
}
