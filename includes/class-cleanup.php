<?php
/**
 * Smart Cleanup Module — auto-deletes orphaned media after a grace period.
 *
 * When a product image is delinked (removed from featured/gallery):
 * 1. If enabled in settings, the attachment is marked with a `_cmo_delinked_at` timestamp.
 * 2. If the image is re-linked to any product within the grace period, the mark is removed.
 * 3. After the grace period, if still unused, it's permanently deleted (from WP + cloud).
 *
 * Includes extensibility hook: apply_filters( 'cmo_is_image_in_use', $is_used, $attachment_id )
 *
 * @package Cloud_Media_Offload
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CMO_Cleanup {

	/** @var CMO_Cleanup */
	private static $instance = null;

	/** @var array Temporarily stores old meta values before updates. */
	private $pending_changes = array();

	/** @var int Grace period in seconds (default 7 days). */
	private $grace_period;

	/**
	 * Get singleton instance.
	 *
	 * @return CMO_Cleanup
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor — register hooks.
	 */
	private function __construct() {
		$days               = absint( cmo_get_setting( 'cleanup_days', 7 ) );
		$this->grace_period = max( 1, $days ) * DAY_IN_SECONDS;

		// ── Track image delinks ──
		add_filter( 'update_post_metadata', array( $this, 'capture_old_meta' ), 10, 5 );
		add_action( 'updated_post_meta', array( $this, 'on_meta_updated' ), 10, 4 );
		add_action( 'deleted_post_meta', array( $this, 'on_meta_deleted' ), 10, 4 );

		// ── Track image relinks ──
		add_action( 'added_post_meta', array( $this, 'on_meta_added' ), 10, 4 );

		// ── Scheduled cleanup cron ──
		add_action( 'cmo_daily_cleanup', array( $this, 'run_cleanup' ) );
		add_action( 'init', array( $this, 'ensure_cron_scheduled' ) );

		// ── AJAX handlers ──
		add_action( 'wp_ajax_cmo_run_cleanup_now', array( $this, 'ajax_run_cleanup' ) );
		add_action( 'wp_ajax_cmo_get_cleanup_queue', array( $this, 'ajax_get_queue' ) );
		add_action( 'wp_ajax_cmo_restore_from_queue', array( $this, 'ajax_restore_item' ) );
		add_action( 'wp_ajax_cmo_scan_unattached', array( $this, 'ajax_scan_unattached' ) );
		add_action( 'wp_ajax_cmo_delete_unattached', array( $this, 'ajax_delete_unattached' ) );
	}

	/**
	 * Check if orphan cleanup feature is enabled in settings.
	 *
	 * @return bool
	 */
	public function is_cleanup_enabled() {
		return (bool) cmo_get_setting( 'enable_cleanup', 0 );
	}

	/* ══════════════════════════════════════
	   CRON SCHEDULING
	   ══════════════════════════════════════ */

	/**
	 * Ensure the daily cleanup cron is scheduled.
	 */
	public function ensure_cron_scheduled() {
		if ( ! wp_next_scheduled( 'cmo_daily_cleanup' ) ) {
			wp_schedule_event( time(), 'daily', 'cmo_daily_cleanup' );
		}
	}

	/**
	 * Unschedule cron (called on plugin deactivation).
	 */
	public static function unschedule_cron() {
		wp_clear_scheduled_hook( 'cmo_daily_cleanup' );
	}

	/* ══════════════════════════════════════
	   TRACKING DELINKS
	   ══════════════════════════════════════ */

	/**
	 * Capture old meta value before an update occurs.
	 *
	 * @param null|bool $check      Return null to allow update.
	 * @param int       $object_id  Post ID.
	 * @param string    $meta_key   Meta key.
	 * @param mixed     $meta_value New value.
	 * @param mixed     $prev_value Previous value.
	 * @return null
	 */
	public function capture_old_meta( $check, $object_id, $meta_key, $meta_value, $prev_value ) {
		if ( ! $this->is_cleanup_enabled() ) {
			return $check;
		}

		if ( ! in_array( $meta_key, array( '_thumbnail_id', '_product_image_gallery' ), true ) ) {
			return $check;
		}

		if ( 'product' !== get_post_type( $object_id ) ) {
			return $check;
		}

		$old_value = get_post_meta( $object_id, $meta_key, true );
		$this->pending_changes[ $object_id ][ $meta_key ] = $old_value;

		return $check;
	}

	/**
	 * After meta is updated — compare old vs new, queue removed image IDs.
	 *
	 * @param int    $meta_id    Meta row ID.
	 * @param int    $object_id  Post ID.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value New meta value.
	 */
	public function on_meta_updated( $meta_id, $object_id, $meta_key, $meta_value ) {
		if ( ! $this->is_cleanup_enabled() ) {
			return;
		}

		if ( ! isset( $this->pending_changes[ $object_id ][ $meta_key ] ) ) {
			return;
		}

		$old_value = $this->pending_changes[ $object_id ][ $meta_key ];
		unset( $this->pending_changes[ $object_id ][ $meta_key ] );

		if ( '_thumbnail_id' === $meta_key ) {
			$this->process_thumbnail_change( $old_value, $meta_value );
		} elseif ( '_product_image_gallery' === $meta_key ) {
			$this->process_gallery_change( $old_value, $meta_value );
		}
	}

	/**
	 * After meta is deleted — queue the old image ID.
	 *
	 * @param string[] $meta_ids   Array of deleted meta IDs.
	 * @param int      $object_id  Post ID.
	 * @param string   $meta_key   Meta key.
	 * @param mixed    $meta_value Meta value.
	 */
	public function on_meta_deleted( $meta_ids, $object_id, $meta_key, $meta_value ) {
		if ( ! $this->is_cleanup_enabled() ) {
			return;
		}

		if ( 'product' !== get_post_type( $object_id ) ) {
			return;
		}

		if ( '_thumbnail_id' === $meta_key && ! empty( $meta_value ) ) {
			$this->queue_for_cleanup( absint( $meta_value ) );
		} elseif ( '_product_image_gallery' === $meta_key && ! empty( $meta_value ) ) {
			$ids = $this->parse_gallery_ids( $meta_value );
			foreach ( $ids as $att_id ) {
				$this->queue_for_cleanup( $att_id );
			}
		}
	}

	/**
	 * After meta is added — check if a queued image is being relinked.
	 *
	 * @param int    $meta_id    Meta row ID.
	 * @param int    $object_id  Post ID.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value New meta value.
	 */
	public function on_meta_added( $meta_id, $object_id, $meta_key, $meta_value ) {
		if ( 'product' !== get_post_type( $object_id ) ) {
			return;
		}

		if ( '_thumbnail_id' === $meta_key && ! empty( $meta_value ) ) {
			$this->remove_from_queue( absint( $meta_value ) );
		} elseif ( '_product_image_gallery' === $meta_key && ! empty( $meta_value ) ) {
			$ids = $this->parse_gallery_ids( $meta_value );
			foreach ( $ids as $att_id ) {
				$this->remove_from_queue( $att_id );
			}
		}
	}

	/* ══════════════════════════════════════
	   CHANGE PROCESSING
	   ══════════════════════════════════════ */

	/**
	 * Process a featured image (thumbnail) change.
	 *
	 * @param mixed $old_value Old attachment ID.
	 * @param mixed $new_value New attachment ID.
	 */
	private function process_thumbnail_change( $old_value, $new_value ) {
		$old_id = absint( $old_value );
		$new_id = absint( $new_value );

		if ( $old_id && $old_id !== $new_id ) {
			$this->queue_for_cleanup( $old_id );
		}
		if ( $new_id ) {
			$this->remove_from_queue( $new_id );
		}
	}

	/**
	 * Process a product gallery change.
	 *
	 * @param string $old_value Old comma-separated IDs.
	 * @param string $new_value New comma-separated IDs.
	 */
	private function process_gallery_change( $old_value, $new_value ) {
		$old_ids = $this->parse_gallery_ids( $old_value );
		$new_ids = $this->parse_gallery_ids( $new_value );

		$removed = array_diff( $old_ids, $new_ids );
		foreach ( $removed as $att_id ) {
			$this->queue_for_cleanup( $att_id );
		}

		$added = array_diff( $new_ids, $old_ids );
		foreach ( $added as $att_id ) {
			$this->remove_from_queue( $att_id );
		}
	}

	/**
	 * Parse gallery IDs from a comma-separated string.
	 *
	 * @param string $value Comma-separated IDs.
	 * @return int[] Array of positive integer IDs.
	 */
	private function parse_gallery_ids( $value ) {
		if ( empty( $value ) || ! is_string( $value ) ) {
			return array();
		}
		$raw = explode( ',', $value );
		$ids = array();
		foreach ( $raw as $item ) {
			$id = absint( trim( $item ) );
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}
		return array_unique( $ids );
	}

	/* ══════════════════════════════════════
	   QUEUE MANAGEMENT
	   ══════════════════════════════════════ */

	/**
	 * Mark an attachment for cleanup after grace period.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	private function queue_for_cleanup( $attachment_id ) {
		if ( ! $this->is_cleanup_enabled() ) {
			return;
		}

		if ( ! $attachment_id || 'attachment' !== get_post_type( $attachment_id ) ) {
			return;
		}

		if ( get_post_meta( $attachment_id, '_cmo_delinked_at', true ) || get_post_meta( $attachment_id, '_wco_delinked_at', true ) ) {
			return;
		}

		if ( $this->is_image_in_use( $attachment_id ) ) {
			return;
		}

		update_post_meta( $attachment_id, '_cmo_delinked_at', time() );

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( sprintf( '[CMO Cleanup] Queued attachment #%d for cleanup.', $attachment_id ) );
		}
	}

	/**
	 * Remove an attachment from the cleanup queue (it was relinked).
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	private function remove_from_queue( $attachment_id ) {
		if ( ! $attachment_id ) {
			return;
		}

		$was_queued = get_post_meta( $attachment_id, '_cmo_delinked_at', true ) || get_post_meta( $attachment_id, '_wco_delinked_at', true );
		if ( $was_queued ) {
			delete_post_meta( $attachment_id, '_cmo_delinked_at' );
			delete_post_meta( $attachment_id, '_wco_delinked_at' );
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( sprintf( '[CMO Cleanup] Rescued attachment #%d from cleanup queue.', $attachment_id ) );
			}
		}
	}

	/* ══════════════════════════════════════
	   CLEANUP EXECUTION
	   ══════════════════════════════════════ */

	/**
	 * Run the cleanup — delete attachments that exceeded the grace period.
	 *
	 * @return array Summary of actions taken.
	 */
	public function run_cleanup() {
		if ( ! $this->is_cleanup_enabled() ) {
			return array(
				'deleted' => 0,
				'rescued' => 0,
				'errors'  => 0,
				'message' => __( 'Orphan cleanup is disabled in settings.', 'cloud-media-offload' ),
				'time'    => current_time( 'mysql' ),
			);
		}

		$cutoff = time() - $this->grace_period;

		$args = array(
			'post_type'      => 'attachment',
			'post_status'    => 'any',
			'posts_per_page' => 50,
			'fields'         => 'ids',
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'relation' => 'OR',
				array(
					'key'     => '_cmo_delinked_at',
					'value'   => $cutoff,
					'compare' => '<=',
					'type'    => 'NUMERIC',
				),
				array(
					'key'     => '_wco_delinked_at',
					'value'   => $cutoff,
					'compare' => '<=',
					'type'    => 'NUMERIC',
				),
			),
		);

		$candidates = get_posts( $args );

		$deleted = 0;
		$rescued = 0;
		$errors  = 0;

		foreach ( $candidates as $att_id ) {
			if ( $this->is_image_in_use( $att_id ) ) {
				delete_post_meta( $att_id, '_cmo_delinked_at' );
				delete_post_meta( $att_id, '_wco_delinked_at' );
				$rescued++;
				continue;
			}

			$result = wp_delete_attachment( $att_id, true );
			if ( $result ) {
				$deleted++;
			} else {
				$errors++;
			}
		}

		$summary = array(
			'deleted' => $deleted,
			'rescued' => $rescued,
			'errors'  => $errors,
			'time'    => current_time( 'mysql' ),
		);

		update_option( 'cmo_last_cleanup', $summary );

		return $summary;
	}

	/* ══════════════════════════════════════
	   USAGE CHECKS
	   ══════════════════════════════════════ */

	/**
	 * Comprehensive check if an image is used anywhere.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	public function is_image_in_use( $attachment_id ) {
		if ( $this->is_used_by_any_product( $attachment_id ) ) {
			return true;
		}

		if ( $this->is_used_in_content( $attachment_id ) ) {
			return true;
		}

		return (bool) apply_filters( 'cmo_is_image_in_use', false, $attachment_id );
	}

	/**
	 * Check if an attachment is used as any product's featured image or in any gallery.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	public function is_used_by_any_product( $attachment_id ) {
		global $wpdb;

		$att_id_str = (string) $attachment_id;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$as_thumbnail = $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->postmeta} pm
			 INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
			 WHERE pm.meta_key = '_thumbnail_id'
			   AND pm.meta_value = %s
			   AND p.post_status NOT IN ('trash', 'auto-draft')",
			$att_id_str
		) );

		if ( (int) $as_thumbnail > 0 ) {
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$in_gallery = $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->postmeta} pm
			 INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
			 WHERE pm.meta_key = '_product_image_gallery'
			   AND p.post_status NOT IN ('trash', 'auto-draft')
			   AND FIND_IN_SET(%s, REPLACE(pm.meta_value, ' ', '')) > 0",
			$att_id_str
		) );

		return ( (int) $in_gallery > 0 );
	}

	/**
	 * Check if an attachment is referenced in any post content.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	public function is_used_in_content( $attachment_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$count = $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->posts}
			 WHERE post_content LIKE %s
			   AND post_status NOT IN ('trash', 'auto-draft', 'revision')",
			'%wp-image-' . $attachment_id . '%'
		) );

		return ( (int) $count > 0 );
	}

	/* ══════════════════════════════════════
	   STATISTICS
	   ══════════════════════════════════════ */

	/**
	 * Get cleanup queue statistics.
	 *
	 * @return array
	 */
	public function get_stats() {
		global $wpdb;

		$cutoff = time() - $this->grace_period;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$total_queued = (int) $wpdb->get_var(
			"SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key IN ('_cmo_delinked_at', '_wco_delinked_at')"
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ready = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key IN ('_cmo_delinked_at', '_wco_delinked_at') AND CAST(meta_value AS UNSIGNED) <= %d",
			$cutoff
		) );

		$pending      = max( 0, $total_queued - $ready );
		$last_cleanup = get_option( 'cmo_last_cleanup', null );
		$next_cron    = wp_next_scheduled( 'cmo_daily_cleanup' );

		return array(
			'enabled'      => $this->is_cleanup_enabled(),
			'total_queued' => $total_queued,
			'ready'        => $ready,
			'pending'      => $pending,
			'last_cleanup' => $last_cleanup,
			'next_cleanup' => $next_cron ? get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $next_cron ), 'M j, Y g:i A' ) : __( 'Not scheduled', 'cloud-media-offload' ),
			'grace_days'   => $this->grace_period / DAY_IN_SECONDS,
		);
	}

	/**
	 * Get the items currently in the cleanup queue.
	 *
	 * @param int $limit Max items to return.
	 * @return array
	 */
	public function get_queue_items( $limit = 50 ) {
		$args = array(
			'post_type'      => 'attachment',
			'post_status'    => 'any',
			'posts_per_page' => $limit,
			'meta_key'       => '_cmo_delinked_at', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'orderby'        => 'meta_value_num',
			'order'          => 'ASC',
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'relation' => 'OR',
				array(
					'key'     => '_cmo_delinked_at',
					'compare' => 'EXISTS',
				),
				array(
					'key'     => '_wco_delinked_at',
					'compare' => 'EXISTS',
				),
			),
		);

		$attachments = get_posts( $args );
		$items       = array();
		$now         = time();

		foreach ( $attachments as $att ) {
			$delinked_at = (int) get_post_meta( $att->ID, '_cmo_delinked_at', true );
			if ( ! $delinked_at ) {
				$delinked_at = (int) get_post_meta( $att->ID, '_wco_delinked_at', true );
			}
			$expires_at = $delinked_at + $this->grace_period;
			$days_left  = max( 0, ceil( ( $expires_at - $now ) / DAY_IN_SECONDS ) );
			$thumb_url  = wp_get_attachment_thumb_url( $att->ID );

			$items[] = array(
				'id'          => $att->ID,
				'title'       => $att->post_title,
				'filename'    => basename( get_attached_file( $att->ID ) ),
				'thumb'       => $thumb_url ?: '',
				'delinked_at' => gmdate( 'M j, Y g:i A', $delinked_at ),
				'days_left'   => $days_left,
				'expired'     => ( $now >= $expires_at ),
			);
		}

		return $items;
	}

	/* ══════════════════════════════════════
	   AJAX HANDLERS
	   ══════════════════════════════════════ */

	/**
	 * AJAX: Run cleanup immediately.
	 */
	public function ajax_run_cleanup() {
		check_ajax_referer( 'cmo_admin_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Unauthorized.', 'cloud-media-offload' ) );
		}

		$result = $this->run_cleanup();
		wp_send_json_success( $result );
	}

	/**
	 * AJAX: Get cleanup queue.
	 */
	public function ajax_get_queue() {
		check_ajax_referer( 'cmo_admin_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Unauthorized.', 'cloud-media-offload' ) );
		}

		wp_send_json_success( array(
			'stats' => $this->get_stats(),
			'items' => $this->get_queue_items(),
		) );
	}

	/**
	 * AJAX: Restore (rescue) an item from the cleanup queue.
	 */
	public function ajax_restore_item() {
		check_ajax_referer( 'cmo_admin_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Unauthorized.', 'cloud-media-offload' ) );
		}

		$att_id = absint( $_POST['attachment_id'] ?? 0 );
		if ( ! $att_id ) {
			wp_send_json_error( __( 'Invalid attachment ID.', 'cloud-media-offload' ) );
		}

		delete_post_meta( $att_id, '_cmo_delinked_at' );
		delete_post_meta( $att_id, '_wco_delinked_at' );
		wp_send_json_success( sprintf(
			/* translators: %d: attachment ID */
			__( 'Attachment #%d removed from cleanup queue.', 'cloud-media-offload' ),
			$att_id
		) );
	}

	/* ══════════════════════════════════════
	   UNATTACHED MEDIA SCANNER
	   ══════════════════════════════════════ */

	/**
	 * AJAX: Scan for unattached media — images not used anywhere.
	 */
	public function ajax_scan_unattached() {
		check_ajax_referer( 'cmo_admin_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Unauthorized.', 'cloud-media-offload' ) );
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$all_attachments = $wpdb->get_results(
			"SELECT ID, post_title, post_date FROM {$wpdb->posts}
			 WHERE post_type = 'attachment'
			   AND post_status = 'inherit'
			   AND post_mime_type LIKE 'image/%'
			 ORDER BY post_date DESC
			 LIMIT 500"
		);

		$unattached = array();

		$protected_ids = array();
		$custom_logo   = get_theme_mod( 'custom_logo' );
		if ( $custom_logo ) {
			$protected_ids[] = (int) $custom_logo;
		}
		$site_icon = get_option( 'site_icon' );
		if ( $site_icon ) {
			$protected_ids[] = (int) $site_icon;
		}

		foreach ( $all_attachments as $att ) {
			$att_id = (int) $att->ID;

			if ( in_array( $att_id, $protected_ids, true ) ) {
				continue;
			}

			if ( $this->is_image_in_use( $att_id ) ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$used_as_vendor_img = $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->usermeta}
				 WHERE meta_key IN ('vendor_profile_image', 'vendor_cover_image')
				   AND meta_value = %s",
				(string) $att_id
			) );
			if ( (int) $used_as_vendor_img > 0 ) {
				continue;
			}

			$thumb_url = wp_get_attachment_thumb_url( $att_id );
			$file_path = get_attached_file( $att_id );

			$unattached[] = array(
				'id'       => $att_id,
				'title'    => $att->post_title,
				'filename' => $file_path ? basename( $file_path ) : 'unknown',
				'thumb'    => $thumb_url ?: '',
				'date'     => gmdate( 'M j, Y', strtotime( $att->post_date ) ),
			);
		}

		wp_send_json_success( array(
			'count' => count( $unattached ),
			'items' => $unattached,
		) );
	}

	/**
	 * AJAX: Delete selected unattached media (from WP + cloud).
	 */
	public function ajax_delete_unattached() {
		check_ajax_referer( 'cmo_admin_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Unauthorized.', 'cloud-media-offload' ) );
		}

		$ids = isset( $_POST['ids'] ) ? array_map( 'absint', (array) $_POST['ids'] ) : array();
		$ids = array_filter( $ids );

		if ( empty( $ids ) ) {
			wp_send_json_error( __( 'No items selected.', 'cloud-media-offload' ) );
		}

		$deleted = 0;
		$errors  = 0;

		foreach ( $ids as $att_id ) {
			if ( $this->is_image_in_use( $att_id ) ) {
				$errors++;
				continue;
			}

			$result = wp_delete_attachment( $att_id, true );
			if ( $result ) {
				$deleted++;
			} else {
				$errors++;
			}
		}

		wp_send_json_success( array(
			'deleted' => $deleted,
			'errors'  => $errors,
		) );
	}
}
