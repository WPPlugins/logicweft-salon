<?php
/**
 * Product data panels for the salon product types.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Admin;

use LogicWeft\Salon\Booking\LeadTime;
use LogicWeft\Salon\Products\AddonProduct;
use LogicWeft\Salon\Products\Minutes;
use LogicWeft\Salon\Products\ProductTypes;
use LogicWeft\Salon\Products\ServiceProduct;
use LogicWeft\Salon\Settings\Settings;
use WC_Product;
use WC_Product_Variation;
use LogicWeft\Salon\Vendor\WcOpsCore\Input\Input;

/**
 * The Service and Add-on tabs on the product screen, the variation duration field, and saving them (ADR-005).
 * WooCommerce verifies its own product nonce before these run; each handler verifies it again before reading input.
 */
final class ProductPanels {

	private const SERVICE_PANEL = 'logicweft_salon_service_data';
	private const ADDON_PANEL   = 'logicweft_salon_addon_data';

	/**
	 * Hooks the admin screens.
	 */
	public static function register(): void {
		add_filter( 'woocommerce_product_data_tabs', array( self::class, 'tabs' ) );
		add_action( 'woocommerce_product_data_panels', array( self::class, 'panels' ) );
		add_action( 'woocommerce_admin_process_product_object', array( self::class, 'save' ) );
		add_action( 'woocommerce_variation_options_pricing', array( self::class, 'variation_fields' ), 10, 3 );
		add_action( 'woocommerce_admin_process_variation_object', array( self::class, 'save_variation' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'script' ), 20 );
	}

	/**
	 * Field schema for the product form (ADR-006).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function schema(): array {
		$minutes = array(
			'type' => 'int',
			'min'  => 0,
			'max'  => Minutes::MAX,
		);
		return array(
			'logicweft_salon_duration'         => array( 'min' => 1 ) + $minutes,
			'logicweft_salon_buffer_before'    => $minutes,
			'logicweft_salon_buffer_after'     => $minutes,
			'logicweft_salon_online_bookable'  => array( 'type' => 'bool' ),
			'logicweft_salon_lead_time'        => LeadTime::field(),
			'logicweft_salon_extra_minutes'    => $minutes,
			'logicweft_salon_allowed_services' => array(
				'type'  => 'list',
				'items' => array(
					'type' => 'int',
					'min'  => 1,
				),
			),
		);
	}

	/**
	 * Adds the Service and Add-on tabs, and the Variations tab for services.
	 *
	 * @param array<string, array<string, mixed>> $tabs Tabs.
	 * @return array<string, array<string, mixed>>
	 */
	public static function tabs( array $tabs ): array {
		if ( isset( $tabs['variations']['class'] ) && is_array( $tabs['variations']['class'] ) ) {
			$tabs['variations']['class'][] = 'show_if_' . ProductTypes::SERVICE;
		}
		foreach ( array( 'shipping', 'inventory' ) as $hidden ) {
			if ( isset( $tabs[ $hidden ]['class'] ) && is_array( $tabs[ $hidden ]['class'] ) ) {
				$tabs[ $hidden ]['class'][] = 'hide_if_' . ProductTypes::SERVICE;
				$tabs[ $hidden ]['class'][] = 'hide_if_' . ProductTypes::ADDON;
			}
		}
		$tabs['logicweft_salon_service'] = array(
			'label'    => __( 'Service', 'logicweft-salon' ),
			'target'   => self::SERVICE_PANEL,
			'class'    => array( 'show_if_' . ProductTypes::SERVICE ),
			'priority' => 11,
		);
		$tabs['logicweft_salon_addon']   = array(
			'label'    => __( 'Add-on', 'logicweft-salon' ),
			'target'   => self::ADDON_PANEL,
			'class'    => array( 'show_if_' . ProductTypes::ADDON ),
			'priority' => 11,
		);
		return $tabs;
	}

