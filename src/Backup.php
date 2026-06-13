<?php
/**
 * Backup runner: produces a backup directory containing a WXR content export,
 * a JSON manifest of the uploads directory, and a meta.json summary. Wires the
 * cron callback and the admin-post handlers (backup now / download / delete),
 * and re-aligns the cron schedule on every admin load.
 *
 * @package Inklura\Backups
 */

namespace Inklura\Backups;

defined( 'ABSPATH' ) || exit;

class Backup {

	const ACTION_RUN      = 'inklura_backups_run_now';
	const ACTION_DELETE   = 'inklura_backups_delete';
	const ACTION_DOWNLOAD = 'inklura_backups_download';
	const ACTION_RESTORE  = 'inklura_backups_restore';
	const QUEUE_NAME      = 'inklura-backups';

	/** @var Settings */
	private $settings;

	/** @var Plugin */
	private $plugin;

	/** @var Store */
	private $store;

	public function __construct( Settings $settings, Plugin $plugin ) {
		$this->settings = $settings;
		$this->plugin   = $plugin;
		$this->store    = new Store( $settings );
	}

	public function register(): void {
		// Cron callback (runs on the blog whose cron fired).
		add_action( Plugin::CRON_HOOK, array( $this, 'run_scheduled' ) );

		// Keep the schedule aligned with the setting on every admin load.
		add_action( 'admin_init', array( $this->plugin, 'reschedule_cron' ) );

		// Multisite: per-request caches are blog-scoped — reset on switch_blog.
		if ( is_multisite() ) {
			add_action(
				'switch_blog',
				function () {
					$this->settings->flush_cache();
					$this->store->flush();
				}
			);
		}

		// Admin-post handlers (nonce + capability checked inside each).
		add_action( 'admin_post_' . self::ACTION_RUN, array( $this, 'handle_run_now' ) );
		add_action( 'admin_post_' . self::ACTION_DELETE, array( $this, 'handle_delete' ) );
		add_action( 'admin_post_' . self::ACTION_DOWNLOAD, array( $this, 'handle_download' ) );
		add_action( 'admin_post_' . self::ACTION_RESTORE, array( $this, 'handle_restore' ) );
	}

	public function store(): Store {
		return $this->store;
	}

	// ---------------------------------------------------------------------
	// Cron
	// ---------------------------------------------------------------------

	/**
	 * Scheduled entry point. Optionally offloads the heavy export to the bext
	 * queue (if enabled + reachable); otherwise runs it inline.
	 */
	public function run_scheduled(): void {
		if ( $this->settings->use_queue() && $this->try_enqueue() ) {
			return;
		}
		$this->run();
	}

	/**
	 * Best-effort offload to the bext queue over loopback. Returns true if the
	 * job was accepted (so the inline run is skipped). Fails closed (returns
	 * false) on any error so the direct run remains the reliable baseline.
	 *
	 * @return bool
	 */
	private function try_enqueue(): bool {
		if ( ! function_exists( 'wp_remote_post' ) ) {
			return false;
		}
		$app_id = $this->app_id();
		$body   = wp_json_encode(
			array(
				'queue'   => self::QUEUE_NAME,
				'payload' => array(
					'action'  => 'export',
					'blog_id' => function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0,
					'site'    => home_url( '/' ),
				),
			)
		);

		$res = wp_remote_post(
			'http://127.0.0.1/__bext/sdk/queue/push',
			array(
				'timeout'  => 5,
				'blocking' => true,
				'headers'  => array(
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
					'X-Bext-App-Id' => $app_id,
				),
				'body'     => $body,
			)
		);
		if ( is_wp_error( $res ) ) {
			return false;
		}
		return 200 === (int) wp_remote_retrieve_response_code( $res );
	}

	/**
	 * App id used for the loopback queue call. Filterable; defaults to the host.
	 *
	 * @return string
	 */
	private function app_id(): string {
		$host = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		/**
		 * Filter the bext App-Id used for queue offload.
		 *
		 * @param string $host Default host-derived app id.
		 */
		return (string) apply_filters( 'inklura/backups/app_id', $host );
	}

	// ---------------------------------------------------------------------
	// Notifications
	// ---------------------------------------------------------------------

