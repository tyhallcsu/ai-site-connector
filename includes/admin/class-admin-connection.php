<?php
/**
 * Connection Test tab: REST reachability test and live sign-in check.
 *
 * Tab renderer of AI_Site_Connector_Admin_Page (QAL-11). The facade keeps
 * a delegating wrapper for every public method; shared helpers (nonce
 * fields, flash notices, tab URLs) stay on the facade.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Admin_Connection {

	public static function handle_test_rest() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_test_rest', AI_Site_Connector_Admin_Page::NONCE_FIELD );

		// Internal REST dispatch — runs in-process with the current admin's
		// capabilities. No HTTP loopback, no $_COOKIE forwarding, no WAF/SSL surprises.
		$req = new WP_REST_Request( 'GET', '/wp/v2/users/me' );
		$res = rest_do_request( $req );

		if ( is_wp_error( $res ) ) {
			AI_Site_Connector_Admin_Page::flash_public(
				sprintf(
					/* translators: %s: error message. */
					__( 'REST test failed: %s', 'ai-site-connector' ),
					$res->get_error_message()
				),
				'error'
			);
		} else {
			$code = $res->get_status();
			$msg  = sprintf(
				/* translators: %d: HTTP status code. */
				__( 'REST test (internal dispatch) responded with HTTP %d.', 'ai-site-connector' ),
				$code
			);
			AI_Site_Connector_Admin_Page::flash_public( $msg, $code < 400 ? 'success' : 'error' );
		}
		// Return to whichever tab hosts the form that started the test.
		$return_tab = isset( $_POST['return_tab'] ) ? sanitize_key( wp_unslash( $_POST['return_tab'] ) ) : '';
		AI_Site_Connector_Admin_Page::redirect_back_public( self::allowed_return_tab( $return_tab, array( 'overview', 'connection' ), 'overview' ) );
	}

	/**
	 * Flash message for a live sign-in check result (R25QA-02: kept separate
	 * so the composed text, hint included, is covered by a unit test).
	 *
	 * @param string $user_login Login of the user the check signed in as.
	 * @param array  $result     credential_round_trip() result.
	 * @return string
	 */
	public static function live_signin_message( $user_login, array $result ) {
		// Say what became of the temporary password only when it is known (R57UX-03).
		$revocation = isset( $result['revocation'] ) ? $result['revocation'] : '';
		$suffix     = '';
		if ( 'revoked' === $revocation ) {
			$suffix = ' ' . __( 'The temporary password was revoked.', 'ai-site-connector' );
		} elseif ( 'failed' === $revocation ) {
			$suffix = ' ' . __( 'The temporary password could not be revoked and may still work: revoke "AI Site Connector live check" for this user on the Credentials tab.', 'ai-site-connector' );
		}
		if ( 'pass' === $result['status'] ) {
			return sprintf(
				/* translators: %s: user login. */
				__( 'Live sign-in check passed for %s: the REST API accepted an Application Password over HTTP (HTTP 200).', 'ai-site-connector' ),
				$user_login
			) . $suffix;
		}
		if ( 'skipped' === $result['status'] ) {
			return sprintf(
				/* translators: %s: why the check was skipped and what to do. */
				__( 'Live sign-in check skipped: %s', 'ai-site-connector' ),
				$result['hint']
			);
		}
		return sprintf(
			/* translators: 1: user login, 2: HTTP status or error code, 3: hint. */
			__( 'Live sign-in check failed for %1$s (%2$s). %3$s', 'ai-site-connector' ),
			$user_login,
			(string) $result['code'],
			$result['hint']
		) . $suffix;
	}

	/**
	 * Restrict a posted return tab to the tabs that host the form.
	 *
	 * @param string   $requested Sanitized tab key from the request.
	 * @param string[] $allowed   Tab keys the form can be submitted from.
	 * @param string   $fallback  Tab used for anything else.
	 * @return string
	 */
	public static function allowed_return_tab( $requested, array $allowed, $fallback ) {
		return in_array( $requested, $allowed, true ) ? $requested : $fallback;
	}

	/**
	 * Connection Test → "Run live sign-in check" (#106): signs in over HTTP
	 * as the chosen user with a temporary Application Password that is
	 * revoked immediately, like `wp ai-connector self-test --username`.
	 */
	public static function handle_live_signin_check() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_live_signin_check', AI_Site_Connector_Admin_Page::NONCE_FIELD );
		$user_id = isset( $_POST['ai_user_id'] ) ? (int) $_POST['ai_user_id'] : 0;
		// Any user of this site the admin may manage, not only the first 200
		// logins (R17UX-01); authorize_target() below still applies.
		$user = AI_Site_Connector_User_Manager::is_pickable( $user_id ) ? get_userdata( $user_id ) : false;
		// R24UX-02: come back with the search that listed the user, and the
		// tested user preselected, so a failed check can be run again.
		$search = isset( $_POST[ AI_Site_Connector_Admin_App_Passwords::USER_SEARCH_PARAM ] ) ? sanitize_text_field( wp_unslash( $_POST[ AI_Site_Connector_Admin_App_Passwords::USER_SEARCH_PARAM ] ) ) : '';
		$back   = '' !== $search ? array( AI_Site_Connector_Admin_App_Passwords::USER_SEARCH_PARAM => $search ) : array();
		// R26UX-02: say the admin may not manage this user, not that none was chosen.
		if ( $user && is_wp_error( AI_Site_Connector_Application_Passwords::authorize_target( $user_id ) ) ) {
			AI_Site_Connector_Admin_Page::flash_public(
				sprintf(
					/* translators: %s: user login. */
					__( 'You may not run the live sign-in check as %s: you are not allowed to manage that user\'s Application Passwords. Choose another user.', 'ai-site-connector' ),
					$user->user_login
				),
				'error'
			);
			AI_Site_Connector_Admin_Page::redirect_back_public( 'connection', $back );
		}
		if ( ! $user ) {
			AI_Site_Connector_Admin_Page::flash_public( __( 'Choose a user for the live sign-in check.', 'ai-site-connector' ), 'error' );
			AI_Site_Connector_Admin_Page::redirect_back_public( 'connection', $back );
		}
		$back['ai_user'] = (int) $user->ID;
		$result = AI_Site_Connector_Diagnostics::credential_round_trip( $user );
		$message = self::live_signin_message( $user->user_login, $result );
		$types = array(
			'pass'    => 'success',
			'skipped' => 'warning',
		);
		$type = isset( $types[ $result['status'] ] ) ? $types[ $result['status'] ] : 'error';
		if ( 'success' === $type && isset( $result['revocation'] ) && 'failed' === $result['revocation'] ) {
			$type = 'warning'; // A credential may still be live.
		}
		AI_Site_Connector_Admin_Page::flash_public( $message, $type );
		AI_Site_Connector_Admin_Page::redirect_back_public( 'connection', $back );
	}

	/**
	 * The user a "Find another user" search found, to preselect in the live
	 * sign-in check (R24UX-02): the search's only match among the users
	 * the check would accept (R29UX-01), asked of the database with the
	 * picker's own search so collation rules agree. None when the term
	 * matches no such user or several.
	 *
	 * @param string $search Search term.
	 * @return int User ID, or 0.
	 */
	public static function search_hit_id( $search ) {
		return (int) AI_Site_Connector_Admin_App_Passwords::user_search_result( $search )['hit'];
	}

	/** Markup allowed in a formatted timestamp: <time datetime>. */
	const TIME_TAGS = array( 'time' => array( 'datetime' => true ) );

	/**
	 * "Last successful request" for the Connection tab (R5UX-16).
	 *
	 * The option holds gmdate( 'c' ). Shows it in the site timezone and
	 * date/time formats (UX-22), with the raw ISO-8601 value in a
	 * <time datetime> attribute.
	 *
	 * @param mixed $iso Stored option value.
	 * @return string HTML. Empty for an empty value; the escaped raw value when it does not parse.
	 */
	public static function last_request_html( $iso ) {
		$iso = is_scalar( $iso ) ? trim( (string) $iso ) : '';
		if ( '' === $iso ) {
			return '';
		}
		$dt     = DateTimeImmutable::createFromFormat( DATE_ATOM, $iso );
		$errors = DateTimeImmutable::getLastErrors();
		if ( ! $dt || ( is_array( $errors ) && ( $errors['warning_count'] > 0 || $errors['error_count'] > 0 ) ) ) {
			return esc_html( $iso );
		}
		return '<time datetime="' . esc_attr( $dt->setTimezone( new DateTimeZone( 'UTC' ) )->format( DATE_ATOM ) ) . '">'
			. esc_html( AI_Site_Connector_Admin_Page::format_local_time( $dt->getTimestamp() ) )
			. '</time>';
	}

	/** Placeholder used in the agent prompt when no single AI user is known. */
	const PROMPT_USERNAME_PLACEHOLDER = 'AI_USERNAME';

	/**
	 * Login to show in the copy-paste agent prompt (R5UX-03).
	 *
	 * The prompt pairs this login with an Application Password, so it must
	 * be the AI user the password belongs to, never the signed-in admin.
	 * Uses the only AI user (AI Site Operator role or created by the Setup
	 * Wizard); with several, the only one that has an Application Password.
	 * Otherwise returns PROMPT_USERNAME_PLACEHOLDER.
	 *
	 * @return string
	 */
	public static function prompt_username() {
		if ( ! class_exists( 'AI_Site_Connector_Onboarding' ) ) {
			return self::PROMPT_USERNAME_PLACEHOLDER;
		}
		$candidates = array();
		foreach ( AI_Site_Connector_Onboarding::ai_user_ids() as $user_id ) {
			$user = get_userdata( (int) $user_id );
			if ( ! $user ) {
				continue;
			}
			$candidates[] = array(
				'login'        => (string) $user->user_login,
				'has_password' => class_exists( 'AI_Site_Connector_Application_Passwords' )
					&& ! empty( AI_Site_Connector_Application_Passwords::list_for_user( (int) $user_id ) ),
			);
		}
		return self::select_prompt_username( $candidates );
	}

	/**
	 * Pick the prompt login from AI-user candidates.
	 *
	 * @param array<int, array{login:string, has_password:bool}> $candidates AI users.
	 * @return string Login, or PROMPT_USERNAME_PLACEHOLDER when ambiguous or empty.
	 */
	public static function select_prompt_username( array $candidates ) {
		if ( 1 === count( $candidates ) ) {
			return $candidates[0]['login'];
		}
		$with_password = array_values(
			array_filter(
				$candidates,
				static function ( $c ) {
					return ! empty( $c['has_password'] );
				}
			)
		);
		if ( 1 === count( $with_password ) ) {
			return $with_password[0]['login'];
		}
		return self::PROMPT_USERNAME_PLACEHOLDER;
	}

	/**
	 * Connection check row for the kill switch (R18UX-01), shown only while
	 * it is on: it is the reason every tool below shows Denied.
	 *
	 * @return array{label:string, ok:bool, ok_label:string, bad_label:string}
	 */
	public static function kill_switch_check() {
		return array(
			'label'     => __( 'Connector switch', 'ai-site-connector' ),
			'ok'        => false,
			'ok_label'  => '',
			'bad_label' => __( 'DISABLED with WP-CLI — plugin routes and MCP return 503 and every tool is denied', 'ai-site-connector' ),
		);
	}

	/**
	 * Failure label for the "Application Passwords available" check row.
	 *
	 * Names the cause the Overview notice, Get Started step 1 and the
	 * Credentials tab name for the same state: the blocking security
	 * plugin's own message (Wordfence, AIOS, ...), or WordPress core on a
	 * plain-HTTP site whose environment type is not "local", through
	 * AI_Site_Connector_Onboarding::plain_http_app_passwords_cause(). Only
	 * an unknown cause falls back to security plugins and filters (R41UX-01).
	 *
	 * @param array|null $blocker       AI_Site_Connector_Plugin::app_passwords_blocker().
	 * @param bool       $core_http_off AI_Site_Connector_Plugin::app_passwords_off_over_plain_http().
	 * @param bool       $http_allowed  AI_Site_Connector_Plugin::require_https().
	 * @return string
	 */
	public static function app_passwords_unavailable_label( $blocker, $core_http_off, $http_allowed ) {
		if ( is_array( $blocker ) && ! empty( $blocker['message'] ) ) {
			return sprintf(
				/* translators: %s: why a security plugin blocks Application Passwords, e.g. "Wordfence is blocking Application Passwords: ...". */
				__( 'No — %s See Overview for the fix.', 'ai-site-connector' ),
				$blocker['message']
			);
		}
		if ( $core_http_off ) {
			return sprintf(
				/* translators: %s: why WordPress turns Application Passwords off on a plain-HTTP site. */
				__( 'No — %s See Credentials for the fix.', 'ai-site-connector' ),
				AI_Site_Connector_Onboarding::plain_http_app_passwords_cause( $http_allowed )
			);
		}
		return __( 'No (security plugin or filter disabled them)', 'ai-site-connector' );
	}

	/**
	 * Connection Test tab — verifies every link in the MCP chain and shows
	 * pass/fail badges plus a copyable Claude/Codex agent prompt.
	 */
	public static function render_connection_test() {
		$diag = AI_Site_Connector_Diagnostics::generate();
		// R5UX-16: site timezone and formats, raw ISO value kept in <time datetime>.
		$last  = self::last_request_html( get_option( AI_Site_Connector_REST_Controller::LAST_REQUEST_OPTION, '' ) );
		$tools = AI_Site_Connector_REST_Controller::tools_catalog();
		$user  = wp_get_current_user();
		$base  = trailingslashit( rest_url() ) . AI_SITE_CONNECTOR_REST_NAMESPACE;
		// R22UX-03: the MCP endpoint is the /mcp route, not the namespace root.
		$mcp_url = rest_url( AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp' );
		// R5UX-03: the prompt names the AI user, never the signed-in admin.
		$ai_login = self::prompt_username();

		$checks = array(
			array(
				'label'   => __( 'HTTPS', 'ai-site-connector' ),
				'ok'      => (bool) $diag['wordpress']['https'],
				'ok_label'  => __( 'Enabled', 'ai-site-connector' ),
				'bad_label' => AI_Site_Connector_Admin_App_Passwords::plain_http_label( AI_Site_Connector_Plugin::require_https() ),
			),
			array(
				'label'   => __( 'REST API reachable', 'ai-site-connector' ),
				'ok'      => (bool) $diag['rest_mcp']['rest_reachable'],
				'ok_label'  => __( 'OK', 'ai-site-connector' ),
				'bad_label' => __( 'Not reachable', 'ai-site-connector' ),
			),
			array(
				'label'   => __( 'Application Passwords available', 'ai-site-connector' ),
				'ok'      => (bool) $diag['wordpress']['app_passwords_available'],
				'ok_label'  => __( 'Yes', 'ai-site-connector' ),
				'bad_label' => self::app_passwords_unavailable_label( AI_Site_Connector_Plugin::app_passwords_blocker(), AI_Site_Connector_Plugin::app_passwords_off_over_plain_http(), AI_Site_Connector_Plugin::require_https() ),
			),
			array(
				'label'   => __( 'Plugin REST routes registered', 'ai-site-connector' ),
				'ok'      => ! empty( $diag['rest_mcp']['registered_routes'] ),
				'ok_label'  => sprintf(
					/* translators: %d: number of MCP REST routes currently registered. */
					_n( '%d route', '%d routes', count( $diag['rest_mcp']['registered_routes'] ), 'ai-site-connector' ),
					count( $diag['rest_mcp']['registered_routes'] )
				),
				'bad_label' => __( 'No routes registered — plugin boot failed?', 'ai-site-connector' ),
			),
			array(
				'label'   => __( 'Read-only mode', 'ai-site-connector' ),
				'ok'      => ! $diag['rest_mcp']['read_only_mode'],
				'ok_label'  => __( 'Off (writes allowed by individual settings)', 'ai-site-connector' ),
				'bad_label' => __( 'ON — every non-read tool is currently denied', 'ai-site-connector' ),
			),
			array(
				'label'   => __( 'Last successful plugin API request (REST or MCP)', 'ai-site-connector' ),
				'ok'      => '' !== $last,
				'ok_label'  => '',
				'ok_html'   => $last,
				'bad_label' => __( 'None yet (no successful signed-in request to /ai-site-connector/v1/*)', 'ai-site-connector' ),
			),
		);
		// R18UX-01: the kill switch explains every other failure, so it goes first.
		if ( ! empty( $diag['rest_mcp']['disabled'] ) ) {
			array_unshift( $checks, self::kill_switch_check() );
		}
		?>
		<div class="asc-card">
			<h2><?php esc_html_e( 'Connection checks', 'ai-site-connector' ); ?></h2>
			<table class="asc-kv">
				<?php foreach ( $checks as $c ) : ?>
					<tr>
						<th><?php echo esc_html( $c['label'] ); ?></th>
						<td><?php echo ( $c['ok'] && isset( $c['ok_html'] ) ) ? '<span class="asc-badge asc-ok">' . wp_kses( $c['ok_html'], self::TIME_TAGS ) . '</span>' : wp_kses_post( AI_Site_Connector_Admin_Page::status_badge( (bool) $c['ok'], $c['ok_label'], $c['bad_label'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</table>
			<p class="description">
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: username, 2: comma-separated role list, 3: REST namespace root URL, 4: MCP endpoint URL */
						__( 'Signed in as %1$s (roles: %2$s). REST base: %3$s — MCP endpoint: %4$s', 'ai-site-connector' ),
						$user->user_login,
						AI_Site_Connector_Admin_Overview::role_labels( $user ),
						$base,
						$mcp_url
					)
				);
				?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="asc-inline-form">
				<?php AI_Site_Connector_Admin_Page::nonce_field( 'ai_site_connector_test_rest' ); ?>
				<input type="hidden" name="action" value="ai_site_connector_test_rest" />
				<input type="hidden" name="return_tab" value="connection" />
				<button type="submit" class="button button-secondary"><?php esc_html_e( 'Run REST self-test', 'ai-site-connector' ); ?></button>
			</form>
		</div>

		<div class="asc-card">
			<h2><?php esc_html_e( 'Live sign-in check', 'ai-site-connector' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Signs in over HTTP exactly as an AI tool does, using a temporary Application Password for the chosen user that is revoked immediately. It detects hosts, CDNs and security plugins that strip the Authorization header or block Basic auth, which the in-process REST self-test cannot see.', 'ai-site-connector' ); ?></p>
			<?php
			// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only search and preselection.
			$live_search = isset( $_GET[ AI_Site_Connector_Admin_App_Passwords::USER_SEARCH_PARAM ] ) ? sanitize_text_field( wp_unslash( $_GET[ AI_Site_Connector_Admin_App_Passwords::USER_SEARCH_PARAM ] ) ) : '';
			// R24UX-02: the user of the last check, set by handle_live_signin_check().
			$live_pick = isset( $_GET['ai_user'] ) ? absint( $_GET['ai_user'] ) : 0;
			// phpcs:enable WordPress.Security.NonceVerification.Recommended
			// R26UX-02: only users the check would accept (authorize_target()).
			// R31UX-01: list_candidate_users always adds the AI users
			// (Onboarding::ai_user_ids()), so one without a connector password
			// yet is listed too, as the search help text says.
			$live_users = AI_Site_Connector_Admin_App_Passwords::manageable_users( AI_Site_Connector_User_Manager::list_candidate_users( array_merge( AI_Site_Connector_User_Manager::credential_holder_ids(), array( $live_pick, get_current_user_id() ) ), $live_search ) );
			// R29UX-01: one search lookup feeds the preselect and the status line.
			$live_result = AI_Site_Connector_Admin_App_Passwords::user_search_result( $live_search );
			if ( ! $live_pick ) {
				$live_pick = (int) $live_result['hit'];
			}
			$live_result['selected'] = $live_result['hit'] && $live_result['hit'] === $live_pick;
			AI_Site_Connector_Admin_App_Passwords::render_user_search( 'connection', $live_search, array(), $live_result );
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php AI_Site_Connector_Admin_Page::nonce_field( 'ai_site_connector_live_signin_check' ); ?>
				<input type="hidden" name="action" value="ai_site_connector_live_signin_check" />
				<?php if ( '' !== $live_search ) : ?>
					<input type="hidden" name="<?php echo esc_attr( AI_Site_Connector_Admin_App_Passwords::USER_SEARCH_PARAM ); ?>" value="<?php echo esc_attr( $live_search ); ?>" />
				<?php endif; ?>
				<p>
					<label for="asc-live-user"><?php esc_html_e( 'Sign in as', 'ai-site-connector' ); ?></label>
					<select id="asc-live-user" name="ai_user_id" required>
						<option value=""><?php esc_html_e( '— Select a user —', 'ai-site-connector' ); ?></option>
						<?php foreach ( $live_users as $u ) : ?>
							<option value="<?php echo esc_attr( $u->ID ); ?>"<?php selected( $live_pick, (int) $u->ID ); ?>><?php echo esc_html( sprintf( '%s (id=%d)', $u->user_login, $u->ID ) ); ?></option>
						<?php endforeach; ?>
					</select>
					<button type="submit" class="button button-secondary"><?php esc_html_e( 'Run live sign-in check', 'ai-site-connector' ); ?></button>
				</p>
			</form>
		</div>

		<div class="asc-card">
			<h2><?php esc_html_e( 'Available tools', 'ai-site-connector' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Allow / deny state is per the Permissions tab. WP capability checks still apply on top.', 'ai-site-connector' ); ?></p>
<?php if ( ! empty( $diag['rest_mcp']['disabled'] ) ) : ?>
			<p class="description asc-kill-switch-tools"><strong><?php esc_html_e( 'Every tool shows Denied because the connector is disabled with WP-CLI. Run wp ai-connector enable --user=<administrator> to restore them.', 'ai-site-connector' ); ?></strong></p>
<?php endif; ?>
			<p class="description asc-admin-perspective">
				<strong><?php esc_html_e( 'This column shows what your own administrator account may run, not the AI user.', 'ai-site-connector' ); ?></strong>
				<?php esc_html_e( 'An AI credential can have a smaller role, route scopes, an IP allowlist or an expiry.', 'ai-site-connector' ); ?>
				<a href="<?php echo esc_url( AI_Site_Connector_Admin_Page::tab_url( 'credentials' ) . '#asc-access-preview' ); ?>"><?php esc_html_e( 'Check an AI credential in Effective access preview', 'ai-site-connector' ); ?></a>
			</p>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Tool', 'ai-site-connector' ); ?></th>
						<th><?php esc_html_e( 'Method', 'ai-site-connector' ); ?></th>
						<th><?php esc_html_e( 'Route', 'ai-site-connector' ); ?></th>
						<th><?php esc_html_e( 'Permission key', 'ai-site-connector' ); ?></th>
						<th><?php esc_html_e( 'Allowed for you (admin, not the AI user)', 'ai-site-connector' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $tools as $t ) : ?>
						<?php
						$allowed = AI_Site_Connector_REST_Controller::tool_permitted( $t );
						// R20UX-03: each repeated link names its tool for screen readers.
						/* translators: %s: tool name, e.g. site_info. */
						$check_label = sprintf( __( 'Check for an AI credential: %s', 'ai-site-connector' ), $t['name'] );
						?>
						<tr>
							<td><strong><?php echo esc_html( $t['name'] ); ?></strong><br><span class="description"><?php echo esc_html( $t['description'] ); ?></span></td>
							<td><code><?php echo esc_html( $t['method'] ); ?></code></td>
							<td><code><?php echo esc_html( $base . $t['route'] ); ?></code></td>
							<td><code><?php echo esc_html( $t['permission'] ); ?></code></td>
							<td>
								<?php echo wp_kses_post( AI_Site_Connector_Admin_Page::status_badge( (bool) $allowed, __( 'Allowed', 'ai-site-connector' ), __( 'Denied', 'ai-site-connector' ) ) ); ?>
								<br /><a href="<?php echo esc_url( AI_Site_Connector_Admin_Page::tab_url( 'credentials', array( 'asc_op' => 'rest:' . $t['name'] ) ) . '#asc-access-preview' ); ?>" aria-label="<?php echo esc_attr( $check_label ); ?>"><?php esc_html_e( 'Check for an AI credential', 'ai-site-connector' ); ?></a>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>

		<div class="asc-card">
			<h2 id="asc-agent-prompt-heading"><?php esc_html_e( 'Copy-paste Claude/Codex prompt', 'ai-site-connector' ); ?></h2>
			<p class="description"><?php esc_html_e( "First put the connection pack into your AI tool's private configuration (its MCP or connector settings), as in Get Started step 5. Then paste this prompt into the chat. It contains no secret: never paste the Application Password, the connection pack or an Authorization header into the chat.", 'ai-site-connector' ); ?></p>
			<pre class="asc-codeblock" data-copy tabindex="0" role="group" aria-labelledby="asc-agent-prompt-heading">You can manage this WordPress site via its AI Site Connector REST API.

Base URL: <?php echo esc_html( $base ); ?>

Username: <?php echo esc_html( $ai_login ); ?>

Auth: HTTP Basic with a WordPress Application Password, already set up in your client's private configuration. Use that configured client or a secret-backed HTTP helper. If none is available, stop and ask the operator to configure it privately. Never ask for the password in this chat.
<?php if ( self::PROMPT_USERNAME_PLACEHOLDER === $ai_login ) : ?>
Replace <?php echo esc_html( self::PROMPT_USERNAME_PLACEHOLDER ); ?> with the login of the WordPress user the Application Password belongs to (the AI user, not an administrator).
<?php endif; ?>

Available tools (gated by per-tool whitelist in wp-admin → Tools → AI Site Connector → Permissions):
<?php foreach ( $tools as $t ) :
echo '  - ' . esc_html( $t['name'] ) . '  (' . esc_html( $t['method'] ) . ' ' . esc_html( $t['route'] ) . ")\n";
endforeach; ?>

Probe the connection first by calling: GET <?php echo esc_html( $base ); ?>/tools

Never echo, log or commit the Application Password.</pre>
			<button type="button" class="button" data-asc-copy="prev" data-asc-js-only hidden><?php esc_html_e( 'Copy prompt', 'ai-site-connector' ); ?></button><?php AI_Site_Connector_Admin_Page::render_copy_status(); ?>
		</div>
		<?php
	}
}