	/**
	 * Prints the two panels.
	 */
	public static function panels(): void {
		global $product_object;
		$product = $product_object instanceof WC_Product ? $product_object : null;
		$service = $product instanceof ServiceProduct ? $product : new ServiceProduct();
		$addon   = $product instanceof AddonProduct ? $product : new AddonProduct();

		echo '<div id="' . esc_attr( self::SERVICE_PANEL ) . '" class="panel woocommerce_options_panel hidden"><div class="options_group">';
		self::minutes_field( 'logicweft_salon_duration', __( 'Duration (minutes)', 'logicweft-salon' ), $service->get_duration(), 1, __( 'Time the client is in the chair.', 'logicweft-salon' ) );
		self::minutes_field( 'logicweft_salon_buffer_before', __( 'Buffer before (minutes)', 'logicweft-salon' ), $service->get_buffer_before(), 0, __( 'Set-up time before the service. It does not use the client\'s time.', 'logicweft-salon' ) );
		self::minutes_field( 'logicweft_salon_buffer_after', __( 'Buffer after (minutes)', 'logicweft-salon' ), $service->get_buffer_after(), 0, __( 'Clean-up time after the service. It does not use the client\'s time.', 'logicweft-salon' ) );
		woocommerce_wp_checkbox(
			array(
				'id'          => 'logicweft_salon_online_bookable',
				'label'       => __( 'Bookable online', 'logicweft-salon' ),
				'description' => __( 'Clients can book this service on the booking page.', 'logicweft-salon' ),
				'value'       => $service->get_online_bookable() ? 'yes' : 'no',
			)
		);
		$lead = $service->get_lead_time();
		woocommerce_wp_text_input(
			array(
				'id'                => 'logicweft_salon_lead_time',
				'label'             => __( 'Lead time (minutes)', 'logicweft-salon' ),
				'placeholder'       => (string) Settings::get( Settings::BOOKING_LEAD_TIME ),
				'description'       => __( 'How soon from now this service may be booked online. Leave empty to use the salon\'s lead time.', 'logicweft-salon' ),
				'desc_tip'          => true,
				'type'              => 'number',
				'value'             => null === $lead ? '' : (string) $lead,
				'custom_attributes' => array(
					'min'  => '0',
					'max'  => (string) ServiceProduct::MAX_LEAD_TIME,
					'step' => '1',
				),
			)
		);
		echo '</div><div class="options_group">';
		/**
		 * Fires at the end of the Service panel, to print more service fields (ADR-005).
		 *
		 * @since 1.0.0
		 *
		 * @param ServiceProduct $service The service being edited.
		 */
		do_action( 'logicweft_salon/product/service_fields', $service );
		echo '</div></div>';

		echo '<div id="' . esc_attr( self::ADDON_PANEL ) . '" class="panel woocommerce_options_panel hidden"><div class="options_group">';
		self::minutes_field( 'logicweft_salon_extra_minutes', __( 'Extra minutes', 'logicweft-salon' ), $addon->get_extra_minutes(), 0, __( 'Time the add-on adds to the service.', 'logicweft-salon' ) );
		echo '<p class="form-field"><label for="logicweft_salon_allowed_services">' . esc_html__( 'Allowed on services', 'logicweft-salon' ) . '</label>';
		echo '<select class="wc-product-search" multiple="multiple" style="width: 50%;" id="logicweft_salon_allowed_services" name="logicweft_salon_allowed_services[]" data-placeholder="' . esc_attr__( 'Search for a service', 'logicweft-salon' ) . '" data-action="woocommerce_json_search_products">';
		foreach ( $addon->get_allowed_services() as $id ) {
			$service_product = wc_get_product( $id );
			if ( $service_product instanceof WC_Product ) {
				echo '<option value="' . esc_attr( (string) $id ) . '" selected="selected">' . esc_html( wp_strip_all_tags( $service_product->get_formatted_name() ) ) . '</option>';
			}
		}
		echo '</select></p></div></div>';
	}

