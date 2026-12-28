<?php
/**
 * R57UX-06: one rendered Generate form mints at most one Application
 * Password, and a repeat never replaces the notice with the first secret.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class R57ux_Redirect extends \RuntimeException {
}

/** Records lock queries and answers GET_LOCK with a fixed value. */
class R57ux_Wpdb {
	/** @var string */
	public $prefix = 'wp_';

	/** @var string|null */
	public $answer = '1';

	/** @var string[] */
	public $queries = array();

	public function prepare( $sql, ...$args ) {
		return vsprintf( $sql, $args );
	}

	public function get_var( $sql ) {
		$this->queries[] = $sql;
		return $this->answer;
	}
}

class CredsR57uxTest extends TestCase {

	const FLASH = 'ai_site_connector_flash_7';

	/** @var array<string, mixed> */
	private $transients = array();

	/** @var mixed */
	private $wpdb_backup;

	/** @var array<string, mixed> */
	private $post_backup = array();

	/** @var R57ux_Wpdb */
	private $db;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-secret-box.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-application-passwords.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-app-passwords.php';
		$this->wpdb_backup = isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null;
		$this->post_backup = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test fixture.
		$this->db          = new R57ux_Wpdb();
		$GLOBALS['wpdb']   = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test fixture.
		$this->transients  = array();
		$_POST             = array( \AI_Site_Connector_Admin_App_Passwords::FORM_TOKEN_FIELD => 'TEST_FAKE_TOKEN' );

		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 7 );
		WP_Mock::userFunction( 'wp_unslash' )->andReturnArg( 0 );
		WP_Mock::userFunction( 'admin_url' )->andReturn( 'https://example.com/wp-admin/tools.php' );
		WP_Mock::userFunction( 'add_query_arg' )->andReturn( 'https://example.com/wp-admin/tools.php?page=ai-site-connector' );
		WP_Mock::userFunction( 'wp_safe_redirect' )->andReturnUsing(
			static function () {
				throw new R57ux_Redirect( 'redirect' );
			}
		);
		WP_Mock::userFunction( 'set_transient' )->andReturnUsing(
			function ( $key, $value ) {
				$this->transients[ $key ] = $value;
				return true;
			}
		);
		WP_Mock::userFunction( 'get_transient' )->andReturnUsing(
			function ( $key ) {
				return array_key_exists( $key, $this->transients ) ? $this->transients[ $key ] : false;
			}
		);
		WP_Mock::userFunction( 'delete_transient' )->andReturnUsing(
			function ( $key ) {
				unset( $this->transients[ $key ] );
				return true;
			}
		);
	}

	protected function tearDown(): void {
		$_POST           = $this->post_backup;
		$GLOBALS['wpdb'] = $this->wpdb_backup; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the harness value.
		foreach ( array( 'generate_lock', 'generate_claim' ) as $name ) {
			$prop = new \ReflectionProperty( \AI_Site_Connector_Admin_App_Passwords::class, $name );
			if ( PHP_VERSION_ID < 80100 ) {
				$prop->setAccessible( true );
			}
			$prop->setValue( null, '' );
		}
		WP_Mock::tearDown();
	}

	private function call( string $method, array $args ) {
		$ref = new \ReflectionMethod( \AI_Site_Connector_Admin_App_Passwords::class, $method );
		if ( PHP_VERSION_ID < 80100 ) {
			$ref->setAccessible( true );
		}
		return $ref->invokeArgs( null, $args );
	}

	/** Whether the submission may mint (true) or was redirected away (false). */
	private function claim(): bool {
		try {
			$this->call( 'claim_generate_form', array( array( 'app_name' => 'Agent' ) ) );
			return true;
		} catch ( R57ux_Redirect $e ) {
			return false;
		}
	}

	public function test_repeat_leaves_the_unread_pack_alone(): void {
		$this->assertTrue( $this->claim() );
		$this->assertStringContainsString( 'GET_LOCK(asc_generate_', $this->db->queries[0] );
		$pack                             = array( 'msg' => 'generated', 'type' => 'success' );
		$this->transients[ self::FLASH ] = $pack;
		$this->assertFalse( $this->claim(), 'the same form minted twice' );
		$this->assertSame( $pack, $this->transients[ self::FLASH ] );
		$this->assertStringContainsString( 'RELEASE_LOCK', (string) end( $this->db->queries ) );
	}

	public function test_a_new_form_and_a_form_without_a_token_may_mint(): void {
		$this->assertTrue( $this->claim() );
		$_POST = array( \AI_Site_Connector_Admin_App_Passwords::FORM_TOKEN_FIELD => 'TEST_FAKE_TOKEN_2' );
		$this->assertTrue( $this->claim() );
		$_POST = array();
		$this->assertTrue( $this->claim() );
		$this->assertTrue( $this->claim() );
	}

	public function test_a_running_submission_blocks_another_one(): void {
		$this->db->answer = '0';
		$this->assertFalse( $this->claim() );
		$this->assertStringContainsString( 'still being generated', $this->transients[ self::FLASH ]['msg'] );
	}

	public function test_a_database_without_named_locks_still_generates_once(): void {
		$this->db->answer = null;
		$this->assertTrue( $this->claim() );
		$this->transients[ self::FLASH ] = array( 'msg' => 'generated', 'type' => 'success' );
		$this->assertFalse( $this->claim() );
	}

	public function test_a_refused_submission_frees_its_form(): void {
		$this->assertTrue( $this->claim() );
		try {
			$this->call( 'refuse', array( new \WP_Error( 'invalid_name', 'Name refused.' ), array() ) );
			$this->fail( 'refuse() did not redirect' );
		} catch ( R57ux_Redirect $e ) {
			unset( $e );
		}
		$this->assertStringContainsString( 'RELEASE_LOCK', (string) end( $this->db->queries ) );
		$this->assertTrue( $this->claim(), 'nothing was minted, so the form may be sent again' );
	}

	public function test_handler_claims_the_form_before_minting(): void {
		$src   = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-admin-app-passwords.php' );
		$claim = strpos( $src, 'self::claim_generate_form( $input );' );
		$mint  = strpos( $src, '$res = AI_Site_Connector_Application_Passwords::create_for_user( $user_id, $app_name );' );
		$this->assertNotFalse( $claim );
		$this->assertNotFalse( $mint );
		$this->assertLessThan( $mint, $claim );
	}
}
