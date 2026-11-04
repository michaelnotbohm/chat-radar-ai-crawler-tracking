<?php
/**
 * Local table of matched crawler hits ({prefix}crai_visits), so the admin can
 * see tracking working before the dashboard updates.
 *
 * @package ChatRadarAICrawlerTracking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Local visits table.
 *
 * Direct queries are required: this is the plugin's own table, there is no
 * core API for it. Every query with variable input goes through
 * $wpdb->prepare(). Reads are admin-only and must be fresh, so they are not
 * cached.
 */
final class CRAI_Visits {

	const DB_VERSION     = '1';
	const MAX_ROWS       = 500;
	const RETENTION_DAYS = 30;

	/**
	 * Fully prefixed table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'crai_visits';
	}

	/**
	 * Create or upgrade the table with dbDelta.
	 *
	 * @return void
	 */
	public static function install() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  visited_at datetime NOT NULL,
  bot_name varchar(64) NOT NULL DEFAULT '',
  path varchar(2048) NOT NULL DEFAULT '',
  status smallint(5) unsigned NOT NULL DEFAULT 0,
  sent tinyint(1) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY visited_at (visited_at)
) {$charset};";

		dbDelta( $sql );
		update_option( 'crai_db_version', self::DB_VERSION, false );
	}

	/**
	 * Record one matched hit.
	 *
	 * @param string $bot_name Bot display name.
	 * @param string $path     Request path (with query string).
	 * @param int    $status   HTTP status code.
	 * @param bool   $sent     Whether the event was handed to the HTTP API.
	 * @return void
	 */
	public static function insert( $bot_name, $path, $status, $sent ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin-owned table, no core API.
		$ok = $wpdb->insert(
			self::table(),
			array(
				'visited_at' => gmdate( 'Y-m-d H:i:s' ),
				'bot_name'   => substr( (string) $bot_name, 0, 64 ),
				'path'       => substr( (string) $path, 0, 2048 ),
				'status'     => max( 0, min( 999, (int) $status ) ),
				'sent'       => $sent ? 1 : 0,
			),
			array( '%s', '%s', '%s', '%d', '%d' )
		);

		// Keep the table bounded between daily prunes on busy sites.
		if ( $ok && 0 === ( (int) $wpdb->insert_id % 50 ) ) {
			self::trim_to_cap();
		}
	}

	/**
	 * Most recent hits.
	 *
	 * @param int $limit Number of rows.
	 * @return array<int,array<string,string>>
	 */
	public static function recent( $limit = 10 ) {
		global $wpdb;

		$limit = max( 1, min( 100, (int) $limit ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table; admin view must be fresh.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, visited_at, bot_name, path, status, sent FROM {$wpdb->prefix}crai_visits ORDER BY id DESC LIMIT %d",
				$limit
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Daily cron: drop rows older than the retention window, then rows over
	 * the cap.
	 *
	 * @return void
	 */
	public static function prune() {
		global $wpdb;

		$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::RETENTION_DAYS * DAY_IN_SECONDS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->prefix}crai_visits WHERE visited_at < %s",
				$cutoff
			)
		);

		self::trim_to_cap();
	}

	/**
	 * Delete everything beyond the newest MAX_ROWS rows.
	 *
	 * @return void
	 */
	public static function trim_to_cap() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table.
		$threshold = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}crai_visits ORDER BY id DESC LIMIT 1 OFFSET %d",
				self::MAX_ROWS - 1
			)
		);

		if ( null === $threshold ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->prefix}crai_visits WHERE id < %d",
				(int) $threshold
			)
		);
	}
}
