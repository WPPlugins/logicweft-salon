<?php
/**
 * What an add-on accepts with a slot search or a booking.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Booking;

use LogicException;
use LogicWeft\Salon\Vendor\WcOpsCore\Input\Input;

/**
 * ADR-070 §1. The booking widget sends an `options` object with the slot search (`GET public/slots`) and the booking
 * (the Store API extension data): a party size, a repeat rule, a class session, a waitlist hold. Free keeps none of
 * its own; an add-on declares each key and its field (the Input helper's types) through
 * `logicweft_salon/booking/options`, and every leaf is sanitized against that schema at the edge. Unknown keys are
 * dropped, so without an add-on the options are always empty.
 */
final class BookingOptions {

	/** Most keys an add-on may declare. */
	public const MAX_KEYS = 20;

	/** The Input helper's field types. */
	private const TYPES = array( 'text', 'textarea', 'key', 'email', 'url', 'int', 'float', 'decimal', 'bool', 'object', 'list', 'json' );

	/** Most bytes of the JSON the slot search takes. */
	public const MAX_BYTES = 4096;

	/**
	 * The declared fields, key => Input field; keys are short keys, fields with an unknown type are left out.
	 *
	 * @return array<string, string|array<string, mixed>>
	 */
	public static function properties(): array {
		/**
		 * Filters the options an add-on accepts with the booking widget's slot search and booking: key => field in
		 * the Input helper's terms (`int`, `key`, `text`, `bool`, `object`, `list`…, with `min`, `max`, `enum`,
		 * `properties`, `items`). Each leaf the widget sends is sanitized against it; the result reaches
		 * `logicweft_salon/booking/search` and `logicweft_salon/booking/plan` in the request's `options`.
		 *
		 * @since 1.5.0
		 *
		 * @param array $properties Key => field; empty in Free.
		 */
		$declared = apply_filters( 'logicweft_salon/booking/options', array() );
		$out      = array();
		foreach ( (array) $declared as $key => $field ) {
			if ( ! is_string( $key ) || 1 !== preg_match( '/^[a-z][a-z0-9_]{0,31}$/', $key ) || count( $out ) >= self::MAX_KEYS || ! self::known( $field ) ) {
				continue;
			}
			$out[ $key ] = $field;
		}
		return $out;
	}

	/**
	 * The options as one object field.
	 *
	 * @return array<string, mixed>
	 */
	public static function field(): array {
		return array(
			'type'       => 'object',
			'properties' => self::properties(),
		);
	}

	/**
	 * Sanitizes decoded options; an invalid leaf drops the whole value.
	 *
	 * @param mixed $raw Decoded options from the request.
	 * @return array<string, mixed>|null The options, or null when a leaf is invalid.
	 */
	public static function sanitize( mixed $raw ): ?array {
		if ( null === $raw || array() === $raw || '' === $raw ) {
			return array();
		}
		$properties = self::properties();
		if ( array() === $properties ) {
			return array();
		}
		try {
			$result = Input::sanitize( $raw, self::field() );
		} catch ( LogicException ) {
			return array();
		}
		if ( ! $result->ok() ) {
			return null;
		}
		return is_array( $result->value ) ? array_filter( $result->value, static fn( mixed $value ): bool => null !== $value ) : array();
	}

	/**
	 * Whether a declared field has types the Input helper knows, all the way down.
	 *
	 * @param mixed $field Field.
	 * @param int   $depth How deep in the schema.
	 */
	private static function known( mixed $field, int $depth = 0 ): bool {
		$type = is_string( $field ) ? $field : ( is_array( $field ) && is_string( $field['type'] ?? null ) ? $field['type'] : '' );
		if ( $depth > 4 || ! in_array( $type, self::TYPES, true ) ) {
			return false;
		}
		if ( ! is_array( $field ) ) {
			return true;
		}
		foreach ( 'object' === $type ? (array) ( $field['properties'] ?? array() ) : array() as $property ) {
			if ( ! self::known( $property, $depth + 1 ) ) {
				return false;
			}
		}
		if ( 'list' === $type && isset( $field['items'] ) ) {
			return self::known( $field['items'], $depth + 1 );
		}
		if ( 'json' === $type && isset( $field['schema'] ) ) {
			return self::known( $field['schema'], $depth + 1 );
		}
		return true;
	}
}
