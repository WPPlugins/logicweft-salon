<?php
/**
 * LogicWeft Salon → Import.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Admin;

use InvalidArgumentException;
use LogicWeft\Salon\Import\Csv;
use LogicWeft\Salon\Import\Importer;
use LogicWeft\Salon\Import\Imports;
use LogicWeft\Salon\Vendor\WcOpsCore\Input\Input;

/**
 * CSV import in two steps (ADR-044): upload, which parses, sanitizes and checks every row and deletes the file, then a
 * preview that writes the valid rows only when confirmed. Each step has its own nonce; the rows wait in a per-user
 * transient for an hour.
 */
final class ImportScreen {

	public const SLUG = 'logicweft-salon-import';

	public const CAPABILITY = 'manage_woocommerce';

	private const PREVIEW_NONCE = 'logicweft_salon_import_preview';

	private const ROWS = 'logicweft_salon_import_';

	private const NOTICE = 'logicweft_salon_import_notice_';

	private const FIELD = 'logicweft_salon_csv';

	/**
	 * Hooks the menu, the assets and the two handlers.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'admin_post_logicweft_salon_import_upload', array( self::class, 'handle_upload' ) );
		add_action( 'admin_post_logicweft_salon_import_run', array( self::class, 'handle_run' ) );
	}

	/**
	 * LogicWeft Salon → Import.
	 */
	public static function menu(): void {
		Menu::add();
		add_submenu_page( Menu::SLUG, __( 'Import', 'logicweft-salon' ), __( 'Import', 'logicweft-salon' ), self::CAPABILITY, self::SLUG, array( self::class, 'render' ) );
	}

	/**
	 * Admin rows at 32px.
	 *
	 * @param string $hook Screen hook.
	 */
	public static function enqueue( string $hook ): void {
		if ( str_ends_with( $hook, '_page_' . self::SLUG ) ) {
			AdminStyle::rows();
		}
	}

