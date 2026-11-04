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
		public readonly int $no_show_count = 0
	) {
	}

	/**
	 * Whether the card shows the allergy banner.
	 */
	public function has_allergies(): bool {
		return '' !== trim( $this->allergies );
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
