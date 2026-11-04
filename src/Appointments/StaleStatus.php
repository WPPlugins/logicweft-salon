<?php
/**
 * The appointment changed status before this change was written.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Appointments;

use RuntimeException;

/**
 * Another device moved the appointment first (ADR-010).
 */
final class StaleStatus extends RuntimeException {
}
