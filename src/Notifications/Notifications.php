<?php
/**
 * Client notifications through the core messaging layer.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Notifications;

use LogicWeft\Salon\Appointments\Appointment;
use LogicWeft\Salon\Extensions\ExtensionData;
use LogicWeft\Salon\Appointments\AppointmentRepository;
use LogicWeft\Salon\Appointments\StatusMachine;
use LogicWeft\Salon\Booking\ManageLink;
use LogicWeft\Salon\Clients\ClientRepository;
use LogicWeft\Salon\I18n\BookingLocale;
use LogicWeft\Salon\Install\Schema;
use LogicWeft\Salon\Locations\LocationRepository;
use LogicWeft\Salon\Operator\BusyControls;
use LogicWeft\Salon\Operator\QueueRepository;
use LogicWeft\Salon\Operator\QueueRules;
use LogicWeft\Salon\Products\ProductTypes;
use LogicWeft\Salon\Settings\NotificationSettings;
use LogicWeft\Salon\Settings\Settings;
use LogicWeft\Salon\Staff\StaffRepository;
use WC_Order;
use LogicWeft\Salon\Vendor\WcOpsCore\Messaging\Category;
use LogicWeft\Salon\Vendor\WcOpsCore\Messaging\ChannelRegistry;
use LogicWeft\Salon\Vendor\WcOpsCore\Messaging\Email\EmailChannel;
use LogicWeft\Salon\Vendor\WcOpsCore\Messaging\EmailText;
use LogicWeft\Salon\Vendor\WcOpsCore\Messaging\MergeFields;
use LogicWeft\Salon\Vendor\WcOpsCore\Messaging\Message;
use LogicWeft\Salon\Vendor\WcOpsCore\Messaging\MessageEvent;
use LogicWeft\Salon\Vendor\WcOpsCore\Messaging\MessagingDefinition;
use LogicWeft\Salon\Vendor\WcOpsCore\Messaging\Messenger;
use LogicWeft\Salon\Vendor\WcOpsCore\Messaging\Recipient;
use LogicWeft\Salon\Vendor\WcOpsCore\Messaging\Schema as MessagingSchema;
use LogicWeft\Salon\Vendor\WcOpsCore\Messaging\WpdbOptOuts;
use LogicWeft\Salon\Vendor\WcOpsCore\Messaging\WpdbSendLog;

/**
 * Plan B8, ADR-034. Confirmation, two reminders, reschedule and cancellation emails for appointments, plus the
 * walk-in "chair ready" (ADR-023) and "running late" (ADR-026) emails, all sent by the core's Messenger: after
 * the commit, through Action Scheduler, once per message key, reminders waiting out quiet hours. A message is
 * rebuilt from the appointment when it is sent, so a reminder for a moved or cancelled appointment is dropped.
 */
final class Notifications {

	public const PREFIX = 'logicweft_salon';

	public const CONFIRMED       = 'booking_confirmed';
	public const REMINDER_FIRST  = 'reminder_first';
	public const REMINDER_SECOND = 'reminder_second';
	public const RESCHEDULED     = 'booking_rescheduled';
	public const CANCELLED       = 'booking_cancelled';
	public const CHAIR_READY     = 'chair_ready';
	public const RUNNING_LATE    = 'running_late';

	/** Subject type of an add-on's message (Notifications::send_addon()). */
	public const ADDON = 'addon';

	/**
	 * The fields of the add-on message being sent now, by event and subject: they live only for that delivery, so
	 * a one-time code is never stored.
	 *
	 * @var array<string, array{client: int, fields: array<mixed>, key: string}>
	 */
	private static array $pending = array();

	/**
	 * Statuses a reminder still makes sense in.
	 */
	private const REMINDABLE = array( StatusMachine::CONFIRMED, StatusMachine::REMINDED );

	/**
	 * The messenger, once registered.
	 *
	 * @var Messenger|null
	 */
	private static ?Messenger $messenger = null;

	/**
	 * Hooks settings, the messenger and the status actions; called on `plugins_loaded` (core ADR-002 §2).
	 */
	public static function register(): void {
		// The definition translates its event labels: build it on init, not plugins_loaded (WordPress 6.7 notice).
		if ( did_action( 'init' ) ) {
			self::register_messenger();
		} else {
			add_action( 'init', array( self::class, 'register_messenger' ), 1 );
		}
		add_action( StatusMachine::action( StatusMachine::CONFIRMED ), array( self::class, 'on_booked' ), 10, 3 );
		add_action( StatusMachine::action( StatusMachine::REQUESTED ), array( self::class, 'on_booked' ), 10, 3 );
		add_action( StatusMachine::action( StatusMachine::RESCHEDULED ), array( self::class, 'on_moved_away' ) );
		add_action( StatusMachine::action( StatusMachine::CANCELLED ), array( self::class, 'on_cancelled' ) );
		add_action( 'logicweft_salon/queue/chair_ready', array( self::class, 'on_chair_ready' ) );
		add_action( 'logicweft_salon/notify/running_late', array( self::class, 'on_running_late' ) );
	}

