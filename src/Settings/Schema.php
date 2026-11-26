<?php
/**
 * The settings schema.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Settings;

use LogicWeft\Salon\Appearance\Appearance;
use LogicWeft\Salon\Appearance\Presets;
use LogicWeft\Salon\Notifications\Notifications;
use LogicWeft\Salon\Operator\BusyControls;

/**
 * Every Free setting in one array (spec "Settings inventory"; ADR-039), passed through
 * `logicweft_salon/settings/register` by Settings::schema().
 */
final class Schema {

	public const TAB_GENERAL       = 'general';
	public const TAB_BOOKING       = 'booking';
	public const TAB_PAYMENTS      = 'payments';
	public const TAB_STAFF         = 'staff';
	public const TAB_CLIENTS       = 'clients';
	public const TAB_NOTIFICATIONS = 'notifications';
	public const TAB_OPERATOR      = 'operator';
	public const TAB_APPEARANCE    = 'appearance';
	public const TAB_INTEGRATIONS  = 'integrations';
	public const TAB_PRIVACY       = 'privacy';
	public const TAB_ADVANCED      = 'advanced';

	/**
	 * A time of day, "HH:MM".
	 */
	public const CLOCK = '/^([01]\d|2[0-3]):[0-5]\d$/';

	/**
	 * The tabs, in order: id => label.
	 *
	 * @return array<string, string>
	 */
	public static function tabs(): array {
		$tabs = array(
			self::TAB_GENERAL       => __( 'General', 'logicweft-salon' ),
			self::TAB_BOOKING       => __( 'Booking', 'logicweft-salon' ),
			self::TAB_PAYMENTS      => __( 'Payments', 'logicweft-salon' ),
			self::TAB_STAFF         => __( 'Staff', 'logicweft-salon' ),
			self::TAB_CLIENTS       => __( 'Clients', 'logicweft-salon' ),
			self::TAB_NOTIFICATIONS => __( 'Notifications', 'logicweft-salon' ),
			self::TAB_OPERATOR      => __( 'Operator App', 'logicweft-salon' ),
			self::TAB_APPEARANCE    => __( 'Appearance', 'logicweft-salon' ),
			self::TAB_INTEGRATIONS  => __( 'Integrations', 'logicweft-salon' ),
			self::TAB_PRIVACY       => __( 'Privacy', 'logicweft-salon' ),
			self::TAB_ADVANCED      => __( 'Advanced', 'logicweft-salon' ),
		);
		/**
		 * Filters the settings tabs (LogicWeft Salon Pro adds its own).
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, string> $tabs Tab id => label.
		 */
		return array_map( 'strval', (array) apply_filters( 'logicweft_salon/settings/tabs', $tabs ) );
	}

