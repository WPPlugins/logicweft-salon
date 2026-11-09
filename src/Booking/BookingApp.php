<?php
/**
 * The booking widget's mount, shared by the block, the shortcode and the Elementor widget.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Booking;

use LogicWeft\Salon\Appearance\Appearance;
use LogicWeft\Salon\Appearance\AppearanceStyle;
use LogicWeft\Salon\Vendor\WcOpsCore\Assets\Assets;
use LogicWeft\Salon\Vendor\WcOpsCore\Assets\ViteManifest;

/**
 * Renders `<div class="lws-app lws-booking" data-lws-booking="{…}">` and enqueues the apps/booking bundle through
 * the core's Assets (ADR-013): the module and its CSS with wp_register/enqueue, the page-wide config as
 * `window.LOGICWEFT_SALON_BOOKING` with wp_add_inline_script, and per-mount options in the escaped data attribute.
 */
final class BookingApp {

	public const APP = 'booking';

	public const CONFIG_GLOBAL = 'LOGICWEFT_SALON_BOOKING';

	/**
	 * The asset layer, shared so a page with two widgets enqueues once.
	 *
	 * @var Assets|null
	 */
	private static ?Assets $assets = null;

	/**
	 * Mount markup; enqueues the bundle when it is built.
	 *
	 * @param array<string, mixed> $options Mount options: `service` (product ID) and `category` (product_cat slug).
	 * @param string               $extra   Extra classes, e.g. `alignwide` for an aligned block.
	 */
	public static function render( array $options = array(), string $extra = '' ): string {
		$assets = self::assets();
		if ( null === $assets->app( self::APP ) ) {
			return current_user_can( 'edit_posts' )
				? '<p class="lws-booking-missing">' . esc_html__( 'The booking widget is not built. Run "pnpm build" in the plugin folder.', 'logicweft-salon' ) . '</p>'
				: '';
		}
		self::enqueue();
		$look = AppearanceStyle::current();

		return sprintf(
			'<div class="%s"%s data-lws-mode="%s" data-lws-booking="%s"><p class="lws-booking__loading">%s</p></div>',
			esc_attr( trim( 'lws-app lws-booking ' . $look->font_class() . ' ' . $extra ) ),
			'dark' === $look->mode ? ' data-theme="dark"' : '',
			esc_attr( $look->mode ),
			esc_attr( (string) wp_json_encode( self::mount_config( $options ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) ),
			esc_html__( 'Loading booking…', 'logicweft-salon' )
		);
	}

	/**
	 * Enqueues the bundle, its page config and the appearance styles, once however often it is called. Also run on
	 * Elementor's preview, whose widgets render over AJAX after the page's assets have printed (plan D5).
	 */
	public static function enqueue(): void {
		$assets = self::assets();
		if ( null === $assets->app( self::APP ) ) {
			return;
		}
		$assets->config( self::APP, self::CONFIG_GLOBAL, self::page_config() );
		AppearanceStyle::enqueue();
		/**
		 * Filters the script modules the booking widget loads for add-ons: ids an add-on registered with
		 * wp_register_script_module(). Each fills the widget's slots through `window.logicweftSalonBooking` (the slots
		 * and the API are described in `apps/booking/src/addons/registry.ts`), keeps its choices in the booking's
		 * options, and never imports LogicWeft Salon or its shared core.
		 *
		 * @since 1.5.0
		 *
		 * @param string[] $modules Script module ids.
		 */
		$modules = (array) apply_filters( 'logicweft_salon/booking/modules', array() );
		foreach ( $modules as $module ) {
			if ( is_string( $module ) && 1 === preg_match( '/^[a-z0-9@\/._-]{1,100}$/', $module ) ) {
				wp_enqueue_script_module( $module );
			}
		}
	}

	/**
	 * Mount options, sanitized whatever their source (block attributes, shortcode attributes, Elementor settings).
	 *
	 * @param array<string, mixed> $options Raw options.
	 * @return array{service: int, category: string}
	 */
	public static function mount_config( array $options ): array {
		$service  = $options['service'] ?? 0;
		$category = $options['category'] ?? '';
		return array(
			'service'  => is_numeric( $service ) ? absint( $service ) : 0,
			'category' => is_string( $category ) ? sanitize_title( $category ) : '',
		);
	}

	/**
	 * The same for every mount on the page: endpoints, the Store API nonce and every word the widget shows.
	 *
	 * @return array<string, mixed>
	 */
	public static function page_config(): array {
		return array(
			'restRoot'  => esc_url_raw( rest_url( 'logicweft-salon/v1/' ) ),
			'storeApi'  => esc_url_raw( rest_url( 'wc/store/v1/' ) ),
			'nonce'     => wp_create_nonce( 'wc_store_api' ),
			'restNonce' => wp_create_nonce( 'wp_rest' ),
			// So the quote is asked as the signed-in client (their options), and only then with the nonce.
			'signedIn'  => is_user_logged_in(),
			'version'   => LOGICWEFT_SALON_VERSION,
			'locale'    => str_replace( '_', '-', determine_locale() ),
			'payments'  => Payment::methods(),
			'logoUrl'   => AppearanceStyle::image_url( Appearance::LOGO ),
			'coverUrl'  => AppearanceStyle::image_url( Appearance::COVER, 'large' ),
			'salonName' => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), // WordPress stores the title escaped; the app escapes on render.
			'labels'    => array(
				'steps'        => array(
					__( 'Services', 'logicweft-salon' ),
					__( 'Stylist and time', 'logicweft-salon' ),
					__( 'Confirm', 'logicweft-salon' ),
				),
				/* translators: 1: current step number, 2: number of steps. */
				'stepOf'       => __( 'Step %1$d of %2$d', 'logicweft-salon' ),
				'stepHeadings' => array(
					__( 'Choose services', 'logicweft-salon' ),
					__( 'Choose a stylist and time', 'logicweft-salon' ),
					__( 'Confirm your booking', 'logicweft-salon' ),
				),
				'loading'      => __( 'Loading booking…', 'logicweft-salon' ),
				'empty'        => __( 'Online booking opens soon.', 'logicweft-salon' ),
				'back'         => __( 'Go back', 'logicweft-salon' ),
				'next'         => __( 'Continue', 'logicweft-salon' ),
				'services'     => self::service_labels(),
				'time'         => self::time_labels(),
				'confirm'      => self::confirm_labels(),
				'manage'       => self::manage_labels(),
			),
		);
	}

