<?php
/**
 * Loads the autoloaders. In a release (plan A2) vendor-prefixed/ holds the core prefixed with Strauss as
 * LogicWeft\Salon\Vendor\WcOpsCore (wc-ops-core ADR-008); in a checkout it is absent and Composer's autoloader
 * finds the unprefixed core.
 *
 * @package LogicWeft_Salon
 */

defined( 'ABSPATH' ) || exit;

if ( is_readable( __DIR__ . '/vendor-prefixed/autoload.php' ) ) {
	require_once __DIR__ . '/vendor-prefixed/autoload.php';
}
require_once __DIR__ . '/vendor/autoload.php';