	/**
	 * The fields: key => field.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function fields(): array {
		$day     = array( '09:00', '18:00' );
		$weekday = array(
			array(
				'start' => '09:00',
				'end'   => '18:00',
			),
		);
		$events  = array_keys( Notifications::templates() );
		return array(
			// General: the primary location's seed values; the location form edits the real ones.
			LocationDefaults::NAME                      => self::hidden( self::TAB_GENERAL, '', 'text' ),
			LocationDefaults::TIMEZONE                  => self::hidden( self::TAB_GENERAL, '', 'text' ),
			LocationDefaults::HOURS                     => self::hidden( self::TAB_GENERAL, array( 0 => array() ) + array_fill( 1, 6, $weekday ), 'list' ),
			Settings::BOOKING_PAGE_ID                   => self::hidden( self::TAB_GENERAL, 0, 'int' ),

			// Booking.
			Settings::BOOKING_SLOT_STEP                 => self::number( self::TAB_BOOKING, 15, 5, 240, __( 'Slot interval (minutes)', 'logicweft-salon' ), __( 'Minutes between the start times clients are offered.', 'logicweft-salon' ), true ),
			Settings::BOOKING_LEAD_TIME                 => self::number( self::TAB_BOOKING, 60, 0, 10080, __( 'Lead time (minutes)', 'logicweft-salon' ), __( 'How soon from now the earliest online booking may start.', 'logicweft-salon' ) ),
			Settings::BOOKING_LEAD_TIME_OVERRIDES       => self::checkbox( self::TAB_BOOKING, true, __( 'Service and stylist lead times', 'logicweft-salon' ), __( 'Use the lead time set on a service or a staff member instead of the salon\'s.', 'logicweft-salon' ) ),
			Settings::BOOKING_MAX_DAYS_AHEAD            => self::number( self::TAB_BOOKING, 60, 1, 730, __( 'Booking horizon (days)', 'logicweft-salon' ), __( 'How many days ahead clients may book online.', 'logicweft-salon' ) ),
			Settings::SERVICE_DURATION                  => self::number( self::TAB_BOOKING, 30, 1, 1440, __( 'Default service duration (minutes)', 'logicweft-salon' ), __( 'The duration a new service starts with.', 'logicweft-salon' ) ),
			Settings::SERVICE_BUFFER_BEFORE             => self::number( self::TAB_BOOKING, 0, 0, 1440, __( 'Default buffer before (minutes)', 'logicweft-salon' ), __( 'Preparation time a new service blocks before it.', 'logicweft-salon' ) ),
			Settings::SERVICE_BUFFER_AFTER              => self::number( self::TAB_BOOKING, 0, 0, 1440, __( 'Default buffer after (minutes)', 'logicweft-salon' ), __( 'Clean-up time a new service blocks after it.', 'logicweft-salon' ) ),
			Settings::SERVICE_ONLINE_BOOKABLE           => self::checkbox( self::TAB_BOOKING, true, __( 'New services bookable online', 'logicweft-salon' ), __( 'Whether a new service shows on the booking page.', 'logicweft-salon' ) ),
			Settings::BOOKING_ANYONE_RULE               => self::select(
				self::TAB_BOOKING,
				'least_booked',
				array(
					'least_booked' => __( 'Least booked that day', 'logicweft-salon' ),
					'round_robin'  => __( 'Take turns', 'logicweft-salon' ),
					'seniority'    => __( 'Most senior first', 'logicweft-salon' ),
				),
				__( '"Anyone" assignment', 'logicweft-salon' ),
				__( 'Who gets a booking when the client picks "Anyone".', 'logicweft-salon' )
			),
			Settings::BOOKING_POLICY_TEXT               => self::text( self::TAB_BOOKING, '', __( 'Booking policy', 'logicweft-salon' ), __( 'Shown before the client confirms. Leave empty for a short generic sentence.', 'logicweft-salon' ), 'textarea' ),
			Settings::BOOKING_MENU_RATE_LIMIT           => self::number( self::TAB_BOOKING, 60, 1, 1000, __( 'Service menu requests per minute', 'logicweft-salon' ), __( 'How often one visitor may load the public service menu.', 'logicweft-salon' ) ),
			AccountSettings::ENDPOINT                   => self::text( self::TAB_BOOKING, 'appointments', __( 'My Account endpoint', 'logicweft-salon' ), __( 'The address of the Appointments tab in My Account.', 'logicweft-salon' ), 'key' ),
			AccountSettings::REBOOK                     => self::checkbox( self::TAB_BOOKING, true, __( 'Show "Book again"', 'logicweft-salon' ), __( 'Clients can rebook a past visit from My Account.', 'logicweft-salon' ) ),

			// Payments.
			PaymentSettings::PAY_AT_SALON               => self::checkbox( self::TAB_PAYMENTS, true, __( 'Pay at the salon', 'logicweft-salon' ), __( 'Clients may book now and pay at their visit.', 'logicweft-salon' ) ),
			PaymentSettings::PREPAY                     => self::checkbox( self::TAB_PAYMENTS, true, __( 'Full prepayment', 'logicweft-salon' ), __( 'Clients may pay online when they book.', 'logicweft-salon' ) ),
			PaymentSettings::GATEWAYS                   => array(
				'tab'     => self::TAB_PAYMENTS,
				'default' => array(),
				'control' => 'checkboxes',
				'options' => array( self::class, 'gateways' ),
				'input'   => array(
					'type'  => 'list',
					'items' => 'key',
					'max'   => 50,
				),
				'label'   => __( 'Gateways for bookings', 'logicweft-salon' ),
				'help'    => __( 'Payment methods offered for appointments. None ticked offers every enabled method.', 'logicweft-salon' ),
			),
			PaymentSettings::CANCEL_WINDOW              => self::number( self::TAB_PAYMENTS, 24, 0, 720, __( 'Cancellation window (hours)', 'logicweft-salon' ), __( 'Clients may cancel or move online until this many hours before the start.', 'logicweft-salon' ) ),
			PaymentSettings::LATE_CANCEL_TEXT           => self::text( self::TAB_PAYMENTS, '', __( 'Late cancellation wording', 'logicweft-salon' ), __( 'Shown with the policy. Leave empty to show nothing.', 'logicweft-salon' ), 'textarea' ),
			PaymentSettings::NO_SHOW_TEXT               => self::text( self::TAB_PAYMENTS, '', __( 'No-show wording', 'logicweft-salon' ), __( 'Shown with the policy. Leave empty to show nothing.', 'logicweft-salon' ), 'textarea' ),
			CheckoutSettings::METHODS                   => array(
				'tab'      => self::TAB_PAYMENTS,
				'default'  => CheckoutSettings::KNOWN,
				'control'  => 'checkboxes',
				'options'  => array_combine( CheckoutSettings::KNOWN, array_map( array( CheckoutSettings::class, 'label' ), CheckoutSettings::KNOWN ) ),
				'input'    => array(
					'type'  => 'list',
					'items' => array(
						'type' => 'key',
						'enum' => CheckoutSettings::KNOWN,
					),
				),
				'operator' => true,
				'label'    => __( 'Counter payment methods', 'logicweft-salon' ),
				'help'     => __( 'Methods the front desk can mark a visit paid with.', 'logicweft-salon' ),
			),
			CheckoutSettings::EDIT                      => self::checkbox( self::TAB_PAYMENTS, true, __( 'Edit tickets at the counter', 'logicweft-salon' ), __( 'The front desk can add services, add-ons and retail to a ticket and apply a coupon before taking payment.', 'logicweft-salon' ), true ),

			// Staff.
			StaffSettings::DEFAULT_HOURS                => array(
				'tab'     => self::TAB_STAFF,
				'default' => array_fill( 1, 6, $day ),
				'control' => 'week_hours',
				'input'   => array(
					'type'       => 'object',
					'properties' => array_fill_keys( array_map( 'strval', range( 1, 7 ) ), self::pair() ),
				),
				'label'   => __( 'Default working hours', 'logicweft-salon' ),
				'help'    => __( 'The hours a new stylist starts with.', 'logicweft-salon' ),
			),
			StaffSettings::DEFAULT_BREAK                => array(
				'tab'     => self::TAB_STAFF,
				'default' => array( '13:00', '14:00' ),
				'control' => 'time_range',
				'input'   => self::pair(),
				'label'   => __( 'Default daily break', 'logicweft-salon' ),
				'help'    => __( 'The break a new stylist starts with.', 'logicweft-salon' ),
			),
			StaffSettings::LEAVE_NEEDS_APPROVAL         => self::checkbox( self::TAB_STAFF, true, __( 'Leave needs approval', 'logicweft-salon' ), __( 'Leave a stylist requests waits for a manager. Leave a manager enters is approved.', 'logicweft-salon' ) ),
			StaffSettings::ONLINE_BOOKABLE              => self::checkbox( self::TAB_STAFF, true, __( 'New stylists bookable online', 'logicweft-salon' ), __( 'Whether a new stylist can be chosen on the booking page.', 'logicweft-salon' ) ),

			// Clients.
			MyDaySettings::ALLERGY_BANNER               => self::checkbox( self::TAB_CLIENTS, true, __( 'Allergy banner', 'logicweft-salon' ), __( 'Show a client\'s allergies as a banner on My day and the client card.', 'logicweft-salon' ), true ),
			MyDaySettings::NOTES_SHOWN                  => self::number( self::TAB_CLIENTS, 3, 0, 10, __( 'Notes on My day', 'logicweft-salon' ), __( 'How many recent client notes a stylist sees.', 'logicweft-salon' ), true ),
			ClientCardSettings::VISITS_SHOWN            => self::number( self::TAB_CLIENTS, 20, 1, 100, __( 'Visits on the client card', 'logicweft-salon' ), __( 'How many past visits the client card lists.', 'logicweft-salon' ), true ),
			ClientCardSettings::FORMULAS_SHOWN          => self::number( self::TAB_CLIENTS, 3, 1, 20, __( 'Formulas on the client card', 'logicweft-salon' ), __( 'How many recent colour formulas the client card shows.', 'logicweft-salon' ), true ),

			// Notifications.
			NotificationSettings::EVENTS                => array(
				'tab'     => self::TAB_NOTIFICATIONS,
				'default' => array(),
				'control' => 'events',
				'input'   => array(
					'type'       => 'object',
					'properties' => array_fill_keys(
						$events,
						array(
							'type'       => 'object',
							'properties' => array(
								'on'       => 'bool',
								'channels' => array(
									'type'  => 'list',
									'items' => 'key',
								),
							),
						)
					),
				),
				'label'   => __( 'Messages sent', 'logicweft-salon' ),
				'help'    => __( 'Turn each client message on or off.', 'logicweft-salon' ),
			),
			NotificationSettings::REMINDER_FIRST_HOURS  => self::number( self::TAB_NOTIFICATIONS, 24, 0, 336, __( 'First reminder (hours before)', 'logicweft-salon' ), __( '0 sends no first reminder.', 'logicweft-salon' ) ),
			NotificationSettings::REMINDER_SECOND_HOURS => self::number( self::TAB_NOTIFICATIONS, 2, 0, 336, __( 'Second reminder (hours before)', 'logicweft-salon' ), __( '0 sends no second reminder.', 'logicweft-salon' ) ),
			NotificationSettings::SENDER_NAME           => self::text( self::TAB_NOTIFICATIONS, '', __( 'Sender name', 'logicweft-salon' ), __( 'The name messages come from. Leave empty to use the salon name.', 'logicweft-salon' ) ),
			NotificationSettings::QUIET_START           => self::clock( self::TAB_NOTIFICATIONS, '21:00', __( 'Quiet hours start', 'logicweft-salon' ), __( 'Reminders due in quiet hours wait until they end.', 'logicweft-salon' ) ),
			NotificationSettings::QUIET_END             => self::clock( self::TAB_NOTIFICATIONS, '08:00', __( 'Quiet hours end', 'logicweft-salon' ), __( 'Messages held overnight go out from this time.', 'logicweft-salon' ) ),
			NotificationSettings::INLINE                => self::checkbox( self::TAB_NOTIFICATIONS, false, __( 'Send immediately', 'logicweft-salon' ), __( 'Send messages during the request instead of in the background. Use only when background tasks do not run.', 'logicweft-salon' ) ),
			NotificationSettings::LOG_RETENTION_DAYS    => self::number( self::TAB_NOTIFICATIONS, 90, 1, 3650, __( 'Message log retention (days)', 'logicweft-salon' ), __( 'Sent-message records older than this are deleted.', 'logicweft-salon' ) ),
			NotificationSettings::TEMPLATES             => array(
				'tab'     => self::TAB_NOTIFICATIONS,
				'default' => array(),
				'control' => 'templates',
				'input'   => array(
					'type'       => 'object',
					'properties' => array_fill_keys(
						$events,
						array(
							'type'       => 'object',
							'properties' => array(
								'email' => array(
									'type' => 'textarea',
									'max'  => 5000,
								),
							),
						)
					),
				),
				'label'   => __( 'Message text', 'logicweft-salon' ),
				'help'    => __( 'Merge fields in braces, such as {client_name}, {date}, {time}, {service}, {staff}, {where} and {manage_url}, are filled in. Leave a box empty to use the default text. Subject and heading are in WooCommerce → Settings → Emails.', 'logicweft-salon' ),
			),

			// Operator App.
			Settings::OPERATOR_APP_SLUG                 => self::text( self::TAB_OPERATOR, 'salon-app', __( 'App address', 'logicweft-salon' ), __( 'The Operator App opens at this path on your site.', 'logicweft-salon' ), 'key' ),
			Settings::OPERATOR_NEW_BOOKING_SOUND        => self::checkbox( self::TAB_OPERATOR, true, __( 'New booking sound', 'logicweft-salon' ), __( 'Play a sound when an online booking reaches the Today board.', 'logicweft-salon' ), true ),
			BusyControls::PRESETS                       => array(
				'tab'      => self::TAB_OPERATOR,
				'default'  => '10,15,30',
				'control'  => 'text',
				'input'    => array(
					'type' => 'text',
					'max'  => 100,
				),
				'operator' => true,
				'label'    => __( 'Run-late presets (minutes)', 'logicweft-salon' ),
				'help'     => __( 'Comma-separated delays offered by "Running late".', 'logicweft-salon' ),
			),
			QueueSettings::ENABLED                      => self::checkbox( self::TAB_OPERATOR, true, __( 'Walk-in queue', 'logicweft-salon' ), __( 'The front desk can add walk-ins to a queue.', 'logicweft-salon' ), true ),
			QueueSettings::WAIT_BUFFER                  => self::number( self::TAB_OPERATOR, 0, 0, 240, __( 'Wait estimate buffer (minutes)', 'logicweft-salon' ), __( 'Added to each walk-in\'s estimated wait.', 'logicweft-salon' ), true ),

			// Appearance (ADR-043).
			Appearance::PRESET                          => array(
				'tab'     => self::TAB_APPEARANCE,
				'default' => Presets::DEFAULT,
				'control' => 'palette',
				'options' => array( Presets::class, 'labels' ),
				'input'   => array(
					'type' => 'key',
					'enum' => array( 'sage', 'rosewood', 'terracotta', 'ocean', 'plum', 'honey', 'charcoal', Presets::CUSTOM ),
				),
				'label'   => __( 'Palette', 'logicweft-salon' ),
				'help'    => __( 'Pick a preset. The brand colour and its tints are derived with a 4.5:1 contrast guard.', 'logicweft-salon' ),
			),
			Appearance::BRAND                           => array(
				'tab'     => self::TAB_APPEARANCE,
				'default' => '',
				'control' => 'brand',
				'input'   => array(
					'type' => 'text',
					'max'  => 7,
				),
				'pattern' => '/^(#[0-9a-fA-F]{6})?$/',
				'label'   => __( 'Brand colour', 'logicweft-salon' ),
				'help'    => __( 'Used when the palette is Custom. Too-light colours are darkened until text on them is readable.', 'logicweft-salon' ),
			),
			Appearance::SURFACE                         => self::select(
				self::TAB_APPEARANCE,
				'cream',
				array(
					'cream' => __( 'Warm cream', 'logicweft-salon' ),
					'white' => __( 'Clean white', 'logicweft-salon' ),
					'theme' => __( 'Theme background', 'logicweft-salon' ),
				),
				__( 'Surface', 'logicweft-salon' ),
				__( 'The background behind the booking widget and the Operator App. A dark theme background falls back to cream.', 'logicweft-salon' )
			),
			Appearance::MODE                            => self::select(
				self::TAB_APPEARANCE,
				'light',
				array(
					'light' => __( 'Light', 'logicweft-salon' ),
					'dark'  => __( 'Dark', 'logicweft-salon' ),
					'auto'  => __( 'Auto (device)', 'logicweft-salon' ),
					'theme' => __( 'Match theme', 'logicweft-salon' ),
				),
				__( 'Colour mode', 'logicweft-salon' ),
				__( 'Light or dark on the booking page.', 'logicweft-salon' )
			),
			Appearance::OP_MODE                         => self::select(
				self::TAB_APPEARANCE,
				'auto',
				array(
					'auto'  => __( 'Follow the device', 'logicweft-salon' ),
					'light' => __( 'Light', 'logicweft-salon' ),
					'dark'  => __( 'Dark', 'logicweft-salon' ),
				),
				__( 'Operator App colour mode', 'logicweft-salon' ),
				__( 'Light or dark on staff screens.', 'logicweft-salon' )
			),
			Appearance::SHAPE                           => self::select(
				self::TAB_APPEARANCE,
				'rounded',
				array(
					'rounded' => __( 'Rounded', 'logicweft-salon' ),
					'pill'    => __( 'Pill', 'logicweft-salon' ),
					'square'  => __( 'Square', 'logicweft-salon' ),
					'theme'   => __( 'Theme', 'logicweft-salon' ),
				),
				__( 'Button shape', 'logicweft-salon' ),
				__( 'The corner radius of buttons and inputs.', 'logicweft-salon' )
			),
			Appearance::CARDS                           => self::select(
				self::TAB_APPEARANCE,
				'bordered',
				array(
					'bordered' => __( 'Bordered', 'logicweft-salon' ),
					'soft'     => __( 'Soft shadow', 'logicweft-salon' ),
					'flat'     => __( 'Flat', 'logicweft-salon' ),
				),
				__( 'Cards', 'logicweft-salon' ),
				__( 'How service and appointment cards are drawn.', 'logicweft-salon' )
			),
			Appearance::FONTS                           => self::select(
				self::TAB_APPEARANCE,
				'theme',
				array(
					'theme'   => __( 'Match theme', 'logicweft-salon' ),
					'bundled' => __( 'Bundled fonts (Manrope and Inter)', 'logicweft-salon' ),
					'system'  => __( 'System', 'logicweft-salon' ),
				),
				__( 'Fonts on booking page', 'logicweft-salon' ),
				__( 'Manrope and Inter are bundled with the plugin; nothing loads from another site.', 'logicweft-salon' )
			),
			Appearance::DENSITY                         => self::select(
				self::TAB_APPEARANCE,
				'comfortable',
				array(
					'comfortable' => __( 'Comfortable', 'logicweft-salon' ),
					'compact'     => __( 'Compact', 'logicweft-salon' ),
				),
				__( 'Staff screen density', 'logicweft-salon' ),
				__( 'Compact fits more appointments on the Operator App.', 'logicweft-salon' )
			),
			Appearance::LOGO                            => self::media( __( 'Logo', 'logicweft-salon' ), __( 'Shown at the top of the booking widget.', 'logicweft-salon' ) ),
			Appearance::COVER                           => self::media( __( 'Cover photo', 'logicweft-salon' ), __( 'A wide photo above the booking widget.', 'logicweft-salon' ) ),
			Appearance::APP_ICON                        => self::media( __( 'Operator App icon', 'logicweft-salon' ), __( 'A square image, at least 512 pixels, for the home screen.', 'logicweft-salon' ) ),
			Appearance::SHARE                           => self::media( __( 'Booking link preview image', 'logicweft-salon' ), __( 'Shown when the booking page is shared on Instagram, Google or messaging apps.', 'logicweft-salon' ) ),

			// Privacy: opt-in site registration (ADR-082), both switches off until the owner ticks them.
			PrivacySettings::REGISTER                   => self::checkbox( self::TAB_PRIVACY, false, PrivacySettings::register_label(), PrivacySettings::register_help() ),
			PrivacySettings::EMAIL_CONSENT              => self::checkbox( self::TAB_PRIVACY, false, PrivacySettings::email_label(), PrivacySettings::email_help() ),
			PrivacySettings::EMAIL                      => array(
				'tab'     => self::TAB_PRIVACY,
				'default' => '',
				'control' => 'email',
				'input'   => 'email',
				'label'   => __( 'Email address', 'logicweft-salon' ),
				'help'    => __( 'Where those emails go. Your site\'s admin email until you change it.', 'logicweft-salon' ),
			),

			// Advanced.
			Settings::REMOVE_DATA_ON_UNINSTALL          => self::checkbox( self::TAB_ADVANCED, false, __( 'Remove data on uninstall', 'logicweft-salon' ), __( 'Delete appointments, clients and staff tables when the plugin is deleted. Settings are always removed.', 'logicweft-salon' ) ),
		);
	}

	/**
	 * Payment gateways WooCommerce has enabled: id => title.
	 *
	 * @return array<string, string>
	 */
	public static function gateways(): array {
		if ( ! function_exists( 'WC' ) ) {
			return array();
		}
		$options = array();
		foreach ( WC()->payment_gateways()->payment_gateways() as $id => $gateway ) {
			if ( 'yes' === $gateway->enabled ) {
				$options[ (string) $id ] = wp_strip_all_tags( (string) $gateway->get_title() );
			}
		}
		return $options;
	}

