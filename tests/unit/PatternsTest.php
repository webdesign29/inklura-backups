<?php
/**
 * Unit tests for the 0.2.0 settings layer: exclude-pattern parsing + matching,
 * the integer clamp helper, and sanitization of the new keys (size caps,
 * exclude blob normalization, notify email, archive flags). WP-free.
 *
 * Run: php tests/unit/PatternsTest.php
 *
 * @package Inklura\Backups
 */

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../../src/Settings.php';

use Inklura\Backups\Settings;

$failures = 0;
$check    = function ( $cond, $label ) use ( &$failures ) {
	echo ( $cond ? '  ok   ' : '  FAIL ' ) . $label . "\n";
	if ( ! $cond ) {
		++$failures;
	}
};

// --- parse_patterns -------------------------------------------------------
$parsed = Settings::parse_patterns( "cache/*\n\n  *.log  \r\nfoo/bar\n" );
$check( $parsed === array( 'cache/*', '*.log', 'foo/bar' ), 'parse_patterns trims + drops blank lines (CRLF safe)' );
$check( array() === Settings::parse_patterns( "   \n\t\n" ), 'parse_patterns of whitespace-only is empty' );

// --- path_excluded --------------------------------------------------------
$pats = array( 'cache/*', '*.log', '2026/private/*' );
$check( Settings::path_excluded( 'cache/file.txt', $pats ), 'cache/* matches a direct child' );
$check( Settings::path_excluded( 'logs/app.log', $pats ), '*.log matches by basename anywhere' );
$check( Settings::path_excluded( '2026/private/secret.pdf', $pats ), 'nested glob matches' );
$check( ! Settings::path_excluded( '2026/public/photo.jpg', $pats ), 'non-matching path is not excluded' );
$check( ! Settings::path_excluded( 'cache.txt', array( 'cache/*' ) ), 'cache/* does not match a file named cache.txt' );
$check( Settings::path_excluded( 'a\\b\\x.log', array( '*.log' ) ), 'backslash paths normalized before matching' );
$check( ! Settings::path_excluded( 'anything', array() ), 'empty pattern list excludes nothing' );

// FNM_PATHNAME: a slash-bearing glob shouldn't have * cross a directory boundary.
$check( ! Settings::path_excluded( 'a/b/c.jpg', array( 'a/*' ) ), 'a/* does not cross into a/b/ (PATHNAME)' );
$check( Settings::path_excluded( 'a/b/c.jpg', array( 'a/*/*' ) ), 'a/*/* matches two levels deep' );

// --- clamp_int ------------------------------------------------------------
$check( 1 === Settings::clamp_int( 0, 1, 365, 7 ), 'clamp below min -> min' );
$check( 365 === Settings::clamp_int( 9999, 1, 365, 7 ), 'clamp above max -> max' );
$check( 7 === Settings::clamp_int( 'abc', 1, 365, 7 ), 'non-numeric -> fallback' );
$check( 0 === Settings::clamp_int( 0, 0, 100, 64 ), 'zero allowed when min is 0' );
$check( 42 === Settings::clamp_int( '42', 1, 365, 7 ), 'numeric string is accepted' );

// --- sanitize() of new keys ----------------------------------------------
ink_test_reset();
$s     = new Settings();
$clean = $s->sanitize(
	array(
		'zip_archive'         => '1',
		'zip_include_uploads' => 0,
		'zip_max_file_mb'     => '999999', // clamps to 4096
		'zip_max_total_mb'    => '-5',     // clamps to 0
		'uploads_exclude'     => "  a/*  \n\n b.log \n",
		'notify_enabled'      => 'yes',
		'notify_email'        => '  Admin@Example.com  ',
	)
);
$check( true === $clean['zip_archive'], 'zip_archive cast to bool' );
$check( false === $clean['zip_include_uploads'], 'zip_include_uploads cast to bool false' );
$check( 4096 === $clean['zip_max_file_mb'], 'zip_max_file_mb clamps to 4096' );
$check( 0 === $clean['zip_max_total_mb'], 'zip_max_total_mb clamps to 0 (disabled)' );
$check( "a/*\nb.log" === $clean['uploads_exclude'], 'uploads_exclude normalized (trim+dedupe blanks)' );
$check( true === $clean['notify_enabled'], 'notify_enabled cast to bool' );
$check( 'Admin@Example.com' === $clean['notify_email'], 'notify_email sanitized/trimmed' );

// A junk email becomes blank (=> falls back to admin email at read time).
$clean2 = $s->sanitize( array( 'notify_email' => 'not-an-email' ) );
$check( '' === $clean2['notify_email'], 'email without @ is blanked' );

// --- derived accessors round-trip through save() --------------------------
ink_test_reset();
$s = new Settings();
$s->save(
	array(
		'zip_archive'         => true,
		'zip_include_uploads' => true,
		'zip_max_file_mb'     => 10,
		'zip_max_total_mb'    => 100,
		'uploads_exclude'     => "cache/*\n*.log",
		'notify_enabled'      => true,
		'notify_email'        => 'ops@example.test',
	)
);
$check( $s->zip_archive() && $s->zip_include_uploads(), 'archive flags resolve true after save' );
$check( 10 * 1024 * 1024 === $s->zip_max_file_bytes(), 'zip_max_file_bytes converts MB->bytes' );
$check( 100 * 1024 * 1024 === $s->zip_max_total_bytes(), 'zip_max_total_bytes converts MB->bytes' );
$check( array( 'cache/*', '*.log' ) === $s->uploads_exclude_patterns(), 'uploads_exclude_patterns resolves' );
$check( $s->notify_enabled(), 'notify_enabled resolves true' );
$check( 'ops@example.test' === $s->notify_email(), 'notify_email resolves to saved value' );

// notify_email falls back to admin_email when blank.
ink_test_reset();
$GLOBALS['_ink_opts']['admin_email'] = 'fallback@example.test';
$s = new Settings();
$check( 'fallback@example.test' === $s->notify_email(), 'blank notify_email falls back to admin_email' );

// 0 caps mean "unlimited" -> 0 bytes (the planner treats 0 as off).
ink_test_reset();
$s = new Settings();
$s->save( array( 'zip_max_file_mb' => 0, 'zip_max_total_mb' => 0 ) );
$check( 0 === $s->zip_max_file_bytes() && 0 === $s->zip_max_total_bytes(), '0 MB cap => 0 bytes (unlimited)' );

echo $failures ? "\n$failures FAILED\n" : "\nall passed\n";
exit( $failures ? 1 : 0 );