	/**
	 * Registers the messenger's hooks and channels, and the locale switch around each delivery.
	 */
	public static function register_messenger(): void {
		self::messenger()->register();
		// The core's delivery runs at 10: switch to the booking's language around it (ADR-046).
		add_action( self::messenger()->hook(), array( self::class, 'enter_locale' ), 5, 3 );
		add_action( self::messenger()->hook(), array( self::class, 'leave_locale' ), 15 );
	}

	/**
	 * Locales entered by enter_locale(), one entry per delivery: true when it switched.
	 *
	 * @var bool[]
	 */
	private static array $switched = array();

	/**
	 * Before a delivery, switches to the language the client booked in.
	 *
	 * @param mixed $event        Event id.
	 * @param mixed $subject_type Subject type.
	 * @param mixed $subject_id   Subject id.
	 */
	public static function enter_locale( $event, $subject_type, $subject_id ): void {
		unset( $event );
		$order_id = 0;
		if ( 'appointment' === $subject_type ) {
			$appointment = ( new AppointmentRepository() )->find( (int) $subject_id );
			$order_id    = null === $appointment ? 0 : $appointment->order_id;
		} elseif ( 'queue' === $subject_type ) {
			$entry       = ( new QueueRepository() )->find( (int) $subject_id );
			$appointment = null === $entry || null === $entry['appointment_id'] ? null : ( new AppointmentRepository() )->find( (int) $entry['appointment_id'] );
			$order_id    = null === $appointment ? 0 : $appointment->order_id;
		}
		self::$switched[] = BookingLocale::switch_to( BookingLocale::of_order( $order_id ) );
	}

	/**
	 * After a delivery, restores the locale enter_locale() switched from.
	 */
	public static function leave_locale(): void {
		if ( true === array_pop( self::$switched ) ) {
			restore_previous_locale();
		}
	}

	/**
	 * The plugin's messenger.
	 */
	public static function messenger(): Messenger {
		if ( null === self::$messenger ) {
			self::$messenger = new Messenger( self::definition() );
		}
		return self::$messenger;
	}

	/**
	 * A new or confirmed appointment: the confirmation (or, for the new row of a reschedule, the reschedule
	 * email) and its reminders. Requested appointments get nothing until they are confirmed; walk-ins are at
	 * the desk.
	 *
	 * @param Appointment          $appointment Appointment.
	 * @param string               $from        Previous status.
	 * @param array<string, mixed> $context     Context.
	 */
	public static function on_booked( Appointment $appointment, string $from = '', array $context = array() ): void {
		if ( Appointment::SOURCE_WALK_IN === $appointment->source ) {
			return;
		}
		$moved = isset( $context['rescheduled_from'] );
		if ( $moved ) {
			self::send( self::RESCHEDULED, $appointment );
		} elseif ( StatusMachine::CONFIRMED === $appointment->status ) {
			self::send( self::CONFIRMED, $appointment );
		}
		if ( StatusMachine::CONFIRMED === $appointment->status ) {
			self::schedule_reminders( $appointment );
		}
	}

	/**
	 * The old row of a reschedule: its reminders are dropped (the new row has its own).
	 *
	 * @param Appointment $appointment Old row.
	 */
	public static function on_moved_away( Appointment $appointment ): void {
		self::messenger()->cancel( self::key_prefix( $appointment->id ) );
	}

	/**
	 * A cancellation: reminders dropped, cancellation sent.
	 *
	 * @param Appointment $appointment Appointment.
	 */
	public static function on_cancelled( Appointment $appointment ): void {
		self::messenger()->cancel( self::key_prefix( $appointment->id ) );
		self::send( self::CANCELLED, $appointment );
	}

	/**
	 * A walk-in's chair is ready.
	 *
	 * @param array<string, mixed> $entry Called queue entry.
	 */
	public static function on_chair_ready( array $entry ): void {
		$message = self::resolve( self::CHAIR_READY, 'queue', (int) ( $entry['id'] ?? 0 ), self::queue_ref( $entry ) );
		if ( null !== $message ) {
			self::messenger()->notify( $message );
		}
	}

