<?php
/**
 * Unit tests for Settings: sanitization, resolution (defaults ⊕ network ⊕ blog),
 * and the derived helpers (frequency clamp, retention clamp, post types). WP-free.
 *
 * Run: php tests/unit/SettingsTest.php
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

// --- defaults -------------------------------------------------------------
ink_test_reset();
$s = new Settings();
$check( 'daily' === $s->frequency(), 'default frequency is daily' );
$check( 7 === $s->retention(), 'default retention is 7' );
$check( $s->include_posts() && $s->include_pages(), 'posts + pages included by default' );
$check( $s->include_media_manifest(), 'media manifest included by default' );
$check( ! $s->use_queue(), 'queue offload off by default' );
$check( array( 'post', 'page' ) === $s->export_post_types(), 'default export types = post, page' );

// --- sanitization ---------------------------------------------------------
ink_test_reset();
$s     = new Settings();
$clean = $s->sanitize(
	array(
		'frequency'  => 'hourly',     // not allowed -> daily
		'retention'  => '0',          // clamp up to 1
		'include_posts' => '1',
		'unknown'    => 'dropme',
	)
);
$check( 'daily' === $clean['frequency'], 'invalid frequency falls back to daily' );
$check( 1 === $clean['retention'], 'retention 0 clamps to 1' );
$check( true === $clean['include_posts'], 'include_posts cast to bool true' );
$check( ! array_key_exists( 'unknown', $clean ), 'unknown keys are dropped' );

$clean2 = $s->sanitize( array( 'retention' => 9999 ) );
$check( 365 === $clean2['retention'], 'retention clamps to 365 max' );

$clean3 = $s->sanitize( array( 'frequency' => 'weekly' ) );
$check( 'weekly' === $clean3['frequency'], 'weekly is allowed' );

// --- blog save + resolution ----------------------------------------------
ink_test_reset();
$s = new Settings();
$s->save(
	array(
		'frequency'              => 'weekly',
		'retention'             => 3,
		'include_posts'          => true,
		'include_pages'          => false,
		'include_media_manifest' => false,
		'use_queue'              => true,
	)
);
$check( 'weekly' === $s->frequency(), 'saved frequency resolves' );
$check( 3 === $s->retention(), 'saved retention resolves' );
$check( $s->include_posts() && ! $s->include_pages(), 'pages excluded after save' );
$check( array( 'post' ) === $s->export_post_types(), 'export types reflect includes (post only)' );
$check( $s->use_queue(), 'queue offload resolves true' );

// --- network overlay (multisite): blog overrides network overrides defaults
ink_test_reset();
$GLOBALS['_ink_multisite'] = true;
$s = new Settings();
$s->save_network(
	array(
		'frequency' => 'weekly',
		'retention' => 14,
	)
);
$check( 'weekly' === $s->frequency(), 'network default applies when blog is silent' );
$check( 14 === $s->retention(), 'network retention applies when blog is silent' );

// Blog override wins over network.
$s->save( array( 'retention' => 2 ) );
$check( 2 === $s->retention(), 'blog override beats network default' );
$check( 'weekly' === $s->frequency(), 'network default still applies for un-overridden key' );

echo $failures ? "\n$failures FAILED\n" : "\nall passed\n";
exit( $failures ? 1 : 0 );
