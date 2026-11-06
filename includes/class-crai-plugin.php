<?php
/**
 * Bootstrap: wires hooks, activation, deactivation and cron.
 *
 * @package ChatRadarAICrawlerTracking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once CRAI_DIR . 'includes/class-crai-settings.php';
require_once CRAI_DIR . 'includes/class-crai-bots.php';
require_once CRAI_DIR . 'includes/class-crai-visits.php';
require_once CRAI_DIR . 'includes/class-crai-api.php';
require_once CRAI_DIR . 'includes/class-crai-claim.php';
require_once CRAI_DIR . 'includes/class-crai-tracker.php';

/**
 * Plugin bootstrap.
 */
final class CRAI_Plugin {

	const CRON_REFRESH_BOTS = 'crai_refresh_bots';
	const CRON_PRUNE        = 'crai_prune_visits';

	/**
	 * Guard against double boot.
	 *
	 * @var bool
	 */
	private static $booted = false;

	/**
	 * Register every hook. Called once from the main plugin file.
	 *
	 * @return void
	 */
	public static function boot() {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		// Front-end tracking. The mu-plugin loader defines CRAI_EARLY to
		// evaluate the request as soon as all must-use plugins are loaded.
		if ( defined( 'CRAI_EARLY' ) && CRAI_EARLY && ! did_action( 'muplugins_loaded' ) ) {
			add_action( 'muplugins_loaded', array( 'CRAI_Tracker', 'maybe_track' ), 1 );
		} else {
			add_action( 'init', array( 'CRAI_Tracker', 'maybe_track' ), 1 );
		}

		add_action( 'init', array( __CLASS__, 'load_textdomain' ) );

		add_action( self::CRON_REFRESH_BOTS, array( 'CRAI_Bots', 'refresh' ) );
		add_action( self::CRON_PRUNE, array( 'CRAI_Visits', 'prune' ) );

		if ( is_admin() ) {
			require_once CRAI_DIR . 'includes/class-crai-admin.php';
			CRAI_Admin::register();
			add_action( 'admin_init', array( __CLASS__, 'maybe_upgrade' ) );
			add_action( 'admin_init', array( 'CRAI_Claim', 'admin_tick' ) );
		}
	}

	/**
	 * Load bundled translations. WordPress.org language packs take priority
	 * when present; the bundled languages/ folder covers the in-app zip.
	 *
	 * @return void
	 */
	public static function load_textdomain() {
		// phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- The same build ships outside WordPress.org (in-app zip), where language packs are not delivered automatically.
		load_plugin_textdomain( 'chat-radar-ai-crawler-tracking', false, dirname( plugin_basename( CRAI_FILE ) ) . '/languages' );
	}

	/**
	 * Activation: create the local table and schedule cron events. A plugin
	 * directory install transmits nothing here. A zip downloaded from the
	 * dashboard contains a claim token, and activating it is the opt-in: the
	 * token is exchanged for the site's key (see CRAI_Claim).
	 *
	 * @return void
	 */
	public static function activate() {
		CRAI_Visits::install();
		self::schedule_events();
		CRAI_Claim::on_activation();
	}

	/**
	 * Deactivation: stop cron events. Settings and the local table are kept
	 * until the plugin is deleted (see uninstall.php).
	 *
	 * @return void
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON_REFRESH_BOTS );
		wp_clear_scheduled_hook( self::CRON_PRUNE );
		CRAI_Claim::clear_state();
	}

	/**
	 * Schedule recurring events if they are missing.
	 *
	 * @return void
	 */
	public static function schedule_events() {
		if ( ! wp_next_scheduled( self::CRON_REFRESH_BOTS ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'weekly', self::CRON_REFRESH_BOTS );
		}
		if ( ! wp_next_scheduled( self::CRON_PRUNE ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::CRON_PRUNE );
		}
	}

	/**
	 * Admin-side self-healing: create or upgrade the table and restore cron
	 * events when activation hooks did not run (bulk updates, file copies).
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		if ( get_option( 'crai_db_version' ) !== CRAI_Visits::DB_VERSION ) {
			CRAI_Visits::install();
		}
		self::schedule_events();
	}
}
