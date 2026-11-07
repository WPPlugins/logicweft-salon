<?php
/**
 * The service menu and staff grid, for page builders.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Booking;

use LogicWeft\Salon\Appearance\AppearanceStyle;
use LogicWeft\Salon\Settings\Settings;
use LogicWeft\Salon\Staff\StaffProfile;
use LogicWeft\Salon\Staff\StaffRepository;

/**
 * Server-rendered, read-only showcases (plan D5, ADR-045): the service menu grouped by category from ServiceMenu, and
 * the staff grid of active staff shown on the website. Each "Book" link opens the booking page with
 * `?logicweft_salon_service=` or `?logicweft_salon_staff=`, which only the booking app's script reads. No link when no booking page is set.
 */
final class Showcase {

	public const STYLE = 'logicweft-salon-showcase';

	public const QUERY_SERVICE = 'logicweft_salon_service';

	public const QUERY_STAFF = 'logicweft_salon_staff';

	/**
	 * Registers the stylesheet on init, so page builders can declare it as a dependency.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'register_styles' ) );
	}

	/**
	 * The shared UI styles plus the showcase layout, inline on a source-less handle.
	 */
	public static function register_styles(): void {
		$base = plugin_dir_url( LOGICWEFT_SALON_FILE ) . 'apps/ui/';
		wp_register_style( 'logicweft-salon-ui-tokens', $base . 'tokens.css', array(), LOGICWEFT_SALON_VERSION );
		wp_register_style( 'logicweft-salon-ui-theme', $base . 'theme.css', array( 'logicweft-salon-ui-tokens' ), LOGICWEFT_SALON_VERSION );
		wp_register_style( 'logicweft-salon-ui-components', $base . 'components.css', array( 'logicweft-salon-ui-theme' ), LOGICWEFT_SALON_VERSION );
		wp_register_style( self::STYLE, false, array( 'logicweft-salon-ui-components' ), LOGICWEFT_SALON_VERSION );
		wp_add_inline_style(
			self::STYLE,
			'.lws-showcase{container-type:inline-size;color:var(--lws-ink);font-family:var(--lws-font-body)}'
			. '.lws-showcase .lws-showcase__group{margin:0 0 var(--lws-space-6)}'
			. '.lws-showcase .lws-showcase__heading{margin:0 0 var(--lws-space-3);font-family:var(--lws-font-display);font-size:1.375rem}'
			. '.lws-showcase .lws-showcase__list{list-style:none;margin:0;padding:0;display:grid;gap:var(--lws-space-3)}'
			. '.lws-showcase .lws-menu-item{display:grid;grid-template-columns:auto 1fr auto;gap:var(--lws-space-3);align-items:center;padding:var(--lws-space-3) 0;border-bottom:1px solid var(--lws-line)}'
			. '.lws-showcase .lws-menu-item__image{width:56px;height:56px;border-radius:var(--lws-radius-md);object-fit:cover}'
			. '.lws-showcase .lws-menu-item__name{margin:0;font-weight:600}'
			. '.lws-showcase .lws-menu-item__meta,.lws-showcase .lws-menu-item__desc{margin:var(--lws-space-1) 0 0;color:var(--lws-ink-muted);font-size:.875rem}'
			. '.lws-showcase .lws-menu-item__end{display:grid;justify-items:end;gap:var(--lws-space-2)}'
			. '.lws-showcase .lws-menu-item__price{font-weight:600;white-space:nowrap}'
			. '.lws-showcase .lws-btn{min-height:44px;text-decoration:none}'
			. '.lws-showcase .lws-staff-grid{list-style:none;margin:0;padding:0;display:grid;gap:var(--lws-space-4);grid-template-columns:1fr}'
			. '.lws-showcase .lws-staff-grid--1{--lws-columns:1}.lws-showcase .lws-staff-grid--2{--lws-columns:2}.lws-showcase .lws-staff-grid--3{--lws-columns:3}.lws-showcase .lws-staff-grid--4{--lws-columns:4}'
			. '@container (min-width:520px){.lws-showcase .lws-staff-grid{grid-template-columns:repeat(min(2,var(--lws-columns,3)),1fr)}}'
			. '@container (min-width:820px){.lws-showcase .lws-staff-grid{grid-template-columns:repeat(var(--lws-columns,3),1fr)}}'
			. '.lws-showcase .lws-staff-card{display:grid;gap:var(--lws-space-2);align-content:start;text-align:center;padding:var(--lws-space-4)}'
			. '.lws-showcase .lws-staff-card__photo,.lws-showcase .lws-staff-card__initials{width:96px;height:96px;margin:0 auto;border-radius:50%;object-fit:cover}'
			. '.lws-showcase .lws-staff-card__initials{display:grid;place-items:center;background:var(--lws-brand-soft);color:var(--lws-brand-text);font-size:2rem;font-family:var(--lws-font-display)}'
			. '.lws-showcase .lws-staff-card__name{margin:0;font-weight:600;font-size:1.125rem}'
			. '.lws-showcase .lws-staff-card__level{margin:0;color:var(--lws-ink-muted);font-size:.875rem}'
			. '.lws-showcase .lws-staff-card__bio{margin:0;color:var(--lws-ink-muted)}'
			. '.lws-showcase .lws-showcase__empty{color:var(--lws-ink-muted)}'
		);
	}

