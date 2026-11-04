<?php
/**
 * Minimum versions.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon;

use LogicWeft\Salon\Admin\ActivationNotice;

/**
 * Checks PHP, WordPress and WooCommerce before the plugin boots. When something is missing the plugin does
 * nothing but show one admin notice saying what.
 */
final class Requirements {

	public const PHP = '8.1';
	public const WP  = '6.6';
	public const WC  = '9.5';

	/**
	 * What is missing, as translated sentences; empty when everything is met.
	 *
	 * @param string      $php PHP version.
	 * @param string      $wp  WordPress version.
	 * @param string|null $wc  WooCommerce version, null when WooCommerce is not active.
	 * @return list<string>
	 */
	public static function missing( string $php, string $wp, ?string $wc ): array {
		$missing = array();
		if ( version_compare( $php, self::PHP, '<' ) ) {
			/* translators: 1: required PHP version, 2: running PHP version. */
			$missing[] = sprintf( __( 'LogicWeft Salon needs PHP %1$s or later; this site runs %2$s.', 'logicweft-salon' ), self::PHP, $php );
		}
		if ( version_compare( $wp, self::WP, '<' ) ) {
			/* translators: 1: required WordPress version, 2: running WordPress version. */
			$missing[] = sprintf( __( 'LogicWeft Salon needs WordPress %1$s or later; this site runs %2$s.', 'logicweft-salon' ), self::WP, $wp );
		}
		if ( null === $wc ) {
			$missing[] = __( 'LogicWeft Salon needs WooCommerce. Install and activate WooCommerce.', 'logicweft-salon' );
		} elseif ( version_compare( $wc, self::WC, '<' ) ) {
			/* translators: 1: required WooCommerce version, 2: running WooCommerce version. */
			$missing[] = sprintf( __( 'LogicWeft Salon needs WooCommerce %1$s or later; this site runs %2$s.', 'logicweft-salon' ), self::WC, $wc );
		}
		return $missing;
	}

	/**
	 * Whether this site meets them; when not, queues the admin notice.
	 */
	public static function met(): bool {
		$missing = self::missing( PHP_VERSION, (string) get_bloginfo( 'version' ), defined( 'WC_VERSION' ) ? (string) WC_VERSION : null );
		if ( array() === $missing ) {
			return true;
		}
		add_action(
			'admin_notices',
			static function () use ( $missing ): void {
				if ( ! current_user_can( 'activate_plugins' ) ) {
					return;
				}
				// Only where an owner looks for it: Dashboard, Plugins, WooCommerce and our screens (Guideline 11).
				$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
				if ( null === $screen || ! ActivationNotice::shows_on( (string) $screen->id ) ) {
					return;
				}
				wp_admin_notice(
					implode( ' ', array_map( 'esc_html', $missing ) ),
					array( 'type' => 'error' )
				);
			}
		);
		return false;
	}
}
