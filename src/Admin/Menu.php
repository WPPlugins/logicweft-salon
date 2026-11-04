<?php
/**
 * The LogicWeft Salon admin menu.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Admin;

use LogicWeft\Salon\Staff\Role;

/**
 * The top-level LogicWeft Salon menu. Screens add their pages under SLUG; the top item opens the first submenu
 * (plan A4: Staff; A5 adds Settings under the same slug).
 */
final class Menu {

	public const SLUG = 'logicweft-salon';

	/**
	 * Adds the top-level menu once.
	 */
	public static function add(): void {
		global $admin_page_hooks;
		if ( isset( $admin_page_hooks[ self::SLUG ] ) ) {
			return;
		}
		add_menu_page( __( 'LogicWeft Salon', 'logicweft-salon' ), __( 'LogicWeft Salon', 'logicweft-salon' ), Role::CAP_MANAGE, self::SLUG, array( StaffScreen::class, 'render' ), 'dashicons-calendar-alt', 56 );
		add_action( 'admin_menu', array( self::class, 'drop_duplicate' ), 999 );
	}

	/**
	 * Removes the item WordPress adds for the top-level page itself.
	 */
	public static function drop_duplicate(): void {
		remove_submenu_page( self::SLUG, self::SLUG );
	}
}
