<?php
/**
 * Clients in the database.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Clients;

use LogicWeft\Salon\Staff\Role;
use InvalidArgumentException;
use RuntimeException;
use LogicWeft\Salon\Install\Schema;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own tables; this class is their only reader and writer.

/**
 * The only code that reads and writes `logicweft_salon_clients` and `logicweft_salon_client_notes`. The phone is the key
 * (ADR-011); every write fires `logicweft_salon/client/updated` with the stored client after it is saved.
 */
final class ClientRepository {

	private const DATETIME = 'Y-m-d H:i:s';

	/**
	 * Creates the repository.
	 *
	 * @param AllergyCipher|null $cipher Cipher for the allergies; the site's by default.
	 */
	public function __construct( private ?AllergyCipher $cipher = null ) {
	}

	/**
	 * The cipher.
	 */
	private function cipher(): AllergyCipher {
		$this->cipher ??= AllergyCipher::for_site();
		return $this->cipher;
	}

	/**
	 * Full table name.
	 *
	 * @param string $table Short name.
	 */
	private static function table( string $table ): string {
		global $wpdb;
		return Schema::names( $wpdb->prefix )[ $table ];
	}

	/**
	 * A client by id.
	 *
	 * @param int $id Client id.
	 */
	public function find( int $id ): ?Client {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table( 'clients' ), $id ), ARRAY_A );
		return is_array( $row ) ? $this->client( $row ) : null;
	}

	/**
	 * A client by phone, in any format.
	 *
	 * @param string $phone Phone as typed.
	 */
	public function find_by_phone( string $phone ): ?Client {
		global $wpdb;
		$key = Phone::normalize( $phone );
		if ( '' === $key ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE phone = %s', self::table( 'clients' ), $key ), ARRAY_A );
		return is_array( $row ) ? $this->client( $row ) : null;
	}

	/**
	 * The client linked to a WooCommerce customer.
	 *
	 * @param int $customer_id WordPress user id.
	 */
	public function find_by_customer( int $customer_id ): ?Client {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE customer_id = %d ORDER BY id LIMIT 1', self::table( 'clients' ), $customer_id ), ARRAY_A );
		return is_array( $row ) ? $this->client( $row ) : null;
	}

	/**
	 * Clients whose phone contains the digits, or whose name or email contains the text (spec "Client list and
	 * search", phone partial and name).
	 *
	 * @param string $query Search text.
	 * @param int    $limit Most results.
	 * @return Client[]
	 */
	public function search( string $query, int $limit = 20 ): array {
		global $wpdb;
		$query = trim( $query );
		if ( '' === $query ) {
			return array();
		}
		$digits = Phone::digits( $query );
		$like   = '%' . $wpdb->esc_like( $query ) . '%';
		$rows   = strlen( $digits ) >= 3
			? $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE phone LIKE %s OR name LIKE %s ORDER BY name, id LIMIT %d', self::table( 'clients' ), '%' . $wpdb->esc_like( $digits ) . '%', $like, $limit ), ARRAY_A )
			: $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE name LIKE %s OR email LIKE %s ORDER BY name, id LIMIT %d', self::table( 'clients' ), $like, $like, $limit ), ARRAY_A );
		return array_map( array( $this, 'client' ), is_array( $rows ) ? array_values( $rows ) : array() );
	}

	/**
	 * Inserts or updates a client (keyed by id, else by phone) and returns it as stored. A client without a
	 * customer is linked to the WooCommerce customer with the same email, when exactly one exists.
	 *
	 * @param Client $client Client.
	 *
	 * @throws InvalidArgumentException When the phone is not a phone number or belongs to another client.
	 * @throws RuntimeException When the write fails.
	 */
	public function save( Client $client ): Client {
		global $wpdb;
		$phone = Phone::normalize( $client->phone );
		if ( '' === $phone ) {
			$error = new InvalidArgumentException( 'A client needs a valid phone number.' );
			throw $error;
		}
		$existing = $client->id > 0 ? $this->find( $client->id ) : $this->find_by_phone( $phone );
		$owner    = $this->find_by_phone( $phone );
		if ( null !== $owner && ( null === $existing || $owner->id !== $existing->id ) ) {
			$error = new InvalidArgumentException( 'Another client has this phone number.' );
			throw $error;
		}
		$customer_id = $client->customer_id ?? $existing?->customer_id ?? $this->customer_for_email( $client->email );
		$now         = gmdate( self::DATETIME );
		$data        = array(
			'phone'              => $phone,
			'customer_id'        => $customer_id,
			'name'               => $client->name,
			'email'              => $client->email,
			'preferred_staff_id' => $client->preferred_staff_id,
			'allergies'          => $this->cipher()->encrypt( $client->allergies ),
			'tags_json'          => (string) wp_json_encode( array_values( $client->tags ) ),
			'no_show_count'      => $client->no_show_count,
			'updated_at'         => $now,
		);
		if ( null === $existing ) {
			$data['created_at'] = $now;
			$ok                 = $wpdb->insert( self::table( 'clients' ), $data );
			$id                 = (int) $wpdb->insert_id;
		} else {
			$ok = $wpdb->update( self::table( 'clients' ), $data, array( 'id' => $existing->id ) );
			$id = $existing->id;
		}
		$saved = false === $ok ? null : $this->find( $id );
		if ( null === $saved ) {
			$error = new RuntimeException( 'The client could not be saved.' );
			throw $error;
		}
		/**
		 * Fires after a client is created or changed, or a note is added to their card.
		 *
		 * @since 1.0.0
		 *
		 * @param Client $saved The client as stored.
		 */
		do_action( 'logicweft_salon/client/updated', $saved );
		return $saved;
	}

	/**
	 * The client with this phone, created with the details when there is none (booking and walk-ins).
	 *
	 * @param string $phone Phone as typed.
	 * @param string $name  Name for a new client.
	 * @param string $email Email for a new client.
	 */
	public function find_or_create( string $phone, string $name = '', string $email = '' ): Client {
		return $this->find_by_phone( $phone ) ?? $this->save( new Client( 0, $phone, $name, $email ) );
	}

	/**
	 * Links a client to a WooCommerce customer.
	 *
	 * @param int $client_id   Client.
	 * @param int $customer_id WordPress user id.
	 *
	 * @throws InvalidArgumentException When either does not exist.
	 */
	public function link_customer( int $client_id, int $customer_id ): Client {
		$client = $this->find( $client_id );
		if ( null === $client || false === get_userdata( $customer_id ) ) {
			$error = new InvalidArgumentException( 'Unknown client or customer.' );
			throw $error;
		}
		return $this->save( $client->with( array( 'customer_id' => $customer_id ) ) );
	}

	/**
	 * Unlinks every client card linked to a staff account (anyone who can open the front desk app); returns how many.
	 * The cards and their history stay. Run once on the upgrade to 1.3.0, which stopped making such links.
	 */
	public function unlink_staff(): int {
		global $wpdb;
		$staff = get_users(
			array(
				'capability' => Role::CAP_OPERATOR,
				'fields'     => 'ID',
			)
		);
		$ids   = array_values( array_filter( array_map( 'intval', $staff ), static fn( int $id ): bool => $id > 0 ) );
		if ( array() === $ids ) {
			return 0;
		}
		$in = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Our own table, once on upgrade; $in is only %d placeholders, passed in one array.
		$unlinked = $wpdb->query( $wpdb->prepare( "UPDATE %i SET customer_id = NULL WHERE customer_id IN ({$in})", array_merge( array( self::table( 'clients' ) ), $ids ) ) );
		return is_int( $unlinked ) ? $unlinked : 0;
	}

	/**
	 * Adds a note and returns it as stored.
	 *
	 * @param ClientNote $note Note.
	 *
	 * @throws InvalidArgumentException When the client, kind or visibility is unknown.
	 * @throws RuntimeException When the write fails.
	 */
	public function add_note( ClientNote $note ): ClientNote {
		global $wpdb;
		$client = $this->find( $note->client_id );
		if ( null === $client || ! in_array( $note->kind, ClientNote::KINDS, true ) || ! in_array( $note->visibility, array( ClientNote::STAFF, ClientNote::CLIENT ), true ) ) {
			$error = new InvalidArgumentException( 'Unknown client, note kind or visibility.' );
			throw $error;
		}
		$ok = $wpdb->insert(
			self::table( 'client_notes' ),
			array(
				'client_id'      => $note->client_id,
				'appointment_id' => $note->appointment_id,
				'kind'           => $note->kind,
				'body'           => $note->body,
				'visibility'     => $note->visibility,
				'author_user_id' => $note->author_user_id,
				'created_at'     => gmdate( self::DATETIME ),
			)
		);
		if ( false === $ok ) {
			$error = new RuntimeException( 'The note could not be saved.' );
			throw $error;
		}
		$id = (int) $wpdb->insert_id;
		/**
		 * This action is documented in src/Clients/ClientRepository.php
		 *
		 * @since 1.0.0
		 */
		do_action( 'logicweft_salon/client/updated', $client );
		foreach ( $this->notes( $note->client_id ) as $stored ) {
			if ( $stored->id === $id ) {
				return $stored;
			}
		}
		$error = new RuntimeException( 'The note could not be read back.' );
		throw $error;
	}

	/**
	 * A client's notes, newest first.
	 *
	 * @param int         $client_id  Client.
	 * @param string|null $visibility Only this visibility, or every note.
	 * @return ClientNote[]
	 */
	public function notes( int $client_id, ?string $visibility = null ): array {
		global $wpdb;
		$rows = null === $visibility
			? $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE client_id = %d ORDER BY created_at DESC, id DESC', self::table( 'client_notes' ), $client_id ), ARRAY_A )
			: $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE client_id = %d AND visibility = %s ORDER BY created_at DESC, id DESC', self::table( 'client_notes' ), $client_id, $visibility ), ARRAY_A );
		return array_map(
			static fn ( array $row ): ClientNote => new ClientNote(
				(int) $row['id'],
				(int) $row['client_id'],
				(string) $row['body'],
				(string) $row['kind'],
				(string) $row['visibility'],
				null === $row['appointment_id'] ? null : (int) $row['appointment_id'],
				null === $row['author_user_id'] ? null : (int) $row['author_user_id'],
				(string) $row['created_at']
			),
			is_array( $rows ) ? array_values( $rows ) : array()
		);
	}

	/**
	 * The one WordPress user with this email, else null. Never a staff account: a client card linked to staff would
	 * show the client's bookings in their account, and an add-on may trust the link (P3.1c).
	 *
	 * @param string $email Email.
	 */
	private function customer_for_email( string $email ): ?int {
		if ( '' === $email ) {
			return null;
		}
		$user = get_user_by( 'email', $email );
		return false === $user || user_can( $user, Role::CAP_OPERATOR ) ? null : (int) $user->ID;
	}

	/**
	 * A client from a row.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	private function client( array $row ): Client {
		$tags = json_decode( (string) ( $row['tags_json'] ?? '' ), true );
		return new Client(
			(int) $row['id'],
			(string) $row['phone'],
			(string) $row['name'],
			(string) $row['email'],
			null === $row['customer_id'] ? null : (int) $row['customer_id'],
			null === $row['preferred_staff_id'] ? null : (int) $row['preferred_staff_id'],
			$this->cipher()->decrypt( (string) ( $row['allergies'] ?? '' ) ),
			is_array( $tags ) ? array_values( array_map( 'strval', $tags ) ) : array(),
			(int) $row['no_show_count']
		);
	}

	/**
	 * Deletes a client and their notes (the demo's removal).
	 *
	 * @param int $id Client id.
	 * @return bool Whether the client existed and was deleted.
	 */
	public function delete( int $id ): bool {
		global $wpdb;
		$wpdb->delete( self::table( 'client_notes' ), array( 'client_id' => $id ) );
		return 1 === $wpdb->delete( self::table( 'clients' ), array( 'id' => $id ) );
	}
}
