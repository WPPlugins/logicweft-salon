<?php
/**
 * Site registration request bodies.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Registration;

/**
 * The JSON bodies of `POST /api/sites/v1/register` and `/forget` exactly as website ADR-005 §4 defines them, and
 * nothing else: no customer, client, booking, order, staff or visitor data can reach them. Pure PHP.
 */
final class Payload {

	/**
	 * The plugin slug LogicWeft knows this plugin by.
	 */
	public const PLUGIN = 'logicweft-salon';

	/**
	 * The register body. `email` is present only with the email consent.
	 *
	 * @param string                                                                                                       $instance_id   The site's random UUID.
	 * @param array{site_url: string, site_name: string, country: string, locale: string, versions: array<string, string>} $site          What the site says about itself.
	 * @param bool                                                                                                         $email_consent The email box is ticked.
	 * @param string                                                                                                       $email         The address for the emails.
	 * @return array<string, mixed>
	 */
	public static function register( string $instance_id, array $site, bool $email_consent, string $email ): array {
		$versions = array();
		foreach ( array( 'plugin', 'wp', 'wc', 'php' ) as $key ) {
			$versions[ $key ] = substr( trim( (string) ( $site['versions'][ $key ] ?? '' ) ), 0, 32 );
		}
		$country = strtoupper( trim( $site['country'] ) );
		$body    = array(
			'instance_id'   => $instance_id,
			'plugin'        => self::PLUGIN,
			'site_url'      => trim( $site['site_url'] ),
			'site_name'     => trim( $site['site_name'] ),
			'country'       => 1 === preg_match( '/^[A-Z]{2}$/', $country ) ? $country : '',
			'locale'        => trim( $site['locale'] ),
			'versions'      => $versions,
			'email_consent' => $email_consent && '' !== trim( $email ),
		);
		if ( $body['email_consent'] ) {
			$body['email'] = trim( $email );
		}
		return $body;
	}

	/**
	 * The forget body.
	 *
	 * @param string $instance_id The site's random UUID.
	 * @return array{instance_id: string, plugin: string}
	 */
	public static function forget( string $instance_id ): array {
		return array(
			'instance_id' => $instance_id,
			'plugin'      => self::PLUGIN,
		);
	}

	/**
	 * Whether a string is a version 4 UUID, as the instance id must be.
	 *
	 * @param string $id Candidate.
	 */
	public static function valid_instance( string $id ): bool {
		return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $id );
	}
}
