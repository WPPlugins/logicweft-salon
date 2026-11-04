<?php
/**
 * One leave or blocked-time row.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Scheduling;

use InvalidArgumentException;

/**
 * Leave or blocked time in UTC (`logicweft_salon_staff_leave`, ADR-002). Only approved rows make a stylist unavailable.
 */
final class LeaveRow {

	public const LEAVE   = 'leave';
	public const BLOCKED = 'blocked';

	public const REQUESTED = 'requested';
	public const APPROVED  = 'approved';
	public const REJECTED  = 'rejected';

	/**
	 * Creates the row.
	 *
	 * @param Interval $interval UTC time range.
	 * @param string   $kind     `leave` or `blocked`.
	 * @param string   $status   `requested`, `approved` or `rejected`.
	 *
	 * @throws InvalidArgumentException On a bad kind or status.
	 */
	public function __construct(
		public readonly Interval $interval,
		public readonly string $kind = self::LEAVE,
		public readonly string $status = self::APPROVED
	) {
		if ( ! in_array( $kind, array( self::LEAVE, self::BLOCKED ), true ) ) {
			$error = new InvalidArgumentException( 'Leave kind must be leave or blocked.' );
			throw $error;
		}
		if ( ! in_array( $status, array( self::REQUESTED, self::APPROVED, self::REJECTED ), true ) ) {
			$error = new InvalidArgumentException( 'Unknown leave status.' );
			throw $error;
		}
	}
}
