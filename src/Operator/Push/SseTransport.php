<?php
/**
 * The SSE push transport.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Operator\Push;

use LogicWeft\Salon\Vendor\WcOpsCore\Operator\Feed\PushTransport;

/**
 * Tells open streams a scope moved (ADR-041). PHP requests share no memory, so the latest sequence number
 * goes into the object cache, which a stream reads when the cache is persistent.
 */
final class SseTransport implements PushTransport {

	public const GROUP = 'logicweft_salon_push';

	/**
	 * Records the scope's newest sequence number.
	 *
	 * @param int                  $scope Location id.
	 * @param array<string, mixed> $event The stored event.
	 */
	public function publish( int $scope, array $event ): void {
		$seq = (int) ( $event['seq'] ?? 0 );
		if ( $seq > (int) wp_cache_get( self::key( $scope ), self::GROUP ) ) {
			wp_cache_set( self::key( $scope ), $seq, self::GROUP, HOUR_IN_SECONDS );
		}
	}

	/**
	 * The newest sequence number published for a scope, null when the cache cannot be shared.
	 *
	 * @param int $scope Location id.
	 */
	public static function latest( int $scope ): ?int {
		if ( ! wp_using_ext_object_cache() ) {
			return null;
		}
		$seq = wp_cache_get( self::key( $scope ), self::GROUP, true );
		return false === $seq ? null : (int) $seq;
	}

	/**
	 * Cache key of a scope.
	 *
	 * @param int $scope Location id.
	 */
	private static function key( int $scope ): string {
		return 'scope_' . $scope;
	}
}
