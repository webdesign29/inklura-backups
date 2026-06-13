<?php
/**
 * Plugin Name:       Inklura Backups
 * Plugin URI:        https://github.com/webdesign29/inklura-backups
 * Description:        Scheduled and on-demand content backups for WordPress: a WXR export of posts &amp; pages plus a manifest of the uploads directory, packaged as a single integrity-checked .zip, written to a protected folder, with retention pruning, email notifications, exclude patterns, restore, an admin UI (download/restore/delete), and multisite-safe per-blog backups.
 * Version:           0.2.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            webdesign29
 * Author URI:        https://inklura.fr
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       inklura-backups
 *
 * This file carries a standard plugin header so the package works BOTH as a
 * normal activatable plugin AND as a must-use plugin (loaded via a loader).
 *
 * @package Inklura\Backups
 */

defined( 'ABSPATH' ) || exit;

if ( defined( 'INKLURA_BACKUPS_VERSION' ) ) {
	// Already loaded (e.g. present as both mu-plugin and normal plugin).
	return;
}

define( 'INKLURA_BACKUPS_VERSION', '0.2.0' );
define( 'INKLURA_BACKUPS_FILE', __FILE__ );
define( 'INKLURA_BACKUPS_DIR', __DIR__ );

// Must-use installs can't self-update through wp-admin; the Updater only
// registers for normal-plugin installs.
define( 'INKLURA_BACKUPS_IS_MU', false !== strpos( __DIR__, 'mu-plugins' ) );

define(
	'INKLURA_BACKUPS_URL',
	untrailingslashit(
		defined( 'WPMU_PLUGIN_URL' ) && false !== strpos( __DIR__, 'mu-plugins' )
			? rtrim( WPMU_PLUGIN_URL, '/' ) . '/' . basename( __DIR__ )
			: plugin_dir_url( __FILE__ )
	)
);

/**
 * Minimal PSR-4-ish autoloader for the Inklura\Backups namespace.
 * Inklura\Backups\Foo -> src/Foo.php
 */
spl_autoload_register(
	static function ( $class ) {
		if ( 0 !== strpos( $class, 'Inklura\\Backups\\' ) ) {
			return;
		}
		$relative = substr( $class, strlen( 'Inklura\\Backups\\' ) );
		$relative = str_replace( '\\', '/', $relative );
		$path     = INKLURA_BACKUPS_DIR . '/src/' . $relative . '.php';
		if ( is_readable( $path ) ) {
			require $path;
		}
	}
);

// Activation: ensure the backups dir exists and schedule cron. Deactivation:
// clear the scheduled event (mu-plugins can't register these, which is fine —
// they reschedule themselves on the next admin/cron load).
if ( function_exists( 'register_activation_hook' ) ) {
	register_activation_hook(
		__FILE__,
		static function () {
			\Inklura\Backups\Plugin::instance()->on_activate();
		}
	);
}
if ( function_exists( 'register_deactivation_hook' ) ) {
	register_deactivation_hook(
		__FILE__,
		static function () {
			\Inklura\Backups\Plugin::instance()->on_deactivate();
		}
	);
}

// Boot once WordPress core helpers are available.
\Inklura\Backups\Plugin::instance()->boot();
