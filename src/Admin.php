<?php
/**
 * Admin UI: a Tools → Inklura Backups page listing backups (date/size/counts)
 * with Download + Delete actions, a "Backup now" button, and a settings form
 * (frequency, retention, what to include, optional queue offload).
 *
 * @package Inklura\Backups
 */

namespace Inklura\Backups;

defined( 'ABSPATH' ) || exit;

class Admin {

	const PAGE_SLUG    = 'inklura-backups';
	const SETTINGS_ACT = 'inklura_backups_save_settings';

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
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_post_' . self::SETTINGS_ACT, array( $this, 'handle_save_settings' ) );
	}

	public function add_menu(): void {
		add_management_page(
			__( 'Inklura Backups', 'inklura-backups' ),
			__( 'Inklura Backups', 'inklura-backups' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render' )
		);
	}

	/** Persist settings then realign the cron schedule. */
	public function handle_save_settings(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to change settings.', 'inklura-backups' ), 403 );
		}
		check_admin_referer( self::SETTINGS_ACT );

		$raw = array(
			'frequency'              => isset( $_POST['frequency'] ) ? sanitize_key( wp_unslash( $_POST['frequency'] ) ) : 'daily',
			'retention'             => isset( $_POST['retention'] ) ? (int) $_POST['retention'] : 7,
			'include_posts'          => ! empty( $_POST['include_posts'] ),
			'include_pages'          => ! empty( $_POST['include_pages'] ),
			'include_media_manifest' => ! empty( $_POST['include_media_manifest'] ),
			'use_queue'              => ! empty( $_POST['use_queue'] ),
			'zip_archive'            => ! empty( $_POST['zip_archive'] ),
			'zip_include_uploads'    => ! empty( $_POST['zip_include_uploads'] ),
			'zip_max_file_mb'        => isset( $_POST['zip_max_file_mb'] ) ? (int) $_POST['zip_max_file_mb'] : 64,
			'zip_max_total_mb'       => isset( $_POST['zip_max_total_mb'] ) ? (int) $_POST['zip_max_total_mb'] : 512,
			'uploads_exclude'        => isset( $_POST['uploads_exclude'] ) ? sanitize_textarea_field( wp_unslash( $_POST['uploads_exclude'] ) ) : '',
			'notify_enabled'         => ! empty( $_POST['notify_enabled'] ),
			'notify_email'           => isset( $_POST['notify_email'] ) ? sanitize_text_field( wp_unslash( $_POST['notify_email'] ) ) : '',
		);
		$this->settings->save( $raw );
		$this->plugin->reschedule_cron();

		$url = add_query_arg(
			array(
				'page'           => self::PAGE_SLUG,
				'inklura_status' => 'saved',
			),
			admin_url( 'tools.php' )
		);
		wp_safe_redirect( $url );
		exit;
	}

	/** Render the admin page. */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$this->store->ensure_dir();
		$backups = $this->store->list();

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'Inklura Backups', 'inklura-backups' ) . '</h1>';

		$this->render_notice();

		echo '<p>' . esc_html__( 'Content backups (posts &amp; pages WXR export + uploads manifest) are written to a protected folder under wp-content/uploads/. Older backups are pruned automatically per your retention setting.', 'inklura-backups' ) . '</p>';

		$this->render_run_now();
		$this->render_list( $backups );
		$this->render_settings_form();

		echo '</div>';
	}

	/** Status notice from a redirect (?inklura_status=…). */
	private function render_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only display of a redirect param.
		if ( empty( $_GET['inklura_status'] ) ) {
			return;
		}
		$status = sanitize_key( wp_unslash( $_GET['inklura_status'] ) );
		$detail = isset( $_GET['inklura_detail'] ) ? sanitize_text_field( wp_unslash( $_GET['inklura_detail'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$class = 'notice-success';
		$msg   = '';
		switch ( $status ) {
			case 'created':
				/* translators: %s: backup directory name. */
				$msg = sprintf( __( 'Backup created: %s', 'inklura-backups' ), $detail );
				break;
			case 'deleted':
				/* translators: %s: backup directory name. */
				$msg = sprintf( __( 'Backup deleted: %s', 'inklura-backups' ), $detail );
				break;
			case 'restored':
				/* translators: %s: backup directory name. */
				$msg = sprintf( __( 'Backup restored (content re-imported): %s. Media files were not restored.', 'inklura-backups' ), $detail );
				break;
			case 'saved':
				$msg = __( 'Settings saved.', 'inklura-backups' );
				break;
			case 'error':
				$class = 'notice-error';
				$msg   = '' !== $detail ? $detail : __( 'Something went wrong.', 'inklura-backups' );
				break;
			default:
				return;
		}
		echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
	}

	/** The "Backup now" button. */
	private function render_run_now(): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:1em 0;">';
		echo '<input type="hidden" name="action" value="' . esc_attr( Backup::ACTION_RUN ) . '" />';
		wp_nonce_field( Backup::ACTION_RUN );
		submit_button( __( 'Backup now', 'inklura-backups' ), 'primary', 'submit', false );
		echo '</form>';
	}

	/**
	 * The backups table.
	 *
	 * @param array<int,array<string,mixed>> $backups Backup records.
	 */
	private function render_list( array $backups ): void {
		echo '<h2>' . esc_html__( 'Backups', 'inklura-backups' ) . '</h2>';

		if ( empty( $backups ) ) {
			echo '<p>' . esc_html__( 'No backups yet.', 'inklura-backups' ) . '</p>';
			return;
		}

		echo '<table class="widefat striped">';
		echo '<thead><tr>';
		echo '<th>' . esc_html__( 'Date', 'inklura-backups' ) . '</th>';
		echo '<th>' . esc_html__( 'Size', 'inklura-backups' ) . '</th>';
		echo '<th>' . esc_html__( 'Archive', 'inklura-backups' ) . '</th>';
		echo '<th>' . esc_html__( 'Integrity', 'inklura-backups' ) . '</th>';
		echo '<th>' . esc_html__( 'Posts', 'inklura-backups' ) . '</th>';
		echo '<th>' . esc_html__( 'Pages', 'inklura-backups' ) . '</th>';
		echo '<th>' . esc_html__( 'Media files', 'inklura-backups' ) . '</th>';
		echo '<th>' . esc_html__( 'Actions', 'inklura-backups' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $backups as $b ) {
			$name    = (string) $b['name'];
			$created = (int) $b['created'];
			$date    = $created
				? date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $created )
				: $name;
			$size    = size_format( (int) $b['size'], 1 );
			$posts   = null === $b['posts'] ? '—' : (string) (int) $b['posts'];
			$pages   = null === $b['pages'] ? '—' : (string) (int) $b['pages'];
			$media   = null === $b['media_files'] ? '—' : (string) (int) $b['media_files'];

			$has_archive  = ! empty( $b['has_archive'] );
			$archive_cell = $has_archive
				? esc_html( size_format( (int) $b['archive_size'], 1 ) )
				: '<span class="description">' . esc_html__( '—', 'inklura-backups' ) . '</span>';

			echo '<tr>';
			echo '<td><strong>' . esc_html( $date ) . '</strong><br/><code>' . esc_html( $name ) . '</code></td>';
			echo '<td>' . esc_html( $size ) . '</td>';
			echo '<td>' . $archive_cell . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_html above.
			echo '<td>' . $this->integrity_badge( isset( $b['integrity'] ) ? (string) $b['integrity'] : 'unknown' ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_* below.
			echo '<td>' . esc_html( $posts ) . '</td>';
			echo '<td>' . esc_html( $pages ) . '</td>';
			echo '<td>' . esc_html( $media ) . '</td>';
			echo '<td>' . $this->row_actions( $name, (bool) $b['has_content'], (bool) $b['has_manifest'], $has_archive ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_* below.
			echo '</tr>';
		}

		echo '</tbody></table>';
	}

	/**
	 * A small colored integrity badge.
	 *
	 * @param string $status One of ok|modified|missing|unknown.
	 * @return string Escaped HTML.
	 */
	private function integrity_badge( string $status ): string {
		switch ( $status ) {
			case 'ok':
				$color = '#0a7d28';
				$label = __( 'Verified', 'inklura-backups' );
				break;
			case 'modified':
				$color = '#b32d2e';
				$label = __( 'Modified', 'inklura-backups' );
				break;
			case 'missing':
				$color = '#b32d2e';
				$label = __( 'Missing files', 'inklura-backups' );
				break;
			default:
				$color = '#646970';
				$label = __( 'Not recorded', 'inklura-backups' );
				break;
		}
		return '<span style="color:' . esc_attr( $color ) . ';font-weight:600;">' . esc_html( $label ) . '</span>';
	}

	/**
	 * Download/Restore/Delete action links for a row (already-escaped HTML).
	 *
	 * @param string $name         Backup name.
	 * @param bool   $has_content  content.xml exists.
	 * @param bool   $has_manifest media-manifest.json exists.
	 * @param bool   $has_archive  archive.zip exists.
	 * @return string
	 */
	private function row_actions( string $name, bool $has_content, bool $has_manifest, bool $has_archive = false ): string {
		$nonce_dl = wp_create_nonce( Backup::ACTION_DOWNLOAD . '_' . $name );

		$dl = function ( $file ) use ( $name, $nonce_dl ) {
			return add_query_arg(
				array(
					'action'   => Backup::ACTION_DOWNLOAD,
					'backup'   => rawurlencode( $name ),
					'file'     => $file,
					'_wpnonce' => $nonce_dl,
				),
				admin_url( 'admin-post.php' )
			);
		};

		$parts = array();
		if ( $has_archive ) {
			$parts[] = '<a class="button button-small button-primary" href="' . esc_url( $dl( \Inklura\Backups\Store::ARCHIVE ) ) . '">' . esc_html__( 'Download .zip', 'inklura-backups' ) . '</a>';
		}
		if ( $has_content ) {
			$parts[] = '<a class="button button-small" href="' . esc_url( $dl( 'content.xml' ) ) . '">' . esc_html__( 'Download XML', 'inklura-backups' ) . '</a>';
		}
		if ( $has_manifest ) {
			$parts[] = '<a class="button button-small" href="' . esc_url( $dl( 'media-manifest.json' ) ) . '">' . esc_html__( 'Manifest', 'inklura-backups' ) . '</a>';
		}

		// Restore (POST form, strong confirmation: a JS prompt requiring "RESTORE").
		if ( $has_content ) {
			$confirm_msg = esc_js(
				__( 'Restore will RE-IMPORT this backup\'s content into the live site (media is NOT restored). This can create or overwrite posts/pages. Type RESTORE to confirm.', 'inklura-backups' )
			);
			$restore  = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline" onsubmit="var c=window.prompt(\'' . $confirm_msg . '\');if(c===null){return false;}this.confirm.value=c;return true;">';
			$restore .= '<input type="hidden" name="action" value="' . esc_attr( Backup::ACTION_RESTORE ) . '" />';
			$restore .= '<input type="hidden" name="backup" value="' . esc_attr( $name ) . '" />';
			$restore .= '<input type="hidden" name="confirm" value="" />';
			$restore .= wp_nonce_field( Backup::ACTION_RESTORE, '_wpnonce', true, false );
			$restore .= '<button type="submit" class="button button-small">' . esc_html__( 'Restore', 'inklura-backups' ) . '</button>';
			$restore .= '</form>';
			$parts[]  = $restore;
		}

		// Delete (POST form so it's nonce'd and not a GET side effect).
		$delete  = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline" onsubmit="return confirm(\'' . esc_attr__( 'Delete this backup permanently?', 'inklura-backups' ) . '\');">';
		$delete .= '<input type="hidden" name="action" value="' . esc_attr( Backup::ACTION_DELETE ) . '" />';
		$delete .= '<input type="hidden" name="backup" value="' . esc_attr( $name ) . '" />';
		$delete .= wp_nonce_field( Backup::ACTION_DELETE, '_wpnonce', true, false );
		$delete .= '<button type="submit" class="button button-small button-link-delete">' . esc_html__( 'Delete', 'inklura-backups' ) . '</button>';
		$delete .= '</form>';
		$parts[] = $delete;

		return implode( ' ', $parts );
	}

	/** The settings form. */
	private function render_settings_form(): void {
		$freq      = $this->settings->frequency();
		$retention = $this->settings->retention();

		$next = wp_next_scheduled( Plugin::CRON_HOOK );
		echo '<h2>' . esc_html__( 'Settings', 'inklura-backups' ) . '</h2>';

		if ( $next ) {
			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: %s: human date/time of the next scheduled backup. */
					__( 'Next scheduled backup: %s', 'inklura-backups' ),
					date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $next )
				)
			) . '</p>';
		} else {
			echo '<p class="description">' . esc_html__( 'No backup is currently scheduled.', 'inklura-backups' ) . '</p>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::SETTINGS_ACT ) . '" />';
		wp_nonce_field( self::SETTINGS_ACT );

		echo '<table class="form-table" role="presentation"><tbody>';

		// Frequency.
		echo '<tr><th scope="row"><label for="inklura-frequency">' . esc_html__( 'Schedule', 'inklura-backups' ) . '</label></th><td>';
		echo '<select name="frequency" id="inklura-frequency">';
		$labels = array(
			'off'    => __( 'Off (manual only)', 'inklura-backups' ),
			'daily'  => __( 'Daily', 'inklura-backups' ),
			'weekly' => __( 'Weekly', 'inklura-backups' ),
		);
		foreach ( $labels as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $freq, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		echo '</td></tr>';

		// Retention.
		echo '<tr><th scope="row"><label for="inklura-retention">' . esc_html__( 'Keep last N backups', 'inklura-backups' ) . '</label></th><td>';
		echo '<input type="number" min="1" max="365" name="retention" id="inklura-retention" value="' . esc_attr( (string) $retention ) . '" class="small-text" />';
		echo '<p class="description">' . esc_html__( 'Older backups beyond this count are pruned after each run.', 'inklura-backups' ) . '</p>';
		echo '</td></tr>';

		// Includes.
		echo '<tr><th scope="row">' . esc_html__( 'Include', 'inklura-backups' ) . '</th><td><fieldset>';
		echo '<label><input type="checkbox" name="include_posts" value="1"' . checked( $this->settings->include_posts(), true, false ) . ' /> ' . esc_html__( 'Posts', 'inklura-backups' ) . '</label><br/>';
		echo '<label><input type="checkbox" name="include_pages" value="1"' . checked( $this->settings->include_pages(), true, false ) . ' /> ' . esc_html__( 'Pages', 'inklura-backups' ) . '</label><br/>';
		echo '<label><input type="checkbox" name="include_media_manifest" value="1"' . checked( $this->settings->include_media_manifest(), true, false ) . ' /> ' . esc_html__( 'Uploads manifest (file list, sizes, mtimes)', 'inklura-backups' ) . '</label>';
		echo '</fieldset></td></tr>';

		// Archive (.zip).
		$zip_ok = \Inklura\Backups\Store::zip_available();
		echo '<tr><th scope="row">' . esc_html__( 'Archive (.zip)', 'inklura-backups' ) . '</th><td><fieldset>';
		echo '<label><input type="checkbox" name="zip_archive" value="1"' . checked( $this->settings->zip_archive(), true, false ) . ( $zip_ok ? '' : ' disabled' ) . ' /> ' . esc_html__( 'Package each backup as a single .zip (content.xml + metadata).', 'inklura-backups' ) . '</label><br/>';
		echo '<label><input type="checkbox" name="zip_include_uploads" value="1"' . checked( $this->settings->zip_include_uploads(), true, false ) . ( $zip_ok ? '' : ' disabled' ) . ' /> ' . esc_html__( 'Also include the actual upload files in the .zip.', 'inklura-backups' ) . '</label>';
		if ( ! $zip_ok ) {
			echo '<p class="description" style="color:#b32d2e;">' . esc_html__( 'PHP ZipArchive is not available on this server, so .zip packaging is disabled. The per-file backup (content.xml + manifest) still works.', 'inklura-backups' ) . '</p>';
		}
		echo '<p class="description">';
		echo esc_html__( 'Caps apply to the upload files only. Set 0 to disable a cap.', 'inklura-backups' ) . '<br/>';
		echo esc_html__( 'Max per-file (MB):', 'inklura-backups' ) . ' <input type="number" min="0" max="4096" name="zip_max_file_mb" value="' . esc_attr( (string) $this->settings->get( 'zip_max_file_mb', 64 ) ) . '" class="small-text" /> ';
		echo esc_html__( 'Max total uploads (MB):', 'inklura-backups' ) . ' <input type="number" min="0" max="51200" name="zip_max_total_mb" value="' . esc_attr( (string) $this->settings->get( 'zip_max_total_mb', 512 ) ) . '" class="small-text" />';
		echo '</p>';
		echo '</fieldset></td></tr>';

		// Uploads exclude patterns.
		echo '<tr><th scope="row"><label for="inklura-exclude">' . esc_html__( 'Exclude from uploads', 'inklura-backups' ) . '</label></th><td>';
		echo '<textarea name="uploads_exclude" id="inklura-exclude" rows="4" class="large-text code" placeholder="cache/*&#10;*.log&#10;backup-*/*">' . esc_textarea( (string) $this->settings->get( 'uploads_exclude', '' ) ) . '</textarea>';
		echo '<p class="description">' . esc_html__( 'One glob pattern per line, matched against each upload-relative path (e.g. "cache/*", "*.log"). Applies to both the manifest scan and the .zip.', 'inklura-backups' ) . '</p>';
		echo '</td></tr>';

		// Notifications.
		echo '<tr><th scope="row">' . esc_html__( 'Email notifications', 'inklura-backups' ) . '</th><td><fieldset>';
		echo '<label><input type="checkbox" name="notify_enabled" value="1"' . checked( $this->settings->notify_enabled(), true, false ) . ' /> ' . esc_html__( 'Email on backup completion (success and failure).', 'inklura-backups' ) . '</label><br/>';
		echo '<label>' . esc_html__( 'Recipient:', 'inklura-backups' ) . ' <input type="email" name="notify_email" value="' . esc_attr( (string) $this->settings->get( 'notify_email', '' ) ) . '" class="regular-text" placeholder="' . esc_attr( (string) get_option( 'admin_email', '' ) ) . '" /></label>';
		echo '<p class="description">' . esc_html__( 'Leave blank to use the site admin email. Sent via the bext mail path when available, falling back to wp_mail().', 'inklura-backups' ) . '</p>';
		echo '</fieldset></td></tr>';

		// Queue offload.
		echo '<tr><th scope="row">' . esc_html__( 'Advanced', 'inklura-backups' ) . '</th><td><fieldset>';
		echo '<label><input type="checkbox" name="use_queue" value="1"' . checked( $this->settings->use_queue(), true, false ) . ' /> ' . esc_html__( 'Offload scheduled exports to the bext queue when reachable (falls back to a direct run).', 'inklura-backups' ) . '</label>';
		echo '</fieldset></td></tr>';

		echo '</tbody></table>';
		submit_button( __( 'Save settings', 'inklura-backups' ) );
		echo '</form>';
	}
}
