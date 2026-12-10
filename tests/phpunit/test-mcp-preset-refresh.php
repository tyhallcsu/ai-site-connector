<?php
/**
 * R4-06: Application Passwords saved with the "MCP (all tools)" preset
 * before 0.17.0 hold the preset's older expansion and cannot call the
 * round-3 MCP tools. The Credentials tab notice and its one-click action
 * re-expand the preset, but only on passwords whose scopes equal an older
 * expansion exactly: hand-edited scopes are never widened.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

/** Stops the admin handler at its redirect instead of exit. */
class Preset_Redirect extends \RuntimeException {
}

class MCPPresetRefreshTest extends TestCase {

	const USER_ID = 7;

	const LEGACY   = '00000000-0000-4000-8000-00000000000a';
	const EDITED   = '00000000-0000-4000-8000-00000000000b';
	const CURRENT  = '00000000-0000-4000-8000-00000000000c';
	const OPEN     = '00000000-0000-4000-8000-00000000000d';
	const COMBINED = '00000000-0000-4000-8000-00000000000e';

	/**
	 * The v0.16.1 expansion on a site with the post and book post types,
	 * dumped from MCP_Server::dispatched_scopes() at tag v0.16.1.
	 */
	const V0161_EXPANSION = array(
		'GET /ai-site-connector/v1/content/broken-links',
		'GET /ai-site-connector/v1/content/snapshots/*',
		'GET /ai-site-connector/v1/diagnostics/audit-log',
		'GET /ai-site-connector/v1/diagnostics/page-builder',
		'GET /ai-site-connector/v1/diagnostics/redirects',
		'GET /ai-site-connector/v1/diagnostics/rest-routes',
		'GET /ai-site-connector/v1/diagnostics/self-test',
		'GET /ai-site-connector/v1/diagnostics/site-report',
		'GET /ai-site-connector/v1/export/bundle',
		'GET /ai-site-connector/v1/export/content-inventory',
		'GET /ai-site-connector/v1/export/media-manifest',
		'GET /ai-site-connector/v1/export/page/*',
		'GET /ai-site-connector/v1/export/recent-changes',
		'GET /ai-site-connector/v1/export/site-manifest',
		'GET /ai-site-connector/v1/health',
		'GET /ai-site-connector/v1/me/capabilities',
		'GET /ai-site-connector/v1/media/audit',
		'GET /ai-site-connector/v1/media/duplicates',
		'GET /ai-site-connector/v1/plugins',
		'GET /ai-site-connector/v1/resolve-url',
		'GET /ai-site-connector/v1/site-info',
		'GET /ai-site-connector/v1/taxonomies',
		'GET /ai-site-connector/v1/terms',
		'GET /ai-site-connector/v1/themes',
		'GET /library/v1/books/*',
		'GET /wp/v2/posts/*',
		'POST /ai-site-connector/v1/cache/purge',
		'POST /ai-site-connector/v1/content/rollback',
		'POST /ai-site-connector/v1/content/search-replace',
		'POST /ai-site-connector/v1/content/trash',
		'POST /ai-site-connector/v1/content/update',
		'POST /ai-site-connector/v1/mcp',
		'POST /ai-site-connector/v1/media/metadata',
		'POST /ai-site-connector/v1/media/sideload',
		'POST /ai-site-connector/v1/media/upload',
		'POST /ai-site-connector/v1/redirects',
		'POST /ai-site-connector/v1/redirects/delete',
		'POST /library/v1/books/*',
		'POST /wp/v2/posts/*',
	);

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'content-batch', 'block-edit', 'integrations', 'network', 'extension-tools', 'rest-controller', 'mcp-server', 'app-password-meta', 'secret-box', 'admin-page', 'application-passwords' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-read-tools.php';
		$types = array(
			'post' => (object) array( 'name' => 'post', 'show_in_rest' => true, 'rest_base' => 'posts', 'rest_namespace' => 'wp/v2' ),
			'book' => (object) array( 'name' => 'book', 'show_in_rest' => true, 'rest_base' => 'books', 'rest_namespace' => 'library/v1' ),
		);
		WP_Mock::userFunction( 'get_post_types' )->andReturn( array_combine( array_keys( $types ), array_keys( $types ) ) );
		WP_Mock::userFunction( 'get_post_type_object' )->andReturnUsing(
			static function ( $pt ) use ( $types ) {
				return isset( $types[ $pt ] ) ? $types[ $pt ] : null;
			}
		);
		\AI_Site_Connector_Audit_Log::$recorded = array();
		$GLOBALS['asc_ut_user_meta']             = array();
		$GLOBALS['asc_ut_user_meta_writes']      = 0;
		$GLOBALS['wpdb']                         = new class() {
			public $usermeta = 'wp_usermeta';

			public function prepare( $query, ...$args ) {
				return vsprintf( str_replace( '%s', "'%s'", $query ), $args );
			}

			public function get_col( $query ) {
				$ids = array();
				foreach ( $GLOBALS['asc_ut_user_meta'] as $user_id => $meta ) {
					if ( isset( $meta[ \AI_Site_Connector_App_Password_Meta::META_KEY ] ) ) {
						$ids[] = (string) $user_id;
					}
				}
				return $ids;
			}
		};
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'], $GLOBALS['asc_ut_user_meta'], $GLOBALS['asc_ut_user_meta_writes'] );
		WP_Mock::tearDown();
	}

	/** @return array<int, array{method:string, route:string}> */
	private static function scopes( array $keys ) {
		$out = array();
		foreach ( $keys as $key ) {
			list( $method, $route ) = explode( ' ', $key, 2 );
			$out[]                  = array(
				'method' => $method,
				'route'  => $route,
			);
		}
		return $out;
	}

	/** @return string[] */
	private static function keys( array $scopes ) {
		$out = array();
		foreach ( $scopes as $scope ) {
			$out[] = $scope['method'] . ' ' . $scope['route'];
		}
		sort( $out );
		return $out;
	}

	private static function current() {
		return \AI_Site_Connector_MCP_Server::dispatched_scopes();
	}

	private static function seed() {
		$legacy = self::scopes( self::V0161_EXPANSION );
		$edited = $legacy;
		array_pop( $edited ); // Hand-edited: one scope removed.
		$combined   = $legacy;
		$combined[] = array(
			'method' => 'GET',
			'route'  => '/wp/v2/users/me',
		);
		$GLOBALS['asc_ut_user_meta'][ self::USER_ID ][ \AI_Site_Connector_App_Password_Meta::META_KEY ] = array(
			self::LEGACY   => array( 'scopes' => array_reverse( $legacy ), 'ip_allowlist' => array( '192.0.2.0/24' ) ),
			self::EDITED   => array( 'scopes' => $edited ),
			self::CURRENT  => array( 'scopes' => self::current() ),
			self::OPEN     => array( 'expires_at' => 1900000000 ),
			self::COMBINED => array( 'scopes' => $combined ),
		);
	}

	private static function stored( $uuid ) {
		return $GLOBALS['asc_ut_user_meta'][ self::USER_ID ][ \AI_Site_Connector_App_Password_Meta::META_KEY ][ $uuid ];
	}

	public function test_fixture_is_the_v0161_expansion_and_today_adds_exactly_the_recorded_routes(): void {
		$current = self::keys( self::current() );
		$this->assertSame( array(), array_values( array_diff( self::V0161_EXPANSION, $current ) ), 'a v0.16.1 scope is gone from today\'s preset' );
		$added = array();
		foreach ( \AI_Site_Connector_Admin_App_Passwords::mcp_preset_additions() as $keys ) {
			foreach ( $keys as $key ) {
				$added[] = str_replace( '{ns}', 'ai-site-connector/v1', $key );
			}
		}
		sort( $added );
		$this->assertSame( $added, array_values( array_diff( $current, self::V0161_EXPANSION ) ), 'mcp_preset_additions() must list every scope the preset gained since v0.16.1' );
	}

	public function test_older_expansion_is_detected_in_any_order(): void {
		$this->assertSame( '0.17.0', \AI_Site_Connector_Admin_App_Passwords::stale_mcp_preset_release( array_reverse( self::scopes( self::V0161_EXPANSION ) ) ) );
	}

	public function test_current_empty_and_hand_edited_scopes_are_not_stale(): void {
		$legacy = self::scopes( self::V0161_EXPANSION );
		$this->assertNull( \AI_Site_Connector_Admin_App_Passwords::stale_mcp_preset_release( self::current() ), 'current' );
		$this->assertNull( \AI_Site_Connector_Admin_App_Passwords::stale_mcp_preset_release( array() ), 'unrestricted' );
		$removed = $legacy;
		unset( $removed[3] );
		$this->assertNull( \AI_Site_Connector_Admin_App_Passwords::stale_mcp_preset_release( $removed ), 'scope removed by hand' );
		$added   = $legacy;
		$added[] = array(
			'method' => 'GET',
			'route'  => '/wp/v2/users/me',
		);
		$this->assertNull( \AI_Site_Connector_Admin_App_Passwords::stale_mcp_preset_release( $added ), 'preset combined with another scope' );
		$widened        = $legacy;
		$widened[0]['method'] = '*';
		$this->assertNull( \AI_Site_Connector_Admin_App_Passwords::stale_mcp_preset_release( $widened ), 'method edited by hand' );
		$this->assertNull( \AI_Site_Connector_Admin_App_Passwords::stale_mcp_preset_release( self::scopes( array( 'POST /ai-site-connector/v1/mcp' ) ) ), 'endpoint only' );
	}

	public function test_refresh_updates_only_the_older_expansion_and_keeps_its_other_extras(): void {
		self::seed();
		$before = $GLOBALS['asc_ut_user_meta'][ self::USER_ID ][ \AI_Site_Connector_App_Password_Meta::META_KEY ];

		$stale = \AI_Site_Connector_Admin_App_Passwords::stale_mcp_preset_passwords();
		$this->assertCount( 1, $stale );
		$this->assertSame( self::LEGACY, $stale[0]['uuid'] );
		$this->assertSame( self::USER_ID, $stale[0]['user_id'] );
		$this->assertSame( 9, $stale[0]['missing'] );

		$done = \AI_Site_Connector_Admin_App_Passwords::refresh_stale_mcp_preset_passwords();
		$this->assertCount( 1, $done );
		$this->assertSame( self::keys( self::current() ), self::keys( self::stored( self::LEGACY )['scopes'] ) );
		$this->assertSame( array( '192.0.2.0/24' ), self::stored( self::LEGACY )['ip_allowlist'] );
		foreach ( array( self::EDITED, self::CURRENT, self::OPEN, self::COMBINED ) as $uuid ) {
			$this->assertSame( $before[ $uuid ], self::stored( $uuid ), "{$uuid} must not change" );
		}
		$this->assertSame( 'app_password_preset_refreshed', \AI_Site_Connector_Audit_Log::$recorded[0][0] );
		$this->assertSame( array(), \AI_Site_Connector_Admin_App_Passwords::stale_mcp_preset_passwords(), 'a second run finds nothing' );
	}

	public function test_dry_run_writes_nothing(): void {
		self::seed();
		$before = $GLOBALS['asc_ut_user_meta'];
		$rows   = \AI_Site_Connector_Admin_App_Passwords::refresh_stale_mcp_preset_passwords( true );
		$this->assertCount( 1, $rows );
		$this->assertSame( $before, $GLOBALS['asc_ut_user_meta'] );
		$this->assertSame( 0, $GLOBALS['asc_ut_user_meta_writes'] );
		$this->assertSame( array(), \AI_Site_Connector_Audit_Log::$recorded );
	}

	public function test_admin_action_checks_capability_before_touching_anything(): void {
		self::seed();
		$before = $GLOBALS['asc_ut_user_meta'];
		WP_Mock::userFunction( 'current_user_can' )->with( 'manage_options' )->andReturn( false );
		WP_Mock::userFunction( 'wp_die' )->andReturnUsing(
			static function () {
				throw new Preset_Redirect( 'died' );
			}
		);
		try {
			\AI_Site_Connector_Admin_Page::handle_refresh_mcp_preset();
			$this->fail( 'handler did not stop' );
		} catch ( Preset_Redirect $e ) {
			$this->assertSame( 'died', $e->getMessage() );
		}
		$this->assertSame( $before, $GLOBALS['asc_ut_user_meta'] );
	}

	public function test_admin_action_verifies_its_nonce_then_refreshes(): void {
		self::seed();
		WP_Mock::userFunction( 'current_user_can' )->with( 'manage_options' )->andReturn( true );
		WP_Mock::userFunction( 'current_user_can' )->with( 'edit_user', self::USER_ID )->andReturn( true );
		WP_Mock::userFunction( 'check_admin_referer' )->once()->with( 'ai_site_connector_refresh_mcp_preset', \AI_Site_Connector_Admin_Page::NONCE_FIELD )->andReturn( 1 );
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 1 );
		WP_Mock::userFunction( 'set_transient' )->andReturn( true );
		WP_Mock::userFunction( 'admin_url' )->andReturn( 'https://example.com/wp-admin/tools.php' );
		WP_Mock::userFunction( 'add_query_arg' )->andReturn( 'https://example.com/wp-admin/tools.php?page=ai-site-connector&tab=credentials' );
		WP_Mock::userFunction( 'wp_safe_redirect' )->andReturnUsing(
			static function () {
				throw new Preset_Redirect( 'redirect' );
			}
		);
		try {
			\AI_Site_Connector_Admin_Page::handle_refresh_mcp_preset();
			$this->fail( 'handler did not redirect' );
		} catch ( Preset_Redirect $e ) {
			$this->assertSame( 'redirect', $e->getMessage() );
		}
		$this->assertSame( self::keys( self::current() ), self::keys( self::stored( self::LEGACY )['scopes'] ) );
		$this->assertCount( count( self::V0161_EXPANSION ) - 1, self::stored( self::EDITED )['scopes'], 'hand-edited password widened' );
	}

	public function test_credentials_notice_posts_the_refresh_action_with_its_nonce(): void {
		self::seed();
		WP_Mock::userFunction( 'current_user_can' )->with( 'manage_options' )->andReturn( true );
		WP_Mock::userFunction( 'current_user_can' )->with( 'edit_user', self::USER_ID )->andReturn( true );
		WP_Mock::userFunction( 'admin_url' )->andReturn( 'https://example.com/wp-admin/admin-post.php' );
		WP_Mock::userFunction( 'wp_create_nonce' )->with( 'ai_site_connector_refresh_mcp_preset' )->andReturn( 'TEST_FAKE_NONCE' );
		WP_Mock::userFunction( 'wp_referer_field' )->andReturn( '' );
		$m = new \ReflectionMethod( 'AI_Site_Connector_Admin_App_Passwords', 'render_stale_mcp_preset_notice' );
		if ( PHP_VERSION_ID < 80100 ) {
			$m->setAccessible( true );
		}
		ob_start();
		$m->invoke( null );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'value="ai_site_connector_refresh_mcp_preset"', $html );
		$this->assertStringContainsString( 'value="TEST_FAKE_NONCE"', $html );
		$this->assertStringContainsString( '1 Application Password was saved', $html );

		$GLOBALS['asc_ut_user_meta'] = array();
		ob_start();
		$m->invoke( null );
		$this->assertSame( '', (string) ob_get_clean(), 'no notice without stale passwords' );
	}
}
