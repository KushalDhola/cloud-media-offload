<?php
/**
 * Admin settings page for Cloud Media Offload.
 *
 * Provides a settings page under "Settings > Cloud Offload" with:
 * - Provider selection (7 cloud providers)
 * - Dynamic credential fields per provider (isolated per provider)
 * - Connection test (tests submitted form values and auto-saves on success)
 * - Bulk offload / restore tools
 * - Optional Smart Cleanup management (with enable checkbox and grace period)
 * - Unattached media scanner
 * - Migration tool from legacy plugin
 *
 * @package Cloud_Media_Offload
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CMO_Admin {

	/** @var CMO_Admin */
	private static $instance = null;

	/**
	 * Get singleton instance.
	 *
	 * @return CMO_Admin
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor — register admin hooks.
	 */
	private function __construct() {
		add_action( 'admin_menu', array( $this, 'add_menu_page' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'wp_ajax_cmo_test_connection', array( $this, 'ajax_test_connection' ) );
		add_action( 'wp_ajax_cmo_migrate_from_vr2', array( $this, 'ajax_migrate' ) );
		add_filter( 'plugin_action_links_' . CMO_PLUGIN_BASENAME, array( $this, 'add_action_links' ) );
	}

	/**
	 * Add settings page to admin menu.
	 */
	public function add_menu_page() {
		add_options_page(
			__( 'Cloud Offload', 'cloud-media-offload' ),
			__( 'Cloud Offload', 'cloud-media-offload' ),
			'manage_options',
			'cmo-settings',
			array( $this, 'render_settings_page' )
		);
	}

	/**
	 * Add Settings link on Plugins list page.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public function add_action_links( $links ) {
		$settings_link = '<a href="' . admin_url( 'options-general.php?page=cmo-settings' ) . '">' . __( 'Settings', 'cloud-media-offload' ) . '</a>';
		array_unshift( $links, $settings_link );
		return $links;
	}

	/**
	 * Register settings with Settings API.
	 */
	public function register_settings() {
		register_setting( 'cmo_settings_group', 'cmo_settings', array(
			'sanitize_callback' => array( $this, 'sanitize_settings' ),
		) );
	}

	/**
	 * Sanitize settings before save.
	 *
	 * @param array $input Raw settings input.
	 * @return array Sanitized settings.
	 */
	public function sanitize_settings( $input ) {
		$existing  = get_option( 'cmo_settings', array() );
		if ( empty( $existing ) ) {
			$existing = get_option( 'wco_settings', array() );
		}
		$sanitized = array();

		$sanitized['provider']       = sanitize_text_field( $input['provider'] ?? 'cloudflare_r2' );
		$sanitized['public_url']     = esc_url_raw( $input['public_url'] ?? '' );
		$sanitized['path_prefix']    = sanitize_text_field( $input['path_prefix'] ?? '' );
		$sanitized['remove_local']   = ! empty( $input['remove_local'] ) ? 1 : 0;
		$sanitized['enable_cleanup'] = ! empty( $input['enable_cleanup'] ) ? 1 : 0;
		$sanitized['cleanup_days']   = absint( $input['cleanup_days'] ?? 7 ) ?: 7;

		$providers              = CMO_Provider::get_providers();
		$sanitized['providers'] = isset( $existing['providers'] ) && is_array( $existing['providers'] )
			? $existing['providers']
			: array();

		foreach ( $providers as $pid => $prov ) {
			if ( ! isset( $sanitized['providers'][ $pid ] ) ) {
				$sanitized['providers'][ $pid ] = array();
			}

			$input_fields = isset( $input['providers'][ $pid ] ) && is_array( $input['providers'][ $pid ] )
				? $input['providers'][ $pid ]
				: array();

			if ( empty( $input_fields ) && isset( $input['provider'] ) && $input['provider'] === $pid ) {
				$input_fields = $input;
			}

			if ( ! empty( $input_fields ) ) {
				foreach ( $prov['fields'] as $field ) {
					$fkey = $field['key'];
					if ( isset( $input_fields[ $fkey ] ) ) {
						$val = $input_fields[ $fkey ];
						if ( 'url' === $field['type'] ) {
							$sanitized['providers'][ $pid ][ $fkey ] = esc_url_raw( $val );
						} else {
							$sanitized['providers'][ $pid ][ $fkey ] = sanitize_text_field( $val );
						}
					}
				}
			}
		}

		return $sanitized;
	}

	/**
	 * AJAX: Test connection to the selected provider using submitted form data.
	 */
	public function ajax_test_connection() {
		check_ajax_referer( 'cmo_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Unauthorized.', 'cloud-media-offload' ) );
		}

		if ( ! empty( $_POST['form_data'] ) ) {
			// Properly unslash before parsing form_data per WPCS security rule
			$raw_str = wp_unslash( $_POST['form_data'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			parse_str( $raw_str, $raw_form );
			$raw_settings = isset( $raw_form['cmo_settings'] ) ? $raw_form['cmo_settings'] : ( isset( $raw_form['wco_settings'] ) ? $raw_form['wco_settings'] : array() );
			$settings     = $this->sanitize_settings( $raw_settings );
		} else {
			$settings = get_option( 'cmo_settings', array() );
			if ( empty( $settings ) ) {
				$settings = get_option( 'wco_settings', array() );
			}
		}

		$client = CMO_Provider::get_client( $settings );
		if ( ! $client ) {
			wp_send_json_error( __( 'Please fill in all required credentials for the selected provider.', 'cloud-media-offload' ) );
		}

		$result = $client->test_connection();
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}

		if ( ! empty( $_POST['form_data'] ) ) {
			update_option( 'cmo_settings', $settings );
		}

		$provider_name = '';
		$provider_id   = $settings['provider'] ?? '';
		$provider      = CMO_Provider::get_provider( $provider_id );
		if ( $provider ) {
			$provider_name = $provider['name'];
		}

		wp_send_json_success( sprintf(
			/* translators: %s: provider name */
			__( 'Connection successful! Credentials for %s are valid and settings have been automatically saved.', 'cloud-media-offload' ),
			$provider_name
		) );
	}

	/**
	 * AJAX: Migrate settings and metadata from the legacy plugin.
	 */
	public function ajax_migrate() {
		check_ajax_referer( 'cmo_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Unauthorized.', 'cloud-media-offload' ) );
		}

		global $wpdb;

		$old_settings = get_option( 'vr2_settings', array() );
		if ( empty( $old_settings ) ) {
			$old_settings = get_option( 'wco_settings', array() );
		}
		if ( empty( $old_settings ) ) {
			wp_send_json_error( __( 'No legacy settings found to migrate.', 'cloud-media-offload' ) );
		}

		$existing     = get_option( 'cmo_settings', array() );
		$new_settings = array(
			'provider'       => 'cloudflare_r2',
			'public_url'     => $old_settings['public_url'] ?? '',
			'path_prefix'    => $old_settings['path_prefix'] ?? '',
			'remove_local'   => $old_settings['remove_local'] ?? 0,
			'enable_cleanup' => 1,
			'cleanup_days'   => $old_settings['cleanup_days'] ?? 7,
			'providers'      => isset( $existing['providers'] ) ? $existing['providers'] : array(),
		);

		$new_settings['providers']['cloudflare_r2'] = array(
			'account_id'  => $old_settings['account_id'] ?? '',
			'access_key'  => $old_settings['access_key'] ?? '',
			'secret_key'  => $old_settings['secret_key'] ?? '',
			'bucket_name' => $old_settings['bucket_name'] ?? '',
		);

		update_option( 'cmo_settings', $new_settings );

		$meta_map = array(
			'_vr2_offloaded'     => '_cmo_offloaded',
			'_vr2_key'           => '_cmo_key',
			'_vr2_files'         => '_cmo_files',
			'_vr2_local_removed' => '_cmo_local_removed',
			'_vr2_delinked_at'   => '_cmo_delinked_at',
			'_wco_offloaded'     => '_cmo_offloaded',
			'_wco_key'           => '_cmo_key',
			'_wco_files'         => '_cmo_files',
			'_wco_local_removed' => '_cmo_local_removed',
			'_wco_delinked_at'   => '_cmo_delinked_at',
		);

		$migrated_count = 0;
		foreach ( $meta_map as $old_key => $new_key ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$count = $wpdb->query( $wpdb->prepare(
				"INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value)
				 SELECT pm.post_id, %s, pm.meta_value
				 FROM {$wpdb->postmeta} pm
				 WHERE pm.meta_key = %s
				   AND NOT EXISTS (
				       SELECT 1 FROM {$wpdb->postmeta} pm2
				       WHERE pm2.post_id = pm.post_id AND pm2.meta_key = %s
				   )",
				$new_key,
				$old_key,
				$new_key
			) );
			$migrated_count += (int) $count;
		}

		$old_cleanup = get_option( 'vr2_last_cleanup' );
		if ( $old_cleanup ) {
			update_option( 'cmo_last_cleanup', $old_cleanup );
		}

		wp_clear_scheduled_hook( 'vr2_daily_cleanup' );
		wp_clear_scheduled_hook( 'wco_daily_cleanup' );

		wp_send_json_success( sprintf(
			/* translators: %d: number of metadata rows migrated */
			__( 'Migration complete! Settings imported and %d metadata rows migrated. You can now deactivate the old plugin.', 'cloud-media-offload' ),
			$migrated_count
		) );
	}

	/**
	 * Render the settings page.
	 */
	public function render_settings_page() {
		$settings      = get_option( 'cmo_settings', array() );
		if ( empty( $settings ) ) {
			$settings = get_option( 'wco_settings', array() );
		}
		$stats         = CMO_Offloader::get_instance()->get_stats();
		$cleanup_stats = CMO_Cleanup::get_instance()->get_stats();
		$providers     = CMO_Provider::get_providers();
		$has_legacy    = (bool) ( get_option( 'vr2_settings', false ) || get_option( 'wco_settings', false ) );

		$s = wp_parse_args( $settings, array(
			'provider'       => 'cloudflare_r2',
			'public_url'     => '',
			'path_prefix'    => '',
			'remove_local'   => 0,
			'enable_cleanup' => 0,
			'cleanup_days'   => 7,
			'providers'      => array(),
		) );
		?>
		<style>
			.cmo-wrap { max-width: 880px; }
			.cmo-wrap h1 { display: flex; align-items: center; gap: 10px; }
			.cmo-wrap h1 .dashicons { font-size: 28px; width: 28px; height: 28px; color: #3858e9; }

			.cmo-card {
				background: #fff;
				border: 1px solid #dcdcde;
				border-radius: 8px;
				padding: 24px;
				margin-bottom: 20px;
				box-shadow: 0 1px 3px rgba(0,0,0,0.04);
			}
			.cmo-card h2 {
				margin: 0 0 16px;
				padding: 0;
				font-size: 16px;
				font-weight: 600;
				display: flex;
				align-items: center;
				gap: 8px;
			}
			.cmo-card h2 .dashicons { color: #3858e9; }

			/* Provider Picker */
			.cmo-provider-grid {
				display: grid;
				grid-template-columns: repeat(auto-fill, minmax(180px, 1fr));
				gap: 10px;
				margin-bottom: 20px;
			}
			.cmo-provider-card {
				display: flex;
				align-items: center;
				gap: 10px;
				padding: 14px 12px;
				border: 2px solid #dcdcde;
				border-radius: 8px;
				cursor: pointer;
				transition: all 0.2s ease;
				background: #fff;
			}
			.cmo-provider-card:hover { border-color: #8c8f94; background: #f9f9f9; }
			.cmo-provider-card.active { border-color: #3858e9; background: #f0f3ff; box-shadow: 0 0 0 1px #3858e9; }
			.cmo-provider-card input[type="radio"] { display: none; }
			.cmo-provider-icon {
				width: 36px; height: 36px; border-radius: 8px;
				display: flex; align-items: center; justify-content: center;
				font-weight: 800; font-size: 13px; color: #fff;
				flex-shrink: 0;
			}
			.cmo-provider-info strong { display: block; font-size: 13px; line-height: 1.3; }
			.cmo-provider-info small { font-size: 11px; color: #646970; }

			/* Provider Fields */
			.cmo-provider-fields { display: none; }
			.cmo-provider-fields.active { display: block; }

			/* Form Fields */
			.cmo-field { margin-bottom: 16px; }
			.cmo-field label {
				display: block;
				font-weight: 500;
				margin-bottom: 6px;
				font-size: 13px;
			}
			.cmo-field input[type="text"],
			.cmo-field input[type="password"],
			.cmo-field input[type="url"],
			.cmo-field select {
				width: 100%;
				max-width: 500px;
				padding: 8px 12px;
				border: 1px solid #8c8f94;
				border-radius: 4px;
				font-size: 13px;
			}
			.cmo-field .description {
				margin-top: 4px;
				font-size: 12px;
				color: #646970;
			}
			.cmo-field-row { display: flex; gap: 20px; }
			.cmo-field-row .cmo-field { flex: 1; }

			.cmo-toggle-wrap {
				display: flex;
				align-items: center;
				gap: 12px;
				padding: 12px 16px;
				background: #f6f7f7;
				border-radius: 6px;
				border: 1px solid #dcdcde;
			}
			.cmo-toggle-wrap input[type="checkbox"] { width: 18px; height: 18px; margin: 0; }
			.cmo-toggle-label { font-weight: 500; font-size: 13px; }
			.cmo-toggle-desc { font-size: 12px; color: #646970; margin: 0; }

			/* Stats cards */
			.cmo-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 12px; margin-bottom: 20px; }
			.cmo-stat {
				text-align: center;
				padding: 16px 12px;
				background: #f0f0f1;
				border-radius: 8px;
			}
			.cmo-stat-value { font-size: 28px; font-weight: 700; color: #1d2327; line-height: 1.2; }
			.cmo-stat-label { font-size: 12px; color: #646970; margin-top: 4px; text-transform: uppercase; letter-spacing: 0.5px; }
			.cmo-stat.success { background: #edfaef; }
			.cmo-stat.success .cmo-stat-value { color: #00a32a; }
			.cmo-stat.warning { background: #fef8ee; }
			.cmo-stat.warning .cmo-stat-value { color: #dba617; }
			.cmo-stat.danger { background: #fcf0f1; }
			.cmo-stat.danger .cmo-stat-value { color: #d63638; }

			/* Progress bar */
			.cmo-progress { display: none; margin: 16px 0; }
			.cmo-progress-bar {
				height: 24px; background: #f0f0f1;
				border-radius: 12px; overflow: hidden; position: relative;
			}
			.cmo-progress-fill {
				height: 100%;
				background: linear-gradient(135deg, #3858e9 0%, #00a32a 100%);
				border-radius: 12px; transition: width 0.3s ease;
			}
			.cmo-progress-text { margin-top: 8px; font-size: 13px; color: #646970; }
			.cmo-progress-log {
				max-height: 150px; overflow-y: auto; margin-top: 12px;
				padding: 10px; background: #1d2327; color: #50c878;
				border-radius: 6px; font-family: monospace; font-size: 12px;
				line-height: 1.6; display: none;
			}

			/* Buttons */
			.cmo-btn-group { display: flex; gap: 10px; flex-wrap: wrap; }
			.cmo-btn-test {
				background: #f0f0f1 !important; border-color: #8c8f94 !important; color: #1d2327 !important;
			}
			.cmo-btn-test:hover { background: #dcdcde !important; }

			.cmo-notice {
				padding: 10px 14px; border-radius: 6px; margin: 12px 0; font-size: 13px; display: none;
			}
			.cmo-notice.success { background: #edfaef; border: 1px solid #00a32a; color: #00a32a; }
			.cmo-notice.error { background: #fcf0f1; border: 1px solid #d63638; color: #d63638; }

			.cmo-warning-box {
				padding: 12px 16px; background: #fef8ee; border: 1px solid #dba617;
				border-radius: 6px; font-size: 12px; color: #6e4e00; margin-top: 8px;
			}
			.cmo-warning-box .dashicons { font-size: 16px; width: 16px; height: 16px; vertical-align: text-bottom; margin-right: 4px; }

			.cmo-secret-toggle { cursor: pointer; color: #3858e9; font-size: 12px; margin-left: 8px; }

			/* Migration banner */
			.cmo-migrate-banner {
				background: linear-gradient(135deg, #f0f3ff, #fff); border: 1px solid #3858e9;
				border-radius: 8px; padding: 16px 20px; margin-bottom: 20px;
				display: flex; align-items: center; gap: 16px;
			}
			.cmo-migrate-banner .dashicons { font-size: 32px; width: 32px; height: 32px; color: #3858e9; }
			.cmo-migrate-banner p { margin: 0; font-size: 13px; color: #1d2327; }

			/* Queue table */
			.cmo-queue-table { width: 100%; border-collapse: collapse; margin-top: 12px; }
			.cmo-queue-table th { text-align: left; padding: 8px 10px; font-size: 12px; color: #646970; border-bottom: 2px solid #dcdcde; text-transform: uppercase; letter-spacing: 0.5px; }
			.cmo-queue-table td { padding: 8px 10px; border-bottom: 1px solid #f0f0f1; font-size: 13px; vertical-align: middle; }
			.cmo-queue-table tr:hover td { background: #f9f9f9; }
			.cmo-queue-thumb { width: 40px; height: 40px; object-fit: cover; border-radius: 4px; background: #f0f0f1; }
			.cmo-badge { display: inline-block; padding: 2px 8px; border-radius: 10px; font-size: 11px; font-weight: 600; }
			.cmo-badge.expired { background: #fcf0f1; color: #d63638; }
			.cmo-badge.grace { background: #fef8ee; color: #dba617; }
			.cmo-restore-btn { font-size: 12px; color: #3858e9; cursor: pointer; background: none; border: none; padding: 0; text-decoration: underline; }
			.cmo-restore-btn:hover { color: #1d2327; }
			.cmo-cleanup-days-input { width: 60px !important; min-width: 60px !important; text-align: center; }
		</style>

		<div class="wrap cmo-wrap">
			<h1>
				<span class="dashicons dashicons-cloud-saved"></span>
				<?php esc_html_e( 'Cloud Media Offload', 'cloud-media-offload' ); ?>
			</h1>
			<p style="color:#646970;margin-top:-4px;">
				<?php esc_html_e( 'Offload your WordPress media to cloud storage. Save server disk space, serve via CDN.', 'cloud-media-offload' ); ?>
			</p>

			<?php // ─── Migration Banner ─── ?>
			<?php if ( $has_legacy ) : ?>
			<div class="cmo-migrate-banner" id="cmo-migrate-banner">
				<span class="dashicons dashicons-update"></span>
				<div>
					<p><strong><?php esc_html_e( 'Legacy Plugin Detected', 'cloud-media-offload' ); ?></strong></p>
					<p><?php esc_html_e( 'We found existing settings from the legacy offload plugin. Import your credentials and metadata with one click.', 'cloud-media-offload' ); ?></p>
					<button type="button" class="button button-primary" id="cmo-migrate-btn" style="margin-top:8px;">
						<span class="dashicons dashicons-migrate" style="font-size:16px;width:16px;height:16px;line-height:28px;"></span>
						<?php esc_html_e( 'Import Settings & Metadata', 'cloud-media-offload' ); ?>
					</button>
					<div class="cmo-notice" id="cmo-migrate-notice" style="margin-top:8px;"></div>
				</div>
			</div>
			<?php endif; ?>

			<!-- ─── Statistics ─── -->
			<div class="cmo-card">
				<h2><span class="dashicons dashicons-chart-bar"></span> <?php esc_html_e( 'Media Statistics', 'cloud-media-offload' ); ?></h2>
				<div class="cmo-stats" id="cmo-stats">
					<div class="cmo-stat">
						<div class="cmo-stat-value"><?php echo esc_html( absint( $stats['total'] ) ); ?></div>
						<div class="cmo-stat-label"><?php esc_html_e( 'Total Media', 'cloud-media-offload' ); ?></div>
					</div>
					<div class="cmo-stat success">
						<div class="cmo-stat-value"><?php echo esc_html( absint( $stats['offloaded'] ) ); ?></div>
						<div class="cmo-stat-label"><?php esc_html_e( 'Offloaded', 'cloud-media-offload' ); ?></div>
					</div>
					<div class="cmo-stat warning">
						<div class="cmo-stat-value"><?php echo esc_html( absint( $stats['not_offloaded'] ) ); ?></div>
						<div class="cmo-stat-label"><?php esc_html_e( 'Pending', 'cloud-media-offload' ); ?></div>
					</div>
					<div class="cmo-stat">
						<div class="cmo-stat-value"><?php echo esc_html( $stats['percentage'] ); ?>%</div>
						<div class="cmo-stat-label"><?php esc_html_e( 'Complete', 'cloud-media-offload' ); ?></div>
					</div>
				</div>
			</div>

			<form method="post" action="options.php" id="cmo-settings-form">
				<?php settings_fields( 'cmo_settings_group' ); ?>

				<!-- ─── Storage Provider ─── -->
				<div class="cmo-card">
					<h2><span class="dashicons dashicons-cloud"></span> <?php esc_html_e( 'Storage Provider', 'cloud-media-offload' ); ?></h2>
					<p style="color:#646970;margin:0 0 14px;font-size:13px;"><?php esc_html_e( 'Select your cloud storage provider, then enter your credentials below.', 'cloud-media-offload' ); ?></p>

					<div class="cmo-provider-grid">
						<?php foreach ( $providers as $pid => $prov ) : ?>
						<label class="cmo-provider-card<?php echo ( $s['provider'] === $pid ) ? ' active' : ''; ?>" data-provider="<?php echo esc_attr( $pid ); ?>">
							<input type="radio" name="cmo_settings[provider]" value="<?php echo esc_attr( $pid ); ?>"
								<?php checked( $s['provider'], $pid ); ?> />
							<span class="cmo-provider-icon" style="background:<?php echo esc_attr( $prov['color'] ); ?>;"><?php echo esc_html( $prov['short'] ); ?></span>
							<div class="cmo-provider-info">
								<strong><?php echo esc_html( $prov['name'] ); ?></strong>
								<small><?php echo esc_html( $prov['description'] ); ?></small>
							</div>
						</label>
						<?php endforeach; ?>
					</div>

					<!-- Dynamic credential fields per provider -->
					<?php foreach ( $providers as $pid => $prov ) :
						$prov_creds = CMO_Provider::get_provider_credentials( $s, $pid );
					?>
					<div class="cmo-provider-fields<?php echo ( $s['provider'] === $pid ) ? ' active' : ''; ?>" data-provider="<?php echo esc_attr( $pid ); ?>">
						<?php foreach ( $prov['fields'] as $field ) :
							$field_key  = $field['key'];
							$field_val  = $prov_creds[ $field_key ] ?? '';
							$field_type = $field['type'];
							$field_id   = 'cmo_' . $pid . '_' . $field_key;
						?>
						<div class="cmo-field">
							<label for="<?php echo esc_attr( $field_id ); ?>">
								<?php echo esc_html( $field['label'] ); ?>
								<?php if ( 'password' === $field_type ) : ?>
									<span class="cmo-secret-toggle" data-target="<?php echo esc_attr( $field_id ); ?>"><?php esc_html_e( '(show)', 'cloud-media-offload' ); ?></span>
								<?php endif; ?>
							</label>
							<?php if ( 'select' === $field_type && ! empty( $prov['regions'] ) ) : ?>
								<select name="cmo_settings[providers][<?php echo esc_attr( $pid ); ?>][<?php echo esc_attr( $field_key ); ?>]" id="<?php echo esc_attr( $field_id ); ?>">
									<?php foreach ( $prov['regions'] as $rval => $rlabel ) : ?>
										<option value="<?php echo esc_attr( $rval ); ?>" <?php selected( $field_val, $rval ); ?>>
											<?php echo esc_html( $rlabel . ' (' . $rval . ')' ); ?>
										</option>
									<?php endforeach; ?>
								</select>
							<?php else : ?>
								<input type="<?php echo esc_attr( $field_type ); ?>"
									name="cmo_settings[providers][<?php echo esc_attr( $pid ); ?>][<?php echo esc_attr( $field_key ); ?>]"
									id="<?php echo esc_attr( $field_id ); ?>"
									value="<?php echo esc_attr( $field_val ); ?>"
									placeholder="<?php echo esc_attr( $field['placeholder'] ?? '' ); ?>" />
							<?php endif; ?>
							<?php if ( ! empty( $field['help'] ) ) : ?>
								<p class="description"><?php echo esc_html( $field['help'] ); ?></p>
							<?php endif; ?>
						</div>
						<?php endforeach; ?>
					</div>
					<?php endforeach; ?>

					<!-- Test connection -->
					<div class="cmo-btn-group" style="margin-top:16px;">
						<button type="button" class="button cmo-btn-test" id="cmo-test-connection">
							<span class="dashicons dashicons-admin-plugins" style="font-size:16px;width:16px;height:16px;line-height:28px;"></span>
							<?php esc_html_e( 'Test Connection', 'cloud-media-offload' ); ?>
						</button>
					</div>
					<div class="cmo-notice" id="cmo-test-notice"></div>
				</div>

				<!-- ─── Delivery Settings ─── -->
				<div class="cmo-card">
					<h2><span class="dashicons dashicons-performance"></span> <?php esc_html_e( 'Delivery Settings', 'cloud-media-offload' ); ?></h2>

					<div class="cmo-field">
						<label for="cmo_public_url"><?php esc_html_e( 'Public URL / CDN Domain', 'cloud-media-offload' ); ?></label>
						<input type="url" name="cmo_settings[public_url]" id="cmo_public_url"
							value="<?php echo esc_attr( $s['public_url'] ); ?>"
							placeholder="https://cdn.yoursite.com" />
						<p class="description"><?php esc_html_e( 'The public URL where your files are served from (CDN domain or storage public URL).', 'cloud-media-offload' ); ?></p>
					</div>

					<div class="cmo-field">
						<label for="cmo_path_prefix"><?php esc_html_e( 'Path Prefix (optional)', 'cloud-media-offload' ); ?></label>
						<input type="text" name="cmo_settings[path_prefix]" id="cmo_path_prefix"
							value="<?php echo esc_attr( $s['path_prefix'] ); ?>"
							placeholder="wp-content/uploads" />
						<p class="description"><?php esc_html_e( 'Optional prefix added to all object keys. Leave empty to store files at bucket root with their year/month structure.', 'cloud-media-offload' ); ?></p>
					</div>

					<div class="cmo-field">
						<div class="cmo-toggle-wrap">
							<input type="checkbox" name="cmo_settings[remove_local]" id="cmo_remove_local" value="1"
								<?php checked( $s['remove_local'], 1 ); ?> />
							<div>
								<div class="cmo-toggle-label"><?php esc_html_e( 'Remove local files after offloading', 'cloud-media-offload' ); ?></div>
								<p class="cmo-toggle-desc"><?php esc_html_e( 'Deletes local copies from your server after successful upload. Saves disk space.', 'cloud-media-offload' ); ?></p>
							</div>
						</div>
						<div class="cmo-warning-box">
							<span class="dashicons dashicons-warning"></span>
							<?php esc_html_e( 'If you remove local files, image editing and thumbnail regeneration in WordPress will not work unless the file is re-downloaded. Only enable this if you are sure.', 'cloud-media-offload' ); ?>
						</div>
					</div>

					<!-- Optional Orphan Cleanup Toggle -->
					<div class="cmo-field" style="margin-top: 20px;">
						<div class="cmo-toggle-wrap">
							<input type="checkbox" name="cmo_settings[enable_cleanup]" id="cmo_enable_cleanup" value="1"
								<?php checked( $s['enable_cleanup'], 1 ); ?> />
							<div>
								<div class="cmo-toggle-label"><?php esc_html_e( 'Enable Smart Orphan Cleanup', 'cloud-media-offload' ); ?></div>
								<p class="cmo-toggle-desc"><?php esc_html_e( 'Automatically queue delinked product images for permanent deletion after a grace period.', 'cloud-media-offload' ); ?></p>
							</div>
						</div>
					</div>

					<div class="cmo-field" id="cmo-grace-period-wrap" style="margin-top: 16px; <?php echo empty( $s['enable_cleanup'] ) ? 'display:none;' : ''; ?>">
						<label for="cmo_cleanup_days"><?php esc_html_e( 'Orphan Cleanup Grace Period', 'cloud-media-offload' ); ?></label>
						<div style="display:flex;align-items:center;gap:8px;">
							<input type="text" name="cmo_settings[cleanup_days]" id="cmo_cleanup_days"
								class="cmo-cleanup-days-input"
								value="<?php echo esc_attr( $s['cleanup_days'] ); ?>" />
							<span style="font-size:13px;color:#646970;"><?php esc_html_e( 'days', 'cloud-media-offload' ); ?></span>
						</div>
						<p class="description"><?php esc_html_e( 'When a product image is removed, it\'s queued for deletion. If not reused within this period, it will be permanently deleted from WordPress and cloud storage.', 'cloud-media-offload' ); ?></p>
					</div>
				</div>

				<?php submit_button( __( 'Save Settings', 'cloud-media-offload' ), 'primary' ); ?>
			</form>

			<!-- ─── Bulk Offload ─── -->
			<div class="cmo-card">
				<h2><span class="dashicons dashicons-upload"></span> <?php esc_html_e( 'Bulk Offload', 'cloud-media-offload' ); ?></h2>
				<p style="color:#646970;margin-top:0;">
					<?php esc_html_e( 'Upload all existing media to cloud storage that hasn\'t been offloaded yet.', 'cloud-media-offload' ); ?>
				</p>

				<?php if ( $stats['not_offloaded'] > 0 ) : ?>
					<div class="cmo-btn-group">
						<button type="button" class="button button-primary" id="cmo-bulk-start">
							<span class="dashicons dashicons-upload" style="font-size:16px;width:16px;height:16px;line-height:28px;"></span>
							<?php printf(
								/* translators: %d: number of media items */
								esc_html__( 'Offload %d Media Items', 'cloud-media-offload' ),
								absint( $stats['not_offloaded'] )
							); ?>
						</button>
						<button type="button" class="button" id="cmo-bulk-stop" style="display:none;">
							<?php esc_html_e( 'Stop', 'cloud-media-offload' ); ?>
						</button>
					</div>
				<?php else : ?>
					<p style="color:#00a32a;font-weight:500;">
						<span class="dashicons dashicons-yes-alt" style="color:#00a32a;"></span>
						<?php esc_html_e( 'All media has been offloaded!', 'cloud-media-offload' ); ?>
					</p>
				<?php endif; ?>

				<div class="cmo-progress" id="cmo-progress">
					<div class="cmo-progress-bar"><div class="cmo-progress-fill" id="cmo-progress-fill" style="width:0%;"></div></div>
					<div class="cmo-progress-text" id="cmo-progress-text"></div>
					<div class="cmo-progress-log" id="cmo-progress-log"></div>
				</div>
				<div class="cmo-notice" id="cmo-bulk-notice"></div>
			</div>

			<!-- ─── Bulk Restore ─── -->
			<div class="cmo-card">
				<h2><span class="dashicons dashicons-download"></span> <?php esc_html_e( 'Bulk Restore to Local Server', 'cloud-media-offload' ); ?></h2>
				<p style="color:#646970;margin-top:0;">
					<?php esc_html_e( 'Downloads all offloaded media back to this server and removes them from cloud storage.', 'cloud-media-offload' ); ?>
				</p>

				<?php if ( $stats['offloaded'] > 0 ) : ?>
					<div class="cmo-btn-group">
						<button type="button" class="button" id="cmo-restore-start">
							<span class="dashicons dashicons-download" style="font-size:16px;width:16px;height:16px;line-height:28px;"></span>
							<?php printf(
								/* translators: %d: number of media items */
								esc_html__( 'Restore %d Media Items', 'cloud-media-offload' ),
								absint( $stats['offloaded'] )
							); ?>
						</button>
						<button type="button" class="button" id="cmo-restore-stop" style="display:none;">
							<?php esc_html_e( 'Stop', 'cloud-media-offload' ); ?>
						</button>
					</div>
				<?php else : ?>
					<p style="color:#00a32a;font-weight:500;">
						<span class="dashicons dashicons-info" style="color:#00a32a;"></span>
						<?php esc_html_e( 'No media is currently offloaded.', 'cloud-media-offload' ); ?>
					</p>
				<?php endif; ?>

				<div class="cmo-progress" id="cmo-restore-progress" style="display:none;margin-top:16px;">
					<div class="cmo-progress-bar"><div class="cmo-progress-fill" id="cmo-restore-progress-fill" style="width:0%;background:linear-gradient(135deg, #1d2327 0%, #3858e9 100%);"></div></div>
					<div class="cmo-progress-text" id="cmo-restore-progress-text"></div>
					<div class="cmo-progress-log" id="cmo-restore-progress-log"></div>
				</div>
				<div class="cmo-notice" id="cmo-restore-notice"></div>
			</div>

			<!-- ─── Smart Cleanup ─── -->
			<div class="cmo-card">
				<h2><span class="dashicons dashicons-trash" style="color:#d63638;"></span> <?php esc_html_e( 'Smart Cleanup', 'cloud-media-offload' ); ?></h2>
				<p style="color:#646970;margin-top:0;">
					<?php esc_html_e( 'Orphaned product images are auto-queued for deletion. They get a grace period to be reused before permanent removal.', 'cloud-media-offload' ); ?>
				</p>

				<?php if ( empty( $s['enable_cleanup'] ) ) : ?>
					<div class="cmo-warning-box" style="margin-bottom:16px;background:#f0f3ff;border-color:#3858e9;color:#1d2327;">
						<span class="dashicons dashicons-info" style="color:#3858e9;"></span>
						<?php esc_html_e( 'Smart Cleanup is currently disabled. Check "Enable Smart Orphan Cleanup" in Delivery Settings above to activate automatic tracking and deletion.', 'cloud-media-offload' ); ?>
					</div>
				<?php endif; ?>

				<div class="cmo-stats" style="margin-bottom:16px;">
					<div class="cmo-stat warning">
						<div class="cmo-stat-value" id="cmo-cq-pending"><?php echo esc_html( absint( $cleanup_stats['pending'] ) ); ?></div>
						<div class="cmo-stat-label"><?php esc_html_e( 'In Grace Period', 'cloud-media-offload' ); ?></div>
					</div>
					<div class="cmo-stat danger">
						<div class="cmo-stat-value" id="cmo-cq-ready"><?php echo esc_html( absint( $cleanup_stats['ready'] ) ); ?></div>
						<div class="cmo-stat-label"><?php esc_html_e( 'Ready to Delete', 'cloud-media-offload' ); ?></div>
					</div>
					<div class="cmo-stat">
						<div class="cmo-stat-value"><?php echo esc_html( absint( $cleanup_stats['grace_days'] ) ); ?>d</div>
						<div class="cmo-stat-label"><?php esc_html_e( 'Grace Period', 'cloud-media-offload' ); ?></div>
					</div>
					<div class="cmo-stat">
						<div class="cmo-stat-value" style="font-size:14px;"><?php echo esc_html( $cleanup_stats['next_cleanup'] ); ?></div>
						<div class="cmo-stat-label"><?php esc_html_e( 'Next Auto-Clean', 'cloud-media-offload' ); ?></div>
					</div>
				</div>

				<div class="cmo-btn-group">
					<button type="button" class="button" id="cmo-cleanup-now" <?php echo empty( $s['enable_cleanup'] ) ? 'disabled' : ''; ?>>
						<span class="dashicons dashicons-trash" style="font-size:16px;width:16px;height:16px;line-height:28px;"></span>
						<?php esc_html_e( 'Run Cleanup Now', 'cloud-media-offload' ); ?>
					</button>
					<button type="button" class="button" id="cmo-view-queue">
						<span class="dashicons dashicons-list-view" style="font-size:16px;width:16px;height:16px;line-height:28px;"></span>
						<?php esc_html_e( 'View Queue', 'cloud-media-offload' ); ?>
					</button>
				</div>
				<div class="cmo-notice" id="cmo-cleanup-notice"></div>

				<div id="cmo-queue-container" style="display:none;margin-top:16px;">
					<table class="cmo-queue-table">
						<thead>
							<tr>
								<th></th>
								<th><?php esc_html_e( 'File', 'cloud-media-offload' ); ?></th>
								<th><?php esc_html_e( 'Delinked', 'cloud-media-offload' ); ?></th>
								<th><?php esc_html_e( 'Status', 'cloud-media-offload' ); ?></th>
								<th></th>
							</tr>
						</thead>
						<tbody id="cmo-queue-body"></tbody>
					</table>
					<p id="cmo-queue-empty" style="display:none;color:#646970;text-align:center;padding:20px;">
						<?php esc_html_e( 'No orphaned images in the queue.', 'cloud-media-offload' ); ?>
					</p>
				</div>
			</div>

			<!-- ─── Unattached Media Scanner ─── -->
			<div class="cmo-card">
				<h2><span class="dashicons dashicons-search" style="color:#dba617;"></span> <?php esc_html_e( 'Unattached Media Scanner', 'cloud-media-offload' ); ?></h2>
				<p style="color:#646970;margin-top:0;">
					<?php esc_html_e( 'Scan for images not used by any product, post, page, or vendor profile. This does NOT run automatically.', 'cloud-media-offload' ); ?>
				</p>

				<div class="cmo-btn-group">
					<button type="button" class="button" id="cmo-scan-unattached">
						<span class="dashicons dashicons-search" style="font-size:16px;width:16px;height:16px;line-height:28px;"></span>
						<?php esc_html_e( 'Scan Now', 'cloud-media-offload' ); ?>
					</button>
					<button type="button" class="button button-link-delete" id="cmo-delete-selected" style="display:none;">
						<span class="dashicons dashicons-trash" style="font-size:16px;width:16px;height:16px;line-height:28px;"></span>
						<?php esc_html_e( 'Delete Selected', 'cloud-media-offload' ); ?>
					</button>
				</div>
				<div class="cmo-notice" id="cmo-scan-notice"></div>

				<div id="cmo-scan-results" style="display:none;margin-top:16px;">
					<table class="cmo-queue-table">
						<thead>
							<tr>
								<th style="width:30px;"><input type="checkbox" id="cmo-select-all" /></th>
								<th></th>
								<th><?php esc_html_e( 'File', 'cloud-media-offload' ); ?></th>
								<th><?php esc_html_e( 'Uploaded', 'cloud-media-offload' ); ?></th>
							</tr>
						</thead>
						<tbody id="cmo-scan-body"></tbody>
					</table>
					<p id="cmo-scan-empty" style="display:none;color:#00a32a;text-align:center;padding:20px;font-weight:500;">
						<span class="dashicons dashicons-yes-alt" style="color:#00a32a;"></span>
						<?php esc_html_e( 'No unattached images found — your media library is clean!', 'cloud-media-offload' ); ?>
					</p>
				</div>
			</div>
		</div>

		<script>
		(function($) {
			'use strict';

			var nonce = '<?php echo esc_attr( wp_create_nonce( 'cmo_admin_nonce' ) ); ?>';
			var bulkRunning = false;

			// ── Provider Picker ──
			$('.cmo-provider-card').on('click', function() {
				$('.cmo-provider-card').removeClass('active');
				$(this).addClass('active');
				$(this).find('input[type="radio"]').prop('checked', true);

				var pid = $(this).data('provider');
				$('.cmo-provider-fields').removeClass('active');
				$('.cmo-provider-fields[data-provider="' + pid + '"]').addClass('active');
			});

			// ── Toggle secret key visibility ──
			$(document).on('click', '.cmo-secret-toggle', function() {
				var target = $(this).data('target');
				var $input = $('#' + target);
				if ($input.attr('type') === 'password') {
					$input.attr('type', 'text');
					$(this).text('(hide)');
				} else {
					$input.attr('type', 'password');
					$(this).text('(show)');
				}
			});

			// ── Enable Cleanup toggle grace period inputs ──
			$('#cmo_enable_cleanup').on('change', function() {
				if ($(this).is(':checked')) {
					$('#cmo-grace-period-wrap').slideDown();
				} else {
					$('#cmo-grace-period-wrap').slideUp();
				}
			});

			// ── Test Connection (Tests submitted inputs & Auto-saves if valid) ──
			$('#cmo-test-connection').on('click', function() {
				var $btn = $(this);
				var $notice = $('#cmo-test-notice');
				$btn.prop('disabled', true).text('Testing & Saving…');
				$notice.hide();

				var formData = $('#cmo-settings-form').serialize();

				$.post(ajaxurl, {
					action: 'cmo_test_connection',
					nonce: nonce,
					form_data: formData
				}, function(response) {
					$btn.prop('disabled', false).html('<span class="dashicons dashicons-admin-plugins" style="font-size:16px;width:16px;height:16px;line-height:28px;"></span> Test Connection');
					if (response.success) {
						$notice.removeClass('error').addClass('success').text(response.data).show();
					} else {
						$notice.removeClass('success').addClass('error').text(response.data).show();
					}
				}).fail(function() {
					$btn.prop('disabled', false).html('<span class="dashicons dashicons-admin-plugins" style="font-size:16px;width:16px;height:16px;line-height:28px;"></span> Test Connection');
					$notice.removeClass('success').addClass('error').text('Request failed. Check your network.').show();
				});
			});

			// ── Migration ──
			$('#cmo-migrate-btn').on('click', function() {
				var $btn = $(this);
				var $notice = $('#cmo-migrate-notice');
				$btn.prop('disabled', true).text('Migrating…');
				$notice.hide();

				$.post(ajaxurl, { action: 'cmo_migrate_from_vr2', nonce: nonce }, function(response) {
					$btn.prop('disabled', false).html('<span class="dashicons dashicons-migrate" style="font-size:16px;width:16px;height:16px;line-height:28px;"></span> Import Settings & Metadata');
					if (response.success) {
						$notice.removeClass('error').addClass('success').text(response.data).show();
						setTimeout(function() { location.reload(); }, 2000);
					} else {
						$notice.removeClass('success').addClass('error').text(response.data).show();
					}
				});
			});

			// ── Bulk Offload ──
			var totalToProcess = <?php echo absint( $stats['not_offloaded'] ); ?>;
			var processedSoFar = 0;

			$('#cmo-bulk-start').on('click', function() {
				if (bulkRunning) return;
				bulkRunning = true;
				processedSoFar = 0;
				$(this).hide();
				$('#cmo-bulk-stop').show();
				$('#cmo-progress').show();
				$('#cmo-progress-log').show().empty();
				$('#cmo-bulk-notice').hide();
				processNextBatch();
			});

			$('#cmo-bulk-stop').on('click', function() {
				bulkRunning = false;
				$(this).hide();
				$('#cmo-bulk-start').show().text('Resume Offload');
				logMessage('Stopped by user.');
			});

			function processNextBatch() {
				if (!bulkRunning) return;
				$.post(ajaxurl, { action: 'cmo_bulk_offload', nonce: nonce, offset: 0 }, function(response) {
					if (!response.success) {
						logMessage('Error: ' + response.data);
						bulkRunning = false;
						$('#cmo-bulk-stop').hide();
						$('#cmo-bulk-start').show().text('Retry Offload');
						return;
					}
					var data = response.data;
					processedSoFar += data.processed;
					var pct = totalToProcess > 0 ? Math.round((processedSoFar / totalToProcess) * 100) : 100;
					$('#cmo-progress-fill').css('width', pct + '%');
					$('#cmo-progress-text').text(processedSoFar + ' / ' + totalToProcess + ' offloaded (' + pct + '%)');
					logMessage(data.message);
					if (data.errors && data.errors.length) {
						data.errors.forEach(function(err) { logMessage('⚠ ' + err); });
					}
					if (data.done) {
						bulkRunning = false;
						$('#cmo-bulk-stop').hide();
						$('#cmo-progress-fill').css('width', '100%');
						$('#cmo-bulk-notice').removeClass('error').addClass('success').text('All media has been offloaded! ✓').show();
						logMessage('✓ Complete!');
						refreshStats();
					} else {
						setTimeout(processNextBatch, 500);
					}
				}).fail(function() {
					logMessage('Request failed. Retrying in 3s…');
					setTimeout(processNextBatch, 3000);
				});
			}

			function logMessage(msg) {
				var $log = $('#cmo-progress-log');
				var time = new Date().toLocaleTimeString();
				$log.append('[' + time + '] ' + msg + '\n');
				$log.scrollTop($log[0].scrollHeight);
			}

			function refreshStats() {
				$.post(ajaxurl, { action: 'cmo_get_stats', nonce: nonce }, function(response) {
					if (response.success) {
						var s = response.data;
						var $stats = $('#cmo-stats');
						$stats.find('.cmo-stat:nth-child(1) .cmo-stat-value').text(s.total);
						$stats.find('.cmo-stat:nth-child(2) .cmo-stat-value').text(s.offloaded);
						$stats.find('.cmo-stat:nth-child(3) .cmo-stat-value').text(s.not_offloaded);
						$stats.find('.cmo-stat:nth-child(4) .cmo-stat-value').text(s.percentage + '%');
					}
				});
			}

			// ── Bulk Restore ──
			var restoreRunning = false;
			var restoreTotal = <?php echo absint( $stats['offloaded'] ); ?>;
			var restoreProcessed = 0;

			$('#cmo-restore-start').on('click', function() {
				if (restoreRunning || !confirm('Are you sure you want to download all images back and delete them from cloud storage? This may take a while.')) return;
				restoreRunning = true;
				restoreProcessed = 0;
				$(this).hide();
				$('#cmo-restore-stop').show();
				$('#cmo-restore-progress').show();
				$('#cmo-restore-progress-log').show().empty();
				$('#cmo-restore-notice').hide();
				processRestoreBatch();
			});

			$('#cmo-restore-stop').on('click', function() {
				restoreRunning = false;
				$(this).hide();
				$('#cmo-restore-start').show().text('Resume Restore');
				logRestoreMessage('Stopped by user.');
			});

			function processRestoreBatch() {
				if (!restoreRunning) return;
				$.post(ajaxurl, { action: 'cmo_bulk_restore', nonce: nonce }, function(response) {
					if (!response.success) {
						logRestoreMessage('Error: ' + response.data);
						restoreRunning = false;
						$('#cmo-restore-stop').hide();
						$('#cmo-restore-start').show().text('Retry Restore');
						return;
					}
					var data = response.data;
					restoreProcessed += data.processed;
					var pct = restoreTotal > 0 ? Math.round((restoreProcessed / restoreTotal) * 100) : 100;
					$('#cmo-restore-progress-fill').css('width', pct + '%');
					$('#cmo-restore-progress-text').text(restoreProcessed + ' / ' + restoreTotal + ' restored (' + pct + '%)');
					logRestoreMessage(data.message);
					if (data.errors && data.errors.length) {
						data.errors.forEach(function(err) { logRestoreMessage('⚠ ' + err); });
					}
					if (data.done) {
						restoreRunning = false;
						$('#cmo-restore-stop').hide();
						$('#cmo-restore-progress-fill').css('width', '100%');
						$('#cmo-restore-notice').removeClass('error').addClass('success').text('All media restored to local server! ✓').show();
						logRestoreMessage('✓ Complete!');
						refreshStats();
					} else {
						setTimeout(processRestoreBatch, 500);
					}
				}).fail(function() {
					logRestoreMessage('Request failed. Retrying in 3s…');
					setTimeout(processRestoreBatch, 3000);
				});
			}

			function logRestoreMessage(msg) {
				var $log = $('#cmo-restore-progress-log');
				var time = new Date().toLocaleTimeString();
				$log.append('[' + time + '] ' + msg + '\n');
				$log.scrollTop($log[0].scrollHeight);
			}

			// ── Smart Cleanup ──
			$('#cmo-cleanup-now').on('click', function() {
				var $btn = $(this);
				var $notice = $('#cmo-cleanup-notice');
				$btn.prop('disabled', true).text('Cleaning…');
				$notice.hide();

				$.post(ajaxurl, { action: 'cmo_run_cleanup_now', nonce: nonce }, function(response) {
					$btn.prop('disabled', false).html('<span class="dashicons dashicons-trash" style="font-size:16px;width:16px;height:16px;line-height:28px;"></span> Run Cleanup Now');
					if (response.success) {
						var d = response.data;
						var msg = 'Cleanup complete: ' + d.deleted + ' deleted, ' + d.rescued + ' rescued';
						if (d.errors > 0) msg += ', ' + d.errors + ' errors';
						$notice.removeClass('error').addClass('success').text(msg).show();
						refreshStats();
						loadQueue();
					} else {
						$notice.removeClass('success').addClass('error').text(response.data).show();
					}
				});
			});

			$('#cmo-view-queue').on('click', function() {
				var $container = $('#cmo-queue-container');
				if ($container.is(':visible')) {
					$container.slideUp();
				} else {
					loadQueue();
					$container.slideDown();
				}
			});

			function loadQueue() {
				$.post(ajaxurl, { action: 'cmo_get_cleanup_queue', nonce: nonce }, function(response) {
					if (!response.success) return;
					var items = response.data.items;
					var stats = response.data.stats;
					var $body = $('#cmo-queue-body').empty();

					$('#cmo-cq-pending').text(stats.pending);
					$('#cmo-cq-ready').text(stats.ready);

					if (items.length === 0) {
						$('#cmo-queue-empty').show();
						$('#cmo-queue-container .cmo-queue-table').hide();
						return;
					}

					$('#cmo-queue-empty').hide();
					$('#cmo-queue-container .cmo-queue-table').show();

					items.forEach(function(item) {
						var badge = item.expired
							? '<span class="cmo-badge expired">Expired</span>'
							: '<span class="cmo-badge grace">' + item.days_left + 'd left</span>';
						var thumb = item.thumb
							? '<img src="' + item.thumb + '" class="cmo-queue-thumb" />'
							: '<div class="cmo-queue-thumb"></div>';

						$body.append(
							'<tr data-id="' + item.id + '">' +
							'<td>' + thumb + '</td>' +
							'<td><strong>#' + item.id + '</strong> ' + item.filename + '</td>' +
							'<td>' + item.delinked_at + '</td>' +
							'<td>' + badge + '</td>' +
							'<td><button class="cmo-restore-btn" data-id="' + item.id + '">Restore</button></td>' +
							'</tr>'
						);
					});
				});
			}

			$(document).on('click', '.cmo-restore-btn', function() {
				var $btn = $(this);
				var attId = $btn.data('id');
				$btn.text('Restoring…').prop('disabled', true);

				$.post(ajaxurl, { action: 'cmo_restore_from_queue', nonce: nonce, attachment_id: attId }, function(response) {
					if (response.success) {
						$btn.closest('tr').fadeOut(300, function() { $(this).remove(); });
					} else {
						$btn.text('Restore').prop('disabled', false);
					}
				});
			});

			// ── Unattached Media Scanner ──
			$('#cmo-scan-unattached').on('click', function() {
				var $btn = $(this);
				var $notice = $('#cmo-scan-notice');
				$btn.prop('disabled', true).text('Scanning…');
				$notice.hide();
				$('#cmo-delete-selected').hide();
				$('#cmo-scan-results').hide();

				$.post(ajaxurl, { action: 'cmo_scan_unattached', nonce: nonce }, function(response) {
					$btn.prop('disabled', false).html('<span class="dashicons dashicons-search" style="font-size:16px;width:16px;height:16px;line-height:28px;"></span> Scan Now');

					if (!response.success) {
						$notice.removeClass('success').addClass('error').text(response.data).show();
						return;
					}

					var items = response.data.items;
					var $body = $('#cmo-scan-body').empty();
					$('#cmo-scan-results').show();

					if (items.length === 0) {
						$('#cmo-scan-empty').show();
						$('#cmo-scan-results .cmo-queue-table').hide();
						return;
					}

					$('#cmo-scan-empty').hide();
					$('#cmo-scan-results .cmo-queue-table').show();
					$('#cmo-delete-selected').show();
					$notice.removeClass('error').addClass('success').text('Found ' + items.length + ' unattached image(s). Review and select which to delete.').show();

					items.forEach(function(item) {
						var thumb = item.thumb
							? '<img src="' + item.thumb + '" class="cmo-queue-thumb" />'
							: '<div class="cmo-queue-thumb"></div>';

						$body.append(
							'<tr>' +
							'<td><input type="checkbox" class="cmo-unattached-cb" value="' + item.id + '" checked /></td>' +
							'<td>' + thumb + '</td>' +
							'<td><strong>#' + item.id + '</strong> ' + item.filename + '</td>' +
							'<td>' + item.date + '</td>' +
							'</tr>'
						);
					});
				}).fail(function() {
					$btn.prop('disabled', false).html('<span class="dashicons dashicons-search" style="font-size:16px;width:16px;height:16px;line-height:28px;"></span> Scan Now');
					$notice.removeClass('success').addClass('error').text('Scan failed. Try again.').show();
				});
			});

			$('#cmo-select-all').on('change', function() {
				$('.cmo-unattached-cb').prop('checked', $(this).is(':checked'));
			});

			$('#cmo-delete-selected').on('click', function() {
				var ids = [];
				$('.cmo-unattached-cb:checked').each(function() { ids.push($(this).val()); });

				if (ids.length === 0) {
					$('#cmo-scan-notice').removeClass('success').addClass('error').text('No items selected.').show();
					return;
				}

				if (!confirm('Delete ' + ids.length + ' image(s) permanently from WordPress and cloud storage? This cannot be undone.')) {
					return;
				}

				var $btn = $(this);
				$btn.prop('disabled', true).text('Deleting…');

				$.post(ajaxurl, { action: 'cmo_delete_unattached', nonce: nonce, ids: ids }, function(response) {
					$btn.prop('disabled', false).html('<span class="dashicons dashicons-trash" style="font-size:16px;width:16px;height:16px;line-height:28px;"></span> Delete Selected');
					if (response.success) {
						var d = response.data;
						$('#cmo-scan-notice').removeClass('error').addClass('success')
							.text(d.deleted + ' deleted' + (d.errors > 0 ? ', ' + d.errors + ' skipped (in use)' : '') + '.').show();
						$('.cmo-unattached-cb:checked').closest('tr').fadeOut(300, function() { $(this).remove(); });
						refreshStats();
					} else {
						$('#cmo-scan-notice').removeClass('success').addClass('error').text(response.data).show();
					}
				});
			});
		})(jQuery);
		</script>
		<?php
	}
}
