<?php
/**
 * Sends a plugin's messages.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Messaging;

use Closure;

/**
 * ADR-002 §4. `notify()` hands a message to Action Scheduler as references only (or sends it inline);
 * `deliver()` rebuilds it, checks it is still wanted, waits out quiet hours, and walks the event's channels
 * in order: skipping those that are missing, unavailable, cannot reach the recipient or are opted out of,
 * sending once, retrying a temporary failure up to three times, falling through on a permanent one, and
 * logging every step.
 */
final class Messenger {

	public const MAX_ATTEMPTS = 3;

	/**
	 * Seconds before each retry on the same channel.
	 */
	public const BACKOFF = array( 60, 300, 900 );

	/**
	 * Outcomes of deliver(), for callers and tests.
	 */
	public const SENT     = 'sent';
	public const RETRY    = 'retry';
	public const DEFERRED = 'deferred';
	public const SKIPPED  = 'skipped';
	public const FAILED   = 'failed';

	/**
	 * Channels, built on first use.
	 *
	 * @var ChannelRegistry|null
	 */
	private ?ChannelRegistry $channels = null;

	/**
	 * Merge fields, built on first use.
	 *
	 * @var MergeFields|null
	 */
	private ?MergeFields $fields = null;

	/**
	 * Creates the messenger.
	 *
	 * @param MessagingDefinition $definition What the plugin provides.
	 * @param Closure(): int|null $clock      Current Unix time; time() by default.
	 */
	public function __construct(
		private readonly MessagingDefinition $definition,
		private readonly ?Closure $clock = null,
	) {
	}

	/**
	 * Action Scheduler hook that delivers one message, e.g. "logicweft_salon_deliver_message".
	 */
	public function hook(): string {
		return $this->definition->prefix . '_deliver_message';
	}

	/**
	 * Daily hook that prunes the send log.
	 */
	public function prune_hook(): string {
		return $this->definition->prefix . '_prune_messages';
	}

	/**
	 * Action Scheduler group, e.g. "logicweft-salon-messages".
	 */
	public function group(): string {
		return str_replace( '_', '-', $this->definition->prefix ) . '-messages';
	}

	/**
	 * Hooks delivery and pruning, and the channels' own hooks. Call it on `plugins_loaded`: every plugin file
	 * (an add-on's channel callback included) has loaded by then, and WooCommerce reads its email list only
	 * once, when something first builds its mailer, which can happen before `init`.
	 */
	public function register(): void {
		add_action( $this->hook(), array( $this, 'run' ), 10, 5 );
		add_action( $this->prune_hook(), array( $this, 'run_prune' ) );
		add_action( 'init', array( $this, 'boot' ), 5 );
		foreach ( $this->channels()->all() as $channel ) {
			if ( $channel instanceof HookedChannel ) {
				$channel->register();
			}
		}
	}

	/**
	 * Schedules the daily prune once Action Scheduler is ready.
	 */
	public function boot(): void {
		if ( function_exists( 'as_has_scheduled_action' ) && function_exists( 'as_schedule_recurring_action' ) && ! as_has_scheduled_action( $this->prune_hook(), null, $this->group() ) ) {
			as_schedule_recurring_action( $this->now() + HOUR_IN_SECONDS, DAY_IN_SECONDS, $this->prune_hook(), array(), $this->group() );
		}
	}

	/**
	 * The channels.
	 */
	public function channels(): ChannelRegistry {
		if ( null === $this->channels ) {
			$this->channels = new ChannelRegistry();
			( $this->definition->channels )( $this->channels );
		}
		return $this->channels;
	}

	/**
	 * The merge fields.
	 */
	public function fields(): MergeFields {
		if ( null === $this->fields ) {
			$this->fields = new MergeFields();
			( $this->definition->merge_fields )( $this->fields );
		}
		return $this->fields;
	}