	/**
	 * Saves the panel fields onto the product.
	 *
	 * @param WC_Product $product Product being saved.
	 */
	public static function save( $product ): void {
		if ( ! ( $product instanceof ServiceProduct || $product instanceof AddonProduct ) ) {
			return;
		}
		// WooCommerce's product form nonce, checked here as well as by WooCommerce, then the user's right to edit it.
		$nonce = isset( $_POST['woocommerce_meta_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['woocommerce_meta_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'woocommerce_save_data' ) || ! current_user_can( 'edit_product', $product->get_id() ) ) {
			return;
		}
		// Each panel field on its own, sanitized as text; the schema then validates its type and range.
		$raw = array();
		foreach ( array_keys( self::schema() ) as $key ) {
			if ( isset( $_POST[ $key ] ) ) {
				$raw[ $key ] = is_array( $_POST[ $key ] ) ? map_deep( wp_unslash( $_POST[ $key ] ), 'sanitize_text_field' ) : sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
			}
		}
		$input  = Input::fields( $raw, self::schema() );
		$values = is_array( $input->value ) ? $input->value : array();
		if ( $product instanceof ServiceProduct ) {
			if ( is_int( $values['logicweft_salon_duration'] ?? null ) ) {
				$product->set_duration( $values['logicweft_salon_duration'] );
			}
			if ( is_int( $values['logicweft_salon_buffer_before'] ?? null ) ) {
				$product->set_buffer_before( $values['logicweft_salon_buffer_before'] );
			}
			if ( is_int( $values['logicweft_salon_buffer_after'] ?? null ) ) {
				$product->set_buffer_after( $values['logicweft_salon_buffer_after'] );
			}
			// An unticked checkbox is not posted.
			$product->set_online_bookable( true === ( $values['logicweft_salon_online_bookable'] ?? false ) );
			$lead = LeadTime::parse( $values['logicweft_salon_lead_time'] ?? null );
			if ( false !== $lead ) {
				$product->set_lead_time( $lead );
			}
			return;
		}
		if ( is_int( $values['logicweft_salon_extra_minutes'] ?? null ) ) {
			$product->set_extra_minutes( $values['logicweft_salon_extra_minutes'] );
		}
		$services = is_array( $values['logicweft_salon_allowed_services'] ?? null ) ? $values['logicweft_salon_allowed_services'] : array();
		$product->set_allowed_services( array_filter( $services, 'is_int' ) );
	}

	/**
	 * The duration field on each service variation.
	 *
	 * @param int                  $loop      Variation index.
	 * @param array<string, mixed> $data      Variation data.
	 * @param \WP_Post             $variation Variation post.
	 */
	public static function variation_fields( $loop, $data, $variation ): void {
		$parent = wc_get_product( (int) $variation->post_parent );
		if ( ! $parent instanceof ServiceProduct ) {
			return;
		}
		$id      = (int) $variation->ID;
		$product = wc_get_product( $id );
		$value   = $product instanceof WC_Product ? $product->get_meta( ServiceProduct::META_DURATION ) : '';
		woocommerce_wp_text_input(
			array(
				'id'                => self::variation_key( $id ),
				'label'             => __( 'Duration (minutes)', 'logicweft-salon' ),
				'placeholder'       => (string) $parent->get_duration(),
				'description'       => __( 'Leave empty to use the service\'s duration.', 'logicweft-salon' ),
				'desc_tip'          => true,
				'type'              => 'number',
				'value'             => is_numeric( $value ) ? (string) $value : '',
				'wrapper_class'     => 'form-row form-row-full',
				'custom_attributes' => array(
					'min'  => '1',
					'max'  => (string) Minutes::MAX,
					'step' => '1',
				),
			)
		);
	}

