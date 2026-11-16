<?php
/**
 * Client card data for the Operator App.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Operator;

use LogicWeft\Salon\Extensions\ExtensionData;
use DateTimeZone;
use LogicWeft\Salon\Appointments\Appointment;
use LogicWeft\Salon\Appointments\AppointmentRepository;
use LogicWeft\Salon\Appointments\StatusMachine as M;
use LogicWeft\Salon\Clients\Client;
use LogicWeft\Salon\Clients\ClientFlags;
use LogicWeft\Salon\Clients\ClientNote;
use LogicWeft\Salon\Clients\ClientRepository;
use LogicWeft\Salon\Locations\LocationRepository;
use LogicWeft\Salon\Products\ProductTypes;
use LogicWeft\Salon\Settings\ClientCardSettings;
use LogicWeft\Salon\Settings\MyDaySettings;
use LogicWeft\Salon\Staff\StaffRepository;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product;

/**
 * The client card (plan C7, ADR-032, design Client-Card): identity, allergy banner, preferences, forms on file,
 * visit history, formulas and notes.
 */
final class ClientCard {

	/**
	 * Statuses that count as a visit.
	 */
	public const VISITED = array( M::FINISHED, M::PAID, M::CLOSED );

	/**
	 * Constructor.
	 *
	 * @param ClientRepository      $clients      Clients.
	 * @param AppointmentRepository $appointments Appointments.
	 * @param StaffRepository       $staff        Staff.
	 */
	public function __construct(
		private readonly ClientRepository $clients = new ClientRepository(),
		private readonly AppointmentRepository $appointments = new AppointmentRepository(),
		private readonly StaffRepository $staff = new StaffRepository(),
	) {
	}

	/**
	 * Search results for the client list.
	 *
	 * @param string $search Phone digits, name or email.
	 * @return array<int, array<string, mixed>>
	 */
	public function search( string $search ): array {
		return array_map(
			static fn ( Client $c ): array => array(
				'id'        => $c->id,
				'name'      => $c->name,
				'phone'     => $c->phone,
				'email'     => $c->email,
				'allergies' => $c->has_allergies(),
			),
			$this->clients->search( $search, 30 )
		);
	}

	/**
	 * Balances an add-on keeps for the client, e.g. package credits, a membership, a gift card or points.
	 *
	 * @param Client $client Client.
	 * @return array<int, array{id: string, label: string, value: string, note: string, tone: string}>
	 */
	public static function balances( Client $client ): array {
		/**
		 * Filters the balances shown on the client card: each `{id, label, value, note, tone}`, plain text, e.g.
		 * `{label: 'Hair spa package', value: '3 of 6 left', note: 'Expires 31 Mar'}`; tone is `info`, `success`,
		 * `warning` or `danger`. Free shows no balances section until one exists.
		 *
		 * @since 1.2.0
		 *
		 * @param array<int, array<string, mixed>> $balances Balances.
		 * @param Client                           $client   The client.
		 */
		return ExtensionData::balances( apply_filters( 'logicweft_salon/client/balances', array(), $client ) );
	}

