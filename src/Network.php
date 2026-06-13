<?php
/**
 * Network admin (multisite): a network-defaults page so a network admin can set
 * the default schedule / retention / includes that apply to every blog unless a
 * blog overrides them locally. Per-blog cron + storage remain blog-scoped.
 *
 * @package Inklura\Backups
 */

namespace Inklura\Backups;

defined( 'ABSPATH' ) || exit;

class Network {

	const PAGE_SLUG = 'inklura-backups-network';
	const SAVE_ACT  = 'inklura_backups_save_network';

	/** @var Settings */
	private $settings;

	/** @var Plugin */
	private $plugin;

	public function __construct( Settings $settings, Plugin $plugin ) {
		$this->settings = $settings;
		$this->plugin   = $plugin;
	}

	public function register(): void {
		add_action( 'network_admin_menu', array( $this, 'add_menu' ) );
		add_action( 'network_admin_edit_' . self::SAVE_ACT, array( $this, 'handle_save' ) );
	}

	public function add_menu(): void {
		add_submenu_page(
			'settings.php',
			__( 'Inklura Backups', 'inklura-backups' ),
			__( 'Inklura Backups', 'inklura-backups' ),
			'manage_network_options',
			self::PAGE_SLUG,
			array( $this, 'render' )
		);
	}

	/** Persist network defaults (a site option). */
	public function handle_save(): void {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to change network settings.', 'inklura-backups' ), 403 );
		}
		check_admin_referer( self::SAVE_ACT );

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
		$this->settings->save_network( $raw );

		$url = add_query_arg(
			array(
				'page'    => self::PAGE_SLUG,
				'updated' => 'true',
			),
			network_admin_url( 'settings.php' )
		);
		wp_safe_redirect( $url );
		exit;
	}

	/** Render the network defaults page. */
	public function render(): void {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			return;
		}

		$net  = get_site_option( Settings::NETWORK_OPTION, array() );
		$net  = is_array( $net ) ? $net : array();
		$d    = Settings::defaults();
		$get  = function ( $k ) use ( $net, $d ) {
			return array_key_exists( $k, $net ) ? $net[ $k ] : $d[ $k ];
		};

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'Inklura Backups — Network defaults', 'inklura-backups' ) . '</h1>';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display of a redirect param.
		if ( ! empty( $_GET['updated'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Network defaults saved.', 'inklura-backups' ) . '</p></div>';
		}

		echo '<p>' . esc_html__( 'These defaults apply to every site on the network unless a site overrides them on its own Tools → Inklura Backups page.', 'inklura-backups' ) . '</p>';

		echo '<form method="post" action="' . esc_url( network_admin_url( 'edit.php?action=' . self::SAVE_ACT ) ) . '">';
		wp_nonce_field( self::SAVE_ACT );
		echo '<table class="form-table" role="presentation"><tbody>';

		echo '<tr><th scope="row"><label for="inklura-net-frequency">' . esc_html__( 'Schedule', 'inklura-backups' ) . '</label></th><td>';
		echo '<select name="frequency" id="inklura-net-frequency">';
		$labels = array(
			'off'    => __( 'Off (manual only)', 'inklura-backups' ),
			'daily'  => __( 'Daily', 'inklura-backups' ),
			'weekly' => __( 'Weekly', 'inklura-backups' ),
		);
		$cur_freq = (string) $get( 'frequency' );
		foreach ( $labels as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $cur_freq, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></td></tr>';

		echo '<tr><th scope="row"><label for="inklura-net-retention">' . esc_html__( 'Keep last N backups', 'inklura-backups' ) . '</label></th><td>';
		echo '<input type="number" min="1" max="365" name="retention" id="inklura-net-retention" value="' . esc_attr( (string) (int) $get( 'retention' ) ) . '" class="small-text" /></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Include', 'inklura-backups' ) . '</th><td><fieldset>';
		echo '<label><input type="checkbox" name="include_posts" value="1"' . checked( (bool) $get( 'include_posts' ), true, false ) . ' /> ' . esc_html__( 'Posts', 'inklura-backups' ) . '</label><br/>';
		echo '<label><input type="checkbox" name="include_pages" value="1"' . checked( (bool) $get( 'include_pages' ), true, false ) . ' /> ' . esc_html__( 'Pages', 'inklura-backups' ) . '</label><br/>';
		echo '<label><input type="checkbox" name="include_media_manifest" value="1"' . checked( (bool) $get( 'include_media_manifest' ), true, false ) . ' /> ' . esc_html__( 'Uploads manifest', 'inklura-backups' ) . '</label>';
		echo '</fieldset></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Archive (.zip)', 'inklura-backups' ) . '</th><td><fieldset>';
		echo '<label><input type="checkbox" name="zip_archive" value="1"' . checked( (bool) $get( 'zip_archive' ), true, false ) . ' /> ' . esc_html__( 'Package each backup as a single .zip.', 'inklura-backups' ) . '</label><br/>';
		echo '<label><input type="checkbox" name="zip_include_uploads" value="1"' . checked( (bool) $get( 'zip_include_uploads' ), true, false ) . ' /> ' . esc_html__( 'Also include the actual upload files in the .zip.', 'inklura-backups' ) . '</label>';
		echo '<p class="description">';
		echo esc_html__( 'Max per-file (MB):', 'inklura-backups' ) . ' <input type="number" min="0" max="4096" name="zip_max_file_mb" value="' . esc_attr( (string) (int) $get( 'zip_max_file_mb' ) ) . '" class="small-text" /> ';
		echo esc_html__( 'Max total uploads (MB):', 'inklura-backups' ) . ' <input type="number" min="0" max="51200" name="zip_max_total_mb" value="' . esc_attr( (string) (int) $get( 'zip_max_total_mb' ) ) . '" class="small-text" />';
		echo '</p>';
		echo '</fieldset></td></tr>';

		echo '<tr><th scope="row"><label for="inklura-net-exclude">' . esc_html__( 'Exclude from uploads', 'inklura-backups' ) . '</label></th><td>';
		echo '<textarea name="uploads_exclude" id="inklura-net-exclude" rows="3" class="large-text code">' . esc_textarea( (string) $get( 'uploads_exclude' ) ) . '</textarea>';
		echo '<p class="description">' . esc_html__( 'One glob pattern per line (e.g. "cache/*", "*.log").', 'inklura-backups' ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Email notifications', 'inklura-backups' ) . '</th><td><fieldset>';
		echo '<label><input type="checkbox" name="notify_enabled" value="1"' . checked( (bool) $get( 'notify_enabled' ), true, false ) . ' /> ' . esc_html__( 'Email on backup completion (success and failure).', 'inklura-backups' ) . '</label><br/>';
		echo '<label>' . esc_html__( 'Recipient:', 'inklura-backups' ) . ' <input type="email" name="notify_email" value="' . esc_attr( (string) $get( 'notify_email' ) ) . '" class="regular-text" /></label>';
		echo '</fieldset></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Advanced', 'inklura-backups' ) . '</th><td><fieldset>';
		echo '<label><input type="checkbox" name="use_queue" value="1"' . checked( (bool) $get( 'use_queue' ), true, false ) . ' /> ' . esc_html__( 'Offload scheduled exports to the bext queue when reachable.', 'inklura-backups' ) . '</label>';
		echo '</fieldset></td></tr>';

		echo '</tbody></table>';
		submit_button( __( 'Save network defaults', 'inklura-backups' ) );
		echo '</form>';
		echo '</div>';
	}
}
