<?php
/**
 * The setup wizard and the demo salon, on the core's Setup and Demo.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Setup;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use LogicWeft\Salon\Locations\LocationRepository;
use LogicWeft\Salon\Setup\Demo\AppointmentsPart;
use LogicWeft\Salon\Setup\Demo\ClientsPart;
use LogicWeft\Salon\Setup\Demo\ServicesPart;
use LogicWeft\Salon\Setup\Demo\StaffPart;
use LogicWeft\Salon\Setup\Steps\BookingPageStep;
use LogicWeft\Salon\Setup\Steps\DemoStep;
use LogicWeft\Salon\Setup\Steps\HoursStep;
use LogicWeft\Salon\Setup\Steps\SalonStep;
use LogicWeft\Salon\Setup\Steps\ServicesStep;
use LogicWeft\Salon\Setup\Steps\StaffStep;
use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\AuditContext;
use LogicWeft\Salon\Vendor\WcOpsCore\Demo\DemoCommand;
use LogicWeft\Salon\Vendor\WcOpsCore\Demo\DemoRunner;
use LogicWeft\Salon\Vendor\WcOpsCore\Setup\SetupProgress;
use LogicWeft\Salon\Vendor\WcOpsCore\Setup\SetupSteps;
use LogicWeft\Salon\Vendor\WcOpsCore\Setup\Wizard;

/**
 * Builds the core's wizard and demo runner for LogicWeft Salon (ADR-042): steps salon, hours, staff, services, demo and
 * booking_page (the final one), add-on steps through `logicweft_salon/setup/steps`; demo parts services, staff, clients
 * and appointments through `logicweft_salon/setup/demo_parts`. The repositories run their own transactions (MySQL does
 * not nest them), so the core's transaction callable runs the callback as it is.
 */
final class Setup {

	public const PREFIX = 'logicweft_salon';

	public const FINAL_STEP = 'booking_page';

	public const CAPABILITY = 'manage_woocommerce';

	/**
	 * The wizard, built once.
	 *
	 * @var Wizard|null
	 */
	private static ?Wizard $wizard = null;

	/**
	 * The demo runner, built once.
	 *
	 * @var DemoRunner|null
	 */
	private static ?DemoRunner $demo = null;

	/**
	 * Registers `wp logicweft-salon demo seed|remove|reset`.
	 */
	public static function register(): void {
		( new DemoCommand( self::demo(), 'logicweft-salon demo', self::CAPABILITY, self::context( ... ) ) )->register();
	}

	/**
	 * Setup progress (`logicweft_salon_setup`, `logicweft_salon_setup_complete`).
	 */
	public static function progress(): SetupProgress {
		return new SetupProgress( self::PREFIX, self::FINAL_STEP );
	}

	/**
	 * Whether setup is finished.
	 */
	public static function complete(): bool {
		return self::progress()->complete();
	}

	/**
	 * The wizard.
	 */
	public static function wizard(): Wizard {
		self::$wizard ??= new Wizard(
			self::progress(),
			static function ( SetupSteps $steps ): void {
				$steps->register( new SalonStep() );
				$steps->register( new HoursStep() );
				$steps->register( new StaffStep() );
				$steps->register( new ServicesStep() );
				$steps->register( new DemoStep() );
				/**
				 * Fires when the setup steps are registered, so add-ons can add theirs (ADR-042); the booking page
				 * step stays last.
				 *
				 * @since 1.0.0
				 *
				 * @param SetupSteps $steps The steps.
				 */
				do_action( 'logicweft_salon/setup/steps', $steps );
				$steps->register( new BookingPageStep() );
			},
			self::transaction(),
			static fn( string $capability ): bool => current_user_can( self::CAPABILITY ) && current_user_can( $capability )
		);
		return self::$wizard;
	}

	/**
	 * The demo salon.
	 */
	public static function demo(): DemoRunner {
		self::$demo ??= new DemoRunner(
			self::PREFIX,
			static function (): array {
				$parts = array( new ServicesPart(), new StaffPart(), new ClientsPart(), new AppointmentsPart() );
				/**
				 * Filters the demo parts, so add-ons can add theirs after the Free ones (ADR-042).
				 *
				 * @since 1.0.0
				 *
				 * @param \LogicWeft\Salon\Vendor\WcOpsCore\Demo\DemoPart[] $parts Parts in seeding order.
				 */
				return array_values( apply_filters( 'logicweft_salon/setup/demo_parts', $parts ) );
			},
			self::transaction()
		);
		return self::$demo;
	}

	/**
	 * The core's command context for a user, in the salon's location.
	 *
	 * @param int $user_id User id.
	 */
	public static function context( int $user_id ): AuditContext {
		return new AuditContext( LocationRepository::primary()->id, $user_id, new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) );
	}

	/**
	 * The demo's manifest: ids by kind, as the runner stores them after each part.
	 *
	 * @param string $kind Kind.
	 * @return int[]
	 */
	public static function demo_ids( string $kind ): array {
		$manifest = get_option( self::demo()->option(), array() );
		return is_array( $manifest ) && is_array( $manifest[ $kind ] ?? null ) ? array_values( array_map( 'intval', $manifest[ $kind ] ) ) : array();
	}

	/**
	 * Runs a callback with `wp_mail()` switched off, so seeding the demo emails nobody.
	 *
	 * @param Closure $callback Callback.
	 */
	public static function quietly( Closure $callback ): void {
		add_filter( 'pre_wp_mail', '__return_false', 999 );
		try {
			$callback();
		} finally {
			remove_filter( 'pre_wp_mail', '__return_false', 999 );
		}
	}

	/**
	 * Runs the callback as it is (see the class comment).
	 *
	 * @return Closure(Closure(): mixed): mixed
	 */
	private static function transaction(): Closure {
		return static fn( Closure $callback ): mixed => $callback();
	}

	/**
	 * Forgets the built objects (tests).
	 */
	public static function reset(): void {
		self::$wizard = null;
		self::$demo   = null;
	}
}
