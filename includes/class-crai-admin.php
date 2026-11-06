<?php
/**
 * Settings → AI Crawler Tracking page, form handlers and the test-event AJAX
 * action.
 *
 * @package ChatRadarAICrawlerTracking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin screen.
 */
final class CRAI_Admin {

	const PAGE       = 'chat-radar-ai-crawler-tracking';
	const CAPABILITY = 'manage_options';

	const ACTION_SAVE    = 'crai_save_settings';
	const ACTION_REMOVE  = 'crai_remove_key';
	const ACTION_REFRESH = 'crai_refresh_status';
	const ACTION_TEST    = 'crai_send_test';
	const ACTION_CLAIM   = 'crai_claim_retry';

	const NOTICE_TRANSIENT_PREFIX = 'crai_notice_';

	/**
	 * Hook suffix of the settings page.
	 *
	 * @var string
	 */
	private static $hook_suffix = '';

	/**
	 * Register admin hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'add_page' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'admin_post_' . self::ACTION_SAVE, array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_' . self::ACTION_REMOVE, array( __CLASS__, 'handle_remove' ) );
		add_action( 'admin_post_' . self::ACTION_REFRESH, array( __CLASS__, 'handle_refresh' ) );
		add_action( 'admin_post_' . self::ACTION_CLAIM, array( __CLASS__, 'handle_claim_retry' ) );
		add_action( 'admin_notices', array( __CLASS__, 'claim_notice' ) );
		add_action( 'wp_ajax_' . self::ACTION_TEST, array( __CLASS__, 'ajax_send_test' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( CRAI_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Settings page URL.
	 *
	 * @return string
	 */
	public static function page_url() {
		return admin_url( 'options-general.php?page=' . self::PAGE );
	}

	/**
	 * Add the page under Settings.
	 *
	 * @return void
	 */
	public static function add_page() {
		$hook = add_options_page(
			__( 'AI Crawler Tracking', 'chat-radar-ai-crawler-tracking' ),
			__( 'AI Crawler Tracking', 'chat-radar-ai-crawler-tracking' ),
			self::CAPABILITY,
			self::PAGE,
			array( __CLASS__, 'render' )
		);
		self::$hook_suffix = is_string( $hook ) ? $hook : '';
	}

