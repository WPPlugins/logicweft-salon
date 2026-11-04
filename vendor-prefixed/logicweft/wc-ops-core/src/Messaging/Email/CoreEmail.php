<?php
/**
 * One messaging event as a WooCommerce email.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Messaging\Email;

use WC_Email;
use WC_Order;
use LogicWeft\Salon\Vendor\WcOpsCore\Messaging\EmailText;

/**
 * Plattivo's RestaurantEmail (its ADR-062) made subject-agnostic (core ADR-002 §6): managed in
 * WooCommerce → Settings → Emails beside WooCommerce's own, with the plugin's translated defaults; sent to
 * the message's address rather than an order's billing email; the order block only when there is an order.
 */
class CoreEmail extends WC_Email {

	/**
	 * The plugin's translated defaults.
	 *
	 * @var EmailText
	 */
	private EmailText $text;

	/**
	 * Theme folder for overrides, e.g. "logicweft-salon/" (yourtheme/logicweft-salon/emails/…).
	 *
	 * @var string
	 */
	private string $theme_dir;

	/**
	 * The message text for this send (the email channel's text template, rendered).
	 *
	 * @var string
	 */
	private string $body = '';

	/**
	 * Sets up the email.
	 *
	 * @param string       $id             Email id, e.g. "logicweft_salon_booking_confirmed".
	 * @param EmailText    $text           Defaults.
	 * @param bool         $customer       Whether it goes to clients (listed as a customer email).
	 * @param string       $template_base  Directory of the templates below (trailing slash).
	 * @param string       $template_html  HTML template relative to the base.
	 * @param string       $template_plain Plain template relative to the base.
	 * @param string       $theme_dir      Theme override folder (trailing slash).
	 * @param list<string> $placeholders   Placeholder tokens it fills, e.g. "{slv_client_name}".
	 */
	public function __construct( string $id, EmailText $text, bool $customer, string $template_base, string $template_html, string $template_plain, string $theme_dir, array $placeholders ) {
		$this->id             = $id;
		$this->title          = $text->title;
		$this->description    = $text->description;
		$this->text           = $text;
		$this->theme_dir      = $theme_dir;
		$this->customer_email = $customer;
		$this->template_base  = $template_base;
		$this->template_html  = $template_html;
		$this->template_plain = $template_plain;
		$this->placeholders   = array_fill_keys( array_merge( array( '{order_date}', '{order_number}' ), $placeholders ), '' );
		parent::__construct();
	}

	/**
	 * Default subject (the plugin's).
	 */
	public function get_default_subject() {
		return $this->text->subject;
	}

	/**
	 * Default heading (the plugin's).
	 */
	public function get_default_heading() {
		return $this->text->heading;
	}

	/**
	 * Default additional content (the plugin's).
	 */
	public function get_default_additional_content() {
		return $this->text->additional_content;
	}

	/**
	 * Sends the email to one address.
	 *
	 * @param string                $to           Recipient email.
	 * @param array<string, string> $placeholders Placeholder values.
	 * @param string                $body         Message text.
	 * @param WC_Order|null         $order        The order it is about, if any.
	 * @return bool|null Whether it was sent; null when the owner turned it off.
	 */
	public function send_message( string $to, array $placeholders, string $body, ?WC_Order $order ): ?bool {
		// Settings may have changed since this object was built (long-running workers, tests).
		$this->init_settings();
		$this->enabled = (string) $this->get_option( 'enabled', 'yes' );
		if ( ! $this->is_enabled() ) {
			return null;
		}

		$this->setup_locale();
		$this->object    = $order;
		$this->recipient = $to;
		$this->body      = $body;
		if ( null !== $order ) {
			$created                              = $order->get_date_created();
			$this->placeholders['{order_date}']   = null === $created ? '' : wc_format_datetime( $created );
			$this->placeholders['{order_number}'] = (string) $order->get_order_number();
		}
		$this->placeholders = array_merge( $this->placeholders, $placeholders );
		$sent               = '' !== $this->get_recipient() && (bool) $this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
		$this->restore_locale();
		return $sent;
	}

	/**
	 * Template variables.
	 *
	 * @param bool $plain Plain text.
	 * @return array<string, mixed>
	 */
	public function template_args( bool $plain ): array {
		return array(
			'order'              => $this->object instanceof WC_Order ? $this->object : null,
			'email_heading'      => $this->get_heading(),
			'body'               => $this->format_string( $this->body ),
			'additional_content' => $this->get_additional_content(),
			'sent_to_admin'      => ! $this->customer_email,
			'plain_text'         => $plain,
			'email'              => $this,
		);
	}

	/**
	 * HTML content.
	 */
	public function get_content_html() {
		return wc_get_template_html( $this->template_html, $this->template_args( false ), $this->theme_dir, $this->template_base );
	}

	/**
	 * Plain content.
	 */
	public function get_content_plain() {
		return wc_get_template_html( $this->template_plain, $this->template_args( true ), $this->theme_dir, $this->template_base );
	}
}