	/**
	 * The whole card.
	 *
	 * @param Client $client Client.
	 * @return array<string, mixed>
	 */
	public function card( Client $client ): array {
		$zone    = LocationRepository::primary()->zone( wp_timezone() );
		$summary = $this->appointments->client_summary( $client->id, self::VISITED );
		$notes   = $this->clients->notes( $client->id );
		$staff   = array();
		foreach ( $this->staff->all( true ) as $profile ) {
			$staff[] = array(
				'id'   => $profile->id,
				'name' => $profile->display_name,
			);
		}
		$preferred = null === $client->preferred_staff_id ? null : $this->staff->find( $client->preferred_staff_id );
		$formulas  = array_values( array_filter( $notes, static fn ( ClientNote $n ): bool => 'formula' === $n->kind ) );
		/**
		 * Filters the forms on file shown on the client card. Add-ons append `array( 'name' => string, 'status' =>
		 * string, 'signed' => bool )`; Free registers none, so the card shows no forms section until one exists.
		 *
		 * @since 1.0.0
		 *
		 * @param array<int, array<string, mixed>> $forms  Forms.
		 * @param Client                           $client Client.
		 */
		$forms = apply_filters( 'logicweft_salon/client/forms', array(), $client );
		/**
		 * Filters the add-on tabs on the client card, after Visits, Formulas and Notes. Each is `{id, label, count}`:
		 * `id` a key of at most 32 characters, `label` plain text, `count` an int shown on the tab or null. The tab's
		 * panel is the add-on's fill of the Operator App slot `client.tabs` (ADR-075); Free adds no tab.
		 *
		 * @since 1.6.0
		 *
		 * @param array<int, array<string, mixed>> $tabs   Tabs.
		 * @param Client                           $client Client.
		 */
		$tabs = apply_filters( 'logicweft_salon/client/tabs', array(), $client );
		return array(
			'flags'        => ClientFlags::for_client( $client ),
			'balances'     => self::balances( $client ),
			'id'           => $client->id,
			'name'         => $client->name,
			'phone'        => $client->phone,
			'email'        => $client->email,
			'since'        => null === $summary['first'] ? '' : self::date( $summary['first'], $zone, 'M Y' ),
			'visits'       => $summary['count'],
			'noShows'      => $client->no_show_count,
			'birthday'     => null === $client->birth_year() ? $client->birthday_day() : $client->birthday,
			'birthdayText' => self::birthday( $client ),
			'allergies'    => $client->allergies,
			'banner'       => MyDaySettings::allergy_banner() && $client->has_allergies(),
			'preferences'  => array(
				'staffId'   => $client->preferred_staff_id,
				'staffName' => null === $preferred ? '' : $preferred->display_name,
				'tags'      => $client->tags,
			),
			'staff'        => $staff,
			'forms'        => self::forms( (array) $forms ),
			'tabs'         => self::tabs( (array) $tabs ),
			'history'      => array_map( fn ( Appointment $a ): array => $this->visit( $a, $zone ), $this->appointments->for_client( $client->id, ClientCardSettings::visits_shown() ) ),
			'formulas'     => array_map( static fn ( ClientNote $n ): array => self::note( $n, $zone ), array_slice( $formulas, 0, ClientCardSettings::formulas_shown() ) ),
			'notes'        => array_values( array_map( static fn ( ClientNote $n ): array => self::note( $n, $zone ), array_filter( $notes, static fn ( ClientNote $n ): bool => 'note' === $n->kind ) ) ),
		);
	}

