<?php
/**
 * Adds staff and gives them services, for the wizard and the demo.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Setup;

use RuntimeException;
use LogicWeft\Salon\Admin\StaffScreen;
use LogicWeft\Salon\Locations\LocationRepository;
use LogicWeft\Salon\Products\ProductTypes;
use LogicWeft\Salon\Scheduling\HoursRow;
use LogicWeft\Salon\Staff\Role;
use LogicWeft\Salon\Staff\Skill;
use LogicWeft\Salon\Staff\StaffProfile;
use LogicWeft\Salon\Staff\StaffRepository;
use WP_User;

/**
 * Adds staff for the wizard and the demo. A staff member may be linked to an existing WordPress user, who gets the
 * staff role and opens the Operator App; the plugin never creates or deletes users (ADR-051).
 */
final class Team {

	/**
	 * Adds a staff member and their weekly hours. With the email of an existing WordPress user, that user is linked
	 * and gets the staff role, so they can open the Operator App; otherwise the profile has no login. The plugin never
	 * creates users (ADR-051): an owner adds them in Users, Add New, and links them on the Staff screen.
	 *
	 * @param string $name         Display name.
	 * @param string $email        Email, or empty.
	 * @param string $level        One of StaffProfile::LEVELS, or empty.
	 * @param bool   $bookable     Bookable online.
	 * @param bool   $salon_hours  Work the salon's hours (else the Staff settings' template).
	 * @param int[]  $service_ids  Services they do.
	 * @param int    $sort_order   Sort order.
	 * @return array{user: int, profile: StaffProfile}
	 * @throws RuntimeException When that user is already on the staff.
	 */
	public static function add( string $name, string $email, string $level, bool $bookable, bool $salon_hours, array $service_ids, int $sort_order = 0 ): array {
		$repository = new StaffRepository();
		$user       = '' === $email ? false : get_user_by( 'email', $email );
		if ( $user instanceof WP_User ) {
			if ( null !== $repository->find_by_user( $user->ID ) ) {
				$error = new RuntimeException( 'That user is already on the staff.' );
				throw $error;
			}
			$user->add_role( Role::ROLE );
		}
		$profile = $repository->save(
			new StaffProfile(
				0,
				$user instanceof WP_User ? $user->ID : 0,
				LocationRepository::primary()->id,
				$name,
				in_array( $level, StaffProfile::LEVELS, true ) ? $level : '',
				'',
				null,
				array_map( static fn( int $id ): Skill => new Skill( $id ), $service_ids ),
				'',
				$bookable,
				true,
				StaffProfile::ACTIVE,
				$sort_order
			)
		);
		$repository->replace_weekly_hours( $profile, $salon_hours ? self::salon_hours() : StaffScreen::default_hours() );
		return array(
			'user'    => $user instanceof WP_User ? $user->ID : 0,
			'profile' => $profile,
		);
	}

	/**
	 * Adds services to every active stylist who does not do them yet.
	 *
	 * @param int[] $service_ids Service ids.
	 */
	public static function give_services( array $service_ids ): void {
		$repository = new StaffRepository();
		foreach ( $repository->all( true ) as $staff ) {
			$skills = $staff->skills;
			foreach ( $service_ids as $id ) {
				if ( null === $staff->skill( $id ) ) {
					$skills[] = new Skill( $id );
				}
			}
			if ( count( $skills ) === count( $staff->skills ) ) {
				continue;
			}
			$repository->save( new StaffProfile( $staff->id, $staff->user_id, $staff->location_id, $staff->display_name, $staff->level, $staff->bio, $staff->photo_id, $skills, $staff->languages, $staff->online_bookable, $staff->show_on_website, $staff->status, $staff->sort_order, $staff->lead_time ) );
		}
	}

	/**
	 * Published services' ids.
	 *
	 * @return int[]
	 */
	public static function service_ids(): array {
		$ids = wc_get_products(
			array(
				'type'   => ProductTypes::SERVICE,
				'status' => 'publish',
				'limit'  => -1,
				'return' => 'ids',
			)
		);
		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * The salon's weekly hours as a stylist's work rows (location days run 0 = Sunday, staff days 1 = Monday to 7).
	 *
	 * @return HoursRow[]
	 */
	public static function salon_hours(): array {
		$rows = array();
		foreach ( LocationRepository::primary()->hours->to_array()['weekly'] as $weekday => $ranges ) {
			foreach ( (array) $ranges as $range ) {
				$rows[] = new HoursRow( HoursRow::WORK, (string) $range['start'], (string) $range['end'], 0 === (int) $weekday ? 7 : (int) $weekday );
			}
		}
		return $rows;
	}
}
