<?php
/**
 * The Operator App on wc-ops-core's shell.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Operator;

use LogicWeft\Salon\Appearance\AppearanceStyle;
use LogicWeft\Salon\Operator\Push\Push;
use LogicWeft\Salon\Settings\ClientCardSettings;
use LogicWeft\Salon\DayClose\DayCloseController;
use LogicWeft\Salon\Settings\CheckoutSettings;
use LogicWeft\Salon\Settings\DayCloseSettings;
use LogicWeft\Salon\Settings\MyDaySettings;
use LogicWeft\Salon\Settings\QueueSettings;
use LogicWeft\Salon\Settings\Settings;
use LogicWeft\Salon\Staff\Role;
use LogicWeft\Salon\Vendor\WcOpsCore\Assets\ViteManifest;
use LogicWeft\Salon\Vendor\WcOpsCore\Operator\AppDefinition;
use LogicWeft\Salon\Vendor\WcOpsCore\Operator\ManifestData;
use LogicWeft\Salon\Vendor\WcOpsCore\Operator\ManifestEndpoint;
use LogicWeft\Salon\Vendor\WcOpsCore\Operator\OperatorApp;
use LogicWeft\Salon\Vendor\WcOpsCore\Operator\ShellStrings;

/**
 * `/{operator_app_slug}/` (default `/salon-app/`): the standalone staff app (spec "Front desk and Operator
 * App", ADR-014). The core serves the shell, gate and service worker; this class gives it LogicWeft Salon's names,
 * words, screens and manifest route.
 */
final class App {

	public const REST_NAMESPACE = 'logicweft-salon/v1';

	public const CONFIG_GLOBAL = 'LOGICWEFT_SALON_CONFIG';

	/**
	 * Sage preset brand and surface (apps/ui tokens) until the appearance settings (plan D2a) exist.
	 */
	private const BACKGROUND_COLOR = '#faf7f2';

	/**
	 * The app, once built.
	 *
	 * @var OperatorApp|null
	 */
	private static ?OperatorApp $app = null;

	/**
	 * Hooks the shell and the manifest route.
	 */
	public static function register(): void {
		self::app()->register();
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
		EventRepository::register();
		Push::register();
		TodayController::register();
		CalendarController::register();
		QueueController::register();
		WalkInQueue::register();
		BusyController::register();
		MyDayController::register();
		ClientCardController::register();
		CheckoutController::register();
		DayCloseSettings::register();
		DayCloseController::register();
	}

	/**
	 * The core's app for LogicWeft Salon.
	 */
	public static function app(): OperatorApp {
		if ( null === self::$app ) {
			self::$app = new OperatorApp( self::definition() );
		}
		return self::$app;
	}

	/**
	 * LogicWeft Salon's app definition.
	 */
	public static function definition(): AppDefinition {
		$dev = defined( 'LOGICWEFT_SALON_VITE_DEV' ) && is_string( LOGICWEFT_SALON_VITE_DEV ) ? LOGICWEFT_SALON_VITE_DEV : null;
		return new AppDefinition(
			prefix: 'logicweft_salon',
			rest_namespace: self::REST_NAMESPACE,
			slug: static fn(): string => (string) Settings::get( Settings::OPERATOR_APP_SLUG ),
			staff_capabilities: array( Role::CAP_OPERATOR ),
			assets: new ViteManifest( plugin_dir_path( LOGICWEFT_SALON_FILE ) . 'assets/', self::assets_url(), $dev ),
			version: LOGICWEFT_SALON_VERSION,
			config_global: self::CONFIG_GLOBAL,
			config: array( self::class, 'config' )( ... ),
			manifest: array( self::class, 'manifest' )( ... ),
			strings: array( self::class, 'strings' )( ... ),
			screens: array( Screens::class, 'register' )( ... ),
			root_id: 'lws-operator',
			body_class: 'lws-operator-page', // The token root .lws-shell is the app's own element: the core's component CSS scopes as `body .lws-shell`.
		);
	}

	/**
	 * LogicWeft Salon's config keys: the user and their capabilities (the app shows tabs from the server's
	 * `screens`; the capabilities decide actions inside a screen), and the log out link.
	 *
	 * @return array<string, mixed>
	 */
	public static function config(): array {
		self::enqueue_addon_modules();
		$user = wp_get_current_user();
		$caps = array();
		foreach ( array( Role::CAP_OPERATOR, Role::CAP_STAFF, Role::CAP_FRONT_DESK, Role::CAP_OWNER, Role::CAP_DAY_CLOSE ) as $cap ) {
			if ( current_user_can( $cap ) ) {
				$caps[] = $cap;
			}
		}
		return array(
			'user'       => array(
				'id'   => $user->ID,
				'name' => $user->display_name,
				'role' => self::role_label( $caps ),
			),
			'caps'       => $caps,
			'logoutUrl'  => wp_specialchars_decode( wp_logout_url( self::app()->app_url() ) ), // wp_logout_url() returns it HTML-escaped; the config is JSON.
			'locale'     => str_replace( '_', '-', get_user_locale() ),
			'sound'      => (bool) Settings::get( Settings::OPERATOR_NEW_BOOKING_SOUND ),
			'push'       => Push::config(),
			'appearance' => array(
				'mode'      => AppearanceStyle::current()->op_mode,
				'fontClass' => AppearanceStyle::current()->font_class( true ),
			),
			'strings'    => self::words(),
		);
	}

