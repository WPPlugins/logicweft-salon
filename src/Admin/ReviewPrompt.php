<?php
/**
 * A one-time request for a WordPress.org review, after real use (ADR-083).
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Admin;

use LogicWeft\Salon\Appointments\AppointmentRepository;
use LogicWeft\Salon\Setup\Setup;
use LogicWeft\Salon\Vendor\WcOpsCore\Input\Input;

/**
 * Asks once for a review, after 10 handled appointments and 14 days, on LogicWeft Salon's own screens only, as
 * Plattivo does (its ADR-118). One answer per site: "Leave a review" and "Don't ask again" end it, "Maybe later"
 * waits 30 days. A plain notice with links to admin-post.php, so it needs no script. ADR-084 made it reachable: an
 * appointment counts once its end time has passed (unless it was cancelled or missed), and the 14 days start at
 * activation.
 */
final class ReviewPrompt {

	public const OPTION     = 'logicweft_salon_review_prompt';
	public const FIRST_SEEN = 'logicweft_salon_first_seen';
	public const COUNT      = 'logicweft_salon_review_count';
	public const ACTION     = 'logicweft_salon_review_prompt';
	public const CAPABILITY = 'manage_woocommerce';
	public const REVIEW_URL = 'https://wordpress.org/support/plugin/logicweft-salon/reviews/#new-post';

	public const MIN_COMPLETED = 10;
	public const MIN_DAYS      = 14;
	public const LATER_DAYS    = 30;

	/**
	 * Seconds in a day; the pure rules run without WordPress loaded.
	 */
	private const DAY = 86400;

	/**
	 * Counting stops at the first: the notice only rounds down to these steps.
	 */
	private const STEPS = array( 500, 250, 100, 50, 25, 10 );

	/**
	 * Hooks the notice and the answer handler.
	 */
	public static function register(): void {
		add_action( 'admin_notices', array( self::class, 'render' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
	}

	/**
	 * Whether to ask now.
	 *
	 * @param array<string, mixed> $state      The stored answer (`state`, `until`), or empty.
	 * @param int                  $first_seen When LogicWeft Salon first ran here (Unix time).
	 * @param int                  $now        Unix time.
	 * @param int                  $completed  Completed appointments.
	 */
	public static function due( array $state, int $first_seen, int $now, int $completed ): bool {
		$answer = (string) ( $state['state'] ?? 'pending' );
		if ( 'done' === $answer || 'dismissed' === $answer ) {
			return false;
		}
		if ( 'snoozed' === $answer && (int) ( $state['until'] ?? 0 ) > $now ) {
			return false;
		}
		return $now - $first_seen >= self::MIN_DAYS * self::DAY && $completed >= self::MIN_COMPLETED;
	}

	/**
	 * The count the notice shows: the completed appointments rounded down to 10, 25, 50, 100, 250 or 500.
	 *
	 * @param int $completed Completed appointments.
	 */
	public static function milestone( int $completed ): int {
		foreach ( self::STEPS as $step ) {
			if ( $completed >= $step ) {
				return $step;
			}
		}
		return 0;
	}

	/**
	 * What an answer stores.
	 *
	 * @param string $answer `review`, `later` or `never`.
	 * @param int    $now    Unix time.
	 * @return array{state: string, until: int|null}|null Null for an unknown answer.
	 */
	public static function answer( string $answer, int $now ): ?array {
		return match ( $answer ) {
			'review' => array(
				'state' => 'done',
				'until' => null,
			),
			'later'  => array(
				'state' => 'snoozed',
				'until' => $now + self::LATER_DAYS * self::DAY,
			),
			'never'  => array(
				'state' => 'dismissed',
				'until' => null,
			),
			default  => null,
		};
	}

	/**
	 * Prints the notice on LogicWeft Salon's own screens, when it is due.
	 */
	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) || ! function_exists( 'get_admin_page_parent' ) || Menu::SLUG !== get_admin_page_parent() ) {
			return;
		}
		// Never on a site with the demo loaded, such as the public demo, whose visitors sign in as its owner: before
		// anything is stored or counted.
		if ( Setup::demo()->loaded() ) {
			return;
		}
		$now        = time();
		$state      = get_option( self::OPTION, array() );
		$state      = is_array( $state ) ? $state : array();
		$first_seen = self::first_seen( $now );
		// The answer and the 14 days first, so the appointments are counted only when they could matter.
		if ( ! self::due( $state, $first_seen, $now, PHP_INT_MAX ) ) {
			return;
		}
		$completed = self::completed();
		if ( ! self::due( $state, $first_seen, $now, $completed ) ) {
			return;
		}

