<?php
/**
 * Settings storage, endpoint resolution and the optional crai-config.json.
 *
 * @package ChatRadarAICrawlerTracking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings helper.
 */
final class CRAI_Settings {

	const OPTION_KEY       = 'crai_ingest_key';
	const OPTION_ENDPOINTS = 'crai_endpoints';
	const OPTION_BRAND     = 'crai_brand';

	const DEFAULT_INGEST_BASE = 'https://ingest.crawlertracking.com';
	const DEFAULT_API_BASE    = 'https://business.chatradar.ai';

	const DEFAULT_BRAND_NAME    = 'Chat Radar';
	const DEFAULT_BRAND_URL     = 'https://chatradar.ai';
	const DEFAULT_SUPPORT_EMAIL = 'hello@chatradar.ai';

	const CONFIG_FILE     = 'crai-config.json';
	const CONFIG_MAX_SIZE = 4096;

	const KEY_PATTERN   = '/^crt_[A-Za-z0-9_-]{43}$/';
	const TOKEN_PATTERN = '/^crc_[A-Za-z0-9_-]{43}$/';

	/**
	 * Per-request cache of the parsed config file (null = not read yet).
	 *
	 * @var array|false|null
	 */
	private static $config = null;

	/**
	 * The saved ingest key, or an empty string. Tracking is off while empty.
	 *
	 * @return string
	 */
	public static function get_key() {
		$key = get_option( self::OPTION_KEY, '' );
		return ( is_string( $key ) && self::is_valid_key( $key ) ) ? $key : '';
	}

	/**
	 * Whether the admin has opted in by saving a key.
	 *
	 * @return bool
	 */
	public static function has_key() {
		return '' !== self::get_key();
	}

	/**
	 * Validate the key format: crt_ followed by 43 base64url characters.
	 *
	 * @param string $key Candidate key.
	 * @return bool
	 */
	public static function is_valid_key( $key ) {
		return is_string( $key ) && 1 === preg_match( self::KEY_PATTERN, $key );
	}

	/**
	 * Save the key (autoload off).
	 *
	 * @param string $key Validated key.
	 * @return void
	 */
	public static function save_key( $key ) {
		update_option( self::OPTION_KEY, $key, false );
	}

	/**
	 * Remove the key and everything learned from the service.
	 *
	 * @return void
	 */
	public static function forget_key() {
		delete_option( self::OPTION_KEY );
		delete_option( self::OPTION_BRAND );
		delete_option( self::OPTION_ENDPOINTS );
		delete_transient( CRAI_API::STATUS_TRANSIENT );
	}

	/**
	 * Masked representation of a key for display: only the last 4 characters.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	public static function mask_key( $key ) {
		if ( ! is_string( $key ) || strlen( $key ) < 8 ) {
			return '';
		}
		return 'crt_' . str_repeat( '•', 8 ) . substr( $key, -4 );
	}

	/**
	 * Ingest (Worker) base URL. Constant > saved > config file > default.
	 *
	 * @return string
	 */
	public static function ingest_base() {
		return self::resolve_base( 'CRAI_INGEST_BASE', 'ingest_base', self::DEFAULT_INGEST_BASE );
	}

	/**
	 * App base URL. Constant > saved > config file > default.
	 *
	 * @return string
	 */
	public static function api_base() {
		return self::resolve_base( 'CRAI_API_BASE', 'api_base', self::DEFAULT_API_BASE );
	}

	/**
	 * Resolve a base URL.
	 *
	 * A constant is a developer override in wp-config.php and may use http
	 * (local testing). Values from the config file or saved settings must be
	 * https.
	 *
	 * @param string $constant Constant name.
	 * @param string $field    Field name in saved endpoints / config file.
	 * @param string $fallback Default.
	 * @return string
	 */
	private static function resolve_base( $constant, $field, $fallback ) {
		if ( defined( $constant ) ) {
			$value = self::normalize_base( (string) constant( $constant ), true );
			if ( '' !== $value ) {
				return $value;
			}
		}

		$saved = get_option( self::OPTION_ENDPOINTS, array() );
		if ( is_array( $saved ) && ! empty( $saved[ $field ] ) ) {
			$value = self::normalize_base( (string) $saved[ $field ], false );
			if ( '' !== $value ) {
				return $value;
			}
		}

		$config = self::get_config();
		if ( $config && ! empty( $config[ $field ] ) ) {
			return $config[ $field ];
		}

		return $fallback;
	}

