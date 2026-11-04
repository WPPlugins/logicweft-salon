<?php
/**
 * Why the wizard refused a request.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Setup;

use RuntimeException;

/**
 * A reason and data, never words: the plugin answers with its own translated REST problem.
 */
final class SetupRefusal extends RuntimeException {

	public const UNKNOWN_STEP = 'unknown_step';
	public const FORBIDDEN    = 'forbidden';
	public const REQUIRED     = 'required';
	public const INCOMPLETE   = 'incomplete';
	public const INVALID      = 'invalid';

	/**
	 * Creates the refusal.
	 *
	 * @param string               $reason UNKNOWN_STEP, FORBIDDEN, REQUIRED, INCOMPLETE or INVALID.
	 * @param array<string, mixed> $data   E.g. the steps still to do, or field errors.
	 */
	public function __construct( public readonly string $reason, public readonly array $data = array() ) {
		parent::__construct( 'The setup step was refused.' );
	}
}