		$count = self::milestone( $completed );
		$link  = static fn( string $answer ): string => wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::ACTION,
					'answer' => $answer,
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION
		);
		wp_admin_notice(
			'<p><strong>' . esc_html(
				sprintf(
					/* translators: %d: number of completed appointments, rounded down (10, 25, 50, 100, 250 or 500). */
					_n( 'LogicWeft Salon has handled %d appointment for your salon.', 'LogicWeft Salon has handled %d appointments for your salon.', $count, 'logicweft-salon' ),
					$count
				)
			) . '</strong> ' . esc_html__( 'If it\'s working for you, a review on WordPress.org helps other salons find it. It takes a minute.', 'logicweft-salon' ) . '</p>'
			. '<p><a class="button button-primary" href="' . esc_url( $link( 'review' ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Leave a review', 'logicweft-salon' ) . '</a> '
			. '<a class="button" href="' . esc_url( $link( 'later' ) ) . '">' . esc_html__( 'Maybe later', 'logicweft-salon' ) . '</a> '
			. '<a href="' . esc_url( $link( 'never' ) ) . '">' . esc_html__( 'Don\'t ask again', 'logicweft-salon' ) . '</a></p>',
			array(
				'type'           => 'info',
				'dismissible'    => false,
				'id'             => 'logicweft-salon-review-prompt',
				'paragraph_wrap' => false,
			)
		);
	}

	/**
	 * Admin-post: stores the answer, then goes to the review form or back to the screen.
	 *
	 * @return never
	 */
	public static function handle(): never {
		$url = self::store();
		if ( self::REVIEW_URL === $url ) {
			// The one place it leaves the site: WordPress.org's review form, a fixed address.
			add_filter( 'allowed_redirect_hosts', array( self::class, 'allow_wordpress_org' ) );
		}
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Checks the capability and the nonce, stores the answer, and says where to go next: the review form for
	 * `review`, otherwise the screen the link was on.
	 */
	public static function store(): string {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'logicweft-salon' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		// The one field, sanitized here; the schema then keeps only a known answer.
		$input  = Input::fields(
			array( 'answer' => isset( $_GET['answer'] ) ? sanitize_key( wp_unslash( $_GET['answer'] ) ) : '' ),
			array(
				'answer' => array(
					'type' => 'key',
					'enum' => array( 'review', 'later', 'never' ),
				),
			)
		);
		$answer = $input->ok() && is_array( $input->value ) ? (string) ( $input->value['answer'] ?? '' ) : '';
		$stored = self::answer( $answer, time() );
		if ( null !== $stored ) {
			update_option( self::OPTION, $stored, false );
			delete_transient( self::COUNT );
		}
		if ( null !== $stored && 'review' === $answer ) {
			return self::REVIEW_URL;
		}
		$back = wp_get_referer();
		return false !== $back ? $back : admin_url( 'admin.php?page=' . Menu::SLUG );
	}

	/**
	 * Adds wordpress.org to the hosts wp_safe_redirect() may go to.
	 *
	 * @param string[] $hosts Allowed hosts.
	 * @return string[]
	 */
	public static function allow_wordpress_org( array $hosts ): array {
		$hosts[] = 'wordpress.org';
		return $hosts;
	}

	/**
	 * When LogicWeft Salon first ran here: stored on activation (Installer::activate()), or, on a site that had the
	 * plugin before that, the first time it's asked.
	 *
	 * @param int $now Unix time.
	 */
	private static function first_seen( int $now ): int {
		$first = (int) get_option( self::FIRST_SEEN, 0 );
		if ( $first <= 0 ) {
			add_option( self::FIRST_SEEN, $now, '', false );
			return $now;
		}
		return $first;
	}

	/**
	 * Handled appointments (AppointmentRepository::count_completed()), cached for 12 hours; any order still carrying
	 * the demo flag is left out.
	 */
	private static function completed(): int {
		$cached = get_transient( self::COUNT );
		if ( false !== $cached ) {
			return (int) $cached;
		}
		$count = ( new AppointmentRepository() )->count_completed( self::STEPS[0], Setup::demo()->flag() );
		set_transient( self::COUNT, $count, 12 * HOUR_IN_SECONDS );
		return $count;
	}
}
