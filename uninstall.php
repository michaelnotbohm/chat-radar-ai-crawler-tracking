<?php
/**
 * Uninstall: remove every option, transient, cron event and the local table.
 * Runs only when the plugin is deleted from the Plugins screen.
 *
 * @package ChatRadarAICrawlerTracking
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Remove the plugin's data for the current site.
 *
 * @return void
 */
function crai_uninstall_site() {
	global $wpdb;

	foreach ( array( 'crai_ingest_key', 'crai_bots', 'crai_brand', 'crai_endpoints', 'crai_db_version', 'crai_claim_state' ) as $crai_option ) {
		delete_option( $crai_option );
	}

	delete_transient( 'crai_status' );
	delete_transient( 'crai_claim_backoff' );

	// One-shot admin notices are stored per user as crai_notice_{user_id}.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cleanup of short-lived plugin transients; no API lists transients by prefix.
	$crai_notice_options = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
			$wpdb->esc_like( '_transient_crai_notice_' ) . '%'
		)
	);
	foreach ( (array) $crai_notice_options as $crai_option_name ) {
		delete_transient( substr( $crai_option_name, strlen( '_transient_' ) ) );
	}

	wp_clear_scheduled_hook( 'crai_refresh_bots' );
	wp_clear_scheduled_hook( 'crai_prune_visits' );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Dropping the plugin's own table on uninstall.
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}crai_visits" );
}

if ( is_multisite() ) {
	$crai_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $crai_site_ids as $crai_site_id ) {
		switch_to_blog( $crai_site_id );
		crai_uninstall_site();
		restore_current_blog();
	}
} else {
	crai_uninstall_site();
}

// The in-app download may include crai-config.json, which holds a claim
// token. Remove it explicitly in case the plugin folder is not fully deleted.
$crai_config_file = plugin_dir_path( __FILE__ ) . 'crai-config.json';
if ( file_exists( $crai_config_file ) ) {
	wp_delete_file( $crai_config_file );
}
