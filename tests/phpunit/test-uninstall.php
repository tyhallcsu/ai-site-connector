<?php
/**
 * Opt-in uninstall scope and blog-context regression tests (COMPAT-07).
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

/** Minimal database recorder; no real SQL runs in these unit tests. */
class AI_Site_Connector_Uninstall_DB {
	public $prefix = 'wp_1_';
	public $options = 'wp_1_options';
	public $postmeta = 'wp_1_postmeta';
	public $queries = array();
	public $fail_prefix = '';

	public function query( $query ) {
		if ( $this->prefix === $this->fail_prefix ) {
			throw new \RuntimeException( 'TEST_FAKE_DATABASE_FAILURE' );
		}
		$this->queries[] = $query;
	}

	public function prepare( $query, ...$args ) {
		return $query;
	}

	public function esc_like( $value ) {
		return addcslashes( $value, '_%\\' );
	}

	public function delete( $table, $where ) {
		$this->queries[] = 'DELETE FROM ' . $table;
	}
}

class AI_Site_Connector_Uninstall_Test extends TestCase {
	private $blog_id = 1;
	private $blog_stack = array();
	private $options = array();
	private $removed_roles = array();
	private $shared_transients = array();
	private $site_queries = array();
	private $previous_db;
	private $backup_fixture = '';

