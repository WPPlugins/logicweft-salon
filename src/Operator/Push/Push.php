<?php
/**
 * Optional SSE live updates for the Operator App.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Operator\Push;

use LogicWeft\Salon\Locations\LocationRepository;
use LogicWeft\Salon\Operator\App;
use LogicWeft\Salon\Operator\EventRepository;
use LogicWeft\Salon\Settings\PushSettings;
use LogicWeft\Salon\Staff\Role;
use LogicWeft\Salon\Vendor\WcOpsCore\Input\Input;
use LogicWeft\Salon\Vendor\WcOpsCore\Operator\Feed\NullTransport;
use LogicWeft\Salon\Vendor\WcOpsCore\Operator\Feed\PushTransport;
use WP_Error;
use WP_REST_Request;

/**
 * The setting, the host check, the transport and `GET logicweft-salon/v1/stream` (ADR-041).
 */
final class Push {

	/**
	 * Hooks the route, the Site Health test and the setting.
	 */
	public static function register(): void {
		PushSettings::register();
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		add_filter( 'site_status_tests', array( self::class, 'health_tests' ) );
	}

	/**
	 * Whether SSE is in use: the owner turned it on and the host can hold a stream.
	 */
	public static function enabled(): bool {
		return PushSettings::sse() && array() === HostCheck::problems( HostCheck::facts() );
	}

	/**
	 * The transport events are published to; Pro may swap it through `logicweft_salon/operator/push_transport`.
	 */
	public static function transport(): PushTransport {
		$default = self::enabled() ? new SseTransport() : new NullTransport();
		/**
		 * Filters the Operator App push transport (ADR-041); Pro may return Pusher or Ably.
		 *
		 * @since 1.0.0
		 *
		 * @param PushTransport $default SseTransport when SSE is in use, else NullTransport.
		 */
		return apply_filters( 'logicweft_salon/operator/push_transport', $default );
	}

	/**
	 * The app's `push` config: the stream URL when SSE is in use, else null (the app only polls).
	 *
	 * @return array{url: string}|null
	 */
	public static function config(): ?array {
		if ( ! self::enabled() ) {
			return null;
		}
		return array( 'url' => add_query_arg( '_wpnonce', wp_create_nonce( 'wp_rest' ), rest_url( App::REST_NAMESPACE . '/stream' ) ) );
	}

	/**
	 * Registers `GET stream`.
	 */
	public static function routes(): void {
		register_rest_route(
			App::REST_NAMESPACE,
			'/stream',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'stream' ),
				'permission_callback' => array( self::class, 'can' ),
				'args'                => Input::rest_args(
					array(
						'location' => array(
							'type' => 'int',
							'min'  => 0,
						),
						'since'    => array(
							'type' => 'int',
							'min'  => 0,
						),
					)
				),
			)
		);
	}

	/**
	 * The same readers as the change feed: front desk and stylists.
	 */
	public static function can(): bool {
		return current_user_can( Role::CAP_FRONT_DESK ) || current_user_can( Role::CAP_STAFF );
	}

	/**
	 * `GET stream`: 404 when SSE is off, otherwise streams and ends the request.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function stream( WP_REST_Request $request ): WP_Error {
		$id       = (int) $request->get_param( 'location' );
		$location = $id > 0 ? LocationRepository::find( $id ) : LocationRepository::primary();
		if ( ! self::enabled() ) {
			return new WP_Error( 'logicweft_salon_push_off', __( 'Live updates are off; the app polls.', 'logicweft-salon' ), array( 'status' => 404 ) );
		}
		if ( null === $location ) {
			return new WP_Error( 'logicweft_salon_no_location', __( 'That location does not exist.', 'logicweft-salon' ), array( 'status' => 404 ) );
		}
		self::open();
		$scope  = $location->id;
		$events = new EventRepository();
		StreamLoop::run(
			(int) $request->get_param( 'since' ),
			HostCheck::stream_seconds( (int) ini_get( 'max_execution_time' ) ),
			static fn(): int => SseTransport::latest( $scope ) ?? $events->latest_seq( $scope ),
			array( self::class, 'emit' ),
			static function (): void {
				sleep( 1 );
			}
		);
		exit;
	}

	/**
	 * Headers and buffers for a stream.
	 */
	private static function open(): void {
		ignore_user_abort( false );
		while ( ob_get_level() > 0 ) {
			ob_end_flush();
		}
		status_header( 200 );
		nocache_headers();
		header( 'Content-Type: text/event-stream; charset=utf-8' );
		header( 'X-Accel-Buffering: no' );
		echo "retry: 3000\n\n";
		flush();
	}

	/**
	 * Sends one frame; data is only ever an integer.
	 *
	 * @param string $frame StreamLoop frame.
	 * @param int    $seq   Latest sequence number.
	 */
	public static function emit( string $frame, int $seq ): bool {
		if ( StreamLoop::PING === $frame ) {
			echo ": ping\n\n";
		} else {
			echo StreamLoop::HELLO === $frame ? "event: hello\n" : "event: changes\n";
			echo 'data: ' . (int) $seq . "\n\n";
		}
		flush();
		return ! connection_aborted();
	}

	/**
	 * Adds the Site Health test.
	 *
	 * @param array<string, mixed> $tests Tests.
	 * @return array<string, mixed>
	 */
	public static function health_tests( array $tests ): array {
		$tests['direct']['logicweft_salon_push'] = array(
			'label' => __( 'Operator App live updates', 'logicweft-salon' ),
			'test'  => array( self::class, 'health' ),
		);
		return $tests;
	}

	/**
	 * The Site Health result.
	 *
	 * @return array<string, mixed>
	 */
	public static function health(): array {
		$problems = HostCheck::problems( HostCheck::facts() );
		$words    = array(
			HostCheck::DISABLED   => __( 'ignore_user_abort() or flush() is disabled.', 'logicweft-salon' ),
			HostCheck::COMPRESSED => __( 'zlib.output_compression is on, which buffers the stream.', 'logicweft-salon' ),
			HostCheck::CGI        => __( 'PHP runs as plain CGI, which buffers the stream.', 'logicweft-salon' ),
			HostCheck::SHORT      => __( 'max_execution_time is under 15 seconds.', 'logicweft-salon' ),
		);
		$lines    = array();
		foreach ( $problems as $problem ) {
			$lines[] = '<li>' . esc_html( $words[ $problem ] ) . '</li>';
		}
		if ( array() === $problems ) {
			$label       = PushSettings::sse() ? __( 'Operator App live updates are on', 'logicweft-salon' ) : __( 'This host can run Operator App live updates', 'logicweft-salon' );
			$description = __( 'Each open Operator App holds one PHP worker while live updates are on; the app still polls every 30 seconds.', 'logicweft-salon' );
		} else {
			$label       = __( 'This host cannot run Operator App live updates', 'logicweft-salon' );
			$description = PushSettings::sse() ? __( 'Live updates are turned on but cannot run here, so the app polls every 3 seconds.', 'logicweft-salon' ) : __( 'The app polls every 3 seconds, which works on every host.', 'logicweft-salon' );
		}
		return array(
			'label'       => $label,
			'status'      => array() !== $problems && PushSettings::sse() ? 'recommended' : 'good',
			'badge'       => array(
				'label' => __( 'Performance', 'logicweft-salon' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html( $description ) . '</p>' . ( array() === $lines ? '' : '<ul>' . implode( '', $lines ) . '</ul>' ),
			'test'        => 'logicweft_salon_push',
		);
	}
}
