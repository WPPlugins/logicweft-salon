<?php
/**
 * One part of a plugin's demo data.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Demo;

use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\AuditContext;

/**
 * The plugin's content for one kind of demo data (staff, services, clients, appointments), ADR-004 §5. Parts are
 * seeded in the plugin's order and removed in reverse, so appointments go before the clients and services they use.
 */
interface DemoPart {

	/**
	 * Stable id, e.g. "staff".
	 */
	public function id(): string;

	/**
	 * The manifest kinds this part records ids under, e.g. ["users"] or ["products", "terms"]. Each kind belongs to
	 * one part.
	 *
	 * @return list<string>
	 */
	public function kinds(): array;

	/**
	 * Creates the part's records, records each id under its kind and flags WordPress and WooCommerce objects.
	 * Runs inside the plugin's transaction; throwing undoes the whole demo.
	 *
	 * @param AuditContext $context  Who seeds it, in which scope, when.
	 * @param DemoRecorder $recorder Where ids are recorded.
	 */
	public function seed( AuditContext $context, DemoRecorder $recorder ): void;

	/**
	 * Deletes what the part recorded, permanently, skipping ids that are gone or no longer flagged.
	 *
	 * @param AuditContext             $context Who removes it.
	 * @param array<string, list<int>> $ids    Ids by this part's kinds.
	 */
	public function remove( AuditContext $context, array $ids ): void;

	/**
	 * How many of the recorded records still exist, for the guard after removal.
	 *
	 * @param array<string, list<int>> $ids Ids by this part's kinds.
	 */
	public function remaining( array $ids ): int;
}
