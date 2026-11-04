<?php
/**
 * Whether this host can hold an SSE stream.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Operator\Push;

/**
 * The host-capability check for SSE (ADR-041): pure over a facts array so it is tested without a server.
 */
final class HostCheck {

	public const DISABLED   = 'disabled';
	public const COMPRESSED = 'compressed';
	public const CGI        = 'cgi';
	public const SHORT      = 'short';

	/**
	 * Below this many seconds of execution time a stream is not worth opening.
	 */
	public const MIN_SECONDS = 15;

	/**
	 * The facts of the running PHP.
	 *
	 * @return array{sapi: string, disabled: string[], compression: bool, max_execution_time: int}
	 */
	public static function facts(): array {
		$disabled = array_filter( array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) ) );
		foreach ( array( 'ignore_user_abort', 'flush' ) as $function ) {
			if ( ! function_exists( $function ) ) {
				$disabled[] = $function;
			}
		}
		return array(
			'sapi'               => PHP_SAPI,
			'disabled'           => array_values( array_unique( $disabled ) ),
			'compression'        => filter_var( ini_get( 'zlib.output_compression' ), FILTER_VALIDATE_BOOLEAN ),
			'max_execution_time' => (int) ini_get( 'max_execution_time' ),
		);
	}

	/**
	 * Why SSE cannot run; empty when it can.
	 *
	 * @param array{sapi: string, disabled: string[], compression: bool, max_execution_time: int} $facts Facts.
	 * @return string[] Reason codes.
	 */
	public static function problems( array $facts ): array {
		$problems = array();
		if ( array() !== array_intersect( array( 'ignore_user_abort', 'flush' ), $facts['disabled'] ) ) {
			$problems[] = self::DISABLED;
		}
		if ( $facts['compression'] ) {
			$problems[] = self::COMPRESSED;
		}
		if ( 'cgi' === $facts['sapi'] ) {
			$problems[] = self::CGI;
		}
		$max = $facts['max_execution_time'];
		if ( $max > 0 && $max < self::MIN_SECONDS ) {
			$problems[] = self::SHORT;
		}
		return $problems;
	}

	/**
	 * How long one stream stays open: 25 s, or 5 s under the time limit.
	 *
	 * @param int $max_execution_time `max_execution_time`, 0 for none.
	 */
	public static function stream_seconds( int $max_execution_time ): int {
		return $max_execution_time > 0 ? max( 5, min( 25, $max_execution_time - 5 ) ) : 25;
	}
}
