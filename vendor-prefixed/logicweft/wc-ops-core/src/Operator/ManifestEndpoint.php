<?php
/**
 * The web app manifest as a public REST route.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Operator;

use WP_REST_Response;

/**
 * ADR-001 §3: the plugin registers `GET {namespace}/public/manifest` with this as the callback. Browsers fetch
 * a manifest without credentials, so it is a public route (the only kind allowed `__return_true`, and
 * rate-limited like the others); the REST server prints the JSON, so the core echoes nothing.
 */
final class ManifestEndpoint {

	/**
	 * Creates the endpoint.
	 *
	 * @param OperatorApp $app The app whose manifest it serves.
	 */
	public function __construct( private readonly OperatorApp $app ) {
	}

	/**
	 * The route takes no arguments.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function args(): array {
		return array();
	}

	/**
	 * The manifest.
	 */
	public function respond(): WP_REST_Response {
		$response = new WP_REST_Response( $this->app->manifest(), 200 );
		$response->header( 'Cache-Control', 'no-cache' );
		return $response;
	}
}