	/**
	 * A stylist is running late.
	 *
	 * @param Appointment $appointment Appointment.
	 */
	public static function on_running_late( Appointment $appointment ): void {
		self::send( self::RUNNING_LATE, $appointment );
	}

	/**
	 * Sends an add-on's message to a client now, through the salon's channels and templates (an event from
	 * `logicweft_salon/notify/events`). The fields live only for this delivery: a one-time code is never stored.
	 * When the delivery is put off (quiet hours, for a reminder) or tried again, the message is rebuilt from
	 * `logicweft_salon/notify/fields`, or dropped. The once-only key is the event, the subject and `$key`: a second
	 * send with the same three is not delivered again.
	 *
	 * @since 1.2.0
	 *
	 * @param string               $event      An add-on event id.
	 * @param int                  $client_id  The client.
	 * @param int                  $subject_id The add-on's own id for what the message is about, e.g. a code's row.
	 * @param array<string, mixed> $fields     Merge field name => plain-text value (declared with
	 *                                         `logicweft_salon/notify/merge_fields`).
	 * @param string               $key        Extra once-only key, '' for none.
	 * @return bool Whether the message went out.
	 */
	public static function send_addon( string $event, int $client_id, int $subject_id, array $fields = array(), string $key = '' ): bool {
		$key = 1 === preg_match( '/^[A-Za-z0-9:_.-]{1,60}$/', $key ) ? $key : '';
		if ( ! isset( self::addon_events()[ $event ] ) || $client_id <= 0 || $subject_id <= 0 ) {
			return false;
		}
		$slot                   = $event . ':' . $subject_id;
		self::$pending[ $slot ] = array(
			'client' => $client_id,
			'fields' => $fields,
			'key'    => $key,
		);
		try {
			$message = self::resolve( $event, self::ADDON, $subject_id, 'client:' . $client_id );
			// Delivered now rather than queued: a queued job would have to rebuild the fields later.
			return null !== $message && Messenger::SENT === self::messenger()->deliver( ...$message->job_args() );
		} finally {
			unset( self::$pending[ $slot ] );
		}
	}

	/**
	 * Queues an appointment message for its client.
	 *
	 * @param string      $event       Event id.
	 * @param Appointment $appointment Appointment.
	 */
	private static function send( string $event, Appointment $appointment ): void {
		$message = self::resolve( $event, 'appointment', $appointment->id, self::appointment_ref( $appointment ) );
		if ( null !== $message ) {
			self::messenger()->notify( $message );
		}
	}

	/**
	 * Schedules the reminders still ahead (ADR-034).
	 *
	 * @param Appointment $appointment Appointment.
	 */
	private static function schedule_reminders( Appointment $appointment ): void {
		$ref = self::appointment_ref( $appointment );
		foreach ( ReminderPlan::times( $appointment->start_at->getTimestamp(), NotificationSettings::reminder_hours(), time() ) as $event => $at ) {
			$message = self::resolve( $event, 'appointment', $appointment->id, $ref );
			if ( null !== $message ) {
				self::messenger()->schedule( $message, $at );
			}
		}
	}

	/**
	 * Keys of an appointment's messages start with this.
	 *
	 * @param int $id Appointment id.
	 */
	public static function key_prefix( int $id ): string {
		return 'appointment:' . $id . ':';
	}

	/**
	 * The recipient ref of an appointment: its client, else its order's billing address.
	 *
	 * @param Appointment $appointment Appointment.
	 */
	private static function appointment_ref( Appointment $appointment ): string {
		return null === $appointment->client_id ? 'order:' . $appointment->order_id : 'client:' . $appointment->client_id;
	}

	/**
	 * The recipient ref of a queue entry.
	 *
	 * @param array<string, mixed> $entry Queue entry.
	 */
	private static function queue_ref( array $entry ): string {
		return 'client:' . (int) ( $entry['client_id'] ?? 0 );
	}

