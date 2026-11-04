<?php
/**
 * The "day not closed" alert.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\DayClose;

use Closure;
use DateTimeImmutable;
use LogicWeft\Salon\Vendor\WcOpsCore\Alerts\Alert;
use LogicWeft\Salon\Vendor\WcOpsCore\Alerts\AlertRule;

/**
 * The oldest business day before today's that is still open (Plattivo ADR-061 §7), as a warning that links to the
 * close screen for that date. The link is the plugin's app path.
 */
final class DayNotClosed implements AlertRule {

	public const ID = 'day_not_closed';

	/**
	 * Creates the rule.
	 *
	 * @param BusinessDays            $days Business days.
	 * @param Closure(string): string $link App path for a date, e.g. fn( $d ) => '/today?close=' . $d.
	 */
	public function __construct(
		private readonly BusinessDays $days,
		private readonly Closure $link,
	) {
	}

	/**
	 * Rule id.
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * The alert, or null.
	 *
	 * @param int               $scope Scope.
	 * @param DateTimeImmutable $now   Now.
	 */
	public function evaluate( int $scope, DateTimeImmutable $now ): ?Alert {
		$date = $this->days->store()->oldest_open_before( $scope, $this->days->business_date( $scope, $now ) );
		return null === $date ? null : new Alert( self::ID, Alert::WARN, 1, ( $this->link )( $date ), array( 'business_date' => $date ) );
	}
}
