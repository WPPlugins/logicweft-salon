<?php
/**
 * The import registry and the preview-then-write flow.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Import;

use LogicWeft\Salon\Vendor\WcOpsCore\Input\Input;

/**
 * Turns CSV text into checked rows and writes the ones that passed (ADR-044).
 */
final class Imports {

	public const CREATE = 'create';

	public const SKIP = 'skip';

	public const ERROR = 'error';

	/**
	 * The registered importers by id.
	 *
	 * @return array<string, Importer>
	 */
	public static function types(): array {
		/**
		 * Filters the CSV importers: id => Importer. Free registers `services`.
		 *
		 * @since 1.0.0
		 *
		 * @param mixed $types Importers: an array of id => Importer.
		 */
		$types = apply_filters( 'logicweft_salon/import/types', array( 'services' => new ServiceImporter() ) );
		return array_filter( is_array( $types ) ? $types : array(), static fn ( mixed $type, mixed $id ): bool => $type instanceof Importer && is_string( $id ) && sanitize_key( $id ) === $id, ARRAY_FILTER_USE_BOTH );
	}

	/**
	 * Parsed CSV rows, each renamed by the importer when it is a HeaderMap, sanitized by its schema and checked. Run
	 * once in the preview step.
	 *
	 * @param Importer                          $importer Importer.
	 * @param array<int, array<string, string>> $records  Rows from Csv::parse().
	 * @return array<int, array{values: array<string, mixed>, status: string, message: string}>
	 */
	public static function prepare( Importer $importer, array $records ): array {
		$schema = $importer->schema();
		$rows   = array();
		$seen   = array();
		foreach ( $records as $record ) {
			if ( $importer instanceof HeaderMap ) {
				$record = array_map( 'strval', array_filter( $importer->map( $record ), 'is_scalar' ) );
			}
			$cells  = array_filter( array_intersect_key( $record, $schema ), static fn ( string $cell ): bool => '' !== $cell );
			$result = Input::fields( $cells, $schema );
			$values = is_array( $result->value ) ? array_filter( $result->value, static fn ( mixed $value ): bool => null !== $value ) : array();
			if ( array() !== $result->errors ) {
				$fields = array_keys( $result->errors );
				$rows[] = array(
					'values'  => $values,
					'status'  => self::ERROR,
					/* translators: %s: column names. */
					'message' => sprintf( __( 'Check %s.', 'logicweft-salon' ), implode( ', ', $fields ) ),
				);
				continue;
			}
			$check = $importer->check( $values );
			$key   = strtolower( (string) wp_json_encode( $values['name'] ?? $values ) );
			if ( self::CREATE === $check['status'] && isset( $seen[ $key ] ) ) {
				$check = array(
					'status'  => self::SKIP,
					'message' => __( 'Skip: repeated in this file.', 'logicweft-salon' ),
				);
			}
			$seen[ $key ] = true;
			$rows[]       = array(
				'values'  => $values,
				'status'  => $check['status'],
				'message' => $check['message'],
			);
		}
		return $rows;
	}

	/**
	 * Writes the rows marked `create`, checking each again in case the data changed since the preview.
	 *
	 * @param Importer                                                                         $importer Importer.
	 * @param array<int, array{values: array<string, mixed>, status: string, message: string}> $rows     Prepared rows.
	 * @return int Rows written.
	 */
	public static function run( Importer $importer, array $rows ): int {
		$written = 0;
		foreach ( $rows as $row ) {
			if ( self::CREATE !== $row['status'] || self::CREATE !== $importer->check( $row['values'] )['status'] ) {
				continue;
			}
			$importer->write( $row['values'] );
			++$written;
		}
		return $written;
	}
}
