<?php
/**
 * What stands between a client and a booking, printed on the plugin's screens.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Admin;

use LogicWeft\Salon\Setup\Bookability;
use LogicWeft\Salon\Vendor\WcOpsCore\Assets\Assets;
use LogicWeft\Salon\Vendor\WcOpsCore\Assets\ViteManifest;

/**
 * The first-run checks as a short list (ADR-084): only what fails, each with one sentence and a link to the screen
 * that fixes it. Part of the page it is on (the setup screen, Staff, Services), shown only while something fails:
 * not an admin notice, and never on another plugin's screen.
 */
final class BookingChecks {

	/**
	 * Enqueues the list's style.
	 */
	public static function enqueue(): void {
		$assets = new Assets( 'logicweft_salon', LOGICWEFT_SALON_VERSION, new ViteManifest( plugin_dir_path( LOGICWEFT_SALON_FILE ) . 'assets/', plugin_dir_url( LOGICWEFT_SALON_FILE ) . 'assets/' ) );
		$assets->inline_style( 'booking-checks', '.lws-admin .lws-checks{max-width:880px;margin:16px 0;padding:4px 16px;border:1px solid currentColor;border-inline-start-width:4px}.lws-admin .lws-checks ul{margin:8px 0 12px;padding-inline-start:20px;list-style:disc}.lws-admin .lws-checks li{margin:0 0 8px}' );
	}

	/**
	 * Prints the problems, or nothing when a client can book.
	 *
	 * @param array<int, array{id: string, text: string, url: string, link: string}>|null $problems Problems, or null to check now.
	 */
	public static function render( ?array $problems = null ): void {
		$problems ??= Bookability::problems();
		if ( array() === $problems ) {
			return;
		}
		echo '<div class="lws-checks"><p><strong>' . esc_html__( 'Still to do before you take bookings', 'logicweft-salon' ) . '</strong></p><ul>';
		foreach ( $problems as $problem ) {
			printf(
				'<li data-check="%1$s">%2$s <a href="%3$s">%4$s</a></li>',
				esc_attr( $problem['id'] ),
				esc_html( $problem['text'] ),
				esc_url( $problem['url'] ),
				esc_html( $problem['link'] )
			);
		}
		echo '</ul></div>';
	}
}
