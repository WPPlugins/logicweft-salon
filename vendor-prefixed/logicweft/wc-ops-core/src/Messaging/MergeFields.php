<?php
/**
 * Values templates can insert.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Messaging;

use Closure;

/**
 * Fields the plugin registers with a resolver over the message (ADR-002 §2), e.g. `client_name`. Text
 * templates write `{client_name}`; WooCommerce emails get them as `{slv_client_name}` placeholders. A
 * settings test send uses each field's sample.
 */
final class MergeFields {

	/**
	 * Fields by name.
	 *
	 * @var array<string, array{resolve: Closure(Message): string, sample: string}>
	 */
	private array $fields = array();

	/**
	 * Registers a field; an invalid name is skipped with a notice.
	 *
	 * @param string                   $name    Lowercase letters, digits, underscores.
	 * @param Closure(Message): string $resolve Its value for a message.
	 * @param string                   $sample  Its value in a test send.
	 */
	public function register( string $name, Closure $resolve, string $sample ): bool {
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{0,40}$/', $name ) ) {
			_doing_it_wrong( __METHOD__, 'A merge field name uses lowercase letters, digits and underscores.', '0.3.0' );
			return false;
		}
		$this->fields[ $name ] = array(
			'resolve' => $resolve,
			'sample'  => $sample,
		);
		return true;
	}

	/**
	 * Registered names.
	 *
	 * @return list<string>
	 */
	public function names(): array {
		return array_keys( $this->fields );
	}

	/**
	 * Every field's value for a message (samples for a test send).
	 *
	 * @param Message $message Message.
	 * @return array<string, string>
	 */
	public function values( Message $message ): array {
		$values = array();
		foreach ( $this->fields as $name => $field ) {
			$values[ $name ] = $message->is_test() ? $field['sample'] : ( $field['resolve'] )( $message );
		}
		return $values;
	}

	/**
	 * The values as WooCommerce placeholders: `{prefix_name}` → value.
	 *
	 * @param string  $prefix  Plugin prefix.
	 * @param Message $message Message.
	 * @return array<string, string>
	 */
	public function placeholders( string $prefix, Message $message ): array {
		$placeholders = array();
		foreach ( $this->values( $message ) as $name => $value ) {
			$placeholders[ '{' . $prefix . '_' . $name . '}' ] = $value;
		}
		return $placeholders;
	}
}
