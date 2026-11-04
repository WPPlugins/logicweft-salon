<?php
/**
 * The demo flag on WordPress and WooCommerce objects.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Demo;

use InvalidArgumentException;
use WC_Data;

/**
 * Meta `_{prefix}_demo` = "yes" (Plattivo's `_plattivo_demo`). WordPress objects through the metadata API,
 * WooCommerce objects through CRUD, so orders stay HPOS-safe. Parts check it before deleting anything.
 */
final class DemoFlag {

	public const TYPES = array( 'post', 'term', 'user', 'comment' );

	/**
	 * Creates the flag.
	 *
	 * @param string $prefix Plugin prefix.
	 */
	public function __construct( private readonly string $prefix ) {
	}

	/**
	 * The meta key, e.g. "_plattivo_demo".
	 */
	public function key(): string {
		return '_' . $this->prefix . '_demo';
	}

	/**
	 * Flags a post, term, user or comment.
	 *
	 * @param string $type One of TYPES.
	 * @param int    $id   Object id.
	 * @throws InvalidArgumentException On another type.
	 */
	public function set( string $type, int $id ): void {
		self::type( $type );
		update_metadata( $type, $id, $this->key(), 'yes' );
	}

	/**
	 * Whether a post, term, user or comment is flagged.
	 *
	 * @param string $type One of TYPES.
	 * @param int    $id   Object id.
	 * @throws InvalidArgumentException On another type.
	 */
	public function is( string $type, int $id ): bool {
		self::type( $type );
		return 'yes' === get_metadata( $type, $id, $this->key(), true );
	}

	/**
	 * Flags a WooCommerce object (product, order, customer) and saves it.
	 *
	 * @param WC_Data $data Object.
	 */
	public function set_object( WC_Data $data ): void {
		$data->update_meta_data( $this->key(), 'yes' );
		$data->save();
	}

	/**
	 * Whether a WooCommerce object is flagged.
	 *
	 * @param WC_Data $data Object.
	 */
	public function is_object( WC_Data $data ): bool {
		return 'yes' === $data->get_meta( $this->key() );
	}

	/**
	 * Refuses an unknown object type.
	 *
	 * @param string $type Type.
	 * @throws InvalidArgumentException On an unknown type.
	 */
	private static function type( string $type ): void {
		if ( ! in_array( $type, self::TYPES, true ) ) {
			throw new InvalidArgumentException( 'Flag a post, term, user or comment.' );
		}
	}
}