	/**
	 * "Settings" link on the Plugins screen.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public static function action_links( $links ) {
		$settings = sprintf(
			'<a href="%s">%s</a>',
			esc_url( self::page_url() ),
			esc_html__( 'Settings', 'chat-radar-ai-crawler-tracking' )
		);
		array_unshift( $links, $settings );
		return $links;
	}

	/**
	 * Enqueue assets on this plugin's page only.
	 *
	 * @param string $hook_suffix Current admin page.
	 * @return void
	 */
	public static function enqueue( $hook_suffix ) {
		if ( '' === self::$hook_suffix || $hook_suffix !== self::$hook_suffix ) {
			return;
		}

		wp_enqueue_style( 'crai-admin', CRAI_URL . 'admin/css/crai-admin.css', array(), CRAI_VERSION );
		wp_enqueue_script( 'crai-admin', CRAI_URL . 'admin/js/crai-admin.js', array(), CRAI_VERSION, true );
		wp_localize_script(
			'crai-admin',
			'craiAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'action'  => self::ACTION_TEST,
				'nonce'   => wp_create_nonce( self::ACTION_TEST ),
				'i18n'    => array(
					'sending' => __( 'Sending test event…', 'chat-radar-ai-crawler-tracking' ),
					'failed'  => __( 'The test could not be completed. Reload the page and try again.', 'chat-radar-ai-crawler-tracking' ),
					'empty'   => __( 'No crawler visits recorded yet.', 'chat-radar-ai-crawler-tracking' ),
					'yes'     => __( 'Yes', 'chat-radar-ai-crawler-tracking' ),
					'no'      => __( 'No', 'chat-radar-ai-crawler-tracking' ),
				),
			)
		);
	}

	/**
	 * Store a one-shot notice for the current user and redirect back.
	 *
	 * @param string $type    success|error|warning|info.
	 * @param string $message Message (plain text).
	 * @return void
	 */
	private static function redirect_with_notice( $type, $message ) {
		set_transient(
			self::NOTICE_TRANSIENT_PREFIX . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			MINUTE_IN_SECONDS
		);
		wp_safe_redirect( self::page_url() );
		exit;
	}

	/**
	 * Common capability + nonce check for form handlers.
	 *
	 * @param string $action Nonce action.
	 * @return void
	 */
	private static function verify_request( $action ) {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to change these settings.', 'chat-radar-ai-crawler-tracking' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * Save the ingest key. This is the opt-in: tracking starts only here.
	 *
	 * @return void
	 */
	public static function handle_save() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to change these settings.', 'chat-radar-ai-crawler-tracking' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION_SAVE );

		$key = isset( $_POST['crai_ingest_key'] ) ? sanitize_text_field( wp_unslash( $_POST['crai_ingest_key'] ) ) : '';
		$key = trim( $key );

		if ( '' === $key ) {
			if ( CRAI_Settings::has_key() ) {
				delete_transient( CRAI_API::STATUS_TRANSIENT );
				CRAI_API::get_status( true );
				self::redirect_with_notice( 'success', __( 'Settings saved. Your existing key was kept.', 'chat-radar-ai-crawler-tracking' ) );
			}
			self::redirect_with_notice( 'error', __( 'Enter the ingest key from your dashboard.', 'chat-radar-ai-crawler-tracking' ) );
		}

		if ( ! CRAI_Settings::is_valid_key( $key ) ) {
			self::redirect_with_notice( 'error', __( 'That does not look like an ingest key. Keys start with "crt_" followed by 43 letters, numbers, dashes or underscores.', 'chat-radar-ai-crawler-tracking' ) );
		}

		CRAI_Settings::save_key( $key );
		CRAI_Settings::persist_config_endpoints();
		CRAI_Settings::consume_config();
		CRAI_Claim::clear_state();

		// Make sure the local table and cron events exist, then fetch the
		// current bot list once and refresh the status.
		if ( get_option( 'crai_db_version' ) !== CRAI_Visits::DB_VERSION ) {
			CRAI_Visits::install();
		}
		CRAI_Plugin::schedule_events();
		wp_schedule_single_event( time(), CRAI_Plugin::CRON_REFRESH_BOTS );
		delete_transient( CRAI_API::STATUS_TRANSIENT );
		$status = CRAI_API::get_status( true );

		if ( 'invalid_key' === $status['state'] ) {
			self::redirect_with_notice( 'warning', __( 'Key saved, but the service did not recognise it. Check that you copied the whole key.', 'chat-radar-ai-crawler-tracking' ) );
		}
		if ( 'host_not_covered' === $status['state'] ) {
			self::redirect_with_notice( 'warning', __( 'Key saved, but it is not set up for this site\'s hostname. Check the hostname in your dashboard.', 'chat-radar-ai-crawler-tracking' ) );
		}

		self::redirect_with_notice( 'success', __( 'Key saved. Tracking is on. Use "Send test event" to confirm the connection.', 'chat-radar-ai-crawler-tracking' ) );
	}

	/**
	 * Remove the key: stops all tracking and remote calls.
	 *
	 * @return void
	 */
	public static function handle_remove() {
		self::verify_request( self::ACTION_REMOVE );
		CRAI_Settings::forget_key();
		self::redirect_with_notice( 'success', __( 'Key removed. Tracking is off and nothing more will be sent.', 'chat-radar-ai-crawler-tracking' ) );
	}

	/**
	 * Re-check the status now.
	 *
	 * @return void
	 */
	public static function handle_refresh() {
		self::verify_request( self::ACTION_REFRESH );
		CRAI_API::get_status( true );
		self::redirect_with_notice( 'info', __( 'Status refreshed.', 'chat-radar-ai-crawler-tracking' ) );
	}

	/**
	 * Retry a failed claim now, or connect a dashboard zip whose activation
	 * step did not run. Explicit admin action, so the backoff does not apply.
	 *
	 * @return void
	 */
	public static function handle_claim_retry() {
		self::verify_request( self::ACTION_CLAIM );
		CRAI_Claim::attempt();
		wp_safe_redirect( self::page_url() );
		exit;
	}

	/**
	 * Claim result notice, on the Plugins screen and this plugin's page only.
	 * Connected and "used or expired" show once. The other two last while
	 * crai-config.json is present.
	 *
	 * @return void
	 */
	public static function claim_notice() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, array( 'plugins', 'plugins-network', self::$hook_suffix ), true ) ) {
			return;
		}

		$state  = CRAI_Claim::state();
		$status = $state['status'];
		$config = CRAI_Settings::get_config();
		$brand  = CRAI_Settings::brand();
		$button = '';
		$type   = 'warning';

		switch ( $status ) {
			case CRAI_Claim::STATUS_CONNECTED:
				$type    = 'success';
				$message = sprintf(
					/* translators: %s: brand name. */
					__( 'Connected to %s. AI crawler visits on this site are now tracked.', 'chat-radar-ai-crawler-tracking' ),
					$brand['name']
				);
				CRAI_Claim::clear_state();
				break;

			case CRAI_Claim::STATUS_GONE:
				$type    = 'error';
				$message = __( 'This download has already been used or has expired. Download a new zip from your dashboard, or paste an ingest key under Settings → AI Crawler Tracking.', 'chat-radar-ai-crawler-tracking' );
				CRAI_Claim::clear_state();
				break;

			case CRAI_Claim::STATUS_WRONG_HOST:
				if ( ! $config ) {
					CRAI_Claim::clear_state();
					return;
				}
				$type    = 'error';
				$message = '' !== $config['hostname']
					? sprintf(
						/* translators: 1: hostname the zip was made for, 2: this site's hostname. */
						__( 'This zip was made for another site (%1$s), and this site is %2$s. Download the zip for this site from your dashboard, or paste an ingest key under Settings → AI Crawler Tracking.', 'chat-radar-ai-crawler-tracking' ),
						$config['hostname'],
						CRAI_Settings::site_host()
					)
					: __( 'This zip was made for another site. Download the zip for this site from your dashboard, or paste an ingest key under Settings → AI Crawler Tracking.', 'chat-radar-ai-crawler-tracking' );
				break;

			case CRAI_Claim::STATUS_RETRY:
				if ( ! $config ) {
					CRAI_Claim::clear_state();
					return;
				}
				$message = sprintf(
					/* translators: %s: brand name. */
					__( 'This site could not reach %s to finish connecting. It will try again automatically, or you can retry now.', 'chat-radar-ai-crawler-tracking' ),
					$brand['name']
				);
				$button  = __( 'Retry', 'chat-radar-ai-crawler-tracking' );
				break;

			default:
				if ( ! $config || CRAI_Settings::has_key() ) {
					return;
				}
				$type    = 'info';
				$message = sprintf(
					/* translators: %s: brand name. */
					__( 'This copy of the plugin was downloaded from your %s dashboard and is not connected yet.', 'chat-radar-ai-crawler-tracking' ),
					$brand['name']
				);
				$button  = __( 'Connect', 'chat-radar-ai-crawler-tracking' );
		}
		?>
		<div class="notice notice-<?php echo esc_attr( $type ); ?>">
			<p><?php echo esc_html( $message ); ?></p>
			<?php if ( '' !== $button ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_CLAIM ); ?>" />
					<?php wp_nonce_field( self::ACTION_CLAIM ); ?>
					<p><button type="submit" class="button button-secondary"><?php echo esc_html( $button ); ?></button></p>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * AJAX: send the synthetic test event.
	 *
	 * @return void
	 */
	public static function ajax_send_test() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'chat-radar-ai-crawler-tracking' ) ), 403 );
		}
		check_ajax_referer( self::ACTION_TEST, 'nonce' );

		$result = CRAI_API::send_test_event();

		if ( $result['code'] > 0 && get_option( 'crai_db_version' ) === CRAI_Visits::DB_VERSION ) {
			CRAI_Visits::insert( CRAI_Bots::TEST_AGENT_NAME . ' (test)', '/', 200, $result['ok'] );
		}

		$status = CRAI_API::get_status( true );
		$pill   = self::pill( $status['state'] );

		$rows = array();
		foreach ( CRAI_Visits::recent( 10 ) as $row ) {
			$rows[] = self::row_for_display( $row );
		}

		$payload = array(
			'message'   => $result['message'],
			'pillLabel' => $pill['label'],
			'pillClass' => $pill['class'],
			'rows'      => $rows,
		);

		if ( $result['ok'] ) {
			wp_send_json_success( $payload );
		}
		wp_send_json_error( $payload );
	}

	/**
	 * Label and CSS modifier for a status state.
	 *
	 * @param string $state State.
	 * @return array{label:string,class:string}
	 */
	public static function pill( $state ) {
		switch ( $state ) {
			case 'verified':
				return array(
					'label' => __( 'Connected', 'chat-radar-ai-crawler-tracking' ),
					'class' => 'crai-pill--ok',
				);
			case 'pending':
				return array(
					'label' => __( 'Waiting for first event', 'chat-radar-ai-crawler-tracking' ),
					'class' => 'crai-pill--pending',
				);
			case 'error':
				return array(
					'label' => __( 'Error', 'chat-radar-ai-crawler-tracking' ),
					'class' => 'crai-pill--error',
				);
			case 'disabled':
				return array(
					'label' => __( 'Disabled in dashboard', 'chat-radar-ai-crawler-tracking' ),
					'class' => 'crai-pill--error',
				);
			case 'invalid_key':
				return array(
					'label' => __( 'Key not recognised', 'chat-radar-ai-crawler-tracking' ),
					'class' => 'crai-pill--error',
				);
			case 'host_not_covered':
				return array(
					'label' => __( 'Hostname not covered by key', 'chat-radar-ai-crawler-tracking' ),
					'class' => 'crai-pill--error',
				);
			case 'unreachable':
				return array(
					'label' => __( 'Status unavailable', 'chat-radar-ai-crawler-tracking' ),
					'class' => 'crai-pill--pending',
				);
			default:
				return array(
					'label' => __( 'Not connected', 'chat-radar-ai-crawler-tracking' ),
					'class' => 'crai-pill--off',
				);
		}
	}

	/**
	 * Display-ready values for one local row.
	 *
	 * @param array $row Database row.
	 * @return array{time:string,bot:string,path:string,status:string,sent:bool}
	 */
	private static function row_for_display( $row ) {
		$time = isset( $row['visited_at'] ) ? (string) $row['visited_at'] : '';
		return array(
			'time'   => '' !== $time ? get_date_from_gmt( $time, 'Y-m-d H:i:s' ) : '',
			'bot'    => isset( $row['bot_name'] ) ? (string) $row['bot_name'] : '',
			'path'   => isset( $row['path'] ) ? (string) $row['path'] : '',
			'status' => isset( $row['status'] ) ? (string) (int) $row['status'] : '',
			'sent'   => ! empty( $row['sent'] ),
		);
	}

	/**
	 * Format a stored UTC datetime in the site's timezone, or a dash.
	 *
	 * @param string $gmt UTC datetime (Y-m-d H:i:s).
	 * @return string
	 */
	private static function format_time( $gmt ) {
		if ( '' === $gmt ) {
			return '—';
		}
		return get_date_from_gmt( $gmt, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
	}

	/**
	 * Render the page.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$brand     = CRAI_Settings::brand();
		$key       = CRAI_Settings::get_key();
		$has_key   = '' !== $key;
		$site_host = CRAI_Settings::site_host();
		$status    = CRAI_API::get_status();
		$pill      = self::pill( $status['state'] );
		$rows      = CRAI_Visits::recent( 10 );

		$notice = get_transient( self::NOTICE_TRANSIENT_PREFIX . get_current_user_id() );
		if ( is_array( $notice ) ) {
			delete_transient( self::NOTICE_TRANSIENT_PREFIX . get_current_user_id() );
		}
		?>
		<div class="wrap crai-wrap">
			<h1>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: brand name, for example "Chat Radar". */
						__( '%s — AI Crawler Tracking', 'chat-radar-ai-crawler-tracking' ),
						$brand['name']
					)
				);
				?>
			</h1>

			<?php if ( is_array( $notice ) && ! empty( $notice['message'] ) ) : ?>
				<div class="notice notice-<?php echo esc_attr( in_array( $notice['type'], array( 'success', 'error', 'warning', 'info' ), true ) ? $notice['type'] : 'info' ); ?> is-dismissible">
					<p><?php echo esc_html( $notice['message'] ); ?></p>
				</div>
			<?php endif; ?>

			<p class="crai-intro">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: brand name. */
						__( 'Records visits from AI crawlers and AI assistants (such as ChatGPT, Claude, Perplexity and Gemini) and reports them in your %s dashboard.', 'chat-radar-ai-crawler-tracking' ),
						$brand['name']
					)
				);
				?>
			</p>
			<p class="crai-requirement">
				<strong><?php esc_html_e( 'Requires a Chat Radar or Dental Mentions account.', 'chat-radar-ai-crawler-tracking' ); ?></strong>
				<?php esc_html_e( 'Copy your ingest key from the Crawler Tracking section of your dashboard settings. A copy from the plugin directory sends nothing until you save a key. A zip downloaded from your dashboard connects when it is activated.', 'chat-radar-ai-crawler-tracking' ); ?>
			</p>

			<div class="crai-grid">
				<div class="crai-card">
					<h2><?php esc_html_e( 'Connection', 'chat-radar-ai-crawler-tracking' ); ?></h2>

					<p class="crai-status-line">
						<span class="crai-pill <?php echo esc_attr( $pill['class'] ); ?>" id="crai-pill"><?php echo esc_html( $pill['label'] ); ?></span>
						<?php if ( $has_key ) : ?>
							<a class="crai-refresh" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION_REFRESH ), self::ACTION_REFRESH ) ); ?>"><?php esc_html_e( 'Refresh', 'chat-radar-ai-crawler-tracking' ); ?></a>
						<?php endif; ?>
					</p>

					<?php if ( $has_key && ( ! empty( $status['last_visit_at'] ) || ! empty( $status['last_test_at'] ) ) ) : ?>
						<dl class="crai-meta">
							<dt><?php esc_html_e( 'Last crawler visit', 'chat-radar-ai-crawler-tracking' ); ?></dt>
							<dd><?php echo esc_html( self::format_time( isset( $status['last_visit_at'] ) ? $status['last_visit_at'] : '' ) ); ?></dd>
							<dt><?php esc_html_e( 'Last test event', 'chat-radar-ai-crawler-tracking' ); ?></dt>
							<dd><?php echo esc_html( self::format_time( isset( $status['last_test_at'] ) ? $status['last_test_at'] : '' ) ); ?></dd>
						</dl>
					<?php endif; ?>

					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="crai-form">
						<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_SAVE ); ?>" />
						<?php wp_nonce_field( self::ACTION_SAVE ); ?>

						<table class="form-table" role="presentation">
							<tr>
								<th scope="row"><label for="crai_ingest_key"><?php esc_html_e( 'Ingest key', 'chat-radar-ai-crawler-tracking' ); ?></label></th>
								<td>
									<input
										type="text"
										class="regular-text code"
										id="crai_ingest_key"
										name="crai_ingest_key"
										value=""
										placeholder="<?php echo esc_attr( $has_key ? CRAI_Settings::mask_key( $key ) : 'crt_…' ); ?>"
										autocomplete="off"
										spellcheck="false"
									/>
									<p class="description">
										<?php
										if ( $has_key ) {
											echo esc_html(
												sprintf(
													/* translators: %s: last four characters of the saved key. */
													__( 'A key ending in %s is saved. Paste a new key to replace it, or leave the field empty to keep it.', 'chat-radar-ai-crawler-tracking' ),
													substr( $key, -4 )
												)
											);
										} else {
											esc_html_e( 'Starts with crt_. Find it in your dashboard under Settings → Crawler Tracking → WordPress plugin.', 'chat-radar-ai-crawler-tracking' );
										}
										?>
									</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Hostname', 'chat-radar-ai-crawler-tracking' ); ?></th>
								<td>
									<code class="crai-host"><?php echo esc_html( '' !== $site_host ? $site_host : '—' ); ?></code>
									<p class="description"><?php esc_html_e( 'Taken from your Site Address (home URL). It must match a hostname set up in your dashboard.', 'chat-radar-ai-crawler-tracking' ); ?></p>
								</td>
							</tr>
						</table>

						<p class="submit">
							<?php submit_button( __( 'Save', 'chat-radar-ai-crawler-tracking' ), 'primary', 'submit', false ); ?>
						</p>
					</form>

					<?php if ( $has_key ) : ?>
						<div class="crai-test">
							<button type="button" class="button button-secondary" id="crai-send-test"><?php esc_html_e( 'Send test event', 'chat-radar-ai-crawler-tracking' ); ?></button>
							<p class="crai-test-result" id="crai-test-result" role="status" aria-live="polite"></p>
						</div>

						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="crai-remove">
							<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_REMOVE ); ?>" />
							<?php wp_nonce_field( self::ACTION_REMOVE ); ?>
							<button type="submit" class="button-link button-link-delete"><?php esc_html_e( 'Remove key and stop tracking', 'chat-radar-ai-crawler-tracking' ); ?></button>
						</form>
					<?php endif; ?>

					<?php if ( '' !== $brand['dashboard_url'] ) : ?>
						<p class="crai-dashboard">
							<a class="button" href="<?php echo esc_url( $brand['dashboard_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View in dashboard', 'chat-radar-ai-crawler-tracking' ); ?></a>
						</p>
					<?php endif; ?>
				</div>

				<div class="crai-card">
					<h2><?php esc_html_e( 'Recent crawler visits on this site', 'chat-radar-ai-crawler-tracking' ); ?></h2>
					<p class="description"><?php esc_html_e( 'The last 10 matched requests, stored locally for 30 days so you can see tracking working before your dashboard updates.', 'chat-radar-ai-crawler-tracking' ); ?></p>
					<table class="widefat striped crai-hits">
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'Time', 'chat-radar-ai-crawler-tracking' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Crawler', 'chat-radar-ai-crawler-tracking' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Path', 'chat-radar-ai-crawler-tracking' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Status', 'chat-radar-ai-crawler-tracking' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Sent', 'chat-radar-ai-crawler-tracking' ); ?></th>
							</tr>
						</thead>
						<tbody id="crai-hits-body">
							<?php if ( empty( $rows ) ) : ?>
								<tr class="crai-empty"><td colspan="5"><?php esc_html_e( 'No crawler visits recorded yet.', 'chat-radar-ai-crawler-tracking' ); ?></td></tr>
							<?php else : ?>
								<?php foreach ( $rows as $row ) : ?>
									<?php $display = self::row_for_display( $row ); ?>
									<tr>
										<td><?php echo esc_html( $display['time'] ); ?></td>
										<td><?php echo esc_html( $display['bot'] ); ?></td>
										<td class="crai-path"><code><?php echo esc_html( $display['path'] ); ?></code></td>
										<td><?php echo esc_html( $display['status'] ); ?></td>
										<td><?php echo $display['sent'] ? esc_html__( 'Yes', 'chat-radar-ai-crawler-tracking' ) : esc_html__( 'No', 'chat-radar-ai-crawler-tracking' ); ?></td>
									</tr>
								<?php endforeach; ?>
							<?php endif; ?>
						</tbody>
					</table>
				</div>
			</div>

			<div class="crai-card crai-notes">
				<h2><?php esc_html_e( 'Good to know', 'chat-radar-ai-crawler-tracking' ); ?></h2>
				<h3><?php esc_html_e( 'Page caching', 'chat-radar-ai-crawler-tracking' ); ?></h3>
				<p><?php esc_html_e( 'Full-page caches such as WP Engine\'s page cache, LiteSpeed Cache or Cloudflare APO can serve pages without running PHP, so this plugin never sees those visits. If your test event works but crawler visits stay low, use the Cloudflare Logpush method in your dashboard instead.', 'chat-radar-ai-crawler-tracking' ); ?></p>
				<p>
					<?php
					printf(
						/* translators: 1: file path inside the plugin, 2: destination folder. */
						esc_html__( 'On hosts where other plugins end requests early, copy %1$s into %2$s. It loads the tracker before regular plugins and does nothing if this plugin is removed or deactivated.', 'chat-radar-ai-crawler-tracking' ),
						'<code>mu-plugin/crai-loader.php</code>',
						'<code>wp-content/mu-plugins/</code>'
					);
					?>
				</p>
				<h3><?php esc_html_e( 'What is sent', 'chat-radar-ai-crawler-tracking' ); ?></h3>
				<p><?php esc_html_e( 'Only for requests whose user agent matches a known AI crawler, and only after you save a key: the hostname, request path, user agent, time, response status and the crawler\'s IP address. Visits from people are never sent. Logged-in editors are never tracked.', 'chat-radar-ai-crawler-tracking' ); ?></p>
				<p>
					<?php
					printf(
						/* translators: %s: support email address. */
						esc_html__( 'Questions? Email %s.', 'chat-radar-ai-crawler-tracking' ),
						'<a href="' . esc_url( 'mailto:' . $brand['support_email'] ) . '">' . esc_html( $brand['support_email'] ) . '</a>'
					);
					?>
				</p>
				<p class="crai-version">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: plugin version, 2: bot list version. */
							__( 'Plugin %1$s · crawler list %2$s', 'chat-radar-ai-crawler-tracking' ),
							CRAI_VERSION,
							CRAI_Bots::version()
						)
					);
					?>
				</p>
			</div>
		</div>
		<?php
	}
}
