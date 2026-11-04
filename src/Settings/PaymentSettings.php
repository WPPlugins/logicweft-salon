<?php
/**
 * Payment and cancellation policy settings.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Settings;

/**
 * Booking payment settings and their defaults (spec "Settings", Payments; plan B5, ADR-025), registered through
 * `logicweft_salon/settings/register`. Fees are Pro: Free only shows the late-cancel and no-show wording.
 */
final class PaymentSettings {

	/**
	 * Whether the client may book and pay at the salon.
	 */
	public const PAY_AT_SALON = 'payment_pay_at_salon';

	/**
	 * Whether the client may prepay the full amount through WooCommerce.
	 */
	public const PREPAY = 'payment_prepay';

	/**
	 * Gateway ids allowed for paying a booking; empty allows every enabled gateway.
	 */
	public const GATEWAYS = 'payment_gateways';

	/**
	 * Free cancellation window in hours before the appointment; 0 shows no window.
	 */
	public const CANCEL_WINDOW = 'payment_cancel_window';

	/**
	 * Late-cancel wording shown with the policy.
	 */
	public const LATE_CANCEL_TEXT = 'payment_late_cancel_text';

	/**
	 * No-show wording shown with the policy.
	 */
	public const NO_SHOW_TEXT = 'payment_no_show_text';

	/**
	 * Allowed gateway ids, empty for all.
	 *
	 * @return string[]
	 */
	public static function gateways(): array {
		$ids = Settings::get( self::GATEWAYS );
		return is_array( $ids ) ? array_values( array_filter( array_map( 'sanitize_key', array_map( 'strval', $ids ) ) ) ) : array();
	}

	/**
	 * The cancellation window in hours.
	 */
	public static function cancel_window(): int {
		return max( 0, (int) Settings::get( self::CANCEL_WINDOW ) );
	}
}
