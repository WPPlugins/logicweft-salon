<?php
/**
 * Setup step: the salon's details.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Setup\Steps;

use LogicWeft\Salon\Locations\Location;
use LogicWeft\Salon\Locations\LocationRepository;
use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\AuditContext;
use LogicWeft\Salon\Vendor\WcOpsCore\Setup\SetupRefusal;
use LogicWeft\Salon\Vendor\WcOpsCore\Setup\SetupStep;

/**
 * Name, address and time zone of the primary location (A5). Required.
 */
final class SalonStep implements SetupStep {

	/**
	 * Step id.
	 */
	public function id(): string {
		return 'salon';
	}

	/**
	 * Capability on top of the setup one.
	 */
	public function capability(): string {
		return 'manage_woocommerce';
	}

	/**
	 * Setup cannot finish without it.
	 */
	public function required(): bool {
		return true;
	}

	/**
	 * Fields.
	 *
	 * @return array<string, string|array<string, mixed>>
	 */
	public function args(): array {
		return array(
			'name'     => array(
				'type'     => 'text',
				'max'      => 191,
				'required' => true,
			),
			'address'  => 'textarea',
			'timezone' => array(
				'type' => 'text',
				'max'  => 64,
			),
		);
	}

	/**
	 * Current values.
	 *
	 * @param int $scope Location id.
	 * @return array<string, mixed>
	 */
	public function values( int $scope ): array {
		$location = LocationRepository::primary();
		return array(
			'name'     => $location->name,
			'address'  => $location->address,
			'timezone' => $location->timezone,
		);
	}

	/**
	 * Saves the location.
	 *
	 * @param AuditContext         $context Context.
	 * @param array<string, mixed> $data    Sanitized data.
	 * @throws SetupRefusal When the name is empty, the zone unknown or the write fails.
	 */
	public function save( AuditContext $context, array $data ): void {
		$name     = trim( (string) ( $data['name'] ?? '' ) );
		$timezone = (string) ( $data['timezone'] ?? '' );
		if ( '' === $name ) {
			$refusal = new SetupRefusal( SetupRefusal::INVALID, array( 'errors' => array( 'name' => 'required' ) ) );
			throw $refusal;
		}
		if ( '' !== $timezone && ! in_array( $timezone, timezone_identifiers_list(), true ) ) {
			$refusal = new SetupRefusal( SetupRefusal::INVALID, array( 'errors' => array( 'timezone' => 'format' ) ) );
			throw $refusal;
		}
		$location = LocationRepository::primary();
		$saved    = LocationRepository::save( new Location( $location->id, $name, (string) ( $data['address'] ?? '' ), $timezone, $location->tax_class, $location->hours ) );
		if ( ! $saved ) {
			$refusal = new SetupRefusal( SetupRefusal::INVALID, array( 'errors' => array( 'location' => 'write' ) ) );
			throw $refusal;
		}
	}
}