	/**
	 * The core's definition.
	 */
	private static function definition(): MessagingDefinition {
		global $wpdb;
		$tables = MessagingSchema::names( Schema::prefix( $wpdb->prefix ) );
		$events = self::events();
		return new MessagingDefinition(
			self::PREFIX,
			$events,
			static fn() => NotificationSettings::message_settings( LocationRepository::primary()->zone( wp_timezone() ) ),
			static function ( MergeFields $fields ): void {
				self::fields( $fields );
			},
			static function ( ChannelRegistry $channels ) use ( $events ): void {
				$channels->register( new EmailChannel( self::PREFIX, $events, self::messenger()->fields(), 'logicweft-salon/', null, static fn() => null ) );
				/**
				 * Fires when message channels are registered, so add-ons can add more (SMS and WhatsApp in
				 * LogicWeft Salon Pro).
				 *
				 * @since 1.0.0
				 *
				 * @param ChannelRegistry $channels Channels.
				 */
				do_action( 'logicweft_salon/messaging/channels', $channels );
			},
			static fn(): array => self::templates(),
			static fn( string $event, string $type, int $id, string $ref ): ?Message => self::resolve( $event, $type, $id, $ref ),
			new WpdbSendLog( $wpdb, $tables['log'] ),
			new WpdbOptOuts( $wpdb, $tables['optouts'] ),
			wp_salt( 'auth' )
		);
	}

	/**
	 * The events, with their WooCommerce email defaults.
	 *
	 * @return MessageEvent[]
	 */
	public static function events(): array {
		$email = array( EmailChannel::ID );
		return array_merge(
			array(
				new MessageEvent(
					self::CONFIRMED,
					__( 'Booking confirmed', 'logicweft-salon' ),
					Category::TRANSACTIONAL,
					$email,
					true,
					Recipient::CLIENT,
					new EmailText(
						__( 'LogicWeft Salon: booking confirmed', 'logicweft-salon' ),
						__( 'Sent to the client when an appointment is confirmed.', 'logicweft-salon' ),
						/* translators: placeholders are WooCommerce email placeholders; keep the braces. */
						__( 'Your {logicweft_salon_service} on {logicweft_salon_date} is booked', 'logicweft-salon' ),
						__( 'You are booked in', 'logicweft-salon' )
					)
				),
				new MessageEvent(
					self::REMINDER_FIRST,
					__( 'First reminder', 'logicweft-salon' ),
					Category::REMINDER,
					$email,
					true,
					Recipient::CLIENT,
					new EmailText(
						__( 'LogicWeft Salon: first reminder', 'logicweft-salon' ),
						__( 'Sent to the client before the appointment; the hours are a notification setting (24 by default).', 'logicweft-salon' ),
						/* translators: placeholders are WooCommerce email placeholders; keep the braces. */
						__( 'Reminder: {logicweft_salon_service} on {logicweft_salon_date} at {logicweft_salon_time}', 'logicweft-salon' ),
						__( 'See you soon', 'logicweft-salon' )
					)
				),
				new MessageEvent(
					self::REMINDER_SECOND,
					__( 'Second reminder', 'logicweft-salon' ),
					Category::REMINDER,
					$email,
					true,
					Recipient::CLIENT,
					new EmailText(
						__( 'LogicWeft Salon: second reminder', 'logicweft-salon' ),
						__( 'Sent to the client shortly before the appointment; the hours are a notification setting (2 by default).', 'logicweft-salon' ),
						/* translators: placeholders are WooCommerce email placeholders; keep the braces. */
						__( 'See you at {logicweft_salon_time} today', 'logicweft-salon' ),
						__( 'See you soon', 'logicweft-salon' )
					)
				),
				new MessageEvent(
					self::RESCHEDULED,
					__( 'Booking rescheduled', 'logicweft-salon' ),
					Category::TRANSACTIONAL,
					$email,
					true,
					Recipient::CLIENT,
					new EmailText(
						__( 'LogicWeft Salon: booking rescheduled', 'logicweft-salon' ),
						__( 'Sent to the client when an appointment moves to a new time or stylist.', 'logicweft-salon' ),
						/* translators: placeholders are WooCommerce email placeholders; keep the braces. */
						__( 'Your appointment moved to {logicweft_salon_date} at {logicweft_salon_time}', 'logicweft-salon' ),
						__( 'Your new time', 'logicweft-salon' )
					)
				),
				new MessageEvent(
					self::CANCELLED,
					__( 'Booking cancelled', 'logicweft-salon' ),
					Category::TRANSACTIONAL,
					$email,
					true,
					Recipient::CLIENT,
					new EmailText(
						__( 'LogicWeft Salon: booking cancelled', 'logicweft-salon' ),
						__( 'Sent to the client when an appointment is cancelled, by the client or by the salon.', 'logicweft-salon' ),
						/* translators: placeholders are WooCommerce email placeholders; keep the braces. */
						__( 'Your {logicweft_salon_service} on {logicweft_salon_date} is cancelled', 'logicweft-salon' ),
						__( 'Appointment cancelled', 'logicweft-salon' )
					)
				),
				new MessageEvent(
					self::CHAIR_READY,
					__( 'Chair ready (walk-in)', 'logicweft-salon' ),
					Category::TRANSACTIONAL,
					$email,
					true,
					Recipient::CLIENT,
					new EmailText(
						__( 'LogicWeft Salon: chair ready', 'logicweft-salon' ),
						__( 'Sent to a walk-in client when a stylist is free for them.', 'logicweft-salon' ),
						/* translators: placeholders are WooCommerce email placeholders; keep the braces. */
						__( 'Your chair is ready at {logicweft_salon_location}', 'logicweft-salon' ),
						__( 'Your chair is ready', 'logicweft-salon' )
					)
				),
				new MessageEvent(
					self::RUNNING_LATE,
					__( 'Running late', 'logicweft-salon' ),
					Category::TRANSACTIONAL,
					$email,
					true,
					Recipient::CLIENT,
					new EmailText(
						__( 'LogicWeft Salon: running late', 'logicweft-salon' ),
						__( 'Sent to the client when the front desk tells clients that their stylist is running late.', 'logicweft-salon' ),
						/* translators: placeholders are WooCommerce email placeholders; keep the braces. */
						__( 'We are running a little late at {logicweft_salon_location}', 'logicweft-salon' ),
						__( 'We are running late', 'logicweft-salon' )
					)
				),
			),
			array_map(
				static fn( array $event ): MessageEvent => new MessageEvent(
					$event['id'],
					$event['label'],
					'reminder' === $event['category'] ? Category::REMINDER : Category::TRANSACTIONAL,
					$email,
					true,
					Recipient::CLIENT,
					new EmailText(
					/* translators: %s: the message's name, e.g. "Package expiring". */
						sprintf( __( 'LogicWeft Salon: %s', 'logicweft-salon' ), $event['label'] ),
						$event['description'],
						'' !== $event['subject'] ? $event['subject'] : $event['label'],
						'' !== $event['heading'] ? $event['heading'] : $event['label']
					)
				),
				array_values( self::addon_events() )
			)
		);
	}

