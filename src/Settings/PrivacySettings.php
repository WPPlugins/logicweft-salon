<?php
/**
 * Privacy settings: opt-in site registration.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Settings;

/**
 * The two opt-in switches of site registration (ADR-082, website ADR-005) and the address the second one uses,
 * in the settings schema on the Privacy tab. Both switches are off by default; the email consent counts only while
 * the site is registered.
 */
final class PrivacySettings {

	/**
	 * Register this site with LogicWeft.
	 */
	public const REGISTER = 'privacy_site_registration';

	/**
	 * Email me about LogicWeft Salon: a separate consent, only with REGISTER.
	 */
	public const EMAIL_CONSENT = 'privacy_registration_email_consent';

	/**
	 * The address for those emails; empty means the site's admin email.
	 */
	public const EMAIL = 'privacy_registration_email';

	/**
	 * The keys, which an export leaves out and an import ignores: consent is given on this site only.
	 *
	 * @return string[]
	 */
	public static function keys(): array {
		return array( self::REGISTER, self::EMAIL_CONSENT, self::EMAIL );
	}

	/**
	 * Whether the owner registered the site.
	 */
	public static function registered(): bool {
		return true === Settings::get( self::REGISTER );
	}

	/**
	 * Whether the owner agreed to the emails (never without registration).
	 */
	public static function email_consent(): bool {
		return self::registered() && true === Settings::get( self::EMAIL_CONSENT );
	}

	/**
	 * The address for the emails: the one entered, else the admin email.
	 */
	public static function email(): string {
		$email = Settings::get( self::EMAIL );
		$email = is_string( $email ) ? trim( $email ) : '';
		return '' !== $email && false !== is_email( $email ) ? $email : (string) get_option( 'admin_email' );
	}

	/**
	 * The register switch's label.
	 */
	public static function register_label(): string {
		return __( 'Register this site with LogicWeft', 'logicweft-salon' );
	}

	/**
	 * The register switch's help line.
	 */
	public static function register_help(): string {
		return __( 'Sends this site\'s address and name, store country, language, and the plugin, WordPress, WooCommerce and PHP versions to LogicWeft (logicweft.com). Nothing about your customers or bookings. Turn it off any time in LogicWeft Salon → Settings → Privacy and we delete the record.', 'logicweft-salon' );
	}

	/**
	 * The email switch's label.
	 */
	public static function email_label(): string {
		return __( 'Email me about LogicWeft Salon (updates and setup help)', 'logicweft-salon' );
	}

	/**
	 * The email switch's help line.
	 */
	public static function email_help(): string {
		return __( 'We send a confirmation email first. Unsubscribe any time.', 'logicweft-salon' );
	}
}
