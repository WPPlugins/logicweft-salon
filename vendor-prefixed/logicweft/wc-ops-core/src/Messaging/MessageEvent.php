<?php
/**
 * Something a plugin sends a message about.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Messaging;

use InvalidArgumentException;

/**
 * An event of the plugin (ADR-002 §2), e.g. `booking_confirmed`.
 */
final class MessageEvent {

	/**
	 * Creates the event.
	 *
	 * @param string         $id         Lowercase letters, digits, underscores.
	 * @param string         $label      Translated label for settings.
	 * @param string         $category   Category::TRANSACTIONAL, REMINDER or MARKETING.
	 * @param list<string>   $channels   Channels it may use, in the default order (e.g. whatsapp, sms, email).
	 * @param bool           $default_on Whether it is on before the owner changes anything.
	 * @param string         $audience   Recipient::CLIENT, STAFF or OWNER (WooCommerce lists client emails as customer emails).
	 * @param EmailText|null $email      Email defaults; null when the event has no email.
	 * @throws InvalidArgumentException On an invalid id, category, channel or audience.
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $label,
		public readonly string $category,
		public readonly array $channels,
		public readonly bool $default_on = true,
		public readonly string $audience = Recipient::CLIENT,
		public readonly ?EmailText $email = null,
	) {
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{0,40}$/', $id ) ) {
			throw new InvalidArgumentException( 'Invalid event id.' );
		}
		if ( ! in_array( $category, Category::all(), true ) ) {
			throw new InvalidArgumentException( 'Invalid event category.' );
		}
		if ( array() === $channels || array() !== array_filter( $channels, static fn( string $channel ): bool => 1 !== preg_match( '/^[a-z][a-z0-9_]*$/', $channel ) ) ) {
			throw new InvalidArgumentException( 'Invalid event channels.' );
		}
		if ( ! in_array( $audience, array( Recipient::CLIENT, Recipient::STAFF, Recipient::OWNER ), true ) ) {
			throw new InvalidArgumentException( 'Invalid event audience.' );
		}
		if ( in_array( 'email', $channels, true ) && null === $email ) {
			throw new InvalidArgumentException( 'An email event needs its email text.' );
		}
	}
}
