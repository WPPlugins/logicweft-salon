<?php
/**
 * LogicWeft Salon → QR codes.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Admin;

use LogicWeft\Salon\Qr\QrCode;
use LogicWeft\Salon\Qr\QrPages;
use LogicWeft\Salon\Settings\QrSettings;

/**
 * The QR generator (plan B9, ADR-037): the join and book codes, drawn locally as SVG, with their links and a
 * download for printing. No script and no form.
 */
final class QrScreen {

	public const SLUG = 'logicweft-salon-qr';

	/**
	 * Hooks the menu after the Settings page creates the top-level item.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 20 );
	}

	/**
	 * Adds LogicWeft Salon → QR codes.
	 */
	public static function menu(): void {
		add_submenu_page( LocationPage::MENU, __( 'QR codes', 'logicweft-salon' ), __( 'QR codes', 'logicweft-salon' ), 'manage_woocommerce', self::SLUG, array( self::class, 'render' ) );
	}

	/**
	 * The codes to show.
	 *
	 * @return array<array{key: string, title: string, help: string, url: string, file: string}>
	 */
	public static function codes(): array {
		return array(
			array(
				'key'   => QrPages::JOIN,
				'title' => __( 'Join the walk-in queue', 'logicweft-salon' ),
				'help'  => __( 'Put this at the door. Clients join the queue, see their estimated wait and get a message when their chair is ready.', 'logicweft-salon' ),
				'url'   => QrPages::url( QrPages::JOIN ),
				'file'  => 'logicweft-salon-qr-join.svg',
			),
			array(
				'key'   => QrPages::BOOK,
				'title' => __( 'Book your next visit', 'logicweft-salon' ),
				'help'  => __( 'Put this on the reception counter or a mirror. Clients see the menu and book their next visit before they leave.', 'logicweft-salon' ),
				'url'   => QrPages::url( QrPages::BOOK ),
				'file'  => 'logicweft-salon-qr-book.svg',
			),
		);
	}

	/**
	 * Prints the page.
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage LogicWeft Salon settings.', 'logicweft-salon' ), 403 );
		}
		echo '<div class="wrap lws-admin"><h1>' . esc_html__( 'QR codes', 'logicweft-salon' ) . '</h1>';
		echo '<p>' . esc_html__( 'Print these codes and put them up in the salon. They are made on this site; no outside service sees your links.', 'logicweft-salon' ) . '</p>';
		if ( ! QrSettings::join_open() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The walk-in queue is off, so the join page tells clients to ask at reception.', 'logicweft-salon' ) . '</p></div>';
		}
		foreach ( self::codes() as $code ) {
			$svg  = ( new QrCode( $code['url'] ) )->svg( 6 );
			$data = 'data:image/svg+xml,' . rawurlencode( $svg );
			echo '<div class="card"><h2>' . esc_html( $code['title'] ) . '</h2>';
			echo '<p>' . esc_html( $code['help'] ) . '</p>';
			echo '<p><img src="' . esc_attr( $data ) . '" width="240" height="240" alt="' . esc_attr( $code['title'] ) . '"></p>';
			echo '<p><a href="' . esc_url( $code['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $code['url'] ) . '</a></p>';
			echo '<p><a class="button" download="' . esc_attr( $code['file'] ) . '" href="' . esc_attr( $data ) . '">' . esc_html__( 'Download SVG', 'logicweft-salon' ) . '</a></p></div>';
		}
		echo '</div>';
	}
}
