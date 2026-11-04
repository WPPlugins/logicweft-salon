<?php
/**
 * Messages by email, through WooCommerce.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Messaging\Email;

use Closure;
use WC_Order;
use LogicWeft\Salon\Vendor\WcOpsCore\Messaging\Address;
use LogicWeft\Salon\Vendor\WcOpsCore\Messaging\HookedChannel;
use LogicWeft\Salon\Vendor\WcOpsCore\Messaging\MergeFields;
use LogicWeft\Salon\Vendor\WcOpsCore\Messaging\Message;
use LogicWeft\Salon\Vendor\WcOpsCore\Messaging\MessageEvent;
use LogicWeft\Salon\Vendor\WcOpsCore\Messaging\Recipient;
use LogicWeft\Salon\Vendor\WcOpsCore\Messaging\SendResult;
use LogicWeft\Salon\Vendor\WcOpsCore\Messaging\TextTemplates;

/**
 * Free's only channel (core ADR-002 §6): one WooCommerce email per email event, registered on
 * `woocommerce_email_classes` and keyed `WC_Email_{Prefix}_{Event}` as Plattivo's ADR-062 does (WooCommerce
 * builds the settings section from the key). A plugin template `emails/{prefix}-{event}.php` replaces the
 * core's generic one for that event.
 */
final class EmailChannel implements HookedChannel {

	public const ID = 'email';

	/**
	 * Emails by id, built when WooCommerce asks.
	 *
	 * @var array<string, CoreEmail>|null
	 */
	private ?array $emails = null;

	/**
	 * Creates the channel.
	 *
	 * @param string                           $prefix               Plugin prefix (email ids, placeholders).
	 * @param array<string, MessageEvent>      $events               The plugin's events by id.
	 * @param MergeFields                      $fields               Merge fields (placeholder names).
	 * @param string                           $theme_dir            Theme override folder, e.g. "logicweft-salon/".
	 * @param string|null                      $plugin_templates     The plugin's templates directory (trailing slash), for per-event templates.
	 * @param Closure(Message): ?WC_Order|null $order_for        The order a message is about; by default an "order" subject's.
	 */
	public function __construct(
		private readonly string $prefix,
		private readonly array $events,
		private readonly MergeFields $fields,
		private readonly string $theme_dir,
		private readonly ?string $plugin_templates = null,
		private readonly ?Closure $order_for = null,
	) {
	}

	/**
	 * Channel id.
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * Sends to emails.
	 */
	public function address_kind(): string {
		return Address::EMAIL;
	}

	/**
	 * Available while WooCommerce is.
	 */
	public function available(): bool {
		return function_exists( 'WC' );
	}

	/**
	 * Adds the emails to WooCommerce's list.
	 */
	public function register(): void {
		add_filter( 'woocommerce_email_classes', array( $this, 'classes' ) );
	}

	/**
	 * WooCommerce's emails plus this plugin's.
	 *
	 * @param mixed $classes Email objects by key.
	 * @return array<string, mixed>
	 */
	public function classes( $classes ): array {
		$classes = is_array( $classes ) ? $classes : array();
		foreach ( $this->emails() as $id => $email ) {
			$classes[ 'WC_Email_' . str_replace( ' ', '_', ucwords( str_replace( '_', ' ', $id ) ) ) ] = $email;
		}
		return $classes;
	}

	/**
	 * Email id of an event, e.g. "logicweft_salon_booking_confirmed".
	 *
	 * @param string $event Event id.
	 */
	public function email_id( string $event ): string {
		return $this->prefix . '_' . $event;
	}

	/**
	 * Sends one message.
	 *
	 * @param Message       $message   Message.
	 * @param MergeFields   $fields    Merge fields.
	 * @param TextTemplates $templates Text templates (the email's body).
	 */
	public function send( Message $message, MergeFields $fields, TextTemplates $templates ): SendResult {
		if ( ! function_exists( 'WC' ) || null === $message->recipient->email ) {
			return SendResult::permanent( 'unavailable' );
		}
		WC()->mailer(); // Loads WooCommerce's emails, which builds ours through classes().
		$email = $this->emails()[ $this->email_id( $message->event ) ] ?? null;
		if ( null === $email ) {
			return SendResult::permanent( 'no_email' );
		}

		$body = TextTemplates::render( $templates->text( $message->event, self::ID ) ?? '', $fields->values( $message ) );
		$sent = $email->send_message( $message->recipient->email, $fields->placeholders( $this->prefix, $message ), $body, $this->order( $message ) );
		if ( null === $sent ) {
			return SendResult::permanent( 'disabled' );
		}
		return $sent ? SendResult::sent() : SendResult::temporary( 'mail_failed' );
	}

	/**
	 * The emails by id.
	 *
	 * @return array<string, CoreEmail>
	 */
	public function emails(): array {
		if ( null === $this->emails ) {
			$this->emails = array();
			$core         = dirname( __DIR__, 3 ) . '/templates/';
			$tokens       = array_map( fn( string $name ): string => '{' . $this->prefix . '_' . $name . '}', $this->fields->names() );
			foreach ( $this->events as $event ) {
				if ( null === $event->email || ! in_array( self::ID, $event->channels, true ) ) {
					continue;
				}
				$own  = 'emails/' . str_replace( '_', '-', $this->prefix . '-' . $event->id ) . '.php';
				$base = null !== $this->plugin_templates && is_readable( $this->plugin_templates . $own ) ? $this->plugin_templates : $core;
				$html = $base === $core ? 'emails/wc-ops-core-message.php' : $own;

				$id                  = $this->email_id( $event->id );
				$this->emails[ $id ] = new CoreEmail(
					$id,
					$event->email,
					Recipient::CLIENT === $event->audience,
					$base,
					$html,
					str_replace( 'emails/', 'emails/plain/', $html ),
					$this->theme_dir,
					$tokens
				);
			}
		}
		return $this->emails;
	}

	/**
	 * The order a message is about, if any.
	 *
	 * @param Message $message Message.
	 */
	private function order( Message $message ): ?WC_Order {
		if ( null !== $this->order_for ) {
			return ( $this->order_for )( $message );
		}
		if ( 'order' !== $message->subject_type || ! function_exists( 'wc_get_order' ) ) {
			return null;
		}
		$order = wc_get_order( $message->subject_id );
		return $order instanceof WC_Order ? $order : null;
	}
}
