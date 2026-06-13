<?php
/**
 * Plugin bootstrap: wires the feature modules (Settings, Admin, Backup runner,
 * Store, Updater) and owns the cron schedule + activation/deactivation.
 *
 * @package Inklura\Backups
 */

namespace Inklura\Backups;

defined( 'ABSPATH' ) || exit;

/**
 * Singleton orchestrator.
 *
 * Modules are small classes exposing register(). The Backup runner is always
 * booted (it owns the cron callback + admin-post handlers, which must exist on
 * every request type — admin, cron, and admin-post). The admin UI is booted
 * only where it can do something (admin requests / WP-CLI). The Updater is
 * booted only for normal-plugin installs in admin/CLI/cron.
 */
final class Plugin {

	const CRON_HOOK = 'inklura_backups_run';

	/** @var Plugin|null */
	private static $instance = null;

	/** @var Settings */
	private $settings;

	/** @var array<string,object> Booted module instances, keyed by slug. */
	private $modules = array();

	/** @var bool */
	private $booted = false;

	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {}

	public function settings(): Settings {
		if ( null === $this->settings ) {
			$this->settings = new Settings();
		}
		return $this->settings;
	}

	/**
	 * Module instance accessor.
	 *
	 * @param string $slug Module slug, e.g. 'backup'.
	 * @return object|null
	 */
	public function module( string $slug ) {
		return isset( $this->modules[ $slug ] ) ? $this->modules[ $slug ] : null;
	}

	/**
	 * Boot everything. Safe to call once; subsequent calls no-op.
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		// Master kill switch (wp-config: define('INKLURA_BACKUPS_ENABLE', false);).
		if ( defined( 'INKLURA_BACKUPS_ENABLE' ) && ! INKLURA_BACKUPS_ENABLE ) {
			return;
		}

		$this->settings();

		$want_admin_ui = is_admin() || ( defined( 'WP_CLI' ) && WP_CLI );
		$doing_cron    = function_exists( 'wp_doing_cron' ) && wp_doing_cron();

		// The Backup runner is always booted: it registers the cron callback,
		// the admin-post "backup now"/download/delete handlers, and the cron
		// (re)scheduler — all of which must be wired regardless of request type.
		$this->boot_module( 'backup', Backup::class );

		if ( $want_admin_ui ) {
			$this->boot_module( 'admin', Admin::class );
			if ( is_multisite() ) {
				$this->boot_module( 'network', Network::class );
			}
		}

		// Auto-updates for normal-plugin installs only (must-use installs update
		// out of band). Needed in admin/CLI and during cron update checks.
		if ( ! INKLURA_BACKUPS_IS_MU && ( $want_admin_ui || $doing_cron ) ) {
			$this->boot_module( 'updater', Updater::class );
		}

		/**
		 * Fires after Inklura Backups has booted its modules.
		 *
		 * @param Plugin $plugin The plugin instance.
		 */
		do_action( 'inklura/backups/booted', $this );
	}

	/**
	 * Instantiate a module, call register(), and track it.
	 *
	 * @param string $slug  Module slug.
	 * @param string $class Fully-qualified class name.
	 */
	private function boot_module( string $slug, string $class ): void {
		if ( ! class_exists( $class ) ) {
			return;
		}
		$module = new $class( $this->settings(), $this );
		if ( method_exists( $module, 'register' ) ) {
			$module->register();
		}
		$this->modules[ $slug ] = $module;
	}

	/**
	 * Activation: prepare the current blog's backups dir + schedule cron.
	 * On multisite network activation, do it for every blog.
	 */
	public function on_activate(): void {
		if ( is_multisite() ) {
			$site_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);
			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				$this->activate_current_blog();
				restore_current_blog();
			}
			return;
		}
		$this->activate_current_blog();
	}

	/** Per-blog activation work. */
	private function activate_current_blog(): void {
		$store = new Store( $this->settings() );
		$store->ensure_dir();
		$this->reschedule_cron();
	}

	/**
	 * Deactivation: clear our scheduled event(s). Does not delete backups.
	 */
	public function on_deactivate(): void {
		if ( is_multisite() ) {
			$site_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);
			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				$this->unschedule_cron();
				restore_current_blog();
			}
			return;
		}
		$this->unschedule_cron();
	}

	/**
	 * (Re)align the wp-cron schedule with the configured frequency. Idempotent:
	 * safe to call on every admin load. Clears the event when frequency is off.
	 */
	public function reschedule_cron(): void {
		$frequency = $this->settings()->frequency();
		$existing  = wp_next_scheduled( self::CRON_HOOK );

		if ( 'off' === $frequency ) {
			if ( false !== $existing ) {
				$this->unschedule_cron();
			}
			return;
		}

		// If the recurrence changed, reschedule.
		if ( false !== $existing ) {
			$current = wp_get_schedule( self::CRON_HOOK );
			if ( $current === $frequency ) {
				return;
			}
			$this->unschedule_cron();
		}

		wp_schedule_event( time() + 300, $frequency, self::CRON_HOOK );
	}

	/** Remove every scheduled instance of our cron hook on this blog. */
	public function unschedule_cron(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}
}
