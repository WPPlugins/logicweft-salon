<?php
/**
 * Appointment statuses and the moves between them.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Appointments;

/**
 * Pure PHP: the spec's status flow (docs/spec.md "Today board", ADR-010).
 */
final class StatusMachine {

	public const REQUESTED   = 'requested';
	public const CONFIRMED   = 'confirmed';
	public const REMINDED    = 'reminded';
	public const ARRIVED     = 'arrived';
	public const IN_CHAIR    = 'in_chair';
	public const FINISHED    = 'finished';
	public const PAID        = 'paid';
	public const CLOSED      = 'closed';
	public const NO_SHOW     = 'no_show';
	public const CANCELLED   = 'cancelled';
	public const RESCHEDULED = 'rescheduled';

	/**
	 * Who cancelled.
	 */
	public const BY_CLIENT = 'client';
	public const BY_SALON  = 'salon';

	/**
	 * Allowed next statuses of each status; terminal statuses have none.
	 *
	 * @var array<string, string[]>
	 */
	public const TRANSITIONS = array(
		self::REQUESTED   => array( self::CONFIRMED, self::CANCELLED, self::RESCHEDULED ),
		self::CONFIRMED   => array( self::REMINDED, self::ARRIVED, self::NO_SHOW, self::CANCELLED, self::RESCHEDULED ),
		self::REMINDED    => array( self::ARRIVED, self::NO_SHOW, self::CANCELLED, self::RESCHEDULED ),
		self::ARRIVED     => array( self::IN_CHAIR, self::CANCELLED ),
		self::IN_CHAIR    => array( self::FINISHED ),
		self::FINISHED    => array( self::PAID ),
		self::PAID        => array( self::CLOSED ),
		self::CLOSED      => array(),
		self::NO_SHOW     => array(),
		self::CANCELLED   => array(),
		self::RESCHEDULED => array(),
	);

	/**
	 * Every status.
	 *
	 * @return string[]
	 */
	public static function statuses(): array {
		return array_keys( self::TRANSITIONS );
	}

	/**
	 * Whether a status is known.
	 *
	 * @param string $status Status.
	 */
	public static function is_status( string $status ): bool {
		return isset( self::TRANSITIONS[ $status ] );
	}

	/**
	 * Whether a status has no way out.
	 *
	 * @param string $status Status.
	 */
	public static function is_terminal( string $status ): bool {
		return self::is_status( $status ) && array() === self::TRANSITIONS[ $status ];
	}

	/**
	 * Whether $from may move to $to.
	 *
	 * @param string $from Current status.
	 * @param string $to   Next status.
	 */
	public static function can( string $from, string $to ): bool {
		return self::is_status( $from ) && in_array( $to, self::TRANSITIONS[ $from ], true );
	}

	/**
	 * Throws unless $from may move to $to.
	 *
	 * @param string $from Current status.
	 * @param string $to   Next status.
	 * @throws InvalidTransition When the move is not allowed.
	 */
	public static function assert( string $from, string $to ): void {
		if ( ! self::can( $from, $to ) ) {
			$error = new InvalidTransition( sprintf( 'An appointment cannot move from "%s" to "%s".', $from, $to ) );
			throw $error;
		}
	}

	/**
	 * The action fired when an appointment enters a status.
	 *
	 * @param string $status Status.
	 */
	public static function action( string $status ): string {
		return 'logicweft_salon/appointment/' . $status;
	}
}