	/**
	 * Options shared by both showcases, sanitized whatever their source.
	 *
	 * @param array<string, mixed> $options Raw options.
	 * @return array{category: string, columns: int, show_price: bool, show_duration: bool, show_description: bool, show_image: bool, show_bio: bool, show_book: bool}
	 */
	public static function options( array $options ): array {
		$flag     = static fn( string $key ): bool => ! array_key_exists( $key, $options ) || in_array( $options[ $key ], array( true, 1, '1', 'yes' ), true );
		$category = $options['category'] ?? '';
		$columns  = $options['columns'] ?? 3;
		return array(
			'category'         => is_string( $category ) ? sanitize_title( $category ) : '',
			'columns'          => is_numeric( $columns ) ? max( 1, min( 4, (int) $columns ) ) : 3,
			'show_price'       => $flag( 'show_price' ),
			'show_duration'    => $flag( 'show_duration' ),
			'show_description' => $flag( 'show_description' ),
			'show_image'       => $flag( 'show_image' ),
			'show_bio'         => $flag( 'show_bio' ),
			'show_book'        => $flag( 'show_book' ),
		);
	}

	/**
	 * The service menu, grouped by category in the shop's order; uncategorised services last.
	 *
	 * @param array<string, mixed> $options See options().
	 */
	public static function service_menu( array $options = array() ): string {
		$o    = self::options( $options );
		$menu = ( new ServiceMenu() )->build( $o['category'] );
		self::enqueue();
		if ( array() === $menu['services'] ) {
			return self::wrap( 'lws-service-menu', '<p class="lws-showcase__empty">' . esc_html__( 'No services are bookable online yet.', 'logicweft-salon' ) . '</p>' );
		}

		$groups = array();
		foreach ( $menu['categories'] as $category ) {
			$groups[ $category['slug'] ] = array(
				'name'  => $category['name'],
				'items' => array(),
			);
		}
		$other = array();
		foreach ( $menu['services'] as $service ) {
			$slug = $service['categories'][0] ?? '';
			if ( isset( $groups[ $slug ] ) ) {
				$groups[ $slug ]['items'][] = $service;
			} else {
				$other[] = $service;
			}
		}
		if ( array() !== $other ) {
			$groups[''] = array(
				'name'  => array() === $menu['categories'] ? '' : __( 'More services', 'logicweft-salon' ),
				'items' => $other,
			);
		}

		$book = $o['show_book'] ? self::booking_url() : '';
		$html = '';
		foreach ( $groups as $group ) {
			if ( array() === $group['items'] ) {
				continue;
			}
			$html .= '<section class="lws-showcase__group">';
			if ( '' !== $group['name'] ) {
				$html .= '<h3 class="lws-showcase__heading">' . esc_html( $group['name'] ) . '</h3>';
			}
			$html .= '<ul class="lws-showcase__list">';
			foreach ( $group['items'] as $service ) {
				$html .= self::service_item( $service, $o, $book );
			}
			$html .= '</ul></section>';
		}
		return self::wrap( 'lws-service-menu', $html );
	}

	/**
	 * The staff grid: active staff shown on the website, in their sort order.
	 *
	 * @param array<string, mixed> $options See options().
	 */
	public static function staff_grid( array $options = array() ): string {
		$o     = self::options( $options );
		$staff = array_filter( ( new StaffRepository() )->all( true ), static fn( StaffProfile $s ): bool => $s->show_on_website );
		self::enqueue();
		if ( array() === $staff ) {
			return self::wrap( 'lws-staff', '<p class="lws-showcase__empty">' . esc_html__( 'Our team will appear here soon.', 'logicweft-salon' ) . '</p>' );
		}

		$book   = $o['show_book'] ? self::booking_url() : '';
		$levels = self::levels();
		$html   = sprintf( '<ul class="lws-staff-grid lws-staff-grid--%d">', $o['columns'] );
		foreach ( $staff as $member ) {
			$photo = null !== $member->photo_id ? (string) wp_get_attachment_image_url( $member->photo_id, 'medium' ) : '';
			$html .= '<li class="lws-card lws-staff-card">';
			$html .= '' !== $photo
				? sprintf( '<img class="lws-staff-card__photo" src="%s" alt="" loading="lazy" width="96" height="96">', esc_url( $photo ) )
				: '<span class="lws-staff-card__initials" aria-hidden="true">' . esc_html( mb_strtoupper( mb_substr( $member->display_name, 0, 1 ) ) ) . '</span>';
			$html .= '<h3 class="lws-staff-card__name">' . esc_html( $member->display_name ) . '</h3>';
			if ( isset( $levels[ $member->level ] ) ) {
				$html .= '<p class="lws-staff-card__level">' . esc_html( $levels[ $member->level ] ) . '</p>';
			}
			if ( $o['show_bio'] && '' !== $member->bio ) {
				$html .= '<p class="lws-staff-card__bio">' . esc_html( $member->bio ) . '</p>';
			}
			if ( '' !== $book && $member->online_bookable ) {
				$html .= sprintf(
					'<a class="lws-btn lws-btn--secondary" href="%s" aria-label="%s">%s</a>',
					esc_url( add_query_arg( self::QUERY_STAFF, $member->id, $book ) ),
					/* translators: %s: staff member's name. */
					esc_attr( sprintf( __( 'Book with %s', 'logicweft-salon' ), $member->display_name ) ),
					esc_html__( 'Book', 'logicweft-salon' )
				);
			}
			$html .= '</li>';
		}
		return self::wrap( 'lws-staff', $html . '</ul>' );
	}

