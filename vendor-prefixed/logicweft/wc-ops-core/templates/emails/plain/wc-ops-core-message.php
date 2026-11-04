<?php
/**
 * A message by email, plain text (core ADR-002 §6). Override in the theme as
 * `{plugin}/emails/plain/wc-ops-core-message.php`.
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

echo "=================================================\n";
echo esc_html( wp_strip_all_tags( $email_heading ) ) . "\n";
echo "=================================================\n\n";

echo esc_html( wp_strip_all_tags( $body ) ) . "\n\n";

if ( $order instanceof WC_Order ) {
	do_action( 'woocommerce_email_order_details', $order, $sent_to_admin, $plain_text, $email );
	echo "\n----------------------------------------\n\n";
}

if ( $additional_content ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) );
	echo "\n\n----------------------------------------\n\n";
}

echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
