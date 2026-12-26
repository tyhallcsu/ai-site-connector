<?php
/**
 * AI/service user creation and lookup helpers.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_User_Manager {

	const META_KEY_AI_USER = 'ai_site_connector_managed';

	/**
	 * Roles the plugin lets the wizard, REST and WP-CLI give an AI user.
	 *
	 * @return array<string, string> Role slug => translated role name.
	 */
	public static function allowed_roles() {
		$wp_roles = wp_roles();
		$allowed  = array();
		foreach ( $wp_roles->roles as $slug => $info ) {
			if ( in_array( $slug, array( 'administrator', 'editor', AI_SITE_CONNECTOR_OPERATOR_ROLE ), true ) ) {
				$allowed[ $slug ] = self::role_label( $slug, isset( $info['name'] ) ? (string) $info['name'] : '' );
			}
		}
		return $allowed;
	}

	/**
	 * A role's display name in the current locale (R34UX-01).
	 *
	 * Core roles go through translate_user_role(), as wp_dropdown_roles()
	 * does. The AI Site Operator name is stored by add_role() in the
	 * locale active at activation and translate_user_role() only knows
	 * the 'default' text domain, so it is translated from the plugin's
	 * own domain instead.
	 *
	 * @param string $slug        Role slug.
	 * @param string $stored_name Name as stored in wp_roles(); empty to look it up.
	 * @return string Plain text (escape on output). The slug when the role is unknown.
	 */
	public static function role_label( $slug, $stored_name = '' ) {
		$slug = (string) $slug;
		if ( AI_SITE_CONNECTOR_OPERATOR_ROLE === $slug ) {
			return __( 'AI Site Operator', 'ai-site-connector' );
		}
		if ( '' === $stored_name && function_exists( 'wp_roles' ) ) {
			$wp_roles = wp_roles();
			if ( isset( $wp_roles->role_names[ $slug ] ) ) {
				$stored_name = (string) $wp_roles->role_names[ $slug ];
			} elseif ( isset( $wp_roles->roles[ $slug ]['name'] ) ) {
				$stored_name = (string) $wp_roles->roles[ $slug ]['name'];
			}
		}
		return '' === $stored_name ? $slug : translate_user_role( $stored_name );
	}

	/**
	 * Allowed roles the current caller may give a new user (R24SEC-01).
	 *
	 * Like core's user-new.php and the REST users controller, giving a
	 * new user a role needs promote_users and a role from
	 * get_editable_roles(). A custom role with manage_options and
	 * create_users but not those could otherwise create an Administrator.
	 * WP-CLI runs as the shell owner and keeps every allowed role.
	 *
	 * @return array<string, string> Role slug => label, may be empty.
	 */
	public static function assignable_roles() {
		$allowed = self::allowed_roles();
		if ( self::is_cli() ) {
			return $allowed;
		}
		if ( ! current_user_can( 'promote_users' ) ) {
			return array();
		}
		$roles = array_intersect_key( $allowed, self::editable_roles() );
		if ( self::limited_to_operator_role() ) {
			$roles = array_intersect_key( $roles, array( AI_SITE_CONNECTOR_OPERATOR_ROLE => true ) );
		}
		return $roles;
	}

	/**
	 * Whether the current caller may only give new AI users the operator
	 * role (R26UX-01).
	 *
	 * On multisite core maps edit_user to do_not_allow for anyone without
	 * manage_network_users, so the only users a site administrator may
	 * mint Application Passwords for are the ones whose sole grant is the
	 * AI Site Operator role (the carve-out in
	 * AI_Site_Connector_Application_Passwords::may_manage_target()). An
	 * Editor or Administrator made here would be a user the Credentials tab
	 * then refuses and hides. WP-CLI keeps every allowed role.
	 *
	 * @return bool
	 */
	public static function limited_to_operator_role() {
		if ( self::is_cli() || ! function_exists( 'is_multisite' ) || ! is_multisite() ) {
			return false;
		}
		return ! current_user_can( 'manage_network_users' );
	}

	/**
	 * Roles core lets the current user give (get_editable_roles()).
	 *
	 * @return array<string, mixed>
	 */
	private static function editable_roles() {
		if ( ! function_exists( 'get_editable_roles' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
		}
		return get_editable_roles();
	}

	/**
	 * Error code for an email or display name longer than its users table
	 * column (R37UX-01, R38QA-01): user_email is VARCHAR(100) and
	 * display_name is VARCHAR(250). wp_insert_user() checks neither, so the
	 * insert would fail with a database error.
	 *
	 * R39QA-02: measures the value wp_insert_user() will store, not the
	 * value passed in. It runs pre_user_email and pre_user_display_name,
	 * whose kses and _wp_specialchars callbacks turn '&' into '&amp;', and
	 * then unslashes the result, so a value under the limit that core
	 * lengthens past it is refused here too.
	 *
	 * @param string $email   Sanitized email.
	 * @param string $display Sanitized display name.
	 * @return string 'user_email_too_long', 'display_name_too_long' or ''.
	 */
	public static function length_error( $email, $display ) {
		if ( mb_strlen( self::stored_value( 'pre_user_email', $email ) ) > 100 ) {
			return 'user_email_too_long';
		}
		if ( mb_strlen( self::stored_value( 'pre_user_display_name', $display ) ) > 250 ) {
			return 'display_name_too_long';
		}
		return '';
	}

	/**
	 * The value wp_insert_user() stores for a users table field: it runs
	 * the field's pre_user_* filter, then wp_unslash() on the result
	 * (stripslashes() for a string).
	 *
	 * @param string $hook  Core filter, such as pre_user_email.
	 * @param string $value Value passed to wp_insert_user().
	 * @return string
	 */
	private static function stored_value( $hook, $value ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- core's own filter, applied to measure what core stores.
		return stripslashes( (string) apply_filters( $hook, (string) $value ) );
	}

	/**
	 * Whether this request runs under WP-CLI.
	 *
	 * @return bool
	 */
	private static function is_cli() {
		return defined( 'WP_CLI' ) && WP_CLI;
	}

	/**
	 * Whether the current caller may create user accounts (R18SEC-02).
	 *
	 * WP-CLI runs as the shell owner, often with no current user, so it is
	 * trusted as before. Every other caller needs create_users: on
	 * multisite core maps it to do_not_allow for a site administrator
	 * unless the network allows site admins to add new users, and a user
	 * made here exists network-wide.
	 *
	 * @return bool
	 */
	public static function current_user_may_create() {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return true;
		}
		return current_user_can( 'create_users' );
	}

	/**
	 * Create a dedicated AI/service user.
	 *
	 * @param array $args {
	 *   @type string $username Required.
	 *   @type string $email    Required.
	 *   @type string $role     Required.
	 *   @type string $display  Optional display name.
	 * }
	 * @return int|WP_Error User ID on success.
	 */
	public static function create_user( $args ) {
		$args = wp_parse_args(
			$args,
			array(
				'username' => 'ai-agent',
				'email'    => '',
				'role'     => AI_SITE_CONNECTOR_OPERATOR_ROLE,
				'display'  => __( 'AI Agent', 'ai-site-connector' ),
			)
		);

		if ( ! self::current_user_may_create() ) {
			return new WP_Error( 'forbidden_create_users', __( 'You are not allowed to create user accounts on this site.', 'ai-site-connector' ) );
		}

		$username = sanitize_user( $args['username'], true );
		$email    = sanitize_email( $args['email'] );
		$role     = sanitize_key( $args['role'] );
		$display  = sanitize_text_field( $args['display'] );

		if ( empty( $username ) ) {
			return new WP_Error( 'invalid_username', __( 'A valid username is required.', 'ai-site-connector' ) );
		}
		if ( empty( $email ) || ! is_email( $email ) ) {
			return new WP_Error( 'invalid_email', __( 'A valid email address is required.', 'ai-site-connector' ) );
		}
		// R37UX-01 / R38QA-01: wp_insert_user() checks neither length and the
		// users table refuses a longer value, so every caller (wizard,
		// WP-CLI) gets a refusal tied to the field instead of a database error.
		$too_long = self::length_error( $email, $display );
		if ( 'user_email_too_long' === $too_long ) {
			return new WP_Error( 'user_email_too_long', __( 'The email address is too long. Use 100 characters or fewer.', 'ai-site-connector' ) );
		}
		if ( 'display_name_too_long' === $too_long ) {
			return new WP_Error( 'display_name_too_long', __( 'The display name is too long. Use 250 characters or fewer.', 'ai-site-connector' ) );
		}
		if ( username_exists( $username ) ) {
			return new WP_Error(
				'username_exists',
				sprintf(
					/* translators: 1: requested username, 2: a free alternative. */
					__( 'A user named "%1$s" already exists. Choose another username (for example "%2$s"), or generate an Application Password for the existing user on the Credentials tab.', 'ai-site-connector' ),
					$username,
					self::suggest_username( $username )
				)
			);
		}
		if ( email_exists( $email ) ) {
			return new WP_Error( 'email_exists', __( 'A user with that email address already exists.', 'ai-site-connector' ) );
		}
		$allowed = self::allowed_roles();
		if ( ! isset( $allowed[ $role ] ) ) {
			return new WP_Error( 'invalid_role', __( 'Selected role is not permitted by AI Site Connector.', 'ai-site-connector' ) );
		}
		// R24SEC-01: like core's edit_user(), giving the new user a role
		// needs promote_users and a role from get_editable_roles().
		if ( ! self::is_cli() ) {
			if ( ! current_user_can( 'promote_users' ) ) {
				return new WP_Error( 'forbidden_promote_users', __( 'You are not allowed to give user accounts a role on this site.', 'ai-site-connector' ) );
			}
			if ( ! isset( self::editable_roles()[ $role ] ) ) {
				return new WP_Error(
					'forbidden_role',
					sprintf(
						/* translators: %s: role name, such as Administrator. */
						__( 'You are not allowed to give a user the %s role.', 'ai-site-connector' ),
						$allowed[ $role ]
					)
				);
			}
			// R26UX-01: on multisite a site administrator could never mint
			// an Application Password for any other role.
			if ( AI_SITE_CONNECTOR_OPERATOR_ROLE !== $role && self::limited_to_operator_role() ) {
				return new WP_Error(
					'forbidden_role_multisite',
					sprintf(
						/* translators: 1: role name, such as Editor, 2: AI Site Operator role name. */
						__( 'You are not allowed to give an AI user the %1$s role on this network: the Credentials tab can only manage Application Passwords of %2$s users for site administrators. Choose %2$s, or ask a network administrator to create the user.', 'ai-site-connector' ),
						$allowed[ $role ],
						self::role_label( AI_SITE_CONNECTOR_OPERATOR_ROLE )
					)
				);
			}
		}

		$password = wp_generate_password( 32, true, true );
		$user_id  = wp_insert_user(
			array(
				'user_login'   => $username,
				'user_email'   => $email,
				'user_pass'    => $password,
				'display_name' => $display,
				'role'         => $role,
			)
		);

		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		update_user_meta( $user_id, self::META_KEY_AI_USER, 1 );

		AI_Site_Connector_Audit_Log::record(
			'ai_user_created',
			array(
				'target_user_id' => (int) $user_id,
				'message'        => sprintf( 'AI user "%s" (id=%d) created with role "%s".', $username, $user_id, $role ),
			)
		);

		return (int) $user_id;
	}

	/**
	 * First free login of the form $base, $base-2, $base-3... (UX-32), so a
	 * second run of the Setup Wizard is prefilled with a username that will
	 * not collide.
	 *
	 * @param string        $base   Preferred login.
	 * @param callable|null $exists Taken check; defaults to username_exists().
	 * @return string
	 */
	public static function suggest_username( $base = 'ai-agent', $exists = null ) {
		$base = sanitize_user( (string) $base, true );
		if ( '' === $base ) {
			$base = 'ai-agent';
		}
		$base   = preg_replace( '/-\d+$/', '', $base );
		$exists = is_callable( $exists ) ? $exists : 'username_exists';
		for ( $i = 1; $i <= 100; $i++ ) {
			$candidate = 1 === $i ? $base : $base . '-' . $i;
			if ( ! call_user_func( $exists, $candidate ) ) {
				return $candidate;
			}
		}
		return $base . '-' . strtolower( wp_generate_password( 6, false, false ) );
	}

	/**
	 * Example address for the wizard's Email field (UX-32): the site admin
	 * email with a "+login" tag, which most mail providers deliver to the
	 * same inbox while WordPress treats it as a distinct, unused address.
	 *
	 * @param string $login       Suggested login.
	 * @param string $admin_email Site admin email.
	 * @return string '' when the admin email is not usable.
	 */
	public static function suggest_email( $login, $admin_email ) {
		$admin_email = (string) $admin_email;
		$at          = strrpos( $admin_email, '@' );
		if ( false === $at || 0 === $at ) {
			return '';
		}
		$local = substr( $admin_email, 0, $at );
		$plus  = strpos( $local, '+' );
		if ( false !== $plus ) {
			$local = substr( $local, 0, $plus );
		}
		$tag = preg_replace( '/[^a-z0-9-]+/', '', strtolower( (string) $login ) );
		return $local . ( '' !== $tag ? '+' . $tag : '' ) . substr( $admin_email, $at );
	}

	/** Most users a "Find a user" search adds to a picker (R17UX-01). */
	const PICKER_SEARCH_LIMIT = 50;

	/** Most credential holders read for the Credentials list (R17UX-01). */
	const CREDENTIAL_HOLDER_LIMIT = 200;

	/**
	 * Users for the admin user pickers (R17UX-01).
	 *
	 * Always the AI users (AI_Site_Connector_Onboarding::ai_user_ids()) and
	 * the IDs passed in (a preselected or posted user, users holding
	 * connector passwords), plus up to PICKER_SEARCH_LIMIT users matching
	 * $search by login, email or display name. Never "the first N users by
	 * login", which dropped AI users on sites with many customers and
	 * filled the pickers with unrelated accounts. Only users of the current
	 * site are returned (get_users() defaults to the current blog).
	 *
	 * @param int[]  $include Extra user IDs to include.
	 * @param string $search  Optional search term.
	 * @return object[] Users with ID, user_login, user_email and display_name, sorted by login.
	 */
	public static function list_candidate_users( array $include = array(), $search = '' ) {
		$fields = array( 'ID', 'user_login', 'user_email', 'display_name' );
		$ids    = array_map( 'intval', array_merge( AI_Site_Connector_Onboarding::ai_user_ids(), $include ) );
		$ids    = array_values(
			array_unique(
				array_filter(
					$ids,
					static function ( $id ) {
						return $id > 0;
					}
				)
			)
		);
		$users  = array();
		if ( $ids ) {
			// Never call get_users() with an empty include: that means every user.
			$users = (array) get_users(
				array(
					'include' => $ids,
					'fields'  => $fields,
					'orderby' => 'login',
					'order'   => 'ASC',
					'number'  => count( $ids ),
				)
			);
		}
		$search = trim( (string) $search );
		if ( '' !== $search ) {
			$found = (array) get_users(
				array(
					'search'         => '*' . $search . '*',
					'search_columns' => array( 'user_login', 'user_email', 'display_name' ),
					'fields'         => $fields,
					'orderby'        => 'login',
					'order'          => 'ASC',
					'number'         => self::PICKER_SEARCH_LIMIT,
				)
			);
			$users = array_merge( $users, $found );
		}
		$by_id = array();
		foreach ( $users as $user ) {
			$by_id[ (int) $user->ID ] = $user;
		}
		$users = array_values( $by_id );
		usort(
			$users,
			static function ( $a, $b ) {
				return strcmp( (string) $a->user_login, (string) $b->user_login );
			}
		);
		return $users;
	}

	/**
	 * IDs of users of this site holding an Application Password minted by
	 * this plugin (app_id ai-site-connector) or restriction extras, for the
	 * "Existing Application Passwords" list (R17UX-01). Bounded.
	 *
	 * @return int[]
	 */
	public static function credential_holder_ids() {
		$ids = get_users(
			array(
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Bounded admin-only lookup.
				'meta_query' => array(
					'relation' => 'OR',
					array(
						'key'     => AI_Site_Connector_App_Password_Meta::CORE_PASSWORDS_KEY,
						'value'   => '"ai-site-connector"',
						'compare' => 'LIKE',
					),
					array(
						'key'     => AI_Site_Connector_App_Password_Meta::META_KEY,
						'compare' => 'EXISTS',
					),
				),
				'number'     => self::CREDENTIAL_HOLDER_LIMIT,
				'fields'     => 'ID',
			)
		);
		$ids = array_values( array_unique( array_map( 'intval', (array) $ids ) ) );
		sort( $ids );
		return $ids;
	}

	/**
	 * May the admin pickers offer this user? Any existing user of the
	 * current site; on multisite, members of this site only, like the
	 * get_users() lists the pickers are built from (R17UX-01).
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function is_pickable( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || ! get_userdata( $user_id ) ) {
			return false;
		}
		return ! is_multisite() || is_user_member_of_blog( $user_id );
	}

	public static function is_administrator( $user_id ) {
		$user = get_userdata( (int) $user_id );
		return $user && in_array( 'administrator', (array) $user->roles, true );
	}
}
