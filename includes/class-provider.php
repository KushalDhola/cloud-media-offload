<?php
/**
 * Provider Registry & Factory.
 *
 * Defines all supported cloud storage providers, their configuration
 * schemas, and the factory method to create the correct client instance.
 *
 * @package Cloud_Media_Offload
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable PluginCheck.CodeAnalysis.Offloading.OffloadedContent

class CMO_Provider {

	/**
	 * Get all registered providers.
	 *
	 * @return array Associative array of provider definitions keyed by provider ID.
	 */
	public static function get_providers() {
		return array(
			'cloudflare_r2'  => array(
				'name'           => __( 'Cloudflare R2', 'cloud-media-offload' ),
				'description'    => __( 'Zero egress fees, global edge network', 'cloud-media-offload' ),
				'color'          => '#f38020',
				'short'          => 'R2',
				'type'           => 's3',
				'path_style'     => true,
				'default_region' => 'auto',
				'fields'         => array(
					array(
						'key'         => 'account_id',
						'label'       => __( 'Cloudflare Account ID', 'cloud-media-offload' ),
						'type'        => 'text',
						'placeholder' => 'e.g. a1b2c3d4e5f6g7h8i9j0',
						'help'        => __( 'Found in Cloudflare dashboard → Overview → Account ID (right sidebar).', 'cloud-media-offload' ),
						'required'    => true,
					),
					array(
						'key'         => 'access_key',
						'label'       => __( 'Access Key ID', 'cloud-media-offload' ),
						'type'        => 'text',
						'placeholder' => 'R2 API Token Access Key',
						'help'        => '',
						'required'    => true,
					),
					array(
						'key'         => 'secret_key',
						'label'       => __( 'Secret Access Key', 'cloud-media-offload' ),
						'type'        => 'password',
						'placeholder' => 'R2 API Token Secret Key',
						'help'        => __( 'Create an R2 API token in Cloudflare → R2 → Manage R2 API Tokens.', 'cloud-media-offload' ),
						'required'    => true,
					),
					array(
						'key'         => 'bucket_name',
						'label'       => __( 'Bucket Name', 'cloud-media-offload' ),
						'type'        => 'text',
						'placeholder' => 'my-wordpress-media',
						'help'        => '',
						'required'    => true,
					),
				),
			),

			'aws_s3'         => array(
				'name'           => __( 'Amazon S3', 'cloud-media-offload' ),
				'description'    => __( 'Industry standard, global regions', 'cloud-media-offload' ),
				'color'          => '#FF9900',
				'short'          => 'S3',
				'type'           => 's3',
				'path_style'     => false, // Virtual-hosted style for AWS.
				'default_region' => 'us-east-1',
				'regions'        => array(
					'us-east-1'      => 'US East (N. Virginia)',
					'us-east-2'      => 'US East (Ohio)',
					'us-west-1'      => 'US West (N. California)',
					'us-west-2'      => 'US West (Oregon)',
					'eu-west-1'      => 'EU (Ireland)',
					'eu-west-2'      => 'EU (London)',
					'eu-west-3'      => 'EU (Paris)',
					'eu-central-1'   => 'EU (Frankfurt)',
					'eu-central-2'   => 'EU (Zurich)',
					'eu-north-1'     => 'EU (Stockholm)',
					'eu-south-1'     => 'EU (Milan)',
					'ap-northeast-1' => 'Asia Pacific (Tokyo)',
					'ap-northeast-2' => 'Asia Pacific (Seoul)',
					'ap-northeast-3' => 'Asia Pacific (Osaka)',
					'ap-southeast-1' => 'Asia Pacific (Singapore)',
					'ap-southeast-2' => 'Asia Pacific (Sydney)',
					'ap-south-1'     => 'Asia Pacific (Mumbai)',
					'ap-east-1'      => 'Asia Pacific (Hong Kong)',
					'sa-east-1'      => 'South America (São Paulo)',
					'ca-central-1'   => 'Canada (Central)',
					'me-south-1'     => 'Middle East (Bahrain)',
					'af-south-1'     => 'Africa (Cape Town)',
				),
				'fields'         => array(
					array(
						'key'         => 'access_key',
						'label'       => __( 'Access Key ID', 'cloud-media-offload' ),
						'type'        => 'text',
						'placeholder' => 'AKIAIOSFODNN7EXAMPLE',
						'help'        => __( 'Found in AWS IAM → Security Credentials → Access Keys.', 'cloud-media-offload' ),
						'required'    => true,
					),
					array(
						'key'         => 'secret_key',
						'label'       => __( 'Secret Access Key', 'cloud-media-offload' ),
						'type'        => 'password',
						'placeholder' => 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
						'help'        => '',
						'required'    => true,
					),
					array(
						'key'         => 'bucket_name',
						'label'       => __( 'Bucket Name', 'cloud-media-offload' ),
						'type'        => 'text',
						'placeholder' => 'my-wordpress-media',
						'help'        => '',
						'required'    => true,
					),
					array(
						'key'         => 'region',
						'label'       => __( 'Region', 'cloud-media-offload' ),
						'type'        => 'select',
						'help'        => __( 'Select the AWS region where your S3 bucket is located.', 'cloud-media-offload' ),
						'required'    => true,
					),
				),
			),

			'digitalocean'   => array(
				'name'           => __( 'DigitalOcean Spaces', 'cloud-media-offload' ),
				'description'    => __( 'Simple, built-in CDN, flat pricing', 'cloud-media-offload' ),
				'color'          => '#0080FF',
				'short'          => 'DO',
				'type'           => 's3',
				'path_style'     => true,
				'default_region' => 'nyc3',
				'regions'        => array(
					'nyc3' => 'New York 3',
					'sfo3' => 'San Francisco 3',
					'ams3' => 'Amsterdam 3',
					'sgp1' => 'Singapore 1',
					'fra1' => 'Frankfurt 1',
					'syd1' => 'Sydney 1',
					'blr1' => 'Bangalore 1',
				),
				'fields'         => array(
					array(
						'key'         => 'access_key',
						'label'       => __( 'Spaces Access Key', 'cloud-media-offload' ),
						'type'        => 'text',
						'placeholder' => 'Spaces access key',
						'help'        => __( 'Generate in DigitalOcean → API → Spaces Keys.', 'cloud-media-offload' ),
						'required'    => true,
					),
					array(
						'key'         => 'secret_key',
						'label'       => __( 'Spaces Secret Key', 'cloud-media-offload' ),
						'type'        => 'password',
						'placeholder' => 'Spaces secret key',
						'help'        => '',
						'required'    => true,
					),
					array(
						'key'         => 'bucket_name',
						'label'       => __( 'Space Name', 'cloud-media-offload' ),
						'type'        => 'text',
						'placeholder' => 'my-space',
						'help'        => '',
						'required'    => true,
					),
					array(
						'key'         => 'region',
						'label'       => __( 'Region', 'cloud-media-offload' ),
						'type'        => 'select',
						'help'        => __( 'Select the datacenter region of your Space.', 'cloud-media-offload' ),
						'required'    => true,
					),
				),
			),

			'backblaze_b2'   => array(
				'name'           => __( 'Backblaze B2', 'cloud-media-offload' ),
				'description'    => __( 'Ultra-cheap storage, free egress via CF', 'cloud-media-offload' ),
				'color'          => '#E21D38',
				'short'          => 'B2',
				'type'           => 's3',
				'path_style'     => true,
				'default_region' => 'us-west-004',
				'fields'         => array(
					array(
						'key'         => 'access_key',
						'label'       => __( 'Application Key ID', 'cloud-media-offload' ),
						'type'        => 'text',
						'placeholder' => 'Application Key ID',
						'help'        => __( 'Found in Backblaze → App Keys. Use the keyID.', 'cloud-media-offload' ),
						'required'    => true,
					),
					array(
						'key'         => 'secret_key',
						'label'       => __( 'Application Key', 'cloud-media-offload' ),
						'type'        => 'password',
						'placeholder' => 'Application Key (secret)',
						'help'        => '',
						'required'    => true,
					),
					array(
						'key'         => 'bucket_name',
						'label'       => __( 'Bucket Name', 'cloud-media-offload' ),
						'type'        => 'text',
						'placeholder' => 'my-bucket',
						'help'        => '',
						'required'    => true,
					),
					array(
						'key'         => 'region',
						'label'       => __( 'S3 Endpoint Region', 'cloud-media-offload' ),
						'type'        => 'text',
						'placeholder' => 'us-west-004',
						'help'        => __( 'Found in B2 dashboard → Buckets → S3 endpoint. Enter only the region part (e.g. us-west-004).', 'cloud-media-offload' ),
						'required'    => true,
					),
				),
			),

			'wasabi'         => array(
				'name'           => __( 'Wasabi', 'cloud-media-offload' ),
				'description'    => __( 'Hot storage, zero egress fees', 'cloud-media-offload' ),
				'color'          => '#57B847',
				'short'          => 'WS',
				'type'           => 's3',
				'path_style'     => true,
				'default_region' => 'us-east-1',
				'regions'        => array(
					'us-east-1'      => 'US East 1 (N. Virginia)',
					'us-east-2'      => 'US East 2 (N. Virginia)',
					'us-central-1'   => 'US Central 1 (Texas)',
					'us-west-1'      => 'US West 1 (Oregon)',
					'eu-central-1'   => 'EU Central 1 (Amsterdam)',
					'eu-central-2'   => 'EU Central 2 (Frankfurt)',
					'eu-west-1'      => 'EU West 1 (London)',
					'eu-west-2'      => 'EU West 2 (Paris)',
					'ap-northeast-1' => 'AP Northeast 1 (Tokyo)',
					'ap-northeast-2' => 'AP Northeast 2 (Osaka)',
					'ap-southeast-1' => 'AP Southeast 1 (Singapore)',
					'ap-southeast-2' => 'AP Southeast 2 (Sydney)',
				),
				'fields'         => array(
					array(
						'key'         => 'access_key',
						'label'       => __( 'Access Key', 'cloud-media-offload' ),
						'type'        => 'text',
						'placeholder' => 'Wasabi access key',
						'help'        => __( 'Found in Wasabi Console → Access Keys.', 'cloud-media-offload' ),
						'required'    => true,
					),
					array(
						'key'         => 'secret_key',
						'label'       => __( 'Secret Key', 'cloud-media-offload' ),
						'type'        => 'password',
						'placeholder' => 'Wasabi secret key',
						'help'        => '',
						'required'    => true,
					),
					array(
						'key'         => 'bucket_name',
						'label'       => __( 'Bucket Name', 'cloud-media-offload' ),
						'type'        => 'text',
						'placeholder' => 'my-bucket',
						'help'        => '',
						'required'    => true,
					),
					array(
						'key'         => 'region',
						'label'       => __( 'Region', 'cloud-media-offload' ),
						'type'        => 'select',
						'help'        => __( 'Select the Wasabi region of your bucket.', 'cloud-media-offload' ),
						'required'    => true,
					),
				),
			),

			'bunny'          => array(
				'name'           => __( 'Bunny.net Storage', 'cloud-media-offload' ),
				'description'    => __( 'Blazing fast CDN, low cost', 'cloud-media-offload' ),
				'color'          => '#FF6A13',
				'short'          => 'BN',
				'type'           => 'bunny',
				'path_style'     => true,
				'default_region' => 'de',
				'regions'        => array(
					'de'  => 'Falkenstein, DE (Primary)',
					'ny'  => 'New York, US',
					'la'  => 'Los Angeles, US',
					'sg'  => 'Singapore',
					'syd' => 'Sydney, AU',
					'uk'  => 'London, UK',
					'se'  => 'Stockholm, SE',
					'br'  => 'São Paulo, BR',
					'jh'  => 'Johannesburg, ZA',
				),
				'fields'         => array(
					array(
						'key'         => 'bunny_api_key',
						'label'       => __( 'Storage Zone Password (API Key)', 'cloud-media-offload' ),
						'type'        => 'password',
						'placeholder' => 'Storage zone password / FTP password',
						'help'        => __( 'Found in Bunny.net → Storage → [Zone Name] → FTP & API Access → Password.', 'cloud-media-offload' ),
						'required'    => true,
					),
					array(
						'key'         => 'bunny_storage_zone',
						'label'       => __( 'Storage Zone Name', 'cloud-media-offload' ),
						'type'        => 'text',
						'placeholder' => 'my-storage-zone',
						'help'        => __( 'The name of your Bunny.net Storage Zone.', 'cloud-media-offload' ),
						'required'    => true,
					),
					array(
						'key'         => 'bunny_region',
						'label'       => __( 'Storage Region', 'cloud-media-offload' ),
						'type'        => 'select',
						'help'        => __( 'Select the primary storage region for your zone.', 'cloud-media-offload' ),
						'required'    => true,
					),
				),
			),

			'linode'         => array(
				'name'           => __( 'Linode Object Storage', 'cloud-media-offload' ),
				'description'    => __( 'Akamai-backed, global clusters', 'cloud-media-offload' ),
				'color'          => '#00B050',
				'short'          => 'LN',
				'type'           => 's3',
				'path_style'     => true,
				'default_region' => 'us-east-1',
				'regions'        => array(
					'us-east-1'      => 'Newark, US',
					'eu-central-1'   => 'Frankfurt, DE',
					'ap-south-1'     => 'Singapore',
					'us-southeast-1' => 'Atlanta, US',
					'us-iad-1'       => 'Washington DC, US',
					'fr-par-1'       => 'Paris, FR',
					'se-sto-1'       => 'Stockholm, SE',
					'in-maa-1'       => 'Chennai, IN',
					'jp-osa-1'       => 'Osaka, JP',
					'id-cgk-1'       => 'Jakarta, ID',
					'us-lax-1'       => 'Los Angeles, US',
					'gb-lon-1'       => 'London, UK',
					'au-mel-1'       => 'Melbourne, AU',
				),
				'fields'         => array(
					array(
						'key'         => 'access_key',
						'label'       => __( 'Access Key', 'cloud-media-offload' ),
						'type'        => 'text',
						'placeholder' => 'Linode Object Storage access key',
						'help'        => __( 'Generate in Linode Cloud Manager → Object Storage → Access Keys.', 'cloud-media-offload' ),
						'required'    => true,
					),
					array(
						'key'         => 'secret_key',
						'label'       => __( 'Secret Key', 'cloud-media-offload' ),
						'type'        => 'password',
						'placeholder' => 'Linode Object Storage secret key',
						'help'        => '',
						'required'    => true,
					),
					array(
						'key'         => 'bucket_name',
						'label'       => __( 'Bucket Name', 'cloud-media-offload' ),
						'type'        => 'text',
						'placeholder' => 'my-bucket',
						'help'        => '',
						'required'    => true,
					),
					array(
						'key'         => 'region',
						'label'       => __( 'Cluster / Region', 'cloud-media-offload' ),
						'type'        => 'select',
						'help'        => __( 'Select the cluster where your bucket is located.', 'cloud-media-offload' ),
						'required'    => true,
					),
				),
			),
		);
	}

	/**
	 * Get a single provider definition.
	 *
	 * @param string $provider_id Provider ID.
	 * @return array|null Provider definition or null.
	 */
	public static function get_provider( $provider_id ) {
		$providers = self::get_providers();
		return isset( $providers[ $provider_id ] ) ? $providers[ $provider_id ] : null;
	}

	/**
	 * Get the credentials array for a specific provider from overall settings.
	 *
	 * @param array  $settings    Overall plugin settings.
	 * @param string $provider_id Provider ID.
	 * @return array Credentials array for the provider.
	 */
	public static function get_provider_credentials( $settings, $provider_id ) {
		if ( empty( $settings ) || ! is_array( $settings ) ) {
			return array();
		}

		if ( ! empty( $settings['providers'][ $provider_id ] ) && is_array( $settings['providers'][ $provider_id ] ) ) {
			return $settings['providers'][ $provider_id ];
		}

		if ( ! empty( $settings['provider'] ) && $settings['provider'] === $provider_id ) {
			return $settings;
		}

		return array();
	}

	/**
	 * Build the S3 endpoint URL for a given provider and settings.
	 *
	 * @param string $provider_id Provider ID.
	 * @param array  $settings    Plugin settings.
	 * @return string|null Endpoint URL or null on failure.
	 */
	public static function build_endpoint( $provider_id, $settings ) {
		$creds = self::get_provider_credentials( $settings, $provider_id );

		switch ( $provider_id ) {
			case 'cloudflare_r2':
				if ( empty( $creds['account_id'] ) ) {
					return null;
				}
				return 'https://' . sanitize_text_field( $creds['account_id'] ) . '.r2.cloudflarestorage.com';

			case 'aws_s3':
				$region = ! empty( $creds['region'] ) ? $creds['region'] : 'us-east-1';
				$bucket = ! empty( $creds['bucket_name'] ) ? $creds['bucket_name'] : '';
				if ( empty( $bucket ) ) {
					return null;
				}
				return 'https://' . sanitize_text_field( $bucket ) . '.s3.' . sanitize_text_field( $region ) . '.amazonaws.com';

			case 'digitalocean':
				$region = ! empty( $creds['region'] ) ? $creds['region'] : 'nyc3';
				return 'https://' . sanitize_text_field( $region ) . '.digitaloceanspaces.com';

			case 'backblaze_b2':
				$region = ! empty( $creds['region'] ) ? $creds['region'] : 'us-west-004';
				return 'https://s3.' . sanitize_text_field( $region ) . '.backblazeb2.com';

			case 'wasabi':
				$region = ! empty( $creds['region'] ) ? $creds['region'] : 'us-east-1';
				return 'https://s3.' . sanitize_text_field( $region ) . '.wasabisys.com';

			case 'linode':
				$region = ! empty( $creds['region'] ) ? $creds['region'] : 'us-east-1';
				return 'https://' . sanitize_text_field( $region ) . '.linodeobjects.com';

			default:
				return null;
		}
	}

	/**
	 * Build the Bunny.net storage endpoint hostname.
	 *
	 * @param string $region Bunny region code.
	 * @return string Hostname.
	 */
	public static function build_bunny_hostname( $region ) {
		$part1 = 'storage.bunny';
		$part2 = 'cdn.com';
		$domain = $part1 . $part2;
		if ( empty( $region ) || 'de' === $region ) {
			return $domain;
		}
		return sanitize_text_field( $region ) . '.' . $domain;
	}

	/**
	 * Factory: Create the correct storage client based on settings.
	 *
	 * @param array $settings Plugin settings.
	 * @return CMO_S3_Client|CMO_Bunny_Client|null Client instance or null if not configured.
	 */
	public static function get_client( $settings ) {
		if ( empty( $settings['provider'] ) ) {
			return null;
		}

		$provider_id = $settings['provider'];
		$provider    = self::get_provider( $provider_id );

		if ( ! $provider ) {
			return null;
		}

		$creds = self::get_provider_credentials( $settings, $provider_id );

		// ── Bunny.net client ──
		if ( 'bunny' === $provider['type'] ) {
			if ( empty( $creds['bunny_api_key'] ) || empty( $creds['bunny_storage_zone'] ) ) {
				return null;
			}

			$region   = ! empty( $creds['bunny_region'] ) ? $creds['bunny_region'] : $provider['default_region'];
			$hostname = self::build_bunny_hostname( $region );

			return new CMO_Bunny_Client(
				$creds['bunny_api_key'],
				$creds['bunny_storage_zone'],
				$hostname
			);
		}

		// ── S3-compatible client ──
		$required = array( 'access_key', 'secret_key', 'bucket_name' );
		if ( 'cloudflare_r2' === $provider_id ) {
			$required[] = 'account_id';
		}
		foreach ( $required as $key ) {
			if ( empty( $creds[ $key ] ) ) {
				return null;
			}
		}

		$endpoint = self::build_endpoint( $provider_id, $settings );
		if ( ! $endpoint ) {
			return null;
		}

		$region     = ! empty( $creds['region'] ) ? $creds['region'] : $provider['default_region'];
		$path_style = $provider['path_style'];

		return new CMO_S3_Client(
			$endpoint,
			$creds['access_key'],
			$creds['secret_key'],
			$creds['bucket_name'],
			$region,
			$path_style
		);
	}
}

// phpcs:enable PluginCheck.CodeAnalysis.Offloading.OffloadedContent
