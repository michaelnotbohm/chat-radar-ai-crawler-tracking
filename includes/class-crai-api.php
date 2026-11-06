<?php
/**
 * Remote calls to the Chat Radar service. These are the only network
 * requests the plugin makes, and none happen before a key is saved:
 *
 * - POST {ingest}/plugin   one event per matched AI-crawler request
 * - GET  {ingest}/bots.json weekly bot list refresh (see CRAI_Bots::refresh)
 * - GET  {app}/api/crawler-tracking/plugin/status  connection status
 *
 * @package ChatRadarAICrawlerTracking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Service client.
 */
final class CRAI_API {

	const STATUS_TRANSIENT = 'crai_status';
	const STATUS_TTL       = 300;

	const TEST_USER_AGENT = 'CrawlerTracking-Verify/1.0 (+plugin test)';

	/**
	 * Documentation address (RFC 5737 TEST-NET-1) used as the client IP of the
	 * synthetic test event, so no real visitor or admin IP is sent.
	 */
	const TEST_IP = '192.0.2.1';

	/**
	 * User agent for outgoing requests. Deliberately omits the site URL that
	 * the WordPress default user agent would include.
	 *
	 * @return string
	 */
	public static function user_agent() {
		return 'ChatRadarAICrawlerTracking/' . CRAI_VERSION;
	}

	/**
	 * Build the event body.
	 *
	 * @param string $host   Hostname.
	 * @param string $path   Path with query string.
	 * @param string $ua     Full user agent.
	 * @param string $ip     Client IP.
	 * @param int    $status Response status.
	 * @param bool   $test   Whether this is the synthetic test event.
	 * @return array
	 */
	public static function event_body( $host, $path, $ua, $ip, $status, $test = false ) {
		$body = array(
			'host'   => (string) $host,
			'path'   => (string) $path,
			'ua'     => (string) $ua,
			'ip'     => (string) $ip,
			'ts'     => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'status' => (int) $status,
		);
		if ( $test ) {
			$body['test'] = true;
		}
		return $body;
	}

	/**
	 * Send one matched hit. Fire-and-forget: non-blocking, 2 s timeout, all
	 * errors swallowed.
	 *
	 * @param array  $body Event body.
	 * @param string $key  Ingest key.
	 * @return bool Whether the request was handed to the HTTP API without error.
	 */
	public static function send_event( $body, $key ) {
		$response = wp_remote_post(
			CRAI_Settings::ingest_base() . '/plugin',
			array(
				'blocking'    => false,
				'timeout'     => 2,
				'redirection' => 0,
				'headers'     => array(
					'X-ChatRadar-Key' => $key,
					'Content-Type'    => 'application/json',
				),
				'user-agent'  => self::user_agent(),
				'body'        => wp_json_encode( $body ),
				'data_format' => 'body',
			)
		);
		return ! is_wp_error( $response );
	}

