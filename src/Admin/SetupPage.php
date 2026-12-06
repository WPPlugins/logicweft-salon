<?php
/**
 * LogicWeft Salon → Set up: the setup wizard screen.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Admin;

use LogicWeft\Salon\Requirements;
use LogicWeft\Salon\Setup\Bookability;
use LogicWeft\Salon\Setup\Setup;
use LogicWeft\Salon\Setup\Steps\BookingPageStep;
use LogicWeft\Salon\Setup\Steps\ServicesStep;
use LogicWeft\Salon\Setup\Steps\StaffStep;
use LogicWeft\Salon\Staff\StaffProfile;
use Throwable;
use LogicWeft\Salon\Vendor\WcOpsCore\Assets\Assets;
use LogicWeft\Salon\Vendor\WcOpsCore\Assets\ViteManifest;
use LogicWeft\Salon\Vendor\WcOpsCore\Input\Input;
use LogicWeft\Salon\Vendor\WcOpsCore\Setup\Readiness;
use LogicWeft\Salon\Vendor\WcOpsCore\Setup\SetupProgress;
use LogicWeft\Salon\Vendor\WcOpsCore\Setup\SetupRefusal;

/**
 * Server-rendered wizard (ADR-042): the step list, one nonced form per step posting to admin-post
 * `logicweft_salon_setup` (save, skip, load the demo), and the readiness checks on the first step. Saving goes through the
 * core's Wizard; this class words its refusals.
 */
final class SetupPage {

	public const SLUG = 'logicweft-salon-setup';

	public const ACTION = 'logicweft_salon_setup';

	public const DONE = 'finished';

	private const STEP_NONCE = 'logicweft_salon_setup_step';

	private const NOTICE = 'logicweft_salon_setup_notice_';

	/**
	 * Hooks the page and its handler.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'save' ) );
	}

	/**
	 * LogicWeft Salon → Set up.
	 */
	public static function menu(): void {
		Menu::add();
		// Once setup is complete the same screen is the salon's overview: what is still missing, and the way to the apps (ADR-084).
		$complete = Setup::complete();
		add_submenu_page( Menu::SLUG, $complete ? __( 'LogicWeft Salon', 'logicweft-salon' ) : __( 'Set up your salon', 'logicweft-salon' ), $complete ? __( 'Overview', 'logicweft-salon' ) : __( 'Set up', 'logicweft-salon' ), Setup::CAPABILITY, self::SLUG, array( self::class, 'render' ), 0 );
	}

	/**
	 * The wizard's link, optionally at a step. A plain URL, not HTML: save() redirects to it, and wp_nonce_url()'s
	 * `&amp;` in a Location header lost the step (a redirect to the demo step landed on the first unfinished one);
	 * escape it with esc_url() where it is printed.
	 *
	 * @param string $step Step id, or empty for the first.
	 */
	public static function url( string $step = '' ): string {
		$url = admin_url( 'admin.php?page=' . self::SLUG );
		return '' === $step ? $url : add_query_arg(
			array(
				'step'     => $step,
				'_wpnonce' => wp_create_nonce( self::STEP_NONCE ),
			),
			$url
		);
	}

	/**
	 * Admin rows at 32px on this screen.
	 *
	 * @param string $hook Screen hook.
	 */
	public static function enqueue( string $hook ): void {
		if ( ! str_ends_with( $hook, '_page_' . self::SLUG ) ) {
			return;
		}
		$assets = new Assets( 'logicweft_salon', LOGICWEFT_SALON_VERSION, new ViteManifest( plugin_dir_path( LOGICWEFT_SALON_FILE ) . 'assets/', plugin_dir_url( LOGICWEFT_SALON_FILE ) . 'assets/' ) );
		$assets->inline_style( 'setup', '.lws-admin .lws-steps{display:flex;flex-wrap:wrap;gap:8px;margin:16px 0;padding:0;list-style:none;counter-reset:step}.lws-admin .lws-steps li{margin:0}.lws-admin .lws-steps a{display:inline-flex;align-items:center;min-height:32px;padding:0 12px;border:1px solid currentColor;border-radius:16px;text-decoration:none}.lws-admin .lws-steps a[aria-current=step]{font-weight:600;border-width:2px}.lws-admin .widefat td,.lws-admin .widefat th{height:32px;padding-top:4px;padding-bottom:4px;vertical-align:middle}.lws-admin .form-table th,.lws-admin .form-table td{padding-top:4px;padding-bottom:4px;vertical-align:middle}.lws-admin .lws-actions{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-top:16px}.lws-admin .lws-card{max-width:880px}' );
		BookingChecks::enqueue();
		RegistrationFields::enqueue();
	}