	/** The plugin's own event ids, which an add-on cannot replace. */
	private const OWN_EVENTS = array( self::CONFIRMED, self::REMINDER_FIRST, self::REMINDER_SECOND, self::RESCHEDULED, self::CANCELLED, self::CHAIR_READY, self::RUNNING_LATE );

	/**
	 * The events add-ons add, after the plugin's own.
	 *
	 * @return array<string, array{id: string, label: string, description: string, subject: string, heading: string, text: string, category: string}>
	 */
	public static function addon_events(): array {
		/**
		 * Filters the notification events add-ons add. Each is `{id, label, description, subject, heading, text,
		 * category}`: `id` a key of at most 32 characters, `text` the default message with `{field}` merge fields
		 * (the salon can edit it with the plugin's own), `subject` and `heading` the email's, and `category`
		 * `transactional` (the default) or `reminder` (kept out of quiet hours, and the client can opt out). The
		 * event is sent with Notifications::send_addon(); its own merge fields are declared with
		 * `logicweft_salon/notify/merge_fields`. The plugin's own events cannot be replaced.
		 *
		 * @since 1.2.0
		 *
		 * @param array<int, array<string, string>> $events Events.
		 */
		return ExtensionData::notify_events( apply_filters( 'logicweft_salon/notify/events', array() ), self::OWN_EVENTS );
	}

	/**
	 * Default message text by event and channel, with `{field}` merge fields.
	 *
	 * @return array<string, array<string, string>>
	 */
	public static function templates(): array {
		$details = __( 'When: {date} at {time}', 'logicweft-salon' ) . "\n" . __( 'Service: {service}', 'logicweft-salon' ) . "\n" . __( 'Stylist: {staff}', 'logicweft-salon' ) . "\n" . __( 'Where: {where}', 'logicweft-salon' );
		$manage  = __( 'Need to change or cancel? {manage_url}', 'logicweft-salon' );
		$texts   = array(
			self::CONFIRMED       => __( 'Hi {client_name}, thank you for booking with {location}.', 'logicweft-salon' ) . "\n\n" . $details . "\n\n{policy}\n\n" . $manage,
			self::REMINDER_FIRST  => __( 'Hi {client_name}, this is a reminder of your appointment.', 'logicweft-salon' ) . "\n\n" . $details . "\n\n{policy}\n\n" . $manage,
			self::REMINDER_SECOND => __( 'Hi {client_name}, we look forward to seeing you soon.', 'logicweft-salon' ) . "\n\n" . $details . "\n\n" . $manage,
			self::RESCHEDULED     => __( 'Hi {client_name}, your appointment has a new time.', 'logicweft-salon' ) . "\n\n" . $details . "\n\n" . $manage,
			self::CANCELLED       => __( 'Hi {client_name}, your {service} on {date} at {time} is cancelled. We hope to see you another time. {reason}', 'logicweft-salon' ),
			self::CHAIR_READY     => __( 'Hi {client_name}, {staff} is ready for you now. Please come to the front desk.', 'logicweft-salon' ),
			self::RUNNING_LATE    => __( 'Hi {client_name}, we are running about {minutes_late} minutes late. Your {time} appointment will start a little later. Sorry for the wait.', 'logicweft-salon' ),
		);
		foreach ( self::addon_events() as $id => $event ) {
			$texts[ $id ] = $event['text'];
		}
		return array_map( static fn( string $text ): array => array( EmailChannel::ID => $text ), $texts );
	}

