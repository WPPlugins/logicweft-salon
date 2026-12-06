<?php
/**
 * Where a stuck owner finds help: the support forum, the setup guide and the review form.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Admin;

/**
 * The plugin's help links (ADR-084): Support, Guides and "Rate this plugin" under its row on the Plugins screen, and
 * one "Need help?" line on the setup screen. Plain links only: nothing is fetched or sent, and nothing here is a
 * notice.
 */
final class Help {

	/**
	 * The plugin's support forum on WordPress.org.
	 */
	public const SUPPORT = 'https://wordpress.org/support/plugin/logicweft-salon/';

	/**
	 * The setup guide on logicweft.com.
	 */
	public const GUIDES = 'https://logicweft.com/guides/woocommerce-salon-booking-setup';

	/**
	 * Hooks the Plugins screen's row.
	 */
	public static function register(): void {
		add_filter( 'plugin_row_meta', array( self::class, 'row_meta' ), 10, 2 );
	}

	/**
	 * Adds Support, Guides and Rate this plugin to this plugin's row.
	 *
	 * @param array<int|string, string> $meta Links under the description.
	 * @param string                    $file The row's plugin file.
	 * @return array<int|string, string>
	 */
	public static function row_meta( array $meta, string $file ): array {
		if ( plugin_basename( LOGICWEFT_SALON_FILE ) !== $file ) {
			return $meta;
		}
		$meta['logicweft-salon-support'] = ProPage::external_link( self::SUPPORT, __( 'Support', 'logicweft-salon' ) );
		$meta['logicweft-salon-guides']  = ProPage::external_link( self::GUIDES, __( 'Guides', 'logicweft-salon' ) );
		$meta['logicweft-salon-rate']    = ProPage::external_link( ReviewPrompt::REVIEW_URL, __( 'Rate this plugin', 'logicweft-salon' ) );
		return $meta;
	}

	/**
	 * The "Need help?" line, as HTML for wp_kses() with ProPage::ALLOWED.
	 */
	public static function line(): string {
		return sprintf(
			/* translators: 1: "Ask in the support forum" link, 2: "read the setup guide" link. */
			esc_html__( 'Need help? %1$s or %2$s.', 'logicweft-salon' ),
			ProPage::external_link( self::SUPPORT, __( 'Ask in the support forum', 'logicweft-salon' ) ),
			ProPage::external_link( self::GUIDES, __( 'read the setup guide', 'logicweft-salon' ) )
		);
	}

	/**
	 * Prints the line in its own paragraph.
	 */
	public static function render(): void {
		echo '<p class="lws-help">' . wp_kses( self::line(), ProPage::ALLOWED ) . '</p>';
	}
}
