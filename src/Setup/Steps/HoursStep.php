<?php
/**
 * Setup step: opening hours.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Setup\Steps;

use InvalidArgumentException;
use LogicWeft\Salon\Admin\LocationPage;
use LogicWeft\Salon\Locations\Location;
use LogicWeft\Salon\Locations\LocationRepository;
use LogicWeft\Salon\Scheduling\BusinessHours;
use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\AuditContext;
use LogicWeft\Salon\Vendor\WcOpsCore\Setup\SetupRefusal;
use LogicWeft\Salon\Vendor\WcOpsCore\Setup\SetupStep;

/**
 * One opening range a day for the primary location (A5); closures and holidays are kept, and split days are edited
 * in LogicWeft Salon → Settings. Required.
 */
final class HoursStep implements SetupStep {

	/**
	 * Step id.
	 */
	public function id(): string {
		return 'hours';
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
	 * Fields: `days.{sun..sat}.{open,start,end}`.
	 *
	 * @return array<string, string|array<string, mixed>>
	 */
	public function args(): array {
		$time = array(
			'type' => 'text',
			'max'  => 5,
		);
		$days = array();
		foreach ( LocationPage::DAYS as $day ) {
			$days[ $day ] = array(
				'type'       => 'object',
				'properties' => array(
					'open'  => 'bool',
					'start' => $time,
					'end'   => $time,
				),
			);
		}
		return array(
			'days' => array(
				'type'       => 'object',
				'properties' => $days,
			),
		);
	}

	/**
	 * Current values: each day's first range.
	 *
	 * @param int $scope Location id.
	 * @return array<string, mixed>
	 */
	public function values( int $scope ): array {
		$weekly = LocationRepository::primary()->hours->to_array()['weekly'];
		$days   = array();
		foreach ( LocationPage::DAYS as $index => $day ) {
			$range        = is_array( $weekly[ $index ][0] ?? null ) ? $weekly[ $index ][0] : null;
			$days[ $day ] = array(
				'open'  => null !== $range,
				'start' => null === $range ? '09:00' : (string) $range['start'],
				'end'   => null === $range ? '18:00' : (string) $range['end'],
			);
		}
		return array( 'days' => $days );
	}

	/**
	 * Saves the weekly hours.
	 *
	 * @param AuditContext         $context Context.
	 * @param array<string, mixed> $data    Sanitized data.
	 * @throws SetupRefusal When a range is malformed or the write fails.
	 */
	public function save( AuditContext $context, array $data ): void {
		$posted = is_array( $data['days'] ?? null ) ? $data['days'] : array();
		$weekly = array();
		foreach ( LocationPage::DAYS as $index => $day ) {
			$row              = is_array( $posted[ $day ] ?? null ) ? $posted[ $day ] : array();
			$weekly[ $index ] = true === ( $row['open'] ?? null )
				? array(
					array(
						'start' => (string) ( $row['start'] ?? '' ),
						'end'   => (string) ( $row['end'] ?? '' ),
					),
				)
				: array();
		}
		$location = LocationRepository::primary();
		$current  = $location->hours->to_array();
		try {
			$hours = BusinessHours::from_array(
				array(
					'weekly'   => $weekly,
					'closures' => $current['closures'],
					'holidays' => $current['holidays'],
				)
			);
		} catch ( InvalidArgumentException ) {
			$refusal = new SetupRefusal( SetupRefusal::INVALID, array( 'errors' => array( 'days' => 'format' ) ) );
			throw $refusal;
		}
		if ( ! LocationRepository::save( new Location( $location->id, $location->name, $location->address, $location->timezone, $location->tax_class, $hours ) ) ) {
			$refusal = new SetupRefusal( SetupRefusal::INVALID, array( 'errors' => array( 'location' => 'write' ) ) );
			throw $refusal;
		}
	}
}
