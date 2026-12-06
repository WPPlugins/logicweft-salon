<?php
/**
 * LogicWeft Salon → Staff: profiles, skills matrix, weekly hours with breaks, and leave.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Admin;

use DateTimeImmutable;
use InvalidArgumentException;
use LogicWeft\Salon\Booking\LeadTime;
use LogicWeft\Salon\Locations\LocationRepository;
use LogicWeft\Salon\Products\Minutes;
use LogicWeft\Salon\Products\ProductTypes;
use LogicWeft\Salon\Products\ServiceProduct;
use LogicWeft\Salon\Scheduling\HoursRow;
use LogicWeft\Salon\Scheduling\Interval;
use LogicWeft\Salon\Scheduling\LeaveRow;
use LogicWeft\Salon\Settings\Settings;
use LogicWeft\Salon\Settings\StaffSettings;
use LogicWeft\Salon\Setup\Bookability;
use LogicWeft\Salon\Staff\Role;
use LogicWeft\Salon\Staff\Skill;
use LogicWeft\Salon\Staff\StaffProfile;
use LogicWeft\Salon\Staff\StaffRepository;
use WC_Product;
use LogicWeft\Salon\Vendor\WcOpsCore\Assets\Assets;
use LogicWeft\Salon\Vendor\WcOpsCore\Assets\ViteManifest;
use LogicWeft\Salon\Vendor\WcOpsCore\Input\Input;
use WP_User;

/**
 * The staff list and the staff profile screen (plan A4). Every form posts to admin-post.php with its own nonce; the
 * edit link carries a nonce too, so the page never reads an unverified query value. Results come back as a
 * per-user notice, not a query flag.
 */
final class StaffScreen {

	public const SLUG = 'logicweft-salon-staff';

	private const VIEW_NONCE = 'logicweft_salon_staff_view';

	private const ACTIONS = array( 'add', 'save', 'leave_add', 'leave_status', 'leave_delete' );

	private const NOTICE = 'logicweft_salon_staff_notice_';

	private const SCRIPT = 'logicweft-salon-staff-photo';

	/**
	 * Hooks the menu, the assets and the form handlers.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		foreach ( self::ACTIONS as $action ) {
			add_action( 'admin_post_logicweft_salon_staff_' . $action, array( self::class, 'handle_' . $action ) );
		}
	}

	/**
	 * LogicWeft Salon → Staff.
	 */
	public static function menu(): void {
		Menu::add();
		$hook = add_submenu_page( Menu::SLUG, __( 'Staff', 'logicweft-salon' ), __( 'Staff', 'logicweft-salon' ), Role::CAP_MANAGE, self::SLUG, array( self::class, 'render' ) );
		if ( is_string( $hook ) ) {
			add_action( 'load-' . $hook, array( self::class, 'load' ) );
		}
	}

