<?php
/**
 * Flags on a client that add-ons may add (ADR-056).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Clients;

use LogicWeft\Salon\Extensions\ExtensionData;

/**
 * Short labels shown on the client card and the Today card, e.g. "Missed 3 times this year". The plugin itself
 * adds none; it shows allergies separately.
 */
final class ClientFlags {

	/**
	 * A client's flags.
	 *
	 * @param Client $client Client.
	 * @return array<int, array{id: string, label: string, tone: string}>
	 */
	public static function for_client( Client $client ): array {
		/**
		 * Filters the flags shown on a client: each `{id, label, tone}`, where tone is `info`, `success`, `warning`
		 * or `danger`.
		 *
		 * @since 1.1.0
		 *
		 * @param array<int, array<string, string>> $flags  Flags.
		 * @param Client                            $client The client.
		 */
		return ExtensionData::flags( apply_filters( 'logicweft_salon/client/flags', array(), $client ) );
	}
}