	/**
	 * Uploads, parses and checks a file, then shows its preview.
	 */
	public static function handle_upload(): void {
		self::can();
		check_admin_referer( 'logicweft_salon_import_upload' );
		$type     = self::type( isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : '' );
		$importer = Imports::types()[ $type ] ?? null;
		if ( ! $importer instanceof Importer ) {
			self::done( 'error', __( 'Choose what to import.', 'logicweft-salon' ) );
		}
		if ( ! isset( $_FILES[ self::FIELD ]['name'], $_FILES[ self::FIELD ]['tmp_name'], $_FILES[ self::FIELD ]['error'], $_FILES[ self::FIELD ]['size'] ) ) {
			self::done( 'error', __( 'Choose a CSV file.', 'logicweft-salon' ) );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$file   = array(
			'name'     => sanitize_file_name( wp_unslash( $_FILES[ self::FIELD ]['name'] ) ),
			'type'     => isset( $_FILES[ self::FIELD ]['type'] ) ? sanitize_mime_type( wp_unslash( $_FILES[ self::FIELD ]['type'] ) ) : '',
			'tmp_name' => sanitize_text_field( $_FILES[ self::FIELD ]['tmp_name'] ),
			'error'    => absint( $_FILES[ self::FIELD ]['error'] ),
			'size'     => absint( $_FILES[ self::FIELD ]['size'] ),
		);
		$upload = wp_handle_upload(
			$file,
			array(
				'test_form' => false,
				'mimes'     => array( 'csv' => 'text/csv' ),
			)
		);
		if ( isset( $upload['error'] ) || ! isset( $upload['file'] ) ) {
			self::done( 'error', is_string( $upload['error'] ?? null ) ? $upload['error'] : __( 'The file could not be uploaded.', 'logicweft-salon' ) );
		}
		self::preview_file( $type, $importer, (string) $upload['file'] );
	}

	/**
	 * Parses a stored upload into the preview, deletes it and redirects to the preview; exits.
	 *
	 * @param string   $type     Importer id.
	 * @param Importer $importer Importer.
	 * @param string   $path     Uploaded file.
	 * @return never
	 */
	public static function preview_file( string $type, Importer $importer, string $path ): never {
		$text = is_readable( $path ) && filesize( $path ) <= Csv::MAX_BYTES ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file wp_handle_upload() just stored.
		wp_delete_file( $path );
		if ( false === $text ) {
			self::done( 'error', __( 'The file is too big. Split it into files of 1 MB or less.', 'logicweft-salon' ) );
		}
		try {
			$records = Csv::parse( $text );
		} catch ( InvalidArgumentException $error ) {
			self::done( 'error', self::parse_error( $error->getMessage() ) );
		}
		$token = strtolower( wp_generate_password( 20, false ) );
		set_transient(
			self::ROWS . get_current_user_id() . '_' . $token,
			array(
				'type' => $type,
				'rows' => Imports::prepare( $importer, $records ),
			),
			HOUR_IN_SECONDS
		);
		self::redirect(
			add_query_arg(
				array(
					'token'    => $token,
					'_wpnonce' => wp_create_nonce( self::PREVIEW_NONCE ),
				),
				admin_url( 'admin.php?page=' . self::SLUG )
			)
		);
	}

	/**
	 * Writes the previewed rows.
	 */
	public static function handle_run(): void {
		self::can();
		check_admin_referer( 'logicweft_salon_import_run' );
		$token = self::token( isset( $_POST['token'] ) ? sanitize_key( wp_unslash( $_POST['token'] ) ) : '' );
		$batch = '' === $token ? null : self::batch( $token );
		if ( null === $batch ) {
			self::done( 'error', __( 'That preview has expired. Upload the file again.', 'logicweft-salon' ) );
		}
		delete_transient( self::ROWS . get_current_user_id() . '_' . $token );
		$count = Imports::run( $batch['importer'], $batch['rows'] );
		/* translators: %s: number of rows. */
		self::done( 'success', sprintf( _n( '%s row imported.', '%s rows imported.', $count, 'logicweft-salon' ), number_format_i18n( $count ) ) );
	}

	/**
	 * Prints the upload form, or the preview of an uploaded file.
	 */
	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to import.', 'logicweft-salon' ), 403 );
		}
		$batch = null;
		$token = '';
		if ( isset( $_GET['_wpnonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), self::PREVIEW_NONCE ) ) {
			$token = self::token( isset( $_GET['token'] ) ? sanitize_key( wp_unslash( $_GET['token'] ) ) : '' );
			$batch = '' === $token ? null : self::batch( $token );
		}
		echo '<div class="wrap lws-admin"><h1>' . esc_html__( 'Import from CSV', 'logicweft-salon' ) . '</h1>';
		self::notice();
		if ( null === $batch ) {
			self::render_upload();
		} else {
			self::render_preview( $token, $batch['importer'], $batch['rows'] );
		}
		echo '</div>';
	}

	/**
	 * The upload form and each importer's columns.
	 */
	private static function render_upload(): void {
		$types = Imports::types();
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="logicweft_salon_import_upload">';
		wp_nonce_field( 'logicweft_salon_import_upload' );
		echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="logicweft_salon_import_type">' . esc_html__( 'Import', 'logicweft-salon' ) . '</label></th><td><select id="logicweft_salon_import_type" name="type">';
		foreach ( $types as $id => $importer ) {
			echo '<option value="' . esc_attr( $id ) . '">' . esc_html( $importer->label() ) . '</option>';
		}
		echo '</select></td></tr>';
		echo '<tr><th scope="row"><label for="logicweft_salon_csv">' . esc_html__( 'CSV file', 'logicweft-salon' ) . '</label></th><td><input type="file" id="logicweft_salon_csv" name="' . esc_attr( self::FIELD ) . '" accept=".csv,text/csv" required>';
		/* translators: %s: maximum number of rows. */
		echo '<p class="description">' . esc_html( sprintf( __( 'UTF-8, comma separated, with a header row. Up to 1 MB and %s rows. You see a preview before anything is saved.', 'logicweft-salon' ), number_format_i18n( Csv::MAX_ROWS ) ) ) . '</p></td></tr></table>';
		submit_button( __( 'Upload and preview', 'logicweft-salon' ) );
		echo '</form>';
		foreach ( $types as $importer ) {
			/* translators: %s: import type, e.g. Services. */
			echo '<h2>' . esc_html( sprintf( __( '%s columns', 'logicweft-salon' ), $importer->label() ) ) . '</h2><table class="widefat striped"><tbody>';
			foreach ( $importer->columns() as $column => $help ) {
				echo '<tr><th scope="row"><code>' . esc_html( $column ) . '</code></th><td>' . esc_html( $help ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
	}

	/**
	 * The checked rows and the confirm button.
	 *
	 * @param string                                                                           $token    Preview token.
	 * @param Importer                                                                         $importer Importer.
	 * @param array<int, array{values: array<string, mixed>, status: string, message: string}> $rows     Rows.
	 */
	private static function render_preview( string $token, Importer $importer, array $rows ): void {
		$counts = array_count_values( array_column( $rows, 'status' ) );
		$create = $counts[ Imports::CREATE ] ?? 0;
		/* translators: 1: import type, 2: rows to create, 3: rows skipped, 4: rows with errors. */
		echo '<p>' . esc_html( sprintf( __( '%1$s: %2$s to create, %3$s skipped, %4$s with errors. Nothing is saved until you import.', 'logicweft-salon' ), $importer->label(), number_format_i18n( $create ), number_format_i18n( $counts[ Imports::SKIP ] ?? 0 ), number_format_i18n( $counts[ Imports::ERROR ] ?? 0 ) ) ) . '</p>';
		$columns = array_keys( $importer->columns() );
		echo '<div class="lws-import-preview"><table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Row', 'logicweft-salon' ) . '</th><th scope="col">' . esc_html__( 'Result', 'logicweft-salon' ) . '</th>';
		foreach ( $columns as $column ) {
			echo '<th scope="col"><code>' . esc_html( $column ) . '</code></th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $i => $row ) {
			$label = Imports::CREATE === $row['status'] ? __( 'Create', 'logicweft-salon' ) : $row['message'];
			echo '<tr><td>' . esc_html( number_format_i18n( $i + 2 ) ) . '</td><td' . ( Imports::ERROR === $row['status'] ? ' class="lws-import-error"' : '' ) . '>' . esc_html( $label ) . '</td>';
			foreach ( $columns as $column ) {
				$value = $row['values'][ $column ] ?? '';
				echo '<td>' . esc_html( is_bool( $value ) ? ( $value ? __( 'Yes', 'logicweft-salon' ) : __( 'No', 'logicweft-salon' ) ) : (string) ( is_scalar( $value ) ? $value : '' ) ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></div>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="logicweft_salon_import_run"><input type="hidden" name="token" value="' . esc_attr( $token ) . '">';
		wp_nonce_field( 'logicweft_salon_import_run' );
		echo '<p>';
		if ( $create > 0 ) {
			/* translators: %s: number of rows. */
			submit_button( sprintf( _n( 'Import %s row', 'Import %s rows', $create, 'logicweft-salon' ), number_format_i18n( $create ) ), 'primary', 'submit', false );
			echo ' ';
		}
		echo '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Choose another file', 'logicweft-salon' ) . '</a></p></form>';
	}

	/**
	 * The stored rows of a token, for the current user only.
	 *
	 * @param string $token Token.
	 * @return array{importer: Importer, rows: array<int, array{values: array<string, mixed>, status: string, message: string}>}|null
	 */
	private static function batch( string $token ): ?array {
		$stored   = get_transient( self::ROWS . get_current_user_id() . '_' . $token );
		$importer = is_array( $stored ) && is_string( $stored['type'] ?? null ) ? ( Imports::types()[ $stored['type'] ] ?? null ) : null;
		if ( ! $importer instanceof Importer || ! is_array( $stored['rows'] ?? null ) ) {
			return null;
		}
		return array(
			'importer' => $importer,
			'rows'     => $stored['rows'],
		);
	}

	/**
	 * The importer id of a form.
	 *
	 * @param string $value Posted importer id, already sanitized.
	 */
	private static function type( string $value ): string {
		$result = Input::fields( array( 'type' => $value ), array( 'type' => 'key' ) );
		return is_array( $result->value ) && is_string( $result->value['type'] ?? null ) ? $result->value['type'] : '';
	}

	/**
	 * The preview token of a request.
	 *
	 * @param string $value Posted or linked token, already sanitized.
	 */
	private static function token( string $value ): string {
		$result = Input::fields(
			array( 'token' => $value ),
			array(
				'token' => array(
					'type' => 'key',
					'max'  => 20,
				),
			)
		);
		return is_array( $result->value ) && is_string( $result->value['token'] ?? null ) ? $result->value['token'] : '';
	}

	/**
	 * Stops a user who cannot import.
	 */
	private static function can(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to import.', 'logicweft-salon' ), 403 );
		}
	}

	/**
	 * Words for a Csv::parse() refusal.
	 *
	 * @param string $code Code.
	 */
	private static function parse_error( string $code ): string {
		return match ( $code ) {
			'too_big'   => __( 'The file is too big. Split it into files of 1 MB or less.', 'logicweft-salon' ),
			/* translators: %s: maximum number of rows. */
			'too_many'  => sprintf( __( 'The file has more than %s rows. Split it into smaller files.', 'logicweft-salon' ), number_format_i18n( Csv::MAX_ROWS ) ),
			default     => __( 'The file is empty.', 'logicweft-salon' ),
		};
	}

	/**
	 * Stores the notice and returns to the upload form; exits.
	 *
	 * @param string $type    `success` or `error`.
	 * @param string $message Message.
	 * @return never
	 */
	private static function done( string $type, string $message ): never {
		set_transient(
			self::NOTICE . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			60
		);
		self::redirect( admin_url( 'admin.php?page=' . self::SLUG ), $type, $message );
	}

	/**
	 * Redirects; exits.
	 *
	 * @param string $url     Where to.
	 * @param string $type    Result type, for the test hook.
	 * @param string $message Result message, for the test hook.
	 * @return never
	 */
	private static function redirect( string $url, string $type = 'preview', string $message = '' ): never {
		/**
		 * Fires before the import screen redirects with its result (tests stop here instead of redirecting).
		 *
		 * @since 1.0.0
		 *
		 * @param string $type    `success`, `error` or `preview`.
		 * @param string $message Message, or the preview URL.
		 */
		do_action( 'logicweft_salon/admin/import_done', $type, '' === $message ? $url : $message );
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Prints and forgets the stored notice.
	 */
	private static function notice(): void {
		$key    = self::NOTICE . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) || ! is_string( $notice['message'] ?? null ) ) {
			return;
		}
		delete_transient( $key );
		wp_admin_notice(
			esc_html( $notice['message'] ),
			array(
				'type'        => 'error' === ( $notice['type'] ?? '' ) ? 'error' : 'success',
				'dismissible' => true,
			)
		);
	}
}
