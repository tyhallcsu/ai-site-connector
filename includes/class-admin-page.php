<?php
/**
 * Tools → AI Site Connector admin page.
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
	 * form cannot authorize another; only the webhook settings forms still
	 * use this until their own change lands.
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
		add_action( 'admin_post_ai_site_connector_test_rest', array( __CLASS__, 'handle_test_rest' ) );
		add_action( 'admin_post_ai_site_connector_live_signin_check', array( __CLASS__, 'handle_live_signin_check' ) );
		add_action( 'admin_post_ai_site_connector_prune_log', array( __CLASS__, 'handle_prune_log' ) );
		add_action( 'admin_post_ai_site_connector_save_uninstall_pref', array( __CLASS__, 'handle_save_uninstall_pref' ) );
		add_action( 'admin_post_ai_site_connector_export_write', array( __CLASS__, 'handle_export_write' ) );
		add_action( 'admin_post_ai_site_connector_export_audit_csv', array( __CLASS__, 'handle_export_audit_csv' ) );
		add_action( 'admin_post_ai_site_connector_export_diagnostics', array( __CLASS__, 'handle_export_diagnostics' ) );
		add_action( 'admin_post_ai_site_connector_save_retention', array( __CLASS__, 'handle_save_retention' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
	}

	/**
	 * Public alias for {@see flash()}. Lets sister classes (Permissions,
	 * Cache, Export) post a flash message without duplicating the
	 * transient handling.
	 */
	public static function flash_public( $msg, $type = 'success', $extra = array() ) {
		self::flash( $msg, $type, $extra );
	}

	/**
	 * Public alias for {@see consume_flash()}: read and delete the current
	 * user's flash. For screens outside this page that show its notices
	 * (the Installed Plugins update check).
	 *
	 * @return array|null {msg, type, extra} or null when there is none.
	 */
	public static function consume_flash_public() {
		return self::consume_flash();
	}

	/** Public alias for {@see redirect_back()}. */
	public static function redirect_back_public( $tab = 'overview' ) {
		self::redirect_back( $tab );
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
			/* translators: %s: path parameter name. */
			'missingParam' => __( 'Enter a value for the path parameter "%s" first.', 'ai-site-connector' ),
			/* translators: 1: HTTP method, 2: REST route. */
			'confirmWrite' => __( 'Send a real %1$s request to %2$s as your administrator account? It can change this site, for example purge caches or update content.', 'ai-site-connector' ),
			/* translators: 1: HTTP method, 2: REST route. */
			'running'      => __( '%1$s %2$s — running…', 'ai-site-connector' ),
			/* translators: 1: HTTP method, 2: REST route, 3: HTTP status code. */
			'httpStatus'   => __( '%1$s %2$s — HTTP %3$s', 'ai-site-connector' ),
			/* translators: 1: HTTP method, 2: REST route. */
			'requestError' => __( '%1$s %2$s — error', 'ai-site-connector' ),
			/* translators: 1: HTTP method, 2: REST route. */
			'networkError' => __( '%1$s %2$s — network error', 'ai-site-connector' ),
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
	private static function nonce_field( $action = self::NONCE_ACTION, $name = self::NONCE_FIELD ) {
		printf( '<input type="hidden" name="%1$s" value="%2$s" />', esc_attr( $name ), esc_attr( wp_create_nonce( $action ) ) );
		wp_referer_field();
	}

	/**
	 * Explain why Application Passwords are unavailable: the confirmed cause
	 * and its fix (#133), or $fallback when the cause is unknown.
	 *
	 * @param string $fallback Generic text for an unknown cause ('' prints nothing).
	 */
	private static function render_app_passwords_blocker( $fallback ) {
		$blocker = AI_Site_Connector_Plugin::app_passwords_blocker();
		if ( ! $blocker ) {
			if ( '' !== $fallback ) {
				echo '<p class="notice notice-error">' . esc_html( $fallback ) . '</p>';
			}
			return;
		}
		?>
		<div class="notice notice-error inline asc-app-passwords-blocker">
			<p><strong><?php echo esc_html( $blocker['message'] ); ?></strong></p>
			<p><?php echo esc_html( $blocker['fix'] ); ?></p>
			<p>
				<?php if ( current_user_can( 'manage_options' ) ) : ?>
					<a class="button button-secondary" href="<?php echo esc_url( $blocker['settings_url'] ); ?>"><?php esc_html_e( 'Open Wordfence options', 'ai-site-connector' ); ?></a>
				<?php endif; ?>
				<a href="<?php echo esc_url( $blocker['doc_url'] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Wordfence documentation for this option', 'ai-site-connector' ); ?></a>
			</p>
		</div>
		<?php
	}

	/** Flash extras that carry a credential or the link that releases one. */
	const FLASH_SECRET_EXTRAS = array( 'connection_pack', 'download_url' );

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
	 */
	private static function flash( $msg, $type = 'success', $extra = array() ) {
		$data = array(
			'msg'  => (string) $msg,
			'type' => (string) $type,
		);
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
		set_transient( self::FLASH_OPTION . '_' . get_current_user_id(), $data, 60 );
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
		if ( ! array_intersect( self::FLASH_SECRET_EXTRAS, array_keys( array_filter( $extra ) ) ) ) {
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
	 * Read and delete the current user's flash, decrypting its extras.
	 *
	 * @return array|null {msg, type, extra} or null.
	 */
	private static function consume_flash() {
		$key  = self::FLASH_OPTION . '_' . get_current_user_id();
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
	 * Admin URL for one tab of this page.
	 *
	 * @param string $tab   Tab key.
	 * @param array  $extra Extra query args.
	 * @return string
	 */
	public static function tab_url( $tab, array $extra = array() ) {
		return add_query_arg(
			array_merge(
				$extra,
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

	public static function handle_create_user() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_create_user', self::NONCE_FIELD );

		$username = isset( $_POST['ai_username'] ) ? sanitize_user( wp_unslash( $_POST['ai_username'] ), true ) : '';
		$email    = isset( $_POST['ai_email'] ) ? sanitize_email( wp_unslash( $_POST['ai_email'] ) ) : '';
		$role     = isset( $_POST['ai_role'] ) ? sanitize_key( wp_unslash( $_POST['ai_role'] ) ) : AI_SITE_CONNECTOR_OPERATOR_ROLE;
		$display  = isset( $_POST['ai_display'] ) ? sanitize_text_field( wp_unslash( $_POST['ai_display'] ) ) : 'AI Agent';
		$confirm  = isset( $_POST['ai_admin_confirm'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['ai_admin_confirm'] ) ) ) : '';

		if ( 'administrator' === $role && self::ADMIN_CONFIRM_PHRASE !== $confirm ) {
			self::flash(
				sprintf(
					/* translators: %s: required confirmation phrase */
					__( 'Administrator role refused. Type the exact phrase "%s" in the confirmation field to proceed.', 'ai-site-connector' ),
					self::ADMIN_CONFIRM_PHRASE
				),
				'error'
			);
			AI_Site_Connector_Audit_Log::record(
				'ai_user_admin_refused',
				array(
					'message' => sprintf( 'Refused to create AI user with Administrator role for username "%s" — typed confirmation missing or wrong.', $username ),
				)
			);
			self::redirect_back( 'wizard' );
		}

		$result = AI_Site_Connector_User_Manager::create_user(
			array(
				'username' => $username,
				'email'    => $email,
				'role'     => $role,
				'display'  => $display,
			)
		);
		if ( is_wp_error( $result ) ) {
			self::flash( $result->get_error_message(), 'error' );
			self::redirect_back( 'wizard' );
		}
		$message = sprintf(
			/* translators: 1: AI username, 2: WordPress user ID. */
			__( 'AI user "%1$s" (id=%2$d) created. Next, generate an Application Password for it below.', 'ai-site-connector' ),
			$username,
			$result
		);
		self::flash( $message, 'success' );
		// Land on Credentials with the new user already chosen (UX-16).
		self::redirect_back( 'credentials', array( 'ai_user' => (int) $result ) );
	}

	public static function handle_generate_password() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_generate_password', self::NONCE_FIELD );

		$user_id  = isset( $_POST['ai_user_id'] ) ? (int) $_POST['ai_user_id'] : 0;
		$app_name = isset( $_POST['ai_app_name'] ) ? sanitize_text_field( wp_unslash( $_POST['ai_app_name'] ) ) : AI_Site_Connector_Application_Passwords::suggested_name();

		// Optional extras: scopes (checkbox tree), IP allowlist (textarea),
		// expiry (datetime-local input). Parsed before mint so we can refuse
		// past-expiry values without creating an unusable credential. Sanitization
		// happens inside the parse_* helpers — each accepts an unsanitized array
		// or string and emits a strictly-shaped output.
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- See parse_* helpers below.
		$scopes_raw  = isset( $_POST['ai_scopes'] ) ? wp_unslash( $_POST['ai_scopes'] ) : array();
		$ip_raw      = isset( $_POST['ai_ip_allowlist'] ) ? (string) wp_unslash( $_POST['ai_ip_allowlist'] ) : '';
		$expires_raw = isset( $_POST['ai_expires_at'] ) ? trim( (string) wp_unslash( $_POST['ai_expires_at'] ) ) : '';
		// phpcs:enable
		$scopes_parsed  = self::parse_scopes_input( is_array( $scopes_raw ) ? $scopes_raw : array() );
		$ip_parsed      = self::parse_ip_allowlist_input( $ip_raw );
		$expires_parsed = self::parse_expires_input( $expires_raw );
		if ( is_wp_error( $scopes_parsed ) ) {
			self::flash( $scopes_parsed->get_error_message(), 'error' );
			self::redirect_back( 'credentials' );
		}
		if ( is_wp_error( $ip_parsed ) ) {
			self::flash( $ip_parsed->get_error_message(), 'error' );
			self::redirect_back( 'credentials' );
		}
		if ( is_wp_error( $expires_parsed ) ) {
			self::flash( $expires_parsed->get_error_message(), 'error' );
			self::redirect_back( 'credentials' );
		}

		$authorized = AI_Site_Connector_Application_Passwords::authorize_target( $user_id );
		if ( is_wp_error( $authorized ) ) {
			self::flash( $authorized->get_error_message(), 'error' );
			self::redirect_back( 'credentials' );
		}

		$res = AI_Site_Connector_Application_Passwords::create_for_user( $user_id, $app_name );
		if ( is_wp_error( $res ) ) {
			self::flash( $res->get_error_message(), 'error' );
			self::redirect_back( 'credentials' );
		}

		// Persist extras now that we have the new UUID.
		if ( class_exists( 'AI_Site_Connector_App_Password_Meta' ) ) {
			$extras = array( 'created_by' => get_current_user_id() );
			if ( ! empty( $scopes_parsed ) ) {
				$extras['scopes'] = $scopes_parsed;
			}
			if ( ! empty( $ip_parsed ) ) {
				$extras['ip_allowlist'] = $ip_parsed;
			}
			if ( null !== $expires_parsed ) {
				$extras['expires_at'] = $expires_parsed;
			}
			if ( count( $extras ) > 1 ) { // more than just created_by
				AI_Site_Connector_App_Password_Meta::set_extras( $user_id, $res['uuid'], $extras );
			}
		}

		$extras = self::connection_pack_extras( $user_id, $res );
		self::flash(
			__( 'Application Password generated. Copy it now — it will not be shown again.', 'ai-site-connector' ),
			'success',
			$extras
		);

		AI_Site_Connector_Audit_Log::record(
			'connection_pack_generated',
			array(
				'target_user_id' => (int) $user_id,
				'message'        => sprintf( 'Connection pack generated for user id %d.', $user_id ),
			)
		);

		self::redirect_back( 'credentials' );
	}

	/**
	 * Default scope presets shown as checkboxes on the Credentials form.
	 * Mirrors the AI Site Operator role's natural capability surface so the
	 * defaults are sensible for the typical AI agent. Filterable.
	 *
	 * The create/update presets use a POST prefix scope: creating needs the
	 * collection route and updating needs /{id} (#113). DELETE stays denied.
	 *
	 * A preset may instead carry 'id' and 'scopes' (a list of method/route
	 * pairs): its checkbox posts "preset:<id>" and saving stores every pair
	 * as an ordinary scope. "MCP (all tools)" is one (SEC-24): MCP tools
	 * re-enter REST, so a password needs the endpoint and every route the
	 * tools call. method/route on such a preset are shown, not stored.
	 *
	 * Entries come back through a public filter, so callers must still
	 * check each key's shape.
	 *
	 * @return array<int|string, mixed> Entries shaped {method, route, label} or {id, method, route, label, scopes}.
	 */
	private static function scope_presets() {
		$presets = array(
			array( 'method' => 'GET',  'route' => '/wp/v2/posts',     'label' => __( 'Read posts', 'ai-site-connector' ) ),
			array( 'method' => 'POST', 'route' => '/wp/v2/posts/*',   'label' => __( 'Create/update posts', 'ai-site-connector' ) ),
			array( 'method' => 'GET',  'route' => '/wp/v2/pages',     'label' => __( 'Read pages', 'ai-site-connector' ) ),
			array( 'method' => 'POST', 'route' => '/wp/v2/pages/*',   'label' => __( 'Create/update pages', 'ai-site-connector' ) ),
			array( 'method' => 'GET',  'route' => '/wp/v2/media',     'label' => __( 'Read media library', 'ai-site-connector' ) ),
			array( 'method' => 'POST', 'route' => '/wp/v2/media',     'label' => __( 'Upload media', 'ai-site-connector' ) ),
			array( 'method' => 'GET',  'route' => '/wp/v2/users/me',  'label' => __( 'Read self', 'ai-site-connector' ) ),
			array( 'method' => '*',    'route' => '/ai-site-connector/v1/*', 'label' => __( 'All plugin routes', 'ai-site-connector' ) ),
		);
		if ( class_exists( 'AI_Site_Connector_MCP_Server' ) ) {
			$presets[] = array(
				'id'     => self::MCP_PRESET_ID,
				'method' => 'POST',
				'route'  => '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp',
				'label'  => __( 'MCP (all tools): the MCP endpoint plus every route its tools call', 'ai-site-connector' ),
				'scopes' => AI_Site_Connector_MCP_Server::dispatched_scopes(),
			);
		}
		/**
		 * Filter the scope presets shown on the Credentials tab.
		 *
		 * @param array $presets
		 */
		return (array) apply_filters( 'ai_site_connector_scope_presets', $presets );
	}

	/**
	 * Scopes of a multi-scope preset, normalized and de-duplicated, or null
	 * when no preset with that id has a non-empty scopes list.
	 *
	 * @param string $id Preset id from a "preset:<id>" checkbox.
	 * @return array<int, array{method:string, route:string}>|null
	 */
	private static function preset_scopes( $id ) {
		$id = sanitize_key( (string) $id );
		foreach ( self::scope_presets() as $preset ) {
			if ( empty( $preset['id'] ) || sanitize_key( (string) $preset['id'] ) !== $id || empty( $preset['scopes'] ) || ! is_array( $preset['scopes'] ) ) {
				continue;
			}
			$out = array();
			foreach ( $preset['scopes'] as $scope ) {
				if ( ! is_array( $scope ) || empty( $scope['route'] ) ) {
					continue;
				}
				$method = isset( $scope['method'] ) ? strtoupper( sanitize_text_field( (string) $scope['method'] ) ) : '*';
				$route  = '/' . ltrim( sanitize_text_field( (string) $scope['route'] ), '/' );
				$out[ $method . ' ' . $route ] = array( 'method' => $method, 'route' => $route );
			}
			return $out ? array_values( $out ) : null;
		}
		return null;
	}

	/**
	 * "preset:<id>" values of the multi-scope presets, for error messages.
	 *
	 * @return string[]
	 */
	public static function multi_scope_preset_ids() {
		$ids = array();
		foreach ( self::scope_presets() as $preset ) {
			if ( is_array( $preset ) && ! empty( $preset['id'] ) && ! empty( $preset['scopes'] ) ) {
				$ids[] = 'preset:' . sanitize_key( (string) $preset['id'] );
			}
		}
		return $ids;
	}

	/**
	 * Parse the scope checkbox/textarea input from the Credentials form.
	 *
	 * Accepts either an array of strings shaped like "METHOD:/route" (from
	 * checkboxes) OR a JSON blob (from the advanced textarea). "preset:<id>"
	 * expands to that multi-scope preset's scopes (SEC-24); an unknown id is
	 * an error rather than being dropped, since dropping the only checked
	 * box would leave the password unrestricted.
	 *
	 * Also parses `wp ai-connector generate-password --scopes`, so the
	 * form and WP-CLI share one preset definition.
	 *
	 * @param array|string $raw
	 * @return array|WP_Error Array of { method, route } scope entries; empty = no restriction.
	 */
	public static function parse_scopes_input( $raw ) {
		$out = array();
		if ( is_string( $raw ) ) {
			$decoded = json_decode( $raw, true );
			if ( is_array( $decoded ) ) {
				$raw = $decoded;
			} else {
				$raw = array_filter( array_map( 'trim', explode( "\n", $raw ) ) );
			}
		}
		if ( ! is_array( $raw ) ) {
			return $out;
		}
		foreach ( $raw as $item ) {
			if ( is_array( $item ) && isset( $item['route'] ) ) {
				$out[] = array(
					'method' => isset( $item['method'] ) ? strtoupper( sanitize_text_field( $item['method'] ) ) : '*',
					'route'  => '/' . ltrim( sanitize_text_field( $item['route'] ), '/' ),
				);
				continue;
			}
			$item = trim( (string) $item );
			if ( '' === $item ) {
				continue;
			}
			if ( 0 === strpos( $item, 'preset:' ) ) {
				$scopes = self::preset_scopes( substr( $item, 7 ) );
				if ( null === $scopes ) {
					return new WP_Error( 'asc_unknown_scope_preset', __( 'Unknown scope preset. Reload the Credentials tab and try again.', 'ai-site-connector' ) );
				}
				foreach ( $scopes as $scope ) {
					$out[] = $scope;
				}
				continue;
			}
			if ( false !== strpos( $item, ':' ) ) {
				list( $method, $route ) = explode( ':', $item, 2 );
				$out[] = array(
					'method' => strtoupper( sanitize_text_field( $method ) ),
					'route'  => '/' . ltrim( sanitize_text_field( $route ), '/' ),
				);
			} else {
				$out[] = array(
					'method' => '*',
					'route'  => '/' . ltrim( sanitize_text_field( $item ), '/' ),
				);
			}
		}
		return $out;
	}

	/**
	 * Parse a textarea of IPs / CIDR ranges (one per line or comma-separated).
	 *
	 * @param string $raw Unsanitized textarea value.
	 * @return string[]|WP_Error Valid entries, or a WP_Error naming every
	 *                           invalid line (the whole form is refused).
	 */
	private static function parse_ip_allowlist_input( $raw ) {
		$lines  = preg_split( '/[\r\n,]+/', (string) $raw );
		$result = AI_Site_Connector_App_Password_Meta::validate_cidrs( array_map( 'sanitize_text_field', (array) $lines ) );
		if ( ! empty( $result['invalid'] ) ) {
			return new WP_Error(
				'invalid_ip_allowlist',
				sprintf(
					/* translators: %s: comma-separated list of rejected entries. */
					__( 'IP allowlist has invalid entries: %s. Use an IP address or a CIDR range such as 192.0.2.0/24 or 2001:db8::/32. No Application Password was created.', 'ai-site-connector' ),
					implode( ', ', $result['invalid'] )
				)
			);
		}
		return $result['valid'];
	}

	/**
	 * Parse the datetime-local input. The browser sends a wall-clock time
	 * with no offset ("2030-06-01T17:00"), which the admin typed in the
	 * site's timezone, so it is read in wp_timezone() rather than PHP's
	 * default (WordPress forces UTC). Returns:
	 *   - null     if blank (no expiry — current behavior)
	 *   - int      Unix timestamp if valid
	 *   - WP_Error if invalid or in the past
	 *
	 * @param string            $raw Raw input.
	 * @param DateTimeZone|null $tz  Timezone; defaults to wp_timezone().
	 * @param int|null          $now Current Unix time; defaults to time().
	 * @return int|null|WP_Error
	 */
	public static function parse_expires_input( $raw, $tz = null, $now = null ) {
		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			return null;
		}
		if ( ! $tz instanceof DateTimeZone ) {
			$tz = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
		}
		$ts = false;
		foreach ( array( '!Y-m-d\TH:i', '!Y-m-d\TH:i:s', '!Y-m-d H:i', '!Y-m-d H:i:s', '!Y-m-d' ) as $format ) {
			$dt = DateTimeImmutable::createFromFormat( $format, $raw, $tz );
			if ( $dt instanceof DateTimeImmutable && $dt->format( substr( $format, 1 ) ) === $raw ) {
				$ts = $dt->getTimestamp();
				break;
			}
		}
		if ( false === $ts ) {
			// Anything else (an explicit offset, "+1 week") still resolves
			// relative to the site timezone.
			try {
				$ts = ( new DateTimeImmutable( $raw, $tz ) )->getTimestamp();
			} catch ( Exception $e ) {
				$ts = false;
			}
		}
		if ( false === $ts ) {
			return new WP_Error( 'invalid_expires', __( 'Expiration date is not a valid date/time.', 'ai-site-connector' ) );
		}
		if ( $ts <= ( null === $now ? time() : (int) $now ) ) {
			return new WP_Error( 'invalid_expires', __( 'Expiration date must be in the future.', 'ai-site-connector' ) );
		}
		return $ts;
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
	 * Turn an audit Since/Until date (Y-m-d from a date picker) into the
	 * UTC bound the audit table is queried with. The admin means a day in
	 * the site timezone, so Since is that day's local midnight and Until
	 * the last second before the next local midnight (UX-22). Any other
	 * value (an explicit 'Y-m-d H:i:s', documented as UTC) passes through.
	 *
	 * @param string            $value      Filter input.
	 * @param bool              $end_of_day True for Until.
	 * @param DateTimeZone|null $tz         Site timezone; defaults to wp_timezone().
	 * @return string
	 */
	public static function audit_filter_bound( $value, $end_of_day, $tz = null ) {
		$value = trim( (string) $value );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			return $value;
		}
		if ( ! $tz instanceof DateTimeZone ) {
			$tz = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
		}
		$dt = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, $tz );
		if ( ! $dt || $dt->format( 'Y-m-d' ) !== $value ) {
			return $value;
		}
		if ( $end_of_day ) {
			// Next local midnight minus one second, so DST days stay whole.
			$dt = $dt->modify( '+1 day' )->modify( '-1 second' );
		}
		return $dt->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * The audit filters with Since/Until converted to UTC query bounds.
	 *
	 * @param array $filters Filters as entered.
	 * @return array
	 */
	private static function audit_query_filters( array $filters ) {
		$filters['since'] = self::audit_filter_bound( $filters['since'], false );
		$filters['until'] = self::audit_filter_bound( $filters['until'], true );
		return $filters;
	}

	/**
	 * Human label for the site timezone, shown next to the expiry field.
	 *
	 * @return string e.g. "America/Denver" or "UTC+05:30".
	 */
	private static function site_timezone_label() {
		$name = function_exists( 'wp_timezone_string' ) ? wp_timezone_string() : 'UTC';
		if ( preg_match( '/^[+-]\d{2}:\d{2}$/', $name ) ) {
			$name = 'UTC' . $name;
		}
		return $name;
	}

	/**
	 * Run a server-side authentication probe with freshly-minted credentials.
	 *
	 * Hits /wp/v2/users/me using the new Application Password and reports
	 * whether the host accepted it. Catches "host strips Authorization
	 * header", "REST disabled", "WAF blocks Basic Auth" before the operator
	 * pastes the pack into an AI tool.
	 *
	 * @param array $pack Connection pack just generated.
	 * @return array|null {status:'pass'|'fail'|'skipped', code:int|string, hint:string}
	 */
	private static function run_preflight_check( array $pack ) {
		$user = isset( $pack['username'] ) ? (string) $pack['username'] : '';
		$pass = isset( $pack['application_password'] ) ? (string) $pack['application_password'] : '';
		if ( '' === $user || '' === $pass ) {
			return null;
		}
		return AI_Site_Connector_Diagnostics::auth_probe( $user, $pass, $pack );
	}

	/**
	 * Everything shown after a password is minted, shared by Generate and
	 * Rotate (UX-17): the connection pack, a pre-flight sign-in check
	 * (recorded in the audit log) and a one-time download URL.
	 *
	 * @param int   $user_id User the password belongs to.
	 * @param array $cred    Minted credential: uuid, password, name.
	 * @return array Flash extras: connection_pack, preflight, download_url, download_ttl.
	 */
	public static function connection_pack_extras( $user_id, array $cred ) {
		$pack      = self::build_connection_pack( $user_id, $cred );
		$preflight = self::run_preflight_check( $pack );

		// Mint a one-time download token so the admin can DM a single-use
		// URL instead of pasting the pack JSON into a chat.
		$download_url = null;
		if ( class_exists( 'AI_Site_Connector_Connection_Pack_Token' ) && ! empty( $cred['uuid'] ) ) {
			$token        = AI_Site_Connector_Connection_Pack_Token::mint( $user_id, $cred['uuid'], $pack );
			$download_url = '' !== $token ? AI_Site_Connector_Connection_Pack_Token::build_url( $token ) : null;
		}

		if ( is_array( $preflight ) ) {
			AI_Site_Connector_Audit_Log::record(
				'pass' === $preflight['status'] ? 'pre_flight_passed' : 'pre_flight_failed',
				array(
					'target_user_id' => (int) $user_id,
					'message'        => sprintf(
						/* translators: 1: status, 2: HTTP code, 3: detail. */
						__( 'Pre-flight %1$s (code %2$s): %3$s', 'ai-site-connector' ),
						$preflight['status'],
						(string) $preflight['code'],
						$preflight['hint']
					),
				)
			);
		}

		return array(
			'connection_pack' => $pack,
			'preflight'       => $preflight,
			'download_url'    => $download_url,
			'download_ttl'    => class_exists( 'AI_Site_Connector_Connection_Pack_Token' ) ? AI_Site_Connector_Connection_Pack_Token::TTL_SECONDS : 0,
		);
	}

	public static function handle_revoke_password() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_revoke_password', self::NONCE_FIELD );

		$user_id = isset( $_POST['ai_user_id'] ) ? (int) $_POST['ai_user_id'] : 0;
		$uuid    = isset( $_POST['ai_uuid'] ) ? sanitize_text_field( wp_unslash( $_POST['ai_uuid'] ) ) : '';

		$res = AI_Site_Connector_Application_Passwords::authorize_target( $user_id );
		if ( true === $res ) {
			$res = AI_Site_Connector_Application_Passwords::revoke( $user_id, $uuid );
		}
		if ( is_wp_error( $res ) ) {
			self::flash( $res->get_error_message(), 'error' );
		} else {
			self::flash( __( 'Application Password revoked.', 'ai-site-connector' ), 'success' );
		}
		self::redirect_back( 'credentials' );
	}

	public static function handle_rotate_password() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_rotate_password', self::NONCE_FIELD );

		$user_id = isset( $_POST['ai_user_id'] ) ? (int) $_POST['ai_user_id'] : 0;
		$uuid    = isset( $_POST['ai_uuid'] ) ? sanitize_text_field( wp_unslash( $_POST['ai_uuid'] ) ) : '';

		$res = AI_Site_Connector_Application_Passwords::authorize_target( $user_id );
		if ( true === $res ) {
			$res = AI_Site_Connector_Application_Passwords::rotate( $user_id, $uuid );
		}
		if ( is_wp_error( $res ) ) {
			self::flash( $res->get_error_message(), 'error' );
			self::redirect_back( 'credentials' );
		}

		// Same post-mint path as Generate: pack, pre-flight check and
		// one-time download URL for the new password (UX-17).
		self::flash(
			sprintf(
				/* translators: %s: new UUID. */
				__( 'Application Password rotated. New UUID: %s. Copy the new password now — it will not be shown again.', 'ai-site-connector' ),
				$res['uuid']
			),
			'success',
			self::connection_pack_extras( $user_id, $res )
		);
		self::redirect_back( 'credentials' );
	}

	public static function handle_save_uninstall_pref() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_save_uninstall_pref', self::NONCE_FIELD );

		$wipe = ! empty( $_POST['ai_wipe_on_uninstall'] );
		update_option( 'ai_site_connector_wipe_on_uninstall', $wipe ? 1 : 0 );

		AI_Site_Connector_Audit_Log::record(
			'uninstall_preference_changed',
			array(
				'message' => $wipe
					? 'Operator opted IN: uninstall will drop the audit log table, remove the operator role, and delete plugin options.'
					: 'Operator opted OUT: uninstall will preserve all plugin data (default).',
			)
		);

		self::flash(
			$wipe
				? __( 'Saved: uninstall will wipe plugin data (audit table + role + options). AI user and Application Passwords are still preserved.', 'ai-site-connector' )
				: __( 'Saved: uninstall will preserve all plugin data (default).', 'ai-site-connector' ),
			'success'
		);
		self::redirect_back( 'audit' );
	}

	public static function handle_prune_log() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_prune_log', self::NONCE_FIELD );

		$deleted = AI_Site_Connector_Audit_Log::prune();
		if ( false === $deleted ) {
			self::flash( __( 'Audit log prune failed. See server error log for details.', 'ai-site-connector' ), 'error' );
		} else {
			self::flash(
				sprintf(
					/* translators: %d: number of rows deleted */
					_n( 'Pruned %d audit log row.', 'Pruned %d audit log rows.', (int) $deleted, 'ai-site-connector' ),
					(int) $deleted
				),
				'success'
			);
		}
		self::redirect_back( 'audit' );
	}

	public static function handle_test_rest() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_test_rest', self::NONCE_FIELD );

		// Internal REST dispatch — runs in-process with the current admin's
		// capabilities. No HTTP loopback, no $_COOKIE forwarding, no WAF/SSL surprises.
		$req = new WP_REST_Request( 'GET', '/wp/v2/users/me' );
		$res = rest_do_request( $req );

		if ( is_wp_error( $res ) ) {
			self::flash( __( 'REST test failed: ', 'ai-site-connector' ) . $res->get_error_message(), 'error' );
		} else {
			$code = $res->get_status();
			$msg  = sprintf(
				/* translators: %d: HTTP status code. */
				__( 'REST test (internal dispatch) responded with HTTP %d.', 'ai-site-connector' ),
				$code
			);
			self::flash( $msg, $code < 400 ? 'success' : 'error' );
		}
		// Return to whichever tab hosts the form that started the test.
		$return_tab = isset( $_POST['return_tab'] ) ? sanitize_key( wp_unslash( $_POST['return_tab'] ) ) : '';
		self::redirect_back( self::allowed_return_tab( $return_tab, array( 'overview', 'connection' ), 'overview' ) );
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
		check_admin_referer( 'ai_site_connector_live_signin_check', self::NONCE_FIELD );
		$user_id = isset( $_POST['ai_user_id'] ) ? (int) $_POST['ai_user_id'] : 0;
		$allowed = wp_list_pluck( AI_Site_Connector_User_Manager::list_candidate_users(), 'ID' );
		$user    = in_array( $user_id, array_map( 'intval', $allowed ), true ) ? get_userdata( $user_id ) : false;
		if ( $user && is_wp_error( AI_Site_Connector_Application_Passwords::authorize_target( $user_id ) ) ) {
			$user = false;
		}
		if ( ! $user ) {
			self::flash( __( 'Choose a user for the live sign-in check.', 'ai-site-connector' ), 'error' );
			self::redirect_back( 'connection' );
		}
		$result = AI_Site_Connector_Diagnostics::credential_round_trip( $user );
		if ( 'pass' === $result['status'] ) {
			$message = sprintf(
				/* translators: %s: user login. */
				__( 'Live sign-in check passed for %s: the REST API accepted an Application Password over HTTP (HTTP 200). The temporary password was revoked.', 'ai-site-connector' ),
				$user->user_login
			);
		} elseif ( 'skipped' === $result['status'] ) {
			$message = __( 'Live sign-in check skipped: ', 'ai-site-connector' ) . $result['hint'];
		} else {
			$message = sprintf(
				/* translators: 1: user login, 2: HTTP status or error code, 3: hint. */
				__( 'Live sign-in check failed for %1$s (%2$s). %3$s The temporary password was revoked.', 'ai-site-connector' ),
				$user->user_login,
				(string) $result['code'],
				$result['hint']
			);
		}
		$types = array(
			'pass'    => 'success',
			'skipped' => 'warning',
		);
		self::flash( $message, isset( $types[ $result['status'] ] ) ? $types[ $result['status'] ] : 'error' );
		self::redirect_back( 'connection' );
	}

	private static function build_connection_pack( $user_id, $cred ) {
		$user = get_userdata( (int) $user_id );
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		return array(
			'site_name'           => get_bloginfo( 'name' ),
			'site_url'            => home_url(),
			'rest_api_base'       => trailingslashit( rest_url() ),
			'mcp_endpoint'        => rest_url( AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp' ),
			'auth_method'         => 'basic_auth_application_password',
			'username'            => $user ? $user->user_login : '',
			'application_password' => isset( $cred['password'] ) ? $cred['password'] : '',
			'app_password_uuid'   => isset( $cred['uuid'] ) ? $cred['uuid'] : '',
			'app_password_name'   => isset( $cred['name'] ) ? $cred['name'] : '',
			'test_endpoint'       => trailingslashit( rest_url() ) . 'wp/v2/users/me',
			'plugin_health_endpoint' => trailingslashit( rest_url() ) . AI_SITE_CONNECTOR_REST_NAMESPACE . '/health',
			'site_host'           => $host,
			'generated_at'        => gmdate( 'c' ),
			'notes'               => 'Use HTTP Basic Auth: header "Authorization: Basic base64(username:application_password)". Save in a password manager — this password is shown only once.',
		);
	}

	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only tab routing; no state change.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$flash = self::consume_flash();
		$nav   = self::nav_groups( class_exists( 'AI_Site_Connector_Onboarding' ) && ! AI_Site_Connector_Onboarding::is_completed() );
		$tab   = self::resolve_tab( $tab, $nav );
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

			<?php if ( $flash ) : ?>
				<div class="<?php echo esc_attr( self::notice_classes( $flash['type'], $flash['extra'] ) ); ?>">
					<p><?php echo esc_html( $flash['msg'] ); ?></p>
					<?php if ( ! empty( $flash['extra']['preflight'] ) ) : ?>
						<?php self::render_preflight_result( $flash['extra']['preflight'] ); ?>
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
			<?php endif; ?>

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
						self::render_overview();
					}
					break;
				case 'connection':
					self::render_connection_test();
					break;
				case 'wizard':
					self::render_wizard();
					break;
				case 'credentials':
					self::render_credentials();
					break;
				case 'permissions':
					self::render_permissions();
					break;
				case 'audit':
					self::render_audit();
					break;
				case 'api':
					self::render_api_explorer();
					break;
				case 'diagnostics':
					self::render_diagnostics();
					break;
				case 'export':
					self::render_export();
					break;
				case 'docs':
					self::render_docs();
					break;
				case 'overview':
				default:
					self::render_overview();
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

	private static function status_badge( $ok, $label_ok, $label_bad ) {
		$class = $ok ? 'asc-ok' : 'asc-bad';
		$label = $ok ? $label_ok : $label_bad;
		return '<span class="asc-badge ' . esc_attr( $class ) . '">' . esc_html( $label ) . '</span>';
	}

	private static function render_overview() {
		$user = wp_get_current_user();
		?>
		<div class="asc-grid">
			<div class="asc-card">
				<h3><?php esc_html_e( 'Site', 'ai-site-connector' ); ?></h3>
				<table class="asc-kv">
					<tr><th><?php esc_html_e( 'Site URL', 'ai-site-connector' ); ?></th><td><code><?php echo esc_html( home_url() ); ?></code></td></tr>
					<tr><th><?php esc_html_e( 'REST API base', 'ai-site-connector' ); ?></th><td><code><?php echo esc_html( rest_url() ); ?></code></td></tr>
					<tr><th><?php esc_html_e( 'WordPress version', 'ai-site-connector' ); ?></th><td><?php echo esc_html( get_bloginfo( 'version' ) ); ?></td></tr>
					<tr><th><?php esc_html_e( 'PHP version', 'ai-site-connector' ); ?></th><td><?php echo esc_html( PHP_VERSION ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Active theme', 'ai-site-connector' ); ?></th><td><?php $t = wp_get_theme(); echo esc_html( $t ? $t->get( 'Name' ) : '' ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Multisite?', 'ai-site-connector' ); ?></th><td><?php echo is_multisite() ? esc_html__( 'Yes', 'ai-site-connector' ) : esc_html__( 'No', 'ai-site-connector' ); ?></td></tr>
				</table>
			</div>

			<div class="asc-card">
				<h3><?php esc_html_e( 'Connectivity checks', 'ai-site-connector' ); ?></h3>
				<table class="asc-kv">
					<tr><th><?php esc_html_e( 'HTTPS', 'ai-site-connector' ); ?></th><td><?php echo wp_kses_post( self::status_badge( AI_Site_Connector_Plugin::is_https(), __( 'Enabled', 'ai-site-connector' ), __( 'Plain HTTP — not recommended', 'ai-site-connector' ) ) ); ?></td></tr>
					<tr><th><?php esc_html_e( 'REST API reachable', 'ai-site-connector' ); ?></th><td><?php echo wp_kses_post( self::status_badge( AI_Site_Connector_Plugin::rest_reachable(), __( 'OK', 'ai-site-connector' ), __( 'Not reachable', 'ai-site-connector' ) ) ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Application Passwords', 'ai-site-connector' ); ?></th><td><?php echo wp_kses_post( self::status_badge( AI_Site_Connector_Plugin::app_passwords_available(), __( 'Available', 'ai-site-connector' ), __( 'Disabled or unavailable', 'ai-site-connector' ) ) ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Authenticated as', 'ai-site-connector' ); ?></th><td><?php echo esc_html( $user->user_login ); ?> (<?php echo esc_html( implode( ', ', (array) $user->roles ) ); ?>)</td></tr>
				</table>
				<?php self::render_app_passwords_blocker( '' ); ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php self::nonce_field( 'ai_site_connector_test_rest' ); ?>
					<input type="hidden" name="action" value="ai_site_connector_test_rest" />
					<p><button type="submit" class="button button-secondary"><?php esc_html_e( 'Test REST API', 'ai-site-connector' ); ?></button></p>
				</form>
			</div>

			<div class="asc-card">
				<h3><?php esc_html_e( 'Recommended next steps', 'ai-site-connector' ); ?></h3>
				<ol>
					<li><?php esc_html_e( 'Use the Setup Wizard to create a dedicated AI user (recommended role: AI Site Operator).', 'ai-site-connector' ); ?></li>
					<li><?php esc_html_e( 'Open the Credentials tab and generate an Application Password.', 'ai-site-connector' ); ?></li>
					<li><?php esc_html_e( 'Copy the connection pack into a password manager and hand it to your AI tool.', 'ai-site-connector' ); ?></li>
					<li><?php esc_html_e( 'Revoke the password from this page when access is no longer needed.', 'ai-site-connector' ); ?></li>
				</ol>
			</div>

			<?php self::render_updates_card(); ?>
		</div>
		<?php
	}

	private static function render_updates_card() {
		// The WordPress.org build ships without the GitHub updater (and a host may
		// remove the file): updates then come through Dashboard → Updates.
		if ( ! class_exists( 'AI_Site_Connector_Updater' ) ) {
			?>
			<div class="asc-card">
				<h3><?php esc_html_e( 'Updates', 'ai-site-connector' ); ?></h3>
				<table class="asc-kv">
					<tr>
						<th><?php esc_html_e( 'Installed version', 'ai-site-connector' ); ?></th>
						<td><code><?php echo esc_html( AI_SITE_CONNECTOR_VERSION ); ?></code></td>
					</tr>
				</table>
				<p class="description"><?php esc_html_e( 'This copy does not include the GitHub self-updater. WordPress offers updates under Dashboard → Updates.', 'ai-site-connector' ); ?></p>
			</div>
			<?php
			return;
		}
		// First visit with an empty cache: queue a background check rather
		// than calling GitHub while the page renders (UX-23).
		$queued      = AI_Site_Connector_Updater::schedule_background_check();
		$remote      = AI_Site_Connector_Updater::cached_release();
		$error       = AI_Site_Connector_Updater::cached_error();
		$disabled    = AI_Site_Connector_Updater::is_disabled();
		$prerelease  = AI_Site_Connector_Updater::include_prerelease();
		$can_update  = current_user_can( 'update_plugins' );
		$available   = AI_Site_Connector_Updater::update_available();
		$rollout     = AI_Site_Connector_Updater::rollout_policy();
		$withdrawn   = AI_Site_Connector_Updater::installed_withdrawn();
		?>
		<div class="asc-card">
			<h3><?php esc_html_e( 'Updates', 'ai-site-connector' ); ?></h3>
			<table class="asc-kv">
				<tr>
					<th><?php esc_html_e( 'Installed version', 'ai-site-connector' ); ?></th>
					<td><code><?php echo esc_html( AI_SITE_CONNECTOR_VERSION ); ?></code></td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Status', 'ai-site-connector' ); ?></th>
					<td>
						<?php
						if ( $disabled ) {
							echo '<span class="asc-badge asc-warn">' . esc_html__( 'Disabled by constant', 'ai-site-connector' ) . '</span>';
						} elseif ( $available && $remote ) {
							echo '<span class="asc-badge asc-warn">' . sprintf(
								/* translators: %s: new version. */
								esc_html__( 'Update available: %s', 'ai-site-connector' ),
								esc_html( $remote['version'] )
							) . '</span>';
						} elseif ( $remote ) {
							echo '<span class="asc-badge asc-ok">' . esc_html__( 'Up to date', 'ai-site-connector' ) . '</span>';
						} elseif ( $error ) {
							echo '<span class="asc-badge asc-bad">' . sprintf(
								/* translators: %s: error code. */
								esc_html__( 'Check failed (%s)', 'ai-site-connector' ),
								esc_html( (string) $error['error'] )
							) . '</span>';
						} elseif ( $queued ) {
							echo '<span class="asc-badge">' . esc_html__( 'Checking in the background — reload in a minute, or use Check for updates now', 'ai-site-connector' ) . '</span>';
						} else {
							echo '<span class="asc-badge">' . esc_html__( 'Not checked yet', 'ai-site-connector' ) . '</span>';
						}
						?>
					</td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Source', 'ai-site-connector' ); ?></th>
					<td>
						<a href="<?php echo esc_url( 'https://github.com/tyhallcsu/ai-site-connector/releases' ); ?>" target="_blank" rel="noopener">github.com/tyhallcsu/ai-site-connector</a>
						<?php if ( $prerelease ) : ?>
							<br /><span class="asc-badge asc-warn"><?php esc_html_e( 'Pre-release channel', 'ai-site-connector' ); ?></span>
						<?php endif; ?>
					</td>
				</tr>
				<?php if ( null !== $withdrawn ) : ?>
				<tr>
					<th><?php esc_html_e( 'Installed release', 'ai-site-connector' ); ?></th>
					<td>
						<span class="asc-badge asc-bad"><?php esc_html_e( 'Withdrawn by the maintainer', 'ai-site-connector' ); ?></span>
						<?php if ( '' !== $withdrawn ) : ?>
							<br /><?php echo esc_html( $withdrawn ); ?>
						<?php endif; ?>
						<br /><span class="description"><?php esc_html_e( 'Update to a newer release, or roll back to a backup below.', 'ai-site-connector' ); ?></span>
					</td>
				</tr>
				<?php endif; ?>
				<?php if ( '' !== $rollout['pin'] || $rollout['min_age_hours'] > 0 ) : ?>
				<tr>
					<th><?php esc_html_e( 'Rollout', 'ai-site-connector' ); ?></th>
					<td>
						<?php
						if ( '' !== $rollout['pin'] ) {
							/* translators: %s: pinned version line, e.g. 0.15. */
							echo esc_html( sprintf( __( 'Pinned to %s (AI_SITE_CONNECTOR_UPDATE_PIN)', 'ai-site-connector' ), $rollout['pin'] ) ) . '<br />';
						}
						if ( $rollout['min_age_hours'] > 0 ) {
							/* translators: %d: hours. */
							echo esc_html( sprintf( __( 'Releases are offered once they are %d hours old (AI_SITE_CONNECTOR_UPDATE_MIN_AGE_HOURS)', 'ai-site-connector' ), $rollout['min_age_hours'] ) );
						}
						?>
					</td>
				</tr>
				<?php endif; ?>
				<?php if ( $remote && ! empty( $remote['published_at'] ) ) : ?>
				<tr>
					<th><?php esc_html_e( 'Latest release', 'ai-site-connector' ); ?></th>
					<td>
						<?php
						$published = strtotime( $remote['published_at'] );
						if ( $published ) {
							echo esc_html( self::format_local_time( $published, true ) );
						}
						?>
						<?php if ( ! empty( $remote['html_url'] ) ) : ?>
							 — <a href="<?php echo esc_url( $remote['html_url'] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'release notes', 'ai-site-connector' ); ?></a>
						<?php endif; ?>
					</td>
				</tr>
				<?php endif; ?>
			</table>

			<?php if ( ! $disabled && $can_update ) : ?>
				<div class="asc-updates-actions">
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php self::nonce_field( 'ai_site_connector_check_updates', '_wpnonce' ); ?>
						<input type="hidden" name="action" value="ai_site_connector_check_updates" />
						<button type="submit" class="button button-secondary"><?php esc_html_e( 'Check for updates now', 'ai-site-connector' ); ?></button>
					</form>
					<?php if ( $available ) : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<?php self::nonce_field( 'ai_site_connector_run_update', '_wpnonce' ); ?>
							<input type="hidden" name="action" value="ai_site_connector_run_update" />
							<button type="submit" class="button button-primary"><?php
								/* translators: %s: new version. */
								echo esc_html( sprintf( __( 'Update now to %s', 'ai-site-connector' ), $remote['version'] ) );
							?></button>
						</form>
					<?php endif; ?>
				</div>
				<?php $backups = class_exists( 'AI_Site_Connector_Backup_Manager' ) ? AI_Site_Connector_Backup_Manager::available_backups() : array(); ?>
				<?php if ( ! empty( $backups ) ) : ?>
					<details class="asc-rollback">
						<summary><?php
							printf(
								/* translators: %d: number of backups. */
								esc_html( _n( '%d backup available for rollback', '%d backups available for rollback', count( $backups ), 'ai-site-connector' ) ),
								(int) count( $backups )
							);
						?></summary>
						<p class="description"><?php esc_html_e( 'A snapshot of the previous plugin folder is kept after each update. Click below to swap a backup back in. The plugin is deactivated and reactivated automatically.', 'ai-site-connector' ); ?></p>
						<?php foreach ( $backups as $bk ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="asc-rollback-row" data-asc-confirm="<?php
								/* translators: %s: version. */
								echo esc_attr( sprintf( __( 'Rollback to v%s now? The plugin will be deactivated and reactivated.', 'ai-site-connector' ), $bk['version'] ) );
							?>">
								<?php self::nonce_field( 'ai_site_connector_rollback', '_wpnonce' ); ?>
								<input type="hidden" name="action" value="ai_site_connector_rollback" />
								<input type="hidden" name="to_version" value="<?php echo esc_attr( $bk['version'] ); ?>" />
								<button type="submit" class="button button-secondary"><?php
									/* translators: 1: version, 2: relative time. */
									echo esc_html( sprintf( __( 'Rollback to v%1$s (saved %2$s ago)', 'ai-site-connector' ),
										$bk['version'],
										human_time_diff( $bk['modified'], time() )
									) );
								?></button>
							</form>
						<?php endforeach; ?>
					</details>
				<?php endif; ?>
			<?php elseif ( $disabled ) : ?>
				<p class="description"><?php
					printf(
						/* translators: %s: constant name. */
						esc_html__( 'Self-update is disabled by the %s constant in wp-config.php.', 'ai-site-connector' ),
						'<code>AI_SITE_CONNECTOR_UPDATE_DISABLE</code>'
					);
				?></p>
			<?php else : ?>
				<p class="description"><?php esc_html_e( 'You do not have the update_plugins capability — only super admins / admins can update plugins.', 'ai-site-connector' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function render_wizard() {
		$roles         = AI_Site_Connector_User_Manager::allowed_roles();
		$suggested     = AI_Site_Connector_User_Manager::suggest_username( 'ai-agent' );
		$email_example = AI_Site_Connector_User_Manager::suggest_email( $suggested, (string) get_option( 'admin_email', '' ) );
		?>
		<div class="asc-card">
			<h2><?php esc_html_e( 'Create a dedicated AI user', 'ai-site-connector' ); ?></h2>
			<p><?php esc_html_e( 'Application Passwords inherit the user\'s permissions. We recommend "AI Site Operator" for least privilege. Avoid Administrator unless absolutely required.', 'ai-site-connector' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php self::nonce_field( 'ai_site_connector_create_user' ); ?>
				<input type="hidden" name="action" value="ai_site_connector_create_user" />
				<table class="form-table">
					<tr><th><label for="ai_username"><?php esc_html_e( 'Username', 'ai-site-connector' ); ?></label></th>
						<td>
							<input type="text" id="ai_username" name="ai_username" value="<?php echo esc_attr( $suggested ); ?>" class="regular-text" required autocomplete="off" aria-describedby="ai_username_help" />
							<p class="description" id="ai_username_help"><?php esc_html_e( 'Must be unique on this site. The suggested name is not taken yet. Use letters, numbers, dots, dashes, underscores or @.', 'ai-site-connector' ); ?></p>
						</td></tr>
					<tr><th><label for="ai_email"><?php esc_html_e( 'Email', 'ai-site-connector' ); ?></label></th>
						<td>
							<input type="email" id="ai_email" name="ai_email" value="" class="regular-text" required aria-describedby="ai_email_help" placeholder="<?php echo esc_attr( '' !== $email_example ? $email_example : $suggested . '@' . wp_parse_url( home_url(), PHP_URL_HOST ) ); ?>" />
							<p class="description" id="ai_email_help">
								<?php esc_html_e( 'Required: WordPress gives every user a unique email. It receives the expiry reminders for this user\'s Application Passwords and any password-reset email, so use an inbox you read.', 'ai-site-connector' ); ?>
								<?php if ( '' !== $email_example ) : ?>
									<?php
									/* translators: %s: example email address. */
									echo esc_html( sprintf( __( 'A tagged copy of your own address, such as %s, usually works.', 'ai-site-connector' ), $email_example ) );
									?>
								<?php endif; ?>
							</p>
						</td></tr>
					<tr><th><label for="ai_display"><?php esc_html_e( 'Display name', 'ai-site-connector' ); ?></label></th>
						<td><input type="text" id="ai_display" name="ai_display" value="AI Agent" class="regular-text" /></td></tr>
					<tr><th><label for="ai_role"><?php esc_html_e( 'Role', 'ai-site-connector' ); ?></label></th>
						<td>
							<select id="ai_role" name="ai_role" data-asc-role>
								<?php foreach ( $roles as $slug => $label ) : ?>
									<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $slug, AI_SITE_CONNECTOR_OPERATOR_ROLE ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'AI Site Operator is the recommended least-privilege option.', 'ai-site-connector' ); ?></p>
						</td></tr>
					<tr id="asc-admin-warn-row" class="asc-admin-warn-row" hidden>
						<th><label for="ai_admin_confirm" class="asc-danger-label"><?php esc_html_e( 'Confirm Administrator', 'ai-site-connector' ); ?></label></th>
						<td>
							<div class="notice notice-error inline asc-admin-warn-notice"><p><strong><?php esc_html_e( 'DANGER:', 'ai-site-connector' ); ?></strong> <?php esc_html_e( 'Administrator gives the AI agent full control of this site, including user creation, plugin install, theme switching, and file editing. The Application Password inherits ALL of those abilities.', 'ai-site-connector' ); ?></p></div>
							<p><?php
								/* translators: %s: required confirmation phrase */
								echo esc_html( sprintf( __( 'To proceed, type the exact phrase below into this field: %s', 'ai-site-connector' ), self::ADMIN_CONFIRM_PHRASE ) );
							?></p>
							<input type="text" id="ai_admin_confirm" name="ai_admin_confirm" value="" class="regular-text" autocomplete="off" placeholder="<?php echo esc_attr( self::ADMIN_CONFIRM_PHRASE ); ?>" />
						</td></tr>
				</table>
				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Create AI user', 'ai-site-connector' ); ?></button></p>
			</form>
		</div>
		<?php
	}

	private static function render_credentials() {
		$users = AI_Site_Connector_User_Manager::list_candidate_users();
		// Set by the Setup Wizard after it creates a user (UX-16).
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only preselection.
		$preselect = isset( $_GET['ai_user'] ) ? absint( $_GET['ai_user'] ) : 0;
		?>
		<div class="asc-card">
			<h2><?php esc_html_e( 'Generate Application Password', 'ai-site-connector' ); ?></h2>
			<?php if ( ! AI_Site_Connector_Plugin::app_passwords_available() ) : ?>
				<?php self::render_app_passwords_blocker( __( 'Application Passwords are not available on this site. Check WP version, security plugins, or filters disabling the feature.', 'ai-site-connector' ) ); ?>
			<?php endif; ?>
			<?php if ( ! AI_Site_Connector_Plugin::require_https() ) : ?>
				<p class="notice notice-warning"><?php esc_html_e( 'HTTPS is recommended. Plain HTTP is allowed only if AI_SITE_CONNECTOR_ALLOW_HTTP is defined as true (local development only).', 'ai-site-connector' ); ?></p>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php self::nonce_field( 'ai_site_connector_generate_password' ); ?>
				<input type="hidden" name="action" value="ai_site_connector_generate_password" />
				<table class="form-table">
					<tr><th><label for="ai_user_id"><?php esc_html_e( 'User', 'ai-site-connector' ); ?></label></th>
						<td>
							<select id="ai_user_id" name="ai_user_id" required>
								<option value=""><?php esc_html_e( '— Select a user —', 'ai-site-connector' ); ?></option>
								<?php foreach ( $users as $u ) : ?>
									<option value="<?php echo esc_attr( $u->ID ); ?>" <?php selected( $preselect, (int) $u->ID ); ?>><?php echo esc_html( sprintf( '%s (id=%d, %s)', $u->user_login, $u->ID, $u->user_email ) ); ?></option>
								<?php endforeach; ?>
							</select>
						</td></tr>
					<tr><th><label for="ai_app_name"><?php esc_html_e( 'App Password name', 'ai-site-connector' ); ?></label></th>
						<td><input type="text" id="ai_app_name" name="ai_app_name" value="<?php echo esc_attr( AI_Site_Connector_Application_Passwords::suggested_name() ); ?>" class="regular-text" required /></td></tr>
					<tr><th><label for="ai_expires_at"><?php esc_html_e( 'Expires (optional)', 'ai-site-connector' ); ?></label></th>
						<td>
							<input type="datetime-local" id="ai_expires_at" name="ai_expires_at" value="" aria-describedby="ai_expires_at_tz" />
							<span id="ai_expires_at_tz" class="asc-expires-tz">
								<?php
								/* translators: %s: site timezone name, e.g. America/Denver. */
								echo esc_html( sprintf( __( 'Site time (%s)', 'ai-site-connector' ), self::site_timezone_label() ) );
								?>
							</span>
							<p class="description"><?php esc_html_e( 'Entered in the site timezone set under Settings → General. When set, the password is auto-revoked on this date by a daily cron. A reminder email is sent 7 days before expiry. Leave blank for no expiry.', 'ai-site-connector' ); ?></p>
						</td></tr>
					<tr><th><label for="ai_ip_allowlist"><?php esc_html_e( 'IP allowlist (optional)', 'ai-site-connector' ); ?></label></th>
						<td>
							<textarea id="ai_ip_allowlist" name="ai_ip_allowlist" rows="3" class="regular-text" placeholder="<?php echo esc_attr__( 'One CIDR per line, e.g. 192.0.2.0/24 or 2001:db8::/32', 'ai-site-connector' ); ?>"></textarea>
							<p class="description"><?php esc_html_e( 'Requests from non-matching IPs are rejected at REST auth. Leave blank to allow any IP. IPv4 + IPv6 supported.', 'ai-site-connector' ); ?></p>
						</td></tr>
					<tr><th><?php esc_html_e( 'REST scopes (optional)', 'ai-site-connector' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( 'Allowed REST routes for this password', 'ai-site-connector' ); ?></legend>
								<?php
								$scope_presets = self::scope_presets();
								foreach ( $scope_presets as $preset ) :
									$multi = ! empty( $preset['id'] ) && ! empty( $preset['scopes'] ) && is_array( $preset['scopes'] );
									$value = $multi ? 'preset:' . sanitize_key( (string) $preset['id'] ) : $preset['method'] . ':' . $preset['route'];
									?>
									<label class="asc-scope-option">
										<input type="checkbox" name="ai_scopes[]" value="<?php echo esc_attr( $value ); ?>" />
										<code><?php echo esc_html( $preset['method'] . ' ' . $preset['route'] ); ?></code>
										<span class="description">— <?php echo esc_html( $preset['label'] ); ?></span>
									</label>
									<?php if ( $multi ) : ?>
										<details class="asc-scope-preset-details">
											<summary>
												<?php
												/* translators: %d: number of route scopes the preset stores. */
												echo esc_html( sprintf( _n( 'Stores %d route scope', 'Stores %d route scopes', count( $preset['scopes'] ), 'ai-site-connector' ), count( $preset['scopes'] ) ) );
												?>
											</summary>
											<ul class="asc-scope-preset-list">
												<?php foreach ( $preset['scopes'] as $scope ) : ?>
													<li><code><?php echo esc_html( ( isset( $scope['method'] ) ? $scope['method'] : '*' ) . ' ' . ( isset( $scope['route'] ) ? $scope['route'] : '' ) ); ?></code></li>
												<?php endforeach; ?>
											</ul>
										</details>
									<?php endif; ?>
								<?php endforeach; ?>
							</fieldset>
							<p class="description"><?php esc_html_e( 'Leave all unchecked = no scope restriction (password works on any route the user can access). Check one or more to limit this password to only those routes.', 'ai-site-connector' ); ?></p>
						</td></tr>
				</table>
				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Generate Connection Pack', 'ai-site-connector' ); ?></button></p>
			</form>
		</div>

		<div class="asc-card">
			<h2><?php esc_html_e( 'Existing Application Passwords (managed users)', 'ai-site-connector' ); ?></h2>
			<?php
			$any = false;
			foreach ( $users as $u ) :
				$pwds = AI_Site_Connector_Application_Passwords::list_for_user( $u->ID );
				if ( ! $pwds ) {
					continue;
				}
				$any = true;
				?>
				<h3><?php echo esc_html( $u->user_login ); ?> <span class="description">(id=<?php echo (int) $u->ID; ?>)</span></h3>
				<table class="widefat striped">
					<thead><tr><th><?php esc_html_e( 'Name', 'ai-site-connector' ); ?></th><th><?php esc_html_e( 'UUID', 'ai-site-connector' ); ?></th><th><?php esc_html_e( 'Created', 'ai-site-connector' ); ?></th><th><?php esc_html_e( 'Last used', 'ai-site-connector' ); ?></th><th><?php esc_html_e( 'Usage (7d)', 'ai-site-connector' ); ?></th><th><?php esc_html_e( 'Route scopes', 'ai-site-connector' ); ?></th><th><?php esc_html_e( 'IP allowlist', 'ai-site-connector' ); ?></th><th><?php esc_html_e( 'Expires', 'ai-site-connector' ); ?></th><th><?php esc_html_e( 'Action', 'ai-site-connector' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $pwds as $p ) : ?>
						<?php $usage = class_exists( 'AI_Site_Connector_Usage_Tracker' ) && ! empty( $p['uuid'] )
							? AI_Site_Connector_Usage_Tracker::rollup_for( (int) $u->ID, (string) $p['uuid'], 7 )
							: null; ?>
						<?php $limits = self::credential_restrictions( class_exists( 'AI_Site_Connector_App_Password_Meta' ) && ! empty( $p['uuid'] ) ? AI_Site_Connector_App_Password_Meta::get_extras( (int) $u->ID, (string) $p['uuid'] ) : array() ); ?>
						<tr>
							<td><?php echo esc_html( isset( $p['name'] ) ? $p['name'] : '' ); ?></td>
							<td><code><?php echo esc_html( isset( $p['uuid'] ) ? $p['uuid'] : '' ); ?></code></td>
							<td><?php echo esc_html( isset( $p['created'] ) ? self::format_local_time( (int) $p['created'] ) : '' ); ?></td>
							<td><?php echo esc_html( ! empty( $p['last_used'] ) ? self::format_local_time( (int) $p['last_used'] ) : '—' ); ?></td>
							<td>
								<?php if ( $usage && $usage['requests'] > 0 ) : ?>
									<?php
									echo wp_kses(
										sprintf(
											/* translators: %s: request count (already formatted). */
											_n( '%s request', '%s requests', (int) $usage['requests'], 'ai-site-connector' ),
											'<strong>' . esc_html( number_format_i18n( (int) $usage['requests'] ) ) . '</strong>'
										),
										array( 'strong' => array() )
									);
									if ( $usage['errors'] > 0 ) {
										echo ' / ' . esc_html(
											sprintf(
												/* translators: %s: error count. */
												_n( '%s error', '%s errors', (int) $usage['errors'], 'ai-site-connector' ),
												number_format_i18n( (int) $usage['errors'] )
											)
										);
									}
									if ( ! empty( $usage['sampled'] ) ) {
										echo ' <span class="description">' . esc_html(
											sprintf(
												/* translators: %s: sampling rate percentage, e.g. "10". */
												__( '(sampled at %s%%)', 'ai-site-connector' ),
												number_format_i18n( $usage['rate'] * 100, 0 )
											)
										) . '</span>';
									}
									?>
									<?php if ( ! empty( $usage['by_route'] ) ) :
										$top_routes = array_slice( array_keys( $usage['by_route'] ), 0, 3 );
										?>
										<br><span class="description"><?php echo esc_html( implode( ', ', $top_routes ) ); ?></span>
									<?php endif; ?>
									<?php if ( ! empty( $usage['by_tool'] ) ) : ?>
										<details><summary><?php esc_html_e( 'MCP tool calls', 'ai-site-connector' ); ?></summary><ul>
										<?php foreach ( $usage['by_tool'] as $tool_name => $tool_calls ) : ?>
											<li><code><?php echo esc_html( $tool_name ); ?></code>: <?php echo esc_html( number_format_i18n( $tool_calls ) ); ?></li>
										<?php endforeach; ?>
										</ul></details>
									<?php endif; ?>
									<?php if ( isset( $usage['avg_ms'] ) ) : ?>
										<br><span class="description asc-cred-latency">
										<?php
										$slowest = ! empty( $usage['slow_routes'] ) ? array_key_first( $usage['slow_routes'] ) : '';
										echo esc_html(
											'' !== $slowest
												? sprintf(
													/* translators: 1: average milliseconds, 2: slowest route, 3: its average milliseconds. */
													__( 'Avg %1$s ms; slowest %2$s (%3$s ms)', 'ai-site-connector' ),
													number_format_i18n( (int) $usage['avg_ms'] ),
													$slowest,
													number_format_i18n( (int) $usage['slow_routes'][ $slowest ]['avg_ms'] )
												)
												: sprintf(
													/* translators: %s: average milliseconds. */
													__( 'Avg %s ms', 'ai-site-connector' ),
													number_format_i18n( (int) $usage['avg_ms'] )
												)
										);
										?>
										</span>
									<?php endif; ?>
								<?php else : ?>
									<span class="description">—</span>
								<?php endif; ?>
							</td>
							<td class="asc-cred-scopes"><?php self::render_short_list( $limits['scopes'], __( 'Any route', 'ai-site-connector' ) ); ?></td>
							<td class="asc-cred-ips"><?php self::render_short_list( $limits['ips'], __( 'Any IP', 'ai-site-connector' ) ); ?></td>
							<td class="asc-cred-expires">
								<?php if ( 'none' === $limits['expiry_state'] ) : ?>
									<span class="description"><?php esc_html_e( 'Never', 'ai-site-connector' ); ?></span>
								<?php else : ?>
									<?php
									$expiry_badges = array(
										'ok'      => array( 'asc-ok', '' ),
										'soon'    => array( 'asc-warn', __( 'Expires soon', 'ai-site-connector' ) ),
										'expired' => array( 'asc-bad', __( 'Expired', 'ai-site-connector' ) ),
									);
									$expiry_badge  = $expiry_badges[ $limits['expiry_state'] ];
									?>
									<?php echo esc_html( wp_date( 'Y-m-d H:i T', $limits['expires_at'] ) ); ?>
									<?php if ( '' !== $expiry_badge[1] ) : ?>
										<br /><span class="asc-badge <?php echo esc_attr( $expiry_badge[0] ); ?>"><?php echo esc_html( $expiry_badge[1] ); ?></span>
									<?php endif; ?>
								<?php endif; ?>
							</td>
							<td>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="asc-inline-form" data-asc-confirm="<?php esc_attr_e( 'Rotate this Application Password? A new one will be minted with the same scopes/IP/expiry; AI tools must use the new password going forward.', 'ai-site-connector' ); ?>">
									<?php self::nonce_field( 'ai_site_connector_rotate_password' ); ?>
									<input type="hidden" name="action" value="ai_site_connector_rotate_password" />
									<input type="hidden" name="ai_user_id" value="<?php echo (int) $u->ID; ?>" />
									<input type="hidden" name="ai_uuid" value="<?php echo esc_attr( isset( $p['uuid'] ) ? $p['uuid'] : '' ); ?>" />
									<button type="submit" class="button"><?php esc_html_e( 'Rotate', 'ai-site-connector' ); ?></button>
								</form>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="asc-inline-form" data-asc-confirm="<?php esc_attr_e( 'Revoke this Application Password? AI tools using it will lose access immediately.', 'ai-site-connector' ); ?>">
									<?php self::nonce_field( 'ai_site_connector_revoke_password' ); ?>
									<input type="hidden" name="action" value="ai_site_connector_revoke_password" />
									<input type="hidden" name="ai_user_id" value="<?php echo (int) $u->ID; ?>" />
									<input type="hidden" name="ai_uuid" value="<?php echo esc_attr( isset( $p['uuid'] ) ? $p['uuid'] : '' ); ?>" />
									<button type="submit" class="button button-link-delete"><?php esc_html_e( 'Revoke', 'ai-site-connector' ); ?></button>
								</form>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<?php
			endforeach;
			if ( ! $any ) :
				?>
				<p><?php esc_html_e( 'No Application Passwords found for any visible user yet.', 'ai-site-connector' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
		self::render_access_preview( $users );
	}

	/**
	 * Summarise one password's restrictions for the Credentials table
	 * (UX-18): route scopes, IP allowlist and expiry.
	 *
	 * @param array    $extras From AI_Site_Connector_App_Password_Meta::get_extras().
	 * @param int|null $now    Current Unix time; defaults to time().
	 * @return array{scopes:string[], ips:string[], expires_at:int, expiry_state:string}
	 *         expiry_state is none, ok, soon (within the reminder window) or expired.
	 */
	public static function credential_restrictions( array $extras, $now = null ) {
		$now    = null === $now ? time() : (int) $now;
		$scopes = array();
		if ( ! empty( $extras['scopes'] ) && is_array( $extras['scopes'] ) ) {
			foreach ( $extras['scopes'] as $scope ) {
				if ( is_array( $scope ) && ! empty( $scope['route'] ) ) {
					$scopes[] = ( isset( $scope['method'] ) ? strtoupper( (string) $scope['method'] ) : '*' ) . ' ' . (string) $scope['route'];
				}
			}
		}
		$ips = array();
		if ( ! empty( $extras['ip_allowlist'] ) && is_array( $extras['ip_allowlist'] ) ) {
			$ips = array_values( array_map( 'strval', $extras['ip_allowlist'] ) );
		}
		$expires_at = isset( $extras['expires_at'] ) ? (int) $extras['expires_at'] : 0;
		$state      = 'none';
		if ( $expires_at > 0 ) {
			$window = ( defined( 'AI_Site_Connector_App_Password_Meta::REMINDER_DAYS' ) ? AI_Site_Connector_App_Password_Meta::REMINDER_DAYS : 7 ) * DAY_IN_SECONDS;
			if ( $expires_at <= $now ) {
				$state = 'expired';
			} elseif ( $expires_at - $now <= $window ) {
				$state = 'soon';
			} else {
				$state = 'ok';
			}
		}
		return array(
			'scopes'       => $scopes,
			'ips'          => $ips,
			'expires_at'   => $expires_at,
			'expiry_state' => $state,
		);
	}

	/**
	 * Which of the actor's Application Passwords an audit row came from
	 * (SEC-30): its name when it still exists, otherwise the first 8
	 * characters of the UUID (revoked or rotated credentials).
	 *
	 * @param int    $user_id Actor.
	 * @param string $uuid    Recorded app_password_uuid; '' when not an Application Password.
	 * @return string '' when the row has no credential.
	 */
	public static function audit_credential_label( $user_id, $uuid ) {
		$uuid = (string) $uuid;
		if ( '' === $uuid ) {
			return '';
		}
		if ( $user_id > 0 && class_exists( 'WP_Application_Passwords' ) ) {
			$item = WP_Application_Passwords::get_user_application_password( (int) $user_id, $uuid );
			if ( is_array( $item ) && ! empty( $item['name'] ) ) {
				return (string) $item['name'];
			}
		}
		return substr( $uuid, 0, 8 );
	}

	/**
	 * Print a short list with a "+N more" tail; the full list is in the title.
	 *
	 * @param string[] $items Items.
	 * @param string   $empty Text when there are none.
	 */
	private static function render_short_list( array $items, $empty ) {
		if ( ! $items ) {
			echo '<span class="description">' . esc_html( $empty ) . '</span>';
			return;
		}
		$shown = array_slice( $items, 0, 3 );
		echo '<span title="' . esc_attr( implode( "\n", $items ) ) . '">';
		foreach ( $shown as $i => $item ) {
			echo ( $i ? '<br />' : '' ) . '<code>' . esc_html( $item ) . '</code>';
		}
		if ( count( $items ) > 3 ) {
			/* translators: %d: number of further items. */
			echo '<br /><span class="description">' . esc_html( sprintf( __( '+%d more', 'ai-site-connector' ), count( $items ) - 3 ) ) . '</span>';
		}
		echo '</span>';
	}

	/**
	 * Effective-access preview (#124). Read-only, so a plain GET form.
	 *
	 * @param array $users Candidate users.
	 */
	private static function render_access_preview( array $users ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only preview; nothing is changed.
		$cred    = isset( $_GET['asc_cred'] ) ? sanitize_text_field( wp_unslash( $_GET['asc_cred'] ) ) : '';
		$op      = isset( $_GET['asc_op'] ) ? sanitize_text_field( wp_unslash( $_GET['asc_op'] ) ) : '';
		$method  = isset( $_GET['asc_method'] ) ? strtoupper( sanitize_key( wp_unslash( $_GET['asc_method'] ) ) ) : 'GET';
		$route   = isset( $_GET['asc_route'] ) ? sanitize_text_field( wp_unslash( $_GET['asc_route'] ) ) : '';
		$post_id = isset( $_GET['asc_post'] ) ? absint( $_GET['asc_post'] ) : 0;
		$dry_run = ! empty( $_GET['asc_dry'] );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$result = null;
		if ( '' !== $cred && '' !== $op ) {
			$parts  = explode( ':', $cred, 2 );
			$result = AI_Site_Connector_Access_Preview::explain(
				array(
					'user_id'   => (int) $parts[0],
					'uuid'      => isset( $parts[1] ) ? $parts[1] : '',
					'operation' => $op,
					'method'    => $method,
					'route'     => $route,
					'post_id'   => $post_id,
					'dry_run'   => $dry_run,
				)
			);
		}
		$ops = AI_Site_Connector_Access_Preview::operations();
		?>
		<div class="asc-card" id="asc-access-preview">
			<h2><?php esc_html_e( 'Effective access preview', 'ai-site-connector' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Explains whether a credential can run an operation and which check would refuse it. Nothing is sent, changed or run, and no password is shown.', 'ai-site-connector' ); ?></p>
			<form method="get" action="<?php echo esc_url( self::page_base_url() . '#asc-access-preview' ); ?>">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>" />
				<input type="hidden" name="tab" value="credentials" />
				<table class="form-table">
					<tr><th><label for="asc-ap-cred"><?php esc_html_e( 'Credential', 'ai-site-connector' ); ?></label></th>
						<td>
							<select id="asc-ap-cred" name="asc_cred" required>
								<option value=""><?php esc_html_e( '— Select a credential —', 'ai-site-connector' ); ?></option>
								<?php
								foreach ( $users as $u ) :
									$pwds = AI_Site_Connector_Application_Passwords::list_for_user( $u->ID );
									if ( ! $pwds ) {
										continue;
									}
									?>
									<optgroup label="<?php echo esc_attr( $u->user_login ); ?>">
										<?php
										foreach ( $pwds as $p ) :
											$value = $u->ID . ':' . ( isset( $p['uuid'] ) ? $p['uuid'] : '' );
											?>
											<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $cred, $value ); ?>><?php echo esc_html( sprintf( '%s (%s…)', isset( $p['name'] ) ? $p['name'] : '', substr( isset( $p['uuid'] ) ? $p['uuid'] : '', 0, 8 ) ) ); ?></option>
										<?php endforeach; ?>
									</optgroup>
								<?php endforeach; ?>
								<optgroup label="<?php esc_attr_e( 'Role only (no Application Password)', 'ai-site-connector' ); ?>">
									<?php foreach ( $users as $u ) : ?>
										<option value="<?php echo esc_attr( $u->ID . ':' ); ?>" <?php selected( $cred, $u->ID . ':' ); ?>><?php echo esc_html( $u->user_login ); ?></option>
									<?php endforeach; ?>
								</optgroup>
							</select>
						</td></tr>
					<tr><th><label for="asc-ap-op"><?php esc_html_e( 'Operation', 'ai-site-connector' ); ?></label></th>
						<td>
							<select id="asc-ap-op" name="asc_op" required>
								<option value=""><?php esc_html_e( '— Select an operation —', 'ai-site-connector' ); ?></option>
								<optgroup label="<?php esc_attr_e( 'MCP tools', 'ai-site-connector' ); ?>">
									<?php foreach ( $ops as $key => $o ) : ?>
										<?php if ( 'mcp' === $o['channel'] ) : ?>
											<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $op, $key ); ?>><?php echo esc_html( $o['name'] ); ?></option>
										<?php endif; ?>
									<?php endforeach; ?>
								</optgroup>
								<optgroup label="<?php esc_attr_e( 'REST tools (/ai-site-connector/v1)', 'ai-site-connector' ); ?>">
									<?php foreach ( $ops as $key => $o ) : ?>
										<?php if ( 'rest' === $o['channel'] ) : ?>
											<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $op, $key ); ?>><?php echo esc_html( $o['name'] . ' — ' . $o['method'] . ' ' . $o['route'] ); ?></option>
										<?php endif; ?>
									<?php endforeach; ?>
								</optgroup>
								<option value="<?php echo esc_attr( AI_Site_Connector_Access_Preview::CUSTOM ); ?>" <?php selected( $op, AI_Site_Connector_Access_Preview::CUSTOM ); ?>><?php esc_html_e( 'Another REST route (enter it below)', 'ai-site-connector' ); ?></option>
							</select>
						</td></tr>
					<tr><th><label for="asc-ap-route"><?php esc_html_e( 'REST route', 'ai-site-connector' ); ?></label></th>
						<td>
							<select id="asc-ap-method" name="asc_method" aria-label="<?php esc_attr_e( 'HTTP method', 'ai-site-connector' ); ?>">
								<?php foreach ( AI_Site_Connector_Access_Preview::METHODS as $m ) : ?>
									<option value="<?php echo esc_attr( $m ); ?>" <?php selected( $method, $m ); ?>><?php echo esc_html( $m ); ?></option>
								<?php endforeach; ?>
							</select>
							<input type="text" id="asc-ap-route" name="asc_route" class="regular-text" placeholder="/wp/v2/posts/123" value="<?php echo esc_attr( $route ); ?>" />
							<p class="description"><?php esc_html_e( 'Only for "Another REST route", for example a WordPress core route an agent calls directly.', 'ai-site-connector' ); ?></p>
						</td></tr>
					<tr><th><label for="asc-ap-post"><?php esc_html_e( 'Post ID (optional)', 'ai-site-connector' ); ?></label></th>
						<td>
							<input type="number" min="0" id="asc-ap-post" name="asc_post" class="small-text" value="<?php echo $post_id ? esc_attr( (string) $post_id ) : ''; ?>" />
							<p class="description"><?php esc_html_e( 'Checks access to one post, for operations that take a post.', 'ai-site-connector' ); ?></p>
						</td></tr>
					<tr><th><?php esc_html_e( 'Dry run', 'ai-site-connector' ); ?></th>
						<td><label for="asc-ap-dry"><input type="checkbox" id="asc-ap-dry" name="asc_dry" value="1" <?php checked( $dry_run ); ?> /> <?php esc_html_e( 'Preview a dry run (content update and rollback only)', 'ai-site-connector' ); ?></label></td></tr>
				</table>
				<p><button type="submit" class="button"><?php esc_html_e( 'Explain access', 'ai-site-connector' ); ?></button></p>
			</form>
			<?php if ( is_wp_error( $result ) ) : ?>
				<div class="notice notice-error inline"><p><?php echo esc_html( $result->get_error_message() ); ?></p></div>
			<?php elseif ( $result ) : ?>
				<?php self::render_access_result( $result ); ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * @param array $result From AI_Site_Connector_Access_Preview::explain().
	 */
	private static function render_access_result( array $result ) {
		$verdicts = array(
			'allowed'     => array( 'asc-ok', __( 'Allowed', 'ai-site-connector' ), __( 'Every check passes under the current settings.', 'ai-site-connector' ) ),
			'conditional' => array( 'asc-warn', __( 'Depends', 'ai-site-connector' ), __( 'Nothing refuses it outright, but some checks depend on the request or cannot be decided here.', 'ai-site-connector' ) ),
			'denied'      => array( 'asc-bad', __( 'Denied', 'ai-site-connector' ), __( 'Refused by:', 'ai-site-connector' ) ),
		);
		$statuses = array(
			AI_Site_Connector_Access_Preview::PASS        => array( 'asc-ok', __( 'Pass', 'ai-site-connector' ) ),
			AI_Site_Connector_Access_Preview::DENY        => array( 'asc-bad', __( 'Deny', 'ai-site-connector' ) ),
			AI_Site_Connector_Access_Preview::CONDITIONAL => array( 'asc-warn', __( 'Conditional', 'ai-site-connector' ) ),
			AI_Site_Connector_Access_Preview::UNKNOWN     => array( 'asc-warn', __( 'Unknown', 'ai-site-connector' ) ),
			AI_Site_Connector_Access_Preview::SKIPPED     => array( 'asc-na', __( 'Not applicable', 'ai-site-connector' ) ),
		);
		$groups   = array(
			'credential' => __( 'Credential', 'ai-site-connector' ),
			'scope'      => __( 'Route scopes', 'ai-site-connector' ),
			'wordpress'  => __( 'WordPress role and post access', 'ai-site-connector' ),
			'plugin'     => __( 'AI Site Connector settings', 'ai-site-connector' ),
		);
		$verdict  = $verdicts[ $result['verdict'] ];
		?>
		<div class="asc-access-result">
			<h3>
				<?php
				/* translators: 1: user login, 2: operation. */
				echo esc_html( sprintf( __( 'Result for %1$s: %2$s', 'ai-site-connector' ), $result['user'], $result['operation'] ) );
				?>
			</h3>
			<p><span class="asc-badge <?php echo esc_attr( $verdict[0] ); ?>"><?php echo esc_html( $verdict[1] ); ?></span> <?php echo esc_html( $verdict[2] ); ?></p>
			<?php if ( $result['denials'] ) : ?>
				<ul class="asc-access-denials">
					<?php foreach ( $result['denials'] as $denial ) : ?>
						<li><?php echo esc_html( $denial ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Area', 'ai-site-connector' ); ?></th><th><?php esc_html_e( 'Check', 'ai-site-connector' ); ?></th><th><?php esc_html_e( 'Result', 'ai-site-connector' ); ?></th><th><?php esc_html_e( 'Why', 'ai-site-connector' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( $result['checks'] as $check ) : ?>
					<tr>
						<td><?php echo esc_html( $groups[ $check['group'] ] ); ?></td>
						<td><?php echo esc_html( $check['label'] ); ?></td>
						<td><span class="asc-badge <?php echo esc_attr( $statuses[ $check['status'] ][0] ); ?>"><?php echo esc_html( $statuses[ $check['status'] ][1] ); ?></span></td>
						<td><?php echo esc_html( $check['detail'] ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php foreach ( $result['notes'] as $note ) : ?>
				<p class="description"><?php echo esc_html( $note ); ?></p>
			<?php endforeach; ?>
		</div>
		<?php
	}

	private static function render_api_explorer() {
		$routes = AI_Site_Connector_API_Explorer::discoverable_routes();
		?>
		<div class="asc-card">
			<h2><?php esc_html_e( 'REST API Explorer', 'ai-site-connector' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Browse the REST routes most relevant to AI tools and "Try it" inline. Requests are dispatched in-process via rest_do_request() — no HTTP loopback, so WAF / SSL / Authorization-stripping issues never apply here.', 'ai-site-connector' ); ?>
			</p>
			<p class="description"><?php esc_html_e( 'GET is selected by default. Any other method runs a real action and asks you to confirm first.', 'ai-site-connector' ); ?></p>
			<div class="notice notice-info inline asc-admin-perspective">
				<p>
					<strong><?php esc_html_e( 'Try it runs as your administrator account, not as the AI user.', 'ai-site-connector' ); ?></strong>
					<?php esc_html_e( 'A response here does not mean an AI credential gets the same result: its role, route scopes, IP allowlist and expiry still apply.', 'ai-site-connector' ); ?>
					<a href="<?php echo esc_url( self::tab_url( 'credentials' ) . '#asc-access-preview' ); ?>"><?php esc_html_e( 'Check an AI credential in Effective access preview', 'ai-site-connector' ); ?></a>
				</p>
			</div>
			<table class="widefat striped asc-explorer-table">
				<thead>
					<tr>
						<th class="asc-col-namespace"><?php esc_html_e( 'Namespace', 'ai-site-connector' ); ?></th>
						<th class="asc-col-methods"><?php esc_html_e( 'Methods', 'ai-site-connector' ); ?></th>
						<th><?php esc_html_e( 'Route', 'ai-site-connector' ); ?></th>
						<th class="asc-col-action"><?php esc_html_e( 'Action', 'ai-site-connector' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $routes as $row ) : ?>
						<tr class="asc-explorer-row" data-route="<?php echo esc_attr( $row['route'] ); ?>" data-methods="<?php echo esc_attr( implode( ',', $row['methods'] ) ); ?>">
							<td><span class="asc-badge <?php echo 'ai-site-connector' === $row['namespace'] ? 'asc-ok' : ''; ?>"><?php echo esc_html( $row['namespace'] ); ?></span></td>
							<td><code><?php echo esc_html( implode( ' ', $row['methods'] ) ); ?></code></td>
							<td><code><?php echo esc_html( $row['route'] ); ?></code><?php if ( ! empty( $row['description'] ) ) : ?><br><span class="description"><?php echo esc_html( $row['description'] ); ?></span><?php endif; ?></td>
							<td class="asc-try-cell">
								<?php
								// GET first and preselected: a write method is never the default (UX-04).
								$try_methods = array_values( array_intersect( AI_Site_Connector_API_Explorer::METHODS, $row['methods'] ) );
								?>
								<?php if ( $try_methods ) : ?>
									<?php foreach ( AI_Site_Connector_API_Explorer::route_params( $row['route'] ) as $param ) : ?>
										<input type="text" class="small-text asc-try-param" data-param="<?php echo esc_attr( $param ); ?>" placeholder="<?php echo esc_attr( $param ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: 1: path parameter name, 2: REST route. */ __( 'Path parameter %1$s for %2$s', 'ai-site-connector' ), $param, $row['route'] ) ); ?>" />
									<?php endforeach; ?>
									<select class="asc-try-method" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: REST route. */ __( 'HTTP method for %s', 'ai-site-connector' ), $row['route'] ) ); ?>">
										<?php foreach ( $try_methods as $m ) : ?>
											<option value="<?php echo esc_attr( $m ); ?>"><?php echo esc_html( $m ); ?></option>
										<?php endforeach; ?>
									</select>
									<button type="button" class="button button-secondary asc-try-it"><?php esc_html_e( 'Try it', 'ai-site-connector' ); ?></button>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<p>
				<label for="asc-try-body"><strong><?php esc_html_e( 'JSON body for POST, PUT and PATCH (optional)', 'ai-site-connector' ); ?></strong></label><br />
				<textarea id="asc-try-body" class="large-text code" rows="4" placeholder="{&quot;dry_run&quot;: true}"></textarea>
				<span class="description"><?php esc_html_e( 'Sent with any non-GET Try it. Routes with path parameters such as (?P<id>…) need a value in the box next to Try it.', 'ai-site-connector' ); ?></span>
			</p>
			<div id="asc-try-it-result" class="asc-try-it-result" hidden>
				<h3><?php esc_html_e( 'Response', 'ai-site-connector' ); ?></h3>
				<p class="description"><span id="asc-try-it-meta"></span></p>
				<pre class="asc-codeblock" id="asc-try-it-body"></pre>
			</div>
		</div>
		<?php
	}

	private static function render_audit_webhook_card() {
		if ( ! class_exists( 'AI_Site_Connector_Audit_Webhook' ) ) {
			return;
		}
		$url    = AI_Site_Connector_Audit_Webhook::configured_url();
		$secret = AI_Site_Connector_Audit_Webhook::secret_field_state();
		$format = AI_Site_Connector_Audit_Webhook::configured_format();
		$events = AI_Site_Connector_Audit_Webhook::configured_filter();
		$defaults = AI_Site_Connector_Audit_Webhook::default_filter_list();
		$content_events = AI_Site_Connector_Audit_Webhook::content_event_list();
		?>
		<div class="asc-card">
			<h2><?php esc_html_e( 'Webhook forwarder', 'ai-site-connector' ); ?></h2>
			<p class="description"><?php esc_html_e( 'POST every selected audit event to an HTTPS endpoint (Slack / Discord / Datadog / generic JSON). Delivery is non-blocking — a broken receiver never delays REST traffic. HMAC-SHA256 signature in the X-AISC-Signature header when a secret is set.', 'ai-site-connector' ); ?></p>
			<p class="description"><?php esc_html_e( 'With a secret, each delivery also carries X-AISC-Timestamp, X-AISC-Nonce and X-AISC-Signature-V2 (HMAC of timestamp.nonce.body). Verify V2 and reject old timestamps or repeated nonces to block replayed payloads.', 'ai-site-connector' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php self::nonce_field(); ?>
				<input type="hidden" name="action" value="ai_site_connector_save_webhook" />
				<table class="asc-kv">
					<tr><th><label for="webhook_url"><?php esc_html_e( 'Webhook URL', 'ai-site-connector' ); ?></label></th>
						<td><input type="url" id="webhook_url" name="webhook_url" class="regular-text" value="<?php echo esc_attr( $url ); ?>" placeholder="https://hooks.slack.com/services/..." /></td></tr>
					<tr><th><label for="webhook_secret"><?php esc_html_e( 'Shared secret (optional)', 'ai-site-connector' ); ?></label></th>
						<td>
							<?php if ( ! $secret['editable'] ) : ?>
								<input type="password" id="webhook_secret" class="regular-text" value="" placeholder="<?php esc_attr_e( 'Set in wp-config.php', 'ai-site-connector' ); ?>" disabled="disabled" autocomplete="off" />
								<p class="description"><?php esc_html_e( 'Defined by the AI_SITE_CONNECTOR_WEBHOOK_SECRET constant in wp-config.php. Change it there; it is never shown or stored in the database.', 'ai-site-connector' ); ?></p>
							<?php else : ?>
								<input type="password" id="webhook_secret" name="webhook_secret" class="regular-text" value="" autocomplete="new-password" placeholder="<?php echo $secret['has_secret'] ? esc_attr__( 'Stored — leave blank to keep', 'ai-site-connector' ) : ''; ?>" />
								<?php if ( $secret['has_secret'] ) : ?>
									<label style="display:block"><input type="checkbox" name="webhook_secret_clear" value="1" /> <?php esc_html_e( 'Remove the stored secret', 'ai-site-connector' ); ?></label>
								<?php endif; ?>
								<p class="description"><?php esc_html_e( 'Write-only: the saved value is never displayed. Prefer defining AI_SITE_CONNECTOR_WEBHOOK_SECRET in wp-config.php to keep it out of the database.', 'ai-site-connector' ); ?></p>
							<?php endif; ?>
						</td></tr>
					<tr><th><label for="webhook_format"><?php esc_html_e( 'Format', 'ai-site-connector' ); ?></label></th>
						<td>
							<select id="webhook_format" name="webhook_format">
								<?php foreach ( self::webhook_format_labels() as $f => $f_label ) : ?>
									<option value="<?php echo esc_attr( $f ); ?>" <?php selected( $format, $f ); ?>><?php echo esc_html( $f_label ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Auto-detect picks the format from the webhook URL host.', 'ai-site-connector' ); ?></p>
						</td></tr>
					<tr><th><?php esc_html_e( 'Events to forward', 'ai-site-connector' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( 'Security events to forward', 'ai-site-connector' ); ?></legend>
								<?php foreach ( $defaults as $evt ) : ?>
									<label style="display:block">
										<input type="checkbox" name="webhook_events[]" value="<?php echo esc_attr( $evt ); ?>" <?php checked( in_array( $evt, $events, true ) ); ?> />
										<code><?php echo esc_html( $evt ); ?></code>
									</label>
								<?php endforeach; ?>
							</fieldset>
							<fieldset style="margin-top:1em">
								<legend><?php esc_html_e( 'Content changes made by AI (off by default)', 'ai-site-connector' ); ?></legend>
								<?php foreach ( $content_events as $evt ) : ?>
									<label style="display:block">
										<input type="checkbox" name="webhook_events[]" value="<?php echo esc_attr( $evt ); ?>" <?php checked( in_array( $evt, $events, true ) ); ?> />
										<code><?php echo esc_html( $evt ); ?></code>
									</label>
								<?php endforeach; ?>
							</fieldset>
						</td></tr>
				</table>
				<p>
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Save webhook settings', 'ai-site-connector' ); ?></button>
				</p>
			</form>
			<?php if ( '' !== $url ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php self::nonce_field(); ?>
					<input type="hidden" name="action" value="ai_site_connector_test_webhook" />
					<p><button type="submit" class="button button-secondary"><?php esc_html_e( 'Send test event', 'ai-site-connector' ); ?></button></p>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function render_audit_digest_card() {
		$cadence    = AI_Site_Connector_Audit_Digest::cadence();
		$recipients = (string) get_option( AI_Site_Connector_Audit_Digest::RECIPIENTS_OPTION, '' );
		$next_send  = wp_next_scheduled( AI_Site_Connector_Audit_Digest::CRON_HOOK );
		?>
		<div class="asc-card">
			<h2><?php esc_html_e( 'Email digest', 'ai-site-connector' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Optional periodic summary of audit events sent by email. Lighter-weight alternative to a real-time webhook. Empty windows (no events) are skipped automatically.', 'ai-site-connector' ); ?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php self::nonce_field( 'ai_site_connector_save_digest_settings' ); ?>
				<input type="hidden" name="action" value="ai_site_connector_save_digest_settings" />
				<table class="asc-kv">
					<tr>
						<th><label for="digest_cadence"><?php esc_html_e( 'Cadence', 'ai-site-connector' ); ?></label></th>
						<td>
							<select name="digest_cadence" id="digest_cadence">
								<option value="off" <?php selected( $cadence, 'off' ); ?>><?php esc_html_e( 'Off (no email)', 'ai-site-connector' ); ?></option>
								<option value="daily" <?php selected( $cadence, 'daily' ); ?>><?php esc_html_e( 'Daily', 'ai-site-connector' ); ?></option>
								<option value="weekly" <?php selected( $cadence, 'weekly' ); ?>><?php esc_html_e( 'Weekly', 'ai-site-connector' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th><label for="digest_recipients"><?php esc_html_e( 'Recipients', 'ai-site-connector' ); ?></label></th>
						<td>
							<input type="text" name="digest_recipients" id="digest_recipients" class="regular-text" value="<?php echo esc_attr( $recipients ); ?>" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>" />
							<p class="description"><?php esc_html_e( 'Comma-separated emails. Defaults to the WordPress admin email if blank.', 'ai-site-connector' ); ?></p>
						</td>
					</tr>
					<?php if ( $next_send ) : ?>
					<tr>
						<th><?php esc_html_e( 'Next send', 'ai-site-connector' ); ?></th>
						<td>
							<?php
							echo esc_html(
								human_time_diff( time(), (int) $next_send ) . ' (' . self::format_local_time( (int) $next_send ) . ')'
							);
							?>
						</td>
					</tr>
					<?php endif; ?>
				</table>
				<p>
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Save digest settings', 'ai-site-connector' ); ?></button>
				</p>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php self::nonce_field( 'ai_site_connector_send_test_digest' ); ?>
				<input type="hidden" name="action" value="ai_site_connector_send_test_digest" />
				<p>
					<button type="submit" class="button button-secondary"><?php esc_html_e( 'Send test digest now', 'ai-site-connector' ); ?></button>
					<span class="description"><?php esc_html_e( 'Sends a one-off email covering the last 7 days to the configured recipients.', 'ai-site-connector' ); ?></span>
				</p>
			</form>
		</div>
		<?php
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
			<pre class="asc-codeblock" data-copy><?php echo esc_html( $download_url ); ?></pre>
			<button type="button" class="button" data-asc-copy="prev"><?php esc_html_e( 'Copy download URL', 'ai-site-connector' ); ?></button><?php self::render_copy_status(); ?>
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
			<h3><?php esc_html_e( 'Connection pack — copy now, you will not see this password again', 'ai-site-connector' ); ?></h3>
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
						<h4 class="asc-fmt-panel-title"><?php echo esc_html( $fmt['label'] ); ?></h4>
						<p class="description"><?php echo esc_html( $fmt['hint'] ); ?></p>
						<pre class="asc-codeblock" data-copy><?php echo esc_html( $fmt['code'] ); ?></pre>
						<button type="button" class="button" data-asc-copy="prev"><?php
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
	private static function render_copy_status() {
		echo '<span class="asc-copy-status" role="status" aria-live="polite"></span>';
	}

	/**
	 * Audit-log webhook formats: stored slug => translated label (UX-07).
	 *
	 * @return array<string, string>
	 */
	public static function webhook_format_labels() {
		return array(
			'auto'    => __( 'Auto-detect', 'ai-site-connector' ),
			'generic' => __( 'Generic JSON', 'ai-site-connector' ),
			'slack'   => __( 'Slack', 'ai-site-connector' ),
			'discord' => __( 'Discord', 'ai-site-connector' ),
			'datadog' => __( 'Datadog', 'ai-site-connector' ),
		);
	}

	/**
	 * Audit-log statuses: stored slug => translated label (UX-07).
	 *
	 * @return array<string, string>
	 */
	public static function audit_status_labels() {
		return array(
			'success' => __( 'Success', 'ai-site-connector' ),
			'failure' => __( 'Failure', 'ai-site-connector' ),
			'denied'  => __( 'Denied', 'ai-site-connector' ),
			'info'    => __( 'Info', 'ai-site-connector' ),
		);
	}

	/**
	 * One-line pointer for ChatGPT and claude.ai web connectors, which cannot
	 * use this pack (UX-11).
	 */
	private static function render_web_connector_note() {
		printf(
			wp_kses(
				/* translators: %s: URL of the connection guide section. */
				__( 'ChatGPT connectors and claude.ai custom connectors are not supported yet: they need OAuth and cannot send this Basic-auth header. <a href="%s" target="_blank" rel="noopener">Why, and what to use instead</a>.', 'ai-site-connector' ),
				array(
					'a' => array(
						'href'   => true,
						'target' => true,
						'rel'    => true,
					),
				)
			),
			esc_url( self::docs_base() . 'docs/CLAUDE_CONNECTION_GUIDE.md#chatgpt-and-claudeai-web-connectors' )
		);
	}

	private static function render_audit() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters, no state change.
		$filters = array(
			'action' => isset( $_GET['filter_action'] ) ? sanitize_key( wp_unslash( $_GET['filter_action'] ) ) : '',
			'tool'   => isset( $_GET['filter_tool'] ) ? sanitize_key( wp_unslash( $_GET['filter_tool'] ) ) : '',
			'status' => isset( $_GET['filter_status'] ) ? sanitize_key( wp_unslash( $_GET['filter_status'] ) ) : '',
			'since'  => isset( $_GET['filter_since'] ) ? sanitize_text_field( wp_unslash( $_GET['filter_since'] ) ) : '',
			'until'  => isset( $_GET['filter_until'] ) ? sanitize_text_field( wp_unslash( $_GET['filter_until'] ) ) : '',
			'search' => isset( $_GET['filter_search'] ) ? sanitize_text_field( wp_unslash( $_GET['filter_search'] ) ) : '',
		);
		$paged    = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1;
		$per_page = 50;
		$filters['offset'] = ( $paged - 1 ) * $per_page;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		// Since/Until are whole days in the site timezone; the form,
		// pagination and CSV export keep the dates as entered (UX-22).
		$query          = self::audit_query_filters( $filters );
		$rows           = AI_Site_Connector_Audit_Log::recent( $per_page, $query );
		$total_rows     = AI_Site_Connector_Audit_Log::count( $query );
		$total_pages    = (int) ceil( $total_rows / $per_page );
		$retention_days = AI_Site_Connector_Audit_Log::retention_days();
		$next_run       = wp_next_scheduled( AI_Site_Connector_Audit_Log::CRON_HOOK );
		$tools          = AI_Site_Connector_Audit_Log::distinct_tools();
		$status_labels  = self::audit_status_labels();
		self::render_audit_digest_card();
		self::render_audit_webhook_card();
		?>
		<div class="asc-card">
			<h2><?php esc_html_e( 'Retention', 'ai-site-connector' ); ?></h2>
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: retention window in days, 2: minimum number of rows always preserved */
						__( 'Audit log entries older than %1$d days are auto-pruned daily, except the most recent %2$d rows are always kept for debugging.', 'ai-site-connector' ),
						(int) $retention_days,
						(int) AI_Site_Connector_Audit_Log::MIN_KEEP_ROWS
					)
				);
				?>
			</p>
			<p class="description">
				<?php esc_html_e( 'Override programmatically with the ai_site_connector_log_retention_days filter, or disable pruning with ai_site_connector_log_skip_prune.', 'ai-site-connector' ); ?>
				<?php if ( $next_run ) : ?>
					<br>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: human-readable time-from-now until next prune */
							__( 'Next scheduled prune: %s.', 'ai-site-connector' ),
							human_time_diff( time(), (int) $next_run ) . ' (' . self::format_local_time( (int) $next_run ) . ')'
						)
					);
					?>
				<?php endif; ?>
			</p>
			<?php $filter_override = (int) apply_filters( 'ai_site_connector_log_retention_days', $retention_days ) !== (int) get_option( AI_Site_Connector_Audit_Log::RETENTION_OPTION, AI_Site_Connector_Audit_Log::DEFAULT_RETENTION ); ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="asc-retention-form">
				<?php self::nonce_field( 'ai_site_connector_save_retention' ); ?>
				<input type="hidden" name="action" value="ai_site_connector_save_retention" />
				<label>
					<?php esc_html_e( 'Retention window (days):', 'ai-site-connector' ); ?>
					<input type="number" name="retention_days" min="1" max="3650" step="1" value="<?php echo esc_attr( (string) (int) get_option( AI_Site_Connector_Audit_Log::RETENTION_OPTION, AI_Site_Connector_Audit_Log::DEFAULT_RETENTION ) ); ?>" />
				</label>
				<button type="submit" class="button button-secondary" <?php disabled( $filter_override ); ?>>
					<?php esc_html_e( 'Save retention', 'ai-site-connector' ); ?>
				</button>
				<?php if ( $filter_override ) : ?>
					<span class="description"><?php esc_html_e( 'Locked by ai_site_connector_log_retention_days filter in code.', 'ai-site-connector' ); ?></span>
				<?php endif; ?>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-asc-confirm="<?php esc_attr_e( 'Prune audit log entries older than the retention window now? Recent rows are preserved.', 'ai-site-connector' ); ?>">
				<?php self::nonce_field( 'ai_site_connector_prune_log' ); ?>
				<input type="hidden" name="action" value="ai_site_connector_prune_log" />
				<p>
					<button type="submit" class="button button-secondary">
						<?php esc_html_e( 'Prune now', 'ai-site-connector' ); ?>
					</button>
				</p>
			</form>
		</div>
		<div class="asc-card">
			<h2><?php esc_html_e( 'Plugin removal', 'ai-site-connector' ); ?></h2>
			<?php
			$wipe_on_uninstall = (bool) get_option( 'ai_site_connector_wipe_on_uninstall', false );
			$constant_force    = defined( 'AI_SITE_CONNECTOR_WIPE_ON_UNINSTALL' ) && AI_SITE_CONNECTOR_WIPE_ON_UNINSTALL;
			?>
			<p class="description">
				<?php esc_html_e( 'By default, deleting this plugin preserves the audit log table, the AI Site Operator role, the dedicated AI user, and any Application Passwords. Tick the box below if you want a clean wipe of the data this plugin owns when the plugin is deleted.', 'ai-site-connector' ); ?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php self::nonce_field( 'ai_site_connector_save_uninstall_pref' ); ?>
				<input type="hidden" name="action" value="ai_site_connector_save_uninstall_pref" />
				<p>
					<label>
						<input type="checkbox" name="ai_wipe_on_uninstall" value="1" <?php checked( $wipe_on_uninstall || $constant_force ); ?> <?php disabled( $constant_force ); ?> />
						<?php esc_html_e( 'On uninstall, drop the audit log table, remove the AI Site Operator role, and delete plugin options.', 'ai-site-connector' ); ?>
					</label>
				</p>
				<p class="description">
					<?php esc_html_e( 'Even when ticked, the AI user and any Application Passwords are NOT deleted automatically. Remove those separately via the Users screen or `wp user delete` if you want them gone.', 'ai-site-connector' ); ?>
					<?php if ( $constant_force ) : ?>
						<br><strong><?php esc_html_e( 'Locked ON by the AI_SITE_CONNECTOR_WIPE_ON_UNINSTALL constant in wp-config.php.', 'ai-site-connector' ); ?></strong>
					<?php endif; ?>
				</p>
				<?php if ( ! $constant_force ) : ?>
					<p><button type="submit" class="button button-secondary"><?php esc_html_e( 'Save uninstall preference', 'ai-site-connector' ); ?></button></p>
				<?php endif; ?>
			</form>
		</div>
		<div class="asc-card">
			<h2><?php esc_html_e( 'Filter & export', 'ai-site-connector' ); ?></h2>
			<p class="description">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: site timezone, e.g. America/Denver. */
						__( 'Dates and times on this screen use the site timezone (%s). Since and Until cover whole days in that timezone. The CSV export keeps UTC.', 'ai-site-connector' ),
						self::site_timezone_label()
					)
				);
				?>
			</p>
			<form method="get" action="<?php echo esc_url( self::page_base_url() ); ?>" class="asc-filter-form">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>" />
				<input type="hidden" name="tab" value="audit" />
				<label>
					<?php esc_html_e( 'Action', 'ai-site-connector' ); ?>
					<input type="text" name="filter_action" value="<?php echo esc_attr( $filters['action'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. cache_purged', 'ai-site-connector' ); ?>" />
				</label>
				<label>
					<?php esc_html_e( 'Tool', 'ai-site-connector' ); ?>
					<select name="filter_tool">
						<option value=""><?php esc_html_e( '(any)', 'ai-site-connector' ); ?></option>
						<?php foreach ( $tools as $tool_slug ) : ?>
							<option value="<?php echo esc_attr( $tool_slug ); ?>" <?php selected( $filters['tool'], $tool_slug ); ?>><?php echo esc_html( $tool_slug ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<label>
					<?php esc_html_e( 'Status', 'ai-site-connector' ); ?>
					<select name="filter_status">
						<option value=""><?php esc_html_e( '(any)', 'ai-site-connector' ); ?></option>
						<?php foreach ( self::audit_status_labels() as $s => $s_label ) : ?>
							<option value="<?php echo esc_attr( $s ); ?>" <?php selected( $filters['status'], $s ); ?>><?php echo esc_html( $s_label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<label>
					<?php esc_html_e( 'Since', 'ai-site-connector' ); ?>
					<input type="date" name="filter_since" value="<?php echo esc_attr( substr( $filters['since'], 0, 10 ) ); ?>" />
				</label>
				<label>
					<?php esc_html_e( 'Until', 'ai-site-connector' ); ?>
					<input type="date" name="filter_until" value="<?php echo esc_attr( substr( $filters['until'], 0, 10 ) ); ?>" />
				</label>
				<label>
					<?php esc_html_e( 'Search', 'ai-site-connector' ); ?>
					<input type="text" name="filter_search" value="<?php echo esc_attr( $filters['search'] ); ?>" placeholder="<?php esc_attr_e( 'free-text in message / summary / tool / action', 'ai-site-connector' ); ?>" />
				</label>
				<button type="submit" class="button"><?php esc_html_e( 'Filter', 'ai-site-connector' ); ?></button>
				<a class="button" href="<?php echo esc_url( self::tab_url( 'audit' ) ); ?>"><?php esc_html_e( 'Clear', 'ai-site-connector' ); ?></a>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="asc-export-csv-form">
				<?php self::nonce_field( 'ai_site_connector_export_audit_csv' ); ?>
				<input type="hidden" name="action" value="ai_site_connector_export_audit_csv" />
				<input type="hidden" name="filter_action" value="<?php echo esc_attr( $filters['action'] ); ?>" />
				<input type="hidden" name="filter_tool" value="<?php echo esc_attr( $filters['tool'] ); ?>" />
				<input type="hidden" name="filter_status" value="<?php echo esc_attr( $filters['status'] ); ?>" />
				<input type="hidden" name="filter_since" value="<?php echo esc_attr( $filters['since'] ); ?>" />
				<input type="hidden" name="filter_until" value="<?php echo esc_attr( $filters['until'] ); ?>" />
				<input type="hidden" name="filter_search" value="<?php echo esc_attr( $filters['search'] ); ?>" />
				<button type="submit" class="button"><?php esc_html_e( 'Download filtered rows as CSV', 'ai-site-connector' ); ?></button>
			</form>
		</div>
		<div class="asc-card">
			<h2><?php esc_html_e( 'Recent audit events', 'ai-site-connector' ); ?></h2>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'When', 'ai-site-connector' ); ?></th>
						<th><?php esc_html_e( 'Action', 'ai-site-connector' ); ?></th>
						<th><?php esc_html_e( 'Tool', 'ai-site-connector' ); ?></th>
						<th><?php esc_html_e( 'Status', 'ai-site-connector' ); ?></th>
						<th><?php esc_html_e( 'Actor', 'ai-site-connector' ); ?></th>
						<th><?php esc_html_e( 'Target', 'ai-site-connector' ); ?></th>
						<th><?php esc_html_e( 'Summary / Message', 'ai-site-connector' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php if ( empty( $rows ) ) : ?>
					<tr><td colspan="7"><?php esc_html_e( 'No events match the current filter.', 'ai-site-connector' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $rows as $r ) : ?>
						<?php
						$actor_user  = $r->actor_user_id ? get_userdata( $r->actor_user_id ) : null;
						$credential  = self::audit_credential_label( (int) $r->actor_user_id, isset( $r->app_password_uuid ) ? (string) $r->app_password_uuid : '' );
						$summary     = '' !== (string) ( isset( $r->summary ) ? $r->summary : '' ) ? $r->summary : $r->message;
						$target_lbl  = '';
						if ( ! empty( $r->target_type ) && ! empty( $r->target_id ) ) {
							$target_lbl = $r->target_type . '#' . $r->target_id;
						} elseif ( ! empty( $r->target_user_id ) ) {
							$tu = get_userdata( (int) $r->target_user_id );
							$target_lbl = $tu ? 'user:' . $tu->user_login : 'user#' . (int) $r->target_user_id;
						}
						?>
						<tr>
							<td><time datetime="<?php echo esc_attr( str_replace( ' ', 'T', (string) $r->created_at ) . 'Z' ); ?>" title="<?php echo esc_attr( $r->created_at . ' UTC' ); ?>"><?php echo esc_html( self::format_local_mysql( $r->created_at ) ); ?></time></td>
							<td><code><?php echo esc_html( $r->action ); ?></code></td>
							<td><?php echo $r->tool ? '<code>' . esc_html( $r->tool ) . '</code>' : '—'; ?></td>
							<td><?php echo $r->status ? '<code>' . esc_html( isset( $status_labels[ $r->status ] ) ? $status_labels[ $r->status ] : $r->status ) . '</code>' : '—'; ?></td>
							<td><?php echo $actor_user ? esc_html( $actor_user->user_login ) : '—'; ?><?php echo $credential ? '<br /><code>' . esc_html( $credential ) . '</code>' : ''; ?></td>
							<td><?php echo $target_lbl ? esc_html( $target_lbl ) : '—'; ?></td>
							<td><?php echo esc_html( $summary ); ?></td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
				</tbody>
			</table>
			<?php if ( $total_pages > 1 || $total_rows > $per_page ) : ?>
				<p class="asc-pagination">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: rows shown on this page, 2: total matching rows, 3: current page, 4: total pages. */
							__( 'Showing %1$d of %2$d rows. Page %3$d of %4$d.', 'ai-site-connector' ),
							count( $rows ),
							$total_rows,
							$paged,
							max( 1, $total_pages )
						)
					);
					?>
					<?php
					$base_args = array_filter(
						array(
							'filter_action'  => $filters['action'],
							'filter_tool'    => $filters['tool'],
							'filter_status'  => $filters['status'],
							'filter_since'   => $filters['since'],
							'filter_until'   => $filters['until'],
							'filter_search'  => $filters['search'],
						),
						static function ( $v ) {
							return '' !== (string) $v;
						}
					);
					if ( $paged > 1 ) :
						$prev_url = self::tab_url( 'audit', array_merge( $base_args, array( 'paged' => $paged - 1 ) ) );
						?>
						<a href="<?php echo esc_url( $prev_url ); ?>" class="button"><?php esc_html_e( '« Previous', 'ai-site-connector' ); ?></a>
					<?php endif; ?>
					<?php if ( $paged < $total_pages ) :
						$next_url = self::tab_url( 'audit', array_merge( $base_args, array( 'paged' => $paged + 1 ) ) );
						?>
						<a href="<?php echo esc_url( $next_url ); ?>" class="button"><?php esc_html_e( 'Next »', 'ai-site-connector' ); ?></a>
					<?php endif; ?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * GitHub base for documentation that matches the installed release
	 * (UX-34): the vX.Y.Z tag for a release build, main for anything else
	 * (a development or pre-release copy).
	 *
	 * @param string|null $version Plugin version; defaults to the installed one.
	 * @return string
	 */
	public static function docs_base( $version = null ) {
		$version = null === $version ? AI_SITE_CONNECTOR_VERSION : (string) $version;
		if ( preg_match( '/^\d+\.\d+\.\d+$/', $version ) ) {
			return 'https://github.com/tyhallcsu/ai-site-connector/blob/v' . $version . '/';
		}
		return self::DOCS_BASE;
	}

	/**
	 * Offline quick-start checklists for the Docs tab (UX-34): one per
	 * client, short enough to follow without opening GitHub.
	 *
	 * @return array<string, array{label:string, steps:string[]}>
	 */
	public static function quick_starts() {
		$create = __( 'Setup Wizard: create a dedicated AI user (role: AI Site Operator).', 'ai-site-connector' );
		$pack   = __( 'Credentials: generate an Application Password and check that the pre-flight shows verified.', 'ai-site-connector' );
		$test   = __( 'Ask the agent to call the health tool; Connection Test then shows the last successful request.', 'ai-site-connector' );
		return array(
			'claude_desktop' => array(
				'label' => __( 'Claude Desktop', 'ai-site-connector' ),
				'steps' => array(
					$create,
					$pack,
					__( 'Copy the "Claude Desktop (MCP)" snippet into claude_desktop_config.json (Settings → Developer → Edit Config).', 'ai-site-connector' ),
					__( 'Install Node 18 or later, then fully quit and reopen Claude Desktop.', 'ai-site-connector' ),
					$test,
				),
			),
			'claude_code'    => array(
				'label' => __( 'Claude Code', 'ai-site-connector' ),
				'steps' => array(
					$create,
					$pack,
					__( 'Run the "Claude Code (CLI)" command once in a terminal.', 'ai-site-connector' ),
					__( 'Check the server with "claude mcp list", or /mcp inside Claude Code.', 'ai-site-connector' ),
					$test,
				),
			),
			'cursor'         => array(
				'label' => __( 'Cursor / VS Code', 'ai-site-connector' ),
				'steps' => array(
					$create,
					$pack,
					__( 'Save the "Cursor / VS Code (MCP)" snippet as .cursor/mcp.json (project) or ~/.cursor/mcp.json (global).', 'ai-site-connector' ),
					__( 'Enable the server under Settings → MCP and reload the window.', 'ai-site-connector' ),
					$test,
				),
			),
			'other'          => array(
				'label' => __( 'Codex, scripts and automation tools', 'ai-site-connector' ),
				'steps' => array(
					$create,
					$pack,
					__( 'Use the curl, Python, Node.js or n8n / Make.com / Zapier tab, or give the agent the plain-text instructions tab.', 'ai-site-connector' ),
					__( 'Every request uses HTTP Basic auth: the username plus the Application Password, over HTTPS.', 'ai-site-connector' ),
					$test,
				),
			),
		);
	}

	private static function render_docs() {
		$base  = self::docs_base();
		$links = array(
			$base . 'README.md'                        => __( 'README', 'ai-site-connector' ),
			$base . 'docs/CLAUDE_CONNECTION_GUIDE.md' => __( 'Connection guide: Claude Code, Claude Desktop, Cursor, Codex', 'ai-site-connector' ),
			$base . 'docs/CLAUDE_CONNECTION_GUIDE.md#chatgpt-and-claudeai-web-connectors' => __( 'ChatGPT and claude.ai web connectors (not supported yet)', 'ai-site-connector' ),
			$base . 'docs/SECURITY_MODEL.md'          => __( 'Security model', 'ai-site-connector' ),
			$base . 'docs/FEATURES.md'                => __( 'Features', 'ai-site-connector' ),
			'https://make.wordpress.org/core/2020/11/05/application-passwords-integration-guide/' => __( 'WordPress core: Application Passwords integration guide', 'ai-site-connector' ),
		);
		?>
		<div class="asc-card">
			<h2><?php esc_html_e( 'Quick start', 'ai-site-connector' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Pick your AI client. Every step happens on this page except the last one in the client.', 'ai-site-connector' ); ?></p>
			<?php foreach ( self::quick_starts() as $key => $guide ) : ?>
				<details class="asc-quick-start" id="<?php echo esc_attr( 'asc-quick-start-' . $key ); ?>">
					<summary><?php echo esc_html( $guide['label'] ); ?></summary>
					<ol>
						<?php foreach ( $guide['steps'] as $step ) : ?>
							<li><?php echo esc_html( $step ); ?></li>
						<?php endforeach; ?>
					</ol>
				</details>
			<?php endforeach; ?>
		</div>
		<div class="asc-card">
			<h2><?php esc_html_e( 'Documentation', 'ai-site-connector' ); ?></h2>
			<p class="description">
				<?php
				/* translators: %s: installed plugin version. */
				echo esc_html( sprintf( __( 'Links open the documentation for the installed version (%s) on GitHub, in English.', 'ai-site-connector' ), AI_SITE_CONNECTOR_VERSION ) );
				?>
			</p>
			<ul>
				<?php foreach ( $links as $href => $label ) : ?>
					<li><a href="<?php echo esc_url( $href ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $label ); ?></a></li>
				<?php endforeach; ?>
			</ul>
		</div>
		<?php
	}

	// === New tabs (v0.2.0) ====================================================

	/**
	 * Connection Test tab — verifies every link in the MCP chain and shows
	 * pass/fail badges plus a copyable Claude/Codex agent prompt.
	 */
	private static function render_connection_test() {
		$diag = AI_Site_Connector_Diagnostics::generate();
		$last = (string) get_option( AI_Site_Connector_REST_Controller::LAST_REQUEST_OPTION, '' );
		$tools = AI_Site_Connector_REST_Controller::tools_catalog();
		$user  = wp_get_current_user();
		$base  = trailingslashit( rest_url() ) . AI_SITE_CONNECTOR_REST_NAMESPACE;

		$checks = array(
			array(
				'label'   => __( 'HTTPS', 'ai-site-connector' ),
				'ok'      => (bool) $diag['wordpress']['https'],
				'ok_label'  => __( 'Enabled', 'ai-site-connector' ),
				'bad_label' => __( 'Plain HTTP — not recommended', 'ai-site-connector' ),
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
				'bad_label' => AI_Site_Connector_Plugin::app_passwords_blocker()
					? __( 'No — blocked by Wordfence (see Overview for the fix)', 'ai-site-connector' )
					: __( 'No (security plugin or filter disabled them)', 'ai-site-connector' ),
			),
			array(
				'label'   => __( 'MCP namespace registered', 'ai-site-connector' ),
				'ok'      => ! empty( $diag['rest_mcp']['registered_routes'] ),
				/* translators: %d: number of MCP REST routes currently registered. */
				'ok_label'  => sprintf( __( '%d route(s)', 'ai-site-connector' ), count( $diag['rest_mcp']['registered_routes'] ) ),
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
				'ok_label'  => $last,
				'bad_label' => __( 'None yet (no successful signed-in request to /ai-site-connector/v1/*)', 'ai-site-connector' ),
			),
		);
		?>
		<div class="asc-card">
			<h2><?php esc_html_e( 'Connection checks', 'ai-site-connector' ); ?></h2>
			<table class="asc-kv">
				<?php foreach ( $checks as $c ) : ?>
					<tr>
						<th><?php echo esc_html( $c['label'] ); ?></th>
						<td><?php echo wp_kses_post( self::status_badge( (bool) $c['ok'], $c['ok_label'], $c['bad_label'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</table>
			<p class="description">
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: username, 2: comma-separated role list, 3: REST namespace root URL */
						__( 'Signed in as %1$s (roles: %2$s). MCP base URL: %3$s', 'ai-site-connector' ),
						$user->user_login,
						implode( ', ', (array) $user->roles ),
						$base
					)
				);
				?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="asc-inline-form">
				<?php self::nonce_field( 'ai_site_connector_test_rest' ); ?>
				<input type="hidden" name="action" value="ai_site_connector_test_rest" />
				<input type="hidden" name="return_tab" value="connection" />
				<button type="submit" class="button button-secondary"><?php esc_html_e( 'Run REST self-test', 'ai-site-connector' ); ?></button>
			</form>
		</div>

		<div class="asc-card">
			<h2><?php esc_html_e( 'Live sign-in check', 'ai-site-connector' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Signs in over HTTP exactly as an AI tool does, using a temporary Application Password for the chosen user that is revoked immediately. It detects hosts, CDNs and security plugins that strip the Authorization header or block Basic auth, which the in-process REST self-test cannot see.', 'ai-site-connector' ); ?></p>
			<?php $live_users = AI_Site_Connector_User_Manager::list_candidate_users(); ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php self::nonce_field( 'ai_site_connector_live_signin_check' ); ?>
				<input type="hidden" name="action" value="ai_site_connector_live_signin_check" />
				<p>
					<label for="asc-live-user"><?php esc_html_e( 'Sign in as', 'ai-site-connector' ); ?></label>
					<select id="asc-live-user" name="ai_user_id" required>
						<option value=""><?php esc_html_e( '— Select a user —', 'ai-site-connector' ); ?></option>
						<?php foreach ( $live_users as $u ) : ?>
							<option value="<?php echo esc_attr( $u->ID ); ?>"><?php echo esc_html( sprintf( '%s (id=%d)', $u->user_login, $u->ID ) ); ?></option>
						<?php endforeach; ?>
					</select>
					<button type="submit" class="button button-secondary"><?php esc_html_e( 'Run live sign-in check', 'ai-site-connector' ); ?></button>
				</p>
			</form>
		</div>

		<div class="asc-card">
			<h2><?php esc_html_e( 'Available tools', 'ai-site-connector' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Allow / deny state is per the Permissions tab. WP capability checks still apply on top.', 'ai-site-connector' ); ?></p>
			<p class="description asc-admin-perspective">
				<strong><?php esc_html_e( 'This column shows what your own administrator account may run, not the AI user.', 'ai-site-connector' ); ?></strong>
				<?php esc_html_e( 'An AI credential can have a smaller role, route scopes, an IP allowlist or an expiry.', 'ai-site-connector' ); ?>
				<a href="<?php echo esc_url( self::tab_url( 'credentials' ) . '#asc-access-preview' ); ?>"><?php esc_html_e( 'Check an AI credential in Effective access preview', 'ai-site-connector' ); ?></a>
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
						<?php $allowed = AI_Site_Connector_REST_Controller::tool_permitted( $t ); ?>
						<tr>
							<td><strong><?php echo esc_html( $t['name'] ); ?></strong><br><span class="description"><?php echo esc_html( $t['description'] ); ?></span></td>
							<td><code><?php echo esc_html( $t['method'] ); ?></code></td>
							<td><code><?php echo esc_html( $base . $t['route'] ); ?></code></td>
							<td><code><?php echo esc_html( $t['permission'] ); ?></code></td>
							<td>
								<?php echo wp_kses_post( self::status_badge( (bool) $allowed, __( 'Allowed', 'ai-site-connector' ), __( 'Denied', 'ai-site-connector' ) ) ); ?>
								<br /><a href="<?php echo esc_url( self::tab_url( 'credentials', array( 'asc_op' => 'rest:' . $t['name'] ) ) . '#asc-access-preview' ); ?>"><?php esc_html_e( 'Check for an AI credential', 'ai-site-connector' ); ?></a>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>

		<div class="asc-card">
			<h2><?php esc_html_e( 'Copy-paste Claude/Codex prompt', 'ai-site-connector' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Generate an Application Password in the Credentials tab, then paste this prompt into your AI agent (replacing the password placeholder). No secret is included in this snippet.', 'ai-site-connector' ); ?></p>
			<pre class="asc-codeblock" data-copy>You can manage this WordPress site via its AI Site Connector REST API.

Base URL: <?php echo esc_html( $base ); ?>

Auth: HTTP Basic — header "Authorization: Basic base64(<?php echo esc_html( $user->user_login ); ?>:APPLICATION_PASSWORD)"

Available tools (gated by per-tool whitelist in wp-admin → Tools → AI Site Connector → Permissions):
<?php foreach ( $tools as $t ) :
echo '  - ' . esc_html( $t['name'] ) . '  (' . esc_html( $t['method'] ) . ' ' . esc_html( $t['route'] ) . ")\n";
endforeach; ?>

Probe the connection first by calling: GET <?php echo esc_html( $base ); ?>/tools

Do not commit the Application Password to git.</pre>
			<button type="button" class="button" data-asc-copy="prev"><?php esc_html_e( 'Copy prompt', 'ai-site-connector' ); ?></button><?php self::render_copy_status(); ?>
		</div>
		<?php
	}

	/**
	 * Permissions tab — checkbox grid for the tool whitelist and read-only toggle.
	 */
	private static function render_permissions() {
		$perms     = AI_Site_Connector_Permissions::get_all();
		$read_only = AI_Site_Connector_Permissions::is_read_only();
		?>
		<div class="asc-card">
			<h2><?php esc_html_e( 'Tool whitelist', 'ai-site-connector' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Each tool consults this list BEFORE executing. WP capability checks still apply on top — disabling a tool here cannot grant access, only deny it.', 'ai-site-connector' ); ?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php self::nonce_field( 'ai_site_connector_save_permissions' ); ?>
				<input type="hidden" name="action" value="ai_site_connector_save_permissions" />
				<p>
					<label>
						<input type="checkbox" name="ai_site_connector_read_only_mode" value="1" <?php checked( $read_only ); ?> />
						<strong><?php esc_html_e( 'Global read-only mode', 'ai-site-connector' ); ?></strong> —
						<?php esc_html_e( 'when on, every non-read tool is denied regardless of the per-tool settings below.', 'ai-site-connector' ); ?>
					</label>
				</p>
				<p>
					<label>
						<input type="checkbox" name="ai_site_connector_switches_cover_core" value="1" <?php checked( AI_Site_Connector_Permissions::switches_cover_core() ); ?> />
						<strong><?php esc_html_e( 'Apply the disable switch and read-only mode to AI credentials everywhere', 'ai-site-connector' ); ?></strong> —
						<?php esc_html_e( 'Application Passwords minted by this plugin, and those of AI Site Operator users, are also refused on WordPress core REST routes (such as POST /wp/v2/posts) and XML-RPC while the connector is disabled. In read-only mode they can only read there, and XML-RPC sign-in is refused.', 'ai-site-connector' ); ?>
					</label>
				</p>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Enabled', 'ai-site-connector' ); ?></th>
							<th><?php esc_html_e( 'Tool', 'ai-site-connector' ); ?></th>
							<th><?php esc_html_e( 'Category', 'ai-site-connector' ); ?></th>
							<th><?php esc_html_e( 'WP capability required', 'ai-site-connector' ); ?></th>
							<th><?php esc_html_e( 'Default', 'ai-site-connector' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $perms as $key => $row ) : ?>
							<tr>
								<td><input type="checkbox" id="asc-perm-<?php echo esc_attr( $key ); ?>" name="ai_site_connector_perms[<?php echo esc_attr( $key ); ?>]" value="1" aria-describedby="asc-perm-desc-<?php echo esc_attr( $key ); ?>" <?php checked( $row['enabled'] ); ?> <?php disabled( ! empty( $row['reserved'] ) ); ?> /></td>
								<td>
									<label for="asc-perm-<?php echo esc_attr( $key ); ?>"><strong><?php echo esc_html( $row['label'] ); ?></strong></label> <code><?php echo esc_html( $key ); ?></code>
									<?php if ( ! empty( $row['reserved'] ) ) : ?>
										<span class="asc-badge asc-na asc-perm-reserved"><?php esc_html_e( 'Reserved, not used yet', 'ai-site-connector' ); ?></span>
									<?php endif; ?>
									<br>
									<span class="description" id="asc-perm-desc-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $row['description'] ); ?></span>
								</td>
								<td><code><?php echo esc_html( $row['category'] ); ?></code></td>
								<td><code><?php echo esc_html( $row['wp_cap'] ); ?></code></td>
								<td><?php echo $row['default'] ? esc_html__( 'on', 'ai-site-connector' ) : esc_html__( 'off', 'ai-site-connector' ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Save permissions', 'ai-site-connector' ); ?></button></p>
			</form>
		</div>
		<?php
	}

	/** Diagnostics tab — renders the capability report + a cache purge button. */
	private static function render_diagnostics() {
		$report = AI_Site_Connector_Diagnostics::generate();
		?>
		<div class="asc-card">
			<h2><?php esc_html_e( 'Cache purge', 'ai-site-connector' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Flushes WP object cache plus every supported cache plugin that is active. Cloudflare runs only if both API token and zone are set in plugin options.', 'ai-site-connector' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php self::nonce_field( 'ai_site_connector_purge_cache' ); ?>
				<input type="hidden" name="action" value="ai_site_connector_purge_cache" />
				<p><button type="submit" class="button button-secondary"><?php esc_html_e( 'Purge all caches now', 'ai-site-connector' ); ?></button></p>
			</form>
		</div>

		<div class="asc-card">
			<h2><?php esc_html_e( 'Site capability report', 'ai-site-connector' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Same payload returned by GET /diagnostics/site-report. No secrets are included — safe to paste into a support thread.', 'ai-site-connector' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="asc-inline-form">
				<?php self::nonce_field( 'ai_site_connector_export_diagnostics' ); ?>
				<input type="hidden" name="action" value="ai_site_connector_export_diagnostics" />
				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Download diagnostic report (JSON)', 'ai-site-connector' ); ?></button></p>
			</form>
			<details>
				<summary><?php esc_html_e( 'Preview JSON', 'ai-site-connector' ); ?></summary>
				<pre class="asc-codeblock" data-copy><?php echo esc_html( (string) wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ); ?></pre>
				<button type="button" class="button" data-asc-copy="prev"><?php esc_html_e( 'Copy JSON', 'ai-site-connector' ); ?></button><?php self::render_copy_status(); ?>
			</details>
		</div>
		<?php
	}

	public static function handle_save_retention() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_save_retention', self::NONCE_FIELD );

		$old_days = (int) get_option( AI_Site_Connector_Audit_Log::RETENTION_OPTION, AI_Site_Connector_Audit_Log::DEFAULT_RETENTION );
		$new_days = isset( $_POST['retention_days'] ) ? (int) $_POST['retention_days'] : $old_days;
		$new_days = max( 1, min( 3650, $new_days ) );
		update_option( AI_Site_Connector_Audit_Log::RETENTION_OPTION, $new_days );

		AI_Site_Connector_Audit_Log::record(
			'audit_retention_updated',
			array(
				'message' => sprintf( 'Audit retention window updated from %d to %d days.', $old_days, $new_days ),
				'meta'    => array( 'old_days' => $old_days, 'new_days' => $new_days ),
			)
		);

		self::flash(
			sprintf(
				/* translators: %d: new retention days. */
				__( 'Audit retention saved: %d days.', 'ai-site-connector' ),
				$new_days
			),
			'success'
		);
		self::redirect_back( 'audit' );
	}

	public static function handle_export_diagnostics() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_export_diagnostics', self::NONCE_FIELD );

		$report = AI_Site_Connector_Diagnostics::generate();
		/**
		 * Filter the diagnostic report before download. Used by future
		 * features to redact extra secret keys; the report itself is built
		 * to not include passwords / tokens, but defensive filters can
		 * scrub additional values if needed.
		 *
		 * @param array $report
		 */
		$report = (array) apply_filters( 'ai_site_connector_diagnostic_report', $report );

		AI_Site_Connector_Audit_Log::record(
			'diagnostic_report_exported',
			array( 'message' => sprintf( 'Diagnostic report exported by user id %d.', get_current_user_id() ) )
		);

		$host     = wp_parse_url( home_url(), PHP_URL_HOST );
		$host     = $host ? preg_replace( '/[^A-Za-z0-9.\-]+/', '', $host ) : 'site';
		$filename = 'ai-site-connector-diagnostic-' . $host . '-' . gmdate( 'Ymd-His' ) . '.json';

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=' . $filename );
		echo wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		exit;
	}

	/** Export tab — authenticated JSON downloads. */
	private static function render_export() {
		?>
		<div class="asc-card">
			<h2><?php esc_html_e( 'Repo-sync exports', 'ai-site-connector' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Download a JSON snapshot directly to your computer. The same data is available via authenticated REST routes under /export/*.', 'ai-site-connector' ); ?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php self::nonce_field( 'ai_site_connector_export_write' ); ?>
				<input type="hidden" name="action" value="ai_site_connector_export_write" />
				<p>
					<label>
						<input type="radio" name="export_kind" value="media-manifest" checked />
						<?php esc_html_e( 'Media manifest (attachments + alt/caption/sha256)', 'ai-site-connector' ); ?>
					</label><br>
					<label>
						<input type="radio" name="export_kind" value="recent-changes" />
						<?php esc_html_e( 'Recent changes (posts + pages, last 50)', 'ai-site-connector' ); ?>
					</label><br>
					<label>
						<input type="radio" name="export_kind" value="site-manifest" />
						<?php esc_html_e( 'Site manifest (counts + recent + detected plugins)', 'ai-site-connector' ); ?>
					</label>
				</p>
				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Download export', 'ai-site-connector' ); ?></button></p>
			</form>
		</div>

		<div class="asc-card">
			<h2><?php esc_html_e( 'REST routes for AI agents', 'ai-site-connector' ); ?></h2>
			<?php $base = trailingslashit( rest_url() ) . AI_SITE_CONNECTOR_REST_NAMESPACE; ?>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Method', 'ai-site-connector' ); ?></th><th><?php esc_html_e( 'URL', 'ai-site-connector' ); ?></th></tr></thead>
				<tbody>
					<tr><td><code>GET</code></td><td><code><?php echo esc_html( $base . '/export/media-manifest' ); ?></code></td></tr>
					<tr><td><code>GET</code></td><td><code><?php echo esc_html( $base . '/export/recent-changes' ); ?></code></td></tr>
					<tr><td><code>GET</code></td><td><code><?php echo esc_html( $base . '/export/page/{id}' ); ?></code></td></tr>
					<tr><td><code>GET</code></td><td><code><?php echo esc_html( $base . '/export/site-manifest' ); ?></code></td></tr>
				</tbody>
			</table>
		</div>
		<?php
	}

	/** Helper to render the cache report stored on a flash $extra. */
	private static function render_cache_report( $report ) {
		?>
		<div class="asc-pack">
			<h4><?php esc_html_e( 'Cache purge report', 'ai-site-connector' ); ?></h4>
			<table class="asc-kv">
				<tr><th><?php esc_html_e( 'Purged', 'ai-site-connector' ); ?></th><td><code><?php echo esc_html( implode( ', ', (array) $report['purged'] ) ); ?></code></td></tr>
				<tr><th><?php esc_html_e( 'Skipped', 'ai-site-connector' ); ?></th><td><code><?php echo esc_html( implode( ', ', (array) $report['skipped'] ) ); ?></code></td></tr>
				<?php if ( ! empty( $report['warnings'] ) ) : ?>
					<tr><th><?php esc_html_e( 'Warnings', 'ai-site-connector' ); ?></th><td><pre class="asc-codeblock"><?php echo esc_html( implode( "\n", (array) $report['warnings'] ) ); ?></pre></td></tr>
				<?php endif; ?>
			</table>
		</div>
		<?php
	}

	public static function handle_export_write() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_export_write', self::NONCE_FIELD );

		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_EXPORT_MANIFEST );
		if ( is_wp_error( $check ) ) {
			self::flash( $check->get_error_message(), 'error' );
			self::redirect_back( 'export' );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$kind = isset( $_POST['export_kind'] ) ? sanitize_key( wp_unslash( $_POST['export_kind'] ) ) : '';
		switch ( $kind ) {
			case 'media-manifest':
				// Every page, not just the first 1000 attachments (QAL-04).
				$data = AI_Site_Connector_Export::media_manifest_all();
				break;
			case 'recent-changes':
				$data = AI_Site_Connector_Export::recent_changes();
				break;
			case 'site-manifest':
				$data = AI_Site_Connector_Export::site_manifest();
				break;
			default:
				self::flash( __( 'Unknown export kind.', 'ai-site-connector' ), 'error' );
				self::redirect_back( 'export' );
				return;
		}

		// prepare_download() passes a generation WP_Error straight through.
		$res = AI_Site_Connector_Export::prepare_download( $kind, $data );
		if ( is_wp_error( $res ) ) {
			self::flash( $res->get_error_message(), 'error' );
			self::redirect_back( 'export' );
			return;
		}
		// A media manifest that stopped at the item or time limit (QAL-04): the
		// JSON body carries complete / truncated_reason / next_after_id, and a
		// response header repeats the resume hint, since a download cannot flash.
		$partial = is_array( $data ) && isset( $data['complete'] ) && ! $data['complete'];
		AI_Site_Connector_Audit_Log::record(
			'export_downloaded',
			array(
				'tool'   => AI_Site_Connector_Permissions::TOOL_EXPORT_MANIFEST,
				'status' => AI_Site_Connector_Audit_Log::STATUS_SUCCESS,
				'meta'   => array(
					'kind'     => $kind,
					'bytes'    => $res['bytes'],
					'complete' => ! $partial,
				),
			)
		);
		nocache_headers();
		header( 'Cache-Control: private, no-store, max-age=0' );
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $res['filename'] . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		if ( $partial ) {
			header( 'X-ASC-Export-Partial: ' . str_replace( array( "\r", "\n" ), ' ', self::partial_export_message( $data, (int) $res['bytes'] ) ) );
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON attachment, encoded by the shared export service.
		echo $res['body'];
		exit;
	}

	/**
	 * Flash text for a media manifest that stopped before the end of the
	 * library (QAL-04).
	 *
	 * @param array $data  media_manifest_all() result.
	 * @param int   $bytes Bytes written.
	 * @return string
	 */
	public static function partial_export_message( array $data, $bytes ) {
		return sprintf(
			/* translators: 1: items exported, 2: total attachments, 3: bytes exported, 4: attachment ID to resume after. */
			__( 'Partial export: %1$d of %2$d media items (%3$d bytes) before the time or size limit. Fetch the rest with GET /export/media-manifest?after_id=%4$d.', 'ai-site-connector' ),
			(int) $data['count'],
			(int) $data['total'],
			(int) $bytes,
			(int) $data['next_after_id']
		);
	}

	public static function handle_export_audit_csv() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_export_audit_csv', self::NONCE_FIELD );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$filters = array(
			'action' => isset( $_POST['filter_action'] ) ? sanitize_key( wp_unslash( $_POST['filter_action'] ) ) : '',
			'tool'   => isset( $_POST['filter_tool'] ) ? sanitize_key( wp_unslash( $_POST['filter_tool'] ) ) : '',
			'status' => isset( $_POST['filter_status'] ) ? sanitize_key( wp_unslash( $_POST['filter_status'] ) ) : '',
			'since'  => isset( $_POST['filter_since'] ) ? sanitize_text_field( wp_unslash( $_POST['filter_since'] ) ) : '',
			'until'  => isset( $_POST['filter_until'] ) ? sanitize_text_field( wp_unslash( $_POST['filter_until'] ) ) : '',
			'search' => isset( $_POST['filter_search'] ) ? sanitize_text_field( wp_unslash( $_POST['filter_search'] ) ) : '',
		);
		$csv = AI_Site_Connector_Audit_Log::export_csv( self::audit_query_filters( $filters ) );
		$filename = 'ai-site-connector-audit-' . gmdate( 'Ymd-His' ) . '.csv';

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=' . $filename );
		echo $csv; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- raw CSV stream.
		exit;
	}
}
