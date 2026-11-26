<?php
/**
 * What site registration sends next.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Registration;

/**
 * Pure rule of ADR-082 (website ADR-005 §3): compares the state the owner chose with the one LogicWeft last
 * accepted. Register when the site is registered and was not, when the email consent or address changed, or when
 * the plugin's version differs from the one last sent.
 * Forget when the box is off and LogicWeft still has the site. Nothing otherwise, and never anything for a site
 * that was never registered.
 */
final class Decision {

	public const REGISTER = 'register';
	public const FORGET   = 'forget';

	/**
	 * The request to make, or null for none.
	 *
	 * @param array{registered: bool, email_consent: bool, email: string, version: string}      $want The owner's choice now.
	 * @param array{registered: bool, email_consent: bool, email: string, version: string}|null $sent What LogicWeft last accepted, null when it has nothing.
	 */
	public static function next( array $want, ?array $sent ): ?string {
		if ( ! $want['registered'] ) {
			return null !== $sent && $sent['registered'] ? self::FORGET : null;
		}
		if ( null === $sent || ! $sent['registered'] ) {
			return self::REGISTER;
		}
		if ( $want['email_consent'] !== $sent['email_consent'] || ( $want['email_consent'] && $want['email'] !== $sent['email'] ) ) {
			return self::REGISTER;
		}
		return $want['version'] !== $sent['version'] ? self::REGISTER : null;
	}
}
