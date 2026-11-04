<?php
/**
 * Shared admin list styling.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Admin;

use LogicWeft\Salon\Vendor\WcOpsCore\Assets\Assets;
use LogicWeft\Salon\Vendor\WcOpsCore\Assets\ViteManifest;

/**
 * Admin rows at 32px under `.lws-admin` (CLAUDE.md), for the list table and import screens.
 */
final class AdminStyle {

	/**
	 * Enqueues the row style.
	 */
	public static function rows(): void {
		$assets = new Assets( 'logicweft_salon', LOGICWEFT_SALON_VERSION, new ViteManifest( plugin_dir_path( LOGICWEFT_SALON_FILE ) . 'assets/', plugin_dir_url( LOGICWEFT_SALON_FILE ) . 'assets/' ) );
		$assets->inline_style( 'admin-rows', '.lws-admin .wp-list-table td,.lws-admin .wp-list-table th,.lws-admin .widefat td,.lws-admin .widefat th{height:32px;padding-top:4px;padding-bottom:4px;vertical-align:middle}.lws-admin .wp-list-table .column-cb input{margin:0}.lws-admin .lws-import-error{font-weight:600}.lws-admin .lws-import-preview{overflow-x:auto;max-width:100%}.lws-admin .lws-import-preview td{min-width:6em}' );
	}
}
