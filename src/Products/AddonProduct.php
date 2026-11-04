<?php
/**
 * The salon_addon product type.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Products;

use WC_Product_Simple;

/**
 * An add-on (head massage, hair spa upgrade): extra minutes and price, allowed on listed services (spec "Core data
 * model"). Priced like a simple product; never shipped.
 */
class AddonProduct extends WC_Product_Simple {

	public const TYPE = ProductTypes::ADDON;

	public const META_EXTRA_MINUTES = '_logicweft_salon_extra_minutes';
	public const META_SERVICES      = '_logicweft_salon_allowed_services';

	/**
	 * The product type slug.
	 */
	public function get_type(): string {
		return self::TYPE;
	}

	/**
	 * Add-ons are never shipped.
	 *
	 * @param string $context View or edit.
	 */
	public function get_virtual( $context = 'view' ): bool {
		return true;
	}

	/**
	 * Minutes it adds to the service.
	 */
	public function get_extra_minutes(): int {
		$value = $this->get_meta( self::META_EXTRA_MINUTES );
		return is_numeric( $value ) ? (int) $value : 0;
	}

	/**
	 * Sets the extra minutes.
	 *
	 * @param int $minutes 0 to 1440.
	 */
	public function set_extra_minutes( int $minutes ): void {
		$this->update_meta_data( self::META_EXTRA_MINUTES, (string) Minutes::check( $minutes, 0 ) );
	}

	/**
	 * Service product ids it may be added to.
	 *
	 * @return list<int>
	 */
	public function get_allowed_services(): array {
		$ids = $this->get_meta( self::META_SERVICES );
		return is_array( $ids ) ? array_values( array_map( 'intval', $ids ) ) : array();
	}

	/**
	 * Sets the services it may be added to.
	 *
	 * @param array<int> $ids Service product ids; duplicates and non-positive ids are dropped.
	 */
	public function set_allowed_services( array $ids ): void {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
		$this->update_meta_data( self::META_SERVICES, $ids );
	}

	/**
	 * Whether it may be added to this service.
	 *
	 * @param int $service_id Service product id.
	 */
	public function allowed_on( int $service_id ): bool {
		return in_array( $service_id, $this->get_allowed_services(), true );
	}
}
