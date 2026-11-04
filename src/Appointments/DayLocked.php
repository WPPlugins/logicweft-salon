<?php
/**
 * A change to a closed business day.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Appointments;

use DomainException;

/**
 * Thrown when a write touches an appointment or ticket on a closed day (wc-ops-core ADR-003 resolved 2, ADR-038).
 * Controllers answer it with 423 `logicweft_salon_day_closed` and a translated message.
 */
final class DayLocked extends DomainException {
}
