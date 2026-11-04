<?php
/**
 * The language a client booked in.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\I18n;

use WC_Order;

/**
 * ADR-046. The booking page's locale (`determine_locale()`, which Polylang and WPML set per page) is kept on the
 * order, so the Store API answer and every later email, sent by Action Scheduler with no page around it, are in
 * the client's language.
 */
final class BookingLocale {

	public const META = '_logicweft_salon_locale';

	/**
	 * A locale the site has installed, from a BCP 47 tag ("ar" or "pt-BR") or a WordPress locale; '' otherwise.
	 *
	 * @param string $tag Locale sent by the booking widget.
	 */
	public static function installed( string $tag ): string {
		$locale = str_replace( '-', '_', $tag );
		if ( 'en_US' === $locale || in_array( $locale, get_available_languages(), true ) ) {
			return $locale;
		}
		return '';
	}

	/**
	 * Keeps the locale on the order (saved with the order).
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $locale Installed locale, or '' to keep none.
	 */
	public static function store( WC_Order $order, string $locale ): void {
		if ( '' !== $locale ) {
			$order->update_meta_data( self::META, $locale );
		}
	}

	/**
	 * The order's booking locale, or '' when none was kept.
	 *
	 * @param int $order_id Order id.
	 */
	public static function of_order( int $order_id ): string {
		$order = $order_id > 0 ? wc_get_order( $order_id ) : false;
		return $order instanceof WC_Order ? self::installed( (string) $order->get_meta( self::META ) ) : '';
	}

	/**
	 * Switches to a locale; pair a true result with restore_previous_locale().
	 *
	 * @param string $locale Installed locale, or ''.
	 * @return bool Whether it switched.
	 */
	public static function switch_to( string $locale ): bool {
		return '' !== $locale && switch_to_locale( $locale );
	}
}
