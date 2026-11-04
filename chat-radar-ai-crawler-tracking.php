<?php
/**
 * Plugin Name:       Chat Radar — AI Crawler Tracking
 * Description:       See which AI crawlers and AI assistants (ChatGPT, Claude, Perplexity, Gemini and others) visit your site, reported in your Chat Radar dashboard. Requires a Chat Radar or Dental Mentions account.
 * Version:           1.0.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Chat Radar
 * Author URI:        https://chatradar.ai
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       chat-radar-ai-crawler-tracking
 * Domain Path:       /languages
 *
 * @package ChatRadarAICrawlerTracking
 */

/*
 * This file must stay parseable on old PHP versions so that an unsupported
 * environment gets an admin notice instead of a fatal error. Keep it free of
 * closures, short array syntax, namespaces, typed properties and other modern
 * syntax. Everything modern lives in includes/, loaded only after the check.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Already loaded (for example by mu-plugin/crai-loader.php).
if ( defined( 'CRAI_VERSION' ) ) {
	return;
}

define( 'CRAI_VERSION', '1.0.0' );
define( 'CRAI_MIN_PHP', '7.4' );
define( 'CRAI_MIN_WP', '5.8' );
define( 'CRAI_FILE', __FILE__ );
define( 'CRAI_DIR', plugin_dir_path( __FILE__ ) );
define( 'CRAI_URL', plugin_dir_url( __FILE__ ) );
define( 'CRAI_SLUG', 'chat-radar-ai-crawler-tracking' );

/**
 * Whether the running PHP and WordPress versions are supported.
 *
 * @return bool
 */
function crai_requirements_met() {
	global $wp_version;

	if ( version_compare( PHP_VERSION, CRAI_MIN_PHP, '<' ) ) {
		return false;
	}

	if ( isset( $wp_version ) && version_compare( $wp_version, CRAI_MIN_WP, '<' ) ) {
		return false;
	}

	return true;
}

/**
 * Admin notice shown when the environment is too old. The plugin stays inert.
 *
 * @return void
 */
function crai_requirements_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}

	echo '<div class="notice notice-error"><p>';
	echo esc_html(
		sprintf(
			/* translators: 1: minimum PHP version, 2: minimum WordPress version. */
			__( 'Chat Radar — AI Crawler Tracking needs PHP %1$s or newer and WordPress %2$s or newer. The plugin is installed but inactive until the site is upgraded.', 'chat-radar-ai-crawler-tracking' ),
			CRAI_MIN_PHP,
			CRAI_MIN_WP
		)
	);
	echo '</p></div>';
}

if ( ! crai_requirements_met() ) {
	add_action( 'admin_notices', 'crai_requirements_notice' );
	return;
}

require_once CRAI_DIR . 'includes/class-crai-plugin.php';

register_activation_hook( __FILE__, array( 'CRAI_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'CRAI_Plugin', 'deactivate' ) );

CRAI_Plugin::boot();
