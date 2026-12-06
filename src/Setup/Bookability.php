<?php
/**
 * Whether a client can book online, and what is in the way.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Setup;

use LogicWeft\Salon\Admin\LocationPage;
use LogicWeft\Salon\Admin\ServicesScreen;
use LogicWeft\Salon\Admin\SetupPage;
use LogicWeft\Salon\Admin\StaffScreen;
use LogicWeft\Salon\Booking\Payment;
use LogicWeft\Salon\Booking\ServiceMenu;
use LogicWeft\Salon\Booking\SlotFinder;
use LogicWeft\Salon\Products\ProductTypes;
use LogicWeft\Salon\Products\ServiceProduct;
use LogicWeft\Salon\Setup\Steps\BookingPageStep;
use LogicWeft\Salon\Staff\StaffProfile;
use LogicWeft\Salon\Staff\StaffRepository;

/**
 * The first-run checks (ADR-084): a client can book when the site has at least one priced service that is bookable
 * online, one bookable stylist who does it and has working hours, and a free time in the next 14 days; the front desk
 * sees the booking when the site has pretty permalinks (the Operator App's address is a rewrite rule). Each thing in the way is one plain sentence with a link to the screen that fixes it. Nothing here changes
 * what can be booked: it reads what the service menu and the slot search read, and says why they come back empty.
 */
final class Bookability {

	/**
	 * Bookable online.
	 */
	public const OK = '';

	/**
	 * The owner switched online booking off, or the person is inactive: a choice, never flagged.
	 */
	public const OFF = 'off';

	/**
	 * Service reasons.
	 */
	public const NOT_PUBLISHED = 'not_published';
	public const HIDDEN        = 'hidden';
	public const NO_PRICE      = 'no_price';
	public const NO_STAFF      = 'no_staff';

	/**
	 * Staff reasons.
	 */
	public const NO_SKILLS = 'no_skills';
	public const NO_HOURS  = 'no_hours';

	/**
	 * How far ahead a free time is looked for.
	 */
	public const DAYS = 14;

	/**
	 * Services whose times are searched: the first few a client could book are enough to say "there is a time".
	 */
	private const SEARCHED = 3;

	/**
	 * Why a service cannot be booked online; OK when it can.
	 *
	 * @param bool $published Whether the product is published.
	 * @param bool $bookable  Whether "Bookable online" is on.
	 * @param bool $visible   Whether the catalog visibility is not "hidden".
	 * @param bool $priced    Whether it, or one of its variants, has a price.
	 * @param int  $staff     Active, online-bookable staff who do it.
	 */
	public static function service_reason( bool $published, bool $bookable, bool $visible, bool $priced, int $staff ): string {
		return match ( true ) {
			! $bookable  => self::OFF,
			! $published => self::NOT_PUBLISHED,
			! $visible   => self::HIDDEN,
			! $priced    => self::NO_PRICE,
			$staff < 1   => self::NO_STAFF,
			default      => self::OK,
		};
	}

	/**
	 * Why a staff member cannot be booked online; OK when they can.
	 *
	 * @param bool $active   Whether the profile is active.
	 * @param bool $bookable Whether "Bookable online" is on.
	 * @param int  $skills   Services ticked for them.
	 * @param bool $hours    Whether they have weekly working hours.
	 */
	public static function staff_reason( bool $active, bool $bookable, int $skills, bool $hours ): string {
		return match ( true ) {
			! $active || ! $bookable => self::OFF,
			$skills < 1              => self::NO_SKILLS,
			! $hours                 => self::NO_HOURS,
			default                  => self::OK,
		};
	}

	/**
	 * The flag a list shows for a reason, or '' when there is nothing to flag.
	 *
	 * @param string $reason One of the reasons.
	 */
	public static function label( string $reason ): string {
		return match ( $reason ) {
			self::NOT_PUBLISHED => __( 'Not shown online: not published', 'logicweft-salon' ),
			self::HIDDEN        => __( 'Not shown online: hidden in the catalog', 'logicweft-salon' ),
			self::NO_PRICE      => __( 'Not shown online: no price', 'logicweft-salon' ),
			self::NO_STAFF      => __( 'Not bookable online: nobody on the staff does it', 'logicweft-salon' ),
			self::NO_SKILLS     => __( 'Not bookable online: no services ticked', 'logicweft-salon' ),
			self::NO_HOURS      => __( 'Not bookable online: no working hours', 'logicweft-salon' ),
			default             => '',
		};
	}

