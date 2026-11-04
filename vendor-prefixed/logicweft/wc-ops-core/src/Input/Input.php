<?php
/**
 * Request values, sanitized leaf by leaf by a declared schema.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Input;

use Closure;
use LogicException;
use WP_Error;

/**
 * ADR-006. Every leaf passes the WordPress sanitizer for its declared type, unknown keys are dropped, and lengths,
 * item counts and JSON size are capped. Input never reads a superglobal: the caller verifies the nonce and the
 * capability, reads each expected field with a WordPress sanitizer (`sanitize_text_field( wp_unslash( … ) )`, or
 * `map_deep()` for arrays), and passes those values here to be validated and typed. WordPress.org's review asks for
 * that per-field reading; never pass a whole superglobal.
 *
 * A field is a type name (`'text'`) or an array with `type` and its options:
 *
 * - `text` (`max` 200), `textarea` (`max` 2000), `key` (`max` 64), `email` (`max` 254), `url` (`max` 2048, http and
 *   https only); `text` and `key` take `enum`;
 * - `int` and `float` (`min`, `max`); `float` is never money;
 * - `decimal`: money, a non-negative decimal string with up to 4 places, returned as a string;
 * - `bool`: true, false, 1, 0 and "1", "0", "true", "false", "yes", "no", "on", "off";
 * - `object` (`properties`; unknown keys dropped), `list` (`items`, `max` 100), `json` (`schema`; `max` 16384 bytes,
 *   depth 16);
 * - any field takes `required`.
 *
 * An invalid leaf becomes null and its path is listed in the result's errors.
 */
final class Input {

	public const MAX_JSON_BYTES = 16384;

	public const MAX_JSON_DEPTH = 16;

	public const MAX_ITEMS = 100;

	private const MAX_LENGTH = array(
		'text'     => 200,
		'textarea' => 2000,
		'key'      => 64,
		'email'    => 254,
		'url'      => 2048,
	);

	private const TYPES = array( 'text', 'textarea', 'key', 'email', 'url', 'int', 'float', 'decimal', 'bool', 'object', 'list', 'json' );

	private const DECIMAL = '/^\d{1,12}(\.\d{1,4})?$/';

	private const BOOLS = array(
		'1'     => true,
		'0'     => false,
		'true'  => true,
		'false' => false,
		'yes'   => true,
		'no'    => false,
		'on'    => true,
		'off'   => false,
	);

	/**
	 * Validates only the declared fields of what the caller passes (each read and sanitized after its nonce check).
	 * Absent fields stay absent unless required.
	 *
	 * @param array<array-key, mixed>                    $source Unslashed request values.
	 * @param array<string, string|array<string, mixed>> $schema Field name => field.
	 */
	public static function fields( array $source, array $schema ): InputResult {
		return self::sanitize(
			$source,
			array(
				'type'       => 'object',
				'properties' => $schema,
			)
		);
	}

	/**
	 * Sanitizes a value that is already decoded (Store API extension data, a REST arg of type object).
	 *
	 * @param mixed                       $value Value.
	 * @param string|array<string, mixed> $field Field.
	 */
	public static function sanitize( mixed $value, string|array $field ): InputResult {
		$errors = array();
		$clean  = self::value( $value, self::field( $field ), '', $errors );
		return new InputResult( $clean, $errors );
	}

	/**
	 * Decodes JSON (at most 16 KB and depth 16 unless the field says otherwise), then sanitizes it.
	 *
	 * @param string                      $raw   Unslashed JSON.
	 * @param string|array<string, mixed> $field Field for the decoded value.
	 */
	public static function json( string $raw, string|array $field ): InputResult {
		return self::sanitize(
			$raw,
			array(
				'type'   => 'json',
				'schema' => $field,
			)
		);
	}

	/**
	 * The same fields as REST route args. The callbacks run Input, so a route and a form share one schema; the type
	 * keywords describe the route.
	 *
	 * @param array<string, string|array<string, mixed>> $schema Field name => field.
	 * @param Closure(string, string): string|null       $words  The plugin's words for a path and reason; "path: reason" by default.
	 * @return array<string, array<string, mixed>>
	 */
	public static function rest_args( array $schema, ?Closure $words = null ): array {
		$args = array();
		foreach ( $schema as $name => $field ) {
			$field         = self::field( $field );
			$args[ $name ] = self::rest_schema( $field ) + array(
				'required'          => (bool) ( $field['required'] ?? false ),
				'sanitize_callback' => static fn( mixed $value ): mixed => self::sanitize( $value, $field )->value,
				'validate_callback' => static function ( mixed $value ) use ( $field, $name, $words ): bool|WP_Error {
					$result = self::sanitize( $value, $field );
					if ( $result->ok() ) {
						return true;
					}
					$messages = array();
					foreach ( $result->errors as $path => $reason ) {
						$full       = '' === $path ? $name : "{$name}.{$path}";
						$messages[] = null === $words ? "{$full}: {$reason}" : $words( $full, $reason );
					}
					return new WP_Error( 'rest_invalid_param', implode( ' ', $messages ), array( 'errors' => $result->errors ) );
				},
			);
		}
		return $args;
	}

