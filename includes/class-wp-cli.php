<?php
/**
 * WP-CLI commands.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_CLI' ) ) {
	return;
}

// Also required by ai-site-connector.php; here for callers that load this file alone.
require_once __DIR__ . '/cli/trait-cli-tool-commands.php';
// The --format=csv output neutraliser (R19SEC-01).
require_once __DIR__ . '/class-content-inventory.php';

class AI_Site_Connector_CLI {

	use AI_Site_Connector_CLI_Tool_Commands;

	/**
	 * Show plugin status / connectivity diagnostics.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector status
	 */
	public function status() {
		$user = wp_get_current_user();
		$rows = array(
			array( 'site_url',         home_url() ),
			array( 'rest_url',         rest_url() ),
			array( 'wp_version',       get_bloginfo( 'version' ) ),
			array( 'php_version',      PHP_VERSION ),
			array( 'is_https',         AI_Site_Connector_Plugin::is_https() ? 'yes' : 'no' ),
			array( 'app_passwords',    AI_Site_Connector_Plugin::app_passwords_available() ? 'available' : 'unavailable' ),
			array( 'rest_reachable',   AI_Site_Connector_Plugin::rest_reachable() ? 'yes' : 'no' ),
			array( 'plugin_version',   AI_SITE_CONNECTOR_VERSION ),
			array( 'connector',        AI_Site_Connector_Permissions::is_disabled() ? 'disabled' : 'enabled' ),
			array( 'read_only_mode',   AI_Site_Connector_Permissions::is_read_only() ? 'on' : 'off' ),
			array( 'cli_user',         $user && $user->ID ? $user->user_login : '—' ),
		);
		\WP_CLI\Utils\format_items( 'table', array_map( function( $r ) { return array( 'key' => $r[0], 'value' => $r[1] ); }, $rows ), array( 'key', 'value' ) );
	}

	/**
	 * Run a health check (returns JSON).
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector health
	 */
	public function health() {
		$req = new WP_REST_Request( 'GET', '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/health' );
		$res = rest_do_request( $req );
		WP_CLI::line( wp_json_encode( $res->get_data(), JSON_PRETTY_PRINT ) );
	}

	/**
	 * Create a dedicated AI user.
	 *
	 * ## OPTIONS
	 *
	 * --username=<username>
	 * : Login for the new user.
	 *
	 * [--email=<email>]
	 * : Email; defaults to ai-agent@<host> for the ai-agent login and to
	 * ai-agent+<login>@<host> for any other login. An email that already
	 * belongs to a user is refused. Pass --email when the site host has no
	 * dot (such as localhost) or the default would exceed 100 characters.
	 *
	 * [--role=<role>]
	 * : One of: administrator, editor, ai_site_operator (default).
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector create-user --username=ai-agent --role=ai_site_operator
	 *   wp ai-connector create-user --username=agent-two --email=agent-two@example.com
	 */
	public function create_user( $args, $assoc ) {
		$username = isset( $assoc['username'] ) ? $assoc['username'] : '';
		$role     = isset( $assoc['role'] ) ? $assoc['role'] : AI_SITE_CONNECTOR_OPERATOR_ROLE;
		$host     = wp_parse_url( home_url(), PHP_URL_HOST );
		$email    = isset( $assoc['email'] ) ? $assoc['email'] : self::default_email( $username, $host );

		$res = AI_Site_Connector_User_Manager::create_user(
			array(
				'username' => $username,
				'email'    => $email,
				'role'     => $role,
				'display'  => 'AI Agent',
			)
		);
		if ( is_wp_error( $res ) && 'email_exists' === $res->get_error_code() ) {
			// Issue #561: the existing account is never reused; say how to
			// pick another address instead.
			$res = new WP_Error(
				'email_exists',
				sprintf(
					/* translators: %s: email address that already belongs to a user. */
					__( 'A user with the email address %s already exists. Choose a different address with --email=<address>.', 'ai-site-connector' ),
					$email
				)
			);
		}
		if ( ! isset( $assoc['email'] ) && is_wp_error( $res ) ) {
			// R47QA-01: the derived default can be refused on its own, on a
			// dotless host such as localhost (invalid_email) or a long one
			// (user_email_too_long); name the default and --email.
			if ( 'invalid_email' === $res->get_error_code() ) {
				$res = new WP_Error(
					'invalid_email',
					sprintf(
						/* translators: %s: default email address derived from the site host. */
						__( 'The default email address %s is not a valid address on this site. Choose a different address with --email=<address>.', 'ai-site-connector' ),
						$email
					)
				);
			} elseif ( 'user_email_too_long' === $res->get_error_code() ) {
				$res = new WP_Error(
					'user_email_too_long',
					sprintf(
						/* translators: %s: default email address derived from the site host. */
						__( 'The default email address %s is longer than 100 characters. Choose a different address with --email=<address>.', 'ai-site-connector' ),
						$email
					)
				);
			}
		}
		if ( is_wp_error( $res ) ) {
			self::fail( $res, self::requested_format( $assoc ) );
		}
		WP_CLI::success( sprintf( 'Created user %s with id %d.', $username, $res ) );
	}

	/**
	 * Default create-user email (issue #561). The ai-agent login keeps
	 * ai-agent@<host>; any other login gets the plus address
	 * ai-agent+<login>@<host>, so two logins never share a default and the
	 * address stays in the ai-agent mailbox instead of naming one such as
	 * admin@<host>. Characters an email local part cannot hold become "-".
	 *
	 * @param string $username Requested login.
	 * @param string $host     Site host.
	 * @return string
	 */
	private static function default_email( $username, $host ) {
		$tag = trim( (string) preg_replace( '/[^a-z0-9._-]+/', '-', strtolower( (string) $username ) ), '.-' );
		if ( '' === $tag || 'ai-agent' === $tag ) {
			return 'ai-agent@' . $host;
		}
		return 'ai-agent+' . $tag . '@' . $host;
	}

	/**
	 * Generate an Application Password for a user.
	 *
	 * ## OPTIONS
	 *
	 * --username=<username>
	 * : Login of the WordPress user that owns the new Application Password.
	 *
	 * [--name=<name>]
	 * : App password name; default: "Claude AI Connector - <host> - <date>".
	 *
	 * [--scopes=<scopes>]
	 * : Comma-separated route scopes: METHOD:/route (a trailing * matches a
	 * prefix) or /route for any method. preset:mcp_all_tools adds the
	 * "MCP (all tools)" preset: the MCP endpoint plus every route its tools
	 * call (never DELETE, users or settings). Omit for no restriction.
	 *
	 * [--ip-allowlist=<cidrs>]
	 * : Comma-separated IPs or CIDR ranges allowed to use the password.
	 *
	 * [--sites=<blog_ids>]
	 * : Multisite: comma-separated blog IDs the password may be used on.
	 * Omit for every site the user can reach.
	 *
	 * [--expires=<when>]
	 * : Future date/time after which the password is refused: YYYY-MM-DD with
	 * an optional time, UTC unless it has an offset (2027-01-31T17:00:00Z).
	 *
	 * [--format=<format>]
	 * : table|json|yaml|csv. Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector generate-password --username=ai-agent
	 *   wp ai-connector generate-password --username=ai-agent --scopes=preset:mcp_all_tools --format=json
	 */
	public function generate_password( $args, $assoc ) {
		// R58API-01: checked before minting; the password is printed only once.
		$format   = self::format( $assoc, array( 'table', 'json', 'yaml', 'csv' ) );
		$username = isset( $assoc['username'] ) ? $assoc['username'] : '';
		$name     = isset( $assoc['name'] ) ? $assoc['name'] : AI_Site_Connector_Application_Passwords::suggested_name();
		$user     = $username ? get_user_by( 'login', $username ) : null;
		if ( ! $user ) {
			WP_CLI::error( 'User not found.' );
		}

		// Optional extras parsed up front so an invalid expiry refuses to
		// create the credential.
		$expires_at = null;
		if ( isset( $assoc['expires'] ) ) {
			self::require_limit( 'expires', trim( (string) $assoc['expires'] ) );
			// R61API-02: strtotime() alone reads 2027 as 20:27 today.
			$expires_gmt = AI_Site_Connector_Content_Inventory::parse_full_date( $assoc['expires'] );
			$expires_at  = null === $expires_gmt ? false : strtotime( $expires_gmt . ' UTC' );
			if ( false === $expires_at || $expires_at <= time() ) {
				WP_CLI::error( '--expires must be a full future date (YYYY-MM-DD) with an optional time, for example 2027-01-31T17:00:00Z. No Application Password was created.' );
			}
		}
		// Same parser as the Credentials form, so "preset:<id>" expands to
		// the preset's stored scopes (SEC-24) and an unknown preset refuses
		// to mint an unrestricted password.
		$scopes = array();
		if ( isset( $assoc['scopes'] ) ) {
			$scopes = AI_Site_Connector_Admin_Page::parse_scopes_input( explode( ',', (string) $assoc['scopes'] ) );
			if ( is_wp_error( $scopes ) && 'asc_unknown_scope_preset' === $scopes->get_error_code() ) {
				WP_CLI::error( sprintf( '--scopes: unknown scope preset. Known presets: %s. No Application Password was created.', implode( ', ', AI_Site_Connector_Admin_Page::multi_scope_preset_ids() ) ) );
			}
			if ( is_wp_error( $scopes ) ) {
				// R20SEC-01: a mistyped method or an empty route.
				WP_CLI::error( '--scopes: ' . $scopes->get_error_message() );
			}
			self::require_limit( 'scopes', $scopes );
		}
		$ip_allowlist = array();
		if ( isset( $assoc['ip-allowlist'] ) ) {
			$checked = AI_Site_Connector_App_Password_Meta::validate_cidrs( explode( ',', (string) $assoc['ip-allowlist'] ) );
			if ( ! empty( $checked['invalid'] ) ) {
				WP_CLI::error( sprintf( '--ip-allowlist has invalid entries: %s. Use IPs or CIDR ranges such as 192.0.2.0/24.', implode( ', ', $checked['invalid'] ) ) );
			}
			$ip_allowlist = $checked['valid'];
			self::require_limit( 'ip-allowlist', $ip_allowlist );
		}
		$blog_ids = array();
		if ( isset( $assoc['sites'] ) ) {
			$checked = AI_Site_Connector_App_Password_Meta::validate_blog_ids( (string) $assoc['sites'] );
			if ( ! empty( $checked['invalid'] ) ) {
				WP_CLI::error( sprintf( '--sites has entries that are not sites on this network: %s. Use blog IDs such as 1,3. No Application Password was created.', implode( ', ', $checked['invalid'] ) ) );
			}
			$blog_ids = $checked['valid'];
			self::require_limit( 'sites', $blog_ids );
		}

		$res = AI_Site_Connector_Application_Passwords::create_for_user( $user->ID, $name );
		if ( is_wp_error( $res ) ) {
			self::fail( $res, self::requested_format( $assoc ) );
		}

		// Persist extras now that we have the UUID.
		$extras = array();
		if ( class_exists( 'AI_Site_Connector_App_Password_Meta' ) ) {
			$extras = array( 'created_by' => 0 ); // 0 = CLI/automated.
			if ( ! empty( $scopes ) ) {
				$extras['scopes'] = $scopes;
			}
			if ( ! empty( $ip_allowlist ) ) {
				$extras['ip_allowlist'] = $ip_allowlist;
			}
			if ( ! empty( $blog_ids ) ) {
				$extras['blog_ids'] = $blog_ids;
			}
			if ( null !== $expires_at ) {
				$extras['expires_at'] = $expires_at;
			}
			if ( count( $extras ) > 1 ) {
				AI_Site_Connector_App_Password_Meta::set_extras( $user->ID, $res['uuid'], $extras );
			}
		}
		// R25QA-01: a scope, IP allowlist, site allowlist or expiry that did
		// not save revokes the new password instead of printing it.
		$saved = AI_Site_Connector_Application_Passwords::ensure_extras_saved( $user->ID, $res['uuid'], $extras );
		if ( is_wp_error( $saved ) ) {
			self::fail( $saved, self::requested_format( $assoc ) );
		}

		$pack = array(
			'site_url'             => home_url(),
			'rest_api_base'        => trailingslashit( rest_url() ),
			'username'             => $user->user_login,
			'application_password' => $res['password'],
			'app_password_uuid'    => $res['uuid'],
			'app_password_name'    => $res['name'],
			'test_endpoint'        => trailingslashit( rest_url() ) . 'wp/v2/users/me',
		);
		if ( 'json' === $format ) {
			WP_CLI::line( wp_json_encode( $pack, JSON_PRETTY_PRINT ) );
		} else {
			self::output_items( $format, array( $pack ), array_keys( $pack ) );
		}
		WP_CLI::warning( 'Save the application_password now — it will not be shown again.' );
	}

	/**
	 * Refuse a limit flag that was given but holds no entry (R58API-02), such
	 * as --scopes="$UNSET" or --sites=",": the password would otherwise be
	 * minted without that limit.
	 *
	 * @param string       $flag  Flag name.
	 * @param string|array $value Parsed value.
	 */
	private static function require_limit( $flag, $value ) {
		if ( '' === $value || array() === $value ) {
			WP_CLI::error( sprintf( '--%s is empty. Leave the flag out for no limit. No Application Password was created.', $flag ) );
		}
	}

	/**
	 * Revoke an Application Password by UUID.
	 *
	 * ## OPTIONS
	 *
	 * --username=<username>
	 * : Login of the WordPress user whose password is being revoked.
	 *
	 * --uuid=<uuid>
	 * : UUID of the Application Password to revoke (from `wp user application-password list` or the plugin UI).
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector revoke-password --username=ai-agent --uuid=abc-123
	 */
	public function revoke_password( $args, $assoc ) {
		$username = isset( $assoc['username'] ) ? $assoc['username'] : '';
		$uuid     = isset( $assoc['uuid'] ) ? $assoc['uuid'] : '';
		$user     = $username ? get_user_by( 'login', $username ) : null;
		if ( ! $user ) {
			WP_CLI::error( 'User not found.' );
		}
		$res = AI_Site_Connector_Application_Passwords::revoke( $user->ID, $uuid );
		if ( is_wp_error( $res ) ) {
			self::fail( $res, self::requested_format( $assoc ) );
		}
		WP_CLI::success( 'Application Password revoked.' );
	}

	/**
	 * Atomically rotate an Application Password.
	 *
	 * Mints a new password preserving sidecar metadata (scopes, IP allowlist,
	 * expiry), then revokes the old one. If the revoke fails the new password
	 * is rolled back so you're never left with two valid credentials.
	 *
	 * ## OPTIONS
	 *
	 * --username=<username>
	 * : Login of the WordPress user whose password is being rotated.
	 *
	 * --uuid=<uuid>
	 * : UUID of the existing Application Password to rotate.
	 *
	 * [--name=<name>]
	 * : Optional name for the new password. Defaults to "<old name> (rotated <date>)".
	 *
	 * [--format=<format>]
	 * : table|json|yaml|csv. Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector rotate-password --username=ai-agent --uuid=abc-123
	 *   wp ai-connector rotate-password --username=ai-agent --uuid=abc-123 --format=json
	 */
	public function rotate_password( $args, $assoc ) {
		// R58API-01: checked before the old password is revoked.
		$format   = self::format( $assoc, array( 'table', 'json', 'yaml', 'csv' ) );
		$username = isset( $assoc['username'] ) ? $assoc['username'] : '';
		$uuid     = isset( $assoc['uuid'] ) ? $assoc['uuid'] : '';
		$new_name = isset( $assoc['name'] ) ? $assoc['name'] : null;
		$user     = $username ? get_user_by( 'login', $username ) : null;
		if ( ! $user ) {
			WP_CLI::error( 'User not found.' );
		}
		$res = AI_Site_Connector_Application_Passwords::rotate( $user->ID, $uuid, $new_name );
		if ( is_wp_error( $res ) ) {
			self::fail( $res, self::requested_format( $assoc ) );
		}
		$pack = array(
			'site_url'             => home_url(),
			'rest_api_base'        => trailingslashit( rest_url() ),
			'username'             => $user->user_login,
			'application_password' => $res['password'],
			'app_password_uuid'    => $res['uuid'],
			'app_password_name'    => $res['name'],
		);
		if ( 'json' === $format ) {
			WP_CLI::line( wp_json_encode( $pack, JSON_PRETTY_PRINT ) );
		} else {
			self::output_items( $format, array( $pack ), array_keys( $pack ) );
		}
		$note = sprintf( 'Application Password rotated for %s. Save the new password — it will not be shown again.', $user->user_login );
		if ( 'table' === $format ) {
			WP_CLI::success( $note );
		} else {
			// R63API-03: success() prints to stdout, warning() to stderr.
			WP_CLI::warning( $note );
		}
	}

	/**
	 * Update Application Passwords saved with an older "MCP (all tools)" preset.
	 *
	 * The preset expands to explicit route scopes when a password is saved,
	 * so a password saved before a release that added MCP tools cannot call
	 * them. This re-expands the preset on every password whose stored scopes
	 * equal an older expansion of it exactly. Passwords whose scopes were
	 * edited by hand, or that combine the preset with other scopes, are
	 * never changed. Same action as the Credentials tab notice.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : List the passwords that would be updated without changing them.
	 *
	 * [--format=<format>]
	 * : table|json|yaml|csv. Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector refresh-mcp-preset --dry-run --user=admin
	 *   wp ai-connector refresh-mcp-preset --user=admin
	 */
	public function refresh_mcp_preset( $args, $assoc ) {
		self::require_admin_context();
		$format  = self::format( $assoc, array( 'table', 'json', 'yaml', 'csv' ) );
		$dry_run = self::flag_true( $assoc, 'dry-run' );
		$failed  = array();
		$rows    = AI_Site_Connector_Admin_App_Passwords::refresh_stale_mcp_preset_passwords( $dry_run, false, $failed );
		if ( 'table' === $format && empty( $rows ) && empty( $failed ) ) {
			WP_CLI::success( 'No Application Password holds an older "MCP (all tools)" expansion. Nothing to update.' );
			return;
		}
		$items = array();
		foreach ( $rows as $row ) {
			$user    = get_userdata( $row['user_id'] );
			$items[] = array(
				'user'           => $user ? $user->user_login : (string) $row['user_id'],
				'uuid'           => $row['uuid'],
				'saved_before'   => $row['release'],
				'scopes_added'   => $row['missing'],
				'scopes_removed' => $row['removed'],
			);
		}
		if ( 'json' === $format ) {
			WP_CLI::line( (string) wp_json_encode( $items, JSON_PRETTY_PRINT ) );
		} elseif ( 'yaml' === $format && ! $items ) {
			// WP-CLI prints an empty list as a bare "---", which parses as null.
			WP_CLI::line( "---\n[]" );
		} else {
			self::output_items( $format, $items, array( 'user', 'uuid', 'saved_before', 'scopes_added', 'scopes_removed' ) );
		}
		if ( $failed ) {
			// R58QA-01: exit 1, so a script does not take the old scopes for updated ones.
			WP_CLI::error( sprintf( 'Updated %1$d Application Password(s); %2$d not updated, so their old scopes still apply: %3$s. Another request was probably changing their limits; run the command again.', count( $items ), count( $failed ), implode( ', ', array_column( $failed, 'uuid' ) ) ) );
		}
		if ( 'table' !== $format ) {
			return; // R63API-03: the rows say it all; success() would print after them on stdout.
		}
		if ( $dry_run ) {
			WP_CLI::success( sprintf( '%d Application Password(s) would be updated. Run again without --dry-run to update them.', count( $items ) ) );
		} else {
			WP_CLI::success( sprintf( 'Updated %d Application Password(s) to the current "MCP (all tools)" scopes.', count( $items ) ) );
		}
	}

	/**
	 * Run an end-to-end self-test of the plugin install.
	 *
	 * Exits 0 if every check passes, non-zero on any failure. Designed for use
	 * in CI / Ansible / Terraform / cron health probes — give it a username
	 * and it will mint a temporary Application Password, hit a known endpoint,
	 * and revoke the credential before returning.
	 *
	 * The temporary password is NEVER printed. The revoke runs in a try/finally
	 * pattern so even an interrupted call cleans up after itself.
	 *
	 * ## OPTIONS
	 *
	 * [--username=<username>]
	 * : If supplied, also mints a temporary Application Password for this user,
	 *   uses it against /wp-json/wp/v2/users/me via internal REST dispatch,
	 *   and revokes it. Skipping this flag runs the checks that don't require
	 *   credential mint authority.
	 *
	 * [--format=<format>]
	 * : human|json. Default: human. Use json for machine-readable output.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector self-test
	 *   wp ai-connector self-test --username=ai-agent
	 *   wp ai-connector self-test --username=ai-agent --format=json
	 */
	public function self_test( $args, $assoc ) {
		$format        = isset( $assoc['format'] ) && 'json' === $assoc['format'] ? 'json' : 'human';
		$username      = isset( $assoc['username'] ) ? sanitize_user( $assoc['username'], true ) : '';
		$checks        = array();

		$add_check = function ( $name, $ok, $detail = '' ) use ( &$checks ) {
			$checks[] = array(
				'name'   => $name,
				'ok'     => (bool) $ok,
				'detail' => (string) $detail,
			);
		};

		// 1. Plugin active. If we're running this, the answer is yes by definition.
		$add_check( 'plugin_active', true, 'AI Site Connector v' . AI_SITE_CONNECTOR_VERSION );

		// 2. ai_site_operator role exists with the documented default caps.
		$role        = get_role( AI_SITE_CONNECTOR_OPERATOR_ROLE );
		$role_ok     = (bool) $role;
		$role_detail = $role ? 'role exists' : 'role missing';
		if ( $role ) {
			$expected_true  = array( 'read', 'edit_posts', 'edit_pages', 'upload_files', 'moderate_comments' );
			$expected_false = array( 'manage_options', 'install_plugins', 'edit_files', 'list_users', 'edit_others_posts', 'delete_posts' );
			foreach ( $expected_true as $cap ) {
				if ( ! $role->has_cap( $cap ) ) {
					$role_ok     = false;
					$role_detail = "missing required cap: {$cap}";
					break;
				}
			}
			if ( $role_ok ) {
				foreach ( $expected_false as $cap ) {
					if ( $role->has_cap( $cap ) ) {
						$role_ok     = false;
						$role_detail = "unexpected cap granted: {$cap}";
						break;
					}
				}
			}
		}
		$add_check( 'operator_role', $role_ok, $role_detail );

		// 3. Audit log table exists.
		global $wpdb;
		$audit_table = AI_Site_Connector_Audit_Log::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time install/upgrade check.
		$audit_exists = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $audit_table ) );
		$add_check( 'audit_table', $audit_exists, $audit_exists ? $audit_table : 'audit table missing' );

		// 4. Application Passwords available (HTTPS / WP_ENVIRONMENT_TYPE / app-pwd filter).
		$app_pwds_ok = AI_Site_Connector_Plugin::app_passwords_available();
		$add_check( 'app_passwords_available', $app_pwds_ok, $app_pwds_ok ? 'available' : 'WP core reports unavailable (HTTPS / environment / filter)' );

		// 5. /v1/health unauth payload contains only the minimal keys.
		// R57API-03: signed-in callers get a richer payload by design, so
		// dispatch as user 0 even when the command runs with --user.
		$health_req  = new WP_REST_Request( 'GET', '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/health' );
		$previous_id = get_current_user_id();
		wp_set_current_user( 0 );
		try {
			$health_res = rest_do_request( $health_req );
		} finally {
			wp_set_current_user( $previous_id );
		}
		$health_data = is_object( $health_res ) ? (array) $health_res->get_data() : array();
		$leaks       = array();
		foreach ( array( 'wp_version', 'php_version', 'active_theme', 'active_plugin_count', 'is_multisite', 'user' ) as $forbidden ) {
			if ( array_key_exists( $forbidden, $health_data ) ) {
				$leaks[] = $forbidden;
			}
		}
		$health_ok = empty( $leaks ) && isset( $health_data['plugin'] ) && 'ai-site-connector' === $health_data['plugin'];
		$add_check( 'health_endpoint', $health_ok, $health_ok ? '/v1/health unauth payload is minimal' : ( 'leaks: ' . implode( ',', $leaks ) ) );

		// 6. Optional: round-trip a temporary credential through Basic Auth.
		if ( '' !== $username ) {
			$user = get_user_by( 'login', $username );
			if ( ! $user ) {
				$add_check( 'credential_round_trip', false, "user not found: {$username}" );
			} elseif ( ! $app_pwds_ok ) {
				$add_check( 'credential_round_trip', false, 'skipped — Application Passwords not available' );
			} else {
				// Shared with the Connection Test live check and the pack
				// pre-flight (#106): temporary password, HTTP probe, revoke.
				$probe = AI_Site_Connector_Diagnostics::credential_round_trip( $user, false );
				if ( 'pass' === $probe['status'] ) {
					$detail = '/wp/v2/users/me returned HTTP 200';
				} elseif ( is_int( $probe['code'] ) ) {
					$detail = '/wp/v2/users/me returned HTTP ' . $probe['code'];
				} else {
					$detail = ( 'mint_failed' === $probe['code'] ? 'mint failed: ' : 'request failed: ' ) . $probe['hint'];
				}
				$add_check( 'credential_round_trip', 'pass' === $probe['status'], $detail );
			}
		}

		// Tally + audit.
		$total  = count( $checks );
		$passed = 0;
		foreach ( $checks as $c ) {
			if ( $c['ok'] ) {
				++$passed;
			}
		}
		$ok = $passed === $total;

		AI_Site_Connector_Audit_Log::record(
			'self_test_run',
			array(
				'message' => sprintf( 'wp ai-connector self-test: %d/%d checks passed.', $passed, $total ),
			)
		);

		if ( 'json' === $format ) {
			WP_CLI::line(
				wp_json_encode(
					array(
						'ok'        => $ok,
						'passed'    => $passed,
						'total'     => $total,
						'checks'    => $checks,
						'timestamp' => gmdate( 'c' ),
					),
					JSON_PRETTY_PRINT
				)
			);
		} else {
			WP_CLI::log( 'AI Site Connector — self-test' );
			foreach ( $checks as $c ) {
				$mark = $c['ok'] ? '  PASS' : '  FAIL';
				$line = $mark . ' ' . str_pad( $c['name'], 26 );
				if ( '' !== $c['detail'] ) {
					$line .= ' — ' . $c['detail'];
				}
				WP_CLI::log( $line );
			}
			WP_CLI::log( sprintf( '%s — %d/%d checks', $ok ? 'PASS' : 'FAIL', $passed, $total ) );
		}

		if ( ! $ok ) {
			WP_CLI::halt( 1 );
		}
	}

	// === Diagnostics counterparts (#75) — same services as REST/MCP ========

	/**
	 * Run the MCP-surface self-test (pass/warn/fail checks).
	 *
	 * Distinct from `self-test`, which exercises the credential round trip.
	 * Exits 1 when any check fails. Read-only; needs the view_diagnostics
	 * tool permission. Run as an administrator.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table|json. Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector mcp-self-test --user=admin --format=json
	 */
	public function mcp_self_test( $args, $assoc ) {
		self::require_admin_context();
		$format = self::format( $assoc, array( 'table', 'json' ) );
		self::require_tool( AI_Site_Connector_Permissions::TOOL_VIEW_DIAGNOSTICS, $assoc );
		$result = AI_Site_Connector_Diagnostics::self_test();
		if ( 'json' === $format ) {
			WP_CLI::line( wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
		} else {
			\WP_CLI\Utils\format_items( 'table', $result['checks'], array( 'name', 'status', 'message' ) );
			WP_CLI::log( sprintf( 'overall=%s pass=%d warn=%d fail=%d', $result['overall'], $result['summary']['pass'], $result['summary']['warn'], $result['summary']['fail'] ) );
		}
		if ( 'fail' === $result['overall'] ) {
			WP_CLI::halt( 1 );
		}
	}

	/**
	 * List registered REST routes. Read-only; needs the view_diagnostics
	 * tool permission. Run as an administrator.
	 *
	 * ## OPTIONS
	 *
	 * [--namespace=<namespace>]
	 * : Only routes in this exact namespace, e.g. wp/v2.
	 *
	 * [--format=<format>]
	 * : table|csv|json. Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector routes --namespace=ai-site-connector/v1 --user=admin
	 */
	public function routes( $args, $assoc ) {
		self::require_admin_context();
		$format = self::format( $assoc, array( 'table', 'csv', 'json' ) );
		self::require_tool( AI_Site_Connector_Permissions::TOOL_VIEW_DIAGNOSTICS, $assoc );
		$result = AI_Site_Connector_Diagnostics::rest_routes( array( 'namespace' => isset( $assoc['namespace'] ) ? (string) $assoc['namespace'] : '' ) );
		if ( 'json' === $format ) {
			WP_CLI::line( wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		$rows = array();
		foreach ( $result['routes'] as $r ) {
			$rows[] = array(
				'namespace'               => $r['namespace'],
				'route'                   => $r['route'],
				'methods'                 => implode( ',', $r['methods'] ),
				'args'                    => implode( ',', array_keys( (array) $r['args'] ) ),
				'has_permission_callback' => $r['has_permission_callback'] ? 'yes' : 'no',
			);
		}
		self::output_items( $format, $rows, array( 'namespace', 'route', 'methods', 'args', 'has_permission_callback' ) );
	}

	/**
	 * Detect page builders site-wide and optionally per post. Read-only;
	 * needs the view_diagnostics tool permission. Run as an administrator.
	 *
	 * ## OPTIONS
	 *
	 * [--post_ids=<ids>]
	 * : Comma-separated post IDs (max 100).
	 *
	 * [--format=<format>]
	 * : table|json. Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector page-builder --post_ids=12,34 --format=json --user=admin
	 */
	public function page_builder( $args, $assoc ) {
		self::require_admin_context();
		$format = self::format( $assoc, array( 'table', 'json' ) );
		self::require_tool( AI_Site_Connector_Permissions::TOOL_VIEW_DIAGNOSTICS, $assoc );
		$result = AI_Site_Connector_Diagnostics::page_builder( array( 'post_ids' => isset( $assoc['post_ids'] ) ? (string) $assoc['post_ids'] : '' ) );
		if ( is_wp_error( $result ) ) {
			self::fail( $result, self::requested_format( $assoc ) );
		}
		if ( 'json' === $format ) {
			WP_CLI::line( wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		$rows = array();
		foreach ( $result['site']['detected'] as $builder => $on ) {
			$rows[] = array(
				'scope'   => 'site',
				'builder' => $builder,
				'present' => $on ? 'yes' : 'no',
			);
		}
		foreach ( isset( $result['per_post'] ) ? $result['per_post'] : array() as $post_id => $info ) {
			$rows[] = array(
				'scope'   => 'post:' . $post_id,
				'builder' => isset( $info['error'] ) ? $info['error'] : implode( ',', array_keys( $info['evidence'] ) ),
				'present' => isset( $info['error'] ) ? '-' : ( empty( $info['evidence'] ) ? 'no' : 'yes' ),
			);
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'scope', 'builder', 'present' ) );
	}

	/**
	 * Export redirects from the active redirect plugin. Read-only; needs the
	 * view_diagnostics tool permission. Run as an administrator.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<n>]
	 * : 1-1000. Default: 500.
	 *
	 * [--offset=<n>]
	 * : Default: 0.
	 *
	 * [--after_id=<id>]
	 * : Keyset paging: start at 0, then pass next_after_id. Skips total counts. Not with --offset.
	 *
	 * [--format=<format>]
	 * : table|csv|json. Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector redirects --format=csv --user=admin > redirects.csv
	 */
	public function redirects( $args, $assoc ) {
		self::require_admin_context();
		$format = self::format( $assoc, array( 'table', 'csv', 'json' ) );
		self::require_tool( AI_Site_Connector_Permissions::TOOL_VIEW_DIAGNOSTICS, $assoc );
		$result = AI_Site_Connector_Diagnostics::redirects(
			array(
				'limit'    => self::int_flag( $assoc, 'limit', 500 ),
				'offset'   => self::int_flag( $assoc, 'offset', 0 ),
				'after_id' => self::int_flag( $assoc, 'after_id', null ),
			)
		);
		if ( is_wp_error( $result ) ) {
			self::fail( $result, self::requested_format( $assoc ) );
		}
		if ( 'json' === $format ) {
			WP_CLI::line( wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		if ( 'table' === $format ) {
			WP_CLI::log( sprintf( 'plugin_detected=%s total=%s next_after_id=%s', $result['plugin_detected'], null === $result['total'] ? 'not counted' : $result['total'], null === $result['next_after_id'] ? 'none' : $result['next_after_id'] ) );
		}
		self::output_items( $format, $result['redirects'], array( 'id', 'source', 'target', 'status_code', 'match_type', 'enabled', 'plugin' ) );
		self::warn_csv_cut_off( $format, self::next_page_hint( $result['next_offset'] ?? null, $result['next_after_id'] ?? null, false ) );
	}

	/**
	 * Read the plugin audit log, newest first (same service as REST
	 * /diagnostics/audit-log and MCP wp_audit_log). Read-only; needs the
	 * view_diagnostics tool permission. Run as an administrator. Rows never
	 * include IPs or user agents.
	 *
	 * ## OPTIONS
	 *
	 * [--tool=<slug>]
	 * : Exact tool slug, e.g. content_update.
	 *
	 * [--action=<slug>]
	 * : Exact action slug, e.g. route_scope_denied.
	 *
	 * [--status=<status>]
	 * : success|failure|denied|info.
	 *
	 * [--actor=<user>]
	 * : User id, login or email.
	 *
	 * [--since=<when>]
	 * : UTC lower bound: Y-m-d, Y-m-d H:i:s, ISO 8601, or 30m / 24h / 7d.
	 *
	 * [--until=<when>]
	 * : UTC upper bound, same formats as --since.
	 *
	 * [--search=<text>]
	 * : Substring of message, summary, tool or action.
	 *
	 * [--limit=<n>]
	 * : 1-200. Default: 50.
	 *
	 * [--offset=<n>]
	 * : Default: 0.
	 *
	 * [--format=<format>]
	 * : table|csv|json. Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector audit-log --since=24h --user=admin
	 *   wp ai-connector audit-log --tool=content_update --since=2026-12-01 --format=json --user=admin
	 */
	public function audit_log( $args, $assoc ) {
		self::require_admin_context();
		$format = self::format( $assoc, array( 'table', 'csv', 'json' ) );
		self::require_tool( AI_Site_Connector_Permissions::TOOL_VIEW_DIAGNOSTICS, $assoc );
		$query = array();
		foreach ( array( 'tool', 'action', 'status', 'actor', 'since', 'until', 'search' ) as $key ) {
			if ( isset( $assoc[ $key ] ) ) {
				$query[ $key ] = (string) $assoc[ $key ];
			}
		}
		// R59API-03: tool_query() clamps, so a mistyped number is refused here.
		$query['limit']  = self::int_flag( $assoc, 'limit', AI_Site_Connector_Audit_Log::TOOL_DEFAULT_LIMIT );
		$query['offset'] = self::int_flag( $assoc, 'offset', 0 );
		if ( $query['limit'] < 1 || $query['limit'] > AI_Site_Connector_Audit_Log::TOOL_MAX_LIMIT ) {
			self::fail( AI_Site_Connector_Params::invalid( 'limit', sprintf( 'limit must be between 1 and %d.', AI_Site_Connector_Audit_Log::TOOL_MAX_LIMIT ) ), self::requested_format( $assoc ) );
		}
		$result = AI_Site_Connector_Audit_Log::tool_query( $query );
		if ( is_wp_error( $result ) ) {
			self::fail( $result, self::requested_format( $assoc ) );
		}
		if ( 'json' === $format ) {
			WP_CLI::line( wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		if ( 'table' === $format ) {
			WP_CLI::log( sprintf( 'total=%d count=%d next_offset=%s', $result['total'], $result['count'], null === $result['next_offset'] ? '-' : $result['next_offset'] ) );
		}
		self::output_items( $format, $result['rows'], array( 'id', 'created_at', 'action', 'tool', 'status', 'actor_login', 'target_type', 'target_id', 'message' ) );
		self::warn_csv_cut_off( $format, self::next_page_hint( $result['next_offset'], null, false ) );
	}

	/**
	 * List taxonomies (same service as REST /taxonomies and MCP
	 * wp_list_taxonomies). Read-only; needs the read_content tool permission.
	 *
	 * ## OPTIONS
	 *
	 * [--post_type=<type>]
	 * : Only taxonomies registered for this post type.
	 *
	 * [--format=<format>]
	 * : table|csv|json. Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector taxonomies --post_type=post --user=editor
	 */
	public function taxonomies( $args, $assoc ) {
		self::require_user_context();
		$format = self::format( $assoc, array( 'table', 'csv', 'json' ) );
		self::require_tool( AI_Site_Connector_Permissions::TOOL_READ_CONTENT, $assoc );
		$result = AI_Site_Connector_Taxonomies::list_taxonomies( array( 'post_type' => isset( $assoc['post_type'] ) ? (string) $assoc['post_type'] : '' ) );
		if ( is_wp_error( $result ) ) {
			self::fail( $result, self::requested_format( $assoc ) );
		}
		if ( 'json' === $format ) {
			WP_CLI::line( wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		$rows = array();
		foreach ( $result['items'] as $item ) {
			$rows[] = array_merge(
				$item,
				array(
					'object_types' => implode( ',', $item['object_types'] ),
					'hierarchical' => $item['hierarchical'] ? 'yes' : 'no',
					'can_assign'   => $item['can_assign'] ? 'yes' : 'no',
				)
			);
		}
		self::output_items( $format, $rows, array( 'name', 'label', 'hierarchical', 'object_types', 'term_count', 'can_assign' ) );
	}

	/**
	 * List or look up terms of one taxonomy (same service as REST /terms and
	 * MCP wp_list_terms). Read-only; needs the read_content tool permission.
	 *
	 * ## OPTIONS
	 *
	 * <taxonomy>
	 * : Taxonomy name, e.g. category or post_tag.
	 *
	 * [--search=<text>]
	 * : Name or slug substring.
	 *
	 * [--slug=<slugs>]
	 * : Comma-separated exact slugs.
	 *
	 * [--include=<ids>]
	 * : Comma-separated term IDs.
	 *
	 * [--parent=<id>]
	 * : Direct children of this term ID.
	 *
	 * [--hide_empty]
	 * : Skip terms with no posts.
	 *
	 * [--limit=<n>]
	 * : 1-500. Default: 100.
	 *
	 * [--offset=<n>]
	 * : Default: 0.
	 *
	 * [--format=<format>]
	 * : table|csv|json. Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector terms category --search=news --user=editor
	 */
	public function terms( $args, $assoc ) {
		self::require_user_context();
		$format = self::format( $assoc, array( 'table', 'csv', 'json' ) );
		self::require_tool( AI_Site_Connector_Permissions::TOOL_READ_CONTENT, $assoc );
		$result = AI_Site_Connector_Taxonomies::list_terms(
			array(
				'taxonomy'   => isset( $args[0] ) ? (string) $args[0] : '',
				'search'     => isset( $assoc['search'] ) ? (string) $assoc['search'] : '',
				'slug'       => isset( $assoc['slug'] ) ? (string) $assoc['slug'] : '',
				'include'    => isset( $assoc['include'] ) ? (string) $assoc['include'] : '',
				// -1 means any parent, as on REST and MCP.
				'parent'     => isset( $assoc['parent'] ) && '-1' === (string) $assoc['parent'] ? -1 : self::int_flag( $assoc, 'parent', -1 ),
				'hide_empty' => self::flag_true( $assoc, 'hide_empty' ),
				'limit'      => self::int_flag( $assoc, 'limit', AI_Site_Connector_Taxonomies::DEFAULT_LIMIT ),
				'offset'     => self::int_flag( $assoc, 'offset', 0 ),
			)
		);
		if ( is_wp_error( $result ) ) {
			self::fail( $result, self::requested_format( $assoc ) );
		}
		if ( 'json' === $format ) {
			WP_CLI::line( wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		if ( 'table' === $format ) {
			WP_CLI::log( sprintf( 'taxonomy=%s total=%d next_offset=%s', $result['taxonomy'], $result['total'], null === $result['next_offset'] ? '-' : $result['next_offset'] ) );
		}
		self::output_items( $format, $result['items'], array( 'id', 'name', 'slug', 'parent', 'count' ) );
		self::warn_csv_cut_off( $format, self::next_page_hint( $result['next_offset'], null, false ) );
	}

	/**
	 * Resolve a URL, path, slug or post ID to the post behind it (same
	 * service as REST /resolve-url and MCP wp_resolve_url). Read-only; needs
	 * the read_content tool permission. The URL is never fetched.
	 *
	 * ## OPTIONS
	 *
	 * <url>
	 * : A URL on this site, a path such as /about/team/, a slug or a post ID.
	 *
	 * [--format=<format>]
	 * : table|json. Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector resolve-url https://example.com/about/ --user=editor
	 */
	public function resolve_url( $args, $assoc ) {
		self::require_user_context();
		$format = self::format( $assoc, array( 'table', 'json' ) );
		self::require_tool( AI_Site_Connector_Permissions::TOOL_READ_CONTENT, $assoc );
		$result = AI_Site_Connector_URL_Resolver::resolve( isset( $args[0] ) ? (string) $args[0] : '' );
		if ( is_wp_error( $result ) ) {
			self::fail( $result, self::requested_format( $assoc ) );
		}
		if ( 'json' === $format ) {
			WP_CLI::line( wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		$rows = array();
		foreach ( $result as $key => $value ) {
			if ( 'candidates' === $key ) {
				$value = implode( ',', wp_list_pluck( $value, 'id' ) );
			} elseif ( is_bool( $value ) ) {
				$value = $value ? 'yes' : 'no';
			}
			$rows[] = array(
				'field' => $key,
				'value' => (string) $value,
			);
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'field', 'value' ) );
		if ( empty( $result['found'] ) ) {
			WP_CLI::halt( 1 );
		}
	}

	/**
	 * Export the content inventory (same service as REST
	 * /export/content-inventory and MCP wp_content_inventory). Read-only;
	 * needs the export_manifest tool permission.
	 *
	 * Runs as the --user given (posts that user cannot edit are omitted).
	 *
	 * ## OPTIONS
	 *
	 * [--post_type=<types>]
	 * : Comma-separated post types. Default: all admin-visible types except attachments.
	 *
	 * [--status=<statuses>]
	 * : Comma-separated statuses or "any". Default: any.
	 *
	 * [--modified_after=<datetime>]
	 * : UTC date/time, exclusive.
	 *
	 * [--modified_before=<datetime>]
	 * : UTC date/time, exclusive.
	 *
	 * [--limit=<n>]
	 * : 1-500. Default: 100.
	 *
	 * [--offset=<n>]
	 * : Default: 0.
	 *
	 * [--after_id=<id>]
	 * : Keyset paging: continue after this ID (a previous next_after_id). Not with --offset.
	 *
	 * [--all]
	 * : Page through every result by ID (ignores --offset and --after_id).
	 *
	 * [--include_terms]
	 * : Add each post's terms. On by default; --no-include_terms leaves them out.
	 *
	 * [--include_seo]
	 * : Add each post's SEO title, description, canonical and noindex. On by default; --no-include_seo leaves them out.
	 *
	 * [--format=<format>]
	 * : table|csv|json. Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector content-inventory --user=admin --post_type=page --format=csv --all > pages.csv
	 */
	public function content_inventory( $args, $assoc ) {
		self::require_user_context();
		$format = self::format( $assoc, array( 'table', 'csv', 'json' ) );
		self::require_tool( AI_Site_Connector_Permissions::TOOL_EXPORT_MANIFEST, $assoc );
		$query  = array(
			'post_type'       => isset( $assoc['post_type'] ) ? (string) $assoc['post_type'] : '',
			'status'          => isset( $assoc['status'] ) ? (string) $assoc['status'] : 'any',
			'modified_after'  => isset( $assoc['modified_after'] ) ? (string) $assoc['modified_after'] : '',
			'modified_before' => isset( $assoc['modified_before'] ) ? (string) $assoc['modified_before'] : '',
			'limit'           => self::int_flag( $assoc, 'limit', AI_Site_Connector_Content_Inventory::DEFAULT_LIMIT ),
			'offset'          => self::int_flag( $assoc, 'offset', 0 ),
			'after_id'        => self::int_flag( $assoc, 'after_id', 0 ),
			'include_terms'   => ! isset( $assoc['include_terms'] ) || self::flag_true( $assoc, 'include_terms' ),
			'include_seo'     => ! isset( $assoc['include_seo'] ) || self::flag_true( $assoc, 'include_seo' ),
		);
		$all    = self::flag_true( $assoc, 'all' );
		if ( $all ) {
			$query['offset']   = 0;
			$query['after_id'] = 0;
		}

		$items   = array();
		$result  = null;
		$total   = null;
		$omitted = 0;
		do {
			$result = static::content_inventory_page( $query );
			if ( is_wp_error( $result ) ) {
				self::fail( $result, self::requested_format( $assoc ) );
			}
			// With after_id, a page's total counts only the rows after it: keep the first page's.
			if ( null === $total ) {
				$total = (int) $result['total'];
			}
			$omitted += (int) $result['omitted_forbidden'];
			$items    = array_merge( $items, $result['items'] );
			// Walk by ID (PERF-10): constant cost per page, no skipped or repeated rows.
			$query['offset']   = 0;
			$query['after_id'] = $result['next_after_id'];
		} while ( $all && null !== $result['next_after_id'] );

		if ( $all ) {
			$result['total']             = $total;
			$result['omitted_forbidden'] = $omitted;
		}

		if ( 'json' === $format ) {
			$result['items'] = $items;
			$result['count'] = count( $items );
			if ( $all ) {
				$result['offset']        = 0;
				$result['next_offset']   = null;
				$result['after_id']      = 0;
				$result['next_after_id'] = null;
			}
			WP_CLI::line( wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		if ( 'csv' === $format ) {
			WP_CLI::line( rtrim( AI_Site_Connector_Content_Inventory::to_csv( $items, $result['seo_plugin'] ), "\r\n" ) );
			if ( ! $all ) {
				self::warn_csv_cut_off( $format, self::next_page_hint( $result['next_offset'], $result['next_after_id'], true ) );
			}
			return;
		}
		$rows = array();
		foreach ( $items as $item ) {
			$rows[] = array(
				'id'           => $item['id'],
				'post_type'    => $item['post_type'],
				'status'       => $item['status'],
				'slug'         => $item['slug'],
				'title'        => $item['title'],
				'modified_gmt' => $item['modified_gmt'],
			);
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'post_type', 'status', 'slug', 'title', 'modified_gmt' ) );
		WP_CLI::log( sprintf( 'total=%d shown=%d omitted_forbidden=%d next_offset=%s next_after_id=%s', $result['total'], count( $items ), $result['omitted_forbidden'], null === $result['next_offset'] ? 'none' : $result['next_offset'], $all || null === $result['next_after_id'] ? 'none' : $result['next_after_id'] ) );
	}

	/**
	 * Audit media for SEO/hygiene issues (same service as REST /media/audit
	 * and MCP wp_media_audit). Read-only; the --user needs upload_files and
	 * the export_manifest tool permission.
	 *
	 * Runs as the --user given (media that user cannot access is omitted).
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<n>]
	 * : 1-500. Default: 100.
	 *
	 * [--offset=<n>]
	 * : Default: 0.
	 *
	 * [--after_id=<id>]
	 * : Keyset paging: continue after this ID (a previous next_after_id). Not with --offset.
	 *
	 * [--mime=<mime>]
	 * : image|all. Default: image.
	 *
	 * [--all-items]
	 * : Include attachments without issues.
	 *
	 * [--issue=<code>]
	 * : Only list attachments with this issue, e.g. missing_alt.
	 *
	 * [--include-context]
	 * : Add alt_context (image URLs, parent post, text around the image) to missing_alt items. Use with --format=json.
	 *
	 * [--max_dimension=<px>]
	 * : Flag images wider or taller than this. Default: the big_image_size_threshold (2560). 0 disables.
	 *
	 * [--max_bytes=<n>]
	 * : Flag images larger than this many bytes. Default: 1048576. 0 disables.
	 *
	 * [--format=<format>]
	 * : table|csv|json. Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector media-audit --user=admin --format=csv > media-audit.csv
	 *   wp ai-connector media-audit --user=admin --issue=missing_alt --include-context --format=json
	 */
	public function media_audit( $args, $assoc ) {
		self::require_user_context();
		$format = self::format( $assoc, array( 'table', 'csv', 'json' ) );
		self::require_media_read_tool( $assoc );
		$query = array(
			'limit'           => self::int_flag( $assoc, 'limit', AI_Site_Connector_Media_Audit::DEFAULT_LIMIT ),
			'offset'          => self::int_flag( $assoc, 'offset', 0 ),
			'after_id'        => self::int_flag( $assoc, 'after_id', 0 ),
			'mime'            => isset( $assoc['mime'] ) ? (string) $assoc['mime'] : 'image',
			'only_issues'     => ! self::flag_true( $assoc, 'all-items' ),
			'issue'           => isset( $assoc['issue'] ) ? (string) $assoc['issue'] : '',
			'include_context' => self::flag_true( $assoc, 'include-context' ),
		);
		// Unset thresholds keep the service defaults, as on REST.
		foreach ( array( 'max_dimension', 'max_bytes' ) as $key ) {
			if ( isset( $assoc[ $key ] ) ) {
				$query[ $key ] = self::int_flag( $assoc, $key, 0 );
			}
		}
		$result = AI_Site_Connector_Media_Audit::audit( $query );
		if ( is_wp_error( $result ) ) {
			self::fail( $result, self::requested_format( $assoc ) );
		}
		if ( 'json' === $format ) {
			WP_CLI::line( wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		$rows = array();
		foreach ( $result['items'] as $item ) {
			$rows[] = array(
				'attachment_id' => $item['attachment_id'],
				'filename'      => $item['filename'],
				'mime_type'     => $item['mime_type'],
				'width'         => $item['width'],
				'height'        => $item['height'],
				'file_size'     => $item['file_size'],
				'issues'        => implode( ',', $item['issues'] ),
			);
		}
		self::output_items( $format, $rows, array( 'attachment_id', 'filename', 'mime_type', 'width', 'height', 'file_size', 'issues' ) );
		if ( 'table' === $format ) {
			WP_CLI::log( sprintf( 'total=%d scanned=%d clean=%d next_offset=%s next_after_id=%s', $result['total'], $result['scanned'], $result['clean'], null === $result['next_offset'] ? 'none' : $result['next_offset'], null === $result['next_after_id'] ? 'none' : $result['next_after_id'] ) );
		} else {
			self::warn_csv_cut_off( $format, self::next_page_hint( $result['next_offset'], $result['next_after_id'], false ) );
		}
	}

	/**
	 * Whether a time-limited duplicate-scan call moved the hash queue forward.
	 *
	 * Prefers the per-call file count; otherwise compares the pending count
	 * with the previous call. The first call of a resumed scan has no
	 * previous count, so any hashed file counts as progress; a stuck file is
	 * then caught by the next call's pending comparison.
	 *
	 * @param array    $result  Duplicate scan response.
	 * @param int|null $pending Pending count after the previous hash call.
	 * @return bool
	 */
	private static function duplicate_call_progressed( $result, $pending ) {
		if ( isset( $result['files_this_call'] ) ) {
			return (int) $result['files_this_call'] > 0;
		}
		if ( null !== $pending ) {
			return (int) $result['unhashed_count'] < $pending;
		}
		return ! empty( $result['hashed_files'] );
	}

	/**
	 * Find duplicate media by filename and content hash (same service as REST
	 * /media/duplicates and MCP wp_media_duplicates). Read-only; never
	 * deletes. The --user needs upload_files and the export_manifest tool
	 * permission.
	 *
	 * ## OPTIONS
	 *
	 * [--max_scan=<n>]
	 * : Attachments to scan, 1-20000. Default: 5000.
	 *
	 * [--scan_id=<id>]
	 * : Resume a duplicate scan paused at its hashing time limit.
	 *
	 * [--max_file_bytes=<n>]
	 * : Skip hashing files larger than this many bytes. Default and maximum: 52428800 (50 MB).
	 *
	 * [--format=<format>]
	 * : table|json. Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector media-duplicates --user=admin --format=json
	 */
	public function media_duplicates( $args, $assoc ) {
		self::require_user_context();
		$format = self::format( $assoc, array( 'table', 'json' ) );
		self::require_media_read_tool( $assoc );
		$scan_args = array(
			'max_scan' => self::int_flag( $assoc, 'max_scan', AI_Site_Connector_Media_Audit::DUP_DEFAULT_SCAN ),
		);
		if ( isset( $assoc['max_file_bytes'] ) ) {
			$scan_args['max_file_bytes'] = self::int_flag( $assoc, 'max_file_bytes', 0 );
		}
		$scan_id = isset( $assoc['scan_id'] ) ? (string) $assoc['scan_id'] : '';
		$calls   = 0;
		$pending = null;
		do {
			if ( ++$calls > 1000 ) {
				AI_Site_Connector_Media_Audit::abandon_scan( $scan_id );
				WP_CLI::error( 'Duplicate scan did not complete within 1000 calls.' );
			}
			$result = AI_Site_Connector_Media_Audit::duplicates( array( 'scan_id' => $scan_id ) + $scan_args );
			if ( is_wp_error( $result ) ) {
				self::fail( $result, self::requested_format( $assoc ) );
			}
			$scan_id = $result['scan_id'];
			if ( ! $result['complete'] && ! empty( $result['time_budget_exhausted'] ) && ! self::duplicate_call_progressed( $result, $pending ) ) {
				// A file that cannot finish within one deadline would otherwise
				// be retried up to 1000 times. Keep state for an explicit retry.
				WP_CLI::error( sprintf( 'Duplicate scan paused at the hash time limit. Resume with --scan_id=%s using the same --user after checking storage performance.', $scan_id ) );
			}
			$pending = 'hash' === $result['phase'] ? (int) $result['unhashed_count'] : null;
		} while ( ! $result['complete'] );
		if ( 'json' === $format ) {
			WP_CLI::line( wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		$rows = array();
		foreach ( $result['by_filename'] as $g ) {
			$rows[] = array(
				'kind'           => 'filename:' . $g['match'],
				'key'            => $g['filename'],
				'attachment_ids' => implode( ',', $g['attachment_ids'] ),
			);
		}
		foreach ( $result['by_hash'] as $g ) {
			$rows[] = array(
				'kind'           => 'sha256',
				'key'            => $g['sha256'],
				'attachment_ids' => implode( ',', $g['attachment_ids'] ),
			);
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'kind', 'key', 'attachment_ids' ) );
		WP_CLI::log( sprintf( 'library-wide: scanned=%d hashed=%d unreadable=%d calls=%d', $result['scanned'], $result['hashed_files'], count( $result['unreadable'] ), $result['calls'] ) );
	}

	/**
	 * Scan content for broken internal links (offline; no HTTP; same service
	 * as REST /content/broken-links and MCP wp_broken_links). Read-only;
	 * needs the export_manifest tool permission.
	 *
	 * ## OPTIONS
	 *
	 * [--post_type=<types>]
	 * : Comma-separated post types. Default: all content types.
	 *
	 * [--status=<statuses>]
	 * : Statuses of posts to scan. Default: publish.
	 *
	 * [--limit=<n>]
	 * : Posts per page, 1-200. Default: 50.
	 *
	 * [--offset=<n>]
	 * : Posts to skip. Default: 0.
	 *
	 * [--after_id=<id>]
	 * : Keyset paging: continue after this post ID (a previous next_after_id). Not with --offset.
	 *
	 * [--all]
	 * : Walk every page of posts (ignores --offset and --after_id).
	 *
	 * [--all-links]
	 * : Include ok/skipped links, not just broken/invalid ones.
	 *
	 * [--max_links=<n>]
	 * : Link rows examined per page of posts, 1-5000. Default: 5000.
	 *
	 * [--format=<format>]
	 * : table|csv|json. Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector broken-links --user=admin --all --format=csv > broken-links.csv
	 *   wp ai-connector broken-links --user=admin --after_id=1234
	 */
	public function broken_links( $args, $assoc ) {
		self::require_user_context();
		$format = self::format( $assoc, array( 'table', 'csv', 'json' ) );
		self::require_tool( AI_Site_Connector_Permissions::TOOL_EXPORT_MANIFEST, $assoc );
		$query  = array(
			'post_type'   => isset( $assoc['post_type'] ) ? (string) $assoc['post_type'] : '',
			'status'      => isset( $assoc['status'] ) ? (string) $assoc['status'] : 'publish',
			'limit'       => self::int_flag( $assoc, 'limit', AI_Site_Connector_Link_Scanner::DEFAULT_LIMIT ),
			'offset'      => self::int_flag( $assoc, 'offset', 0 ),
			'after_id'    => self::int_flag( $assoc, 'after_id', 0 ),
			'only_broken' => ! self::flag_true( $assoc, 'all-links' ),
		);
		if ( isset( $assoc['max_links'] ) ) {
			$query['max_links'] = self::int_flag( $assoc, 'max_links', 0 );
		}
		$all     = self::flag_true( $assoc, 'all' );
		if ( $all ) {
			$query['offset']   = 0;
			$query['after_id'] = 0;
		}
		$items   = array();
		$summary = array_fill_keys( AI_Site_Connector_Link_Scanner::STATUSES, 0 );
		$totals  = array();
		$partial = array();
		$counted = array( 'posts_scanned', 'omitted_forbidden', 'links_examined', 'external_ignored', 'non_http_ignored' );
		do {
			$result = AI_Site_Connector_Link_Scanner::scan( $query );
			if ( is_wp_error( $result ) ) {
				self::fail( $result, self::requested_format( $assoc ) );
			}
			// With after_id, a page's total_posts counts only the posts after it: keep the first page's.
			if ( ! isset( $totals['total_posts'] ) ) {
				$totals['total_posts'] = (int) $result['total_posts'];
			}
			$items = array_merge( $items, $result['items'] );
			foreach ( $result['summary'] as $k => $v ) {
				$summary[ $k ] += $v;
			}
			foreach ( $counted as $k ) {
				$totals[ $k ] = ( isset( $totals[ $k ] ) ? $totals[ $k ] : 0 ) + (int) $result[ $k ];
			}
			$partial = array_merge( $partial, $result['partial_posts'] );
			// Walk by ID (PERF-10): constant cost per page, no skipped or repeated posts.
			$query['offset']   = 0;
			$query['after_id'] = $result['next_after_id'];
		} while ( $all && null !== $result['next_after_id'] );

		if ( 'json' === $format ) {
			$result['items']         = $items;
			$result['summary']       = $summary;
			$result['partial_posts'] = $partial;
			if ( $all ) {
				// Aggregate counters across pages so they match the items.
				$result                  = array_merge( $result, $totals );
				$result['offset']        = 0;
				$result['next_offset']   = null;
				$result['after_id']      = 0;
				$result['next_after_id'] = null;
				$result['truncated']     = ! empty( $partial );
			}
			WP_CLI::line( wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		self::output_items( $format, $items, array( 'source_post_id', 'source_post_type', 'url', 'link_text', 'status', 'reason', 'target_post_id' ) );
		if ( $partial ) {
			// On stderr, so CSV stays pure; JSON carries partial_posts.
			WP_CLI::warning( sprintf( 'Only the first --max_links links of post(s) %s were checked; raise --max_links to check the rest.', implode( ',', array_unique( $partial ) ) ) );
		}
		if ( 'table' === $format ) {
			WP_CLI::log( sprintf( 'ok=%d broken=%d invalid=%d skipped=%d next_offset=%s next_after_id=%s', $summary['ok'], $summary['broken'], $summary['invalid'], $summary['skipped'], $all || null === $result['next_offset'] ? 'none' : $result['next_offset'], $all || null === $result['next_after_id'] ? 'none' : $result['next_after_id'] ) );
		} elseif ( ! $all ) {
			self::warn_csv_cut_off( $format, self::next_page_hint( $result['next_offset'], $result['next_after_id'], true ) );
		}
	}

	/**
	 * Build the deterministic manifest bundle. Read-only on the site.
	 *
	 * With --dir, writes the eight manifest files plus manifest-index.json
	 * into that local directory (created if missing; existing files with the
	 * same names are overwritten) — ready to commit from your own checkout.
	 * WordPress never commits or pushes anything.
	 *
	 * Needs the export_manifest and view_diagnostics tool permissions, as
	 * REST /export/bundle and MCP wp_export_bundle do. Run as an
	 * administrator.
	 *
	 * ## OPTIONS
	 *
	 * [--dir=<path>]
	 * : Directory to write the manifest files into.
	 *
	 * [--max_items=<n>]
	 * : Items per paginated section, 1-5000. Default: 1000.
	 *
	 * [--sections=<files>]
	 * : Comma-separated manifest file names. Default: all.
	 *
	 * [--format=<format>]
	 * : json (print the full bundle) when --dir is not given. Default: json.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector export --user=admin --dir=./site-manifests
	 *   wp ai-connector export --user=admin --sections=redirects.json --format=json
	 */
	public function export( $args, $assoc ) {
		self::format( $assoc, array( 'json' ) );
		self::require_admin_context();
		// The bundle includes admin diagnostics, so both gates apply (as on REST).
		self::require_tool( AI_Site_Connector_Permissions::TOOL_EXPORT_MANIFEST, $assoc );
		self::require_tool( AI_Site_Connector_Permissions::TOOL_VIEW_DIAGNOSTICS, $assoc );
		$bundle = AI_Site_Connector_Export_Bundle::build(
			array(
				'max_items' => self::int_flag( $assoc, 'max_items', AI_Site_Connector_Export_Bundle::DEFAULT_MAX_ITEMS ),
				'sections'  => isset( $assoc['sections'] ) ? (string) $assoc['sections'] : '',
			)
		);
		if ( is_wp_error( $bundle ) ) {
			self::fail( $bundle, self::requested_format( $assoc ) );
		}
		$bundle['manifest_index'] = AI_Site_Connector_Export_Bundle::index_document( $bundle );
		$failed                   = array();
		foreach ( $bundle['index'] as $name => $info ) {
			if ( empty( $info['ok'] ) ) {
				$failed[ $name ] = isset( $info['error'] ) ? $info['error'] : 'unknown error';
			}
		}

		if ( empty( $assoc['dir'] ) ) {
			WP_CLI::line( wp_json_encode( $bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			if ( $failed ) {
				WP_CLI::halt( 1 );
			}
			return;
		}

		$dir = rtrim( (string) $assoc['dir'], '/\\' );
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			WP_CLI::error( sprintf( 'Could not create directory %s.', $dir ) );
		}

		// Stage every file first; only when all writes succeed are they moved
		// into place, so a failed run never leaves a mix of old and new.
		$stage = $dir . '/.ai-connector-export-' . wp_generate_password( 8, false, false );
		if ( ! wp_mkdir_p( $stage ) ) {
			WP_CLI::error( sprintf( 'Could not create staging directory in %s.', $dir ) );
		}
		$contents = array();
		foreach ( $bundle['files'] as $name => $data ) {
			if ( in_array( $name, AI_Site_Connector_Export_Bundle::FILES, true ) ) {
				$contents[ $name ] = AI_Site_Connector_Export_Bundle::encode( $data );
			}
		}
		$contents['manifest-index.json'] = AI_Site_Connector_Export_Bundle::encode( $bundle['manifest_index'] );
		foreach ( $contents as $name => $body ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			if ( strlen( $body ) !== file_put_contents( $stage . '/' . $name, $body ) ) {
				self::remove_dir( $stage );
				WP_CLI::error( sprintf( 'Could not write %s; nothing in %s was changed.', $name, $dir ) );
			}
		}
		foreach ( array_merge( AI_Site_Connector_Export_Bundle::FILES, array( 'manifest-index.json' ) ) as $name ) {
			$target = $dir . '/' . $name;
			if ( isset( $contents[ $name ] ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
				if ( ! rename( $stage . '/' . $name, $target ) ) {
					self::remove_dir( $stage );
					WP_CLI::error( sprintf( 'Could not move %s into %s.', $name, $dir ) );
				}
			} elseif ( file_exists( $target ) ) {
				// A manifest not produced by this run (failed or not selected)
				// is removed so the directory matches manifest-index.json.
				wp_delete_file( $target );
			}
		}
		self::remove_dir( $stage );

		foreach ( $bundle['index'] as $name => $info ) {
			if ( ! empty( $info['ok'] ) && empty( $info['complete'] ) ) {
				WP_CLI::warning( sprintf( '%s is incomplete: %s.', $name, implode( ', ', $info['limitations'] ) ) );
			}
		}
		if ( $failed ) {
			foreach ( $failed as $name => $error ) {
				WP_CLI::warning( sprintf( '%s failed: %s', $name, $error ) );
			}
			WP_CLI::error( sprintf( '%d section(s) failed; see manifest-index.json in %s.', count( $failed ), $dir ) );
		}
		WP_CLI::success( sprintf( 'Wrote %d manifest files + manifest-index.json to %s.', count( $contents ) - 1, $dir ) );
	}

	private static function remove_dir( $dir ) {
		foreach ( (array) glob( $dir . '/*' ) as $f ) {
			wp_delete_file( $f );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		@rmdir( $dir );
	}

	/**
	 * Disable AI access through this plugin site-wide.
	 *
	 * Every route in the plugin's REST namespace except /health, including
	 * the MCP endpoint, returns 503 until re-enabled. Application Passwords
	 * are not revoked (use revoke-password for that). Requires an
	 * administrator --user; asks for confirmation unless --yes.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Skip the confirmation prompt.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector disable --user=admin
	 */
	public function disable( $args, $assoc ) {
		self::require_admin_context();
		WP_CLI::confirm( 'Disable AI Site Connector for all AI clients on this site?', $assoc );
		if ( ! AI_Site_Connector_Permissions::set_disabled( true, 'wp-cli' ) ) {
			WP_CLI::success( 'AI Site Connector was already disabled.' );
			return;
		}
		WP_CLI::success( sprintf( 'AI Site Connector routes and MCP disabled on %s. Application Passwords still authenticate to core /wp/v2 — run `wp ai-connector revoke-password` to cut access completely. `wp ai-connector enable` restores the plugin routes.', get_site_url() ) );
	}

	/**
	 * Re-enable AI access through this plugin.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Skip the confirmation prompt.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector enable --user=admin
	 */
	public function enable( $args, $assoc ) {
		self::require_admin_context();
		WP_CLI::confirm( 'Re-enable AI Site Connector for AI clients on this site?', $assoc );
		if ( ! AI_Site_Connector_Permissions::set_disabled( false, 'wp-cli' ) ) {
			WP_CLI::success( 'AI Site Connector was already enabled.' );
			return;
		}
		WP_CLI::success( sprintf( 'AI Site Connector enabled on %s.', get_site_url() ) );
	}

	/**
	 * Safely update one post: the same service as REST /content/update and
	 * MCP wp_update_content (#108).
	 *
	 * Dry run by default: prints the before/after plan and writes nothing.
	 * --apply writes, which also needs the write_content tool permission
	 * (update_seo for SEO fields) and is refused in read-only mode or while
	 * the site-wide switch is off. A snapshot is stored first; keep the
	 * printed snapshot_id for `wp ai-connector rollback-content`.
	 *
	 * ## OPTIONS
	 *
	 * <post_id>
	 * : Post ID.
	 *
	 * [--title=<title>]
	 * : New title.
	 *
	 * [--excerpt=<excerpt>]
	 * : New excerpt.
	 *
	 * [--content=<content>]
	 * : New post content (HTML or block markup).
	 *
	 * [--content-file=<path>]
	 * : Read the new content from a file; "-" reads STDIN.
	 *
	 * [--slug=<slug>]
	 * : New slug.
	 *
	 * [--status=<status>]
	 * : draft, pending, publish, private or future (future needs --date-gmt).
	 *
	 * [--date-gmt=<datetime>]
	 * : Publishing date in UTC (e.g. "2030-01-31 09:00:00" or RFC 3339).
	 *
	 * [--meta=<json>]
	 * : JSON object of registered (show_in_rest) meta key => value; null deletes.
	 *
	 * [--featured-image=<id>]
	 * : Attachment ID; 0 removes the featured image.
	 *
	 * [--terms=<json>]
	 * : JSON object of taxonomy => list of existing term IDs or slugs.
	 *
	 * [--seo=<json>]
	 * : JSON object of SEO fields (title, description, canonical, og_title, ...).
	 *
	 * [--expected-modified-gmt=<datetime>]
	 * : Refuse if the post was modified after this UTC time.
	 *
	 * [--apply]
	 * : Write the change. Without it nothing is written.
	 *
	 * [--text-diff]
	 * : With a dry run, include a bounded unified diff of the content change.
	 *
	 * [--format=<format>]
	 * : json|yaml. Default: json.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector update-content 42 --user=editor --title="New title"
	 *   wp ai-connector update-content 42 --user=editor --content-file=body.html --apply
	 */
	public function update_content( $args, $assoc ) {
		self::require_user_context();
		$changes = array();
		foreach ( array( 'title', 'excerpt', 'content', 'slug', 'status' ) as $field ) {
			if ( isset( $assoc[ $field ] ) ) {
				$changes[ $field ] = (string) $assoc[ $field ];
			}
		}
		if ( isset( $assoc['date-gmt'] ) ) {
			$changes['date_gmt'] = (string) $assoc['date-gmt'];
		}
		if ( isset( $assoc['content-file'] ) ) {
			if ( isset( $changes['content'] ) ) {
				WP_CLI::error( 'Use either --content or --content-file, not both.' );
			}
			$path = (string) $assoc['content-file'];
			$body = '-' === $path ? file_get_contents( 'php://stdin' ) : ( is_readable( $path ) ? file_get_contents( $path ) : false ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file or STDIN chosen by the operator.
			if ( false === $body ) {
				WP_CLI::error( sprintf( 'Cannot read --content-file %s.', $path ) );
			}
			$changes['content'] = $body;
		}
		if ( isset( $assoc['featured-image'] ) ) {
			$featured = (string) $assoc['featured-image'];
			if ( '' === $featured || ! ctype_digit( $featured ) ) {
				WP_CLI::error( '--featured-image must be an attachment ID (0 removes it).' );
			}
			$changes['featured_image'] = (int) $featured;
		}
		foreach ( array( 'terms', 'seo', 'meta' ) as $field ) {
			if ( isset( $assoc[ $field ] ) ) {
				$decoded = json_decode( (string) $assoc[ $field ], true );
				if ( ! is_array( $decoded ) ) {
					WP_CLI::error( sprintf( '--%s must be a JSON object.', $field ) );
				}
				$changes[ $field ] = $decoded;
			}
		}
		if ( empty( $changes ) ) {
			WP_CLI::error( 'Nothing to change: pass at least one field, e.g. --title.' );
		}
		$format = self::format( $assoc, array( 'json', 'yaml' ) );
		$result = AI_Site_Connector_Content_Update::update(
			self::positional_id( $args, 0, 'post_id' ),
			$changes,
			array(
				'dry_run'               => ! self::flag_true( $assoc, 'apply' ),
				'expected_modified_gmt' => isset( $assoc['expected-modified-gmt'] ) ? (string) $assoc['expected-modified-gmt'] : '',
				'text_diff'             => self::flag_true( $assoc, 'text-diff' ),
			)
		);
		self::print_content_result( $result, $format, $assoc );
	}

	/**
	 * Create an exact-match redirect in the Redirection or Rank Math plugin
	 * (FEAT-17). Same service as REST POST /redirects and MCP
	 * wp_create_redirect. Dry run unless --apply; writing also needs the
	 * manage_redirects tool permission. Run as an administrator.
	 *
	 * ## OPTIONS
	 *
	 * <source>
	 * : Path on this site, e.g. /old-page.
	 *
	 * <target>
	 * : Path on this site or an absolute http(s) URL.
	 *
	 * [--status-code=<code>]
	 * : 301 (default), 302, 307 or 308.
	 *
	 * [--plugin=<plugin>]
	 * : redirection or rankmath. Default: the active one.
	 *
	 * [--apply]
	 * : Write the redirect. Without it nothing is written.
	 *
	 * [--format=<format>]
	 * : json|yaml. Default: json.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector redirect-create /old-page /new-page --user=admin
	 *   wp ai-connector redirect-create /old-page /new-page --user=admin --apply
	 */
	public function redirect_create( $args, $assoc ) {
		self::require_admin_context();
		$format = self::format( $assoc, array( 'json', 'yaml' ) );
		$result = AI_Site_Connector_Redirects::create(
			array(
				'source'      => isset( $args[0] ) ? (string) $args[0] : '',
				'target'      => isset( $args[1] ) ? (string) $args[1] : '',
				'status_code' => self::int_flag( $assoc, 'status-code', 301 ),
				'plugin'      => isset( $assoc['plugin'] ) ? (string) $assoc['plugin'] : '',
				'dry_run'     => ! self::flag_true( $assoc, 'apply' ),
			)
		);
		self::print_content_result( $result, $format, $assoc );
	}

	/**
	 * Delete one Redirection or Rank Math redirect by id (FEAT-17); ids come
	 * from `wp ai-connector redirects`. Same service as REST POST
	 * /redirects/delete and MCP wp_delete_redirect. Dry run unless --apply;
	 * deleting also needs the manage_redirects tool permission.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Redirect id.
	 *
	 * [--plugin=<plugin>]
	 * : redirection or rankmath. Default: the active one.
	 *
	 * [--apply]
	 * : Delete. Without it nothing is written.
	 *
	 * [--format=<format>]
	 * : json|yaml. Default: json.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector redirect-delete 12 --user=admin --apply
	 */
	public function redirect_delete( $args, $assoc ) {
		self::require_admin_context();
		$format = self::format( $assoc, array( 'json', 'yaml' ) );
		$result = AI_Site_Connector_Redirects::delete(
			array(
				'id'      => self::positional_id( $args, 0, 'id' ),
				'plugin'  => isset( $assoc['plugin'] ) ? (string) $assoc['plugin'] : '',
				'dry_run' => ! self::flag_true( $assoc, 'apply' ),
			)
		);
		self::print_content_result( $result, $format, $assoc );
	}

	/**
	 * Update alt text, title, caption or description of existing media.
	 * Dry run by default; same service as POST /media/metadata and the
	 * wp_update_media_metadata MCP tool.
	 *
	 * ## OPTIONS
	 *
	 * [<attachment_id>]
	 * : Attachment ID (or use --items-file for many).
	 *
	 * [--alt=<text>]
	 * : New alt text ("" removes it).
	 *
	 * [--title=<title>]
	 * : New title.
	 *
	 * [--caption=<caption>]
	 * : New caption.
	 *
	 * [--description=<description>]
	 * : New description.
	 *
	 * [--items-file=<path>]
	 * : JSON array of {attachment_id, alt_text?, title?, caption?, description?} (up to 100); "-" reads STDIN.
	 *
	 * [--apply]
	 * : Write the change. Without it nothing is written.
	 *
	 * [--format=<format>]
	 * : json|yaml. Default: json.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector update-media 123 --user=editor --alt="Red bicycle against a brick wall"
	 *   wp ai-connector update-media --items-file=alt-text.json --user=editor --apply
	 */
	public function update_media( $args, $assoc ) {
		self::require_user_context();
		$format = self::format( $assoc, array( 'json', 'yaml' ) );
		self::require_upload_files( $assoc );
		if ( isset( $assoc['items-file'] ) ) {
			if ( isset( $args[0] ) ) {
				WP_CLI::error( 'Use either <attachment_id> or --items-file, not both.' );
			}
			$path  = (string) $assoc['items-file'];
			$raw   = '-' === $path ? file_get_contents( 'php://stdin' ) : ( is_readable( $path ) ? file_get_contents( $path ) : false ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file or STDIN chosen by the operator.
			$items = false === $raw ? null : json_decode( (string) $raw, true );
			if ( ! is_array( $items ) ) {
				WP_CLI::error( sprintf( 'Cannot read a JSON array from --items-file %s.', $path ) );
			}
		} else {
			$params = array( 'attachment_id' => self::positional_id( $args, 0, 'attachment_id' ) );
			$map    = array(
				'alt'         => 'alt_text',
				'title'       => 'title',
				'caption'     => 'caption',
				'description' => 'description',
			);
			foreach ( $map as $flag => $field ) {
				if ( isset( $assoc[ $flag ] ) ) {
					$params[ $field ] = (string) $assoc[ $flag ];
				}
			}
			$items = AI_Site_Connector_REST_Controller::media_metadata_items( $params );
		}
		$result = AI_Site_Connector_Media::update_metadata(
			array(
				'items'   => $items,
				'dry_run' => ! self::flag_true( $assoc, 'apply' ),
			)
		);
		self::print_content_result( $result, $format, $assoc );
	}

	/**
	 * Roll back an update made with update-content, REST or MCP, by its
	 * snapshot_id (#108). Dry run by default. Restores only the fields the
	 * update touched and refuses (reason: conflict) if any of them changed
	 * afterwards.
	 *
	 * ## OPTIONS
	 *
	 * <post_id>
	 * : Post ID.
	 *
	 * <snapshot_id>
	 * : snapshot_id returned by the update.
	 *
	 * [--apply]
	 * : Restore. Without it nothing is written.
	 *
	 * [--format=<format>]
	 * : json|yaml. Default: json.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector rollback-content 42 <snapshot_id> --user=editor --apply
	 */
	public function rollback_content( $args, $assoc ) {
		self::require_user_context();
		$format = self::format( $assoc, array( 'json', 'yaml' ) );
		$result = AI_Site_Connector_Content_Update::rollback( self::positional_id( $args, 0, 'post_id' ), (string) $args[1], ! self::flag_true( $assoc, 'apply' ) );
		self::print_content_result( $result, $format, $assoc );
	}

	/**
	 * Move a post to the trash, or restore it with its previous status
	 * (FEAT-03). Same service as REST /content/trash and MCP
	 * wp_trash_content. Dry run by default; --apply trashes, which needs the
	 * write_content and destructive_operations tool permissions (restoring
	 * needs write_content). Never deletes permanently.
	 *
	 * ## OPTIONS
	 *
	 * <post_id>
	 * : Post ID.
	 *
	 * [--restore]
	 * : Restore from the trash instead of trashing.
	 *
	 * [--apply]
	 * : Make the change. Without it nothing is written.
	 *
	 * [--format=<format>]
	 * : json|yaml. Default: json.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector trash-content 42 --user=editor
	 *   wp ai-connector trash-content 42 --user=editor --apply
	 *   wp ai-connector trash-content 42 --user=editor --restore --apply
	 */
	public function trash_content( $args, $assoc ) {
		self::require_user_context();
		$format = self::format( $assoc, array( 'json', 'yaml' ) );
		$result = AI_Site_Connector_Content_Trash::run(
			self::positional_id( $args, 0, 'post_id' ),
			self::flag_true( $assoc, 'restore' ) ? 'restore' : 'trash',
			! self::flag_true( $assoc, 'apply' )
		);
		self::print_content_result( $result, $format, $assoc );
	}

	/**
	 * Find and replace text in post titles, excerpts and content (FEAT-06).
	 * Same service as REST /content/search-replace and MCP
	 * wp_search_replace_content. Always run without --apply first: it
	 * prints each post's diff and a plan_token; then repeat the same
	 * command with --apply --plan-token=<token>. Every changed post gets a
	 * snapshot for rollback-content. Never touches post meta or options.
	 *
	 * ## OPTIONS
	 *
	 * <search>
	 * : Text to find (at least 3 characters).
	 *
	 * <replace>
	 * : Replacement text ("" removes the match).
	 *
	 * [--fields=<fields>]
	 * : Comma-separated: title,excerpt,content. Default: all.
	 *
	 * [--post-types=<types>]
	 * : Comma-separated post types. Default: all editable public types.
	 *
	 * [--statuses=<statuses>]
	 * : Comma-separated statuses. Default: draft,pending,publish,private,future.
	 *
	 * [--case-insensitive]
	 * : Match regardless of case.
	 *
	 * [--limit=<n>]
	 * : Posts per run, 1-50. Default: 20.
	 *
	 * [--after-id=<id>]
	 * : Continue after this post ID (next_after_id of the previous run).
	 *
	 * [--plan-token=<token>]
	 * : plan_token printed by the dry run; required with --apply.
	 *
	 * [--apply]
	 * : Write the changes. Without it nothing is written.
	 *
	 * [--text-diff]
	 * : With a dry run, include a unified diff of each content change.
	 *
	 * [--format=<format>]
	 * : json|yaml. Default: json.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector search-replace http://old.example.com https://new.example.com --user=admin
	 *   wp ai-connector search-replace http://old.example.com https://new.example.com --user=admin --apply --plan-token=<token>
	 */
	public function search_replace( $args, $assoc ) {
		self::require_user_context();
		$format = self::format( $assoc, array( 'json', 'yaml' ) );
		$result = AI_Site_Connector_Content_Search_Replace::run(
			array(
				'search'         => isset( $args[0] ) ? (string) $args[0] : '',
				'replace'        => isset( $args[1] ) ? (string) $args[1] : '',
				'fields'         => isset( $assoc['fields'] ) ? (string) $assoc['fields'] : '',
				'post_types'     => isset( $assoc['post-types'] ) ? (string) $assoc['post-types'] : '',
				'statuses'       => isset( $assoc['statuses'] ) ? (string) $assoc['statuses'] : '',
				'case_sensitive' => ! self::flag_true( $assoc, 'case-insensitive' ),
				'limit'          => self::int_flag( $assoc, 'limit', AI_Site_Connector_Content_Search_Replace::DEFAULT_LIMIT ),
				'after_id'       => self::int_flag( $assoc, 'after-id', 0 ),
				'plan_token'     => isset( $assoc['plan-token'] ) ? (string) $assoc['plan-token'] : '',
				'dry_run'        => ! self::flag_true( $assoc, 'apply' ),
				'text_diff'      => self::flag_true( $assoc, 'text-diff' ),
			)
		);
		self::print_content_result( $result, $format, $assoc );
	}

	/**
	 * List a post's rollback snapshots, newest first, so an operator can find
	 * the snapshot_id for rollback-content without the original update
	 * output (API-22). Same service as REST /content/snapshots/<id> and MCP
	 * wp_list_content_snapshots: values are never printed, and the --user
	 * must be able to edit the post. Read-only; needs the read_content tool
	 * permission.
	 *
	 * ## OPTIONS
	 *
	 * <post_id>
	 * : Post ID.
	 *
	 * [--format=<format>]
	 * : table|csv|json|yaml. Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector list-snapshots 42 --user=editor
	 *   wp ai-connector rollback-content 42 <snapshot_id> --user=editor --apply
	 */
	public function list_snapshots( $args, $assoc ) {
		self::require_user_context();
		$format = self::format( $assoc, array( 'table', 'csv', 'json', 'yaml' ) );
		self::require_tool( AI_Site_Connector_Permissions::TOOL_READ_CONTENT, $assoc );
		$result = AI_Site_Connector_Content_Update::snapshots( self::positional_id( $args, 0, 'post_id' ) );
		if ( in_array( $format, array( 'json', 'yaml' ), true ) ) {
			self::print_content_result( $result, $format, $assoc );
			return;
		}
		if ( is_wp_error( $result ) ) {
			self::print_content_result( $result, 'json', $assoc );
		}
		// R63API-03: CSV prints its header row only, so stdout stays pure CSV.
		if ( 'table' === $format && empty( $result['snapshots'] ) ) {
			WP_CLI::log( sprintf( 'No snapshots for post %d.', $result['post_id'] ) );
			return;
		}
		$rows = array();
		foreach ( $result['snapshots'] as $snap ) {
			$rows[] = array_merge( $snap, array( 'fields' => implode( ',', $snap['fields'] ) ) );
		}
		self::output_items( $format, $rows, array( 'snapshot_id', 'created_gmt', 'user_id', 'state', 'fields' ) );
	}

	/**
	 * List stuck recovery snapshots and optionally discard them (SEC2-19).
	 *
	 * Interrupted updates (pending) and failed rollbacks (revert_incomplete)
	 * keep their snapshot until recovered and count toward the 100-snapshot
	 * site quota. When the quota is full every content update fails with
	 * asc_snapshot_quota. Try rollback-content on the post first; discard a
	 * record only after checking the post by hand, because that update can
	 * then no longer be rolled back. Each discard is audited.
	 *
	 * ## OPTIONS
	 *
	 * [--discard=<snapshot_id>]
	 * : Discard one stuck snapshot.
	 *
	 * [--discard-all]
	 * : Discard every stuck snapshot.
	 *
	 * [--yes]
	 * : Skip the confirmation prompt when discarding.
	 *
	 * [--format=<format>]
	 * : table|csv|json|yaml. Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector stuck-snapshots --user=admin
	 *   wp ai-connector stuck-snapshots --discard=20260101120000-abc123 --user=admin
	 *   wp ai-connector stuck-snapshots --discard-all --yes --user=admin
	 */
	public function stuck_snapshots( $args, $assoc ) {
		self::require_admin_context();
		$format = self::format( $assoc, array( 'table', 'csv', 'json', 'yaml' ) );
		$usage  = AI_Site_Connector_Content_Update::snapshot_usage();
		if ( is_wp_error( $usage ) ) {
			self::fail( $usage, self::requested_format( $assoc ) );
		}
		$ids = array();
		if ( self::flag_true( $assoc, 'discard-all' ) ) {
			$ids = wp_list_pluck( $usage['stuck'], 'snapshot_id' );
		} elseif ( isset( $assoc['discard'] ) ) {
			$ids = array( (string) $assoc['discard'] );
		}
		if ( ! $ids ) {
			if ( in_array( $format, array( 'json', 'yaml' ), true ) ) {
				WP_CLI::print_value( $usage, array( 'format' => $format ) );
				return;
			}
			$note = sprintf( '%d of %d snapshot slots used (%d%%); %d stuck.', $usage['total'], $usage['limit'], $usage['percent'], count( $usage['stuck'] ) );
			if ( 'csv' === $format ) {
				WP_CLI::warning( $note ); // R63API-03: stderr, so stdout stays pure CSV.
			} else {
				WP_CLI::log( $note );
			}
			if ( 'csv' === $format || $usage['stuck'] ) {
				self::output_items( $format, $usage['stuck'], array( 'snapshot_id', 'post_id', 'state', 'created_gmt' ) );
			}
			return;
		}
		WP_CLI::confirm( sprintf( 'Discard %d stuck snapshot(s)? Those updates can no longer be rolled back.', count( $ids ) ), $assoc );
		$failed = 0;
		foreach ( $ids as $id ) {
			$result = AI_Site_Connector_Content_Update::discard_stuck_snapshot( $id );
			if ( is_wp_error( $result ) ) {
				++$failed;
				WP_CLI::warning( sprintf( '%s: %s', $id, $result->get_error_message() ) );
				continue;
			}
			WP_CLI::log( sprintf( 'Discarded %s snapshot %s (post %d).', $result['state'], $result['snapshot_id'], $result['post_id'] ) );
		}
		if ( $failed ) {
			WP_CLI::error( sprintf( '%d of %d snapshot(s) were not discarded.', $failed, count( $ids ) ) );
		}
		WP_CLI::success( sprintf( 'Discarded %d snapshot(s).', count( $ids ) ) );
	}

	/**
	 * Explain whether a user, optionally through one of their Application
	 * Passwords, could run an operation, and which check would refuse it
	 * (#167): Credentials → Effective access preview (#124) on the command
	 * line. Read-only: nothing is minted, sent, written or run, and no
	 * password is printed.
	 *
	 * Exit code: 0 allowed, 1 denied, 2 depends on the request or cannot be
	 * decided here.
	 *
	 * ## OPTIONS
	 *
	 * <user>
	 * : User to evaluate: ID, login or email.
	 *
	 * --operation=<operation>
	 * : mcp:<tool> (e.g. mcp:wp_update_content), rest:<tool> (e.g.
	 * rest:export_page_content) or custom_route with --method and --route.
	 *
	 * [--uuid=<uuid>]
	 * : Application Password UUID. Omit to evaluate the role alone.
	 *
	 * [--method=<method>]
	 * : HTTP method for custom_route.
	 * ---
	 * default: GET
	 * ---
	 *
	 * [--route=<route>]
	 * : REST route for custom_route, e.g. /wp/v2/posts/12.
	 *
	 * [--post=<id>]
	 * : Post ID for post-level checks.
	 *
	 * [--dry-run]
	 * : Preview a dry run of a content update or rollback.
	 *
	 * [--format=<format>]
	 * : table, json or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp ai-connector access-preview ai-agent --operation=mcp:wp_update_content --post=12 --user=admin
	 *     wp ai-connector access-preview 5 --uuid=<uuid> --operation=custom_route --method=POST --route=/wp/v2/posts/12 --format=json --user=admin
	 */
	public function access_preview( $args, $assoc ) {
		self::require_admin_context();
		$format = self::format( $assoc, array( 'table', 'json', 'yaml' ) );
		$ref    = (string) $args[0];
		if ( ctype_digit( $ref ) ) {
			$user = get_user_by( 'id', (int) $ref );
		} else {
			$user = is_email( $ref ) ? get_user_by( 'email', $ref ) : get_user_by( 'login', $ref );
		}
		if ( ! $user ) {
			WP_CLI::error( sprintf( 'User not found: %s', $ref ) );
		}
		$result = AI_Site_Connector_Access_Preview::explain(
			array(
				'user_id'   => $user->ID,
				'uuid'      => isset( $assoc['uuid'] ) ? (string) $assoc['uuid'] : '',
				'operation' => isset( $assoc['operation'] ) ? (string) $assoc['operation'] : '',
				'method'    => isset( $assoc['method'] ) ? (string) $assoc['method'] : 'GET',
				'route'     => isset( $assoc['route'] ) ? (string) $assoc['route'] : '',
				'post_id'   => self::int_flag( $assoc, 'post', 0 ),
				'dry_run'   => self::flag_true( $assoc, 'dry-run' ),
				// The shell operator is trusted with every user (R25SEC-02 is admin-only).
				'authorize' => false,
			)
		);
		if ( is_wp_error( $result ) ) {
			$hint = 'asc_preview_operation' === $result->get_error_code()
				? ' Operations: ' . implode( ', ', array_keys( AI_Site_Connector_Access_Preview::operations() ) ) . ', ' . AI_Site_Connector_Access_Preview::CUSTOM . '.'
				: '';
			self::fail( $result, self::requested_format( $assoc ), $result->get_error_message() . $hint );
		}
		if ( 'table' === $format ) {
			WP_CLI::log( sprintf( '%s: %s, %s', strtoupper( $result['verdict'] ), $result['user'], $result['operation'] ) );
			foreach ( $result['denials'] as $denial ) {
				WP_CLI::log( '  refused by ' . $denial );
			}
			$rows = array();
			foreach ( $result['checks'] as $check ) {
				$rows[] = array(
					'area'   => $check['group'],
					'check'  => $check['label'],
					'result' => $check['status'],
					'why'    => $check['detail'],
				);
			}
			\WP_CLI\Utils\format_items( 'table', $rows, array( 'area', 'check', 'result', 'why' ) );
		} else {
			WP_CLI::print_value( $result, array( 'format' => $format ) );
		}
		$codes = array(
			'allowed'     => 0,
			'denied'      => 1,
			'conditional' => 2,
		);
		WP_CLI::halt( $codes[ $result['verdict'] ] );
	}

	/** Cache layers cache-purge can select (keys of AI_Site_Connector_Cache::purge() options). */
	const CACHE_LAYERS = array( 'object', 'rocket', 'litespeed', 'w3tc', 'elementor', 'cloudflare', 'siteground', 'super_cache', 'breeze', 'nginx_helper', 'kinsta', 'wp_engine' );

	/**
	 * Purge cache layers (same service as REST POST /cache/purge and MCP
	 * wp_purge_cache). Needs the purge_cache tool permission (off by
	 * default) and is refused in read-only mode. Run as an administrator.
	 * Never changes content.
	 *
	 * ## OPTIONS
	 *
	 * [--only=<layers>]
	 * : Comma-separated layers to purge; every other layer is skipped.
	 * Layers: object, rocket, litespeed, w3tc, elementor, cloudflare,
	 * siteground, super_cache, breeze, nginx_helper, kinsta, wp_engine.
	 *
	 * [--skip=<layers>]
	 * : Comma-separated layers to leave alone. Not with --only.
	 *
	 * [--object-global]
	 * : Allow a full persistent object-cache flush, which affects every site
	 * sharing the cache backend. Without it only safe scopes are flushed.
	 *
	 * [--format=<format>]
	 * : table|json|yaml. Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector cache-purge --user=admin
	 *   wp ai-connector cache-purge --user=admin --only=rocket,cloudflare --format=json
	 */
	public function cache_purge( $args, $assoc ) {
		self::require_admin_context();
		$format = self::format( $assoc, array( 'table', 'json', 'yaml' ) );
		if ( isset( $assoc['only'] ) && isset( $assoc['skip'] ) ) {
			WP_CLI::error( 'Use either --only or --skip, not both.' );
		}
		$opts = array_fill_keys( self::CACHE_LAYERS, true );
		foreach ( array( 'only', 'skip' ) as $flag ) {
			if ( ! isset( $assoc[ $flag ] ) ) {
				continue;
			}
			$layers = array();
			foreach ( explode( ',', (string) $assoc[ $flag ] ) as $layer ) {
				$layer = trim( $layer );
				if ( '' !== $layer ) {
					$layers[] = $layer;
				}
			}
			$unknown = array_diff( $layers, self::CACHE_LAYERS );
			if ( empty( $layers ) || $unknown ) {
				WP_CLI::error( sprintf( 'Unknown --%s layer(s): %s. Use: %s.', $flag, implode( ', ', $unknown ), implode( ', ', self::CACHE_LAYERS ) ) );
			}
			if ( 'only' === $flag ) {
				$opts = array_fill_keys( self::CACHE_LAYERS, false );
			}
			foreach ( $layers as $layer ) {
				$opts[ $layer ] = 'only' === $flag;
			}
		}
		$opts['object_global'] = self::flag_true( $assoc, 'object-global' );
		self::require_tool( AI_Site_Connector_Permissions::TOOL_PURGE_CACHE, $assoc );

		$result = AI_Site_Connector_Cache::purge( $opts );
		if ( 'table' === $format ) {
			$rows = array();
			foreach ( array( 'purged', 'skipped' ) as $state ) {
				foreach ( $result[ $state ] as $layer ) {
					$rows[] = array(
						'layer'  => $layer,
						'result' => $state,
					);
				}
			}
			\WP_CLI\Utils\format_items( 'table', $rows, array( 'layer', 'result' ) );
			foreach ( $result['warnings'] as $warning ) {
				WP_CLI::warning( $warning );
			}
		} else {
			WP_CLI::print_value( $result, array( 'format' => $format ) );
		}
		if ( empty( $result['success'] ) ) {
			WP_CLI::error( 'At least one cache layer failed to purge; see the warnings.' );
		}
	}

	/**
	 * Download a URL into the Media Library with metadata (same service as
	 * REST POST /media/sideload and MCP wp_upload_media). The same SSRF
	 * guard applies: private, loopback and reserved addresses are refused.
	 * Needs the upload_media tool permission (off by default) and the
	 * upload_files capability.
	 *
	 * ## OPTIONS
	 *
	 * <url>
	 * : Public http(s) URL of the file.
	 *
	 * [--title=<title>]
	 * : Attachment title.
	 *
	 * [--alt=<text>]
	 * : Alt text.
	 *
	 * [--caption=<caption>]
	 * : Caption.
	 *
	 * [--description=<description>]
	 * : Description.
	 *
	 * [--post-id=<id>]
	 * : Attach to this post.
	 *
	 * [--set-featured-image]
	 * : Make it the featured image of --post-id.
	 *
	 * [--seo-social-image]
	 * : Make it the SEO social image of --post-id.
	 *
	 * [--filename=<name>]
	 * : File name to store, e.g. hero.jpg (sanitized).
	 *
	 * [--format=<format>]
	 * : json|yaml. Default: json.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector media-sideload https://example.com/hero.jpg --alt="Team photo" --post-id=42 --set-featured-image --user=editor
	 */
	public function media_sideload( $args, $assoc ) {
		self::require_user_context();
		$format = self::format( $assoc, array( 'json', 'yaml' ) );
		if ( ! current_user_can( 'upload_files' ) ) {
			WP_CLI::error( 'The --user needs the upload_files capability.' );
		}
		self::require_tool( AI_Site_Connector_Permissions::TOOL_UPLOAD_MEDIA, $assoc );
		// Digits only: (int) would turn 1e3 into post 1000 and 12abc into 12.
		$post_id = 0;
		if ( isset( $assoc['post-id'] ) ) {
			// A wp-cli.yml default can arrive as an int; a float or bare flag cannot pass.
			$raw = $assoc['post-id'];
			if ( is_int( $raw ) && $raw >= 0 ) {
				$raw = (string) $raw;
			}
			$raw = is_string( $raw ) ? $raw : null;
			if ( null === $raw || ( '' !== $raw && ! ctype_digit( $raw ) ) ) {
				WP_CLI::error( '--post-id must be a post ID (0 or empty leaves the upload unattached).' );
			}
			$post_id = (int) $raw;
		}
		$params = array(
			'url'                => isset( $args[0] ) ? (string) $args[0] : '',
			'title'              => isset( $assoc['title'] ) ? (string) $assoc['title'] : '',
			'alt_text'           => isset( $assoc['alt'] ) ? (string) $assoc['alt'] : '',
			'caption'            => isset( $assoc['caption'] ) ? (string) $assoc['caption'] : '',
			'description'        => isset( $assoc['description'] ) ? (string) $assoc['description'] : '',
			'post_id'            => $post_id,
			'set_featured_image' => self::flag_true( $assoc, 'set-featured-image' ),
			'seo_social_image'   => self::flag_true( $assoc, 'seo-social-image' ),
			'filename_override'  => isset( $assoc['filename'] ) ? (string) $assoc['filename'] : '',
		);
		$result = AI_Site_Connector_Media::sideload( $params );
		if ( is_wp_error( $result ) ) {
			AI_Site_Connector_Audit_Log::record(
				'media_upload_failed',
				array(
					'tool'    => AI_Site_Connector_Permissions::TOOL_UPLOAD_MEDIA,
					'status'  => AI_Site_Connector_Audit_Log::STATUS_FAILURE,
					'summary' => 'Media sideload failed (WP-CLI): ' . $result->get_error_message(),
					'meta'    => array( 'source_host' => (string) wp_parse_url( $params['url'], PHP_URL_HOST ) ),
				)
			);
		}
		self::print_content_result( $result, $format, $assoc );
	}

	/**
	 * List posts and pages modified recently, newest first, with a content
	 * hash for diffing (same service as REST /export/recent-changes and MCP
	 * wp_recent_changes). Read-only. Posts the --user cannot edit are
	 * omitted and counted.
	 *
	 * ## OPTIONS
	 *
	 * [--since=<datetime>]
	 * : UTC date/time; only posts modified after it.
	 *
	 * [--post_types=<types>]
	 * : Comma-separated content post types. Default: post,page.
	 *
	 * [--limit=<n>]
	 * : 1-500. Default: 50.
	 *
	 * [--cursor=<cursor>]
	 * : Resume after the previous page: its next_cursor, with the same
	 * --since and --post_types.
	 *
	 * [--format=<format>]
	 * : table|csv|json. Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector recent-changes --since=2026-12-01 --user=editor
	 *   wp ai-connector recent-changes --since=2026-12-01 --cursor=<next_cursor> --user=editor
	 *   wp ai-connector recent-changes --post_types=page --format=json --user=editor
	 */
	public function recent_changes( $args, $assoc ) {
		self::require_user_context();
		$format = self::format( $assoc, array( 'table', 'csv', 'json' ) );
		if ( ! current_user_can( 'edit_posts' ) ) {
			WP_CLI::error( 'The --user needs the edit_posts capability.' );
		}
		self::require_tool( AI_Site_Connector_Permissions::TOOL_EXPORT_MANIFEST, $assoc );
		$query = array(
			'limit'      => self::int_flag( $assoc, 'limit', 50 ),
			'since'      => isset( $assoc['since'] ) ? (string) $assoc['since'] : '',
			'post_types' => isset( $assoc['post_types'] ) ? explode( ',', (string) $assoc['post_types'] ) : array( 'post', 'page' ),
		);
		if ( isset( $assoc['cursor'] ) ) {
			$query['cursor'] = (string) $assoc['cursor'];
		}
		$result = AI_Site_Connector_Export::recent_changes( $query );
		if ( is_wp_error( $result ) ) {
			self::fail( $result, self::requested_format( $assoc ) );
		}
		if ( 'json' === $format ) {
			WP_CLI::line( wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		self::output_items( $format, $result['items'], array( 'id', 'type', 'status', 'slug', 'title', 'modified_gmt', 'content_hash' ) );
		if ( 'table' === $format ) {
			WP_CLI::log( sprintf( 'count=%d omitted_forbidden=%d since=%s', $result['count'], $result['omitted_forbidden'], '' === $result['since'] ? '-' : $result['since'] ) );
			// R21API-01: say when the list is cut off and how to continue.
			if ( ! empty( $result['has_more'] ) && ! empty( $result['next_cursor'] ) ) {
				WP_CLI::log( sprintf( 'has_more=1 next_cursor=%s (pass --cursor=%s for the next page)', $result['next_cursor'], $result['next_cursor'] ) );
			}
		} elseif ( ! empty( $result['has_more'] ) && ! empty( $result['next_cursor'] ) ) {
			self::warn_csv_cut_off( $format, sprintf( 'has_more=1 next_cursor=%s (pass --cursor=%s for the next page)', $result['next_cursor'], $result['next_cursor'] ) );
		}
	}

	/**
	 * Print the site capability report: WordPress/PHP versions, plugins,
	 * theme, page builders, SEO/cache detection, REST/MCP status, PHP limits
	 * and cron (same service as REST /diagnostics/site-report and MCP
	 * wp_site_report). Read-only; needs the view_diagnostics tool
	 * permission. Run as an administrator.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : json|yaml. Default: json.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector site-report --user=admin > site-report.json
	 */
	public function site_report( $args, $assoc ) {
		self::require_admin_context();
		$format = self::format( $assoc, array( 'json', 'yaml' ) );
		self::require_tool( AI_Site_Connector_Permissions::TOOL_VIEW_DIAGNOSTICS, $assoc );
		$report = AI_Site_Connector_Diagnostics::generate();
		AI_Site_Connector_Audit_Log::record(
			'diagnostics_report',
			array(
				'tool'    => AI_Site_Connector_Permissions::TOOL_VIEW_DIAGNOSTICS,
				'status'  => AI_Site_Connector_Audit_Log::STATUS_SUCCESS,
				'summary' => 'Site capability report generated via WP-CLI.',
			)
		);
		if ( 'json' === $format ) {
			WP_CLI::line( wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		WP_CLI::print_value( $report, array( 'format' => $format ) );
	}

	/**
	 * Apply the same tool permission gate as REST and MCP (kill switch,
	 * read-only mode, WordPress capability, Permissions tab toggle and the
	 * ai_site_connector_can_execute_tool filter). A refusal is audited by
	 * the gate and exits 1.
	 *
	 * @param string $tool  Tool slug from AI_Site_Connector_Permissions.
	 * @param array  $assoc Associative CLI arguments (for --format=json errors).
	 */
	private static function require_tool( $tool, $assoc = array() ) {
		$check = AI_Site_Connector_Permissions::require_permission( $tool );
		if ( is_wp_error( $check ) ) {
			$data   = $check->get_error_data();
			$reason = is_array( $data ) && isset( $data['reason'] ) ? (string) $data['reason'] : '';
			$hint   = 'whitelist_off' === $reason ? sprintf( ' Enable "%s" under Tools > AI Site Connector > Permissions.', $tool ) : '';
			self::fail( $check, self::requested_format( $assoc ), sprintf( '%s (tool: %s, reason: %s)%s', $check->get_error_message(), $tool, $reason, $hint ) );
		}
	}

	/**
	 * Print a content update/rollback result, or exit 1 with the error code,
	 * message and any detail (e.g. which fields were refused).
	 *
	 * @param array|WP_Error $result Service result.
	 * @param string         $format json|yaml.
	 * @param array          $assoc  Associative CLI arguments (--format=json errors).
	 */
	private static function print_content_result( $result, $format, $assoc = array() ) {
		if ( is_wp_error( $result ) ) {
			$data   = $result->get_error_data();
			$detail = is_array( $data ) ? array_diff_key( $data, array( 'status' => true ) ) : array();
			self::fail( $result, self::requested_format( $assoc ), $result->get_error_code() . ': ' . $result->get_error_message() . ( $detail ? ' ' . wp_json_encode( $detail ) : '' ) );
		}
		WP_CLI::print_value( $result, array( 'format' => $format ) );
	}

	/**
	 * Gate of the media audit and duplicate scans: REST /media/audit and
	 * /media/duplicates need upload_files and the export_manifest tool.
	 *
	 * @param array $assoc Associative CLI arguments.
	 */
	private static function require_media_read_tool( $assoc ) {
		self::require_upload_files( $assoc );
		self::require_tool( AI_Site_Connector_Permissions::TOOL_EXPORT_MANIFEST, $assoc );
	}

	/**
	 * The upload_files check of the REST media routes (auth_upload), as a
	 * 403 rest_forbidden error document under --format=json.
	 *
	 * @param array $assoc Associative CLI arguments.
	 */
	private static function require_upload_files( $assoc ) {
		if ( ! current_user_can( 'upload_files' ) ) {
			self::fail( new WP_Error( 'rest_forbidden', 'The --user needs the upload_files capability.', array( 'status' => 403 ) ), self::requested_format( $assoc ) );
		}
	}

	/**
	 * Per-user results need a user: without --user, WordPress runs as
	 * nobody and these commands would print an empty, plausible-looking result.
	 */
	private static function require_user_context() {
		if ( ! get_current_user_id() ) {
			WP_CLI::error( 'Run with --user=<login>: results are limited to what that user may see.' );
		}
	}

	/**
	 * Commands that act site-wide must run as an administrator (--user=<admin>).
	 */
	private static function require_admin_context() {
		if ( ! current_user_can( 'manage_options' ) ) {
			WP_CLI::error( 'Run this as an administrator, e.g. --user=admin.' );
		}
	}

	/**
	 * Stream JSON errors are written to; null means STDERR (tests swap it).
	 *
	 * @var resource|null
	 */
	public static $error_stream = null;

	/**
	 * The --format the caller asked for, or '' when none was given.
	 *
	 * @param array $assoc Associative CLI arguments.
	 * @return string
	 */
	private static function requested_format( $assoc ) {
		return isset( $assoc['format'] ) ? (string) $assoc['format'] : '';
	}

	/**
	 * The machine-readable error document REST and MCP clients get:
	 * legacy code, stable canonical_code, message and data.
	 *
	 * @param WP_Error $error Service error.
	 * @return array<string, mixed>
	 */
	private static function error_document( $error ) {
		$code      = (string) $error->get_error_code();
		$canonical = class_exists( 'AI_Site_Connector_Errors' ) ? AI_Site_Connector_Errors::canonical_code( $code ) : $code;
		$data      = $error->get_error_data();
		if ( null === $data || '' === $data ) {
			$data = array();
		}
		if ( is_array( $data ) ) {
			$data['canonical_code'] = $canonical;
		}
		return array(
			'code'           => $code,
			'canonical_code' => $canonical,
			'message'        => (string) $error->get_error_message(),
			'data'           => $data,
		);
	}

	/**
	 * Exit 1 on a service error. With --format=json the error is one JSON
	 * document on stderr ({code, canonical_code, message, data}) so scripts
	 * can branch on it the way REST and MCP clients do; otherwise plain text.
	 *
	 * @param WP_Error $error   Service error.
	 * @param string   $format  Requested output format.
	 * @param string   $message Plain-text message override (hints, detail);
	 *                          the JSON document carries the raw message and data.
	 */
	private static function fail( $error, $format, $message = '' ) {
		if ( 'json' !== $format ) {
			WP_CLI::error( '' !== $message ? $message : $error->get_error_message() );
		}
		$stream = null !== self::$error_stream ? self::$error_stream : STDERR;
		fwrite( $stream, wp_json_encode( self::error_document( $error ) ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI stderr, not the filesystem.
		WP_CLI::halt( 1 );
	}

	/**
	 * One content-inventory page. A seam so unit tests can feed pages
	 * without a WordPress install.
	 *
	 * @param array $query Query args for AI_Site_Connector_Content_Inventory::query().
	 * @return array|WP_Error
	 */
	protected static function content_inventory_page( array $query ) {
		return AI_Site_Connector_Content_Inventory::query( $query );
	}

	/**
	 * R23API-03 / R24QA-01 / R59API-02: when a --format=csv export is cut off, say so on
	 * stderr (WP_CLI::warning) so stdout stays pure CSV and a redirected
	 * export is not silently incomplete.
	 *
	 * @param string $format Output format.
	 * @param string $hint   How to continue; empty when nothing is cut off.
	 */
	private static function warn_csv_cut_off( $format, $hint ) {
		if ( 'csv' === $format && '' !== $hint ) {
			WP_CLI::warning( $hint );
		}
	}

	/**
	 * Continuation hint for offset/after_id paged commands, or '' on the
	 * last page.
	 *
	 * @param int|null $next_offset   Next --offset, or null.
	 * @param int|null $next_after_id Next --after_id, or null.
	 * @param bool     $can_all       Whether the command takes --all.
	 */
	private static function next_page_hint( $next_offset, $next_after_id, $can_all ) {
		if ( null === $next_offset && null === $next_after_id ) {
			return '';
		}
		$next = null === $next_after_id
			? sprintf( '--offset=%d', $next_offset )
			: sprintf( '--after_id=%d', $next_after_id );
		return sprintf(
			'Output cut off: more rows remain. next_offset=%s next_after_id=%s (pass %s for the next page%s)',
			null === $next_offset ? 'none' : $next_offset,
			null === $next_after_id ? 'none' : $next_after_id,
			$next,
			$can_all ? ', or --all for every page' : ''
		);
	}

	/**
	 * Print rows with WP_CLI\Utils\format_items(), except --format=csv:
	 * that is written here, one RFC 4180 line per row with every cell
	 * quoted and formula-neutralised (csv_safe_cell()), so post titles,
	 * link text, filenames or redirect targets written by a less trusted
	 * account cannot run as spreadsheet formulas when an operator opens the
	 * export (R19SEC-01; the same writer as content-inventory). WP-CLI's
	 * own CSV writer is not used because fputcsv()'s backslash escape lets
	 * a value containing \" end its quoted cell early and start a new,
	 * unneutralised one.
	 *
	 * @param string   $format Output format.
	 * @param array    $items  Rows (arrays or objects).
	 * @param string[] $fields Columns.
	 */
	private static function output_items( $format, $items, $fields ) {
		if ( 'csv' !== $format ) {
			\WP_CLI\Utils\format_items( $format, $items, $fields );
			return;
		}
		WP_CLI::line( AI_Site_Connector_Content_Inventory::csv_line( $fields ) );
		foreach ( (array) $items as $item ) {
			$row   = is_object( $item ) ? get_object_vars( $item ) : (array) $item;
			$cells = array();
			foreach ( $fields as $field ) {
				$value = isset( $row[ $field ] ) ? $row[ $field ] : '';
				// Nested values as JSON, as WP-CLI's table and CSV output show them.
				$cells[] = is_array( $value ) || is_object( $value ) ? wp_json_encode( $value ) : $value;
			}
			WP_CLI::line( AI_Site_Connector_Content_Inventory::csv_line( $cells ) );
		}
	}

	/**
	 * Validate --format against an allow-list.
	 */
	private static function format( $assoc, array $allowed ) {
		$format = isset( $assoc['format'] ) ? (string) $assoc['format'] : $allowed[0];
		if ( ! in_array( $format, $allowed, true ) ) {
			WP_CLI::error( sprintf( 'Unsupported --format=%s. Use one of: %s.', $format, implode( ', ', $allowed ) ) );
		}
		return $format;
	}
}
