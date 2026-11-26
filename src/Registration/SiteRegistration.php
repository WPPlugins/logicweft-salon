<?php
/**
 * Opt-in site registration with LogicWeft.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Registration;

use LogicWeft\Salon\Settings\PrivacySettings;
use LogicWeft\Salon\Settings\Settings;

/**
 * ADR-082 (website ADR-005). Nothing is sent unless an administrator ticks "Register this site with LogicWeft".
 * Saving the settings or the wizard's last step, or an admin page load after the plugin's version changed, queues
 * one background job; the job compares the owner's choice with what LogicWeft last accepted (Decision) and makes at
 * most one request to the account host. A failed request is not retried on its own: the next save or version tries
 * again. No timer, no heartbeat.
 */
final class SiteRegistration {

	/**
	 * The instance id, what LogicWeft last accepted, whether a register request got no clear answer, and the last state tried.
	 */
	public const OPTION = 'logicweft_salon_site_registration';

	/**
	 * The background job.
	 */
	public const HOOK = 'logicweft_salon_site_registration_send';

	/**
	 * Its Action Scheduler group.
	 */
	public const GROUP = 'logicweft-salon-registration';

	/**
	 * The API (website ADR-005 §4).
	 */
	public const URL = 'https://account.logicweft.com/api/sites/v1/';

	/**
	 * Seconds a request may take.
	 */
	public const TIMEOUT = 10;

