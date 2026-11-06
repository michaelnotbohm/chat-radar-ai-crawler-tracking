<?php
/**
 * Connect a zip downloaded from the dashboard.
 *
 * That zip contains crai-config.json with a single-use claim token, never a
 * key. Activating it exchanges the token for the site's ingest key. A copy
 * from the plugin directory has no such file, so this class does nothing and
 * no request is made until an administrator saves a key.
 *
 * @package ChatRadarAICrawlerTracking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Claim-token exchange.
 */
final class CRAI_Claim {

	const OPTION_STATE      = 'crai_claim_state';
	const BACKOFF_TRANSIENT = 'crai_claim_backoff';

	const ENDPOINT = '/api/crawler-tracking/plugin/claim';

	const STATUS_RETRY      = 'retry';
	const STATUS_WRONG_HOST = 'host_not_covered';
	const STATUS_GONE       = 'gone';
	const STATUS_CONNECTED  = 'connected';

	/**
	 * Activation entry point. Never throws and never prints, so a failure
	 * cannot break activation.
	 *
	 * @return void
	 */
	public static function on_activation() {
		try {
			self::attempt();
		} catch ( \Throwable $e ) {
			return;
		}
	}

	/**
	 * Admin housekeeping (admin_init): removes a leftover file once a key is
	 * saved, and retries after a network failure when the backoff has passed.
	 * Only a failed attempt is retried here: a claim is never started from
	 * a page load.
	 *
	 * @return void
	 */
	public static function admin_tick() {
		global $pagenow;

		if ( wp_doing_ajax() || 'admin-post.php' === $pagenow || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		try {
			if ( CRAI_Settings::has_key() ) {
				CRAI_Settings::consume_config();
				return;
			}

			$state = self::state();
			if ( self::STATUS_RETRY === $state['status'] && ! get_transient( self::BACKOFF_TRANSIENT ) ) {
				self::attempt();
			}
		} catch ( \Throwable $e ) {
			return;
		}
	}

	/**
	 * Run one claim, if there is one to run.
	 *
	 * @return void
	 */
	public static function attempt() {
		if ( CRAI_Settings::has_key() ) {
			CRAI_Settings::consume_config();
			return;
		}

		$config = CRAI_Settings::get_config();
		if ( ! $config ) {
			return;
		}

		$base = self::claim_base( $config );
		if ( '' === $base ) {
			return;
		}

		$state    = self::state();
		$attempts = $state['attempts'] + 1;

		// Set before the call, so a parallel admin request cannot send it too.
		set_transient( self::BACKOFF_TRANSIENT, 1, self::backoff_seconds( $attempts ) );

		$response = wp_remote_post(
			$base . self::ENDPOINT,
			array(
				'blocking'            => true,
				'timeout'             => 5,
				'redirection'         => 0,
				'limit_response_size' => 16384,
				'headers'             => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				),
				'user-agent'          => CRAI_API::user_agent(),
				'body'                => wp_json_encode(
					array(
						'claim_token' => $config['claim_token'],
						'host'        => CRAI_Settings::site_host(),
					)
				),
				'data_format'         => 'body',
			)
		);

		if ( is_wp_error( $response ) ) {
			self::set_state( self::STATUS_RETRY, $attempts );
			return;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		$data = is_array( $data ) ? $data : array();

		if ( 200 === $code && ! empty( $data['ok'] ) && isset( $data['ingest_key'] ) && CRAI_Settings::is_valid_key( $data['ingest_key'] ) ) {
			self::connect( $data, $config );
			return;
		}

		if ( 403 === $code ) {
			delete_transient( self::BACKOFF_TRANSIENT );
			self::set_state( self::STATUS_WRONG_HOST, $attempts );
			return;
		}

		if ( 400 === $code || 410 === $code ) {
			delete_transient( self::BACKOFF_TRANSIENT );
			CRAI_Settings::consume_config();
			self::set_state( self::STATUS_GONE, $attempts );
			return;
		}

		// 5xx and anything else unexpected: keep the file and try again later.
		self::set_state( self::STATUS_RETRY, $attempts );
	}

	/**
	 * Base URL for the claim. The CRAI_API_BASE constant wins and may use http
	 * for local testing; otherwise the base comes from the config file (or the
	 * default) and must be https.
	 *
	 * @param array $config Validated config file.
	 * @return string Base URL, or an empty string when no safe base exists.
	 */
	private static function claim_base( $config ) {
		if ( defined( 'CRAI_API_BASE' ) ) {
			$constant = CRAI_Settings::normalize_base( (string) constant( 'CRAI_API_BASE' ), true );
			if ( '' !== $constant ) {
				return $constant;
			}
		}
		$base = '' !== $config['api_base'] ? $config['api_base'] : CRAI_Settings::DEFAULT_API_BASE;
		return CRAI_Settings::normalize_base( $base, false );
	}

	/**
	 * Store what a successful claim returned. Tracking starts here.
	 *
	 * @param array $data   Decoded response.
	 * @param array $config Validated config file.
	 * @return void
	 */
	private static function connect( $data, $config ) {
		if ( empty( $data['brand_name'] ) ) {
			$data['brand_name'] = $config['brand_name'];
		}

		CRAI_Settings::save_key( $data['ingest_key'] );
		CRAI_Settings::persist_config_endpoints();
		CRAI_Settings::remember_ingest_base( $data );
		CRAI_Settings::remember_brand( $data );
		CRAI_Settings::consume_config();

		delete_transient( CRAI_API::STATUS_TRANSIENT );
		delete_transient( self::BACKOFF_TRANSIENT );
		wp_schedule_single_event( time(), CRAI_Plugin::CRON_REFRESH_BOTS );

		self::set_state( self::STATUS_CONNECTED, 0 );
	}

	/**
	 * Seconds to wait before the next automatic attempt: 5 minutes, doubling
	 * per attempt, capped at 6 hours.
	 *
	 * @param int $attempts Attempts so far, including this one.
	 * @return int
	 */
	private static function backoff_seconds( $attempts ) {
		$doublings = min( 7, max( 0, $attempts - 1 ) );
		return min( 6 * HOUR_IN_SECONDS, ( 5 * MINUTE_IN_SECONDS ) << $doublings );
	}

	/**
	 * Current claim state.
	 *
	 * @return array{status:string,attempts:int}
	 */
	public static function state() {
		$state = get_option( self::OPTION_STATE, array() );
		return array(
			'status'   => ( is_array( $state ) && isset( $state['status'] ) && is_string( $state['status'] ) ) ? $state['status'] : '',
			'attempts' => ( is_array( $state ) && isset( $state['attempts'] ) ) ? (int) $state['attempts'] : 0,
		);
	}

	/**
	 * Save the claim state (autoload off).
	 *
	 * @param string $status   Status.
	 * @param int    $attempts Attempts so far.
	 * @return void
	 */
	private static function set_state( $status, $attempts ) {
		update_option(
			self::OPTION_STATE,
			array(
				'status'   => $status,
				'attempts' => (int) $attempts,
			),
			false
		);
	}

	/**
	 * Forget the claim state and backoff.
	 *
	 * @return void
	 */
	public static function clear_state() {
		delete_option( self::OPTION_STATE );
		delete_transient( self::BACKOFF_TRANSIENT );
	}
}
