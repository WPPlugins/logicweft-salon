<?php
/**
 * Plugin Name: LogicWeft Salon – Booking, Front Desk & Day Close for WooCommerce
 * Plugin URI:  https://salon.logicweft.com
 * Description: Online booking, front desk Operator App, stylist screens, client cards and day close for salons, spas and beauty parlours on WooCommerce.
 * Version:     1.10.0
 * Author:      LogicWeft
 * Author URI:  https://logicweft.com
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: logicweft-salon
 * Domain Path: /languages
 * Requires at least: 6.6
 * Requires PHP: 8.1
 * Requires Plugins: woocommerce
 * WC requires at least: 9.5
 * WC tested up to: 11.3
 *
 * @package LogicWeft_Salon
 */

defined( 'ABSPATH' ) || exit;

define( 'LOGICWEFT_SALON_VERSION', '1.10.0' );
define( 'LOGICWEFT_SALON_FILE', __FILE__ );
define( 'LOGICWEFT_SALON_PATH', plugin_dir_path( __FILE__ ) );
define( 'LOGICWEFT_SALON_URL', plugin_dir_url( __FILE__ ) );

require_once LOGICWEFT_SALON_PATH . 'logicweft-salon-autoload.php';

add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', LOGICWEFT_SALON_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', LOGICWEFT_SALON_FILE, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function (): void {
		if ( ! \LogicWeft\Salon\Requirements::met() ) {
			return; // Requirements shows its single admin notice.
		}
		\LogicWeft\Salon\Plugin::boot();
	}
);

register_activation_hook( __FILE__, array( \LogicWeft\Salon\Install\Installer::class, 'activate' ) );