	/**
	 * Email a success notification (no-op when notifications are off or no
	 * recipient is configured).
	 *
	 * @param array<string,mixed> $result Backup result record.
	 */
	private function notify_success( array $result ): void {
		if ( ! $this->settings->notify_enabled() ) {
			return;
		}
		$site    = $this->site_label();
		$name    = isset( $result['name'] ) ? (string) $result['name'] : '';
		$counts  = isset( $result['counts'] ) && is_array( $result['counts'] ) ? $result['counts'] : array();
		$media   = isset( $result['media'] ) ? (int) $result['media'] : 0;
		$archive = isset( $result['archive'] ) && is_array( $result['archive'] ) ? $result['archive'] : array();

		/* translators: %s: site name/url. */
		$subject = sprintf( __( '[Inklura Backups] Backup completed — %s', 'inklura-backups' ), $site );

		$lines   = array();
		$lines[] = __( 'A backup completed successfully.', 'inklura-backups' );
		$lines[] = '';
		/* translators: %s: site name/url. */
		$lines[] = sprintf( __( 'Site: %s', 'inklura-backups' ), $site );
		/* translators: %s: backup directory name. */
		$lines[] = sprintf( __( 'Backup: %s', 'inklura-backups' ), $name );
		foreach ( $counts as $type => $n ) {
			$lines[] = sprintf( '%s: %d', (string) $type, (int) $n );
		}
		/* translators: %d: number of media files inventoried. */
		$lines[] = sprintf( __( 'Media files inventoried: %d', 'inklura-backups' ), $media );
		if ( ! empty( $archive['built'] ) ) {
			$size_h  = function_exists( 'size_format' ) ? size_format( (int) $archive['size'], 1 ) : (string) (int) $archive['size'] . ' B';
			/* translators: 1: archive size (human), 2: number of entries, 3: number skipped. */
			$lines[] = sprintf( __( 'Archive: %1$s (%2$d entries, %3$d skipped)', 'inklura-backups' ), $size_h, (int) $archive['entries'], (int) $archive['skipped'] );
		} elseif ( isset( $archive['reason'] ) && 'disabled' !== $archive['reason'] ) {
			/* translators: %s: machine reason the archive was not built. */
			$lines[] = sprintf( __( 'Archive: not built (%s)', 'inklura-backups' ), (string) $archive['reason'] );
		}

		$this->send_notification( $subject, implode( "\n", $lines ), true, $result );
	}

	/**
	 * Email a failure notification (no-op when notifications are off).
	 *
	 * @param \WP_Error $error The failure.
	 */
	private function notify_failure( $error ): void {
		if ( ! $this->settings->notify_enabled() ) {
			return;
		}
		$site = $this->site_label();
		$msg  = is_wp_error( $error ) ? $error->get_error_message() : __( 'Unknown error.', 'inklura-backups' );

		/* translators: %s: site name/url. */
		$subject = sprintf( __( '[Inklura Backups] Backup FAILED — %s', 'inklura-backups' ), $site );
		$body    = __( 'A backup run failed.', 'inklura-backups' ) . "\n\n"
			/* translators: %s: site name/url. */
			. sprintf( __( 'Site: %s', 'inklura-backups' ), $site ) . "\n"
			/* translators: %s: error message. */
			. sprintf( __( 'Error: %s', 'inklura-backups' ), $msg );

		$this->send_notification( $subject, $body, false, array( 'error' => $msg ) );
	}

	/**
	 * Send a completion notification: prefer the bext mail path over loopback,
	 * fall back to wp_mail(). Both paths are best-effort and never raise.
	 *
	 * @param string              $subject Subject line.
	 * @param string              $body    Plain-text body.
	 * @param bool                $success Whether this is a success notice.
	 * @param array<string,mixed> $context Extra context for the bext payload.
	 */
	private function send_notification( string $subject, string $body, bool $success, array $context = array() ): void {
		$to = $this->settings->notify_email();
		if ( '' === $to ) {
			return;
		}

		/**
		 * Filter the notification recipient.
		 *
		 * @param string $to      Recipient email.
		 * @param bool   $success Whether this is a success notice.
		 */
		$to = (string) apply_filters( 'inklura/backups/notify_email', $to, $success );
		if ( '' === $to ) {
			return;
		}

		if ( $this->try_bext_mail( $to, $subject, $body, $success, $context ) ) {
			return;
		}

		if ( function_exists( 'wp_mail' ) ) {
			wp_mail( $to, $subject, $body );
		}
	}