	/**
	 * Saves a service variation's duration; empty clears it so it inherits the service's.
	 *
	 * @param WC_Product_Variation $variation Variation.
	 */
	public static function save_variation( $variation ): void {
		if ( ! $variation instanceof WC_Product_Variation ) {
			return;
		}
		// Variations are saved by WooCommerce's "save variations" request or with the product form: either nonce.
		$ajax_nonce = isset( $_POST['security'] ) ? sanitize_text_field( wp_unslash( $_POST['security'] ) ) : '';
		$form_nonce = isset( $_POST['woocommerce_meta_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['woocommerce_meta_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $ajax_nonce, 'save-variations' ) && ! wp_verify_nonce( $form_nonce, 'woocommerce_save_data' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_product', $variation->get_id() ) ) {
			return;
		}
		$key   = self::variation_key( $variation->get_id() );
		$input = Input::fields(
			isset( $_POST[ $key ] ) ? array( $key => sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) ) : array(),
			array(
				$key => array(
					'type' => 'text',
					'max'  => 4,
				),
			)
		);
		$raw   = is_array( $input->value ) && is_string( $input->value[ $key ] ?? null ) ? trim( $input->value[ $key ] ) : null;
		if ( null === $raw ) {
			return;
		}
		if ( '' === $raw ) {
			$variation->delete_meta_data( ServiceProduct::META_DURATION );
			return;
		}
		$minutes = Input::sanitize(
			$raw,
			array(
				'type' => 'int',
				'min'  => 1,
				'max'  => Minutes::MAX,
			)
		);
		if ( $minutes->ok() && is_int( $minutes->value ) ) {
			$variation->update_meta_data( ServiceProduct::META_DURATION, (string) $minutes->value );
		}
	}

	/**
	 * Shows WooCommerce's pricing and variation controls for the salon types (its script keys them on CSS classes).
	 */
	public static function script(): void {
		if ( ! wp_script_is( 'wc-admin-product-meta-boxes', 'enqueued' ) ) {
			return;
		}
		// The product type slugs are constants; they are still escaped for a JavaScript string where they are used.
		wp_add_inline_script(
			'wc-admin-product-meta-boxes',
			'jQuery( function ( $ ) {'
			. 'var tag = function () {'
			. "$( '.show_if_simple' ).addClass( 'show_if_" . esc_js( ProductTypes::SERVICE ) . ' show_if_' . esc_js( ProductTypes::ADDON ) . "' );"
			. "$( '.enable_variation' ).addClass( 'show_if_" . esc_js( ProductTypes::SERVICE ) . "' );"
			. "$( 'label[for=\"_virtual\"], label[for=\"_downloadable\"]' ).addClass( 'hide_if_" . esc_js( ProductTypes::SERVICE ) . ' hide_if_' . esc_js( ProductTypes::ADDON ) . "' );"
			. '};'
			. 'tag();'
			. "$( 'select#product-type' ).trigger( 'change' );"
			. '$( document ).ajaxComplete( function () {'
			. 'tag();'
			. "if ( '" . esc_js( ProductTypes::SERVICE ) . "' === $( 'select#product-type' ).val() ) { $( '.enable_variation' ).show(); }"
			. '} );'
			. '} );'
		);
	}

	/**
	 * Posted field name for a variation's duration.
	 *
	 * @param int $variation_id Variation id.
	 */
	private static function variation_key( int $variation_id ): string {
		return 'logicweft_salon_variation_duration_' . $variation_id;
	}

	/**
	 * A minutes number input.
	 *
	 * @param string $id          Field id and name.
	 * @param string $label       Label.
	 * @param int    $value       Value.
	 * @param int    $min         Smallest value.
	 * @param string $description Help text.
	 */
	private static function minutes_field( string $id, string $label, int $value, int $min, string $description ): void {
		woocommerce_wp_text_input(
			array(
				'id'                => $id,
				'label'             => $label,
				'description'       => $description,
				'desc_tip'          => true,
				'type'              => 'number',
				'value'             => (string) $value,
				'custom_attributes' => array(
					'min'  => (string) $min,
					'max'  => (string) Minutes::MAX,
					'step' => '1',
				),
			)
		);
	}
}
