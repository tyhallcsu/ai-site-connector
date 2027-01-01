<?php
/**
 * R17UX-01: the user pickers list AI users and connector-password holders
 * (however their logins sort) and reach other users only by search.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'creds: pickers list AI users and connector-password holders, others by search (R17UX-01)',
	function () {
		$suffix   = strtolower( wp_generate_password( 6, false ) );
		$ai_user  = wp_insert_user(
			array(
				'user_login' => 'zzzz_asc_it_ai_' . $suffix,
				'user_pass'  => wp_generate_password( 24 ),
				'user_email' => 'zzzz-asc-it-ai-' . $suffix . '@example.test',
				'role'       => AI_SITE_CONNECTOR_OPERATOR_ROLE,
			)
		);
		$customer = wp_insert_user(
			array(
				'user_login' => 'aaaa_asc_it_customer_' . $suffix,
				'user_pass'  => wp_generate_password( 24 ),
				'user_email' => 'aaaa-asc-it-customer-' . $suffix . '@example.test',
				'role'       => 'subscriber',
			)
		);
		$holder   = asc_it_user( 'editor' );
		asc_assert( is_int( $ai_user ) && is_int( $customer ), 'could not create fixtures' );
		try {
			$minted = AI_Site_Connector_Application_Passwords::create_for_user( $holder, 'asc-it-r17ux01' );
			asc_assert( is_array( $minted ), 'could not mint' );

			$ids = wp_list_pluck( AI_Site_Connector_User_Manager::list_candidate_users(), 'ID' );
			$ids = array_map( 'intval', $ids );
			asc_assert( in_array( $ai_user, $ids, true ), 'AI user missing from the picker' );
			asc_assert( ! in_array( $customer, $ids, true ), 'unrelated customer listed without a search' );

			asc_assert( in_array( $holder, AI_Site_Connector_User_Manager::credential_holder_ids(), true ), 'holder of a connector password not found' );

			$found = array_map( 'intval', wp_list_pluck( AI_Site_Connector_User_Manager::list_candidate_users( array(), 'asc_it_customer_' . $suffix ), 'ID' ) );
			asc_assert( in_array( $customer, $found, true ), 'search did not find the customer' );
			asc_assert( in_array( $ai_user, $found, true ), 'search dropped the AI user' );

			$pre = array_map( 'intval', wp_list_pluck( AI_Site_Connector_User_Manager::list_candidate_users( array( $customer ) ), 'ID' ) );
			asc_assert( in_array( $customer, $pre, true ), 'preselected user missing' );

			asc_assert( AI_Site_Connector_User_Manager::is_pickable( $customer ), 'existing user not pickable' );
			asc_assert( ! AI_Site_Connector_User_Manager::is_pickable( 0 ), 'user 0 pickable' );
		} finally {
			asc_it_delete_user( $ai_user );
			asc_it_delete_user( $customer );
			asc_it_delete_user( $holder );
		}
	}
);

asc_it(
	'creds: Search users keeps the Generate form and mints nothing (R61UX-03)',
	function () {
		$user     = asc_it_user( 'editor' );
		$other    = asc_it_user( 'subscriber' );
		$login    = get_userdata( $other )->user_login;
		$location = '';
		$redirect = static function ( $url ) use ( &$location ) {
			$location = $url;
			throw new RuntimeException( 'asc_r61ux03_redirect' );
		};
		// phpcs:disable WordPress.Security.NonceVerification -- Test fixture; the handler verifies the supplied nonce.
		$saved = array( $_GET, $_POST, $_REQUEST );
		add_filter( 'wp_redirect', $redirect, PHP_INT_MIN );
		try {
			$_POST    = array(
				'ai_find_user'            => '1',
				'ai_user_search'          => $login,
				'ai_user_search_previous' => '',
				'ai_user_id'              => (string) $user,
				'ai_app_name'             => 'Kept agent',
				'ai_expires_at'           => '2099-01-02T03:04',
				'ai_ip_allowlist'         => '192.0.2.0/24',
				'ai_scopes'               => array( 'GET:/wp/v2/posts' ),
				AI_Site_Connector_Admin_Page::NONCE_FIELD => wp_create_nonce( 'ai_site_connector_generate_password' ),
			);
			$_REQUEST = $_POST;
			try {
				AI_Site_Connector_Admin_App_Passwords::handle_generate_password();
			} catch ( RuntimeException $e ) {
				asc_assert_same( 'asc_r61ux03_redirect', $e->getMessage(), 'unexpected exception' );
			}
			parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $query );
			asc_assert_same( $login, isset( $query['ai_user_search'] ) ? $query['ai_user_search'] : null, 'search term in the redirect' );
			asc_assert_same( array(), WP_Application_Passwords::get_user_application_passwords( $user ), 'the search minted a password' );
			asc_assert_same( array(), WP_Application_Passwords::get_user_application_passwords( $other ), 'the search minted a password for the match' );

			$_GET = wp_slash( $query );
			$html = asc_it_render_admin_tab( 'credentials' );
			asc_assert( 1 === preg_match( '#<select id="ai_user_id".*?<option value="' . $other . '"\s+selected#s', $html ), 'the only match is not selected' );
			asc_assert( false !== strpos( $html, 'name="ai_app_name" value="Kept agent"' ), 'name lost' );
			asc_assert( false !== strpos( $html, 'name="ai_expires_at" value="2099-01-02T03:04"' ), 'expiry lost' );
			asc_assert( 1 === preg_match( '#<textarea id="ai_ip_allowlist"[^>]*>192\.0\.2\.0/24</textarea>#', $html ), 'IP allowlist lost' );
			asc_assert( 1 === preg_match( '#value="GET:/wp/v2/posts"\s+checked=\'checked\'#', $html ), 'scope lost' );
		} finally {
			remove_filter( 'wp_redirect', $redirect, PHP_INT_MIN );
			list( $_GET, $_POST, $_REQUEST ) = $saved;
			AI_Site_Connector_Admin_Form_State::take( 'generate' );
			asc_it_delete_user( $user );
			asc_it_delete_user( $other );
		}
		// phpcs:enable WordPress.Security.NonceVerification
	}
);

asc_it(
	'creds: searches with &, #, + and a space survive both search redirects (R62UX-01)',
	function () {
		$term     = 'Q&A #1 admin+ai@example.com';
		$location = '';
		$redirect = static function ( $url ) use ( &$location ) {
			$location = $url;
			throw new RuntimeException( 'asc_r62ux01_redirect' );
		};
		$handlers = array(
			'credentials' => array( 'ai_site_connector_generate_password', array( 'AI_Site_Connector_Admin_App_Passwords', 'handle_generate_password' ) ),
			'connection'  => array( 'ai_site_connector_live_signin_check', array( 'AI_Site_Connector_Admin_Connection', 'handle_live_signin_check' ) ),
		);
		// phpcs:disable WordPress.Security.NonceVerification -- Test fixture; the handlers verify the supplied nonce.
		$saved = array( $_GET, $_POST, $_REQUEST );
		add_filter( 'wp_redirect', $redirect, PHP_INT_MIN );
		try {
			foreach ( $handlers as $tab => $handler ) {
				$location = '';
				$_POST    = array(
					'ai_find_user'   => '1',
					'ai_user_search' => $term,
					AI_Site_Connector_Admin_Page::NONCE_FIELD => wp_create_nonce( $handler[0] ),
				);
				$_REQUEST = $_POST;
				try {
					call_user_func( $handler[1] );
				} catch ( RuntimeException $e ) {
					asc_assert_same( 'asc_r62ux01_redirect', $e->getMessage(), 'unexpected exception' );
				}
				asc_assert_same( null, wp_parse_url( $location, PHP_URL_FRAGMENT ), $tab . ': the term became a fragment' );
				parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $query );
				asc_assert_same( $term, isset( $query['ai_user_search'] ) ? $query['ai_user_search'] : null, $tab . ': search term in the redirect' );
				asc_assert_same( $tab, isset( $query['tab'] ) ? $query['tab'] : null, $tab . ': tab in the redirect' );
			}
		} finally {
			remove_filter( 'wp_redirect', $redirect, PHP_INT_MIN );
			list( $_GET, $_POST, $_REQUEST ) = $saved;
			AI_Site_Connector_Admin_Form_State::take( 'generate' );
			AI_Site_Connector_Admin_Page::consume_flash_public();
		}
		// phpcs:enable WordPress.Security.NonceVerification
	}
);
