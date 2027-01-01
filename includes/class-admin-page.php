<?php
/**
 * Tools → AI Site Connector admin page.
 *
 * The facade: menu, assets, routing (render_page()), flash notices and
 * the shared form helpers. Each tab's renderer and admin-post handlers
 * live in a class under includes/admin/ (QAL-11); the hooks and every
 * public method stay here as delegating wrappers.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Admin_Page {

	const PAGE_SLUG    = 'ai-site-connector';
	/**
	 * Legacy shared nonce action. Every admin-post form now signs its own
	 * admin-post action name instead (SEC-25), so a nonce leaked from one
	 * form cannot authorize another. No form or handler uses it any more
	 * (the webhook forms were the last, R4-01); it stays defined so older
	 * add-ons and tests that reference it keep loading.
	 */
	const NONCE_ACTION = 'ai_site_connector_action';
	const NONCE_FIELD  = 'ai_site_connector_nonce';
	const FLASH_OPTION = 'ai_site_connector_flash';
	const PARENT_FILE  = 'tools.php';

	/** Id of the "MCP (all tools)" scope preset (SEC-24). */
	const MCP_PRESET_ID = 'mcp_all_tools';

	/** GitHub base for documentation links; see {@see docs_base()}. */
	const DOCS_BASE = 'https://github.com/tyhallcsu/ai-site-connector/blob/main/';

	public static function register_hooks() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_post_ai_site_connector_create_user', array( __CLASS__, 'handle_create_user' ) );
		add_action( 'admin_post_ai_site_connector_generate_password', array( __CLASS__, 'handle_generate_password' ) );
		add_action( 'admin_post_ai_site_connector_revoke_password', array( __CLASS__, 'handle_revoke_password' ) );
		add_action( 'admin_post_ai_site_connector_rotate_password', array( __CLASS__, 'handle_rotate_password' ) );
		add_action( 'admin_post_ai_site_connector_refresh_mcp_preset', array( __CLASS__, 'handle_refresh_mcp_preset' ) );
		add_action( 'admin_post_ai_site_connector_test_rest', array( __CLASS__, 'handle_test_rest' ) );
		add_action( 'admin_post_ai_site_connector_live_signin_check', array( __CLASS__, 'handle_live_signin_check' ) );
		add_action( 'admin_post_ai_site_connector_prune_log', array( __CLASS__, 'handle_prune_log' ) );
		add_action( 'admin_post_ai_site_connector_save_uninstall_pref', array( __CLASS__, 'handle_save_uninstall_pref' ) );
		add_action( 'admin_post_ai_site_connector_export_write', array( __CLASS__, 'handle_export_write' ) );
		add_action( 'admin_post_ai_site_connector_export_audit_csv', array( __CLASS__, 'handle_export_audit_csv' ) );
		add_action( 'admin_post_ai_site_connector_export_diagnostics', array( __CLASS__, 'handle_export_diagnostics' ) );
		add_action( 'admin_post_ai_site_connector_save_retention', array( __CLASS__, 'handle_save_retention' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_filter( 'admin_title', array( __CLASS__, 'filter_admin_title' ) );
		// Lives here, not in the GitHub updater, so the WordPress.org build
		// (which ships without class-updater.php) has the link too (R5UX-21).
		add_filter( 'plugin_action_links_' . AI_SITE_CONNECTOR_BASENAME, array( __CLASS__, 'plugin_action_links' ) );
	}

	/**
	 * Installed Plugins row action that opens this page (R5UX-21).
	 *
	 * @param string[] $links Existing action links.
	 * @return string[]
	 */
	public static function plugin_action_links( $links ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return $links;
		}
		$link = sprintf(
			'<a href="%1$s">%2$s</a>',
			esc_url( self::tab_url( 'overview' ) ),
			esc_html__( 'Settings', 'ai-site-connector' )
		);
		return array_merge( array( 'settings' => $link ), (array) $links );
	}

	/**
	 * Public alias for {@see flash()}. Lets sister classes (Permissions,
	 * Cache, Export) post a flash message without duplicating the
	 * transient handling.
	 *
	 * @param string $msg   Message.
	 * @param string $type  Notice type.
	 * @param array  $extra Extra render data.
	 * @param int    $ttl   Seconds the flash survives unread (R15UX-02).
	 */
	public static function flash_public( $msg, $type = 'success', $extra = array(), $ttl = self::FLASH_TTL ) {
		self::flash( $msg, $type, $extra, $ttl );
	}

	/**
	 * Public alias for {@see consume_flash()}: read and delete the current
	 * user's ordinary flash. For screens outside this page that show its
	 * notices (the Installed Plugins update check). A notice that holds a
	 * new password is left for this page, which can render it (R59UX-01).
	 *
	 * @return array|null {msg, type, extra} or null when there is none.
	 */
	public static function consume_flash_public() {
		return self::consume_flash( self::flash_key() );
	}

	/**
	 * Read and delete the current user's notice that holds a new password
	 * (R59UX-01).
	 *
	 * @return array|null {msg, type, extra} or null when there is none.
	 */
	public static function consume_secret_flash() {
		return self::consume_flash( self::flash_key( true ) );
	}

	/**
	 * Whether the current user has an unread notice that holds a new
	 * password (R59UX-01). If so, its lifetime starts again, so it is still
	 * there for the page the caller redirects to.
	 *
	 * @return bool
	 */
	public static function keep_secret_flash() {
		$key  = self::flash_key( true );
		$data = get_transient( $key );
		if ( ! is_array( $data ) ) {
			return false;
		}
		set_transient( $key, $data, self::FLASH_TTL );
		return true;
	}

	/**
	 * Public alias for {@see redirect_back()}.
	 *
	 * @param string $tab   Tab to land on.
	 * @param array  $extra Extra query args, e.g. array( 'ai_user' => 12 ).
	 */
	public static function redirect_back_public( $tab = 'overview', array $extra = array() ) {
		self::redirect_back( $tab, $extra );
	}

	public static function register_menu() {
		add_management_page(
			__( 'AI Site Connector', 'ai-site-connector' ),
			__( 'AI Site Connector', 'ai-site-connector' ),
			'manage_options',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	public static function enqueue_assets( $hook ) {
		if ( 'tools_page_' . self::PAGE_SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'ai-site-connector-admin', AI_SITE_CONNECTOR_URL . 'assets/admin.css', array(), AI_SITE_CONNECTOR_VERSION );
		wp_enqueue_script( 'ai-site-connector-admin', AI_SITE_CONNECTOR_URL . 'assets/admin.js', array(), AI_SITE_CONNECTOR_VERSION, true );
		wp_localize_script( 'ai-site-connector-admin', 'aiSiteConnectorAdmin', self::script_config() );
	}

	/**
	 * Everything assets/admin.js needs (UX-24): translated strings and the
	 * API Explorer's AJAX endpoint and nonce. The page carries no inline
	 * script, so it works under a strict admin Content-Security-Policy.
	 *
	 * @return array{i18n: array<string, string>, explorer: array<string, string>}
	 */
	public static function script_config() {
		return array(
			'i18n'     => self::script_strings(),
			'explorer' => array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'action'  => AI_Site_Connector_API_Explorer::AJAX_ACTION,
				'nonce'   => wp_create_nonce( AI_Site_Connector_API_Explorer::NONCE ),
			),
		);
	}

	/**
	 * Translated strings for assets/admin.js (UX-07, UX-21).
	 *
	 * @return array<string, string>
	 */
	public static function script_strings() {
		return array(
			'copied'       => __( 'Copied!', 'ai-site-connector' ),
			'copiedStatus' => __( 'Copied to the clipboard.', 'ai-site-connector' ),
			'copyFailed'   => __( 'Copy failed: the text is selected, press Ctrl+C (Cmd+C on a Mac).', 'ai-site-connector' ),
			'secretGenerated' => __( 'A new secret was generated and is shown in the field. Copy it to your receiver, then save.', 'ai-site-connector' ),
			/* translators: %s: path parameter name. */
			'missingParam' => __( 'Enter a value for the path parameter "%s" first.', 'ai-site-connector' ),
			/* translators: 1: HTTP method, 2: REST route. */
			'confirmWrite' => __( 'Send a real %1$s request to %2$s as your administrator account? It can change this site, for example purge caches or update content.', 'ai-site-connector' ),
			/* translators: 1: HTTP method, 2: REST route. */
			'confirmWriteBody' => __( 'Send a real %1$s request to %2$s with the JSON body from the box below as your administrator account? It can change this site, for example purge caches or update content.', 'ai-site-connector' ),
			'invalidBody'  => __( 'The JSON body is not a valid JSON object, so nothing was sent. Fix the body, for example remove a trailing comma or quote the keys, or clear it to send no body.', 'ai-site-connector' ),
			/* translators: 1: HTTP method, 2: REST route. */
			'running'      => __( '%1$s %2$s — running…', 'ai-site-connector' ),
			/* translators: 1: HTTP method, 2: REST route, 3: HTTP status code. */
			'httpStatus'   => __( '%1$s %2$s — HTTP %3$s', 'ai-site-connector' ),
			/* translators: 1: HTTP method, 2: REST route. */
			'requestError' => __( '%1$s %2$s — error', 'ai-site-connector' ),
			/* translators: 1: HTTP method, 2: REST route, 3: why the request was refused. */
			'requestErrorWithReason' => __( '%1$s %2$s — refused: %3$s', 'ai-site-connector' ),
			/* translators: 1: HTTP method, 2: REST route. */
			'networkError' => __( '%1$s %2$s — network error', 'ai-site-connector' ),
			/* translators: 1: HTTP method, 2: REST route. */
			'timedOut'     => __( '%1$s %2$s — no response after 30 seconds. The request may still finish on the server: check the Audit tab before you send it again.', 'ai-site-connector' ),
			/* translators: 1: HTTP method, 2: REST route. */
			'sessionExpired' => __( '%1$s %2$s — your session expired. Reload the page, then try again.', 'ai-site-connector' ),
			/* translators: 1: HTTP method, 2: REST route. */
			'signedOut'    => __( '%1$s %2$s — you are signed out. Sign in again, then reload the page.', 'ai-site-connector' ),
			/* translators: 1: HTTP method, 2: REST route, 3: HTTP status code. */
			'serverError'  => __( '%1$s %2$s — the server returned HTTP %3$s instead of a response', 'ai-site-connector' ),
		);
	}

	/**
	 * Nonce + referer hidden fields, like wp_nonce_field() but without its
	 * id attribute: tabs render several forms, and repeated ids are invalid
	 * markup. check_admin_referer() reads the field by name, so handlers are
	 * unchanged.
	 *
	 * Pass the form's admin-post action as $action (SEC-25): its handler
	 * verifies exactly that action, never a nonce shared across forms.
	 *
	 * @param string $action Nonce action.
	 * @param string $name   Request field name.
	 */
	public static function nonce_field( $action = self::NONCE_ACTION, $name = self::NONCE_FIELD ) {
		printf( '<input type="hidden" name="%1$s" value="%2$s" />', esc_attr( $name ), esc_attr( wp_create_nonce( $action ) ) );
		wp_referer_field();
	}

	/**
	 * Explain why Application Passwords are unavailable: the confirmed cause
	 * and its fix (#133), or $fallback when the cause is unknown.
	 *
	 * @param string $fallback Generic text for an unknown cause ('' prints nothing).
	 */
	public static function render_app_passwords_blocker( $fallback ) {
		$blocker = AI_Site_Connector_Plugin::app_passwords_blocker();
		if ( ! $blocker ) {
			if ( '' !== $fallback ) {
				echo '<p class="notice notice-error">' . esc_html( $fallback ) . '</p>';
			}
			return;
		}
		self::render_app_passwords_blocker_notice( $blocker );
	}

	/**
	 * The notice for a confirmed blocker. The button and documentation link
	 * name the plugin that blocks (R39UX-01): an AIOS site was told to open
	 * Wordfence options while both links led to AIOS pages.
	 *
	 * @param array $blocker AI_Site_Connector_Plugin::app_passwords_blocker() result.
	 */
	public static function render_app_passwords_blocker_notice( array $blocker ) {
		$settings_label = isset( $blocker['settings_label'] ) ? $blocker['settings_label'] : __( 'Open the blocking plugin\'s settings', 'ai-site-connector' );
		$doc_label      = isset( $blocker['doc_label'] ) ? $blocker['doc_label'] : __( 'Documentation for this setting', 'ai-site-connector' );
		?>
		<div class="notice notice-error inline asc-app-passwords-blocker">
			<p><strong><?php echo esc_html( $blocker['message'] ); ?></strong></p>
			<p><?php echo esc_html( $blocker['fix'] ); ?></p>
			<p>
				<?php if ( current_user_can( 'manage_options' ) ) : ?>
					<a class="button button-secondary" href="<?php echo esc_url( $blocker['settings_url'] ); ?>"><?php echo esc_html( $settings_label ); ?></a>
				<?php endif; ?>
				<a href="<?php echo esc_url( $blocker['doc_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $doc_label ); ?><?php self::render_new_tab_cue(); ?></a>
			</p>
		</div>
		<?php
	}

	/** Flash extras that carry a credential or the link that releases one. */
	const FLASH_SECRET_EXTRAS = array( 'connection_pack', 'download_url' );

	/** Seconds an unread flash is kept, unless its caller asks for longer. */
	const FLASH_TTL = 60;

	/**
	 * Transient key of the current user's flash. A notice that holds a new
	 * password has its own key, so no other notice replaces it before it
	 * was read (R59UX-01).
	 *
	 * @param bool $secret Key of the notice that holds a new password.
	 * @return string
	 */
	private static function flash_key( $secret = false ) {
		return self::FLASH_OPTION . ( $secret ? '_secret_' : '_' ) . get_current_user_id();
	}

	/**
	 * Whether flash extras carry a new password or its download link.
	 *
	 * @param array $extra Flash extras.
	 * @return bool
	 */
	private static function has_secret_extras( array $extra ) {
		return (bool) array_intersect( self::FLASH_SECRET_EXTRAS, array_keys( array_filter( $extra ) ) );
	}

	/**
	 * Store a notice for the next page load of the current user.
	 *
	 * Extras go into the transient encrypted (UX-19, SEC-11): after a
	 * password is generated they hold the plaintext Application Password
	 * and its one-time download link, and transients land in wp_options or
	 * a persistent object cache. If encryption is unavailable the secret
	 * extras are dropped and the notice says so; nothing is stored in the
	 * clear.
	 *
	 * @param string $msg   Message.
	 * @param string $type  'success', 'warning', 'info' or 'error' (UX-20).
	 * @param array  $extra Extra render data.
	 * @param int    $ttl   Seconds the flash survives unread; a download
	 *                      that does not reload the page needs longer.
	 */
	private static function flash( $msg, $type = 'success', $extra = array(), $ttl = self::FLASH_TTL ) {
		$data = array(
			'msg'  => (string) $msg,
			'type' => (string) $type,
		);
		// Chosen before sealing: "the password could not be shown" must not be replaced either.
		$key = self::flash_key( self::has_secret_extras( (array) $extra ) );
		if ( $extra ) {
			$sealed = AI_Site_Connector_Secret_Box::seal( $extra, self::flash_context() );
			if ( '' !== $sealed ) {
				$data['extra_sealed'] = $sealed;
			} else {
				$dropped = array_intersect( self::FLASH_SECRET_EXTRAS, array_keys( $extra ) );
				foreach ( $dropped as $secret_key ) {
					unset( $extra[ $secret_key ] );
				}
				if ( $dropped ) {
					$extra['secrets_withheld'] = true;
				}
				$data['extra'] = $extra;
			}
		}
		set_transient( $key, $data, max( 1, (int) $ttl ) );
	}

	/**
	 * CSS classes for a flash notice (UX-20): success, warning and info keep
	 * their own colour, anything else is an error. Notices are dismissible,
	 * except one that carries a new password or its download link, which
	 * must stay on screen until the admin has copied it.
	 *
	 * @param string $type   Flash type.
	 * @param array  $extra  Flash extras.
	 * @return string
	 */
	public static function notice_classes( $type, array $extra = array() ) {
		$type    = in_array( $type, array( 'success', 'warning', 'info' ), true ) ? $type : 'error';
		$classes = 'notice notice-' . $type;
		if ( ! self::has_secret_extras( $extra ) ) {
			$classes .= ' is-dismissible';
		}
		return $classes;
	}

	/**
	 * Secret_Box context for the current user's flash.
	 *
	 * @return string
	 */
	private static function flash_context() {
		return 'admin-flash|' . get_current_user_id();
	}

	/**
	 * Read and delete a flash of the current user, decrypting its extras.
	 *
	 * @param string $key flash_key() result.
	 * @return array|null {msg, type, extra} or null.
	 */
	private static function consume_flash( $key ) {
		$data = get_transient( $key );
		if ( ! $data ) {
			return null;
		}
		delete_transient( $key );
		if ( ! is_array( $data ) ) {
			return null;
		}
		$extra = isset( $data['extra'] ) && is_array( $data['extra'] ) ? $data['extra'] : array();
		if ( isset( $data['extra_sealed'] ) ) {
			$opened = AI_Site_Connector_Secret_Box::open( $data['extra_sealed'], self::flash_context() );
			$extra  = is_array( $opened ) ? $opened : array( 'secrets_withheld' => true );
		}
		return array(
			'msg'   => isset( $data['msg'] ) ? (string) $data['msg'] : '',
			'type'  => isset( $data['type'] ) ? (string) $data['type'] : 'success',
			'extra' => $extra,
		);
	}

	/**
	 * @param string $tab   Tab to land on.
	 * @param array  $extra Extra query args, e.g. array( 'ai_user' => 12 ).
	 */
	private static function redirect_back( $tab = 'overview', array $extra = array() ) {
		wp_safe_redirect( self::tab_url( $tab, $extra ) );
		exit;
	}

	/**
	 * Admin URL for one tab of this page. add_query_arg() does not encode
	 * values, so $extra is encoded here (R62UX-01): callers pass raw values.
	 *
	 * @param string $tab   Tab key.
	 * @param array  $extra Extra query args, not URL-encoded.
	 * @return string
	 */
	public static function tab_url( $tab, array $extra = array() ) {
		return add_query_arg(
			array_merge(
				rawurlencode_deep( $extra ),
				array(
					'page' => self::PAGE_SLUG,
					'tab'  => sanitize_key( $tab ),
				)
			),
			self::page_base_url()
		);
	}

	/**
	 * Admin screen this page hangs off (add_management_page() puts it under
	 * Tools). GET forms post here with a hidden page field; every link to a
	 * tab goes through {@see tab_url()} instead (QAL-06).
	 *
	 * @return string
	 */
	public static function page_base_url() {
		return admin_url( self::PARENT_FILE );
	}

	const ADMIN_CONFIRM_PHRASE = 'I UNDERSTAND THIS GRANTS FULL SITE ACCESS';

	/**
	 * Moved to AI_Site_Connector_Admin_Wizard (QAL-11); kept for existing callers and the admin_post hook.
	 *
	 * @see AI_Site_Connector_Admin_Wizard::handle_create_user()
	 */
	public static function handle_create_user() {
		AI_Site_Connector_Admin_Wizard::handle_create_user();
	}

	/**
	 * Moved to AI_Site_Connector_Admin_App_Passwords (QAL-11); kept for existing callers and the admin_post hook.
	 *
	 * @see AI_Site_Connector_Admin_App_Passwords::handle_generate_password()
	 */
	public static function handle_generate_password() {
		AI_Site_Connector_Admin_App_Passwords::handle_generate_password();
	}

	/**
	 * Moved to AI_Site_Connector_Admin_App_Passwords (QAL-11); kept for existing callers.
	 *
	 * @see AI_Site_Connector_Admin_App_Passwords::multi_scope_preset_ids()
	 */
	public static function multi_scope_preset_ids() {
		return AI_Site_Connector_Admin_App_Passwords::multi_scope_preset_ids();
	}

	/**
	 * Moved to AI_Site_Connector_Admin_App_Passwords (QAL-11); kept for existing callers.
	 *
	 * @see AI_Site_Connector_Admin_App_Passwords::parse_scopes_input()
	 */
	public static function parse_scopes_input( $raw ) {
		return AI_Site_Connector_Admin_App_Passwords::parse_scopes_input( $raw );
	}

	/**
	 * Moved to AI_Site_Connector_Admin_App_Passwords (QAL-11); kept for existing callers.
	 *
	 * @see AI_Site_Connector_Admin_App_Passwords::parse_expires_input()
	 */
	public static function parse_expires_input( $raw, $tz = null, $now = null ) {
		return AI_Site_Connector_Admin_App_Passwords::parse_expires_input( $raw, $tz, $now );
	}

	/**
	 * A Unix time in the site timezone and the site's date/time formats
	 * (UX-22). Admin screens used to print raw UTC.
	 *
	 * @param int  $timestamp Unix time.
	 * @param bool $date_only Date without the time.
	 * @return string
	 */
	public static function format_local_time( $timestamp, $date_only = false ) {
		$format = (string) get_option( 'date_format', 'Y-m-d' );
		if ( ! $date_only ) {
			$format .= ' ' . (string) get_option( 'time_format', 'H:i' );
		}
		return (string) wp_date( $format, (int) $timestamp );
	}

	/**
	 * format_local_time() for a UTC MySQL datetime, as stored in the audit
	 * log's created_at column.
	 *
	 * @param string $utc_mysql 'Y-m-d H:i:s' in UTC.
	 * @return string The input unchanged when it does not parse.
	 */
	public static function format_local_mysql( $utc_mysql ) {
		$dt = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', (string) $utc_mysql, new DateTimeZone( 'UTC' ) );
		return $dt ? self::format_local_time( $dt->getTimestamp() ) : (string) $utc_mysql;
	}

	/**
	 * Moved to AI_Site_Connector_Admin_Audit (QAL-11); kept for existing callers.
	 *
	 * @see AI_Site_Connector_Admin_Audit::audit_filter_bound()
	 */
	public static function audit_filter_bound( $value, $end_of_day, $tz = null ) {
		return AI_Site_Connector_Admin_Audit::audit_filter_bound( $value, $end_of_day, $tz );
	}

	/**
	 * Human label for the site timezone, shown next to the expiry field.
	 *
	 * @return string e.g. "America/Denver" or "UTC+05:30".
	 */
	public static function site_timezone_label() {
		$name = function_exists( 'wp_timezone_string' ) ? wp_timezone_string() : 'UTC';
		if ( preg_match( '/^[+-]\d{2}:\d{2}$/', $name ) ) {
			$name = 'UTC' . $name;
		}
		return $name;
	}

	/**
	 * Moved to AI_Site_Connector_Admin_App_Passwords (QAL-11); kept for existing callers.
	 *
	 * @see AI_Site_Connector_Admin_App_Passwords::connection_pack_extras()
	 */
	public static function connection_pack_extras( $user_id, array $cred ) {
		return AI_Site_Connector_Admin_App_Passwords::connection_pack_extras( $user_id, $cred );
	}

	/**
	 * Moved to AI_Site_Connector_Admin_App_Passwords (QAL-11); kept for existing callers and the admin_post hook.
	 *
	 * @see AI_Site_Connector_Admin_App_Passwords::handle_revoke_password()
	 */
	public static function handle_revoke_password() {
		AI_Site_Connector_Admin_App_Passwords::handle_revoke_password();
	}

	/**
	 * Moved to AI_Site_Connector_Admin_App_Passwords (QAL-11); kept for existing callers and the admin_post hook.
	 *
	 * @see AI_Site_Connector_Admin_App_Passwords::handle_rotate_password()
	 */
	public static function handle_rotate_password() {
		AI_Site_Connector_Admin_App_Passwords::handle_rotate_password();
	}

	/**
	 * Admin-post hook for the stale "MCP (all tools)" preset refresh (R4-06).
	 *
	 * @see AI_Site_Connector_Admin_App_Passwords::handle_refresh_mcp_preset()
	 */
	public static function handle_refresh_mcp_preset() {
		AI_Site_Connector_Admin_App_Passwords::handle_refresh_mcp_preset();
	}

	/**
	 * Moved to AI_Site_Connector_Admin_Audit (QAL-11); kept for existing callers and the admin_post hook.
	 *
	 * @see AI_Site_Connector_Admin_Audit::handle_save_uninstall_pref()
	 */
	public static function handle_save_uninstall_pref() {
		AI_Site_Connector_Admin_Audit::handle_save_uninstall_pref();
	}

	/**
	 * Moved to AI_Site_Connector_Admin_Audit (QAL-11); kept for existing callers and the admin_post hook.
	 *
	 * @see AI_Site_Connector_Admin_Audit::handle_prune_log()
	 */
	public static function handle_prune_log() {
		AI_Site_Connector_Admin_Audit::handle_prune_log();
	}

	/**
	 * Moved to AI_Site_Connector_Admin_Connection (QAL-11); kept for existing callers and the admin_post hook.
	 *
	 * @see AI_Site_Connector_Admin_Connection::handle_test_rest()
	 */
	public static function handle_test_rest() {
		AI_Site_Connector_Admin_Connection::handle_test_rest();
	}

	/**
	 * Moved to AI_Site_Connector_Admin_Connection (QAL-11); kept for existing callers.
	 *
	 * @see AI_Site_Connector_Admin_Connection::allowed_return_tab()
	 */
	public static function allowed_return_tab( $requested, array $allowed, $fallback ) {
		return AI_Site_Connector_Admin_Connection::allowed_return_tab( $requested, $allowed, $fallback );
	}

	/**
	 * Moved to AI_Site_Connector_Admin_Connection (QAL-11); kept for existing callers and the admin_post hook.
	 *
	 * @see AI_Site_Connector_Admin_Connection::handle_live_signin_check()
	 */
	public static function handle_live_signin_check() {
		AI_Site_Connector_Admin_Connection::handle_live_signin_check();
	}

	/**
	 * R16UX-05 (WCAG 2.4.2): name the loaded tab in the document title, so
	 * screen-reader and multi-tab users can tell the sections apart, e.g.
	 * "Audit Log ‹ AI Site Connector ‹ Site — WordPress". Other screens keep
	 * their title.
	 *
	 * @param string $admin_title Title WordPress built for the screen.
	 * @return string
	 */
	public static function filter_admin_title( $admin_title ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! is_object( $screen ) || 'tools_page_' . self::PAGE_SLUG !== $screen->id ) {
			return $admin_title;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only tab routing; no state change.
		$requested = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$nav = self::nav_groups( class_exists( 'AI_Site_Connector_Onboarding' ) && ! AI_Site_Connector_Onboarding::is_completed() );
		return self::title_with_tab( (string) $admin_title, $requested, $nav );
	}

	/**
	 * Prefix a document title with the label of the tab that will render
	 * (after {@see resolve_tab()}, so an unknown tab names Overview).
	 *
	 * @param string $admin_title Title to prefix.
	 * @param string $requested   Requested tab key.
	 * @param array  $nav         Output of {@see nav_groups()}.
	 * @return string
	 */
	public static function title_with_tab( $admin_title, $requested, array $nav ) {
		$tab = self::resolve_tab( $requested, $nav );
		foreach ( $nav as $group ) {
			if ( isset( $group['tabs'][ $tab ] ) && '' !== (string) $group['tabs'][ $tab ] ) {
				return sprintf(
					/* translators: 1: admin tab name, e.g. "Audit Log". 2: the rest of the browser title, e.g. "AI Site Connector ‹ My Site — WordPress". */
					__( '%1$s &lsaquo; %2$s', 'ai-site-connector' ),
					esc_html( (string) $group['tabs'][ $tab ] ),
					$admin_title
				);
			}
		}
		return $admin_title;
	}

	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only tab routing; no state change.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		// R59UX-01: the new password first, then what was said since.
		$flashes = array_filter( array( self::consume_secret_flash(), self::consume_flash_public() ) );
		$nav     = self::nav_groups( class_exists( 'AI_Site_Connector_Onboarding' ) && ! AI_Site_Connector_Onboarding::is_completed() );
		$tab     = self::resolve_tab( $tab, $nav );
		?>
		<div class="wrap ai-site-connector-wrap">
			<div class="asc-page-header">
				<img class="asc-page-logo" src="<?php echo esc_url( add_query_arg( 'ver', AI_SITE_CONNECTOR_VERSION, AI_SITE_CONNECTOR_URL . 'assets/ai-site-connector-mark-128.png' ) ); ?>" alt="" width="64" height="64" />
				<div>
					<h1><?php esc_html_e( 'AI Site Connector', 'ai-site-connector' ); ?></h1>
					<p class="description"><?php esc_html_e( 'Connect Claude / Codex / AI agents to this WordPress site over the REST API using Application Passwords. WordPress.com is not required.', 'ai-site-connector' ); ?></p>
				</div>
			</div>
			<?php // Core's common.js moves admin notices to just after this marker, keeping them out of the header. ?>
			<hr class="wp-header-end">

			<?php echo wp_kses_post( self::kill_switch_notice_html( self::kill_switch_state() ) ); // R18UX-01: no output while enabled. ?><?php foreach ( $flashes as $flash ) : ?>
				<div class="<?php echo esc_attr( self::notice_classes( $flash['type'], $flash['extra'] ) ); ?>">
					<p><?php echo esc_html( $flash['msg'] ); ?></p>
					<?php if ( ! empty( $flash['extra']['preflight'] ) ) : ?>
						<?php self::render_preflight_result( $flash['extra']['preflight'] ); ?>
					<?php endif; ?>
					<?php if ( ! empty( $flash['extra']['audit_url'] ) ) : ?>
						<p><a href="<?php echo esc_url( $flash['extra']['audit_url'] ); ?>"><?php esc_html_e( 'View the audit log', 'ai-site-connector' ); ?></a></p>
					<?php endif; ?>
					<?php if ( ! empty( $flash['extra']['secrets_withheld'] ) ) : ?>
						<p><strong><?php esc_html_e( 'The new password could not be shown: this server cannot encrypt it for the page reload, and it is never stored in plain text. Rotate the password to try again.', 'ai-site-connector' ); ?></strong></p>
					<?php endif; ?>
					<?php if ( ! empty( $flash['extra']['download_url'] ) ) : ?>
						<?php self::render_pack_download_url( $flash['extra']['download_url'], isset( $flash['extra']['download_ttl'] ) ? (int) $flash['extra']['download_ttl'] : 300 ); ?>
					<?php endif; ?>
					<?php if ( ! empty( $flash['extra']['connection_pack'] ) ) : ?>
						<?php self::render_connection_pack( $flash['extra']['connection_pack'] ); ?>
					<?php endif; ?>
					<?php if ( ! empty( $flash['extra']['cache_report'] ) ) : ?>
						<?php self::render_cache_report( $flash['extra']['cache_report'] ); ?>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>

			<nav class="nav-tab-wrapper asc-nav" aria-label="<?php esc_attr_e( 'AI Site Connector sections', 'ai-site-connector' ); ?>">
				<?php foreach ( $nav as $group ) : ?>
					<span class="asc-nav-group" role="group" aria-label="<?php echo esc_attr( $group['label'] ); ?>">
						<span class="asc-nav-group-label" aria-hidden="true"><?php echo esc_html( $group['label'] ); ?></span>
						<?php foreach ( $group['tabs'] as $key => $label ) : ?>
							<?php if ( $tab === $key ) : ?>
								<a href="<?php echo esc_url( self::tab_url( $key ) ); ?>" class="nav-tab nav-tab-active" aria-current="page"><?php echo esc_html( $label ); ?></a>
							<?php else : ?>
								<a href="<?php echo esc_url( self::tab_url( $key ) ); ?>" class="nav-tab"><?php echo esc_html( $label ); ?></a>
							<?php endif; ?>
						<?php endforeach; ?>
					</span>
				<?php endforeach; ?>
			</nav>

			<?php
			switch ( $tab ) {
				case 'onboarding':
					if ( class_exists( 'AI_Site_Connector_Onboarding' ) ) {
						AI_Site_Connector_Onboarding::render_view();
					} else {
						AI_Site_Connector_Admin_Overview::render_overview();
					}
					break;
				case 'connection':
					AI_Site_Connector_Admin_Connection::render_connection_test();
					break;
				case 'wizard':
					AI_Site_Connector_Admin_Wizard::render_wizard();
					break;
				case 'credentials':
					AI_Site_Connector_Admin_App_Passwords::render_credentials();
					break;
				case 'permissions':
					AI_Site_Connector_Admin_Permissions::render_permissions();
					break;
				case 'audit':
					AI_Site_Connector_Admin_Audit::render_audit();
					break;
				case 'api':
					AI_Site_Connector_Admin_API::render_api_explorer();
					break;
				case 'diagnostics':
					AI_Site_Connector_Admin_Diagnostics::render_diagnostics();
					break;
				case 'export':
					AI_Site_Connector_Admin_Export::render_export();
					break;
				case 'docs':
					AI_Site_Connector_Admin_Docs::render_docs();
					break;
				case 'overview':
				default:
					AI_Site_Connector_Admin_Overview::render_overview();
					break;
			}
			?>
		</div>
		<?php
	}

	/**
	 * The tab to render (UX-27): the requested key when the nav shows it,
	 * otherwise Overview. A stale bookmark (or Get Started once setup is
	 * complete) then renders a tab that is also highlighted, rather than
	 * Overview content under no active tab.
	 *
	 * @param string $requested Sanitized ?tab= value.
	 * @param array  $nav       {@see nav_groups()} output.
	 * @return string
	 */
	public static function resolve_tab( $requested, array $nav ) {
		foreach ( $nav as $group ) {
			if ( isset( $group['tabs'] ) && is_array( $group['tabs'] ) && array_key_exists( (string) $requested, $group['tabs'] ) ) {
				return (string) $requested;
			}
		}
		return 'overview';
	}

	/**
	 * Page tabs in labelled groups (UX-26): setting a connection up,
	 * controlling what it may do, and tools for working with it. Tab keys
	 * are unchanged so existing links keep working.
	 *
	 * @param bool $with_onboarding Include the Get Started tab.
	 * @return array<int, array{label:string, tabs:array<string, string>}>
	 */
	public static function nav_groups( $with_onboarding ) {
		$setup = array();
		if ( $with_onboarding ) {
			$setup['onboarding'] = __( 'Get Started', 'ai-site-connector' );
		}
		$setup['overview']    = __( 'Overview', 'ai-site-connector' );
		$setup['wizard']      = __( 'Setup Wizard', 'ai-site-connector' );
		$setup['credentials'] = __( 'Credentials', 'ai-site-connector' );
		$setup['connection']  = __( 'Connection Test', 'ai-site-connector' );
		return array(
			array(
				'label' => __( 'Set up', 'ai-site-connector' ),
				'tabs'  => $setup,
			),
			array(
				'label' => __( 'Control', 'ai-site-connector' ),
				'tabs'  => array(
					'permissions' => __( 'Permissions', 'ai-site-connector' ),
					'audit'       => __( 'Audit Log', 'ai-site-connector' ),
				),
			),
			array(
				'label' => __( 'Tools', 'ai-site-connector' ),
				'tabs'  => array(
					'api'         => __( 'API Explorer', 'ai-site-connector' ),
					'diagnostics' => __( 'Diagnostics', 'ai-site-connector' ),
					'export'      => __( 'Export', 'ai-site-connector' ),
					'docs'        => __( 'Docs', 'ai-site-connector' ),
				),
			),
		);
	}

	/**
	 * The connector kill switch as the admin screens show it (R18UX-01).
	 * It is turned on and off with `wp ai-connector disable|enable` only, so
	 * without this nothing in wp-admin said why every tool was denied.
	 *
	 * @return array{disabled:bool, by:string, at:string} 'by' (user login)
	 *         and 'at' (UTC MySQL time) come from the latest
	 *         connector_disabled audit row and are '' when it is missing.
	 */
	public static function kill_switch_state() {
		$state = array(
			'disabled' => class_exists( 'AI_Site_Connector_Permissions' ) && AI_Site_Connector_Permissions::is_disabled(),
			'by'       => '',
			'at'       => '',
		);
		if ( ! $state['disabled'] ) {
			return $state;
		}
		$rows = AI_Site_Connector_Audit_Log::recent( 1, array( 'action' => 'connector_disabled' ) );
		$row  = is_array( $rows ) && $rows ? $rows[0] : null;
		if ( is_object( $row ) ) {
			$state['at'] = isset( $row->created_at ) ? (string) $row->created_at : '';
			$actor       = isset( $row->actor_user_id ) ? (int) $row->actor_user_id : 0;
			$user        = $actor > 0 ? get_userdata( $actor ) : false;
			if ( $user ) {
				$state['by'] = (string) $user->user_login;
			}
		}
		return $state;
	}

	/**
	 * Error notice shown above every tab while the kill switch is on.
	 *
	 * @param array{disabled:bool, by:string, at:string} $state {@see kill_switch_state()}.
	 * @return string HTML, '' while the connector is enabled.
	 */
	public static function kill_switch_notice_html( array $state ) {
		if ( empty( $state['disabled'] ) ) {
			return '';
		}
		$html  = '<div class="notice notice-error inline asc-kill-switch-notice"><p><strong>' . esc_html__( 'AI Site Connector is disabled on this site.', 'ai-site-connector' ) . '</strong> ';
		$html .= esc_html__( 'Every plugin REST route except /health, including the MCP endpoint, answers 503 and every tool is denied, so tool checks on these screens show Denied. Application Passwords are not revoked.', 'ai-site-connector' ) . '</p>';
		if ( '' !== $state['by'] && '' !== $state['at'] ) {
			$html .= '<p>' . esc_html(
				sprintf(
					/* translators: 1: user login, 2: date and time. */
					__( 'Turned off by %1$s on %2$s.', 'ai-site-connector' ),
					$state['by'],
					self::format_local_mysql( $state['at'] )
				)
			) . '</p>';
		}
		$html .= '<p>' . sprintf(
			/* translators: %s: the WP-CLI command, in a code element. */
			esc_html__( 'The switch is changed with WP-CLI only. Run %s to turn the connector back on.', 'ai-site-connector' ),
			'<code>' . esc_html( 'wp ai-connector enable --user=<administrator>' ) . '</code>'
		) . ' <a href="' . esc_url( self::tab_url( 'audit', array( 'filter_action' => 'connector_disabled' ) ) ) . '">' . esc_html__( 'See who turned it off in the audit log', 'ai-site-connector' ) . '</a></p></div>';
		return $html;
	}

	public static function status_badge( $ok, $label_ok, $label_bad ) {
		$class = $ok ? 'asc-ok' : 'asc-bad';
		$label = $ok ? $label_ok : $label_bad;
		return '<span class="asc-badge ' . esc_attr( $class ) . '">' . esc_html( $label ) . '</span>';
	}

	/**
	 * Moved to AI_Site_Connector_Admin_App_Passwords (QAL-11); kept for existing callers.
	 *
	 * @see AI_Site_Connector_Admin_App_Passwords::credential_restrictions()
	 */
	public static function credential_restrictions( array $extras, $now = null ) {
		return AI_Site_Connector_Admin_App_Passwords::credential_restrictions( $extras, $now );
	}

	/**
	 * Moved to AI_Site_Connector_Admin_Audit (QAL-11); kept for existing callers.
	 *
	 * @see AI_Site_Connector_Admin_Audit::audit_credential_label()
	 */
	public static function audit_credential_label( $user_id, $uuid ) {
		return AI_Site_Connector_Admin_Audit::audit_credential_label( $user_id, $uuid );
	}

	private static function render_pack_download_url( $download_url, $ttl_seconds ) {
		if ( empty( $download_url ) ) {
			return;
		}
		$minutes = max( 1, (int) round( $ttl_seconds / 60 ) );
		?>
		<div class="asc-pack-download">
			<strong><?php esc_html_e( 'One-time-token download:', 'ai-site-connector' ); ?></strong>
			<?php
			echo esc_html(
				sprintf(
					/* translators: %d: minutes until expiry. */
					_n(
						'this signed URL opens a page with a Download button. The pack JSON downloads exactly once, and the link self-revokes after %d minute. Chat link previews do not use it up. DM it to a teammate without pasting the password into chat.',
						'this signed URL opens a page with a Download button. The pack JSON downloads exactly once, and the link self-revokes after %d minutes. Chat link previews do not use it up. DM it to a teammate without pasting the password into chat.',
						$minutes,
						'ai-site-connector'
					),
					$minutes
				)
			);
			?>
			<br />
			<pre class="asc-codeblock" data-copy tabindex="0"><?php echo esc_html( $download_url ); ?></pre>
			<button type="button" class="button" data-asc-copy="prev" data-asc-js-only hidden><?php esc_html_e( 'Copy download URL', 'ai-site-connector' ); ?></button><?php self::render_copy_status(); ?>
		</div>
		<?php
	}

	private static function render_preflight_result( $preflight ) {
		if ( ! is_array( $preflight ) || empty( $preflight['status'] ) ) {
			return;
		}
		$status = $preflight['status'];
		$code   = isset( $preflight['code'] ) ? $preflight['code'] : '';
		$hint   = isset( $preflight['hint'] ) ? $preflight['hint'] : '';
		$badge_class = 'pass' === $status ? 'asc-ok' : ( 'skipped' === $status ? 'asc-warn' : 'asc-bad' );
		$badge_label = 'pass' === $status
			? __( 'Pre-flight ✓ verified', 'ai-site-connector' )
			: ( 'skipped' === $status
				? __( 'Pre-flight skipped', 'ai-site-connector' )
				: sprintf(
					/* translators: %s: HTTP status code or error code. */
					__( 'Pre-flight ✗ failed (%s)', 'ai-site-connector' ),
					(string) $code
				) );
		?>
		<p class="asc-preflight">
			<span class="asc-badge <?php echo esc_attr( $badge_class ); ?>"><?php echo esc_html( $badge_label ); ?></span>
			<span class="asc-preflight-hint"><?php echo esc_html( $hint ); ?></span>
		</p>
		<?php
	}

	private static function render_connection_pack( $pack ) {
		$formats = AI_Site_Connector_Connection_Formats::all( $pack );
		if ( empty( $formats ) ) {
			return;
		}
		// Unique id prefix per render so multiple packs on one page don't collide.
		$group = 'asc-fmt-' . substr( md5( wp_json_encode( $pack ) . microtime( true ) ), 0, 8 );
		?>
		<div class="asc-pack asc-format-picker" data-asc-tabs>
			<h2><?php esc_html_e( 'Connection pack — copy now, you will not see this password again', 'ai-site-connector' ); ?></h2>
			<p class="description"><strong><?php esc_html_e( 'Save this in a password manager. Do not commit it to git.', 'ai-site-connector' ); ?></strong></p>
			<p class="description"><?php self::render_web_connector_note(); ?></p>

			<?php
			/*
			 * WAI-ARIA tabs (UX-08). assets/admin.js wires up selection, arrow
			 * keys and roving tabindex, then hides the inactive panels. Without
			 * JS the tab strip stays hidden and every panel is shown with its
			 * own heading, so the one-time password is never out of reach.
			 * No per-format CSS: any format all() returns gets a working tab (UX-09).
			 */
			?>
			<div class="asc-fmt-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Connection format', 'ai-site-connector' ); ?>" hidden>
				<?php foreach ( $formats as $idx => $fmt ) : ?>
					<button
						type="button"
						role="tab"
						id="<?php echo esc_attr( $group . '-tab-' . $fmt['id'] ); ?>"
						class="asc-fmt-tab"
						aria-controls="<?php echo esc_attr( $group . '-panel-' . $fmt['id'] ); ?>"
						aria-selected="<?php echo 0 === $idx ? 'true' : 'false'; ?>"
						tabindex="<?php echo 0 === $idx ? '0' : '-1'; ?>"
						data-asc-format="<?php echo esc_attr( $fmt['id'] ); ?>"
					><?php echo esc_html( $fmt['label'] ); ?></button>
				<?php endforeach; ?>
			</div>

			<div class="asc-fmt-panels">
				<?php foreach ( $formats as $fmt ) : ?>
					<section
						id="<?php echo esc_attr( $group . '-panel-' . $fmt['id'] ); ?>"
						class="asc-fmt-panel"
						role="tabpanel"
						aria-labelledby="<?php echo esc_attr( $group . '-tab-' . $fmt['id'] ); ?>"
						tabindex="0"
						data-asc-format="<?php echo esc_attr( $fmt['id'] ); ?>"
					>
						<h3 class="asc-fmt-panel-title"><?php echo esc_html( $fmt['label'] ); ?></h3>
						<p class="description"><?php echo esc_html( $fmt['hint'] ); ?></p>
						<pre class="asc-codeblock" data-copy tabindex="0"><?php echo esc_html( $fmt['code'] ); ?></pre>
						<button type="button" class="button" data-asc-copy="prev" data-asc-js-only hidden><?php
							/* translators: %s: format label, e.g. "Claude Desktop (MCP)". */
							echo esc_html( sprintf( __( 'Copy %s', 'ai-site-connector' ), $fmt['label'] ) );
						?></button>
						<?php self::render_copy_status(); ?>
					</section>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Live region that follows a copy button and reports the outcome (UX-21).
	 */
	public static function render_copy_status() {
		echo '<span class="asc-copy-status" role="status" aria-live="polite"></span>';
	}

	/**
	 * Moved to AI_Site_Connector_Admin_Audit (QAL-11); kept for existing callers.
	 *
	 * @see AI_Site_Connector_Admin_Audit::webhook_format_labels()
	 */
	public static function webhook_format_labels() {
		return AI_Site_Connector_Admin_Audit::webhook_format_labels();
	}

	/**
	 * Moved to AI_Site_Connector_Admin_Audit (QAL-11); kept for existing callers.
	 *
	 * @see AI_Site_Connector_Admin_Audit::audit_status_labels()
	 */
	public static function audit_status_labels() {
		return AI_Site_Connector_Admin_Audit::audit_status_labels();
	}

	/**
	 * One-line pointer for ChatGPT and claude.ai web connectors, which cannot
	 * use this pack (UX-11).
	 */
	private static function render_web_connector_note() {
		echo wp_kses(
			sprintf(
				/* translators: 1: URL of the connection guide section, 2: "opens in a new tab" cue inside the link. */
				__( 'ChatGPT connectors and claude.ai custom connectors are not supported yet: they need OAuth and cannot send this Basic-auth header. <a href="%1$s" target="_blank" rel="noopener noreferrer">Why, and what to use instead%2$s</a>.', 'ai-site-connector' ),
				esc_url( self::docs_base() . 'docs/CLAUDE_CONNECTION_GUIDE.md#chatgpt-and-claudeai-web-connectors' ),
				self::new_tab_cue()
			),
			array(
				'a'    => array(
					'href'   => true,
					'target' => true,
					'rel'    => true,
				),
				'span' => array(
					'class'       => true,
					'aria-hidden' => true,
				),
			)
		);
	}

	/**
	 * Cue for a link that opens in a new tab (R5UX-22): visually hidden
	 * text for screen readers plus a decorative external-link icon. Goes
	 * inside the link, just before the closing </a>; the link itself
	 * carries rel="noopener noreferrer".
	 *
	 * @return string Escaped HTML.
	 */
	public static function new_tab_cue() {
		return '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'ai-site-connector' ) . '</span>'
			. '<span class="dashicons dashicons-external asc-external-icon" aria-hidden="true"></span>';
	}

	/**
	 * Print {@see new_tab_cue()}.
	 */
	public static function render_new_tab_cue() {
		echo '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'ai-site-connector' ) . '</span>'
			. '<span class="dashicons dashicons-external asc-external-icon" aria-hidden="true"></span>';
	}

	/**
	 * Moved to AI_Site_Connector_Admin_Docs (QAL-11); kept for existing callers.
	 *
	 * @see AI_Site_Connector_Admin_Docs::docs_base()
	 */
	public static function docs_base( $version = null ) {
		return AI_Site_Connector_Admin_Docs::docs_base( $version );
	}

	/**
	 * Moved to AI_Site_Connector_Admin_Docs (QAL-11); kept for existing callers.
	 *
	 * @see AI_Site_Connector_Admin_Docs::quick_starts()
	 */
	public static function quick_starts() {
		return AI_Site_Connector_Admin_Docs::quick_starts();
	}

	/**
	 * Moved to AI_Site_Connector_Admin_Docs (QAL-11); kept for existing callers.
	 *
	 * @see AI_Site_Connector_Admin_Docs::docs_links()
	 *
	 * @param string|null $base Docs base URL.
	 * @return array<string, string>
	 */
	public static function docs_links( $base = null ) {
		return AI_Site_Connector_Admin_Docs::docs_links( $base );
	}

	// === New tabs (v0.2.0) ====================================================

	/**
	 * Moved to AI_Site_Connector_Admin_Audit (QAL-11); kept for existing callers and the admin_post hook.
	 *
	 * @see AI_Site_Connector_Admin_Audit::handle_save_retention()
	 */
	public static function handle_save_retention() {
		AI_Site_Connector_Admin_Audit::handle_save_retention();
	}

	/**
	 * Moved to AI_Site_Connector_Admin_Diagnostics (QAL-11); kept for existing callers and the admin_post hook.
	 *
	 * @see AI_Site_Connector_Admin_Diagnostics::handle_export_diagnostics()
	 */
	public static function handle_export_diagnostics() {
		AI_Site_Connector_Admin_Diagnostics::handle_export_diagnostics();
	}

	/** Helper to render the cache report stored on a flash $extra. */
	private static function render_cache_report( $report ) {
		?>
		<div class="asc-pack">
			<h2><?php esc_html_e( 'Cache purge report', 'ai-site-connector' ); ?></h2>
			<table class="asc-kv">
				<tr><th><?php esc_html_e( 'Purged', 'ai-site-connector' ); ?></th><td><code><?php echo esc_html( implode( ', ', (array) $report['purged'] ) ); ?></code></td></tr>
				<tr><th><?php esc_html_e( 'Skipped', 'ai-site-connector' ); ?></th><td><code><?php echo esc_html( implode( ', ', (array) $report['skipped'] ) ); ?></code></td></tr>
				<?php if ( ! empty( $report['notes'] ) ) : ?>
					<tr><th><?php esc_html_e( 'Notes', 'ai-site-connector' ); ?></th><td><ul class="asc-cache-notes"><?php foreach ( (array) $report['notes'] as $note ) : ?><li><?php echo esc_html( $note ); ?></li><?php endforeach; ?></ul></td></tr>
				<?php endif; ?>
				<?php if ( ! empty( $report['warnings'] ) ) : ?>
					<tr><th><?php esc_html_e( 'Warnings', 'ai-site-connector' ); ?></th><td><pre class="asc-codeblock" tabindex="0"><?php echo esc_html( implode( "\n", (array) $report['warnings'] ) ); ?></pre></td></tr>
				<?php endif; ?>
			</table>
		</div>
		<?php
	}

	/**
	 * Moved to AI_Site_Connector_Admin_Export (QAL-11); kept for existing callers and the admin_post hook.
	 *
	 * @see AI_Site_Connector_Admin_Export::handle_export_write()
	 */
	public static function handle_export_write() {
		AI_Site_Connector_Admin_Export::handle_export_write();
	}

	/**
	 * Moved to AI_Site_Connector_Admin_Export (QAL-11); kept for existing callers.
	 *
	 * @see AI_Site_Connector_Admin_Export::partial_export_message()
	 */
	public static function partial_export_message( array $data, $bytes ) {
		return AI_Site_Connector_Admin_Export::partial_export_message( $data, $bytes );
	}

	/**
	 * Moved to AI_Site_Connector_Admin_Audit (QAL-11); kept for existing callers and the admin_post hook.
	 *
	 * @see AI_Site_Connector_Admin_Audit::handle_export_audit_csv()
	 */
	public static function handle_export_audit_csv() {
		AI_Site_Connector_Admin_Audit::handle_export_audit_csv();
	}
}
