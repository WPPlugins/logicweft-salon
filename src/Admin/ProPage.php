<?php
/**
 * LogicWeft Salon → Free vs Pro, and the plugin's links on the Plugins screen.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Admin;

use LogicWeft\Salon\Setup\Setup;

/**
 * The static path from this plugin to LogicWeft Salon Pro (ADR-081): a Set up or Settings link and a Pro link in the
 * Plugins screen row (ADR-084: Set up until the wizard is finished), a plain Free vs Pro page, and the links the
 * setup wizard and the Payments settings print. Nothing here is a notice, and nothing changes what a feature of this
 * plugin does. Every Pro mention is hidden once Pro is active.
 */
final class ProPage {

	public const SLUG = 'logicweft-salon-free-vs-pro';

	/**
	 * Pro's pricing page on logicweft.com.
	 */
	public const PRICING = 'https://logicweft.com/pricing/logicweft-salon-pro';

	/**
	 * The markup these links use, for wp_kses() where they are printed.
	 */
	public const ALLOWED = array(
		'a'    => array(
			'href'   => true,
			'target' => true,
			'rel'    => true,
		),
		'span' => array( 'class' => true ),
	);

	/**
	 * Hooks the Plugins screen links and, without Pro, the page.
	 */
	public static function register(): void {
		add_filter( 'plugin_action_links_' . plugin_basename( LOGICWEFT_SALON_FILE ), array( self::class, 'action_links' ) );
		if ( ! self::pro_active() ) {
			add_action( 'admin_menu', array( self::class, 'menu' ), 99 );
		}
	}

	/**
	 * Whether LogicWeft Salon Pro is active. Used only to hide the links to Pro (ADR-081), never to change a feature.
	 */
	public static function pro_active(): bool {
		return defined( 'LOGICWEFT_SALON_PRO_VERSION' );
	}

	/**
	 * Adds LogicWeft Salon → Free vs Pro, last in the menu.
	 */
	public static function menu(): void {
		add_submenu_page( Menu::SLUG, __( 'LogicWeft Salon Pro', 'logicweft-salon' ), __( 'Free vs Pro', 'logicweft-salon' ), 'manage_woocommerce', self::SLUG, array( self::class, 'render' ) );
	}

	/**
	 * The pricing page's address, tagged with where the link was.
	 *
	 * @param string $medium  Where in WordPress: plugins-screen or wp-admin.
	 * @param string $content Which link: row-link, admin-page or payments-settings.
	 */
	public static function pricing_url( string $medium, string $content ): string {
		return add_query_arg(
			array(
				'utm_source'   => 'salon-plugin',
				'utm_medium'   => $medium,
				'utm_campaign' => 'salon-free',
				'utm_content'  => $content,
			),
			self::PRICING
		);
	}

	/**
	 * Filters the plugin's row on the Plugins screen.
	 *
	 * @param array<int|string, string> $links Links.
	 * @return array<int|string, string>
	 */
	public static function action_links( array $links ): array {
		return self::links( $links, self::pro_active(), current_user_can( 'manage_woocommerce' ), Setup::complete() );
	}

	/**
	 * Set up (until setup is complete) or Settings first, then the plugin's own links, then Pro's unless Pro is
	 * active.
	 *
	 * @param array<int|string, string> $links    Links WordPress adds (Deactivate).
	 * @param bool                      $pro      Whether Pro is active.
	 * @param bool                      $settings Whether the user may open Settings and the setup wizard.
	 * @param bool                      $complete Whether setup is complete.
	 * @return array<int|string, string>
	 */
	public static function links( array $links, bool $pro, bool $settings, bool $complete = true ): array {
		if ( $settings && ! $complete ) {
			$links = array( 'setup' => sprintf( '<a href="%1$s">%2$s</a>', esc_url( SetupPage::url() ), esc_html__( 'Set up', 'logicweft-salon' ) ) ) + $links;
		} elseif ( $settings ) {
			$links = array( 'settings' => sprintf( '<a href="%1$s">%2$s</a>', esc_url( admin_url( 'admin.php?page=' . LocationPage::SLUG ) ), esc_html__( 'Settings', 'logicweft-salon' ) ) ) + $links;
		}
		if ( ! $pro ) {
			$links['logicweft-salon-pro'] = self::external_link( self::pricing_url( 'plugins-screen', 'row-link' ), __( 'Get LogicWeft Salon Pro', 'logicweft-salon' ) );
		}
		return $links;
	}

