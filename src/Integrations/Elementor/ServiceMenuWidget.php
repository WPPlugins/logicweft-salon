<?php
/**
 * The service menu widget for Elementor.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Integrations\Elementor;

use Elementor\Controls_Manager;
use Elementor\Widget_Base;
use LogicWeft\Salon\Booking\Showcase;

/**
 * Prints Showcase::service_menu() (plan D5, ADR-045). Loaded only from Elementor::register_widgets().
 */
final class ServiceMenuWidget extends Widget_Base {

	/**
	 * Widget name.
	 */
	public function get_name(): string {
		return 'logicweft-salon-service-menu';
	}

	/**
	 * Widget title.
	 */
	public function get_title(): string {
		return __( 'Salon service menu', 'logicweft-salon' );
	}

	/**
	 * Widget icon.
	 */
	public function get_icon(): string {
		return 'eicon-price-list';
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
		return array( 'salon', 'services', 'menu', 'prices' );
	}

	/**
	 * Styles Elementor prints with the widget, also in the editor preview.
	 *
	 * @return string[]
	 */
	public function get_style_depends(): array {
		return array( Showcase::STYLE );
	}

	/**
	 * Prices and "busy" holds change during the day: never cache the output.
	 */
	protected function is_dynamic_content(): bool {
		return true;
	}

	/**
	 * Controls: one category, and which details to show.
	 */
	protected function register_controls(): void {
		$this->start_controls_section(
			'content',
			array(
				'label' => __( 'Service menu', 'logicweft-salon' ),
				'tab'   => Controls_Manager::TAB_CONTENT,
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
		Controls::switchers(
			$this,
			array(
				'show_price'       => __( 'Show prices', 'logicweft-salon' ),
				'show_duration'    => __( 'Show durations', 'logicweft-salon' ),
				'show_description' => __( 'Show descriptions', 'logicweft-salon' ),
				'show_image'       => __( 'Show photos', 'logicweft-salon' ),
				'show_book'        => __( 'Show book buttons', 'logicweft-salon' ),
			)
		);
		$this->end_controls_section();
	}

	/**
	 * Front end and editor preview.
	 */
	protected function render(): void {
		$settings = $this->get_settings_for_display();
		echo wp_kses_post( Showcase::service_menu( is_array( $settings ) ? $settings : array() ) );
	}
}
