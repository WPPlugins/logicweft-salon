<?php
/**
 * LogicWeft Salon → Settings.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Admin;

use LogicWeft\Salon\Appearance\Appearance;
use LogicWeft\Salon\Notifications\Notifications;
use LogicWeft\Salon\Settings\PaymentSettings;
use LogicWeft\Salon\Settings\PrivacySettings;
use LogicWeft\Salon\Settings\Schema;
use LogicWeft\Salon\Settings\Settings;
use LogicWeft\Salon\Vendor\WcOpsCore\Assets\Assets;
use LogicWeft\Salon\Vendor\WcOpsCore\Assets\ViteManifest;
use LogicWeft\Salon\Vendor\WcOpsCore\Input\Input;

/**
 * The tabs of the settings schema (ADR-039): one form per tab, export, import and reset on Advanced. General is the
 * location form (LocationPage).
 */
final class SettingsPage {

	public const SAVE   = 'logicweft_salon_save_settings';
	public const EXPORT = 'logicweft_salon_export_settings';
	public const IMPORT = 'logicweft_salon_import_settings';
	public const RESET  = 'logicweft_salon_reset_settings';

	/**
	 * Largest import accepted, in bytes.
	 */
	public const MAX_IMPORT = 65536;

	/**
	 * Nonce on the tab links, so the tab query is read only from them.
	 */
	public const TAB_NONCE = 'logicweft_salon_settings_tab';

	private const NOTICE = 'logicweft_salon_settings_notice_';

	/**
	 * Hooks the handlers and the styles.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::SAVE, array( self::class, 'save' ) );
		add_action( 'admin_post_' . self::IMPORT, array( self::class, 'import' ) );
		add_action( 'admin_post_' . self::RESET, array( self::class, 'reset' ) );
		add_action( 'admin_post_' . self::EXPORT, array( self::class, 'export' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Admin rows at 32px on this screen.
	 *
	 * @param string $hook Screen hook.
	 */
	public static function enqueue( string $hook ): void {
		if ( ! str_ends_with( $hook, '_page_' . LocationPage::SLUG ) && ! str_ends_with( $hook, '_page_' . AppearancePage::SLUG ) ) {
			return;
		}
		if ( str_ends_with( $hook, '_page_' . AppearancePage::SLUG ) || Schema::TAB_APPEARANCE === self::tab() ) {
			AppearancePage::enqueue();
		}
		if ( Schema::TAB_PRIVACY === self::tab() ) {
			RegistrationFields::enqueue();
		}
		$assets = new Assets( 'logicweft_salon', LOGICWEFT_SALON_VERSION, new ViteManifest( plugin_dir_path( LOGICWEFT_SALON_FILE ) . 'assets/', plugin_dir_url( LOGICWEFT_SALON_FILE ) . 'assets/' ) );
		$assets->inline_style( 'settings', '.lws-admin .form-table th,.lws-admin .form-table td{padding-top:4px;padding-bottom:4px;vertical-align:middle}.lws-admin .form-table tr{height:32px}.lws-admin .form-table input:not([type=checkbox]):not([type=hidden]),.lws-admin .form-table select{min-height:32px}.lws-admin .form-table .description{margin-top:2px}.lws-admin .lws-check{display:inline-block;margin-inline-end:16px}.lws-admin .lws-day{display:block;min-height:32px}.lws-admin .lws-day label{display:inline-block;min-width:8em}' );
	}