	/**
	 * Send the synthetic test event (blocking, 5 s) and describe the result.
	 *
	 * @return array{ok:bool,code:int,message:string}
	 */
	public static function send_test_event() {
		$key = CRAI_Settings::get_key();
		if ( '' === $key ) {
			return array(
				'ok'      => false,
				'code'    => 0,
				'message' => __( 'Save your ingest key first.', 'chat-radar-ai-crawler-tracking' ),
			);
		}

		$host = CRAI_Settings::site_host();
		$body = self::event_body( $host, '/', self::TEST_USER_AGENT, self::TEST_IP, 200, true );

		$response = wp_remote_post(
			CRAI_Settings::ingest_base() . '/plugin',
			array(
				'blocking'            => true,
				'timeout'             => 5,
				'redirection'         => 0,
				'limit_response_size' => 16384,
				'headers'             => array(
					'X-ChatRadar-Key' => $key,
					'Content-Type'    => 'application/json',
				),
				'user-agent'          => self::user_agent(),
				'body'                => wp_json_encode( $body ),
				'data_format'         => 'body',
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'ok'      => false,
				'code'    => 0,
				'message' => __( 'Could not reach the tracking service. Check that your server can make outgoing HTTPS requests, then try again.', 'chat-radar-ai-crawler-tracking' ),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		switch ( $code ) {
			case 200:
				$message = __( 'Test event received. Your dashboard will show the connection as verified shortly.', 'chat-radar-ai-crawler-tracking' );
				break;
			case 202:
				$message = __( 'The service accepted the request but did not record it as a crawler visit. Please contact support.', 'chat-radar-ai-crawler-tracking' );
				break;
			case 401:
				$message = __( 'The ingest key was rejected. Copy the key again from your dashboard and save it.', 'chat-radar-ai-crawler-tracking' );
				break;
			case 403:
				$message = sprintf(
					/* translators: %s: site hostname. */
					__( 'This key is not set up for %s. Add this hostname in your dashboard, or use the key issued for it.', 'chat-radar-ai-crawler-tracking' ),
					$host
				);
				break;
			default:
				$message = sprintf(
					/* translators: %d: HTTP status code. */
					__( 'The tracking service returned an unexpected response (HTTP %d). Please try again later.', 'chat-radar-ai-crawler-tracking' ),
					$code
				);
		}

		return array(
			'ok'      => 200 === $code,
			'code'    => $code,
			'message' => $message,
		);
	}

	/**
	 * Connection status from the app, cached for five minutes.
	 *
	 * Returned array always has 'state', one of: not_connected, pending,
	 * verified, error, disabled, invalid_key, host_not_covered, unreachable.
	 *
	 * @param bool $force Skip the cache.
	 * @return array
	 */
	public static function get_status( $force = false ) {
		$key = CRAI_Settings::get_key();
		if ( '' === $key ) {
			return array( 'state' => 'not_connected' );
		}

		if ( ! $force ) {
			$cached = get_transient( self::STATUS_TRANSIENT );
			if ( is_array( $cached ) && isset( $cached['state'] ) ) {
				return $cached;
			}
		}

		$status = self::fetch_status( $key );
		set_transient( self::STATUS_TRANSIENT, $status, self::STATUS_TTL );
		return $status;
	}

	/**
	 * Perform GET {app}/api/crawler-tracking/plugin/status.
	 *
	 * @param string $key Ingest key.
	 * @return array
	 */
	private static function fetch_status( $key ) {
		$url = add_query_arg(
			'host',
			rawurlencode( CRAI_Settings::site_host() ),
			CRAI_Settings::api_base() . '/api/crawler-tracking/plugin/status'
		);

		$response = wp_remote_get(
			$url,
			array(
				'timeout'             => 5,
				'redirection'         => 0,
				'limit_response_size' => 16384,
				'headers'             => array(
					'X-ChatRadar-Key' => $key,
					'Accept'          => 'application/json',
				),
				'user-agent'          => self::user_agent(),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array( 'state' => 'unreachable' );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			$data = array();
		}

		if ( 401 === $code ) {
			return array( 'state' => 'invalid_key' );
		}
		if ( 403 === $code ) {
			return array( 'state' => 'host_not_covered' );
		}
		if ( 200 !== $code || empty( $data['ok'] ) ) {
			return array( 'state' => 'unreachable' );
		}

		CRAI_Settings::remember_brand( $data );
		CRAI_Settings::remember_ingest_base( $data );

		$state = isset( $data['status'] ) && is_string( $data['status'] ) ? $data['status'] : '';
		if ( ! in_array( $state, array( 'pending', 'verified', 'error', 'disabled' ), true ) ) {
			$state = 'pending';
		}

		return array(
			'state'         => $state,
			'last_test_at'  => self::iso_or_empty( $data, 'last_test_at' ),
			'last_visit_at' => self::iso_or_empty( $data, 'last_visit_at' ),
			'checked_at'    => time(),
		);
	}

	/**
	 * Return a sanitized timestamp field or an empty string.
	 *
	 * @param array  $data  Response data.
	 * @param string $field Field name.
	 * @return string
	 */
	private static function iso_or_empty( $data, $field ) {
		if ( empty( $data[ $field ] ) || ! is_string( $data[ $field ] ) ) {
			return '';
		}
		$time = strtotime( $data[ $field ] );
		return false === $time ? '' : gmdate( 'Y-m-d H:i:s', $time );
	}
}
