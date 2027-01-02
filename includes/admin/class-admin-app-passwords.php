<?php
/**
 * Credentials tab: generate, rotate and revoke Application Passwords,
 * scope presets and restriction parsing, the connection pack, and the
 * effective access preview.
 *
 * Tab renderer of AI_Site_Connector_Admin_Page (QAL-11). The facade keeps
 * a delegating wrapper for every public method; shared helpers (nonce
 * fields, flash notices, tab URLs, the connection pack notice) stay on
 * the facade.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Admin_App_Passwords {

	public static function handle_generate_password() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_generate_password', AI_Site_Connector_Admin_Page::NONCE_FIELD );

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
		$sites_raw   = isset( $_POST['ai_site_allowlist'] ) ? (string) wp_unslash( $_POST['ai_site_allowlist'] ) : '';
		// phpcs:enable
		$scopes_parsed  = self::parse_scopes_input( is_array( $scopes_raw ) ? $scopes_raw : array() );
		$ip_parsed      = self::parse_ip_allowlist_input( $ip_raw );
		$expires_parsed = self::parse_expires_input( $expires_raw );
		$sites_parsed   = self::parse_site_allowlist_input( $sites_raw );

		// R5UX-11: what the form gets back if this submission is refused.
		// Nothing here is a secret; the password is minted only on success.
		$input = array(
			'user_id'        => $user_id,
			'app_name'       => $app_name,
			'expires_at'     => sanitize_text_field( $expires_raw ),
			'ip_allowlist'   => sanitize_textarea_field( $ip_raw ),
			'site_allowlist' => sanitize_text_field( $sites_raw ),
			'scopes'         => self::checked_scope_values( $scopes_raw ),
		);
		// R61UX-03: "Search users" sends this form too; it never mints.
		if ( isset( $_POST[ self::USER_SEARCH_BUTTON ] ) ) {
			self::search_from_generate_form( $input );
		}
		foreach ( array( $scopes_parsed, $ip_parsed, $expires_parsed, $sites_parsed ) as $parsed ) {
			if ( is_wp_error( $parsed ) ) {
				self::refuse( $parsed, $input );
			}
		}

		$authorized = AI_Site_Connector_Application_Passwords::authorize_target( $user_id );
		if ( is_wp_error( $authorized ) ) {
			self::refuse( $authorized, $input );
		}

		// R23SEC-01: a site admin who manages the operator user only on this
		// site may mint a password for this site only.
		$sites_parsed = AI_Site_Connector_Application_Passwords::locked_site_allowlist( $user_id, (array) $sites_parsed );
		if ( is_wp_error( $sites_parsed ) ) {
			self::refuse( $sites_parsed, $input );
		}
		// R24QA-02, R25QA-01: the lock and every other limit are stored in
		// the extras, so without them the password would be unrestricted.
		// Refuse before minting.
		$site_lock = AI_Site_Connector_Application_Passwords::required_site_lock( $user_id );
		$limited   = null !== $site_lock || ! empty( $scopes_parsed ) || ! empty( $ip_parsed ) || null !== $expires_parsed || ! empty( $sites_parsed );
		if ( $limited && ! class_exists( 'AI_Site_Connector_App_Password_Meta' ) ) {
			// R41UX-02: its own code, so this refusal does not mark the User
			// field the way a per-user app_passwords_unavailable does.
			self::refuse( new WP_Error( 'limits_save_failed', __( 'The limits of this Application Password (scopes, IP allowlist, sites or expiry) cannot be saved, so it was not created.', 'ai-site-connector' ) ), $input );
		}

		// R57UX-06: one form mints one password, however often it is sent.
		self::claim_generate_form( $input );

		// R20UX-02: an untouched default name, with or without a counter,
		// gets a free counter when the chosen user already has it.
		$app_name = AI_Site_Connector_Application_Passwords::default_name_for( $user_id, $app_name );

		$res = AI_Site_Connector_Application_Passwords::create_for_user( $user_id, $app_name );
		if ( is_wp_error( $res ) ) {
			self::refuse( $res, $input );
		}

		// Persist extras now that we have the new UUID.
		$extras = array();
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
			if ( ! empty( $sites_parsed ) ) {
				$extras['blog_ids'] = $sites_parsed;
			}
			if ( count( $extras ) > 1 ) { // more than just created_by
				AI_Site_Connector_App_Password_Meta::set_extras( $user_id, $res['uuid'], $extras );
			}
		}
		// R24QA-02, R25QA-01: a lock, scope, IP allowlist or expiry that did
		// not save revokes the new password.
		$locked = AI_Site_Connector_Application_Passwords::ensure_extras_saved( $user_id, $res['uuid'], $extras, $site_lock );
		if ( is_wp_error( $locked ) ) {
			self::refuse( $locked, $input );
		}

		$extras = self::connection_pack_extras( $user_id, $res );
		AI_Site_Connector_Admin_Page::flash_public(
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

		self::$generate_claim = ''; // Minted: the form token stays used.
		self::release_generate_lock();
		AI_Site_Connector_Admin_Page::redirect_back_public( 'credentials' );
	}

	/** Form_State key of the Generate form. */
	const FORM_KEY = 'generate';

	/** Hidden field holding the one-time token of a rendered Generate form (R57UX-06). */
	const FORM_TOKEN_FIELD = 'ai_form_token';

	/** Transient prefix of a used Generate form token; the user id and a hash follow. */
	const FORM_TOKEN_PREFIX = 'ai_site_connector_gen_used_';

	/** Seconds a repeat submission waits for the first one (its pre-flight takes up to 10). */
	const GENERATE_LOCK_WAIT = 20;

	/** Seconds a rotated password's claim is kept; its notice lives for one minute. */
	const ROTATE_CLAIM_TTL = HOUR_IN_SECONDS;

	/** @var string Name of the Generate lock this request holds, or ''. */
	private static $generate_lock = '';

	/** @var string Transient key of the form token or rotation this request claimed, or ''. */
	private static $generate_claim = '';

	/** Id of the HTTPS blocker that explains a disabled Generate button (R24UX-04). */
	const HTTPS_BLOCKER_ID = 'asc-https-blocker';

	/** Id of the wrapper of the Application Passwords blocker above Generate (R24UX-04). */
	const APP_PASSWORDS_BLOCKER_ID = 'asc-generate-app-passwords-blocker';

	/** Id prefix of each managed user's heading, which names their table (R24UX-05). */
	const USER_HEADING_PREFIX = 'asc-credentials-user-';

	/** Id of the note that explains disabled Rotate buttons (R16UX-03). */
	const ROTATE_BLOCKED_NOTE_ID = 'asc-rotate-blocked';

	/** Id prefix of the note beside an expired password's disabled Rotate button (R19UX-01). */
	const ROTATE_EXPIRED_NOTE_PREFIX = 'asc-rotate-expired-';

	/** Id prefix of the note above a user whose passwords cannot be rotated (R20-01). */
	const ROTATE_USER_BLOCKED_NOTE_PREFIX = 'asc-rotate-user-blocked-';

	/** GET parameter of the "Find another user" search (R17UX-01). */
	const USER_SEARCH_PARAM = 'ai_user_search';

	/** Name of the "Search users" button that sends the Generate form (R61UX-03). */
	const USER_SEARCH_BUTTON = 'ai_find_user';

	/** Hidden field holding the search term the Generate form was rendered with (R61UX-03). */
	const USER_SEARCH_PREVIOUS = 'ai_user_search_previous';

	/** Id of the Generate form, which the user search above it belongs to (R61UX-03). */
	const GENERATE_FORM_ID = 'asc-generate-form';

	/**
	 * "Find another user" on the Credentials tab (R61UX-03): keep what the
	 * Generate form holds, unvalidated, and go back to the tab with the
	 * search term. Nothing is minted. The search used to be a form of its
	 * own, so it dropped the expiry, IP allowlist, sites and scopes.
	 *
	 * @param array<string, mixed> $input Sanitized, non-secret form input.
	 */
	private static function search_from_generate_form( array $input ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- handle_generate_password() verified the nonce.
		$search   = isset( $_POST[ self::USER_SEARCH_PARAM ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ self::USER_SEARCH_PARAM ] ) ) ) : '';
		$previous = isset( $_POST[ self::USER_SEARCH_PREVIOUS ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ self::USER_SEARCH_PREVIOUS ] ) ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( $search === $previous ) {
			// Enter in any field presses the form's first button, this one.
			AI_Site_Connector_Admin_Page::flash_public( __( 'No Application Password was created: this only searched for users, with the same search as before. Your entries are kept. To create the password, use the Generate Connection Pack button.', 'ai-site-connector' ), 'info' );
		} else {
			// R29UX-01: the only manageable match of a new search is
			// preselected, over the user the form had selected.
			$result = self::user_search_result( $search );
			if ( $result['hit'] ) {
				$input['user_id']  = $result['hit'];
				$input['app_name'] = AI_Site_Connector_Application_Passwords::default_name_for( $result['hit'], $input['app_name'] );
			}
		}
		AI_Site_Connector_Admin_Form_State::remember( self::FORM_KEY, $input );
		$extra = array();
		if ( $input['user_id'] > 0 ) {
			$extra['ai_user'] = (int) $input['user_id'];
		}
		if ( '' !== $search ) {
			$extra[ self::USER_SEARCH_PARAM ] = $search;
		}
		AI_Site_Connector_Admin_Page::redirect_back_public( 'credentials', $extra );
	}

	/**
	 * Refuse a Generate submission: flash the error, keep the input for
	 * the next render (R5UX-11) and go back to the Credentials tab.
	 *
	 * @param WP_Error             $error Why the submission was refused.
	 * @param array<string, mixed> $input Sanitized, non-secret form input.
	 */
	private static function refuse( WP_Error $error, array $input ) {
		// R57UX-06: no usable password came out of this form, so it may be sent again.
		self::drop_claim();
		// R19UX-02: the error code and text let the form mark the field
		// that was rejected, not only flash the message at the top.
		$input['error']         = sanitize_key( (string) $error->get_error_code() );
		$input['error_message'] = sanitize_text_field( $error->get_error_message() );
		AI_Site_Connector_Admin_Form_State::remember( self::FORM_KEY, $input );
		AI_Site_Connector_Admin_Page::flash_public( $error->get_error_message(), 'error' );
		self::release_generate_lock();
		AI_Site_Connector_Admin_Page::redirect_back_public( 'credentials' );
	}

	/**
	 * Let each rendered Generate form mint only one password (R57UX-06).
	 *
	 * A second click while the first request runs its pre-flight check used
	 * to mint another password and overwrite the notice holding the first
	 * secret. Submissions of one admin run one at a time; a repeat of a form
	 * that already minted goes back to the tab and keeps the notice the
	 * first submission left, or says why nothing was created when that
	 * notice was already shown. Returns only when this request may mint.
	 *
	 * A form without a token (rendered before an update) is serialized but
	 * not recognised as a repeat.
	 *
	 * @param array<string, mixed> $input Sanitized, non-secret form input.
	 */
	private static function claim_generate_form( array $input ) {
		$locked = self::take_generate_lock();
		// Read only after the wait, so the first submission's writes are seen.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle_generate_password() verified the nonce.
		$token  = isset( $_POST[ self::FORM_TOKEN_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::FORM_TOKEN_FIELD ] ) ) : '';
		$key    = '' === $token ? '' : self::FORM_TOKEN_PREFIX . get_current_user_id() . '_' . md5( $token );
		$repeat = '' !== $key && get_transient( $key );
		if ( $repeat ) {
			self::return_to_unread_notice();
		}
		if ( ! $locked ) {
			self::refuse( new WP_Error( 'generate_in_progress', __( 'Another Application Password is still being generated, so this request created nothing. Wait a few seconds, then reload this page to see the result.', 'ai-site-connector' ) ), $input );
		}
		if ( $repeat ) {
			self::refuse( new WP_Error( 'generate_repeated', __( 'This form was already submitted, so no second Application Password was created. The first one is listed under Existing Application Passwords; if you did not copy it, rotate or revoke it there.', 'ai-site-connector' ) ), $input );
		}
		// R59UX-01: another form's or a rotation's new password was not shown yet.
		if ( AI_Site_Connector_Admin_Page::keep_secret_flash() ) {
			self::refuse( new WP_Error( 'generate_unread_password', __( 'No new Application Password was created by your last request, because the previous one had not been shown yet. Copy the password shown on this page first, then generate again.', 'ai-site-connector' ) ), $input );
		}
		if ( '' !== $key ) {
			// As long as the form's nonce can be valid.
			set_transient( $key, 1, DAY_IN_SECONDS );
			self::$generate_claim = $key;
		}
	}

	/**
	 * Let one password be rotated only once (R58UX-01), like
	 * claim_generate_form(). rotate() deletes the old password before the
	 * pre-flight check, so a second request used to answer "does not exist"
	 * and hide the notice with the new secret. The UUID being rotated is
	 * the one-time token: it is gone afterwards, so the row form and the
	 * script-free confirmation page are both covered without a new field.
	 * Returns only when this request may rotate.
	 *
	 * @param int    $user_id Owner of the password.
	 * @param string $uuid    UUID to rotate.
	 */
	private static function claim_rotation( $user_id, $uuid ) {
		$locked = self::take_generate_lock();
		// This request read the user's passwords before the wait: read them again.
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( (int) $user_id, 'user_meta' );
		}
		$key    = self::FORM_TOKEN_PREFIX . get_current_user_id() . '_' . md5( 'rotate|' . (int) $user_id . '|' . $uuid );
		$repeat = (bool) get_transient( $key );
		if ( $repeat && '' !== self::$generate_lock && is_array( WP_Application_Passwords::get_user_application_password( (int) $user_id, $uuid ) ) ) {
			// Nothing else is running and the old password is still there: the
			// request that claimed it died before rotating.
			$repeat = false;
		}
		if ( $repeat ) {
			self::return_to_unread_notice();
		}
		if ( ! $locked ) {
			self::refuse_rotation( __( 'Another Application Password is still being generated or rotated, so this request changed nothing. Wait a few seconds, then reload this page to see the result.', 'ai-site-connector' ) );
		}
		if ( $repeat ) {
			self::refuse_rotation( __( 'This Application Password was already rotated, so it was not rotated again. The new one is listed under Existing Application Passwords; if you did not copy it, rotate or revoke it there.', 'ai-site-connector' ) );
		}
		// R59UX-01: the new secret of another password was not shown yet.
		if ( AI_Site_Connector_Admin_Page::keep_secret_flash() ) {
			self::refuse_rotation( __( 'Your last request did not rotate its Application Password, because another new password had not been shown yet. The old password still works. Copy the password shown on this page first, then rotate again.', 'ai-site-connector' ) );
		}
		set_transient( $key, 1, self::ROTATE_CLAIM_TTL );
		self::$generate_claim = $key;
	}

	/**
	 * End a rotation that did not happen: flash why, free its claim and
	 * lock, and go back to the Credentials tab.
	 *
	 * @param string $message Error text.
	 */
	private static function refuse_rotation( $message ) {
		self::drop_claim();
		AI_Site_Connector_Admin_Page::flash_public( $message, 'error' );
		self::release_generate_lock();
		AI_Site_Connector_Admin_Page::redirect_back_public( 'credentials' );
	}

	/**
	 * On a repeat submission, go back to the notice the first one left when
	 * it is still unread; otherwise return.
	 */
	private static function return_to_unread_notice() {
		if ( ! AI_Site_Connector_Admin_Page::keep_secret_flash() ) {
			return;
		}
		self::release_generate_lock();
		AI_Site_Connector_Admin_Page::redirect_back_public( 'credentials' );
	}

	/** Free the form token or rotation this request claimed, if any. */
	private static function drop_claim() {
		if ( '' !== self::$generate_claim ) {
			delete_transient( self::$generate_claim );
			self::$generate_claim = '';
		}
	}

	/**
	 * Take the current admin's Generate lock (Rotate uses it too), waiting
	 * for a running submission. The lock ends with the database connection, so a request
	 * that dies cannot keep it.
	 *
	 * @return bool False only when another submission still holds it. True
	 *              also where the database has no named locks (NULL, or the
	 *              dummy value of the SQLite integration).
	 */
	private static function take_generate_lock() {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return true;
		}
		// Named locks are server-wide: scope the name to this database and table prefix (max 64 chars).
		$name = 'asc_generate_' . md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . $wpdb->prefix . '|' . get_current_user_id() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory lock, not data.
		$got = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, self::GENERATE_LOCK_WAIT ) );
		if ( '1' === $got ) {
			self::$generate_lock = $name;
		}
		return '0' !== $got;
	}

	/** Release the Generate lock, if this request holds it. */
	private static function release_generate_lock() {
		global $wpdb;
		if ( '' === self::$generate_lock ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory lock, not data.
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::$generate_lock ) );
		self::$generate_lock = '';
	}

	/**
	 * Checkbox values of the scope tree, sanitized, for re-checking the
	 * same boxes after a refused submission.
	 *
	 * @param mixed $raw Unsanitized ai_scopes input.
	 * @return string[]
	 */
	private static function checked_scope_values( $raw ) {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $item ) {
			if ( is_scalar( $item ) ) {
				$out[] = sanitize_text_field( (string) $item );
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Take the input a refused Generate submission left behind, shaped
	 * for the form (R5UX-11).
	 *
	 * error holds the refusal's error code and error_message its text
	 * (both '' when unknown), so the form can mark the field it belongs
	 * to (R19UX-02).
	 *
	 * @return array{user_id: int, app_name: string, expires_at: string, ip_allowlist: string, site_allowlist: string, scopes: string[], error: string, error_message: string}|null Null when there is none.
	 */
	public static function take_generate_input() {
		$state = AI_Site_Connector_Admin_Form_State::take( self::FORM_KEY );
		if ( ! $state ) {
			return null;
		}
		return array(
			'user_id'        => isset( $state['user_id'] ) ? absint( $state['user_id'] ) : 0,
			'app_name'       => isset( $state['app_name'] ) ? (string) $state['app_name'] : '',
			'expires_at'     => isset( $state['expires_at'] ) ? (string) $state['expires_at'] : '',
			'ip_allowlist'   => isset( $state['ip_allowlist'] ) ? (string) $state['ip_allowlist'] : '',
			'site_allowlist' => isset( $state['site_allowlist'] ) ? (string) $state['site_allowlist'] : '',
			'scopes'         => self::checked_scope_values( isset( $state['scopes'] ) ? $state['scopes'] : array() ),
			'error'          => isset( $state['error'] ) && is_scalar( $state['error'] ) ? (string) $state['error'] : '',
			'error_message'  => isset( $state['error_message'] ) && is_scalar( $state['error_message'] ) ? (string) $state['error_message'] : '',
		);
	}

	/**
	 * Generate form field a refusal belongs to (R19UX-02).
	 *
	 * @param string $error_code Error code kept from the refused submission.
	 * @return string user_id, app_name, expires_at, ip_allowlist, site_allowlist, scopes, or '' when the error is not about one field.
	 */
	public static function generate_error_field( $error_code ) {
		switch ( (string) $error_code ) {
			// R20QA-03, R20UX-02: user and name refusals, core's duplicate name included.
			// R41UX-02: create_for_user() refuses a user whose Application
			// Passwords are off (a Solid Security user group or a core
			// filter). The Generate button is disabled when they are off
			// site-wide, so this code here is about the chosen user.
			case 'rest_forbidden_target_user':
			case 'invalid_user':
			case 'app_passwords_unavailable':
				return 'user_id';
			case 'invalid_name':
			case 'application_password_duplicate_name':
				return 'app_name';
			case 'invalid_expires':
				return 'expires_at';
			case 'invalid_ip_allowlist':
				return 'ip_allowlist';
			case 'invalid_site_allowlist':
				return 'site_allowlist';
			case 'asc_unknown_scope_preset':
			case 'invalid_scopes':
				return 'scopes';
		}
		return '';
	}

	/**
	 * Error text to show on one Generate form field after a refused
	 * submission (R19UX-02).
	 *
	 * @param array<string, mixed>|null $kept  take_generate_input() result.
	 * @param string                    $field Field key, as generate_error_field() returns.
	 * @return string Error text, or '' when the refusal was not about that field.
	 */
	public static function generate_field_error( $kept, $field ) {
		if ( ! is_array( $kept ) || empty( $kept['error'] ) || self::generate_error_field( (string) $kept['error'] ) !== $field ) {
			return '';
		}
		return isset( $kept['error_message'] ) ? (string) $kept['error_message'] : '';
	}

	/**
	 * Print a field error at the start of its description (R19UX-02), so
	 * a screen reader reads it first through aria-describedby.
	 *
	 * @param string $error Error text from generate_field_error().
	 */
	private static function render_field_error( $error ) {
		if ( '' !== $error ) {
			echo '<strong class="asc-field-error">' . esc_html( $error ) . '</strong> ';
		}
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
				'id'     => AI_Site_Connector_Admin_Page::MCP_PRESET_ID,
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
	 * Route scopes each release added to the "MCP (all tools)" preset
	 * (R4-06), keyed by the release that added them, oldest first. The
	 * preset expands to explicit scopes when a password is saved, so a
	 * password saved before a release lacks that release's routes.
	 *
	 * A release that adds MCP tools or routes appends an entry here, with
	 * the scopes it added to MCP_Server::dispatched_scopes(). "{ns}" is the
	 * plugin REST namespace.
	 *
	 * @return array<string, string[]> Release => "METHOD /route" keys.
	 */
	public static function mcp_preset_additions() {
		return array(
			'0.17.0' => array(
				'GET /{ns}/content/blocks/*',
				'GET /{ns}/network/sites',
				'GET /{ns}/network/sites/*',
				'POST /{ns}/content/batch-update',
				'POST /{ns}/content/block-edit',
				'GET /wp/v2/block-patterns/patterns',
				'GET /wp/v2/comments',
				'GET /wp/v2/menus',
				'GET /wp/v2/users',
			),
		);
	}

	/**
	 * Route scopes each release removed from the "MCP (all tools)" preset,
	 * keyed like mcp_preset_additions(). A password saved before such a
	 * release still holds them, so the older expansion is rebuilt with
	 * them added back; refreshing that password drops them.
	 *
	 * 0.17.1 (R5SEC-01): write scopes on post types the guarded tools may
	 * not change (templates, global styles, fonts, navigation, reusable
	 * blocks, attachments), as this site registers them now. A password
	 * saved then holds each route cut the 0.64.0 way (at "<" only), so on
	 * a site with wp_font_face that includes
	 * "POST /wp/v2/font-families/(?P/*" (R53UX-01).
	 *
	 * 0.65.0 (R52UX-01): regex-fragment scopes such as
	 * "GET /wp/v2/font-families/(?P/*", which the preset stored while it
	 * cut routes only at "<".
	 *
	 * @return array<string, string[]> Release => "METHOD /route" keys.
	 */
	public static function mcp_preset_removals() {
		$mcp = class_exists( 'AI_Site_Connector_MCP_Server' );
		return array(
			'0.17.1' => $mcp ? AI_Site_Connector_MCP_Server::withheld_write_scopes( true ) : array(),
			'0.65.0' => $mcp ? AI_Site_Connector_MCP_Server::legacy_fragment_scopes() : array(),
		);
	}

	/**
	 * mcp_preset_additions() and mcp_preset_removals() together. Building
	 * the removals rebuilds the MCP tool catalog several times and does
	 * not depend on the password, so callers that check many passwords
	 * build this once and pass it to stale_mcp_preset_release()
	 * (R53QA-01).
	 *
	 * @return array{added: array<string, string[]>, removed: array<string, string[]>}
	 */
	public static function mcp_preset_changes() {
		return array(
			'added'   => self::mcp_preset_additions(),
			'removed' => self::mcp_preset_removals(),
		);
	}

	/**
	 * "METHOD /route" keys of a scope list, unique and sorted.
	 *
	 * @param array $scopes Scope entries.
	 * @return string[]
	 */
	private static function scope_keys( array $scopes ) {
		$keys = array();
		foreach ( $scopes as $scope ) {
			if ( ! is_array( $scope ) || empty( $scope['route'] ) ) {
				continue;
			}
			$method = isset( $scope['method'] ) ? strtoupper( (string) $scope['method'] ) : '*';
			$keys[ $method . ' /' . ltrim( (string) $scope['route'], '/' ) ] = true;
		}
		$keys = array_keys( $keys );
		sort( $keys );
		return $keys;
	}

	/**
	 * Whether stored scopes are an older expansion of the "MCP (all tools)"
	 * preset (R4-06), and which. Only an exact match counts: a password
	 * whose scopes were edited by hand (a scope added or removed) or that
	 * combined the preset with other scopes never matches, so refreshing
	 * it would never widen access its owner chose.
	 *
	 * The older expansion is today's expansion minus the scopes added by
	 * every later release, so the post type and extension tool routes on
	 * this site are compared as they are now.
	 *
	 * @param array      $stored  Stored scopes of one password.
	 * @param array|null $current Current preset scopes; null reads them.
	 * @param array|null $changes mcp_preset_changes(); null builds them.
	 * @return string|null The release whose routes the password lacks (the
	 *                     oldest missing one), or null when the scopes are
	 *                     current, empty or not a preset expansion.
	 */
	public static function stale_mcp_preset_release( array $stored, $current = null, $changes = null ) {
		if ( null === $current ) {
			$current = self::preset_scopes( AI_Site_Connector_Admin_Page::MCP_PRESET_ID );
		}
		if ( empty( $stored ) || empty( $current ) ) {
			return null;
		}
		$stored_keys = self::scope_keys( $stored );
		$expansion   = self::scope_keys( $current );
		if ( $stored_keys === $expansion ) {
			return null;
		}
		if ( ! is_array( $changes ) ) {
			$changes = self::mcp_preset_changes();
		}
		$ns       = trim( AI_SITE_CONNECTOR_REST_NAMESPACE, '/' );
		$added    = $changes['added'];
		$removed  = $changes['removed'];
		$releases = array_unique( array_merge( array_keys( $added ), array_keys( $removed ) ) );
		usort( $releases, 'version_compare' );
		$later_added   = array();
		$later_removed = array();
		$result        = null;
		// Walk newest first, undoing each release's changes in turn: drop
		// the scopes it added, restore the scopes it removed.
		foreach ( array_reverse( $releases ) as $release ) {
			foreach ( isset( $added[ $release ] ) ? $added[ $release ] : array() as $key ) {
				$later_added[ str_replace( '{ns}', $ns, $key ) ] = true;
			}
			foreach ( isset( $removed[ $release ] ) ? $removed[ $release ] : array() as $key ) {
				$later_removed[ str_replace( '{ns}', $ns, $key ) ] = true;
			}
			$older = array_unique( array_merge( array_diff( $expansion, array_keys( $later_added ) ), array_keys( $later_removed ) ) );
			sort( $older );
			if ( $older === $expansion ) {
				continue; // This site's expansion has none of the release's changes.
			}
			if ( $older === $stored_keys ) {
				$result = (string) $release;
				break;
			}
		}
		return $result;
	}

	/**
	 * Application Passwords whose stored scopes are an older expansion of
	 * the "MCP (all tools)" preset (R4-06).
	 *
	 * routes_added and routes_removed list the "METHOD /route" keys a
	 * refresh would add and drop (R24UX-01); missing and removed count them.
	 *
	 * @return array<int, array{user_id:int, uuid:string, release:string, missing:int, removed:int, routes_added:string[], routes_removed:string[]}>
	 */
	public static function stale_mcp_preset_passwords() {
		$out = array();
		if ( ! class_exists( 'AI_Site_Connector_App_Password_Meta' ) ) {
			return $out;
		}
		$current = self::preset_scopes( AI_Site_Connector_Admin_Page::MCP_PRESET_ID );
		if ( empty( $current ) ) {
			return $out;
		}
		$expansion = self::scope_keys( $current );
		$changes   = null; // Built once, for the first password that needs it (R53QA-01).
		foreach ( array_unique( AI_Site_Connector_App_Password_Meta::all_users_with_extras() ) as $user_id ) {
			$all = get_user_meta( (int) $user_id, AI_Site_Connector_App_Password_Meta::META_KEY, true );
			if ( ! is_array( $all ) ) {
				continue;
			}
			foreach ( $all as $uuid => $extras ) {
				if ( ! is_array( $extras ) || empty( $extras['scopes'] ) || ! is_array( $extras['scopes'] ) ) {
					continue;
				}
				$stored_keys = self::scope_keys( $extras['scopes'] );
				if ( $stored_keys === $expansion ) {
					continue;
				}
				if ( null === $changes ) {
					$changes = self::mcp_preset_changes();
				}
				$release = self::stale_mcp_preset_release( $extras['scopes'], $current, $changes );
				if ( null !== $release ) {
					$added   = array_values( array_diff( $expansion, $stored_keys ) );
					$dropped = array_values( array_diff( $stored_keys, $expansion ) );
					$out[]   = array(
						'user_id'        => (int) $user_id,
						'uuid'           => (string) $uuid,
						'release'        => $release,
						'missing'        => count( $added ),
						'removed'        => count( $dropped ),
						'routes_added'   => $added,
						'routes_removed' => $dropped,
					);
				}
			}
		}
		return $out;
	}

	/**
	 * Re-expand the "MCP (all tools)" preset on every password that holds
	 * an older expansion of it (R4-06). Each password is re-checked right
	 * before its write; anything else is left untouched.
	 *
	 * The admin action passes $authorize so each password owner goes
	 * through the SEC-01 per-user check (authorize_target): on multisite a
	 * site admin must not rewrite a super admin's or another site's user's
	 * passwords. WP-CLI runs without an interactive user and skips it.
	 *
	 * A write is skipped when another process holds the user's limits lock
	 * (R57SEC-02). The stored scopes are read back, and only a password that
	 * now holds the current preset is audited and returned (R58QA-01).
	 *
	 * @param bool  $dry_run   Report only, write nothing.
	 * @param bool  $authorize Only touch passwords the current user may manage.
	 * @param array $failed    Set to the rows whose new scopes were not saved.
	 * @return array<int, array{user_id:int, uuid:string, release:string, missing:int, removed:int}> Passwords refreshed (or that would be).
	 */
	public static function refresh_stale_mcp_preset_passwords( $dry_run = false, $authorize = false, &$failed = array() ) {
		$failed = array();
		$stale = self::stale_mcp_preset_passwords();
		if ( $authorize ) {
			$allowed = array();
			$stale   = array_values(
				array_filter(
					$stale,
					static function ( $row ) use ( &$allowed ) {
						$uid = (int) $row['user_id'];
						if ( ! isset( $allowed[ $uid ] ) ) {
							$allowed[ $uid ] = true === AI_Site_Connector_Application_Passwords::authorize_target( $uid );
						}
						return $allowed[ $uid ];
					}
				)
			);
		}
		if ( $dry_run || empty( $stale ) ) {
			return $stale;
		}
		$current   = self::preset_scopes( AI_Site_Connector_Admin_Page::MCP_PRESET_ID );
		$expansion = self::scope_keys( (array) $current );
		$changes   = self::mcp_preset_changes();
		$done      = array();
		foreach ( $stale as $row ) {
			$stored = AI_Site_Connector_App_Password_Meta::get_scopes( $row['user_id'], $row['uuid'] );
			if ( null === self::stale_mcp_preset_release( $stored, $current, $changes ) ) {
				continue;
			}
			AI_Site_Connector_App_Password_Meta::set_scopes( $row['user_id'], $row['uuid'], (array) $current );
			// set_scopes() also returns false when nothing changed, so compare what is stored.
			if ( self::scope_keys( AI_Site_Connector_App_Password_Meta::get_scopes( $row['user_id'], $row['uuid'] ) ) !== $expansion ) {
				$failed[] = $row;
				continue;
			}
			AI_Site_Connector_Audit_Log::record(
				'app_password_preset_refreshed',
				array(
					'target_user_id' => $row['user_id'],
					'message'        => sprintf( 'MCP (all tools) scopes of Application Password %s (user id %d) refreshed from the %s expansion: %d route scopes added, %d removed.', $row['uuid'], $row['user_id'], $row['release'], $row['missing'], $row['removed'] ),
				)
			);
			$done[] = $row;
		}
		return $done;
	}

	/**
	 * Admin action: refresh stale "MCP (all tools)" passwords (R4-06).
	 */
	public static function handle_refresh_mcp_preset() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_refresh_mcp_preset', AI_Site_Connector_Admin_Page::NONCE_FIELD );

		// R24UX-01: the refresh widens scopes, write routes included, so it
		// is confirmed on the server too (the no-JS path), naming each
		// password and the routes it gains and loses. Only passwords this
		// user may manage are listed, as only those are refreshed.
		$pending = self::refresh_stale_mcp_preset_passwords( true, true );
		if ( ! empty( $pending ) ) {
			AI_Site_Connector_Admin_Confirm::require_confirmation(
				array(
					'title'        => __( 'Confirm MCP preset update', 'ai-site-connector' ),
					'question'     => self::stale_mcp_preset_confirm_text( $pending, true ),
					'button'       => __( 'Update MCP preset scopes', 'ai-site-connector' ),
					'cancel_url'   => AI_Site_Connector_Admin_Page::tab_url( 'credentials' ),
					'nonce_action' => 'ai_site_connector_refresh_mcp_preset',
					'fields'       => array( 'action' => 'ai_site_connector_refresh_mcp_preset' ),
				)
			);
		}

		$failed = array();
		$done   = self::refresh_stale_mcp_preset_passwords( false, true, $failed );
		$msg    = sprintf(
			/* translators: %d: number of Application Passwords updated. */
			_n( 'Updated %d Application Password to the current "MCP (all tools)" scopes.', 'Updated %d Application Passwords to the current "MCP (all tools)" scopes.', count( $done ), 'ai-site-connector' ),
			count( $done )
		);
		$type   = 'success';
		if ( $failed ) {
			$not_saved = sprintf(
				/* translators: %d: number of Application Passwords not updated. */
				_n( '%d Application Password was not updated because its new scopes could not be saved; its old scopes still apply. Another request may be changing its limits: wait a few seconds, then try again.', '%d Application Passwords were not updated because their new scopes could not be saved; their old scopes still apply. Another request may be changing their limits: wait a few seconds, then try again.', count( $failed ), 'ai-site-connector' ),
				count( $failed )
			);
			$msg       = $done ? $msg . ' ' . $not_saved : $not_saved;
			$type      = $done ? 'warning' : 'error';
		}
		AI_Site_Connector_Admin_Page::flash_public( $msg, $type );
		AI_Site_Connector_Admin_Page::redirect_back_public( 'credentials' );
	}

	/**
	 * Login and Application Password name of a stale preset row (R24UX-01).
	 *
	 * @param array $row A stale_mcp_preset_passwords() row.
	 * @return array{login:string, name:string}
	 */
	private static function stale_mcp_preset_label( array $row ) {
		$user = get_userdata( (int) $row['user_id'] );
		$item = WP_Application_Passwords::get_user_application_password( (int) $row['user_id'], (string) $row['uuid'] );
		return array(
			'login' => $user ? (string) $user->user_login : (string) $row['user_id'],
			'name'  => is_array( $item ) ? (string) $item['name'] : (string) $row['uuid'],
		);
	}

	/**
	 * Whether a "METHOD /route" key grants more than reading.
	 *
	 * @param string $key Scope key.
	 * @return bool
	 */
	private static function is_write_scope_key( $key ) {
		$method = strtoupper( (string) strtok( (string) $key, ' ' ) );
		return ! in_array( $method, array( 'GET', 'HEAD', 'OPTIONS' ), true );
	}

	/**
	 * Plain-text confirmation of a preset refresh (R24UX-01): the browser
	 * dialog gets the summary, the no-JS interstitial also every route.
	 *
	 * @param array $rows       stale_mcp_preset_passwords() rows.
	 * @param bool  $with_routes List each route added and removed.
	 * @return string
	 */
	private static function stale_mcp_preset_confirm_text( array $rows, $with_routes ) {
		$lines = array();
		foreach ( $rows as $row ) {
			$label  = self::stale_mcp_preset_label( $row );
			$writes = count( array_filter( (array) $row['routes_added'], array( __CLASS__, 'is_write_scope_key' ) ) );
			$line   = sprintf(
				/* translators: 1: user login, 2: Application Password name, 3: number of routes added, 4: how many of them allow writes, 5: number of routes removed. */
				__( '%1$s, "%2$s": routes added: %3$d (with write access: %4$d), routes removed: %5$d.', 'ai-site-connector' ),
				$label['login'],
				$label['name'],
				(int) $row['missing'],
				$writes,
				(int) $row['removed']
			);
			if ( $with_routes && ! empty( $row['routes_added'] ) ) {
				/* translators: %s: comma-separated routes. */
				$line .= ' ' . sprintf( __( 'Added: %s.', 'ai-site-connector' ), implode( ', ', (array) $row['routes_added'] ) );
			}
			if ( $with_routes && ! empty( $row['routes_removed'] ) ) {
				/* translators: %s: comma-separated routes. */
				$line .= ' ' . sprintf( __( 'Removed: %s.', 'ai-site-connector' ), implode( ', ', (array) $row['routes_removed'] ) );
			}
			$lines[] = $line;
		}
		return sprintf(
			/* translators: 1: number of Application Passwords, 2: one line per password. */
			_n(
				'Update %1$d Application Password to the current "MCP (all tools)" scopes? %2$s',
				'Update %1$d Application Passwords to the current "MCP (all tools)" scopes? %2$s',
				count( $rows ),
				'ai-site-connector'
			),
			count( $rows ),
			implode( ' ', $lines )
		);
	}

	/**
	 * First sentence of the stale-preset notice (R53UX-02): it names the
	 * missing tool routes only when a refresh adds routes, and write
	 * access only when it drops a write scope. Otherwise the update only
	 * drops scopes that never matched a route, such as the 0.65.0
	 * "GET /wp/v2/font-families/(?P/*", and the notice says so.
	 *
	 * @param array $rows stale_mcp_preset_passwords() rows.
	 * @return string
	 */
	private static function stale_mcp_preset_summary( array $rows ) {
		$lacks  = false;
		$writes = false;
		foreach ( $rows as $row ) {
			if ( ! empty( $row['routes_added'] ) ) {
				$lacks = true;
			}
			foreach ( isset( $row['routes_removed'] ) ? (array) $row['routes_removed'] : array() as $key ) {
				if ( self::is_write_scope_key( $key ) ) {
					$writes = true;
				}
			}
		}
		$count = count( $rows );
		if ( $lacks && $writes ) {
			/* translators: %d: number of Application Passwords. */
			$text = _n( '%d Application Password was saved with an older "MCP (all tools)" preset and lacks the current MCP tool routes or still holds write access the preset no longer grants. Updating applies only those preset changes; passwords whose scopes were edited by hand are not changed.', '%d Application Passwords were saved with an older "MCP (all tools)" preset and lack the current MCP tool routes or still hold write access the preset no longer grants. Updating applies only those preset changes; passwords whose scopes were edited by hand are not changed.', $count, 'ai-site-connector' );
		} elseif ( $lacks ) {
			/* translators: %d: number of Application Passwords. */
			$text = _n( '%d Application Password was saved with an older "MCP (all tools)" preset and lacks the current MCP tool routes. Updating applies only those preset changes; passwords whose scopes were edited by hand are not changed.', '%d Application Passwords were saved with an older "MCP (all tools)" preset and lack the current MCP tool routes. Updating applies only those preset changes; passwords whose scopes were edited by hand are not changed.', $count, 'ai-site-connector' );
		} elseif ( $writes ) {
			/* translators: %d: number of Application Passwords. */
			$text = _n( '%d Application Password was saved with an older "MCP (all tools)" preset and still holds write access the preset no longer grants. Updating applies only those preset changes; passwords whose scopes were edited by hand are not changed.', '%d Application Passwords were saved with an older "MCP (all tools)" preset and still hold write access the preset no longer grants. Updating applies only those preset changes; passwords whose scopes were edited by hand are not changed.', $count, 'ai-site-connector' );
		} else {
			/* translators: %d: number of Application Passwords. */
			$text = _n( '%d Application Password was saved with an older "MCP (all tools)" preset and holds scopes the preset no longer stores because they never matched a route. Updating only removes those scopes and does not change what the password can reach; passwords whose scopes were edited by hand are not changed.', '%d Application Passwords were saved with an older "MCP (all tools)" preset and hold scopes the preset no longer stores because they never matched a route. Updating only removes those scopes and does not change what the passwords can reach; passwords whose scopes were edited by hand are not changed.', $count, 'ai-site-connector' );
		}
		return sprintf( $text, $count );
	}

	/**
	 * Notice + reviewed refresh on the Credentials tab when passwords hold
	 * an older "MCP (all tools)" expansion (R4-06). Each password is listed
	 * with the routes the refresh adds and removes (R24UX-01).
	 */
	private static function render_stale_mcp_preset_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$stale = array_filter(
			self::stale_mcp_preset_passwords(),
			static function ( $row ) {
				return AI_Site_Connector_Application_Passwords::may_manage_target( $row['user_id'] );
			}
		);
		if ( empty( $stale ) ) {
			return;
		}
		?>
		<div class="notice notice-warning inline asc-stale-preset-notice">
			<p>
				<?php echo esc_html( self::stale_mcp_preset_summary( $stale ) ); ?>
			</p>
			<ul class="asc-stale-preset-list">
				<?php
				foreach ( $stale as $row ) :
					$label = self::stale_mcp_preset_label( $row );
					?>
					<li>
						<strong><?php echo esc_html( $label['login'] ); ?></strong>, <?php echo esc_html( $label['name'] ); ?>
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: plugin release, 2: number of routes added, 3: number of routes removed. */
								__( '(saved before %1$s): routes added: %2$d, routes removed: %3$d.', 'ai-site-connector' ),
								$row['release'],
								(int) $row['missing'],
								(int) $row['removed']
							)
						);
						?>
						<?php if ( ! empty( $row['routes_added'] ) ) : ?>
							<br /><?php esc_html_e( 'Adds:', 'ai-site-connector' ); ?>
							<?php foreach ( $row['routes_added'] as $key ) : ?>
								<code><?php echo esc_html( $key ); ?></code><?php if ( self::is_write_scope_key( $key ) ) : ?> <em><?php esc_html_e( '(write)', 'ai-site-connector' ); ?></em><?php endif; ?>
							<?php endforeach; ?>
						<?php endif; ?>
						<?php if ( ! empty( $row['routes_removed'] ) ) : ?>
							<br /><?php esc_html_e( 'Removes:', 'ai-site-connector' ); ?>
							<?php foreach ( $row['routes_removed'] as $key ) : ?>
								<code><?php echo esc_html( $key ); ?></code>
							<?php endforeach; ?>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-asc-confirm="<?php echo esc_attr( self::stale_mcp_preset_confirm_text( $stale, false ) ); ?>">
				<?php AI_Site_Connector_Admin_Page::nonce_field( 'ai_site_connector_refresh_mcp_preset' ); ?>
				<input type="hidden" name="action" value="ai_site_connector_refresh_mcp_preset" />
				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Update MCP preset scopes', 'ai-site-connector' ); ?></button></p>
			</form>
		</div>
		<?php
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
					'method' => isset( $item['method'] ) ? $item['method'] : '*',
					'route'  => $item['route'],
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
					'method' => $method,
					'route'  => $route,
				);
			} else {
				$out[] = array(
					'method' => '*',
					'route'  => $item,
				);
			}
		}
		// R20SEC-01: refuse a mistyped method or an empty route instead of
		// storing it as '*' (every method) or dropping it.
		$checked = AI_Site_Connector_App_Password_Meta::validate_scopes( $out );
		if ( ! empty( $checked['invalid'] ) ) {
			return new WP_Error(
				'invalid_scopes',
				sprintf(
					/* translators: %s: comma-separated list of rejected METHOD:route entries. */
					__( 'Route scopes have invalid entries: %s. Use METHOD:/route, where METHOD is GET, POST, PUT, PATCH, DELETE, HEAD, OPTIONS or *, and the route is not empty. No Application Password was created.', 'ai-site-connector' ),
					implode( ', ', $checked['invalid'] )
				)
			);
		}
		return $checked['valid'];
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
	 * Parse the multisite site allowlist (R5SEC-05): blog IDs separated by
	 * commas, spaces or new lines. Blank means every site.
	 *
	 * @param string $raw Unsanitized input.
	 * @return int[]|WP_Error Blog IDs, or a WP_Error naming every entry
	 *                        that is not an existing site.
	 */
	public static function parse_site_allowlist_input( $raw ) {
		$result = AI_Site_Connector_App_Password_Meta::validate_blog_ids( sanitize_text_field( str_replace( array( "\r", "\n" ), ',', (string) $raw ) ) );
		if ( ! empty( $result['invalid'] ) ) {
			return new WP_Error(
				'invalid_site_allowlist',
				sprintf(
					/* translators: %s: comma-separated list of rejected entries. */
					__( 'Site allowlist has entries that are not sites on this network: %s. Use blog IDs such as 1, 3. No Application Password was created.', 'ai-site-connector' ),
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
		if ( false === $ts && ! self::is_impossible_date( $raw, $tz ) ) {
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
	 * Whether PHP would silently read $raw as another date (R63QA-02):
	 * 2030-02-31 rolls over to March, and a bare 2030 means 20:30 today.
	 * A date without a year is checked in the current one, as PHP reads it.
	 *
	 * @param string       $raw Trimmed input.
	 * @param DateTimeZone $tz  Timezone the input is read in.
	 * @return bool
	 */
	private static function is_impossible_date( $raw, DateTimeZone $tz ) {
		if ( preg_match( '/^\d{4}$/', $raw ) ) {
			return true;
		}
		$parts = date_parse( $raw );
		$year  = is_int( $parts['year'] ) ? $parts['year'] : (int) ( new DateTimeImmutable( 'now', $tz ) )->format( 'Y' );
		return is_int( $parts['month'] ) && is_int( $parts['day'] ) && ! checkdate( $parts['month'], $parts['day'], $year );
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
			// R58UX-04: a check the site turned off did not fail.
			$actions = array(
				'pass'    => 'pre_flight_passed',
				'skipped' => 'pre_flight_skipped',
			);
			// R60UX-02: audit rows are English; the translated hint is only
			// for the on-screen notice.
			AI_Site_Connector_Audit_Log::record(
				isset( $actions[ $preflight['status'] ] ) ? $actions[ $preflight['status'] ] : 'pre_flight_failed',
				array(
					'target_user_id' => (int) $user_id,
					'message'        => sprintf(
						'Pre-flight %1$s (code %2$s).',
						$preflight['status'],
						(string) $preflight['code']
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
		check_admin_referer( 'ai_site_connector_revoke_password', AI_Site_Connector_Admin_Page::NONCE_FIELD );

		$user_id = isset( $_POST['ai_user_id'] ) ? (int) $_POST['ai_user_id'] : 0;
		$uuid    = isset( $_POST['ai_uuid'] ) ? sanitize_text_field( wp_unslash( $_POST['ai_uuid'] ) ) : '';

		$res = AI_Site_Connector_Application_Passwords::authorize_target( $user_id );
		if ( true === $res ) {
			// R20UX-05: confirm on the server too, for browsers without admin.js.
			// Only for a target this user may manage, so the page names no one else's credential.
			AI_Site_Connector_Admin_Confirm::require_confirmation(
				array(
					'title'        => __( 'Confirm revoke', 'ai-site-connector' ),
					'question'     => self::credential_confirm_question( $user_id, $uuid, 'revoke_confirm' ),
					'button'       => __( 'Revoke', 'ai-site-connector' ),
					'cancel_url'   => AI_Site_Connector_Admin_Page::tab_url( 'credentials' ),
					'nonce_action' => 'ai_site_connector_revoke_password',
					'fields'       => array(
						'action'     => 'ai_site_connector_revoke_password',
						'ai_user_id' => $user_id,
						'ai_uuid'    => $uuid,
					),
				)
			);
			$res = AI_Site_Connector_Application_Passwords::revoke( $user_id, $uuid );
		}
		if ( is_wp_error( $res ) && self::is_already_revoked( $user_id, $uuid, $res ) ) {
			AI_Site_Connector_Admin_Page::flash_public( __( 'This Application Password was already revoked or rotated. It no longer works.', 'ai-site-connector' ), 'info' );
		} elseif ( is_wp_error( $res ) ) {
			AI_Site_Connector_Admin_Page::flash_public( $res->get_error_message(), 'error' );
		} else {
			AI_Site_Connector_Admin_Page::flash_public( __( 'Application Password revoked.', 'ai-site-connector' ), 'success' );
		}
		AI_Site_Connector_Admin_Page::redirect_back_public( 'credentials' );
	}

	/**
	 * Whether a revoke failed only because the password is already gone,
	 * as when the form is sent twice (R63UX-02). Two requests at the same
	 * moment can also end in core's db_error, so the stored list is read
	 * again past this request's cache.
	 *
	 * @param int      $user_id Owner of the password.
	 * @param string   $uuid    Password UUID.
	 * @param WP_Error $error   Error of the failed revoke.
	 * @return bool
	 */
	private static function is_already_revoked( $user_id, $uuid, WP_Error $error ) {
		if ( '' === $uuid || ! in_array( $error->get_error_code(), array( 'application_password_not_found', 'db_error' ), true ) ) {
			return false;
		}
		wp_cache_delete( (int) $user_id, 'user_meta' );
		return ! WP_Application_Passwords::get_user_application_password( (int) $user_id, $uuid );
	}

	/**
	 * The Revoke or Rotate button's confirmation question (R20UX-05,
	 * R21UX-01) for the server-side interstitial: the same text as
	 * data-asc-confirm.
	 *
	 * @param int    $user_id Owner of the password.
	 * @param string $uuid    Password UUID.
	 * @param string $key     'revoke_confirm' or 'rotate_confirm'.
	 * @return string
	 */
	private static function credential_confirm_question( $user_id, $uuid, $key ) {
		$user  = get_userdata( (int) $user_id );
		$login = $user ? (string) $user->user_login : (string) $user_id;
		$item  = WP_Application_Passwords::get_user_application_password( (int) $user_id, (string) $uuid );
		$name  = is_array( $item ) ? (string) $item['name'] : '';
		$lock  = 'rotate_confirm' === $key ? self::rotation_site_lock( $user_id, $uuid ) : 0;
		$text  = self::credential_action_text( $name, $login, (string) $uuid, $lock );
		return 'rotate_confirm' === $key ? $text['rotate_confirm'] : $text['revoke_confirm'];
	}

	/**
	 * R28UX-01: the blog ID rotate() will lock the new password to
	 * (R23SEC-01) when that narrows the old password's sites, or 0 when
	 * the new password keeps the same sites.
	 *
	 * @param int    $user_id Owner of the password.
	 * @param string $uuid    Password UUID.
	 * @return int
	 */
	public static function rotation_site_lock( $user_id, $uuid ) {
		$lock = AI_Site_Connector_Application_Passwords::required_site_lock( (int) $user_id );
		if ( null === $lock ) {
			return 0;
		}
		$extras = class_exists( 'AI_Site_Connector_App_Password_Meta' ) ? AI_Site_Connector_App_Password_Meta::get_extras( (int) $user_id, (string) $uuid ) : array();
		return self::site_lock_narrows( $lock, $extras );
	}

	/**
	 * R28UX-01: the blog ID of $lock when it differs from the site
	 * allowlist in $extras (empty means every site), else 0.
	 *
	 * @param int[]|null $lock   required_site_lock() for the caller.
	 * @param array      $extras The old password's extras.
	 * @return int
	 */
	public static function site_lock_narrows( $lock, array $extras ) {
		if ( empty( $lock ) ) {
			return 0;
		}
		$old = self::credential_restrictions( $extras )['sites'];
		return array_map( 'intval', (array) $lock ) === $old ? 0 : (int) reset( $lock );
	}

	public static function handle_rotate_password() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_rotate_password', AI_Site_Connector_Admin_Page::NONCE_FIELD );

		$user_id = isset( $_POST['ai_user_id'] ) ? (int) $_POST['ai_user_id'] : 0;
		$uuid    = isset( $_POST['ai_uuid'] ) ? sanitize_text_field( wp_unslash( $_POST['ai_uuid'] ) ) : '';

		$site_lock = 0;
		$res       = AI_Site_Connector_Application_Passwords::authorize_target( $user_id );
		if ( true === $res ) {
			// R21UX-01: rotate() deletes the old password at once, so it
			// needs the same server-side confirmation as Revoke (R20UX-05).
			AI_Site_Connector_Admin_Confirm::require_confirmation(
				array(
					'title'        => __( 'Confirm rotate', 'ai-site-connector' ),
					'question'     => self::credential_confirm_question( $user_id, $uuid, 'rotate_confirm' ),
					'button'       => __( 'Rotate', 'ai-site-connector' ),
					'cancel_url'   => AI_Site_Connector_Admin_Page::tab_url( 'credentials' ),
					'nonce_action' => 'ai_site_connector_rotate_password',
					'fields'       => array(
						'action'     => 'ai_site_connector_rotate_password',
						'ai_user_id' => $user_id,
						'ai_uuid'    => $uuid,
					),
				)
			);
			// R58UX-01: a repeat goes back to the first request's notice here.
			self::claim_rotation( $user_id, $uuid );
			// R28UX-01: read before rotate() replaces the old password.
			$site_lock = self::rotation_site_lock( $user_id, $uuid );

			$res = AI_Site_Connector_Application_Passwords::rotate( $user_id, $uuid );
		}
		if ( is_wp_error( $res ) ) {
			self::refuse_rotation( $res->get_error_message() );
		}

		// Same post-mint path as Generate: pack, pre-flight check and
		// one-time download URL for the new password (UX-17).
		AI_Site_Connector_Admin_Page::flash_public(
			self::rotated_message( (string) $res['uuid'], $site_lock ),
			'success',
			self::connection_pack_extras( $user_id, $res )
		);
		self::$generate_claim = ''; // Rotated: the claim stays used.
		self::release_generate_lock();
		AI_Site_Connector_Admin_Page::redirect_back_public( 'credentials' );
	}

	/**
	 * Success flash of a rotation. R28UX-01: says so when the new password
	 * was locked to this site and the old one was not.
	 *
	 * @param string $uuid      New UUID.
	 * @param int    $site_lock rotation_site_lock() read before rotating.
	 * @return string
	 */
	public static function rotated_message( $uuid, $site_lock = 0 ) {
		if ( $site_lock > 0 ) {
			return sprintf(
				/* translators: 1: new UUID, 2: ID of the current site. */
				__( 'Application Password rotated. New UUID: %1$s. The new password works on this site only (blog ID %2$d), because you manage this user only on this site; AI tools that used the old one on other sites of the network lose access there. Copy the new password now — it will not be shown again.', 'ai-site-connector' ),
				$uuid,
				$site_lock
			);
		}
		return sprintf(
			/* translators: %s: new UUID. */
			__( 'Application Password rotated. New UUID: %s. Copy the new password now — it will not be shown again.', 'ai-site-connector' ),
			$uuid
		);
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

	/**
	 * Badge text for a site that is not on HTTPS (R15UX-01). Overview and
	 * Connection Test use it so the badge says whether plain HTTP actually
	 * blocks minting Application Passwords, not only that it is unwise.
	 *
	 * @param bool $minting_allowed AI_Site_Connector_Plugin::require_https().
	 * @return string
	 */
	public static function plain_http_label( $minting_allowed ) {
		return $minting_allowed
			? __( 'Plain HTTP — allowed by AI_SITE_CONNECTOR_ALLOW_HTTP (local development only)', 'ai-site-connector' )
			: __( 'Plain HTTP — Application Passwords cannot be generated', 'ai-site-connector' );
	}

	/**
	 * The HTTPS notice above the Generate form (R15UX-01). Prints an error
	 * that names the fix when plain HTTP blocks generation, and a warning
	 * when plain HTTP is allowed only by the local-development constant.
	 *
	 * When WordPress core itself turns Application Passwords off over plain
	 * HTTP (environment type not "local"), the constant alone cannot help:
	 * the error names WP_ENVIRONMENT_TYPE too, and the "allowed" warning is
	 * left out, because app_passwords_unavailable_text() above the form
	 * already says why generation still fails (R39UX-02).
	 *
	 * @param bool $is_https        AI_Site_Connector_Plugin::is_https().
	 * @param bool $minting_allowed AI_Site_Connector_Plugin::require_https().
	 * @param bool $core_http_off   AI_Site_Connector_Plugin::app_passwords_off_over_plain_http().
	 * @return bool True when generation is blocked.
	 */
	public static function render_https_notice( $is_https, $minting_allowed, $core_http_off = false ) {
		if ( $is_https ) {
			return false;
		}
		if ( $minting_allowed ) {
			if ( $core_http_off ) {
				return false;
			}
			?>
			<p class="notice notice-warning"><?php esc_html_e( 'HTTPS is recommended. Plain HTTP is allowed here only because AI_SITE_CONNECTOR_ALLOW_HTTP is defined as true (local development only).', 'ai-site-connector' ); ?></p>
			<?php
			return false;
		}
		?>
		<div class="notice notice-error inline asc-https-blocker" id="<?php echo esc_attr( self::HTTPS_BLOCKER_ID ); ?>">
			<p><strong><?php esc_html_e( 'Application Passwords cannot be generated over plain HTTP.', 'ai-site-connector' ); ?></strong></p>
			<p><?php echo esc_html( $core_http_off ? AI_Site_Connector_Onboarding::plain_http_app_passwords_fix( false ) : __( 'Serve this site over HTTPS (set the WordPress Address and Site Address under Settings → General to https://), then reload this page. For local development only, define AI_SITE_CONNECTOR_ALLOW_HTTP as true in wp-config.php.', 'ai-site-connector' ) ); ?></p>
		</div>
		<?php
		return true;
	}

	/**
	 * Fallback text above the Generate form when Application Passwords are
	 * unavailable and no security plugin is the confirmed cause. When
	 * WordPress core refuses them over plain HTTP it names that cause, and
	 * the fix when render_https_notice() does not print it, instead of
	 * pointing at security plugins and filters (R39UX-02).
	 *
	 * @param bool $core_http_off AI_Site_Connector_Plugin::app_passwords_off_over_plain_http().
	 * @param bool $http_allowed  AI_Site_Connector_Plugin::require_https().
	 * @return string
	 */
	public static function app_passwords_unavailable_text( $core_http_off, $http_allowed ) {
		if ( ! $core_http_off ) {
			return __( 'Application Passwords are not available on this site. Check WP version, security plugins, or filters disabling the feature.', 'ai-site-connector' );
		}
		$cause = AI_Site_Connector_Onboarding::plain_http_app_passwords_cause( $http_allowed );
		// Without the opt-in the HTTPS error below the blocker prints the fix.
		return $http_allowed ? $cause . ' ' . AI_Site_Connector_Onboarding::plain_http_app_passwords_fix( true ) : $cause;
	}

	/**
	 * Explains why every Rotate button is disabled: rotation mints a new
	 * password through create_for_user(), which plain HTTP blocks without
	 * the opt-in (R16UX-03). Rotate buttons point here with aria-describedby.
	 */
	public static function render_rotate_blocked_note() {
		?>
		<p class="description asc-rotate-blocked" id="<?php echo esc_attr( self::ROTATE_BLOCKED_NOTE_ID ); ?>"><?php esc_html_e( 'Rotate is unavailable: it generates a new Application Password, and Application Passwords cannot be generated over plain HTTP. Serve this site over HTTPS to rotate. Revoke still works.', 'ai-site-connector' ); ?></p>
		<?php
	}

	/**
	 * Ids of the notices that say why Generate is disabled (R24UX-04), for
	 * its aria-describedby, the way rotate_button_state() does for Rotate.
	 *
	 * @param bool $https_blocked           Plain HTTP blocks minting.
	 * @param bool $app_passwords_available Application Passwords are on for the site.
	 * @return string Space-separated ids; '' when Generate is enabled.
	 */
	public static function generate_blocked_describedby( $https_blocked, $app_passwords_available ) {
		$ids = array();
		if ( ! $app_passwords_available ) {
			$ids[] = self::APP_PASSWORDS_BLOCKER_ID;
		}
		if ( $https_blocked ) {
			$ids[] = self::HTTPS_BLOCKER_ID;
		}
		return implode( ' ', $ids );
	}

	/**
	 * Whether one row's Rotate button is disabled, and the ids of the
	 * notes that say why. Plain HTTP blocks minting (R16UX-03); an expired
	 * password would be rotated into an already-expired one, because
	 * rotation keeps the expiry (R19UX-01).
	 *
	 * Application Passwords turned off for the row's user only also
	 * block minting (R20-01).
	 *
	 * @param bool   $https_blocked     Plain HTTP blocks minting.
	 * @param bool   $expired           The password's expiry has passed.
	 * @param string $expired_note      Id of the row's expired note.
	 * @param string $user_blocked_note Id of the note saying Application Passwords are off for this user; '' when they are not.
	 * @return array{disabled: bool, describedby: string}
	 */
	public static function rotate_button_state( $https_blocked, $expired, $expired_note, $user_blocked_note = '' ) {
		$ids = array();
		if ( $https_blocked ) {
			$ids[] = self::ROTATE_BLOCKED_NOTE_ID;
		}
		if ( '' !== (string) $user_blocked_note ) {
			$ids[] = (string) $user_blocked_note;
		}
		if ( $expired ) {
			$ids[] = (string) $expired_note;
		}
		return array(
			'disabled'    => ! empty( $ids ),
			'describedby' => implode( ' ', $ids ),
		);
	}

	/**
	 * Note beside an expired password's disabled Rotate button (R19UX-01),
	 * pointing to the Generate form.
	 *
	 * @param string $id Note id, referenced by the button's aria-describedby.
	 */
	public static function render_rotate_expired_note( $id ) {
		?>
		<p class="description asc-rotate-expired" id="<?php echo esc_attr( $id ); ?>">
			<?php
			echo wp_kses(
				sprintf(
					/* translators: 1: opening link tag to the Generate form, 2: closing link tag. */
					__( 'Rotate is unavailable: this password has expired, and rotating keeps its expiry. %1$sGenerate a new Application Password%2$s with a future expiry, then revoke this one.', 'ai-site-connector' ),
					'<a href="#ai_user_id">',
					'</a>'
				),
				array( 'a' => array( 'href' => true ) )
			);
			?>
		</p>
		<?php
	}

	/**
	 * Id of the note for a user whose Application Passwords are turned off
	 * by wp_is_application_passwords_available_for_user (a filter or a
	 * security plugin), or '' when that user may have them (R20-01).
	 * Their passwords are still listed and can be revoked, but rotation
	 * mints a new one, which core refuses.
	 *
	 * The picker rows are plain objects, so the user is loaded here: core
	 * calls WP_User::exists() on what it is given.
	 *
	 * @param int $user_id Listed user's ID.
	 * @return string
	 */
	public static function rotate_user_blocked_note_id( $user_id ) {
		$user = get_userdata( (int) $user_id );
		if ( ! $user || ! function_exists( 'wp_is_application_passwords_available_for_user' ) || wp_is_application_passwords_available_for_user( $user ) ) {
			return '';
		}
		return self::ROTATE_USER_BLOCKED_NOTE_PREFIX . (int) $user->ID;
	}

	/**
	 * Note above the passwords of a user whose Application Passwords are
	 * turned off (R20-01), naming the blocking plugin when it is known.
	 *
	 * @param string $id      Note id, referenced by the Rotate buttons' aria-describedby.
	 * @param int    $user_id Listed user's ID.
	 */
	public static function render_rotate_user_blocked_note( $id, $user_id ) {
		$user    = get_userdata( (int) $user_id );
		$blocker = $user ? AI_Site_Connector_Plugin::app_passwords_blocker( $user ) : null;
		?>
		<p class="description asc-rotate-user-blocked" id="<?php echo esc_attr( $id ); ?>">
			<?php esc_html_e( 'Rotate is unavailable for this user: Application Passwords are turned off for this account (by a filter or a security plugin), so a new one cannot be generated. Revoke still works.', 'ai-site-connector' ); ?>
			<?php if ( $blocker ) : ?>
				<?php echo esc_html( $blocker['message'] . ' ' . $blocker['fix'] ); ?>
			<?php endif; ?>
		</p>
		<?php
	}

	/**
	 * Usage column note for sampled counts (R27UX-02).
	 *
	 * The rate keeps up to two decimals so a heavy sample such as 0.001
	 * reads "0.1%" rather than rounding to "0%"; positive rates below 0.01%
	 * say so, while a rate of exactly 0 (tracking off) reads "0%".
	 *
	 * @param float $rate Sample rate between 0 and 1.
	 * @return string
	 */
	public static function usage_sample_label( $rate ) {
		$percent = max( 0.0, (float) $rate ) * 100;
		// A rate of 0 means tracking is off: show "0%", not "under 0.01%".
		if ( $percent > 0.0 && $percent < 0.01 - 1e-9 ) {
			return __( '(sampled at under 0.01%)', 'ai-site-connector' );
		}
		$decimals = 2;
		foreach ( array( 0, 1 ) as $candidate ) {
			if ( abs( round( $percent, $candidate ) - round( $percent, 2 ) ) < 1e-9 ) {
				$decimals = $candidate;
				break;
			}
		}
		return sprintf(
			/* translators: %s: sampling rate percentage, e.g. "10" or "0.1". */
			__( '(sampled at %s%%)', 'ai-site-connector' ),
			number_format_i18n( $percent, $decimals )
		);
	}

	public static function render_credentials() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only preselection and search.
		// Set by the Setup Wizard after it creates a user (UX-16).
		$preselect   = isset( $_GET['ai_user'] ) ? absint( $_GET['ai_user'] ) : 0;
		$user_search = isset( $_GET[ self::USER_SEARCH_PARAM ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::USER_SEARCH_PARAM ] ) ) : '';
		// "<user id>:<uuid>" picked in the Effective access preview.
		$preview_user = isset( $_GET['asc_cred'] ) ? absint( sanitize_text_field( wp_unslash( $_GET['asc_cred'] ) ) ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		// Input of a refused submission or a user search (R61UX-03), refilled below (R5UX-11).
		$kept = self::take_generate_input();
		// R29UX-01: what the search found; its only manageable match is
		// preselected unless the kept input names a user.
		$search_result = self::user_search_result( $user_search );
		if ( $search_result['hit'] ) {
			$preselect = $search_result['hit'];
		}
		if ( $kept && $kept['user_id'] ) {
			$preselect = $kept['user_id'];
		}
		$search_result['selected'] = $search_result['hit'] && $search_result['hit'] === $preselect;
		// AI users and users holding connector passwords, not the first 200
		// logins (R17UX-01); plus the preselected user and yourself. A search
		// adds any other user of this site.
		$managed_ids = array_values( array_unique( array_merge( AI_Site_Connector_Onboarding::ai_user_ids(), AI_Site_Connector_User_Manager::credential_holder_ids() ) ) );
		// R26UX-02: only users whose passwords this admin may manage, so the
		// Generate select, the list and the preview never offer one that
		// would be refused.
		$users = self::manageable_users( AI_Site_Connector_User_Manager::list_candidate_users( array_merge( $managed_ids, array( $preselect, $preview_user, get_current_user_id() ) ), $user_search ) );
		// R20QA-03: a refused submission keeps the name as typed, even when
		// empty. R20UX-02: the suggestion is unique for the preselected user,
		// read only when the admin may manage that user's passwords.
		$app_name_value = $kept ? $kept['app_name'] : AI_Site_Connector_Application_Passwords::suggested_name( AI_Site_Connector_Application_Passwords::may_manage_target( $preselect ) ? $preselect : 0 );
		$kept_scopes    = $kept ? $kept['scopes'] : array();
		// R19UX-02: the field a refused submission was rejected for.
		$expires_error = self::generate_field_error( $kept, 'expires_at' );
		$ip_error      = self::generate_field_error( $kept, 'ip_allowlist' );
		$sites_error   = self::generate_field_error( $kept, 'site_allowlist' );
		$scopes_error  = self::generate_field_error( $kept, 'scopes' );
		$user_error    = self::generate_field_error( $kept, 'user_id' );
		$name_error    = self::generate_field_error( $kept, 'app_name' );
		?>
		<?php self::render_stale_mcp_preset_notice(); ?>
		<div class="asc-card">
			<h2><?php esc_html_e( 'Generate Application Password', 'ai-site-connector' ); ?></h2>
			<?php $app_passwords_available = AI_Site_Connector_Plugin::app_passwords_available(); ?>
			<?php if ( ! $app_passwords_available ) : ?>
				<div id="<?php echo esc_attr( self::APP_PASSWORDS_BLOCKER_ID ); ?>"><?php AI_Site_Connector_Admin_Page::render_app_passwords_blocker( self::app_passwords_unavailable_text( AI_Site_Connector_Plugin::app_passwords_off_over_plain_http(), AI_Site_Connector_Plugin::require_https() ) ); ?></div>
			<?php endif; ?>
			<?php
			// R15UX-01: create_for_user() refuses plain HTTP without the opt-in, so say so and disable Generate.
			$https_blocked = self::render_https_notice( AI_Site_Connector_Plugin::is_https(), AI_Site_Connector_Plugin::require_https(), AI_Site_Connector_Plugin::app_passwords_off_over_plain_http() );
			$generate_off  = $https_blocked || ! $app_passwords_available;
			$generate_why  = self::generate_blocked_describedby( $https_blocked, $app_passwords_available );
			?>
			<?php self::render_user_search( 'credentials', $user_search, array(), $search_result, self::GENERATE_FORM_ID ); ?>
			<form method="post" id="<?php echo esc_attr( self::GENERATE_FORM_ID ); ?>" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-asc-submit-once="<?php esc_attr_e( 'Generating…', 'ai-site-connector' ); ?>">
				<?php AI_Site_Connector_Admin_Page::nonce_field( 'ai_site_connector_generate_password' ); ?>
				<input type="hidden" name="action" value="ai_site_connector_generate_password" />
				<input type="hidden" name="<?php echo esc_attr( self::FORM_TOKEN_FIELD ); ?>" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>" />
				<table class="form-table">
					<tr><th><label for="ai_user_id"><?php esc_html_e( 'User', 'ai-site-connector' ); ?></label></th>
						<td>
							<select id="ai_user_id" name="ai_user_id" required aria-describedby="ai_user_id_help"<?php echo '' !== $user_error ? ' aria-invalid="true"' : ''; ?>>
								<option value=""><?php esc_html_e( '— Select a user —', 'ai-site-connector' ); ?></option>
								<?php foreach ( $users as $u ) : ?>
									<option value="<?php echo esc_attr( $u->ID ); ?>" <?php selected( $preselect, (int) $u->ID ); ?>><?php echo esc_html( sprintf( '%s (id=%d, %s)', $u->user_login, $u->ID, $u->user_email ) ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description" id="ai_user_id_help"><?php self::render_field_error( $user_error ); ?><?php esc_html_e( 'The WordPress user the AI tool signs in as. It can do only what this user can do.', 'ai-site-connector' ); ?></p>
						</td></tr>
					<tr><th><label for="ai_app_name"><?php esc_html_e( 'App Password name', 'ai-site-connector' ); ?></label></th>
						<td>
							<input type="text" id="ai_app_name" name="ai_app_name" value="<?php echo esc_attr( $app_name_value ); ?>" class="regular-text" required aria-describedby="ai_app_name_help"<?php echo '' !== $name_error ? ' aria-invalid="true"' : ''; ?> />
							<p class="description" id="ai_app_name_help"><?php self::render_field_error( $name_error ); ?><?php esc_html_e( 'Tells this password apart from the user\'s other Application Passwords. Each name must be unique for the user.', 'ai-site-connector' ); ?></p>
						</td></tr>
					<tr><th><label for="ai_expires_at"><?php esc_html_e( 'Expires (optional)', 'ai-site-connector' ); ?></label></th>
						<td>
							<input type="datetime-local" id="ai_expires_at" name="ai_expires_at" value="<?php echo esc_attr( $kept ? $kept['expires_at'] : '' ); ?>" aria-describedby="ai_expires_at_help ai_expires_at_tz"<?php echo '' !== $expires_error ? ' aria-invalid="true"' : ''; ?> />
							<span id="ai_expires_at_tz" class="asc-expires-tz">
								<?php
								/* translators: %s: site timezone name, e.g. America/Denver. */
								echo esc_html( sprintf( __( 'Site time (%s)', 'ai-site-connector' ), AI_Site_Connector_Admin_Page::site_timezone_label() ) );
								?>
							</span>
							<p class="description" id="ai_expires_at_help"><?php self::render_field_error( $expires_error ); ?><?php esc_html_e( 'Entered in the site timezone set under Settings → General. When set, the password is auto-revoked on this date by a daily cron. A reminder email is sent 7 days before expiry. Leave blank for no expiry.', 'ai-site-connector' ); ?></p>
						</td></tr>
					<tr><th><label for="ai_ip_allowlist"><?php esc_html_e( 'IP allowlist (optional)', 'ai-site-connector' ); ?></label></th>
						<td>
							<textarea id="ai_ip_allowlist" name="ai_ip_allowlist" rows="3" class="regular-text" aria-describedby="ai_ip_allowlist_help"<?php echo '' !== $ip_error ? ' aria-invalid="true"' : ''; ?> placeholder="<?php echo esc_attr__( 'One CIDR per line, e.g. 192.0.2.0/24 or 2001:db8::/32', 'ai-site-connector' ); ?>"><?php echo esc_textarea( $kept ? $kept['ip_allowlist'] : '' ); ?></textarea>
							<p class="description" id="ai_ip_allowlist_help"><?php self::render_field_error( $ip_error ); ?><?php esc_html_e( 'Requests from non-matching IPs are rejected at REST auth. Leave blank to allow any IP. IPv4 + IPv6 supported.', 'ai-site-connector' ); ?></p>
						</td></tr>
<?php if ( is_multisite() ) : ?>
					<?php $site_field = self::site_allowlist_field( $kept, $preselect ); ?>
					<tr><th><label for="ai_site_allowlist"><?php esc_html_e( 'Sites (optional)', 'ai-site-connector' ); ?></label></th>
						<td>
							<input type="text" id="ai_site_allowlist" name="ai_site_allowlist" value="<?php echo esc_attr( $site_field['value'] ); ?>" class="regular-text" aria-describedby="ai_site_allowlist_help"<?php echo '' !== $sites_error ? ' aria-invalid="true"' : ''; ?> placeholder="<?php echo esc_attr( (string) get_current_blog_id() ); ?>" />
							<p class="description" id="ai_site_allowlist_help"><?php self::render_field_error( $sites_error ); ?><?php echo esc_html( $site_field['help'] ); ?></p>
						</td></tr>
<?php endif; ?>
					<tr><th><?php esc_html_e( 'REST scopes (optional)', 'ai-site-connector' ); ?></th>
						<td>
							<fieldset aria-describedby="ai_scopes_help">
								<legend class="screen-reader-text"><?php esc_html_e( 'Allowed REST routes for this password', 'ai-site-connector' ); ?></legend>
								<?php
								$scope_presets = self::scope_presets();
								foreach ( $scope_presets as $preset ) :
									$multi = ! empty( $preset['id'] ) && ! empty( $preset['scopes'] ) && is_array( $preset['scopes'] );
									$value = $multi ? 'preset:' . sanitize_key( (string) $preset['id'] ) : $preset['method'] . ':' . $preset['route'];
									?>
									<label class="asc-scope-option">
										<input type="checkbox" name="ai_scopes[]" value="<?php echo esc_attr( $value ); ?>" <?php checked( in_array( $value, $kept_scopes, true ) ); ?>/>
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
							<p class="description" id="ai_scopes_help"><?php self::render_field_error( $scopes_error ); ?><?php esc_html_e( 'Leave all unchecked = no scope restriction (password works on any route the user can access). Check one or more to limit this password to only those routes.', 'ai-site-connector' ); ?></p>
						</td></tr>
				</table>
				<p><button type="submit" class="button button-primary" <?php disabled( $generate_off ); ?><?php echo '' !== $generate_why ? ' aria-describedby="' . esc_attr( $generate_why ) . '"' : ''; ?>><?php esc_html_e( 'Generate Connection Pack', 'ai-site-connector' ); ?></button><span class="asc-copy-status" role="status" aria-live="polite"></span></p>
			</form>
		</div>

		<div class="asc-card">
			<h2><?php esc_html_e( 'Existing Application Passwords (managed users)', 'ai-site-connector' ); ?></h2>
			<?php
			$any     = false;
			$network = is_multisite();
			$row     = 0;
			foreach ( $users as $u ) :
				// R25SEC-02: only users whose passwords this admin may manage.
				if ( ! AI_Site_Connector_Application_Passwords::may_manage_target( (int) $u->ID ) ) {
					continue;
				}
				$pwds = AI_Site_Connector_Application_Passwords::list_for_user( $u->ID );
				if ( ! $pwds ) {
					continue;
				}
				// Skip a search hit or yourself unless it holds a connector
				// password (also covers holders beyond CREDENTIAL_HOLDER_LIMIT).
				if ( ! in_array( (int) $u->ID, $managed_ids, true ) && ! self::has_connector_password( $pwds ) ) {
					continue;
				}
				if ( ! $any && $https_blocked ) {
					self::render_rotate_blocked_note();
				}
				$any = true;
				// R20-01: Application Passwords may be off for this user alone.
				$user_blocked_note = self::rotate_user_blocked_note_id( (int) $u->ID );
				// R28UX-01: the site lock a rotation applies (R23SEC-01).
				$user_site_lock = AI_Site_Connector_Application_Passwords::required_site_lock( (int) $u->ID );
				?>
				<h3 id="<?php echo esc_attr( self::USER_HEADING_PREFIX . (int) $u->ID ); ?>"><?php echo esc_html( $u->user_login ); ?> <span class="description">(id=<?php echo (int) $u->ID; ?>)</span></h3>
				<?php
				if ( '' !== $user_blocked_note ) {
					self::render_rotate_user_blocked_note( $user_blocked_note, (int) $u->ID );
				}
				// Close the tag inline so this block adds no whitespace to the markup (admin HTML snapshots).
				?><table class="widefat striped" aria-labelledby="<?php echo esc_attr( self::USER_HEADING_PREFIX . (int) $u->ID ); ?>">
					<thead><tr><th><?php esc_html_e( 'Name', 'ai-site-connector' ); ?></th><th><?php esc_html_e( 'UUID', 'ai-site-connector' ); ?></th><th><?php esc_html_e( 'Created', 'ai-site-connector' ); ?></th><th><?php esc_html_e( 'Last used', 'ai-site-connector' ); ?></th><th><?php esc_html_e( 'Usage (7d)', 'ai-site-connector' ); ?></th><th><?php esc_html_e( 'Route scopes', 'ai-site-connector' ); ?></th><th><?php esc_html_e( 'IP allowlist', 'ai-site-connector' ); ?></th><?php if ( $network ) : ?><th><?php esc_html_e( 'Sites', 'ai-site-connector' ); ?></th><?php endif; ?><th><?php esc_html_e( 'Expires', 'ai-site-connector' ); ?></th><th><?php esc_html_e( 'Action', 'ai-site-connector' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $pwds as $p ) : ?>
						<?php $usage = class_exists( 'AI_Site_Connector_Usage_Tracker' ) && ! empty( $p['uuid'] )
							? AI_Site_Connector_Usage_Tracker::rollup_for( (int) $u->ID, (string) $p['uuid'], 7 )
							: null; ?>
						<?php $p_extras = class_exists( 'AI_Site_Connector_App_Password_Meta' ) && ! empty( $p['uuid'] ) ? AI_Site_Connector_App_Password_Meta::get_extras( (int) $u->ID, (string) $p['uuid'] ) : array(); $limits = self::credential_restrictions( $p_extras ); ?>
						<?php $actions = self::credential_action_text( isset( $p['name'] ) ? (string) $p['name'] : '', (string) $u->user_login, isset( $p['uuid'] ) ? (string) $p['uuid'] : '', self::site_lock_narrows( $user_site_lock, $p_extras ) ); ?>
						<?php
						$expired_note = self::ROTATE_EXPIRED_NOTE_PREFIX . ( ++$row );
						$rotate_state = self::rotate_button_state( $https_blocked, 'expired' === $limits['expiry_state'], $expired_note, $user_blocked_note );
						?>
						<tr>
							<td><?php echo esc_html( isset( $p['name'] ) ? $p['name'] : '' ); ?></td>
							<td><code><?php echo esc_html( isset( $p['uuid'] ) ? $p['uuid'] : '' ); ?></code></td>
							<td><?php echo esc_html( isset( $p['created'] ) ? AI_Site_Connector_Admin_Page::format_local_time( (int) $p['created'] ) : '' ); ?></td>
							<td><?php echo esc_html( ! empty( $p['last_used'] ) ? AI_Site_Connector_Admin_Page::format_local_time( (int) $p['last_used'] ) : '—' ); ?></td>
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
										echo ' <span class="description">' . esc_html( self::usage_sample_label( (float) $usage['rate'] ) ) . '</span>';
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
							<?php if ( $network ) : ?>
								<td class="asc-cred-sites"><?php self::render_short_list( array_map( 'strval', $limits['sites'] ), __( 'All sites', 'ai-site-connector' ) ); ?></td>
							<?php endif; ?>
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
									<?php echo wp_kses( self::expires_html( $limits['expires_at'] ), array( 'time' => array( 'datetime' => true ) ) ); ?>
									<?php if ( '' !== $expiry_badge[1] ) : ?>
										<br /><span class="asc-badge <?php echo esc_attr( $expiry_badge[0] ); ?>"><?php echo esc_html( $expiry_badge[1] ); ?></span>
									<?php endif; ?>
								<?php endif; ?>
							</td>
							<td>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="asc-inline-form" data-asc-confirm="<?php echo esc_attr( $actions['rotate_confirm'] ); ?>" data-asc-submit-once="<?php esc_attr_e( 'Rotating…', 'ai-site-connector' ); ?>">
									<?php AI_Site_Connector_Admin_Page::nonce_field( 'ai_site_connector_rotate_password' ); ?>
									<input type="hidden" name="action" value="ai_site_connector_rotate_password" />
									<input type="hidden" name="ai_user_id" value="<?php echo (int) $u->ID; ?>" />
									<input type="hidden" name="ai_uuid" value="<?php echo esc_attr( isset( $p['uuid'] ) ? $p['uuid'] : '' ); ?>" />
									<button type="submit" class="button" aria-label="<?php echo esc_attr( $actions['rotate_label'] ); ?>"<?php echo $rotate_state['disabled'] ? ' disabled="disabled" aria-describedby="' . esc_attr( $rotate_state['describedby'] ) . '"' : ''; ?>><?php esc_html_e( 'Rotate', 'ai-site-connector' ); ?></button><span class="asc-copy-status" role="status" aria-live="polite"></span>
								</form>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="asc-inline-form" data-asc-confirm="<?php echo esc_attr( $actions['revoke_confirm'] ); ?>" data-asc-submit-once="<?php esc_attr_e( 'Revoking…', 'ai-site-connector' ); ?>">
									<?php AI_Site_Connector_Admin_Page::nonce_field( 'ai_site_connector_revoke_password' ); ?>
									<input type="hidden" name="action" value="ai_site_connector_revoke_password" />
									<input type="hidden" name="ai_user_id" value="<?php echo (int) $u->ID; ?>" />
									<input type="hidden" name="ai_uuid" value="<?php echo esc_attr( isset( $p['uuid'] ) ? $p['uuid'] : '' ); ?>" />
									<button type="submit" class="button button-link-delete" aria-label="<?php echo esc_attr( $actions['revoke_label'] ); ?>"><?php esc_html_e( 'Revoke', 'ai-site-connector' ); ?></button><span class="asc-copy-status" role="status" aria-live="polite"></span>
								</form>
								<?php
								if ( 'expired' === $limits['expiry_state'] ) {
									self::render_rotate_expired_note( $expired_note );
								}
								?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<?php
			endforeach;
			if ( ! $any ) :
				?>
				<p><?php echo esc_html( $app_passwords_available ? __( 'No Application Passwords found for any visible user yet.', 'ai-site-connector' ) : AI_Site_Connector_Onboarding::app_passwords_blocked_text() ); ?></p>
			<?php endif; ?>
		</div>
		<?php
		self::render_access_preview( $users );
	}

	/**
	 * Value and help text of the multisite Sites field (R28UX-02). A site
	 * admin without manage_network_users manages other users only through
	 * the carve-out, so the passwords they mint for them are locked to this
	 * site (R23SEC-01): the help says so instead of promising every site,
	 * and the field is prefilled with this blog ID for a preselected user
	 * that lock applies to.
	 *
	 * @param array|null $kept      take_generate_input() of a refused submission.
	 * @param int        $preselect Preselected user ID; 0 for none.
	 * @return array{value: string, help: string}
	 */
	public static function site_allowlist_field( $kept, $preselect ) {
		$value = is_array( $kept ) && isset( $kept['site_allowlist'] ) ? (string) $kept['site_allowlist'] : '';
		if ( ! AI_Site_Connector_User_Manager::limited_to_operator_role() ) {
			return array(
				'value' => $value,
				'help'  => __( 'Application Passwords work on every site of the network the user can reach. List blog IDs (comma-separated) to limit this password to those sites; requests to any other site are refused. Leave blank for every site.', 'ai-site-connector' ),
			);
		}
		$blog_id = (int) get_current_blog_id();
		if ( ! $kept && $preselect > 0 && null !== AI_Site_Connector_Application_Passwords::required_site_lock( (int) $preselect ) ) {
			$value = (string) $blog_id;
		}
		return array(
			'value' => $value,
			'help'  => sprintf(
				/* translators: %d: ID of the current site. */
				__( 'Passwords you create for other users are limited to this site (blog ID %1$d), because you manage them only on this site: leave this blank or enter %1$d. Passwords for your own account can list blog IDs (comma-separated) to limit them to those sites, or leave this blank for every site you can reach.', 'ai-site-connector' ),
				$blog_id
			),
		);
	}

	/**
	 * Accessible names and confirm questions for one credential row's Rotate
	 * and Revoke buttons, naming the password and its user so repeated
	 * buttons are told apart and the confirm shows which one was picked
	 * (R14UX-03).
	 *
	 * @param string $name  Application Password name ('' when unnamed).
	 * @param string $login User login the password belongs to.
	 * @param string $uuid  Password UUID, used when the name is empty.
	 * @param int    $site_lock R28UX-01: rotation_site_lock(), the blog ID the
	 *                          new password is limited to; 0 when unchanged.
	 * @return array{rotate_label: string, revoke_label: string, rotate_confirm: string, revoke_confirm: string}
	 */
	public static function credential_action_text( $name, $login, $uuid = '', $site_lock = 0 ) {
		$label     = '' !== trim( $name ) ? $name : $uuid;
		$site_lock = (int) $site_lock;
		return array(
			/* translators: 1: Application Password name, 2: user login. */
			'rotate_label'   => sprintf( __( 'Rotate %1$s (%2$s)', 'ai-site-connector' ), $label, $login ),
			/* translators: 1: Application Password name, 2: user login. */
			'revoke_label'   => sprintf( __( 'Revoke %1$s (%2$s)', 'ai-site-connector' ), $label, $login ),
			/* translators: 1: Application Password name, 2: user login. */
			'rotate_confirm' => $site_lock > 0
				/* translators: 1: Application Password name, 2: user login, 3: ID of the current site. */
				? sprintf( __( 'Rotate the Application Password "%1$s" for %2$s? A new one will be minted with the same scopes/IP/expiry, but it will work on this site only (blog ID %3$d), because you manage this user only on this site; AI tools that use it on other sites of the network will lose access there. AI tools must use the new password going forward.', 'ai-site-connector' ), $label, $login, $site_lock )
				/* translators: 1: Application Password name, 2: user login. */
				: sprintf( __( 'Rotate the Application Password "%1$s" for %2$s? A new one will be minted with the same scopes/IP/expiry; AI tools must use the new password going forward.', 'ai-site-connector' ), $label, $login ),
			/* translators: 1: Application Password name, 2: user login. */
			'revoke_confirm' => sprintf( __( 'Revoke the Application Password "%1$s" for %2$s? AI tools using it will lose access immediately.', 'ai-site-connector' ), $label, $login ),
		);
	}

	/**
	 * Expires cell value (R5UX-17): the same site timezone and formats as
	 * Created and Last used (UX-22), with the UTC ISO-8601 value in a
	 * <time datetime> attribute.
	 *
	 * @param int $expires_at Unix time.
	 * @return string HTML.
	 */
	public static function expires_html( $expires_at ) {
		$expires_at = (int) $expires_at;
		return '<time datetime="' . esc_attr( gmdate( DATE_ATOM, $expires_at ) ) . '">'
			. esc_html( AI_Site_Connector_Admin_Page::format_local_time( $expires_at ) )
			. '</time>';
	}

	/**
	 * Summarise one password's restrictions for the Credentials table
	 * (UX-18): route scopes, IP allowlist, site allowlist (R17UX-03) and
	 * expiry.
	 *
	 * @param array    $extras From AI_Site_Connector_App_Password_Meta::get_extras().
	 * @param int|null $now    Current Unix time; defaults to time().
	 * @return array{scopes:string[], ips:string[], sites:int[], expires_at:int, expiry_state:string}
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
		// Multisite site allowlist (R17UX-03); empty means every site.
		$sites = array();
		if ( ! empty( $extras['blog_ids'] ) && is_array( $extras['blog_ids'] ) ) {
			$sites = array_values( array_unique( array_filter( array_map( 'intval', $extras['blog_ids'] ) ) ) );
			sort( $sites );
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
			'sites'        => $sites,
			'expires_at'   => $expires_at,
			'expiry_state' => $state,
		);
	}

	/**
	 * Print a short list: the first three items, then the rest in a native
	 * <details> disclosure that keyboard, touch and screen-reader users can
	 * open (R17UX-02), not only in a hover title.
	 *
	 * @param string[] $items Items.
	 * @param string   $empty Text when there are none.
	 */
	public static function render_short_list( array $items, $empty ) {
		if ( ! $items ) {
			echo '<span class="description">' . esc_html( $empty ) . '</span>';
			return;
		}
		$items = array_values( $items );
		foreach ( array_slice( $items, 0, 3 ) as $i => $item ) {
			echo ( $i ? '<br />' : '' ) . '<code>' . esc_html( $item ) . '</code>';
		}
		$rest = array_slice( $items, 3 );
		if ( ! $rest ) {
			return;
		}
		echo '<details class="asc-short-list-more"><summary>' . esc_html(
			sprintf(
				/* translators: %d: number of further items. */
				_n( '+%d more', '+%d more', count( $rest ), 'ai-site-connector' ),
				count( $rest )
			)
		) . '</summary><ul>';
		foreach ( $rest as $item ) {
			echo '<li><code>' . esc_html( $item ) . '</code></li>';
		}
		echo '</ul></details>';
	}

	/**
	 * Does a user's Application Password list hold one minted by this
	 * plugin (app_id ai-site-connector)? R17UX-01.
	 *
	 * @param array $pwds Items from AI_Site_Connector_Application_Passwords::list_for_user().
	 * @return bool
	 */
	public static function has_connector_password( array $pwds ) {
		foreach ( $pwds as $p ) {
			if ( is_array( $p ) && isset( $p['app_id'] ) && 'ai-site-connector' === $p['app_id'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * "Find another user" search for the user pickers (R17UX-01). The
	 * pickers list AI users and users holding connector passwords; this
	 * adds up to PICKER_SEARCH_LIMIT other users of the site matching a
	 * login, email or display name, without loading every user.
	 *
	 * R29UX-01: with a search term, a role="status" line says what the
	 * search found (see user_search_result()), so "no match", "added to
	 * the list" and "you may not manage that user" no longer look alike.
	 *
	 * @param string     $tab    Admin tab the form returns to.
	 * @param string     $search Current search term.
	 * @param array      $hidden Extra GET args to keep (name => value).
	 * @param array|null $result user_search_result() for $search, plus an
	 *                           optional 'selected' flag; looked up when null.
	 * @param string     $form_id R61UX-03: id of the form the search belongs to,
	 *                           which then keeps its other fields; '' for a GET
	 *                           form of its own. The controls stay outside that
	 *                           form's element, so admin.js finds its own
	 *                           submit button and status line in there.
	 *                           data-asc-submit-plain keeps a search from
	 *                           showing that form's progress (R62UX-02).
	 */
	public static function render_user_search( $tab, $search, array $hidden = array(), $result = null, $form_id = '' ) {
		$field_id = 'asc-user-search-' . sanitize_key( $tab );
		$status   = '';
		if ( '' !== trim( (string) $search ) ) {
			$status = self::user_search_status( is_array( $result ) ? $result : self::user_search_result( $search ) );
		}
		$describedby = $field_id . '-help' . ( '' !== $status ? ' ' . $field_id . '-status' : '' );
		$form_attr   = '' !== $form_id ? ' form="' . esc_attr( $form_id ) . '"' : '';
		?>
<?php if ( '' !== $form_id ) : ?>
		<div class="asc-user-search" role="search">
			<input type="hidden" name="<?php echo esc_attr( self::USER_SEARCH_PREVIOUS ); ?>" value="<?php echo esc_attr( $search ); ?>"<?php echo $form_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above. ?> />
<?php else : ?>
		<form method="get" action="<?php echo esc_url( AI_Site_Connector_Admin_Page::page_base_url() ); ?>" class="asc-user-search" role="search">
			<input type="hidden" name="page" value="<?php echo esc_attr( AI_Site_Connector_Admin_Page::PAGE_SLUG ); ?>" />
			<input type="hidden" name="tab" value="<?php echo esc_attr( $tab ); ?>" />
			<?php foreach ( $hidden as $name => $value ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>" />
			<?php endforeach; ?>
<?php endif; ?>
			<p>
				<label for="<?php echo esc_attr( $field_id ); ?>"><?php esc_html_e( 'Find another user', 'ai-site-connector' ); ?></label>
				<input type="search" id="<?php echo esc_attr( $field_id ); ?>" name="<?php echo esc_attr( self::USER_SEARCH_PARAM ); ?>" value="<?php echo esc_attr( $search ); ?>" class="regular-text" aria-describedby="<?php echo esc_attr( $describedby ); ?>"<?php echo $form_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above. ?> />
				<button type="submit" class="button"<?php if ( '' !== $form_id ) : ?> name="<?php echo esc_attr( self::USER_SEARCH_BUTTON ); ?>" value="1" formnovalidate data-asc-submit-plain<?php echo $form_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above. ?><?php endif; ?>><?php esc_html_e( 'Search users', 'ai-site-connector' ); ?></button>
			</p>
<?php if ( '' !== $status ) : ?>
			<p class="asc-user-search-status" id="<?php echo esc_attr( $field_id . '-status' ); ?>" role="status"><?php echo esc_html( $status ); ?></p>
<?php endif; ?>
			<p class="description" id="<?php echo esc_attr( $field_id . '-help' ); ?>">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %d: most users a search adds to the list. */
						_n(
							'The user list shows AI users and users holding connector Application Passwords. Search by login, email or display name to add up to %d other user.',
							'The user list shows AI users and users holding connector Application Passwords. Search by login, email or display name to add up to %d other users.',
							AI_Site_Connector_User_Manager::PICKER_SEARCH_LIMIT,
							'ai-site-connector'
						),
						AI_Site_Connector_User_Manager::PICKER_SEARCH_LIMIT
					)
				);
				?>
			</p>
		<?php echo '' !== $form_id ? '</div>' : '</form>'; ?>

		<?php
	}

	/**
	 * What a "Find another user" search found (R29UX-01): the users it adds
	 * to a picker, asked of the database with the picker's own search
	 * (list_candidate_users()) so collation rules agree, one row past
	 * PICKER_SEARCH_LIMIT to tell "exactly the limit" from "more".
	 *
	 * @param string $search Search term.
	 * @return array {
	 *     @type string $search     Trimmed term.
	 *     @type int    $matched    Users the picker adds (at most the limit).
	 *     @type bool   $more       More users match than the picker adds.
	 *     @type int[]  $manageable IDs among them whose passwords the current
	 *                              admin may manage (manageable_users()).
	 *     @type int    $hit        The only manageable match, to preselect;
	 *                              0 when none, several, or past the limit.
	 * }
	 */
	public static function user_search_result( $search ) {
		$search = trim( (string) $search );
		$result = array(
			'search'     => $search,
			'matched'    => 0,
			'more'       => false,
			'manageable' => array(),
			'hit'        => 0,
		);
		if ( '' === $search ) {
			return $result;
		}
		$limit = AI_Site_Connector_User_Manager::PICKER_SEARCH_LIMIT;
		$ids   = array_map(
			'intval',
			(array) get_users(
				array(
					'search'         => '*' . $search . '*',
					'search_columns' => array( 'user_login', 'user_email', 'display_name' ),
					'fields'         => 'ID',
					'orderby'        => 'login',
					'order'          => 'ASC',
					'number'         => $limit + 1,
				)
			)
		);
		$result['more']       = count( $ids ) > $limit;
		$ids                  = array_slice( $ids, 0, $limit );
		$result['matched']    = count( $ids );
		$result['manageable'] = array_values(
			array_filter(
				$ids,
				static function ( $id ) {
					return AI_Site_Connector_Application_Passwords::may_manage_target( $id );
				}
			)
		);
		if ( 1 === count( $result['manageable'] ) && ! $result['more'] ) {
			$result['hit'] = (int) $result['manageable'][0];
		}
		return $result;
	}

	/**
	 * The status line for a user search (R29UX-01).
	 *
	 * @param array $result user_search_result(), plus 'selected' => true when
	 *                      the caller preselected its hit.
	 * @return string Plain text; empty without a search term.
	 */
	public static function user_search_status( array $result ) {
		$search = isset( $result['search'] ) ? (string) $result['search'] : '';
		if ( '' === $search ) {
			return '';
		}
		$matched = (int) $result['matched'];
		$listed  = count( (array) $result['manageable'] );
		$hidden  = $matched - $listed;
		if ( 0 === $matched ) {
			/* translators: %s: user search term. */
			return sprintf( __( 'No user matches “%s”.', 'ai-site-connector' ), $search );
		}
		if ( 0 === $listed ) {
			$text = sprintf(
				/* translators: 1: user search term, 2: number of matching users. */
				_n(
					'“%1$s” matches %2$d user, but you may not manage that user’s Application Passwords, so it is not listed.',
					'“%1$s” matches %2$d users, but you may not manage their Application Passwords, so none is listed.',
					$matched,
					'ai-site-connector'
				),
				$search,
				$matched
			);
		} elseif ( ! empty( $result['selected'] ) ) {
			/* translators: %s: user search term. */
			$text = sprintf( __( '“%s” matches 1 user you may manage, selected in the list below.', 'ai-site-connector' ), $search );
		} else {
			$text = sprintf(
				/* translators: 1: user search term, 2: number of matching users added to the list. */
				_n(
					'“%1$s” matches %2$d user, added to the list below.',
					'“%1$s” matches %2$d users, added to the list below.',
					$listed,
					'ai-site-connector'
				),
				$search,
				$listed
			);
		}
		if ( $hidden > 0 && $listed > 0 ) {
			$text .= ' ' . sprintf(
				/* translators: %d: number of matching users the admin may not manage. */
				_n(
					'%d more matching user is not listed because you may not manage that user’s Application Passwords.',
					'%d more matching users are not listed because you may not manage their Application Passwords.',
					$hidden,
					'ai-site-connector'
				),
				$hidden
			);
		}
		if ( ! empty( $result['more'] ) ) {
			$text .= ' ' . sprintf(
				/* translators: %d: most users a search adds to the list. */
				_n(
					'Only the first %d matching user is shown; refine the search to find the others.',
					'Only the first %d matching users are shown; refine the search to find the others.',
					AI_Site_Connector_User_Manager::PICKER_SEARCH_LIMIT,
					'ai-site-connector'
				),
				AI_Site_Connector_User_Manager::PICKER_SEARCH_LIMIT
			);
		}
		return $text;
	}

	/**
	 * The users whose Application Passwords the current admin may manage
	 * (R25SEC-02, R26UX-02), for every user picker that leads to
	 * authorize_target(). Side-effect free: no audit entry.
	 *
	 * @param array $users Candidate users (WP_User or objects with an ID).
	 * @return array Re-indexed list.
	 */
	public static function manageable_users( array $users ) {
		return array_values(
			array_filter(
				$users,
				static function ( $u ) {
					return AI_Site_Connector_Application_Passwords::may_manage_target( (int) $u->ID );
				}
			)
		);
	}

	/**
	 * Effective-access preview (#124). Read-only, so a plain GET form.
	 *
	 * @param array $users Candidate users.
	 */
	private static function render_access_preview( array $users ) {
		// R25SEC-02: list only users whose passwords this admin may manage;
		// explain() refuses any other user_id in the URL.
		$users = array_values(
			array_filter(
				$users,
				static function ( $u ) {
					return AI_Site_Connector_Application_Passwords::may_manage_target( (int) $u->ID );
				}
			)
		);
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
			<form method="get" action="<?php echo esc_url( AI_Site_Connector_Admin_Page::page_base_url() . '#asc-access-preview' ); ?>">
				<input type="hidden" name="page" value="<?php echo esc_attr( AI_Site_Connector_Admin_Page::PAGE_SLUG ); ?>" />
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
							<input type="text" id="asc-ap-route" name="asc_route" class="regular-text" aria-describedby="asc-ap-route-desc" placeholder="/wp/v2/posts/123" value="<?php echo esc_attr( $route ); ?>" />
							<p class="description" id="asc-ap-route-desc"><?php esc_html_e( 'Only for "Another REST route", for example a WordPress core route an agent calls directly.', 'ai-site-connector' ); ?></p>
						</td></tr>
					<tr><th><label for="asc-ap-post"><?php esc_html_e( 'Post ID (optional)', 'ai-site-connector' ); ?></label></th>
						<td>
							<input type="number" min="0" id="asc-ap-post" name="asc_post" class="small-text" aria-describedby="asc-ap-post-desc" value="<?php echo $post_id ? esc_attr( (string) $post_id ) : ''; ?>" />
							<p class="description" id="asc-ap-post-desc"><?php esc_html_e( 'Checks access to one post, for operations that take a post.', 'ai-site-connector' ); ?></p>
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
}