	/**
	 * The open tab.
	 */
	public static function tab(): string {
		$tab = '';
		if ( isset( $_GET['_wpnonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), self::TAB_NONCE ) ) {
			$query = Input::fields( array( 'tab' => isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '' ), array( 'tab' => 'key' ) );
			$tab   = is_array( $query->value ) && is_string( $query->value['tab'] ?? null ) ? $query->value['tab'] : '';
		}
		return array_key_exists( $tab, Schema::tabs() ) ? $tab : Schema::TAB_GENERAL;
	}

	/**
	 * The fields shown on a tab.
	 *
	 * @param string $tab Tab.
	 * @return array<string, array<string, mixed>>
	 */
	public static function fields( string $tab ): array {
		return array_filter( Settings::schema(), static fn( array $field ): bool => $tab === $field['tab'] && 'none' !== $field['control'] );
	}

	/**
	 * What a tab's form posts, per control, as an Input field.
	 *
	 * @param array<string, mixed> $field Field.
	 * @return string|array<string, mixed>
	 */
	private static function form_input( array $field ): string|array {
		return match ( $field['control'] ) {
			'checkbox'   => 'bool',
			'week_hours' => Schema::week_input(),
			'time_range' => Schema::range_input(),
			'events'     => array(
				'type'       => 'object',
				'properties' => array_fill_keys(
					array_keys( Notifications::templates() ), array(
						'type'       => 'object',
						'properties' => array( 'on' => 'bool' ),
					)
				),
			),
			default      => $field['input'],
		};
	}

	/**
	 * Turns a tab's posted form into stored values; returns the values and the paths that were not valid.
	 *
	 * @param array<array-key, mixed>             $posted Unslashed request values.
	 * @param array<string, array<string, mixed>> $fields The tab's fields.
	 * @return array{values: array<string, mixed>, errors: array<string, string>}
	 */
	public static function from_form( array $posted, array $fields ): array {
		$input  = Input::fields( $posted, array_map( array( self::class, 'form_input' ), $fields ) );
		$form   = is_array( $input->value ) ? $input->value : array();
		$values = array();
		foreach ( $fields as $key => $field ) {
			$value = $form[ $key ] ?? null;
			$range = static fn( mixed $row ): array => is_array( $row ) && ! empty( $row['on'] ) ? array( (string) ( $row['start'] ?? '' ), (string) ( $row['end'] ?? '' ) ) : array();
			switch ( $field['control'] ) {
				case 'checkbox':
					$value = (bool) $value;
					break;
				case 'checkboxes':
					$value = is_array( $value ) ? array_values( array_unique( $value ) ) : array();
					break;
				case 'time_range':
					$value = $range( $value );
					break;
				case 'week_hours':
					$value = array_filter( array_map( $range, is_array( $value ) ? $value : array() ) );
					break;
				case 'events':
					$stored = (array) Settings::get( $key );
					$value  = array_map(
						static fn( mixed $row ): array => array( 'on' => is_array( $row ) && ! empty( $row['on'] ) ),
						is_array( $value ) ? $value : array()
					);
					foreach ( $value as $event => $row ) {
						if ( isset( $stored[ $event ]['channels'] ) && is_array( $stored[ $event ]['channels'] ) ) {
							$value[ $event ]['channels'] = $stored[ $event ]['channels'];
						}
					}
					break;
				case 'templates':
					$value = array_filter(
						array_map(
							static fn( mixed $row ): array => array_filter( is_array( $row ) ? $row : array(), static fn( mixed $text ): bool => is_string( $text ) && '' !== trim( $text ) ),
							is_array( $value ) ? $value : array()
						)
					);
					break;
			}
			if ( null !== $value ) {
				$values[ $key ] = $value;
			}
		}
		$result = Settings::sanitize( $values, $fields );
		return array(
			'values' => $result['values'],
			'errors' => $input->errors + $result['errors'],
		);
	}

	/**
	 * Saves one tab; returns the notice. Separate from save() so it is testable.
	 *
	 * @return array{type: string, message: string, tab: string}
	 */
	public static function handle_save(): array {
		check_admin_referer( self::SAVE );
		self::authorize();
		$post = Input::fields( array( 'tab' => isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : '' ), array( 'tab' => 'key' ) );
		$tab  = is_array( $post->value ) && is_string( $post->value['tab'] ?? null ) ? $post->value['tab'] : '';
		if ( ! array_key_exists( $tab, Schema::tabs() ) ) {
			return self::notice( 'error', __( 'Choose a settings tab.', 'logicweft-salon' ), Schema::TAB_GENERAL );
		}
		$fields = self::fields( $tab );
		// Each setting of the tab on its own, sanitized as text (newlines kept for text areas); the schema then validates it.
		$raw = array();
		foreach ( array_keys( $fields ) as $key ) {
			if ( isset( $_POST[ $key ] ) ) {
				$raw[ $key ] = is_array( $_POST[ $key ] ) ? map_deep( wp_unslash( $_POST[ $key ] ), 'sanitize_textarea_field' ) : sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) );
			}
		}
		$result = self::from_form( $raw, $fields );
		if ( array() !== $result['errors'] ) {
			$labels = array();
			foreach ( array_keys( $result['errors'] ) as $path ) {
				$key      = explode( '.', (string) $path )[0];
				$labels[] = (string) ( $fields[ $key ]['label'] ?? $key );
			}
			/* translators: %s: comma-separated setting names. */
			$message = sprintf( __( 'Not saved. Check: %s.', 'logicweft-salon' ), implode( ', ', array_unique( $labels ) ) );
			return self::notice( 'error', $message, $tab );
		}
		Settings::save( $result['values'] );
		/**
		 * Fires after settings are saved: on a settings tab, by an import or a reset (tab `advanced`, no values
		 * after a reset), or through the REST endpoint (tab `rest`).
		 *
		 * @since 1.0.0
		 *
		 * @param string               $tab    The tab's id, `advanced` for an import or reset, or `rest`.
		 * @param array<string, mixed> $values The saved values (none after a reset).
		 */
		do_action( 'logicweft_salon/settings/saved', $tab, $result['values'] );
		return self::notice( 'success', __( 'Settings saved.', 'logicweft-salon' ), $tab );
	}