	/**
	 * Enqueues the script modules add-ons registered for the Operator App (ADR-065), so the shell prints them with
	 * its own; nothing goes in the config. An add-on's module fills the app's slots through
	 * `window.logicweftSalonOperator`. The shell asks for the config just before it prints its scripts.
	 */
	private static function enqueue_addon_modules(): void {
		/**
		 * Filters the script modules the Operator App loads for add-ons: ids an add-on registered with
		 * wp_register_script_module(). Each fills the app's slots through `window.logicweftSalonOperator` (the slots and
		 * the API are described in `apps/operator/src/addons/registry.ts`), and never imports LogicWeft Salon or its
		 * shared core.
		 *
		 * @since 1.4.0
		 *
		 * @param string[] $modules Script module ids.
		 */
		$modules = (array) apply_filters( 'logicweft_salon/operator/modules', array() );
		foreach ( $modules as $module ) {
			if ( is_string( $module ) && 1 === preg_match( '/^[a-z0-9@\/._-]{1,100}$/', $module ) ) {
				wp_enqueue_script_module( $module );
			}
		}
	}

	/**
	 * The app's words (JavaScript reads them by key from the config).
	 *
	 * @return array<string, string>
	 */
	public static function words(): array {
		return array(
			'account'          => __( 'Account', 'logicweft-salon' ),
			'signedInAs'       => __( 'Signed in as', 'logicweft-salon' ),
			'role'             => __( 'Role', 'logicweft-salon' ),
			'yourScreens'      => __( 'Your screens', 'logicweft-salon' ),
			'logOut'           => __( 'Log out', 'logicweft-salon' ),
			'screens'          => __( 'Screens', 'logicweft-salon' ),
			'noPermission'     => __( 'This screen is not available', 'logicweft-salon' ),
			'noPermissionText' => __( 'The address may be wrong, or the screen is not part of your role. Pick a screen below or ask the salon owner.', 'logicweft-salon' ),
			'today'            => __( 'Today', 'logicweft-salon' ),
			'loading'          => __( 'Loading today’s appointments…', 'logicweft-salon' ),
			'loadError'        => __( 'Today’s appointments could not be loaded', 'logicweft-salon' ),
			'retry'            => __( 'Try again', 'logicweft-salon' ),
			'offline'          => __( 'You are offline. Changes are saved on this device and sent when the connection returns.', 'logicweft-salon' ),
			'queued'           => __( 'Saved on this device. It will be sent when you are back online.', 'logicweft-salon' ),
			'empty'            => __( 'No appointments today yet', 'logicweft-salon' ),
			'emptyText'        => __( 'New bookings appear here as they come in.', 'logicweft-salon' ),
			'tileSales'        => __( 'Sales so far', 'logicweft-salon' ),
			'tileAppointments' => __( 'Appointments', 'logicweft-salon' ),
			'tileInChair'      => __( 'In chair', 'logicweft-salon' ),
			'tileAttention'    => __( 'Needs attention', 'logicweft-salon' ),
			'tileOnline'       => __( 'Online today', 'logicweft-salon' ),
			/* translators: %d: number of finished appointments. */
			'done'             => __( '%d done', 'logicweft-salon' ),
			/* translators: %d: number of late clients. */
			'lateCount'        => __( '%d late', 'logicweft-salon' ),
			/* translators: %d: number of unpaid appointments. */
			'unpaidCount'      => __( '%d unpaid', 'logicweft-salon' ),
			'colConfirmed'     => __( 'Confirmed', 'logicweft-salon' ),
			'colArrived'       => __( 'Arrived', 'logicweft-salon' ),
			'colInChair'       => __( 'In chair', 'logicweft-salon' ),
			'colFinished'      => __( 'Finished · to pay', 'logicweft-salon' ),
			'colEmpty'         => __( 'Nothing here', 'logicweft-salon' ),
			'srcOnline'        => __( 'Online', 'logicweft-salon' ),
			'srcPhone'         => __( 'Phone', 'logicweft-salon' ),
			'srcWalkIn'        => __( 'Walk-in', 'logicweft-salon' ),
			'stRequested'      => __( 'New', 'logicweft-salon' ),
			'stReminded'       => __( 'Reminded', 'logicweft-salon' ),
			'stArrived'        => __( 'Checked in', 'logicweft-salon' ),
			'stPaid'           => __( 'Paid', 'logicweft-salon' ),
			'stUnpaid'         => __( 'Unpaid', 'logicweft-salon' ),
			/* translators: %d: minutes late. */
			'lateBy'           => __( 'Late %d min', 'logicweft-salon' ),
			/* translators: 1: elapsed time, 2: planned duration, both h:mm. */
			'elapsed'          => __( '%1$s of %2$s', 'logicweft-salon' ),
			/* translators: %d: duration in minutes. */
			'minutes'          => __( '%d min', 'logicweft-salon' ),
			'allergy'          => __( 'Allergy on file', 'logicweft-salon' ),
			'walkInClient'     => __( 'Walk-in client', 'logicweft-salon' ),
			'doConfirmed'      => __( 'Accept', 'logicweft-salon' ),
			'doCancelled'      => __( 'Decline', 'logicweft-salon' ),
			'declineTitle'     => __( 'Decline this booking?', 'logicweft-salon' ),
			'declineReason'    => __( 'Reason (optional)', 'logicweft-salon' ),
			'declineHint'      => __( 'Sent to the client in the cancellation email.', 'logicweft-salon' ),
			'declineDo'        => __( 'Decline the booking', 'logicweft-salon' ),
			'declineKeep'      => __( 'Keep it', 'logicweft-salon' ),
			'declineClose'     => __( 'Close', 'logicweft-salon' ),
			'doArrived'        => __( 'Mark arrived', 'logicweft-salon' ),
			'doNoShow'         => __( 'Mark no-show', 'logicweft-salon' ),
			'doInChair'        => __( 'Start', 'logicweft-salon' ),
			'doFinished'       => __( 'Finish', 'logicweft-salon' ),
			'actionFailed'     => __( 'That change was not saved', 'logicweft-salon' ),
			'newBooking'       => __( 'New online booking', 'logicweft-salon' ),
			'view'             => __( 'View', 'logicweft-salon' ),
			'dismiss'          => __( 'Dismiss', 'logicweft-salon' ),
			'calendar'         => __( 'Calendar', 'logicweft-salon' ),
			'calLoading'       => __( 'Loading the calendar…', 'logicweft-salon' ),
			'calLoadError'     => __( 'The calendar could not be loaded', 'logicweft-salon' ),
			'calPrevDay'       => __( 'Previous day', 'logicweft-salon' ),
			'calNextDay'       => __( 'Next day', 'logicweft-salon' ),
			'calPrevWeek'      => __( 'Previous week', 'logicweft-salon' ),
			'calNextWeek'      => __( 'Next week', 'logicweft-salon' ),
			'calToday'         => __( 'Go to today', 'logicweft-salon' ),
			'calView'          => __( 'View', 'logicweft-salon' ),
			'calDay'           => __( 'Day', 'logicweft-salon' ),
			'calWeek'          => __( 'Week', 'logicweft-salon' ),
			'calRooms'         => __( 'Rooms', 'logicweft-salon' ),
			'calNoStaff'       => __( 'No stylists yet', 'logicweft-salon' ),
			'calNoStaffText'   => __( 'Add staff in the WordPress dashboard, under LogicWeft Salon → Staff, to see their columns here.', 'logicweft-salon' ),
			'calBreak'         => __( 'Break', 'logicweft-salon' ),
			'calLeave'         => __( 'Leave', 'logicweft-salon' ),
			'calBlocked'       => __( 'Blocked', 'logicweft-salon' ),
			'calOff'           => __( 'Not working', 'logicweft-salon' ),
			/* translators: %d: number of appointments. */
			'calBooked'        => __( '%d booked', 'logicweft-salon' ),
			'calHint'          => __( 'Drag a booking to move it, or tap free time to book.', 'logicweft-salon' ),
			'calOfflineHint'   => __( 'Moving and booking need a connection.', 'logicweft-salon' ),
			'calMoved'         => __( 'Appointment moved', 'logicweft-salon' ),
			'calMoveFailed'    => __( 'The appointment was not moved', 'logicweft-salon' ),
			/* translators: 1: stylist name, 2: time. */
			'calMoveTo'        => __( 'Move to %1$s at %2$s', 'logicweft-salon' ),
			'calNewBooking'    => __( 'New booking', 'logicweft-salon' ),
			/* translators: 1: first part, 2: second part, e.g. a date and a stylist name. */
			'calBookingFor'    => __( '%1$s · %2$s', 'logicweft-salon' ),
			'calSource'        => __( 'Booking type', 'logicweft-salon' ),
			'calService'       => __( 'Service', 'logicweft-salon' ),
			'calChooseService' => __( 'Choose a service', 'logicweft-salon' ),
			'calPhone'         => __( 'Client phone', 'logicweft-salon' ),
			'calPhoneHint'     => __( 'Optional for a walk-in.', 'logicweft-salon' ),
			'calName'          => __( 'Client name', 'logicweft-salon' ),
			'calSave'          => __( 'Save booking', 'logicweft-salon' ),
			'calCancel'        => __( 'Cancel', 'logicweft-salon' ),
			'calClose'         => __( 'Close', 'logicweft-salon' ),
			'calBooked1'       => __( 'Booking saved', 'logicweft-salon' ),
			'calNoServices'    => __( 'This stylist has no bookable services.', 'logicweft-salon' ),
			'calNeedService'   => __( 'Choose a service.', 'logicweft-salon' ),
			'calNeedPhone'     => __( 'Enter the client’s phone number.', 'logicweft-salon' ),
			'calOpenDay'       => __( 'Open this day', 'logicweft-salon' ),
			'calStylist'       => __( 'Stylist', 'logicweft-salon' ),
			'calTime'          => __( 'Time', 'logicweft-salon' ),
			'qTitle'           => __( 'Walk-ins', 'logicweft-salon' ),
			'qLoading'         => __( 'Loading the walk-in queue…', 'logicweft-salon' ),
			'qLoadError'       => __( 'The walk-in queue could not be loaded', 'logicweft-salon' ),
			/* translators: %d: number of walk-ins waiting. */
			'qWaitingCount'    => __( '%d waiting', 'logicweft-salon' ),
			'qEmpty'           => __( 'Nobody is waiting', 'logicweft-salon' ),
			'qEmptyText'       => __( 'Add a walk-in to see their estimated wait.', 'logicweft-salon' ),
			'qAdd'             => __( 'Add walk-in', 'logicweft-salon' ),
			'qName'            => __( 'Client name', 'logicweft-salon' ),
			'qPhone'           => __( 'Client phone', 'logicweft-salon' ),
			'qPhoneHint'       => __( 'Optional. Used for the “chair ready” message.', 'logicweft-salon' ),
			'qService'         => __( 'Service', 'logicweft-salon' ),
			'qChooseService'   => __( 'Choose a service', 'logicweft-salon' ),
			'qStylist'         => __( 'Preferred stylist', 'logicweft-salon' ),
			'qAnyone'          => __( 'Anyone free', 'logicweft-salon' ),
			'qNeedName'        => __( 'Enter the client’s name.', 'logicweft-salon' ),
			'qNeedService'     => __( 'Choose a service.', 'logicweft-salon' ),
			'qAdded'           => __( 'Walk-in added', 'logicweft-salon' ),
			'qAddFailed'       => __( 'The walk-in was not added', 'logicweft-salon' ),
			'qActionFailed'    => __( 'That change was not saved', 'logicweft-salon' ),
			'qChairReady'      => __( 'Chair ready', 'logicweft-salon' ),
			/* translators: %s: stylist name or names, e.g. "Priya, Maya". */
			'qWith'            => __( 'with %s', 'logicweft-salon' ),
			/* translators: %s: stylist name or names, e.g. "Priya, Maya". */
			'qPrefers'         => __( 'Prefers %s', 'logicweft-salon' ),
			/* translators: %d: minutes. */
			'qWaitMin'         => __( '~%d min', 'logicweft-salon' ),
			'qWaitNow'         => __( 'Next', 'logicweft-salon' ),
			'qNoChair'         => __( 'No free chair today', 'logicweft-salon' ),
			/* translators: %s: time. */
			'qAround'          => __( 'around %s', 'logicweft-salon' ),
			/* translators: %s: time. */
			'qJoined'          => __( 'Joined %s', 'logicweft-salon' ),
			'qSeat'            => __( 'Seat now', 'logicweft-salon' ),
			'qRemove'          => __( 'Remove', 'logicweft-salon' ),
			'qOfflineHint'     => __( 'Adding walk-ins needs a connection.', 'logicweft-salon' ),
			'mTitle'           => __( 'My day', 'logicweft-salon' ),
			'mLoading'         => __( 'Loading your day…', 'logicweft-salon' ),
			'mLoadError'       => __( 'Your day could not be loaded', 'logicweft-salon' ),
			'mNoProfile'       => __( 'You have no stylist profile', 'logicweft-salon' ),
			'mNoProfileText'   => __( 'Ask the salon owner to add you in the WordPress dashboard, under LogicWeft Salon → Staff.', 'logicweft-salon' ),
			/* translators: 1: date, 2: stylist name, 3: number of clients, 4: number done. */
			'mSummary'         => __( '%1$s · %2$s · %3$d clients, %4$d done', 'logicweft-salon' ),
			/* translators: %s: the other stylists on a team service, e.g. "Dev and Maya". */
			'mWith'            => __( 'with %s', 'logicweft-salon' ),
			'mEmpty'           => __( 'No more clients today', 'logicweft-salon' ),
			'mEmptyText'       => __( 'New bookings with you appear here.', 'logicweft-salon' ),
			'mInChair'         => __( 'In chair', 'logicweft-salon' ),
			'mNext'            => __( 'Next client', 'logicweft-salon' ),
			'mUpNext'          => __( 'Up next', 'logicweft-salon' ),
			'mNothingNext'     => __( 'Nobody else booked yet', 'logicweft-salon' ),
			/* translators: %s: allergy text. */
			'mAllergy'         => __( 'Allergy: %s', 'logicweft-salon' ),
			'mNotes'           => __( 'Last notes', 'logicweft-salon' ),
			'mFormula'         => __( 'Formula', 'logicweft-salon' ),
			'mNote'            => __( 'Note', 'logicweft-salon' ),
			/* translators: %s: planned duration, h:mm. */
			'mOf'              => __( 'of %s', 'logicweft-salon' ),
			'mStart'           => __( 'Start', 'logicweft-salon' ),
			'mFinish'          => __( 'Finish', 'logicweft-salon' ),
			'mAddRetail'       => __( 'Add retail', 'logicweft-salon' ),
			'mRetailTitle'     => __( 'Add retail to the ticket', 'logicweft-salon' ),
			'mSearch'          => __( 'Search products', 'logicweft-salon' ),
			'mNoProducts'      => __( 'No products found', 'logicweft-salon' ),
			'mQuantity'        => __( 'Quantity', 'logicweft-salon' ),
			'mAdd'             => __( 'Add', 'logicweft-salon' ),
			'mClose'           => __( 'Close', 'logicweft-salon' ),
			'mAdded'           => __( 'Added to the ticket', 'logicweft-salon' ),
			'mOnTicket'        => __( 'Retail on the ticket', 'logicweft-salon' ),
			'mFailed'          => __( 'That change was not saved', 'logicweft-salon' ),
			'mFinished'        => __( 'Finished. The ticket is ready for checkout.', 'logicweft-salon' ),
			'cTitle'           => __( 'Clients', 'logicweft-salon' ),
			'cSearch'          => __( 'Search by phone, name or email', 'logicweft-salon' ),
			'cSearchHint'      => __( 'Type at least two letters or three digits.', 'logicweft-salon' ),
			'cNoResults'       => __( 'No clients found', 'logicweft-salon' ),
			'cLoading'         => __( 'Loading the client card…', 'logicweft-salon' ),
			'cLoadError'       => __( 'The client card could not be loaded', 'logicweft-salon' ),
			'cBack'            => __( 'Back to clients', 'logicweft-salon' ),
			/* translators: %s: month and year. */
			'cSince'           => __( 'client since %s', 'logicweft-salon' ),
			/* translators: %d: number of visits. */
			'cVisitsCount'     => __( '%d visits', 'logicweft-salon' ),
			/* translators: %d: number of no-shows. */
			'cNoShows'         => __( '%d no-shows', 'logicweft-salon' ),
			'cAllergyFlag'     => __( 'Allergy on file', 'logicweft-salon' ),
			'cPreferences'     => __( 'Preferences', 'logicweft-salon' ),
			'cStylistPref'     => __( 'Preferred stylist', 'logicweft-salon' ),
			'cNoPreference'    => __( 'No preference', 'logicweft-salon' ),
			'cTags'            => __( 'Tags', 'logicweft-salon' ),
			'cTagsHint'        => __( 'Separate tags with commas.', 'logicweft-salon' ),
			'cBirthday'        => __( 'Birthday', 'logicweft-salon' ),
			'cBirthdayDay'     => __( 'Day', 'logicweft-salon' ),
			'cBirthdayMonth'   => __( 'Month', 'logicweft-salon' ),
			'cBirthdayYear'    => __( 'Year (optional)', 'logicweft-salon' ),
			'cNoBirthday'      => __( 'Not given', 'logicweft-salon' ),
			'cAllergies'       => __( 'Allergies and contraindications', 'logicweft-salon' ),
			'cNone'            => __( 'None on file', 'logicweft-salon' ),
			'cEdit'            => __( 'Edit', 'logicweft-salon' ),
			'cSave'            => __( 'Save', 'logicweft-salon' ),
			'cCancel'          => __( 'Cancel', 'logicweft-salon' ),
			'cSaved'           => __( 'Saved', 'logicweft-salon' ),
			'cFailed'          => __( 'That change was not saved', 'logicweft-salon' ),
			'koTitle'          => __( 'Checkout', 'logicweft-salon' ),
			'koLoading'        => __( 'Loading the ticket…', 'logicweft-salon' ),
			'koLoadError'      => __( 'The checkout could not be loaded', 'logicweft-salon' ),
			'koEmpty'          => __( 'Nothing to check out', 'logicweft-salon' ),
			'koEmptyText'      => __( 'Finished appointments that are not paid yet show here.', 'logicweft-salon' ),
			'koBack'           => __( 'Back to checkout', 'logicweft-salon' ),
			/* translators: %s: order number. */
			'koOrder'          => __( 'Order #%s', 'logicweft-salon' ),
			'koItem'           => __( 'Item', 'logicweft-salon' ),
			'koPrice'          => __( 'Price', 'logicweft-salon' ),
			'koTax'            => __( 'Tax', 'logicweft-salon' ),
			'koTotal'          => __( 'Total', 'logicweft-salon' ),
			'koDue'            => __( 'Balance due', 'logicweft-salon' ),
			// Add-on data on cards, tickets and the day close (ADR-056).
			'exDue'            => __( 'Due', 'logicweft-salon' ),
			'exReason'         => __( 'Reason', 'logicweft-salon' ),
			'exReasonHint'     => __( 'Saved with the change, with your name.', 'logicweft-salon' ),
			'exNeedReason'     => __( 'Enter a reason.', 'logicweft-salon' ),
			'exFailed'         => __( 'Could not save', 'logicweft-salon' ),
			'exApply'          => __( 'Apply from the client\'s account', 'logicweft-salon' ),
			'exApplied'        => __( 'Done. The ticket is updated.', 'logicweft-salon' ),
			'exCode'           => __( 'Code', 'logicweft-salon' ),
			'exNeedCode'       => __( 'Enter the code.', 'logicweft-salon' ),
			'exAmount'         => __( 'Amount', 'logicweft-salon' ),
			'exNeedAmount'     => __( 'Enter an amount.', 'logicweft-salon' ),
			/* translators: %s: the most that can be used, e.g. $12.40. */
			'exUpTo'           => __( 'Up to %s.', 'logicweft-salon' ),
			/* translators: %s: the most that can be used, e.g. $12.40. */
			'exTooMuch'        => __( 'Enter %s or less.', 'logicweft-salon' ),
			'exBalances'       => __( 'Balances', 'logicweft-salon' ),
			'koMethod'         => __( 'Payment method', 'logicweft-salon' ),
			/* translators: %s: amount due. */
			'koTakePayment'    => __( 'Take payment · %s', 'logicweft-salon' ),
			'koTakePay'        => __( 'Take payment', 'logicweft-salon' ),
			'koOffline'        => __( 'You are offline. Take payment when the connection is back.', 'logicweft-salon' ),
			'koPaidNotice'     => __( 'Paid', 'logicweft-salon' ),
			'koPayFailed'      => __( 'The payment was not recorded', 'logicweft-salon' ),
			'koPaidOnline'     => __( 'Paid online', 'logicweft-salon' ),
			'koMarkPaid'       => __( 'Mark paid', 'logicweft-salon' ),
			/* translators: %s: payment method, e.g. Cash. */
			'koPaidBy'         => __( 'Paid by %s', 'logicweft-salon' ),
			'koNotFinished'    => __( 'Finish the appointment before taking payment.', 'logicweft-salon' ),
			'koEmail'          => __( 'Client email for the receipt', 'logicweft-salon' ),
			'koEmailReceipt'   => __( 'Email receipt', 'logicweft-salon' ),
			'koPrintReceipt'   => __( 'Print receipt', 'logicweft-salon' ),
			'koAdd'            => __( 'Add service or product', 'logicweft-salon' ),
			'koAddTitle'       => __( 'Add to the ticket', 'logicweft-salon' ),
			'koSearch'         => __( 'Search by name, SKU or barcode', 'logicweft-salon' ),
			'koSearchHint'     => __( 'A barcode scanner adds the product at once.', 'logicweft-salon' ),
			'koNoResults'      => __( 'Nothing matches.', 'logicweft-salon' ),
			'koAddItem'        => __( 'Add', 'logicweft-salon' ),
			/* translators: %s: a service or product name. */
			'koAddNamed'       => __( 'Add %s', 'logicweft-salon' ),
			/* translators: %s: product name. */
			'koAdded'          => __( '%s added.', 'logicweft-salon' ),
			/* translators: %d: items in stock. */
			'koStock'          => __( '%d in stock', 'logicweft-salon' ),
			'koScan'           => __( 'Scan barcode', 'logicweft-salon' ),
			'koScanStop'       => __( 'Stop scanning', 'logicweft-salon' ),
			'koScanNone'       => __( 'No product has that code.', 'logicweft-salon' ),
			'koScanFailed'     => __( 'The camera could not be opened. Type the code instead.', 'logicweft-salon' ),
			'koKindService'    => __( 'Service', 'logicweft-salon' ),
			'koKindAddon'      => __( 'Add-on', 'logicweft-salon' ),
			'koKindRetail'     => __( 'Retail', 'logicweft-salon' ),
			/* translators: %s: product name. */
			'koQuantity'       => __( 'Quantity of %s', 'logicweft-salon' ),
			'koLess'           => __( 'One fewer', 'logicweft-salon' ),
			'koMore'           => __( 'One more', 'logicweft-salon' ),
			/* translators: %s: a service or product name. */
			'koRemoveLine'     => __( 'Remove %s', 'logicweft-salon' ),
			'koCoupon'         => __( 'Coupon code', 'logicweft-salon' ),
			'koApplyCoupon'    => __( 'Apply coupon', 'logicweft-salon' ),
			/* translators: %s: coupon code. */
			'koRemoveCoupon'   => __( 'Remove coupon %s', 'logicweft-salon' ),
			'koEditFailed'     => __( 'The ticket did not change', 'logicweft-salon' ),
			/* translators: %s: email address. */
			'koReceiptSent'    => __( 'Receipt sent to %s', 'logicweft-salon' ),
			'koReceiptFailed'  => __( 'The receipt was not sent', 'logicweft-salon' ),
			'dcTitle'          => __( 'Close the day', 'logicweft-salon' ),
			/* translators: %s: date. */
			'dcHeading'        => __( 'Close %s', 'logicweft-salon' ),
			/* translators: %s: date. */
			'dcClosedHeading'  => __( '%s is closed', 'logicweft-salon' ),
			'dcLoading'        => __( 'Loading the day…', 'logicweft-salon' ),
			'dcLoadError'      => __( 'The day could not be loaded', 'logicweft-salon' ),
			'dcSales'          => __( 'Sales', 'logicweft-salon' ),
			'dcOutstanding'    => __( 'Outstanding', 'logicweft-salon' ),
			'dcAppointments'   => __( 'Appointments', 'logicweft-salon' ),
			/* translators: 1: done, 2: no-shows, 3: cancelled. */
			'dcApptDetail'     => __( '%1$d done · %2$d no-show · %3$d cancelled', 'logicweft-salon' ),
			'dcWalkIns'        => __( 'Walk-ins', 'logicweft-salon' ),
			'dcPayments'       => __( 'Payments by method', 'logicweft-salon' ),
			'dcNoPayments'     => __( 'No payments taken', 'logicweft-salon' ),
			'dcMethod'         => __( 'Method', 'logicweft-salon' ),
			'dcOrders'         => __( 'Orders', 'logicweft-salon' ),
			'dcAmount'         => __( 'Amount', 'logicweft-salon' ),
			'dcBefore'         => __( 'Before closing', 'logicweft-salon' ),
			'dcMarkDue'        => __( 'Leave unpaid tickets as due', 'logicweft-salon' ),
			'dcClose'          => __( 'Close the day', 'logicweft-salon' ),
			'dcLocks'          => __( 'Closing locks this day\'s appointments and tickets.', 'logicweft-salon' ),
			'dcTips'           => __( 'Tips', 'logicweft-salon' ),
			'dcReopen'         => __( 'Reopen the day', 'logicweft-salon' ),
			'dcReopenReason'   => __( 'Why reopen it?', 'logicweft-salon' ),
			'dcReopenHint'     => __( 'Saved with the day. Its tickets can change again until it is closed again.', 'logicweft-salon' ),
			'dcReopened'       => __( 'The day is open again.', 'logicweft-salon' ),
			'dcReopenFailed'   => __( 'The day could not be reopened', 'logicweft-salon' ),
			'dcLocked'         => __( 'This day is locked. Its appointments and tickets can no longer be changed.', 'logicweft-salon' ),
			'dcClosedNotice'   => __( 'Day closed.', 'logicweft-salon' ),
			'dcEmailed'        => __( 'Day closed. The summary was emailed to the owner.', 'logicweft-salon' ),
			'dcCloseFailed'    => __( 'The day was not closed', 'logicweft-salon' ),
			'dcOffline'        => __( 'You are offline. Close the day when the connection is back.', 'logicweft-salon' ),
			'dcDate'           => __( 'Day', 'logicweft-salon' ),
			'cForms'           => __( 'Forms on file', 'logicweft-salon' ),
			'cTabVisits'       => __( 'Visits', 'logicweft-salon' ),
			'cTabFormulas'     => __( 'Formulas', 'logicweft-salon' ),
			'cTabNotes'        => __( 'Notes', 'logicweft-salon' ),
			'cNoVisits'        => __( 'No visits yet', 'logicweft-salon' ),
			'cBought'          => __( 'Bought', 'logicweft-salon' ),
			'cFormulasTitle'   => __( 'Formulas and technical notes', 'logicweft-salon' ),
			'cNoFormulas'      => __( 'No formulas yet', 'logicweft-salon' ),
			'cAddFormula'      => __( 'Add formula for today', 'logicweft-salon' ),
			'cFormulaLabel'    => __( 'Formula or technical note', 'logicweft-salon' ),
			'cNoNotes'         => __( 'No notes yet', 'logicweft-salon' ),
			'cAddNote'         => __( 'Add note', 'logicweft-salon' ),
			'cNoteLabel'       => __( 'Note', 'logicweft-salon' ),
			'cVisibility'      => __( 'Who can see it', 'logicweft-salon' ),
			'cStaffOnly'       => __( 'Staff only', 'logicweft-salon' ),
			'cClientVisible'   => __( 'Client can see it', 'logicweft-salon' ),
			'stFinished'       => __( 'Finished', 'logicweft-salon' ),
			'stClosed'         => __( 'Closed', 'logicweft-salon' ),
			'stCancelled'      => __( 'Cancelled', 'logicweft-salon' ),
			'stNoShow'         => __( 'No-show', 'logicweft-salon' ),
			'stRescheduled'    => __( 'Rescheduled', 'logicweft-salon' ),
			'bTitle'           => __( 'Run late & pause', 'logicweft-salon' ),
			'bLoading'         => __( 'Loading run-late and pauses…', 'logicweft-salon' ),
			'bLoadError'       => __( 'Run-late and pauses could not be loaded', 'logicweft-salon' ),
			'bFailed'          => __( 'That change was not saved', 'logicweft-salon' ),
			'bRunLate'         => __( 'Running late', 'logicweft-salon' ),
			'bWho'             => __( 'Who is running late', 'logicweft-salon' ),
			'bEveryone'        => __( 'Everyone', 'logicweft-salon' ),
			/* translators: %d: minutes. */
			'bPlus'            => __( 'Push %d min', 'logicweft-salon' ),
			/* translators: 1: minutes, 2: time the delay ends. */
			'bLateBy'          => __( '%1$d min late, until %2$s', 'logicweft-salon' ),
			'bOnTime'          => __( 'Clear delay', 'logicweft-salon' ),
			'bNotify'          => __( 'Notify clients', 'logicweft-salon' ),
			/* translators: %d: number of clients. */
			'bNotified'        => __( '%d clients told', 'logicweft-salon' ),
			'bOnline'          => __( 'Online booking', 'logicweft-salon' ),
			'bOnlineHint'      => __( 'Paused and 86’d items disappear from the booking page at once. The front desk can still book them.', 'logicweft-salon' ),
			'bPauseSalon'      => __( 'Pause all online booking', 'logicweft-salon' ),
			'bResumeSalon'     => __( 'Resume online booking', 'logicweft-salon' ),
			'bSalonPaused'     => __( 'Online booking is paused for the whole salon', 'logicweft-salon' ),
			'bStylists'        => __( 'Stylists', 'logicweft-salon' ),
			'bServices'        => __( 'Services', 'logicweft-salon' ),
			'bAddons'          => __( 'Add-ons', 'logicweft-salon' ),
			'bPause'           => __( 'Pause', 'logicweft-salon' ),
			'b86'              => __( '86 until date', 'logicweft-salon' ),
			'bResume'          => __( 'Resume', 'logicweft-salon' ),
			'bPaused'          => __( 'Paused', 'logicweft-salon' ),
			/* translators: %s: date. */
			'bUntil'           => __( 'Off until %s', 'logicweft-salon' ),
			/* translators: %s: stylist, service or add-on name. */
			'bUntilFor'        => __( 'Off until (optional) for %s', 'logicweft-salon' ),
		);
	}

