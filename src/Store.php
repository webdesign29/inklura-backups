<?php
/**
 * Store: owns the on-disk layout of backups, listing/metadata, retention
 * pruning, deletion, and path-safety validation.
 *
 * Layout (per blog):
 *   wp-content/uploads/inklura-backups/
 *     index.html        (silence-is-golden directory guard)
 *     .htaccess         (best-effort Apache deny)
 *     <Y-m-d-His>/      (one directory per backup)
 *       content.xml         (WXR export)
 *       media-manifest.json (uploads inventory)
 *       meta.json           (counts, sizes, timestamps, site info)
 *       index.html          (per-backup directory guard)
 *
 * On multisite, get_upload_dir() is already blog-scoped (each blog has its own
 * uploads basedir), so per-blog separation is automatic.
 *
 * @package Inklura\Backups
 */

namespace Inklura\Backups;

defined( 'ABSPATH' ) || exit;

class Store {

	const SUBDIR = 'inklura-backups';

	/** @var Settings */
	private $settings;

	/** @var string|null Cached base dir for this request/blog. */
	private $base = null;

	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Absolute base directory for this blog's backups (no trailing slash).
	 *
	 * @return string
	 */
	public function base_dir(): string {
		if ( null !== $this->base ) {
			return $this->base;
		}
		$uploads = wp_get_upload_dir();
		$basedir = isset( $uploads['basedir'] ) ? (string) $uploads['basedir'] : '';
		$basedir = untrailingslashit( $basedir );
		$this->base = $basedir . '/' . self::SUBDIR;
		return $this->base;
	}

	/** Drop the cached base dir (e.g. after switch_to_blog). */
	public function flush(): void {
		$this->base = null;
	}

	/**
	 * Generate a fresh backup directory name from the current local time.
	 *
	 * @param int|null $when Unix timestamp (defaults to now, in site tz).
	 * @return string e.g. "2026-06-13-142501"
	 */
	public static function dir_name( $when = null ): string {
		if ( null === $when ) {
			$when = function_exists( 'current_time' ) ? current_time( 'timestamp' ) : time();
		}
		return gmdate( 'Y-m-d-His', (int) $when );
	}

	/**
	 * Validate that a candidate backup-directory name is exactly our timestamp
	 * format and contains no path-traversal characters. The single source of
	 * truth for "is this a backup directory we recognize".
	 *
	 * @param string $name Directory basename to test.
	 * @return bool
	 */
	public static function is_valid_dir_name( string $name ): bool {
		return (bool) preg_match( '/^\d{4}-\d{2}-\d{2}-\d{6}$/', $name );
	}

