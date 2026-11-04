<?php
/**
 * Services from a CSV file.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Import;

use LogicWeft\Salon\Products\Minutes;
use LogicWeft\Salon\Products\ProductTypes;
use LogicWeft\Salon\Settings\Settings;
use LogicWeft\Salon\Setup\Steps\ServicesStep;
use WC_Product;

/**
 * Creates `salon_service` products (ADR-044). A name that already exists is skipped, never overwritten.
 */
final class ServiceImporter implements Importer {

	/**
	 * Lower-cased names of the services that exist, filled on first use.
	 *
	 * @var array<string, true>|null
	 */
	private ?array $names = null;

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Services', 'logicweft-salon' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function columns(): array {
		return array(
			'name'            => __( 'Required. Rows with a name that already exists are skipped.', 'logicweft-salon' ),
			'duration'        => __( 'Minutes. Empty uses the default from Booking settings.', 'logicweft-salon' ),
			'price'           => __( 'Decimal, for example 45.00.', 'logicweft-salon' ),
			'category'        => __( 'Product category name, created when missing.', 'logicweft-salon' ),
			'buffer_before'   => __( 'Minutes before the service.', 'logicweft-salon' ),
			'buffer_after'    => __( 'Minutes after the service.', 'logicweft-salon' ),
			'online_bookable' => __( 'yes or no.', 'logicweft-salon' ),
			'description'     => __( 'Shown on the booking page.', 'logicweft-salon' ),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function schema(): array {
		$minutes = array(
			'type' => 'int',
			'min'  => 0,
			'max'  => Minutes::MAX,
		);
		return array(
			'name'            => array(
				'type'     => 'text',
				'max'      => 191,
				'required' => true,
			),
			'duration'        => array(
				'type' => 'int',
				'min'  => 1,
				'max'  => Minutes::MAX,
			),
			'price'           => 'decimal',
			'category'        => array(
				'type' => 'text',
				'max'  => 191,
			),
			'buffer_before'   => $minutes,
			'buffer_after'    => $minutes,
			'online_bookable' => 'bool',
			'description'     => array(
				'type' => 'textarea',
				'max'  => 2000,
			),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $row Sanitized row.
	 */
	public function check( array $row ): array {
		$name = is_string( $row['name'] ?? null ) ? trim( $row['name'] ) : '';
		if ( '' === $name ) {
			return array(
				'status'  => Imports::ERROR,
				'message' => __( 'Add a name.', 'logicweft-salon' ),
			);
		}
		if ( isset( $this->names()[ mb_strtolower( $name ) ] ) ) {
			return array(
				'status'  => Imports::SKIP,
				'message' => __( 'Skip: a service with this name exists.', 'logicweft-salon' ),
			);
		}
		return array(
			'status'  => Imports::CREATE,
			'message' => '',
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $row Sanitized row.
	 */
	public function write( array $row ): void {
		$name    = trim( (string) $row['name'] );
		$terms   = array();
		$minutes = is_int( $row['duration'] ?? null ) ? $row['duration'] : (int) Settings::get( Settings::SERVICE_DURATION );
		if ( is_string( $row['category'] ?? null ) && '' !== $row['category'] ) {
			$term = term_exists( $row['category'], 'product_cat' );
			if ( ! is_array( $term ) ) {
				$term = wp_insert_term( $row['category'], 'product_cat' );
			}
			if ( is_array( $term ) ) {
				$terms[] = (int) $term['term_id'];
			}
		}
		$product = ServicesStep::create( $name, $minutes, is_string( $row['price'] ?? null ) ? $row['price'] : '', $terms );
		if ( is_int( $row['buffer_before'] ?? null ) ) {
			$product->set_buffer_before( $row['buffer_before'] );
		}
		if ( is_int( $row['buffer_after'] ?? null ) ) {
			$product->set_buffer_after( $row['buffer_after'] );
		}
		if ( is_bool( $row['online_bookable'] ?? null ) ) {
			$product->set_online_bookable( $row['online_bookable'] );
		}
		if ( is_string( $row['description'] ?? null ) ) {
			$product->set_description( $row['description'] );
		}
		$product->save();
		$this->names();
		$this->names[ mb_strtolower( $name ) ] = true;
	}

	/**
	 * The existing service names.
	 *
	 * @return array<string, true>
	 */
	private function names(): array {
		if ( null === $this->names ) {
			$this->names = array();
			$products    = wc_get_products(
				array(
					'type'   => ProductTypes::SERVICE,
					'status' => array( 'publish', 'draft', 'pending', 'private' ),
					'limit'  => -1,
				)
			);
			foreach ( is_array( $products ) ? $products : array() as $product ) {
				if ( $product instanceof WC_Product ) {
					$this->names[ mb_strtolower( $product->get_name() ) ] = true;
				}
			}
		}
		return $this->names;
	}
}
