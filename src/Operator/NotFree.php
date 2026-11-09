<?php
/**
 * A front-desk booking that cannot get its team or room.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Operator;

use RuntimeException;

/**
 * Thrown by CalendarView::book() when a team service has too few free stylists, or a room or device service no free
 * resource, at the time (ADR-069). Its message is for the front desk.
 */
final class NotFree extends RuntimeException {
}
