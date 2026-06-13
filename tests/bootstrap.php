<?php
/**
 * Shared WP-free test bootstrap: minimal stubs of the WordPress functions the
 * plugin's testable code touches, plus an option / site-option store and a
 * faithful-enough action/filter registry.
 *
 * Tests set behavior via these globals:
 *   $GLOBALS['_ink_opts']      option store (array)
 *   $GLOBALS['_ink_netopts']   site-option store (array)
 *   $GLOBALS['_ink_st']        site-transient store (array)
 *   $GLOBALS['_ink_multisite'] bool
 *   $GLOBALS['_ink_home']      home_url base (string)
 *
 * @package Inklura\Backups
 */

defined( 'ABSPATH' ) || define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['_ink_opts']      = array();
$GLOBALS['_ink_netopts']   = array();
$GLOBALS['_ink_st']        = array();
$GLOBALS['_ink_filters']   = array();
$GLOBALS['_ink_multisite'] = false;
$GLOBALS['_ink_home']      = 'https://example.test';

/** Reset all mutable test state between scenarios. */
function ink_test_reset() {
	$GLOBALS['_ink_opts']      = array();
	$GLOBALS['_ink_netopts']   = array();
	$GLOBALS['_ink_st']        = array();
	$GLOBALS['_ink_filters']   = array();
	$GLOBALS['_ink_multisite'] = false;
	$GLOBALS['_ink_home']      = 'https://example.test';
}

if ( ! function_exists( 'get_option' ) ) {
	// --- options ---
	function get_option( $k, $d = false ) {
		return array_key_exists( $k, $GLOBALS['_ink_opts'] ) ? $GLOBALS['_ink_opts'][ $k ] : $d;
	}
	function update_option( $k, $v, $a = null ) {
		$GLOBALS['_ink_opts'][ $k ] = $v;
		return true;
	}
	function add_option( $k, $v ) {
		$GLOBALS['_ink_opts'][ $k ] = $v;
		return true;
	}
	function delete_option( $k ) {
		unset( $GLOBALS['_ink_opts'][ $k ] );
		return true;
	}
	function get_site_option( $k, $d = false ) {
		return array_key_exists( $k, $GLOBALS['_ink_netopts'] ) ? $GLOBALS['_ink_netopts'][ $k ] : $d;
	}
	function update_site_option( $k, $v ) {
		$GLOBALS['_ink_netopts'][ $k ] = $v;
		return true;
	}
	function delete_site_option( $k ) {
		unset( $GLOBALS['_ink_netopts'][ $k ] );
		return true;
	}

	// --- site transients (updater) ---
	function get_site_transient( $k ) {
		return array_key_exists( $k, $GLOBALS['_ink_st'] ) ? $GLOBALS['_ink_st'][ $k ] : false;
	}
	function set_site_transient( $k, $v, $ttl = 0 ) {
		$GLOBALS['_ink_st'][ $k ] = $v;
		return true;
	}
	function delete_site_transient( $k ) {
		unset( $GLOBALS['_ink_st'][ $k ] );
		return true;
	}

	// --- hooks (actions + filters share ONE registry, like WordPress) ---
	function add_filter( $tag, $cb, $prio = 10, $args = 1 ) {
		$GLOBALS['_ink_filters'][ $tag ][] = array( 'cb' => $cb, 'args' => (int) $args );
		return true;
	}
	function add_action( $tag, $cb, $prio = 10, $args = 1 ) {
		return add_filter( $tag, $cb, $prio, $args );
	}
	function do_action( $tag, ...$a ) {
		if ( empty( $GLOBALS['_ink_filters'][ $tag ] ) ) {
			return;
		}
		foreach ( $GLOBALS['_ink_filters'][ $tag ] as $h ) {
			call_user_func_array( $h['cb'], array_slice( $a, 0, $h['args'] ) );
		}
	}
	function apply_filters( $tag, $value, ...$a ) {
		if ( empty( $GLOBALS['_ink_filters'][ $tag ] ) ) {
			return $value;
		}
		foreach ( $GLOBALS['_ink_filters'][ $tag ] as $h ) {
			$all   = array_merge( array( $value ), $a );
			$value = call_user_func_array( $h['cb'], array_slice( $all, 0, $h['args'] ) );
		}
		return $value;
	}

	// --- environment ---
	function is_multisite() {
		return ! empty( $GLOBALS['_ink_multisite'] );
	}
	function home_url( $p = '/' ) {
		return rtrim( $GLOBALS['_ink_home'], '/' ) . $p;
	}
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component );
	}
	function get_current_blog_id() {
		return 1;
	}

	// --- sanitization / strings ---
	function untrailingslashit( $s ) {
		return rtrim( (string) $s, '/' );
	}
	function trailingslashit( $s ) {
		return rtrim( (string) $s, '/' ) . '/';
	}
	function wp_unslash( $v ) {
		return $v;
	}
	function sanitize_key( $s ) {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) );
	}
	function sanitize_text_field( $s ) {
		return trim( preg_replace( '/[\r\n\t]+/', ' ', (string) $s ) );
	}
	function wp_json_encode( $v ) {
		return json_encode( $v );
	}

	// --- filesystem helpers used by Store ---
	function wp_mkdir_p( $dir ) {
		if ( is_dir( $dir ) ) {
			return true;
		}
		return mkdir( $dir, 0755, true );
	}
	function wp_get_upload_dir() {
		$base = isset( $GLOBALS['_ink_uploads'] ) ? $GLOBALS['_ink_uploads'] : sys_get_temp_dir() . '/ink-uploads-' . getmypid();
		return array(
			'basedir' => $base,
			'baseurl' => 'https://example.test/wp-content/uploads',
		);
	}
	function current_time( $type ) {
		return 'timestamp' === $type ? time() : gmdate( 'Y-m-d H:i:s' );
	}
}
