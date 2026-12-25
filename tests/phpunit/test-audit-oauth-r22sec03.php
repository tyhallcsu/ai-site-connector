<?php
/**
 * R22SEC-03: audit rows recorded for an OAuth Bearer AI client (no
 * Application Password) carry meta.auth = oauth2_bearer, and the Audit
 * tab's Credential field and the CSV export's auth column say so, instead
 * of reading as cookie, WP-CLI or cron activity.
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
class AuditOauthR22Sec03Test extends TestCase {

	/** The unit bootstrap stubs AI_Site_Connector_Audit_Log; the real one loads under this name. */
	const REAL = 'ASC_Test_Real_Audit_Log_R22SEC03';

	/** @var object Fake $wpdb that keeps inserted rows. */
	private $db;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once __DIR__ . '/fixtures/wp-user-stub.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-permissions.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-meta.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-resolver.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-discovery.php';
		self::load_real_class();
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['wp_rest_auth_cookie'] );
		$_GET  = array();
		$_POST = array();

		$this->db        = new class() {
			public $prefix    = 'wp_';
			public $insert_id = 0;
			public $inserted  = array();
			public function insert( $table, $row ) {
				$this->inserted[] = $row;
				$this->insert_id  = count( $this->inserted );
				return 1;
			}
		};
		$GLOBALS['wpdb'] = $this->db;

		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 7 );
		WP_Mock::userFunction( 'current_time' )->andReturn( '2026-01-01 00:00:00' );
		WP_Mock::userFunction( 'wp_kses_post' )->andReturnArg( 0 );
		WP_Mock::userFunction( 'wp_salt' )->andReturn( 'TEST_FAKE_SALT' );
		WP_Mock::userFunction( 'get_option' )->andReturn( false );
		WP_Mock::userFunction( 'get_current_blog_id' )->andReturn( 1 );
		WP_Mock::passthruFunction( 'wp_unslash' );
		WP_Mock::userFunction( 'wp_parse_args' )->andReturnUsing(
			static function ( $args, $defaults ) {
				return array_merge( $defaults, $args );
			}
		);
	}

	protected function tearDown(): void {
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['wp_rest_auth_cookie'], $GLOBALS['wpdb'] );
		$_GET  = array();
		$_POST = array();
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
		$file = tempnam( sys_get_temp_dir(), 'asc-audit-log-' );
		file_put_contents( $file, $src );
		require $file;
		unlink( $file );
	}

	/** Sign in the way an OAuth server plugin does, on a site with an OAuth issuer. */
	private function bearer(): void {
		WP_Mock::onFilter( 'ai_site_connector_oauth_authorization_servers' )->with( array() )->reply( array( 'https://auth.example.test' ) );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer TEST_FAKE_TOKEN';
	}

	private function last_meta() {
		$row = end( $this->db->inserted );
		return null === $row['meta'] ? null : json_decode( $row['meta'], true );
	}

	public function test_bearer_rows_carry_the_auth_marker(): void {
		$this->bearer();
		$real = self::REAL;
		$real::record( 'content_published', array( 'status' => 'success', 'message' => 'TEST' ) );
		$this->assertSame( array( 'auth' => 'oauth2_bearer' ), $this->last_meta(), 'no caller meta' );
		$this->assertSame( '', end( $this->db->inserted )['app_password_uuid'] );

		$real::record( 'mcp_tool_call', array( 'status' => 'success', 'meta' => array( 'tool' => 'wp_get_post' ) ) );
		$this->assertSame( array( 'tool' => 'wp_get_post', 'auth' => 'oauth2_bearer' ), $this->last_meta(), 'merged into array meta' );

		$real::record( 'mcp_tool_call', array( 'status' => 'success', 'meta' => '{"code":"x"}' ) );
		$this->assertSame( array( 'code' => 'x', 'auth' => 'oauth2_bearer' ), $this->last_meta(), 'merged into JSON-object meta' );

		$real::record( 'mcp_tool_call', array( 'status' => 'success', 'meta' => array( 'auth' => 'custom' ) ) );
		$this->assertSame( array( 'auth' => 'custom' ), $this->last_meta(), "a caller's own auth key is kept" );

		$real::record( 'mcp_tool_call', array( 'status' => 'success', 'meta' => array( 'a', 'b' ) ) );
		$this->assertSame( array( 'a', 'b' ), $this->last_meta(), 'list meta is left alone' );
	}

	/**
	 * R25SEC-01: a client that sends its token as an access_token query or
	 * form-body parameter (RFC 6750 2.2 / 2.3) is marked the same way.
	 */
	public function test_access_token_parameter_rows_carry_the_auth_marker(): void {
		WP_Mock::onFilter( 'ai_site_connector_oauth_authorization_servers' )->with( array() )->reply( array( 'https://auth.example.test' ) );
		$real = self::REAL;

		$_GET['access_token'] = 'TEST_FAKE_TOKEN';
		$real::record( 'content_published', array( 'status' => 'success' ) );
		$this->assertSame( array( 'auth' => 'oauth2_bearer' ), $this->last_meta(), 'query parameter' );

		$_GET                  = array();
		$_POST['access_token'] = 'TEST_FAKE_TOKEN';
		$real::record( 'content_published', array( 'status' => 'success' ) );
		$this->assertSame( array( 'auth' => 'oauth2_bearer' ), $this->last_meta(), 'form-body parameter' );

		$_POST = array();
		$real::record( 'content_published', array( 'status' => 'success' ) );
		$this->assertNull( $this->last_meta(), 'no token at all' );
	}

	public function test_cookie_cli_and_app_password_rows_are_not_marked(): void {
		$real = self::REAL;
		$real::record( 'content_published', array( 'status' => 'success' ) );
		$this->assertNull( $this->last_meta(), 'no Bearer header' );

		$this->bearer();
		$GLOBALS['wp_rest_auth_cookie'] = true;
		$real::record( 'content_published', array( 'status' => 'success' ) );
		$this->assertNull( $this->last_meta(), 'nonce-checked cookie session' );
		unset( $GLOBALS['wp_rest_auth_cookie'] );

		$real::record( 'content_published', array( 'status' => 'success', 'app_password_uuid' => '11111111-2222-3333-4444-555555555555' ) );
		$this->assertNull( $this->last_meta(), 'row that names an Application Password' );
	}

	public function test_row_auth_feeds_the_csv_auth_column(): void {
		$real = self::REAL;
		$this->assertSame( 'oauth2_bearer', $real::row_auth( (object) array( 'app_password_uuid' => '', 'meta' => '{"auth":"oauth2_bearer"}' ) ) );
		$this->assertSame( 'application_password', $real::row_auth( (object) array( 'app_password_uuid' => '11111111-2222-3333-4444-555555555555', 'meta' => null ) ) );
		$this->assertSame( '', $real::row_auth( (object) array( 'app_password_uuid' => '', 'meta' => null ) ) );
		$this->assertSame( '', $real::row_auth( (object) array( 'app_password_uuid' => '', 'meta' => '{"auth":"other"}' ) ) );
	}

	public function test_admin_credential_field_names_the_bearer_client(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-secret-box.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		$row = (object) array(
			'id'                => 42,
			'created_at'        => '2026-01-02 03:04:05',
			'actor_user_id'     => 7,
			'app_password_uuid' => '',
			'ip_hash'           => '',
			'user_agent'        => '',
			'summary'           => '',
			'message'           => 'TEST',
			'meta'              => '{"auth":"oauth2_bearer"}',
		);
		$out = array();
		foreach ( \AI_Site_Connector_Admin_Audit::audit_row_details( $row, '' ) as $d ) {
			$out[ $d['label'] ] = $d['value'];
		}
		$this->assertSame( 'OAuth Bearer token (AI client)', $out['Credential'] );
		$this->assertArrayNotHasKey( 'Credential UUID', $out );
		$this->assertTrue( \AI_Site_Connector_Admin_Audit::audit_row_is_bearer( $row ) );
		$row->meta = null;
		$this->assertFalse( \AI_Site_Connector_Admin_Audit::audit_row_is_bearer( $row ) );
	}
}