	/**
	 * Imports pasted JSON; returns the notice.
	 *
	 * @return array{type: string, message: string, tab: string}
	 */
	public static function handle_import(): array {
		check_admin_referer( self::IMPORT );
		self::authorize();
		$post = Input::fields(
			array( 'settings_json' => isset( $_POST['settings_json'] ) ? sanitize_textarea_field( wp_unslash( $_POST['settings_json'] ) ) : '' ),
			array(
				'settings_json' => array(
					'type' => 'textarea',
					'max'  => self::MAX_IMPORT,
				),
			)
		);
		$raw  = is_array( $post->value ) && is_string( $post->value['settings_json'] ?? null ) ? $post->value['settings_json'] : '';
		$data = json_decode( $raw, true, Input::MAX_JSON_DEPTH );
		if ( ! is_array( $data ) || ( array() !== $data && array_is_list( $data ) ) ) {
			return self::notice( 'error', __( 'Paste the JSON from a LogicWeft Salon settings export.', 'logicweft-salon' ), Schema::TAB_ADVANCED );
		}
		// Consent to site registration is given on this site only, never copied from another one (ADR-082).
		$result = Settings::sanitize( array_diff_key( $data, array_flip( PrivacySettings::keys() ) ) );
		if ( array() === $result['values'] ) {
			return self::notice( 'error', __( 'The file has no LogicWeft Salon settings.', 'logicweft-salon' ), Schema::TAB_ADVANCED );
		}
		Settings::save( $result['values'] );
		/**
		 * This action is documented in src/Admin/SettingsPage.php
		 *
		 * @since 1.0.0
		 */
		do_action( 'logicweft_salon/settings/saved', Schema::TAB_ADVANCED, $result['values'] );
		$message = array() === $result['errors']
			? __( 'Settings imported.', 'logicweft-salon' )
			/* translators: %s: comma-separated setting keys. */
			: sprintf( __( 'Settings imported, except: %s.', 'logicweft-salon' ), implode( ', ', array_unique( array_map( static fn( $path ): string => explode( '.', (string) $path )[0], array_keys( $result['errors'] ) ) ) ) );
		return self::notice( 'success', $message, Schema::TAB_ADVANCED );
	}

	/**
	 * Resets every setting when confirmed; returns the notice.
	 *
	 * @return array{type: string, message: string, tab: string}
	 */
	public static function handle_reset(): array {
		check_admin_referer( self::RESET );
		self::authorize();
		$post = Input::fields( array( 'confirm' => isset( $_POST['confirm'] ) ? sanitize_key( wp_unslash( $_POST['confirm'] ) ) : '' ), array( 'confirm' => 'bool' ) );
		if ( ! is_array( $post->value ) || true !== ( $post->value['confirm'] ?? null ) ) {
			return self::notice( 'error', __( 'Tick the box to confirm the reset.', 'logicweft-salon' ), Schema::TAB_ADVANCED );
		}
		Settings::reset();
		/**
		 * This action is documented in src/Admin/SettingsPage.php
		 *
		 * @since 1.0.0
		 */
		do_action( 'logicweft_salon/settings/saved', Schema::TAB_ADVANCED, array() );
		return self::notice( 'success', __( 'Settings reset to their defaults.', 'logicweft-salon' ), Schema::TAB_ADVANCED );
	}

