<?php
/**
 * Unit tests for the self-hosted updater: version comparison + how it populates
 * the update_plugins transient and the plugins_api details object. WP-free.
 *
 * Run: php tests/unit/UpdaterTest.php
 *
 * @package Inklura\Backups
 */

require __DIR__ . '/../bootstrap.php';

// Constants the plugin entry file would normally define.
defined( 'INKLURA_BACKUPS_FILE' ) || define( 'INKLURA_BACKUPS_FILE', '/wp/wp-content/plugins/inklura-backups/inklura-backups.php' );
defined( 'INKLURA_BACKUPS_VERSION' ) || define( 'INKLURA_BACKUPS_VERSION', '0.1.0' );
defined( 'INKLURA_BACKUPS_IS_MU' ) || define( 'INKLURA_BACKUPS_IS_MU', false );

// Extra WP stubs the Updater needs.
if ( ! function_exists( 'plugin_basename' ) ) {
	function plugin_basename( $file ) {
		// .../plugins/inklura-backups/inklura-backups.php → inklura-backups/inklura-backups.php
		$parts = explode( '/', $file );
		$n     = count( $parts );
		return $n >= 2 ? $parts[ $n - 2 ] . '/' . $parts[ $n - 1 ] : $file;
	}
}

// Drive manifest() without HTTP: stub wp_remote_get + helpers.
$GLOBALS['_ink_http'] = null; // set per-scenario: array('code'=>int,'body'=>string)
if ( ! function_exists( 'wp_remote_get' ) ) {
	function wp_remote_get( $url, $args = array() ) {
		return $GLOBALS['_ink_http'];
	}
	function is_wp_error( $thing ) {
		return $thing instanceof \WP_Error;
	}
	function wp_remote_retrieve_response_code( $res ) {
		return is_array( $res ) ? ( $res['code'] ?? 0 ) : 0;
	}
	function wp_remote_retrieve_body( $res ) {
		return is_array( $res ) ? ( $res['body'] ?? '' ) : '';
	}
}

require __DIR__ . '/../../src/Settings.php';
require __DIR__ . '/../../src/Plugin.php';
require __DIR__ . '/../../src/Updater.php';

use Inklura\Backups\Settings;
use Inklura\Backups\Plugin;
use Inklura\Backups\Updater;

$failures = 0;
$check    = function ( $cond, $label ) use ( &$failures ) {
	echo ( $cond ? '  ok   ' : '  FAIL ' ) . $label . "\n";
	if ( ! $cond ) {
		++$failures;
	}
};

$make = function ( $version ) {
	$GLOBALS['_ink_st']   = array(); // clear cached manifest
	$GLOBALS['_ink_http'] = array(
		'code' => 200,
		'body' => json_encode(
			array(
				'name'         => 'Inklura Backups',
				'slug'         => 'inklura-backups',
				'version'      => $version,
				'download_url' => 'https://wp-plugins.inklura.fr/dl/inklura-backups.zip',
				'homepage'     => 'https://github.com/webdesign29/inklura-backups',
				'requires'     => '5.8',
				'tested'       => '6.5',
				'requires_php' => '7.4',
				'sections'     => array( 'changelog' => 'Stuff.' ),
			)
		),
	);
	return new Updater( new Settings(), Plugin::instance() );
};

// --- newer version → injected into ->response ----------------------------
$u = $make( '0.2.0' );
$t = $u->inject_update( new stdClass() );
$check( isset( $t->response['inklura-backups/inklura-backups.php'] ), 'newer version populates ->response' );
$item = $t->response['inklura-backups/inklura-backups.php'];
$check( '0.2.0' === $item->new_version, 'new_version is the manifest version' );
$check( 'inklura-backups' === $item->slug, 'item slug is inklura-backups' );
$check( false !== strpos( $item->package, '.zip' ), 'package points at the download url' );

// --- same/older version → no_update --------------------------------------
$u = $make( '0.1.0' );
$t = $u->inject_update( new stdClass() );
$check( ! isset( $t->response['inklura-backups/inklura-backups.php'] ), 'equal version not in ->response' );
$check( isset( $t->no_update['inklura-backups/inklura-backups.php'] ), 'equal version surfaced in ->no_update' );

// --- plugins_api details for our slug ------------------------------------
$u    = $make( '0.3.0' );
$args = (object) array( 'slug' => 'inklura-backups' );
$info = $u->plugin_info( false, 'plugin_information', $args );
$check( is_object( $info ) && '0.3.0' === $info->version, 'plugin_info returns details for our slug' );
$check( 'https://wp-plugins.inklura.fr/dl/inklura-backups.zip' === $info->download_link, 'download_link populated' );

// Other slugs are ignored.
$other = $u->plugin_info( 'KEEP', 'plugin_information', (object) array( 'slug' => 'something-else' ) );
$check( 'KEEP' === $other, 'plugin_info passes through other slugs' );

// --- manifest failure is fail-open ---------------------------------------
$GLOBALS['_ink_st']   = array();
$GLOBALS['_ink_http'] = array( 'code' => 500, 'body' => '' );
$u = new Updater( new Settings(), Plugin::instance() );
$t = $u->inject_update( new stdClass() );
$check( ! isset( $t->response ) || empty( $t->response ), 'failed manifest injects nothing (fail-open)' );

echo $failures ? "\n$failures FAILED\n" : "\nall passed\n";
exit( $failures ? 1 : 0 );
