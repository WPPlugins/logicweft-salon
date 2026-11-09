<?php
/**
 * Why a day could not be closed.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\DayClose;

use RuntimeException;

/**
 * Carries a reason and data, never words: the plugin turns it into its own translated REST problem (Plattivo
 * answers `409 day_closed` and `409 day_has_open_orders`).
 */
final class DayCloseConflict extends RuntimeException {

	public const INVALID_DATE = 'invalid_date';
	public const NOT_STARTED  = 'not_started';
	public const CLOSED       = 'day_closed';
	public const BLOCKED      = 'blocked';
	public const NOT_CLOSED   = 'day_not_closed';
	public const NO_REOPEN    = 'not_reopenable';
	public const NO_REASON    = 'reason_required';

	/**
	 * Creates the conflict.
	 *
	 * @param string               $reason INVALID_DATE, NOT_STARTED, CLOSED or BLOCKED; for a reopen, NOT_CLOSED,
	 *                                     NO_REOPEN (the store cannot) or NO_REASON.
	 * @param array<string, mixed> $data   E.g. the blocking checks.
	 */
	public function __construct( public readonly string $reason, public readonly array $data = array() ) {
		parent::__construct( 'The day cannot be closed.' );
	}
}
