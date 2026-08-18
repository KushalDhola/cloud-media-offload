<?php
/**
 * Bunny.net Storage Client.
 *
 * Implements the storage client API using Bunny.net's REST Storage API.
 *
 * @package Cloud_Media_Offload
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CMO_Bunny_Client {

	/** @var string Bunny Storage Zone password / API key. */
	private $api_key;

	/** @var string Storage Zone name. */
	private $storage_zone;

	/** @var string Storage hostname. */
	private $hostname;

	/**
	 * Constructor.
	 *
	 * @param string $api_key      Storage Zone password (API key).
	 * @param string $storage_zone Storage Zone name.
	 * @param string $hostname     Storage hostname.
	 */
	public function __construct( $api_key, $storage_zone, $hostname ) {
		$this->api_key      = $api_key;
		$this->storage_zone = $storage_zone;
		$this->hostname     = rtrim( $hostname, '/' );
	}

	/* ───────────────────────────────────
	   Public API
	   ─────────────────────────────────── */

	/**
	 * Upload a file to Bunny.net Storage.
	 *
	 * @param string $key          Object key (path), e.g. "2026/07/photo.jpg".
	 * @param string $file_path    Absolute local file path.
	 * @param string $content_type MIME type (optional, Bunny auto-detects).
	 * @return true|WP_Error
	 */
	public function put_object( $key, $file_path, $content_type = '' ) {
		if ( ! file_exists( $file_path ) || ! is_readable( $file_path ) ) {
			return new WP_Error( 'cmo_file_read', __( 'Cannot read file: ', 'cloud-media-offload' ) . $file_path );
		}

		$body = file_get_contents( $file_path );
		if ( false === $body ) {
			return new WP_Error( 'cmo_file_read', __( 'Failed to read file contents.', 'cloud-media-offload' ) );
		}

		$url     = $this->build_url( $key );
		$headers = array(
			'AccessKey'    => $this->api_key,
			'Content-Type' => 'application/octet-stream',
		);

		$response = wp_remote_request( $url, array(
			'method'  => 'PUT',
			'headers' => $headers,
			'body'    => $body,
			'timeout' => 120,
		) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( 201 === $code || ( $code >= 200 && $code < 300 ) ) {
			return true;
		}

		$resp_body = wp_remote_retrieve_body( $response );

		// translators: 1: HTTP status code, 2: Error message.
		$message = sprintf( __( 'Bunny upload failed (HTTP %1$d): %2$s', 'cloud-media-offload' ), $code, $resp_body );
		return new WP_Error( 'cmo_upload_failed', $message );
	}

	/**
	 * Delete an object from Bunny.net Storage.
	 *
	 * @param string $key Object key.
	 * @return true|WP_Error
	 */
	public function delete_object( $key ) {
		$url     = $this->build_url( $key );
		$headers = array( 'AccessKey' => $this->api_key );

		$response = wp_remote_request( $url, array(
			'method'  => 'DELETE',
			'headers' => $headers,
			'timeout' => 30,
		) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( ( $code >= 200 && $code < 300 ) || 404 === $code ) {
			return true;
		}

		// translators: %d: HTTP status code.
		$message = sprintf( __( 'Bunny delete failed (HTTP %d).', 'cloud-media-offload' ), $code );
		return new WP_Error( 'cmo_delete_failed', $message );
	}

	/**
	 * Check if an object exists in Bunny.net Storage.
	 *
	 * @param string $key Object key.
	 * @return bool|WP_Error True if exists, false if not, WP_Error on failure.
	 */
	public function head_object( $key ) {
		$url     = $this->build_url( $key );
		$headers = array( 'AccessKey' => $this->api_key );

		$response = wp_remote_request( $url, array(
			'method'  => 'HEAD',
			'headers' => $headers,
			'timeout' => 15,
		) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		return ( $code >= 200 && $code < 300 );
	}

	/**
	 * Download an object from Bunny.net Storage to a local file.
	 *
	 * @param string $key       Object key.
	 * @param string $file_path Absolute local file path to save to.
	 * @return true|WP_Error
	 */
	public function get_object( $key, $file_path ) {
		$url     = $this->build_url( $key );
		$headers = array( 'AccessKey' => $this->api_key );

		$response = wp_remote_request( $url, array(
			'method'   => 'GET',
			'headers'  => $headers,
			'timeout'  => 120,
			'stream'   => true,
			'filename' => $file_path,
		) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 300 ) {
			return true;
		}

		if ( file_exists( $file_path ) ) {
			wp_delete_file( $file_path );
		}

		// translators: %d: HTTP status code.
		$message = sprintf( __( 'Bunny download failed (HTTP %d).', 'cloud-media-offload' ), $code );
		return new WP_Error( 'cmo_download_failed', $message );
	}

	/**
	 * Test the connection by listing root of the storage zone.
	 *
	 * @return true|WP_Error
	 */
	public function test_connection() {
		$url     = 'https://' . $this->hostname . '/' . rawurlencode( $this->storage_zone ) . '/';
		$headers = array(
			'AccessKey' => $this->api_key,
			'Accept'    => 'application/json',
		);

		$response = wp_remote_get( $url, array(
			'headers' => $headers,
			'timeout' => 15,
		) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 300 ) {
			return true;
		}

		if ( 401 === $code ) {
			return new WP_Error( 'cmo_forbidden', __( 'Access denied. Check your Storage Zone Password / API Key.', 'cloud-media-offload' ) );
		}
		if ( 404 === $code ) {
			return new WP_Error( 'cmo_not_found', __( 'Storage Zone not found. Check your Storage Zone Name and Region.', 'cloud-media-offload' ) );
		}

		// translators: %d: HTTP status code.
		$message = sprintf( __( 'Connection test failed (HTTP %d).', 'cloud-media-offload' ), $code );
		return new WP_Error( 'cmo_connection_failed', $message );
	}

	/* ───────────────────────────────────
	   Helpers
	   ─────────────────────────────────── */

	/**
	 * Build the full Bunny.net Storage API URL.
	 *
	 * Format: https://{hostname}/{storageZoneName}/{key}
	 *
	 * @param string $key Object key.
	 * @return string Full URL.
	 */
	private function build_url( $key ) {
		$key      = ltrim( $key, '/' );
		$segments = explode( '/', $key );
		$encoded  = array_map( 'rawurlencode', $segments );
		$path     = implode( '/', $encoded );

		return 'https://' . $this->hostname . '/' . rawurlencode( $this->storage_zone ) . '/' . $path;
	}
}
