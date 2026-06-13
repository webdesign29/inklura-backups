<?php
/**
 * Uninstall cleanup: remove the options Inklura Backups creates, clear its cron,
 * and (optionally) delete the backups directory.
 *
 * Runs only when the plugin is deleted via the WordPress admin (normal-plugin
 * install). For must-use installs, removal is handled out of band.
 *
 * To preserve generated backups on uninstall, define this in wp-config.php:
 *   define( 'INKLURA_BACKUPS_KEEP_FILES_ON_UNINSTALL', true );
 *
 * @package Inklura\Backups
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Per-blog cleanup: options, cron, and (unless preserved) the backups dir.
 *
 * @return void
 */
function inklura_backups_uninstall_blog() {
	delete_option( 'inklura_backups_settings' );
	wp_clear_scheduled_hook( 'inklura_backups_run' );

	$keep = defined( 'INKLURA_BACKUPS_KEEP_FILES_ON_UNINSTALL' ) && INKLURA_BACKUPS_KEEP_FILES_ON_UNINSTALL;
	if ( $keep ) {
		return;
	}

	$uploads = wp_get_upload_dir();
	if ( empty( $uploads['basedir'] ) ) {
		return;
	}
	$dir = rtrim( (string) $uploads['basedir'], '/\\' ) . '/inklura-backups';
	inklura_backups_rmrf( $dir );
}

/**
 * Recursively remove a directory tree. Guards against acting outside the
 * uploads basedir.
 *
 * @param string $dir Absolute directory.
 * @return void
 */
function inklura_backups_rmrf( $dir ) {
	if ( ! is_string( $dir ) || '' === $dir || ! is_dir( $dir ) ) {
		return;
	}
	// Only ever delete a directory literally named "inklura-backups".
	if ( 'inklura-backups' !== basename( $dir ) ) {
		return;
	}
	$items = scandir( $dir );
	if ( false === $items ) {
		return;
	}
	foreach ( $items as $item ) {
		if ( '.' === $item || '..' === $item ) {
			continue;
		}
		$path = $dir . '/' . $item;
		if ( is_dir( $path ) ) {
			inklura_backups_rmrf_inner( $path );
		} else {
			@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
	}
	@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
}

/**
 * Inner recursive removal (no name guard; only reached from within the guarded
 * top-level dir).
 *
 * @param string $dir Absolute directory.
 * @return void
 */
function inklura_backups_rmrf_inner( $dir ) {
	$items = scandir( $dir );
	if ( false === $items ) {
		return;
	}
	foreach ( $items as $item ) {
		if ( '.' === $item || '..' === $item ) {
			continue;
		}
		$path = $dir . '/' . $item;
		if ( is_dir( $path ) ) {
			inklura_backups_rmrf_inner( $path );
		} else {
			@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
	}
	@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
}

if ( is_multisite() ) {
	// number => 0 = no limit, so large networks are fully cleaned.
	$inklura_backups_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $inklura_backups_site_ids as $inklura_backups_site_id ) {
		switch_to_blog( (int) $inklura_backups_site_id );
		inklura_backups_uninstall_blog();
		restore_current_blog();
	}
	// Network-wide defaults (a site option, not per-blog).
	delete_site_option( 'inklura_backups_network_settings' );
	delete_site_transient( 'inklura_backups_update_manifest' );
} else {
	inklura_backups_uninstall_blog();
	delete_site_transient( 'inklura_backups_update_manifest' );
}
