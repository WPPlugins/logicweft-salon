<?php
/**
 * Shared Elementor controls.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Integrations\Elementor;

use Elementor\Controls_Manager;
use Elementor\Widget_Base;

/**
 * Yes/no switchers, on by default (Elementor's switcher stores 'yes' or ''). Loaded only by the widgets.
 */
final class Controls {

	/**
	 * Adds one switcher per key.
	 *
	 * @param Widget_Base           $widget Widget.
	 * @param array<string, string> $labels Setting key => label.
	 */
	public static function switchers( Widget_Base $widget, array $labels ): void {
		foreach ( $labels as $key => $label ) {
			$widget->add_control(
				$key,
				array(
					'label'        => $label,
					'type'         => Controls_Manager::SWITCHER,
					'label_on'     => __( 'Show', 'logicweft-salon' ),
					'label_off'    => __( 'Hide', 'logicweft-salon' ),
					'return_value' => 'yes',
					'default'      => 'yes',
				)
			);
		}
	}
}
