<?php
/**
 * Setup step: the booking page.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Setup\Steps;

use LogicWeft\Salon\Booking\BookingBlock;
use LogicWeft\Salon\Registration\SiteRegistration;
use LogicWeft\Salon\Settings\PrivacySettings;
use LogicWeft\Salon\Settings\Settings;
use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\AuditContext;
use LogicWeft\Salon\Vendor\WcOpsCore\Setup\SetupRefusal;
use LogicWeft\Salon\Vendor\WcOpsCore\Setup\SetupStep;
use WP_Post;

/**
 * Creates and publishes a page with the booking block, or retitles the one it made before, and stores its id in
 * `general_booking_page_id` through the settings schema. The final step: saving it finishes setup. It also carries
 * the two unticked opt-in boxes of site registration (ADR-082), stored as the Privacy settings.
 */
final class BookingPageStep implements SetupStep {

	/**
	 * Step id.
	 */
	public function id(): string {
		return 'booking_page';
	}

	/**
	 * Capability on top of the setup one.
	 */
	public function capability(): string {
		return 'publish_pages';
	}

	/**
	 * The final step.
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
			'title'         => array(
				'type' => 'text',
				'max'  => 191,
			),
			'register'      => 'bool',
			'email_consent' => 'bool',
			'email'         => 'email',
		);
	}

	/**
	 * The booking page, when there is one.
	 */
	public static function page(): ?WP_Post {
		$id   = (int) Settings::get( Settings::BOOKING_PAGE_ID );
		$page = $id > 0 ? get_post( $id ) : null;
		return $page instanceof WP_Post && 'page' === $page->post_type && 'trash' !== $page->post_status ? $page : null;
	}

	/**
	 * Current values.
	 *
	 * @param int $scope Location id.
	 * @return array<string, mixed>
	 */
	public function values( int $scope ): array {
		$page = self::page();
		return array(
			'title'         => null === $page ? __( 'Book an appointment', 'logicweft-salon' ) : $page->post_title,
			'page_id'       => null === $page ? 0 : $page->ID,
			'url'           => null === $page ? '' : (string) get_permalink( $page ),
			'register'      => PrivacySettings::registered(),
			'email_consent' => PrivacySettings::email_consent(),
			'email'         => PrivacySettings::email(),
		);
	}

	/**
	 * Creates or updates the page.
	 *
	 * @param AuditContext         $context Context.
	 * @param array<string, mixed> $data    Sanitized data.
	 * @throws SetupRefusal When the page cannot be written.
	 */
	public function save( AuditContext $context, array $data ): void {
		$title = trim( (string) ( $data['title'] ?? '' ) );
		$title = '' === $title ? __( 'Book an appointment', 'logicweft-salon' ) : $title;
		$page  = self::page();
		$post  = array(
			'post_title'  => $title,
			'post_status' => 'publish',
			'post_type'   => 'page',
		);
		if ( null === $page ) {
			$post['post_content'] = '<!-- wp:' . BookingBlock::NAME . ' /-->';
			$post['post_author']  = $context->user_id;
		} else {
			$post['ID'] = $page->ID;
		}
		$id = wp_insert_post( $post, true );
		if ( is_wp_error( $id ) ) {
			$refusal = new SetupRefusal( SetupRefusal::INVALID, array( 'errors' => array( 'page' => 'write' ) ) );
			throw $refusal;
		}
		$clean = Settings::sanitize( array( Settings::BOOKING_PAGE_ID => $id ), array( Settings::BOOKING_PAGE_ID => Settings::schema()[ Settings::BOOKING_PAGE_ID ] ) );
		Settings::save( $clean['values'] );
		self::save_registration( $data );
	}

	/**
	 * Stores the opt-in boxes when the form sent them (the wizard always does, unticked as false), then queues what
	 * they call for: ticking registers the site, unticking after registration forgets it, and a save that changes
	 * nothing sends nothing.
	 *
	 * @param array<string, mixed> $data Sanitized data.
	 */
	private static function save_registration( array $data ): void {
		if ( ! is_bool( $data['register'] ?? null ) ) {
			return;
		}
		$register = $data['register'];
		$values   = array(
			PrivacySettings::REGISTER      => $register,
			PrivacySettings::EMAIL_CONSENT => $register && true === ( $data['email_consent'] ?? null ),
		);
		$email    = is_string( $data['email'] ?? null ) ? trim( $data['email'] ) : '';
		if ( $register && '' !== $email ) {
			$values[ PrivacySettings::EMAIL ] = $email;
		}
		$schema = array_intersect_key( Settings::schema(), $values );
		Settings::save( Settings::sanitize( $values, $schema )['values'] );
		SiteRegistration::changed();
	}
}
