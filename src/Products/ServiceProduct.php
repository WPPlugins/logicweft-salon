<?php
/**
 * The salon_service product type.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Products;

use LogicWeft\Salon\Settings\Settings;
use WC_Product_Variable;

/**
 * A bookable service (spec "Core data model"). Variations carry their own duration and price; without variations
 * the service is priced on its own General tab (ADR-005). Times are whole minutes, stored as product meta.
 */
class ServiceProduct extends WC_Product_Variable {

	public const TYPE = ProductTypes::SERVICE;

	public const META_DURATION       = '_logicweft_salon_duration';
	public const META_BUFFER_BEFORE  = '_logicweft_salon_buffer_before';
	public const META_BUFFER_AFTER   = '_logicweft_salon_buffer_after';
	public const META_ONLINE_BOOKING = '_logicweft_salon_online_bookable';
	public const META_LEAD_TIME      = '_logicweft_salon_lead_time';

	/**
	 * Longest lead time in minutes, as the salon setting allows (a week).
	 */
	public const MAX_LEAD_TIME = 10080;

	/**
	 * The product type slug.
	 */
	public function get_type(): string {
		return self::TYPE;
	}

	/**
	 * Services are never shipped.
	 *
	 * @param string $context View or edit.
	 */
	public function get_virtual( $context = 'view' ): bool {
		return true;
	}

	/**
	 * A service without variations shows its own price, like a simple product.
	 *
	 * @param string $price Unused, as in WooCommerce.
	 */
	public function get_price_html( $price = '' ): string {
		if ( array() !== $this->get_visible_children() ) {
			return parent::get_price_html( $price );
		}
		return (string) \WC_Product::get_price_html( $price );
	}

	/**
	 * Minutes the client is in the chair.
	 */
	public function get_duration(): int {
		return $this->minutes( self::META_DURATION, (int) Settings::get( Settings::SERVICE_DURATION ) );
	}

	/**
	 * Clean-up minutes before the service, not charged to the client's time.
	 */
	public function get_buffer_before(): int {
		return $this->minutes( self::META_BUFFER_BEFORE, (int) Settings::get( Settings::SERVICE_BUFFER_BEFORE ) );
	}

	/**
	 * Clean-up minutes after the service.
	 */
	public function get_buffer_after(): int {
		return $this->minutes( self::META_BUFFER_AFTER, (int) Settings::get( Settings::SERVICE_BUFFER_AFTER ) );
	}

	/**
	 * Whether clients can book it online.
	 */
	public function get_online_bookable(): bool {
		$value = $this->get_meta( self::META_ONLINE_BOOKING );
		return '' === $value ? (bool) Settings::get( Settings::SERVICE_ONLINE_BOOKABLE ) : 'yes' === $value;
	}

	/**
	 * The service's own lead time in minutes, or null to use the salon's (ADR-049).
	 */
	public function get_lead_time(): ?int {
		$value = $this->get_meta( self::META_LEAD_TIME );
		return is_numeric( $value ) ? (int) $value : null;
	}

	/**
	 * Sets the service's own lead time; null clears it.
	 *
	 * @param int|null $minutes 0 to MAX_LEAD_TIME, or null.
	 * @throws \InvalidArgumentException Out of range.
	 */
	public function set_lead_time( ?int $minutes ): void {
		if ( null === $minutes ) {
			$this->delete_meta_data( self::META_LEAD_TIME );
			return;
		}
		if ( $minutes < 0 || $minutes > self::MAX_LEAD_TIME ) {
			$error = new \InvalidArgumentException( 'Lead time must be between 0 and 10080 minutes.' );
			throw $error;
		}
		$this->update_meta_data( self::META_LEAD_TIME, (string) $minutes );
	}

	/**
	 * Sets the duration.
	 *
	 * @param int $minutes 1 to 1440.
	 */
	public function set_duration( int $minutes ): void {
		$this->update_meta_data( self::META_DURATION, (string) Minutes::check( $minutes, 1 ) );
	}

	/**
	 * Sets the buffer before.
	 *
	 * @param int $minutes 0 to 1440.
	 */
	public function set_buffer_before( int $minutes ): void {
		$this->update_meta_data( self::META_BUFFER_BEFORE, (string) Minutes::check( $minutes, 0 ) );
	}

	/**
	 * Sets the buffer after.
	 *
	 * @param int $minutes 0 to 1440.
	 */
	public function set_buffer_after( int $minutes ): void {
		$this->update_meta_data( self::META_BUFFER_AFTER, (string) Minutes::check( $minutes, 0 ) );
	}

	/**
	 * Sets whether clients can book it online.
	 *
	 * @param bool $bookable Bookable online.
	 */
	public function set_online_bookable( bool $bookable ): void {
		$this->update_meta_data( self::META_ONLINE_BOOKING, $bookable ? 'yes' : 'no' );
	}

	/**
	 * A stored minutes meta, or the default.
	 *
	 * @param string $key      Meta key.
	 * @param int    $fallback Default.
	 */
	private function minutes( string $key, int $fallback ): int {
		$value = $this->get_meta( $key );
		return is_numeric( $value ) ? (int) $value : $fallback;
	}
}