	/**
	 * Normalize a base URL (scheme + host [+ port] [+ path], no trailing slash).
	 *
	 * @param string $url        Candidate.
	 * @param bool   $allow_http Whether plain http is acceptable.
	 * @return string Normalized URL or empty string when invalid.
	 */
	public static function normalize_base( $url, $allow_http ) {
		$url = trim( $url );
		if ( '' === $url || strlen( $url ) > 200 ) {
			return '';
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}
		$scheme = strtolower( $parts['scheme'] );
		if ( 'https' !== $scheme && ! ( $allow_http && 'http' === $scheme ) ) {
			return '';
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			return '';
		}
		$host = strtolower( $parts['host'] );
		if ( ! preg_match( '/^[a-z0-9.-]+$/', $host ) ) {
			return '';
		}
		$out = $scheme . '://' . $host;
		if ( ! empty( $parts['port'] ) ) {
			$out .= ':' . (int) $parts['port'];
		}
		if ( ! empty( $parts['path'] ) ) {
			$out .= rtrim( $parts['path'], '/' );
		}
		return $out;
	}

	/**
	 * Persist the config file's endpoints at save time so that a plugin update
	 * (which replaces the plugin folder and removes crai-config.json) keeps
	 * them.
	 *
	 * @return void
	 */
	public static function persist_config_endpoints() {
		$config = self::get_config();
		if ( ! $config ) {
			return;
		}
		$endpoints = array();
		foreach ( array( 'api_base', 'ingest_base' ) as $field ) {
			if ( ! empty( $config[ $field ] ) ) {
				$endpoints[ $field ] = $config[ $field ];
			}
		}
		if ( $endpoints ) {
			self::save_endpoints( $endpoints );
		}
	}

	/**
	 * Save the ingest host returned by the service, so later events and the
	 * bots.json refresh use the account's own host. Ignored unless it is a
	 * well-formed https URL. A CRAI_INGEST_BASE constant still takes priority
	 * when the base is resolved.
	 *
	 * @param array $data Decoded service response.
	 * @return void
	 */
	public static function remember_ingest_base( $data ) {
		if ( empty( $data['ingest_base'] ) || ! is_string( $data['ingest_base'] ) ) {
			return;
		}
		$base = self::normalize_base( $data['ingest_base'], false );
		if ( '' !== $base ) {
			self::save_endpoints( array( 'ingest_base' => $base ) );
		}
	}

	/**
	 * Merge values into the saved endpoints (autoload off).
	 *
	 * @param array $endpoints Validated endpoints, keyed by field.
	 * @return void
	 */
	private static function save_endpoints( $endpoints ) {
		$saved = get_option( self::OPTION_ENDPOINTS, array() );
		$saved = is_array( $saved ) ? $saved : array();
		update_option( self::OPTION_ENDPOINTS, array_merge( $saved, $endpoints ), false );
	}

	/**
	 * Absolute path of the optional config file.
	 *
	 * @return string
	 */
	public static function config_path() {
		return CRAI_DIR . self::CONFIG_FILE;
	}

