<?php
/**
 * LogicWeft Salon → Settings: location, business hours, closures and holidays.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Admin;

use InvalidArgumentException;
use LogicWeft\Salon\Locations\Location;
use LogicWeft\Salon\Locations\LocationRepository;
use LogicWeft\Salon\Scheduling\BusinessHours;
use WC_Tax;
use LogicWeft\Salon\Vendor\WcOpsCore\Input\Input;

/**
 * The General tab's location section (spec "Settings", General; ADR-007). Free edits its one location; there is
 * no location picker. A plain form posted to admin-post.php, so it needs no script.
 */
final class LocationPage {

	public const MENU   = 'logicweft-salon';
	public const SLUG   = 'logicweft-salon-settings';
	public const ACTION = 'logicweft_salon_save_location';

	private const NOTICE = 'logicweft_salon_location_notice_';

	/**
	 * Blank rows offered for new closures and holidays.
	 */
	private const BLANK_ROWS = 3;

	/**
	 * Form keys for the weekdays, Sunday first (`w` order), so the weekly field posts as an object.
	 */
	public const DAYS = array( 'sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat' );

	/**
	 * Hooks the menu and the save handler.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'save' ) );
	}

	/**
	 * Adds LogicWeft Salon → Settings.
	 */
	public static function menu(): void {
		add_menu_page( __( 'LogicWeft Salon', 'logicweft-salon' ), __( 'LogicWeft Salon', 'logicweft-salon' ), 'manage_woocommerce', self::MENU, array( self::class, 'render' ), 'dashicons-calendar-alt', 56 );
		add_submenu_page( self::MENU, __( 'Settings', 'logicweft-salon' ), __( 'Settings', 'logicweft-salon' ), 'manage_woocommerce', self::SLUG, array( SettingsPage::class, 'render' ) );
		remove_submenu_page( self::MENU, self::MENU );
	}

	/**
	 * Field schema for the form (core ADR-006).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function schema(): array {
		$range = array(
			'type'       => 'object',
			'properties' => array(
				'start' => array(
					'type' => 'text',
					'max'  => 5,
				),
				'end'   => array(
					'type' => 'text',
					'max'  => 5,
				),
			),
		);
		$days  = array();
		foreach ( self::DAYS as $day ) {
			$days[ $day ] = array(
				'type'  => 'list',
				'items' => $range,
				'max'   => BusinessHours::MAX_RANGES_PER_DAY,
			);
		}
		$date = array(
			'type' => 'text',
			'max'  => 10,
		);
		return array(
			'location' => array(
				'type'       => 'object',
				'properties' => array(
					'name'      => array(
						'type'     => 'text',
						'required' => true,
					),
					'address'   => 'textarea',
					'timezone'  => array(
						'type' => 'text',
						'max'  => 64,
					),
					'tax_class' => 'key',
				),
			),
			'weekly'   => array(
				'type'       => 'object',
				'properties' => $days,
			),
			'closures' => array(
				'type'  => 'list',
				'items' => array(
					'type'       => 'object',
					'properties' => array(
						'from'  => $date,
						'to'    => $date,
						'label' => 'text',
					),
				),
			),
			'holidays' => array(
				'type'  => 'list',
				'items' => array(
					'type'       => 'object',
					'properties' => array(
						'date'   => $date,
						'label'  => 'text',
						'yearly' => 'bool',
					),
				),
			),
		);
	}

	/**
	 * Applies sanitized form values to the location.
	 *
	 * @param Location             $location The location.
	 * @param array<string, mixed> $values   Input::fields() values.
	 * @return Location|string The updated location, or an error message.
	 */
	public static function apply( Location $location, array $values ): Location|string {
		$fields = is_array( $values['location'] ?? null ) ? $values['location'] : array();
		$name   = is_string( $fields['name'] ?? null ) ? trim( $fields['name'] ) : '';
		if ( '' === $name ) {
			return __( 'Enter the salon name.', 'logicweft-salon' );
		}
		$timezone = is_string( $fields['timezone'] ?? null ) ? $fields['timezone'] : '';
		if ( '' !== $timezone && ! in_array( $timezone, timezone_identifiers_list(), true ) ) {
			return __( 'Choose a time zone from the list.', 'logicweft-salon' );
		}
		$tax_class = is_string( $fields['tax_class'] ?? null ) ? $fields['tax_class'] : '';
		if ( '' !== $tax_class && ! in_array( $tax_class, WC_Tax::get_tax_class_slugs(), true ) ) {
			return __( 'Choose a tax class from the list.', 'logicweft-salon' );
		}

		$weekly = array();
		$posted = is_array( $values['weekly'] ?? null ) ? $values['weekly'] : array();
		foreach ( self::DAYS as $index => $day ) {
			$weekly[ $index ] = array_values(
				array_filter(
					is_array( $posted[ $day ] ?? null ) ? $posted[ $day ] : array(),
					static fn( mixed $range ): bool => is_array( $range ) && ( '' !== ( $range['start'] ?? '' ) || '' !== ( $range['end'] ?? '' ) )
				)
			);
		}
		$closures = array_values(
			array_filter(
				is_array( $values['closures'] ?? null ) ? $values['closures'] : array(),
				static fn( mixed $row ): bool => is_array( $row ) && '' !== ( $row['from'] ?? '' )
			)
		);
		$holidays = array_values(
			array_filter(
				is_array( $values['holidays'] ?? null ) ? $values['holidays'] : array(),
				static fn( mixed $row ): bool => is_array( $row ) && '' !== ( $row['date'] ?? '' )
			)
		);
		try {
			$hours = BusinessHours::from_array(
				array(
					'weekly'   => $weekly,
					'closures' => $closures,
					'holidays' => $holidays,
				)
			);
		} catch ( InvalidArgumentException ) {
			return __( 'Check the hours, closures and holidays: each time is HH:MM, each range ends after it starts and does not overlap another, and each date is a real date.', 'logicweft-salon' );
		}

		return new Location(
			$location->id,
			$name,
			is_string( $fields['address'] ?? null ) ? $fields['address'] : '',
			$timezone,
			$tax_class,
			$hours
		);
	}

