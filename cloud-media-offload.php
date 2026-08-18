<?php
/**
 * Plugin Name: Cloud Media Offload
 * Plugin URI:  https://github.com/kushaldhola/cloud-media-offload
 * Description: Offload WordPress media to cloud storage (Cloudflare R2, AWS S3, DigitalOcean Spaces, Backblaze B2, Wasabi, Bunny.net, Linode). Serves files via CDN, saves server disk space.
 * Version:     1.0.0
 * Author:      Kushal Dhola
 * Author URI:  https://kushaldhola.github.io/portfolio/
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: cloud-media-offload
 * Requires at least: 5.8
 * Requires PHP: 7.4
 *
 * @package Cloud_Media_Offload
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CMO_VERSION', '1.0.0' );
define( 'CMO_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'CMO_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'CMO_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

/* ── Include component files ── */
require_once CMO_PLUGIN_DIR . 'includes/class-provider.php';
require_once CMO_PLUGIN_DIR . 'includes/class-s3-client.php';
require_once CMO_PLUGIN_DIR . 'includes/class-bunny-client.php';
require_once CMO_PLUGIN_DIR . 'includes/class-offloader.php';
require_once CMO_PLUGIN_DIR . 'includes/class-admin.php';
require_once CMO_PLUGIN_DIR . 'includes/class-cleanup.php';

/**
 * Initialize the plugin on plugins_loaded.
 */
function cmo_init() {
	CMO_Admin::get_instance();
	CMO_Offloader::get_instance();
	CMO_Cleanup::get_instance();
}
add_action( 'plugins_loaded', 'cmo_init' );

/* ── Activation / Deactivation hooks ── */
register_deactivation_hook( __FILE__, array( 'CMO_Cleanup', 'unschedule_cron' ) );

/**
 * Get the storage client instance (singleton).
 *
 * Uses the provider factory to return the correct client
 * (S3 or Bunny) based on the selected provider.
 *
 * @return CMO_S3_Client|CMO_Bunny_Client|null Client or null if not configured.
 */
function cmo_get_client() {
	static $client = null;

	if ( null !== $client ) {
		return $client;
	}

	$settings = get_option( 'cmo_settings', array() );
	if ( empty( $settings ) ) {
		// Fallback to wco_settings if present from initial setup
		$settings = get_option( 'wco_settings', array() );
	}
	$client = CMO_Provider::get_client( $settings );

	return $client;
}

/**
 * Helper: Get a single setting value.
 *
 * @param string $key     Setting key.
 * @param mixed  $default Default value.
 * @return mixed
 */
function cmo_get_setting( $key, $default = '' ) {
	$settings = get_option( 'cmo_settings', array() );
	if ( empty( $settings ) ) {
		$settings = get_option( 'wco_settings', array() );
	}
	return isset( $settings[ $key ] ) ? $settings[ $key ] : $default;
}
