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

	public static function allowed_roles() {
		$wp_roles = wp_roles();
		$allowed  = array();
		foreach ( $wp_roles->roles as $slug => $info ) {
			if ( in_array( $slug, array( 'administrator', 'editor', AI_SITE_CONNECTOR_OPERATOR_ROLE ), true ) ) {
				$allowed[ $slug ] = $info['name'];
			}
		}
		return $allowed;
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

	public static function list_candidate_users() {
		$users = get_users(
			array(
				'fields'  => array( 'ID', 'user_login', 'user_email', 'display_name' ),
				'orderby' => 'login',
				'order'   => 'ASC',
				'number'  => 200,
			)
		);
		return $users;
	}

	public static function is_administrator( $user_id ) {
		$user = get_userdata( (int) $user_id );
		return $user && in_array( 'administrator', (array) $user->roles, true );
	}
}
