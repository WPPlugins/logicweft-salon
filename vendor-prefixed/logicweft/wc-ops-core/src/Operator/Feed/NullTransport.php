<?php
/**
 * The default push transport: none.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Operator\Feed;

/**
 * Publishes nothing; apps learn of events by polling.
 */
final class NullTransport implements PushTransport {

	/**
	 * Does nothing.
	 *
	 * @param int                  $scope Scope of the event.
	 * @param array<string, mixed> $event The event.
	 */
	public function publish( int $scope, array $event ): void {
		unset( $scope, $event );
	}
}
