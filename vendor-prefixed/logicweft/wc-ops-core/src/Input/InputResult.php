<?php
/**
 * What the input layer made of a request value.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Input;

/**
 * The sanitized value, with every invalid leaf `null`, and the errors by field path (e.g. "groups.0.qty") as reason
 * codes, never words: the plugin words them (ADR-006).
 */
final class InputResult {

	public const TYPE     = 'type';
	public const FORMAT   = 'format';
	public const TOO_LONG = 'too_long';
	public const TOO_MANY = 'too_many';
	public const MIN      = 'min';
	public const MAX      = 'max';
	public const ENUM     = 'enum';
	public const REQUIRED = 'required';
	public const JSON     = 'json';

	/**
	 * Creates the result.
	 *
	 * @param mixed                 $value  Sanitized value.
	 * @param array<string, string> $errors Reason codes by field path ("" for the value itself).
	 */
	public function __construct( public readonly mixed $value, public readonly array $errors = array() ) {
	}

	/**
	 * Whether every leaf was valid.
	 */
	public function ok(): bool {
		return array() === $this->errors;
	}
}
