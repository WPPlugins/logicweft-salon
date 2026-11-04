<?php
/**
 * What one demo part created.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Demo;

use InvalidArgumentException;
use WC_Data;

/**
 * Handed to a part's seed(): ids go into the manifest under the part's own kinds, and objects get the demo flag.
 */
final class DemoRecorder {

	/**
	 * Ids by kind.
	 *
	 * @var array<string, list<int>>
	 */
	private array $ids = array();

	/**
	 * Creates the recorder.
	 *
	 * @param DemoFlag     $flag  The demo flag.
	 * @param list<string> $kinds The part's kinds.
	 */
	public function __construct( private readonly DemoFlag $flag, private readonly array $kinds ) {
		foreach ( $kinds as $kind ) {
			$this->ids[ $kind ] = array();
		}
	}

	/**
	 * Records an id under one of the part's kinds.
	 *
	 * @param string $kind Kind.
	 * @param int    $id   Id.
	 * @throws InvalidArgumentException When the kind is not the part's.
	 */
	public function record( string $kind, int $id ): void {
		if ( ! in_array( $kind, $this->kinds, true ) ) {
			throw new InvalidArgumentException( 'Record ids under one of the part\'s own kinds.' );
		}
		$this->ids[ $kind ][] = $id;
	}

	/**
	 * Flags a post, term, user or comment and records it.
	 *
	 * @param string $kind Kind.
	 * @param string $type DemoFlag::TYPES.
	 * @param int    $id   Object id.
	 */
	public function flag( string $kind, string $type, int $id ): void {
		$this->record( $kind, $id );
		$this->flag->set( $type, $id );
	}

	/**
	 * Flags a WooCommerce object through CRUD, saves it and records its id.
	 *
	 * @param string  $kind Kind.
	 * @param WC_Data $data Object.
	 */
	public function flag_object( string $kind, WC_Data $data ): void {
		$this->flag->set_object( $data );
		$this->record( $kind, (int) $data->get_id() );
	}

	/**
	 * What was recorded.
	 *
	 * @return array<string, list<int>>
	 */
	public function ids(): array {
		return $this->ids;
	}
}