	/**
	 * The step to show: the nonced `step` query, else the first one still to do.
	 */
	public static function current(): string {
		$ids  = array_keys( Setup::wizard()->steps()->all() );
		$step = '';
		if ( isset( $_GET['_wpnonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), self::STEP_NONCE ) ) {
			$query = Input::fields( array( 'step' => isset( $_GET['step'] ) ? sanitize_key( wp_unslash( $_GET['step'] ) ) : '' ), array( 'step' => 'key' ) );
			$step  = is_array( $query->value ) && is_string( $query->value['step'] ?? null ) ? $query->value['step'] : '';
		}
		if ( self::DONE === $step || in_array( $step, $ids, true ) ) {
			return $step;
		}
		if ( Setup::complete() ) {
			return self::DONE;
		}
		$progress = Setup::progress();
		foreach ( $ids as $id ) {
			if ( SetupProgress::TODO === $progress->state( $id ) ) {
				return $id;
			}
		}
		return Setup::FINAL_STEP;
	}

	/**
	 * Step labels; add-on steps show their id until they filter a label in.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		$labels = array(
			'salon'        => __( 'Salon', 'logicweft-salon' ),
			'hours'        => __( 'Hours', 'logicweft-salon' ),
			'staff'        => __( 'Staff', 'logicweft-salon' ),
			'services'     => __( 'Services', 'logicweft-salon' ),
			'demo'         => __( 'Demo salon', 'logicweft-salon' ),
			'booking_page' => __( 'Booking page', 'logicweft-salon' ),
		);
		/**
		 * Filters the labels of the setup steps in the step list.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, string> $labels Step id => label.
		 */
		$labels = (array) apply_filters( 'logicweft_salon/setup/labels', $labels );
		$out    = array();
		foreach ( array_keys( Setup::wizard()->steps()->all() ) as $id ) {
			$out[ $id ] = (string) ( $labels[ $id ] ?? $id );
		}
		return $out;
	}

	/**
	 * Verifies the request and runs it; returns the step to go to and the notice. Separate from save() for tests.
	 *
	 * @return array{step: string, type: string, message: string}
	 */
	public static function handle(): array {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( Setup::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to set up the salon.', 'logicweft-salon' ), 403 );
		}
		// The step, the button pressed and the step's fields, each sanitized here; the step's schema then validates them.
		$post   = array(
			'step'   => isset( $_POST['step'] ) ? sanitize_key( wp_unslash( $_POST['step'] ) ) : '',
			'intent' => isset( $_POST['intent'] ) ? sanitize_key( wp_unslash( $_POST['intent'] ) ) : '',
			'data'   => isset( $_POST['data'] ) && is_array( $_POST['data'] ) ? map_deep( wp_unslash( $_POST['data'] ), 'sanitize_textarea_field' ) : array(),
		);
		$head   = Input::fields(
			$post,
			array(
				'step'   => 'key',
				'intent' => 'key',
			)
		);
		$head   = is_array( $head->value ) ? $head->value : array();
		$id     = (string) ( $head['step'] ?? '' );
		$intent = (string) ( $head['intent'] ?? 'save' );
		$wizard = Setup::wizard();
		if ( 'demo' === $intent ) {
			$id   = 'demo';
			$post = array( 'data' => array( 'load' => '1' ) );
		}
		$step = $wizard->steps()->get( $id );
		if ( null === $step ) {
			return self::notice( '', 'error', __( 'That step does not exist.', 'logicweft-salon' ) );
		}
		$input   = Input::fields(
			$post,
			array(
				'data' => array(
					'type'       => 'object',
					'properties' => $step->args(),
				),
			)
		);
		$data    = is_array( $input->value ) && is_array( $input->value['data'] ?? null ) ? $input->value['data'] : array();
		$context = Setup::context( get_current_user_id() );
		try {
			$result = 'skip' === $intent ? $wizard->skip( $context->scope_id, $id ) : $wizard->save( $context, $id, $data );
		} catch ( SetupRefusal $refusal ) {
			return self::notice( $id, 'error', self::refusal( $refusal ) );
		} catch ( Throwable ) {
			return self::notice( $id, 'error', 'demo' === $id ? __( 'The demo could not be loaded, and nothing of it was kept. Try again.', 'logicweft-salon' ) : __( 'That could not be saved. Try again.', 'logicweft-salon' ) );
		}
		if ( $result['complete'] && Setup::FINAL_STEP === $id ) {
			return self::notice( self::DONE, 'success', __( 'Your salon is set up.', 'logicweft-salon' ) );
		}
		$message = match ( true ) {
			'skip' === $intent                                 => __( 'Step skipped. You can come back to it any time.', 'logicweft-salon' ),
			'demo' === $id && true === ( $data['remove'] ?? null ) => __( 'Demo salon removed.', 'logicweft-salon' ),
			'demo' === $id && true === ( $data['load'] ?? null ) => __( 'Demo salon loaded: Luma Hair & Spa with its staff, services, clients and two weeks of appointments.', 'logicweft-salon' ),
			default                                            => __( 'Saved.', 'logicweft-salon' ),
		};
		if ( 'demo' === $intent ) {
			// The demo button: stay on the demo step, which now links the Operator App and says what comes next.
			return self::notice( 'demo', 'success', $message );
		}
		$unpriced = 'services' === $id && 'skip' !== $intent ? self::unpriced( $data ) : 0;
		if ( $unpriced > 0 ) {
			return self::notice(
				self::next( $id ),
				'warning',
				sprintf(
					/* translators: %s: number of services. */
					_n( 'Saved. %s service has no price, so the booking page will not show it. Add its price in LogicWeft Salon → Services.', 'Saved. %s services have no price, so the booking page will not show them. Add their prices in LogicWeft Salon → Services.', $unpriced, 'logicweft-salon' ),
					number_format_i18n( $unpriced )
				)
			);
		}
		return self::notice( self::next( $id ), 'success', $message );
	}

	/**
	 * How many of the services just saved have a name and no price.
	 *
	 * @param array<string, mixed> $data The services step's sanitized data.
	 */
	private static function unpriced( array $data ): int {
		$count = 0;
		foreach ( is_array( $data['services'] ?? null ) ? $data['services'] : array() as $row ) {
			if ( is_array( $row ) && '' !== trim( (string) ( $row['name'] ?? '' ) ) && '' === trim( (string) ( $row['price'] ?? '' ) ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Handles the admin-post request and goes to the next step.
	 */
	public static function save(): void {
		$result = self::handle();
		set_transient(
			self::NOTICE . get_current_user_id(),
			array(
				'type'    => $result['type'],
				'message' => $result['message'],
			),
			MINUTE_IN_SECONDS
		);
		wp_safe_redirect( self::url( $result['step'] ) );
		exit;
	}

	/**
	 * Prints the wizard.
	 */
	public static function render(): void {
		if ( ! current_user_can( Setup::CAPABILITY ) ) {
			return;
		}
		$current = self::current();
		$state   = Setup::wizard()->get( Setup::context( get_current_user_id() )->scope_id );
		$values  = array();
		echo '<div class="wrap lws-admin" data-theme="admin"><div class="lws-card">';
		if ( self::DONE === $current ) {
			echo '<h1>' . esc_html__( 'LogicWeft Salon', 'logicweft-salon' ) . '</h1>';
		} else {
			echo '<h1>' . esc_html__( 'Set up your salon', 'logicweft-salon' ) . '</h1>';
			echo '<p>' . esc_html__( 'About 10 minutes. You can change everything later in LogicWeft Salon → Settings.', 'logicweft-salon' ) . '</p>';
		}
		self::print_notice();
		echo '<ol class="lws-steps">';
		$number = 1;
		foreach ( $state['steps'] as $row ) {
			$values[ $row['id'] ] = $row['values'];
			$mark                 = match ( $row['state'] ) {
				SetupProgress::DONE    => ' ✓',
				SetupProgress::SKIPPED => ' –',
				default                => '',
			};
			printf(
				'<li><a href="%1$s" aria-current="%2$s">%3$s</a></li>',
				esc_url( self::url( $row['id'] ) ),
				esc_attr( $current === $row['id'] ? 'step' : 'false' ),
				esc_html( $number . ' ' . ( self::labels()[ $row['id'] ] ?? $row['id'] ) . $mark )
			);
			++$number;
		}
		echo '</ol>';

		if ( self::DONE === $current ) {
			self::render_done( $values[ Setup::FINAL_STEP ] ?? array() );
			Help::render();
			echo '</div></div>';
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( self::ACTION );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		echo '<input type="hidden" name="step" value="' . esc_attr( $current ) . '">';
		$step_values = $values[ $current ] ?? array();
		switch ( $current ) {
			case 'salon':
				self::render_salon( $step_values );
				break;
			case 'hours':
				self::render_hours( $step_values );
				break;
			case 'staff':
				self::render_staff( $step_values );
				break;
			case 'services':
				self::render_services( $step_values );
				break;
			case 'demo':
				self::render_demo( $step_values );
				break;
			case 'booking_page':
				self::render_booking_page( $step_values );
				break;
			default:
				/**
				 * Fires inside the wizard's form on an add-on's step, to print its fields, named `data[...]`.
				 *
				 * @since 1.0.0
				 *
				 * @param string               $step   Step id.
				 * @param array<string, mixed> $values The step's current values.
				 */
				do_action( 'logicweft_salon/setup/render_step', $current, $step_values );
		}
		self::render_actions( $current, $state );
		echo '</form>';
		Help::render();
		echo '</div></div>';
	}

	/**
	 * Salon details, with the readiness checks.
	 *
	 * @param array<string, mixed> $values Values.
	 */
	private static function render_salon( array $values ): void {
		echo '<h2>' . esc_html__( 'Your salon', 'logicweft-salon' ) . '</h2>';
		self::render_readiness();
		echo '<table class="form-table" role="presentation"><tbody>';
		printf( '<tr><th scope="row"><label for="lws-name">%1$s</label></th><td><input id="lws-name" class="regular-text" name="data[name]" required value="%2$s"></td></tr>', esc_html__( 'Salon name', 'logicweft-salon' ), esc_attr( (string) ( $values['name'] ?? '' ) ) );
		printf( '<tr><th scope="row"><label for="lws-address">%1$s</label></th><td><textarea id="lws-address" class="large-text" rows="3" name="data[address]">%2$s</textarea></td></tr>', esc_html__( 'Address', 'logicweft-salon' ), esc_textarea( (string) ( $values['address'] ?? '' ) ) );
		$zone = (string) ( $values['timezone'] ?? '' );
		echo '<tr><th scope="row"><label for="lws-timezone">' . esc_html__( 'Time zone', 'logicweft-salon' ) . '</label></th><td><select id="lws-timezone" name="data[timezone]">';
		/* translators: %s: the site's time zone, such as Europe/London or UTC. */
		echo '<option value="">' . esc_html( sprintf( __( 'Same as the site (%s)', 'logicweft-salon' ), self::site_zone_is_utc() ? 'UTC' : wp_timezone_string() ) ) . '</option>';
		foreach ( timezone_identifiers_list() as $id ) {
			echo '<option value="' . esc_attr( $id ) . '"' . selected( $zone, $id, false ) . '>' . esc_html( $id ) . '</option>';
		}
		echo '</select>';
		if ( '' === $zone && self::site_zone_is_utc() ) {
			// A new WordPress site runs on UTC until someone picks a city: appointment times would be hours off.
			echo '<p class="description">' . esc_html__( 'Your site\'s time zone is UTC, the setting WordPress starts with. Unless your salon really is on UTC, choose your city here so booking times are right.', 'logicweft-salon' )
				. ' <a href="' . esc_url( admin_url( 'options-general.php' ) ) . '">' . esc_html__( 'Or change it for the whole site in Settings, General', 'logicweft-salon' ) . '</a></p>';
		}
		echo '</td></tr></tbody></table>';
	}

	/**
	 * Whether the site runs on UTC (no city chosen in Settings, General).
	 */
	public static function site_zone_is_utc(): bool {
		return in_array( wp_timezone_string(), array( 'UTC', '+00:00' ), true );
	}

	/**
	 * The core's readiness checks that fail, each as one sentence with a link to the screen that fixes it (ADR-084).
	 * Checks that pass and the information-only ones (order storage, checkout page, theme) are not shown.
	 *
	 * @return array<int, array{id: string, text: string, url: string, link: string}>
	 */
	public static function site_problems(): array {
		$problems = array();
		foreach ( ( new Readiness( Requirements::WC, Requirements::WP, Requirements::PHP ) )->checks() as $check ) {
			if ( false !== $check['ok'] ) {
				continue;
			}
			$version = (string) ( $check['data']['version'] ?? '' );
			$minimum = (string) ( $check['data']['minimum'] ?? '' );
			// An array, not a match: a match arm reading 'WordPress' trips WPCS's CapitalPDangit.
			$fixes = array(
				'woocommerce' => array(
					/* translators: 1: required WooCommerce version, 2: running WooCommerce version. */
					'text' => sprintf( __( 'LogicWeft Salon needs WooCommerce %1$s or later; this site runs %2$s. Update WooCommerce.', 'logicweft-salon' ), $minimum, $version ),
					'url'  => admin_url( 'plugins.php' ),
					'link' => __( 'Open Plugins', 'logicweft-salon' ),
				),
				'wordpress'   => array(
					/* translators: 1: required WordPress version, 2: running WordPress version. */
					'text' => sprintf( __( 'LogicWeft Salon needs WordPress %1$s or later; this site runs %2$s. Update WordPress.', 'logicweft-salon' ), $minimum, $version ),
					'url'  => admin_url( 'update-core.php' ),
					'link' => __( 'Open Updates', 'logicweft-salon' ),
				),
				'php'         => array(
					/* translators: 1: required PHP version, 2: running PHP version. */
					'text' => sprintf( __( 'LogicWeft Salon needs PHP %1$s or later; this site runs %2$s. Ask your host to update PHP.', 'logicweft-salon' ), $minimum, $version ),
					'url'  => admin_url( 'site-health.php' ),
					'link' => __( 'Open Site Health', 'logicweft-salon' ),
				),
				'permalinks'  => array(
					'text' => Bookability::permalinks_text(),
					'url'  => admin_url( 'options-permalink.php' ),
					'link' => __( 'Open Settings, Permalinks', 'logicweft-salon' ),
				),
			);
			// "Coming soon" follows the checks' rule and words, so this screen and the Overview agree.
			$problem = 'coming_soon' === $check['id'] ? Bookability::coming_soon() : ( $fixes[ $check['id'] ] ?? null );
			if ( null !== $problem ) {
				$problems[] = array( 'id' => $check['id'] ) + $problem;
			}
		}
		return $problems;
	}

	/**
	 * Prints the site checks that need attention; nothing when all pass.
	 */
	private static function render_readiness(): void {
		$problems = self::site_problems();
		if ( array() === $problems ) {
			return;
		}
		echo '<div class="lws-checks"><p><strong>' . esc_html__( 'Fix this first', 'logicweft-salon' ) . '</strong></p><ul>';
		foreach ( $problems as $problem ) {
			printf( '<li data-check="%1$s">%2$s <a href="%3$s">%4$s</a></li>', esc_attr( $problem['id'] ), esc_html( $problem['text'] ), esc_url( $problem['url'] ), esc_html( $problem['link'] ) );
		}
		echo '</ul></div>';
	}

	/**
	 * One opening range a day.
	 *
	 * @param array<string, mixed> $values Values.
	 */
	private static function render_hours( array $values ): void {
		$names = array( __( 'Sunday', 'logicweft-salon' ), __( 'Monday', 'logicweft-salon' ), __( 'Tuesday', 'logicweft-salon' ), __( 'Wednesday', 'logicweft-salon' ), __( 'Thursday', 'logicweft-salon' ), __( 'Friday', 'logicweft-salon' ), __( 'Saturday', 'logicweft-salon' ) );
		echo '<h2>' . esc_html__( 'When are you open?', 'logicweft-salon' ) . '</h2>';
		echo '<p>' . esc_html__( 'Bookings are offered inside these hours. Split days, closures and holidays are in LogicWeft Salon → Settings.', 'logicweft-salon' ) . '</p>';
		echo '<table class="widefat striped" style="max-width:640px"><thead><tr><th scope="col">' . esc_html__( 'Day', 'logicweft-salon' ) . '</th><th scope="col">' . esc_html__( 'Open', 'logicweft-salon' ) . '</th><th scope="col">' . esc_html__( 'From', 'logicweft-salon' ) . '</th><th scope="col">' . esc_html__( 'To', 'logicweft-salon' ) . '</th></tr></thead><tbody>';
		$days = is_array( $values['days'] ?? null ) ? $values['days'] : array();
		foreach ( LocationPage::DAYS as $index => $day ) {
			$row = is_array( $days[ $day ] ?? null ) ? $days[ $day ] : array();
			printf(
				'<tr><th scope="row">%1$s</th><td><input type="checkbox" name="data[days][%2$s][open]" value="1" aria-label="%3$s"%4$s></td><td><input type="time" name="data[days][%2$s][start]" value="%5$s" aria-label="%6$s"></td><td><input type="time" name="data[days][%2$s][end]" value="%7$s" aria-label="%8$s"></td></tr>',
				esc_html( $names[ $index ] ),
				esc_attr( $day ),
				/* translators: %s: weekday name. */
				esc_attr( sprintf( __( 'Open on %s', 'logicweft-salon' ), $names[ $index ] ) ),
				checked( true === ( $row['open'] ?? false ), true, false ),
				esc_attr( (string) ( $row['start'] ?? '09:00' ) ),
				/* translators: %s: weekday name. */
				esc_attr( sprintf( __( 'Opens on %s', 'logicweft-salon' ), $names[ $index ] ) ),
				esc_attr( (string) ( $row['end'] ?? '18:00' ) ),
				/* translators: %s: weekday name. */
				esc_attr( sprintf( __( 'Closes on %s', 'logicweft-salon' ), $names[ $index ] ) )
			);
		}
		echo '</tbody></table>';
	}

	/**
	 * The first staff.
	 *
	 * @param array<string, mixed> $values Values.
	 */
	private static function render_staff( array $values ): void {
		echo '<h2>' . esc_html__( 'Who works here?', 'logicweft-salon' ) . '</h2>';
		echo '<p>' . esc_html__( 'Add the people who work here. To let someone open the Operator App, enter the email of their WordPress user (add them first in Users, Add New); without one, they are booked and shown but have no login. You can link a login later on the Staff screen, where skills, photos and hours are too.', 'logicweft-salon' ) . '</p>';
		self::render_existing( (array) ( $values['existing'] ?? array() ), __( 'Already on the staff:', 'logicweft-salon' ) );
		$levels = array(
			''         => __( 'No level', 'logicweft-salon' ),
			'junior'   => __( 'Junior', 'logicweft-salon' ),
			'senior'   => __( 'Senior', 'logicweft-salon' ),
			'director' => __( 'Director', 'logicweft-salon' ),
		);
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Name', 'logicweft-salon' ) . '</th><th scope="col">' . esc_html__( 'WordPress user email (optional)', 'logicweft-salon' ) . '</th><th scope="col">' . esc_html__( 'Level', 'logicweft-salon' ) . '</th><th scope="col">' . esc_html__( 'Bookable online', 'logicweft-salon' ) . '</th></tr></thead><tbody>';
		for ( $i = 0; $i < StaffStep::ROWS; $i++ ) {
			/* translators: %d: row number. */
			$row = sprintf( __( 'Person %d', 'logicweft-salon' ), $i + 1 );
			echo '<tr>';
			printf( '<td><input class="regular-text" name="data[people][%1$d][name]" aria-label="%2$s"></td>', (int) $i, esc_attr( $row . ' – ' . __( 'name', 'logicweft-salon' ) ) );
			printf( '<td><input type="email" class="regular-text" name="data[people][%1$d][email]" aria-label="%2$s"></td>', (int) $i, esc_attr( $row . ' – ' . __( 'email', 'logicweft-salon' ) ) );
			printf( '<td><select name="data[people][%1$d][level]" aria-label="%2$s">', (int) $i, esc_attr( $row . ' – ' . __( 'level', 'logicweft-salon' ) ) );
			foreach ( $levels as $key => $label ) {
				if ( '' !== $key && ! in_array( $key, StaffProfile::LEVELS, true ) ) {
					continue;
				}
				echo '<option value="' . esc_attr( $key ) . '">' . esc_html( $label ) . '</option>';
			}
			echo '</select></td>';
			printf( '<td><input type="checkbox" name="data[people][%1$d][bookable]" value="1" checked aria-label="%2$s"></td>', (int) $i, esc_attr( $row . ' – ' . __( 'bookable online', 'logicweft-salon' ) ) );
			echo '</tr>';
		}
		echo '</tbody></table>';
		printf( '<p><label><input type="checkbox" name="data[salon_hours]" value="1"%1$s> %2$s</label></p>', checked( false !== ( $values['salon_hours'] ?? true ), true, false ), esc_html__( 'Use the salon hours from step 2 as everyone\'s working hours (you can change them per person later)', 'logicweft-salon' ) );
	}

	/**
	 * The first services.
	 *
	 * @param array<string, mixed> $values Values.
	 */
	private static function render_services( array $values ): void {
		echo '<h2>' . esc_html__( 'What do you offer?', 'logicweft-salon' ) . '</h2>';
		echo '<p>' . esc_html__( 'Each service becomes a WooCommerce product that everyone on the staff can do. Add descriptions, photos, variants and add-ons in Products.', 'logicweft-salon' ) . '</p>';
		echo '<p><strong>' . esc_html__( 'Enter a price for every service clients can book online. A service without a price is not shown on the booking page.', 'logicweft-salon' ) . '</strong></p>';
		self::render_existing( (array) ( $values['existing'] ?? array() ), __( 'Services you have:', 'logicweft-salon' ) );
		$minutes = (int) ( $values['minutes'] ?? 30 );
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Service', 'logicweft-salon' ) . '</th><th scope="col">' . esc_html__( 'Minutes', 'logicweft-salon' ) . '</th><th scope="col">' . esc_html( sprintf( /* translators: %s: currency symbol. */ __( 'Price (%s)', 'logicweft-salon' ), html_entity_decode( get_woocommerce_currency_symbol() ) ) ) . '</th></tr></thead><tbody>';
		for ( $i = 0; $i < ServicesStep::ROWS; $i++ ) {
			/* translators: %d: row number. */
			$row = sprintf( __( 'Service %d', 'logicweft-salon' ), $i + 1 );
			echo '<tr>';
			printf( '<td><input class="regular-text" name="data[services][%1$d][name]" aria-label="%2$s"></td>', (int) $i, esc_attr( $row . ' – ' . __( 'name', 'logicweft-salon' ) ) );
			printf( '<td><input type="number" min="1" max="1440" name="data[services][%1$d][minutes]" value="%2$d" aria-label="%3$s"></td>', (int) $i, (int) $minutes, esc_attr( $row . ' – ' . __( 'minutes', 'logicweft-salon' ) ) );
			printf( '<td><input inputmode="decimal" pattern="\d+(\.\d{1,4})?" name="data[services][%1$d][price]" aria-label="%2$s"></td>', (int) $i, esc_attr( $row . ' – ' . __( 'price', 'logicweft-salon' ) ) );
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * The demo salon.
	 *
	 * @param array<string, mixed> $values Demo status.
	 */
	private static function render_demo( array $values ): void {
		echo '<h2>' . esc_html__( 'Try it with a demo salon', 'logicweft-salon' ) . '</h2>';
		if ( true === ( $values['loaded'] ?? false ) ) {
			echo '<p>' . esc_html__( 'The demo salon is loaded: Luma Hair & Spa\'s staff, services, rooms, clients and appointments are on your site. Remove it before you take real bookings; your own data and orders stay.', 'logicweft-salon' ) . '</p>';
			$app = self::operator_app_link();
			echo '<p><a class="button button-primary" href="' . esc_url( $app['url'] ) . '">' . esc_html( $app['label'] ) . '</a> ';
			$post = BookingPageStep::page();
			$page = null !== $post && 'publish' === $post->post_status ? (string) get_permalink( $post ) : '';
			if ( '' !== $page ) {
				echo '<a class="button" href="' . esc_url( $page ) . '">' . esc_html__( 'Open your booking page', 'logicweft-salon' ) . '</a>';
			}
			echo '</p><p>' . esc_html__( 'In the Operator App you see the demo\'s appointments for today, the calendar, the walk-in queue and checkout.', 'logicweft-salon' );
			if ( '' === $page ) {
				echo ' ' . esc_html__( 'To try booking as a client, finish the Salon, Hours and Booking page steps: the last one creates your booking page.', 'logicweft-salon' );
			}
			echo '</p>';
			printf( '<p><label><input type="checkbox" name="data[remove]" value="1"> %s</label></p>', esc_html__( 'Remove the demo salon, permanently', 'logicweft-salon' ) );
			return;
		}
		echo '<p>' . esc_html__( 'Load Luma Hair & Spa: 6 staff, 40 services, 3 rooms, 60 clients and two weeks of appointments, so you can try the booking page and the Operator App. It sends no email, and you can remove it in one step later; your own data and orders stay.', 'logicweft-salon' ) . '</p>';
		printf( '<p><label><input type="checkbox" name="data[load]" value="1"> %s</label></p>', esc_html__( 'Load the demo salon', 'logicweft-salon' ) );
	}

	/**
	 * The booking page.
	 *
	 * @param array<string, mixed> $values Values.
	 */
	private static function render_booking_page( array $values ): void {
		echo '<h2>' . esc_html__( 'Your booking page', 'logicweft-salon' ) . '</h2>';
		echo '<p>' . ( 0 === (int) ( $values['page_id'] ?? 0 )
			? esc_html__( 'A page with the booking widget is created and published. You can also add the LogicWeft Salon booking block or the [logicweft_salon_booking] shortcode to any page.', 'logicweft-salon' )
			: esc_html__( 'Your booking page exists. Saving keeps it published with this title.', 'logicweft-salon' ) ) . '</p>';
		printf( '<table class="form-table" role="presentation"><tbody><tr><th scope="row"><label for="lws-page-title">%1$s</label></th><td><input id="lws-page-title" class="regular-text" name="data[title]" value="%2$s"></td></tr></tbody></table>', esc_html__( 'Page title', 'logicweft-salon' ), esc_attr( (string) ( $values['title'] ?? '' ) ) );
		RegistrationFields::wizard( true === ( $values['register'] ?? false ), true === ( $values['email_consent'] ?? false ), (string) ( $values['email'] ?? '' ) );
	}

	/**
	 * The finished view, which is the salon's overview from then on (ADR-084): whether clients can book and what is
	 * still missing, the Operator App as the main button, then the booking page and the screens to fine-tune.
	 *
	 * @param array<string, mixed> $values Booking page values.
	 */
	private static function render_done( array $values ): void {
		$problems = Bookability::problems();
		$demo     = Setup::demo()->loaded();
		if ( array() === $problems ) {
			echo '<h2>' . esc_html__( 'You are ready to take bookings', 'logicweft-salon' ) . '</h2>';
		} else {
			echo '<h2>' . esc_html__( 'Your salon is set up, but some things are still missing', 'logicweft-salon' ) . '</h2>';
			BookingChecks::render( $problems );
		}
		if ( $demo ) {
			echo '<p>' . esc_html__( 'The demo salon is loaded. Remove it before you take real bookings.', 'logicweft-salon' ) . ' <a href="' . esc_url( self::url( 'demo' ) ) . '">' . esc_html__( 'Open the demo step', 'logicweft-salon' ) . '</a></p>';
		}

		$app = self::operator_app_link();
		echo '<h2>' . esc_html__( 'Run your day in the Operator App', 'logicweft-salon' ) . '</h2>';
		echo '<p>' . esc_html__( 'The Operator App is where your front desk and stylists work: they see today\'s bookings as they come in, add walk-ins, check clients in, take payment and close the day. It opens on a phone, tablet or computer.', 'logicweft-salon' ) . '</p>';
		echo '<p><a class="button button-primary button-hero" href="' . esc_url( $app['url'] ) . '">' . esc_html( $app['label'] ) . '</a></p>';

		echo '<h2>' . esc_html__( 'More', 'logicweft-salon' ) . '</h2><ul class="ul-disc">';
		if ( '' !== (string) ( $values['url'] ?? '' ) ) {
			printf( '<li><a href="%1$s">%2$s</a></li>', esc_url( (string) $values['url'] ), esc_html__( 'Open your booking page', 'logicweft-salon' ) );
		}
		printf( '<li><a href="%1$s">%2$s</a></li>', esc_url( admin_url( 'admin.php?page=' . StaffScreen::SLUG ) ), esc_html__( 'Fine-tune staff skills and hours', 'logicweft-salon' ) );
		printf( '<li><a href="%1$s">%2$s</a></li>', esc_url( admin_url( 'admin.php?page=' . ServicesScreen::SLUG ) ), esc_html__( 'Check your services and prices', 'logicweft-salon' ) );
		printf( '<li><a href="%1$s">%2$s</a></li>', esc_url( admin_url( 'admin.php?page=' . LocationPage::SLUG ) ), esc_html__( 'Review the settings', 'logicweft-salon' ) );
		$pro = ProPage::wizard_link();
		if ( null !== $pro ) {
			printf( '<li><a href="%1$s">%2$s</a></li>', esc_url( $pro['url'] ), esc_html( $pro['label'] ) );
		}
		echo '</ul>';

		if ( ! $demo && array() !== $problems ) {
			// Not live yet: the demo salon is one click away. Never offered to a salon that can take bookings.
			echo '<h2>' . esc_html__( 'Or look around with a demo salon first', 'logicweft-salon' ) . '</h2>';
			echo '<p>' . esc_html__( 'Load Luma Hair & Spa: 6 staff, 40 services, 3 rooms, 60 clients and two weeks of appointments. It sends no email, and you can remove it in one step later; your own data and orders stay.', 'logicweft-salon' ) . '</p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( self::ACTION );
			echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="step" value="demo">';
			echo '<button type="submit" class="button" name="intent" value="demo">' . esc_html__( 'Load the demo salon', 'logicweft-salon' ) . '</button></form>';
		}
	}

	/**
	 * The finished view's Operator App item. The app lives at a pretty path (/salon-app/); with plain permalinks
	 * that path shows the home page, so the item points to Settings → Permalinks instead.
	 *
	 * @return array{url: string, label: string}
	 */
	public static function operator_app_link(): array {
		if ( ! OperatorAppLink::available() ) {
			return array(
				'url'   => admin_url( 'options-permalink.php' ),
				'label' => __( 'Turn on pretty permalinks to open the Operator App', 'logicweft-salon' ),
			);
		}
		return array(
			'url'   => OperatorAppLink::url(),
			'label' => __( 'Open the Operator App', 'logicweft-salon' ),
		);
	}

	/**
	 * A short list of what exists already.
	 *
	 * @param array<int, mixed> $names Names.
	 * @param string            $label Label.
	 */
	private static function render_existing( array $names, string $label ): void {
		if ( array() === $names ) {
			return;
		}
		$shown = array_slice( array_map( 'strval', $names ), 0, 12 );
		$more  = count( $names ) - count( $shown );
		/* translators: %d: how many more. */
		$tail = $more > 0 ? ' ' . sprintf( _n( 'and %d more', 'and %d more', $more, 'logicweft-salon' ), $more ) : '';
		echo '<p><strong>' . esc_html( $label ) . '</strong> ' . esc_html( implode( ', ', $shown ) . $tail ) . '</p>';
	}

	/**
	 * Back, Skip, Load the demo, Save and continue.
	 *
	 * @param string               $current Step id.
	 * @param array<string, mixed> $state   Wizard state (Wizard::get()).
	 */
	private static function render_actions( string $current, array $state ): void {
		$steps    = is_array( $state['steps'] ?? null ) ? $state['steps'] : array();
		$ids      = array_column( $steps, 'id' );
		$required = array_column( $steps, 'required', 'id' );
		$index    = (int) array_search( $current, $ids, true );
		echo '<div class="lws-actions">';
		if ( $index > 0 ) {
			printf( '<a class="button" href="%1$s">%2$s</a>', esc_url( self::url( $ids[ $index - 1 ] ) ), esc_html__( 'Back', 'logicweft-salon' ) );
		}
		if ( empty( $required[ $current ] ) ) {
			echo '<button type="submit" class="button" name="intent" value="skip" formnovalidate>' . esc_html__( 'Skip for now', 'logicweft-salon' ) . '</button>';
		}
		if ( in_array( $current, array( 'salon', 'staff' ), true ) && ! Setup::demo()->loaded() ) {
			// On the first screen the demo is a choice of its own (ADR-084); on the staff step it stands in for typing people in.
			$demo = 'salon' === $current ? __( 'Look around with a demo salon first', 'logicweft-salon' ) : __( 'Load the demo salon instead', 'logicweft-salon' );
			echo '<button type="submit" class="button" name="intent" value="demo" formnovalidate>' . esc_html( $demo ) . '</button>';
		}
		$label = Setup::FINAL_STEP === $current ? __( 'Create the page and finish', 'logicweft-salon' ) : __( 'Save and continue', 'logicweft-salon' );
		echo '<button type="submit" class="button button-primary" name="intent" value="save">' . esc_html( $label ) . '</button>';
		echo '</div>';
	}

	/**
	 * A refusal in words.
	 *
	 * @param SetupRefusal $refusal Refusal.
	 */
	public static function refusal( SetupRefusal $refusal ): string {
		$labels = self::labels();
		switch ( $refusal->reason ) {
			case SetupRefusal::INCOMPLETE:
				$todo = array_map( static fn( mixed $id ): string => $labels[ (string) $id ] ?? (string) $id, (array) ( $refusal->data['todo'] ?? array() ) );
				/* translators: %s: list of step names. */
				return sprintf( __( 'Finish these steps first: %s.', 'logicweft-salon' ), implode( ', ', $todo ) );
			case SetupRefusal::FORBIDDEN:
				return __( 'You are not allowed to change this step.', 'logicweft-salon' );
			case SetupRefusal::REQUIRED:
				return __( 'This step cannot be skipped.', 'logicweft-salon' );
			case SetupRefusal::UNKNOWN_STEP:
				return __( 'That step does not exist.', 'logicweft-salon' );
		}
		$errors = (array) ( $refusal->data['errors'] ?? array() );
		$field  = (string) array_key_first( $errors );
		return match ( true ) {
			'name' === $field                => __( 'Enter the salon name.', 'logicweft-salon' ),
			'timezone' === $field            => __( 'Choose a time zone from the list.', 'logicweft-salon' ),
			str_starts_with( $field, 'days' ) => __( 'Each open day needs a start and an end time, the end after the start.', 'logicweft-salon' ),
			'people' === $field              => __( 'Add at least one person, or skip this step.', 'logicweft-salon' ),
			str_starts_with( $field, 'people.' ) => __( 'Someone with that email is already on the staff.', 'logicweft-salon' ),
			'services' === $field            => __( 'Add at least one service, or skip this step.', 'logicweft-salon' ),
			str_ends_with( $field, '.price' ) => __( 'Enter each price as a number, like 25 or 25.50.', 'logicweft-salon' ),
			default                          => __( 'Some fields were not valid. Check them and save again.', 'logicweft-salon' ),
		};
	}

	/**
	 * The step after $id, or the final step.
	 *
	 * @param string $id Step id.
	 */
	private static function next( string $id ): string {
		$ids   = array_keys( Setup::wizard()->steps()->all() );
		$index = array_search( $id, $ids, true );
		return false === $index ? Setup::FINAL_STEP : ( $ids[ $index + 1 ] ?? Setup::FINAL_STEP );
	}

	/**
	 * A handler result.
	 *
	 * @param string $step    Step to go to.
	 * @param string $type    `success`, `warning` or `error`.
	 * @param string $message Message.
	 * @return array{step: string, type: string, message: string}
	 */
	private static function notice( string $step, string $type, string $message ): array {
		return array(
			'step'    => $step,
			'type'    => $type,
			'message' => $message,
		);
	}

	/**
	 * Prints and forgets the stored notice.
	 */
	private static function print_notice(): void {
		$key    = self::NOTICE . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) || ! is_string( $notice['message'] ?? null ) ) {
			return;
		}
		delete_transient( $key );
		wp_admin_notice(
			esc_html( $notice['message'] ),
			array(
				'type'        => in_array( $notice['type'] ?? '', array( 'error', 'warning' ), true ) ? $notice['type'] : 'success',
				'dismissible' => true,
			)
		);
	}
}