	/**
	 * Verifies the request and saves; returns the notice to show. Separate from save() so it is testable.
	 *
	 * @return array{type: string, message: string}
	 */
	public static function handle(): array {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to change the salon settings.', 'logicweft-salon' ), 403 );
		}
		// Each location field on its own, sanitized as text (newlines kept for text areas); the schema then validates it.
		$raw = array();
		foreach ( array_keys( self::schema() ) as $key ) {
			if ( isset( $_POST[ $key ] ) ) {
				$raw[ $key ] = is_array( $_POST[ $key ] ) ? map_deep( wp_unslash( $_POST[ $key ] ), 'sanitize_textarea_field' ) : sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) );
			}
		}
		$input  = Input::fields( $raw, self::schema() );
		$values = is_array( $input->value ) ? $input->value : array();
		if ( ! $input->ok() ) {
			return array(
				'type'    => 'error',
				'message' => __( 'Some fields were not valid. Check them and save again.', 'logicweft-salon' ),
			);
		}
		$result = self::apply( LocationRepository::primary(), $values );
		if ( is_string( $result ) ) {
			return array(
				'type'    => 'error',
				'message' => $result,
			);
		}
		if ( ! LocationRepository::save( $result ) ) {
			return array(
				'type'    => 'error',
				'message' => __( 'The settings could not be saved. Try again.', 'logicweft-salon' ),
			);
		}
		return array(
			'type'    => 'success',
			'message' => __( 'Settings saved.', 'logicweft-salon' ),
		);
	}

	/**
	 * Handles the admin-post request: saves, keeps the notice for the next page view, and goes back to the form.
	 */
	public static function save(): void {
		set_transient( self::NOTICE . get_current_user_id(), self::handle(), MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}

	/**
	 * Prints the form: the General tab of LogicWeft Salon → Settings (SettingsPage).
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$location = LocationRepository::primary();
		$notice   = get_transient( self::NOTICE . get_current_user_id() );
		delete_transient( self::NOTICE . get_current_user_id() );
		$weekdays      = array(
			__( 'Sunday', 'logicweft-salon' ),
			__( 'Monday', 'logicweft-salon' ),
			__( 'Tuesday', 'logicweft-salon' ),
			__( 'Wednesday', 'logicweft-salon' ),
			__( 'Thursday', 'logicweft-salon' ),
			__( 'Friday', 'logicweft-salon' ),
			__( 'Saturday', 'logicweft-salon' ),
		);
		$start_of_week = (int) get_option( 'start_of_week', 1 );
		?>
		<div class="lws-settings-general">
			<?php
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
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
				<?php wp_nonce_field( self::ACTION ); ?>

				<h2><?php esc_html_e( 'Salon', 'logicweft-salon' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="logicweft-salon-name"><?php esc_html_e( 'Salon name', 'logicweft-salon' ); ?></label></th>
						<td><input type="text" class="regular-text" id="logicweft-salon-name" name="location[name]" value="<?php echo esc_attr( $location->name ); ?>" required /></td>
					</tr>
					<tr>
						<th scope="row"><label for="logicweft-salon-address"><?php esc_html_e( 'Address', 'logicweft-salon' ); ?></label></th>
						<td><textarea class="large-text" rows="3" id="logicweft-salon-address" name="location[address]"><?php echo esc_textarea( $location->address ); ?></textarea></td>
					</tr>
					<tr>
						<th scope="row"><label for="logicweft-salon-timezone"><?php esc_html_e( 'Time zone', 'logicweft-salon' ); ?></label></th>
						<td>
							<select id="logicweft-salon-timezone" name="location[timezone]">
								<option value=""><?php echo esc_html( sprintf( /* translators: %s: the site's time zone. */ __( 'Site time zone (%s)', 'logicweft-salon' ), wp_timezone_string() ) ); ?></option>
								<?php foreach ( timezone_identifiers_list() as $zone ) : ?>
									<option value="<?php echo esc_attr( $zone ); ?>" <?php selected( $location->timezone, $zone ); ?>><?php echo esc_html( $zone ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Times are stored in UTC and shown in this time zone.', 'logicweft-salon' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="logicweft-salon-tax-class"><?php esc_html_e( 'Tax class', 'logicweft-salon' ); ?></label></th>
						<td>
							<select id="logicweft-salon-tax-class" name="location[tax_class]">
								<option value=""><?php esc_html_e( 'Standard', 'logicweft-salon' ); ?></option>
								<?php foreach ( WC_Tax::get_tax_classes() as $class ) : ?>
									<option value="<?php echo esc_attr( sanitize_title( $class ) ); ?>" <?php selected( $location->tax_class, sanitize_title( $class ) ); ?>><?php echo esc_html( $class ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Business hours', 'logicweft-salon' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Leave a day empty to close it. Add a second range for a midday break.', 'logicweft-salon' ); ?></p>
				<table class="form-table" role="presentation">
					<?php
					for ( $offset = 0; $offset < 7; $offset++ ) :
						$index  = ( $start_of_week + $offset ) % 7;
						$day    = self::DAYS[ $index ];
						$ranges = $location->hours->weekly[ $index ] ?? array();
						$shown  = max( 2, count( $ranges ) );
						?>
						<tr>
							<th scope="row"><?php echo esc_html( $weekdays[ $index ] ); ?></th>
							<td>
								<?php for ( $i = 0; $i < $shown; $i++ ) : ?>
									<span class="lws-hours-range">
										<input type="time" name="<?php echo esc_attr( "weekly[{$day}][{$i}][start]" ); ?>" value="<?php echo esc_attr( $ranges[ $i ]['start'] ?? '' ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: weekday. */ __( '%s opens', 'logicweft-salon' ), $weekdays[ $index ] ) ); ?>" />
										&ndash;
										<input type="time" name="<?php echo esc_attr( "weekly[{$day}][{$i}][end]" ); ?>" value="<?php echo esc_attr( $ranges[ $i ]['end'] ?? '' ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: weekday. */ __( '%s closes', 'logicweft-salon' ), $weekdays[ $index ] ) ); ?>" />
									</span>
								<?php endfor; ?>
							</td>
						</tr>
					<?php endfor; ?>
				</table>

				<h2><?php esc_html_e( 'Closures', 'logicweft-salon' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Whole days the salon is closed, for example a refit or a staff trip. Clear the first date to remove one.', 'logicweft-salon' ); ?></p>
				<table class="widefat striped">
					<thead><tr><th><?php esc_html_e( 'From', 'logicweft-salon' ); ?></th><th><?php esc_html_e( 'To', 'logicweft-salon' ); ?></th><th><?php esc_html_e( 'Reason', 'logicweft-salon' ); ?></th></tr></thead>
					<tbody>
						<?php
						$rows = array_merge( $location->hours->closures, array_fill( 0, self::BLANK_ROWS, array() ) );
						foreach ( $rows as $i => $row ) :
							?>
							<tr>
								<td><input type="date" name="<?php echo esc_attr( "closures[{$i}][from]" ); ?>" value="<?php echo esc_attr( $row['from'] ?? '' ); ?>" aria-label="<?php esc_attr_e( 'From', 'logicweft-salon' ); ?>" /></td>
								<td><input type="date" name="<?php echo esc_attr( "closures[{$i}][to]" ); ?>" value="<?php echo esc_attr( $row['to'] ?? '' ); ?>" aria-label="<?php esc_attr_e( 'To', 'logicweft-salon' ); ?>" /></td>
								<td><input type="text" class="regular-text" name="<?php echo esc_attr( "closures[{$i}][label]" ); ?>" value="<?php echo esc_attr( $row['label'] ?? '' ); ?>" aria-label="<?php esc_attr_e( 'Reason', 'logicweft-salon' ); ?>" /></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>

				<h2><?php esc_html_e( 'Public holidays', 'logicweft-salon' ); ?></h2>
				<p class="description"><?php esc_html_e( 'The salon is closed on these dates. Clear the date to remove one.', 'logicweft-salon' ); ?></p>
				<table class="widefat striped">
					<thead><tr><th><?php esc_html_e( 'Date', 'logicweft-salon' ); ?></th><th><?php esc_html_e( 'Name', 'logicweft-salon' ); ?></th><th><?php esc_html_e( 'Every year', 'logicweft-salon' ); ?></th></tr></thead>
					<tbody>
						<?php
						$rows = array_merge( $location->hours->holidays, array_fill( 0, self::BLANK_ROWS, array() ) );
						foreach ( $rows as $i => $row ) :
							?>
							<tr>
								<td><input type="date" name="<?php echo esc_attr( "holidays[{$i}][date]" ); ?>" value="<?php echo esc_attr( $row['date'] ?? '' ); ?>" aria-label="<?php esc_attr_e( 'Date', 'logicweft-salon' ); ?>" /></td>
								<td><input type="text" class="regular-text" name="<?php echo esc_attr( "holidays[{$i}][label]" ); ?>" value="<?php echo esc_attr( $row['label'] ?? '' ); ?>" aria-label="<?php esc_attr_e( 'Name', 'logicweft-salon' ); ?>" /></td>
								<td><input type="checkbox" name="<?php echo esc_attr( "holidays[{$i}][yearly]" ); ?>" value="1" <?php checked( ! empty( $row['yearly'] ) ); ?> aria-label="<?php esc_attr_e( 'Every year', 'logicweft-salon' ); ?>" /></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>

				<?php submit_button( __( 'Save settings', 'logicweft-salon' ) ); ?>
			</form>
			<h2><?php esc_html_e( 'Formats and currency', 'logicweft-salon' ); ?></h2>
			<p class="description">
				<?php
				echo wp_kses(
					sprintf(
						/* translators: 1: link to WordPress General settings, 2: link to WooCommerce General settings. */
						esc_html__( 'Date and time formats and the week start come from %1$s. Currency and tax display come from %2$s.', 'logicweft-salon' ),
						'<a href="' . esc_url( admin_url( 'options-general.php' ) ) . '">' . esc_html__( 'Settings → General', 'logicweft-salon' ) . '</a>',
						'<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings' ) ) . '">' . esc_html__( 'WooCommerce → Settings', 'logicweft-salon' ) . '</a>'
					),
					array( 'a' => array( 'href' => array() ) )
				);
				?>
			</p>
		</div>
		<?php
	}
}
