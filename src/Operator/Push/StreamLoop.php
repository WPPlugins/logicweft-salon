<?php
/**
 * What an SSE stream says, and when.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Operator\Push;

/**
 * The stream's timing (ADR-041) without output or clock, so it is tested without a server: `hello`, then
 * `changes` each time the scope moves past what the client has, `ping` every 10 s, closed after `$seconds`.
 */
final class StreamLoop {

	public const HELLO   = 'hello';
	public const CHANGES = 'changes';
	public const PING    = 'ping';

	public const PING_SECONDS = 10;

	/**
	 * Runs one stream.
	 *
	 * @param int                         $since   Sequence number the client has.
	 * @param int                         $seconds How long to stay open.
	 * @param callable(): int             $latest  The scope's latest sequence number.
	 * @param callable(string, int): bool $emit   Sends a frame; false when the client went away.
	 * @param callable(): void            $wait    Waits one second.
	 */
	public static function run( int $since, int $seconds, callable $latest, callable $emit, callable $wait ): void {
		$seq = $latest();
		if ( ! $emit( self::HELLO, $seq ) ) {
			return;
		}
		$known = $since;
		for ( $second = 0; $second <= $seconds; $second++ ) {
			if ( $second > 0 ) {
				$wait();
				$seq = $latest();
			}
			if ( $seq > $known ) {
				$known = $seq;
				if ( ! $emit( self::CHANGES, $seq ) ) {
					return;
				}
			} elseif ( $second > 0 && 0 === $second % self::PING_SECONDS && ! $emit( self::PING, $seq ) ) {
				return;
			}
		}
	}
}
