<?php
/**
 * What an Operator App request answers with.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Operator;

/**
 * A description of the response, not its body (ADR-001 §3): OperatorApp::send() redirects, includes a
 * template that escapes as it prints, or streams a file. No built body is ever echoed.
 */
final class ShellResponse {

	public const REDIRECT = 'redirect';
	public const TEMPLATE = 'template';
	public const FILE     = 'file';
	public const EMPTY    = 'empty';

	/**
	 * Creates the response.
	 *
	 * @param string                $kind    REDIRECT, TEMPLATE, FILE or EMPTY.
	 * @param int                   $status  HTTP status.
	 * @param array<string, string> $headers Headers to send.
	 * @param string                $target  Redirect URL, template path or file path ('' for EMPTY).
	 * @param array<string, mixed>  $vars    Template variables.
	 */
	private function __construct(
		public readonly string $kind,
		public readonly int $status,
		public readonly array $headers,
		public readonly string $target,
		public readonly array $vars = array(),
	) {
	}

	/**
	 * A redirect.
	 *
	 * @param string $url    Same-site URL.
	 * @param int    $status 302 by default.
	 */
	public static function redirect( string $url, int $status = 302 ): self {
		return new self( self::REDIRECT, $status, array(), $url );
	}

	/**
	 * An HTML page from a template.
	 *
	 * @param int                   $status   HTTP status.
	 * @param string                $template Template path.
	 * @param array<string, mixed>  $vars     Available to the template as `$wc_ops_core_shell`.
	 * @param array<string, string> $headers  Extra headers.
	 */
	public static function template( int $status, string $template, array $vars, array $headers = array() ): self {
		return new self( self::TEMPLATE, $status, array( 'Content-Type' => 'text/html; charset=utf-8' ) + $headers, $template, $vars );
	}

	/**
	 * A local file sent as is.
	 *
	 * @param string                $path    File path.
	 * @param array<string, string> $headers Headers, including its content type.
	 */
	public static function file( string $path, array $headers ): self {
		return new self( self::FILE, 200, $headers, $path );
	}

	/**
	 * A status with no body.
	 *
	 * @param int $status HTTP status.
	 */
	public static function empty( int $status ): self {
		return new self( self::EMPTY, $status, array(), '' );
	}
}
