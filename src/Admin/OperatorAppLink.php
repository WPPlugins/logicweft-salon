<?php
/**
 * LogicWeft Salon → Front desk: the way from wp-admin to the Operator App.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Admin;

use LogicWeft\Salon\Settings\Settings;
use LogicWeft\Salon\Setup\Bookability;
use LogicWeft\Salon\Staff\Role;

/**
 * A menu item that opens the Operator App (ADR-084): the app lives on the front of the site (/salon-app/), and
 * wp-admin had no lasting link to it. With pretty permalinks the item goes straight to the app; with plain
 * permalinks the app's address does not exist, so the page says so and links to Settings, Permalinks.
 */
final class OperatorAppLink {

	public const SLUG = 'logicweft-salon-operator-app';

	/**
	 * Hooks the menu.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
	}

	/**
	 * LogicWeft Salon → Front desk, right after the setup screen.
	 */
	public static function menu(): void {
		Menu::add();
		$hook = add_submenu_page( Menu::SLUG, __( 'Operator App', 'logicweft-salon' ), __( 'Front desk (Operator App)', 'logicweft-salon' ), Role::CAP_MANAGE, self::SLUG, array( self::class, 'render' ), 1 );
		if ( is_string( $hook ) ) {
			add_action( 'load-' . $hook, array( self::class, 'open' ) );
		}
	}

	/**
	 * Whether the app's address works: it is a rewrite rule, so it needs pretty permalinks.
	 */
	public static function available(): bool {
		return '' !== (string) get_option( 'permalink_structure', '' );
	}

	/**
	 * The app's address.
	 */
	public static function url(): string {
		return home_url( '/' . (string) Settings::get( Settings::OPERATOR_APP_SLUG ) . '/' );
	}

	/**
	 * Goes to the app before the page prints.
	 */
	public static function open(): void {
		if ( ! current_user_can( Role::CAP_MANAGE ) || ! self::available() ) {
			return;
		}
		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * The page, shown only when the app cannot open.
	 */
	public static function render(): void {
		if ( ! current_user_can( Role::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'You are not allowed to open the Operator App.', 'logicweft-salon' ), 403 );
		}
		echo '<div class="wrap lws-admin"><h1>' . esc_html__( 'Operator App', 'logicweft-salon' ) . '</h1>';
		if ( self::available() ) {
			echo '<p><a class="button button-primary" href="' . esc_url( self::url() ) . '">' . esc_html__( 'Open the Operator App', 'logicweft-salon' ) . '</a></p></div>';
			return;
		}
		echo '<p>' . esc_html( Bookability::permalinks_text() ) . '</p>';
		echo '<p><a class="button button-primary" href="' . esc_url( admin_url( 'options-permalink.php' ) ) . '">' . esc_html__( 'Open Settings, Permalinks', 'logicweft-salon' ) . '</a></p></div>';
	}
}
