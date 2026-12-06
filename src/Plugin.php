<?php
/**
 * The plugin.
 *
 * @package LogicWeft_Salon
 */

declare(strict_types=1);

namespace LogicWeft\Salon;

use LogicWeft\Salon\Clients\ClientPrivacy;
use LogicWeft\Salon\Registration\SiteRegistration;
use LogicWeft\Salon\Clients\ClientStats;
use LogicWeft\Salon\Admin\ActivationNotice;
use LogicWeft\Salon\Admin\ActivationRedirect;
use LogicWeft\Salon\Admin\Help;
use LogicWeft\Salon\Admin\OperatorAppLink;
use LogicWeft\Salon\Admin\AppearancePage;
use LogicWeft\Salon\Appearance\AppearanceStyle;
use LogicWeft\Salon\Admin\LocationPage;
use LogicWeft\Salon\Admin\SettingsPage;
use LogicWeft\Salon\Admin\SetupPage;
use LogicWeft\Salon\Admin\QrScreen;
use LogicWeft\Salon\Admin\ProductPanels;
use LogicWeft\Salon\Admin\ProPage;
use LogicWeft\Salon\Admin\ReviewPrompt;
use LogicWeft\Salon\Admin\ImportScreen;
use LogicWeft\Salon\Admin\ServicesScreen;
use LogicWeft\Salon\Admin\StaffScreen;
use LogicWeft\Salon\Booking\BookingBlock;
use LogicWeft\Salon\Booking\Showcase;
use LogicWeft\Salon\Install\Installer;
use LogicWeft\Salon\Notifications\Notifications;
use LogicWeft\Salon\Operator\App as OperatorApp;
use LogicWeft\Salon\Rest\SettingsController;
use LogicWeft\Salon\Products\ProductTypes;
use LogicWeft\Salon\Qr\QrPages;
use LogicWeft\Salon\Settings\StaffSettings;
use LogicWeft\Salon\Setup\Setup;
use LogicWeft\Salon\Settings\LocationDefaults;
use LogicWeft\Salon\Storage\SlotCacheStore;

/**
 * Boots the plugin once its requirements are met.
 */
final class Plugin {

	/**
	 * Whether boot() ran.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Hooks everything; safe to call twice.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;
		Installer::maybe_upgrade();
		ProductTypes::register();
		OperatorApp::register();
		BookingBlock::register();
		Showcase::register();
		// Its event labels are translated: not before `init` (WordPress 6.7 loads text domains just in time).
		add_action( 'init', array( Notifications::class, 'register' ), 1 );
		AppearanceStyle::register();
		SettingsController::register();
		Setup::register();
		QrPages::register();
		SlotCacheStore::register();
		ClientStats::register();
		ClientPrivacy::register();
		SiteRegistration::register();
		if ( is_admin() ) {
			ActivationNotice::register();
			ActivationRedirect::register();
			ProductPanels::register();
			StaffScreen::register();
			ServicesScreen::register();
			ImportScreen::register();
			LocationPage::register();
			SettingsPage::register();
			AppearancePage::register();
			SetupPage::register();
			OperatorAppLink::register();
			Help::register();
			QrScreen::register();
			ProPage::register();
			ReviewPrompt::register();
		}

		/**
		 * Fires after LogicWeft Salon has booted: its requirements are met and its hooks are registered. Add-ons such
		 * as LogicWeft Salon Pro register everything from here, so they never run on a site where it refused to start
		 * (ADR-054).
		 *
		 * @since 1.0.2
		 *
		 * @param string $version The plugin's version (LOGICWEFT_SALON_VERSION).
		 */
		do_action( 'logicweft_salon/loaded', LOGICWEFT_SALON_VERSION );
	}
}
