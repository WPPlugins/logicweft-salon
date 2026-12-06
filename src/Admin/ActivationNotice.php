<?php
/**
 * The one notice after activation.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Admin;

use LogicWeft\Salon\Setup\Setup;

/**
 * Shown to shop managers after activation until one of them dismisses it or setup is complete, with a link to the
 * setup wizard (ADR-042; the core's SetupNotice is not used, so this stays the only notice); nothing else nags (WordPress.org
 * guideline 11). Dismissal is an AJAX request with a nonce, sent by an inline script on an empty handle.
 */
final class ActivationNotice {

	public const OPTION = 'logicweft_salon_activation_notice';
	public const ACTION = 'logicweft_salon_dismiss_activation_notice';
	public const HANDLE = 'logicweft-salon-activation-notice';

	/**
	 * Marks the notice as due; called on activation.
	 */
	public static function queue(): void {
		update_option( self::OPTION, 1, false );
	}

	/**
	 * Hooks the notice and its dismissal.
	 */
	public static function register(): void {
		add_action( 'admin_notices', array( self::class, 'render' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'wp_ajax_' . self::ACTION, array( self::class, 'dismiss' ) );
	}

	/**
	 * Whether this user sees it now.
	 */
	public static function due(): bool {
		return (bool) get_option( self::OPTION, false ) && current_user_can( 'manage_woocommerce' ) && ! Setup::complete();
	}

	/**
	 * Prints the notice.
	 */
	public static function render(): void {
		if ( ! self::due() ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen || ! self::shows_on( (string) $screen->id ) ) {
			return;
		}
		wp_admin_notice(
			esc_html__( 'LogicWeft Salon is active. Set up your salon: hours, staff, services and a booking page, in about 10 minutes.', 'logicweft-salon' )
				. ' <a class="button button-primary" href="' . esc_url( SetupPage::url() ) . '">' . esc_html__( 'Set up your salon', 'logicweft-salon' ) . '</a>'
				// The demo is a choice from the start (ADR-084): the link opens the wizard's demo step, which loads nothing by itself.
				. ( Setup::demo()->loaded() ? '' : ' <a href="' . esc_url( SetupPage::url( 'demo' ) ) . '">' . esc_html__( 'Or look around with a demo salon first', 'logicweft-salon' ) . '</a>' ),
			array(
				'type'           => 'info',
				'dismissible'    => true,
				'id'             => 'logicweft-salon-activation-notice',
				'paragraph_wrap' => true,
			)
		);
	}

	/**
	 * Whether the notice belongs on an admin screen: only the Dashboard, Plugins, WooCommerce and LogicWeft Salon
	 * screens, never the wizard it points to (as Plattivo 1.0.4 after its WordPress.org review).
	 *
	 * @param string $screen_id `WP_Screen::$id`.
	 */
	public static function shows_on( string $screen_id ): bool {
		if ( str_contains( $screen_id, SetupPage::SLUG ) ) {
			return false;
		}
		return in_array( $screen_id, array( 'dashboard', 'plugins' ), true ) || str_contains( $screen_id, 'woocommerce' ) || str_contains( $screen_id, 'logicweft-salon' );
	}

	/**
	 * Sends the dismissal when the notice's close button is clicked.
	 */
	public static function enqueue(): void {
		if ( ! self::due() ) {
			return;
		}
		wp_register_script( self::HANDLE, false, array(), LOGICWEFT_SALON_VERSION, true );
		wp_enqueue_script( self::HANDLE );
		// The values are JSON-encoded where they are added to the script.
		wp_add_inline_script(
			self::HANDLE,
			'(function(c){document.addEventListener("click",function(e){var b=e.target;if(!b||!b.closest||!b.closest("#logicweft-salon-activation-notice .notice-dismiss")){return;}var d=new FormData();d.append("action",c.action);d.append("_ajax_nonce",c.nonce);fetch(c.url,{method:"POST",credentials:"same-origin",body:d});});})(' . wp_json_encode(
				array(
					'url'    => admin_url( 'admin-ajax.php' ),
					'action' => self::ACTION,
					'nonce'  => wp_create_nonce( self::ACTION ),
				)
			) . ');'
		);
	}

	/**
	 * AJAX: forgets the notice for everyone.
	 */
	public static function dismiss(): void {
		check_ajax_referer( self::ACTION );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( null, 403 );
		}
		delete_option( self::OPTION );
		wp_send_json_success();
	}
}
