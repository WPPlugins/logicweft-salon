<?php
/**
 * A staff profile.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Staff;

/**
 * One `logicweft_salon_staff` row: the WordPress user's salon profile (spec "Staff management", Profiles).
 */
final class StaffProfile {

	public const LEVELS = array( 'junior', 'senior', 'director' );

	public const ACTIVE   = 'active';
	public const INACTIVE = 'inactive';

	/**
	 * Creates the profile.
	 *
	 * @param int      $id              Row id, 0 before the first save.
	 * @param int      $user_id         WordPress user.
	 * @param int      $location_id     Location (Free has one).
	 * @param string   $display_name    Name shown to clients.
	 * @param string   $level           One of LEVELS, or "".
	 * @param string   $bio             Bio.
	 * @param int|null $photo_id        Media attachment id.
	 * @param Skill[]  $skills          Services the stylist can do.
	 * @param string   $languages       Languages spoken, comma separated.
	 * @param bool     $online_bookable Clients can book them online.
	 * @param bool     $show_on_website Shown in staff grids on the website.
	 * @param string   $status          `active` or `inactive`.
	 * @param int      $sort_order      Order in lists.
	 * @param int|null $lead_time       Own lead time in minutes, or null for the salon's (ADR-049).
	 */
	public function __construct(
		public readonly int $id,
		public readonly int $user_id,
		public readonly int $location_id,
		public readonly string $display_name,
		public readonly string $level = '',
		public readonly string $bio = '',
		public readonly ?int $photo_id = null,
		public readonly array $skills = array(),
		public readonly string $languages = '',
		public readonly bool $online_bookable = true,
		public readonly bool $show_on_website = true,
		public readonly string $status = self::ACTIVE,
		public readonly int $sort_order = 0,
		public readonly ?int $lead_time = null
	) {
	}

	/**
	 * The skill for a service, or null when the stylist does not do it.
	 *
	 * @param int $service_id Service product id.
	 */
	public function skill( int $service_id ): ?Skill {
		foreach ( $this->skills as $skill ) {
			if ( $skill->service_id === $service_id ) {
				return $skill;
			}
		}
		return null;
	}
}