	/**
	 * Best-effort send through the bext mail SDK over loopback. Returns true if
	 * accepted (so wp_mail is skipped). Fails closed on any error.
	 *
	 * @param string              $to      Recipient.
	 * @param string              $subject Subject.
	 * @param string              $body    Body.
	 * @param bool                $success Whether this is a success notice.
	 * @param array<string,mixed> $context Extra context.
	 * @return bool
	 */
	private function try_bext_mail( string $to, string $subject, string $body, bool $success, array $context ): bool {
		/**
		 * Opt-out switch for the bext mail path (forces wp_mail). Defaults true
		 * (try bext first) only when wp_remote_post is available.
		 *
		 * @param bool $enabled Whether to attempt the bext mail path.
		 */
		$enabled = (bool) apply_filters( 'inklura/backups/use_bext_mail', function_exists( 'wp_remote_post' ) );
		if ( ! $enabled || ! function_exists( 'wp_remote_post' ) ) {
			return false;
		}

		$payload = wp_json_encode(
			array(
				'to'      => $to,
				'subject' => $subject,
				'text'    => $body,
				'tags'    => array( 'inklura-backups', $success ? 'success' : 'failure' ),
				'context' => $context,
			)
		);

		$res = wp_remote_post(
			'http://127.0.0.1/__bext/sdk/email/send',
			array(
				'timeout'  => 5,
				'blocking' => true,
				'headers'  => array(
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
					'X-Bext-App-Id' => $this->app_id(),
				),
				'body'     => $payload,
			)
		);
		if ( is_wp_error( $res ) ) {
			return false;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		return $code >= 200 && $code < 300;
	}

	/** A short human label for the current site (name + host). */
	private function site_label(): string {
		$name = function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : '';
		$host = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		if ( '' !== $name && '' !== $host ) {
			return $name . ' (' . $host . ')';
		}
		return '' !== $name ? $name : ( '' !== $host ? $host : home_url( '/' ) );
	}

	// ---------------------------------------------------------------------
	// The export
	// ---------------------------------------------------------------------

	/**
	 * Produce one backup. Returns the result record (name, path, counts…) or a
	 * WP_Error on failure.
	 *
	 * @return array<string,mixed>|\WP_Error
	 */
	public function run() {
		if ( ! $this->store->ensure_dir() ) {
			$err = new \WP_Error( 'inklura_backups_dir', __( 'Could not create the backups directory.', 'inklura-backups' ) );
			$this->notify_failure( $err );
			return $err;
		}

		$name = Store::dir_name();
		$dir  = $this->store->base_dir() . '/' . $name;

		// Avoid clobbering an existing dir (two runs in the same second).
		if ( is_dir( $dir ) ) {
			$name = Store::dir_name( ( function_exists( 'current_time' ) ? current_time( 'timestamp' ) : time() ) + 1 );
			$dir  = $this->store->base_dir() . '/' . $name;
		}

		if ( ! wp_mkdir_p( $dir ) ) {
			$err = new \WP_Error( 'inklura_backups_mkdir', __( 'Could not create the backup subdirectory.', 'inklura-backups' ) );
			$this->notify_failure( $err );
			return $err;
		}
		$this->store->write_guards( $dir, false );

		$post_types = $this->settings->export_post_types();

		// (a) Content export (WXR).
		$xml = $this->generate_wxr( $post_types );
		$this->store->write_file( $dir . '/content.xml', $xml );

		// (b) Media manifest.
		$manifest = array( 'generated' => false, 'files' => array(), 'total_files' => 0, 'total_bytes' => 0 );
		if ( $this->settings->include_media_manifest() ) {
			$manifest = $this->generate_media_manifest();
			$this->store->write_file( $dir . '/media-manifest.json', wp_json_encode( $manifest ) );
		}

		// (c) Single .zip archive (content + JSON + optionally upload files).
		$archive = $this->build_archive( $dir, $manifest );

		// (d) Checksums of the durable files (meta.json excludes itself — it's
		//     written last and would otherwise checksum a moving target).
		$checksums = $this->compute_checksums( $dir );

		// (e) meta.json summary.
		$counts = $this->count_posts( $post_types );
		$meta   = array(
			'plugin'        => 'inklura-backups',
			'version'       => defined( 'INKLURA_BACKUPS_VERSION' ) ? INKLURA_BACKUPS_VERSION : '0.0.0',
			'name'          => $name,
			'created_gmt'   => gmdate( 'c' ),
			'site_url'      => home_url( '/' ),
			'blog_id'       => function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0,
			'is_multisite'  => is_multisite(),
			'post_types'    => $post_types,
			'counts'        => $counts,
			'media_files'   => (int) $manifest['total_files'],
			'media_bytes'   => (int) $manifest['total_bytes'],
			'archive'       => $archive,
			'checksums'     => $checksums,
			'checksum_algo' => 'sha256',
			'includes'      => array(
				'posts'           => $this->settings->include_posts(),
				'pages'           => $this->settings->include_pages(),
				'media_manifest'  => $this->settings->include_media_manifest(),
				'archive'         => (bool) $archive['built'],
				'archive_uploads' => $this->settings->zip_include_uploads(),
			),
		);
		$this->store->write_file( $dir . '/meta.json', wp_json_encode( $meta ) );

		// Retention: prune older backups.
		$pruned = $this->store->prune();

		$result = array(
			'name'    => $name,
			'path'    => $dir,
			'counts'  => $counts,
			'media'   => (int) $manifest['total_files'],
			'archive' => $archive,
			'pruned'  => $pruned,
		);

		/**
		 * Fires after a backup completes.
		 *
		 * @param array<string,mixed> $result Backup result record.
		 */
		do_action( 'inklura/backups/completed', $result );

		$this->notify_success( $result );

		return $result;
	}

	/**
	 * Build the single .zip archive for a backup directory. Always packages the
	 * content.xml + JSON metadata; optionally also the actual upload files (subject
	 * to the exclude patterns and the per-file / total size caps). Fails gracefully
	 * (records built=false, reason) if ZipArchive is unavailable or the build
	 * fails — the per-file backup remains fully usable.
	 *
	 * @param string              $dir      Backup directory (absolute).
	 * @param array<string,mixed> $manifest Media manifest (for upload file list).
	 * @return array<string,mixed> { built, reason, size, entries, skipped, includes_uploads }
	 */
	private function build_archive( string $dir, array $manifest ): array {
		$out = array(
			'built'            => false,
			'reason'           => '',
			'size'             => 0,
			'entries'          => 0,
			'skipped'          => 0,
			'includes_uploads' => false,
		);

		if ( ! $this->settings->zip_archive() ) {
			$out['reason'] = 'disabled';
			return $out;
		}
		if ( ! Store::zip_available() ) {
			$out['reason'] = 'no_ziparchive';
			return $out;
		}

		// Candidate entries: always the metadata files present in the dir.
		$candidates = array();
		foreach ( array( 'content.xml', 'media-manifest.json' ) as $meta_file ) {
			$abs = $dir . '/' . $meta_file;
			if ( is_file( $abs ) ) {
				$candidates[] = array(
					'zip_path'  => $meta_file,
					'abs'       => $abs,
					'size'      => (int) filesize( $abs ),
					'is_upload' => false,
				);
			}
		}

		$include_uploads = $this->settings->zip_include_uploads();
		if ( $include_uploads && ! empty( $manifest['generated'] ) && ! empty( $manifest['files'] ) ) {
			$basedir = isset( $manifest['basedir'] ) ? untrailingslashit( (string) $manifest['basedir'] ) : '';
			if ( '' !== $basedir ) {
				foreach ( (array) $manifest['files'] as $f ) {
					$rel = isset( $f['path'] ) ? (string) $f['path'] : '';
					if ( '' === $rel ) {
						continue;
					}
					$abs = $basedir . '/' . $rel;
					if ( ! is_file( $abs ) ) {
						continue;
					}
					$candidates[] = array(
						'zip_path'  => 'uploads/' . $rel,
						'abs'       => $abs,
						'size'      => isset( $f['size'] ) ? (int) $f['size'] : (int) filesize( $abs ),
						'is_upload' => true,
					);
				}
			}
		}

		$plan = Store::plan_zip_entries(
			$candidates,
			$this->settings->uploads_exclude_patterns(),
			$this->settings->zip_max_file_bytes(),
			$this->settings->zip_max_total_bytes()
		);

		$zip_path = $dir . '/' . Store::ARCHIVE;
		if ( ! $this->store->build_zip( $zip_path, $plan['entries'] ) ) {
			$out['reason'] = 'build_failed';
			return $out;
		}

		$out['built']            = true;
		$out['reason']           = 'ok';
		$out['size']             = is_file( $zip_path ) ? (int) filesize( $zip_path ) : 0;
		$out['entries']          = count( $plan['entries'] );
		$out['skipped']          = count( $plan['skipped'] );
		$out['includes_uploads'] = $include_uploads;
		return $out;
	}

	/**
	 * sha256 the durable backup files (content.xml, the manifest, and the archive
	 * when present). meta.json is deliberately excluded — it's written after this
	 * and carries these very checksums.
	 *
	 * @param string $dir Backup directory (absolute).
	 * @return array<string,string> Map of relative file => sha256 hex.
	 */
	private function compute_checksums( string $dir ): array {
		$checksums = array();
		foreach ( array( 'content.xml', 'media-manifest.json', Store::ARCHIVE ) as $rel ) {
			$abs = $dir . '/' . $rel;
			if ( is_file( $abs ) ) {
				$hash = Store::file_sha256( $abs );
				if ( null !== $hash ) {
					$checksums[ $rel ] = $hash;
				}
			}
		}
		return $checksums;
	}

	/**
	 * Build a WXR (WordPress eXtended RSS) export for the given post types.
	 *
	 * Prefers WordPress core's export_wp() (captured via output buffering) for a
	 * fully faithful, import-compatible file. Falls back to a minimal valid WXR
	 * builder when core export isn't available (e.g. no post types selected, or
	 * a constrained runtime).
	 *
	 * @param string[] $post_types Post types to export.
	 * @return string XML.
	 */
	public function generate_wxr( array $post_types ): string {
		if ( empty( $post_types ) ) {
			return $this->minimal_wxr( array() );
		}

		$export_file = ABSPATH . 'wp-admin/includes/export.php';
		if ( function_exists( 'export_wp' ) || ( defined( 'ABSPATH' ) && is_readable( $export_file ) ) ) {
			if ( ! function_exists( 'export_wp' ) ) {
				require_once $export_file;
			}
			if ( function_exists( 'export_wp' ) ) {
				$captured = $this->capture_export_wp( $post_types );
				if ( '' !== trim( (string) $captured ) ) {
					return $captured;
				}
			}
		}

		// Fallback: build a minimal valid WXR from the selected post types.
		return $this->minimal_wxr( $post_types );
	}

	/**
	 * Run core export_wp() once per post type and concatenate, capturing stdout.
	 * export_wp() echoes the XML directly, so we buffer it.
	 *
	 * @param string[] $post_types Post types.
	 * @return string Concatenated XML (empty on failure).
	 */
	private function capture_export_wp( array $post_types ): string {
		$out = '';
		foreach ( $post_types as $type ) {
			ob_start();
			export_wp(
				array(
					'content' => $type,
				)
			);
			$out .= (string) ob_get_clean();
		}
		return $out;
	}

	/**
	 * Minimal, valid WXR document built without core export (fallback path).
	 *
	 * @param string[] $post_types Post types to include.
	 * @return string XML.
	 */
	private function minimal_wxr( array $post_types ): string {
		$site_url = home_url( '/' );
		$blog_url = home_url( '/' );
		$title    = function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : 'WordPress';
		$desc     = function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'description' ) : '';
		$lang     = function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'language' ) : 'en-US';
		$now      = function_exists( 'current_time' ) ? current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' );

