<?php
/**
 * Review of PR #491, round 1 (R33SEC-01): the audit-log read tool (REST
 * /diagnostics/audit-log, MCP wp_audit_log) blanks another actor's
 * actor_login for an AI client (R31SEC-01) but still returns actor_name,
 * the actor's display name, which by core's default IS the login name.
 * So an AI client reads another user's login straight from actor_name,
 * the very leak R33SEC-01 closes on every other surface.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

require_once __DIR__ . '/fixtures/wp-user-stub.php';

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class ReviewPr491R1Test extends TestCase {

	/** The unit bootstrap stubs AI_Site_Connector_Audit_Log; the real one loads under this name. */
	const REAL = 'ASC_Test_Real_Audit_Log_Review491R1';

	const USER   = 7;
	const OTHER  = 9;
	const ISSUER = 'https://auth.example.test';

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once __DIR__ . '/fixtures/wp-user-stub.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-permissions.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-meta.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-resolver.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-discovery.php';
		self::load_real_class();
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		$GLOBALS['asc_ut_user_meta'] = array();
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['wp_rest_auth_cookie'] );

		$GLOBALS['wpdb'] = new class() {
			public $prefix = 'wp_';
			public function prepare( $query, ...$args ) {
				return $query;
			}
			public function esc_like( $text ) {
				return $text;
			}
			public function get_var( $query ) {
				return '1';
			}
			public function get_results( $query ) {
				return array(
					(object) array(
						'id'             => 1,
						'created_at'     => '2026-12-25 00:00:00',
						'action'         => 'asc_ut_action',
						'tool'           => 'asc_ut_tool',
						'status'         => 'success',
						'actor_user_id'  => ReviewPr491R1Test::OTHER,
						'target_type'    => '',
						'target_id'      => 0,
						'target_user_id' => 0,
						'summary'        => '',
						'message'        => 'Synthetic row.',
						'request_id'     => '',
						'meta'           => '',
					),
				);
			}
		};

		$me               = new \WP_User();
		$me->ID           = self::USER;
		$me->user_login   = 'ascutme';
		$me->display_name = 'ascutme';
		WP_Mock::userFunction( 'wp_get_current_user', array( 'return' => $me ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => self::USER ) );
		WP_Mock::userFunction( 'get_current_blog_id', array( 'return' => 1 ) );
		WP_Mock::userFunction( 'is_email', array( 'return' => static function ( $v ) { return false !== strpos( (string) $v, '@' ); } ) );
		WP_Mock::userFunction( 'get_option', array( 'return' => static function ( $name, $fallback = false ) { return $fallback; } ) );
		WP_Mock::passthruFunction( 'wp_unslash' );
		// The caller has no list_users; OTHER has no published posts.
		WP_Mock::userFunction( 'current_user_can', array( 'return' => false ) );
		WP_Mock::userFunction( 'get_post_types', array( 'return' => array( 'post' => 'post' ) ) );
		WP_Mock::userFunction( 'count_user_posts', array( 'return' => '0' ) );
		WP_Mock::userFunction(
			'get_userdata',
			array(
				'return' => static function ( $id ) use ( $me ) {
					if ( self::USER === (int) $id ) {
						return $me;
					}
					if ( self::OTHER !== (int) $id ) {
						return false;
					}
					// Core's default: the display name is the login name.
					$u               = new \WP_User();
					$u->ID           = self::OTHER;
					$u->user_login   = 'ascutsiteboss';
					$u->display_name = 'ascutsiteboss';
					return $u;
				},
			)
		);
		WP_Mock::userFunction( 'get_user_by', array( 'return' => false ) );
	}

	protected function tearDown(): void {
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['wp_rest_auth_cookie'], $GLOBALS['asc_ut_user_meta'] );
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		WP_Mock::tearDown();
	}

	private static function load_real_class(): void {
		if ( class_exists( self::REAL, false ) ) {
			return;
		}
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-audit-log.php' );
		$src = str_replace( 'class AI_Site_Connector_Audit_Log ', 'class ' . self::REAL . ' ', $src, $count );
		self::assertSame( 1, $count, 'class declaration not found' );
		$file = tempnam( sys_get_temp_dir(), 'asc-audit-log-r491-' );
		file_put_contents( $file, $src );
		require $file;
		unlink( $file );
	}

	public function test_audit_log_actor_name_never_carries_another_users_login_to_an_ai_client(): void {
		WP_Mock::onFilter( 'ai_site_connector_oauth_authorization_servers' )->with( array() )->reply( array( self::ISSUER ) );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer TEST_FAKE_TOKEN';
		$this->assertTrue( \AI_Site_Connector_Permissions::is_ai_request() );
		$real = self::REAL;
		$res  = $real::tool_query( array() );
		$this->assertIsArray( $res );
		$rows = array_column( $res['rows'], null, 'actor_user_id' );
		$this->assertArrayHasKey( self::OTHER, $rows );
		$this->assertSame( '', $rows[ self::OTHER ]['actor_login'], 'actor_login is blanked (R31SEC-01)' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- wp_json_encode is not loaded in unit tests.
		$this->assertStringNotContainsStringIgnoringCase( 'ascutsiteboss', (string) json_encode( $res ), 'wp_audit_log leaked another user\'s login as actor_name to an AI client: ' . json_encode( $rows[ self::OTHER ] ) );
	}
}
