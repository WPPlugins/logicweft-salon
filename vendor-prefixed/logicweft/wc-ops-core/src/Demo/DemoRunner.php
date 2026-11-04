<?php
/**
 * Seeds and removes a plugin's demo data.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Demo;

use Closure;
use InvalidArgumentException;
use LogicException;
use Throwable;
use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\AuditContext;

/**
 * Plattivo's DemoRestaurant runner for any plugin (ADR-004 §5), in the same storage, so Plattivo's loaded demo
 * carries over:
 *
 * - `{prefix}_demo` (not autoloaded): ids by kind, plus `at`; written with each part, inside its transaction,
 *   so nothing the demo created is ever unlisted;
 * - `{prefix}_demo_loaded`: when seeding finished.
 *
 * Seeding does nothing while a demo is listed. A part that fails undoes the whole demo, after flushing the object
 * cache its rollback left stale. Removal goes in reverse
 * order, then counts what is left; anything left keeps the manifest, for another try.
 */
final class DemoRunner {

	public const AT = 'at';

	/**
	 * Parts, built on first use.
	 *
	 * @var list<DemoPart>|null
	 */
	private ?array $list = null;

	/**
	 * Creates the runner.
	 *
	 * @param string                           $prefix      Plugin prefix, e.g. "plattivo".
	 * @param Closure(): list<DemoPart>        $parts       The plugin's parts in seeding order (it fires its own hook for add-ons).
	 * @param Closure(Closure(): mixed): mixed $transaction Runs a callback in the plugin's transaction.
	 * @param Closure(): int|null              $clock       Unix time; time() by default.
	 * @throws InvalidArgumentException On an invalid prefix.
	 */
	public function __construct(
		private readonly string $prefix,
		private readonly Closure $parts,
		private readonly Closure $transaction,
		private readonly ?Closure $clock = null,
	) {
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{1,31}$/', $prefix ) ) {
			throw new InvalidArgumentException( 'Invalid prefix.' );
		}
	}

	/**
	 * The manifest option, e.g. "plattivo_demo".
	 */
	public function option(): string {
		return $this->prefix . '_demo';
	}

	/**
	 * The option holding when seeding finished, e.g. "plattivo_demo_loaded".
	 */
	public function loaded_option(): string {
		return $this->prefix . '_demo_loaded';
	}

	/**
	 * The demo flag, for parts to check before deleting.
	 */
	public function flag(): DemoFlag {
		return new DemoFlag( $this->prefix );
	}

	/**
	 * The parts, checked: unique ids, and each kind owned by one part.
	 *
	 * @return list<DemoPart>
	 * @throws LogicException When two parts share an id or a kind.
	 */
	public function parts(): array {
		if ( null === $this->list ) {
			$ids   = array();
			$kinds = array();
			$parts = ( $this->parts )();
			foreach ( $parts as $part ) {
				if ( isset( $ids[ $part->id() ] ) ) {
					throw new LogicException( 'Two demo parts share an id.' );
				}
				$ids[ $part->id() ] = true;
				foreach ( $part->kinds() as $kind ) {
					if ( self::AT === $kind || isset( $kinds[ $kind ] ) || 1 !== preg_match( '/^[a-z][a-z0-9_]*$/', $kind ) ) {
						throw new LogicException( 'A demo kind is invalid or belongs to two parts.' );
					}
					$kinds[ $kind ] = true;
				}
			}
			$this->list = $parts;
		}
		return $this->list;
	}

	/**
	 * Whether a demo is listed (loaded, or left half-seeded by a crash).
	 */
	public function loaded(): bool {
		return array() !== $this->manifest();
	}

	/**
	 * What the demo holds: whether it is listed, when seeding finished, and counts by kind.
	 *
	 * @return array{loaded: bool, at: string|null, counts: array<string, int>}
	 */
	public function status(): array {
		$manifest = $this->manifest();
		$at       = (string) get_option( $this->loaded_option(), '' );
		$counts   = array();
		foreach ( $manifest as $kind => $ids ) {
			if ( self::AT !== $kind ) {
				$counts[ $kind ] = count( (array) $ids );
			}
		}
		return array(
			'loaded' => array() !== $manifest,
			'at'     => '' === $at ? null : $at,
			'counts' => $counts,
		);
	}

	/**
	 * Seeds every part, each in the plugin's transaction; nothing when a demo is listed.
	 *
	 * @param AuditContext $context Who seeds it.
	 * @return array{loaded: bool, at: string|null, counts: array<string, int>, seeded: bool}
	 * @throws Throwable What a failed part threw, after the demo is undone.
	 */
	public function seed( AuditContext $context ): array {
		if ( $this->loaded() ) {
			return $this->status() + array( 'seeded' => false );
		}
		$at       = gmdate( 'Y-m-d H:i:s', $this->now() );
		$manifest = array( self::AT => $at );
		$done     = array();
		$flag     = $this->flag();

		foreach ( $this->parts() as $part ) {
			$recorder = new DemoRecorder( $flag, $part->kinds() );
			try {
				( $this->transaction )(
					function () use ( $part, $context, $recorder, &$manifest ): void {
						$part->seed( $context, $recorder );
						$manifest = array_merge( $manifest, $recorder->ids() );
						update_option( $this->option(), $manifest, false );
					}
				);
			} catch ( Throwable $failure ) {
				// A rollback leaves the object cache holding rows that no longer exist (wc_get_product() would still
				// find a rolled-back product), so the undo and its guard read the database afresh.
				wp_cache_flush();
				$this->undo( $context, $part, $recorder->ids(), $done );
				throw $failure;
			}
			$done[] = $part;
		}
		update_option( $this->loaded_option(), $at, false );
		return $this->status() + array( 'seeded' => true );
	}

	/**
	 * Removes every part in reverse order, each in the plugin's transaction, then counts what is left.
	 *
	 * @param AuditContext $context Who removes it.
	 * @return array{removed: array<string, int>, remaining: int, left: array<string, int>}
	 */
	public function remove( AuditContext $context ): array {
		$manifest = $this->manifest();
		if ( array() === $manifest ) {
			return array(
				'removed'   => array(),
				'remaining' => 0,
				'left'      => array(),
			);
		}
		$parts = $this->parts();
		foreach ( array_reverse( $parts ) as $part ) {
			$ids = $this->ids_for( $part, $manifest );
			( $this->transaction )(
				function () use ( $part, $context, $ids ): void {
					$part->remove( $context, $ids );
				}
			);
		}
		return $this->guard( $parts, $manifest );
	}

	/**
	 * Removes the demo and seeds it again (the nightly demo site); seeds nothing while anything is left.
	 *
	 * @param AuditContext $context Who resets it.
	 * @return array{removed: array<string, int>, remaining: int, left: array<string, int>, loaded: bool, at: string|null, counts: array<string, int>, seeded: bool}
	 */
	public function reset( AuditContext $context ): array {
		$removed = $this->remove( $context );
		if ( $removed['remaining'] > 0 ) {
			return $removed + $this->status() + array( 'seeded' => false );
		}
		return $removed + $this->seed( $context );
	}

	/**
	 * Counts what is left; clears the manifest when nothing is.
	 *
	 * @param list<DemoPart>       $parts    Parts.
	 * @param array<string, mixed> $manifest The manifest before removal.
	 * @return array{removed: array<string, int>, remaining: int, left: array<string, int>}
	 */
	private function guard( array $parts, array $manifest ): array {
		$removed   = array();
		$left      = array();
		$remaining = 0;
		foreach ( $parts as $part ) {
			$ids   = $this->ids_for( $part, $manifest );
			$count = $part->remaining( $ids );
			if ( $count > 0 ) {
				$left[ $part->id() ] = $count;
				$remaining          += $count;
			}
			foreach ( $ids as $kind => $list ) {
				$removed[ $kind ] = count( $list );
			}
		}
		if ( 0 === $remaining ) {
			delete_option( $this->option() );
			delete_option( $this->loaded_option() );
		}
		return array(
			'removed'   => $removed,
			'remaining' => $remaining,
			'left'      => $left,
		);
	}

	/**
	 * Undoes a failed seed: the failed part's own records (its transaction may not have rolled everything back),
	 * then the parts already seeded, in reverse. Errors while undoing never hide the original failure.
	 *
	 * @param AuditContext             $context Who seeds it.
	 * @param DemoPart                 $failed  The part that failed.
	 * @param array<string, list<int>> $ids     What it recorded before failing.
	 * @param list<DemoPart>           $done    Parts already seeded.
	 */
	private function undo( AuditContext $context, DemoPart $failed, array $ids, array $done ): void {
		$manifest = array_merge( $this->manifest(), $ids );
		update_option( $this->option(), $manifest, false ); // Listed, so anything left can be removed later.
		$this->quietly( $context, $failed, $ids );
		foreach ( array_reverse( $done ) as $part ) {
			$this->quietly( $context, $part, $this->ids_for( $part, $manifest ) );
		}
		$this->guard( array_merge( $done, array( $failed ) ), $manifest );
	}

	/**
	 * Removes a part's records, ignoring errors.
	 *
	 * @param AuditContext             $context Who removes it.
	 * @param DemoPart                 $part    Part.
	 * @param array<string, list<int>> $ids     Ids.
	 */
	private function quietly( AuditContext $context, DemoPart $part, array $ids ): void {
		try {
			( $this->transaction )(
				function () use ( $part, $context, $ids ): void {
					$part->remove( $context, $ids );
				}
			);
		} catch ( Throwable ) {
			return; // The guard counts what is left.
		}
	}

	/**
	 * A part's ids from the manifest, by its kinds.
	 *
	 * @param DemoPart             $part     Part.
	 * @param array<string, mixed> $manifest Manifest.
	 * @return array<string, list<int>>
	 */
	private function ids_for( DemoPart $part, array $manifest ): array {
		$ids = array();
		foreach ( $part->kinds() as $kind ) {
			$ids[ $kind ] = array_values( array_map( 'intval', (array) ( $manifest[ $kind ] ?? array() ) ) );
		}
		return $ids;
	}

	/**
	 * The stored manifest.
	 *
	 * @return array<string, mixed>
	 */
	private function manifest(): array {
		$manifest = get_option( $this->option(), array() );
		return is_array( $manifest ) ? $manifest : array();
	}

	/**
	 * Unix time.
	 */
	private function now(): int {
		return null === $this->clock ? time() : ( $this->clock )();
	}
}
