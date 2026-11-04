<?php
/**
 * Setup step: the booking page.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Setup\Steps;

use LogicWeft\Salon\Booking\BookingBlock;
use LogicWeft\Salon\Settings\Settings;
use LogicWeft\Salon\Vendor\WcOpsCore\DayClose\AuditContext;
use LogicWeft\Salon\Vendor\WcOpsCore\Setup\SetupRefusal;
use LogicWeft\Salon\Vendor\WcOpsCore\Setup\SetupStep;
use WP_Post;

/**
 * Creates and publishes a page with the booking block, or retitles the one it made before, and stores its id in
 * `general_booking_page_id` through the settings schema. The final step: saving it finishes setup.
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
			'title' => array(
				'type' => 'text',
				'max'  => 191,
			),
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
			'title'   => null === $page ? __( 'Book an appointment', 'logicweft-salon' ) : $page->post_title,
			'page_id' => null === $page ? 0 : $page->ID,
			'url'     => null === $page ? '' : (string) get_permalink( $page ),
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
	}
}
