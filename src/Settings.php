<?php
/**
 * Settings: resolves and persists the plugin's per-blog options, with a small
 * sanitization layer. On multisite, network defaults (set via the Network page)
 * apply when a blog hasn't overridden a value.
 *
 * Options (per blog, autoloaded):
 *   inklura_backups_settings = array(
 *     frequency  => 'daily'|'weekly'|'off',
 *     retention  => int >= 1,
 *     include_posts => bool,
 *     include_pages => bool,
 *     include_media_manifest => bool,
 *     use_queue  => bool,    // offload heavy export to bext queue if reachable
 *     zip_archive      => bool,   // also package each backup as a single .zip
 *     zip_include_uploads => bool, // include actual upload files in the .zip
 *     zip_max_file_mb  => int,    // skip individual upload files larger than this
 *     zip_max_total_mb => int,    // stop adding uploads once the archive exceeds this
 *     uploads_exclude  => string, // newline-separated glob patterns to skip
 *     notify_enabled   => bool,   // email on backup completion (success/fail)
 *     notify_email     => string, // recipient (empty => site admin email)
 *   )
 *
 * @package Inklura\Backups
 */

namespace Inklura\Backups;

defined( 'ABSPATH' ) || exit;

class Settings {

	const OPTION         = 'inklura_backups_settings';
	const NETWORK_OPTION = 'inklura_backups_network_settings';

	/** @var array<string,mixed>|null Per-request cache (blog-scoped). */
	private $cache = null;

	/**
	 * Hard defaults, used when neither blog nor network supplies a value.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults(): array {
		return array(
			'frequency'              => 'daily',
			'retention'             => 7,
			'include_posts'          => true,
			'include_pages'          => true,
			'include_media_manifest' => true,
			'use_queue'              => false,
			'zip_archive'            => true,
			'zip_include_uploads'    => false,
			'zip_max_file_mb'        => 64,
			'zip_max_total_mb'       => 512,
			'uploads_exclude'        => '',
			'notify_enabled'         => false,
			'notify_email'           => '',
		);
	}

	/**
	 * Allowed cron frequency values mapped to their recurrence schedule slug.
	 * 'off' is special-cased (no schedule).
	 *
	 * @return array<string,string>
	 */
	public static function frequencies(): array {
		return array(
			'off'    => 'off',
			'daily'  => 'daily',
			'weekly' => 'weekly',
		);
	}

	/**
	 * Resolved settings for the current blog: hard defaults, overlaid with
	 * network defaults (multisite), overlaid with this blog's stored values.
	 *
	 * @return array<string,mixed>
	 */
	public function all(): array {
		if ( is_array( $this->cache ) ) {
			return $this->cache;
		}

		$resolved = self::defaults();

		if ( is_multisite() ) {
			$net = get_site_option( self::NETWORK_OPTION, array() );
			if ( is_array( $net ) ) {
				$resolved = array_merge( $resolved, $this->sanitize( $net ) );
			}
		}

		$blog = get_option( self::OPTION, array() );
		if ( is_array( $blog ) && ! empty( $blog ) ) {
			$resolved = array_merge( $resolved, $this->sanitize( $blog ) );
		}

		/**
		 * Filter the fully-resolved settings.
		 *
		 * @param array<string,mixed> $resolved Resolved settings.
		 */
		$resolved    = (array) apply_filters( 'inklura/backups/settings', $resolved );
		$this->cache = $resolved;
		return $resolved;
	}

