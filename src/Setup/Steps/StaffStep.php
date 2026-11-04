<?php
/**
 * Setup step: the first staff.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Setup\Steps;

use RuntimeException;
use LogicWeft\Salon\Setup\Team;
use LogicWeft\Salon\Staff\StaffRepository;
use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\AuditContext;
use LogicWeft\Salon\Vendor\WcOpsCore\Setup\SetupRefusal;
use LogicWeft\Salon\Vendor\WcOpsCore\Setup\SetupStep;

/**
 * Up to ROWS people, by name; an email of an existing WordPress user links that user for the Operator App (ADR-051).
 * Adds, never replaces. May be skipped.
 */
final class StaffStep implements SetupStep {

	public const ROWS = 5;

	/**
	 * Step id.
	 */
	public function id(): string {
		return 'staff';
	}

	/**
	 * Capability on top of the setup one.
	 */
	public function capability(): string {
		return 'logicweft_salon_manage_staff';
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
			'people'      => array(
				'type'  => 'list',
				'max'   => self::ROWS,
				'items' => array(
					'type'       => 'object',
					'properties' => array(
						'name'     => array(
							'type' => 'text',
							'max'  => 191,
						),
						'email'    => 'email',
						'level'    => 'key',
						'bookable' => 'bool',
					),
				),
			),
			'salon_hours' => 'bool',
		);
	}

	/**
	 * Current values: who is on the staff already.
	 *
	 * @param int $scope Location id.
	 * @return array<string, mixed>
	 */
	public function values( int $scope ): array {
		return array(
			'existing'    => array_map( static fn( $staff ): string => $staff->display_name, ( new StaffRepository() )->all( true ) ),
			'salon_hours' => true,
		);
	}

	/**
	 * Adds the people with a name.
	 *
	 * @param AuditContext         $context Context.
	 * @param array<string, mixed> $data    Sanitized data.
	 * @throws SetupRefusal When nobody is named or a person cannot be added.
	 */
	public function save( AuditContext $context, array $data ): void {
		$people = array_values(
			array_filter(
				is_array( $data['people'] ?? null ) ? $data['people'] : array(),
				static fn( mixed $row ): bool => is_array( $row ) && '' !== trim( (string) ( $row['name'] ?? '' ) )
			)
		);
		if ( array() === $people ) {
			$refusal = new SetupRefusal( SetupRefusal::INVALID, array( 'errors' => array( 'people' => 'required' ) ) );
			throw $refusal;
		}
		$services = Team::service_ids();
		foreach ( $people as $i => $row ) {
			try {
				Team::add( trim( (string) $row['name'] ), (string) ( $row['email'] ?? '' ), (string) ( $row['level'] ?? '' ), true === ( $row['bookable'] ?? null ), true === ( $data['salon_hours'] ?? null ), $services );
			} catch ( RuntimeException ) {
				$refusal = new SetupRefusal( SetupRefusal::INVALID, array( 'errors' => array( 'people.' . $i => 'exists' ) ) );
				throw $refusal;
			}
		}
	}
}