	/**
	 * The words of the link that fixes a reason, or ''.
	 *
	 * @param string $reason One of the reasons.
	 */
	public static function fix( string $reason ): string {
		return match ( $reason ) {
			self::NOT_PUBLISHED => __( 'Publish it', 'logicweft-salon' ),
			self::HIDDEN        => __( 'Change its visibility', 'logicweft-salon' ),
			self::NO_PRICE      => __( 'Add a price', 'logicweft-salon' ),
			self::NO_STAFF      => __( 'Choose who does it', 'logicweft-salon' ),
			self::NO_SKILLS     => __( 'Tick their services', 'logicweft-salon' ),
			self::NO_HOURS      => __( 'Set their hours', 'logicweft-salon' ),
			default             => '',
		};
	}

	/**
	 * Every staff member's reason.
	 *
	 * @param StaffRepository|null $repository Repository.
	 * @return array<int, string> Staff id => reason.
	 */
	public static function staff( ?StaffRepository $repository = null ): array {
		$repository ??= new StaffRepository();
		$reasons      = array();
		foreach ( $repository->all() as $profile ) {
			$open                    = StaffProfile::ACTIVE === $profile->status && $profile->online_bookable;
			$reasons[ $profile->id ] = self::staff_reason(
				StaffProfile::ACTIVE === $profile->status,
				$profile->online_bookable,
				count( $profile->skills ),
				// Hours are read only where they decide the answer.
				! $open || array() === $profile->skills || array() !== $repository->hours( $profile->id )
			);
		}
		return $reasons;
	}

	/**
	 * Every service's reason.
	 *
	 * @param StaffRepository|null $repository Repository.
	 * @return array<int, string> Product id => reason.
	 */
	public static function services( ?StaffRepository $repository = null ): array {
		$doers    = self::doers( $repository ?? new StaffRepository() );
		$products = wc_get_products(
			array(
				'type'   => ProductTypes::SERVICE,
				'status' => array( 'publish', 'draft', 'pending', 'private' ),
				'limit'  => -1,
			)
		);
		$reasons  = array();
		foreach ( is_array( $products ) ? $products : array() as $product ) {
			if ( $product instanceof ServiceProduct ) {
				$reasons[ $product->get_id() ] = self::of_service( $product, $doers[ $product->get_id() ] ?? 0 );
			}
		}
		return $reasons;
	}

	/**
	 * How many active, online-bookable staff do each service.
	 *
	 * @param StaffRepository $repository Repository.
	 * @return array<int, int> Product id => staff.
	 */
	public static function doers( StaffRepository $repository ): array {
		$doers = array();
		foreach ( $repository->all( true ) as $profile ) {
			if ( ! $profile->online_bookable ) {
				continue;
			}
			foreach ( $profile->skills as $skill ) {
				$doers[ $skill->service_id ] = ( $doers[ $skill->service_id ] ?? 0 ) + 1;
			}
		}
		return $doers;
	}

	/**
	 * One service's reason.
	 *
	 * @param ServiceProduct $product Service.
	 * @param int            $staff   Active, online-bookable staff who do it.
	 */
	public static function of_service( ServiceProduct $product, int $staff ): string {
		return self::service_reason(
			'publish' === $product->get_status(),
			$product->get_online_bookable(),
			'hidden' !== $product->get_catalog_visibility(),
			ServiceMenu::priced( $product ),
			$staff
		);
	}

