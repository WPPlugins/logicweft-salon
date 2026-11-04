<?php
/**
 * Setup step: the demo salon.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Setup\Steps;

use LogicWeft\Salon\Setup\Setup;
use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\AuditContext;
use LogicWeft\Salon\Vendor\WcOpsCore\Setup\SetupStep;

/**
 * Loads (or removes) Luma Hair & Spa (ADR-042). May be skipped.
 */
final class DemoStep implements SetupStep {

	/**
	 * Step id.
	 */
	public function id(): string {
		return 'demo';
	}

	/**
	 * Capability on top of the setup one.
	 */
	public function capability(): string {
		return 'manage_woocommerce';
	}

	/**
	 * Setup can finish without it.
	 */
	public function required(): bool {
		return false;
	}

	/**
	 * Fields.
	 *
	 * @return array<string, string|array<string, mixed>>
	 */
	public function args(): array {
		return array(
			'load'   => 'bool',
			'remove' => 'bool',
		);
	}

	/**
	 * Current values: what the demo holds.
	 *
	 * @param int $scope Location id.
	 * @return array<string, mixed>
	 */
	public function values( int $scope ): array {
		return Setup::demo()->status();
	}

	/**
	 * Loads or removes the demo.
	 *
	 * @param AuditContext         $context Context.
	 * @param array<string, mixed> $data    Sanitized data.
	 */
	public function save( AuditContext $context, array $data ): void {
		if ( true === ( $data['remove'] ?? null ) ) {
			Setup::demo()->remove( $context );
			return;
		}
		if ( true === ( $data['load'] ?? null ) ) {
			Setup::demo()->seed( $context );
		}
	}
}