	/**
	 * Ensure the base dir exists and is protected by guard files.
	 *
	 * @return bool True if the dir exists (or was created) after the call.
	 */
	public function ensure_dir(): bool {
		$base = $this->base_dir();
		if ( ! is_dir( $base ) ) {
			if ( function_exists( 'wp_mkdir_p' ) ) {
				wp_mkdir_p( $base );
			} else {
				// Fallback for non-WP test contexts.
				@mkdir( $base, 0755, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
		}
		if ( ! is_dir( $base ) ) {
			return false;
		}
		$this->write_guards( $base );
		return true;
	}

	/**
	 * Drop directory-listing guards into a directory (index.html always, plus a
	 * best-effort .htaccess deny on the base dir).
	 *
	 * @param string $dir          Absolute directory.
	 * @param bool   $with_htaccess Also write a deny .htaccess.
	 */
	public function write_guards( string $dir, bool $with_htaccess = true ): void {
		$index = $dir . '/index.html';
		if ( ! file_exists( $index ) ) {
			$this->write_file( $index, "<!-- Silence is golden. -->\n" );
		}
		if ( $with_htaccess ) {
			$htaccess = $dir . '/.htaccess';
			if ( ! file_exists( $htaccess ) ) {
				// Works on Apache 2.2 and 2.4; ignored (harmlessly) elsewhere.
				$rules  = "# Inklura Backups: deny direct web access.\n";
				$rules .= "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n";
				$rules .= "<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n";
				$this->write_file( $htaccess, $rules );
			}
		}
	}

	/**
	 * List backups newest-first.
	 *
	 * @return array<int,array<string,mixed>> Each: name, path, size, created (ts),
	 *         and (when meta.json present) counts + has_content + has_manifest.
	 */
	public function list(): array {
		$base = $this->base_dir();
		if ( ! is_dir( $base ) ) {
			return array();
		}
		$entries = @scandir( $base ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $entries ) {
			return array();
		}

		$out = array();
		foreach ( $entries as $name ) {
			if ( ! self::is_valid_dir_name( $name ) ) {
				continue;
			}
			$path = $base . '/' . $name;
			if ( ! is_dir( $path ) ) {
				continue;
			}
			$out[] = $this->describe( $name, $path );
		}

		// Newest first (names sort chronologically, so reverse-string sort works).
		usort(
			$out,
			static function ( $a, $b ) {
				return strcmp( (string) $b['name'], (string) $a['name'] );
			}
		);
		return $out;
	}

	/**
	 * Build a metadata record for one backup directory.
	 *
	 * @param string $name Directory basename.
	 * @param string $path Absolute directory path.
	 * @return array<string,mixed>
	 */
	private function describe( string $name, string $path ): array {
		$rec = array(
			'name'         => $name,
			'path'         => $path,
			'size'         => $this->dir_size( $path ),
			'created'      => $this->name_to_timestamp( $name ),
			'has_content'  => file_exists( $path . '/content.xml' ),
			'has_manifest' => file_exists( $path . '/media-manifest.json' ),
			'posts'        => null,
			'pages'        => null,
			'media_files'  => null,
		);

		$meta_file = $path . '/meta.json';
		if ( file_exists( $meta_file ) ) {
			$meta = json_decode( (string) file_get_contents( $meta_file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( is_array( $meta ) ) {
				if ( isset( $meta['counts'] ) && is_array( $meta['counts'] ) ) {
					$rec['posts'] = isset( $meta['counts']['post'] ) ? (int) $meta['counts']['post'] : null;
					$rec['pages'] = isset( $meta['counts']['page'] ) ? (int) $meta['counts']['page'] : null;
				}
				if ( isset( $meta['media_files'] ) ) {
					$rec['media_files'] = (int) $meta['media_files'];
				}
				$rec['meta'] = $meta;
			}
		}
		return $rec;
	}

	/**
	 * Convert a backup directory name into a Unix timestamp (UTC interpretation
	 * of the stored Y-m-d-His string).
	 *
	 * @param string $name Directory basename.
	 * @return int
	 */
	public function name_to_timestamp( string $name ): int {
		if ( ! self::is_valid_dir_name( $name ) ) {
			return 0;
		}
		// Format: YYYY-MM-DD-HHMMSS
		$y   = (int) substr( $name, 0, 4 );
		$mo  = (int) substr( $name, 5, 2 );
		$d   = (int) substr( $name, 8, 2 );
		$h   = (int) substr( $name, 11, 2 );
		$mi  = (int) substr( $name, 13, 2 );
		$s   = (int) substr( $name, 15, 2 );
		return (int) gmmktime( $h, $mi, $s, $mo, $d, $y );
	}

	/**
	 * Recursive byte size of a directory.
	 *
	 * @param string $dir Absolute directory.
	 * @return int Bytes.
	 */
	public function dir_size( string $dir ): int {
		$total = 0;
		if ( ! is_dir( $dir ) ) {
			return 0;
		}
		$items = @scandir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $items ) {
			return 0;
		}
		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$p = $dir . '/' . $item;
			if ( is_dir( $p ) ) {
				$total += $this->dir_size( $p );
			} elseif ( is_file( $p ) ) {
				$total += (int) filesize( $p );
			}
		}
		return $total;
	}

	/**
	 * Decide which backup directory NAMES should be pruned to honor retention.
	 * Pure function over a name list — the unit of test for retention logic.
	 *
	 * @param string[] $names     Backup directory names (any order).
	 * @param int      $retention Number to keep (>= 1).
	 * @return string[] Names to delete (oldest beyond the keep window).
	 */
	public static function names_to_prune( array $names, int $retention ): array {
		if ( $retention < 1 ) {
			$retention = 1;
		}
		// Keep only well-formed names; ignore anything else for pruning.
		$valid = array();
		foreach ( $names as $n ) {
			if ( self::is_valid_dir_name( (string) $n ) ) {
				$valid[] = (string) $n;
			}
		}
		// Newest first.
		usort(
			$valid,
			static function ( $a, $b ) {
				return strcmp( $b, $a );
			}
		);
		if ( count( $valid ) <= $retention ) {
			return array();
		}
		return array_slice( $valid, $retention );
	}

	/**
	 * Prune backups beyond the configured retention. Returns deleted names.
	 *
	 * @return string[]
	 */
	public function prune(): array {
		$base = $this->base_dir();
		if ( ! is_dir( $base ) ) {
			return array();
		}
		$names = array();
		foreach ( $this->list() as $b ) {
			$names[] = (string) $b['name'];
		}
		$to_delete = self::names_to_prune( $names, $this->settings->retention() );
		$deleted   = array();
		foreach ( $to_delete as $name ) {
			if ( $this->delete( $name ) ) {
				$deleted[] = $name;
			}
		}
		return $deleted;
	}

	/**
	 * Delete one backup directory by name. Validates the name and resolves the
	 * path under the base dir (defense in depth against traversal).
	 *
	 * @param string $name Backup directory basename.
	 * @return bool
	 */
	public function delete( string $name ): bool {
		if ( ! self::is_valid_dir_name( $name ) ) {
			return false;
		}
		$path = $this->base_dir() . '/' . $name;
		if ( ! $this->is_inside_base( $path ) || ! is_dir( $path ) ) {
			return false;
		}
		return $this->rmrf( $path );
	}

	/**
	 * Resolve the absolute, validated path to a file inside a named backup, for
	 * download. Returns null if the name/file is invalid or escapes the base.
	 *
	 * @param string $name     Backup directory basename.
	 * @param string $filename One of the known backup files.
	 * @return string|null Absolute path, or null.
	 */
	public function download_path( string $name, string $filename ) {
		if ( ! self::is_valid_dir_name( $name ) ) {
			return null;
		}
		$allowed = array( 'content.xml', 'media-manifest.json', 'meta.json' );
		if ( ! in_array( $filename, $allowed, true ) ) {
			return null;
		}
		$path = $this->base_dir() . '/' . $name . '/' . $filename;
		if ( ! $this->is_inside_base( $path ) || ! is_file( $path ) ) {
			return null;
		}
		return $path;
	}

	/**
	 * True if $path resolves to something inside (or equal to) the base dir.
	 * Uses realpath where available; falls back to a normalized prefix check so
	 * it still works for not-yet-created paths.
	 *
	 * @param string $path Candidate path.
	 * @return bool
	 */
	public function is_inside_base( string $path ): bool {
		$base = $this->base_dir();

		$real_base = realpath( $base );
		$real_path = realpath( $path );
		if ( false !== $real_base && false !== $real_path ) {
			$real_base = rtrim( $real_base, '/\\' ) . '/';
			return 0 === strpos( $real_path . '/', $real_base );
		}

		// Path may not exist yet (or realpath disabled): normalize and prefix-check.
		$norm_base = $this->normalize( $base );
		$norm_path = $this->normalize( $path );
		if ( '' === $norm_base ) {
			return false;
		}
		return 0 === strpos( $norm_path . '/', rtrim( $norm_base, '/' ) . '/' );
	}

	/**
	 * Lexically normalize a path (collapse ., .., duplicate slashes). Pure
	 * string operation; does not touch the filesystem.
	 *
	 * @param string $path Input path.
	 * @return string
	 */
	public function normalize( string $path ): string {
		$path  = str_replace( '\\', '/', $path );
		$lead  = ( isset( $path[0] ) && '/' === $path[0] ) ? '/' : '';
		$parts = explode( '/', $path );
		$stack = array();
		foreach ( $parts as $part ) {
			if ( '' === $part || '.' === $part ) {
				continue;
			}
			if ( '..' === $part ) {
				array_pop( $stack );
				continue;
			}
			$stack[] = $part;
		}
		return $lead . implode( '/', $stack );
	}

	// ---------------------------------------------------------------------
	// Low-level filesystem helpers
	// ---------------------------------------------------------------------

	/**
	 * Write a file, creating parent dirs as needed.
	 *
	 * @param string $path     Absolute path.
	 * @param string $contents File contents.
	 * @return bool
	 */
	public function write_file( string $path, string $contents ): bool {
		$dir = dirname( $path );
		if ( ! is_dir( $dir ) ) {
			if ( function_exists( 'wp_mkdir_p' ) ) {
				wp_mkdir_p( $dir );
			} else {
				@mkdir( $dir, 0755, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
		}
		return false !== file_put_contents( $path, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	/**
	 * Recursively remove a directory tree.
	 *
	 * @param string $dir Absolute directory.
	 * @return bool
	 */
	private function rmrf( string $dir ): bool {
		if ( ! is_dir( $dir ) ) {
			return false;
		}
		$items = @scandir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $items ) {
			return false;
		}
		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$p = $dir . '/' . $item;
			if ( is_dir( $p ) ) {
				$this->rmrf( $p );
			} else {
				@unlink( $p ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
		}
		return @rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}
}