		$items = '';
		if ( ! empty( $post_types ) && function_exists( 'get_posts' ) ) {
			$posts = get_posts(
				array(
					'post_type'        => $post_types,
					'post_status'      => array( 'publish', 'draft', 'pending', 'private' ),
					'numberposts'      => -1,
					'orderby'          => 'ID',
					'order'            => 'ASC',
					'suppress_filters' => true,
				)
			);
			foreach ( $posts as $post ) {
				$items .= $this->wxr_item( $post );
			}
		}

		$xml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
		$xml .= '<!-- Inklura Backups WXR export -->' . "\n";
		$xml .= '<rss version="2.0"' . "\n";
		$xml .= '  xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/"' . "\n";
		$xml .= '  xmlns:content="http://purl.org/rss/1.0/modules/content/"' . "\n";
		$xml .= '  xmlns:wfw="http://wellformedweb.org/CommentAPI/"' . "\n";
		$xml .= '  xmlns:dc="http://purl.org/dc/elements/1.1/"' . "\n";
		$xml .= '  xmlns:wp="http://wordpress.org/export/1.2/">' . "\n";
		$xml .= '<channel>' . "\n";
		$xml .= '  <title>' . $this->cdata_or_esc( $title ) . '</title>' . "\n";
		$xml .= '  <link>' . esc_url( $blog_url ) . '</link>' . "\n";
		$xml .= '  <description>' . $this->cdata_or_esc( $desc ) . '</description>' . "\n";
		$xml .= '  <pubDate>' . esc_html( gmdate( 'D, d M Y H:i:s +0000' ) ) . '</pubDate>' . "\n";
		$xml .= '  <language>' . esc_html( $lang ) . '</language>' . "\n";
		$xml .= '  <wp:wxr_version>1.2</wp:wxr_version>' . "\n";
		$xml .= '  <wp:base_site_url>' . esc_url( $site_url ) . '</wp:base_site_url>' . "\n";
		$xml .= '  <wp:base_blog_url>' . esc_url( $blog_url ) . '</wp:base_blog_url>' . "\n";
		$xml .= '  <generator>inklura-backups ' . esc_html( $now ) . '</generator>' . "\n";
		$xml .= $items;
		$xml .= '</channel>' . "\n";
		$xml .= '</rss>' . "\n";
		return $xml;
	}

	/**
	 * Render one WXR <item> for a post object.
	 *
	 * @param object $post WP_Post-like object.
	 * @return string
	 */
	private function wxr_item( $post ): string {
		$permalink = function_exists( 'get_permalink' ) ? (string) get_permalink( $post ) : '';
		$author    = '';
		if ( function_exists( 'get_the_author_meta' ) && isset( $post->post_author ) ) {
			$author = (string) get_the_author_meta( 'user_login', (int) $post->post_author );
		}
		$date_gmt = isset( $post->post_date_gmt ) ? (string) $post->post_date_gmt : '';
		$pubdate  = $date_gmt && '0000-00-00 00:00:00' !== $date_gmt
			? gmdate( 'D, d M Y H:i:s +0000', strtotime( $date_gmt ) )
			: gmdate( 'D, d M Y H:i:s +0000' );

		$item  = '  <item>' . "\n";
		$item .= '    <title>' . $this->cdata_or_esc( (string) ( isset( $post->post_title ) ? $post->post_title : '' ) ) . '</title>' . "\n";
		$item .= '    <link>' . esc_url( $permalink ) . '</link>' . "\n";
		$item .= '    <pubDate>' . esc_html( $pubdate ) . '</pubDate>' . "\n";
		$item .= '    <dc:creator>' . $this->cdata_or_esc( $author ) . '</dc:creator>' . "\n";
		$item .= '    <guid isPermaLink="false">' . esc_url( $permalink ) . '</guid>' . "\n";
		$item .= '    <description></description>' . "\n";
		$item .= '    <content:encoded>' . $this->cdata( (string) ( isset( $post->post_content ) ? $post->post_content : '' ) ) . '</content:encoded>' . "\n";
		$item .= '    <excerpt:encoded>' . $this->cdata( (string) ( isset( $post->post_excerpt ) ? $post->post_excerpt : '' ) ) . '</excerpt:encoded>' . "\n";
		$item .= '    <wp:post_id>' . (int) ( isset( $post->ID ) ? $post->ID : 0 ) . '</wp:post_id>' . "\n";
		$item .= '    <wp:post_date>' . $this->cdata( (string) ( isset( $post->post_date ) ? $post->post_date : '' ) ) . '</wp:post_date>' . "\n";
		$item .= '    <wp:post_date_gmt>' . $this->cdata( $date_gmt ) . '</wp:post_date_gmt>' . "\n";
		$item .= '    <wp:post_name>' . $this->cdata( (string) ( isset( $post->post_name ) ? $post->post_name : '' ) ) . '</wp:post_name>' . "\n";
		$item .= '    <wp:status>' . $this->cdata( (string) ( isset( $post->post_status ) ? $post->post_status : 'publish' ) ) . '</wp:status>' . "\n";
		$item .= '    <wp:post_type>' . $this->cdata( (string) ( isset( $post->post_type ) ? $post->post_type : 'post' ) ) . '</wp:post_type>' . "\n";
		$item .= '  </item>' . "\n";
		return $item;
	}

	/** Wrap a string in CDATA (escaping any nested CDATA terminators). */
	private function cdata( string $s ): string {
		$s = str_replace( ']]>', ']]]]><![CDATA[>', $s );
		return '<![CDATA[' . $s . ']]>';
	}

	/** CDATA when there's content, escaped-empty otherwise (tidier output). */
	private function cdata_or_esc( string $s ): string {
		return '' === $s ? '' : $this->cdata( $s );
	}

	/**
	 * Count posts per type (for meta.json + the admin table).
	 *
	 * @param string[] $post_types Post types.
	 * @return array<string,int>
	 */
	private function count_posts( array $post_types ): array {
		$counts = array();
		foreach ( $post_types as $type ) {
			$n = 0;
			if ( function_exists( 'wp_count_posts' ) ) {
				$obj = wp_count_posts( $type );
				if ( is_object( $obj ) ) {
					foreach ( array( 'publish', 'draft', 'pending', 'private', 'future' ) as $st ) {
						if ( isset( $obj->$st ) ) {
							$n += (int) $obj->$st;
						}
					}
				}
			}
			$counts[ $type ] = $n;
		}
		return $counts;
	}

	/**
	 * Walk the uploads directory and build a manifest (relative path, size,
	 * mtime). Skips our own backups subdirectory so the manifest doesn't grow
	 * unbounded across runs.
	 *
	 * @return array<string,mixed>
	 */
	public function generate_media_manifest(): array {
		$uploads  = wp_get_upload_dir();
		$basedir  = isset( $uploads['basedir'] ) ? untrailingslashit( (string) $uploads['basedir'] ) : '';
		$exclude  = $this->settings->uploads_exclude_patterns();
		$files    = array();
		$excluded = 0;
		$bytes    = 0;

		if ( '' !== $basedir && is_dir( $basedir ) ) {
			$skip_prefix = $basedir . '/' . Store::SUBDIR;
			$iterator    = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $basedir, \FilesystemIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::LEAVES_ONLY
			);
			foreach ( $iterator as $fileinfo ) {
				if ( ! $fileinfo->isFile() ) {
					continue;
				}
				$abs = $fileinfo->getPathname();
				// Skip our own backups tree.
				if ( 0 === strpos( $abs, $skip_prefix ) ) {
					continue;
				}
				$rel = ltrim( substr( $abs, strlen( $basedir ) ), '/\\' );
				$rel = str_replace( '\\', '/', $rel );

				// Honor exclude patterns (matched against the upload-relative path).
				if ( ! empty( $exclude ) && Settings::path_excluded( $rel, $exclude ) ) {
					++$excluded;
					continue;
				}

				$size    = (int) $fileinfo->getSize();
				$bytes  += $size;
				$files[] = array(
					'path'  => $rel,
					'size'  => $size,
					'mtime' => (int) $fileinfo->getMTime(),
				);
			}
			// Stable order.
			usort(
				$files,
				static function ( $a, $b ) {
					return strcmp( $a['path'], $b['path'] );
				}
			);
		}

		return array(
			'generated'      => true,
			'basedir'        => $basedir,
			'baseurl'        => isset( $uploads['baseurl'] ) ? (string) $uploads['baseurl'] : '',
			'created_gmt'    => gmdate( 'c' ),
			'total_files'    => count( $files ),
			'total_bytes'    => $bytes,
			'excluded_files' => $excluded,
			'exclude'        => $exclude,
			'files'          => $files,
		);
	}

	// ---------------------------------------------------------------------
	// Admin-post handlers
	// ---------------------------------------------------------------------

	/** Run a backup now (POST, nonce + capability). */
	public function handle_run_now(): void {
		$this->guard( self::ACTION_RUN );

		$result = $this->run();
		if ( is_wp_error( $result ) ) {
			$this->redirect_back( 'error', $result->get_error_message() );
		}
		$this->redirect_back( 'created', $result['name'] );
	}

	/** Delete a backup (POST, nonce + capability). */
	public function handle_delete(): void {
		$this->guard( self::ACTION_DELETE );

		$name = isset( $_POST['backup'] ) ? sanitize_file_name( wp_unslash( $_POST['backup'] ) ) : '';
		if ( '' === $name || ! $this->store->delete( $name ) ) {
			$this->redirect_back( 'error', __( 'Backup not found or could not be deleted.', 'inklura-backups' ) );
		}
		$this->redirect_back( 'deleted', $name );
	}

	/** Stream a backup file for download (GET with nonce, capability). */
	public function handle_download(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to download backups.', 'inklura-backups' ), 403 );
		}
		$name  = isset( $_GET['backup'] ) ? sanitize_file_name( wp_unslash( $_GET['backup'] ) ) : '';
		$file  = isset( $_GET['file'] ) ? sanitize_file_name( wp_unslash( $_GET['file'] ) ) : 'content.xml';
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';

		if ( ! wp_verify_nonce( $nonce, self::ACTION_DOWNLOAD . '_' . $name ) ) {
			wp_die( esc_html__( 'Invalid or expired download link.', 'inklura-backups' ), 403 );
		}

		$path = $this->store->download_path( $name, $file );
		if ( null === $path ) {
			wp_die( esc_html__( 'Backup file not found.', 'inklura-backups' ), 404 );
		}

		$mime = self::download_mime( $file );

		$download = $name . '-' . $file;

		nocache_headers();
		header( 'Content-Type: ' . $mime . '; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $download . '"' );
		header( 'Content-Length: ' . (string) filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );

		// Stream the file. readfile is appropriate for a download endpoint.
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	/**
	 * Content-Type for a whitelisted backup file. Pure + testable.
	 *
	 * @param string $file File name (already validated by Store).
	 * @return string MIME type.
	 */
	public static function download_mime( string $file ): string {
		if ( Store::ARCHIVE === $file ) {
			return 'application/zip';
		}
		if ( 'media-manifest.json' === $file || 'meta.json' === $file ) {
			return 'application/json';
		}
		return 'application/xml';
	}

	/**
	 * Restore a backup's content (re-import the WXR). Behind a strong confirmation
	 * (typed phrase) + capability + nonce. Media files are NOT restored — they are
	 * best-effort referenced from the live uploads; attachments in the WXR are
	 * skipped (fetch_attachments=false) so we never pull remote files. This is a
	 * content recovery, not a full site restore.
	 */
	public function handle_restore(): void {
		if ( ! current_user_can( 'import' ) && ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to restore backups.', 'inklura-backups' ), 403 );
		}
		check_admin_referer( self::ACTION_RESTORE );

		$name    = isset( $_POST['backup'] ) ? sanitize_file_name( wp_unslash( $_POST['backup'] ) ) : '';
		$confirm = isset( $_POST['confirm'] ) ? sanitize_text_field( wp_unslash( $_POST['confirm'] ) ) : '';

		if ( 'RESTORE' !== $confirm ) {
			$this->redirect_back( 'error', __( 'Restore not confirmed. Type RESTORE to proceed.', 'inklura-backups' ) );
		}

		$xml_path = $this->store->download_path( $name, 'content.xml' );
		if ( null === $xml_path ) {
			$this->redirect_back( 'error', __( 'Backup content.xml not found.', 'inklura-backups' ) );
		}

		$result = $this->restore_wxr( (string) $xml_path );
		if ( is_wp_error( $result ) ) {
			$this->redirect_back( 'error', $result->get_error_message() );
		}
		$this->redirect_back( 'restored', $name );
	}

	/**
	 * Re-import a WXR file via WordPress's WXR importer. Media is best-effort: we
	 * pass fetch_attachments=false so no remote files are pulled (content only).
	 *
	 * @param string $xml_path Absolute path to a validated content.xml.
	 * @return true|\WP_Error
	 */
	public function restore_wxr( string $xml_path ) {
		if ( ! is_file( $xml_path ) || ! is_readable( $xml_path ) ) {
			return new \WP_Error( 'inklura_backups_restore_file', __( 'Backup file is unreadable.', 'inklura-backups' ) );
		}

		// The WXR importer lives in the importer plugin; WP core ships WP_Import in
		// wordpress-importer. Load it if present, otherwise report a clear error.
		$importer_class = '\WP_Import';
		if ( ! class_exists( $importer_class ) ) {
			$candidates = array();
			if ( defined( 'WP_PLUGIN_DIR' ) ) {
				$candidates[] = WP_PLUGIN_DIR . '/wordpress-importer/wordpress-importer.php';
			}
			foreach ( $candidates as $candidate ) {
				if ( is_readable( $candidate ) ) {
					require_once $candidate;
					break;
				}
			}
		}
		if ( ! class_exists( $importer_class ) ) {
			return new \WP_Error(
				'inklura_backups_no_importer',
				__( 'The WordPress Importer plugin is required to restore. Install/activate "WordPress Importer", then retry.', 'inklura-backups' )
			);
		}

		// Pull required core importer deps.
		if ( defined( 'ABSPATH' ) ) {
			$dep = ABSPATH . 'wp-admin/includes/import.php';
			if ( is_readable( $dep ) ) {
				require_once $dep;
			}
		}

		$importer = new $importer_class();
		// Content-only restore: do not fetch remote attachments.
		$importer->fetch_attachments = false;

		// WP_Import::import() echoes a progress report; capture and discard it.
		ob_start();
		$importer->import( $xml_path );
		ob_end_clean();

		/**
		 * Fires after a restore (re-import) completes.
		 *
		 * @param string $xml_path The imported WXR path.
		 */
		do_action( 'inklura/backups/restored', $xml_path );

		return true;
	}

	/**
	 * Common nonce + capability gate for state-changing POST handlers.
	 *
	 * @param string $action Action slug (also the nonce action).
	 */
	private function guard( string $action ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage backups.', 'inklura-backups' ), 403 );
		}
		check_admin_referer( $action );
	}

	/**
	 * Redirect back to the admin page with a status message.
	 *
	 * @param string $status One of created|deleted|restored|error.
	 * @param string $detail Extra detail (backup name or error text).
	 */
	private function redirect_back( string $status, string $detail = '' ): void {
		$url = add_query_arg(
			array(
				'page'            => Admin::PAGE_SLUG,
				'inklura_status'  => rawurlencode( $status ),
				'inklura_detail'  => rawurlencode( $detail ),
			),
			admin_url( 'tools.php' )
		);
		wp_safe_redirect( $url );
		exit;
	}
}
