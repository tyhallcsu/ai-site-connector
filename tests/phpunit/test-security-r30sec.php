<?php
/**
 * R30SEC-01: AI clients (AI credentials and OAuth Bearer AI clients) never
 * get other users' email, login name, real name, nickname, registration
 * date or Gravatar hash from core's /wp/v2/users or XML-RPC wp.getUsers,
 * and core's user search cannot match an email or login name for them.
 * R31QA-01: XML-RPC wp.getUsers never sorts by login name or email for them.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class SecurityR30SecTest extends TestCase {

	const USER   = 7;
	const OTHER  = 9;
	const ISSUER = 'https://auth.example.test';

	/** @var array<string, mixed> Option values get_option() returns. */
	private $options = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once __DIR__ . '/fixtures/wp-user-stub.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-permissions.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-meta.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-resolver.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-discovery.php';
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		$GLOBALS['asc_ut_user_meta'] = array();
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['wp_rest_auth_cookie'] );

		$user     = new \WP_User();
		$user->ID = self::USER;
		WP_Mock::userFunction( 'wp_get_current_user', array( 'return' => $user ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => self::USER ) );
		WP_Mock::userFunction( 'get_userdata', array( 'return' => false ) );
		WP_Mock::userFunction( 'get_current_blog_id', array( 'return' => 1 ) );
		WP_Mock::passthruFunction( 'wp_unslash' );
		// R33SEC-02: OTHER is a public author, so its name and slug stand.
		WP_Mock::userFunction( 'current_user_can', array( 'return' => false ) );
		WP_Mock::userFunction( 'get_post_types', array( 'return' => array( 'post' => 'post' ) ) );
		WP_Mock::userFunction( 'count_user_posts', array( 'return' => 1 ) );
		$options = &$this->options;
		WP_Mock::userFunction(
			'get_option',
			array(
				'return' => function ( $name, $fallback = false ) use ( &$options ) {
					return array_key_exists( $name, $options ) ? $options[ $name ] : $fallback;
				},
			)
		);
	}

	protected function tearDown(): void {
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['wp_rest_auth_cookie'], $GLOBALS['asc_ut_user_meta'] );
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		WP_Mock::tearDown();
	}

	/** Sign this PHP request in as an OAuth Bearer AI client. */
	private function ai_client(): void {
		WP_Mock::onFilter( 'ai_site_connector_oauth_authorization_servers' )->with( array() )->reply( array( self::ISSUER ) );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer TEST_FAKE_TOKEN';
		$this->assertTrue( \AI_Site_Connector_Permissions::is_ai_request() );
	}

	/** Sign this PHP request in with an Application Password the plugin minted. */
	private function ai_app_password(): void {
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'test-fake-uuid', 'app_id' => \AI_Site_Connector_Permissions::PLUGIN_APP_ID ) );
		$this->assertTrue( \AI_Site_Connector_Permissions::is_ai_request() );
	}

	private static function wp_user( int $id ): \WP_User {
		$user     = new \WP_User();
		$user->ID = $id;
		return $user;
	}

	/** A user as core's users controller prepares it for context=edit. */
	private function edit_context_user( int $id = self::OTHER ): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'id'              => $id,
				'username'        => 'jdoe',
				'name'            => 'Jane Doe',
				'first_name'      => 'Jane',
				'last_name'       => 'Doe',
				'email'           => 'jane@example.test',
				'url'             => 'https://jane.example.test',
				'nickname'        => 'jdoe',
				'slug'            => 'jdoe-slug',
				'registered_date' => '2020-01-02T03:04:05+00:00',
				'roles'           => array( 'editor' ),
				'avatar_urls'     => array( '96' => 'https://secure.gravatar.com/avatar/' . md5( 'jane@example.test' ) . '?s=96' ),
			)
		);
	}

	public function test_register_hooks_filters_core_user_responses_and_queries(): void {
		$p = \AI_Site_Connector_Permissions::class;
		WP_Mock::expectFilterAdded( 'rest_prepare_user', array( $p, 'strip_user_pii' ), PHP_INT_MAX, 3 );
		WP_Mock::expectFilterAdded( 'rest_user_query', array( $p, 'restrict_core_user_search' ), PHP_INT_MAX, 2 );
		WP_Mock::expectFilterAdded( 'xmlrpc_prepare_user', array( $p, 'strip_xmlrpc_user_pii' ), PHP_INT_MAX, 3 );
		$p::register_hooks();
		WP_Mock::assertHooksAdded();
		$this->addToAssertionCount( 1 );
	}

	public function test_ai_client_gets_no_user_email_or_login(): void {
		foreach ( array( 'ai_client', 'ai_app_password' ) as $sign_in ) {
			$this->$sign_in();
			$data = \AI_Site_Connector_Permissions::strip_user_pii( $this->edit_context_user(), self::wp_user( self::OTHER ) )->get_data();
			foreach ( array( 'username', 'email', 'first_name', 'last_name', 'nickname', 'registered_date', 'avatar_urls' ) as $field ) {
				$this->assertArrayNotHasKey( $field, $data, $sign_in . ': ' . $field );
			}
			$this->assertSame( 'Jane Doe', $data['name'] );
			$this->assertSame( 'jdoe-slug', $data['slug'] );
			$this->assertSame( array( 'editor' ), $data['roles'] );
			$this->assertStringNotContainsString( 'jane@example.test', (string) wp_json_encode_stub( $data ) );
			unset( $_SERVER['HTTP_AUTHORIZATION'] );
			\AI_Site_Connector_App_Password_Resolver::reset_cache();
		}
	}

	public function test_ai_client_keeps_its_own_record(): void {
		$this->ai_client();
		$own = $this->edit_context_user( self::USER );
		$this->assertSame( $own->get_data(), \AI_Site_Connector_Permissions::strip_user_pii( $own, self::wp_user( self::USER ) )->get_data() );
		$this->assertSame( $own->get_data(), \AI_Site_Connector_Permissions::strip_user_pii( $this->edit_context_user( self::USER ) )->get_data(), 'id from the data when no WP_User' );
	}

	public function test_cookie_session_still_sees_what_core_allows(): void {
		$res = $this->edit_context_user();
		$this->assertSame( $res->get_data(), \AI_Site_Connector_Permissions::strip_user_pii( $this->edit_context_user(), self::wp_user( self::OTHER ) )->get_data() );
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'test-fake-uuid', 'app_id' => 'other-app' ) );
		$this->assertFalse( \AI_Site_Connector_Permissions::is_ai_request() );
		$this->assertSame( $res->get_data(), \AI_Site_Connector_Permissions::strip_user_pii( $this->edit_context_user(), self::wp_user( self::OTHER ) )->get_data() );
	}

	public function test_non_response_input_passes_through(): void {
		$this->ai_client();
		$error = new \WP_Error( 'x', 'y' );
		$this->assertSame( $error, \AI_Site_Connector_Permissions::strip_user_pii( $error ) );
	}

	public function test_ai_search_never_matches_email_or_login(): void {
		$this->ai_client();
		$p = \AI_Site_Connector_Permissions::class;
		// list_users: core sets no search_columns, so WP_User_Query would pick user_email for an "@".
		$args = $p::restrict_core_user_search( array( 'search' => '*jane@example.test*', 'number' => 10 ) );
		$this->assertSame( array( 'ID', 'user_nicename', 'display_name' ), $args['search_columns'] );
		$this->assertSame( 10, $args['number'] );
		// Asked-for columns are narrowed, never widened back to email or login.
		$args = $p::restrict_core_user_search( array( 'search' => '*jane*', 'search_columns' => array( 'user_email', 'display_name', 'user_login' ) ) );
		$this->assertSame( array( 'display_name' ), $args['search_columns'] );
		$args = $p::restrict_core_user_search( array( 'search' => '*jane*', 'search_columns' => array( 'user_email' ) ) );
		$this->assertSame( array( 'ID', 'user_nicename', 'display_name' ), $args['search_columns'] );
		// WordPress 5.6 core: user_login is in the non-list_users set.
		$args = $p::restrict_core_user_search( array( 'search' => '*jdoe*', 'search_columns' => array( 'ID', 'user_login', 'user_nicename', 'display_name' ) ) );
		$this->assertSame( array( 'ID', 'user_nicename', 'display_name' ), $args['search_columns'] );
	}

	public function test_ai_ordering_never_sorts_by_email_or_login(): void {
		$this->ai_client();
		$p = \AI_Site_Connector_Permissions::class;
		foreach ( array( 'user_email', 'email', 'user_login', 'login' ) as $orderby ) {
			$this->assertSame( 'display_name', $p::restrict_core_user_search( array( 'orderby' => $orderby ) )['orderby'], $orderby );
		}
		$this->assertSame( array( 'orderby' => 'registered' ), $p::restrict_core_user_search( array( 'orderby' => 'registered' ) ) );
	}

	public function test_search_is_untouched_for_cookie_sessions_and_empty_searches(): void {
		$p    = \AI_Site_Connector_Permissions::class;
		$args = array(
			'search'  => '*jane@example.test*',
			'orderby' => 'user_email',
		);
		$this->assertSame( $args, $p::restrict_core_user_search( $args ) );
		$this->ai_client();
		$this->assertSame( array( 'search' => '' ), $p::restrict_core_user_search( array( 'search' => '' ) ) );
		// Wildcards around a space still search (Codex review): restricted too.
		foreach ( array( '* *', '**' ) as $term ) {
			$args = $p::restrict_core_user_search(
				array(
					'search'         => $term,
					'search_columns' => array( 'user_login' ),
				)
			);
			$this->assertSame( array( 'ID', 'user_nicename', 'display_name' ), $args['search_columns'], $term );
		}
		$this->assertSame( array( 'number' => 5 ), $p::restrict_core_user_search( array( 'number' => 5 ) ) );
		$this->assertSame( 'x', $p::restrict_core_user_search( 'x' ) );
	}

	/** A user as core's wp_xmlrpc_server::_prepare_user() builds it. */
	private function xmlrpc_user( int $id = self::OTHER ): array {
		return array(
			'user_id'      => (string) $id,
			'username'     => 'jdoe',
			'first_name'   => 'Jane',
			'last_name'    => 'Doe',
			'registered'   => '20200102T03:04:05',
			'bio'          => 'Bio',
			'email'        => 'jane@example.test',
			'nickname'     => 'jdoe',
			'nicename'     => 'jdoe-slug',
			'url'          => 'https://jane.example.test',
			'display_name' => 'Jane Doe',
			'roles'        => array( 'editor' ),
		);
	}

	public function test_xmlrpc_user_loses_email_and_login_for_ai_credentials(): void {
		$this->ai_app_password();
		$out = \AI_Site_Connector_Permissions::strip_xmlrpc_user_pii( $this->xmlrpc_user(), self::wp_user( self::OTHER ), array() );
		foreach ( array( 'username', 'email', 'first_name', 'last_name', 'nickname', 'registered' ) as $field ) {
			$this->assertArrayNotHasKey( $field, $out, $field );
		}
		$this->assertSame( 'Jane Doe', $out['display_name'] );
		$this->assertSame( 'jdoe-slug', $out['nicename'] );
		$this->assertSame( array( 'editor' ), $out['roles'] );
	}

	public function test_xmlrpc_user_is_untouched_for_own_profile_and_other_sign_ins(): void {
		$this->assertSame( $this->xmlrpc_user(), \AI_Site_Connector_Permissions::strip_xmlrpc_user_pii( $this->xmlrpc_user(), self::wp_user( self::OTHER ) ) );
		$this->ai_app_password();
		$own = $this->xmlrpc_user( self::USER );
		$this->assertSame( $own, \AI_Site_Connector_Permissions::strip_xmlrpc_user_pii( $own, self::wp_user( self::USER ) ), 'wp.getProfile keeps the caller\'s own data' );
		$this->assertSame( 'x', \AI_Site_Connector_Permissions::strip_xmlrpc_user_pii( 'x' ) );
	}

	/** Prepared query of core's wp_getUsers() (fields all_with_meta). */
	private static function get_users_query( string $orderby ): \WP_User_Query {
		require_once __DIR__ . '/fixtures/wp-user-query-pre-stub.php';
		$GLOBALS['wpdb'] = (object) array( 'users' => 'wp_users' );
		return new \WP_User_Query( array( 'fields' => 'all_with_meta' ), 'wp_users.ID', $orderby );
	}

	public function test_xmlrpc_get_users_never_sorts_by_login_or_email_for_ai_clients(): void {
		$this->ai_app_password();
		$p     = \AI_Site_Connector_Permissions::class;
		$cases = array(
			// get_users() default (no orderby in the wp.getUsers filter).
			'ORDER BY user_login ASC'                 => 'ORDER BY wp_users.display_name ASC',
			// orderby=email / orderby=login, order=DESC.
			'ORDER BY user_email DESC'                => 'ORDER BY wp_users.display_name DESC',
			'ORDER BY wp_users.user_login DESC'       => 'ORDER BY wp_users.display_name DESC',
			'ORDER BY user_registered ASC, USER_EMAIL ASC' => 'ORDER BY user_registered ASC, wp_users.display_name ASC',
			// Not login or email: untouched.
			'ORDER BY user_registered ASC'            => 'ORDER BY user_registered ASC',
			// R33SEC-02: the slug is hidden for non-authors, so not by slug either.
			'ORDER BY user_nicename ASC'              => 'ORDER BY wp_users.display_name ASC',
		);
		foreach ( $cases as $orderby => $expected ) {
			$p::watch_xmlrpc_get_authors( 'wp.getUsers' );
			$query = self::get_users_query( $orderby );
			$p::hide_xmlrpc_author_logins( $query );
			$this->assertSame( $expected, $query->query_orderby, $orderby );
			$this->assertSame( 'wp_users.ID', $query->query_fields, 'wp.getUsers keeps its SELECT list' );
		}
		// One query only: the next user query is untouched.
		$p::watch_xmlrpc_get_authors( 'wp.getUsers' );
		$p::hide_xmlrpc_author_logins( self::get_users_query( 'ORDER BY user_login ASC' ) );
		$next = self::get_users_query( 'ORDER BY user_login ASC' );
		$p::hide_xmlrpc_author_logins( $next );
		$this->assertSame( 'ORDER BY user_login ASC', $next->query_orderby );
	}

	public function test_xmlrpc_get_users_waits_for_its_own_query(): void {
		$this->ai_app_password();
		$p = \AI_Site_Connector_Permissions::class;
		$p::watch_xmlrpc_get_authors( 'wp.getUsers' );
		require_once __DIR__ . '/fixtures/wp-user-query-pre-stub.php';
		$GLOBALS['wpdb'] = (object) array( 'users' => 'wp_users' );
		$other           = new \WP_User_Query( array( 'fields' => 'ID' ), 'wp_users.ID', 'ORDER BY user_login ASC' );
		$p::hide_xmlrpc_author_logins( $other );
		$this->assertSame( 'ORDER BY user_login ASC', $other->query_orderby, 'another user query is not wp_getUsers()\' own' );
		$own = self::get_users_query( 'ORDER BY user_login ASC' );
		$p::hide_xmlrpc_author_logins( $own );
		$this->assertSame( 'ORDER BY wp_users.display_name ASC', $own->query_orderby );
	}

	public function test_xmlrpc_get_users_order_is_untouched_for_other_sign_ins_and_methods(): void {
		$p = \AI_Site_Connector_Permissions::class;
		// Not an AI client: core's order stands.
		$p::watch_xmlrpc_get_authors( 'wp.getUsers' );
		$query = self::get_users_query( 'ORDER BY user_login ASC' );
		$p::hide_xmlrpc_author_logins( $query );
		$this->assertSame( 'ORDER BY user_login ASC', $query->query_orderby );
		// An AI client, but another method.
		$this->ai_app_password();
		$p::watch_xmlrpc_get_authors( 'wp.getPosts' );
		$query = self::get_users_query( 'ORDER BY user_login ASC' );
		$p::hide_xmlrpc_author_logins( $query );
		$this->assertSame( 'ORDER BY user_login ASC', $query->query_orderby );
	}

	public function test_xmlrpc_get_authors_still_blanks_logins_and_sorts_by_id(): void {
		$this->ai_app_password();
		$p = \AI_Site_Connector_Permissions::class;
		$p::watch_xmlrpc_get_authors( 'wp.getAuthors' );
		require_once __DIR__ . '/fixtures/wp-user-query-pre-stub.php';
		$GLOBALS['wpdb'] = (object) array( 'users' => 'wp_users' );
		$query           = new \WP_User_Query( array( 'fields' => array( 'ID', 'user_login', 'display_name' ) ), 'wp_users.ID,wp_users.user_login,wp_users.display_name', 'ORDER BY user_login ASC' );
		$p::hide_xmlrpc_author_logins( $query );
		$this->assertSame( "wp_users.ID,CASE WHEN wp_users.ID = 7 THEN wp_users.user_login ELSE '' END AS user_login,CASE WHEN wp_users.ID <> 7 AND LOWER( TRIM( wp_users.display_name ) ) = LOWER( TRIM( wp_users.user_login ) ) THEN '' ELSE wp_users.display_name END AS display_name", $query->query_fields );
		$this->assertSame( 'ORDER BY wp_users.ID ASC', $query->query_orderby );
	}

	/** R57SEC-01: a customer as WooCommerce's /wc/v3/customers prepares it. */
	private function wc_customer( int $id = self::OTHER ): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'id'                 => $id,
				'date_created'       => '2020-01-02T03:04:05',
				'date_created_gmt'   => '2020-01-02T03:04:05',
				'email'              => 'jane@example.test',
				'first_name'         => 'Jane',
				'last_name'          => 'Doe',
				'role'               => 'administrator',
				'username'           => 'jdoe',
				'billing'            => array( 'email' => 'jane@example.test', 'phone' => '555-0100' ),
				'shipping'           => array( 'first_name' => 'Jane' ),
				'is_paying_customer' => false,
				'avatar_url'         => 'https://secure.gravatar.com/avatar/' . md5( 'jane@example.test' ),
				'meta_data'          => array( array( 'key' => 'nickname', 'value' => 'jdoe' ) ),
			)
		);
	}

	public function test_wc_customer_hooks_are_registered(): void {
		$p = \AI_Site_Connector_Permissions::class;
		WP_Mock::expectFilterAdded( 'woocommerce_rest_prepare_customer', array( $p, 'strip_wc_customer_pii' ), PHP_INT_MAX, 2 );
		WP_Mock::expectFilterAdded( 'woocommerce_rest_customer_query', array( $p, 'restrict_core_user_search' ), PHP_INT_MAX, 2 );
		$p::register_hooks();
		WP_Mock::assertHooksAdded();
		$this->addToAssertionCount( 1 );
	}

	public function test_ai_client_gets_no_wc_customer_personal_data(): void {
		$p    = \AI_Site_Connector_Permissions::class;
		$full = $this->wc_customer()->get_data();
		$this->assertSame( $full, $p::strip_wc_customer_pii( $this->wc_customer(), self::wp_user( self::OTHER ) )->get_data(), 'cookie session' );
		foreach ( array( 'ai_client', 'ai_app_password' ) as $sign_in ) {
			$this->$sign_in();
			$left = array( 'id' => self::OTHER, 'role' => 'administrator', 'is_paying_customer' => false );
			$this->assertSame( $left, $p::strip_wc_customer_pii( $this->wc_customer(), self::wp_user( self::OTHER ) )->get_data(), $sign_in );
			$this->assertSame( $left, $p::strip_wc_customer_pii( $this->wc_customer() )->get_data(), 'id from the data when no WP_User' );
			$this->assertSame( $this->wc_customer( self::USER )->get_data(), $p::strip_wc_customer_pii( $this->wc_customer( self::USER ), self::wp_user( self::USER ) )->get_data(), 'own record' );
			unset( $_SERVER['HTTP_AUTHORIZATION'] );
			\AI_Site_Connector_App_Password_Resolver::reset_cache();
		}
		$error = new \WP_Error( 'x', 'y' );
		$this->assertSame( $error, $p::strip_wc_customer_pii( $error ) );
	}

	/** WooCommerce turns ?email= into a search on user_email. */
	public function test_wc_customer_email_filter_never_matches_an_email(): void {
		$this->ai_client();
		$args = \AI_Site_Connector_Permissions::restrict_core_user_search( array( 'search' => 'jane@example.test', 'search_columns' => array( 'user_email' ), 'orderby' => 'display_name' ) );
		$this->assertNotContains( 'user_email', $args['search_columns'] );
		$this->assertNotSame( array(), $args['search_columns'] );
	}
}

/**
 * JSON-encode for assertions without core's wp_json_encode().
 *
 * @param mixed $data Data.
 * @return string|false
 */
function wp_json_encode_stub( $data ) {
	return json_encode( $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
}
