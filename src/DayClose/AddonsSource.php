<?php
/**
 * Add-ons' checks and their part of closing the day.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\DayClose;

use LogicWeft\Salon\Extensions\ExtensionData;
use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\Check;
use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\LedgerSource;

/**
 * ADR-067, data only (ADR-056): an add-on adds checks to the close (`logicweft_salon/day_close/checks`), for example
 * "Cash is $5.00 short", each blocking or not, judged on what the close screen sent (`input`, key => text, e.g. the
 * counted cash and a note). A blocking one stops the close like Free's own. Inside the close's transaction, the
 * add-on saves its part (`logicweft_salon/day_close/closing`).
 */
final class AddonsSource implements LedgerSource {

	public const ID = 'addons';

	/** Check ids from add-ons start with this, so they never meet Free's own. */
	public const PREFIX = 'addon_';

	/**
	 * What the close screen sent for add-ons, key => text.
	 *
	 * @var array<string, string>
	 */
	public array $input = array();

	/**
	 * Source id.
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * The add-ons' checks.
	 *
	 * @param int    $scope         Location.
	 * @param string $business_date Y-m-d.
	 * @return list<Check>
	 */
	public function checks( int $scope, string $business_date ): array {
		$out = array();
		foreach ( self::raw( $scope, $business_date, $this->input ) as $check ) {
			$out[] = new Check(
				substr( self::PREFIX . str_replace( '-', '_', $check['id'] ), 0, 48 ),
				$check['blocking'] ? Check::BLOCK : Check::WARN,
				1,
				array(
					array(
						'label'  => $check['label'],
						'detail' => $check['detail'],
					),
				)
			);
		}
		return $out;
	}

	/**
	 * Nothing in the summary.
	 *
	 * @param int    $scope         Location.
	 * @param string $business_date Y-m-d.
	 * @return array<string, mixed>
	 */
	public function summary( int $scope, string $business_date ): array {
		return array();
	}

	/**
	 * Lets add-ons save their part, inside the close.
	 *
	 * @param int                  $scope         Location.
	 * @param string               $business_date Y-m-d.
	 * @param array<string, mixed> $options       Close options.
	 */
	public function close( int $scope, string $business_date, array $options ): void {
		/**
		 * Fires while a day closes, inside its transaction (a refusal of the close rolls it back): an add-on saves
		 * what the close screen sent for it, e.g. the counted cash and a note (ADR-067).
		 *
		 * @since 1.4.0
		 *
		 * @param int                   $location_id   Location.
		 * @param string                $business_date The business date, Y-m-d.
		 * @param array<string, string> $input         What the close screen sent: key => plain text.
		 */
		do_action( 'logicweft_salon/day_close/closing', $scope, $business_date, $this->input );
	}

	/**
	 * The add-ons' checks as they gave them.
	 *
	 * @param int                   $scope         Location.
	 * @param string                $business_date Y-m-d.
	 * @param array<string, string> $input         What the close screen sent.
	 * @return array<int, array{id: string, label: string, detail: string, blocking: bool}>
	 */
	public static function raw( int $scope, string $business_date, array $input ): array {
		/**
		 * Filters an add-on's checks before closing a day: `{id, label, detail, blocking}`, where `blocking` stops
		 * the close until it is resolved (ADR-067). They are judged again on what the close screen sends (`input`,
		 * key => plain text): a cash count with a note, for example, can turn a blocking check into a warning.
		 *
		 * @since 1.4.0
		 *
		 * @param array<int, array<string, mixed>> $checks        Checks.
		 * @param int                              $location_id   Location.
		 * @param string                           $business_date The business date, Y-m-d.
		 * @param array<string, string>            $input         What the close screen sent; empty for the preview.
		 */
		return ExtensionData::checks( apply_filters( 'logicweft_salon/day_close/checks', array(), $scope, $business_date, $input ) );
	}
}
