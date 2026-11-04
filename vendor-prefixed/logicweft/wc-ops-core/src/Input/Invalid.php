<?php
/**
 * An invalid leaf, inside the input layer.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Input;

/**
 * Carries the reason up to where the leaf's path is known.
 *
 * @internal
 */
final class Invalid {

	/**
	 * Creates the marker.
	 *
	 * @param string $reason An InputResult reason code.
	 */
	public function __construct( public readonly string $reason ) {
	}
}
