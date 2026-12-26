<?php
/**
 * Main plugin singleton.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Plugin {

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->boot();
		}
		return self::$instance;
	}

	private function boot() {
		add_action( 'init', array( __CLASS__, 'load_textdomain' ) );
		add_action( 'wp_initialize_site', array( __CLASS__, 'initialize_site' ), 200 );
		AI_Site_Connector_Roles::register_hooks();
		AI_Site_Connector_App_Password_Meta::register_hooks();
		AI_Site_Connector_App_Password_Resolver::register_hooks();
		AI_Site_Connector_Usage_Tracker::register_hooks();
		AI_Site_Connector_Paging::register_hooks();
		AI_Site_Connector_Audit_Log::register_hooks();
		AI_Site_Connector_Audit_Digest::register_hooks();
		AI_Site_Connector_Audit_Webhook::register_hooks();
		AI_Site_Connector_Permissions::register_hooks();
		AI_Site_Connector_Rate_Limiter::register_hooks();
		AI_Site_Connector_Diagnostics::register_hooks();
		AI_Site_Connector_Site_Health::register_hooks();
		AI_Site_Connector_SEO::register_hooks();
		AI_Site_Connector_Content_Update::register_hooks();
		AI_Site_Connector_Cache::register_hooks();
		AI_Site_Connector_Media::register_hooks();
		AI_Site_Connector_Export::register_hooks();
		AI_Site_Connector_REST_Controller::register_hooks();
		AI_Site_Connector_OpenAPI::register_hooks();
		AI_Site_Connector_Discovery::register_hooks();
		// Absent from the WordPress.org build (bin/build-release-zip.sh --wporg).
		if ( class_exists( 'AI_Site_Connector_Updater' ) ) {
			AI_Site_Connector_Updater::register_hooks();
		} else {
			self::clear_orphaned_updater_state();
		}
		if ( class_exists( 'AI_Site_Connector_Backup_Manager' ) ) {
			AI_Site_Connector_Backup_Manager::register_hooks();
		}
		AI_Site_Connector_API_Explorer::register_hooks();
		AI_Site_Connector_MCP_Server::register_hooks();
		AI_Site_Connector_Abilities::register_hooks();

		if ( is_admin() ) {
			AI_Site_Connector_Admin_Page::register_hooks();
			AI_Site_Connector_Onboarding::register_hooks();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'AI_Site_Connector_CLI' ) ) {
			// Public command surface — only hyphenated forms.
			//
			// We deliberately do NOT register the class itself as the parent
			// (`WP_CLI::add_command( 'ai-connector', 'AI_Site_Connector_CLI' )`)
			// because that would auto-expose every public PHP method as an
			// underscore-named subcommand, producing duplicate entries in
			// `wp help ai-connector`. PHP method names cannot contain hyphens,
			// so we map each hyphenated subcommand to its underscore method
			// explicitly. WP-CLI auto-synthesizes the parent help block from
			// the registered subcommands.
			foreach ( self::cli_commands() as $command => $method ) {
				WP_CLI::add_command( 'ai-connector ' . $command, array( 'AI_Site_Connector_CLI', $method ) );
			}
		}
	}

	/**
	 * The `wp ai-connector` subcommands, mapped to AI_Site_Connector_CLI
	 * methods. Listed here (not discovered) so the REST/MCP/WP-CLI parity
	 * test can compare them with the tools catalog (API-10).
	 *
	 * @return array<string, string> Subcommand => method.
	 */
	public static function cli_commands() {
		return array(
			'status'            => 'status',
			'health'            => 'health',
			'self-test'         => 'self_test',
			'create-user'       => 'create_user',
			'generate-password' => 'generate_password',
			'revoke-password'   => 'revoke_password',
			'rotate-password'   => 'rotate_password',
			'refresh-mcp-preset' => 'refresh_mcp_preset',
			'mcp-self-test'     => 'mcp_self_test',
			'routes'            => 'routes',
			'page-builder'      => 'page_builder',
			'redirects'         => 'redirects',
			'redirect-create'   => 'redirect_create',
			'redirect-delete'   => 'redirect_delete',
			'audit-log'         => 'audit_log',
			'content-inventory' => 'content_inventory',
			'media-audit'       => 'media_audit',
			'media-duplicates'  => 'media_duplicates',
			'broken-links'      => 'broken_links',
			'export'            => 'export',
			'disable'           => 'disable',
			'enable'            => 'enable',
			'update-content'    => 'update_content',
			'update-media'      => 'update_media',
			'rollback-content'  => 'rollback_content',
			'list-snapshots'    => 'list_snapshots',
			'stuck-snapshots'   => 'stuck_snapshots',
			'trash-content'     => 'trash_content',
			'search-replace'    => 'search_replace',
			'access-preview'    => 'access_preview',
			'taxonomies'        => 'taxonomies',
			'terms'             => 'terms',
			'resolve-url'       => 'resolve_url',
			'cache-purge'       => 'cache_purge',
			'media-sideload'    => 'media_sideload',
			'recent-changes'    => 'recent_changes',
			'site-report'       => 'site_report',
			// R5API-11: the remaining agent tools (includes/cli/trait-cli-tool-commands.php).
			'batch-update-content' => 'batch_update_content',
			'edit-block'           => 'edit_block',
			'list-blocks'          => 'list_blocks',
			'network-sites'        => 'network_sites',
			'network-site'         => 'network_site',
			'site-manifest'        => 'site_manifest',
			'media-manifest'       => 'media_manifest',
			'export-page'          => 'export_page',
			'acf-fields'           => 'acf_fields',
			'woocommerce-products' => 'woocommerce_products',
			'list-menus'           => 'list_menus',
			'list-revisions'       => 'list_revisions',
			'get-blocks'           => 'get_blocks',
			'list-comments'        => 'list_comments',
			'list-users'           => 'list_users',
			'list-block-parts'     => 'list_block_parts',
		);
	}

	/**
	 * The `wp ai-connector` subcommands backed by the in-process MCP read
	 * tools (includes/mcp/class-mcp-read-tools.php), which have no catalog
	 * entry: MCP tool => subcommand. The parity test and docs/FEATURES.md
	 * use it so these are not mistaken for operator-only commands (R5API-11).
	 *
	 * @return array<string, string>
	 */
	public static function read_tool_cli_commands() {
		return array(
			'wp_list_menus'       => 'list-menus',
			'wp_list_revisions'   => 'list-revisions',
			'wp_get_blocks'       => 'get-blocks',
			'wp_list_comments'    => 'list-comments',
			'wp_list_users'       => 'list-users',
			'wp_list_block_parts' => 'list-block-parts',
		);
	}

	/**
	 * Load translations shipped in languages/ (UX-06). The plugin is
	 * distributed from GitHub, not wordpress.org, so WordPress never
	 * downloads language packs for it; WP_LANG_DIR/plugins/ still wins
	 * when a site provides its own .mo there.
	 *
	 * @return void
	 */
	public static function load_textdomain() {
		load_plugin_textdomain( 'ai-site-connector', false, dirname( plugin_basename( AI_SITE_CONNECTOR_FILE ) ) . '/languages' );
	}

	/** The updater's cron hook and release cache, named here for builds without the updater. */
	const UPDATER_CRON_HOOK = 'ai_site_connector_update_check';
	const UPDATER_TRANSIENT = 'ai_site_connector_remote_release';

	/**
	 * A site switched from the GitHub build to the WordPress.org build
	 * (which ships without class-updater.php) keeps the daily update-check
	 * event and the cached release. Remove both once (OPS-18): the event is
	 * the marker, so later requests only read the autoloaded cron option.
	 *
	 * @return void
	 */
	public static function clear_orphaned_updater_state() {
		if ( ! wp_next_scheduled( self::UPDATER_CRON_HOOK ) ) {
			return;
		}
		wp_clear_scheduled_hook( self::UPDATER_CRON_HOOK );
		delete_site_transient( self::UPDATER_TRANSIENT );
	}

	/** Sites switched to per batch during a network activation. */
	const NETWORK_BATCH = 100;

	/**
	 * Activation hook. A network activation sets up every site of the
	 * network, not only the current one (COMPAT-06).
	 *
	 * @param bool $network_wide Passed by WordPress: true for a network activation.
	 * @return void
	 */
	public static function activate( $network_wide = false ) {
		// Clear stale update transients so the Updates card on the very first
		// admin visit shows the current state of GitHub releases, not whatever
		// was cached before activation (or stale data from a prior version).
		// Site transients are network-wide, so once is enough.
		delete_site_transient( self::UPDATER_TRANSIENT );
		delete_site_transient( 'update_plugins' );
		// Unwrap site-limited hashes that core may verify now (D2).
		if ( class_exists( 'AI_Site_Connector_App_Password_Meta' ) ) {
			AI_Site_Connector_App_Password_Meta::schedule_resync_all();
		}

		if ( ! $network_wide || ! is_multisite() ) {
			self::activate_site();
			flush_rewrite_rules();
			return;
		}

		// Bounded batches: never load the whole network into memory.
		$offset = 0;
		do {
			$site_ids = get_sites(
				array(
					'fields'  => 'ids',
					'number'  => self::NETWORK_BATCH,
					'offset'  => $offset,
					'orderby' => 'id',
					'order'   => 'ASC',
				)
			);
			foreach ( $site_ids as $site_id ) {
				self::activate_on_site( (int) $site_id );
			}
			$offset += self::NETWORK_BATCH;
		} while ( self::NETWORK_BATCH === count( $site_ids ) );
	}

	/**
	 * A site added to a network where the plugin is network-active gets the
	 * same setup as at activation: role, audit table, prune cron and the
	 * onboarding default (COMPAT-06). Runs after core has created the
	 * site's tables (wp_initialize_site priority 10).
	 *
	 * @param WP_Site|mixed $site New site (a WP_Site from core).
	 * @return void
	 */
	public static function initialize_site( $site ) {
		if ( ! ( $site instanceof WP_Site ) || ! is_multisite() ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		if ( ! is_plugin_active_for_network( AI_SITE_CONNECTOR_BASENAME ) ) {
			return;
		}
		self::activate_on_site( (int) $site->blog_id );
	}

	/**
	 * Run the per-site activation steps in another site's context.
	 *
	 * @param int $site_id Blog ID.
	 * @return void
	 */
	private static function activate_on_site( $site_id ) {
		switch_to_blog( $site_id );
		try {
			self::activate_site();
			// flush_rewrite_rules() would build the rules with the current
			// site's permalink setup; deleting them makes the switched-to
			// site rebuild its own on its next request.
			delete_option( 'rewrite_rules' );
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Per-site activation: everything stored in the current site's tables.
	 *
	 * @return void
	 */
	public static function activate_site() {
		AI_Site_Connector_Roles::ensure_role();
		AI_Site_Connector_Audit_Log::install_table();
		AI_Site_Connector_Audit_Log::maybe_schedule_cron();
		// Default new installs to "onboarding not yet completed" so the welcome notice shows.
		if ( false === get_option( AI_Site_Connector_Onboarding::OPTION, false )
			&& false === get_option( AI_Site_Connector_Onboarding::OPTION ) ) {
			add_option( AI_Site_Connector_Onboarding::OPTION, 0, '', false );
		}
		AI_Site_Connector_Audit_Log::record(
			'plugin_activated',
			array(
				'message' => sprintf( 'AI Site Connector v%s activated.', AI_SITE_CONNECTOR_VERSION ),
			)
		);
	}

	public static function deactivate() {
		AI_Site_Connector_Audit_Log::unschedule_cron();
		AI_Site_Connector_Audit_Digest::unschedule_cron();
		if ( class_exists( 'AI_Site_Connector_Updater' ) ) {
			AI_Site_Connector_Updater::unschedule_cron();
		} else {
			wp_clear_scheduled_hook( self::UPDATER_CRON_HOOK );
		}
		if ( class_exists( 'AI_Site_Connector_App_Password_Meta' ) ) {
			AI_Site_Connector_App_Password_Meta::unschedule_cron();
			// Install the site guard (or wrap restricted hashes) for sites
			// that no longer run us (D3, R16SEC-01).
			AI_Site_Connector_App_Password_Meta::schedule_resync_all();
		}
		AI_Site_Connector_Audit_Log::record(
			'plugin_deactivated',
			array(
				'message' => 'AI Site Connector deactivated. Logs, users, and application passwords are intentionally preserved.',
			)
		);
		// Webhook drain events (QAL-25, SEC2-21). Cleared after record():
		// recording plugin_deactivated can enqueue a webhook row and schedule
		// a fresh drain. The queued rows stay in the option; the next
		// enqueue after reactivation schedules a drain that delivers them.
		// wp_unschedule_hook() removes every event for the hook whatever its
		// args; wp_clear_scheduled_hook() without args would miss legacy
		// per-row delivery events scheduled with array( $row_id ).
		if ( class_exists( 'AI_Site_Connector_Audit_Webhook' ) ) {
			wp_unschedule_hook( AI_Site_Connector_Audit_Webhook::DRAIN_HOOK );
			wp_unschedule_hook( AI_Site_Connector_Audit_Webhook::DELIVERY_HOOK );
		}
		flush_rewrite_rules();
	}

	public static function is_https() {
		return is_ssl() || ( defined( 'FORCE_SSL_ADMIN' ) && FORCE_SSL_ADMIN );
	}

	/**
	 * Whether minting an Application Password is allowed on this request.
	 *
	 * Plain HTTP is allowed only with the explicit AI_SITE_CONNECTOR_ALLOW_HTTP
	 * constant. WP_DEBUG is deliberately NOT an opt-in: many production sites
	 * run with it on, and it says nothing about transport security.
	 *
	 * @return bool
	 */
	public static function require_https() {
		if ( self::is_https() ) {
			return true;
		}
		if ( defined( 'AI_SITE_CONNECTOR_ALLOW_HTTP' ) && AI_SITE_CONNECTOR_ALLOW_HTTP ) {
			return true;
		}
		return false;
	}

	/**
	 * Whether this plugin is active, and whether network-wide, so an update
	 * or rollback can restore the same scope afterwards (#130).
	 *
	 * @return array{active:bool, network:bool}
	 */
	public static function activation_state() {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$network = is_multisite() && is_plugin_active_for_network( AI_SITE_CONNECTOR_BASENAME );
		return array(
			'active'  => $network || is_plugin_active( AI_SITE_CONNECTOR_BASENAME ),
			'network' => $network,
		);
	}

	/**
	 * Re-activate with the scope recorded by activation_state(). A no-op
	 * when the plugin was inactive before.
	 *
	 * @param array{active:bool, network:bool} $state  Recorded state.
	 * @param bool                             $silent Skip activation hooks.
	 * @return true|WP_Error|null
	 */
	public static function restore_activation( array $state, $silent ) {
		if ( empty( $state['active'] ) ) {
			return null;
		}
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		return activate_plugin( AI_SITE_CONNECTOR_BASENAME, '', ! empty( $state['network'] ), (bool) $silent );
	}

	/**
	 * Why Application Passwords are unavailable, when the cause can be
	 * confirmed (#133, COMPAT-05). Only an enabled setting in a loaded
	 * plugin is attributed; plugin presence alone is not a diagnosis.
	 * Returns null when passwords are available or the cause is unknown.
	 *
	 * The settings_label and doc_label keys name the blocking plugin on the
	 * notice's button and documentation link (R39UX-01).
	 *
	 * @param WP_User|null $user Optional target for per-user restrictions.
	 * @return array{source:string, message:string, fix:string, settings_url:string, settings_label:string, doc_url:string, doc_label:string}|null
	 */
	public static function app_passwords_blocker( $user = null ) {
		if ( self::app_passwords_available() ) {
			if ( $user instanceof WP_User && function_exists( 'wp_is_application_passwords_available_for_user' ) && ! wp_is_application_passwords_available_for_user( $user ) ) {
				return self::solid_app_passwords_blocker( $user );
			}
			return null;
		}
		if ( class_exists( 'wfConfig' ) && is_callable( array( 'wfConfig', 'get' ) ) && wfConfig::get( 'loginSec_disableApplicationPasswords' ) ) {
			return array(
				'source'       => 'wordfence',
				'message'      => __( 'Wordfence is blocking Application Passwords: its "Disable WordPress application passwords" option is on.', 'ai-site-connector' ),
				'fix'          => __( 'In Wordfence → All Options → Brute Force Protection, uncheck "Disable WordPress application passwords", save, then reload this page. Only that one option needs to change.', 'ai-site-connector' ),
				'settings_url'   => admin_url( 'admin.php?page=WordfenceWAF&subpage=waf_options#wf-option-loginSec-disableApplicationPasswords-label' ),
				'settings_label' => __( 'Open Wordfence options', 'ai-site-connector' ),
				'doc_url'        => 'https://www.wordfence.com/help/firewall/brute-force/#disable-wordpress-application-passwords',
				'doc_label'      => __( 'Wordfence documentation for this option', 'ai-site-connector' ),
			);
		}
		if ( '1' === (string) self::aios_setting( 'aiowps_disable_application_password' ) ) {
			return array(
				'source'       => 'aios',
				'message'      => __( 'All-In-One Security (AIOS) is blocking Application Passwords: "Disable application password" is enabled.', 'ai-site-connector' ),
				'fix'          => __( 'In AIOS → User Security → Additional settings, turn off "Disable application password", save, then reload this page.', 'ai-site-connector' ),
				'settings_url'   => admin_url( 'admin.php?page=aiowpsec_usersec&tab=additional' ),
				'settings_label' => __( 'Open AIOS user security settings', 'ai-site-connector' ),
				'doc_url'        => 'https://wordpress.org/plugins/all-in-one-wp-security-and-firewall/',
				'doc_label'      => __( 'AIOS plugin page on WordPress.org', 'ai-site-connector' ),
			);
		}
		return null;
	}

	/** Confirm Solid Security's actual user-group match, not just its presence. */
	private static function solid_app_passwords_blocker( WP_User $user ) {
		if ( ! is_callable( array( 'ITSEC_Modules', 'is_active' ) ) || ! ITSEC_Modules::is_active( 'two-factor' )
			|| ! is_callable( array( 'ITSEC_Modules', 'get_setting' ) ) || ! is_callable( array( 'ITSEC_Modules', 'get_container' ) )
			|| ! is_callable( array( 'iThemesSecurity\\User_Groups\\Match_Target', 'for_user' ) ) ) {
			return null;
		}
		$container = ITSEC_Modules::get_container();
		if ( ! is_object( $container ) || ! is_callable( array( $container, 'get' ) ) ) {
			return null;
		}
		$matcher = $container->get( 'iThemesSecurity\\User_Groups\\Matcher' );
		if ( ! is_object( $matcher ) || ! is_callable( array( $matcher, 'matches' ) )
			|| $matcher->matches( \iThemesSecurity\User_Groups\Match_Target::for_user( $user ), ITSEC_Modules::get_setting( 'two-factor', 'application_passwords_group' ) ) ) {
			return null;
		}
		return array(
			'source'       => 'solid_security',
			'message'      => __( 'Solid Security is blocking Application Passwords for this user: the user is outside the allowed Application Passwords group.', 'ai-site-connector' ),
			'fix'          => __( 'In Security → Settings → User Groups, enable "Application Passwords" for a group containing the connector user, then retry.', 'ai-site-connector' ),
			'settings_url'   => admin_url( 'admin.php?page=itsec' ),
			'settings_label' => __( 'Open Solid Security settings', 'ai-site-connector' ),
			'doc_url'        => 'https://wordpress.org/plugins/better-wp-security/',
			'doc_label'      => __( 'Solid Security plugin page on WordPress.org', 'ai-site-connector' ),
		);
	}

	/**
	 * Enabled REST restrictions, with their actual scope and remediation.
	 *
	 * These settings can permit authenticated requests, so their presence
	 * must never be treated as proof that the connector cannot sign in.
	 *
	 * @return array[]
	 */
	public static function rest_api_restrictions() {
		$restrictions = array();
		if ( is_callable( array( 'SG_Security\\Options_Service\\Options_Service', 'is_enabled' ) ) && \SG_Security\Options_Service\Options_Service::is_enabled( 'rest_user_enumeration' ) ) {
			$restrictions[] = array(
				'source'       => 'siteground_security',
				'message'      => __( 'SiteGround Security Optimizer has "User Enumeration Protection" enabled. It restricts unauthenticated /wp/v2/users and numeric user routes; authenticated requests and /wp/v2/users/me are exempt.', 'ai-site-connector' ),
				'fix'          => __( 'For intentionally public user routes, review Security Optimizer → Site Security → User Enumeration Protection. This setting does not need to be disabled for an authenticated connector.', 'ai-site-connector' ),
				'settings_url' => admin_url( 'admin.php?page=site-security' ),
			);
		}
		if ( is_callable( array( 'ITSEC_Modules', 'is_active' ) ) && is_callable( array( 'ITSEC_Modules', 'get_setting' ) ) && ITSEC_Modules::is_active( 'wordpress-tweaks' ) && 'restrict-access' === ITSEC_Modules::get_setting( 'wordpress-tweaks', 'rest_api' ) ) {
			$restrictions[] = array(
				'source'       => 'solid_security',
				'message'      => __( 'Solid Security (formerly iThemes Security) restricts REST API access through WordPress Tweaks. Access depends on the requested route and the authenticated user capabilities.', 'ai-site-connector' ),
				'fix'          => __( 'In Security → Settings → Advanced → WordPress Tweaks → REST API, select "Default Access" if the connector route is denied by this restriction.', 'ai-site-connector' ),
				'settings_url' => admin_url( 'admin.php?page=itsec' ),
			);
		}
		if ( '1' === (string) self::aios_setting( 'aiowps_disallow_unauthorized_rest_requests' ) ) {
			$restrictions[] = array(
				'source'       => 'aios',
				'message'      => __( 'All-In-One Security (AIOS) has "Disallow unauthorized REST requests" enabled. Allowed authenticated roles and whitelisted routes can still connect.', 'ai-site-connector' ),
				'fix'          => __( 'In AIOS → Firewall → PHP rules → WP REST API, allow the connector user role under "User roles allowed access when logged in", review the route whitelist, or turn off "Disallow unauthorized REST requests".', 'ai-site-connector' ),
				'settings_url' => admin_url( 'admin.php?page=aiowpsec_firewall&tab=php-rules' ),
			);
		}
		if ( class_exists( 'Disable_REST_API' ) ) {
			$options = get_option( 'disable_rest_api_options', array() );
			$rules   = isset( $options['roles'] ) && is_array( $options['roles'] ) ? $options['roles'] : array();
			$limited = isset( $options['default_allow'] ) && ! $options['default_allow'];
			foreach ( $rules as $rule ) {
				if ( isset( $rule['default_allow'] ) && ! $rule['default_allow'] ) {
					$limited = true;
				}
			}
			if ( $limited && ! apply_filters( 'dra_allow_rest_api', false ) ) {
				$restrictions[] = array(
					'source'       => 'disable_rest_api',
					'message'      => __( 'Disable REST API has access restrictions for one or more user roles. Its default anonymous restriction does not prevent allowed authenticated roles from connecting.', 'ai-site-connector' ),
					'fix'          => __( 'In Settings → Disable REST API, select the connector user role and choose "Allow Full REST API Access" or allow its required routes, including /wp/v2/users/me and ai-site-connector/v1 routes.', 'ai-site-connector' ),
					'settings_url' => admin_url( 'options-general.php?page=disable_rest_api_settings' ),
				);
			}
		}
		return $restrictions;
	}

	/** Read AIOS runtime configuration only when the plugin is loaded. */
	private static function aios_setting( $key ) {
		global $aio_wp_security;
		return isset( $aio_wp_security->configs ) && is_callable( array( $aio_wp_security->configs, 'get_value' ) )
			? $aio_wp_security->configs->get_value( $key )
			: null;
	}

	public static function app_passwords_available() {
		return class_exists( 'WP_Application_Passwords' )
			&& function_exists( 'wp_is_application_passwords_available' )
			&& wp_is_application_passwords_available();
	}

	/**
	 * Whether WordPress core itself turns Application Passwords off because
	 * the request is plain HTTP and the environment type is not "local"
	 * (wp_is_application_passwords_supported()). AI_SITE_CONNECTOR_ALLOW_HTTP
	 * cannot change that, so notices name HTTPS or WP_ENVIRONMENT_TYPE
	 * instead (R39UX-02).
	 *
	 * @return bool
	 */
	public static function app_passwords_off_over_plain_http() {
		if ( self::app_passwords_available() ) {
			return false;
		}
		if ( function_exists( 'wp_is_application_passwords_supported' ) ) {
			return ! wp_is_application_passwords_supported();
		}
		// WordPress 5.6-5.8 ran the same check inline in wp_is_application_passwords_available().
		return ! is_ssl() && function_exists( 'wp_get_environment_type' ) && 'local' !== wp_get_environment_type();
	}

	public static function rest_reachable() {
		$url       = rest_url( 'wp/v2' );
		$sslverify = (bool) apply_filters( 'ai_site_connector_loopback_sslverify', true );
		// Include the URL and TLS policy so site changes cannot reuse an old probe.
		$key    = 'ai_site_connector_rest_reachable_' . md5( $url . '|' . (int) $sslverify );
		$cached = get_transient( $key );
		if ( is_array( $cached ) && isset( $cached['reachable'] ) ) {
			return (bool) $cached['reachable'];
		}
		$response = wp_remote_get(
			$url,
			array(
				'timeout'   => 5,
				// Same explicit TLS override as the credentialed diagnostics probe.
				'sslverify' => $sslverify,
			)
		);
		$reachable = false;
		if ( ! is_wp_error( $response ) ) {
			$status = (int) wp_remote_retrieve_response_code( $response );
			$body   = json_decode( wp_remote_retrieve_body( $response ), true );
			// A WAF/login HTML page can return 200. Require the namespace index,
			// not merely a non-server-error status, before declaring REST usable.
			$reachable = $status >= 200 && $status < 300
				&& 'challenge' !== wp_remote_retrieve_header( $response, 'cf-mitigated' )
				&& is_array( $body ) && isset( $body['namespace'], $body['routes'] )
				&& 'wp/v2' === $body['namespace'] && is_array( $body['routes'] );
		}
		// Wrap false as data: get_transient() also uses false for a cache miss.
		set_transient( $key, array( 'reachable' => $reachable ), 5 * MINUTE_IN_SECONDS );
		return $reachable;
	}
}
