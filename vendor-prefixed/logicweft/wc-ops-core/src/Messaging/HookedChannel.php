<?php
/**
 * A channel that needs WordPress hooks.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Messaging;

/**
 * Its hooks are added by Messenger::register() (on `plugins_loaded`), e.g. the email channel adding its
 * emails to WooCommerce's list before anything builds WooCommerce's mailer.
 */
interface HookedChannel extends Channel {

	/**
	 * Adds the channel's hooks.
	 */
	public function register(): void;
}
