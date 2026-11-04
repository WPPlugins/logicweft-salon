<?php
/**
 * The one admin notice until setup is complete.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Setup;

use Closure;

/**
 * Plattivo's setup notice for any plugin (ADR-004 §4): shown to users with the setup capability until setup is
 * complete, only on the screens the plugin allows (by default the Dashboard, Plugins and WooCommerce's screens;
 * Plattivo 073f) and never on the setup page itself, dismissed per user through a nonce- and
 * capability-checked admin-post link into `_{prefix}_setup_notice_dismissed`. No redirect on activation, nothing
 * else.
 */
final class SetupNotice {

	/**
	 * Creates the notice.
	 *
	 * @param SetupProgress                                                                                  $progress   Progress.
	 * @param string                                                                                         $capability The plugin's setup capability.
	 * @param string                                                                                         $page       The setup page's slug (the notice hides on screens containing it).
	 * @param string                                                                                         $url        The setup page's URL.
	 * @param Closure(): array{title: string, text: string, button: string, dismiss: string, denied: string} $words      Translated words, read when shown or refused.
	 * @param Closure(): void|null                                                                           $terminate  Ends the request after the redirect; `exit` by default.
	 * @param Closure(string): bool|null                                                                     $screens    Whether the notice may show on a screen id; `default_screen()` if null.
	 */
	public function __construct(
		private readonly SetupProgress $progress,
		private readonly string $capability,
		private readonly string $page,
		private readonly string $url,
		private readonly Closure $words,
		private readonly ?Closure $terminate = null,
		private readonly ?Closure $screens = null,
	) {
	}

	/**
	 * The default screens: the Dashboard, Plugins and WooCommerce's screens. A plugin adds its own in its
	 * `$screens`, e.g. `fn( $id ) => SetupNotice::default_screen( $id ) || str_contains( $id, 'logicweft-salon' )`, as
	 * Plattivo's reminder after review round 3 shows on the Restaurant screens.
	 *
	 * @param string $id Screen id.
	 */
	public static function default_screen( string $id ): bool {
		if ( in_array( $id, array( 'dashboard', 'plugins' ), true ) || str_contains( $id, 'woocommerce' ) ) {
			return true;
		}
		return function_exists( 'wc_get_screen_ids' ) && in_array( $id, wc_get_screen_ids(), true );
	}

	/**
	 * The admin-post action, e.g. "plattivo_dismiss_setup".
	 */
	public function action(): string {
		return $this->progress->prefix() . '_dismiss_setup';
	}

	/**
	 * The user meta key, e.g. "_plattivo_setup_notice_dismissed".
	 */
	public function meta_key(): string {
		return '_' . $this->progress->prefix() . '_setup_notice_dismissed';
	}

	/**
	 * Hooks the notice and its dismissal.
	 */
	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'admin_post_' . $this->action(), array( $this, 'dismiss' ) );
	}

	/**
	 * Whether the current user sees the notice on the current screen.
	 */
	public function visible(): bool {
		if ( $this->progress->complete() || ! current_user_can( $this->capability ) ) {
			return false;
		}
		if ( '' !== (string) get_user_meta( get_current_user_id(), $this->meta_key(), true ) ) {
			return false;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen ) {
			return false;
		}
		$id = (string) $screen->id;
		if ( str_contains( $id, $this->page ) ) {
			return false;
		}
		return null === $this->screens ? self::default_screen( $id ) : ( $this->screens )( $id );
	}

	/**
	 * Prints the notice (admin_notices).
	 */
	public function render(): void {
		if ( ! $this->visible() ) {
			return;
		}
		$words = ( $this->words )();
		printf(
			'<div class="notice notice-info"><p><strong>%1$s</strong> %2$s</p><p><a class="button button-primary" href="%3$s">%4$s</a> <a class="button-link" href="%5$s">%6$s</a></p></div>',
			esc_html( $words['title'] ),
			esc_html( $words['text'] ),
			esc_url( $this->url ),
			esc_html( $words['button'] ),
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . $this->action() ), $this->action() ) ),
			esc_html( $words['dismiss'] )
		);
	}

	/**
	 * Dismisses the notice for the current user and goes back (admin_post_{action}); a user without the setup
	 * capability gets a 403 and nothing changes.
	 */
	public function dismiss(): void {
		check_admin_referer( $this->action() );
		if ( ! current_user_can( $this->capability ) ) {
			wp_die( esc_html( ( $this->words )()['denied'] ), '', array( 'response' => 403 ) );
		}
		update_user_meta( get_current_user_id(), $this->meta_key(), 1 );
		$back = wp_get_referer();
		wp_safe_redirect( false === $back ? admin_url() : $back );
		if ( null !== $this->terminate ) {
			( $this->terminate )();
			return;
		}
		exit;
	}
}