	/**
	 * Sends a message after the caller's write committed: through Action Scheduler, or inline when the
	 * settings say so or Action Scheduler is missing.
	 *
	 * @param Message $message Message.
	 * @return bool False when the event is unknown or off.
	 */
	public function notify( Message $message ): bool {
		$event = $this->definition->events[ $message->event ] ?? null;
		if ( null === $event || ! $this->settings()->is_on( $event ) ) {
			return false;
		}
		if ( $this->settings()->inline || ! function_exists( 'as_enqueue_async_action' ) ) {
			$this->deliver( ...$message->job_args() );
			return true;
		}
		as_enqueue_async_action( $this->hook(), $message->job_args(), $this->group() );
		return true;
	}

	/**
	 * Schedules a message for later (a reminder). The plugin computes the time.
	 *
	 * @param Message $message Message.
	 * @param int     $at      Unix time.
	 * @return bool False when the event is unknown or off, or Action Scheduler is missing.
	 */
	public function schedule( Message $message, int $at ): bool {
		$event = $this->definition->events[ $message->event ] ?? null;
		if ( null === $event || ! $this->settings()->is_on( $event ) || ! function_exists( 'as_schedule_single_action' ) ) {
			return false;
		}
		as_schedule_single_action( $at, $this->hook(), $message->job_args(), $this->group() );
		return true;
	}

	/**
	 * Unschedules pending messages whose key starts with a prefix, e.g. "appointment:42:".
	 *
	 * @param string $key_prefix Key prefix.
	 * @return int Messages unscheduled.
	 */
	public function cancel( string $key_prefix ): int {
		if ( '' === $key_prefix || ! function_exists( 'as_get_scheduled_actions' ) || ! function_exists( 'as_unschedule_action' ) ) {
			return 0;
		}
		$actions = as_get_scheduled_actions(
			array(
				'hook'     => $this->hook(),
				'group'    => $this->group(),
				'status'   => 'pending',
				'search'   => $key_prefix,
				'per_page' => -1,
			)
		);
		$count   = 0;
		foreach ( (array) $actions as $action ) {
			if ( ! is_object( $action ) || ! method_exists( $action, 'get_args' ) ) {
				continue;
			}
			$args = (array) $action->get_args();
			if ( str_starts_with( (string) ( $args[4] ?? '' ), $key_prefix ) ) {
				as_unschedule_action( $this->hook(), $args, $this->group() );
				++$count;
			}
		}
		return $count;
	}

	/**
	 * The Action Scheduler callback.
	 *
	 * @param mixed $event        Event id.
	 * @param mixed $subject_type Subject type.
	 * @param mixed $subject_id   Subject id.
	 * @param mixed $ref          Recipient ref.
	 * @param mixed $key          Message key.
	 */
	public function run( $event, $subject_type, $subject_id, $ref, $key ): void {
		$this->deliver( (string) $event, (string) $subject_type, (int) $subject_id, (string) $ref, (string) $key );
	}

