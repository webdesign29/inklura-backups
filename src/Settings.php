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
 *     use_queue  => bool,   // offload heavy export to bext queue if reachable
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
			$n               = (int) $raw['retention'];
			if ( $n < 1 ) {
				$n = 1;
			}
			if ( $n > 365 ) {
				$n = 365;
			}
			$out['retention'] = $n;
		}

		foreach ( array( 'include_posts', 'include_pages', 'include_media_manifest', 'use_queue' ) as $flag ) {
			if ( array_key_exists( $flag, $raw ) ) {
				$out[ $flag ] = (bool) $raw[ $flag ];
			}
		}

		return $out;
	}
}
