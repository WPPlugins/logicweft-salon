<?php
/**
 * A client.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Clients;

/**
 * One `logicweft_salon_clients` row (spec "Client cards and CRM"), with the allergies decrypted.
 */
final class Client {

	/**
	 * Creates the client.
	 *
	 * @param int      $id                 Row id, 0 before the first save.
	 * @param string   $phone              Normalised phone (Phone::normalize()), the client's key.
	 * @param string   $name               Name.
	 * @param string   $email              Email, may be "".
	 * @param int|null $customer_id        Linked WooCommerce customer (WordPress user).
	 * @param int|null $preferred_staff_id Preferred stylist (`logicweft_salon_staff` id).
	 * @param string   $allergies          Allergies and contraindications, plain text.
	 * @param string[] $tags               Tags.
	 * @param int      $no_show_count      No-shows so far.
	 * @param string   $birthday           "Y-m-d", year 1904 (Client::NO_YEAR) when the client gave only the day and month; "" for none.
	 * @param int      $visit_count        Paid visits (orders), kept by ClientStats; save() never writes it.
	 * @param int|null $last_visit_at      Start of the last paid visit (UTC seconds), kept by ClientStats.
	 * @param string   $spend_total        What paid visits came to, less refunds (a decimal string), kept by ClientStats.
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $phone,
		public readonly string $name = '',
		public readonly string $email = '',
		public readonly ?int $customer_id = null,
		public readonly ?int $preferred_staff_id = null,
		public readonly string $allergies = '',
		public readonly array $tags = array(),
		public readonly int $no_show_count = 0,
		public readonly string $birthday = '',
		public readonly int $visit_count = 0,
		public readonly ?int $last_visit_at = null,
		public readonly string $spend_total = '0'
	) {
	}

	/**
	 * Whether the card shows the allergy banner.
	 */
	public function has_allergies(): bool {
		return '' !== trim( $this->allergies );
	}

	/**
	 * The birthday's month and day, "m-d", or "" for none.
	 */
	public function birthday_day(): string {
		return '' === $this->birthday ? '' : substr( $this->birthday, 5 );
	}

	/**
	 * The birth year, or null when unknown.
	 */
	public function birth_year(): ?int {
		$year = '' === $this->birthday ? 0 : (int) substr( $this->birthday, 0, 4 );
		return $year > self::NO_YEAR ? $year : null;
	}

	/** The year stored when the client gave only the day and month: a leap year, so 29 February fits. */
	public const NO_YEAR = 1904;

	/**
	 * A birthday from what was typed: "YYYY-MM-DD" or "MM-DD" (year unknown), checked as a real date; "" clears it;
	 * null when it is not a date.
	 *
	 * @param string $typed Typed value.
	 */
	public static function birthday_from( string $typed ): ?string {
		$typed = trim( $typed );
		if ( '' === $typed ) {
			return '';
		}
		if ( 1 === preg_match( '/^(\d{2})-(\d{2})$/', $typed, $m ) ) {
			$typed = self::NO_YEAR . '-' . $m[1] . '-' . $m[2];
		}
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $typed, $m ) ) {
			return null;
		}
		$year = (int) $m[1];
		if ( ! checkdate( (int) $m[2], (int) $m[3], $year ) || $year < self::NO_YEAR || $year > (int) gmdate( 'Y' ) ) {
			return null;
		}
		return $typed;
	}

	/**
	 * A copy with some fields changed.
	 *
	 * @param array<string, mixed> $changes Constructor argument names and values.
	 */
	public function with( array $changes ): self {
		$values = get_object_vars( $this );
		foreach ( $changes as $key => $value ) {
			if ( array_key_exists( $key, $values ) ) {
				$values[ $key ] = $value;
			}
		}
		return new self( ...$values );
	}
}
