<?php
/**
 * The logicweft-salon/booking block and [logicweft_salon_booking] shortcode.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Booking;

use LogicWeft\Salon\Integrations\Elementor\Elementor;
use LogicWeft\Salon\Account\MyAccount;
use LogicWeft\Salon\Rest\QuoteController;
use LogicWeft\Salon\Rest\ServicesController;
use LogicWeft\Salon\Rest\SlotsController;

/**
 * Dynamic block (server-rendered from blocks/booking/block.json) and the equivalent shortcode; both print
 * BookingApp's mount. Also hooks the Elementor widget, which loads only when Elementor does.
 */
final class BookingBlock {

	public const NAME = 'logicweft-salon/booking';

	public const SHORTCODE = 'logicweft_salon_booking';

	/**
	 * Hooks registration.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'register_block' ) );
		add_shortcode( self::SHORTCODE, array( self::class, 'shortcode' ) );
		ServicesController::register();
		SlotsController::register();
		QuoteController::register();
		StoreApiBooking::register();
		Payment::register();
		Confirmation::register();
		MyAccount::register();
		Elementor::register();
	}

	/**
	 * Registers the block from block.json.
	 */
	public static function register_block(): void {
		register_block_type(
			plugin_dir_path( LOGICWEFT_SALON_FILE ) . 'blocks/booking',
			array( 'render_callback' => array( self::class, 'render_block' ) )
		);
	}

	/**
	 * Block output, wide or full when the block is aligned so.
	 *
	 * @param mixed $attributes Block attributes.
	 */
	public static function render_block( $attributes = array() ): string {
		$attributes = is_array( $attributes ) ? $attributes : array();
		$align      = in_array( $attributes['align'] ?? null, array( 'wide', 'full' ), true ) ? 'align' . $attributes['align'] : '';
		return BookingApp::render( $attributes, $align );
	}

	/**
	 * Shortcode output: `[logicweft_salon_booking service="12" category="hair"]`.
	 *
	 * @param mixed $atts Shortcode attributes ('' when none).
	 */
	public static function shortcode( $atts = array() ): string {
		$atts = shortcode_atts(
			array(
				'service'  => 0,
				'category' => '',
			),
			is_array( $atts ) ? $atts : array(),
			self::SHORTCODE
		);
		return BookingApp::render( $atts );
	}
}
