<?php
/**
 * Plugin settings.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Settings;

use LogicWeft\Salon\Vendor\WcOpsCore\Input\Input;
use LogicWeft\Salon\Vendor\WcOpsCore\Input\InputResult;

/**
 * Settings stored in one option, with defaults registered through the `logicweft_salon/settings/register` filter
 * (CLAUDE.md: every behaviour has a setting with a default).
 */
final class Settings {

	public const OPTION = 'logicweft_salon_settings';

	/**
	 * Advanced: drop the plugin's tables when it is deleted (spec "Settings", Advanced). Off by default, so
	 * uninstall removes options only and the salon's data stays.
	 */
	public const REMOVE_DATA_ON_UNINSTALL = 'advanced_remove_data_on_uninstall';

	/**
	 * Booking: a new service's duration in minutes (spec "Settings", Booking; ADR-005).
	 */
	public const SERVICE_DURATION = 'booking_service_duration';

	/**
	 * Booking: a new service's buffer before it, in minutes ("buffers default").
	 */
	public const SERVICE_BUFFER_BEFORE = 'booking_buffer_before';

	/**
	 * Booking: a new service's buffer after it, in minutes.
	 */
	public const SERVICE_BUFFER_AFTER = 'booking_buffer_after';

	/**
	 * Booking: whether a new service can be booked online.
	 */
	public const SERVICE_ONLINE_BOOKABLE = 'booking_service_online_bookable';

	/**
	 * Booking: requests a minute one client address may make to the public service menu (ADR-017).
	 */
	public const BOOKING_MENU_RATE_LIMIT = 'booking_menu_rate_limit';

	/**
	 * Booking: minutes between now and the earliest bookable online start (ADR-019).
	 */
	public const BOOKING_LEAD_TIME = 'booking_lead_time';

	/**
	 * Booking: whether a service's or stylist's own lead time applies (ADR-049).
	 */
	public const BOOKING_LEAD_TIME_OVERRIDES = 'booking_lead_time_overrides';

	/**
	 * Booking: how many days ahead clients may book online (ADR-019).
	 */
	public const BOOKING_MAX_DAYS_AHEAD = 'booking_max_days_ahead';

	/**
	 * Booking: minutes between offered start times (ADR-019).
	 */
	public const BOOKING_SLOT_STEP = 'booking_slot_step';

	/**
	 * Booking: who "Anyone" gets, `least_booked`, `round_robin` or `seniority` (ADR-018, ADR-022).
	 */
	public const BOOKING_ANYONE_RULE = 'booking_anyone_rule';

	/**
	 * Booking: the policy the client accepts at step 3, plain text; empty shows a generic sentence (ADR-022).
	 */
	public const BOOKING_POLICY_TEXT = 'booking_policy_text';

	/**
	 * General: the page holding the booking block, created by the setup wizard (ADR-042); 0 for none.
	 */
	public const BOOKING_PAGE_ID = 'general_booking_page_id';

	/**
	 * Operator App: the app's URL slug, `/salon-app/` by default (ADR-014).
	 */
	public const OPERATOR_APP_SLUG = 'operator_app_slug';

	/**
	 * Operator App: play a sound when a new online booking reaches the Today board (ADR-016).
	 */
	public const OPERATOR_NEW_BOOKING_SOUND = 'operator_new_booking_sound';

	/**
	 * Where wc-ops-core stores the slug and rule version it built the app's rewrite rules for.
	 */
	public const OPERATOR_REWRITE_OPTION = 'logicweft_salon_rewrite_version';

