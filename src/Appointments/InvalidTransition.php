<?php
/**
 * A status change the machine does not allow.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Appointments;

use DomainException;

/**
 * Thrown for a move outside StatusMachine::TRANSITIONS (ADR-010).
 */
final class InvalidTransition extends DomainException {
}
