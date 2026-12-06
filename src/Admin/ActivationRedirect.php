<?php
/**
 * After activation, the setup wizard opens once.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Admin;

use LogicWeft\Salon\Requirements;
use LogicWeft\Salon\Setup\Setup;

/**
 * Sends the person who activated the plugin to the setup wizard, once, on their next ordinary wp-admin page
 * (ADR-084). The activation hook only leaves a flag that lasts a minute; nothing is redirected inside the hook. No
 * flag for a bulk or network activation, WP-CLI, REST or cron, someone who may not set the salon up, or a site that
 * does not meet the requirements. The redirect waits for a plain page view (never an AJAX, REST, cron or form
 * request), and is dropped in the network admin and once setup is complete.
 */
final class ActivationRedirect {

	public const TRANSIENT = 'logicweft_salon_activation_redirect';

	/**
	 * Hooks the redirect.
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'maybe_redirect' ) );
	}

	/**
	 * Whether an activation leaves the flag.
	 *
	 * @param bool $network_wide Activated for a whole network.
	 * @param bool $background   WP-CLI, REST or cron: nobody is looking at wp-admin.
	 * @param bool $bulk         Activated with other plugins from the Plugins screen's bulk form.
	 * @param bool $capable      Whether the user may run the setup wizard.
	 * @param bool $met          Whether the site meets the plugin's requirements.
	 */
	public static function should_queue( bool $network_wide, bool $background, bool $bulk, bool $capable, bool $met ): bool {
		return ! $network_wide && ! $background && ! $bulk && $capable && $met;
	}

	/**
	 * Leaves the flag for the current user; called on activation.
	 *
	 * @param bool $network_wide Whether the plugin is activated for a whole network.
	 */
	public static function queue( bool $network_wide ): void {
		$background = ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || wp_doing_cron();
		// The Plugins screen's bulk form posts this nonce, which WordPress has checked before it activates anything.
		$bulk = isset( $_POST['_wpnonce'] ) && false !== wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'bulk-plugins' );
		$met  = array() === Requirements::missing( PHP_VERSION, (string) get_bloginfo( 'version' ), defined( 'WC_VERSION' ) ? (string) WC_VERSION : null );
		if ( self::should_queue( $network_wide || is_network_admin(), $background, $bulk, current_user_can( Setup::CAPABILITY ), $met ) ) {
			set_transient( self::TRANSIENT, get_current_user_id(), MINUTE_IN_SECONDS );
		}
	}

	/**
	 * Where to send this request, or null. The flag is spent by the first page view of the person who activated the
	 * plugin; other requests leave it alone.
	 */
	public static function target(): ?string {
		$user = (int) get_transient( self::TRANSIENT );
		if ( $user <= 0 || get_current_user_id() !== $user ) {
			return null;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( 'get' !== $method || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return null;
		}
		delete_transient( self::TRANSIENT );
		if ( is_network_admin() || ! current_user_can( Setup::CAPABILITY ) || Setup::complete() ) {
			return null;
		}
		return SetupPage::url();
	}

	/**
	 * Admin init: opens the wizard when the flag says so.
	 */
	public static function maybe_redirect(): void {
		$url = self::target();
		if ( null === $url ) {
			return;
		}
		wp_safe_redirect( $url );
		exit;
	}
}
