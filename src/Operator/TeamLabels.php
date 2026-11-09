<?php
/**
 * Who and where an appointment is, for the Operator App's cards.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Operator;

use LogicWeft\Salon\Appointments\Appointment;
use LogicWeft\Salon\Resources\ResourceRepository;
use LogicWeft\Salon\Staff\StaffRepository;

/**
 * The stylists and the room of an appointment as display text (ADR-069): a team service shows every stylist, a
 * room or device service its resource's name. Without either, a card reads as before.
 */
final class TeamLabels {

	/**
	 * Constructor.
	 *
	 * @param StaffRepository    $staff     Staff.
	 * @param ResourceRepository $resources Rooms and devices.
	 */
	public function __construct(
		private readonly StaffRepository $staff = new StaffRepository(),
		private readonly ResourceRepository $resources = new ResourceRepository()
	) {
	}

	/**
	 * The stylists' names, lead first, leaving one out (the reader of My day).
	 *
	 * @param Appointment $appointment Appointment.
	 * @param int         $except      Staff id to leave out, 0 for none.
	 * @return string[]
	 */
	public function names( Appointment $appointment, int $except = 0 ): array {
		$names = array();
		foreach ( $appointment->team() as $id ) {
			$member = $id === $except ? null : $this->staff->find( $id );
			if ( null !== $member ) {
				$names[] = wp_specialchars_decode( $member->display_name, ENT_QUOTES );
			}
		}
		return $names;
	}

	/**
	 * The stylists as one phrase ("Priya and Dev"), or ''.
	 *
	 * @param Appointment $appointment Appointment.
	 */
	public function staff( Appointment $appointment ): string {
		return self::join( $this->names( $appointment ) );
	}

	/**
	 * The room or device's name, or ''.
	 *
	 * @param Appointment $appointment Appointment.
	 */
	public function room( Appointment $appointment ): string {
		$id       = $appointment->room();
		$resource = null === $id ? null : $this->resources->find( $id );
		return null === $resource ? '' : wp_specialchars_decode( $resource->name, ENT_QUOTES );
	}

	/**
	 * Names as a list in the site's language ("Priya, Dev and Maya").
	 *
	 * @param string[] $names Names.
	 */
	public static function join( array $names ): string {
		return array() === $names ? '' : wp_sprintf_l( '%l', array_values( $names ) );
	}
}
