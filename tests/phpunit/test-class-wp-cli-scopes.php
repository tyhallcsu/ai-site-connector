<?php
/**
 * `wp ai-connector generate-password --scopes` uses the Credentials form's
 * parser, so "preset:mcp_all_tools" expands to the SEC-24 "MCP (all tools)"
 * scopes (MCP_Server::dispatched_scopes(), the single source of truth),
 * and an unknown preset refuses to mint a password instead of storing a
 * scope that matches nothing.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

require_once __DIR__ . '/fixtures/wp-cli-doubles.php';

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class CliScopesTest extends TestCase {

	const USER_ID = 7;
	const UUID    = '00000000-0000-4000-8000-000000000001';

	protected function setUp(): void {
		WP_Mock::setUp();
		class_alias( Cli_Double::class, 'WP_CLI' );
		class_alias( Application_Passwords_Double::class, 'AI_Site_Connector_Application_Passwords' );
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'extension-tools', 'content-batch', 'block-edit', 'integrations', 'network', 'rest-controller', 'mcp-server', 'app-password-meta', 'secret-box', 'admin-page', 'wp-cli' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		$types = array(
			'post' => (object) array( 'name' => 'post', 'show_in_rest' => true, 'rest_base' => 'posts', 'rest_namespace' => 'wp/v2' ),
			'page' => (object) array( 'name' => 'page', 'show_in_rest' => true, 'rest_base' => 'pages', 'rest_namespace' => 'wp/v2' ),
		);
		WP_Mock::userFunction( 'get_post_types' )->andReturn( array_combine( array_keys( $types ), array_keys( $types ) ) );
		WP_Mock::userFunction( 'get_post_type_object' )->andReturnUsing(
			static function ( $pt ) use ( $types ) {
				return isset( $types[ $pt ] ) ? $types[ $pt ] : null;
			}
		);
		WP_Mock::userFunction( 'get_user_by' )->andReturn( (object) array( 'ID' => self::USER_ID, 'user_login' => 'ai-agent' ) );
		WP_Mock::userFunction( 'rest_url' )->andReturn( 'https://example.com/wp-json/' );
		// A scoped password installs the site guard (R16SEC-01); no must-use
		// directory here, so the stored guard state stays 'not installed'.
		WP_Mock::userFunction( 'get_site_option' )->andReturn( \AI_Site_Connector_App_Password_Meta::site_guard_state( false ) );
		WP_Mock::userFunction( 'trailingslashit' )->andReturnUsing(
			static function ( $s ) {
				return rtrim( $s, '/' ) . '/';
			}
		);
		$GLOBALS['asc_ut_user_meta'] = array();
		Service_Calls::$returns['Application_Passwords::create_for_user'] = array(
			array( 'uuid' => self::UUID, 'password' => 'TEST_FAKE_PASSWORD', 'name' => 'TEST_FAKE_NAME' ),
		);
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private static function generate( $scopes ) {
		try {
			( new \AI_Site_Connector_CLI() )->generate_password( array(), array( 'username' => 'ai-agent', 'format' => 'json', 'scopes' => $scopes ) );
		} catch ( Cli_Exit $exit ) {
			return $exit->getMessage();
		}
		return null;
	}

	private static function stored_scopes() {
		return \AI_Site_Connector_App_Password_Meta::get_scopes( self::USER_ID, self::UUID );
	}

	public function test_mcp_preset_expands_to_the_shared_preset_scopes(): void {
		$this->assertNull( self::generate( 'preset:' . \AI_Site_Connector_Admin_Page::MCP_PRESET_ID ) );
		$stored = self::stored_scopes();
		$this->assertEqualsCanonicalizing( \AI_Site_Connector_MCP_Server::dispatched_scopes(), $stored );
		$this->assertGreaterThan( 20, count( $stored ) );
		$this->assertContains( array( 'method' => 'POST', 'route' => '/ai-site-connector/v1/mcp' ), $stored );
		foreach ( $stored as $scope ) {
			$this->assertNotSame( 'DELETE', $scope['method'], $scope['route'] );
			$this->assertNotSame( '*', $scope['method'], $scope['route'] );
			$this->assertNotContains( $scope['route'], array( '/*', '/ai-site-connector/v1/*', '/wp/v2/*' ) );
			$this->assertStringNotContainsString( '/wp/v2/users', $scope['route'] );
			$this->assertStringNotContainsString( '/wp/v2/settings', $scope['route'] );
		}
	}

	public function test_preset_combines_with_explicit_scopes(): void {
		$this->assertNull( self::generate( 'GET:/wp/v2/users/me, preset:mcp_all_tools' ) );
		$stored = self::stored_scopes();
		$this->assertSame( array( 'method' => 'GET', 'route' => '/wp/v2/users/me' ), $stored[0] );
		$this->assertCount( 1 + count( \AI_Site_Connector_MCP_Server::dispatched_scopes() ), $stored );
	}

	public function test_unknown_preset_refuses_before_minting(): void {
		$message = self::generate( 'preset:everything' );
		$this->assertStringContainsString( 'unknown scope preset', $message );
		$this->assertStringContainsString( 'preset:mcp_all_tools', $message );
		$this->assertSame( array(), Service_Calls::args_of( 'Application_Passwords::create_for_user' ) );
		$this->assertSame( array(), $GLOBALS['asc_ut_user_meta'] );
	}

	/**
	 * R20SEC-01: a mistyped method or an empty route refuses to mint the
	 * password instead of storing method '*' (every method).
	 *
	 * @dataProvider provide_bad_scopes
	 */
	public function test_bad_scope_refuses_before_minting( string $scopes, string $named ): void {
		$message = self::generate( $scopes );
		$this->assertIsString( $message );
		$this->assertStringContainsString( '--scopes: Route scopes have invalid entries', $message );
		$this->assertStringContainsString( $named, $message );
		$this->assertStringNotContainsString( 'unknown scope preset', $message );
		$this->assertSame( array(), Service_Calls::args_of( 'Application_Passwords::create_for_user' ) );
		$this->assertSame( array(), $GLOBALS['asc_ut_user_meta'] );
	}

	public function provide_bad_scopes(): array {
		return array(
			'typo'         => array( 'GTE:/wp/v2/posts', 'GTE:/wp/v2/posts' ),
			'verb'         => array( 'READ:/wp/v2/posts', 'READ:/wp/v2/posts' ),
			'empty route'  => array( 'GET:', 'GET:' ),
			'empty method' => array( ':/wp/v2/posts', ':/wp/v2/posts' ),
			'mixed'        => array( 'GET:/wp/v2/pages,GTE:/wp/v2/posts', 'GTE:/wp/v2/posts' ),
		);
	}

	public function test_plain_scopes_parse_as_before(): void {
		$this->assertNull( self::generate( 'get:wp/v2/posts,/wp/v2/pages,POST:/wp/v2/posts/*,' ) );
		$this->assertSame(
			array(
				array( 'method' => 'GET', 'route' => '/wp/v2/posts' ),
				array( 'method' => '*', 'route' => '/wp/v2/pages' ),
				array( 'method' => 'POST', 'route' => '/wp/v2/posts/*' ),
			),
			self::stored_scopes()
		);
	}

	/**
	 * R25QA-01: the CLI checks that every limit it stored actually saved,
	 * and prints no password when the check revoked it.
	 */
	public function test_generate_checks_the_saved_limits(): void {
		$this->assertNull( self::generate( 'GET:/wp/v2/posts' ) );
		$calls = Service_Calls::args_of( 'Application_Passwords::ensure_extras_saved' );
		$this->assertCount( 1, $calls );
		$this->assertSame( self::USER_ID, $calls[0][0] );
		$this->assertSame( self::UUID, $calls[0][1] );
		$this->assertSame( array( array( 'method' => 'GET', 'route' => '/wp/v2/posts' ) ), $calls[0][2]['scopes'] );
	}

	public function test_generate_prints_no_password_when_the_limits_did_not_save(): void {
		Service_Calls::$returns['Application_Passwords::ensure_extras_saved'] = array(
			new \WP_Error( 'limits_save_failed', 'TEST_FAKE_LIMITS_NOT_SAVED', array( 'status' => 500 ) ),
		);
		$message = null;
		try {
			( new \AI_Site_Connector_CLI() )->generate_password( array(), array( 'username' => 'ai-agent', 'format' => 'table', 'scopes' => 'GET:/wp/v2/posts', 'ip-allowlist' => '192.0.2.0/24' ) );
		} catch ( Cli_Exit $exit ) {
			$message = $exit->getMessage();
		}
		$this->assertSame( 'TEST_FAKE_LIMITS_NOT_SAVED', $message );
		$this->assertStringNotContainsString( 'TEST_FAKE_PASSWORD', (string) wp_json_encode( array( Cli_Double::$lines, Cli_Double::$items, Cli_Double::$printed ) ) );
		$calls = Service_Calls::args_of( 'Application_Passwords::ensure_extras_saved' );
		$this->assertSame( array( '192.0.2.0/24' ), $calls[0][2]['ip_allowlist'] );
	}

	/** Run a command and return its exit message, or null. */
	private static function run_command( string $method, array $assoc ) {
		try {
			( new \AI_Site_Connector_CLI() )->$method( array(), $assoc + array( 'username' => 'ai-agent' ) );
		} catch ( Cli_Exit $exit ) {
			return $exit->getMessage();
		}
		return null;
	}

	/** R58API-01: a mistyped --format must not cost the password. */
	public function test_bad_format_refuses_before_minting_or_rotating(): void {
		$this->assertStringStartsWith( 'Unsupported --format=jsn', (string) self::run_command( 'generate_password', array( 'format' => 'jsn' ) ) );
		$this->assertStringStartsWith( 'Unsupported --format=count', (string) self::run_command( 'rotate_password', array( 'format' => 'count', 'uuid' => self::UUID ) ) );
		$this->assertSame( array(), Service_Calls::$calls );
	}

	public function test_rotate_prints_the_new_password_in_every_supported_format(): void {
		$minted = array( 'uuid' => self::UUID, 'password' => 'TEST_FAKE_PASSWORD', 'name' => 'TEST_FAKE_NAME' );
		Service_Calls::$returns['Application_Passwords::rotate'] = array( $minted, $minted, $minted );
		$this->assertNull( self::run_command( 'rotate_password', array( 'uuid' => 'old' ) ) );
		$this->assertNull( self::run_command( 'rotate_password', array( 'uuid' => 'old', 'format' => 'yaml' ) ) );
		$this->assertSame( array( 'table', 'yaml' ), array_column( Cli_Double::$items, 'format' ) );
		$this->assertNull( self::run_command( 'rotate_password', array( 'uuid' => 'old', 'format' => 'json' ) ) );
		$this->assertSame( 'TEST_FAKE_PASSWORD', Cli_Double::last_json()['application_password'] );
	}

	/** R63API-03: success() prints to stdout, so machine formats get the note on stderr. */
	public function test_rotate_keeps_stdout_pure_in_machine_formats_r63api03(): void {
		$minted = array( 'uuid' => self::UUID, 'password' => 'TEST_FAKE_PASSWORD', 'name' => 'TEST_FAKE_NAME' );
		Service_Calls::$returns['Application_Passwords::rotate'] = array( $minted, $minted, $minted, $minted );
		foreach ( array( 'json', 'yaml', 'csv' ) as $format ) {
			Cli_Double::$warnings = array();
			$this->assertNull( self::run_command( 'rotate_password', array( 'uuid' => 'old', 'format' => $format ) ) );
			$this->assertSame( array(), Cli_Double::$success, $format );
			$this->assertSame( array(), Cli_Double::$logs, $format );
			$this->assertCount( 1, Cli_Double::$warnings, $format );
			$this->assertStringContainsString( 'Save the new password', Cli_Double::$warnings[0] );
		}
		$this->assertNull( self::run_command( 'rotate_password', array( 'uuid' => 'old' ) ) );
		$this->assertStringContainsString( 'Save the new password', end( Cli_Double::$success ) );
	}

	/**
	 * R58API-02: a limit flag without an entry must not mint an unlimited password.
	 *
	 * @dataProvider provide_empty_limits
	 */
	public function test_empty_limit_flag_refuses_before_minting( string $flag, $value ): void {
		$message = (string) self::run_command( 'generate_password', array( $flag => $value ) );
		$this->assertStringStartsWith( '--' . $flag . ' is empty.', $message );
		$this->assertStringContainsString( 'No Application Password was created.', $message );
		$this->assertSame( array(), Service_Calls::$calls );
	}

	public static function provide_empty_limits(): array {
		$cases = array();
		foreach ( array( 'scopes', 'ip-allowlist', 'sites', 'expires' ) as $flag ) {
			$cases[ $flag . ' empty' ]   = array( $flag, '' );
			$cases[ $flag . ' blank' ]   = array( $flag, ' ' );
			$cases[ $flag . ' negated' ] = array( $flag, false );
			if ( 'expires' !== $flag ) {
				$cases[ $flag . ' separators' ] = array( $flag, ' , ,' );
			}
		}
		return $cases;
	}

	/**
	 * R61API-02: strtotime() reads a bare year as a time today, so the
	 * password would expire the same day.
	 *
	 * @dataProvider provide_bad_expiries
	 */
	public function test_expiry_without_a_full_future_date_refuses_before_minting( string $value ): void {
		$message = (string) self::run_command( 'generate_password', array( 'expires' => $value ) );
		$this->assertStringStartsWith( '--expires must be a full future date', $message );
		$this->assertStringContainsString( 'No Application Password was created.', $message );
		$this->assertSame( array(), Service_Calls::$calls );
	}

	public static function provide_bad_expiries(): array {
		return array(
			// Any one year is in the past for part of the day; 2359 is future until 23:59.
			'bare year'       => array( '2027' ),
			'late bare year'  => array( '2359' ),
			'year and month'  => array( '2099-01' ),
			'impossible date' => array( '2099-02-31' ),
			'past date'       => array( '2001-01-01' ),
		);
	}

	public function test_expiry_with_a_full_date_is_stored_as_utc(): void {
		$this->assertNull( self::run_command( 'generate_password', array( 'expires' => '2099-01-31T17:00:00-07:00', 'format' => 'json' ) ) );
		$calls = Service_Calls::args_of( 'Application_Passwords::ensure_extras_saved' );
		$this->assertSame( gmmktime( 0, 0, 0, 2, 1, 2099 ), $calls[0][2]['expires_at'] );
	}
}
