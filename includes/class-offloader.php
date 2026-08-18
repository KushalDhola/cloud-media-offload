<?php
/**
 * Media Offloader — handles uploading, deleting, and URL rewriting.
 *
 * Hooks into the WordPress media lifecycle to:
 * 1. Upload new media to cloud storage after WP processes it.
 * 2. Delete from cloud storage when media is deleted in WP.
 * 3. Rewrite media URLs to point to the CDN / public URL.
 * 4. Remove local copies after successful offload.
 *
 * Provider-agnostic: works with any client returned by cmo_get_client().
 *
 * @package Cloud_Media_Offload
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CMO_Offloader {

	/** @var CMO_Offloader */
	private static $instance = null;

	/** @var string WordPress uploads base directory. */
	private $uploads_basedir;

	/** @var string WordPress uploads base URL. */
	private $uploads_baseurl;

	/**
	 * Get singleton instance.
	 *
	 * @return CMO_Offloader
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor — register all hooks.
	 */
	private function __construct() {
		$upload_dir            = wp_upload_dir();
		$this->uploads_basedir = $upload_dir['basedir'];
		$this->uploads_baseurl = $upload_dir['baseurl'];

		// ── Upload to cloud after WP generates all image sizes ──
		add_filter( 'wp_generate_attachment_metadata', array( $this, 'offload_on_upload' ), 10, 2 );

		// ── Delete from cloud when attachment is deleted ──
		add_action( 'delete_attachment', array( $this, 'delete_from_cloud' ), 10, 1 );

		// ── Rewrite media URLs to CDN ──
		add_filter( 'wp_get_attachment_url', array( $this, 'rewrite_url' ), 99, 2 );
		add_filter( 'wp_get_attachment_image_src', array( $this, 'rewrite_image_src' ), 99, 4 );
		add_filter( 'wp_calculate_image_srcset', array( $this, 'rewrite_srcset' ), 99, 5 );

		// ── Rewrite URLs in post content (handles both http and https) ──
		add_filter( 'the_content', array( $this, 'rewrite_content_urls' ), 99 );

		// ── AJAX handlers for bulk operations ──
		add_action( 'wp_ajax_cmo_bulk_offload', array( $this, 'ajax_bulk_offload' ) );
		add_action( 'wp_ajax_cmo_bulk_restore', array( $this, 'ajax_bulk_restore' ) );
		add_action( 'wp_ajax_cmo_get_stats', array( $this, 'ajax_get_stats' ) );
	}

	/* ══════════════════════════════════════
	   UPLOAD TO CLOUD
	   ══════════════════════════════════════ */

	/**
	 * Offload attachment to cloud storage after WordPress generates metadata.
	 *
	 * @param array $metadata      Attachment metadata.
	 * @param int   $attachment_id Attachment post ID.
	 * @return array Unmodified metadata.
	 */
	public function offload_on_upload( $metadata, $attachment_id ) {
		$client = cmo_get_client();
		if ( ! $client ) {
			return $metadata;
		}

		$attached_file = get_post_meta( $attachment_id, '_wp_attached_file', true );
		if ( empty( $attached_file ) ) {
			return $metadata;
		}

		// Track previously offloaded files (for cleanup if image was replaced).
		$old_files   = get_post_meta( $attachment_id, '_cmo_files', true );
		if ( empty( $old_files ) ) {
			$old_files = get_post_meta( $attachment_id, '_wco_files', true );
		}
		$is_reupload = (bool) ( get_post_meta( $attachment_id, '_cmo_offloaded', true ) || get_post_meta( $attachment_id, '_wco_offloaded', true ) );

		$prefix   = cmo_get_setting( 'path_prefix', '' );
		$remove   = (bool) cmo_get_setting( 'remove_local', false );
		$base_dir = $this->uploads_basedir;

		// ── 1. Upload the original file ──
		$local_path = $base_dir . '/' . $attached_file;
		$cloud_key  = $this->build_key( $prefix, $attached_file );

		if ( ! file_exists( $local_path ) ) {
			return $metadata;
		}

		$result = $client->put_object( $cloud_key, $local_path );
		if ( is_wp_error( $result ) ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( '[CMO] Failed to offload ' . $attached_file . ': ' . $result->get_error_message() );
			}
			return $metadata;
		}

		$offloaded_files = array( $cloud_key );

		// ── 2. Upload all generated image sizes ──
		if ( ! empty( $metadata['sizes'] ) ) {
			$file_dir = dirname( $attached_file );

			foreach ( $metadata['sizes'] as $size_name => $size_data ) {
				$size_file  = $file_dir . '/' . $size_data['file'];
				$size_local = $base_dir . '/' . $size_file;
				$size_key   = $this->build_key( $prefix, $size_file );

				if ( file_exists( $size_local ) ) {
					$size_result = $client->put_object( $size_key, $size_local );
					if ( ! is_wp_error( $size_result ) ) {
						$offloaded_files[] = $size_key;
					} else {
						if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
							// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
							error_log( '[CMO] Failed to offload size "' . $size_name . '": ' . $size_result->get_error_message() );
						}
					}
				}
			}
		}

		// ── 3. Cleanup orphaned cloud files from previous version ──
		if ( $is_reupload && ! empty( $old_files ) && is_array( $old_files ) ) {
			$orphaned_keys = array_diff( $old_files, $offloaded_files );
			foreach ( $orphaned_keys as $orphaned_key ) {
				$client->delete_object( $orphaned_key );
			}
		}

		// ── 4. Mark as offloaded ──
		update_post_meta( $attachment_id, '_cmo_offloaded', 1 );
		update_post_meta( $attachment_id, '_cmo_key', $cloud_key );
		update_post_meta( $attachment_id, '_cmo_files', $offloaded_files );

		// ── 5. Remove local copies if configured ──
		if ( $remove ) {
			$this->remove_local_files( $attachment_id, $metadata );
		}

		return $metadata;
	}

	/**
	 * Offload a single existing attachment (used by bulk offload).
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return true|WP_Error
	 */
	public function offload_single( $attachment_id ) {
		$client = cmo_get_client();
		if ( ! $client ) {
			return new WP_Error( 'cmo_no_client', __( 'Cloud storage not configured.', 'cloud-media-offload' ) );
		}

		// Skip if already offloaded.
		if ( get_post_meta( $attachment_id, '_cmo_offloaded', true ) || get_post_meta( $attachment_id, '_wco_offloaded', true ) ) {
			return true;
		}

		$attached_file = get_post_meta( $attachment_id, '_wp_attached_file', true );
		if ( empty( $attached_file ) ) {
			return new WP_Error( 'cmo_no_file', __( 'No attached file found.', 'cloud-media-offload' ) );
		}

		$prefix   = cmo_get_setting( 'path_prefix', '' );
		$remove   = (bool) cmo_get_setting( 'remove_local', false );
		$base_dir = $this->uploads_basedir;
		$metadata = wp_get_attachment_metadata( $attachment_id );

		// ── Upload original ──
		$local_path = $base_dir . '/' . $attached_file;
		$cloud_key  = $this->build_key( $prefix, $attached_file );

		if ( ! file_exists( $local_path ) ) {
			return new WP_Error( 'cmo_file_missing', __( 'Local file does not exist: ', 'cloud-media-offload' ) . $attached_file );
		}

		$result = $client->put_object( $cloud_key, $local_path );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$offloaded_files = array( $cloud_key );

		// ── Upload sizes ──
		if ( ! empty( $metadata['sizes'] ) ) {
			$file_dir = dirname( $attached_file );

			foreach ( $metadata['sizes'] as $size_data ) {
				$size_file  = $file_dir . '/' . $size_data['file'];
				$size_local = $base_dir . '/' . $size_file;
				$size_key   = $this->build_key( $prefix, $size_file );

				if ( file_exists( $size_local ) ) {
					$size_result = $client->put_object( $size_key, $size_local );
					if ( ! is_wp_error( $size_result ) ) {
						$offloaded_files[] = $size_key;
					}
				}
			}
		}

		// ── Mark offloaded ──
		update_post_meta( $attachment_id, '_cmo_offloaded', 1 );
		update_post_meta( $attachment_id, '_cmo_key', $cloud_key );
		update_post_meta( $attachment_id, '_cmo_files', $offloaded_files );

		// ── Remove local ──
		if ( $remove ) {
			$this->remove_local_files( $attachment_id, $metadata );
		}

		return true;
	}

	/* ══════════════════════════════════════
	   DELETE FROM CLOUD
	   ══════════════════════════════════════ */

	/**
	 * Delete all offloaded files from cloud when an attachment is deleted.
	 *
	 * @param int $attachment_id Attachment post ID.
	 */
	public function delete_from_cloud( $attachment_id ) {
		$client = cmo_get_client();
		if ( ! $client ) {
			return;
		}

		if ( ! get_post_meta( $attachment_id, '_cmo_offloaded', true ) && ! get_post_meta( $attachment_id, '_wco_offloaded', true ) ) {
			return;
		}

		$offloaded_files = get_post_meta( $attachment_id, '_cmo_files', true );
		if ( empty( $offloaded_files ) ) {
			$offloaded_files = get_post_meta( $attachment_id, '_wco_files', true );
		}

		if ( ! empty( $offloaded_files ) && is_array( $offloaded_files ) ) {
			foreach ( $offloaded_files as $cloud_key ) {
				$result = $client->delete_object( $cloud_key );
				if ( is_wp_error( $result ) ) {
					if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
						// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
						error_log( '[CMO] Failed to delete from cloud: ' . $cloud_key . ' — ' . $result->get_error_message() );
					}
				}
			}
		} else {
			$cloud_key = get_post_meta( $attachment_id, '_cmo_key', true );
			if ( empty( $cloud_key ) ) {
				$cloud_key = get_post_meta( $attachment_id, '_wco_key', true );
			}
			if ( $cloud_key ) {
				$client->delete_object( $cloud_key );
			}
		}
	}

	/* ══════════════════════════════════════
	   URL REWRITING
	   ══════════════════════════════════════ */

	/**
	 * Rewrite attachment URL to CDN.
	 *
	 * @param string $url           Original URL.
	 * @param int    $attachment_id Attachment ID.
	 * @return string Rewritten URL or original.
	 */
	public function rewrite_url( $url, $attachment_id ) {
		$public_url = cmo_get_setting( 'public_url', '' );
		if ( empty( $public_url ) ) {
			return $url;
		}

		if ( ! get_post_meta( $attachment_id, '_cmo_offloaded', true ) && ! get_post_meta( $attachment_id, '_wco_offloaded', true ) ) {
			return $url;
		}

		$cloud_key = get_post_meta( $attachment_id, '_cmo_key', true );
		if ( empty( $cloud_key ) ) {
			$cloud_key = get_post_meta( $attachment_id, '_wco_key', true );
		}
		if ( empty( $cloud_key ) ) {
			return $url;
		}

		return rtrim( $public_url, '/' ) . '/' . ltrim( $cloud_key, '/' );
	}

	/**
	 * Rewrite image src array.
	 *
	 * @param array|false  $image         Image data array or false.
	 * @param int          $attachment_id Attachment ID.
	 * @param string|int[] $size          Requested image size.
	 * @param bool         $icon          Whether to use icon.
	 * @return array|false
	 */
	public function rewrite_image_src( $image, $attachment_id, $size, $icon ) {
		if ( ! $image || empty( $image[0] ) ) {
			return $image;
		}

		$public_url = cmo_get_setting( 'public_url', '' );
		if ( empty( $public_url ) ) {
			return $image;
		}

		if ( ! get_post_meta( $attachment_id, '_cmo_offloaded', true ) && ! get_post_meta( $attachment_id, '_wco_offloaded', true ) ) {
			return $image;
		}

		$cdn_base = $this->get_cdn_base( $public_url );

		// Replace both http and https variants.
		$image[0] = $this->replace_uploads_url( $image[0], $cdn_base );

		return $image;
	}

	/**
	 * Rewrite all URLs in an image srcset.
	 *
	 * @param array  $sources       Srcset sources.
	 * @param int[]  $size_array    Width and height.
	 * @param string $image_src     Original image src.
	 * @param array  $image_meta    Image metadata.
	 * @param int    $attachment_id Attachment ID.
	 * @return array Modified sources.
	 */
	public function rewrite_srcset( $sources, $size_array, $image_src, $image_meta, $attachment_id ) {
		$public_url = cmo_get_setting( 'public_url', '' );
		if ( empty( $public_url ) ) {
			return $sources;
		}

		if ( ! get_post_meta( $attachment_id, '_cmo_offloaded', true ) && ! get_post_meta( $attachment_id, '_wco_offloaded', true ) ) {
			return $sources;
		}

		$cdn_base = $this->get_cdn_base( $public_url );

		foreach ( $sources as &$source ) {
			$source['url'] = $this->replace_uploads_url( $source['url'], $cdn_base );
		}

		return $sources;
	}

	/**
	 * Rewrite hardcoded upload URLs in post content.
	 *
	 * Handles both http:// and https:// variants of the uploads base URL
	 * to ensure all embedded media is served from the CDN.
	 *
	 * @param string $content Post content.
	 * @return string Modified content.
	 */
	public function rewrite_content_urls( $content ) {
		$public_url = cmo_get_setting( 'public_url', '' );
		if ( empty( $public_url ) ) {
			return $content;
		}

		$cdn_base = $this->get_cdn_base( $public_url );

		// Replace both http and https variants of the uploads URL.
		$content = $this->replace_uploads_url( $content, $cdn_base );

		return $content;
	}

	/**
	 * Get the CDN base URL including optional path prefix.
	 *
	 * @param string $public_url The configured public/CDN URL.
	 * @return string CDN base URL.
	 */
	private function get_cdn_base( $public_url ) {
		$prefix   = cmo_get_setting( 'path_prefix', '' );
		$cdn_base = rtrim( $public_url, '/' );
		if ( ! empty( $prefix ) ) {
			$cdn_base .= '/' . trim( $prefix, '/' );
		}
		return $cdn_base;
	}

	/**
	 * Replace uploads base URL with CDN URL (handles both http and https).
	 *
	 * @param string $content  Content to search/replace in.
	 * @param string $cdn_base CDN base URL to replace with.
	 * @return string Modified content.
	 */
	private function replace_uploads_url( $content, $cdn_base ) {
		$content = str_replace( $this->uploads_baseurl, $cdn_base, $content );

		if ( 0 === strpos( $this->uploads_baseurl, 'https://' ) ) {
			$alt_url = 'http://' . substr( $this->uploads_baseurl, 8 );
		} else {
			$alt_url = 'https://' . substr( $this->uploads_baseurl, 7 );
		}
		$content = str_replace( $alt_url, $cdn_base, $content );

		return $content;
	}

	/* ══════════════════════════════════════
	   LOCAL FILE REMOVAL
	   ══════════════════════════════════════ */

	/**
	 * Remove local copies of an offloaded attachment.
	 *
	 * @param int        $attachment_id Attachment ID.
	 * @param array|null $metadata      Attachment metadata (fetched if null).
	 */
	public function remove_local_files( $attachment_id, $metadata = null ) {
		$attached_file = get_post_meta( $attachment_id, '_wp_attached_file', true );
		if ( empty( $attached_file ) ) {
			return;
		}

		if ( null === $metadata ) {
			$metadata = wp_get_attachment_metadata( $attachment_id );
		}

		$base_dir = $this->uploads_basedir;

		// Delete original using WP standard function.
		$original_path = $base_dir . '/' . $attached_file;
		if ( file_exists( $original_path ) ) {
			wp_delete_file( $original_path );
		}

		// Delete all image sizes.
		if ( ! empty( $metadata['sizes'] ) ) {
			$file_dir = dirname( $attached_file );
			foreach ( $metadata['sizes'] as $size_data ) {
				$size_path = $base_dir . '/' . $file_dir . '/' . $size_data['file'];
				if ( file_exists( $size_path ) ) {
					wp_delete_file( $size_path );
				}
			}
		}

		// Delete any backup sizes.
		if ( ! empty( $metadata['original_image'] ) ) {
			$original_image_path = $base_dir . '/' . dirname( $attached_file ) . '/' . $metadata['original_image'];
			if ( file_exists( $original_image_path ) ) {
				wp_delete_file( $original_image_path );
			}
		}

		update_post_meta( $attachment_id, '_cmo_local_removed', 1 );
	}

	/* ══════════════════════════════════════
	   AJAX: BULK OFFLOAD
	   ══════════════════════════════════════ */

	/**
	 * AJAX handler for bulk offloading.
	 */
	public function ajax_bulk_offload() {
		check_ajax_referer( 'cmo_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Unauthorized.', 'cloud-media-offload' ) );
		}

		$batch_size = 5;

		$args = array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'posts_per_page' => $batch_size,
			'offset'         => 0,
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				array(
					'key'     => '_cmo_offloaded',
					'compare' => 'NOT EXISTS',
				),
			),
			'fields'         => 'ids',
		);

		$attachments = get_posts( $args );

		if ( empty( $attachments ) ) {
			wp_send_json_success( array(
				'done'      => true,
				'processed' => 0,
				'message'   => __( 'All media has been offloaded!', 'cloud-media-offload' ),
			) );
		}

		$processed = 0;
		$errors    = array();

		foreach ( $attachments as $att_id ) {
			$result = $this->offload_single( $att_id );
			if ( is_wp_error( $result ) ) {
				$errors[] = sprintf( '#%d: %s', $att_id, $result->get_error_message() );
			} else {
				$processed++;
			}
		}

		$remaining = $this->count_non_offloaded();

		wp_send_json_success( array(
			'done'      => ( $remaining === 0 ),
			'processed' => $processed,
			'remaining' => $remaining,
			'errors'    => $errors,
			'message'   => sprintf(
				/* translators: 1: number offloaded, 2: number remaining */
				__( '%1$d offloaded, %2$d remaining.', 'cloud-media-offload' ),
				$processed,
				$remaining
			),
		) );
	}

	/* ══════════════════════════════════════
	   RESTORE TO LOCAL SERVER
	   ══════════════════════════════════════ */

	/**
	 * Restore an attachment from cloud back to local server and delete from cloud.
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return true|WP_Error
	 */
	public function restore_single( $attachment_id ) {
		$client = cmo_get_client();
		if ( ! $client ) {
			return new WP_Error( 'cmo_no_client', __( 'Cloud storage not configured.', 'cloud-media-offload' ) );
		}

		if ( ! get_post_meta( $attachment_id, '_cmo_offloaded', true ) && ! get_post_meta( $attachment_id, '_wco_offloaded', true ) ) {
			return true;
		}

		$attached_file = get_post_meta( $attachment_id, '_wp_attached_file', true );
		if ( empty( $attached_file ) ) {
			return new WP_Error( 'cmo_no_file', __( 'No attached file found.', 'cloud-media-offload' ) );
		}

		$prefix   = cmo_get_setting( 'path_prefix', '' );
		$base_dir = $this->uploads_basedir;
		$metadata = wp_get_attachment_metadata( $attachment_id );
		$file_dir = dirname( $attached_file );

		$local_dir = $base_dir . '/' . $file_dir;
		if ( ! wp_mkdir_p( $local_dir ) ) {
			return new WP_Error( 'cmo_mkdir_failed', __( 'Could not create local directory.', 'cloud-media-offload' ) );
		}

		// ── 1. Restore original ──
		$local_path = $base_dir . '/' . $attached_file;
		$cloud_key  = $this->build_key( $prefix, $attached_file );

		$result = $client->get_object( $cloud_key, $local_path );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// ── 2. Restore sizes ──
		if ( ! empty( $metadata['sizes'] ) ) {
			foreach ( $metadata['sizes'] as $size_data ) {
				$size_file  = $file_dir . '/' . $size_data['file'];
				$size_local = $base_dir . '/' . $size_file;
				$size_key   = $this->build_key( $prefix, $size_file );
				$client->get_object( $size_key, $size_local );
			}
		}

		// ── 3. Delete from cloud ──
		$this->delete_from_cloud( $attachment_id );

		// ── 4. Unmark offloaded ──
		delete_post_meta( $attachment_id, '_cmo_offloaded' );
		delete_post_meta( $attachment_id, '_cmo_key' );
		delete_post_meta( $attachment_id, '_cmo_files' );
		delete_post_meta( $attachment_id, '_cmo_local_removed' );
		delete_post_meta( $attachment_id, '_wco_offloaded' );
		delete_post_meta( $attachment_id, '_wco_key' );
		delete_post_meta( $attachment_id, '_wco_files' );
		delete_post_meta( $attachment_id, '_wco_local_removed' );

		return true;
	}

	/**
	 * AJAX handler for bulk restoring.
	 */
	public function ajax_bulk_restore() {
		check_ajax_referer( 'cmo_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Unauthorized.', 'cloud-media-offload' ) );
		}

		$batch_size = 5;

		$args = array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'posts_per_page' => $batch_size,
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'relation' => 'OR',
				array(
					'key'   => '_cmo_offloaded',
					'value' => '1',
				),
				array(
					'key'   => '_wco_offloaded',
					'value' => '1',
				),
			),
			'fields'         => 'ids',
		);

		$attachments = get_posts( $args );

		if ( empty( $attachments ) ) {
			wp_send_json_success( array(
				'done'      => true,
				'processed' => 0,
				'message'   => __( 'All media has been restored to local server!', 'cloud-media-offload' ),
			) );
		}

		$processed = 0;
		$errors    = array();

		foreach ( $attachments as $att_id ) {
			$result = $this->restore_single( $att_id );
			if ( is_wp_error( $result ) ) {
				$errors[] = sprintf( '#%d: %s', $att_id, $result->get_error_message() );
			} else {
				$processed++;
			}
		}

		$stats     = $this->get_stats();
		$remaining = $stats['offloaded'];

		wp_send_json_success( array(
			'done'      => ( $remaining === 0 ),
			'processed' => $processed,
			'remaining' => $remaining,
			'errors'    => $errors,
			'message'   => sprintf(
				/* translators: 1: number restored, 2: number remaining */
				__( '%1$d restored, %2$d remaining.', 'cloud-media-offload' ),
				$processed,
				$remaining
			),
		) );
	}

	/**
	 * AJAX handler: Get offload statistics.
	 */
	public function ajax_get_stats() {
		check_ajax_referer( 'cmo_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Unauthorized.', 'cloud-media-offload' ) );
		}

		wp_send_json_success( $this->get_stats() );
	}

	/**
	 * Get media offload statistics.
	 *
	 * @return array
	 */
	public function get_stats() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$total = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status = 'inherit'"
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$offloaded = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key IN ('_cmo_offloaded', '_wco_offloaded') AND meta_value = %s",
			'1'
		) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$local_removed = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key IN ('_cmo_local_removed', '_wco_local_removed') AND meta_value = %s",
			'1'
		) );

		return array(
			'total'         => $total,
			'offloaded'     => $offloaded,
			'not_offloaded' => max( 0, $total - $offloaded ),
			'local_removed' => $local_removed,
			'percentage'    => $total > 0 ? round( ( $offloaded / $total ) * 100, 1 ) : 0,
		);
	}

	/**
	 * Count attachments not yet offloaded.
	 *
	 * @return int
	 */
	private function count_non_offloaded() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->posts} p
			 LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key IN ('_cmo_offloaded', '_wco_offloaded')
			 WHERE p.post_type = 'attachment'
			   AND p.post_status = 'inherit'
			   AND pm.meta_value IS NULL"
		);
	}

	/**
	 * Build the cloud object key from prefix and relative file path.
	 *
	 * @param string $prefix   Optional path prefix.
	 * @param string $rel_path File path relative to uploads dir.
	 * @return string Cloud object key.
	 */
	private function build_key( $prefix, $rel_path ) {
		$key = ltrim( $rel_path, '/' );
		if ( ! empty( $prefix ) ) {
			$key = trim( $prefix, '/' ) . '/' . $key;
		}
		return $key;
	}
}
