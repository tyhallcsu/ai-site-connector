<?php
/**
 * First-run onboarding — welcome notice + guided 5-step setup view.
 *
 * Visible only until the operator either completes onboarding or
 * explicitly dismisses the welcome; the Overview tab can reopen it
 * (R5UX-20). State stored in the option
 * `ai_site_connector_onboarding_completed` (bool).
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Onboarding {

	const OPTION = 'ai_site_connector_onboarding_completed';

	/** Admin-post action (and nonce action) that reopens the checklist (R5UX-20). */
	const REOPEN_ACTION = 'ai_site_connector_reopen_onboarding';

	public static function register_hooks() {
		add_action( 'admin_notices', array( __CLASS__, 'maybe_show_welcome' ) );
		add_action( 'admin_post_ai_site_connector_dismiss_onboarding', array( __CLASS__, 'handle_dismiss' ) );
		add_action( 'admin_post_ai_site_connector_reopen_onboarding', array( __CLASS__, 'handle_reopen' ) );
	}

	public static function mark_completed() {
		update_option( self::OPTION, 1, false );
		AI_Site_Connector_Audit_Log::record(
			'onboarding_completed',
			array( 'message' => 'First-run onboarding marked complete.' )
		);
	}

	/**
	 * Clear the completed/skipped state so the Get Started tab and the
	 * welcome notice come back (R5UX-20), for example to set up a second
	 * AI client or walk a new teammate through it.
	 */
	public static function reopen() {
		update_option( self::OPTION, 0, false );
		AI_Site_Connector_Audit_Log::record(
			'onboarding_reopened',
			array( 'message' => 'Get Started checklist reopened.' )
		);
	}

	/**
	 * Nonce-signed admin-post URL that reopens the checklist.
	 *
	 * @return string
	 */
	public static function reopen_url() {
		return wp_nonce_url(
			add_query_arg( array( 'action' => self::REOPEN_ACTION ), admin_url( 'admin-post.php' ) ),
			self::REOPEN_ACTION
		);
	}

	/**
	 * Link that reopens the checklist; prints nothing while it is still
	 * open or for users who cannot manage options.
	 */
	public static function render_reopen_link() {
		if ( ! self::is_completed() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
				<p class="asc-reopen-onboarding">
					<a href="<?php echo esc_url( self::reopen_url() ); ?>" class="button button-secondary"><?php esc_html_e( 'Reopen Get Started checklist', 'ai-site-connector' ); ?></a>
					<span class="description"><?php esc_html_e( 'Shows the guided setup steps again, for example to connect another AI client or walk a teammate through setup.', 'ai-site-connector' ); ?></span>
				</p>
		<?php
	}

	/**
	 * A stored ISO 8601 time (DATE_ATOM) in the site timezone and date/time
	 * formats (R14UX-05).
	 *
	 * @param mixed $iso Stored time, e.g. 2026-12-17T10:00:00+00:00.
	 * @return string The input unchanged when it does not parse.
	 */
	public static function local_time( $iso ) {
		$iso = is_scalar( $iso ) ? trim( (string) $iso ) : '';
		$dt  = '' === $iso ? false : DateTimeImmutable::createFromFormat( DATE_ATOM, $iso );
		return $dt ? AI_Site_Connector_Admin_Page::format_local_time( $dt->getTimestamp() ) : $iso;
	}

	/**
	 * Whether onboarding has been completed.
	 */
	public static function is_completed() {
		return (bool) get_option( self::OPTION, false );
	}

	/**
	 * IDs of AI users: anyone with the AI Site Operator role, plus every
	 * user the Setup Wizard created whatever role was picked (Editor,
	 * Administrator), which carry the managed-user meta flag (UX-12).
	 *
	 * @return int[]
	 */
	public static function ai_user_ids() {
		$by_role = get_users(
			array(
				'role'   => AI_SITE_CONNECTOR_OPERATOR_ROLE,
				'number' => 200,
				'fields' => 'ID',
			)
		);
		$managed = get_users(
			array(
				'meta_key'   => AI_Site_Connector_User_Manager::META_KEY_AI_USER, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Bounded admin-only lookup.
				'meta_value' => 1, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Bounded admin-only lookup.
				'number'     => 200,
				'fields'     => 'ID',
			)
		);
		$ids = array_unique( array_map( 'intval', array_merge( (array) $by_role, (array) $managed ) ) );
		sort( $ids );
		return $ids;
	}

	/**
	 * Best-effort heuristics for the auto-detect step badges.
	 *
	 * @return array{has_role:bool, has_ai_user:bool, has_password:bool, has_first_request:bool, last_request:string}
	 */
	public static function detect_progress() {
		$has_role     = get_role( AI_SITE_CONNECTOR_OPERATOR_ROLE ) instanceof WP_Role;
		$ai_users     = self::ai_user_ids();
		$has_ai_user  = ! empty( $ai_users );
		$has_password = false;
		if ( class_exists( 'AI_Site_Connector_Application_Passwords' ) ) {
			// Any AI user with any password counts, not just the first user.
			foreach ( $ai_users as $uid ) {
				if ( AI_Site_Connector_Application_Passwords::list_for_user( $uid ) ) {
					$has_password = true;
					break;
				}
			}
		}
		// Stamped only by a successful signed-in plugin API request (UX-13).
		$last_request = class_exists( 'AI_Site_Connector_REST_Controller' )
			? (string) get_option( AI_Site_Connector_REST_Controller::LAST_REQUEST_OPTION, '' )
			: '';
		return array(
			'has_role'          => $has_role,
			'has_ai_user'       => $has_ai_user,
			'has_password'      => $has_password,
			'has_first_request' => '' !== $last_request,
			'last_request'      => $last_request,
		);
	}

	public static function maybe_show_welcome() {
		if ( self::is_completed() ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// Only on the plugin's own admin page, not network-wide.
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'tools_page_' . AI_Site_Connector_Admin_Page::PAGE_SLUG !== $screen->id ) {
			return;
		}
		// Skip if we're already on the onboarding tab — the in-tab view replaces the notice.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['tab'] ) && 'onboarding' === sanitize_key( wp_unslash( $_GET['tab'] ) ) ) {
			return;
		}
		// phpcs:enable
		$start_url = AI_Site_Connector_Admin_Page::tab_url( 'onboarding' );
		$dismiss_url = wp_nonce_url(
			add_query_arg( array( 'action' => 'ai_site_connector_dismiss_onboarding' ), admin_url( 'admin-post.php' ) ),
			'ai_site_connector_dismiss_onboarding'
		);
		?>
		<div class="notice notice-info">
			<p>
				<strong><?php esc_html_e( 'Welcome to AI Site Connector!', 'ai-site-connector' ); ?></strong>
				<?php esc_html_e( 'Let\'s wire this site up for an AI tool in 5 quick steps.', 'ai-site-connector' ); ?>
			</p>
			<p>
				<a href="<?php echo esc_url( $start_url ); ?>" class="button button-primary"><?php esc_html_e( 'Start setup', 'ai-site-connector' ); ?></a>
				<a href="<?php echo esc_url( $dismiss_url ); ?>" class="button button-link"><?php esc_html_e( 'Skip — I know what I\'m doing', 'ai-site-connector' ); ?></a>
			</p>
		</div>
		<?php
	}

	public static function handle_dismiss() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_dismiss_onboarding' );
		self::mark_completed();
		wp_safe_redirect(
			AI_Site_Connector_Admin_Page::tab_url( 'overview' )
		);
		exit;
	}

	public static function handle_reopen() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_reopen_onboarding' );
		self::reopen();
		wp_safe_redirect(
			AI_Site_Connector_Admin_Page::tab_url( 'onboarding' )
		);
		exit;
	}

	/**
	 * State of step 1 (Connectivity).
	 *
	 * Plain HTTP with AI_SITE_CONNECTOR_ALLOW_HTTP defined is a supported
	 * local-development setup, so it counts as done with a warning rather
	 * than blocking the step forever (UX-14).
	 *
	 * @param bool $is_https     Request is over HTTPS.
	 * @param bool $http_allowed Plain HTTP explicitly allowed.
	 * @param bool $rest_ok      REST API reachable.
	 * @param bool $apps_ok      Application Passwords available.
	 * @return string 'done', 'warn' or 'todo'.
	 */
	public static function connectivity_state( $is_https, $http_allowed, $rest_ok, $apps_ok ) {
		if ( ! $rest_ok || ! $apps_ok ) {
			return 'todo';
		}
		if ( $is_https ) {
			return 'done';
		}
		return $http_allowed ? 'warn' : 'todo';
	}

	/**
	 * Hint and call to action for step 1 (Connectivity).
	 *
	 * Plain HTTP without AI_SITE_CONNECTOR_ALLOW_HTTP gets its own hint that
	 * names the fix and links to Credentials, where the HTTPS notice repeats
	 * it, instead of the generic "checks failed" text (R38UX-01). That
	 * includes a non-local HTTP site, where WordPress core itself reports
	 * Application Passwords unavailable, unless a security plugin is the
	 * blocker, whose own fix is shown instead.
	 *
	 * Application Passwords unavailable on plain HTTP with no security
	 * plugin blocker means WordPress core refuses them because the
	 * environment type is not "local". AI_SITE_CONNECTOR_ALLOW_HTTP alone
	 * cannot help, so the hint names HTTPS, or WP_ENVIRONMENT_TYPE "local"
	 * (plus the constant when it is not yet defined) for local development.
	 * The Credentials notice shares that wording through
	 * plain_http_app_passwords_cause() and plain_http_app_passwords_fix(),
	 * so step 1 links there in both cases (R39UX-02).
	 *
	 * @param string     $conn         connectivity_state() result.
	 * @param bool       $is_https     Request is over HTTPS.
	 * @param bool       $rest_ok      REST API reachable.
	 * @param bool       $apps_ok      Application Passwords available.
	 * @param array|null $blocker      AI_Site_Connector_Plugin::app_passwords_blocker().
	 * @param bool       $http_allowed Plain HTTP explicitly allowed (AI_SITE_CONNECTOR_ALLOW_HTTP).
	 * @return array{hint:string, cta:string, tab:string}
	 */
	public static function connectivity_step( $conn, $is_https, $rest_ok, $apps_ok, $blocker, $http_allowed = false ) {
		$overview = __( 'Review on Overview', 'ai-site-connector' );
		if ( 'done' === $conn ) {
			$hint = __( 'HTTPS, REST API, and Application Passwords all look healthy.', 'ai-site-connector' );
		} elseif ( 'warn' === $conn ) {
			$hint = __( 'REST API and Application Passwords work. The site uses plain HTTP, allowed by AI_SITE_CONNECTOR_ALLOW_HTTP: fine for local development, but use HTTPS on a live site.', 'ai-site-connector' );
		} elseif ( $rest_ok && ! $is_https && ! $apps_ok && ! is_array( $blocker ) ) {
			// On a non-local plain-HTTP site WordPress core itself reports
			// Application Passwords unavailable; with no security-plugin
			// blocker, HTTPS or the "local" environment type is the fix.
			return array(
				'hint' => __( 'The REST API works.', 'ai-site-connector' ) . ' '
					. self::plain_http_app_passwords_cause( $http_allowed ) . ' '
					. self::plain_http_app_passwords_fix( $http_allowed ),
				'cta'  => __( 'Open Credentials', 'ai-site-connector' ),
				'tab'  => 'credentials',
			);
		} elseif ( $rest_ok && ! $is_https && $apps_ok ) {
			// Application Passwords work over plain HTTP, so the environment
			// type is already "local"; only the plugin's own opt-in is missing.
			return array(
				'hint' => __( 'REST API and Application Passwords work, but Application Passwords cannot be generated over plain HTTP.', 'ai-site-connector' ) . ' '
					. __( 'Serve this site over HTTPS (set the WordPress Address and Site Address under Settings → General to https://), then reload this page. For local development only, define AI_SITE_CONNECTOR_ALLOW_HTTP as true in wp-config.php.', 'ai-site-connector' ),
				'cta'  => __( 'Open Credentials', 'ai-site-connector' ),
				'tab'  => 'credentials',
			);
		} elseif ( ! $apps_ok && is_array( $blocker ) ) {
			$hint = $blocker['message'] . ' ' . $blocker['fix'];
		} else {
			$hint = __( 'One or more connectivity checks failed. Open the Overview tab to investigate.', 'ai-site-connector' );
		}
		return array(
			'hint' => $hint,
			'cta'  => $overview,
			'tab'  => 'overview',
		);
	}

	/**
	 * Why Application Passwords are off when WordPress core refuses them on
	 * plain HTTP (environment type not "local"). Shared by step 1 and the
	 * Credentials notice so the two cannot drift apart (R39UX-02).
	 *
	 * @param bool $http_allowed AI_SITE_CONNECTOR_ALLOW_HTTP is defined as true.
	 * @return string
	 */
	public static function plain_http_app_passwords_cause( $http_allowed ) {
		return $http_allowed
			? __( 'AI_SITE_CONNECTOR_ALLOW_HTTP is defined, but WordPress itself still turns off Application Passwords on a plain-HTTP site unless its environment type is "local".', 'ai-site-connector' )
			: __( 'WordPress turns off Application Passwords on a site served over plain HTTP unless its environment type is "local".', 'ai-site-connector' );
	}

	/**
	 * The fix for plain_http_app_passwords_cause(): HTTPS, or for local
	 * development the "local" environment type, plus
	 * AI_SITE_CONNECTOR_ALLOW_HTTP when it is not defined yet. The constant
	 * alone cannot bring Application Passwords back (R39UX-02).
	 *
	 * @param bool $http_allowed AI_SITE_CONNECTOR_ALLOW_HTTP is defined as true.
	 * @return string
	 */
	public static function plain_http_app_passwords_fix( $http_allowed ) {
		return $http_allowed
			? __( 'Serve this site over HTTPS (set the WordPress Address and Site Address under Settings → General to https://), or, for local development only, define WP_ENVIRONMENT_TYPE as \'local\' in wp-config.php, then reload this page.', 'ai-site-connector' )
			: __( 'Serve this site over HTTPS (set the WordPress Address and Site Address under Settings → General to https://), then reload this page. For local development only, define both WP_ENVIRONMENT_TYPE as \'local\' and AI_SITE_CONNECTOR_ALLOW_HTTP as true in wp-config.php.', 'ai-site-connector' );
	}

	/**
	 * Why no stored password is listed while Application Passwords are
	 * unavailable: list_for_user() returns nothing then, which does not mean
	 * none exist. Shared by step 4 and the Credentials table (R57UX-04).
	 *
	 * @return string
	 */
	public static function app_passwords_blocked_text() {
		return __( 'Application Passwords are blocked; stored passwords cannot be listed and will work again if the feature is re-enabled.', 'ai-site-connector' );
	}

	/**
	 * Hint for step 4 (Generate a connection pack).
	 *
	 * @param bool $has_password An AI user has a listed Application Password.
	 * @param bool $apps_ok      Application Passwords available.
	 * @return string
	 */
	public static function password_step_hint( $has_password, $apps_ok ) {
		if ( ! $apps_ok ) {
			return self::app_passwords_blocked_text();
		}
		return $has_password
			? __( 'At least one Application Password exists for the AI user. You can generate more on the Credentials tab.', 'ai-site-connector' )
			: __( 'On the Credentials tab, click Generate Connection Pack. The pre-flight check verifies the password works, and the tabbed picker gives ready-to-paste snippets for Claude Desktop, Cursor, n8n / Make / Zapier, curl, Python and Node.', 'ai-site-connector' );
	}

	public static function render_view() {
		$progress = self::detect_progress();
		$is_https = AI_Site_Connector_Plugin::is_https();
		$rest_ok  = AI_Site_Connector_Plugin::rest_reachable();
		$apps_ok  = AI_Site_Connector_Plugin::app_passwords_available();
		$http_ok  = AI_Site_Connector_Plugin::require_https();
		$conn     = self::connectivity_state( $is_https, $http_ok, $rest_ok, $apps_ok );

		$conn_step = self::connectivity_step( $conn, $is_https, $rest_ok, $apps_ok, $apps_ok ? null : AI_Site_Connector_Plugin::app_passwords_blocker(), $http_ok );

		$steps = array(
			array(
				'label' => __( '1. Connectivity', 'ai-site-connector' ),
				'done'  => 'todo' !== $conn,
				'warn'  => 'warn' === $conn,
				'hint'  => $conn_step['hint'],
				'cta'   => $conn_step['cta'],
				'tab'   => $conn_step['tab'],
			),
			array(
				'label' => __( '2. AI Site Operator role', 'ai-site-connector' ),
				'done'  => $progress['has_role'],
				'hint'  => $progress['has_role']
					? __( 'Role exists and ships least-privilege capabilities for AI agents.', 'ai-site-connector' )
					: __( 'Role not found — it should be created automatically on activation. Try deactivating and reactivating the plugin.', 'ai-site-connector' ),
				'cta'   => '',
				'tab'   => '',
			),
			array(
				'label' => __( '3. Create the AI user', 'ai-site-connector' ),
				'done'  => $progress['has_ai_user'],
				'hint'  => $progress['has_ai_user']
					? __( 'An AI user already exists. You can reuse it or create a second one for a separate tool.', 'ai-site-connector' )
					: __( 'Open the Setup Wizard and create a dedicated user (recommended role: AI Site Operator).', 'ai-site-connector' ),
				'cta'   => __( 'Open Setup Wizard', 'ai-site-connector' ),
				'tab'   => 'wizard',
			),
			array(
				'label' => __( '4. Generate a connection pack', 'ai-site-connector' ),
				'done'  => $progress['has_password'],
				'hint'  => self::password_step_hint( $progress['has_password'], $apps_ok ),
				'cta'   => __( 'Open Credentials', 'ai-site-connector' ),
				'tab'   => 'credentials',
			),
			array(
				'label' => __( '5. Connect your AI tool', 'ai-site-connector' ),
				'done'  => $progress['has_first_request'],
				'hint'  => $progress['has_first_request']
					? sprintf(
						/* translators: 1: date and time of the last successful request in the site timezone, 2: site timezone name, e.g. America/Denver. */
						__( 'Your AI tool is connected: the last successful signed-in plugin API request arrived at %1$s (%2$s).', 'ai-site-connector' ),
						self::local_time( $progress['last_request'] ),
						AI_Site_Connector_Admin_Page::site_timezone_label()
					)
					: __( "Put the connection pack into your AI tool's private configuration (its MCP or connector settings), not into the chat. Then ask the assistant to call the wp_whoami tool or GET /me/capabilities and confirm it reports the AI user's login. If this password's route scopes exclude that check, ask for a route it may use instead. The step completes on the first successful signed-in request; anonymous calls do not count.", 'ai-site-connector' ),
				'cta'   => __( 'Open Connection Test', 'ai-site-connector' ),
				'tab'   => 'connection',
			),
		);

		$done_count = 0;
		foreach ( $steps as $s ) {
			if ( ! empty( $s['done'] ) ) {
				$done_count++;
			}
		}
		$dismiss_url = wp_nonce_url(
			add_query_arg( array( 'action' => 'ai_site_connector_dismiss_onboarding' ), admin_url( 'admin-post.php' ) ),
			'ai_site_connector_dismiss_onboarding'
		);
		?>
		<div class="asc-card">
			<h2><?php esc_html_e( 'Get started', 'ai-site-connector' ); ?></h2>
			<p class="description">
				<?php
				echo esc_html( sprintf(
					/* translators: 1: done step count, 2: total steps. */
					_n( '%1$d of %2$d step complete. Each step links to the tab that does the work.', '%1$d of %2$d steps complete. Each step links to the tab that does the work.', count( $steps ), 'ai-site-connector' ),
					$done_count,
					count( $steps )
				) );
				?>
			</p>
			<ol class="asc-onboarding-steps">
				<?php foreach ( $steps as $step ) : ?>
					<?php
					if ( ! empty( $step['warn'] ) ) {
						$step_class  = 'asc-step-warn';
						$step_marker = '!';
						$step_status = __( 'Done, with a warning', 'ai-site-connector' );
					} elseif ( ! empty( $step['done'] ) ) {
						$step_class  = 'asc-step-done';
						$step_marker = '✓';
						$step_status = __( 'Done', 'ai-site-connector' );
					} else {
						$step_class  = 'asc-step-todo';
						$step_marker = '○';
						$step_status = __( 'Not done yet', 'ai-site-connector' );
					}
					?>
					<li class="asc-onboarding-step <?php echo esc_attr( $step_class ); ?>">
						<span class="asc-onboarding-marker" aria-hidden="true"><?php echo esc_html( $step_marker ); ?></span>
						<span class="screen-reader-text"><?php echo esc_html( $step_status ); ?></span>
						<div>
							<strong><?php echo esc_html( $step['label'] ); ?></strong>
							<p class="description"><?php echo esc_html( $step['hint'] ); ?></p>
							<?php if ( '' !== $step['tab'] ) : ?>
								<a href="<?php echo esc_url( AI_Site_Connector_Admin_Page::tab_url( $step['tab'] ) ); ?>" class="button button-secondary"><?php echo esc_html( $step['cta'] ); ?></a>
							<?php endif; ?>
						</div>
					</li>
				<?php endforeach; ?>
			</ol>
			<p>
				<a href="<?php echo esc_url( $dismiss_url ); ?>" class="button button-primary"><?php esc_html_e( 'Mark setup complete', 'ai-site-connector' ); ?></a>
				<span class="description"><?php esc_html_e( 'Hides this welcome flow. You can still revisit all tabs from Tools → AI Site Connector, and reopen this checklist from the Overview tab.', 'ai-site-connector' ); ?></span>
			</p>
		</div>
		<?php
	}
}
