<?php
/**
 * Cleans the data that add-ons return through the extension hooks (ADR-056).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Extensions;

/**
 * The plugin's apps render generic shapes that filters may extend: payment options, a payment summary, extra
 * actions, flags, day-close sections and a late-cancel quote. Every value a filter returns passes through here
 * before it reaches a response, so an add-on can only add well-formed text, decimal money and REST paths.
 * Money stays a decimal string (never a float); its display text is built here in the store currency.
 */
final class ExtensionData {

	/** Tones a flag or an action may carry. */
	public const TONES = array( 'info', 'success', 'warning', 'danger' );

	/**
	 * A decimal money string at the store's precision (`40.00`); zero for anything else, floats included.
	 *
	 * @param mixed $value Amount.
	 */
	public static function money( mixed $value ): string {
		$value = is_string( $value ) || is_int( $value ) ? trim( (string) $value ) : '';
		if ( 1 !== preg_match( '/^-?\d+(\.\d+)?$/', $value ) ) {
			$value = '0';
		}
		return (string) wc_format_decimal( $value, wc_get_price_decimals() );
	}

	/**
	 * The sum of non-negative decimal strings at the store's precision, without floats.
	 *
	 * @param string ...$amounts Decimals, e.g. "40.5".
	 */
	public static function sum( string ...$amounts ): string {
		$decimals = wc_get_price_decimals();
		$total    = 0;
		foreach ( $amounts as $amount ) {
			$parts  = explode( '.', self::money( $amount ) . '.' );
			$frac   = substr( str_pad( $parts[1], $decimals, '0' ), 0, $decimals );
			$total += abs( (int) $parts[0] ) * ( 10 ** $decimals ) + (int) $frac;
		}
		$whole = intdiv( $total, 10 ** $decimals );
		$part  = str_pad( (string) ( $total % ( 10 ** $decimals ) ), $decimals, '0', STR_PAD_LEFT );
		return $decimals > 0 ? "{$whole}.{$part}" : (string) $whole;
	}

