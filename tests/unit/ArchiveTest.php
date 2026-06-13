<?php
/**
 * Unit tests for the 0.2.0 archive layer in Store: zip entry-list planning
 * (exclude patterns + per-file / total size caps), real ZipArchive building,
 * sha256 checksums, integrity verification, and download-file validation
 * (incl. the new archive.zip whitelisting + traversal rejection). WP-free.
 *
 * Run: php tests/unit/ArchiveTest.php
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

// Isolated uploads/base dir for filesystem-touching assertions.
$GLOBALS['_ink_uploads'] = sys_get_temp_dir() . '/ink-archive-' . getmypid() . '-' . uniqid();

$settings = new Settings();
$store    = new Store( $settings );
$store->ensure_dir();

// MB helper for caps.
$mb = static function ( $n ) {
	return $n * 1024 * 1024;
};

// --- plan_zip_entries: metadata always kept, uploads subject to rules -------
$candidates = array(
	array( 'zip_path' => 'content.xml', 'abs' => '/x/content.xml', 'size' => 2048, 'is_upload' => false ),
	array( 'zip_path' => 'media-manifest.json', 'abs' => '/x/m.json', 'size' => 512, 'is_upload' => false ),
	array( 'zip_path' => 'uploads/2026/img-a.jpg', 'abs' => '/u/a.jpg', 'size' => $mb( 1 ), 'is_upload' => true ),
	array( 'zip_path' => 'uploads/2026/img-b.png', 'abs' => '/u/b.png', 'size' => $mb( 3 ), 'is_upload' => true ),
	array( 'zip_path' => 'uploads/cache/x.tmp', 'abs' => '/u/x.tmp', 'size' => 100, 'is_upload' => true ),
	array( 'zip_path' => 'uploads/huge.bin', 'abs' => '/u/huge.bin', 'size' => $mb( 50 ), 'is_upload' => true ),
);

// No caps, no excludes: everything is kept.
$plan = Store::plan_zip_entries( $candidates, array(), 0, 0 );
$check( count( $plan['entries'] ) === 6, 'no caps/excludes keeps all candidates' );
$check( 0 === count( $plan['skipped'] ), 'nothing skipped when unconstrained' );

// Exclude cache/*: drops the tmp file only (metadata never excluded).
$plan = Store::plan_zip_entries( $candidates, array( 'cache/*' ), 0, 0 );
$kept = array_map( static function ( $e ) { return $e['zip_path']; }, $plan['entries'] );
$check( ! in_array( 'uploads/cache/x.tmp', $kept, true ), 'exclude cache/* drops the cache file' );
$check( in_array( 'content.xml', $kept, true ), 'metadata kept despite excludes' );
$check( 1 === count( $plan['skipped'] ) && 'excluded' === $plan['skipped'][0]['reason'], 'skip reason is "excluded"' );

// Per-file cap of 5 MB: drops the 50 MB upload (too_large); metadata immune.
$plan = Store::plan_zip_entries( $candidates, array(), $mb( 5 ), 0 );
$kept = array_map( static function ( $e ) { return $e['zip_path']; }, $plan['entries'] );
$check( ! in_array( 'uploads/huge.bin', $kept, true ), 'per-file cap drops the oversized upload' );
$reasons = array_map( static function ( $s ) { return $s['reason']; }, $plan['skipped'] );
$check( in_array( 'too_large', $reasons, true ), 'oversized upload skipped with "too_large"' );

// Total cap of 4 MB across uploads: keeps img-a (1MB) but stops before img-b (3MB) would exceed.
// metadata (2.5KB) counts toward total but is never skipped.
$small = array(
	array( 'zip_path' => 'content.xml', 'abs' => '/x/content.xml', 'size' => 1000, 'is_upload' => false ),
	array( 'zip_path' => 'uploads/a', 'abs' => '/u/a', 'size' => $mb( 1 ), 'is_upload' => true ),
	array( 'zip_path' => 'uploads/b', 'abs' => '/u/b', 'size' => $mb( 3 ), 'is_upload' => true ),
	array( 'zip_path' => 'uploads/c', 'abs' => '/u/c', 'size' => $mb( 1 ), 'is_upload' => true ),
);
$plan = Store::plan_zip_entries( $small, array(), 0, $mb( 4 ) );
$kept = array_map( static function ( $e ) { return $e['zip_path']; }, $plan['entries'] );
$check( in_array( 'uploads/a', $kept, true ), 'total cap keeps the first upload under the cap' );
$check( ! in_array( 'uploads/b', $kept, true ), 'total cap skips the upload that would exceed it' );
// 'c' (1MB) still fits after b is skipped (1000 + 1MB + 1MB < 4MB).
$check( in_array( 'uploads/c', $kept, true ), 'total cap still admits a later small upload that fits' );
$reasons = array_map( static function ( $s ) { return $s['reason']; }, $plan['skipped'] );
$check( in_array( 'total_cap', $reasons, true ), 'over-cap upload skipped with "total_cap"' );

// bytes total reflects kept entries only.
$expect_bytes = 1000 + $mb( 1 ) + $mb( 1 );
$check( (int) $plan['bytes'] === $expect_bytes, 'plan bytes == sum of kept entry sizes' );

// --- real ZipArchive build + integrity -------------------------------------
if ( Store::zip_available() ) {
	$work = $GLOBALS['_ink_uploads'] . '/work';
	@mkdir( $work, 0755, true );
	file_put_contents( $work . '/content.xml', '<rss>hello</rss>' );
	file_put_contents( $work . '/data.json', '{"a":1}' );

	$entries = array(
		array( 'zip_path' => 'content.xml', 'abs' => $work . '/content.xml' ),
		array( 'zip_path' => 'sub/data.json', 'abs' => $work . '/data.json' ),
	);
	$zip_out = $work . '/archive.zip';
	$built   = $store->build_zip( $zip_out, $entries );
	$check( $built && is_file( $zip_out ), 'build_zip writes a real .zip' );

	// Re-open and check the entry list.
	$z = new ZipArchive();
	$z->open( $zip_out );
	$names = array();
	for ( $i = 0; $i < $z->numFiles; $i++ ) {
		$names[] = $z->getNameIndex( $i );
	}
	$z->close();
	sort( $names );
	$check( $names === array( 'content.xml', 'sub/data.json' ), 'zip contains exactly the planned entries' );

	// Checksums.
	$h1 = Store::file_sha256( $work . '/content.xml' );
	$check( is_string( $h1 ) && 64 === strlen( $h1 ), 'file_sha256 returns a 64-char hex digest' );
	$check( $h1 === hash( 'sha256', '<rss>hello</rss>' ), 'file_sha256 matches hash() of contents' );
	$check( null === Store::file_sha256( $work . '/nope.xml' ), 'file_sha256(missing) === null' );
} else {
	$check( false === $store->build_zip( '/tmp/x.zip', array() ), 'build_zip fails closed when ZipArchive missing' );
	echo "  note ZipArchive not available; some archive assertions skipped\n";
}

// --- integrity verification over the live store ----------------------------
$name = Store::dir_name();
$dir  = $store->base_dir() . '/' . $name;
@mkdir( $dir, 0755, true );
file_put_contents( $dir . '/content.xml', 'XML BODY' );
$good = array( 'content.xml' => hash( 'sha256', 'XML BODY' ) );
$check( 'ok' === $store->verify_integrity( $name, $good ), 'verify_integrity ok when checksum matches' );

$bad = array( 'content.xml' => hash( 'sha256', 'DIFFERENT' ) );
$check( 'modified' === $store->verify_integrity( $name, $bad ), 'verify_integrity modified on mismatch' );

$gone = array( 'archive.zip' => str_repeat( 'a', 64 ) );
$check( 'missing' === $store->verify_integrity( $name, $gone ), 'verify_integrity missing when file absent' );

$check( 'unknown' === $store->verify_integrity( $name, array() ), 'verify_integrity unknown with no checksums' );

// A traversal-y checksum key must never be honored as a real path.
$evil = array( '../../../etc/passwd' => str_repeat( 'a', 64 ) );
$check( 'modified' === $store->verify_integrity( $name, $evil ), 'traversal checksum key rejected (not ok)' );

// --- download-file whitelisting (incl. new archive.zip) --------------------
$check( Store::is_allowed_download_file( 'content.xml' ), 'content.xml is downloadable' );
$check( Store::is_allowed_download_file( 'media-manifest.json' ), 'manifest is downloadable' );
$check( Store::is_allowed_download_file( 'meta.json' ), 'meta.json is downloadable' );
$check( Store::is_allowed_download_file( 'archive.zip' ), 'archive.zip is downloadable' );
$check( ! Store::is_allowed_download_file( 'wp-config.php' ), 'arbitrary file is not downloadable' );
$check( ! Store::is_allowed_download_file( '../meta.json' ), 'traversal "../" rejected' );
$check( ! Store::is_allowed_download_file( 'sub/content.xml' ), 'nested path rejected' );
$check( ! Store::is_allowed_download_file( '' ), 'empty filename rejected' );

// download_path resolves archive.zip when present, rejects bad names/files.
file_put_contents( $dir . '/archive.zip', 'PK' );
$check( null !== $store->download_path( $name, 'archive.zip' ), 'download_path resolves archive.zip' );
$check( null === $store->download_path( $name, 'wp-config.php' ), 'download_path rejects non-whitelisted file' );
$check( null === $store->download_path( '../evil', 'content.xml' ), 'download_path rejects bad backup name' );

echo $failures ? "\n$failures FAILED\n" : "\nall passed\n";
exit( $failures ? 1 : 0 );
