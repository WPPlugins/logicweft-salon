<?php
/**
 * A CSV file as rows keyed by its header.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Import;

use InvalidArgumentException;

/**
 * Parses CSV text (ADR-044). Pure PHP, so it is tested without WordPress.
 */
final class Csv {

	public const MAX_ROWS = 500;

	public const MAX_BYTES = 1048576;

	/**
	 * Rows keyed by the lower-cased header names; blank lines are dropped, unknown columns kept for the caller to ignore.
	 *
	 * @param string $text     File contents.
	 * @param int    $max_rows Row cap.
	 * @return array<int, array<string, string>>
	 * @throws InvalidArgumentException When the file is empty, too big, or has too many rows.
	 */
	public static function parse( string $text, int $max_rows = self::MAX_ROWS ): array {
		if ( strlen( $text ) > self::MAX_BYTES ) {
			$error = new InvalidArgumentException( 'too_big' );
			throw $error;
		}
		$text  = preg_replace( '/^\xEF\xBB\xBF/', '', $text ) ?? $text;
		$lines = self::records( $text );
		if ( array() === $lines ) {
			$error = new InvalidArgumentException( 'empty' );
			throw $error;
		}
		$header = array_map( static fn ( string $name ): string => strtolower( trim( $name ) ), array_shift( $lines ) );
		if ( count( $lines ) > $max_rows ) {
			$error = new InvalidArgumentException( 'too_many' );
			throw $error;
		}
		$rows = array();
		foreach ( $lines as $cells ) {
			$row = array();
			foreach ( $header as $i => $name ) {
				if ( '' !== $name && ! isset( $row[ $name ] ) ) {
					$row[ $name ] = trim( $cells[ $i ] ?? '' );
				}
			}
			$rows[] = $row;
		}
		return $rows;
	}

	/**
	 * The non-blank records, with quoted fields that may hold commas, quotes and line breaks.
	 *
	 * @param string $text Text.
	 * @return array<int, array<int, string>>
	 */
	private static function records( string $text ): array {
		$records = array();
		$cells   = array();
		$cell    = '';
		$quoted  = false;
		$length  = strlen( $text );
		for ( $i = 0; $i < $length; $i++ ) {
			$char = $text[ $i ];
			if ( $quoted ) {
				if ( '"' !== $char ) {
					$cell .= $char;
				} elseif ( '"' === ( $text[ $i + 1 ] ?? '' ) ) {
					$cell .= '"';
					++$i;
				} else {
					$quoted = false;
				}
			} elseif ( '"' === $char && '' === $cell ) {
				$quoted = true;
			} elseif ( ',' === $char ) {
				$cells[] = $cell;
				$cell    = '';
			} elseif ( "\n" === $char || "\r" === $char ) {
				if ( "\r" === $char && "\n" === ( $text[ $i + 1 ] ?? '' ) ) {
					++$i;
				}
				$records = self::add( $records, $cells, $cell );
				$cells   = array();
				$cell    = '';
			} else {
				$cell .= $char;
			}
		}
		return self::add( $records, $cells, $cell );
	}

	/**
	 * Appends a record unless every cell is blank.
	 *
	 * @param array<int, array<int, string>> $records Records so far.
	 * @param array<int, string>             $cells   The record's finished cells.
	 * @param string                         $last    Its last cell.
	 * @return array<int, array<int, string>>
	 */
	private static function add( array $records, array $cells, string $last ): array {
		$cells[] = $last;
		if ( '' !== trim( implode( '', $cells ) ) ) {
			$records[] = $cells;
		}
		return $records;
	}
}
