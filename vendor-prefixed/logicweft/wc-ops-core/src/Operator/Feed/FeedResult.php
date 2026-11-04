<?php
/**
 * One answer of the change feed.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Operator\Feed;

/**
 * 304 with only the ETag, or 200 with `{events, latest_seq, reset}`.
 */
final class FeedResult {

	/**
	 * Creates the result.
	 *
	 * @param int                                                                          $status 200 or 304.
	 * @param string                                                                       $etag   `"<latest_seq>"`.
	 * @param array{events: list<array<string, mixed>>, latest_seq: int, reset: bool}|null $body   Null for 304.
	 */
	public function __construct(
		public readonly int $status,
		public readonly string $etag,
		public readonly ?array $body,
	) {
	}
}
