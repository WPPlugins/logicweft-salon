<?php
/**
 * A per-client request budget for public routes.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Rest;

use WP_Error;

/**
 * Counts requests per route and client address in a transient that lives one window. The address is hashed, so no
 * IP is stored. Public routes use `__return_true` as their permission_callback and call it at the start of their
 * callback (rest-endpoint skill).
 */
final class RateLimit {

	/**
	 * Creates the limit.
	 *
	 * @param string $route  Short route key, e.g. `menu`.
	 * @param int    $limit  Requests per window; 0 turns the limit off.
	 * @param int    $window Window in seconds.
	 */
	public function __construct(
		private readonly string $route,
		private readonly int $limit,
		private readonly int $window = MINUTE_IN_SECONDS
	) {}

	/**
	 * Counts one request; true while within the budget, else a 429 error.
	 *
	 * @param string $client Client address.
	 * @return true|WP_Error
	 */
	public function hit( string $client ): bool|WP_Error {
		if ( $this->limit < 1 ) {
			return true;
		}
		$key   = 'logicweft_salon_rl_' . $this->route . '_' . substr( hash( 'sha256', wp_salt( 'nonce' ) . $client ), 0, 24 );
		$count = (int) get_transient( $key ) + 1;
		if ( $count > $this->limit ) {
			return new WP_Error( 'logicweft_salon_rate_limited', __( 'Too many requests. Wait a minute and try again.', 'logicweft-salon' ), array( 'status' => 429 ) );
		}
		set_transient( $key, $count, $this->window );
		return true;
	}

	/**
	 * The client address as the web server saw it (proxies' headers are not trusted), or `unknown`.
	 *
	 * @param string $address `REMOTE_ADDR`.
	 */
	public static function client( string $address ): string {
		$valid = filter_var( $address, FILTER_VALIDATE_IP );
		return false === $valid ? 'unknown' : $valid;
	}
}