	/**
	 * The Input field for weekly hours as the form posts them: weekday => on, start, end.
	 *
	 * @return array<string, mixed>
	 */
	public static function week_input(): array {
		return array(
			'type'       => 'object',
			'properties' => array_fill_keys( array_map( 'strval', range( 1, 7 ) ), self::range_input() ),
		);
	}

	/**
	 * The Input field for a time range as the form posts it.
	 *
	 * @return array<string, mixed>
	 */
	public static function range_input(): array {
		$clock = array(
			'type' => 'text',
			'max'  => 5,
		);
		return array(
			'type'       => 'object',
			'properties' => array(
				'on'    => 'bool',
				'start' => $clock,
				'end'   => $clock,
			),
		);
	}

	/**
	 * A stored time range: [start, end] "HH:MM", or empty.
	 *
	 * @return array<string, mixed>
	 */
	private static function pair(): array {
		return array(
			'type'  => 'list',
			'items' => array(
				'type' => 'text',
				'max'  => 5,
			),
			'max'   => 2,
		);
	}

	/**
	 * An image from the media library (attachment id, 0 = none).
	 *
	 * @param string $label Label.
	 * @param string $help  Help line.
	 * @return array<string, mixed>
	 */
	private static function media( string $label, string $help ): array {
		return array(
			'tab'     => self::TAB_APPEARANCE,
			'default' => 0,
			'control' => 'media',
			'input'   => array(
				'type' => 'int',
				'min'  => 0,
			),
			'label'   => $label,
			'help'    => $help,
		);
	}

