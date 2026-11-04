<?php
/**
 * What the plugin puts in its web app manifest.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Operator;

use InvalidArgumentException;

/**
 * Names, colours and icons of the installed app (ADR-001 §2). No colour is hard-coded in the core.
 */
final class ManifestData {

	/**
	 * Creates the data.
	 *
	 * @param string                                                                  $name             Full name (translated).
	 * @param string                                                                  $short_name       Home-screen name (translated).
	 * @param string                                                                  $theme_color      Hex colour of the status bar.
	 * @param string                                                                  $background_color Hex colour of the splash screen.
	 * @param list<array{src: string, sizes: string, type: string, purpose?: string}> $icons At least one PNG; the first is the touch icon.
	 * @throws InvalidArgumentException On a colour that is not #rgb or #rrggbb, or no icon.
	 */
	public function __construct(
		public readonly string $name,
		public readonly string $short_name,
		public readonly string $theme_color,
		public readonly string $background_color,
		public readonly array $icons,
	) {
		foreach ( array( $theme_color, $background_color ) as $color ) {
			if ( 1 !== preg_match( '/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i', $color ) ) {
				throw new InvalidArgumentException( 'Manifest colours must be #rgb or #rrggbb.' );
			}
		}
		if ( array() === $icons ) {
			throw new InvalidArgumentException( 'The manifest needs at least one icon.' );
		}
	}
}