	/**
	 * What is wrong with the services and the staff, from their reasons alone: `service` is '' or `none`, `no_price`
	 * or `not_shown`; `staff` is '' or `none`, `off`, `no_skills` or `no_hours`; `candidates` are the services a
	 * client could book, whose times are worth searching. The staff are judged against the services the booking
	 * page lists, so nothing is said about skills while there is nothing to tick.
	 *
	 * @param array<int, string> $services Product id => reason.
	 * @param array<int, string> $staff    Staff id => reason.
	 * @param array<int, int[]>  $skills   Staff id => the services they do.
	 * @return array{service: string, staff: string, candidates: int[]}
	 */
	public static function diagnose( array $services, array $staff, array $skills ): array {
		$shown    = array_keys( array_intersect( $services, array( self::OK, self::NO_STAFF ) ) );
		$bookable = array_keys( $services, self::OK, true );
		$service  = match ( true ) {
			array() === $services                      => 'none',
			array() !== $shown                         => '',
			in_array( self::NO_PRICE, $services, true ) => 'no_price',
			default                                    => 'not_shown',
		};

		$candidates = array();
		foreach ( array_keys( $staff, self::OK, true ) as $id ) {
			foreach ( array_intersect( $skills[ $id ] ?? array(), $bookable ) as $service_id ) {
				$candidates[ $service_id ] = true;
			}
		}
		$person = match ( true ) {
			array() === $staff                                  => 'none',
			array() === array_diff( $staff, array( self::OFF ) ) => 'off',
			array() === $shown                                  => '',
			array() === $bookable                               => 'no_skills',
			array() === $candidates                             => 'no_hours',
			default                                             => '',
		};
		return array(
			'service'    => $service,
			'staff'      => $person,
			'candidates' => '' === $service && '' === $person ? array_keys( $candidates ) : array(),
		);
	}

	/**
	 * What stands between a client and a booking, most basic first; empty when a client can book.
	 *
	 * @param int|null $now Current instant, for tests.
	 * @return array<int, array{id: string, text: string, url: string, link: string}>
	 */
	public static function problems( ?int $now = null ): array {
		$problems = array();
		if ( '' === (string) get_option( 'permalink_structure', '' ) ) {
			$problems[] = self::problem( 'permalinks', self::permalinks_text(), admin_url( 'options-permalink.php' ), __( 'Open Settings, Permalinks', 'logicweft-salon' ) );
		}

		$repository = new StaffRepository();
		$skills     = array();
		foreach ( $repository->all() as $profile ) {
			$skills[ $profile->id ] = array_map( static fn( $skill ): int => $skill->service_id, $profile->skills );
		}
		$found      = self::diagnose( self::services( $repository ), self::staff( $repository ), $skills );
		$services   = admin_url( 'admin.php?page=' . ServicesScreen::SLUG );
		$staff      = admin_url( 'admin.php?page=' . StaffScreen::SLUG );
		$problems[] = match ( $found['service'] ) {
			'none'      => self::problem( 'services', __( 'You have no services yet. Add the services clients can book.', 'logicweft-salon' ), SetupPage::url( 'services' ), __( 'Add services', 'logicweft-salon' ) ),
			'no_price'  => self::problem( 'services', __( 'None of your services is shown on the booking page: a service without a price is left out. Add a price to each service clients can book.', 'logicweft-salon' ), $services, __( 'Open Services', 'logicweft-salon' ) ),
			'not_shown' => self::problem( 'services', __( 'None of your services is shown on the booking page. A service must be published, have a price and have "Bookable online" on.', 'logicweft-salon' ), $services, __( 'Open Services', 'logicweft-salon' ) ),
			default     => null,
		};
		$problems[] = match ( $found['staff'] ) {
			'none'      => self::problem( 'staff', __( 'You have no staff yet. Add at least one person clients can book, even if it is only you.', 'logicweft-salon' ), SetupPage::url( 'staff' ), __( 'Add staff', 'logicweft-salon' ) ),
			'off'       => self::problem( 'staff', __( 'Nobody on the staff can be booked online. Open a staff member and tick "Bookable online" and "Active".', 'logicweft-salon' ), $staff, __( 'Open Staff', 'logicweft-salon' ) ),
			'no_skills' => self::problem( 'staff', __( 'Nobody on the staff does the services on your booking page, so clients find no times. Open each staff member and tick the services they do.', 'logicweft-salon' ), $staff, __( 'Open Staff', 'logicweft-salon' ) ),
			'no_hours'  => self::problem( 'staff', __( 'The staff who do your services have no working hours, so clients find no times. Open each staff member and set their hours.', 'logicweft-salon' ), $staff, __( 'Open Staff', 'logicweft-salon' ) ),
			default     => null,
		};
		if ( array() !== $found['candidates'] && ! self::has_free_time( $found['candidates'], $now ) ) {
			$problems[] = self::problem(
				'times',
				sprintf(
					/* translators: %d: number of days. */
					_n( 'Clients find no free time in the next %d day. Check your opening hours, closures, staff hours and leave, and the lead time.', 'Clients find no free time in the next %d days. Check your opening hours, closures, staff hours and leave, and the lead time.', self::DAYS, 'logicweft-salon' ),
					self::DAYS
				),
				admin_url( 'admin.php?page=' . LocationPage::SLUG ),
				__( 'Check the opening hours', 'logicweft-salon' )
			);
		}

		if ( Setup::complete() ) {
			$page = BookingPageStep::page();
			if ( null === $page || 'publish' !== $page->post_status ) {
				$problems[] = self::problem( 'booking_page', __( 'Your booking page is not published, so clients cannot open it.', 'logicweft-salon' ), SetupPage::url( Setup::FINAL_STEP ), __( 'Publish the booking page', 'logicweft-salon' ) );
			}
		}
		$problems[] = self::coming_soon();
		return array_values( array_filter( $problems ) );
	}

