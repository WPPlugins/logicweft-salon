<?php
/**
 * Where the change feed's events come from.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Operator\Feed;

/**
 * Implemented by the plugin over its own events table (ADR-001 §5): Plattivo's `plattivo_events`,
 * LogicWeft Salon's `logicweft_salon_events`. Storage, retention and who may read a scope stay in the plugin.
 */
interface FeedSource {

	/**
	 * The highest sequence number in a scope, 0 when there is none. The 304 path runs only this, so it
	 * must be one indexed query.
	 *
	 * @param int $scope Scope (the plugin's partition key).
	 */
	public function latest_seq( int $scope ): int;

	/**
	 * Events after a sequence number, oldest first. Payloads hold ids, states, numbers and codes only, never
	 * personal data (Plattivo ADR-021 §2).
	 *
	 * @param int          $scope Scope.
	 * @param int          $since Sequence number to start after.
	 * @param list<string> $types Only these types; empty for all.
	 * @param int          $limit At most this many.
	 * @return list<array<string, mixed>>
	 */
	public function since( int $scope, int $since, array $types, int $limit ): array;

	/**
	 * The highest sequence number retention has deleted, 0 when none.
	 */
	public function pruned_seq(): int;
}
