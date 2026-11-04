<?php
/**
 * Plugin Name: Chat Radar — AI Crawler Tracking (early loader)
 * Description: Optional must-use loader. Loads the Chat Radar — AI Crawler Tracking plugin before regular plugins so crawler visits are recorded even when another plugin ends the request early. Does nothing if the main plugin is missing or inactive.
 * Version:     1.0.0
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: chat-radar-ai-crawler-tracking
 *
 * Installation: copy this file into wp-content/mu-plugins/ (create the folder
 * if needed). Delete it to undo. Keep the main plugin installed and active;
 * this loader never runs tracking on its own.
 *
 * @package ChatRadarAICrawlerTracking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Load the main plugin early when it is installed and active.
 *
 * @return void
 */
function crai_mu_loader() {
	if ( defined( 'CRAI_VERSION' ) || ! defined( 'WP_PLUGIN_DIR' ) ) {
		return;
	}

	$basename = 'chat-radar-ai-crawler-tracking/chat-radar-ai-crawler-tracking.php';
	$file     = WP_PLUGIN_DIR . '/' . $basename;

	if ( ! is_readable( $file ) ) {
		return;
	}

	$active = in_array( $basename, (array) get_option( 'active_plugins', array() ), true );
	if ( ! $active && is_multisite() ) {
		$network = (array) get_site_option( 'active_sitewide_plugins', array() );
		$active  = isset( $network[ $basename ] );
	}
	if ( ! $active ) {
		return;
	}

	if ( ! defined( 'CRAI_EARLY' ) ) {
		define( 'CRAI_EARLY', true );
	}

	// WordPress loads active plugins with include_once using the same path,
	// so the main file is not loaded twice.
	include_once $file;
}

crai_mu_loader();