	protected function setUp(): void {
		WP_Mock::setUp();
		$this->previous_db = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = new AI_Site_Connector_Uninstall_DB();
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'ai-site-connector/ai-site-connector.php' );
		}
		WP_Mock::userFunction( 'get_option', array( 'return' => function ( $key, $default = false ) {
			return $this->options[ $this->blog_id ][ $key ] ?? $default;
		} ) );
		WP_Mock::userFunction( 'delete_option', array( 'return' => function ( $key ) {
			unset( $this->options[ $this->blog_id ][ $key ] );
		} ) );
		WP_Mock::userFunction( 'remove_role', array( 'return' => function ( $role ) {
			$this->removed_roles[] = array( $this->blog_id, $role );
		} ) );
		WP_Mock::userFunction( 'delete_transient', array( 'return' => true ) );
		WP_Mock::userFunction( 'delete_site_transient', array( 'return' => function ( $key ) {
			$this->shared_transients[] = $key;
		} ) );
		WP_Mock::userFunction( 'get_users', array( 'return' => array() ) );
		WP_Mock::userFunction( 'switch_to_blog', array( 'return' => function ( $id ) {
			$this->blog_stack[] = $this->blog_id;
			$this->select_blog( $id );
		} ) );
		WP_Mock::userFunction( 'restore_current_blog', array( 'return' => function () {
			$this->select_blog( array_pop( $this->blog_stack ) );
		} ) );
	}

	protected function tearDown(): void {
		if ( '' !== $this->backup_fixture && is_dir( $this->backup_fixture ) ) {
			$items = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $this->backup_fixture, \FilesystemIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::CHILD_FIRST
			);
			foreach ( $items as $item ) {
				$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
			}
			rmdir( $this->backup_fixture );
		}
		$GLOBALS['wpdb'] = $this->previous_db;
		WP_Mock::tearDown();
	}

	private function select_blog( $id ): void {
		$this->blog_id = $id;
		$GLOBALS['wpdb']->prefix = 'wp_' . $id . '_';
		$GLOBALS['wpdb']->options = 'wp_' . $id . '_options';
		$GLOBALS['wpdb']->postmeta = 'wp_' . $id . '_postmeta';
	}

	private function network( array $sites ): void {
		WP_Mock::userFunction( 'is_multisite', array( 'return' => true ) );
		WP_Mock::userFunction( 'get_sites', array( 'return' => function ( $args ) use ( $sites ) {
			$this->site_queries[] = $args;
			return array_slice( $sites, $args['offset'], $args['number'] );
		} ) );
	}

	private function run_uninstall(): void {
		require dirname( __DIR__, 2 ) . '/uninstall.php';
	}

	public function test_default_preserves_every_site(): void {
		$this->network( array( 1, 2 ) );
		$this->options = array( 1 => array( 'ai_site_connector_db_version' => '1' ), 2 => array( 'ai_site_connector_db_version' => '1' ) );
		$before = $this->options;
		$this->run_uninstall();
		$this->assertSame( $before, $this->options );
		$this->assertSame( array(), $GLOBALS['wpdb']->queries );
		$this->assertSame( array(), $this->removed_roles );
		$this->assertSame( array(), $this->shared_transients );
		$this->assertSame( 1, $this->blog_id );
	}

	public function test_subsite_opt_in_is_checked_even_when_current_site_did_not_opt_in(): void {
		$this->network( array( 1, 2 ) );
		$this->options = array( 1 => array( 'ai_site_connector_db_version' => '1' ), 2 => array( 'ai_site_connector_db_version' => '1', 'ai_site_connector_wipe_on_uninstall' => true ) );
		$this->run_uninstall();
		$this->assertSame( array( 'ai_site_connector_db_version' => '1' ), $this->options[1] );
		$this->assertSame( array(), $this->options[2] );
		$this->assertSame( array( array( 2, 'ai_site_operator' ) ), $this->removed_roles );
		$this->assertContains( 'DROP TABLE IF EXISTS `wp_2_ai_site_connector_log`', $GLOBALS['wpdb']->queries );
		$this->assertNotContains( 'DROP TABLE IF EXISTS `wp_1_ai_site_connector_log`', $GLOBALS['wpdb']->queries );
		$this->assertSame( array(), $this->shared_transients );
		$this->assertSame( 1, $this->blog_id );
		$this->assertSame( array(), $this->blog_stack );
	}

	public function test_network_iteration_uses_bounded_batches(): void {
		$this->network( range( 1, 101 ) );
		$this->options[101] = array( 'ai_site_connector_wipe_on_uninstall' => true );
		$this->run_uninstall();
		$this->assertSame( array( array( 101, 'ai_site_operator' ) ), $this->removed_roles );
		$this->assertCount( 2, $this->site_queries );
		$this->assertSame( array( 'fields' => 'ids', 'number' => 100, 'offset' => 0, 'orderby' => 'id', 'order' => 'ASC' ), $this->site_queries[0] );
		$this->assertSame( 100, $this->site_queries[1]['offset'] );
		$this->assertSame( 1, $this->blog_id );
	}

	public function test_failure_restores_original_blog_context(): void {
		$this->network( array( 1, 2 ) );
		$this->options[2] = array( 'ai_site_connector_wipe_on_uninstall' => true );
		$GLOBALS['wpdb']->fail_prefix = 'wp_2_';
		$error_message = '';
		try {
			$this->run_uninstall();
		} catch ( \RuntimeException $error ) {
			$error_message = $error->getMessage();
		}
		$this->assertSame( 'TEST_FAKE_DATABASE_FAILURE', $error_message );
		$this->assertSame( 1, $this->blog_id );
		$this->assertSame( array(), $this->blog_stack );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_global_constant_wipes_every_site_and_shared_cache(): void {
		define( 'AI_SITE_CONNECTOR_WIPE_ON_UNINSTALL', true );
		$this->network( array( 1, 2 ) );
		$this->options = array( 1 => array( 'ai_site_connector_db_version' => '1' ), 2 => array( 'ai_site_connector_db_version' => '1' ) );
		$this->run_uninstall();
		$this->assertSame( array( 1 => array(), 2 => array() ), $this->options );
		$this->assertSame( array( array( 1, 'ai_site_operator' ), array( 2, 'ai_site_operator' ) ), $this->removed_roles );
		$this->assertSame( array( 'ai_site_connector_openapi_cache', 'ai_site_connector_remote_release' ), $this->shared_transients );
		$this->assertSame( 1, $this->blog_id );
	}

	public function test_single_site_opt_in_still_wipes_shared_cache(): void {
		WP_Mock::userFunction( 'is_multisite', array( 'return' => false ) );
		$this->options[1] = array( 'ai_site_connector_wipe_on_uninstall' => true );
		$this->run_uninstall();
		$this->assertSame( array(), $this->options[1] );
		$this->assertSame( array( 'ai_site_connector_openapi_cache', 'ai_site_connector_remote_release' ), $this->shared_transients );
		$this->assertSame( array(), $this->site_queries );
	}

	/**
	 * Our backups beside another tool's, under WP_Mock's WP_CONTENT_DIR
	 * (a dummy directory inside vendor/). Removed again in tearDown().
	 */
	private function fake_backups(): string {
		$dir = WP_CONTENT_DIR . '/upgrade-backups';
		$this->assertDirectoryDoesNotExist( $dir, 'leftover fixture from an earlier run' );
		$this->backup_fixture = $dir;
		mkdir( $dir . '/ai-site-connector/0.14.0/includes', 0777, true );
		file_put_contents( $dir . '/ai-site-connector/0.14.0/ai-site-connector.php', '<?php // TEST_FAKE' );
		file_put_contents( $dir . '/ai-site-connector/0.14.0/includes/x.php', '<?php // TEST_FAKE' );
		file_put_contents( $dir . '/ai-site-connector/.htaccess', 'Require all denied' );
		file_put_contents( $dir . '/index.php', '<?php' );
		return $dir;
	}

	public function test_wipe_removes_plugin_backups_but_not_other_tools_backups(): void {
		$dir = $this->fake_backups();
		mkdir( $dir . '/other-plugin' );
		WP_Mock::userFunction( 'is_multisite', array( 'return' => false ) );
		$this->options[1] = array( 'ai_site_connector_wipe_on_uninstall' => true );
		$this->run_uninstall();
		$this->assertDirectoryDoesNotExist( $dir . '/ai-site-connector' );
		$this->assertDirectoryExists( $dir . '/other-plugin', 'another tool\'s backups were removed' );
		$this->assertFileExists( $dir . '/index.php' );
	}

	public function test_wipe_removes_the_emptied_shared_backup_dir(): void {
		$dir = $this->fake_backups();
		WP_Mock::userFunction( 'is_multisite', array( 'return' => false ) );
		$this->options[1] = array( 'ai_site_connector_wipe_on_uninstall' => true );
		$this->run_uninstall();
		$this->assertDirectoryDoesNotExist( $dir );
	}

	public function test_default_uninstall_keeps_plugin_backups(): void {
		$dir = $this->fake_backups();
		WP_Mock::userFunction( 'is_multisite', array( 'return' => false ) );
		$this->run_uninstall();
		$this->assertFileExists( $dir . '/ai-site-connector/0.14.0/ai-site-connector.php' );
	}
}
