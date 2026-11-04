<?php
/**
 * A way to send a message: email, SMS, WhatsApp.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Messaging;

/**
 * Registered by the plugin, or by its add-on through the plugin's own hook (ADR-002 §2). Free ships only
 * the email channel; SMS and WhatsApp providers live in the add-on, listed in its readme.
 */
interface Channel {

	/**
	 * Id used in settings and the log, e.g. "email", "sms", "whatsapp".
	 */
	public function id(): string;

	/**
	 * Address::EMAIL or Address::PHONE: what it sends to, and which hash its opt-outs use.
	 */
	public function address_kind(): string;

	/**
	 * Whether it can send at all now (e.g. a provider is set up).
	 */
	public function available(): bool;

	/**
	 * Sends one message. Text channels render their template with `$templates`; the email channel uses
	 * WooCommerce's email.
	 *
	 * @param Message       $message   Message (the recipient has this channel's address).
	 * @param MergeFields   $fields    Merge fields.
	 * @param TextTemplates $templates Text templates.
	 */
	public function send( Message $message, MergeFields $fields, TextTemplates $templates ): SendResult;
}