	/**
	 * Delivers one message on its first channel that works.
	 *
	 * @param string $event        Event id.
	 * @param string $subject_type Subject type.
	 * @param int    $subject_id   Subject id.
	 * @param string $ref          Recipient ref.
	 * @param string $key          Message key it was queued with.
	 * @return string SENT, RETRY, DEFERRED, SKIPPED or FAILED.
	 */
	public function deliver( string $event, string $subject_type, int $subject_id, string $ref, string $key ): string {
		$args    = array( $event, $subject_type, $subject_id, $ref, $key );
		$message = ( $this->definition->resolve )( $event, $subject_type, $subject_id, $ref );
		$type    = $this->definition->events[ $event ] ?? null;
		if ( null === $message || null === $type ) {
			$this->skip_whole( $key . '#' . $ref, $event, $subject_type, $subject_id, '', 'gone' );
			return self::SKIPPED;
		}
		if ( $message->key !== $key ) {
			$this->skip_whole( $key . '#' . $ref, $event, $subject_type, $subject_id, $message->recipient->kind, 'stale' );
			return self::SKIPPED;
		}
		$log = $this->definition->log;
		if ( $log->sent( $message->dedupe_key() ) ) {
			return self::SKIPPED;
		}
		$settings = $this->settings();
		if ( ! $settings->is_on( $type ) ) {
			$this->skip_whole( $message->dedupe_key(), $event, $subject_type, $subject_id, $message->recipient->kind, 'off' );
			return self::SKIPPED;
		}
		if ( Category::TRANSACTIONAL !== $type->category && function_exists( 'as_schedule_single_action' ) ) {
			$until = QuietHours::until( $this->now(), $settings->quiet_start, $settings->quiet_end, $settings->timezone );
			if ( null !== $until ) {
				as_schedule_single_action( $until, $this->hook(), $args, $this->group() );
				return self::DEFERRED;
			}
		}

		$templates = new TextTemplates( ( $this->definition->templates )(), $settings->templates );
		$failed    = false;
		foreach ( $settings->channels( $type ) as $channel_id ) {
			$before = $log->find( $message->dedupe_key(), $channel_id );
			if ( null !== $before && in_array( $before['status'], array( LogEntry::FAILED, LogEntry::SKIPPED ), true ) ) {
				$failed = $failed || LogEntry::FAILED === $before['status'];
				continue;
			}
			$channel = $this->channels()->get( $channel_id );
			$reason  = $this->unusable( $channel, $message, $type );
			if ( null !== $reason || null === $channel ) {
				$this->log( $message, $channel_id, $channel, LogEntry::SKIPPED, $reason ?? 'unregistered' );
				continue;
			}

			$attempts = ( $before['attempts'] ?? 0 ) + 1;
			$result   = $channel->send( $message, $this->fields(), $templates );
			if ( SendResult::SENT === $result->status ) {
				$this->log( $message, $channel_id, $channel, LogEntry::SENT, '', $result->provider_ref, $attempts );
				return self::SENT;
			}
			if ( SendResult::TEMPORARY === $result->status && $attempts < self::MAX_ATTEMPTS && function_exists( 'as_schedule_single_action' ) ) {
				$this->log( $message, $channel_id, $channel, LogEntry::RETRY, $result->reason, '', $attempts );
				as_schedule_single_action( $this->now() + self::BACKOFF[ $attempts - 1 ], $this->hook(), $args, $this->group() );
				return self::RETRY;
			}
			$this->log( $message, $channel_id, $channel, LogEntry::FAILED, SendResult::TEMPORARY === $result->status ? 'exhausted:' . $result->reason : $result->reason, '', $attempts );
			$failed = true;
		}

		$this->skip_whole( $message->dedupe_key(), $event, $subject_type, $subject_id, $message->recipient->kind, $failed ? 'all_failed' : 'no_channel' );
		return $failed ? self::FAILED : self::SKIPPED;
	}

	/**
	 * Sends a sample of an event on one channel (settings test send): merge fields use their samples; no
	 * quiet hours, opt-out or log.
	 *
	 * @param string    $event   Event id.
	 * @param string    $channel Channel id.
	 * @param Recipient $to      Who gets the sample.
	 */
	public function test( string $event, string $channel, Recipient $to ): SendResult {
		$type     = $this->definition->events[ $event ] ?? null;
		$instance = $this->channels()->get( $channel );
		if ( null === $type || null === $instance || ! in_array( $channel, $type->channels, true ) ) {
			return SendResult::permanent( 'unknown' );
		}
		if ( ! $instance->available() || null === $to->address( $instance->address_kind() ) ) {
			return SendResult::permanent( 'unreachable' );
		}
		$message = new Message( $event, $to, Message::TEST_SUBJECT, 0, 'test:' . $this->now() );
		return $instance->send( $message, $this->fields(), new TextTemplates( ( $this->definition->templates )(), $this->settings()->templates ) );
	}

	/**
	 * The daily prune action.
	 */
	public function run_prune(): void {
		$this->prune();
	}

	/**
	 * Deletes log rows older than the retention setting.
	 *
	 * @return int Rows deleted.
	 */
	public function prune(): int {
		return $this->definition->log->prune( $this->now() - max( 1, $this->settings()->retention_days ) * DAY_IN_SECONDS );
	}