	/**
	 * Step 3's words (plan B4, ADR-022).
	 *
	 * @return array<string, string>
	 */
	private static function confirm_labels(): array {
		return array(
			'when'          => __( 'When', 'logicweft-salon' ),
			'stylist'       => __( 'Stylist', 'logicweft-salon' ),
			'anyone'        => __( 'Anyone available', 'logicweft-salon' ),
			'services'      => __( 'Services', 'logicweft-salon' ),
			'total'         => __( 'Total', 'logicweft-salon' ),
			'details'       => __( 'Your details', 'logicweft-salon' ),
			'name'          => __( 'Name', 'logicweft-salon' ),
			'phone'         => __( 'Phone', 'logicweft-salon' ),
			'phoneHint'     => __( 'We use it to confirm and remind you.', 'logicweft-salon' ),
			'email'         => __( 'Email (optional)', 'logicweft-salon' ),
			'emailHint'     => __( 'For the confirmation email.', 'logicweft-salon' ),
			'notes'         => __( 'Notes for the salon (optional)', 'logicweft-salon' ),
			'notesHint'     => __( 'Allergies, preferences or anything we should know.', 'logicweft-salon' ),
			'policy'        => __( 'Booking policy', 'logicweft-salon' ),
			'policyText'    => Payment::policy(),
			'payment'       => __( 'Payment', 'logicweft-salon' ),
			'payOnline'     => __( 'Pay now', 'logicweft-salon' ),
			'payOnlineHint' => __( 'Pay the full amount online to secure your time.', 'logicweft-salon' ),
			'paySalon'      => __( 'Pay at the salon', 'logicweft-salon' ),
			'paySalonHint'  => __( 'Pay after your appointment.', 'logicweft-salon' ),
			/* translators: 1: amount paid now, 2: amount left to pay at the salon. */
			'payNowLater'   => __( '%1$s now, %2$s at the salon', 'logicweft-salon' ),
			'bookAndPay'    => __( 'Book and pay', 'logicweft-salon' ),
			'toPayment'     => __( 'Continue to payment', 'logicweft-salon' ),
			'payPending'    => __( 'Complete the payment to secure your appointment.', 'logicweft-salon' ),
			'paidAtSalon'   => __( 'Pay at the salon after your appointment.', 'logicweft-salon' ),
			'accept'        => __( 'I accept the booking policy', 'logicweft-salon' ),
			'book'          => __( 'Book appointment', 'logicweft-salon' ),
			'booking'       => __( 'Booking…', 'logicweft-salon' ),
			'required'      => __( 'Required', 'logicweft-salon' ),
			'error'         => __( 'Your booking could not be saved. Try again.', 'logicweft-salon' ),
			'taken'         => __( 'Sorry, that time was just taken. Choose another time.', 'logicweft-salon' ),
			'chooseAgain'   => __( 'Choose another time', 'logicweft-salon' ),
			/* translators: %s: client's name. */
			'booked'        => __( 'You\'re booked, %s', 'logicweft-salon' ),
			'bookedNote'    => __( 'We look forward to seeing you.', 'logicweft-salon' ),
			/* translators: %s: booking (order) number. */
			'number'        => __( 'Booking #%s', 'logicweft-salon' ),
			'bookAnother'   => __( 'Book another appointment', 'logicweft-salon' ),
			'bookNext'      => __( 'Book the next session', 'logicweft-salon' ),
		);
	}

