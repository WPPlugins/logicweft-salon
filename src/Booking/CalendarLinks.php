<?php
/**
 * Add-to-calendar: an ICS file and a Google Calendar link (plan B6, ADR-028).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Booking;

/**
 * Pure PHP. Google is a link the client follows; nothing is sent by the plugin.
 */
final class CalendarLinks {

	/**
	 * ICS / Google basic UTC format.
	 */
	private const STAMP = 'Ymd\THis\Z';

	/**
	 * One VEVENT calendar (RFC 5545): CRLF lines folded at 75 octets, text escaped.
	 *
	 * @param string $uid         Unique id.
	 * @param int    $start       Start, UTC seconds.
	 * @param int    $end         End, UTC seconds.
	 * @param string $title       Summary.
	 * @param string $location    Location.
	 * @param string $description Description.
	 * @param int    $stamp       DTSTAMP, UTC seconds.
	 */
	public static function ics( string $uid, int $start, int $end, string $title, string $location, string $description, int $stamp ): string {
		$lines = array(
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//LogicWeft Salon//Booking//EN',
			'CALSCALE:GREGORIAN',
			'METHOD:PUBLISH',
			'BEGIN:VEVENT',
			'UID:' . self::text( $uid ),
			'DTSTAMP:' . gmdate( self::STAMP, $stamp ),
			'DTSTART:' . gmdate( self::STAMP, $start ),
			'DTEND:' . gmdate( self::STAMP, $end ),
			'SUMMARY:' . self::text( $title ),
		);
		if ( '' !== $location ) {
			$lines[] = 'LOCATION:' . self::text( $location );
		}
		if ( '' !== $description ) {
			$lines[] = 'DESCRIPTION:' . self::text( $description );
		}
		$lines[] = 'END:VEVENT';
		$lines[] = 'END:VCALENDAR';
		return implode( "\r\n", array_map( array( self::class, 'fold' ), $lines ) ) . "\r\n";
	}

	/**
	 * Google Calendar's "add event" link.
	 *
	 * @param int    $start       Start, UTC seconds.
	 * @param int    $end         End, UTC seconds.
	 * @param string $title       Title.
	 * @param string $location    Location.
	 * @param string $description Details.
	 */
	public static function google( int $start, int $end, string $title, string $location, string $description ): string {
		return 'https://calendar.google.com/calendar/render?' . http_build_query(
			array(
				'action'   => 'TEMPLATE',
				'text'     => $title,
				'dates'    => gmdate( self::STAMP, $start ) . '/' . gmdate( self::STAMP, $end ),
				'details'  => $description,
				'location' => $location,
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
	}

	/**
	 * Escapes a TEXT value.
	 *
	 * @param string $value Text.
	 */
	public static function text( string $value ): string {
		$value = str_replace( array( '\\', ';', ',' ), array( '\\\\', '\;', '\\,' ), $value );
		return str_replace( array( "\r\n", "\r", "\n" ), '\\n', $value );
	}

	/**
	 * Folds a content line at 75 octets without splitting a UTF-8 character.
	 *
	 * @param string $line Line.
	 */
	public static function fold( string $line ): string {
		$out   = '';
		$width = 0;
		$limit = 75;
		$chars = preg_split( '//u', $line, -1, PREG_SPLIT_NO_EMPTY );
		foreach ( is_array( $chars ) ? $chars : array() as $char ) {
			$bytes = strlen( $char );
			if ( $width + $bytes > $limit ) {
				$out  .= "\r\n ";
				$width = 1;
				$limit = 75;
			}
			$out   .= $char;
			$width += $bytes;
		}
		return $out;
	}
}