	/**
	 * The setup wizard's finished-screen item, or null with Pro.
	 *
	 * @return array{url: string, label: string}|null
	 */
	public static function wizard_link(): ?array {
		if ( self::pro_active() ) {
			return null;
		}
		return array(
			'url'   => admin_url( 'admin.php?page=' . self::SLUG ),
			'label' => __( 'See what LogicWeft Salon Pro adds', 'logicweft-salon' ),
		);
	}

	/**
	 * The Payments settings note under the no-show wording, as HTML, or '' with Pro.
	 */
	public static function payments_note(): string {
		if ( self::pro_active() ) {
			return '';
		}
		return esc_html__( 'Charging a deposit, a late-cancel fee or a no-show fee needs LogicWeft Salon Pro, a separate paid plugin.', 'logicweft-salon' ) . ' ' . self::external_link( self::pricing_url( 'wp-admin', 'payments-settings' ), __( 'About Pro', 'logicweft-salon' ) );
	}

	/**
	 * What each plugin does, by area.
	 *
	 * @return array<array{area: string, free: string, pro: string}>
	 */
	public static function rows(): array {
		return array(
			array(
				'area' => __( 'Payments', 'logicweft-salon' ),
				'free' => __( 'Full prepayment or pay at the salon, a cancellation window and your policy wording', 'logicweft-salon' ),
				'pro'  => __( 'Deposits, late-cancel fees and no-show fees', 'logicweft-salon' ),
			),
			array(
				'area' => __( 'Counter', 'logicweft-salon' ),
				'free' => __( 'Take payment in the Operator App, add services, add-ons and retail to the ticket, apply a coupon', 'logicweft-salon' ),
				'pro'  => __( 'A counter POS with split payments and tips; tax invoices and credit notes', 'logicweft-salon' ),
			),
			array(
				'area' => __( 'Bookings', 'logicweft-salon' ),
				'free' => __( 'Online booking with staff choice, several services, add-ons and guest booking', 'logicweft-salon' ),
				'pro'  => __( 'Group, recurring and class bookings', 'logicweft-salon' ),
			),
			array(
				'area' => __( 'Products', 'logicweft-salon' ),
				'free' => __( 'Retail in the same cart as services', 'logicweft-salon' ),
				'pro'  => __( 'Packages and memberships, gift cards, a client wallet and loyalty points', 'logicweft-salon' ),
			),
			array(
				'area' => __( 'Clients', 'logicweft-salon' ),
				'free' => __( 'Client cards with history, notes, allergies and tags', 'logicweft-salon' ),
				'pro'  => __( 'Consent forms, client segments and client import', 'logicweft-salon' ),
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
		echo '<div class="wrap lws-admin"><h1>' . esc_html__( 'LogicWeft Salon Pro', 'logicweft-salon' ) . '</h1>';
		echo '<p>' . esc_html__( 'LogicWeft Salon is a complete booking system for one salon, and it stays free. LogicWeft Salon Pro is a separate paid plugin for the money and client tools a busier salon uses. You install it next to this plugin; your settings, clients and bookings stay where they are.', 'logicweft-salon' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr>';
		printf( '<th scope="col">%1$s</th><th scope="col">%2$s</th><th scope="col">%3$s</th>', esc_html__( 'Area', 'logicweft-salon' ), esc_html__( 'LogicWeft Salon (free)', 'logicweft-salon' ), esc_html__( 'LogicWeft Salon Pro adds', 'logicweft-salon' ) );
		echo '</tr></thead><tbody>';
		foreach ( self::rows() as $row ) {
			printf( '<tr><th scope="row">%1$s</th><td>%2$s</td><td>%3$s</td></tr>', esc_html( $row['area'] ), esc_html( $row['free'] ), esc_html( $row['pro'] ) );
		}
		echo '</tbody></table>';
		echo '<p>' . wp_kses( self::external_link( self::pricing_url( 'wp-admin', 'admin-page' ), __( 'See Pro plans and pricing on logicweft.com', 'logicweft-salon' ) ), self::ALLOWED ) . '</p>';
		echo '</div>';
	}

	/**
	 * A link that opens in a new tab.
	 *
	 * @param string $url   Address.
	 * @param string $label Words.
	 */
	public static function external_link( string $url, string $label ): string {
		return sprintf( '<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s<span class="screen-reader-text"> %3$s</span></a>', esc_url( $url ), esc_html( $label ), esc_html__( '(opens in a new tab)', 'logicweft-salon' ) );
	}
}