	/**
	 * The calendar links and the manage screen's words (plan B6, ADR-028).
	 *
	 * @return array<string, mixed>
	 */
	private static function manage_labels(): array {
		return array(
			'heading'        => __( 'Your booking', 'logicweft-salon' ),
			'loading'        => __( 'Loading your booking…', 'logicweft-salon' ),
			'badLink'        => __( 'This booking link is not valid.', 'logicweft-salon' ),
			'error'          => __( 'Your change could not be saved. Try again.', 'logicweft-salon' ),
			/* translators: %s: booking (order) number. */
			'number'         => __( 'Booking #%s', 'logicweft-salon' ),
			'when'           => __( 'When', 'logicweft-salon' ),
			'stylist'        => __( 'Stylist', 'logicweft-salon' ),
			'services'       => __( 'Services', 'logicweft-salon' ),
			'total'          => __( 'Total', 'logicweft-salon' ),
			'status'         => __( 'Status', 'logicweft-salon' ),
			'statuses'       => array(
				'requested' => __( 'Requested', 'logicweft-salon' ),
				'confirmed' => __( 'Confirmed', 'logicweft-salon' ),
				'reminded'  => __( 'Confirmed', 'logicweft-salon' ),
				'arrived'   => __( 'Checked in', 'logicweft-salon' ),
				'in_chair'  => __( 'In the chair', 'logicweft-salon' ),
				'finished'  => __( 'Finished', 'logicweft-salon' ),
				'paid'      => __( 'Paid', 'logicweft-salon' ),
				'closed'    => __( 'Finished', 'logicweft-salon' ),
				'no_show'   => __( 'Missed', 'logicweft-salon' ),
				'cancelled' => __( 'Cancelled', 'logicweft-salon' ),
			),
			'addToCalendar'  => __( 'Add to calendar', 'logicweft-salon' ),
			'ics'            => __( 'Download for Apple or Outlook', 'logicweft-salon' ),
			'google'         => __( 'Add to Google Calendar', 'logicweft-salon' ),
			'manage'         => __( 'Reschedule or cancel your booking', 'logicweft-salon' ),
			'reschedule'     => __( 'Reschedule', 'logicweft-salon' ),
			'cancel'         => __( 'Cancel booking', 'logicweft-salon' ),
			/* translators: %s: day and time, e.g. "Wed 21 Oct, 11:30 AM". */
			'changeUntil'    => __( 'You can reschedule or cancel online until %s.', 'logicweft-salon' ),
			'windowClosed'   => __( 'This booking can no longer be changed online. Please call the salon.', 'logicweft-salon' ),
			'cancelQuestion' => __( 'Cancel this booking?', 'logicweft-salon' ),
			'cancelConfirm'  => __( 'Yes, cancel booking', 'logicweft-salon' ),
			'keep'           => __( 'Keep my booking', 'logicweft-salon' ),
			'pickNew'        => __( 'Choose a new time', 'logicweft-salon' ),
			'moveConfirm'    => __( 'Move to this time', 'logicweft-salon' ),
			'saving'         => __( 'Saving…', 'logicweft-salon' ),
			'cancelled'      => __( 'Your booking is cancelled.', 'logicweft-salon' ),
			'moved'          => __( 'Your booking has moved.', 'logicweft-salon' ),
			'bookAgain'      => __( 'Book another appointment', 'logicweft-salon' ),
			'paid'           => __( 'Paid', 'logicweft-salon' ),
			'due'            => __( 'Left to pay', 'logicweft-salon' ),
			'payBalance'     => __( 'Pay the balance', 'logicweft-salon' ),
			'bookNext'       => __( 'Book the next session', 'logicweft-salon' ),
			'lateCancel'     => __( 'Cancel anyway', 'logicweft-salon' ),
			/* translators: %s: the late cancellation fee, e.g. "$25". */
			'lateQuestion'   => __( 'Cancelling now costs %s. Cancel anyway?', 'logicweft-salon' ),
			'lateConfirm'    => __( 'Accept the fee and cancel', 'logicweft-salon' ),
		);
	}

