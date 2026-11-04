<?php
/**
 * Front-end request tracker.
 *
 * Flow: on `init` (priority 1) decide cheaply whether this request is a
 * front-end page view from a known AI crawler. If it is, register a shutdown
 * callback; at shutdown the response status is known and the page has been
 * flushed, so the event is sent without delaying render.
 *
 * @package ChatRadarAICrawlerTracking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tracker.
 */
final class CRAI_Tracker {

	/**
	 * Extensions never tracked (static assets). xml and txt are deliberately
	 * absent: crawlers fetching sitemaps and robots.txt is useful signal.
	 *
	 * @var string[]
	 */
	private static $skip_extensions = array(
		'css',
		'js',
		'mjs',
		'png',
		'jpg',
		'jpeg',
		'gif',
		'webp',
		'avif',
		'svg',
		'ico',
		'bmp',
		'woff',
		'woff2',
		'ttf',
		'otf',
		'eot',
		'map',
		'mp4',
		'webm',
		'mp3',
		'wav',
		'ogg',
		'pdf',
		'zip',
		'gz',
	);

	/**
	 * Request scripts that are never page views.
	 *
	 * @var string[]
	 */
	private static $skip_scripts = array(
		'wp-login.php',
		'wp-cron.php',
		'xmlrpc.php',
		'admin-ajax.php',
		'admin-post.php',
		'wp-signup.php',
		'wp-activate.php',
		'wp-trackback.php',
		'wp-comments-post.php',
		'wp-mail.php',
		'wp-links-opml.php',
	);

	/**
	 * Pending event captured at decision time, sent at shutdown.
	 *
	 * @var array|null
	 */
	private static $pending = null;

	/**
	 * Entry point (hooked on init priority 1, or muplugins_loaded via the
	 * mu-plugin loader). Never throws, never outputs.
	 *
	 * @return void
	 */
	public static function maybe_track() {
		try {
			self::decide();
		} catch ( \Throwable $e ) {
			self::$pending = null;
		}
	}

	/**
	 * Decide whether the current request should be recorded.
	 *
	 * @return void
	 */
	private static function decide() {
		if ( null !== self::$pending || self::is_excluded_context() ) {
			return;
		}

		$method = self::server_value( 'REQUEST_METHOD' );
		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			return;
		}

		$ua = self::user_agent();
		if ( '' === $ua ) {
			return;
		}

		// Opt-in: nothing is recorded or sent until a key is saved.
		$key = CRAI_Settings::get_key();
		if ( '' === $key ) {
			return;
		}

		$bot = CRAI_Bots::match( $ua );
		if ( null === $bot ) {
			return;
		}

		$path = self::request_path();
		if ( self::is_excluded_path( $path ) ) {
			return;
		}

		if ( did_action( 'plugins_loaded' ) && self::is_editor() ) {
			return;
		}

		self::$pending = array(
			'key'  => $key,
			'bot'  => $bot,
			'host' => self::request_host(),
			'path' => $path,
			'ua'   => $ua,
			'ip'   => self::client_ip(),
		);

