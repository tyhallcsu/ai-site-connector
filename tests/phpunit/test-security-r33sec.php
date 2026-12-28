<?php
/**
 * R33SEC-01, R33SEC-02: AI clients never learn another user's login name
 * through a display name, slug or author URL that carries it. Core's
 * default display name is the login name and its default nicename is
 * sanitize_title() of it, so XML-RPC wp.getAuthors, wp_list_revisions,
 * core's /wp/v2/users, XML-RPC wp.getUsers and wp_list_users drop them for
 * users who are neither the caller nor a public author, and a list_users
 * search never matches the slug.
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
class SecurityR33SecTest extends TestCase {

	const USER   = 7;
	const ADMIN  = 1;
	const AUTHOR = 9;
	const NAMED  = 11;
	const ISSUER = 'https://auth.example.test';

	/** @var bool Whether the caller has list_users. */
	private $list_users = false;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once __DIR__ . '/fixtures/wp-user-stub.php';
		foreach ( array( 'idempotency', 'permissions', 'app-password-meta', 'app-password-resolver', 'discovery', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'block-edit', 'rest-controller', 'mcp-server' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-read-tools.php';
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		$GLOBALS['asc_ut_user_meta'] = array();
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['wp_rest_auth_cookie'] );

		$me         = self::user( self::USER, 'aiop', 'aiop', 'aiop' );
		$list_users = &$this->list_users;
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
				'return' => function ( $id ) {
					return self::AUTHOR === (int) $id ? '3' : '0';
				},
			)
		);
	}

	protected function tearDown(): void {
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['wp_rest_auth_cookie'], $GLOBALS['asc_ut_user_meta'] );
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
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

	/**
	 * ADMIN: default display name (the login, other case), no posts.
	 * AUTHOR: default display name, published posts (public anyway).
	 * NAMED: a display name of its own, no posts.
	 *
	 * @return array<int, \WP_User>
	 */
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

	/** A user as core's users controller prepares it (view context). */
	private static function rest_user( int $id ): \WP_REST_Response {
		$u = self::users()[ $id ];
		return new \WP_REST_Response(
			array(
				'id'          => $id,
				'name'        => $u->display_name,
				'url'         => '',
				'link'        => 'https://example.test/author/' . $u->user_nicename . '/',
				'slug'        => $u->user_nicename,
				'roles'       => array( 'editor' ),
				'description' => '',
			)
		);
	}

	/** A user as wp_xmlrpc_server::_prepare_user() builds it, R30SEC-01 fields already gone. */
	private static function xmlrpc_user( int $id ): array {
		$u = self::users()[ $id ];
		return array(
			'user_id'      => (string) $id,
			'bio'          => '',
			'nicename'     => $u->user_nicename,
			'url'          => '',
			'display_name' => $u->display_name,
			'roles'        => array( 'editor' ),
		);
	}

	public function test_rest_users_never_carry_a_non_author_login_for_list_users_ai_clients(): void {
		$this->ai_client();
		$this->list_users = true;
		$p                = \AI_Site_Connector_Permissions::class;
		$users            = self::users();
		$admin            = $p::strip_user_pii( self::rest_user( self::ADMIN ), $users[ self::ADMIN ] )->get_data();
		$this->assertArrayNotHasKey( 'name', $admin, 'default display name is the login (any case)' );
		$this->assertArrayNotHasKey( 'slug', $admin );
		$this->assertArrayNotHasKey( 'link', $admin );
		$this->assertStringNotContainsStringIgnoringCase( 'siteboss', (string) json_encode( $admin ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		$named = $p::strip_user_pii( self::rest_user( self::NAMED ), $users[ self::NAMED ] )->get_data();
		$this->assertSame( 'Jane Doe', $named['name'], 'a display name of its own stands' );
		$this->assertArrayNotHasKey( 'slug', $named );
		$this->assertArrayNotHasKey( 'link', $named );
		// No WP_User: looked up by id.
		$this->assertArrayNotHasKey( 'name', $p::strip_user_pii( self::rest_user( self::ADMIN ) )->get_data() );
		// Public authors and the client's own user: as core shows them.
		$this->assertSame( self::rest_user( self::AUTHOR )->get_data(), $p::strip_user_pii( self::rest_user( self::AUTHOR ), $users[ self::AUTHOR ] )->get_data() );
		$this->assertSame( self::rest_user( self::USER )->get_data(), $p::strip_user_pii( self::rest_user( self::USER ), $users[ self::USER ] )->get_data() );
	}

	public function test_rest_users_untouched_for_other_sign_ins(): void {
		$this->list_users = true;
		$users            = self::users();
		$this->assertSame( self::rest_user( self::ADMIN )->get_data(), \AI_Site_Connector_Permissions::strip_user_pii( self::rest_user( self::ADMIN ), $users[ self::ADMIN ] )->get_data() );
	}

	public function test_xmlrpc_users_never_carry_a_non_author_login(): void {
		$this->ai_app_password();
		$this->list_users = true;
		$p                = \AI_Site_Connector_Permissions::class;
		$users            = self::users();
		$admin            = $p::strip_xmlrpc_user_pii( self::xmlrpc_user( self::ADMIN ), $users[ self::ADMIN ], array() );
		$this->assertArrayNotHasKey( 'display_name', $admin );
		$this->assertArrayNotHasKey( 'nicename', $admin );
		$named = $p::strip_xmlrpc_user_pii( self::xmlrpc_user( self::NAMED ), $users[ self::NAMED ], array() );
		$this->assertSame( 'Jane Doe', $named['display_name'] );
		$this->assertArrayNotHasKey( 'nicename', $named );
		$this->assertSame( self::xmlrpc_user( self::AUTHOR ), $p::strip_xmlrpc_user_pii( self::xmlrpc_user( self::AUTHOR ), $users[ self::AUTHOR ], array() ) );
		$this->assertSame( self::xmlrpc_user( self::USER ), $p::strip_xmlrpc_user_pii( self::xmlrpc_user( self::USER ), $users[ self::USER ], array() ) );
	}

	public function test_xmlrpc_get_authors_blanks_display_names_that_are_logins(): void {
		$this->ai_app_password();
		$p = \AI_Site_Connector_Permissions::class;
		$p::watch_xmlrpc_get_authors( 'wp.getAuthors' );
		require_once __DIR__ . '/fixtures/wp-user-query-pre-stub.php';
		$GLOBALS['wpdb'] = (object) array( 'users' => 'wp_users' );
		$query           = new \WP_User_Query( array( 'fields' => array( 'ID', 'user_login', 'display_name' ) ), 'wp_users.ID,wp_users.user_login,wp_users.display_name', 'ORDER BY user_login ASC' );
		$p::hide_xmlrpc_author_logins( $query );
		$this->assertStringContainsString( "CASE WHEN wp_users.ID <> 7 AND LOWER( TRIM( wp_users.display_name ) ) = LOWER( TRIM( wp_users.user_login ) ) THEN '' ELSE wp_users.display_name END AS display_name", $query->query_fields );
		$this->assertStringNotContainsString( ',wp_users.display_name', $query->query_fields, 'no bare display_name column left' );
		$this->assertStringContainsString( "CASE WHEN wp_users.ID = 7 THEN wp_users.user_login ELSE '' END AS user_login", $query->query_fields );
	}

	public function test_list_users_search_never_matches_the_slug(): void {
		$this->ai_client();
		$p = \AI_Site_Connector_Permissions::class;
		$this->assertSame( array( 'ID', 'user_nicename', 'display_name' ), $p::restrict_core_user_search( array( 'search' => '*x*' ) )['search_columns'], 'without list_users: core\'s public-author set' );
		$this->list_users = true;
		$this->assertSame( array( 'ID', 'display_name' ), $p::restrict_core_user_search( array( 'search' => '*x*' ) )['search_columns'] );
		$this->assertSame( array( 'ID', 'display_name' ), $p::restrict_core_user_search( array( 'search' => '*x*', 'search_columns' => array( 'user_nicename' ) ) )['search_columns'] );
	}

	public function test_slug_lookups_and_unlimited_searches_only_match_public_authors(): void {
		$this->ai_client();
		$p     = \AI_Site_Connector_Permissions::class;
		$types = array( 'post' );
		foreach ( array( true, false ) as $full ) {
			$this->list_users = $full;
			// ?slug=GUESS (core: nicename__in) with or without include[].
			$args = $p::restrict_core_user_search(
				array(
					'include'      => array( self::ADMIN ),
					'nicename__in' => array( 'siteboss' ),
				)
			);
			$this->assertSame( $types, $args['has_published_posts'], 'slug lookup ' . ( $full ? 'with' : 'without' ) . ' list_users' );
			$this->assertSame( $types, $p::restrict_core_user_search( array( 'nicename' => 'siteboss' ) )['has_published_posts'] );
		}
		// who=authors (no has_published_posts from core) search without list_users.
		$this->list_users = false;
		$args             = $p::restrict_core_user_search(
			array(
				'search'         => '*siteboss*',
				'search_columns' => array( 'user_nicename' ),
				'capability'     => array( 'edit_posts' ),
			)
		);
		$this->assertSame( $types, $args['has_published_posts'] );
		$this->assertSame( array( 'user_nicename' ), $args['search_columns'], 'slugs of public authors stay searchable' );
		// Core's own public-author limit is kept as it is.
		$this->assertSame( array( 'page' ), $p::restrict_core_user_search( array( 'search' => '*x*', 'has_published_posts' => array( 'page' ) ) )['has_published_posts'] );
		// list_users: a search may reach every user (slug column gone), ordering by slug may not.
		$this->list_users = true;
		$this->assertArrayNotHasKey( 'has_published_posts', $p::restrict_core_user_search( array( 'search' => '*jane*' ) ) );
		$this->assertSame( 'display_name', $p::restrict_core_user_search( array( 'orderby' => 'user_nicename' ) )['orderby'] );
		$this->list_users = false;
		// Without list_users core limits the list to public authors
		// (has_published_posts), so slug ordering is kept there ...
		$limited = array(
			'orderby'             => 'user_nicename',
			'has_published_posts' => $types,
		);
		$this->assertSame( $limited, $p::restrict_core_user_search( $limited ), 'without list_users only public authors are listed' );
		// ... but who=authors sets no such limit, so neither slug nor name may order it.
		$this->assertSame( 'ID', $p::restrict_core_user_search( array( 'who' => 'authors', 'orderby' => 'user_nicename' ) )['orderby'] );
		$this->assertSame( 'ID', $p::restrict_core_user_search( array( 'who' => 'authors', 'orderby' => 'display_name' ) )['orderby'] );
	}

	public function test_slug_lookups_untouched_for_other_sign_ins(): void {
		$args = array( 'nicename__in' => array( 'siteboss' ) );
		$this->assertSame( $args, \AI_Site_Connector_Permissions::restrict_core_user_search( $args ) );
	}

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

	public function test_wp_list_revisions_names_no_non_author_without_list_users(): void {
		$this->ai_client();
		$rows  = \AI_Site_Connector_MCP_Read_Tools::revision_rows( self::revisions(), 4, false );
		$names = array_column( $rows, 'author_name', 'author' );
		$this->assertSame( 'aiop', $names[ self::USER ], 'own name' );
		$this->assertSame( '', $names[ self::ADMIN ], 'an admin\'s default display name is the login' );
		$this->assertSame( 'writer', $names[ self::AUTHOR ], 'a public author' );
		$this->assertSame( '', $names[ self::NAMED ], 'no list_users: no non-author name, as core\'s users route' );
	}

	public function test_wp_list_revisions_with_list_users_hides_only_login_names(): void {
		$this->ai_client();
		$this->list_users = true;
		$names            = array_column( \AI_Site_Connector_MCP_Read_Tools::revision_rows( self::revisions(), 4, false ), 'author_name', 'author' );
		$this->assertSame( '', $names[ self::ADMIN ] );
		$this->assertSame( 'Jane Doe', $names[ self::NAMED ] );
		$this->assertSame( 'writer', $names[ self::AUTHOR ] );
	}

	public function test_wp_list_users_hides_non_author_slugs_and_login_names(): void {
		$this->ai_client();
		require_once __DIR__ . '/fixtures/wp-user-query-pre-stub.php';
		$this->list_users        = true;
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
		$out = $m->invoke( null, array( 'search' => 'boss' ) );
		$this->assertSame( array( 'ID', 'display_name' ), \WP_User_Query::$last['search_columns'], 'list_users search stays off the slug' );
		// R56SEC-01: the search runs on the masked display name, not core's column.
		$this->assertArrayNotHasKey( 'search', \WP_User_Query::$last );
		$this->assertSame(
			array(
				'search'  => '*boss*',
				'columns' => array( 'ID', 'display_name' ),
			),
			\WP_User_Query::$last[ \AI_Site_Connector_Permissions::AI_MASKED_NAME_QUERY_VAR ]
		);
		$by = array();
		foreach ( $out->items as $row ) {
			$by[ $row['id'] ] = $row;
		}
		$this->assertSame( array( '', '', '' ), array( $by[ self::ADMIN ]['name'], $by[ self::ADMIN ]['slug'], $by[ self::ADMIN ]['url'] ) );
		$this->assertSame( array( 'Jane Doe', '', '' ), array( $by[ self::NAMED ]['name'], $by[ self::NAMED ]['slug'], $by[ self::NAMED ]['url'] ) );
		$this->assertSame( array( 'writer', 'writer', 'https://example.test/author/writer/' ), array( $by[ self::AUTHOR ]['name'], $by[ self::AUTHOR ]['slug'], $by[ self::AUTHOR ]['url'] ) );
		$this->assertSame( array( 'aiop', 'aiop' ), array( $by[ self::USER ]['name'], $by[ self::USER ]['slug'] ), 'own user' );
		$this->assertStringNotContainsStringIgnoringCase( 'siteboss', (string) json_encode( $out->items ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
	}

	/** A $wpdb double: prepare() quotes like core, esc_like() escapes like core. */
	private static function wpdb(): void {
		$GLOBALS['wpdb'] = new class() {
			public $users = 'wp_users';
			public $posts = 'wp_posts';
			public function prepare( $query, ...$args ) {
				return vsprintf(
					str_replace( '%s', "'%s'", $query ),
					array_map( 'addslashes', $args )
				);
			}
			public function esc_like( $text ) {
				return addcslashes( $text, '_%\\' );
			}
		};
		WP_Mock::userFunction(
			'get_posts_by_author_sql',
			array(
				'return' => "WHERE ( ( post_type = 'post' AND ( post_status = 'publish' ) ) )",
			)
		);
	}

	/** The masked display name the R56SEC-01 queries match and sort on. */
	const MASKED = "( CASE WHEN wp_users.ID <> 7 AND CAST( LOWER( TRIM( wp_users.display_name ) ) AS BINARY ) = CAST( LOWER( TRIM( wp_users.user_login ) ) AS BINARY ) AND NOT EXISTS ( SELECT 1 FROM wp_posts WHERE ( ( post_type = 'post' AND ( post_status = 'publish' ) ) ) AND wp_posts.post_author = wp_users.ID ) THEN '' ELSE wp_users.display_name END )";

	public function test_core_list_users_search_and_order_run_on_the_masked_name(): void {
		$this->ai_client();
		$this->list_users = true;
		require_once __DIR__ . '/fixtures/wp-user-query-pre-stub.php';
		self::wpdb();
		$p    = \AI_Site_Connector_Permissions::class;
		$args = $p::restrict_core_user_search(
			array(
				'search'  => '*ad_*',
				'orderby' => 'display_name',
			)
		);
		// Core never sees the search, so it never matches the raw display_name.
		$this->assertArrayNotHasKey( 'search', $args );
		$this->assertSame(
			array(
				'search'  => '*ad_*',
				'columns' => array( 'ID', 'display_name' ),
			),
			$args[ $p::AI_MASKED_NAME_QUERY_VAR ]
		);
		$this->assertFalse( $args['cache_results'], 'the masked SQL reads posts: no user-query cache' );
		$query = new \WP_User_Query( $args, 'wp_users.*', 'ORDER BY display_name ASC' );
		$p::mask_login_name_query( $query );
		$this->assertSame( 'WHERE 1=1 AND (' . self::MASKED . " LIKE '%ad\\\\_%')", $query->query_where, 'esc_like()d, then quoted; no ID clause for a non-numeric term' );
		$this->assertSame( 'ORDER BY ' . self::MASKED . ' ASC', $query->query_orderby );

		// A slug or login sort falls back to the masked name too.
		$args  = $p::restrict_core_user_search( array( 'orderby' => 'user_login' ) );
		$query = new \WP_User_Query( $args, 'wp_users.*', 'ORDER BY display_name DESC' );
		$p::mask_login_name_query( $query );
		$this->assertSame( array(), $args[ $p::AI_MASKED_NAME_QUERY_VAR ] );
		$this->assertSame( 'WHERE 1=1', $query->query_where, 'no search: no condition' );
		$this->assertSame( 'ORDER BY ' . self::MASKED . ' DESC', $query->query_orderby );
	}

	public function test_masked_search_keeps_core_wildcard_rules(): void {
		$this->ai_client();
		$this->list_users = true;
		require_once __DIR__ . '/fixtures/wp-user-query-pre-stub.php';
		self::wpdb();
		$p     = \AI_Site_Connector_Permissions::class;
		$where = static function ( string $search, array $columns ) use ( $p ): string {
			$query = new \WP_User_Query( $p::restrict_core_user_search( array( 'search' => $search, 'search_columns' => $columns ) ) );
			$p::mask_login_name_query( $query );
			return $query->query_where;
		};
		$this->assertSame( 'WHERE 1=1 AND (' . self::MASKED . " LIKE 'Jane Doe')", $where( 'Jane Doe', array( 'display_name' ) ), 'no wildcard: exact match' );
		$this->assertSame( 'WHERE 1=1 AND (' . self::MASKED . " LIKE '%doe')", $where( '*doe', array( 'display_name' ) ) );
		$this->assertSame( 'WHERE 1=1 AND (' . self::MASKED . " LIKE 'jane%')", $where( 'jane*', array( 'display_name' ) ) );
		// MySQL casts '1abc' to 1: a term that is not all digits never
		// reaches the ID column, or it would match user 1 (asc-flake56).
		$this->assertSame( 'WHERE 1=1 AND (' . self::MASKED . " LIKE '%1abc%')", $where( '*1abc*', array( 'ID', 'display_name' ) ) );
		$this->assertSame( "WHERE 1=1 AND (wp_users.ID = '12' OR " . self::MASKED . " LIKE '%12%')", $where( '*12*', array( 'ID', 'display_name' ) ) );
		// An ID-only search never touches a name: core runs it as it is.
		$args = $p::restrict_core_user_search(
			array(
				'search'         => '1',
				'search_columns' => array( 'ID' ),
			)
		);
		$this->assertSame( '1', $args['search'] );
		$this->assertSame( array(), $args[ $p::AI_MASKED_NAME_QUERY_VAR ] );
	}

	public function test_masked_query_untouched_without_list_users_or_for_other_sign_ins(): void {
		$p    = \AI_Site_Connector_Permissions::class;
		$args = array(
			'search'  => '*ad*',
			'orderby' => 'display_name',
		);
		$this->list_users = true;
		$this->assertSame( $args, $p::restrict_core_user_search( $args ), 'cookie session: core as it is' );
		$this->ai_client();
		$this->list_users = false;
		$out              = $p::restrict_core_user_search( $args );
		$this->assertSame( '*ad*', $out['search'], 'without list_users only public authors are searched' );
		$this->assertArrayNotHasKey( $p::AI_MASKED_NAME_QUERY_VAR, $out );
		// A query without the var keeps core's SQL.
		require_once __DIR__ . '/fixtures/wp-user-query-pre-stub.php';
		$query = new \WP_User_Query( array(), 'wp_users.*', 'ORDER BY display_name ASC' );
		$p::mask_login_name_query( $query );
		$this->assertSame( 'ORDER BY display_name ASC', $query->query_orderby );
		$this->assertSame( 'WHERE 1=1', $query->query_where );
	}

	public function test_xmlrpc_get_users_orders_by_the_masked_name(): void {
		$this->ai_app_password();
		$this->list_users = true;
		require_once __DIR__ . '/fixtures/wp-user-query-pre-stub.php';
		self::wpdb();
		$p = \AI_Site_Connector_Permissions::class;
		$p::watch_xmlrpc_get_authors( 'wp.getUsers' );
		$query = new \WP_User_Query( array( 'fields' => 'all_with_meta' ), 'wp_users.*', 'ORDER BY user_login ASC' );
		$p::hide_xmlrpc_author_logins( $query );
		$this->assertSame( 'ORDER BY ' . self::MASKED . ' ASC', $query->query_orderby );
		$this->assertFalse( $query->query_vars['cache_results'] );
	}
}