	/**
	 * The booking page's permalink, or '' when none is set or it is not published.
	 */
	public static function booking_url(): string {
		$id = (int) Settings::get( Settings::BOOKING_PAGE_ID );
		if ( $id <= 0 || 'publish' !== get_post_status( $id ) ) {
			return '';
		}
		return (string) get_permalink( $id );
	}

	/**
	 * Enqueues the showcase and appearance styles (a no-op once printed by a page builder's dependency).
	 */
	private static function enqueue(): void {
		if ( ! wp_style_is( self::STYLE, 'registered' ) ) {
			self::register_styles();
		}
		wp_enqueue_style( self::STYLE );
		AppearanceStyle::enqueue();
	}

	/**
	 * One menu row.
	 *
	 * @param array<string, mixed>                                                                   $service ServiceMenu row.
	 * @param array{show_price: bool, show_duration: bool, show_description: bool, show_image: bool} $o Options.
	 * @param string                                                                                 $book    Booking page URL or ''.
	 */
	private static function service_item( array $service, array $o, string $book ): string {
		$name  = (string) $service['name'];
		$html  = '<li class="lws-menu-item">';
		$image = (string) $service['image'];
		$html .= $o['show_image'] && '' !== $image
			? sprintf( '<img class="lws-menu-item__image" src="%s" alt="" loading="lazy" width="56" height="56">', esc_url( $image ) )
			: '<span></span>';
		$html .= '<div><p class="lws-menu-item__name">' . esc_html( $name ) . '</p>';
		if ( $o['show_duration'] && (int) $service['duration'] > 0 ) {
			/* translators: %d: duration in minutes. */
			$html .= '<p class="lws-menu-item__meta">' . esc_html( sprintf( __( '%d min', 'logicweft-salon' ), (int) $service['duration'] ) ) . '</p>';
		}
		if ( $o['show_description'] && '' !== (string) $service['description'] ) {
			$html .= '<p class="lws-menu-item__desc">' . esc_html( (string) $service['description'] ) . '</p>';
		}
		$html .= '</div><div class="lws-menu-item__end">';
		if ( $o['show_price'] ) {
			$price = html_entity_decode( wp_strip_all_tags( wc_price( (float) $service['fromPrice'] ) ), ENT_QUOTES, 'UTF-8' );
			/* translators: %s: formatted price. */
			$html .= '<span class="lws-menu-item__price">' . esc_html( $service['from'] ? sprintf( __( 'from %s', 'logicweft-salon' ), $price ) : $price ) . '</span>';
		}
		if ( '' !== $book ) {
			$html .= sprintf(
				'<a class="lws-btn lws-btn--secondary lws-btn--sm" href="%s" aria-label="%s">%s</a>',
				esc_url( add_query_arg( self::QUERY_SERVICE, (int) $service['id'], $book ) ),
				/* translators: %s: service name. */
				esc_attr( sprintf( __( 'Book %s', 'logicweft-salon' ), $name ) ),
				esc_html__( 'Book', 'logicweft-salon' )
			);
		}
		return $html . '</div></li>';
	}

	/**
	 * Staff level names, as the booking widget shows them.
	 *
	 * @return array<string, string>
	 */
	private static function levels(): array {
		return array(
			'junior'   => __( 'Stylist', 'logicweft-salon' ),
			'senior'   => __( 'Senior stylist', 'logicweft-salon' ),
			'director' => __( 'Creative director', 'logicweft-salon' ),
		);
	}

	/**
	 * The root element, themed like the booking widget.
	 *
	 * @param string $kind  Modifier class.
	 * @param string $inner Escaped markup.
	 */
	private static function wrap( string $kind, string $inner ): string {
		$look = AppearanceStyle::current();
		return sprintf(
			'<div class="%s"%s>%s</div>',
			esc_attr( 'lws-app lws-showcase ' . $kind . ' ' . $look->font_class() ),
			'dark' === $look->mode ? ' data-theme="dark"' : '',
			$inner
		);
	}
}
