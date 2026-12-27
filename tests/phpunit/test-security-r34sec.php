<?php
/**
 * R34SEC-01: AI clients cannot deactivate, update or delete this plugin
 * through core's /wp/v2/plugins route, which would switch off the kill
 * switch and every other connector control with it.
 *
 * R48SEC-01: so can't a restricted (expiring, scoped, IP- or site-pinned)
 * Application Password whose app_id is not this plugin's.
 *
 * R34QA-01: the R33SEC name and slug hiding in wp_list_users and
 * wp_list_revisions applies to AI clients only; WP-CLI (--user) and other
 * non-AI callers of the shared read tools see names and slugs.
 *
 * R34QA-02: is_public_author() runs one count_user_posts() query per
 * user per request, not one per helper call.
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
class SecurityR34SecTest extends TestCase {

	const USER   = 7;
	const ADMIN  = 1;
	const AUTHOR = 9;
	const NAMED  = 11;
	const ISSUER = 'https://auth.example.test';

	/** @var bool Whether the caller has list_users. */
	private $list_users = false;

	/** @var array<int, int> count_user_posts() calls by user ID. */
	private $post_counts = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		if ( ! defined( 'AI_SITE_CONNECTOR_BASENAME' ) ) {
			define( 'AI_SITE_CONNECTOR_BASENAME', 'ai-site-connector/ai-site-connector.php' );
		}
		require_once __DIR__ . '/fixtures/wp-user-stub.php';
		foreach ( array( 'idempotency', 'permissions', 'app-password-meta', 'app-password-resolver', 'discovery', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'block-edit', 'rest-controller', 'mcp-server' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-read-tools.php';
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		if ( method_exists( \AI_Site_Connector_Permissions::class, 'reset_public_author_memo' ) ) {
			\AI_Site_Connector_Permissions::reset_public_author_memo();
		}
		$GLOBALS['asc_ut_user_meta'] = array();
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['wp_rest_auth_cookie'] );

		$me          = self::user( self::USER, 'aiop', 'aiop', 'aiop' );
		$list_users  = &$this->list_users;
		$post_counts = &$this->post_counts;
		WP_Mock::userFunction( 'wp_get_current_user', array( 'return' => $me ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => self::USER ) );
		WP_Mock::userFunction(
			'get_userdata',
			array(
				'return' => function ( $id ) {
					return self::users()[ (int) $id ] ?? false;
				},
			)
		);
		WP_Mock::userFunction( 'get_current_blog_id', array( 'return' => 1 ) );
		WP_Mock::userFunction( 'get_option', array( 'return' => false ) );
		WP_Mock::passthruFunction( 'wp_unslash' );
		WP_Mock::userFunction(
			'current_user_can',
			array(
				'return' => function ( $cap ) use ( &$list_users ) {
					return 'list_users' === $cap ? $list_users : true;
				},
			)
		);
		WP_Mock::userFunction( 'get_post_types', array( 'return' => array( 'post' => 'post' ) ) );
		WP_Mock::userFunction(
			'count_user_posts',
			array(
				'return' => function ( $id ) use ( &$post_counts ) {
					$post_counts[ (int) $id ] = ( $post_counts[ (int) $id ] ?? 0 ) + 1;
					return self::AUTHOR === (int) $id ? '3' : '0';
				},
			)
		);
	}

	protected function tearDown(): void {
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['wp_rest_auth_cookie'], $GLOBALS['asc_ut_user_meta'] );
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		if ( method_exists( \AI_Site_Connector_Permissions::class, 'reset_public_author_memo' ) ) {
			\AI_Site_Connector_Permissions::reset_public_author_memo();
		}
		WP_Mock::tearDown();
	}

	private static function user( int $id, string $login, string $name, string $nicename ): \WP_User {
		$user                = new \WP_User();
		$user->ID            = $id;
		$user->user_login    = $login;
		$user->display_name  = $name;
		$user->user_nicename = $nicename;
		return $user;
	}

	/** @return array<int, \WP_User> */
	private static function users(): array {
		return array(
			self::USER   => self::user( self::USER, 'aiop', 'aiop', 'aiop' ),
			self::ADMIN  => self::user( self::ADMIN, 'siteboss', 'SiteBoss', 'siteboss' ),
			self::AUTHOR => self::user( self::AUTHOR, 'writer', 'writer', 'writer' ),
			self::NAMED  => self::user( self::NAMED, 'jdoe', 'Jane Doe', 'jdoe' ),
		);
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

	/**
	 * Refused as the connector itself (R34SEC-01), not only by the
	 * R35SEC-01 blanket plugin-management refusal.
	 *
	 * @param mixed  $res   Guard result.
	 * @param string $label Assertion label.
	 */
	private function assert_connector_refused( $res, string $label ): void {
		$this->assertInstanceOf( \WP_Error::class, $res, $label );
		$this->assertSame( 'ai_site_connector_plugin_protected', $res->get_error_code(), $label );
		$this->assertSame( 'connector_plugin_change', $res->get_error_data()['reason'], $label );
	}

	// --- R34SEC-01 -------------------------------------------------------

	/** @return array<int, array{0: string, 1: string}> Requests that would deactivate, update or delete the connector. */
	private static function connector_changes(): array {
		return array(
			array( 'PUT', '/wp/v2/plugins/ai-site-connector/ai-site-connector' ),
			array( 'POST', '/wp/v2/plugins/ai-site-connector/ai-site-connector' ),
			array( 'PATCH', '/wp/v2/plugins/ai-site-connector/ai-site-connector/' ),
			array( 'DELETE', '/wp/v2/plugins/ai-site-connector/ai-site-connector' ),
			array( 'put', '/WP/V2/Plugins/AI-Site-Connector/AI-Site-Connector' ),
			array( 'PUT', '/wp/v2/plugins/ai-site-connector/ai-site-connector.php' ),
			array( 'PUT', 'wp/v2/plugins/ai-site-connector%2Fai-site-connector' ),
		);
	}

	public function test_ai_client_cannot_change_the_connector_plugin(): void {
		$this->ai_client();
		$p = \AI_Site_Connector_Permissions::class;
		foreach ( self::connector_changes() as $case ) {
			$res = $p::require_no_connector_plugin_change( $case[1], $case[0] );
			$this->assert_connector_refused( $res, implode( ' ', $case ) );
			$this->assertSame( 403, $res->get_error_data()['status'] );
		}
	}

	public function test_plugin_param_cannot_point_another_route_at_the_connector(): void {
		$this->ai_client();
		$p = \AI_Site_Connector_Permissions::class;
		// A query or body plugin param outranks the path one in core.
		foreach ( array( 'ai-site-connector/ai-site-connector', 'AI-Site-Connector/ai-site-connector.php', ' /ai-site-connector/ai-site-connector/ ' ) as $plugin ) {
			$res = $p::require_no_connector_plugin_change( '/wp/v2/plugins/hello', 'PUT', array( 'plugin' => $plugin, 'status' => 'inactive' ) );
			$this->assert_connector_refused( $res, $plugin );
		}
		$this->assertFalse( $p::is_connector_plugin_change_request( '/wp/v2/plugins/hello', 'PUT', array( 'plugin' => 'hello' ) ) );
		$request = new \WP_REST_Request( 'PUT', '/wp/v2/plugins/hello' );
		$request->set_query_params( array( 'plugin' => 'ai-site-connector/ai-site-connector' ) );
		$request->set_body_params( array( 'status' => 'inactive' ) );
		$res = \AI_Site_Connector_REST_Controller::maybe_enforce_app_password_extras( null, null, $request );
		$this->assert_connector_refused( $res, 'rest gate' );
	}

	public function test_plugin_param_is_compared_as_core_sanitizes_it(): void {
		$this->ai_client();
		// Core: plugin_basename( sanitize_text_field( $plugin . '.php' ) ).
		WP_Mock::userFunction(
			'sanitize_text_field',
			array(
				'return' => static function ( $str ) {
					// Core's _sanitize_text_fields(): tags, line breaks, octets.
					$str = strip_tags( (string) $str ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Test double of core's tag stripping.
					$str = trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', $str ) );
					while ( preg_match( '/%[a-f0-9]{2}/i', $str ) ) {
						$str = (string) preg_replace( '/%[a-f0-9]{2}/i', '', $str );
					}
					return trim( $str );
				},
			)
		);
		WP_Mock::passthruFunction( 'plugin_basename' );
		$p = \AI_Site_Connector_Permissions::class;
		foreach ( array( 'ai-site-connector/<b>ai-site-connector</b>', '<i>ai-site-connector/ai-site-connector' ) as $plugin ) {
			$this->assert_connector_refused( $p::require_no_connector_plugin_change( '/wp/v2/plugins/hello', 'PUT', array( 'plugin' => $plugin ) ), $plugin );
		}
		$this->assert_connector_refused( $p::require_no_connector_plugin_change( '/wp/v2/plugins/ai-site-connector/<b>ai-site-connector', 'PUT' ), 'path form' );
		$this->assert_connector_refused( $p::require_no_connector_plugin_change( '/wp/v2/plugins/ai-site-connector/ai-site%41-connector', 'PUT' ), 'octet in the path' );
		$this->assert_connector_refused( $p::require_no_connector_plugin_change( "/wp/v2/plugins/hello\nworld", 'PUT', array( 'plugin' => 'ai-site-connector/ai-site-connector' ) ), 'line break in the path' );
		$this->assert_connector_refused( $p::require_no_connector_plugin_change( "/wp/v2/plugins/ai-site-connector/ai-site-connector\n", 'PUT' ), 'trailing line break' );
		$this->assertFalse( $p::is_connector_plugin_change_request( '/wp/v2/plugins/hello', 'PUT', array( 'plugin' => '<b>hello</b>' ) ) );
	}

	public function test_ai_app_password_cannot_change_the_connector_plugin(): void {
		$this->ai_app_password();
		$res = \AI_Site_Connector_Permissions::require_no_connector_plugin_change( '/wp/v2/plugins/ai-site-connector/ai-site-connector', 'PUT' );
		$this->assert_connector_refused( $res, 'app password' );
	}

	/** R48SEC-01: a restricted Application Password with another app_id cannot deactivate, update or delete the connector either. */
	public function test_restricted_app_password_cannot_change_the_connector_plugin(): void {
		WP_Mock::userFunction( 'get_user_meta', array( 'return' => array( 'test-fake-uuid' => array( 'expires_at' => time() + 3600 ) ) ) );
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'test-fake-uuid', 'app_id' => 'some-other-app' ) );
		$this->assertFalse( \AI_Site_Connector_Permissions::is_ai_request() );
		$p = \AI_Site_Connector_Permissions::class;
		foreach ( self::connector_changes() as $case ) {
			$res = $p::require_no_connector_plugin_change( $case[1], $case[0] );
			$this->assert_connector_refused( $res, implode( ' ', $case ) );
			$this->assertStringContainsString( 'restricted Application Passwords', $res->get_error_message() );
		}
		foreach ( array( 'GET', 'HEAD', 'OPTIONS' ) as $method ) {
			$this->assertNull( $p::require_no_connector_plugin_change( '/wp/v2/plugins/ai-site-connector/ai-site-connector', $method ), $method );
		}
	}

	/** R48SEC-01: an Application Password with no restrictions and another app_id may still manage the connector. */
	public function test_unrestricted_app_password_may_manage_the_connector_plugin(): void {
		WP_Mock::userFunction( 'get_user_meta', array( 'return' => array() ) );
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'test-fake-uuid', 'app_id' => 'some-other-app' ) );
		foreach ( self::connector_changes() as $case ) {
			$this->assertNull( \AI_Site_Connector_Permissions::require_no_connector_plugin_change( $case[1], $case[0] ), implode( ' ', $case ) );
		}
	}

	public function test_reads_stay_allowed_and_other_plugins_are_not_the_connector(): void {
		$this->ai_client();
		$p = \AI_Site_Connector_Permissions::class;
		foreach ( array( 'GET', 'HEAD', 'OPTIONS' ) as $method ) {
			$this->assertNull( $p::require_no_connector_plugin_change( '/wp/v2/plugins/ai-site-connector/ai-site-connector', $method ), $method );
		}
		// Other plugins are refused by default since R35SEC-01, but not as
		// the connector itself.
		foreach ( array( '/wp/v2/plugins/hello-dolly/hello', '/wp/v2/plugins/ai-site-connector-addon/ai-site-connector-addon' ) as $route ) {
			$this->assertFalse( $p::is_connector_plugin_change_request( $route, 'PUT' ), $route );
			$res = $p::require_no_connector_plugin_change( $route, 'PUT' );
			$this->assertInstanceOf( \WP_Error::class, $res, $route );
			$this->assertSame( 'plugin_management', $res->get_error_data()['reason'], $route );
		}
	}

	public function test_other_sign_ins_may_manage_the_connector_plugin(): void {
		foreach ( self::connector_changes() as $case ) {
			$this->assertNull( \AI_Site_Connector_Permissions::require_no_connector_plugin_change( $case[1], $case[0] ), implode( ' ', $case ) );
		}
	}

	public function test_rest_gate_refuses_deactivating_the_connector(): void {
		$this->ai_client();
		$request = new \WP_REST_Request( 'PUT', '/wp/v2/plugins/ai-site-connector/ai-site-connector' );
		$request->set_body_params( array( 'status' => 'inactive' ) );
		$res = \AI_Site_Connector_REST_Controller::maybe_enforce_app_password_extras( null, null, $request );
		$this->assert_connector_refused( $res, 'rest gate' );
		$this->assertNull( \AI_Site_Connector_REST_Controller::maybe_enforce_app_password_extras( null, null, new \WP_REST_Request( 'GET', '/wp/v2/plugins/ai-site-connector/ai-site-connector' ) ) );
	}

	// --- R34QA-01 --------------------------------------------------------

	/** @return object[] Revisions by USER, ADMIN, AUTHOR and NAMED. */
	private static function revisions(): array {
		$rows = array();
		foreach ( array( self::USER, self::ADMIN, self::AUTHOR, self::NAMED ) as $i => $author ) {
			$rows[] = (object) array(
				'ID'            => 100 + $i,
				'post_author'   => (string) $author,
				'post_date_gmt' => '2026-12-25 00:00:0' . $i,
				'post_name'     => '40-revision-v1',
				'post_title'    => 'T',
				'post_content'  => 'C',
				'post_excerpt'  => '',
			);
		}
		return $rows;
	}

	public function test_wp_list_revisions_names_every_reviser_for_non_ai_callers(): void {
		$names = array_column( \AI_Site_Connector_MCP_Read_Tools::revision_rows( self::revisions(), 4, false ), 'author_name', 'author' );
		$this->assertSame( 'SiteBoss', $names[ self::ADMIN ], 'WP-CLI --user and cookie sessions see the name' );
		$this->assertSame( 'Jane Doe', $names[ self::NAMED ] );
		$this->assertSame( array(), $this->post_counts, 'no author lookups for a non-AI caller' );
	}

	public function test_wp_list_revisions_still_hides_names_from_ai_clients(): void {
		$this->ai_client();
		$names = array_column( \AI_Site_Connector_MCP_Read_Tools::revision_rows( self::revisions(), 4, false ), 'author_name', 'author' );
		$this->assertSame( '', $names[ self::ADMIN ] );
		$this->assertSame( '', $names[ self::NAMED ] );
		$this->assertSame( 'writer', $names[ self::AUTHOR ] );
	}

	/** Run wp_list_users' row builder over ADMIN, AUTHOR, NAMED and USER. */
	private function list_users( array $args ): array {
		require_once __DIR__ . '/fixtures/wp-user-query-pre-stub.php';
		$users                   = self::users();
		\WP_User_Query::$results = array( $users[ self::ADMIN ], $users[ self::AUTHOR ], $users[ self::NAMED ], $users[ self::USER ] );
		WP_Mock::userFunction( 'count_many_users_posts', array( 'return' => array( self::AUTHOR => '3' ) ) );
		WP_Mock::userFunction(
			'get_author_posts_url',
			array(
				'return' => function ( $id, $nicename ) {
					return 'https://example.test/author/' . $nicename . '/';
				},
			)
		);
		$m = new \ReflectionMethod( 'AI_Site_Connector_MCP_Read_Tools', 'list_users' );
		if ( PHP_VERSION_ID < 80100 ) {
			$m->setAccessible( true );
		}
		$by = array();
		foreach ( $m->invoke( null, $args )->items as $row ) {
			$by[ $row['id'] ] = $row;
		}
		return $by;
	}

	public function test_wp_list_users_shows_names_and_slugs_to_non_ai_callers(): void {
		$this->list_users = true;
		$by               = $this->list_users( array( 'search' => 'boss' ) );
		$this->assertSame( \AI_Site_Connector_Permissions::AI_USER_SEARCH_COLUMNS, \WP_User_Query::$last['search_columns'], 'slug searchable, login and email still not' );
		$this->assertSame( array( 'SiteBoss', 'siteboss', 'https://example.test/author/siteboss/' ), array( $by[ self::ADMIN ]['name'], $by[ self::ADMIN ]['slug'], $by[ self::ADMIN ]['url'] ) );
		$this->assertSame( array( 'Jane Doe', 'jdoe' ), array( $by[ self::NAMED ]['name'], $by[ self::NAMED ]['slug'] ) );
	}

	public function test_wp_list_users_still_hides_them_from_ai_clients(): void {
		$this->ai_client();
		$this->list_users = true;
		$by               = $this->list_users( array( 'search' => 'boss' ) );
		$this->assertSame( \AI_Site_Connector_Permissions::AI_LIST_USERS_SEARCH_COLUMNS, \WP_User_Query::$last['search_columns'] );
		$this->assertSame( array( '', '', '' ), array( $by[ self::ADMIN ]['name'], $by[ self::ADMIN ]['slug'], $by[ self::ADMIN ]['url'] ) );
		$this->assertSame( array( 'Jane Doe', '' ), array( $by[ self::NAMED ]['name'], $by[ self::NAMED ]['slug'] ) );
	}

	// --- R34QA-02 --------------------------------------------------------

	public function test_public_author_lookup_runs_once_per_user(): void {
		$this->ai_client();
		$this->list_users = true;
		$p                = \AI_Site_Connector_Permissions::class;
		$users            = self::users();
		foreach ( array( self::ADMIN, self::AUTHOR, self::NAMED ) as $id ) {
			$p::strip_user_pii(
				new \WP_REST_Response(
					array(
						'id'   => $id,
						'name' => $users[ $id ]->display_name,
						'slug' => $users[ $id ]->user_nicename,
						'link' => '',
					)
				),
				$users[ $id ]
			);
			$p::strip_xmlrpc_user_pii(
				array(
					'user_id'      => (string) $id,
					'display_name' => $users[ $id ]->display_name,
					'nicename'     => $users[ $id ]->user_nicename,
				),
				$users[ $id ],
				array()
			);
		}
		// Ten revisions, all by the same reviser.
		$revisions = array_fill( 0, 10, self::revisions()[1] );
		\AI_Site_Connector_MCP_Read_Tools::revision_rows( $revisions, 10, false );
		$this->assertSame(
			array(
				self::ADMIN  => 1,
				self::AUTHOR => 1,
				self::NAMED  => 1,
			),
			$this->post_counts
		);
		$p::reset_public_author_memo();
		$this->assertTrue( $p::is_public_author( self::AUTHOR ) );
		$this->assertSame( 2, $this->post_counts[ self::AUTHOR ], 'reset forgets the memo' );
	}

	public function test_a_post_change_forgets_the_public_author_memo(): void {
		WP_Mock::expectActionAdded( 'clean_post_cache', array( \AI_Site_Connector_Permissions::class, 'reset_public_author_memo' ), 10, 0 );
		\AI_Site_Connector_Permissions::register_hooks();
		WP_Mock::assertHooksAdded();
		$this->addToAssertionCount( 1 );
	}
}