	/**
	 * Registers the merge fields over the message context.
	 *
	 * @param MergeFields $fields Fields.
	 */
	public static function fields( MergeFields $fields ): void {
		$samples  = array(
			'client_name'  => __( 'Priya', 'logicweft-salon' ),
			'service'      => __( 'Haircut and blow-dry', 'logicweft-salon' ),
			'staff'        => __( 'Asha', 'logicweft-salon' ),
			'date'         => wp_date( (string) get_option( 'date_format', 'F j, Y' ) ),
			'time'         => wp_date( (string) get_option( 'time_format', 'g:i a' ) ),
			'location'     => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'address'      => '',
			'where'        => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'manage_url'   => home_url( '/' ),
			'policy'       => '',
			'minutes_late' => '15',
			/* translators: %s: an example of why a salon declined a booking. */
			'reason'       => sprintf( __( 'Reason: %s', 'logicweft-salon' ), __( 'The stylist is away that day.', 'logicweft-salon' ) ),
		);
		$samples += self::extra_fields( null, array_keys( $samples ) );
		foreach ( $samples as $name => $sample ) {
			$fields->register( $name, static fn( Message $message ): string => (string) ( $message->context[ $name ] ?? '' ), (string) $sample );
		}
	}

	/** The plugin's own merge field names, which an add-on cannot replace. */
	private const OWN_FIELDS = array( 'client_name', 'service', 'staff', 'date', 'time', 'location', 'address', 'where', 'manage_url', 'policy', 'minutes_late', 'day', 'reason' );

	/**
	 * Merge fields an add-on adds: with no appointment, a sample value per name (for the template editor and
	 * test sends); with one, its values.
	 *
	 * @param Appointment|null $appointment The appointment, or null for samples.
	 * @param string[]         $reserved    Names already taken.
	 * @return array<string, string>
	 */
	private static function extra_fields( ?Appointment $appointment, array $reserved ): array {
		/**
		 * Filters extra notification merge fields: name => plain-text value, used in templates as `{name}`. With a
		 * null appointment, return a sample value for each name (the template editor and test sends); with an
		 * appointment, its values. Names the plugin already has are ignored.
		 *
		 * @since 1.1.0
		 *
		 * @param array<string, string> $fields      Name => value.
		 * @param Appointment|null      $appointment The appointment, or null for samples.
		 */
		return ExtensionData::merge_fields( apply_filters( 'logicweft_salon/notify/merge_fields', array(), $appointment ), array_merge( self::OWN_FIELDS, $reserved ) );
	}