		add_action( 'shutdown', array( __CLASS__, 'flush' ), PHP_INT_MAX );
	}

	/**
	 * Shutdown callback: send the event and record the local row.
	 *
	 * @return void
	 */
	public static function flush() {
		$pending       = self::$pending;
		self::$pending = null;

		if ( ! is_array( $pending ) ) {
			return;
		}

		try {
			// Late check for the mu-plugin path, where the user could not be
			// determined yet at decision time.
			if ( self::is_editor() ) {
				return;
			}

			$status = function_exists( 'http_response_code' ) ? http_response_code() : false;
			$status = ( is_int( $status ) && $status >= 100 && $status <= 599 ) ? $status : 200;

			self::release_client();

			$body = CRAI_API::event_body( $pending['host'], $pending['path'], $pending['ua'], $pending['ip'], $status );
			$sent = CRAI_API::send_event( $body, $pending['key'] );

			if ( get_option( 'crai_db_version' ) === CRAI_Visits::DB_VERSION ) {
				CRAI_Visits::insert( $pending['bot']['name'], $pending['path'], $status, $sent );
			}
		} catch ( \Throwable $e ) {
			// Tracking must never affect the site.
			return;
		}
	}

	/**
	 * Finish the HTTP response before the outgoing request, where the server
	 * API supports it, so the crawler is not kept waiting. Only reached for
	 * matched crawler requests, after every other shutdown callback.
	 *
	 * @return void
	 */
	private static function release_client() {
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		}
	}

	/**
	 * Request contexts that are never tracked.
	 *
	 * @return bool
	 */
	private static function is_excluded_context() {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return true;
		}
		foreach ( array( 'REST_REQUEST', 'XMLRPC_REQUEST', 'WP_CLI', 'WP_INSTALLING', 'IFRAME_REQUEST', 'DOING_AUTOSAVE' ) as $constant ) {
			if ( defined( $constant ) && constant( $constant ) ) {
				return true;
			}
		}
		if ( 'cli' === PHP_SAPI ) {
			return true;
		}

		$script = self::server_value( 'SCRIPT_NAME' );
		if ( '' !== $script && in_array( strtolower( basename( $script ) ), self::$skip_scripts, true ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Path-based exclusions: REST routes, previews and static assets.
	 *
	 * @param string $path Request path with query string.
	 * @return bool
	 */
	private static function is_excluded_path( $path ) {
		$route = (string) wp_parse_url( $path, PHP_URL_PATH );
		$query = (string) wp_parse_url( $path, PHP_URL_QUERY );

		// REST API: /wp-json/ (honouring a subdirectory install) or ?rest_route=.
		$home_path   = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$rest_prefix = trailingslashit( $home_path ) . trim( rest_get_url_prefix(), '/' ) . '/';
		$route_slash = trailingslashit( $route );
		if ( 0 === strpos( $route_slash, $rest_prefix ) || 0 === strpos( $route_slash, '/' . trim( rest_get_url_prefix(), '/' ) . '/' ) ) {
			return true;
		}

		if ( '' !== $query ) {
			$args = array();
			wp_parse_str( $query, $args );
			if ( isset( $args['rest_route'] ) || isset( $args['preview'] ) || isset( $args['preview_id'] ) || isset( $args['customize_changeset_uuid'] ) ) {
				return true;
			}
		}

		$extension = strtolower( pathinfo( $route, PATHINFO_EXTENSION ) );
		if ( '' !== $extension && in_array( $extension, self::$skip_extensions, true ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Whether the visitor is a logged-in user who can edit posts.
	 *
	 * @return bool
	 */
	private static function is_editor() {
		if ( ! function_exists( 'is_user_logged_in' ) || ! function_exists( 'current_user_can' ) ) {
			return false;
		}
		return is_user_logged_in() && current_user_can( 'edit_posts' );
	}

	/**
	 * Raw-ish server value, unslashed and stripped of tags and control chars.
	 *
	 * @param string $name $_SERVER key.
	 * @return string
	 */
	private static function server_value( $name ) {
		if ( ! isset( $_SERVER[ $name ] ) || ! is_string( $_SERVER[ $name ] ) ) {
			return '';
		}
		return sanitize_text_field( wp_unslash( $_SERVER[ $name ] ) );
	}

	/**
	 * Request user agent (max 512 chars).
	 *
	 * @return string
	 */
	private static function user_agent() {
		return substr( self::server_value( 'HTTP_USER_AGENT' ), 0, 512 );
	}

	/**
	 * Request path with query string (max 2048 chars), always starting with /.
	 *
	 * @return string
	 */
	private static function request_path() {
		$uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		if ( '' === $uri ) {
			return '/';
		}
		// esc_url_raw() may prepend a scheme to relative values; keep the path.
		if ( '/' !== $uri[0] ) {
			$parsed_path  = wp_parse_url( $uri, PHP_URL_PATH );
			$parsed_query = wp_parse_url( $uri, PHP_URL_QUERY );
			$uri          = ( is_string( $parsed_path ) && '' !== $parsed_path ? $parsed_path : '/' ) . ( is_string( $parsed_query ) && '' !== $parsed_query ? '?' . $parsed_query : '' );
		}
		return substr( $uri, 0, 2048 );
	}

	/**
	 * Request Host header, lowercased without port; falls back to home_url().
	 *
	 * @return string
	 */
	private static function request_host() {
		$host = CRAI_Settings::normalize_host( self::server_value( 'HTTP_HOST' ) );
		return '' !== $host ? $host : CRAI_Settings::site_host();
	}

	/**
	 * Client IP from REMOTE_ADDR. A proxy header is read only when the site
	 * owner names it in wp-config.php via CRAI_TRUST_PROXY_HEADER, for example
	 * define( 'CRAI_TRUST_PROXY_HEADER', 'CF-Connecting-IP' ).
	 *
	 * @return string Valid IP or empty string.
	 */
	private static function client_ip() {
		if ( defined( 'CRAI_TRUST_PROXY_HEADER' ) && is_string( CRAI_TRUST_PROXY_HEADER ) && '' !== CRAI_TRUST_PROXY_HEADER ) {
			$name = strtoupper( str_replace( '-', '_', CRAI_TRUST_PROXY_HEADER ) );
			if ( 0 !== strpos( $name, 'HTTP_' ) && 'REMOTE_ADDR' !== $name ) {
				$name = 'HTTP_' . $name;
			}
			if ( preg_match( '/^[A-Z0-9_]{1,64}$/', $name ) ) {
				$value = self::server_value( $name );
				if ( '' !== $value ) {
					$first = trim( explode( ',', $value )[0] );
					$ip    = filter_var( $first, FILTER_VALIDATE_IP );
					if ( false !== $ip ) {
						return $ip;
					}
				}
			}
		}

		$ip = filter_var( self::server_value( 'REMOTE_ADDR' ), FILTER_VALIDATE_IP );
		return false === $ip ? '' : $ip;
	}
}