	/**
	 * Downloads every setting as JSON.
	 */
	public static function export(): void {
		check_admin_referer( self::EXPORT );
		self::authorize();
		nocache_headers();
		header( 'Content-Disposition: attachment; filename=logicweft-salon-settings.json' );
		wp_send_json( array_diff_key( Settings::all(), array_flip( PrivacySettings::keys() ) ), 200, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * Admin-post: saves a tab and goes back to it.
	 */
	public static function save(): void {
		self::finish( self::handle_save() );
	}

	/**
	 * Admin-post: imports and goes back to Advanced.
	 */
	public static function import(): void {
		self::finish( self::handle_import() );
	}

	/**
	 * Admin-post: resets and goes back to Advanced.
	 */
	public static function reset(): void {
		self::finish( self::handle_reset() );
	}

	/**
	 * Prints the page.
	 *
	 * @param string $tab Tab to open regardless of the query (LogicWeft Salon → Appearance); '' reads the tab link.
	 */
	public static function render( string $tab = '' ): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$current = array_key_exists( $tab, Schema::tabs() ) ? $tab : self::tab();
		echo '<div class="wrap lws-admin" data-theme="admin">';
		echo '<h1>' . esc_html__( 'Settings', 'logicweft-salon' ) . '</h1>';
		echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__( 'Settings tabs', 'logicweft-salon' ) . '">';
		foreach ( Schema::tabs() as $id => $label ) {
			$url = add_query_arg(
				array(
					'page'     => LocationPage::SLUG,
					'tab'      => $id,
					'_wpnonce' => wp_create_nonce( self::TAB_NONCE ),
				),
				admin_url( 'admin.php' )
			);
			printf( '<a href="%1$s" class="nav-tab%2$s"%3$s>%4$s</a>', esc_url( $url ), $id === $current ? ' nav-tab-active' : '', $id === $current ? ' aria-current="page"' : '', esc_html( $label ) );
		}
		echo '</nav>';
		if ( Schema::TAB_GENERAL === $current ) {
			LocationPage::render();
			echo '</div>';
			return;
		}
		self::print_notice();
		$fields = self::fields( $current );
		if ( Schema::TAB_PRIVACY === $current ) {
			echo '<p>' . esc_html__( 'Both switches are off until you turn them on. Nothing is sent to LogicWeft while "Register this site with LogicWeft" is off.', 'logicweft-salon' ) . ' ' . wp_kses( RegistrationFields::links(), RegistrationFields::allowed() ) . '</p>';
		}
		if ( array() !== $fields ) {
			self::render_form( $current, $fields );
		} elseif ( Schema::TAB_INTEGRATIONS === $current ) {
			echo '<p>' . esc_html__( 'No integrations are active. Calendar feeds and other services add their settings here when they are installed.', 'logicweft-salon' ) . '</p>';
		}
		if ( Schema::TAB_ADVANCED === $current ) {
			self::render_tools();
		}
		/**
		 * Fires at the end of a settings tab, to print more content on it.
		 *
		 * @since 1.0.0
		 *
		 * @param string $tab Tab.
		 */
		do_action( 'logicweft_salon/settings/tab', $current );
		echo '</div>';
	}

	/**
	 * One tab's form.
	 *
	 * @param string                              $tab    Tab.
	 * @param array<string, array<string, mixed>> $fields Fields.
	 */
	private static function render_form( string $tab, array $fields ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::SAVE ) . '" />';
		echo '<input type="hidden" name="tab" value="' . esc_attr( $tab ) . '" />';
		wp_nonce_field( self::SAVE );
		$appearance = Schema::TAB_APPEARANCE === $tab;
		if ( $appearance ) {
			echo '<div class="lws-appearance">';
		}
		echo '<table class="form-table" role="presentation">';
		foreach ( $fields as $key => $field ) {
			$id = 'logicweft-salon-' . str_replace( '_', '-', $key );
			echo '<tr><th scope="row">';
			if ( in_array( $field['control'], array( 'checkboxes', 'week_hours', 'time_range', 'events', 'templates', 'palette', 'media' ), true ) ) {
				echo esc_html( (string) $field['label'] );
			} else {
				echo '<label for="' . esc_attr( $id ) . '">' . esc_html( (string) $field['label'] ) . '</label>';
			}
			echo '</th><td>';
			self::render_control( $key, $id, $field, Settings::get( $key ) );
			if ( '' !== $field['help'] ) {
				echo '<p class="description">' . esc_html( (string) $field['help'] ) . '</p>';
			}
			if ( PaymentSettings::NO_SHOW_TEXT === $key ) {
				$note = ProPage::payments_note();
				if ( '' !== $note ) {
					echo '<p class="description">' . wp_kses( $note, ProPage::ALLOWED ) . '</p>';
				}
			}
			echo '</td></tr>';
		}
		echo '</table>';
		if ( $appearance ) {
			AppearancePage::preview();
			echo '</div>';
		}
		submit_button( $appearance ? __( 'Save changes', 'logicweft-salon' ) : __( 'Save settings', 'logicweft-salon' ) );
		echo '</form>';
	}