	/**
	 * One value, sanitized by its field.
	 *
	 * @param mixed                 $value  Value.
	 * @param array<string, mixed>  $field  Normalized field.
	 * @param string                $path   Path so far.
	 * @param array<string, string> $errors Errors, by reference.
	 */
	private static function value( mixed $value, array $field, string $path, array &$errors ): mixed {
		$clean = match ( $field['type'] ) {
			'object'  => self::object( $value, $field, $path, $errors ),
			'list'    => self::list( $value, $field, $path, $errors ),
			'json'    => self::decode( $value, $field, $path, $errors ),
			'int'     => self::number( $value, $field, true ),
			'float'   => self::number( $value, $field, false ),
			'decimal' => self::decimal( $value ),
			'bool'    => self::boolean( $value ),
			default   => self::string( $value, $field ),
		};
		if ( $clean instanceof Invalid ) {
			$errors[ $path ] = $clean->reason;
			return null;
		}
		return $clean;
	}

	/**
	 * An object: the declared properties only.
	 *
	 * @param mixed                 $value  Value.
	 * @param array<string, mixed>  $field  Field.
	 * @param string                $path   Path.
	 * @param array<string, string> $errors Errors.
	 * @return array<string, mixed>|Invalid
	 */
	private static function object( mixed $value, array $field, string $path, array &$errors ): array|Invalid {
		if ( ! is_array( $value ) || ( array() !== $value && array_is_list( $value ) ) ) {
			return new Invalid( InputResult::TYPE );
		}
		$clean = array();
		foreach ( (array) ( $field['properties'] ?? array() ) as $name => $property ) {
			$property = self::field( $property );
			$at       = '' === $path ? (string) $name : "{$path}.{$name}";
			if ( ! array_key_exists( $name, $value ) ) {
				if ( ! empty( $property['required'] ) ) {
					$errors[ $at ] = InputResult::REQUIRED;
				}
				continue;
			}
			$clean[ $name ] = self::value( $value[ $name ], $property, $at, $errors );
		}
		return $clean;
	}

