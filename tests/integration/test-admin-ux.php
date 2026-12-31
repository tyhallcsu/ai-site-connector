<?php
/**
 * Admin UX regressions from the 2026-12 admin review (UX-xx items).
 * Uses asc_it_render_admin_tab() from test-admin-ui.php.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'admin ux: explorer preselects GET and gives templated routes path inputs (UX-04, UX-05)',
	function () {
		$html = asc_it_render_admin_tab( 'api' );
		preg_match_all( '/<select class="asc-try-method"[^>]*>\s*<option value="([A-Z]+)"/', $html, $first );
		asc_assert( count( $first[1] ) > 0, 'no method pickers rendered' );
		foreach ( $first[1] as $method ) {
			// A write method may only be first when the route has no GET.
			asc_assert( in_array( $method, AI_Site_Connector_API_Explorer::METHODS, true ), 'unknown method ' . $method );
		}
		asc_assert( false !== strpos( $html, 'data-route="/ai-site-connector/v1/health"' ), 'health route missing' );
		asc_assert( 1 === preg_match( '#data-route="/ai-site-connector/v1/health".*?<select class="asc-try-method"[^>]*>\s*<option value="GET"#s', $html ), 'GET is not preselected for /health' );
		asc_assert( 1 === preg_match( '#data-route="/ai-site-connector/v1/export/page/\(\?P&lt;id&gt;[^"]*".*?class="small-text asc-try-param" data-param="id"#s', $html ), 'no id input for /export/page/(?P<id>)' );
		asc_assert( false !== strpos( $html, 'id="asc-try-body"' ), 'no JSON body textarea' );
		asc_assert( false !== strpos( $html, 'id="asc-try-query"' ), 'no query arguments field (R5UX-24)' );
	}
);

asc_it(
	'admin ux: explorer Try it controls render hidden until admin.js runs (R15UX-04)',
	function () {
		$html = asc_it_render_admin_tab( 'api' );
		$rows = preg_match_all( '#<td class="asc-try-cell">\s*<span class="asc-try-controls" data-asc-js-only hidden>.*?class="button button-secondary asc-try-it".*?</span>\s*</td>#s', $html );
		asc_assert( $rows > 0 && substr_count( $html, 'asc-try-it"' ) === $rows, 'a Try it button sits outside the hidden JS-only wrapper' );
		asc_assert( 1 === preg_match( '#<div class="asc-try-fields" data-asc-js-only hidden>\s*<p>\s*<label for="asc-try-query">.*?id="asc-try-body".*?</div>#s', $html ), 'query/body fields are not in a hidden JS-only wrapper' );
		asc_assert( 1 === preg_match( '#<noscript>\s*<p class="description asc-try-noscript">#', $html ), 'no noscript note' );
	}
);

asc_it(
	'admin ux: Copy buttons render hidden until admin.js runs (R16UX-07)',
	function () {
		$html = asc_it_render_admin_tab( 'diagnostics' );
		$all  = preg_match_all( '#<button\b[^>]*data-asc-copy="prev"[^>]*>#', $html, $m );
		asc_assert( $all > 0, 'no Copy button on Diagnostics' );
		foreach ( $m[0] as $tag ) {
			asc_assert( false !== strpos( $tag, 'data-asc-js-only hidden' ), 'Copy button visible without JavaScript: ' . $tag );
		}
		asc_assert( 1 === preg_match( '#<pre class="asc-codeblock" data-copy tabindex="0"#', $html ), 'the <pre> no-JS fallback is missing' );
	}
);

asc_it(
	'admin ux: wizard success lands on Credentials with the new user selected (UX-16)',
	function () {
		$user = asc_it_user( 'editor' );
		$url  = AI_Site_Connector_Admin_Page::tab_url( 'credentials', array( 'ai_user' => $user ) );
		asc_assert( false !== strpos( $url, 'tab=credentials' ) && false !== strpos( $url, 'ai_user=' . $user ), 'redirect URL ' . $url );
		$_GET['ai_user'] = (string) $user;
		try {
			$html = asc_it_render_admin_tab( 'credentials' );
		} finally {
			unset( $_GET['ai_user'] );
			asc_it_delete_user( $user );
		}
		asc_assert( 1 === preg_match( '#<select id="ai_user_id".*?<option value="' . $user . '"\s+selected#s', $html ), 'new user is not preselected' );
		asc_assert( 1 === preg_match_all( '#<select id="ai_user_id".*?</select>#s', $html, $sel ) && 1 === substr_count( $sel[0][0], "selected='selected'" ), 'exactly one user should be selected' );
	}
);

asc_it(
	'admin ux: onboarding counts wizard users of any role and any of their passwords (UX-12)',
	function () {
		// An operator user with no password, plus a wizard-created Editor with one:
		// the old check looked only at the first Operator user.
		$operator = asc_it_user( AI_SITE_CONNECTOR_OPERATOR_ROLE );
		$editor   = AI_Site_Connector_User_Manager::create_user(
			array(
				'username' => 'asc_it_wizard_' . wp_generate_password( 6, false ),
				'email'    => 'asc-it-wizard-' . wp_generate_password( 6, false ) . '@example.test',
				'role'     => 'editor',
			)
		);
		try {
			asc_assert( is_int( $editor ), 'wizard user not created' );
			$ids = AI_Site_Connector_Onboarding::ai_user_ids();
			asc_assert( in_array( $editor, $ids, true ), 'wizard-created Editor is not an AI user' );
			asc_assert( in_array( $operator, $ids, true ), 'Operator user is not an AI user' );

			$before = AI_Site_Connector_Onboarding::detect_progress();
			asc_assert( true === $before['has_ai_user'], 'has_ai_user' );

			WP_Application_Passwords::create_new_application_password( $editor, array( 'name' => 'asc-it-onboarding' ) );
			$after = AI_Site_Connector_Onboarding::detect_progress();
			asc_assert( true === $after['has_password'], 'a password on the wizard Editor does not count' );
		} finally {
			asc_it_delete_user( $operator );
			if ( is_int( $editor ) ) {
				asc_it_delete_user( $editor );
			}
		}
	}
);

asc_it(
	'admin ux: onboarding step 5 completes on the first successful agent request (UX-13)',
	function () {
		$key  = AI_Site_Connector_REST_Controller::LAST_REQUEST_OPTION;
		$prev = get_option( $key, null );
		// Earlier tests in this process may leave an Application Password
		// sign-in recorded; start from a plain admin session (R20UX-01).
		$asc_it_reset_app_password_state = static function () {
			unset( $GLOBALS['wp_rest_application_password_status'], $GLOBALS['wp_rest_application_password_uuid'] );
			AI_Site_Connector_App_Password_Resolver::reset_cache();
		};
		try {
			$asc_it_reset_app_password_state();
			delete_option( $key );
			$progress = AI_Site_Connector_Onboarding::detect_progress();
			asc_assert( false === $progress['has_first_request'], 'no request yet must not complete step 5' );

			// The admin's own in-process request (API Explorer Try it,
			// cookie REST, WP-CLI) is not an AI tool connecting (R20UX-01).
			$res = asc_it_rest( 'GET', '/health' );
			asc_assert( $res->get_status() < 400, 'admin health request failed: ' . $res->get_status() );
			$progress = AI_Site_Connector_Onboarding::detect_progress();
			asc_assert( false === $progress['has_first_request'], 'an admin request without an Application Password completed step 5' );
			asc_assert_same( '', (string) get_option( $key, '' ), 'an admin request without an Application Password was stamped' );

			// A successful Application Password request stamps the option.
			$GLOBALS['wp_rest_application_password_status'] = wp_get_current_user();
			$res = asc_it_rest( 'GET', '/health' );
			asc_assert( $res->get_status() < 400, 'health request failed: ' . $res->get_status() );
			$progress = AI_Site_Connector_Onboarding::detect_progress();
			asc_assert( true === $progress['has_first_request'], 'a successful request did not complete step 5' );
			asc_assert( '' !== $progress['last_request'], 'last_request is empty' );
		} finally {
			$asc_it_reset_app_password_state();
			if ( null === $prev ) {
				delete_option( $key );
			} else {
				update_option( $key, $prev, false );
			}
		}
	}
);

asc_it(
	'admin ux: rotate gets the same pre-flight check and one-time URL as generate (UX-17)',
	function () {
		$user = asc_it_user( 'editor' );
		try {
			$minted = AI_Site_Connector_Application_Passwords::create_for_user( $user, 'asc-it-rotate' );
			asc_assert( is_array( $minted ), 'could not mint' );
			$rotated = AI_Site_Connector_Application_Passwords::rotate( $user, $minted['uuid'] );
			asc_assert( is_array( $rotated ) && ! empty( $rotated['password'] ), 'rotate failed' );

			// Skip the HTTP loopback; a "skipped" result still proves the check ran.
			$extras = asc_it_with_filter(
				'ai_site_connector_skip_preflight',
				'__return_true',
				function () use ( $user, $rotated ) {
					return AI_Site_Connector_Admin_Page::connection_pack_extras( $user, $rotated );
				}
			);
			asc_assert_same( $rotated['password'], $extras['connection_pack']['application_password'], 'pack carries the new password' );
			asc_assert( is_array( $extras['preflight'] ) && 'skipped' === $extras['preflight']['status'], 'pre-flight did not run' );
			asc_assert( is_string( $extras['download_url'] ) && '' !== $extras['download_url'], 'no one-time download URL' );
			asc_assert( $extras['download_ttl'] > 0, 'download TTL' );
		} finally {
			asc_it_delete_user( $user );
		}
	}
);

asc_it(
	'admin ux: overview never calls GitHub while rendering (UX-23)',
	function () {
		$key    = AI_Site_Connector_Updater::TRANSIENT_KEY;
		$cached = get_site_transient( $key );
		delete_site_transient( $key );
		$urls  = array();
		$block = function ( $pre, $args, $url ) use ( &$urls ) {
			unset( $pre, $args );
			$urls[] = $url;
			return new WP_Error( 'asc_it_offline', 'HTTP blocked by the test.' );
		};
		$before = time();
		try {
			$html = asc_it_with_filter(
				'pre_http_request',
				$block,
				function () {
					return asc_it_render_admin_tab( 'overview' );
				},
				10,
				3
			);
		} finally {
			foreach ( (array) _get_cron_array() as $ts => $hooks ) {
				if ( $ts >= $before - 1 && $ts <= time() + 1 && isset( $hooks[ AI_Site_Connector_Updater::CRON_HOOK ] ) ) {
					wp_unschedule_event( $ts, AI_Site_Connector_Updater::CRON_HOOK );
				}
			}
			if ( false !== $cached ) {
				set_site_transient( $key, $cached, AI_Site_Connector_Updater::TRANSIENT_TTL );
			}
		}
		foreach ( $urls as $url ) {
			asc_assert( false === strpos( $url, 'github' ), 'overview requested ' . $url . ' while rendering' );
		}
		if ( ! AI_Site_Connector_Updater::is_disabled() ) {
			asc_assert( false !== strpos( $html, 'Checking in the background' ), 'no queued-check status on the Updates card' );
		}
	}
);

asc_it(
	'admin ux: admin-perspective results are labelled and link to Access Preview (UX-28)',
	function () {
		$preview = 'tab=credentials#asc-access-preview';
		$api     = asc_it_render_admin_tab( 'api' );
		asc_assert( false !== strpos( $api, 'Try it runs as your administrator account, not as the AI user.' ), 'API Explorer does not say it runs as the admin' );
		asc_assert( false !== strpos( $api, $preview ), 'API Explorer does not link to Access Preview' );

		$conn = asc_it_with_filter(
			'pre_http_request',
			function () {
				return new WP_Error( 'asc_it_offline', 'HTTP blocked by the test.' );
			},
			function () {
				return asc_it_render_admin_tab( 'connection' );
			}
		);
		asc_assert( false === strpos( $conn, 'Status for you' ), 'old ambiguous column label is still shown' );
		asc_assert( false !== strpos( $conn, 'Allowed for you (admin, not the AI user)' ), 'tool status column is not labelled as the admin view' );
		asc_assert( false !== strpos( $conn, 'asc_op=rest%3Apurge_cache' ) || false !== strpos( $conn, 'asc_op=rest:purge_cache' ), 'no per-tool Access Preview link' );
	}
);

asc_it(
	'admin ux: credentials table shows scopes, IP allowlist and expiry (UX-18)',
	function () {
		$user = asc_it_user( AI_SITE_CONNECTOR_OPERATOR_ROLE );
		try {
			list( , $item ) = WP_Application_Passwords::create_new_application_password( $user, array( 'name' => 'asc-it-restricted' ) );
			$expires        = time() + 2 * DAY_IN_SECONDS;
			AI_Site_Connector_App_Password_Meta::set_extras(
				$user,
				$item['uuid'],
				array(
					'scopes'       => array( array( 'method' => 'GET', 'route' => '/wp/v2/posts' ) ),
					'ip_allowlist' => array( '192.0.2.0/24' ),
					'expires_at'   => $expires,
				)
			);
			$html = asc_it_render_admin_tab( 'credentials' );
		} finally {
			asc_it_delete_user( $user );
		}
		asc_assert( false !== strpos( $html, '<th>Route scopes</th>' ), 'no Route scopes column' );
		asc_assert( false !== strpos( $html, '<th>IP allowlist</th>' ), 'no IP allowlist column' );
		asc_assert( false !== strpos( $html, '<th>Expires</th>' ), 'no Expires column' );
		asc_assert( false !== strpos( $html, '<code>GET /wp/v2/posts</code>' ), 'scope not shown' );
		asc_assert( false !== strpos( $html, '<code>192.0.2.0/24</code>' ), 'CIDR not shown' );
		// R5UX-17: same site date/time formats as Created and Last used.
		asc_assert( false !== strpos( $html, '<time datetime="' . gmdate( DATE_ATOM, $expires ) . '">' . esc_html( AI_Site_Connector_Admin_Page::format_local_time( $expires ) ) . '</time>' ), 'expiry not shown in site format and time' );
		asc_assert( false !== strpos( $html, 'Expires soon' ), 'expiring password not flagged' );
	}
);

asc_it(
	'admin ux: the connection-pack flash is stored encrypted and still renders once (UX-19, SEC-11)',
	function () {
		$key   = AI_Site_Connector_Admin_Page::FLASH_OPTION . '_secret_' . get_current_user_id();
		$extra = array(
			'connection_pack' => array(
				'username'             => 'asc_it_flash_user',
				'application_password' => 'TEST_FAKE_KEY',
			),
		);
		AI_Site_Connector_Admin_Page::flash_public( 'Application Password generated.', 'success', $extra );
		$stored = get_transient( $key );
		asc_assert( is_array( $stored ) && ! isset( $stored['extra'] ) && ! empty( $stored['extra_sealed'] ), 'flash extras are not sealed' );
		asc_assert( false === strpos( serialize( $stored ), 'TEST_FAKE_KEY' ), 'plaintext password in the flash transient' );

		$html = asc_it_render_admin_tab( 'docs' );
		asc_assert( false !== strpos( $html, 'TEST_FAKE_KEY' ), 'pack not rendered after the redirect' );
		asc_assert( false === get_transient( $key ), 'flash survived its first render' );
	}
);

asc_it(
	'admin ux: audit times and Since/Until days use the site timezone (UX-22)',
	function () {
		$old_tz = get_option( 'timezone_string' );
		update_option( 'timezone_string', 'Pacific/Kiritimati' ); // UTC+14: the local day differs from the UTC day.
		$marker = 'asc_it_ux22_' . strtolower( wp_generate_password( 6, false ) );
		// Local day before and after the write: a run crossing local midnight (10:00 UTC) still brackets the row.
		$since_local = wp_date( 'Y-m-d' );
		AI_Site_Connector_Audit_Log::record( $marker, array( 'message' => 'UX-22 fixture' ) );
		$until_local = wp_date( 'Y-m-d' );
		$_GET['filter_action'] = $marker;
		$_GET['filter_since']  = $since_local;
		$_GET['filter_until']  = $until_local;
		try {
			$html = asc_it_render_admin_tab( 'audit' );
		} finally {
			unset( $_GET['filter_action'], $_GET['filter_since'], $_GET['filter_until'] );
			update_option( 'timezone_string', $old_tz );
		}
		asc_assert( false !== strpos( $html, '<code>' . $marker . '</code>' ), 'a row from today (site time) is missing from today\'s Since/Until filter' );
		asc_assert( false !== strpos( $html, 'Pacific/Kiritimati' ), 'site timezone not named on the audit screen' );
		asc_assert( false === strpos( $html, ' UTC</td>' ), 'audit rows still print raw UTC' );
		asc_assert( 1 === preg_match( '#<time datetime="\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z"#', $html ), 'audit rows lack a machine-readable UTC datetime' );
	}
);

asc_it(
	'admin ux: grouped tab nav marks only the current tab with aria-current (UX-26)',
	function () {
		$html = asc_it_render_admin_tab( 'audit' );
		asc_assert( false !== strpos( $html, '<nav class="nav-tab-wrapper asc-nav"' ), 'tab nav is not a nav landmark' );
		asc_assert( false === strpos( $html, '<h2 class="nav-tab-wrapper">' ), 'old h2 tab strip still rendered' );
		asc_assert_same( 1, substr_count( $html, 'aria-current="page"' ), 'exactly one tab should carry aria-current' );
		asc_assert( 1 === preg_match( '#<a href="[^"]*tab=audit[^"]*" class="nav-tab nav-tab-active" aria-current="page">#', $html ), 'Audit Log tab is not the current page' );
		asc_assert_same( 3, substr_count( $html, 'class="asc-nav-group"' ), 'expected three labelled tab groups' );
	}
);

asc_it(
	'admin ux: explorer route summaries come from the tools catalog, not an argument (UX-29)',
	function () {
		$rows = array();
		foreach ( AI_Site_Connector_API_Explorer::discoverable_routes() as $row ) {
			$rows[ $row['route'] ] = $row['description'];
		}
		asc_assert_same( 'Plugin health check', isset( $rows['/ai-site-connector/v1/health'] ) ? $rows['/ai-site-connector/v1/health'] : null, '/health summary' );
		$page = '/ai-site-connector/v1/export/page/(?P<id>\d+)';
		asc_assert( isset( $rows[ $page ] ) && '' !== $rows[ $page ], 'templated route has a catalog summary' );
		$server = rest_get_server()->get_routes();
		foreach ( $rows as $route => $description ) {
			foreach ( isset( $server[ $route ] ) ? $server[ $route ] : array() as $handler ) {
				foreach ( isset( $handler['args'] ) && is_array( $handler['args'] ) ? $handler['args'] : array() as $arg ) {
					if ( ! empty( $arg['description'] ) && '' !== $description ) {
						asc_assert( $arg['description'] !== $description, "{$route} shows an argument description as its summary" );
					}
				}
			}
		}
	}
);

asc_it(
	'admin ux: explorer allowlist stops at a path boundary (SEC2-24)',
	function () {
		foreach ( array( '/wp/v2/posts-foo', '/ai-site-connector-pro/v1/x', '/ai-site-connector/v1-pro/x' ) as $route ) {
			$check = AI_Site_Connector_API_Explorer::check_request( 'GET', $route, false );
			asc_assert( is_wp_error( $check ) && 'asc_explorer_not_allowed' === $check->get_error_code(), "{$route} must not be dispatched" );
		}
		asc_assert_same( true, AI_Site_Connector_API_Explorer::check_request( 'GET', '/wp/v2/posts/1', false ), 'child route still allowed' );
	}
);

asc_it(
	'admin ux: connection prompt pairs the AI user login, not the signed-in admin, with the password (R5UX-03)',
	function () {
		$admin_login = wp_get_current_user()->user_login;
		$ai_user     = asc_it_user( AI_SITE_CONNECTOR_OPERATOR_ROLE );
		try {
			$ai_login = get_userdata( $ai_user )->user_login;
			$expected = AI_Site_Connector_Admin_Connection::prompt_username();
			// Other cases may leave AI users behind; the sole-user pick is
			// only checked when this fixture is the only one.
			if ( array( $ai_user ) === AI_Site_Connector_Onboarding::ai_user_ids() ) {
				asc_assert_same( $ai_login, $expected, 'sole AI user not chosen for the prompt' );
			}
			asc_assert( $admin_login !== $expected, 'prompt names the signed-in admin' );

			$html = asc_it_render_admin_tab( 'connection' );
			asc_assert( false !== strpos( $html, "\nUsername: " . esc_html( $expected ) . "\n" ), 'prompt does not use the AI login' );
			asc_assert( false === strpos( $html, "\nUsername: " . esc_html( $admin_login ) . "\n" ), 'prompt uses the admin login' );
			// R50UX-01: the prompt goes into chat, so it never asks for the password there.
			asc_assert( false === strpos( $html, 'APPLICATION_PASSWORD' ), 'prompt asks for the Application Password' );
			asc_assert( false === strpos( $html, 'replacing the password placeholder' ), 'card tells the admin to paste the password into chat' );
		} finally {
			asc_it_delete_user( $ai_user );
		}
	}
);

asc_it(
	'admin ux: Connection tab shows the last request in site time with the raw value in datetime (R5UX-16)',
	function () {
		$key  = AI_Site_Connector_REST_Controller::LAST_REQUEST_OPTION;
		$prev = get_option( $key, null );
		try {
			$ts = 1796430600;
			update_option( $key, gmdate( 'c', $ts ), false );
			$html = asc_it_render_admin_tab( 'connection' );
			asc_assert(
				false !== strpos( $html, '<span class="asc-badge asc-ok"><time datetime="' . gmdate( DATE_ATOM, $ts ) . '">' . esc_html( AI_Site_Connector_Admin_Page::format_local_time( $ts ) ) . '</time></span>' ),
				'last request not shown in site format with a time element'
			);

			update_option( $key, 'not a date', false );
			$html = asc_it_render_admin_tab( 'connection' );
			asc_assert( false !== strpos( $html, '<span class="asc-badge asc-ok">not a date</span>' ), 'invalid last request not shown raw' );

			delete_option( $key );
			$html = asc_it_render_admin_tab( 'connection' );
			asc_assert( false !== strpos( $html, 'None yet (no successful signed-in request' ), 'empty last request not shown as None yet' );
		} finally {
			if ( null === $prev ) {
				delete_option( $key );
			} else {
				update_option( $key, $prev, false );
			}
		}
	}
);

asc_it(
	'admin ux: explorer GET forwards query arguments to the REST request (R5UX-24)',
	function () {
		$seen = null;
		$spy  = static function ( $result, $server, $request ) use ( &$seen ) {
			if ( '/wp/v2/posts' === $request->get_route() ) {
				$seen = $request->get_query_params();
			}
			return $result;
		};
		$die  = static function () {
			return static function () {
				throw new RuntimeException( 'asc_r5ux24_response' );
			};
		};
		// phpcs:ignore WordPress.Security.NonceVerification -- Test fixture; the handler verifies the supplied nonce.
		$saved_post    = $_POST;
		$saved_request = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Test fixture.
		add_filter( 'rest_pre_dispatch', $spy, 10, 3 );
		add_filter( 'wp_die_ajax_handler', $die );
		add_filter( 'wp_die_handler', $die );
		add_filter( 'wp_doing_ajax', '__return_true' );
		ob_start();
		try {
			$_POST    = array(
				'nonce'  => wp_create_nonce( AI_Site_Connector_API_Explorer::NONCE ),
				'method' => 'GET',
				'route'  => '/wp/v2/posts',
				'query'  => 'per_page=1&search=asc-r5ux24&_wpnonce=TEST_FAKE_NONCE',
			);
			$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test fixture; the handler verifies the nonce.
			AI_Site_Connector_API_Explorer::handle_ajax();
		} catch ( RuntimeException $e ) {
			if ( 'asc_r5ux24_response' !== $e->getMessage() ) {
				throw $e;
			}
		} finally {
			ob_end_clean();
			$_POST    = $saved_post;
			$_REQUEST = $saved_request;
			remove_filter( 'rest_pre_dispatch', $spy, 10 );
			remove_filter( 'wp_die_ajax_handler', $die );
			remove_filter( 'wp_die_handler', $die );
			remove_filter( 'wp_doing_ajax', '__return_true' );
		}
		asc_assert_same( array( 'per_page' => '1', 'search' => 'asc-r5ux24' ), $seen, 'query arguments not forwarded, or a reserved key leaked' );
		$rows = AI_Site_Connector_Audit_Log::recent( 1, array( 'action' => 'api_explorer_used' ) );
		asc_assert( ! empty( $rows ), 'no audit row for the explorer request' );
		asc_assert( false !== strpos( (string) $rows[0]->message, 'GET /wp/v2/posts with query arguments per_page, search ' ), 'audit row does not name the query arguments' );
		asc_assert( false === strpos( (string) $rows[0]->message, '&amp;' ), 'audit row stores an HTML entity' );
		asc_assert( false === strpos( (string) $rows[0]->message, 'asc-r5ux24' ), 'audit row records a query value' );
	}
);

asc_it(
	'admin ux: blocked Application Passwords are not reported as missing (R57UX-04)',
	function () {
		$user = asc_it_user( AI_SITE_CONNECTOR_OPERATOR_ROLE );
		try {
			WP_Application_Passwords::create_new_application_password( $user, array( 'name' => 'asc-it-r57ux04' ) );
			list( $creds, $steps ) = asc_it_with_filter(
				'wp_is_application_passwords_available',
				'__return_false',
				static function () {
					return array( asc_it_render_admin_tab( 'credentials' ), asc_it_render_admin_tab( 'onboarding' ) );
				}
			);
			$after = asc_it_render_admin_tab( 'credentials' );
		} finally {
			asc_it_delete_user( $user );
		}
		$text = esc_html( AI_Site_Connector_Onboarding::app_passwords_blocked_text() );
		asc_assert( false === strpos( $creds, 'No Application Passwords found' ), 'blocked passwords reported as missing' );
		asc_assert( false !== strpos( $creds, '<p>' . $text . '</p>' ), 'Credentials does not say passwords are blocked' );
		asc_assert( 1 === preg_match( '#4\. Generate a connection pack</strong>\s*<p class="description">' . preg_quote( $text, '#' ) . '</p>#', $steps ), 'step 4 does not say passwords are blocked' );
		asc_assert( false !== strpos( $after, 'asc-it-r57ux04' ), 'stored password not listed once unblocked' );
		asc_assert( false === strpos( $after, $text ), 'blocked text shown while available' );
	}
);

/**
 * Post the Generate form the way admin-post.php does and stop at the redirect.
 *
 * @param array<string, string> $fields Form fields.
 */
