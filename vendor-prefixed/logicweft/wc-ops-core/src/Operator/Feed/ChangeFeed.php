<?php
/**
 * The change feed the Operator App polls.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Operator\Feed;

use WP_REST_Request;
use WP_REST_Response;

/**
 * Plattivo ADR-004 and ADR-021 behind a FeedSource (ADR-001 §5). The plugin registers the route in its own
 * namespace with its own capability check and scope, and calls respond():
 *
 * - `ETag: "<latest_seq>"`; a matching `If-None-Match` gets a 304 after only `latest_seq()`;
 * - otherwise up to 200 events and `latest_seq`;
 * - `reset` when `0 < since < pruned_seq()`: the client missed deleted events and refetches everything.
 */
final class ChangeFeed {

	public const PAGE = 200;

	public const MAX_TYPES = 50;

	public const TYPE_PATTERN = '^[a-z_]+\.[a-z_]+$';

	/**
	 * Creates the feed.
	 *
	 * @param FeedSource $source The plugin's events.
	 */
	public function __construct( private readonly FeedSource $source ) {
	}

	/**
	 * REST arguments for `since` and `types`. WordPress's schema callbacks sanitize and validate them against
	 * the declared schema (integer ≥ 0; at most 50 strings shaped `domain.action`).
	 *
	 * @param string $since_description Translated description of `since`.
	 * @param string $types_description Translated description of `types`.
	 * @return array<string, array<string, mixed>>
	 */
	public static function args( string $since_description, string $types_description ): array {
		return array(
			'since' => array(
				'description'       => $since_description,
				'type'              => 'integer',
				'minimum'           => 0,
				'default'           => 0,
				'sanitize_callback' => 'rest_sanitize_request_arg',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'types' => array(
				'description'       => $types_description,
				'type'              => 'array',
				'items'             => array(
					'type'    => 'string',
					'pattern' => self::TYPE_PATTERN,
				),
				'maxItems'          => self::MAX_TYPES,
				'default'           => array(),
				'sanitize_callback' => 'rest_sanitize_request_arg',
				'validate_callback' => 'rest_validate_request_arg',
			),
		);
	}

	/**
	 * The answer for a poll.
	 *
	 * @param int          $scope         Scope the plugin already checked the user may read.
	 * @param int          $since         Sequence number the client has.
	 * @param list<string> $types         Only these types; empty for all.
	 * @param string|null  $if_none_match The client's `If-None-Match`.
	 */
	public function page( int $scope, int $since, array $types, ?string $if_none_match ): FeedResult {
		$latest = $this->source->latest_seq( $scope );
		$etag   = '"' . $latest . '"';
		if ( $if_none_match === $etag ) {
			return new FeedResult( 304, $etag, null );
		}

		return new FeedResult(
			200,
			$etag,
			array(
				'events'     => $since >= $latest ? array() : $this->source->since( $scope, $since, $types, self::PAGE ),
				'latest_seq' => $latest,
				'reset'      => $since > 0 && $since < $this->source->pruned_seq(),
			)
		);
	}

	/**
	 * The REST response for a poll.
	 *
	 * @param WP_REST_Request $request Request with sanitized `since` and `types`.
	 * @param int             $scope   Scope the plugin already checked.
	 */
	public function respond( WP_REST_Request $request, int $scope ): WP_REST_Response {
		$header = $request->get_header( 'if_none_match' );
		$result = $this->page(
			$scope,
			max( 0, (int) $request->get_param( 'since' ) ),
			array_values( array_map( 'strval', (array) $request->get_param( 'types' ) ) ),
			null === $header ? null : (string) $header
		);

		$response = new WP_REST_Response( $result->body, $result->status );
		$response->header( 'ETag', $result->etag );
		$response->header( 'Cache-Control', 'no-cache' );
		return $response;
	}
}