	/**
	 * One resolved value.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Fallback if missing.
	 * @return mixed
	 */
	public function get( string $key, $default = null ) {
		$all = $this->all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	public function frequency(): string {
		$f     = (string) $this->get( 'frequency', 'daily' );
		$allow = self::frequencies();
		return isset( $allow[ $f ] ) ? $f : 'daily';
	}

	public function retention(): int {
		$n = (int) $this->get( 'retention', 7 );
		return $n < 1 ? 1 : $n;
	}

	public function include_posts(): bool {
		return (bool) $this->get( 'include_posts', true );
	}

	public function include_pages(): bool {
		return (bool) $this->get( 'include_pages', true );
	}

	public function include_media_manifest(): bool {
		return (bool) $this->get( 'include_media_manifest', true );
	}

	public function use_queue(): bool {
		return (bool) $this->get( 'use_queue', false );
	}

	public function zip_archive(): bool {
		return (bool) $this->get( 'zip_archive', true );
	}

	public function zip_include_uploads(): bool {
		return (bool) $this->get( 'zip_include_uploads', false );
	}

	/** Per-file upload size cap, in bytes (0 = unlimited). */
	public function zip_max_file_bytes(): int {
		$mb = (int) $this->get( 'zip_max_file_mb', 64 );
		return $mb > 0 ? $mb * 1024 * 1024 : 0;
	}

	/** Total archive size cap for uploads, in bytes (0 = unlimited). */
	public function zip_max_total_bytes(): int {
		$mb = (int) $this->get( 'zip_max_total_mb', 512 );
		return $mb > 0 ? $mb * 1024 * 1024 : 0;
	}

	/**
	 * Raw, newline-separated uploads-exclude patterns as a trimmed array of
	 * non-empty glob patterns.
	 *
	 * @return string[]
	 */
	public function uploads_exclude_patterns(): array {
		$raw = (string) $this->get( 'uploads_exclude', '' );
		return self::parse_patterns( $raw );
	}

	public function notify_enabled(): bool {
		return (bool) $this->get( 'notify_enabled', false );
	}

	/**
	 * Notification recipient. Falls back to the site admin email when unset.
	 *
	 * @return string
	 */
	public function notify_email(): string {
		$email = (string) $this->get( 'notify_email', '' );
		if ( '' === $email && function_exists( 'get_option' ) ) {
			$email = (string) get_option( 'admin_email', '' );
		}
		return $email;
	}

	/**
	 * Split a newline-separated pattern blob into trimmed, non-empty patterns.
	 * Pure helper so it can be unit-tested and reused by the matcher.
	 *
	 * @param string $raw Newline-separated patterns.
	 * @return string[]
	 */
	public static function parse_patterns( string $raw ): array {
		$lines = preg_split( '/\r\n|\r|\n/', $raw );
		$out   = array();
		if ( is_array( $lines ) ) {
			foreach ( $lines as $line ) {
				$line = trim( $line );
				if ( '' !== $line ) {
					$out[] = $line;
				}
			}
		}
		return $out;
	}

	/**
	 * True if a forward-slashed relative path matches any of the given glob
	 * patterns. Patterns without a slash match against the path's basename too,
	 * so "*.log" matches "a/b/c.log". Pure + WP-free for unit testing.
	 *
	 * @param string   $relpath  Forward-slashed relative path.
	 * @param string[] $patterns Glob patterns.
	 * @return bool
	 */
	public static function path_excluded( string $relpath, array $patterns ): bool {
		$relpath  = str_replace( '\\', '/', $relpath );
		$basename = basename( $relpath );
		foreach ( $patterns as $pattern ) {
			$pattern = str_replace( '\\', '/', (string) $pattern );
			if ( '' === $pattern ) {
				continue;
			}
			if ( fnmatch( $pattern, $relpath, FNM_PATHNAME ) ) {
				return true;
			}
			// A slash-less pattern also matches the basename (e.g. "*.log").
			if ( false === strpos( $pattern, '/' ) && fnmatch( $pattern, $basename ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Post types to export, derived from the include_* toggles.
	 *
	 * @return string[]
	 */
	public function export_post_types(): array {
		$types = array();
		if ( $this->include_posts() ) {
			$types[] = 'post';
		}
		if ( $this->include_pages() ) {
			$types[] = 'page';
		}
		return $types;
	}

	/**
	 * Persist sanitized blog settings and reset the per-request cache.
	 *
	 * @param array<string,mixed> $raw Raw (unsanitized) input.
	 * @return array<string,mixed> The sanitized values that were stored.
	 */
	public function save( array $raw ): array {
		$clean = $this->sanitize( $raw );
		update_option( self::OPTION, $clean );
		$this->cache = null;
		return $clean;
	}

	/**
	 * Persist sanitized network defaults (multisite). Does not touch per-blog.
	 *
	 * @param array<string,mixed> $raw Raw input.
	 * @return array<string,mixed>
	 */
	public function save_network( array $raw ): array {
		$clean = $this->sanitize( $raw );
		update_site_option( self::NETWORK_OPTION, $clean );
		$this->cache = null;
		return $clean;
	}

	/** Drop the per-request cache (e.g. after switch_to_blog). */
	public function flush_cache(): void {
		$this->cache = null;
	}

	/**
	 * Sanitize a raw settings array. Only known keys are kept.
	 *
	 * @param array<string,mixed> $raw Raw input.
	 * @return array<string,mixed>
	 */
	public function sanitize( array $raw ): array {
		$out = array();

		if ( isset( $raw['frequency'] ) ) {
			$f             = sanitize_key( (string) $raw['frequency'] );
			$allow         = self::frequencies();
			$out['frequency'] = isset( $allow[ $f ] ) ? $f : 'daily';
		}

		if ( isset( $raw['retention'] ) ) {
			$out['retention'] = self::clamp_int( $raw['retention'], 1, 365, 7 );
		}

		if ( isset( $raw['zip_max_file_mb'] ) ) {
			// 0 = unlimited; otherwise 1..4096 MB.
			$out['zip_max_file_mb'] = self::clamp_int( $raw['zip_max_file_mb'], 0, 4096, 64 );
		}

		if ( isset( $raw['zip_max_total_mb'] ) ) {
			$out['zip_max_total_mb'] = self::clamp_int( $raw['zip_max_total_mb'], 0, 51200, 512 );
		}

		if ( array_key_exists( 'uploads_exclude', $raw ) ) {
			// Re-join the parsed (trimmed, non-empty) patterns for a normalized blob.
			$out['uploads_exclude'] = implode( "\n", self::parse_patterns( (string) $raw['uploads_exclude'] ) );
		}

		if ( array_key_exists( 'notify_email', $raw ) ) {
			$email = (string) $raw['notify_email'];
			if ( function_exists( 'sanitize_email' ) ) {
				$email = sanitize_email( $email );
			}
			// Keep only a plausible address; otherwise blank (=> admin email).
			$out['notify_email'] = ( '' !== $email && false !== strpos( $email, '@' ) ) ? $email : '';
		}

		foreach ( array(
			'include_posts',
			'include_pages',
			'include_media_manifest',
			'use_queue',
			'zip_archive',
			'zip_include_uploads',
			'notify_enabled',
		) as $flag ) {
			if ( array_key_exists( $flag, $raw ) ) {
				$out[ $flag ] = (bool) $raw[ $flag ];
			}
		}

		return $out;
	}

	/**
	 * Clamp a value to an integer in [min, max], using $fallback for non-numeric
	 * input. Pure helper.
	 *
	 * @param mixed $value    Raw value.
	 * @param int   $min      Lower bound.
	 * @param int   $max      Upper bound.
	 * @param int   $fallback Used when $value isn't numeric.
	 * @return int
	 */
	public static function clamp_int( $value, int $min, int $max, int $fallback ): int {
		if ( ! is_numeric( $value ) ) {
			$value = $fallback;
		}
		$n = (int) $value;
		if ( $n < $min ) {
			$n = $min;
		}
		if ( $n > $max ) {
			$n = $max;
		}
		return $n;
	}
}