	/**
	 * Hooks the job, the saves, the version check and the privacy policy text.
	 */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'run' ) );
		add_action( 'logicweft_salon/settings/saved', array( self::class, 'settings_saved' ), 10, 0 );
		add_action( 'admin_init', array( self::class, 'check_version' ) );
		add_action( 'admin_init', array( self::class, 'privacy_policy' ) );
	}

	/**
	 * After any settings save (a tab, an import, a reset, the REST endpoint): sends what changed, if anything.
	 */
	public static function settings_saved(): void {
		self::changed();
	}

	/**
	 * The owner saved the switches: queues the job when there is something to send.
	 */
	public static function changed(): void {
		if ( ! PrivacySettings::registered() && true === Settings::get( PrivacySettings::EMAIL_CONSENT ) ) {
			Settings::save( array( PrivacySettings::EMAIL_CONSENT => false ) );
		}
		if ( null !== Decision::next( self::want(), self::known( self::state() ) ) ) {
			self::queue();
		}
	}

	/**
	 * On admin page loads: queues the job when the plugin's version (or anything else) differs from what LogicWeft
	 * last accepted, once per state, so an unreachable host is not asked on every page.
	 */
	public static function check_version(): void {
		$state = self::state();
		// The common case, a site never registered, without building the settings schema on every admin page.
		$stored = get_option( Settings::OPTION, array() );
		if ( null === self::known( $state ) && ( ! is_array( $stored ) || true !== ( $stored[ PrivacySettings::REGISTER ] ?? null ) ) ) {
			return;
		}
		$want  = self::want();
		$known = self::known( $state );
		if ( ! $want['registered'] && null === $known ) {
			return;
		}
		if ( self::signature( $want ) !== $state['tried'] && null !== Decision::next( $want, $known ) ) {
			self::queue();
		}
	}

	/**
	 * The job: makes the one request the owner's choice calls for.
	 */
	public static function run(): void {
		$state          = self::state();
		$want           = self::want();
		$action         = Decision::next( $want, self::known( $state ) );
		$state['tried'] = self::signature( $want );
		if ( Decision::REGISTER === $action ) {
			if ( ! Payload::valid_instance( $state['instance_id'] ) ) {
				$state['instance_id'] = wp_generate_uuid4();
			}
			// A failed request may still have reached LogicWeft, so unticking later forgets it all the same.
			$state['pending'] = true;
			update_option( self::OPTION, $state, false );
			if ( self::post( 'register', Payload::register( $state['instance_id'], self::site(), $want['email_consent'], $want['email'] ) ) ) {
				$state['sent']    = $want;
				$state['pending'] = false;
			}
		} elseif ( Decision::FORGET === $action ) {
			if ( ! Payload::valid_instance( $state['instance_id'] ) || self::post( 'forget', Payload::forget( $state['instance_id'] ) ) ) {
				$state['sent']    = null;
				$state['pending'] = false;
			}
		}
		update_option( self::OPTION, $state, false );
	}

	/**
	 * On uninstall: a registered site asks LogicWeft to delete its record, then the state goes.
	 */
	public static function uninstall(): void {
		$state = self::state();
		$known = self::known( $state );
		if ( null !== $known && $known['registered'] && Payload::valid_instance( $state['instance_id'] ) ) {
			self::post( 'forget', Payload::forget( $state['instance_id'] ) );
		}
		delete_option( self::OPTION );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), self::GROUP );
		}
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * The suggested privacy policy text (Settings → Privacy → Policy Guide).
	 */
	public static function privacy_policy(): void {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content( __( 'LogicWeft Salon', 'logicweft-salon' ), self::policy_text() );
		}
	}

	/**
	 * That text, as safe HTML: the same as the readme's "External services".
	 */
	public static function policy_text(): string {
		$paragraphs = array(
			__( 'LogicWeft Salon sends nothing to LogicWeft unless an administrator turns on "Register this site with LogicWeft", in the setup wizard or in LogicWeft Salon → Settings → Privacy. It is off by default.', 'logicweft-salon' ),
			__( 'When it is on, this site sends LogicWeft (account.logicweft.com) a random site ID made by the plugin, the site\'s address and name, the WooCommerce store country, the site language, and the LogicWeft Salon, WordPress, WooCommerce and PHP versions. It sends them when the setting is saved and after the plugin is updated. If the administrator also ticks "Email me about LogicWeft Salon (updates and setup help)", the email address they enter is sent too, and LogicWeft emails it a confirmation before anything else. Nothing about your customers, bookings, orders, staff or visitors is sent.', 'logicweft-salon' ),
			__( 'Turning the setting off, or deleting the plugin, asks LogicWeft to delete the record.', 'logicweft-salon' ),
		);
		$content    = '';
		foreach ( $paragraphs as $paragraph ) {
			$content .= '<p>' . esc_html( $paragraph ) . '</p>';
		}
		$content .= '<p>' . sprintf(
			/* translators: 1: terms URL, 2: privacy policy URL. */
			esc_html__( 'LogicWeft\'s terms: %1$s. LogicWeft\'s privacy policy: %2$s.', 'logicweft-salon' ),
			'<a href="' . esc_url( 'https://logicweft.com/terms' ) . '">https://logicweft.com/terms</a>',
			'<a href="' . esc_url( 'https://logicweft.com/privacy' ) . '">https://logicweft.com/privacy</a>'
		) . '</p>';
		return wp_kses_post( $content );
	}

	/**
	 * The stored state.
	 *
	 * @return array{instance_id: string, sent: array{registered: bool, email_consent: bool, email: string, version: string}|null, pending: bool, tried: string}
	 */
	public static function state(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$sent   = is_array( $stored['sent'] ?? null ) ? $stored['sent'] : null;
		return array(
			'instance_id' => is_string( $stored['instance_id'] ?? null ) ? $stored['instance_id'] : '',
			'sent'        => null === $sent ? null : array(
				'registered'    => true === ( $sent['registered'] ?? null ),
				'email_consent' => true === ( $sent['email_consent'] ?? null ),
				'email'         => is_string( $sent['email'] ?? null ) ? $sent['email'] : '',
				'version'       => is_string( $sent['version'] ?? null ) ? $sent['version'] : '',
			),
			'pending'     => true === ( $stored['pending'] ?? null ),
			'tried'       => is_string( $stored['tried'] ?? null ) ? $stored['tried'] : '',
		);
	}

	/**
	 * What LogicWeft may hold: what it accepted, or, after a register request that got no clear answer, a
	 * registration with nothing known about it (so the next save registers again, and unticking forgets).
	 *
	 * @param array{instance_id: string, sent: array{registered: bool, email_consent: bool, email: string, version: string}|null, pending: bool, tried: string} $state State.
	 * @return array{registered: bool, email_consent: bool, email: string, version: string}|null
	 */
	private static function known( array $state ): ?array {
		if ( null !== $state['sent'] || ! $state['pending'] ) {
			return $state['sent'];
		}
		return array(
			'registered'    => true,
			'email_consent' => false,
			'email'         => '',
			'version'       => '',
		);
	}

	/**
	 * The owner's choice now.
	 *
	 * @return array{registered: bool, email_consent: bool, email: string, version: string}
	 */
	public static function want(): array {
		$consent = PrivacySettings::email_consent();
		return array(
			'registered'    => PrivacySettings::registered(),
			'email_consent' => $consent,
			'email'         => $consent ? PrivacySettings::email() : '',
			'version'       => self::version(),
		);
	}

	/**
	 * The plugin's version; on uninstall, when the plugin is not loaded, the one last sent.
	 */
	private static function version(): string {
		if ( defined( 'LOGICWEFT_SALON_VERSION' ) ) {
			return (string) LOGICWEFT_SALON_VERSION;
		}
		return (string) ( self::state()['sent']['version'] ?? '' );
	}

	/**
	 * What the site says about itself: address, name, store country, language and versions.
	 *
	 * @return array{site_url: string, site_name: string, country: string, locale: string, versions: array<string, string>}
	 */
	public static function site(): array {
		$country = function_exists( 'WC' ) && null !== WC()->countries ? (string) WC()->countries->get_base_country() : '';
		return array(
			'site_url'  => home_url(),
			'site_name' => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			'country'   => $country,
			'locale'    => get_locale(),
			'versions'  => array(
				'plugin' => self::version(),
				'wp'     => (string) get_bloginfo( 'version' ),
				'wc'     => defined( 'WC_VERSION' ) ? (string) WC_VERSION : '',
				'php'    => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION,
			),
		);
	}

	/**
	 * Queues the job once.
	 */
	private static function queue(): void {
		if ( did_action( 'action_scheduler_init' ) && function_exists( 'as_enqueue_async_action' ) && function_exists( 'as_has_scheduled_action' ) ) {
			if ( ! as_has_scheduled_action( self::HOOK, null, self::GROUP ) ) {
				as_enqueue_async_action( self::HOOK, array(), self::GROUP, true );
			}
			return;
		}
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time(), self::HOOK );
		}
	}

	/**
	 * One request; true when LogicWeft answered 200 `{"ok": true}`.
	 *
	 * @param string               $path `register` or `forget`.
	 * @param array<string, mixed> $body Body.
	 */
	private static function post( string $path, array $body ): bool {
		$response = wp_safe_remote_post(
			self::URL . $path,
			array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'user-agent'  => 'LogicWeft-Salon/' . self::version() . '; +https://logicweft.com',
				'headers'     => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				),
				'body'        => (string) wp_json_encode( $body ),
				'data_format' => 'body',
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}
		$answer = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return is_array( $answer ) && true === ( $answer['ok'] ?? null );
	}

	/**
	 * A state's fingerprint.
	 *
	 * @param array<string, mixed> $want State.
	 */
	private static function signature( array $want ): string {
		return md5( (string) wp_json_encode( $want ) );
	}
}
