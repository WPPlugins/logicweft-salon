<?php
/**
 * Pushes feed events to open apps.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Operator\Feed;

/**
 * A way to tell open apps about an event sooner than their next poll (Plattivo ADR-004 §4). Clients always
 * poll as well. The core ships only NullTransport; an SSE transport is LogicWeft Salon plan task C10.
 */
interface PushTransport {

	/**
	 * Publishes an event after it is stored.
	 *
	 * @param int                  $scope Scope of the event.
	 * @param array<string, mixed> $event The event as the feed returns it.
	 */
	public function publish( int $scope, array $event ): void;
}
