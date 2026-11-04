<?php
/**
 * The staff grid widget for Elementor.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Integrations\Elementor;

use Elementor\Controls_Manager;
use Elementor\Widget_Base;
use LogicWeft\Salon\Booking\Showcase;

/**
 * Prints Showcase::staff_grid() (plan D5, ADR-045). Loaded only from Elementor::register_widgets().
 */
final class StaffGridWidget extends Widget_Base {

	/**
	 * Widget name.
	 */
	public function get_name(): string {
		return 'logicweft-salon-staff-grid';
	}

	/**
	 * Widget title.
	 */
	public function get_title(): string {
		return __( 'Salon staff grid', 'logicweft-salon' );
	}

	/**
	 * Widget icon.
	 */
	public function get_icon(): string {
		return 'eicon-person';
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
		return array( 'salon', 'staff', 'team', 'stylists' );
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
	 * Staff can be hidden from the website at any time: never cache the output.
	 */
	protected function is_dynamic_content(): bool {
		return true;
	}

	/**
	 * Controls: columns, bio and book buttons.
	 */
	protected function register_controls(): void {
		$this->start_controls_section(
			'content',
			array(
				'label' => __( 'Staff grid', 'logicweft-salon' ),
				'tab'   => Controls_Manager::TAB_CONTENT,
			)
		);
		$this->add_control(
			'columns',
			array(
				'label'   => __( 'Columns on wide screens', 'logicweft-salon' ),
				'type'    => Controls_Manager::SELECT,
				'default' => '3',
				'options' => array(
					'1' => '1',
					'2' => '2',
					'3' => '3',
					'4' => '4',
				),
			)
		);
		Controls::switchers(
			$this,
			array(
				'show_bio'  => __( 'Show bios', 'logicweft-salon' ),
				'show_book' => __( 'Show book buttons', 'logicweft-salon' ),
			)
		);
		$this->end_controls_section();
	}

	/**
	 * Front end and editor preview.
	 */
	protected function render(): void {
		$settings = $this->get_settings_for_display();
		echo wp_kses_post( Showcase::staff_grid( is_array( $settings ) ? $settings : array() ) );
	}
}