	/**
	 * Gives the list view its nonce (ADR-044); a profile view carries its own.
	 */
	public static function load(): void {
		if ( isset( $_GET['_wpnonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), self::VIEW_NONCE ) ) {
			return;
		}
		ListQuery::ensure_nonce( self::SLUG, StaffListTable::PLURAL );
	}

	/**
	 * Admin rows at 32px, and the photo picker, on this screen only.
	 *
	 * @param string $hook Screen hook.
	 */
	public static function enqueue( string $hook ): void {
		if ( ! str_ends_with( $hook, '_page_' . self::SLUG ) ) {
			return;
		}
		$assets = new Assets( 'logicweft_salon', LOGICWEFT_SALON_VERSION, new ViteManifest( plugin_dir_path( LOGICWEFT_SALON_FILE ) . 'assets/', plugin_dir_url( LOGICWEFT_SALON_FILE ) . 'assets/' ) );
		AdminStyle::rows();
		BookingChecks::enqueue();
		$assets->inline_style( 'staff', '.lws-admin .widefat input[type=number]{width:6em}.lws-admin .lws-photo img{max-width:64px;height:auto}.lws-admin .lws-inline{display:inline}' );
		wp_enqueue_media();
		wp_register_script( self::SCRIPT, false, array( 'media-editor' ), LOGICWEFT_SALON_VERSION, true );
		wp_enqueue_script( self::SCRIPT );
		wp_add_inline_script(
			self::SCRIPT,
			'(function(w){document.addEventListener("click",function(e){var b=e.target&&e.target.closest?e.target.closest(".lws-photo-pick"):null;if(!b){return;}e.preventDefault();var f=wp.media({title:w.title,multiple:false,library:{type:"image"}});f.on("select",function(){var a=f.state().get("selection").first().toJSON();document.getElementById("logicweft_salon_photo_id").value=a.id;});f.open();});})(' . wp_json_encode( array( 'title' => __( 'Choose a photo', 'logicweft-salon' ) ) ) . ');'
		);
	}

	/**
	 * Field schemas (ADR-006 in the core).
	 *
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	public static function schemas(): array {
		$id      = array(
			'type'     => 'int',
			'min'      => 1,
			'required' => true,
		);
		$time    = array(
			'type' => 'text',
			'max'  => 5,
		);
		$user    = array(
			'type' => 'int',
			'min'  => 0,
		);
		$minutes = array(
			'type' => 'int',
			'min'  => 1,
			'max'  => Minutes::MAX,
		);
		return array(
			'add'          => array(
				'user_id'      => $user,
				'display_name' => array(
					'type' => 'text',
					'max'  => 191,
				),
			),
			'save'         => array(
				'staff_id'        => $id,
				'user_id'         => $user,
				'display_name'    => array(
					'type' => 'text',
					'max'  => 191,
				),
				'level'           => array(
					'type' => 'key',
					'enum' => array_merge( array( '' ), StaffProfile::LEVELS ),
				),
				'bio'             => 'textarea',
				'photo_id'        => array(
					'type' => 'int',
					'min'  => 0,
				),
				'languages'       => array(
					'type' => 'text',
					'max'  => 191,
				),
				'online_bookable' => 'bool',
				'lead_time'       => LeadTime::field(),
				'show_on_website' => 'bool',
				'active'          => 'bool',
				'sort_order'      => array(
					'type' => 'int',
					'min'  => 0,
					'max'  => 9999,
				),
				'skills'          => array(
					'type'  => 'list',
					'max'   => 500,
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'service_id' => array(
								'type' => 'int',
								'min'  => 1,
							),
							'on'         => 'bool',
							'duration'   => $minutes,
							'price'      => 'decimal',
						),
					),
				),
				'hours'           => array(
					'type'  => 'list',
					'max'   => 7,
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'weekday'     => array(
								'type' => 'int',
								'min'  => 1,
								'max'  => 7,
							),
							'on'          => 'bool',
							'start'       => $time,
							'end'         => $time,
							'break_start' => $time,
							'break_end'   => $time,
						),
					),
				),
			),
			'leave_add'    => array(
				'staff_id' => $id,
				'start'    => array(
					'type'     => 'text',
					'max'      => 16,
					'required' => true,
				),
				'end'      => array(
					'type'     => 'text',
					'max'      => 16,
					'required' => true,
				),
				'kind'     => array(
					'type' => 'key',
					'enum' => array( LeaveRow::LEAVE, LeaveRow::BLOCKED ),
				),
				'reason'   => array(
					'type' => 'text',
					'max'  => 255,
				),
			),
			'leave_status' => array(
				'staff_id' => $id,
				'leave_id' => $id,
				'status'   => array(
					'type'     => 'key',
					'enum'     => array( LeaveRow::APPROVED, LeaveRow::REJECTED ),
					'required' => true,
				),
			),
			'leave_delete' => array(
				'staff_id' => $id,
				'leave_id' => $id,
			),
		);
	}

	/**
	 * Prints the list, or one profile when the nonced edit link was followed.
	 */
	public static function render(): void {
		if ( ! current_user_can( Role::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'You are not allowed to manage staff.', 'logicweft-salon' ), 403 );
		}
		$repository = new StaffRepository();
		$staff      = null;
		if ( isset( $_GET['_wpnonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), self::VIEW_NONCE ) ) {
			$schema = array(
				'staff' => array(
					'type' => 'int',
					'min'  => 1,
				),
			);
			// Each query field on its own, sanitized as text; the schema then validates it.
			$raw = array();
			foreach ( array_keys( $schema ) as $key ) {
				if ( isset( $_GET[ $key ] ) ) {
					$raw[ $key ] = is_array( $_GET[ $key ] ) ? map_deep( wp_unslash( $_GET[ $key ] ), 'sanitize_textarea_field' ) : sanitize_textarea_field( wp_unslash( $_GET[ $key ] ) );
				}
			}
			$query = Input::fields( $raw, $schema );
			$id    = is_array( $query->value ) && is_int( $query->value['staff'] ?? null ) ? $query->value['staff'] : 0;
			$staff = $id > 0 ? $repository->find( $id ) : null;
		}

		echo '<div class="wrap lws-admin">';
		self::notice();
		if ( null === $staff ) {
			self::render_list( $repository );
		} else {
			self::render_profile( $repository, $staff );
		}
		echo '</div>';
	}

	/**
	 * Adds a staff member: an existing WordPress user, who gets the staff role and can open the Operator App, or
	 * just a name for someone who does not use it (ADR-051: the plugin never creates users).
	 */
	public static function handle_add(): void {
		$values     = self::read( 'add' );
		$user_id    = (int) ( $values['user_id'] ?? 0 );
		$name       = is_string( $values['display_name'] ?? null ) ? trim( $values['display_name'] ) : '';
		$repository = new StaffRepository();
		$user       = $user_id > 0 ? get_user_by( 'id', $user_id ) : null;
		if ( $user_id > 0 && ( ! $user instanceof WP_User || null !== $repository->find_by_user( $user_id ) ) ) {
			self::done( null, 'error', __( 'Choose a user who is not on the staff yet.', 'logicweft-salon' ) );
		}
		if ( ! $user instanceof WP_User && '' === $name ) {
			self::done( null, 'error', __( 'Choose a user, or enter the name of someone who does not use the Operator App.', 'logicweft-salon' ) );
		}
		if ( $user instanceof WP_User ) {
			$user->add_role( Role::ROLE );
		}
		$staff = $repository->save(
			new StaffProfile(
				0,
				$user instanceof WP_User ? $user->ID : 0,
				StaffRepository::DEFAULT_LOCATION,
				$user instanceof WP_User ? $user->display_name : $name,
				'',
				'',
				null,
				array(),
				'',
				(bool) Settings::get( StaffSettings::ONLINE_BOOKABLE )
			)
		);
		$repository->replace_weekly_hours( $staff, self::default_hours() );
		self::done( $staff, 'success', __( 'Staff member added with the default working hours.', 'logicweft-salon' ) );
	}

	/**
	 * Saves the profile, skills and weekly hours.
	 */
	public static function handle_save(): void {
		$values     = self::read( 'save' );
		$repository = new StaffRepository();
		$staff      = $repository->find( (int) ( $values['staff_id'] ?? 0 ) );
		if ( null === $staff ) {
			self::done( null, 'error', __( 'That staff member no longer exists.', 'logicweft-salon' ) );
		}

		$skills = array();
		foreach ( is_array( $values['skills'] ?? null ) ? $values['skills'] : array() as $cell ) {
			if ( ! is_array( $cell ) || true !== ( $cell['on'] ?? null ) || ! is_int( $cell['service_id'] ?? null ) ) {
				continue;
			}
			$skills[] = new Skill(
				$cell['service_id'],
				is_int( $cell['duration'] ?? null ) ? $cell['duration'] : null,
				is_string( $cell['price'] ?? null ) ? $cell['price'] : null
			);
		}

		try {
			$hours = self::hours_from( is_array( $values['hours'] ?? null ) ? $values['hours'] : array() );
		} catch ( InvalidArgumentException ) {
			self::done( $staff, 'error', __( 'Check the working hours: each day and break must end after it starts, and a break must fall inside the day.', 'logicweft-salon' ) );
		}

		$login = is_int( $values['user_id'] ?? null ) ? $values['user_id'] : $staff->user_id;
		if ( $login > 0 && $login !== $staff->user_id ) {
			$user  = get_user_by( 'id', $login );
			$other = $repository->find_by_user( $login );
			if ( ! $user instanceof WP_User || ( null !== $other && $other->id !== $staff->id ) ) {
				self::done( $staff, 'error', __( 'That user is already on the staff. Choose another, or no login.', 'logicweft-salon' ) );
			}
			$user->add_role( Role::ROLE );
		}

		$display = is_string( $values['display_name'] ?? null ) && '' !== trim( $values['display_name'] ) ? $values['display_name'] : $staff->display_name;
		$photo   = is_int( $values['photo_id'] ?? null ) && $values['photo_id'] > 0 ? $values['photo_id'] : null;
		$lead    = LeadTime::parse( $values['lead_time'] ?? null );
		$staff   = $repository->save(
			new StaffProfile(
				$staff->id,
				$login,
				$staff->location_id,
				$display,
				is_string( $values['level'] ?? null ) ? $values['level'] : $staff->level,
				is_string( $values['bio'] ?? null ) ? $values['bio'] : '',
				$photo,
				$skills,
				is_string( $values['languages'] ?? null ) ? $values['languages'] : '',
				true === ( $values['online_bookable'] ?? false ),
				true === ( $values['show_on_website'] ?? false ),
				true === ( $values['active'] ?? false ) ? StaffProfile::ACTIVE : StaffProfile::INACTIVE,
				is_int( $values['sort_order'] ?? null ) ? $values['sort_order'] : $staff->sort_order,
				false === $lead ? $staff->lead_time : $lead
			)
		);
		$repository->replace_weekly_hours( $staff, $hours );
		self::done( $staff, 'success', __( 'Staff member saved.', 'logicweft-salon' ) );
	}

	/**
	 * Adds leave or blocked time, approved because a manager entered it.
	 */
	public static function handle_leave_add(): void {
		$values     = self::read( 'leave_add' );
		$repository = new StaffRepository();
		$staff      = $repository->find( (int) ( $values['staff_id'] ?? 0 ) );
		if ( null === $staff ) {
			self::done( null, 'error', __( 'That staff member no longer exists.', 'logicweft-salon' ) );
		}
		$start = self::instant( $values['start'] ?? null );
		$end   = self::instant( $values['end'] ?? null );
		if ( null === $start || null === $end || $end <= $start ) {
			self::done( $staff, 'error', __( 'Leave must end after it starts.', 'logicweft-salon' ) );
		}
		$kind = is_string( $values['kind'] ?? null ) && '' !== $values['kind'] ? $values['kind'] : LeaveRow::LEAVE;
		$repository->add_leave( $staff, new LeaveRow( new Interval( $start, $end ), $kind, LeaveRow::APPROVED ), is_string( $values['reason'] ?? null ) ? $values['reason'] : '' );
		self::done( $staff, 'success', __( 'Leave added.', 'logicweft-salon' ) );
	}

	/**
	 * Approves or rejects a leave request.
	 */
	public static function handle_leave_status(): void {
		$values     = self::read( 'leave_status' );
		$repository = new StaffRepository();
		$staff      = $repository->find( (int) ( $values['staff_id'] ?? 0 ) );
		if ( null === $staff || ! is_string( $values['status'] ?? null ) || ! $repository->set_leave_status( $staff, (int) ( $values['leave_id'] ?? 0 ), $values['status'] ) ) {
			self::done( $staff, 'error', __( 'The leave could not be changed.', 'logicweft-salon' ) );
		}
		self::done( $staff, 'success', LeaveRow::APPROVED === $values['status'] ? __( 'Leave approved.', 'logicweft-salon' ) : __( 'Leave rejected.', 'logicweft-salon' ) );
	}

	/**
	 * Deletes a leave row.
	 */
	public static function handle_leave_delete(): void {
		$values     = self::read( 'leave_delete' );
		$repository = new StaffRepository();
		$staff      = $repository->find( (int) ( $values['staff_id'] ?? 0 ) );
		if ( null === $staff || ! $repository->delete_leave( $staff, (int) ( $values['leave_id'] ?? 0 ) ) ) {
			self::done( $staff, 'error', __( 'The leave could not be deleted.', 'logicweft-salon' ) );
		}
		self::done( $staff, 'success', __( 'Leave deleted.', 'logicweft-salon' ) );
	}

	/**
	 * Weekly rows from the posted hours grid: one working block and an optional break per day.
	 *
	 * @param array<array-key, mixed> $days Sanitized `hours` list.
	 * @return list<HoursRow>
	 *
	 * @throws InvalidArgumentException When a day or break is malformed, or a break is outside its day.
	 */
	public static function hours_from( array $days ): array {
		$rows = array();
		foreach ( $days as $day ) {
			if ( ! is_array( $day ) || true !== ( $day['on'] ?? null ) || ! is_int( $day['weekday'] ?? null ) ) {
				continue;
			}
			$work   = new HoursRow( HoursRow::WORK, (string) ( $day['start'] ?? '' ), (string) ( $day['end'] ?? '' ), $day['weekday'] );
			$rows[] = $work;
			$from   = (string) ( $day['break_start'] ?? '' );
			$to     = (string) ( $day['break_end'] ?? '' );
			if ( '' === $from && '' === $to ) {
				continue;
			}
			$break = new HoursRow( HoursRow::BREAK, $from, $to, $day['weekday'] );
			if ( $break->start < $work->start || $break->end > $work->end ) {
				$error = new InvalidArgumentException( 'A break must fall inside the working day.' );
				throw $error;
			}
			$rows[] = $break;
		}
		return $rows;
	}

	/**
	 * Weekly rows from the Staff settings' default template and break.
	 *
	 * @return list<HoursRow>
	 */
	public static function default_hours(): array {
		$template = Settings::get( StaffSettings::DEFAULT_HOURS );
		$break    = Settings::get( StaffSettings::DEFAULT_BREAK );
		$days     = array();
		foreach ( is_array( $template ) ? $template : array() as $weekday => $span ) {
			if ( ! is_array( $span ) || 2 !== count( $span ) ) {
				continue;
			}
			$days[] = array(
				'weekday'     => (int) $weekday,
				'on'          => true,
				'start'       => (string) $span[0],
				'end'         => (string) $span[1],
				'break_start' => is_array( $break ) && 2 === count( $break ) ? (string) $break[0] : '',
				'break_end'   => is_array( $break ) && 2 === count( $break ) ? (string) $break[1] : '',
			);
		}
		try {
			return self::hours_from( $days );
		} catch ( InvalidArgumentException ) {
			return array();
		}
	}

	/**
	 * The staff list and the add form.
	 *
	 * @param StaffRepository $repository Repository.
	 */
	private static function render_list( StaffRepository $repository ): void {
		require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
		$all     = $repository->all();
		$reasons = Bookability::staff( $repository );
		$rows    = array();
		foreach ( $all as $staff ) {
			$rows[] = array(
				'name'     => $staff->display_name,
				'url'      => self::edit_url( $staff ),
				'level'    => self::level_label( $staff->level ),
				'services' => count( $staff->skills ),
				'bookable' => $staff->online_bookable,
				// Why clients find no times with them, or '' (ADR-084).
				'online'   => $reasons[ $staff->id ] ?? '',
				'status'   => StaffProfile::ACTIVE === $staff->status ? __( 'Active', 'logicweft-salon' ) : __( 'Inactive', 'logicweft-salon' ),
			);
		}
		$table = new StaffListTable( $rows, ListQuery::verified( StaffListTable::PLURAL, StaffListTable::SORTABLE ) );
		$table->prepare_items();
		echo '<h1>' . esc_html__( 'Staff', 'logicweft-salon' ) . '</h1>';
		// What still stands between a client and a booking, if anything (ADR-084).
		BookingChecks::render();
		echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
		$table->search_box( __( 'Search staff', 'logicweft-salon' ), 'logicweft-salon-staff' );
		$table->display();
		echo '</form>';

		$taken = array_filter( array_map( static fn ( StaffProfile $staff ): int => $staff->user_id, $all ) );
		$users = get_users(
			array(
				'exclude' => $taken,
				'orderby' => 'display_name',
				'number'  => 500,
			)
		);
		echo '<h2>' . esc_html__( 'Add staff', 'logicweft-salon' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		self::form_fields( 'add' );
		echo '<p><label for="logicweft_salon_user_id">' . esc_html__( 'User', 'logicweft-salon' ) . '</label> <select id="logicweft_salon_user_id" name="user_id">';
		echo '<option value="">' . esc_html__( 'Choose a user', 'logicweft-salon' ) . '</option>';
		foreach ( $users as $user ) {
			if ( $user instanceof WP_User ) {
				echo '<option value="' . esc_attr( (string) $user->ID ) . '">' . esc_html( $user->display_name . ' (' . $user->user_email . ')' ) . '</option>';
			}
		}
		echo '</select> ' . esc_html__( 'or', 'logicweft-salon' ) . ' <label class="screen-reader-text" for="logicweft_salon_add_name">' . esc_html__( 'Name', 'logicweft-salon' ) . '</label><input type="text" id="logicweft_salon_add_name" name="display_name" maxlength="191" placeholder="' . esc_attr__( 'Name, without a login', 'logicweft-salon' ) . '"> ';
		submit_button( __( 'Add staff member', 'logicweft-salon' ), 'primary', 'submit', false );
		echo '</p><p class="description">' . esc_html__( 'To let someone open the Operator App, add them as a WordPress user first (Users, Add New), then choose them here. Someone who does not use the app needs only a name. Everyone starts with the default working hours.', 'logicweft-salon' ) . '</p></form>';
	}

	/**
	 * The WordPress user this person opens the Operator App with: none, or one not on the staff yet.
	 *
	 * @param StaffRepository $repository Repository.
	 * @param StaffProfile    $staff      Staff.
	 */
	private static function login_row( StaffRepository $repository, StaffProfile $staff ): void {
		$taken = array_filter( array_map( static fn ( StaffProfile $other ): int => $other->id === $staff->id ? 0 : $other->user_id, $repository->all() ) );
		$users = get_users(
			array(
				'exclude' => $taken,
				'orderby' => 'display_name',
				'number'  => 500,
			)
		);
		echo '<tr><th scope="row"><label for="logicweft_salon_login">' . esc_html__( 'Operator App login', 'logicweft-salon' ) . '</label></th><td><select id="logicweft_salon_login" name="user_id">';
		echo '<option value="0"' . selected( $staff->user_id, 0, false ) . '>' . esc_html__( 'No login', 'logicweft-salon' ) . '</option>';
		foreach ( $users as $user ) {
			if ( $user instanceof WP_User ) {
				echo '<option value="' . esc_attr( (string) $user->ID ) . '"' . selected( $staff->user_id, $user->ID, false ) . '>' . esc_html( $user->display_name . ' (' . $user->user_email . ')' ) . '</option>';
			}
		}
		echo '</select><p class="description">' . esc_html__( 'The WordPress user this person signs in with. Add new users in Users, Add New.', 'logicweft-salon' ) . '</p></td></tr>';
	}

	/**
	 * One profile: details, skills matrix, weekly hours, then leave.
	 *
	 * @param StaffRepository $repository Repository.
	 * @param StaffProfile    $staff      Staff.
	 */
	private static function render_profile( StaffRepository $repository, StaffProfile $staff ): void {
		echo '<h1>' . esc_html( $staff->display_name ) . '</h1>';
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Back to staff', 'logicweft-salon' ) . '</a></p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		self::form_fields( 'save' );
		echo '<input type="hidden" name="staff_id" value="' . esc_attr( (string) $staff->id ) . '">';

		echo '<h2>' . esc_html__( 'Profile', 'logicweft-salon' ) . '</h2><table class="form-table" role="presentation"><tbody>';
		self::text_row( 'display_name', __( 'Name shown to clients', 'logicweft-salon' ), $staff->display_name );
		self::login_row( $repository, $staff );
		echo '<tr><th scope="row"><label for="logicweft_salon_level">' . esc_html__( 'Level', 'logicweft-salon' ) . '</label></th><td><select id="logicweft_salon_level" name="level">';
		foreach ( array_merge( array( '' ), StaffProfile::LEVELS ) as $level ) {
			echo '<option value="' . esc_attr( $level ) . '"' . selected( $staff->level, $level, false ) . '>' . esc_html( self::level_label( $level ) ) . '</option>';
		}
		echo '</select></td></tr>';
		echo '<tr><th scope="row"><label for="logicweft_salon_bio">' . esc_html__( 'Bio', 'logicweft-salon' ) . '</label></th><td><textarea id="logicweft_salon_bio" name="bio" rows="3" class="large-text">' . esc_textarea( $staff->bio ) . '</textarea></td></tr>';
		echo '<tr><th scope="row"><label for="logicweft_salon_photo_id">' . esc_html__( 'Photo', 'logicweft-salon' ) . '</label></th><td class="lws-photo">';
		if ( null !== $staff->photo_id ) {
			echo wp_get_attachment_image( $staff->photo_id, 'thumbnail' );
		}
		echo '<input type="hidden" id="logicweft_salon_photo_id" name="photo_id" value="' . esc_attr( (string) ( $staff->photo_id ?? 0 ) ) . '"> <button type="button" class="button lws-photo-pick">' . esc_html__( 'Choose photo', 'logicweft-salon' ) . '</button></td></tr>';
		self::text_row( 'languages', __( 'Languages', 'logicweft-salon' ), $staff->languages, __( 'Separate languages with commas.', 'logicweft-salon' ) );
		self::check_row( 'online_bookable', __( 'Bookable online', 'logicweft-salon' ), $staff->online_bookable, __( 'Clients can pick this person on the booking page.', 'logicweft-salon' ) );
		echo '<tr><th scope="row"><label for="logicweft_salon_lead_time">' . esc_html__( 'Lead time (minutes)', 'logicweft-salon' ) . '</label></th><td><input type="number" min="0" max="' . esc_attr( (string) ServiceProduct::MAX_LEAD_TIME ) . '" id="logicweft_salon_lead_time" name="lead_time" value="' . esc_attr( null === $staff->lead_time ? '' : (string) $staff->lead_time ) . '" placeholder="' . esc_attr( (string) Settings::get( Settings::BOOKING_LEAD_TIME ) ) . '"><p class="description">' . esc_html__( 'How much notice this person needs for an online booking. Leave empty to use the salon\'s lead time; a shorter one than a service\'s does not apply.', 'logicweft-salon' ) . '</p></td></tr>';
		self::check_row( 'show_on_website', __( 'Show on website', 'logicweft-salon' ), $staff->show_on_website, __( 'Show this person in staff grids.', 'logicweft-salon' ) );
		self::check_row( 'active', __( 'Active', 'logicweft-salon' ), StaffProfile::ACTIVE === $staff->status, __( 'Inactive staff keep their history but cannot be booked.', 'logicweft-salon' ) );
		echo '<tr><th scope="row"><label for="logicweft_salon_sort_order">' . esc_html__( 'Sort order', 'logicweft-salon' ) . '</label></th><td><input type="number" min="0" max="9999" id="logicweft_salon_sort_order" name="sort_order" value="' . esc_attr( (string) $staff->sort_order ) . '"></td></tr>';
		echo '</tbody></table>';

		self::render_skills( $staff );
		self::render_hours( $repository, $staff );
		submit_button( __( 'Save staff member', 'logicweft-salon' ) );
		echo '</form>';

		self::render_leave( $repository, $staff );
	}

	/**
	 * The skills matrix: every service, whether this person does it, and their overrides.
	 *
	 * @param StaffProfile $staff Staff.
	 */
	private static function render_skills( StaffProfile $staff ): void {
		$services = wc_get_products(
			array(
				'type'    => ProductTypes::SERVICE,
				'status'  => array( 'publish', 'private', 'draft' ),
				'limit'   => 500,
				'orderby' => 'title',
				'order'   => 'ASC',
			)
		);
		echo '<h2>' . esc_html__( 'Skills', 'logicweft-salon' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Tick the services this person does. Leave an override empty to use the service\'s own duration and price.', 'logicweft-salon' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Does it', 'logicweft-salon' ) . '</th><th scope="col">' . esc_html__( 'Service', 'logicweft-salon' ) . '</th><th scope="col">' . esc_html__( 'Duration (minutes)', 'logicweft-salon' ) . '</th><th scope="col">' . esc_html__( 'Price', 'logicweft-salon' ) . '</th></tr></thead><tbody>';
		if ( ! is_array( $services ) || array() === $services ) {
			echo '<tr><td colspan="4">' . esc_html__( 'No services yet. Add products of the Service type first.', 'logicweft-salon' ) . '</td></tr>';
			$services = array();
		}
		$i = 0;
		foreach ( $services as $service ) {
			if ( ! $service instanceof WC_Product ) {
				continue;
			}
			$skill = $staff->skill( $service->get_id() );
			$name  = 'skills[' . $i . ']';
			$id    = 'logicweft_salon_skill_' . $service->get_id();
			echo '<tr><td><input type="hidden" name="' . esc_attr( $name . '[service_id]' ) . '" value="' . esc_attr( (string) $service->get_id() ) . '">';
			echo '<input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name . '[on]' ) . '" value="1"' . checked( null !== $skill, true, false ) . '></td>';
			echo '<td><label for="' . esc_attr( $id ) . '">' . esc_html( $service->get_name() ) . '</label></td>';
			echo '<td><input type="number" min="1" max="' . esc_attr( (string) Minutes::MAX ) . '" name="' . esc_attr( $name . '[duration]' ) . '" value="' . esc_attr( null === $skill || null === $skill->duration ? '' : (string) $skill->duration ) . '" aria-label="' . esc_attr__( 'Duration override', 'logicweft-salon' ) . '"></td>';
			echo '<td><input type="text" inputmode="decimal" class="wc_input_price" name="' . esc_attr( $name . '[price]' ) . '" value="' . esc_attr( null === $skill || null === $skill->price ? '' : $skill->price ) . '" placeholder="' . esc_attr( $service->get_regular_price() ) . '" aria-label="' . esc_attr__( 'Price override', 'logicweft-salon' ) . '"></td></tr>';
			++$i;
		}
		echo '</tbody></table>';
	}

	/**
	 * The weekly hours grid: per weekday, working or not, the hours and one break.
	 *
	 * @param StaffRepository $repository Repository.
	 * @param StaffProfile    $staff      Staff.
	 */
	private static function render_hours( StaffRepository $repository, StaffProfile $staff ): void {
		$work   = array();
		$breaks = array();
		foreach ( $repository->hours( $staff->id ) as $row ) {
			if ( HoursRow::WORK === $row->kind ) {
				$work[ (int) $row->weekday ] ??= $row;
			} else {
				$breaks[ (int) $row->weekday ] ??= $row;
			}
		}
		echo '<h2>' . esc_html__( 'Weekly hours', 'logicweft-salon' ) . '</h2>';
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Day', 'logicweft-salon' ) . '</th><th scope="col">' . esc_html__( 'Working', 'logicweft-salon' ) . '</th><th scope="col">' . esc_html__( 'Starts', 'logicweft-salon' ) . '</th><th scope="col">' . esc_html__( 'Ends', 'logicweft-salon' ) . '</th><th scope="col">' . esc_html__( 'Break starts', 'logicweft-salon' ) . '</th><th scope="col">' . esc_html__( 'Break ends', 'logicweft-salon' ) . '</th></tr></thead><tbody>';
		global $wp_locale;
		for ( $weekday = 1; $weekday <= 7; $weekday++ ) {
			$name  = 'hours[' . ( $weekday - 1 ) . ']';
			$row   = $work[ $weekday ] ?? null;
			$break = $breaks[ $weekday ] ?? null;
			$label = $wp_locale->get_weekday( $weekday % 7 );
			echo '<tr><th scope="row">' . esc_html( $label ) . '<input type="hidden" name="' . esc_attr( $name . '[weekday]' ) . '" value="' . esc_attr( (string) $weekday ) . '"></th>';
			echo '<td><input type="checkbox" name="' . esc_attr( $name . '[on]' ) . '" value="1"' . checked( null !== $row, true, false ) . ' aria-label="' . esc_attr( sprintf( /* translators: %s: weekday name. */ __( 'Works on %s', 'logicweft-salon' ), $label ) ) . '"></td>';
			foreach ( array(
				'start'       => null === $row ? '' : HoursRow::clock( $row->start ),
				'end'         => null === $row ? '' : HoursRow::clock( $row->end ),
				'break_start' => null === $break ? '' : HoursRow::clock( $break->start ),
				'break_end'   => null === $break ? '' : HoursRow::clock( $break->end ),
			) as $field => $value ) {
				echo '<td><input type="time" step="300" name="' . esc_attr( $name . '[' . $field . ']' ) . '" value="' . esc_attr( '24:00' === $value ? '23:59' : $value ) . '"></td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Leave and blocked time: the list with approve, reject and delete, and the add form.
	 *
	 * @param StaffRepository $repository Repository.
	 * @param StaffProfile    $staff      Staff.
	 */
	private static function render_leave( StaffRepository $repository, StaffProfile $staff ): void {
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		echo '<h2>' . esc_html__( 'Leave and blocked time', 'logicweft-salon' ) . '</h2>';
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'From', 'logicweft-salon' ) . '</th><th scope="col">' . esc_html__( 'To', 'logicweft-salon' ) . '</th><th scope="col">' . esc_html__( 'Type', 'logicweft-salon' ) . '</th><th scope="col">' . esc_html__( 'Reason', 'logicweft-salon' ) . '</th><th scope="col">' . esc_html__( 'Status', 'logicweft-salon' ) . '</th><th scope="col">' . esc_html__( 'Actions', 'logicweft-salon' ) . '</th></tr></thead><tbody>';
		$leave = $repository->leave( $staff->id );
		if ( array() === $leave ) {
			echo '<tr><td colspan="6">' . esc_html__( 'No leave recorded.', 'logicweft-salon' ) . '</td></tr>';
		}
		$statuses = array(
			LeaveRow::REQUESTED => __( 'Requested', 'logicweft-salon' ),
			LeaveRow::APPROVED  => __( 'Approved', 'logicweft-salon' ),
			LeaveRow::REJECTED  => __( 'Rejected', 'logicweft-salon' ),
		);
		$zone     = LocationRepository::primary()->zone( wp_timezone() );
		foreach ( $leave as $entry ) {
			$row = $entry['row'];
			echo '<tr><td>' . esc_html( wp_date( $format, $row->interval->start, $zone ) ) . '</td><td>' . esc_html( wp_date( $format, $row->interval->end, $zone ) ) . '</td>';
			echo '<td>' . esc_html( LeaveRow::BLOCKED === $row->kind ? __( 'Blocked time', 'logicweft-salon' ) : __( 'Leave', 'logicweft-salon' ) ) . '</td><td>' . esc_html( $entry['reason'] ) . '</td>';
			echo '<td>' . esc_html( $statuses[ $row->status ] ?? $row->status ) . '</td><td>';
			if ( LeaveRow::REQUESTED === $row->status ) {
				self::leave_button( $staff, $entry['id'], 'leave_status', LeaveRow::APPROVED, __( 'Approve', 'logicweft-salon' ) );
				self::leave_button( $staff, $entry['id'], 'leave_status', LeaveRow::REJECTED, __( 'Reject', 'logicweft-salon' ) );
			}
			self::leave_button( $staff, $entry['id'], 'leave_delete', '', __( 'Delete', 'logicweft-salon' ) );
			echo '</td></tr>';
		}
		echo '</tbody></table>';

		echo '<h3>' . esc_html__( 'Add leave', 'logicweft-salon' ) . '</h3>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		self::form_fields( 'leave_add' );
		echo '<input type="hidden" name="staff_id" value="' . esc_attr( (string) $staff->id ) . '"><table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="logicweft_salon_leave_start">' . esc_html__( 'From', 'logicweft-salon' ) . '</label></th><td><input type="datetime-local" id="logicweft_salon_leave_start" name="start" required></td></tr>';
		echo '<tr><th scope="row"><label for="logicweft_salon_leave_end">' . esc_html__( 'To', 'logicweft-salon' ) . '</label></th><td><input type="datetime-local" id="logicweft_salon_leave_end" name="end" required></td></tr>';
		echo '<tr><th scope="row"><label for="logicweft_salon_leave_kind">' . esc_html__( 'Type', 'logicweft-salon' ) . '</label></th><td><select id="logicweft_salon_leave_kind" name="kind"><option value="leave">' . esc_html__( 'Leave', 'logicweft-salon' ) . '</option><option value="blocked">' . esc_html__( 'Blocked time', 'logicweft-salon' ) . '</option></select></td></tr>';
		self::text_row( 'reason', __( 'Reason', 'logicweft-salon' ), '' );
		echo '</tbody></table>';
		submit_button( __( 'Add leave', 'logicweft-salon' ), 'secondary' );
		echo '</form>';
	}

	/**
	 * A one-button form for a leave row.
	 *
	 * @param StaffProfile $staff  Staff.
	 * @param int          $id     Leave id.
	 * @param string       $action `leave_status` or `leave_delete`.
	 * @param string       $status Status to set, for leave_status.
	 * @param string       $label  Button text.
	 */
	private static function leave_button( StaffProfile $staff, int $id, string $action, string $status, string $label ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="lws-inline">';
		self::form_fields( $action );
		echo '<input type="hidden" name="staff_id" value="' . esc_attr( (string) $staff->id ) . '"><input type="hidden" name="leave_id" value="' . esc_attr( (string) $id ) . '">';
		if ( '' !== $status ) {
			echo '<input type="hidden" name="status" value="' . esc_attr( $status ) . '">';
		}
		echo '<button type="submit" class="button button-small">' . esc_html( $label ) . '</button></form> ';
	}

	/**
	 * The action and nonce fields of a form.
	 *
	 * @param string $action One of ACTIONS.
	 */
	private static function form_fields( string $action ): void {
		echo '<input type="hidden" name="action" value="' . esc_attr( 'logicweft_salon_staff_' . $action ) . '">';
		wp_nonce_field( 'logicweft_salon_staff_' . $action );
	}

	/**
	 * A text field row.
	 *
	 * @param string $name        Field name.
	 * @param string $label       Label.
	 * @param string $value       Value.
	 * @param string $description Help line.
	 */
	private static function text_row( string $name, string $label, string $value, string $description = '' ): void {
		echo '<tr><th scope="row"><label for="' . esc_attr( 'logicweft_salon_' . $name ) . '">' . esc_html( $label ) . '</label></th><td><input type="text" class="regular-text" id="' . esc_attr( 'logicweft_salon_' . $name ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		if ( '' !== $description ) {
			echo '<p class="description">' . esc_html( $description ) . '</p>';
		}
		echo '</td></tr>';
	}

	/**
	 * A checkbox row.
	 *
	 * @param string $name        Field name.
	 * @param string $label       Label.
	 * @param bool   $checked     Ticked.
	 * @param string $description Help line.
	 */
	private static function check_row( string $name, string $label, bool $checked, string $description ): void {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><label><input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . checked( $checked, true, false ) . '> ' . esc_html( $description ) . '</label></td></tr>';
	}

	/**
	 * A level's label.
	 *
	 * @param string $level Level key.
	 */
	private static function level_label( string $level ): string {
		return match ( $level ) {
			'junior'   => __( 'Junior', 'logicweft-salon' ),
			'senior'   => __( 'Senior', 'logicweft-salon' ),
			'director' => __( 'Director', 'logicweft-salon' ),
			default    => __( 'No level', 'logicweft-salon' ),
		};
	}

	/**
	 * The nonced link to a profile.
	 *
	 * @param StaffProfile $staff Staff.
	 */
	private static function edit_url( StaffProfile $staff ): string {
		return wp_nonce_url( add_query_arg( 'staff', $staff->id, admin_url( 'admin.php?page=' . self::SLUG ) ), self::VIEW_NONCE );
	}

	/**
	 * Checks the capability and nonce of a form, then returns its sanitized fields.
	 *
	 * @param string $action One of ACTIONS.
	 * @return array<string, mixed>
	 */
	private static function read( string $action ): array {
		if ( ! current_user_can( Role::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'You are not allowed to manage staff.', 'logicweft-salon' ), 403 );
		}
		check_admin_referer( 'logicweft_salon_staff_' . $action );
		// Each field of the form on its own, sanitized as text; the schema then validates it.
		$raw = array();
		foreach ( array_keys( self::schemas()[ $action ] ) as $key ) {
			if ( isset( $_POST[ $key ] ) ) {
				$raw[ $key ] = is_array( $_POST[ $key ] ) ? map_deep( wp_unslash( $_POST[ $key ] ), 'sanitize_textarea_field' ) : sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) );
			}
		}
		$input = Input::fields( $raw, self::schemas()[ $action ] );
		return is_array( $input->value ) ? $input->value : array();
	}

	/**
	 * A "Y-m-dTH:i" field in location time as Unix seconds, or null; a wall-clock time a DST change skips is refused.
	 *
	 * @param mixed $value Sanitized field.
	 */
	private static function instant( mixed $value ): ?int {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $value ) ) {
			return null;
		}
		$time = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i', $value, LocationRepository::primary()->zone( wp_timezone() ) );
		return false === $time || $time->format( 'Y-m-d\TH:i' ) !== $value ? null : $time->getTimestamp();
	}

	/**
	 * Stores the notice for the next page view and redirects back; exits.
	 *
	 * @param StaffProfile|null $staff   Profile to return to, or null for the list.
	 * @param string            $type    `success` or `error`.
	 * @param string            $message Message.
	 * @return never
	 */
	private static function done( ?StaffProfile $staff, string $type, string $message ): never {
		set_transient(
			self::NOTICE . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			60
		);
		/**
		 * Fires before the staff screen redirects with its result (tests stop here instead of redirecting).
		 *
		 * @since 1.0.0
		 *
		 * @param string $type    `success` or `error`.
		 * @param string $message Message.
		 */
		do_action( 'logicweft_salon/admin/staff_done', $type, $message );
		wp_safe_redirect( null === $staff ? ListQuery::url( self::SLUG, StaffListTable::PLURAL ) : self::edit_url( $staff ) );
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
