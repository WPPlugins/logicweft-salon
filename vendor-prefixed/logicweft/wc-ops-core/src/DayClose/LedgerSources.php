<?php
/**
 * The sources a day close counts.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\DayClose;

/**
 * Filled by the plugin's `sources` callable, which fires its own hook for add-ons.
 */
final class LedgerSources {

	/**
	 * Sources by id, in registration order.
	 *
	 * @var array<string, LedgerSource>
	 */
	private array $sources = array();

	/**
	 * Adds a source, replacing one with the same id.
	 *
	 * @param LedgerSource $source Source.
	 */
	public function register( LedgerSource $source ): void {
		$this->sources[ $source->id() ] = $source;
	}

	/**
	 * All sources.
	 *
	 * @return array<string, LedgerSource>
	 */
	public function all(): array {
		return $this->sources;
	}
}