	/**
	 * The birthday as the site writes dates ("12 March", with the year when known), or "".
	 *
	 * @param Client $client Client.
	 */
	public static function birthday( Client $client ): string {
		if ( '' === $client->birthday ) {
			return '';
		}
		$at = (int) strtotime( $client->birthday . ' 12:00:00 UTC' );
		/* translators: date format for a birthday without the year, see https://www.php.net/manual/datetime.format.php */
		$format = null === $client->birth_year() ? __( 'j F', 'logicweft-salon' ) : (string) get_option( 'date_format' );
		return (string) wp_date( $format, $at, new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * Add-on tabs from the filter, keeping only well-formed rows, each id once.
	 *
	 * @param array<mixed> $tabs Filter output.
	 * @return array<int, array{id: string, label: string, count: int|null}>
	 */
	public static function tabs( array $tabs ): array {
		$clean = array();
		foreach ( $tabs as $tab ) {
			$id = is_array( $tab ) && is_string( $tab['id'] ?? null ) ? substr( sanitize_key( $tab['id'] ), 0, 32 ) : '';
			if ( '' === $id || isset( $clean[ $id ] ) || ! is_string( $tab['label'] ?? null ) || '' === trim( $tab['label'] ) ) {
				continue;
			}
			$clean[ $id ] = array(
				'id'    => $id,
				'label' => wp_strip_all_tags( $tab['label'] ),
				'count' => is_int( $tab['count'] ?? null ) ? max( 0, $tab['count'] ) : null,
			);
		}
		return array_values( $clean );
	}

	/**
	 * Forms from the filter, keeping only well-formed rows.
	 *
	 * @param array<mixed> $forms Filter output.
	 * @return array<int, array{name: string, status: string, signed: bool}>
	 */
	public static function forms( array $forms ): array {
		$clean = array();
		foreach ( $forms as $form ) {
			if ( is_array( $form ) && isset( $form['name'] ) && is_string( $form['name'] ) && '' !== $form['name'] ) {
				$clean[] = array(
					'name'   => $form['name'],
					'status' => isset( $form['status'] ) && is_string( $form['status'] ) ? $form['status'] : '',
					'signed' => ! empty( $form['signed'] ),
				);
			}
		}
		return $clean;
	}

	/**
	 * One visit row: date, services, stylist, status, total and retail bought.
	 *
	 * @param Appointment  $appointment Appointment.
	 * @param DateTimeZone $zone        Location zone.
	 * @return array<string, mixed>
	 */
	private function visit( Appointment $appointment, DateTimeZone $zone ): array {
		$services = array();
		foreach ( $appointment->items as $item ) {
			$product = wc_get_product( $item->variation_id ?? $item->product_id );
			if ( $product instanceof WC_Product ) {
				$services[] = wp_specialchars_decode( $product->get_name(), ENT_QUOTES );
			}
		}
		$order  = wc_get_order( $appointment->order_id );
		$retail = array();
		$total  = '';
		if ( $order instanceof WC_Order ) {
			$total = html_entity_decode( wp_strip_all_tags( wc_price( (float) $order->get_total(), array( 'currency' => $order->get_currency() ) ) ), ENT_QUOTES, 'UTF-8' );
			foreach ( $order->get_items() as $item ) {
				$product = $item instanceof WC_Order_Item_Product ? $item->get_product() : null;
				if ( $product instanceof WC_Product && ! in_array( $product->get_type(), array( ProductTypes::SERVICE, ProductTypes::ADDON ), true ) ) {
					$retail[] = $item->get_quantity() . ' × ' . $item->get_name();
				}
			}
		}
		$stylist = null === $appointment->staff_id ? null : $this->staff->find( $appointment->staff_id );
		return array(
			'id'       => $appointment->id,
			'date'     => wp_date( (string) get_option( 'date_format' ), $appointment->start_at->getTimestamp(), $zone ),
			'time'     => wp_date( (string) get_option( 'time_format' ), $appointment->start_at->getTimestamp(), $zone ),
			'status'   => $appointment->status,
			'services' => $services,
			'staff'    => null === $stylist ? '' : $stylist->display_name,
			'total'    => $total,
			'retail'   => $retail,
		);
	}

	/**
	 * One note.
	 *
	 * @param ClientNote   $note Note.
	 * @param DateTimeZone $zone Location zone.
	 * @return array<string, mixed>
	 */
	private static function note( ClientNote $note, DateTimeZone $zone ): array {
		$author = null === $note->author_user_id ? false : get_userdata( $note->author_user_id );
		return array(
			'id'         => $note->id,
			'kind'       => $note->kind,
			'body'       => $note->body,
			'visibility' => $note->visibility,
			'date'       => '' === $note->created_at ? '' : self::date( $note->created_at, $zone, (string) get_option( 'date_format' ) ),
			'author'     => false === $author ? '' : $author->display_name,
		);
	}

	/**
	 * A UTC "Y-m-d H:i:s" as a local date.
	 *
	 * @param string       $utc    UTC datetime.
	 * @param DateTimeZone $zone   Zone.
	 * @param string       $format Date format.
	 */
	private static function date( string $utc, DateTimeZone $zone, string $format ): string {
		return (string) wp_date( $format, (int) strtotime( $utc . ' UTC' ), $zone );
	}
}