	/**
	 * Step 1's words (plan B2). Patterns keep their placeholders; the widget fills them.
	 *
	 * @return array<string, string>
	 */
	private static function service_labels(): array {
		return array(
			'categories'     => __( 'Service categories', 'logicweft-salon' ),
			'all'            => __( 'All', 'logicweft-salon' ),
			'add'            => __( 'Add', 'logicweft-salon' ),
			'added'          => __( 'Added', 'logicweft-salon' ),
			/* translators: %s: a service or product name. */
			'addLabel'       => __( 'Add %s', 'logicweft-salon' ),
			/* translators: %s: a service or product name. */
			'removeLabel'    => __( 'Remove %s', 'logicweft-salon' ),
			'addons'         => __( 'Add-ons', 'logicweft-salon' ),
			'variant'        => __( 'Option', 'logicweft-salon' ),
			// A team or room service is booked on its own (ADR-069 §6).
			'alone'          => __( 'Booked on its own', 'logicweft-salon' ),
			'aloneBlocked'   => __( 'Booked on its own: remove your other services to add it.', 'logicweft-salon' ),
			/* translators: %s: a service name. */
			'aloneInBasket'  => __( '%s is booked on its own, so other services can’t be added with it.', 'logicweft-salon' ),
			/* translators: %d: duration in minutes. */
			'minutes'        => __( '%d min', 'logicweft-salon' ),
			/* translators: %d: extra minutes. */
			'plusMinutes'    => __( '+%d min', 'logicweft-salon' ),
			/* translators: %s: formatted price. */
			'fromPrice'      => __( 'from %s', 'logicweft-salon' ),
			/* translators: %s: stylist name or names, e.g. "Priya, Maya". */
			'withStaff'      => __( 'with %s', 'logicweft-salon' ),
			'anyStylist'     => __( 'any stylist', 'logicweft-salon' ),
			/* translators: %d: number of services. */
			'serviceCount'   => _n( '%d service', '%d services', 1, 'logicweft-salon' ),
			/* translators: %d: number of services. */
			'servicesCount'  => _n( '%d service', '%d services', 2, 'logicweft-salon' ),
			/* translators: %d: number of add-ons. */
			'addonCount'     => _n( '%d add-on', '%d add-ons', 1, 'logicweft-salon' ),
			/* translators: %d: number of add-ons. */
			'addonsCount'    => _n( '%d add-on', '%d add-ons', 2, 'logicweft-salon' ),
			/* translators: 1: hours, 2: minutes. */
			'approxHours'    => __( 'Approx. %1$d h %2$d min', 'logicweft-salon' ),
			/* translators: %d: duration in minutes. */
			'approxMinutes'  => __( 'Approx. %d min', 'logicweft-salon' ),
			'chooseTime'     => __( 'Choose stylist & time', 'logicweft-salon' ),
			/* translators: 1: number of services, 2: total price. */
			'chooseTimeAria' => __( 'Choose stylist and time, %1$d services, %2$s', 'logicweft-salon' ),
			'basketEmpty'    => __( 'Add a service to continue.', 'logicweft-salon' ),
			'noServices'     => __( 'No services are bookable online yet.', 'logicweft-salon' ),
			'loadError'      => __( 'The service menu did not load. Check your connection and try again.', 'logicweft-salon' ),
			'retry'          => __( 'Try again', 'logicweft-salon' ),
		);
	}