	/**
	 * Rebuilds a message from its references, or null when it should no longer go out.
	 *
	 * @param string $event Event id.
	 * @param string $type  Subject type.
	 * @param int    $id    Subject id.
	 * @param string $ref   Recipient ref.
	 */
	public static function resolve( string $event, string $type, int $id, string $ref ): ?Message {
		if ( 'queue' === $type ) {
			return self::resolve_queue( $event, $id, $ref );
		}
		if ( self::ADDON === $type ) {
			return self::resolve_addon( $event, $id, $ref );
		}
		$appointment = 'appointment' === $type ? ( new AppointmentRepository() )->find( $id ) : null;
		if ( null === $appointment ) {
			return null;
		}
		$context = self::context( $appointment );
		$key     = self::key_prefix( $appointment->id ) . $event;
		switch ( $event ) {
			case self::CONFIRMED:
			case self::RESCHEDULED:
				if ( in_array( $appointment->status, array( StatusMachine::CANCELLED, StatusMachine::RESCHEDULED ), true ) ) {
					return null;
				}
				break;
			case self::CANCELLED:
				if ( StatusMachine::CANCELLED !== $appointment->status ) {
					return null;
				}
				break;
			case self::REMINDER_FIRST:
			case self::REMINDER_SECOND:
				if ( ! in_array( $appointment->status, self::REMINDABLE, true ) || $appointment->start_at->getTimestamp() <= time() ) {
					return null;
				}
				// The start is in the key: a reminder queued for an old time is stale (core ADR-002 §4).
				$key .= ':' . $appointment->start_at->getTimestamp();
				break;
			case self::RUNNING_LATE:
				$window = null === $appointment->staff_id ? null : BusyControls::late_window( $appointment->staff_id, $context['day'] );
				if ( null === $window || ! in_array( $appointment->status, self::REMINDABLE, true ) ) {
					return null;
				}
				$context['minutes_late'] = (string) intdiv( $window[1] - $window[0], 60 );
				$key                    .= ':' . $window[0] . ':' . $context['minutes_late'];
				break;
			default:
				return null;
		}
		$recipient = self::recipient( $ref, $appointment );
		if ( null === $recipient ) {
			return null;
		}
		$context['client_name'] = self::first_name( $recipient->name );
		unset( $context['day'] );
		return new Message( $event, $recipient, 'appointment', $appointment->id, $key, $context );
	}

	/**
	 * Rebuilds a "chair ready" message.
	 *
	 * @param string $event Event id.
	 * @param int    $id    Queue entry id.
	 * @param string $ref   Recipient ref.
	 */
	private static function resolve_queue( string $event, int $id, string $ref ): ?Message {
		$entry = self::CHAIR_READY === $event ? ( new QueueRepository() )->find( $id ) : null;
		if ( null === $entry || QueueRules::CALLED !== $entry['status'] || null === $entry['appointment_id'] ) {
			return null;
		}
		$appointment = ( new AppointmentRepository() )->find( $entry['appointment_id'] );
		$recipient   = null === $appointment ? null : self::recipient( $ref, $appointment );
		if ( null === $appointment || null === $recipient ) {
			return null;
		}
		$context                = self::context( $appointment );
		$context['client_name'] = self::first_name( '' === $recipient->name ? $entry['name'] : $recipient->name );
		unset( $context['day'] );
		return new Message( $event, $recipient, 'queue', $id, 'queue:' . $id . ':' . $event, $context );
	}

	/**
	 * Rebuilds an add-on's message: from the fields it is being sent with now, or, for a delivery that was put off
	 * (quiet hours) or is tried again, from `logicweft_salon/notify/fields`. Without them it no longer goes out.
	 *
	 * @param string $event Event id.
	 * @param int    $id    The add-on's subject id.
	 * @param string $ref   Recipient ref, `client:<id>`.
	 */
	private static function resolve_addon( string $event, int $id, string $ref ): ?Message {
		[ $kind, $client_id ] = array_pad( explode( ':', $ref, 2 ), 2, '' );
		$client               = 'client' === $kind && (int) $client_id > 0 && isset( self::addon_events()[ $event ] ) ? ( new ClientRepository() )->find( (int) $client_id ) : null;
		if ( null === $client ) {
			return null;
		}
		$pending = self::$pending[ $event . ':' . $id ] ?? null;
		if ( null !== $pending && $pending['client'] === $client->id ) {
			$fields = $pending['fields'];
			$key    = $pending['key'];
		} else {
			/**
			 * Filters the merge fields of an add-on message whose delivery was put off or is tried again: return
			 * `{fields, key}` as it was sent (Notifications::send_addon()), or null when it should no longer go
			 * out (a one-time code, which is never stored, is never rebuilt).
			 *
			 * @since 1.2.0
			 *
			 * @param array<string, mixed>|null $message    Null by default.
			 * @param string                    $event      The event id.
			 * @param int                       $subject_id The add-on's subject id.
			 * @param int                       $client_id  The client.
			 */
			$rebuilt = apply_filters( 'logicweft_salon/notify/fields', null, $event, $id, $client->id );
			if ( ! is_array( $rebuilt ) || ! is_array( $rebuilt['fields'] ?? null ) ) {
				return null;
			}
			$fields = $rebuilt['fields'];
			$key    = is_string( $rebuilt['key'] ?? null ) && 1 === preg_match( '/^[A-Za-z0-9:_.-]{1,60}$/', $rebuilt['key'] ) ? $rebuilt['key'] : '';
		}
		$location  = LocationRepository::primary();
		$context   = array(
			'client_name' => self::first_name( $client->name ),
			'location'    => wp_specialchars_decode( $location->name, ENT_QUOTES ),
			'address'     => $location->address,
			'where'       => implode( ', ', array_filter( array( wp_specialchars_decode( $location->name, ENT_QUOTES ), $location->address ) ) ),
		);
		$context  += ExtensionData::merge_fields( $fields, array_merge( self::OWN_FIELDS, array_keys( $context ) ) );
		$recipient = new Recipient( $ref, Recipient::CLIENT, $client->name, $client->email, $client->phone, '', $client->customer_id );
		return new Message( $event, $recipient, self::ADDON, $id, 'addon:' . $id . ':' . $event . ( '' === $key ? '' : ':' . $key ), $context );
	}

