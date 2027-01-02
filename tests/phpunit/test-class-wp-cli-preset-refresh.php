<?php
/**
 * R4-06: `wp ai-connector refresh-mcp-preset` re-expands the "MCP (all
 * tools)" preset on passwords that hold an older expansion of it, through
 * the same helper as the Credentials tab action, needs an administrator,
 * reports without writing under --dry-run, and never widens a password
 * whose scopes were edited by hand.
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
class CliPresetRefreshTest extends TestCase {

	const USER_ID = 7;
	const LEGACY  = '00000000-0000-4000-8000-00000000000a';
	const EDITED  = '00000000-0000-4000-8000-00000000000b';

	/** @var bool Whether the CLI user is an administrator. */
	public static $admin = true;

	protected function setUp(): void {
		WP_Mock::setUp();
		class_alias( Cli_Double::class, 'WP_CLI' );
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'extension-tools', 'content-batch', 'block-edit', 'integrations', 'network', 'rest-controller', 'mcp-server', 'app-password-meta', 'secret-box', 'admin-page', 'wp-cli' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-read-tools.php';
		$types = array(
			'post' => (object) array( 'name' => 'post', 'show_in_rest' => true, 'rest_base' => 'posts', 'rest_namespace' => 'wp/v2' ),
		);
		WP_Mock::userFunction( 'get_post_types' )->andReturn( array( 'post' => 'post' ) );
		WP_Mock::userFunction( 'get_post_type_object' )->andReturnUsing(
			static function ( $pt ) use ( $types ) {
				return isset( $types[ $pt ] ) ? $types[ $pt ] : null;
			}
		);
		WP_Mock::userFunction( 'current_user_can' )->andReturnUsing(
			static function ( $cap ) {
				return 'manage_options' === $cap && CliPresetRefreshTest::$admin;
			}
		);
		WP_Mock::userFunction( 'get_userdata' )->andReturn( (object) array( 'ID' => self::USER_ID, 'user_login' => 'ai-agent' ) );

		// Older expansion: today's preset minus every scope added since.
		$ns      = 'ai-site-connector/v1';
		$removed = array();
		foreach ( \AI_Site_Connector_Admin_App_Passwords::mcp_preset_additions() as $keys ) {
			foreach ( $keys as $key ) {
				$removed[] = str_replace( '{ns}', $ns, $key );
			}
		}
		$legacy = array();
		foreach ( \AI_Site_Connector_MCP_Server::dispatched_scopes() as $scope ) {
			if ( ! in_array( $scope['method'] . ' ' . $scope['route'], $removed, true ) ) {
				$legacy[] = $scope;
			}
		}
		$edited   = $legacy;
		$edited[] = array(
			'method' => 'GET',
			'route'  => '/wp/v2/users/me',
		);
		$GLOBALS['asc_ut_user_meta'] = array(
			self::USER_ID => array(
				\AI_Site_Connector_App_Password_Meta::META_KEY => array(
					self::LEGACY => array( 'scopes' => $legacy ),
					self::EDITED => array( 'scopes' => $edited ),
				),
			),
		);
		$GLOBALS['asc_ut_user_meta_writes'] = 0;
		$GLOBALS['wpdb']                    = new class() {
			public $usermeta = 'wp_usermeta';

			public function prepare( $query, ...$args ) {
				return $query;
			}

			public function get_col( $query ) {
				return array( (string) CliPresetRefreshTest::USER_ID );
			}
		};
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private static function run_command( array $assoc ) {
		try {
			( new \AI_Site_Connector_CLI() )->refresh_mcp_preset( array(), $assoc );
		} catch ( Cli_Exit $exit ) {
			return $exit->getMessage();
		}
		return null;
	}

	private static function stored( $uuid ) {
		return \AI_Site_Connector_App_Password_Meta::get_scopes( self::USER_ID, $uuid );
	}

	public function test_refreshes_the_older_expansion_and_leaves_hand_edited_scopes_alone(): void {
		$edited = self::stored( self::EDITED );
		$this->assertNull( self::run_command( array( 'format' => 'json' ) ) );
		$this->assertEqualsCanonicalizing( \AI_Site_Connector_MCP_Server::dispatched_scopes(), self::stored( self::LEGACY ) );
		$this->assertSame( $edited, self::stored( self::EDITED ), 'hand-edited password was widened' );
		$rows = Cli_Double::last_json();
		$this->assertCount( 1, $rows );
		$this->assertSame( self::LEGACY, $rows[0]['uuid'] );
		$this->assertSame( 'ai-agent', $rows[0]['user'] );
		$this->assertSame( '0.17.0', $rows[0]['saved_before'] );
		$this->assertSame( array(), Cli_Double::$success, 'success() prints to stdout after the JSON (R63API-03)' );

		$this->assertNull( self::run_command( array() ) );
		$this->assertStringContainsString( 'Nothing to update', end( Cli_Double::$success ) );
	}

	public function test_dry_run_lists_without_writing(): void {
		$before = $GLOBALS['asc_ut_user_meta'];
		$this->assertNull( self::run_command( array( 'dry-run' => true, 'format' => 'json' ) ) );
		$this->assertSame( $before, $GLOBALS['asc_ut_user_meta'] );
		$this->assertSame( 0, $GLOBALS['asc_ut_user_meta_writes'] );
		$this->assertCount( 1, Cli_Double::last_json() );
		$this->assertSame( array(), Cli_Double::$success, 'success() prints to stdout after the JSON (R63API-03)' );

		$this->assertNull( self::run_command( array( 'dry-run' => true ) ) );
		$this->assertStringContainsString( 'would be updated', end( Cli_Double::$success ) );
		$this->assertNull( self::run_command( array() ) );
		$this->assertStringContainsString( 'Updated 1', end( Cli_Double::$success ) );
	}

	/** R63API-03: nothing to update is an empty list in machine formats, not a sentence. */
	public function test_nothing_to_update_prints_an_empty_list_in_machine_formats_r63api03(): void {
		$GLOBALS['asc_ut_user_meta'] = array();
		foreach ( array(
			'json' => '[]',
			'yaml' => "---\n[]",
			'csv'  => '"user","uuid","saved_before","scopes_added","scopes_removed"',
		) as $format => $stdout ) {
			Cli_Double::$lines = array();
			$this->assertNull( self::run_command( array( 'format' => $format ) ) );
			$this->assertSame( array( $stdout ), Cli_Double::$lines, $format );
		}
		$this->assertSame( array(), Cli_Double::$items );
		$this->assertSame( array(), Cli_Double::$logs );
		$this->assertSame( array(), Cli_Double::$success );
	}

	public function test_needs_an_administrator(): void {
		self::$admin = false;
		$before      = $GLOBALS['asc_ut_user_meta'];
		$this->assertStringContainsString( 'administrator', (string) self::run_command( array() ) );
		$this->assertSame( $before, $GLOBALS['asc_ut_user_meta'] );
	}

	/** The stub AI_Site_Connector_Plugin hides the real map; the integration parity test loads it. */
	public function test_is_registered_as_an_operator_command(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-plugin.php' );
		$this->assertMatchesRegularExpression( "/'refresh-mcp-preset'\\s*=>\\s*'refresh_mcp_preset'/", $src );
		$this->assertTrue( method_exists( 'AI_Site_Connector_CLI', 'refresh_mcp_preset' ) );
	}

	/** R58QA-01: a write skipped by a busy limits lock is an error, not "Updated 1". */
	public function test_busy_limits_lock_exits_with_the_passwords_not_updated(): void {
		$before          = $GLOBALS['asc_ut_user_meta'];
		$GLOBALS['wpdb'] = new class() {
			public $usermeta = 'wp_usermeta';

			public function prepare( $query, ...$args ) {
				return $query;
			}

			public function get_col( $query ) {
				return array( (string) CliPresetRefreshTest::USER_ID );
			}

			public function get_var( $query ) {
				return '0'; // GET_LOCK timed out.
			}
		};
		$message = (string) self::run_command( array( 'format' => 'json' ) );
		$this->assertStringContainsString( 'Updated 0 Application Password(s); 1 not updated', $message );
		$this->assertStringContainsString( self::LEGACY, $message );
		$this->assertSame( array(), Cli_Double::last_json() );
		$this->assertSame( array(), Cli_Double::$success );
		$this->assertSame( $before, $GLOBALS['asc_ut_user_meta'] );
	}
}