function asc_it_r57ux06_generate( array $fields ) {
	// phpcs:ignore WordPress.Security.NonceVerification -- Test fixture; the handler verifies the supplied nonce.
	$saved_post    = $_POST;
	$saved_request = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Test fixture.
	$redirect      = static function () {
		throw new RuntimeException( 'asc_r57ux06_redirect' );
	};
	add_filter( 'ai_site_connector_skip_preflight', '__return_true' );
	add_filter( 'wp_redirect', $redirect, PHP_INT_MIN );
	try {
		$_POST    = $fields + array( AI_Site_Connector_Admin_Page::NONCE_FIELD => wp_create_nonce( 'ai_site_connector_generate_password' ) );
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test fixture.
		AI_Site_Connector_Admin_App_Passwords::handle_generate_password();
	} catch ( RuntimeException $e ) {
		if ( 'asc_r57ux06_redirect' !== $e->getMessage() ) {
			throw $e;
		}
	} finally {
		remove_filter( 'ai_site_connector_skip_preflight', '__return_true' );
		remove_filter( 'wp_redirect', $redirect, PHP_INT_MIN );
		$_POST    = $saved_post;
		$_REQUEST = $saved_request;
	}
}

asc_it(
	'admin ux: sending one Generate form twice creates one password and keeps its pack (R57UX-06)',
	function () {
		$user  = asc_it_user( 'editor' );
		$flash = AI_Site_Connector_Admin_Page::FLASH_OPTION . '_' . get_current_user_id();
		$pack  = AI_Site_Connector_Admin_Page::FLASH_OPTION . '_secret_' . get_current_user_id();
		$token = AI_Site_Connector_Admin_App_Passwords::FORM_TOKEN_FIELD;
		try {
			delete_transient( $flash );
			delete_transient( $pack );
			$html = asc_it_render_admin_tab( 'credentials' );
			asc_assert( 1 === preg_match( '#name="' . $token . '" value="([0-9a-f-]{36})"#', $html, $m ), 'form carries no one-time token' );
			$post = array(
				'ai_user_id'  => (string) $user,
				'ai_app_name' => AI_Site_Connector_Application_Passwords::suggested_name(),
				$token        => $m[1],
			);

			asc_it_r57ux06_generate( $post );
			$first = get_transient( $pack );
			asc_assert( is_array( $first ) && 'success' === $first['type'], 'first submission did not generate' );
			asc_assert_same( 1, count( WP_Application_Passwords::get_user_application_passwords( $user ) ), 'first submission' );

			// R59UX-01: neither does a form in another tab, while the pack is unread.
			asc_it_r57ux06_generate( array_merge( $post, array( $token => wp_generate_uuid4() ) ) );
			$other = get_transient( $flash );
			asc_assert_same( 1, count( WP_Application_Passwords::get_user_application_passwords( $user ) ), 'another form minted over an unread pack' );
			asc_assert( is_array( $other ) && 'error' === $other['type'], 'the refused form is not explained' );
			asc_assert_same( $first, get_transient( $pack ), 'another form replaced the unread pack' );

			// The second click: no new password, and the unread pack survives.
			asc_it_r57ux06_generate( $post );
			asc_assert_same( 1, count( WP_Application_Passwords::get_user_application_passwords( $user ) ), 'repeat submission minted again' );
			$kept   = AI_Site_Connector_Admin_Page::consume_secret_flash();
			$stored = WP_Application_Passwords::get_user_application_passwords( $user );
			asc_assert( is_array( $kept ) && 'success' === $kept['type'] && ! empty( $kept['extra']['connection_pack']['application_password'] ), 'repeat submission lost the connection pack' );
			asc_assert( wp_check_password( str_replace( ' ', '', $kept['extra']['connection_pack']['application_password'] ), $stored[0]['password'] ) || ( function_exists( 'wp_verify_fast_hash' ) && wp_verify_fast_hash( str_replace( ' ', '', $kept['extra']['connection_pack']['application_password'] ), $stored[0]['password'] ) ), 'the kept pack is not the first password' );

			// The pack was just read (as a page load does); resent with the
			// Back button, the form is refused with a reason.
			asc_it_r57ux06_generate( $post );
			$late = get_transient( $flash );
			asc_assert_same( 1, count( WP_Application_Passwords::get_user_application_passwords( $user ) ), 'late repeat minted again' );
			asc_assert( is_array( $late ) && 'error' === $late['type'] && false !== strpos( $late['msg'], 'already submitted' ), 'late repeat not explained' );

			// A freshly rendered form may create another one.
			$post[ $token ] = wp_generate_uuid4();
			asc_it_r57ux06_generate( $post );
			asc_assert_same( 2, count( WP_Application_Passwords::get_user_application_passwords( $user ) ), 'new form did not generate' );
		} finally {
			delete_transient( $flash );
			delete_transient( $pack );
			AI_Site_Connector_Admin_Form_State::take( 'generate' );
			asc_it_delete_user( $user );
		}
	}
);