	/**
	 * A list: each item by the `items` field, at most `max` of them.
	 *
	 * @param mixed                 $value  Value.
	 * @param array<string, mixed>  $field  Field.
	 * @param string                $path   Path.
	 * @param array<string, string> $errors Errors.
	 * @return list<mixed>|Invalid
	 */
	private static function list( mixed $value, array $field, string $path, array &$errors ): array|Invalid {
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			return new Invalid( InputResult::TYPE );
		}
		if ( count( $value ) > (int) ( $field['max'] ?? self::MAX_ITEMS ) ) {
			return new Invalid( InputResult::TOO_MANY );
		}
		$items = self::field( $field['items'] ?? 'text' );
		$clean = array();
		foreach ( $value as $i => $item ) {
			$clean[] = self::value( $item, $items, '' === $path ? (string) $i : "{$path}.{$i}", $errors );
		}
		return $clean;
	}

	/**
	 * JSON: decoded within the size and depth caps, then sanitized by `schema`.
	 *
	 * @param mixed                 $value  Value.
	 * @param array<string, mixed>  $field  Field.
	 * @param string                $path   Path.
	 * @param array<string, string> $errors Errors.
	 */
	private static function decode( mixed $value, array $field, string $path, array &$errors ): mixed {
		if ( ! is_string( $value ) || strlen( $value ) > (int) ( $field['max'] ?? self::MAX_JSON_BYTES ) ) {
			return new Invalid( is_string( $value ) ? InputResult::TOO_LONG : InputResult::TYPE );
		}
		$decoded = json_decode( $value, true, self::MAX_JSON_DEPTH );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			return new Invalid( InputResult::JSON );
		}
		return self::value( $decoded, self::field( $field['schema'] ?? 'text' ), $path, $errors );
	}

	/**
	 * An integer or a float, within `min` and `max`.
	 *
	 * @param mixed                $value   Value.
	 * @param array<string, mixed> $field   Field.
	 * @param bool                 $integer Whether it must be whole.
	 */
	private static function number( mixed $value, array $field, bool $integer ): int|float|Invalid {
		if ( $integer ) {
			if ( is_string( $value ) && 1 === preg_match( '/^-?\d{1,18}$/', $value ) ) {
				$value = (int) $value;
			}
			if ( ! is_int( $value ) ) {
				return new Invalid( InputResult::TYPE );
			}
		} else {
			if ( is_string( $value ) && is_numeric( $value ) ) {
				$value = (float) $value;
			}
			if ( ( ! is_int( $value ) && ! is_float( $value ) ) || ! is_finite( (float) $value ) ) {
				return new Invalid( InputResult::TYPE );
			}
			$value = (float) $value;
		}
		if ( isset( $field['min'] ) && $value < $field['min'] ) {
			return new Invalid( InputResult::MIN );
		}
		if ( isset( $field['max'] ) && $value > $field['max'] ) {
			return new Invalid( InputResult::MAX );
		}
		return $value;
	}

	/**
	 * Money: a non-negative decimal string (a float is refused: money never travels as one).
	 *
	 * @param mixed $value Value.
	 */
	private static function decimal( mixed $value ): string|Invalid {
		if ( is_int( $value ) && $value >= 0 ) {
			return (string) $value;
		}
		if ( ! is_string( $value ) ) {
			return new Invalid( InputResult::TYPE );
		}
		$value = trim( $value );
		return 1 === preg_match( self::DECIMAL, $value ) ? $value : new Invalid( InputResult::FORMAT );
	}

	/**
	 * A boolean from a checkbox, a query flag or JSON.
	 *
	 * @param mixed $value Value.
	 */
	private static function boolean( mixed $value ): bool|Invalid {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( 0 === $value || 1 === $value ) {
			return 1 === $value;
		}
		if ( is_string( $value ) && array_key_exists( strtolower( trim( $value ) ), self::BOOLS ) ) {
			return self::BOOLS[ strtolower( trim( $value ) ) ];
		}
		return new Invalid( InputResult::TYPE );
	}

	/**
	 * Text, textarea, key, email or url, through WordPress's sanitizer for it.
	 *
	 * @param mixed                $value Value.
	 * @param array<string, mixed> $field Field.
	 */
	private static function string( mixed $value, array $field ): string|Invalid {
		if ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
			return new Invalid( InputResult::TYPE );
		}
		$raw   = (string) $value;
		$clean = match ( $field['type'] ) {
			'textarea' => sanitize_textarea_field( $raw ),
			'key'      => sanitize_key( $raw ),
			'email'    => sanitize_email( $raw ),
			'url'      => esc_url_raw( trim( $raw ), array( 'http', 'https' ) ),
			default    => sanitize_text_field( $raw ),
		};
		if ( in_array( $field['type'], array( 'email', 'url' ), true ) && '' !== trim( $raw ) && ( '' === $clean || ( 'email' === $field['type'] && false === is_email( $clean ) ) ) ) {
			return new Invalid( InputResult::FORMAT );
		}
		if ( mb_strlen( $clean ) > (int) ( $field['max'] ?? self::MAX_LENGTH[ $field['type'] ] ) ) {
			return new Invalid( InputResult::TOO_LONG );
		}
		if ( isset( $field['enum'] ) && ! in_array( $clean, (array) $field['enum'], true ) ) {
			return new Invalid( InputResult::ENUM );
		}
		return $clean;
	}

	/**
	 * A field in its array form, its type checked.
	 *
	 * @param mixed $field Type name or field.
	 * @return array<string, mixed>
	 * @throws LogicException On an unknown type.
	 */
	private static function field( mixed $field ): array {
		$field = is_string( $field ) ? array( 'type' => $field ) : $field;
		if ( ! is_array( $field ) || ! in_array( $field['type'] ?? null, self::TYPES, true ) ) {
			throw new LogicException( 'An input field needs a known type.' );
		}
		return $field;
	}

	/**
	 * A field as REST schema keywords, for the route's description.
	 *
	 * @param array<string, mixed> $field Field.
	 * @return array<string, mixed>
	 */
	private static function rest_schema( array $field ): array {
		$schema = match ( $field['type'] ) {
			'int'     => array( 'type' => 'integer' ),
			'float'   => array( 'type' => 'number' ),
			'bool'    => array( 'type' => 'boolean' ),
			'decimal' => array(
				'type'    => 'string',
				'pattern' => substr( self::DECIMAL, 1, -1 ),
			),
			'email'   => array(
				'type'   => 'string',
				'format' => 'email',
			),
			'url'     => array(
				'type'   => 'string',
				'format' => 'uri',
			),
			'object'  => array(
				'type'                 => 'object',
				'properties'           => array_map( static fn( mixed $property ): array => self::rest_schema( self::field( $property ) ), (array) ( $field['properties'] ?? array() ) ),
				'additionalProperties' => false,
			),
			'list'    => array(
				'type'     => 'array',
				'items'    => self::rest_schema( self::field( $field['items'] ?? 'text' ) ),
				'maxItems' => (int) ( $field['max'] ?? self::MAX_ITEMS ),
			),
			default   => array( 'type' => 'string' ),
		};
		if ( in_array( $field['type'], array( 'int', 'float' ), true ) ) {
			if ( isset( $field['min'] ) ) {
				$schema['minimum'] = $field['min'];
			}
			if ( isset( $field['max'] ) ) {
				$schema['maximum'] = $field['max'];
			}
		}
		if ( isset( self::MAX_LENGTH[ $field['type'] ] ) ) {
			$schema['maxLength'] = (int) ( $field['max'] ?? self::MAX_LENGTH[ $field['type'] ] );
		}
		if ( isset( $field['enum'] ) ) {
			$schema['enum'] = $field['enum'];
		}
		return $schema;
	}
}
