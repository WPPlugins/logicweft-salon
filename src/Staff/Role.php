<?php
/**
 * The staff roles and capabilities.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Staff;

/**
 * The Operator App's three roles (ADR-014): stylist `logicweft_salon_staff` (the spec's `salon_staff`, renamed per
 * ADR-001), receptionist `logicweft_salon_receptionist`, and owner, which is WordPress's administrator or
 * WooCommerce's shop manager. Code checks capabilities, never role names.
 */
final class Role {

	public const ROLE = 'logicweft_salon_staff';

	public const RECEPTIONIST = 'logicweft_salon_receptionist';

	/**
	 * Opens the Operator App; every role has it.
	 */
	public const CAP_OPERATOR = 'logicweft_salon_operator';

	/**
	 * Capability every stylist has; the Operator App's stylist screens check it.
	 */
	public const CAP_STAFF = 'logicweft_salon_staff';

	/**
	 * Front desk screens: Today, calendar, walk-in queue, checkout, clients.
	 */
	public const CAP_FRONT_DESK = 'logicweft_salon_front_desk';

	/**
	 * Owner screens: day close, reports, staff and settings.
	 */
	public const CAP_OWNER = 'logicweft_salon_owner';

	/**
	 * Closing (and reopening) the business day. Owners and managers have it; an add-on can give it to a cashier
	 * without the rest of the owner screens (ADR-067).
	 *
	 * @since 1.4.0
	 */
	public const CAP_DAY_CLOSE = 'logicweft_salon_day_close';

	/**
	 * Capability to edit staff profiles, hours, skills and leave, and to approve leave.
	 */
	public const CAP_MANAGE = 'logicweft_salon_manage_staff';

	/**
	 * Roles that own the salon.
	 */
	public const MANAGERS = array( 'administrator', 'shop_manager' );

	/**
	 * Bump when the roles or capabilities change; sites re-run install() once.
	 */
	public const VERSION = 3;

	public const VERSION_OPTION = 'logicweft_salon_roles_version';

	/**
	 * Capabilities of each role.
	 *
	 * @return array<string, array<string>> Role => capabilities.
	 */
	public static function capabilities(): array {
		$owner = array( self::CAP_OPERATOR, self::CAP_STAFF, self::CAP_FRONT_DESK, self::CAP_OWNER, self::CAP_MANAGE, self::CAP_DAY_CLOSE );
		return array(
			self::ROLE         => array( 'read', self::CAP_OPERATOR, self::CAP_STAFF ),
			self::RECEPTIONIST => array( 'read', self::CAP_OPERATOR, self::CAP_FRONT_DESK ),
		) + array_fill_keys( self::MANAGERS, $owner );
	}

	/**
	 * Runs install() when the stored roles version is older.
	 */
	public static function maybe_upgrade(): void {
		if ( (int) get_option( self::VERSION_OPTION, 0 ) < self::VERSION ) {
			self::install();
		}
	}

	/**
	 * Adds the roles and grants the capabilities. Idempotent; run on install and upgrade.
	 */
	public static function install(): void {
		// Stored untranslated, as WordPress's own roles are; translate_user_role() shows them.
		$names = array(
			self::ROLE         => 'Salon staff',
			self::RECEPTIONIST => 'Receptionist',
		);
		foreach ( self::capabilities() as $name => $caps ) {
			$role = get_role( $name );
			if ( null === $role && isset( $names[ $name ] ) ) {
				$role = add_role( $name, $names[ $name ], array() );
			}
			if ( null === $role ) {
				continue;
			}
			foreach ( $caps as $cap ) {
				$role->add_cap( $cap );
			}
		}
		update_option( self::VERSION_OPTION, self::VERSION, true );
	}

	/**
	 * Removes the roles and the capabilities; run on uninstall.
	 */
	public static function uninstall(): void {
		remove_role( self::ROLE );
		remove_role( self::RECEPTIONIST );
		foreach ( self::MANAGERS as $name ) {
			$role = get_role( $name );
			if ( null === $role ) {
				continue;
			}
			foreach ( self::capabilities()[ $name ] as $cap ) {
				$role->remove_cap( $cap );
			}
		}
		delete_option( self::VERSION_OPTION );
	}
}
