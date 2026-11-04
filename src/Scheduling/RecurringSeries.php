<?php
/**
 * Recurring series generation with per-occurrence exceptions (plan 1.9, ADR-027).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Scheduling;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Same wall-clock time and staff every N days, DST safe; exceptions skip or move single occurrences.
 */
final class RecurringSeries {

	/**
	 * Exceptions keyed by occurrence index.
	 *
	 * @var array<int, OccurrenceException>
	 */
	private array $exceptions = array();

	/**
	 * Creates the series.
	 *
	 * @param int                   $first      First start instant (UTC seconds).
	 * @param int                   $staff_id   Staff member for every occurrence.
	 * @param RecurrenceRule        $rule       Interval and count.
	 * @param DateTimeZone          $timezone   Location time zone; the wall-clock time is kept in it.
	 * @param OccurrenceException[] $exceptions Per-occurrence changes; a later one for the same index wins.
	 * @throws InvalidArgumentException When an exception's index is outside the series.
	 */
	public function __construct(
		public readonly int $first,
		public readonly int $staff_id,
		public readonly RecurrenceRule $rule,
		public readonly DateTimeZone $timezone,
		array $exceptions = array()
	) {
		foreach ( $exceptions as $exception ) {
			if ( $exception->index >= $rule->count ) {
				$error = new InvalidArgumentException( 'Occurrence index is outside the series.' );
				throw $error;
			}
			$this->exceptions[ $exception->index ] = $exception;
		}
	}

	/**
	 * A copy with one more exception (replacing any for the same index).
	 *
	 * @param OccurrenceException $exception The change.
	 */
	public function with_exception( OccurrenceException $exception ): self {
		$all                      = $this->exceptions;
		$all[ $exception->index ] = $exception;
		return new self( $this->first, $this->staff_id, $this->rule, $this->timezone, array_values( $all ) );
	}

	/**
	 * Occurrences in index order, skipped ones left out.
	 *
	 * @return Occurrence[]
	 */
	public function occurrences(): array {
		$base = ( new DateTimeImmutable( '@' . $this->first ) )->setTimezone( $this->timezone );
		$out  = array();
		for ( $i = 0; $i < $this->rule->count; $i++ ) {
			$exception = $this->exceptions[ $i ] ?? null;
			if ( null !== $exception && $exception->skip ) {
				continue;
			}
			$start = $base->modify( '+' . ( $i * $this->rule->every_days ) . ' days' )->getTimestamp();
			$staff = $this->staff_id;
			if ( null !== $exception ) {
				$start = $exception->start ?? $start;
				$staff = $exception->staff_id ?? $staff;
			}
			$local = ( new DateTimeImmutable( '@' . $start ) )->setTimezone( $this->timezone );
			$out[] = new Occurrence( $i, $start, $staff, $local->format( 'Y-m-d' ), $local->setTime( 0, 0 )->getTimestamp(), null !== $exception );
		}
		return $out;
	}
}
