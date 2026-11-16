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
 * The only code that reads and writes `logicweft_salon_clients`, `logicweft_salon_client_notes` and
 * `logicweft_salon_client_phones` (merge() and erase() also move or clear the client's rows in other tables). The phone is the key
 * (ADR-011); every write fires `logicweft_salon/client/updated` with the stored client after it is saved.
 */
final class ClientRepository {

	private const DATETIME = 'Y-m-d H:i:s';

	/** An erased card's phone starts with this: no phone number normalises to it. */
	public const ERASED = 'erased-';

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
		if ( ! is_array( $row ) ) {
			// A client's other numbers (a merged card's, ADR-075).
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT c.* FROM %i c INNER JOIN %i p ON p.client_id = c.id WHERE p.phone = %s', self::table( 'clients' ), self::table( 'client_phones' ), $key ), ARRAY_A );
		}
		return is_array( $row ) ? $this->client( $row ) : null;
	}

	/**
	 * Clients with this email, or linked to the WordPress user with it (privacy requests).
	 *
	 * @param string $email Email.
	 * @return Client[]
	 */
	public function find_by_email( string $email ): array {
		global $wpdb;
		$email = trim( $email );
		if ( '' === $email ) {
			return array();
		}
		$user = get_user_by( 'email', $email );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE email = %s OR customer_id = %d ORDER BY id', self::table( 'clients' ), $email, false === $user ? 0 : (int) $user->ID ), ARRAY_A );
		return array_map( array( $this, 'client' ), is_array( $rows ) ? array_values( $rows ) : array() );
	}

	/**
	 * Clients by id, in the order given; unknown ids are left out.
	 *
	 * @param int[] $ids Client ids.
	 * @return Client[]
	 */
	public function find_many( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$in = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in is only %d placeholders, passed in one array.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE id IN ({$in})", array_merge( array( self::table( 'clients' ) ), $ids ) ), ARRAY_A );
		$by   = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$by[ (int) $row['id'] ] = $this->client( $row );
		}
		return array_values( array_filter( array_map( static fn( int $id ): ?Client => $by[ $id ] ?? null, $ids ) ) );
	}

	/**
	 * A client's other phone numbers, oldest first.
	 *
	 * @param int $client_id Client.
	 * @return string[]
	 */
	public function phones( int $client_id ): array {
		global $wpdb;
		$rows = $wpdb->get_col( $wpdb->prepare( 'SELECT phone FROM %i WHERE client_id = %d ORDER BY id', self::table( 'client_phones' ), $client_id ) );
		return array_map( 'strval', is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Adds another phone number to a client.
	 *
	 * @param int    $client_id Client.
	 * @param string $phone     Phone as typed.
	 *
	 * @throws InvalidArgumentException When the phone is not a phone number or belongs to another client.
	 */
	public function add_phone( int $client_id, string $phone ): void {
		global $wpdb;
		$key   = Phone::normalize( $phone );
		$owner = '' === $key ? null : $this->find_by_phone( $key );
		if ( '' === $key || null === $this->find( $client_id ) || ( null !== $owner && $owner->id !== $client_id ) ) {
			$error = new InvalidArgumentException( 'That phone number is not valid or belongs to another client.' );
			throw $error;
		}
		if ( null === $owner ) {
			$wpdb->insert(
				self::table( 'client_phones' ),
				array(
					'phone'      => $key,
					'client_id'  => $client_id,
					'created_at' => gmdate( self::DATETIME ),
				)
			);
		}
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
	 * Clients whose phone (or another of their numbers) contains the digits, or whose name or email contains the
	 * text (spec "Client list and search", phone partial and name), by name.
	 *
	 * @param string $query Search text.
	 * @param int    $limit Most results.
	 * @return Client[]
	 */
	public function search( string $query, int $limit = 20 ): array {
		$query = trim( $query );
		return '' === $query ? array() : ( new ClientQuery( array( 'search' => $query ) ) )->clients( 1, $limit );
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
		if ( 0 === $client->id && null !== $existing && $existing->phone !== $phone ) {
			// Found by one of the client's other numbers: their main number stays.
			$phone = $existing->phone;
		}
		$owner = $this->find_by_phone( $phone );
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
			'birthday'           => '' === $client->birthday ? null : $client->birthday,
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
		// A client's main number is never also one of their other numbers.
		$wpdb->delete( self::table( 'client_phones' ), array( 'phone' => $phone ) );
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
			(int) $row['no_show_count'],
			is_string( $row['birthday'] ?? null ) ? $row['birthday'] : '',
			(int) ( $row['visit_count'] ?? 0 ),
			is_string( $row['last_visit_at'] ?? null ) ? (int) strtotime( $row['last_visit_at'] . ' UTC' ) : null,
			self::decimal( (string) ( $row['spend_total'] ?? '0' ) )
		);
	}

	/**
	 * A stored decimal without trailing zeros ("12.5000" → "12.5", "40.0000" → "40").
	 *
	 * @param string $value Decimal from the database.
	 */
	private static function decimal( string $value ): string {
		if ( ! str_contains( $value, '.' ) ) {
			return '' === $value ? '0' : $value;
		}
		$trimmed = rtrim( rtrim( $value, '0' ), '.' );
		return '' === $trimmed || '-' === $trimmed ? '0' : $trimmed;
	}

	/**
	 * Counts one paid visit (an order) for a client: visits, the last visit's start and what it came to.
	 *
	 * @param int    $client_id Client.
	 * @param int    $start     The visit's start, UTC seconds.
	 * @param string $amount    What the order came to, a decimal string.
	 */
	public function count_visit( int $client_id, int $start, string $amount ): void {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET visit_count = visit_count + 1, last_visit_at = GREATEST(COALESCE(last_visit_at, %s), %s), spend_total = spend_total + %s WHERE id = %d',
				self::table( 'clients' ),
				gmdate( self::DATETIME, $start ),
				gmdate( self::DATETIME, $start ),
				self::amount( $amount ),
				$client_id
			)
		);
	}

	/**
	 * Takes a refund off a client's spend, never below zero.
	 *
	 * @param int    $client_id Client.
	 * @param string $amount    Refunded, a decimal string.
	 */
	public function take_off_spend( int $client_id, string $amount ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET spend_total = GREATEST(spend_total - %s, 0) WHERE id = %d', self::table( 'clients' ), self::amount( $amount ), $client_id ) );
	}

	/**
	 * Sets a client's figures (the backfill).
	 *
	 * @param int      $client_id Client.
	 * @param int      $visits    Paid visits.
	 * @param int|null $last      Last visit's start, UTC seconds.
	 * @param string   $spend     Spend, a decimal string.
	 */
	public function set_stats( int $client_id, int $visits, ?int $last, string $spend ): void {
		global $wpdb;
		$wpdb->update(
			self::table( 'clients' ),
			array(
				'visit_count'   => max( 0, $visits ),
				'last_visit_at' => null === $last ? null : gmdate( self::DATETIME, $last ),
				'spend_total'   => self::amount( $spend ),
			),
			array( 'id' => $client_id )
		);
	}

	/**
	 * A decimal string safe for SQL ("0" when it is not one).
	 *
	 * @param string $amount Amount.
	 */
	private static function amount( string $amount ): string {
		return 1 === preg_match( '/^-?\d{1,14}(\.\d{1,4})?$/', trim( $amount ) ) ? trim( $amount ) : '0';
	}

	/** Free's tables that point at a client, moved by merge(). */
	private const CLIENT_TABLES = array( 'appointments', 'client_notes', 'waitlist', 'queue' );

	/**
	 * Merges two cards of the same person (ADR-075 §5): in one transaction the drop's appointments, notes, waitlist
	 * entries and queue rows move to the kept client; the kept client's empty fields are filled from the drop, tags
	 * and allergies joined, no-shows and figures added; the drop's phone numbers become the kept client's other
	 * numbers; the drop is deleted. `logicweft_salon/client/merged` fires after the commit, so add-ons move their
	 * own rows.
	 *
	 * @param Client $keep The client to keep.
	 * @param Client $drop The client merged into it.
	 *
	 * @throws InvalidArgumentException When they are the same client, or linked to two different customers.
	 * @throws RuntimeException When a write fails (nothing is changed).
	 */
	public function merge( Client $keep, Client $drop ): Client {
		global $wpdb;
		$keep = $this->find( $keep->id );
		$drop = $this->find( $drop->id );
		if ( null === $keep || null === $drop || $keep->id === $drop->id ) {
			$error = new InvalidArgumentException( 'Choose two different clients.' );
			throw $error;
		}
		if ( null !== $keep->customer_id && null !== $drop->customer_id && $keep->customer_id !== $drop->customer_id ) {
			$error = new InvalidArgumentException( 'These clients have two different customer accounts.' );
			throw $error;
		}
		$allergies = array_values( array_unique( array_filter( array( trim( $keep->allergies ), trim( $drop->allergies ) ), static fn( string $text ): bool => '' !== $text ) ) );
		$fields    = array(
			'name'               => '' !== $keep->name ? $keep->name : $drop->name,
			'email'              => '' !== $keep->email ? $keep->email : $drop->email,
			'customer_id'        => $keep->customer_id ?? $drop->customer_id,
			'preferred_staff_id' => $keep->preferred_staff_id ?? $drop->preferred_staff_id,
			'allergies'          => $this->cipher()->encrypt( implode( "\n", $allergies ) ),
			'tags_json'          => (string) wp_json_encode( array_values( array_unique( array_merge( $keep->tags, $drop->tags ) ) ) ),
			'birthday'           => '' !== $keep->birthday ? $keep->birthday : ( '' !== $drop->birthday ? $drop->birthday : null ),
			'updated_at'         => gmdate( self::DATETIME ),
		);
		$phones    = array_merge( array( $drop->phone ), $this->phones( $drop->id ) );
		$wpdb->query( 'START TRANSACTION' );
		$ok = true;
		foreach ( self::CLIENT_TABLES as $table ) {
			$ok = $ok && false !== $wpdb->update( self::table( $table ), array( 'client_id' => $keep->id ), array( 'client_id' => $drop->id ) );
		}
		$ok = $ok && false !== $wpdb->delete( self::table( 'client_phones' ), array( 'client_id' => $drop->id ) );
		$ok = $ok && 1 === $wpdb->delete( self::table( 'clients' ), array( 'id' => $drop->id ) );
		foreach ( $phones as $phone ) {
			$ok = $ok && false !== $wpdb->insert(
				self::table( 'client_phones' ),
				array(
					'phone'      => $phone,
					'client_id'  => $keep->id,
					'created_at' => gmdate( self::DATETIME ),
				)
			);
		}
		$ok = $ok && false !== $wpdb->update( self::table( 'clients' ), $fields, array( 'id' => $keep->id ) );
		$ok = $ok && false !== $wpdb->query( $wpdb->prepare( 'UPDATE %i SET no_show_count = no_show_count + %d, visit_count = visit_count + %d, spend_total = spend_total + %s WHERE id = %d', self::table( 'clients' ), $drop->no_show_count, $drop->visit_count, self::amount( $drop->spend_total ), $keep->id ) );
		if ( null !== $drop->last_visit_at ) {
			$last = gmdate( self::DATETIME, $drop->last_visit_at );
			$ok   = $ok && false !== $wpdb->query( $wpdb->prepare( 'UPDATE %i SET last_visit_at = GREATEST(COALESCE(last_visit_at, %s), %s) WHERE id = %d', self::table( 'clients' ), $last, $last, $keep->id ) );
		}
		if ( ! $ok ) {
			$wpdb->query( 'ROLLBACK' );
			wp_cache_flush();
			$error = new RuntimeException( 'The clients could not be merged.' );
			throw $error;
		}
		$wpdb->query( 'COMMIT' );
		$merged = $this->find( $keep->id );
		if ( null === $merged ) {
			$error = new RuntimeException( 'The merged client could not be read back.' );
			throw $error;
		}
		/**
		 * Fires after two clients were merged (after the commit): the drop's rows in Free's tables now belong to the
		 * kept client and the drop is deleted. Add-ons move their own rows that point at the drop.
		 *
		 * @since 1.6.0
		 *
		 * @param Client $merged  The kept client, as stored after the merge.
		 * @param int    $drop_id The merged client's id, which no longer exists.
		 */
		do_action( 'logicweft_salon/client/merged', $merged, $drop->id );
		/**
		 * This action is documented in src/Clients/ClientRepository.php
		 *
		 * @since 1.0.0
		 */
		do_action( 'logicweft_salon/client/updated', $merged );
		return $merged;
	}

	/**
	 * Erases a client's personal data (a privacy request, ADR-075 §6): the card keeps its id and appointments for
	 * the salon's books, but loses its name, phone, email, birthday, allergies, tags, preferred stylist and
	 * customer link; their notes, other numbers and waitlist entries are deleted, and queue rows lose name and phone.
	 *
	 * @param int $id Client.
	 * @return bool Whether the client existed.
	 */
	public function erase( int $id ): bool {
		global $wpdb;
		if ( null === $this->find( $id ) ) {
			return false;
		}
		$wpdb->delete( self::table( 'client_notes' ), array( 'client_id' => $id ) );
		$wpdb->delete( self::table( 'client_phones' ), array( 'client_id' => $id ) );
		$wpdb->delete( self::table( 'waitlist' ), array( 'client_id' => $id ) );
		$wpdb->update(
			self::table( 'queue' ),
			array(
				'name'  => '',
				'phone' => '',
			),
			array( 'client_id' => $id )
		);
		$wpdb->update(
			self::table( 'clients' ),
			array(
				// The phone column is unique and required: a value no phone normalises to.
				'phone'              => self::ERASED . $id,
				'customer_id'        => null,
				'name'               => '',
				'email'              => '',
				'preferred_staff_id' => null,
				'allergies'          => '',
				'tags_json'          => '[]',
				'birthday'           => null,
				'updated_at'         => gmdate( self::DATETIME ),
			),
			array( 'id' => $id )
		);
		return true;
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
		$wpdb->delete( self::table( 'client_phones' ), array( 'client_id' => $id ) );
		return 1 === $wpdb->delete( self::table( 'clients' ), array( 'id' => $id ) );
	}
}
