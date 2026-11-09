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

	/** What a checkout action may ask for. */
	public const INPUTS = array( 'none', 'code', 'amount' );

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
			$base = self::action( $action );
			if ( null === $base || isset( $actions[ $base['id'] ] ) ) {
				continue;
			}
			// The 1.1.0 shape, in its order: id, label, path, confirm, reason, tone.
			$actions[ $base['id'] ] = array(
				'id'      => $base['id'],
				'label'   => $base['label'],
				'path'    => $base['path'],
				'confirm' => $base['confirm'],
				'reason'  => true === ( $action['reason'] ?? false ),
				'tone'    => $base['tone'],
			);
		}
		return array_slice( array_values( $actions ), 0, 6 );
	}

	/**
	 * Actions on a counter checkout ticket (`logicweft_salon/checkout/actions`): like Today actions, but each may ask
	 * for an input (a code or an amount) instead of a reason.
	 *
	 * @param mixed $value List of {id, label, path, confirm, tone, input}.
	 * @return array<int, array{id: string, label: string, path: string, confirm: string, tone: string, input: array{type: string, label: string, hint: string, max: string, maxText: string, mode: string}}>
	 */
	public static function ticket_actions( mixed $value ): array {
		$actions = array();
		foreach ( is_array( $value ) ? $value : array() as $action ) {
			$base = self::action( $action );
			if ( null === $base || isset( $actions[ $base['id'] ] ) ) {
				continue;
			}
			$actions[ $base['id'] ] = $base + array( 'input' => self::input( is_array( $action ) ? ( $action['input'] ?? null ) : null ) );
		}
		return array_slice( array_values( $actions ), 0, 8 );
	}

	/**
	 * What an action asks for before it posts: nothing, a code, or an amount up to a maximum.
	 *
	 * @param mixed $value {type, label, hint, max}.
	 * @return array{type: string, label: string, hint: string, max: string, maxText: string, mode: string}
	 */
	public static function input( mixed $value ): array {
		$value = is_array( $value ) ? $value : array();
		$type  = is_string( $value['type'] ?? null ) && in_array( $value['type'], self::INPUTS, true ) ? $value['type'] : 'none';
		$max   = 'amount' === $type ? self::money( $value['max'] ?? '0' ) : '';
		return array(
			'type'    => $type,
			'label'   => 'none' === $type ? '' : self::text( $value['label'] ?? '', 80 ),
			'hint'    => 'none' === $type ? '' : self::text( $value['hint'] ?? '', 200 ),
			'max'     => $max,
			'maxText' => '' === $max ? '' : self::price( $max ),
			// A code is digits unless the add-on says it has letters (a gift card): the keyboard follows it.
			'mode'    => 'code' === $type && 'text' === ( $value['mode'] ?? '' ) ? 'text' : 'numeric',
		);
	}

	/**
	 * The parts every action shares, or null when it is not well formed.
	 *
	 * @param mixed $action Action.
	 * @return array{id: string, label: string, path: string, confirm: string, tone: string}|null
	 */
	private static function action( mixed $action ): ?array {
		if ( ! is_array( $action ) ) {
			return null;
		}
		$id    = is_string( $action['id'] ?? null ) ? sanitize_key( $action['id'] ) : '';
		$path  = is_string( $action['path'] ?? null ) ? trim( $action['path'], '/' ) : '';
		$label = self::text( $action['label'] ?? '', 60 );
		if ( '' === $id || '' === $label || 1 !== preg_match( '#^[a-z0-9-]+/v\d+(/[A-Za-z0-9_-]+)+$#', $path ) ) {
			return null;
		}
		return array(
			'id'      => $id,
			'label'   => $label,
			'path'    => $path,
			'confirm' => self::text( $action['confirm'] ?? '', 300 ),
			'tone'    => is_string( $action['tone'] ?? null ) && in_array( $action['tone'], self::TONES, true ) ? $action['tone'] : 'info',
		);
	}

	/**
	 * Balances on a client (`logicweft_salon/client/balances`): plain-text rows.
	 *
	 * @param mixed $value List of {id, label, value, note, tone}.
	 * @return array<int, array{id: string, label: string, value: string, note: string, tone: string}>
	 */
	public static function balances( mixed $value ): array {
		$rows = array();
		foreach ( is_array( $value ) ? $value : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$id    = is_string( $row['id'] ?? null ) ? sanitize_key( $row['id'] ) : '';
			$label = self::text( $row['label'] ?? '', 80 );
			if ( '' === $id || '' === $label || isset( $rows[ $id ] ) ) {
				continue;
			}
			$rows[ $id ] = array(
				'id'    => $id,
				'label' => $label,
				'value' => self::text( $row['value'] ?? '', 80 ),
				'note'  => self::text( $row['note'] ?? '', 200 ),
				'tone'  => is_string( $row['tone'] ?? null ) && in_array( $row['tone'], self::TONES, true ) ? $row['tone'] : 'info',
			);
		}
		return array_slice( array_values( $rows ), 0, 12 );
	}

	/**
	 * An add-on's answer to the slot search (`logicweft_salon/booking/search`): only the asked dates, in order, each
	 * with starts that have a valid start and end (ISO 8601, end after start) and staff ids.
	 *
	 * @param mixed  $value List of {date, slots: [{start, end, staff}]}.
	 * @param string $from  First date asked for, "Y-m-d".
	 * @param int    $days  Number of dates asked for.
	 * @return array<int, array{date: string, slots: array<int, array{start: string, end: string, staff: int[]}>}>
	 */
	public static function days( mixed $value, string $from, int $days ): array {
		$asked = array();
		$first = strtotime( $from . ' 12:00:00 UTC' );
		for ( $i = 0; false !== $first && $i < $days; $i++ ) {
			$asked[ gmdate( 'Y-m-d', $first + $i * DAY_IN_SECONDS ) ] = array();
		}
		foreach ( is_array( $value ) ? $value : array() as $day ) {
			$date = is_array( $day ) && is_string( $day['date'] ?? null ) ? $day['date'] : '';
			if ( ! array_key_exists( $date, $asked ) ) {
				continue;
			}
			foreach ( array_slice( is_array( $day['slots'] ?? null ) ? $day['slots'] : array(), 0, 300 ) as $slot ) {
				$start = is_array( $slot ) && is_string( $slot['start'] ?? null ) ? strtotime( $slot['start'] ) : false;
				$end   = is_array( $slot ) && is_string( $slot['end'] ?? null ) ? strtotime( $slot['end'] ) : false;
				if ( false === $start || false === $end || $end <= $start ) {
					continue;
				}
				$asked[ $date ][] = array(
					'start' => gmdate( 'c', $start ),
					'end'   => gmdate( 'c', $end ),
					'staff' => array_values( array_unique( array_filter( array_map( 'intval', is_array( $slot['staff'] ?? null ) ? $slot['staff'] : array() ), static fn( int $id ): bool => $id > 0 ) ) ),
				);
			}
		}
		$out = array();
		foreach ( $asked as $date => $slots ) {
			$out[] = array(
				'date'  => $date,
				'slots' => $slots,
			);
		}
		return $out;
	}

	/**
	 * An add-on's calendar blocks (`logicweft_salon/calendar/blocks`): read-only spans on the asked dates.
	 *
	 * @param mixed    $value List of {id, date, start, end, staffIds, resourceId, title, meta, tone}.
	 * @param string[] $dates The calendar's dates, "Y-m-d".
	 * @return array<int, array{id: string, date: string, start: int, end: int, staffIds: int[], resourceId: int|null, title: string, meta: string, tone: string}>
	 */
	public static function calendar_blocks( mixed $value, array $dates ): array {
		$out = array();
		foreach ( array_slice( is_array( $value ) ? $value : array(), 0, 300 ) as $block ) {
			$block = is_array( $block ) ? $block : array();
			$id    = sanitize_key( is_string( $block['id'] ?? null ) ? $block['id'] : '' );
			$date  = is_string( $block['date'] ?? null ) ? $block['date'] : '';
			$start = is_int( $block['start'] ?? null ) ? $block['start'] : -1;
			$end   = is_int( $block['end'] ?? null ) ? $block['end'] : -1;
			$title = self::text( $block['title'] ?? '', 120 );
			if ( '' === $id || '' === $title || ! in_array( $date, $dates, true ) || $start < 0 || $end > 1440 || $end <= $start ) {
				continue;
			}
			$room  = is_int( $block['resourceId'] ?? null ) && $block['resourceId'] > 0 ? $block['resourceId'] : null;
			$out[] = array(
				'id'         => 'x-' . substr( $id, 0, 40 ),
				'date'       => $date,
				'start'      => $start,
				'end'        => $end,
				'staffIds'   => array_values( array_unique( array_filter( array_map( 'intval', is_array( $block['staffIds'] ?? null ) ? $block['staffIds'] : array() ), static fn( int $id ): bool => $id > 0 ) ) ),
				'resourceId' => $room,
				'title'      => $title,
				'meta'       => self::text( $block['meta'] ?? '', 200 ),
				'tone'       => in_array( $block['tone'] ?? '', self::TONES, true ) ? (string) $block['tone'] : 'info',
			);
		}
		return $out;
	}

	/**
	 * Plain data for an add-on's own UI in the apps: strings (plain text), integers, booleans and nested lists or
	 * objects, at most four levels and 100 entries each; anything else is dropped.
	 *
	 * @param mixed $value Data.
	 * @param int   $depth Current depth.
	 * @return array<array-key, mixed>
	 */
	public static function extra( mixed $value, int $depth = 0 ): array {
		$out = array();
		foreach ( array_slice( is_array( $value ) ? $value : array(), 0, 100, true ) as $key => $item ) {
			$key = is_int( $key ) ? $key : mb_substr( sanitize_key( (string) $key ), 0, 40 );
			if ( '' === $key ) {
				continue;
			}
			if ( is_bool( $item ) || is_int( $item ) ) {
				$out[ $key ] = $item;
			} elseif ( is_string( $item ) ) {
				$out[ $key ] = self::text( $item, 500 );
			} elseif ( is_array( $item ) && $depth < 3 ) {
				$out[ $key ] = self::extra( $item, $depth + 1 );
			}
		}
		return ( is_array( $value ) && array_is_list( $value ) ) || array() === $out ? array_values( $out ) : $out;
	}

	/**
	 * A course's next session (`logicweft_salon/booking/next`): a date, a plain line and a link on this site.
	 *
	 * @param mixed $value {date, text, url}.
	 * @return array{date: string, text: string, url: string}
	 */
	public static function next( mixed $value ): array {
		$value = is_array( $value ) ? $value : array();
		$date  = is_string( $value['date'] ?? null ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value['date'] ) ? $value['date'] : '';
		$url   = is_string( $value['url'] ?? null ) ? wp_validate_redirect( esc_url_raw( $value['url'], array( 'https', 'http' ) ), '' ) : '';
		$text  = self::text( $value['text'] ?? '', 300 );
		return '' === $text ? array(
			'date' => '',
			'text' => '',
			'url'  => '',
		) : array(
			'date' => $date,
			'text' => $text,
			'url'  => $url,
		);
	}

	/**
	 * An add-on's notification events (`logicweft_salon/notify/events`). Ids the plugin already has are dropped, so
	 * an add-on can add events but never change one.
	 *
	 * @param mixed    $value    List of {id, label, description, subject, heading, text, category}.
	 * @param string[] $reserved The plugin's own event ids.
	 * @return array<string, array{id: string, label: string, description: string, subject: string, heading: string, text: string, category: string}>
	 */
	public static function notify_events( mixed $value, array $reserved ): array {
		$events = array();
		foreach ( is_array( $value ) ? $value : array() as $event ) {
			if ( ! is_array( $event ) ) {
				continue;
			}
			$id    = is_string( $event['id'] ?? null ) ? sanitize_key( $event['id'] ) : '';
			$label = self::text( $event['label'] ?? '', 80 );
			$text  = is_string( $event['text'] ?? null ) ? mb_substr( sanitize_textarea_field( $event['text'] ), 0, 2000 ) : '';
			if ( '' === $id || strlen( $id ) > 32 || '' === $label || '' === $text || in_array( $id, $reserved, true ) || isset( $events[ $id ] ) ) {
				continue;
			}
			$events[ $id ] = array(
				'id'          => $id,
				'label'       => $label,
				'description' => self::text( $event['description'] ?? '', 300 ),
				'subject'     => self::text( $event['subject'] ?? '', 200 ),
				'heading'     => self::text( $event['heading'] ?? '', 200 ),
				'text'        => $text,
				'category'    => 'reminder' === ( $event['category'] ?? '' ) ? 'reminder' : 'transactional',
			);
		}
		return array_slice( $events, 0, 20, true );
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
	 * An add-on's day close checks (`logicweft_salon/day_close/checks`): `{id, label, detail, blocking}`, at most 10.
	 *
	 * @param mixed $value Checks.
	 * @return array<int, array{id: string, label: string, detail: string, blocking: bool}>
	 */
	public static function checks( mixed $value ): array {
		$checks = array();
		foreach ( is_array( $value ) ? $value : array() as $check ) {
			if ( ! is_array( $check ) ) {
				continue;
			}
			$id    = is_string( $check['id'] ?? null ) ? sanitize_key( $check['id'] ) : '';
			$label = self::text( $check['label'] ?? '' );
			if ( '' === $id || '' === $label || isset( $checks[ $id ] ) ) {
				continue;
			}
			$checks[ $id ] = array(
				'id'       => $id,
				'label'    => $label,
				'detail'   => self::text( $check['detail'] ?? '', 500 ),
				'blocking' => true === ( $check['blocking'] ?? false ),
			);
		}
		return array_slice( array_values( $checks ), 0, 10 );
	}

	/**
	 * How an order was paid, part by part (`logicweft_salon/day_close/order_payments`): `{method, label, amount}`
	 * with a short-key method and a decimal-string amount, at most 10.
	 *
	 * @param mixed $value Rows.
	 * @return array<int, array{method: string, label: string, amount: string}>
	 */
	public static function payments( mixed $value ): array {
		$rows = array();
		foreach ( is_array( $value ) ? $value : array() as $row ) {
			$method = is_array( $row ) && is_string( $row['method'] ?? null ) ? sanitize_key( $row['method'] ) : '';
			$amount = is_array( $row ) && is_string( $row['amount'] ?? null ) ? (string) wc_format_decimal( $row['amount'], wc_get_price_decimals() ) : '';
			if ( '' === $method || ! is_numeric( $amount ) || count( $rows ) >= 10 ) {
				continue;
			}
			$rows[] = array(
				'method' => $method,
				'label'  => self::text( $row['label'] ?? $method, 60 ),
				'amount' => $amount,
			);
		}
		return $rows;
	}

	/**
	 * What the day close screen sends for add-ons (`input`): `{key, value}` pairs, already sanitized by the route,
	 * as key => plain text, at most 20.
	 *
	 * @param mixed $value Pairs.
	 * @return array<string, string>
	 */
	public static function close_input( mixed $value ): array {
		$out = array();
		foreach ( is_array( $value ) ? $value : array() as $pair ) {
			$key = is_array( $pair ) && is_string( $pair['key'] ?? null ) ? sanitize_key( $pair['key'] ) : '';
			if ( '' !== $key && count( $out ) < 20 ) {
				$out[ $key ] = self::text( $pair['value'] ?? '', 500 );
			}
		}
		return $out;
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