	/**
	 * The user's Operator App role, by capability.
	 *
	 * @param array<string> $caps The user's LogicWeft Salon capabilities.
	 */
	public static function role_label( array $caps ): string {
		if ( in_array( Role::CAP_OWNER, $caps, true ) ) {
			return __( 'Owner', 'logicweft-salon' );
		}
		if ( in_array( Role::CAP_FRONT_DESK, $caps, true ) ) {
			return __( 'Receptionist', 'logicweft-salon' );
		}
		return __( 'Stylist', 'logicweft-salon' );
	}

	/**
	 * URL of the built apps.
	 */
	private static function assets_url(): string {
		return plugin_dir_url( LOGICWEFT_SALON_FILE ) . 'assets/';
	}

	/**
	 * Manifest names, colours and icons.
	 */
	public static function manifest(): ManifestData {
		$icons = self::assets_url() . 'operator/';
		$small = AppearanceStyle::app_icon( 192 );
		$large = AppearanceStyle::app_icon( 512 );
		return new ManifestData(
			name: __( 'LogicWeft Salon front desk', 'logicweft-salon' ),
			short_name: __( 'LogicWeft Salon', 'logicweft-salon' ),
			theme_color: AppearanceStyle::current()->branding()['light']['brand'],
			background_color: self::BACKGROUND_COLOR,
			icons: array(
				array(
					'src'   => '' !== $small ? $small : $icons . 'icon-192.png',
					'sizes' => '192x192',
					'type'  => 'image/png',
				),
				array(
					'src'     => '' !== $large ? $large : $icons . 'icon-512.png',
					'sizes'   => '512x512',
					'type'    => 'image/png',
					'purpose' => 'any maskable',
				),
			),
		);
	}

	/**
	 * The shell's words, in the user's locale.
	 */
	public static function strings(): ShellStrings {
		return new ShellStrings(
			title: __( 'LogicWeft Salon', 'logicweft-salon' ),
			needs_javascript: __( 'Turn on JavaScript to use the salon app.', 'logicweft-salon' ),
			not_built: __( 'The salon app is not built. Run pnpm build.', 'logicweft-salon' ),
			forbidden_title: __( 'No access to the salon app', 'logicweft-salon' ),
			forbidden_text: __( 'Your account is not a salon staff account. Ask the salon owner to give you a staff role.', 'logicweft-salon' ),
			forbidden_link: __( 'Log in as someone else', 'logicweft-salon' ),
		);
	}

	/**
	 * `GET logicweft-salon/v1/public/manifest`: public, as browsers fetch a manifest without credentials (core ADR-001 §3).
	 */
	public static function register_routes(): void {
		$endpoint = new ManifestEndpoint( self::app() );
		register_rest_route(
			self::REST_NAMESPACE,
			'/public/manifest',
			array(
				'methods'             => 'GET',
				'callback'            => array( $endpoint, 'respond' ),
				'permission_callback' => '__return_true',
				'args'                => ManifestEndpoint::args(),
			)
		);
	}
}
