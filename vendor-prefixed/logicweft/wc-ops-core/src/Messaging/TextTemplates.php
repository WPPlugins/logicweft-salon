<?php
/**
 * Message text per event and channel.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Messaging;

/**
 * The plugin's defaults (translated in its text domain) with the owner's edits over them (ADR-002 §2).
 * For the email channel this is the email's body; its subject, heading and closing are WooCommerce's
 * email settings.
 */
final class TextTemplates {

	/**
	 * Creates the templates.
	 *
	 * @param array<string, array<string, string>> $defaults By event, then channel.
	 * @param array<string, array<string, string>> $edited   The owner's edits, same shape.
	 */
	public function __construct(
		private readonly array $defaults,
		private readonly array $edited = array(),
	) {
	}

	/**
	 * The text for an event on a channel, or null when there is none.
	 *
	 * @param string $event   Event id.
	 * @param string $channel Channel id.
	 */
	public function text( string $event, string $channel ): ?string {
		$edited = $this->edited[ $event ][ $channel ] ?? '';
		if ( '' !== trim( $edited ) ) {
			return $edited;
		}
		return $this->defaults[ $event ][ $channel ] ?? null;
	}

	/**
	 * Fills `{name}` tokens; unknown tokens stay, so a test send shows a typo.
	 *
	 * @param string                $text   Template.
	 * @param array<string, string> $values Merge values by name.
	 */
	public static function render( string $text, array $values ): string {
		$pairs = array();
		foreach ( $values as $name => $value ) {
			$pairs[ '{' . $name . '}' ] = $value;
		}
		return strtr( $text, $pairs );
	}
}
