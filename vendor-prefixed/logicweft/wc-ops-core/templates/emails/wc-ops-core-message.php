<?php
/**
 * A message by email, HTML (core ADR-002 §6). Override in the theme as `{plugin}/emails/wc-ops-core-message.php`,
 * or give one event its own template in the plugin as `emails/{prefix}-{event}.php`.
 *
 * @package WcOpsCore
 *
 * @var \WC_Order|null $order              The order it is about, if any.
 * @var string         $email_heading      Heading.
 * @var string         $body               Message text (plain, placeholders filled).
 * @var string         $additional_content Additional content.
 * @var bool           $sent_to_admin      Whether it goes to the store's staff.
 * @var bool           $plain_text         Plain text.
 * @var \WC_Email      $email              The email.
 */

defined( 'ABSPATH' ) || exit;

do_action( 'woocommerce_email_header', $email_heading, $email );

echo wp_kses_post( wpautop( wptexturize( esc_html( $body ) ) ) );

if ( $order instanceof WC_Order ) {
	do_action( 'woocommerce_email_order_details', $order, $sent_to_admin, $plain_text, $email );
}

if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

do_action( 'woocommerce_email_footer', $email );
