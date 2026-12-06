<?php
/**
 * Activation, upgrade and uninstall.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Install;

use LogicWeft\Salon\Clients\ClientStats;
use LogicWeft\Salon\Clients\ClientRepository;
use LogicWeft\Salon\Account\MyAccount;
use LogicWeft\Salon\Admin\ActivationNotice;
use LogicWeft\Salon\Admin\ActivationRedirect;
use LogicWeft\Salon\Admin\ReviewPrompt;
use LogicWeft\Salon\Booking\Booker;
use LogicWeft\Salon\Registration\SiteRegistration;
use LogicWeft\Salon\Settings\Settings;
use LogicWeft\Salon\Setup\Setup;
use LogicWeft\Salon\Staff\Role;
use LogicWeft\Salon\Storage\SlotCacheStore;

/**
 * Creates and upgrades the tables with dbDelta, and removes what uninstall should remove.
 */
final class Installer {

	public const DB_VERSION_OPTION = 'logicweft_salon_db_version';

	/**
	 * Options the plugin owns; uninstall deletes them.
	 */
	public const OPTIONS = array(
		Settings::OPTION,
		self::DB_VERSION_OPTION,
		ActivationNotice::OPTION,
		Settings::OPERATOR_REWRITE_OPTION,
		MyAccount::FLUSHED_OPTION,
		'logicweft_salon_setup',
		'logicweft_salon_setup_complete',
		SlotCacheStore::VERSION_OPTION,
		Booker::OPTION_LAST_ANYONE,
		ReviewPrompt::OPTION,
		ReviewPrompt::FIRST_SEEN,
	);

	/**
	 * Action Scheduler group of the plugin's messages: the core Messenger's group() for Notifications::PREFIX.
	 */
	public const MESSAGE_GROUP = 'logicweft-salon-messages';

	/**
	 * Activation hook: tables, then the one notice, the flag that opens the setup wizard once, and the start of the
	 * review request's 14 days (ADR-084; add_option keeps an earlier start).
	 *
	 * @param bool $network_wide Whether the plugin is activated for a whole network.
	 */
	public static function activate( bool $network_wide = false ): void {
		self::install();
		ActivationNotice::queue();
		ActivationRedirect::queue( $network_wide );
		add_option( ReviewPrompt::FIRST_SEEN, time(), '', false );
	}

	/**
	 * Creates or upgrades every table when the stored schema version is older.
	 */
	public static function maybe_upgrade(): void {
		if ( (int) get_option( self::DB_VERSION_OPTION, 0 ) < Schema::VERSION ) {
			self::install();
		}
		Role::maybe_upgrade();
	}

	/**
	 * Runs dbDelta over every statement. Idempotent.
	 */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$from = (int) get_option( self::DB_VERSION_OPTION, 0 );
		dbDelta( Schema::statements( $wpdb->prefix, $wpdb->get_charset_collate() ) );
		if ( $from > 0 && $from < 4 ) {
			// 4: staff.user_id became optional (ADR-051). dbDelta compares only column types, not NULL.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Our own table, once, on upgrade.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i MODIFY user_id bigint(20) unsigned NULL', Schema::prefix( $wpdb->prefix ) . '_staff' ) );
		}
		Role::install();
		if ( $from > 0 && $from < 5 ) {
			// 5 (1.3.0): before it, a booking or a new client could link a client card to a staff account.
			( new ClientRepository() )->unlink_staff();
		}
		if ( $from > 0 && $from < 7 ) {
			// 7 (1.6.0): clients' visits, last visit and spend, filled once from their paid appointments.
			ClientStats::schedule_backfill();
		}
		update_option( self::DB_VERSION_OPTION, Schema::VERSION, true ); // Autoloaded: maybe_upgrade() reads it on every request.
	}

	/**
	 * Uninstall: options, transients, queued messages and roles. Only when the remove-data setting is on: the demo
	 * salon (its products and orders live in WooCommerce, and the manifest that lists them goes with the
	 * tables), then the tables.
	 */
	public static function uninstall(): void {
		global $wpdb;
		// A registered site asks LogicWeft to delete its record before its settings go (ADR-082).
		SiteRegistration::uninstall();
		if ( true === (bool) Settings::get( Settings::REMOVE_DATA_ON_UNINSTALL ) ) {
			if ( function_exists( 'WC' ) && Setup::demo()->loaded() ) {
				try {
					Setup::demo()->remove( Setup::context( get_current_user_id() ) );
				} catch ( \Throwable $error ) {
					unset( $error ); // Uninstall goes on; the demo's WooCommerce rows stay, like the owner's own.
				}
			}
			foreach ( Schema::names( $wpdb->prefix ) as $table ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Dropping our own tables, only when the owner asked for it.
				$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
			}
			delete_option( Setup::demo()->option() );
			delete_option( Setup::demo()->loaded_option() );
		}
		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
		// Rate limits and cached slot searches, found by prefix and deleted through WordPress so its caches follow;
		// with a persistent object cache they are not in the table and expire on their own.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Listing our own transients, once.
		$names = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( '_transient_logicweft_salon_' ) . '%' ) );
		foreach ( $names as $name ) {
			delete_transient( substr( (string) $name, strlen( '_transient_' ) ) );
		}
		// Queued and scheduled messages would run with nothing left to send them.
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), self::MESSAGE_GROUP );
			as_unschedule_all_actions( '', array(), ClientStats::GROUP );
		}
		Role::uninstall();
	}
}
