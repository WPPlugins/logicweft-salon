<?php
/**
 * Elementor integration.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Integrations\Elementor;

use LogicWeft\Salon\Booking\BookingApp;

/**
 * Registers LogicWeft Salon's Elementor widgets on `elementor/widgets/register` (Elementor's Widgets_Manager fires it with
 * itself), so the widgets (booking form, service menu, staff grid), which extend \Elementor\Widget_Base, load only
 * when Elementor does.
 */
final class Elementor {

	/**
	 * Hooks registration.
	 */
	public static function register(): void {
		add_action( 'elementor/widgets/register', array( self::class, 'register_widgets' ) );
		// The editor preview renders widgets over AJAX, too late to enqueue: load the booking bundle up front.
		add_action( 'elementor/preview/enqueue_scripts', array( BookingApp::class, 'enqueue' ) );
	}

	/**
	 * Registers the widgets.
	 *
	 * @param mixed $widgets_manager \Elementor\Widgets_Manager.
	 */
	public static function register_widgets( $widgets_manager ): void {
		if ( $widgets_manager instanceof \Elementor\Widgets_Manager ) {
			$widgets_manager->register( new BookingWidget() );
			$widgets_manager->register( new ServiceMenuWidget() );
			$widgets_manager->register( new StaffGridWidget() );
		}
	}
}
