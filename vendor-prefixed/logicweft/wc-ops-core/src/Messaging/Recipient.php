<?php
/**
 * Who a message goes to.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Messaging;

use InvalidArgumentException;

/**
 * A client, a staff member or the owner (ADR-002 §3). `ref` is the plugin's own reference ("client:12",
 * "user:3"): the message is rebuilt from it when it is sent, so no address waits in the job queue.
 */
final class Recipient {

	public const CLIENT = 'client';
	public const STAFF  = 'staff';
	public const OWNER  = 'owner';

	/**
	 * Normalised email, or null.
	 *
	 * @var string|null
	 */
	public readonly ?string $email;

	/**
	 * E.164 phone, or null.
	 *
	 * @var string|null
	 */
	public readonly ?string $phone;

	/**
	 * Creates the recipient; addresses that are not valid become null.
	 *
	 * @param string      $ref     The plugin's reference, e.g. "client:12".
	 * @param string      $kind    CLIENT, STAFF or OWNER.
	 * @param string      $name    Display name.
	 * @param string|null $email   Email as stored.
	 * @param string|null $phone   Phone as stored.
	 * @param string      $locale  WordPress locale for the message.
	 * @param int|null    $user_id WordPress user, if any.
	 * @throws InvalidArgumentException On an invalid ref or kind.
	 */
	public function __construct(
		public readonly string $ref,
		public readonly string $kind,
		public readonly string $name,
		?string $email,
		?string $phone,
		public readonly string $locale = '',
		public readonly ?int $user_id = null,
	) {
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_]*:[A-Za-z0-9_-]+$/', $ref ) ) {
			throw new InvalidArgumentException( 'Invalid recipient ref.' );
		}
		if ( ! in_array( $kind, array( self::CLIENT, self::STAFF, self::OWNER ), true ) ) {
			throw new InvalidArgumentException( 'Invalid recipient kind.' );
		}
		$this->email = null === $email ? null : Address::email( $email );
		$this->phone = null === $phone ? null : Address::phone( $phone );
	}

	/**
	 * The address of a kind, or null.
	 *
	 * @param string $kind Address::EMAIL or Address::PHONE.
	 */
	public function address( string $kind ): ?string {
		return Address::EMAIL === $kind ? $this->email : $this->phone;
	}
}
