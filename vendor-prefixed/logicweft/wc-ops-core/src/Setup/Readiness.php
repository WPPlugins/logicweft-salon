<?php
/**
 * Whether the site is ready for the plugin.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Setup;

use Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils;
use Automattic\WooCommerce\Utilities\OrderUtil;
use Closure;

/**
 * The setup wizard's first step, from Plattivo's health checks (ADR-004 §3), as data: `ok` is true or false for a
 * requirement and null for information only. The plugin words and links each check.
 */
final class Readiness {

	/**
	 * Creates the checks.
	 *
	 * @param string                                                                             $min_woocommerce Minimum WooCommerce version.
	 * @param string                                                                             $min_wordpress   Minimum WordPress version.
	 * @param string                                                                             $min_php         Minimum PHP version.
	 * @param Closure(): list<array{id: string, ok: bool|null, data: array<string, mixed>}>|null $extra The plugin's own checks, after the core's.
	 */
	public function __construct(
		private readonly string $min_woocommerce,
		private readonly string $min_wordpress,
		private readonly string $min_php,
		private readonly ?Closure $extra = null,
	) {
	}

	/**
	 * Every check, in order.
	 *
	 * @return list<array{id: string, ok: bool|null, data: array<string, mixed>}>
	 */
	public function checks(): array {
		$woocommerce = function_exists( 'WC' ) ? (string) WC()->version : '';
		$wordpress   = (string) get_bloginfo( 'version' );
		$permalinks  = (string) get_option( 'permalink_structure', '' );
		$coming_soon = (string) get_option( 'woocommerce_coming_soon', 'no' );

		$checks = array(
			self::check(
				'woocommerce',
				'' !== $woocommerce && version_compare( $woocommerce, $this->min_woocommerce, '>=' ),
				array(
					'version' => $woocommerce,
					'minimum' => $this->min_woocommerce,
				)
			),
			self::check(
				'wordpress',
				version_compare( $wordpress, $this->min_wordpress, '>=' ),
				array(
					'version' => $wordpress,
					'minimum' => $this->min_wordpress,
				)
			),
			self::check(
				'php',
				version_compare( PHP_VERSION, $this->min_php, '>=' ),
				array(
					'version' => PHP_VERSION,
					'minimum' => $this->min_php,
				)
			),
			self::check( 'hpos', null, array( 'storage' => self::hpos() ? 'hpos' : 'posts' ) ),
			self::check( 'checkout', null, array( 'page' => self::checkout_block() ? 'block' : 'classic' ) ),
			self::check( 'theme', null, array( 'type' => function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ? 'block' : 'classic' ) ),
			self::check( 'permalinks', '' !== $permalinks, array( 'structure' => $permalinks ) ),
			self::check( 'coming_soon', 'yes' !== $coming_soon, array( 'mode' => $coming_soon ) ),
		);
		if ( null !== $this->extra ) {
			foreach ( ( $this->extra )() as $check ) {
				$checks[] = $check;
			}
		}
		return $checks;
	}

	/**
	 * Whether every requirement passes (information-only checks don't count).
	 */
	public function ready(): bool {
		foreach ( $this->checks() as $check ) {
			if ( false === $check['ok'] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * One check.
	 *
	 * @param string               $id   Id.
	 * @param bool|null            $ok   Passed, failed, or information only.
	 * @param array<string, mixed> $data What was found.
	 * @return array{id: string, ok: bool|null, data: array<string, mixed>}
	 */
	private static function check( string $id, ?bool $ok, array $data ): array {
		return array(
			'id'   => $id,
			'ok'   => $ok,
			'data' => $data,
		);
	}

	/**
	 * Whether orders are in WooCommerce's own tables.
	 */
	private static function hpos(): bool {
		return class_exists( OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/**
	 * Whether the checkout page is the Checkout block.
	 */
	private static function checkout_block(): bool {
		return class_exists( CartCheckoutUtils::class ) && CartCheckoutUtils::is_checkout_block_default();
	}
}
