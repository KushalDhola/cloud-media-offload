<?php
/**
 * Universal S3-compatible storage client.
 *
 * Implements AWS Signature Version 4 signing using WordPress HTTP API.
 * Works with any S3-compatible service: Cloudflare R2, AWS S3,
 * DigitalOcean Spaces, Backblaze B2, Wasabi, and Linode Object Storage.
 *
 * Supports both path-style and virtual-hosted-style bucket addressing.
 *
 * @package Cloud_Media_Offload
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CMO_S3_Client {

	/** @var string */
	private $access_key;

	/** @var string */
	private $secret_key;

	/** @var string Full endpoint URL, e.g. https://accountid.r2.cloudflarestorage.com */
	private $endpoint;

	/** @var string */
	private $bucket;

	/** @var string */
	private $region;

	/** @var string Hostname extracted from endpoint. */
	private $host;

	/** @var bool Whether to use path-style addressing (/{bucket}/{key}). */
	private $path_style;

	/**
	 * Constructor.
	 *
	 * @param string $endpoint   Full S3 endpoint URL.
	 * @param string $access_key Access Key ID.
	 * @param string $secret_key Secret Access Key.
	 * @param string $bucket     Bucket / Space / Container name.
	 * @param string $region     Region identifier (e.g. 'auto', 'us-east-1').
	 * @param bool   $path_style True for path-style, false for virtual-hosted.
	 */
	public function __construct( $endpoint, $access_key, $secret_key, $bucket, $region = 'auto', $path_style = true ) {
		$this->endpoint   = rtrim( $endpoint, '/' );
		$this->access_key = $access_key;
		$this->secret_key = $secret_key;
		$this->bucket     = $bucket;
		$this->region     = $region;
		$this->path_style = $path_style;

		// Extract host from endpoint URL.
		$parsed     = wp_parse_url( $this->endpoint );
		$this->host = isset( $parsed['host'] ) ? $parsed['host'] : '';
	}

	/* ───────────────────────────────────
	   Public API
	   ─────────────────────────────────── */

	/**
	 * Upload a file to the storage bucket.
	 *
	 * Uses hash_file() for the SHA-256 payload hash to avoid
	 * loading very large files entirely into memory for hashing.
	 *
	 * @param string $key          Object key (path in bucket), e.g. "2026/07/photo.jpg".
	 * @param string $file_path    Absolute local file path.
	 * @param string $content_type MIME type. Auto-detected if empty.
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

		if ( empty( $content_type ) ) {
			$content_type = $this->detect_content_type( $file_path );
		}

		// Use hash_file for efficient SHA-256 computation on large files.
		$body_hash = hash_file( 'sha256', $file_path );

		$uri     = $this->build_uri( $key );
		$url     = $this->build_url( $key );
		$headers = $this->sign( 'PUT', $uri, '', $body_hash, $content_type );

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
		if ( $code >= 200 && $code < 300 ) {
			return true;
		}

		$resp_body = wp_remote_retrieve_body( $response );

		// translators: 1: HTTP status code, 2: Error message.
		$message = sprintf( __( 'Upload failed (HTTP %1$d): %2$s', 'cloud-media-offload' ), $code, $resp_body );
		return new WP_Error( 'cmo_upload_failed', $message );
	}

	/**
	 * Delete an object from the storage bucket.
	 *
	 * @param string $key Object key.
	 * @return true|WP_Error
	 */
	public function delete_object( $key ) {
		$uri     = $this->build_uri( $key );
		$url     = $this->build_url( $key );
		$headers = $this->sign( 'DELETE', $uri, '', hash( 'sha256', '' ), '' );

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
		$message = sprintf( __( 'Delete failed (HTTP %d).', 'cloud-media-offload' ), $code );
		return new WP_Error( 'cmo_delete_failed', $message );
	}

	/**
	 * Check if an object exists in the storage bucket.
	 *
	 * @param string $key Object key.
	 * @return bool|WP_Error True if exists, false if not, WP_Error on failure.
	 */
	public function head_object( $key ) {
		$uri     = $this->build_uri( $key );
		$url     = $this->build_url( $key );
		$headers = $this->sign( 'HEAD', $uri, '', hash( 'sha256', '' ), '' );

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
	 * Download an object from storage to a local file.
	 *
	 * @param string $key       Object key.
	 * @param string $file_path Absolute local file path to save to.
	 * @return true|WP_Error
	 */
	public function get_object( $key, $file_path ) {
		$uri     = $this->build_uri( $key );
		$url     = $this->build_url( $key );
		$headers = $this->sign( 'GET', $uri, '', hash( 'sha256', '' ), '' );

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
		$message = sprintf( __( 'Download failed (HTTP %d).', 'cloud-media-offload' ), $code );
		return new WP_Error( 'cmo_download_failed', $message );
	}

	/**
	 * Test the connection by verifying bucket access (HeadBucket).
	 *
	 * @return true|WP_Error
	 */
	public function test_connection() {
		if ( $this->path_style ) {
			$uri = '/' . $this->bucket . '/';
		} else {
			$uri = '/';
		}

		$url     = $this->endpoint . $uri;
		$headers = $this->sign( 'HEAD', $uri, '', hash( 'sha256', '' ), '' );

		$response = wp_remote_request( $url, array(
			'method'  => 'HEAD',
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

		if ( 403 === $code ) {
			return new WP_Error( 'cmo_forbidden', __( 'Access denied. Check your Access Key and Secret Key.', 'cloud-media-offload' ) );
		}
		if ( 404 === $code ) {
			return new WP_Error( 'cmo_not_found', __( 'Bucket not found. Check your Bucket Name and credentials.', 'cloud-media-offload' ) );
		}

		// translators: %d: HTTP status code.
		$message = sprintf( __( 'Connection test failed (HTTP %d).', 'cloud-media-offload' ), $code );
		return new WP_Error( 'cmo_connection_failed', $message );
	}

	/* ───────────────────────────────────
	   URI / URL Builders
	   ─────────────────────────────────── */

	/**
	 * Build the canonical URI for signing.
	 *
	 * @param string $key Object key.
	 * @return string URI.
	 */
	private function build_uri( $key ) {
		$encoded_key = $this->encode_key( $key );
		if ( $this->path_style ) {
			return '/' . $this->bucket . '/' . $encoded_key;
		}
		return '/' . $encoded_key;
	}

	/**
	 * Build the full request URL.
	 *
	 * @param string $key Object key.
	 * @return string URL.
	 */
	private function build_url( $key ) {
		$encoded_key = $this->encode_key( $key );
		if ( $this->path_style ) {
			return $this->endpoint . '/' . $this->bucket . '/' . $encoded_key;
		}
		return $this->endpoint . '/' . $encoded_key;
	}

	/* ───────────────────────────────────
	   AWS Signature V4 Implementation
	   ─────────────────────────────────── */

	/**
	 * Sign a request with AWS Signature Version 4.
	 *
	 * @param string $method       HTTP method.
	 * @param string $uri          Canonical URI.
	 * @param string $query_string Query string (empty for our use case).
	 * @param string $body_hash    SHA-256 hash of the request body.
	 * @param string $content_type MIME type.
	 * @return array Headers array including Authorization.
	 */
	private function sign( $method, $uri, $query_string, $body_hash, $content_type ) {
		$now  = gmdate( 'Ymd\THis\Z' );
		$date = substr( $now, 0, 8 );

		$headers = array(
			'host'                 => $this->host,
			'x-amz-content-sha256' => $body_hash,
			'x-amz-date'          => $now,
		);

		if ( ! empty( $content_type ) ) {
			$headers['content-type'] = $content_type;
		}

		ksort( $headers );

		$canonical_headers   = '';
		$signed_headers_list = array();

		foreach ( $headers as $k => $v ) {
			$canonical_headers    .= $k . ':' . trim( $v ) . "\n";
			$signed_headers_list[] = $k;
		}

		$signed_headers = implode( ';', $signed_headers_list );

		$canonical_request = implode( "\n", array(
			$method,
			$uri,
			$query_string,
			$canonical_headers,
			$signed_headers,
			$body_hash,
		) );

		$scope = $date . '/' . $this->region . '/s3/aws4_request';

		$string_to_sign = implode( "\n", array(
			'AWS4-HMAC-SHA256',
			$now,
			$scope,
			hash( 'sha256', $canonical_request ),
		) );

		$k_date    = hash_hmac( 'sha256', $date, 'AWS4' . $this->secret_key, true );
		$k_region  = hash_hmac( 'sha256', $this->region, $k_date, true );
		$k_service = hash_hmac( 'sha256', 's3', $k_region, true );
		$k_signing = hash_hmac( 'sha256', 'aws4_request', $k_service, true );

		$signature = hash_hmac( 'sha256', $string_to_sign, $k_signing );

		$authorization = sprintf(
			'AWS4-HMAC-SHA256 Credential=%s/%s,SignedHeaders=%s,Signature=%s',
			$this->access_key,
			$scope,
			$signed_headers,
			$signature
		);

		$request_headers = array(
			'Authorization'        => $authorization,
			'x-amz-content-sha256' => $body_hash,
			'x-amz-date'          => $now,
		);

		if ( ! empty( $content_type ) ) {
			$request_headers['Content-Type'] = $content_type;
		}

		return $request_headers;
	}

	/* ───────────────────────────────────
	   Helpers
	   ─────────────────────────────────── */

	/**
	 * URI-encode each path segment of the object key.
	 * Forward slashes are preserved.
	 *
	 * @param string $key Object key.
	 * @return string Encoded key.
	 */
	private function encode_key( $key ) {
		$key      = ltrim( $key, '/' );
		$segments = explode( '/', $key );
		$encoded  = array_map( 'rawurlencode', $segments );
		return implode( '/', $encoded );
	}

	/**
	 * Detect MIME type for a file.
	 *
	 * @param string $file_path File path.
	 * @return string MIME type.
	 */
	private function detect_content_type( $file_path ) {
		$type = wp_check_filetype( basename( $file_path ) );
		if ( ! empty( $type['type'] ) ) {
			return $type['type'];
		}
		if ( function_exists( 'mime_content_type' ) ) {
			$mime = mime_content_type( $file_path );
			if ( $mime ) {
				return $mime;
			}
		}
		return 'application/octet-stream';
	}
}
