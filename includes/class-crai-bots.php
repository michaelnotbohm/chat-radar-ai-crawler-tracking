<?php
/**
 * AI crawler user-agent list: shipped default, weekly refresh, matching.
 *
 * @package ChatRadarAICrawlerTracking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bot list.
 */
final class CRAI_Bots {

	const OPTION = 'crai_bots';

	const MAX_ENTRIES = 200;

	const NEEDLE_PATTERN = '/^[a-z0-9._-]{3,64}$/';

	/**
	 * Brand-neutral name recorded for the service's own test agent.
	 */
	const TEST_AGENT_NAME = 'CrawlerTracking-Verify';

	/**
	 * Maximum number of test needles accepted from bots.json.
	 */
	const MAX_TEST_NEEDLES = 10;

	/**
	 * Needles of the service's own test agent. Always matched, whatever the
	 * remote list says, so the dashboard's verification request is recorded.
	 * bots.json may add more via "test_needles".
	 *
	 * @return string[]
	 */
	public static function default_test_needles() {
		return array( 'crawlertracking-verify', 'chatradar-verify' );
	}

	/**
	 * Active test needles: the defaults plus any validated remote ones.
	 *
	 * @return string[]
	 */
	public static function test_needles() {
		$needles = self::default_test_needles();
		$stored  = get_option( self::OPTION, array() );
		if ( is_array( $stored ) && ! empty( $stored['test_needles'] ) && is_array( $stored['test_needles'] ) ) {
			foreach ( $stored['test_needles'] as $needle ) {
				if ( is_string( $needle ) && 1 === preg_match( self::NEEDLE_PATTERN, $needle ) && ! in_array( $needle, $needles, true ) ) {
					$needles[] = $needle;
				}
			}
		}
		return $needles;
	}

	/**
	 * Per-request cache.
	 *
	 * @var array|null
	 */
	private static $list = null;

	/**
	 * Shipped fallback list (needle, name, category). Order matters: the first
	 * matching needle wins, so specific tokens come before generic ones.
	 *
	 * @return array<int,array{needle:string,name:string,category:string}>
	 */
	public static function defaults() {
		$rows = array(
			array( 'chatgpt-user', 'ChatGPT-User', 'user_fetch' ),
			array( 'claude-user', 'Claude-User', 'user_fetch' ),
			array( 'perplexity-user', 'Perplexity-User', 'user_fetch' ),
			array( 'mistralai-user', 'MistralAI-User', 'user_fetch' ),
			array( 'oai-searchbot', 'OAI-SearchBot', 'search' ),
			array( 'claude-searchbot', 'Claude-SearchBot', 'search' ),
			array( 'perplexitybot', 'PerplexityBot', 'search' ),
			array( 'duckassistbot', 'DuckAssistBot', 'search' ),
			array( 'amazonbot', 'Amazonbot', 'search' ),
			array( 'google-extended', 'Google-Extended', 'training' ),
			array( 'applebot-extended', 'Applebot-Extended', 'training' ),
			array( 'claudebot', 'ClaudeBot', 'training' ),
			array( 'gptbot', 'GPTBot', 'training' ),
			array( 'ccbot', 'CCBot', 'training' ),
			array( 'meta-externalagent', 'Meta-ExternalAgent', 'training' ),
			array( 'bytespider', 'Bytespider', 'training' ),
			array( 'applebot', 'Applebot', 'search' ),
			array( 'googlebot', 'Googlebot', 'search' ),
			array( 'bingbot', 'Bingbot', 'search' ),
		);

		$list = array();
		foreach ( $rows as $row ) {
			$list[] = array(
				'needle'   => $row[0],
				'name'     => $row[1],
				'category' => $row[2],
			);
		}
		return $list;
	}

	/**
	 * Active list: the last validated remote list, or the shipped default.
	 *
	 * @return array<int,array{needle:string,name:string,category:string}>
	 */
	public static function get() {
		if ( null !== self::$list ) {
			return self::$list;
		}
		$stored = get_option( self::OPTION, array() );
		if ( is_array( $stored ) && ! empty( $stored['bots'] ) && is_array( $stored['bots'] ) ) {
			self::$list = $stored['bots'];
		} else {
			self::$list = self::defaults();
		}
		return self::$list;
	}

	/**
	 * Version label of the active list.
	 *
	 * @return string
	 */
	public static function version() {
		$stored = get_option( self::OPTION, array() );
		if ( is_array( $stored ) && ! empty( $stored['version'] ) && is_string( $stored['version'] ) ) {
			return $stored['version'];
		}
		return 'default-' . CRAI_VERSION;
	}

