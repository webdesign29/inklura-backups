<?php
/**
 * Unit tests for the Store: retention pruning logic, backup directory-name /
 * timestamp formatting + validation, and path-safety (no traversal). WP-free.
 *
 * Run: php tests/unit/StoreTest.php
 *
 * @package Inklura\Backups
 */

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../../src/Settings.php';
require __DIR__ . '/../../src/Store.php';

use Inklura\Backups\Settings;
use Inklura\Backups\Store;

$failures = 0;
$check    = function ( $cond, $label ) use ( &$failures ) {
	echo ( $cond ? '  ok   ' : '  FAIL ' ) . $label . "\n";
	if ( ! $cond ) {
		++$failures;
	}
};

// Use a unique uploads dir for filesystem-touching assertions.
$GLOBALS['_ink_uploads'] = sys_get_temp_dir() . '/ink-store-' . getmypid() . '-' . uniqid();

$settings = new Settings();
$store    = new Store( $settings );

// --- dir name + timestamp formatting -------------------------------------
$ts   = gmmktime( 14, 25, 1, 6, 13, 2026 );
$name = Store::dir_name( $ts );
$check( '2026-06-13-142501' === $name, 'dir_name formats Y-m-d-His from a timestamp' );
$check( Store::is_valid_dir_name( '2026-06-13-142501' ), 'valid dir name accepted' );
$check( ! Store::is_valid_dir_name( '2026-6-13-142501' ), 'short month rejected' );
$check( ! Store::is_valid_dir_name( '../etc/passwd' ), 'traversal name rejected' );
$check( ! Store::is_valid_dir_name( '2026-06-13-142501/..' ), 'name with slash rejected' );
$check( ! Store::is_valid_dir_name( 'notabackup' ), 'arbitrary string rejected' );

// Round-trip: name -> timestamp -> name.
$back = $store->name_to_timestamp( $name );
$check( $back === $ts, 'name_to_timestamp round-trips dir_name' );
$check( 0 === $store->name_to_timestamp( 'bogus' ), 'name_to_timestamp(bogus) === 0' );

// --- retention pruning (pure) --------------------------------------------
$names = array(
	'2026-06-01-000000',
	'2026-06-05-000000',
	'2026-06-03-000000',
	'2026-06-10-000000',
	'2026-06-07-000000',
);

$prune3 = Store::names_to_prune( $names, 3 );
sort( $prune3 );
$check(
	$prune3 === array( '2026-06-01-000000', '2026-06-03-000000' ),
	'keep last 3 prunes the 2 oldest'
);

$prune_all_kept = Store::names_to_prune( $names, 5 );
$check( array() === $prune_all_kept, 'retention >= count prunes nothing' );

$prune_more = Store::names_to_prune( $names, 10 );
$check( array() === $prune_more, 'retention > count prunes nothing' );

$prune1 = Store::names_to_prune( $names, 1 );
$check( count( $prune1 ) === 4, 'keep last 1 prunes 4' );
$check( ! in_array( '2026-06-10-000000', $prune1, true ), 'newest is never pruned' );

$prune0 = Store::names_to_prune( $names, 0 );
$check( count( $prune0 ) === 4, 'retention 0 is clamped to 1 (prunes 4)' );

// Junk entries are ignored for pruning.
$with_junk = array_merge( $names, array( 'README', '..', 'index.html' ) );
$prune_junk = Store::names_to_prune( $with_junk, 3 );
$check( count( $prune_junk ) === 2, 'invalid names are not counted/pruned' );

// --- path safety ----------------------------------------------------------
$base = $store->base_dir();
$check( false !== strpos( $base, 'inklura-backups' ), 'base_dir lives under the inklura-backups subdir' );

$inside = $base . '/2026-06-13-142501/content.xml';
$check( $store->is_inside_base( $inside ), 'a path under base is inside' );
$check( ! $store->is_inside_base( $base . '/../../../etc/passwd' ), 'traversal path is not inside' );
$check( ! $store->is_inside_base( '/etc/passwd' ), 'absolute outside path is not inside' );

// download_path validation.
$check( null === $store->download_path( 'bogus', 'content.xml' ), 'download_path rejects bad name' );
$check( null === $store->download_path( '2026-06-13-142501', 'wp-config.php' ), 'download_path rejects non-whitelisted file' );

// --- normalize (pure) -----------------------------------------------------
$check( '/a/b/c' === $store->normalize( '/a/b/./c' ), 'normalize collapses .' );
$check( '/a/c' === $store->normalize( '/a/b/../c' ), 'normalize collapses ..' );
$check( '/a/b' === $store->normalize( '/a//b/' ), 'normalize collapses duplicate slashes' );

echo $failures ? "\n$failures FAILED\n" : "\nall passed\n";
exit( $failures ? 1 : 0 );