	/**
	 * Read and strictly validate crai-config.json (present only in the zip
	 * downloaded from the dashboard). It holds a single-use claim token, never
	 * a key. Invalid files are ignored.
	 *
	 * @return array|false Validated config or false.
	 */
	public static function get_config() {
		if ( null !== self::$config ) {
			return self::$config;
		}
		self::$config = false;

		$path = self::config_path();
		if ( ! is_readable( $path ) ) {
			return false;
		}
		$size = filesize( $path );
		if ( false === $size || $size <= 0 || $size >= self::CONFIG_MAX_SIZE ) {
			return false;
		}
		// Local file inside the plugin folder; not a remote request.
		$raw = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local, size-checked file.
		if ( ! is_string( $raw ) ) {
			return false;
		}
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) ) {
			return false;
		}

		$token = isset( $data['claim_token'] ) && is_string( $data['claim_token'] ) ? $data['claim_token'] : '';
		if ( 1 !== preg_match( self::TOKEN_PATTERN, $token ) ) {
			return false;
		}

		$config = array(
			'claim_token' => $token,
			'hostname'    => '',
			'api_base'    => '',
			'ingest_base' => '',
			'brand_name'  => '',
		);

		if ( isset( $data['hostname'] ) && is_string( $data['hostname'] ) ) {
			$config['hostname'] = self::normalize_host( $data['hostname'] );
		}

		foreach ( array( 'api_base', 'ingest_base' ) as $field ) {
			if ( isset( $data[ $field ] ) ) {
				if ( ! is_string( $data[ $field ] ) ) {
					return false;
				}
				$base = self::normalize_base( $data[ $field ], false );
				if ( '' === $base ) {
					// A non-https or malformed base invalidates the whole file.
					return false;
				}
				$config[ $field ] = $base;
			}
		}

		if ( isset( $data['brand_name'] ) && is_string( $data['brand_name'] ) ) {
			$config['brand_name'] = self::clean_label( $data['brand_name'] );
		}

		self::$config = $config;
		return $config;
	}

	/**
	 * Delete the config file once it is no longer needed, so the claim token
	 * does not stay readable in the public plugin folder.
	 *
	 * @return void
	 */
	public static function consume_config() {
		$path = self::config_path();
		if ( file_exists( $path ) ) {
			wp_delete_file( $path );
		}
		self::$config = null;
	}

	/**
	 * Lowercase hostname without scheme, port or path; empty when invalid.
	 *
	 * @param string $host Candidate.
	 * @return string
	 */
	public static function normalize_host( $host ) {
		$host = strtolower( trim( (string) $host ) );
		if ( false !== strpos( $host, '://' ) ) {
			$parsed = wp_parse_url( $host, PHP_URL_HOST );
			$host   = is_string( $parsed ) ? $parsed : '';
		}
		$host = preg_replace( '/:\d+$/', '', $host );
		$host = rtrim( (string) $host, '.' );
		if ( '' === $host || strlen( $host ) > 253 || ! preg_match( '/^[a-z0-9.-]+$/', $host ) ) {
			return '';
		}
		return $host;
	}

	/**
	 * The site's hostname as derived from home_url().
	 *
	 * @return string
	 */
	public static function site_host() {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		return is_string( $host ) ? self::normalize_host( $host ) : '';
	}

	/**
	 * Single-line label: strips tags and control characters, max 80 chars.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	public static function clean_label( $value ) {
		$value = sanitize_text_field( (string) $value );
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $value, 0, 80 );
		}
		return substr( $value, 0, 80 );
	}

	/**
	 * Brand values for the settings page. The service returns them with the
	 * status call (so Dental Mentions clients see Dental Mentions); until then
	 * the config file's brand name or the Chat Radar defaults are used.
	 *
	 * @return array{name:string,url:string,support_email:string,dashboard_url:string}
	 */
	public static function brand() {
		$brand = array(
			'name'          => self::DEFAULT_BRAND_NAME,
			'url'           => self::DEFAULT_BRAND_URL,
			'support_email' => self::DEFAULT_SUPPORT_EMAIL,
			'dashboard_url' => '',
		);

		$config = self::get_config();
		if ( $config && '' !== $config['brand_name'] ) {
			$brand['name'] = $config['brand_name'];
		}

		$saved = get_option( self::OPTION_BRAND, array() );
		if ( is_array( $saved ) ) {
			foreach ( array_keys( $brand ) as $field ) {
				if ( ! empty( $saved[ $field ] ) && is_string( $saved[ $field ] ) ) {
					$brand[ $field ] = $saved[ $field ];
				}
			}
		}

		return $brand;
	}

	/**
	 * Store brand values returned by the status endpoint, validated.
	 *
	 * @param array $data Decoded status response.
	 * @return void
	 */
	public static function remember_brand( $data ) {
		$brand = array();

		if ( ! empty( $data['brand_name'] ) && is_string( $data['brand_name'] ) ) {
			$name = self::clean_label( $data['brand_name'] );
			if ( '' !== $name ) {
				$brand['name'] = $name;
			}
		}
		if ( ! empty( $data['brand_url'] ) && is_string( $data['brand_url'] ) ) {
			$url = self::https_url( $data['brand_url'] );
			if ( '' !== $url ) {
				$brand['url'] = $url;
			}
		}
		if ( ! empty( $data['support_email'] ) && is_string( $data['support_email'] ) ) {
			$email = sanitize_email( $data['support_email'] );
			if ( is_email( $email ) ) {
				$brand['support_email'] = $email;
			}
		}
		if ( ! empty( $data['dashboard_url'] ) && is_string( $data['dashboard_url'] ) ) {
			$url = self::https_url( $data['dashboard_url'] );
			if ( '' !== $url ) {
				$brand['dashboard_url'] = $url;
			}
		}

		if ( $brand ) {
			update_option( self::OPTION_BRAND, $brand, false );
		}
	}

	/**
	 * Return the URL if it is a well-formed https URL, else an empty string.
	 *
	 * @param string $url Candidate.
	 * @return string
	 */
	public static function https_url( $url ) {
		$url = esc_url_raw( trim( (string) $url ), array( 'https' ) );
		if ( '' === $url || 0 !== strpos( $url, 'https://' ) || strlen( $url ) > 500 ) {
			return '';
		}
		return $url;
	}
}
