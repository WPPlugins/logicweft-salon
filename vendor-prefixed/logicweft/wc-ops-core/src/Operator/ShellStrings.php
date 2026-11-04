<?php
/**
 * The words the shell shows, translated by the plugin.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Operator;

/**
 * The core's PHP has no translatable strings (ADR-001 §2): a string in a core text domain would never get
 * a WordPress.org language pack. The plugin builds these in its own text domain, in the user's locale.
 */
final class ShellStrings {

	/**
	 * Creates the strings.
	 *
	 * @param string $title            Document title.
	 * @param string $needs_javascript Shown when scripts are off.
	 * @param string $not_built        Shown when the app has no build (development only).
	 * @param string $forbidden_title  403 page heading.
	 * @param string $forbidden_text   403 page text.
	 * @param string $forbidden_link   403 page link to log in as someone else.
	 */
	public function __construct(
		public readonly string $title,
		public readonly string $needs_javascript,
		public readonly string $not_built,
		public readonly string $forbidden_title,
		public readonly string $forbidden_text,
		public readonly string $forbidden_link,
	) {
	}
}