	/**
	 * Who gets an appointment's messages.
	 *
	 * @param string      $ref         Recipient ref.
	 * @param Appointment $appointment Appointment.
	 */
	private static function recipient( string $ref, Appointment $appointment ): ?Recipient {
		[ $kind, $id ] = array_pad( explode( ':', $ref, 2 ), 2, '' );
		if ( 'client' === $kind ) {
			$client = (int) $id > 0 && (int) $id === $appointment->client_id ? ( new ClientRepository() )->find( (int) $id ) : null;
			if ( null === $client ) {
				return null;
			}
			$email = $client->email;
			if ( '' === $email ) {
				$order = wc_get_order( $appointment->order_id );
				$email = $order instanceof WC_Order ? $order->get_billing_email() : '';
			}
			return new Recipient( $ref, Recipient::CLIENT, $client->name, $email, $client->phone, '', $client->customer_id );
		}
		if ( 'order' === $kind && (int) $id === $appointment->order_id ) {
			$order = wc_get_order( $appointment->order_id );
			if ( ! $order instanceof WC_Order ) {
				return null;
			}
			$user = $order->get_customer_id();
			return new Recipient( $ref, Recipient::CLIENT, $order->get_billing_first_name(), $order->get_billing_email(), $order->get_billing_phone(), '', $user > 0 ? $user : null );
		}
		return null;
	}

	/**
	 * Merge values of an appointment, in its location's time zone; `day` is the local "Y-m-d".
	 *
	 * @param Appointment $appointment Appointment.
	 * @return array<string, string>
	 */
	private static function context( Appointment $appointment ): array {
		$location = LocationRepository::find( $appointment->location_id ) ?? LocationRepository::primary();
		$zone     = $location->zone( wp_timezone() );
		$start    = $appointment->start_at->getTimestamp();
		$services = array();
		foreach ( $appointment->items as $item ) {
			$product = wc_get_product( $item->product_id );
			if ( $product && ProductTypes::ADDON !== $product->get_type() ) {
				$services[] = wp_specialchars_decode( $product->get_name(), ENT_QUOTES );
			}
		}
		$staff  = null === $appointment->staff_id ? null : ( new StaffRepository() )->find( $appointment->staff_id );
		$order  = wc_get_order( $appointment->order_id );
		$reason = StatusMachine::CANCELLED === $appointment->status ? AppointmentRepository::reason( $appointment ) : '';
		return array(
			'service'    => implode( ', ', array_unique( $services ) ),
			'staff'      => null === $staff ? __( 'your stylist', 'logicweft-salon' ) : $staff->display_name,
			'date'       => (string) wp_date( (string) get_option( 'date_format', 'F j, Y' ), $start, $zone ),
			'time'       => (string) wp_date( (string) get_option( 'time_format', 'g:i a' ), $start, $zone ),
			'location'   => wp_specialchars_decode( $location->name, ENT_QUOTES ),
			'address'    => $location->address,
			'where'      => implode( ', ', array_filter( array( wp_specialchars_decode( $location->name, ENT_QUOTES ), $location->address ) ) ),
			'manage_url' => $order instanceof WC_Order ? ManageLink::url( $order ) : '',
			'policy'     => trim( (string) Settings::get( Settings::BOOKING_POLICY_TEXT ) ),
			'day'        => $appointment->start_at->setTimezone( $zone )->format( 'Y-m-d' ),
			// The salon's reason for a decline or cancellation, when it gave one (ADR-071).
			/* translators: %s: why the salon declined or cancelled. */
			'reason'     => '' === $reason ? '' : sprintf( __( 'Reason: %s', 'logicweft-salon' ), $reason ),
		) + self::extra_fields( $appointment, array() );
	}

	/**
	 * The first word of a name, for a greeting.
	 *
	 * @param string $name Name.
	 */
	private static function first_name( string $name ): string {
		$first = strtok( trim( $name ), ' ' );
		return false === $first ? __( 'there', 'logicweft-salon' ) : $first;
	}
}
