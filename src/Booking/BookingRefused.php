<?php
/**
 * A booking the confirm step refuses.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Booking;

use RuntimeException;

/**
 * A missing detail or a time no longer free; the message is for the client.
 */
final class BookingRefused extends RuntimeException {

	/**
	 * Creates the refusal.
	 *
	 * @param string $error_code Error code, e.g. `logicweft_salon_slot_taken`.
	 * @param string $message    Translated message.
	 * @param int    $status     HTTP status.
	 */
	public function __construct( public readonly string $error_code, string $message, public readonly int $status = 400 ) {
		parent::__construct( $message );
	}
}
