<?php
/**
 * Run-late and hold rules without WordPress.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Operator;

/**
 * What is paused, 86'd or running late on a date (ADR-026). Pure PHP over the stored state: holds are
 * `{kind, id, until}` (`until` a "Y-m-d" location date, inclusive, or null until released) and run-late is
 * `staff id => {date, from, minutes}`.
 *
 * @phpstan-type Hold array{kind: string, id: int, until: string|null}
 * @phpstan-type Late array{date: string, from: int, minutes: int}
 */
final class BusyRules {

	public const SALON   = 'salon';
	public const STAFF   = 'staff';
	public const SERVICE = 'service';
	public const ADDON   = 'addon';

	public const KINDS = array( self::SALON, self::STAFF, self::SERVICE, self::ADDON );

	public const MAX_LATE = 240;

	/**
	 * Holds still active on a date, cleaned of malformed rows.
	 *
	 * @param array<mixed> $holds Stored holds.
	 * @param string       $today "Y-m-d".
	 * @return array<int, array{kind: string, id: int, until: string|null}>
	 */
	public static function active( array $holds, string $today ): array {
		$out = array();
		foreach ( $holds as $hold ) {
			if ( ! is_array( $hold ) || ! in_array( $hold['kind'] ?? null, self::KINDS, true ) ) {
				continue;
			}
			$until = isset( $hold['until'] ) && is_string( $hold['until'] ) && self::is_date( $hold['until'] ) ? $hold['until'] : null;
			if ( null !== $until && $until < $today ) {
				continue;
			}
			$out[] = array(
				'kind'  => (string) $hold['kind'],
				'id'    => self::SALON === $hold['kind'] ? 0 : (int) ( $hold['id'] ?? 0 ),
				'until' => $until,
			);
		}
		return $out;
	}

	/**
	 * The active hold on one thing, or null.
	 *
	 * @param array<mixed> $holds Stored holds.
	 * @param string       $today "Y-m-d".
	 * @param string       $kind  Kind.
	 * @param int          $id    Id (0 for the salon).
	 * @return array{kind: string, id: int, until: string|null}|null
	 */
	public static function find( array $holds, string $today, string $kind, int $id ): ?array {
		foreach ( self::active( $holds, $today ) as $hold ) {
			if ( $hold['kind'] === $kind && ( self::SALON === $kind ? 0 : $id ) === $hold['id'] ) {
				return $hold;
			}
		}
		return null;
	}

	/**
	 * Ids held of one kind.
	 *
	 * @param array<mixed> $holds Stored holds.
	 * @param string       $today "Y-m-d".
	 * @param string       $kind  Kind.
	 * @return int[]
	 */
	public static function ids( array $holds, string $today, string $kind ): array {
		$ids = array();
		foreach ( self::active( $holds, $today ) as $hold ) {
			if ( $hold['kind'] === $kind ) {
				$ids[] = $hold['id'];
			}
		}
		return $ids;
	}

	/**
	 * Holds with one thing held (replacing an earlier hold on it); expired holds are dropped.
	 *
	 * @param array<mixed> $holds Stored holds.
	 * @param string       $today "Y-m-d".
	 * @param string       $kind  Kind.
	 * @param int          $id    Id.
	 * @param string|null  $until Last held date, or null until released.
	 * @return array<int, array{kind: string, id: int, until: string|null}>
	 */
	public static function hold( array $holds, string $today, string $kind, int $id, ?string $until ): array {
		$out   = self::release( $holds, $today, $kind, $id );
		$out[] = array(
			'kind'  => $kind,
			'id'    => self::SALON === $kind ? 0 : $id,
			'until' => $until,
		);
		return $out;
	}

	/**
	 * Holds without one thing; expired holds are dropped.
	 *
	 * @param array<mixed> $holds Stored holds.
	 * @param string       $today "Y-m-d".
	 * @param string       $kind  Kind.
	 * @param int          $id    Id.
	 * @return array<int, array{kind: string, id: int, until: string|null}>
	 */
	public static function release( array $holds, string $today, string $kind, int $id ): array {
		$id = self::SALON === $kind ? 0 : $id;
		return array_values( array_filter( self::active( $holds, $today ), static fn( array $h ): bool => $h['kind'] !== $kind || $h['id'] !== $id ) );
	}

	/**
	 * Today's run-late offsets by staff id.
	 *
	 * @param array<mixed> $late  Stored offsets.
	 * @param string       $today "Y-m-d".
	 * @return array<int, array{date: string, from: int, minutes: int}>
	 */
	public static function late( array $late, string $today ): array {
		$out = array();
		foreach ( $late as $staff => $row ) {
			if ( is_array( $row ) && ( $row['date'] ?? '' ) === $today && (int) ( $row['minutes'] ?? 0 ) > 0 ) {
				$out[ (int) $staff ] = array(
					'date'    => $today,
					'from'    => (int) ( $row['from'] ?? 0 ),
					'minutes' => min( self::MAX_LATE, (int) $row['minutes'] ),
				);
			}
		}
		return $out;
	}

	/**
	 * Offsets with the given staff running `$minutes` late from `$from` (0 clears them); other days are dropped.
	 *
	 * @param array<mixed> $late    Stored offsets.
	 * @param string       $today   "Y-m-d".
	 * @param int[]        $staff   Staff ids.
	 * @param int          $from    Instant T.
	 * @param int          $minutes Offset X, 0 to MAX_LATE.
	 * @return array<int, array{date: string, from: int, minutes: int}>
	 */
	public static function set_late( array $late, string $today, array $staff, int $from, int $minutes ): array {
		$out     = self::late( $late, $today );
		$minutes = max( 0, min( self::MAX_LATE, $minutes ) );
		foreach ( $staff as $id ) {
			unset( $out[ $id ] );
			if ( $minutes > 0 ) {
				$out[ $id ] = array(
					'date'    => $today,
					'from'    => $from,
					'minutes' => $minutes,
				);
			}
		}
		return $out;
	}

	/**
	 * The run-late window [T, T+X) of one stylist on a date, or null.
	 *
	 * @param array<mixed> $late  Stored offsets.
	 * @param string       $date  "Y-m-d".
	 * @param int          $staff Staff id.
	 * @return array{0: int, 1: int}|null
	 */
	public static function window( array $late, string $date, int $staff ): ?array {
		$row = self::late( $late, $date )[ $staff ] ?? null;
		return null === $row ? null : array( $row['from'], $row['from'] + $row['minutes'] * 60 );
	}

	/**
	 * Preset minutes from a comma-separated setting: positive, at most MAX_LATE, unique, ascending.
	 *
	 * @param string $setting Setting value, e.g. "10,15,30".
	 * @return int[]
	 */
	public static function presets( string $setting ): array {
		$out = array();
		foreach ( explode( ',', $setting ) as $part ) {
			$value = (int) trim( $part );
			if ( $value > 0 && $value <= self::MAX_LATE ) {
				$out[ $value ] = $value;
			}
		}
		sort( $out );
		return array_values( $out );
	}

	/**
	 * Whether a string is a real "Y-m-d" date.
	 *
	 * @param string $value Value.
	 */
	public static function is_date( string $value ): bool {
		return 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}
}