	/**
	 * The settings schema: key => field (ADR-039). A field has `tab`, `label`, `help`, `default`, `control`, `input`
	 * (the Input field its stored value is sanitized by) and optionally `options`, `pattern` and `operator`.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function schema(): array {
		$base = Schema::fields();
		/**
		 * Filters the registered settings: key => field (see Settings::schema()). A bare value for a key is read as
		 * its default.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, mixed> $schema Setting key => field.
		 */
		$filtered = (array) apply_filters( 'logicweft_salon/settings/register', $base );
		$schema   = array();
		foreach ( $filtered as $key => $field ) {
			$schema[ (string) $key ] = self::field( $field, $base[ $key ] ?? null );
		}
		return $schema + $base;
	}

	/**
	 * Every setting's default.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array_map( static fn( array $field ): mixed => $field['default'], self::schema() );
	}

	/**
	 * One setting, its default when unset.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public static function get( string $key ) {
		$stored = get_option( self::OPTION, array() );
		if ( is_array( $stored ) && array_key_exists( $key, $stored ) ) {
			return $stored[ $key ];
		}
		return self::defaults()[ $key ] ?? null;
	}

	/**
	 * Every registered setting's value.
	 *
	 * @return array<string, mixed>
	 */
	public static function all(): array {
		$stored   = get_option( self::OPTION, array() );
		$defaults = self::defaults();
		return array_intersect_key( is_array( $stored ) ? $stored : array(), $defaults ) + $defaults;
	}

	/**
	 * Sanitizes stored-shape values by the schema: unknown keys are dropped.
	 *
	 * @param array<array-key, mixed>                  $values Values.
	 * @param array<string, array<string, mixed>>|null $schema Fields to read; every field by default.
	 * @return array{values: array<string, mixed>, errors: array<string, string>}
	 */
	public static function sanitize( array $values, ?array $schema = null ): array {
		$schema = $schema ?? self::schema();
		$result = Input::fields( $values, array_map( static fn( array $field ): mixed => $field['input'], $schema ) );
		$clean  = is_array( $result->value ) ? $result->value : array();
		$errors = $result->errors;
		foreach ( $clean as $key => $value ) {
			if ( null === $value ) {
				unset( $clean[ $key ] );
				continue;
			}
			if ( ! self::valid( $value, $schema[ $key ] ) ) {
				$errors[ (string) $key ] = InputResult::FORMAT;
				unset( $clean[ $key ] );
			}
		}
		foreach ( array_keys( $errors ) as $path ) {
			unset( $clean[ explode( '.', (string) $path )[0] ] );
		}
		return array(
			'values' => $clean,
			'errors' => $errors,
		);
	}

	/**
	 * Stores values over the saved ones.
	 *
	 * @param array<string, mixed> $values Sanitized values.
	 */
	public static function save( array $values ): void {
		$stored = get_option( self::OPTION, array() );
		update_option( self::OPTION, $values + ( is_array( $stored ) ? $stored : array() ) );
	}

	/**
	 * Puts every setting back to its default.
	 */
	public static function reset(): void {
		delete_option( self::OPTION );
	}

	/**
	 * The values the Operator App reads (fields marked `operator`).
	 *
	 * @return array<string, mixed>
	 */
	public static function operator_values(): array {
		$keys = array_keys( array_filter( self::schema(), static fn( array $field ): bool => ! empty( $field['operator'] ) ) );
		return array_intersect_key( self::all(), array_flip( $keys ) );
	}

	/**
	 * Checks what Input cannot: time formats and time ranges.
	 *
	 * @param mixed                $value Sanitized value.
	 * @param array<string, mixed> $field Field.
	 */
	private static function valid( mixed $value, array $field ): bool {
		if ( isset( $field['pattern'] ) && ( ! is_string( $value ) || 1 !== preg_match( (string) $field['pattern'], $value ) ) ) {
			return false;
		}
		$pair = static fn( mixed $range ): bool => is_array( $range ) && ( array() === $range || ( 2 === count( $range ) && 1 === preg_match( Schema::CLOCK, (string) $range[0] ) && 1 === preg_match( Schema::CLOCK, (string) $range[1] ) && $range[0] < $range[1] ) );
		return match ( $field['control'] ?? '' ) {
			'time_range' => $pair( $value ),
			'week_hours' => is_array( $value ) && array() === array_filter( $value, static fn( mixed $range ): bool => ! $pair( $range ) || array() === $range ),
			default      => true,
		};
	}

	/**
	 * A registered entry as a full field.
	 *
	 * @param mixed                     $entry Field, or a bare default.
	 * @param array<string, mixed>|null $base  The schema's own field for the key.
	 * @return array<string, mixed>
	 */
	private static function field( mixed $entry, ?array $base ): array {
		if ( is_array( $entry ) && isset( $entry['control'], $entry['input'] ) && array_key_exists( 'default', $entry ) ) {
			return $entry + array(
				'tab'      => Schema::TAB_ADVANCED,
				'label'    => '',
				'help'     => '',
				'operator' => false,
			);
		}
		if ( null !== $base ) {
			return array( 'default' => $entry ) + $base;
		}
		return array(
			'tab'      => Schema::TAB_ADVANCED,
			'default'  => $entry,
			'control'  => 'none',
			'input'    => match ( true ) {
				is_bool( $entry ) => 'bool',
				is_int( $entry )  => 'int',
				is_array( $entry ) => array(
					'type'  => 'list',
					'items' => 'text',
				),
				default           => 'textarea',
			},
			'label'    => '',
			'help'     => '',
			'operator' => false,
		);
	}
}
