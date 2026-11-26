<?php
/**
 * The opt-in boxes of site registration in admin forms.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Admin;

use LogicWeft\Salon\Settings\PrivacySettings;

/**
 * Shared by the setup wizard's last step and Settings → Privacy (ADR-082): the same element ids, the script that
 * keeps the email box off until the register box is ticked, and the links to LogicWeft's terms and privacy policy.
 */
final class RegistrationFields {

	public const SCRIPT = 'logicweft-salon-registration';

	public const REGISTER_ID = 'logicweft-salon-privacy-site-registration';
	public const CONSENT_ID  = 'logicweft-salon-privacy-registration-email-consent';
	public const EMAIL_ID    = 'logicweft-salon-privacy-registration-email';

	public const TERMS   = 'https://logicweft.com/terms';
	public const PRIVACY = 'https://logicweft.com/privacy';

	/**
	 * Enqueues the toggle: the email box is disabled (and unticked) while the register box is not ticked, and the
	 * address while the email box is not.
	 */
	public static function enqueue(): void {
		wp_register_script( self::SCRIPT, false, array(), LOGICWEFT_SALON_VERSION, true );
		wp_enqueue_script( self::SCRIPT );
		wp_add_inline_script(
			self::SCRIPT,
			'(function(ids){function sync(){var r=document.getElementById(ids.register),c=document.getElementById(ids.consent),e=document.getElementById(ids.email);if(!r||!c){return;}if(!r.checked){c.checked=false;}c.disabled=!r.checked;if(e){e.disabled=!(r.checked&&c.checked);}}document.addEventListener("change",function(ev){var id=ev.target&&ev.target.id;if(id===ids.register||id===ids.consent){sync();}});if("loading"===document.readyState){document.addEventListener("DOMContentLoaded",sync);}else{sync();}})(' . wp_json_encode(
				array(
					'register' => self::REGISTER_ID,
					'consent'  => self::CONSENT_ID,
					'email'    => self::EMAIL_ID,
				)
			) . ');'
		);
	}

	/**
	 * "LogicWeft's terms and privacy policy" with links, as safe HTML.
	 */
	public static function links(): string {
		return sprintf(
			/* translators: 1: opening link to the terms, 2: closing tag, 3: opening link to the privacy policy, 4: closing tag. */
			esc_html__( 'Read LogicWeft\'s %1$sterms%2$s and %3$sprivacy policy%4$s.', 'logicweft-salon' ),
			'<a href="' . esc_url( self::TERMS ) . '" target="_blank" rel="noopener noreferrer">',
			'</a>',
			'<a href="' . esc_url( self::PRIVACY ) . '" target="_blank" rel="noopener noreferrer">',
			'</a>'
		);
	}

	/**
	 * The two boxes and the address, for the wizard's form (`data[...]` fields).
	 *
	 * @param bool   $register Register box ticked.
	 * @param bool   $consent  Email box ticked.
	 * @param string $email    The address shown.
	 */
	public static function wizard( bool $register, bool $consent, string $email ): void {
		echo '<h3>' . esc_html__( 'Stay in touch (optional)', 'logicweft-salon' ) . '</h3>';
		echo '<table class="form-table" role="presentation"><tbody>';
		printf(
			'<tr><th scope="row"><label for="%1$s">%2$s</label></th><td><input type="hidden" name="data[register]" value="0"><input type="checkbox" id="%1$s" name="data[register]" value="1"%3$s><p class="description">%4$s</p></td></tr>',
			esc_attr( self::REGISTER_ID ),
			esc_html( PrivacySettings::register_label() ),
			checked( $register, true, false ),
			esc_html( PrivacySettings::register_help() )
		);
		printf(
			'<tr><th scope="row"><label for="%1$s">%2$s</label></th><td><input type="hidden" name="data[email_consent]" value="0"><input type="checkbox" id="%1$s" name="data[email_consent]" value="1"%3$s><p class="description">%4$s</p></td></tr>',
			esc_attr( self::CONSENT_ID ),
			esc_html( PrivacySettings::email_label() ),
			checked( $register && $consent, true, false ),
			esc_html( PrivacySettings::email_help() )
		);
		printf(
			'<tr><th scope="row"><label for="%1$s">%2$s</label></th><td><input type="email" class="regular-text" id="%1$s" name="data[email]" value="%3$s" autocomplete="email"></td></tr>',
			esc_attr( self::EMAIL_ID ),
			esc_html__( 'Email address', 'logicweft-salon' ),
			esc_attr( $email )
		);
		echo '</tbody></table>';
		echo '<p class="description">' . wp_kses( self::links(), self::allowed() ) . '</p>';
	}

	/**
	 * Tags links() may hold.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed(): array {
		return array(
			'a' => array(
				'href'   => true,
				'target' => true,
				'rel'    => true,
			),
		);
	}
}