	/**
	 * Find the bot entry matching a user agent.
	 *
	 * Rule: lowercase the user agent; it matches when it contains any needle.
	 *
	 * @param string $user_agent Raw user agent.
	 * @return array{needle:string,name:string,category:string}|null
	 */
	public static function match( $user_agent ) {
		if ( ! is_string( $user_agent ) || '' === $user_agent ) {
			return null;
		}
		$ua = strtolower( $user_agent );

		foreach ( self::test_needles() as $needle ) {
			if ( false !== strpos( $ua, $needle ) ) {
				return array(
					'needle'   => $needle,
					'name'     => self::TEST_AGENT_NAME,
					'category' => 'test',
				);
			}
		}

		foreach ( self::get() as $bot ) {
			if ( isset( $bot['needle'] ) && false !== strpos( $ua, $bot['needle'] ) ) {
				return $bot;
			}
		}
		return null;
	}

	/**
	 * Validate a decoded bots.json payload and return the normalized list.
	 *
	 * @param mixed $data Decoded JSON.
	 * @return array|false Normalized { version, bots } or false when invalid.
	 */
	public static function validate( $data ) {
		if ( ! is_array( $data ) || ! isset( $data['bots'] ) || ! is_array( $data['bots'] ) ) {
			return false;
		}
		$count = count( $data['bots'] );
		if ( $count < 1 || $count > self::MAX_ENTRIES ) {
			return false;
		}

		$bots = array();
		foreach ( $data['bots'] as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['needle'] ) || ! is_string( $entry['needle'] ) ) {
				return false;
			}
			if ( 1 !== preg_match( self::NEEDLE_PATTERN, $entry['needle'] ) ) {
				return false;
			}

			$name = '';
			if ( isset( $entry['name'] ) && is_string( $entry['name'] ) ) {
				$name = $entry['name'];
			} elseif ( isset( $entry['ua_token'] ) && is_string( $entry['ua_token'] ) ) {
				$name = $entry['ua_token'];
			}
			$name = substr( sanitize_text_field( $name ), 0, 64 );
			if ( '' === $name ) {
				$name = $entry['needle'];
			}

			$category = '';
			if ( isset( $entry['category'] ) && is_string( $entry['category'] ) ) {
				$category = substr( sanitize_key( $entry['category'] ), 0, 32 );
			}

			$bots[] = array(
				'needle'   => $entry['needle'],
				'name'     => $name,
				'category' => $category,
			);
		}

		$version = '';
		if ( isset( $data['version'] ) && is_string( $data['version'] ) ) {
			$version = substr( sanitize_text_field( $data['version'] ), 0, 40 );
		}

		// Optional "test_needles": invalid entries are dropped individually;
		// the built-in test needles are matched regardless.
		$test_needles = array();
		if ( isset( $data['test_needles'] ) && is_array( $data['test_needles'] ) ) {
			foreach ( $data['test_needles'] as $needle ) {
				if ( count( $test_needles ) >= self::MAX_TEST_NEEDLES ) {
					break;
				}
				if ( is_string( $needle ) && 1 === preg_match( self::NEEDLE_PATTERN, $needle ) && ! in_array( $needle, $test_needles, true ) ) {
					$test_needles[] = $needle;
				}
			}
		}

		return array(
			'version'      => $version,
			'bots'         => $bots,
			'test_needles' => $test_needles,
		);
	}

	/**
	 * WP-Cron callback (weekly): fetch GET {ingest}/bots.json and replace the
	 * stored list when the payload validates. Does nothing until a key is
	 * saved, so no request is made before the admin opts in.
	 *
	 * @return bool Whether the stored list was replaced.
	 */
	public static function refresh() {
		if ( ! CRAI_Settings::has_key() ) {
			return false;
		}

		$response = wp_remote_get(
			CRAI_Settings::ingest_base() . '/bots.json',
			array(
				'timeout'             => 10,
				'redirection'         => 2,
				'limit_response_size' => 65536,
				'headers'             => array( 'Accept' => 'application/json' ),
				'user-agent'          => CRAI_API::user_agent(),
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}

		$valid = self::validate( json_decode( wp_remote_retrieve_body( $response ), true ) );
		if ( false === $valid ) {
			return false;
		}

		$valid['fetched_at'] = time();
		update_option( self::OPTION, $valid, false );
		self::$list = null;
		return true;
	}
}
