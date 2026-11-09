<?php
/**
 * The Operator App's screens.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Operator;

use LogicWeft\Salon\Settings\QueueSettings;
use LogicWeft\Salon\Staff\Role;
use LogicWeft\Salon\Vendor\WcOpsCore\Operator\Screens\Screen;
use LogicWeft\Salon\Vendor\WcOpsCore\Operator\Screens\ScreenRegistry;

/**
 * The screen catalogue (spec "Front desk and Operator App", ADR-014). Only screens whose component is built
 * are registered: a screen not built yet is absent, never a placeholder. Plan tasks C2–C9 add theirs to
 * BUILT as they ship.
 */
final class Screens {

	/**
	 * Ids of the screens the app bundle has a component for.
	 */
	public const BUILT = array( 'today', 'my-day', 'calendar', 'queue', 'busy', 'clients', 'checkout', 'day-close', 'account' );

	/**
	 * Every screen: path, capability, placement and priority. Labels come from label().
	 *
	 * @return array<string, array{path: string, capability: string, placement: string, priority: int}>
	 */
	public static function catalogue(): array {
		return array(
			'today'     => self::screen( '/today', Role::CAP_FRONT_DESK, Screen::BAR, 10 ),
			'my-day'    => self::screen( '/my-day', Role::CAP_STAFF, Screen::BAR, 15 ),
			'calendar'  => self::screen( '/calendar', Role::CAP_FRONT_DESK, Screen::BAR, 20 ),
			'queue'     => self::screen( '/queue', Role::CAP_FRONT_DESK, Screen::BAR, 30 ),
			'busy'      => self::screen( '/busy', Role::CAP_FRONT_DESK, Screen::MORE, 45 ),
			'clients'   => self::screen( '/clients', Role::CAP_FRONT_DESK, Screen::BAR, 40 ),
			'checkout'  => self::screen( '/checkout', Role::CAP_FRONT_DESK, Screen::MORE, 50 ),
			'day-close' => self::screen( '/day-close', Role::CAP_DAY_CLOSE, Screen::MORE, 60 ),
			'account'   => self::screen( '/account', Role::CAP_OPERATOR, Screen::BAR, 900 ),
		);
	}

	/**
	 * A screen's translated tab label.
	 *
	 * @param string $id Screen id.
	 */
	public static function label( string $id ): string {
		return match ( $id ) {
			'today'     => __( 'Today', 'logicweft-salon' ),
			'my-day'    => __( 'My day', 'logicweft-salon' ),
			'calendar'  => __( 'Calendar', 'logicweft-salon' ),
			'queue'     => __( 'Walk-ins', 'logicweft-salon' ),
			'busy'      => __( 'Run late & pause', 'logicweft-salon' ),
			'clients'   => __( 'Clients', 'logicweft-salon' ),
			'checkout'  => __( 'Checkout', 'logicweft-salon' ),
			'day-close' => __( 'Day close', 'logicweft-salon' ),
			'account'   => __( 'Account', 'logicweft-salon' ),
			default     => $id,
		};
	}

	/**
	 * Registers the built screens, then lets add-ons register theirs.
	 *
	 * @param ScreenRegistry $registry The app's registry.
	 */
	public static function register( ScreenRegistry $registry ): void {
		foreach ( self::catalogue() as $id => $screen ) {
			if ( in_array( $id, self::BUILT, true ) && ( 'queue' !== $id || QueueSettings::enabled() ) ) {
				$registry->register( $id, $screen + array( 'label' => self::label( $id ) ) );
			}
		}
		/**
		 * Fires when the Operator App screens are registered: `$registry->register( $id, array( 'path', 'label',
		 * 'capability', 'placement', 'priority', 'module' ) )`, `module` being the script module that provides the
		 * component.
		 *
		 * @since 1.0.0
		 *
		 * @param ScreenRegistry $registry The app's screens.
		 */
		do_action( 'logicweft_salon/operator/screens', $registry );
	}

	/**
	 * One catalogue entry.
	 *
	 * @param string $path       Route.
	 * @param string $capability Needed to open it.
	 * @param string $placement  Screen::BAR or Screen::MORE.
	 * @param int    $priority   Lower first.
	 * @return array{path: string, capability: string, placement: string, priority: int}
	 */
	private static function screen( string $path, string $capability, string $placement, int $priority ): array {
		return array(
			'path'       => $path,
			'capability' => $capability,
			'placement'  => $placement,
			'priority'   => $priority,
		);
	}
}
