<?php
/**
 * A note on a client card.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Clients;

/**
 * One `logicweft_salon_client_notes` row: internal notes are for staff, client notes the client may see.
 */
final class ClientNote {

	public const KINDS = array( 'note', 'formula' );

	public const STAFF  = 'staff';
	public const CLIENT = 'client';

	/**
	 * Creates the note.
	 *
	 * @param int      $id             Row id, 0 before the first save.
	 * @param int      $client_id      Client.
	 * @param string   $body           Text.
	 * @param string   $kind           One of KINDS.
	 * @param string   $visibility     STAFF or CLIENT.
	 * @param int|null $appointment_id Visit it belongs to.
	 * @param int|null $author_user_id Who wrote it.
	 * @param string   $created_at     UTC "Y-m-d H:i:s", "" before the first save.
	 */
	public function __construct(
		public readonly int $id,
		public readonly int $client_id,
		public readonly string $body,
		public readonly string $kind = 'note',
		public readonly string $visibility = self::STAFF,
		public readonly ?int $appointment_id = null,
		public readonly ?int $author_user_id = null,
		public readonly string $created_at = ''
	) {
	}
}
