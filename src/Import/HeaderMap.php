<?php
/**
 * An importer that renames a file's headers.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Import;

/**
 * Optional for an Importer (ADR-075 §9): another product's export names its columns its own way ("Mobile number",
 * "First name" and "Last name"), so the importer renames or joins them into its own columns before the row is
 * sanitized by its schema. Imports::prepare() calls it on every row of a file.
 */
interface HeaderMap {

	/**
	 * The row with the importer's own column names.
	 *
	 * @param array<string, string> $record A row keyed by the file's lower-cased header names.
	 * @return array<string, string> The row keyed by the importer's columns (other keys are ignored).
	 */
	public function map( array $record ): array;
}