	/**
	 * A field not shown on the page.
	 *
	 * @param string $tab     Tab.
	 * @param mixed  $fallback Default.
	 * @param string $type    Input type.
	 * @return array<string, mixed>
	 */
	private static function hidden( string $tab, mixed $fallback, string $type ): array {
		return array(
			'tab'     => $tab,
			'default' => $fallback,
			'control' => 'none',
			'input'   => 'list' === $type ? array(
				'type'  => 'list',
				'items' => array(
					'type'  => 'list',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'start' => 'text',
							'end'   => 'text',
						),
					),
				),
			) : $type,
			'label'   => '',
			'help'    => '',
		);
	}

	/**
	 * A whole number.
	 *
	 * @param string $tab      Tab.
	 * @param int    $fallback Default.
	 * @param int    $min      Minimum.
	 * @param int    $max      Maximum.
	 * @param string $label    Label.
	 * @param string $help     Help line.
	 * @param bool   $operator Served to the Operator App.
	 * @return array<string, mixed>
	 */
	private static function number( string $tab, int $fallback, int $min, int $max, string $label, string $help, bool $operator = false ): array {
		return array(
			'tab'      => $tab,
			'default'  => $fallback,
			'control'  => 'number',
			'input'    => array(
				'type' => 'int',
				'min'  => $min,
				'max'  => $max,
			),
			'operator' => $operator,
			'label'    => $label,
			'help'     => $help,
		);
	}

	/**
	 * An on/off switch.
	 *
	 * @param string $tab      Tab.
	 * @param bool   $fallback Default.
	 * @param string $label    Label.
	 * @param string $help     Help line.
	 * @param bool   $operator Served to the Operator App.
	 * @return array<string, mixed>
	 */
	private static function checkbox( string $tab, bool $fallback, string $label, string $help, bool $operator = false ): array {
		return array(
			'tab'      => $tab,
			'default'  => $fallback,
			'control'  => 'checkbox',
			'input'    => 'bool',
			'operator' => $operator,
			'label'    => $label,
			'help'     => $help,
		);
	}

	/**
	 * Text, a textarea or a slug.
	 *
	 * @param string $tab     Tab.
	 * @param string $fallback Default.
	 * @param string $label   Label.
	 * @param string $help    Help line.
	 * @param string $type    Input type: text, textarea or key.
	 * @return array<string, mixed>
	 */
	private static function text( string $tab, string $fallback, string $label, string $help, string $type = 'text' ): array {
		return array(
			'tab'     => $tab,
			'default' => $fallback,
			'control' => 'key' === $type ? 'text' : $type,
			'input'   => $type,
			'label'   => $label,
			'help'    => $help,
		);
	}

	/**
	 * A time of day.
	 *
	 * @param string $tab     Tab.
	 * @param string $fallback Default "HH:MM".
	 * @param string $label   Label.
	 * @param string $help    Help line.
	 * @return array<string, mixed>
	 */
	private static function clock( string $tab, string $fallback, string $label, string $help ): array {
		return array(
			'tab'     => $tab,
			'default' => $fallback,
			'control' => 'time',
			'input'   => array(
				'type' => 'text',
				'max'  => 5,
			),
			'pattern' => self::CLOCK,
			'label'   => $label,
			'help'    => $help,
		);
	}

	/**
	 * One choice from a list.
	 *
	 * @param string                $tab     Tab.
	 * @param string                $fallback Default.
	 * @param array<string, string> $options Value => label.
	 * @param string                $label   Label.
	 * @param string                $help    Help line.
	 * @return array<string, mixed>
	 */
	private static function select( string $tab, string $fallback, array $options, string $label, string $help ): array {
		return array(
			'tab'     => $tab,
			'default' => $fallback,
			'control' => 'select',
			'options' => $options,
			'input'   => array(
				'type' => 'key',
				'enum' => array_keys( $options ),
			),
			'label'   => $label,
			'help'    => $help,
		);
	}
}
