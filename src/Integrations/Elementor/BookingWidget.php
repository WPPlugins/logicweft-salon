<?php
/**
 * The booking widget for Elementor.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Integrations\Elementor;

use Elementor\Controls_Manager;
use Elementor\Widget_Base;
use LogicWeft\Salon\Booking\BookingApp;

/**
 * Prints BookingApp's mount, like the block and the shortcode; the same two options as controls. Loaded only from
 * Elementor::register_widgets().
 */
final class BookingWidget extends Widget_Base {

	/**
	 * Widget name.
	 */
	public function get_name(): string {
		return 'logicweft-salon-booking';
	}

	/**
	 * Widget title.
	 */
	public function get_title(): string {
		return __( 'Salon booking', 'logicweft-salon' );
	}

	/**
	 * Widget icon.
	 */
	public function get_icon(): string {
		return 'eicon-calendar';
	}

	/**
	 * Panel categories.
	 *
	 * @return string[]
	 */
	public function get_categories(): array {
		return array( 'general' );
	}

	/**
	 * Search keywords.
	 *
	 * @return string[]
	 */
	public function get_keywords(): array {
		return array( 'salon', 'booking', 'appointment' );
	}

	/**
	 * Nonce and config change per visitor: never cache the output.
	 */
	protected function is_dynamic_content(): bool {
		return true;
	}

	/**
	 * Controls: start on a service, or show one category.
	 */
	protected function register_controls(): void {
		$this->start_controls_section(
			'content',
			array(
				'label' => __( 'Booking', 'logicweft-salon' ),
				'tab'   => Controls_Manager::TAB_CONTENT,
			)
		);
		$this->add_control(
			'service',
			array(
				'label'       => __( 'Start on service (product ID)', 'logicweft-salon' ),
				'type'        => Controls_Manager::NUMBER,
				'min'         => 0,
				'default'     => 0,
				'description' => __( 'Leave at 0 to show the whole menu.', 'logicweft-salon' ),
			)
		);
		$this->add_control(
			'category',
			array(
				'label'       => __( 'Category slug', 'logicweft-salon' ),
				'type'        => Controls_Manager::TEXT,
				'default'     => '',
				'description' => __( 'Show only this service category.', 'logicweft-salon' ),
			)
		);
		$this->end_controls_section();
	}

	/**
	 * Front end and editor preview.
	 */
	protected function render(): void {
		$settings = $this->get_settings_for_display();
		echo wp_kses_post( BookingApp::render( is_array( $settings ) ? $settings : array() ) );
	}
}
