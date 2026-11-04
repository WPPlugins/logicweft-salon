<?php
/**
 * Uninstall: removes LogicWeft Salon's options; the tables stay unless the remove-data setting is on.
 *
 * @package LogicWeft_Salon
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/logicweft-salon-autoload.php';

\LogicWeft\Salon\Install\Installer::uninstall();