	/**
	 * One field's control.
	 *
	 * @param string               $key   Setting key.
	 * @param string               $id    Element id.
	 * @param array<string, mixed> $field Field.
	 * @param mixed                $value Current value.
	 */
	private static function render_control( string $key, string $id, array $field, mixed $value ): void {
		$input = is_array( $field['input'] ) ? $field['input'] : array( 'type' => $field['input'] );
		switch ( $field['control'] ) {
			case 'checkbox':
				echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="0" />';
				echo '<input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $key ) . '" value="1" ' . checked( (bool) $value, true, false ) . ' />';
				break;
			case 'number':
				printf( '<input type="number" class="small-text" id="%1$s" name="%2$s" value="%3$s" min="%4$s" max="%5$s" step="1" />', esc_attr( $id ), esc_attr( $key ), esc_attr( (string) (int) $value ), esc_attr( (string) ( $input['min'] ?? '' ) ), esc_attr( (string) ( $input['max'] ?? '' ) ) );
				break;
			case 'textarea':
				echo '<textarea class="large-text" rows="3" id="' . esc_attr( $id ) . '" name="' . esc_attr( $key ) . '">' . esc_textarea( is_string( $value ) ? $value : '' ) . '</textarea>';
				break;
			case 'time':
				echo '<input type="time" id="' . esc_attr( $id ) . '" name="' . esc_attr( $key ) . '" value="' . esc_attr( is_string( $value ) ? $value : '' ) . '" />';
				break;
			case 'select':
				echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $key ) . '">';
				foreach ( self::options( $field ) as $option => $label ) {
					echo '<option value="' . esc_attr( (string) $option ) . '" ' . selected( $value, $option, false ) . '>' . esc_html( $label ) . '</option>';
				}
				echo '</select>';
				break;
			case 'checkboxes':
				$options = self::options( $field );
				if ( array() === $options ) {
					echo '<p>' . esc_html__( 'Nothing to choose from yet.', 'logicweft-salon' ) . '</p>';
				}
				foreach ( $options as $option => $label ) {
					echo '<label class="lws-check"><input type="checkbox" name="' . esc_attr( $key ) . '[]" value="' . esc_attr( (string) $option ) . '" ' . checked( in_array( (string) $option, array_map( 'strval', (array) $value ), true ), true, false ) . ' /> ' . esc_html( $label ) . '</label>';
				}
				break;
			case 'time_range':
				self::render_range( $key, is_array( $value ) ? $value : array(), (string) $field['label'] );
				break;
			case 'week_hours':
				foreach ( self::weekdays() as $day => $name ) {
					echo '<span class="lws-day">';
					self::render_range( "{$key}[{$day}]", is_array( $value[ $day ] ?? null ) ? $value[ $day ] : array(), $name );
					echo '</span>';
				}
				break;
			case 'events':
				foreach ( self::event_labels() as $event => $label ) {
					$on = ! is_array( $value[ $event ] ?? null ) || ! array_key_exists( 'on', $value[ $event ] ) || ! empty( $value[ $event ]['on'] );
					echo '<span class="lws-day"><input type="hidden" name="' . esc_attr( "{$key}[{$event}][on]" ) . '" value="0" />';
					echo '<label><input type="checkbox" name="' . esc_attr( "{$key}[{$event}][on]" ) . '" value="1" ' . checked( $on, true, false ) . ' /> ' . esc_html( $label ) . '</label></span>';
				}
				break;
			case 'templates':
				foreach ( Notifications::templates() as $event => $channels ) {
					$label = self::event_labels()[ $event ] ?? $event;
					$text  = is_array( $value[ $event ] ?? null ) && is_string( $value[ $event ]['email'] ?? null ) ? $value[ $event ]['email'] : '';
					echo '<p><label for="' . esc_attr( "{$id}-{$event}" ) . '"><strong>' . esc_html( $label ) . '</strong></label></p>';
					echo '<textarea class="large-text" rows="5" id="' . esc_attr( "{$id}-{$event}" ) . '" name="' . esc_attr( "{$key}[{$event}][email]" ) . '" placeholder="' . esc_attr( (string) ( $channels['email'] ?? '' ) ) . '">' . esc_textarea( $text ) . '</textarea>';
				}
				break;
			case 'palette':
			case 'brand':
			case 'media':
				AppearancePage::control( $key, $id, $field, $value, self::options( $field ) );
				break;
			case 'email':
				$email = is_string( $value ) && '' !== $value ? $value : (string) get_option( 'admin_email' );
				echo '<input type="email" class="regular-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $key ) . '" value="' . esc_attr( $email ) . '" autocomplete="email" />';
				break;
			default:
				echo '<input type="text" class="regular-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $key ) . '" value="' . esc_attr( is_scalar( $value ) ? (string) $value : '' ) . '" />';
		}
	}

	/**
	 * A time range with an on switch.
	 *
	 * @param string   $name  Field name.
	 * @param string[] $range [start, end] or empty.
	 * @param string   $label What the range is for.
	 */
	private static function render_range( string $name, array $range, string $label ): void {
		echo '<input type="hidden" name="' . esc_attr( "{$name}[on]" ) . '" value="0" />';
		echo '<label><input type="checkbox" name="' . esc_attr( "{$name}[on]" ) . '" value="1" ' . checked( array() !== $range, true, false ) . ' /> ' . esc_html( $label ) . '</label> ';
		/* translators: %s: weekday or what the range is for. */
		echo '<input type="time" name="' . esc_attr( "{$name}[start]" ) . '" value="' . esc_attr( (string) ( $range[0] ?? '' ) ) . '" aria-label="' . esc_attr( sprintf( __( '%s from', 'logicweft-salon' ), $label ) ) . '" /> &ndash; ';
		/* translators: %s: weekday or what the range is for. */
		echo '<input type="time" name="' . esc_attr( "{$name}[end]" ) . '" value="' . esc_attr( (string) ( $range[1] ?? '' ) ) . '" aria-label="' . esc_attr( sprintf( __( '%s until', 'logicweft-salon' ), $label ) ) . '" />';
	}

	/**
	 * Export, import and reset on Advanced.
	 */
	private static function render_tools(): void {
		echo '<h2>' . esc_html__( 'Export settings', 'logicweft-salon' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::EXPORT ) . '" />';
		wp_nonce_field( self::EXPORT );
		echo '<p class="description">' . esc_html__( 'Download every LogicWeft Salon setting as a JSON file. Locations, staff and appointments are not included.', 'logicweft-salon' ) . '</p>';
		submit_button( __( 'Download settings', 'logicweft-salon' ), 'secondary' );
		echo '</form>';

		echo '<h2>' . esc_html__( 'Import settings', 'logicweft-salon' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::IMPORT ) . '" />';
		wp_nonce_field( self::IMPORT );
		echo '<p><label for="logicweft-salon-settings-json">' . esc_html__( 'Paste the contents of an export file.', 'logicweft-salon' ) . '</label></p>';
		echo '<textarea class="large-text code" rows="8" id="logicweft-salon-settings-json" name="settings_json"></textarea>';
		echo '<p class="description">' . esc_html__( 'Only the settings in the file change. Unknown or invalid values are skipped.', 'logicweft-salon' ) . '</p>';
		submit_button( __( 'Import settings', 'logicweft-salon' ), 'secondary' );
		echo '</form>';

		echo '<h2>' . esc_html__( 'Reset settings', 'logicweft-salon' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::RESET ) . '" />';
		wp_nonce_field( self::RESET );
		echo '<p><label><input type="checkbox" name="confirm" value="1" /> ' . esc_html__( 'Yes, put every setting back to its default', 'logicweft-salon' ) . '</label></p>';
		submit_button( __( 'Reset settings', 'logicweft-salon' ), 'delete' );
		echo '</form>';
	}

	/**
	 * A field's options: value => label.
	 *
	 * @param array<string, mixed> $field Field.
	 * @return array<string, string>
	 */
	private static function options( array $field ): array {
		$options = $field['options'] ?? array();
		$options = is_callable( $options ) ? $options() : $options;
		return is_array( $options ) ? array_map( 'strval', $options ) : array();
	}

	/**
	 * ISO weekday => name.
	 *
	 * @return array<int, string>
	 */
	private static function weekdays(): array {
		return array(
			1 => __( 'Monday', 'logicweft-salon' ),
			2 => __( 'Tuesday', 'logicweft-salon' ),
			3 => __( 'Wednesday', 'logicweft-salon' ),
			4 => __( 'Thursday', 'logicweft-salon' ),
			5 => __( 'Friday', 'logicweft-salon' ),
			6 => __( 'Saturday', 'logicweft-salon' ),
			7 => __( 'Sunday', 'logicweft-salon' ),
		);
	}

	/**
	 * Message event => name.
	 *
	 * @return array<string, string>
	 */
	private static function event_labels(): array {
		return array(
			Notifications::CONFIRMED       => __( 'Booking confirmed', 'logicweft-salon' ),
			Notifications::REMINDER_FIRST  => __( 'First reminder', 'logicweft-salon' ),
			Notifications::REMINDER_SECOND => __( 'Second reminder', 'logicweft-salon' ),
			Notifications::RESCHEDULED     => __( 'Booking moved', 'logicweft-salon' ),
			Notifications::CANCELLED       => __( 'Booking cancelled', 'logicweft-salon' ),
			Notifications::CHAIR_READY     => __( 'Chair ready (walk-ins)', 'logicweft-salon' ),
			Notifications::RUNNING_LATE    => __( 'Running late', 'logicweft-salon' ),
		) + array_map( static fn( array $event ): string => $event['label'], Notifications::addon_events() );
	}

	/**
	 * Stops a user without the capability.
	 */
	private static function authorize(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to change the salon settings.', 'logicweft-salon' ), 403 );
		}
	}

	/**
	 * A notice.
	 *
	 * @param string $type    success or error.
	 * @param string $message Message.
	 * @param string $tab     Tab to return to.
	 * @return array{type: string, message: string, tab: string}
	 */
	private static function notice( string $type, string $message, string $tab ): array {
		return array(
			'type'    => $type,
			'message' => $message,
			'tab'     => $tab,
		);
	}

	/**
	 * Keeps the notice for the next view and goes back to the tab.
	 *
	 * @param array{type: string, message: string, tab: string} $notice Notice.
	 */
	private static function finish( array $notice ): void {
		set_transient( self::NOTICE . get_current_user_id(), $notice, MINUTE_IN_SECONDS );
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'     => Schema::TAB_APPEARANCE === $notice['tab'] ? AppearancePage::SLUG : LocationPage::SLUG,
					'tab'      => $notice['tab'],
					'_wpnonce' => wp_create_nonce( self::TAB_NONCE ),
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Prints and clears the stored notice.
	 */
	private static function print_notice(): void {
		$notice = get_transient( self::NOTICE . get_current_user_id() );
		delete_transient( self::NOTICE . get_current_user_id() );
		if ( is_array( $notice ) && isset( $notice['type'], $notice['message'] ) ) {
			wp_admin_notice(
				esc_html( (string) $notice['message'] ),
				array(
					'type'           => 'success' === $notice['type'] ? 'success' : 'error',
					'dismissible'    => true,
					'paragraph_wrap' => true,
				)
			);
		}
	}
}
