<?php
/**
 * An email event's WooCommerce settings defaults.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Messaging;

/**
 * Translated by the plugin (ADR-002 §6): the core's PHP has no strings of its own. The owner edits subject,
 * heading and additional content in WooCommerce → Settings → Emails.
 */
final class EmailText {

	/**
	 * Creates the text.
	 *
	 * @param string $title              Settings list title.
	 * @param string $description        Settings description.
	 * @param string $subject            Default subject; may use placeholders.
	 * @param string $heading            Default heading.
	 * @param string $additional_content Default additional content.
	 */
	public function __construct(
		public readonly string $title,
		public readonly string $description,
		public readonly string $subject,
		public readonly string $heading,
		public readonly string $additional_content = '',
	) {
	}
}