	/**
	 * Step 2's words (plan B3).
	 *
	 * @return array<string, mixed>
	 */
	private static function time_labels(): array {
		return array(
			'stylist'       => __( 'Stylist', 'logicweft-salon' ),
			'anyone'        => __( 'Anyone', 'logicweft-salon' ),
			'anyoneNote'    => __( 'The first free stylist for your time', 'logicweft-salon' ),
			'levels'        => array(
				'junior'   => __( 'Stylist', 'logicweft-salon' ),
				'senior'   => __( 'Senior stylist', 'logicweft-salon' ),
				'director' => __( 'Creative director', 'logicweft-salon' ),
			),
			'dates'         => __( 'Dates', 'logicweft-salon' ),
			'times'         => __( 'Times', 'logicweft-salon' ),
			'earlier'       => __( 'Show earlier dates', 'logicweft-salon' ),
			'later'         => __( 'Show later dates', 'logicweft-salon' ),
			/* translators: %s: day and time, e.g. "Thu 11:30 am". */
			'nextAvailable' => __( 'Next available: %s', 'logicweft-salon' ),
			'noneThisWeek'  => __( 'No free times these days', 'logicweft-salon' ),
			/* translators: 1: first part, 2: second part, e.g. a date and a stylist name. */
			'dayWith'       => __( '%1$s · %2$s', 'logicweft-salon' ),
			'noSlots'       => __( 'No free times on this day. Try another day or stylist.', 'logicweft-salon' ),
			/* translators: %s: time, e.g. "2:00 pm". */
			'finishes'      => __( 'Finishes about %s', 'logicweft-salon' ),
			/* translators: %s: stylist name. */
			'processing'    => __( 'your colour processes while %s takes a short service', 'logicweft-salon' ),
			/* translators: 1: time, 2: stylist name. */
			'slotWith'      => __( '%1$s with %2$s', 'logicweft-salon' ),
			'total'         => __( 'Services', 'logicweft-salon' ),
			'pickTime'      => __( 'Choose a time', 'logicweft-salon' ),
			'loadError'     => __( 'Free times did not load. Check your connection and try again.', 'logicweft-salon' ),
			'retry'         => __( 'Try again', 'logicweft-salon' ),
		);
	}

	/**
	 * The shared asset layer over the plugin's assets/ directory.
	 */
	private static function assets(): Assets {
		self::$assets ??= new Assets( 'logicweft_salon', LOGICWEFT_SALON_VERSION, new ViteManifest( plugin_dir_path( LOGICWEFT_SALON_FILE ) . 'assets/', plugin_dir_url( LOGICWEFT_SALON_FILE ) . 'assets/' ) );
		return self::$assets;
	}
}