	/**
	 * WooCommerce's "Coming soon" mode, when it is in a client's way; shared by the checks and the wizard's first
	 * screen, so both say the same. For the whole site, clients cannot see the booking page. For store pages only, the
	 * booking page still works but checkout, where a client who prepays lands, shows the placeholder: that counts only
	 * while online payment is offered.
	 *
	 * @return array{id: string, text: string, url: string, link: string}|null
	 */
	public static function coming_soon(): ?array {
		if ( 'yes' !== get_option( 'woocommerce_coming_soon', 'no' ) ) {
			return null;
		}
		if ( 'yes' !== get_option( 'woocommerce_store_pages_only', 'no' ) ) {
			$text = __( 'WooCommerce shows a "Coming soon" page to visitors, so clients cannot see your booking page. Set your site to Live when you are ready.', 'logicweft-salon' );
		} elseif ( in_array( Payment::ONLINE, Payment::methods(), true ) ) {
			$text = __( 'WooCommerce shows a "Coming soon" page on its store pages, checkout included, so clients who pay online when they book see it instead of the payment page. Set your site to Live when you are ready.', 'logicweft-salon' );
		} else {
			return null;
		}
		return self::problem( 'coming_soon', $text, admin_url( 'admin.php?page=wc-settings&tab=site-visibility' ), __( 'Open Site visibility', 'logicweft-salon' ) );
	}

	/**
	 * The plain-permalinks sentence, shared by the checks, the wizard's first screen and the Front desk menu item.
	 * The booking widget calls the REST API through `?rest_route=` and works either way; the Operator App's address
	 * is a rewrite rule, so it does not.
	 */
	public static function permalinks_text(): string {
		return __( 'Your site uses plain permalinks, so the Operator App, where your front desk sees bookings, cannot open. Choose any other permalink setting and save.', 'logicweft-salon' );
	}

	/**
	 * Whether the slot search finds a time for one of the services in the next DAYS days. A salon that paused online
	 * booking for today in the Operator App is not told it has no times.
	 *
	 * @param int[]    $candidates Services a client could book.
	 * @param int|null $now        Current instant, for tests.
	 */
	public static function has_free_time( array $candidates, ?int $now = null ): bool {
		$finder = new SlotFinder();
		foreach ( array_slice( $candidates, 0, self::SEARCHED ) as $service ) {
			$found = $finder->find(
				array(
					array(
						'service' => $service,
						'variant' => 0,
						'addons'  => array(),
					),
				),
				0,
				'',
				self::DAYS,
				$now
			);
			if ( null !== $found && ( true === $found['paused'] || null !== $found['next'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * One problem.
	 *
	 * @param string $id   What it is about.
	 * @param string $text One plain sentence or two.
	 * @param string $url  The screen that fixes it.
	 * @param string $link The link's words.
	 * @return array{id: string, text: string, url: string, link: string}
	 */
	private static function problem( string $id, string $text, string $url, string $link ): array {
		return array(
			'id'   => $id,
			'text' => $text,
			'url'  => $url,
			'link' => $link,
		);
	}
}