	/**
	 * Plain-text price in the store currency.
	 *
	 * @param string $amount Decimal.
	 */
	public static function price( string $amount ): string {
		// Display only: wc_price() takes a float; the amount itself stays a string everywhere else.
		return html_entity_decode( wp_strip_all_tags( wc_price( (float) $amount ) ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * A short plain-text string.
	 *
	 * @param mixed $value Value.
	 * @param int   $max   Most characters kept.
	 */
	public static function text( mixed $value, int $max = 200 ): string {
		return is_string( $value ) ? mb_substr( sanitize_text_field( $value ), 0, $max ) : '';
	}

	/**
	 * Plain-text lines.
	 *
	 * @param mixed $value List of strings.
	 * @return string[]
	 */
	public static function lines( mixed $value ): array {
		$lines = array();
		foreach ( is_array( $value ) ? $value : array() as $line ) {
			$line = self::text( $line, 500 );
			if ( '' !== $line ) {
				$lines[] = $line;
			}
		}
		return array_slice( $lines, 0, 10 );
	}

	/**
	 * Money lines: label and amount.
	 *
	 * @param mixed $value List of {label, amount}.
	 * @return array<int, array{label: string, amount: string, amountText: string}>
	 */
	public static function money_lines( mixed $value ): array {
		$lines = array();
		foreach ( is_array( $value ) ? $value : array() as $line ) {
			if ( ! is_array( $line ) ) {
				continue;
			}
			$label = self::text( $line['label'] ?? '' );
			if ( '' === $label ) {
				continue;
			}
			$amount  = self::money( $line['amount'] ?? '0' );
			$lines[] = array(
				'label'      => $label,
				'amount'     => $amount,
				'amountText' => self::price( $amount ),
			);
		}
		return array_slice( $lines, 0, 20 );
	}

	/**
	 * Payment options for a booking (`logicweft_salon/payment/options`).
	 *
	 * @param mixed $value List of {id, label, amount, balance, notes}.
	 * @return array<int, array{id: string, label: string, amount: string, amountText: string, balance: string, balanceText: string, notes: string[]}>
	 */
	public static function options( mixed $value ): array {
		$options = array();
		foreach ( is_array( $value ) ? $value : array() as $option ) {
			if ( ! is_array( $option ) ) {
				continue;
			}
			$id = is_string( $option['id'] ?? null ) ? sanitize_key( $option['id'] ) : '';
			if ( '' === $id || strlen( $id ) > 32 || isset( $options[ $id ] ) ) {
				continue;
			}
			$amount         = self::money( $option['amount'] ?? '0' );
			$balance        = self::money( $option['balance'] ?? '0' );
			$options[ $id ] = array(
				'id'          => $id,
				'label'       => self::text( $option['label'] ?? '' ),
				'amount'      => $amount,
				'amountText'  => self::price( $amount ),
				'balance'     => $balance,
				'balanceText' => self::price( $balance ),
				'notes'       => self::lines( $option['notes'] ?? array() ),
			);
		}
		return array_values( $options );
	}

	/**
	 * A payment summary (`logicweft_salon/payment/summary`).
	 *
	 * @param mixed $value {paid, due, lines, notes, payUrl}.
	 * @return array{paid: string, paidText: string, due: string, dueText: string, lines: array<int, array{label: string, amount: string, amountText: string}>, notes: string[], payUrl: string}
	 */
	public static function summary( mixed $value ): array {
		$value = is_array( $value ) ? $value : array();
		$paid  = self::money( $value['paid'] ?? '0' );
		$due   = self::money( $value['due'] ?? '0' );
		$url   = is_string( $value['payUrl'] ?? null ) ? esc_url_raw( $value['payUrl'], array( 'https', 'http' ) ) : '';
		return array(
			'paid'     => $paid,
			'paidText' => self::price( $paid ),
			'due'      => $due,
			'dueText'  => self::price( $due ),
			'lines'    => self::money_lines( $value['lines'] ?? array() ),
			'notes'    => self::lines( $value['notes'] ?? array() ),
			'payUrl'   => $url,
		);
	}

	/**
	 * Extra actions on an Operator App card (`logicweft_salon/today/actions`): each is sent to a REST route of the
	 * site with the `wp_rest` nonce. The path is relative to the REST root, e.g. `my-addon/v1/things/5/do`.
	 *
	 * @param mixed $value List of {id, label, path, confirm, reason, tone}.
	 * @return array<int, array{id: string, label: string, path: string, confirm: string, reason: bool, tone: string}>
	 */
	public static function actions( mixed $value ): array {
		$actions = array();
		foreach ( is_array( $value ) ? $value : array() as $action ) {
			if ( ! is_array( $action ) ) {
				continue;
			}
			$id    = is_string( $action['id'] ?? null ) ? sanitize_key( $action['id'] ) : '';
			$path  = is_string( $action['path'] ?? null ) ? trim( $action['path'], '/' ) : '';
			$label = self::text( $action['label'] ?? '', 60 );
			if ( '' === $id || '' === $label || 1 !== preg_match( '#^[a-z0-9-]+/v\d+(/[A-Za-z0-9_-]+)+$#', $path ) || isset( $actions[ $id ] ) ) {
				continue;
			}
			$tone           = is_string( $action['tone'] ?? null ) && in_array( $action['tone'], self::TONES, true ) ? $action['tone'] : 'info';
			$actions[ $id ] = array(
				'id'      => $id,
				'label'   => $label,
				'path'    => $path,
				'confirm' => self::text( $action['confirm'] ?? '', 300 ),
				'reason'  => true === ( $action['reason'] ?? false ),
				'tone'    => $tone,
			);
		}
		return array_slice( array_values( $actions ), 0, 6 );
	}

	/**
	 * Flags on a client (`logicweft_salon/client/flags`).
	 *
	 * @param mixed $value List of {id, label, tone}.
	 * @return array<int, array{id: string, label: string, tone: string}>
	 */
	public static function flags( mixed $value ): array {
		$flags = array();
		foreach ( is_array( $value ) ? $value : array() as $flag ) {
			if ( ! is_array( $flag ) ) {
				continue;
			}
			$id    = is_string( $flag['id'] ?? null ) ? sanitize_key( $flag['id'] ) : '';
			$label = self::text( $flag['label'] ?? '', 80 );
			if ( '' === $id || '' === $label || isset( $flags[ $id ] ) ) {
				continue;
			}
			$flags[ $id ] = array(
				'id'    => $id,
				'label' => $label,
				'tone'  => is_string( $flag['tone'] ?? null ) && in_array( $flag['tone'], self::TONES, true ) ? $flag['tone'] : 'info',
			);
		}
		return array_slice( array_values( $flags ), 0, 6 );
	}

	/**
	 * Extra day-close sections (`logicweft_salon/day_close/sections`).
	 *
	 * @param mixed $value List of {id, label, rows, note}.
	 * @return array<int, array{id: string, label: string, rows: array<int, array{label: string, amount: string, amountText: string}>, note: string}>
	 */
	public static function sections( mixed $value ): array {
		$sections = array();
		foreach ( is_array( $value ) ? $value : array() as $section ) {
			if ( ! is_array( $section ) ) {
				continue;
			}
			$id    = is_string( $section['id'] ?? null ) ? sanitize_key( $section['id'] ) : '';
			$label = self::text( $section['label'] ?? '' );
			if ( '' === $id || '' === $label || isset( $sections[ $id ] ) ) {
				continue;
			}
			$sections[ $id ] = array(
				'id'    => $id,
				'label' => $label,
				'rows'  => self::money_lines( $section['rows'] ?? array() ),
				'note'  => self::text( $section['note'] ?? '', 500 ),
			);
		}
		return array_slice( array_values( $sections ), 0, 10 );
	}

	/**
	 * A late-cancel quote (`logicweft_salon/manage/late_cancel`).
	 *
	 * @param mixed $value {allowed, feeText, note}.
	 * @return array{allowed: bool, feeText: string, note: string}
	 */
	public static function late_cancel( mixed $value ): array {
		$value = is_array( $value ) ? $value : array();
		return array(
			'allowed' => true === ( $value['allowed'] ?? false ),
			'feeText' => self::text( $value['feeText'] ?? '', 60 ),
			'note'    => self::text( $value['note'] ?? '', 500 ),
		);
	}

	/**
	 * Extra notification merge fields (`logicweft_salon/notify/merge_fields`): names as keys, plain text values.
	 * Names the plugin already has are dropped, so an add-on can add fields but never change one.
	 *
	 * @param mixed    $value    Name => text.
	 * @param string[] $reserved The plugin's own names.
	 * @return array<string, string>
	 */
	public static function merge_fields( mixed $value, array $reserved ): array {
		$fields = array();
		foreach ( is_array( $value ) ? $value : array() as $name => $text ) {
			$key = is_string( $name ) ? sanitize_key( $name ) : '';
			if ( '' === $key || $key !== $name || in_array( $key, $reserved, true ) || ! is_scalar( $text ) ) {
				continue;
			}
			$fields[ $key ] = sanitize_textarea_field( (string) $text );
		}
		return $fields;
	}
}
