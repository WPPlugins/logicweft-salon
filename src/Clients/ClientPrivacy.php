<?php
/**
 * Privacy requests for client cards.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Clients;

use LogicWeft\Salon\Staff\StaffRepository;

/**
 * ADR-075 §6 (spec "Privacy": "exportable and erasable per client for GDPR/DPDP requests"). WordPress's personal
 * data export and erasure (Tools → Export or Erase Personal Data) find the client cards by email, or by the
 * customer account with that email. Export: the card, its other numbers, allergies and notes. Erase: the card keeps
 * its id and appointments for the salon's books and loses everything personal (ClientRepository::erase()).
 * WooCommerce's own exporter and eraser handle the orders.
 */
final class ClientPrivacy {

	public const ID = 'logicweft-salon';

	/**
	 * Hooks the exporter and the eraser.
	 */
	public static function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'erasers' ) );
	}

	/**
	 * Adds the exporter.
	 *
	 * @param mixed $exporters Exporters.
	 * @return mixed
	 */
	public static function exporters( $exporters ) {
		if ( ! is_array( $exporters ) ) {
			return $exporters;
		}
		$exporters[ self::ID ] = array(
			'exporter_friendly_name' => __( 'Salon client card', 'logicweft-salon' ),
			'callback'               => array( self::class, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Adds the eraser.
	 *
	 * @param mixed $erasers Erasers.
	 * @return mixed
	 */
	public static function erasers( $erasers ) {
		if ( ! is_array( $erasers ) ) {
			return $erasers;
		}
		$erasers[ self::ID ] = array(
			'eraser_friendly_name' => __( 'Salon client card', 'logicweft-salon' ),
			'callback'             => array( self::class, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * The export for an email (one page: a person has few cards).
	 *
	 * @param string $email Email.
	 * @param int    $page  Page, from 1.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public static function export( $email, $page = 1 ): array {
		$repository = new ClientRepository();
		$data       = array();
		foreach ( 1 === (int) $page ? $repository->find_by_email( (string) $email ) : array() as $client ) {
			$staff  = null === $client->preferred_staff_id ? null : ( new StaffRepository() )->find( $client->preferred_staff_id );
			$fields = array(
				__( 'Name', 'logicweft-salon' )         => $client->name,
				__( 'Phone', 'logicweft-salon' )        => $client->phone,
				__( 'Other phones', 'logicweft-salon' ) => implode( ', ', $repository->phones( $client->id ) ),
				__( 'Email', 'logicweft-salon' )        => $client->email,
				__( 'Birthday', 'logicweft-salon' )     => null === $client->birth_year() ? $client->birthday_day() : $client->birthday,
				__( 'Allergies', 'logicweft-salon' )    => $client->allergies,
				__( 'Tags', 'logicweft-salon' )         => implode( ', ', $client->tags ),
				__( 'Preferred stylist', 'logicweft-salon' ) => null === $staff ? '' : $staff->display_name,
				__( 'No-shows', 'logicweft-salon' )     => (string) $client->no_show_count,
				__( 'Visits', 'logicweft-salon' )       => (string) $client->visit_count,
				__( 'Spend', 'logicweft-salon' )        => $client->spend_total,
			);
			$data[] = array(
				'group_id'    => 'logicweft-salon-client',
				'group_label' => __( 'Salon client card', 'logicweft-salon' ),
				'item_id'     => 'logicweft-salon-client-' . $client->id,
				'data'        => self::pairs( $fields ),
			);
			foreach ( $repository->notes( $client->id ) as $note ) {
				$data[] = array(
					'group_id'    => 'logicweft-salon-notes',
					'group_label' => __( 'Salon client notes', 'logicweft-salon' ),
					'item_id'     => 'logicweft-salon-note-' . $note->id,
					'data'        => self::pairs(
						array(
							__( 'Date', 'logicweft-salon' ) => $note->created_at,
							__( 'Kind', 'logicweft-salon' ) => 'formula' === $note->kind ? __( 'Formula', 'logicweft-salon' ) : __( 'Note', 'logicweft-salon' ),
							__( 'Note', 'logicweft-salon' ) => $note->body,
						)
					),
				);
			}
		}
		return array(
			'data' => $data,
			'done' => true,
		);
	}

	/**
	 * Erases the cards for an email.
	 *
	 * @param string $email Email.
	 * @param int    $page  Page, from 1.
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public static function erase( $email, $page = 1 ): array {
		$repository = new ClientRepository();
		$removed    = false;
		foreach ( 1 === (int) $page ? $repository->find_by_email( (string) $email ) : array() as $client ) {
			$removed = $repository->erase( $client->id ) || $removed;
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => $removed,
			'messages'       => $removed ? array( __( 'Salon client card: the appointments stay in the salon\'s records without the client\'s details.', 'logicweft-salon' ) ) : array(),
			'done'           => true,
		);
	}

	/**
	 * Name/value pairs, leaving out empty values.
	 *
	 * @param array<string, string> $fields Label => value.
	 * @return array<int, array{name: string, value: string}>
	 */
	private static function pairs( array $fields ): array {
		$out = array();
		foreach ( $fields as $name => $value ) {
			if ( '' !== $value ) {
				$out[] = array(
					'name'  => (string) $name,
					'value' => $value,
				);
			}
		}
		return $out;
	}
}
