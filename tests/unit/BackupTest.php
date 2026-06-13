<?php
/**
 * Unit tests for the Backup runner's pure-ish bits: WXR (content.xml)
 * well-formedness via the fallback builder, the download Content-Type mapping
 * (incl. the new archive.zip), and CDATA escaping of nasty content. WP-free.
 *
 * Run: php tests/unit/BackupTest.php
 *
 * @package Inklura\Backups
 */

require __DIR__ . '/../bootstrap.php';

// Constants the entry file would define.
defined( 'INKLURA_BACKUPS_VERSION' ) || define( 'INKLURA_BACKUPS_VERSION', '0.2.0' );
defined( 'INKLURA_BACKUPS_FILE' ) || define( 'INKLURA_BACKUPS_FILE', '/wp/wp-content/plugins/inklura-backups/inklura-backups.php' );
defined( 'INKLURA_BACKUPS_IS_MU' ) || define( 'INKLURA_BACKUPS_IS_MU', false );

if ( ! function_exists( 'plugin_basename' ) ) {
	function plugin_basename( $file ) {
		$parts = explode( '/', $file );
		$n     = count( $parts );
		return $n >= 2 ? $parts[ $n - 2 ] . '/' . $parts[ $n - 1 ] : $file;
	}
}

require __DIR__ . '/../../src/Settings.php';
require __DIR__ . '/../../src/Store.php';
require __DIR__ . '/../../src/Plugin.php';
require __DIR__ . '/../../src/Backup.php';

use Inklura\Backups\Settings;
use Inklura\Backups\Plugin;
use Inklura\Backups\Backup;
use Inklura\Backups\Store;

$failures = 0;
$check    = function ( $cond, $label ) use ( &$failures ) {
	echo ( $cond ? '  ok   ' : '  FAIL ' ) . $label . "\n";
	if ( ! $cond ) {
		++$failures;
	}
};

$GLOBALS['_ink_uploads'] = sys_get_temp_dir() . '/ink-backup-' . getmypid() . '-' . uniqid();

$settings = new Settings();
$backup   = new Backup( $settings, Plugin::instance() );

// --- WXR well-formedness: empty (no post types) ---------------------------
$xml = $backup->generate_wxr( array() );
$dom = new DOMDocument();
$ok  = @$dom->loadXML( $xml );
$check( false !== $ok, 'empty WXR is well-formed XML' );
$check( false !== strpos( $xml, '<wp:wxr_version>1.2</wp:wxr_version>' ), 'WXR advertises wxr_version 1.2' );
$check( false !== strpos( $xml, '<rss' ) && false !== strpos( $xml, '</rss>' ), 'WXR has an rss root element' );

// --- WXR well-formedness: with posts (fallback builder) -------------------
$GLOBALS['_ink_posts'] = array(
	(object) array(
		'ID'            => 12,
		'post_title'    => 'Hello & <world> "quotes"',
		'post_content'  => 'Body with ]]> a CDATA terminator and <b>html</b> & ampersand.',
		'post_excerpt'  => '',
		'post_date'     => '2026-06-13 10:00:00',
		'post_date_gmt' => '2026-06-13 08:00:00',
		'post_name'     => 'hello-world',
		'post_status'   => 'publish',
		'post_type'     => 'post',
		'post_author'   => 1,
	),
	(object) array(
		'ID'            => 13,
		'post_title'    => 'Page with émojis 🎉 and €',
		'post_content'  => 'Accentué conténu — with an unclosed < bracket and & symbols.',
		'post_excerpt'  => 'Short.',
		'post_date'     => '2026-06-10 09:00:00',
		'post_date_gmt' => '2026-06-10 07:00:00',
		'post_name'     => 'page-emoji',
		'post_status'   => 'draft',
		'post_type'     => 'page',
		'post_author'   => 1,
	),
);

// Force the fallback builder (core export_wp() isn't present in this WP-free run).
$xml2 = $backup->generate_wxr( array( 'post', 'page' ) );
$dom2 = new DOMDocument();
$ok2  = @$dom2->loadXML( $xml2 );
$check( false !== $ok2, 'WXR with hostile post content is still well-formed XML' );

// The DOM should expose two items with the right ids, regardless of the nasty content.
$items = $dom2->getElementsByTagName( 'item' );
$check( 2 === $items->length, 'WXR contains exactly the two exported items' );
$check( false !== strpos( $xml2, '<wp:post_id>12</wp:post_id>' ), 'post id 12 present' );
$check( false !== strpos( $xml2, '<wp:post_id>13</wp:post_id>' ), 'post id 13 present' );

// The CDATA terminator in content must be escaped so it doesn't break the doc.
$check( false === strpos( $xml2, 'a CDATA terminator and <b>html</b>' )
	|| false !== strpos( $xml2, ']]]]><![CDATA[>' ), 'nested CDATA terminator is split-escaped' );

// Round-trip a known value out of the DOM to prove content survived.
$found_title = false;
foreach ( $dom2->getElementsByTagName( 'title' ) as $t ) {
	if ( false !== strpos( $t->textContent, 'Hello & <world>' ) ) {
		$found_title = true;
	}
}
$check( $found_title, 'hostile title round-trips through CDATA into the DOM' );

// --- download Content-Type mapping ----------------------------------------
$check( 'application/zip' === Backup::download_mime( Store::ARCHIVE ), 'archive.zip => application/zip' );
$check( 'application/json' === Backup::download_mime( 'meta.json' ), 'meta.json => application/json' );
$check( 'application/json' === Backup::download_mime( 'media-manifest.json' ), 'manifest => application/json' );
$check( 'application/xml' === Backup::download_mime( 'content.xml' ), 'content.xml => application/xml' );

// --- download filename validation (delegates to Store whitelist) ----------
$check( Store::is_allowed_download_file( Store::ARCHIVE ), 'archive.zip is an allowed download' );
$check( ! Store::is_allowed_download_file( '../../wp-config.php' ), 'traversal download name rejected' );

echo $failures ? "\n$failures FAILED\n" : "\nall passed\n";
exit( $failures ? 1 : 0 );
