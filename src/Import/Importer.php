<?php
/**
 * One kind of CSV import.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Import;

/**
 * Registered through `logicweft_salon/import/types` (ADR-044). Free registers services; add-ons register their own.
 */
interface Importer {

	/**
	 * Label for the type picker, e.g. "Services".
	 */
	public function label(): string;

	/**
	 * Column name => help line, in the order the preview shows them.
	 *
	 * @return array<string, string>
	 */
	public function columns(): array;

	/**
	 * The Input schema each row is sanitized by (core ADR-006); empty cells are left out before sanitizing.
	 *
	 * @return array<string, string|array<string, mixed>>
	 */
	public function schema(): array;

	/**
	 * What the row will do: `create`, `skip` or `error`, with a message for the last two.
	 *
	 * @param array<string, mixed> $row Sanitized row.
	 * @return array{status: string, message: string}
	 */
	public function check( array $row ): array;

	/**
	 * Writes one row that check() passed.
	 *
	 * @param array<string, mixed> $row Sanitized row.
	 */
	public function write( array $row ): void;
}