	/**
	 * Deletes an address's log rows and opt-outs (for the plugin's privacy eraser).
	 *
	 * @param string $address Email or phone.
	 * @return int Rows deleted.
	 */
	public function erase_for( string $address ): int {
		$normalised = Address::any( $address );
		if ( null === $normalised ) {
			return 0;
		}
		$hash = Address::hash( $normalised, $this->definition->salt );
		return $this->definition->log->erase( $hash ) + $this->definition->optouts->erase( $hash );
	}

	/**
	 * Opts an address out of a category on a channel (from an unsubscribe link, staff, or an add-on's
	 * provider stop with Category::ALL).
	 *
	 * @param string $channel  Channel id.
	 * @param string $address  Email or phone.
	 * @param string $category Category or Category::ALL.
	 * @param string $source   Where it came from.
	 * @return bool False for an address that is not one.
	 */
	public function opt_out( string $channel, string $address, string $category, string $source ): bool {
		$normalised = Address::any( $address );
		if ( null === $normalised ) {
			return false;
		}
		$this->definition->optouts->add( $channel, Address::hash( $normalised, $this->definition->salt ), $category, $source, $this->now() );
		return true;
	}

	/**
	 * Why a channel cannot take this message, or null when it can.
	 *
	 * @param Channel|null $channel Channel.
	 * @param Message      $message Message.
	 * @param MessageEvent $type    Its event.
	 */
	private function unusable( ?Channel $channel, Message $message, MessageEvent $type ): ?string {
		if ( null === $channel ) {
			return 'unregistered';
		}
		if ( ! $channel->available() ) {
			return 'unavailable';
		}
		$address = $message->recipient->address( $channel->address_kind() );
		if ( null === $address ) {
			return 'unreachable';
		}
		if ( $this->definition->optouts->blocks( $channel->id(), Address::hash( $address, $this->definition->salt ), $type->category ) ) {
			return 'opted_out';
		}
		return null;
	}

	/**
	 * Logs a message on a channel.
	 *
	 * @param Message      $message      Message.
	 * @param string       $channel_id   Channel id.
	 * @param Channel|null $channel      Channel, for the address kind.
	 * @param string       $status       LogEntry status.
	 * @param string       $reason       Short code.
	 * @param string       $provider_ref Provider message id.
	 * @param int          $attempts     Attempts on the channel.
	 */
	private function log( Message $message, string $channel_id, ?Channel $channel, string $status, string $reason, string $provider_ref = '', int $attempts = 0 ): void {
		$address = null === $channel ? null : $message->recipient->address( $channel->address_kind() );
		$this->definition->log->record(
			new LogEntry(
				$message->dedupe_key(),
				$message->event,
				$channel_id,
				$message->subject_type,
				$message->subject_id,
				$message->recipient->kind,
				null === $address ? '' : Address::hash( $address, $this->definition->salt ),
				null === $address ? '' : Address::hint( $address ),
				$status,
				$reason,
				$provider_ref,
				$attempts
			),
			$this->now()
		);
	}

	/**
	 * Logs a skip of the whole message.
	 *
	 * @param string $msg_key        Once-only key.
	 * @param string $event          Event id.
	 * @param string $subject_type   Subject type.
	 * @param int    $subject_id     Subject id.
	 * @param string $recipient_kind Recipient kind, '' when unknown.
	 * @param string $reason         Short code.
	 */
	private function skip_whole( string $msg_key, string $event, string $subject_type, int $subject_id, string $recipient_kind, string $reason ): void {
		$this->definition->log->record(
			new LogEntry( $msg_key, $event, LogEntry::NO_CHANNEL, $subject_type, $subject_id, $recipient_kind, '', '', LogEntry::SKIPPED, $reason ),
			$this->now()
		);
	}

	/**
	 * The owner's settings, read each time (they can change while a worker runs).
	 */
	private function settings(): MessageSettings {
		return ( $this->definition->settings )();
	}

	/**
	 * Current Unix time.
	 */
	private function now(): int {
		return null === $this->clock ? time() : ( $this->clock )();
	}
}
