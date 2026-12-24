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
	public $usermeta = 'wp_usermeta';
	public $queries = array();
	public $fail_prefix = '';
	/** Rows of the network-wide usermeta table: umeta_id => object. */
	public $usermeta_rows = array();
	public $usermeta_reads = 0;
	/** Option names per options table, as returned by the LIKE lookup. */
	public $option_rows = array();
	public $selects = array();

	public function query( $query ) {
		if ( $this->prefix === $this->fail_prefix ) {
			throw new \RuntimeException( 'TEST_FAKE_DATABASE_FAILURE' );
		}
		if ( is_array( $query ) && 'usermeta_update' === $query[0] ) {
			$this->usermeta_rows[ $query[2] ]->meta_value = $query[1];
			return 1;
		}
		$this->queries[] = $query;
	}

	public function get_col( $query ) {
		$this->selects[] = $query;
		$table = (string) strtok( substr( $query, strpos( $query, 'FROM ' ) + 5 ), ' ' );
		return $this->option_rows[ $table ] ?? array();
	}

	public function prepare( $query, ...$args ) {
		if ( false !== strpos( $query, 'umeta_id >' ) ) {
			return array( 'usermeta', (int) $args[1] );
		}
		if ( 0 === strpos( $query, 'UPDATE ' ) ) {
			return array( 'usermeta_update', $args[0], (int) $args[1] );
		}
		if ( false !== strpos( $query, 'LIKE' ) ) {
			$args = isset( $args[0] ) && is_array( $args[0] ) ? $args[0] : $args;
			return $query . ' -- ' . implode( ' | ', $args );
		}
		return $query;
	}

	public function get_results( $prepared ) {
		$this->usermeta_reads++;
		$rows = array();
		foreach ( $this->usermeta_rows as $id => $row ) {
			if ( $id > $prepared[1] ) {
				$rows[] = $row;
			}
		}
		return array_slice( $rows, 0, 200 );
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
	private $site_transients = array();
	private $site_queries = array();
	private $previous_db;
	private $backup_fixture = '';
	private $uploads_fixture = '';
	private $user_walks = 0;
	private $user_cache_cleared = array();
	private $escaped = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		WP_Mock::userFunction( 'esc_sql', array( 'return' => function ( $value ) {
			$this->escaped[] = $value;
			return addslashes( $value );
		} ) );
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
		WP_Mock::userFunction( 'delete_transient', array( 'return' => function ( $key ) {
			$this->site_transients[] = array( $this->blog_id, $key );
			return true;
		} ) );
		WP_Mock::userFunction( 'delete_site_transient', array( 'return' => function ( $key ) {
			$this->shared_transients[] = $key;
		} ) );
		WP_Mock::userFunction( 'get_users', array( 'return' => function () {
			$this->user_walks++;
			return array();
		} ) );
		WP_Mock::userFunction( 'wp_upload_dir', array( 'return' => function () {
			$base = WP_CONTENT_DIR . '/asc-uploads';
			return array( 'basedir' => 1 === $this->blog_id ? $base : $base . '/sites/' . $this->blog_id, 'error' => false );
		} ) );
		WP_Mock::userFunction( 'maybe_unserialize', array( 'return' => function ( $value ) {
			return is_string( $value ) ? unserialize( $value ) : $value; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
		} ) );
		WP_Mock::userFunction( 'maybe_serialize', array( 'return' => function ( $value ) {
			return serialize( $value ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		} ) );
		WP_Mock::userFunction( 'wp_cache_delete', array( 'return' => function ( $key, $group ) {
			$this->user_cache_cleared[] = array( $key, $group );
		} ) );
		WP_Mock::userFunction( 'switch_to_blog', array( 'return' => function ( $id ) {
			$this->blog_stack[] = $this->blog_id;
			$this->select_blog( $id );
		} ) );
		WP_Mock::userFunction( 'restore_current_blog', array( 'return' => function () {
			$this->select_blog( array_pop( $this->blog_stack ) );
		} ) );
	}

	protected function tearDown(): void {
		foreach ( array( $this->backup_fixture, $this->uploads_fixture ) as $fixture ) {
			if ( '' === $fixture || ! is_dir( $fixture ) ) {
				continue;
			}
			$items = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $fixture, \FilesystemIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::CHILD_FIRST
			);
			foreach ( $items as $item ) {
				$item->isDir() && ! $item->isLink() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
			}
			rmdir( $fixture );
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

	/** R5-10: the audit-log table name goes through esc_sql() before DROP TABLE. */
	public function test_wipe_escapes_the_log_table_name_before_dropping_it(): void {
		$this->network( array( 1 ) );
		$this->options = array( 1 => array( 'ai_site_connector_wipe_on_uninstall' => true ) );
		$this->run_uninstall();
		$this->assertSame( array( 'wp_1_ai_site_connector_log' ), $this->escaped );
		$this->assertContains( 'DROP TABLE IF EXISTS `wp_1_ai_site_connector_log`', $GLOBALS['wpdb']->queries );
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
		$this->assertSame( array( 'ai_site_connector_openapi_cache', 'ai_site_connector_remote_release', 'ai_site_connector_health_token' ), $this->shared_transients );
		$this->assertSame( 1, $this->blog_id );
	}

	public function test_single_site_opt_in_still_wipes_shared_cache(): void {
		WP_Mock::userFunction( 'is_multisite', array( 'return' => false ) );
		$this->options[1] = array( 'ai_site_connector_wipe_on_uninstall' => true );
		$this->run_uninstall();
		$this->assertSame( array(), $this->options[1] );
		$this->assertSame( array( 'ai_site_connector_openapi_cache', 'ai_site_connector_remote_release', 'ai_site_connector_health_token' ), $this->shared_transients );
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

	/** R5SEC-18: the wipe removes this site's rate-limit counter rows. */
	public function test_wipe_removes_rate_limit_counter_rows(): void {
		WP_Mock::userFunction( 'is_multisite', array( 'return' => false ) );
		$this->options[1] = array( 'ai_site_connector_wipe_on_uninstall' => true );
		$this->run_uninstall();
		$hits = array_values(
			array_filter(
				$GLOBALS['wpdb']->queries,
				static function ( $q ) {
					return is_string( $q ) && false !== strpos( $q, 'asc\\_rl\\_%' );
				}
			)
		);
		$this->assertCount( 1, $hits );
		$this->assertStringContainsString( 'DELETE FROM wp_1_options WHERE option_name LIKE', $hits[0] );
	}

	public function test_flash_transients_are_cleared_with_one_query_not_a_user_walk(): void {
		WP_Mock::userFunction( 'is_multisite', array( 'return' => false ) );
		$this->options[1] = array( 'ai_site_connector_wipe_on_uninstall' => true );
		$GLOBALS['wpdb']->option_rows['wp_1_options'] = array( '_transient_ai_site_connector_flash_7', '_transient_timeout_ai_site_connector_flash_7' );
		$this->run_uninstall();
		$this->assertSame( 0, $this->user_walks, 'uninstall must not load every user (COMPAT-08)' );
		$flash = $this->flash_deletes();
		$this->assertCount( 1, $flash );
		$this->assertStringContainsString( 'DELETE FROM wp_1_options WHERE option_name LIKE', $flash[0] );
		$this->assertStringContainsString( '\\_transient\\_ai\\_site\\_connector\\_flash\\_%', $flash[0] );
		$this->assertStringContainsString( '\\_transient\\_timeout\\_ai\\_site\\_connector\\_flash\\_%', $flash[0] );
		$this->assertSame(
			array( array( '_transient_ai_site_connector_flash_7', 'options' ), array( '_transient_timeout_ai_site_connector_flash_7', 'options' ) ),
			$this->user_cache_cleared,
			'the direct delete must not leave cached copies behind'
		);
	}

	public function test_flash_transients_are_cleared_per_site_on_multisite(): void {
		// Network removal runs in one request: each opted-in site's own options
		// table and its in-request option cache must both lose the flash rows.
		$this->network( array( 1, 5, 6 ) );
		$this->options[5] = array( 'ai_site_connector_wipe_on_uninstall' => true );
		$GLOBALS['wpdb']->option_rows['wp_5_options'] = array( '_transient_ai_site_connector_flash_9', '_transient_timeout_ai_site_connector_flash_9' );
		$GLOBALS['wpdb']->option_rows['wp_6_options'] = array( '_transient_ai_site_connector_flash_9' );
		$this->run_uninstall();
		$flash = $this->flash_deletes();
		$this->assertCount( 1, $flash, 'one delete for the one opted-in site' );
		$this->assertStringContainsString( 'DELETE FROM wp_5_options WHERE option_name LIKE', $flash[0] );
		$this->assertSame(
			array( array( '_transient_ai_site_connector_flash_9', 'options' ), array( '_transient_timeout_ai_site_connector_flash_9', 'options' ) ),
			$this->user_cache_cleared,
			'site 6 did not opt in, so its cached flash rows stay'
		);
		$this->assertSame( 1, $this->blog_id, 'blog context restored' );
	}

	public function test_no_flash_delete_when_none_exist(): void {
		WP_Mock::userFunction( 'is_multisite', array( 'return' => false ) );
		$this->options[1] = array( 'ai_site_connector_wipe_on_uninstall' => true );
		$this->run_uninstall();
		$this->assertSame( array(), $this->flash_deletes() );
		$this->assertCount( 1, array_filter( $GLOBALS['wpdb']->selects, function ( $q ) {
			return false !== strpos( $q, 'flash' );
		} ) );
	}

	/** R5SEC-20: credential-keyed counters and fingerprints go with the flash rows. */
	public function test_wipe_removes_rate_limit_counters_and_tools_list_fingerprints(): void {
		WP_Mock::userFunction( 'is_multisite', array( 'return' => false ) );
		$this->options[1] = array( 'ai_site_connector_wipe_on_uninstall' => true );
		$rows = array( '_transient_asc_rl_TEST_FAKE_HASH_1', '_transient_timeout_asc_rl_TEST_FAKE_HASH_1', '_transient_asc_mcp_tools_seen_7', '_transient_timeout_asc_mcp_tools_seen_7' );
		$GLOBALS['wpdb']->option_rows['wp_1_options'] = $rows;
		$this->run_uninstall();
		$deletes = $this->flash_deletes();
		$this->assertCount( 1, $deletes, 'one delete covers every per-site transient prefix' );
		foreach ( array( '\\_transient\\_asc\\_rl\\_%', '\\_transient\\_timeout\\_asc\\_rl\\_%', '\\_transient\\_asc\\_mcp\\_tools\\_seen\\_%', '\\_transient\\_timeout\\_asc\\_mcp\\_tools\\_seen\\_%' ) as $pattern ) {
			$this->assertStringContainsString( $pattern, $deletes[0] );
		}
		$this->assertSame(
			array_map( function ( $row ) {
				return array( $row, 'options' );
			}, $rows ),
			$this->user_cache_cleared
		);
	}

	/** R22QA-03: recent-changes hidden-row cursor tokens go with the other per-site transients. */
	public function test_wipe_removes_recent_changes_cursor_tokens(): void {
		WP_Mock::userFunction( 'is_multisite', array( 'return' => false ) );
		$this->options[1] = array( 'ai_site_connector_wipe_on_uninstall' => true );
		$rows = array( '_transient_ai_site_connector_recent_cursor_' . str_repeat( 'a', 32 ), '_transient_timeout_ai_site_connector_recent_cursor_' . str_repeat( 'a', 32 ) );
		$GLOBALS['wpdb']->option_rows['wp_1_options'] = $rows;
		$this->run_uninstall();
		$deletes = $this->flash_deletes();
		$this->assertCount( 1, $deletes );
		foreach ( array( '\\_transient\\_ai\\_site\\_connector\\_recent\\_cursor\\_%', '\\_transient\\_timeout\\_ai\\_site\\_connector\\_recent\\_cursor\\_%' ) as $pattern ) {
			$this->assertStringContainsString( $pattern, $deletes[0] );
		}
		$this->assertSame(
			array_map( function ( $row ) {
				return array( $row, 'options' );
			}, $rows ),
			$this->user_cache_cleared
		);
	}

	/** R5SEC-20: the cache purge cooldown and the updater health token are removed. */
	public function test_wipe_removes_purge_cooldown_and_health_token(): void {
		WP_Mock::userFunction( 'is_multisite', array( 'return' => false ) );
		$this->options[1] = array( 'ai_site_connector_wipe_on_uninstall' => true );
		$this->run_uninstall();
		$this->assertContains( array( 1, 'ai_site_connector_purge_cooldown' ), $this->site_transients );
		$this->assertContains( 'ai_site_connector_health_token', $this->shared_transients );
	}

	public function test_subsite_opt_in_removes_only_that_sites_counters_and_keeps_health_token(): void {
		$this->network( array( 1, 2 ) );
		$this->options[2] = array( 'ai_site_connector_wipe_on_uninstall' => true );
		$GLOBALS['wpdb']->option_rows['wp_1_options'] = array( '_transient_asc_rl_TEST_FAKE_HASH_1' );
		$GLOBALS['wpdb']->option_rows['wp_2_options'] = array( '_transient_asc_rl_TEST_FAKE_HASH_2' );
		$this->run_uninstall();
		$deletes = $this->flash_deletes();
		$this->assertCount( 1, $deletes );
		$this->assertStringContainsString( 'DELETE FROM wp_2_options', $deletes[0] );
		$this->assertSame( array( array( '_transient_asc_rl_TEST_FAKE_HASH_2', 'options' ) ), $this->user_cache_cleared );
		$this->assertSame( array( array( 2, 'ai_site_connector_purge_cooldown' ) ), array_values( array_filter( $this->site_transients, function ( $t ) {
			return 'ai_site_connector_purge_cooldown' === $t[1];
		} ) ) );
		$this->assertSame( array(), $this->shared_transients, 'the network health token stays for a subsite opt-in' );
	}

	public function test_default_uninstall_keeps_counters_cooldown_and_health_token(): void {
		WP_Mock::userFunction( 'is_multisite', array( 'return' => false ) );
		$GLOBALS['wpdb']->option_rows['wp_1_options'] = array( '_transient_asc_rl_TEST_FAKE_HASH_1' );
		$this->run_uninstall();
		$this->assertSame( array(), $GLOBALS['wpdb']->queries );
		$this->assertSame( array(), $this->site_transients );
		$this->assertSame( array(), $this->shared_transients );
	}

	private function flash_deletes(): array {
		return array_values( array_filter( $GLOBALS['wpdb']->queries, function ( $q ) {
			return is_string( $q ) && 0 === strpos( $q, 'DELETE FROM' ) && false !== strpos( $q, 'flash' );
		} ) );
	}

	/** Seed two users' password extras in the network usermeta table. */
	private function seed_extras(): array {
		$restricted = array(
			'scopes'       => array( array( 'method' => 'GET', 'route' => '/wp/v2/posts' ) ),
			'ip_allowlist' => array( '192.0.2.0/24' ),
			'expires_at'   => 1735689600,
			'created_by'   => 1,
		);
		$GLOBALS['wpdb']->usermeta_rows = array(
			5 => (object) array( 'umeta_id' => 5, 'user_id' => 7, 'meta_value' => serialize( array( 'TEST_FAKE_UUID_A' => $restricted + array( 'reminder_sent' => true, 'usage_counters' => array( '2026-01-01' => array( 'requests' => 3 ) ) ) ) ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
			9 => (object) array( 'umeta_id' => 9, 'user_id' => 8, 'meta_value' => serialize( array( 'TEST_FAKE_UUID_B' => array( 'created_by' => 1 ) ) ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		);
		return $restricted;
	}

	public function test_wipe_removes_usage_counters_but_keeps_password_restrictions(): void {
		$restricted = $this->seed_extras();
		WP_Mock::userFunction( 'is_multisite', array( 'return' => false ) );
		$this->options[1] = array( 'ai_site_connector_wipe_on_uninstall' => true );
		$this->run_uninstall();
		$rows = $GLOBALS['wpdb']->usermeta_rows;
		$this->assertSame( array( 'TEST_FAKE_UUID_A' => $restricted ), unserialize( $rows[5]->meta_value ), 'usage counters must be removed (COMPAT-09)' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
		$this->assertSame( array( 'TEST_FAKE_UUID_B' => array( 'created_by' => 1 ) ), unserialize( $rows[9]->meta_value ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
		$this->assertSame( array( array( 7, 'user_meta' ) ), $this->user_cache_cleared, 'only the changed user\'s cache is cleared' );
	}

	public function test_subsite_opt_in_leaves_network_user_meta_alone(): void {
		$this->seed_extras();
		$before = $GLOBALS['wpdb']->usermeta_rows[5]->meta_value;
		$this->network( array( 1, 2 ) );
		$this->options[2] = array( 'ai_site_connector_wipe_on_uninstall' => true );
		$this->run_uninstall();
		$this->assertSame( $before, $GLOBALS['wpdb']->usermeta_rows[5]->meta_value );
		$this->assertSame( 0, $GLOBALS['wpdb']->usermeta_reads );
	}

	public function test_default_uninstall_keeps_usage_counters(): void {
		$this->seed_extras();
		$before = $GLOBALS['wpdb']->usermeta_rows[5]->meta_value;
		WP_Mock::userFunction( 'is_multisite', array( 'return' => false ) );
		$this->run_uninstall();
		$this->assertSame( $before, $GLOBALS['wpdb']->usermeta_rows[5]->meta_value );
	}

	/** Legacy export files (0.16.0 and earlier) beside an unrelated file. */
	private function fake_exports( string $site_dir = '' ): string {
		$base = WP_CONTENT_DIR . '/asc-uploads';
		if ( '' === $this->uploads_fixture ) {
			$this->assertDirectoryDoesNotExist( $base, 'leftover fixture from an earlier run' );
			$this->uploads_fixture = $base;
		}
		$dir = $base . $site_dir . '/ai-site-connector/exports';
		mkdir( $dir, 0777, true );
		foreach ( array( 'media-manifest-20260101-120000.json', 'recent-changes-20260102-130000.json', 'site-manifest-20260103-140000.json', '.htaccess', 'index.html' ) as $name ) {
			file_put_contents( $dir . '/' . $name, '{"title":"TEST_FAKE_PRIVATE_TITLE"}' );
		}
		return $dir;
	}

	public function test_wipe_removes_legacy_export_files(): void {
		$dir = $this->fake_exports();
		WP_Mock::userFunction( 'is_multisite', array( 'return' => false ) );
		$this->options[1] = array( 'ai_site_connector_wipe_on_uninstall' => true );
		$this->run_uninstall();
		$this->assertDirectoryDoesNotExist( dirname( $dir ), 'export JSON must not stay publicly reachable (SEC2-20)' );
		$this->assertDirectoryExists( $this->uploads_fixture, 'the uploads directory itself is kept' );
	}

	public function test_wipe_keeps_files_it_did_not_write(): void {
		$dir = $this->fake_exports();
		file_put_contents( $dir . '/notes.txt', 'TEST_FAKE' );
		WP_Mock::userFunction( 'is_multisite', array( 'return' => false ) );
		$this->options[1] = array( 'ai_site_connector_wipe_on_uninstall' => true );
		$this->run_uninstall();
		$this->assertSame( array( '.', '..', 'notes.txt' ), scandir( $dir ) );
	}

	public function test_subsite_opt_in_removes_only_that_sites_exports(): void {
		$main = $this->fake_exports();
		$sub  = $this->fake_exports( '/sites/2' );
		$this->network( array( 1, 2 ) );
		$this->options[2] = array( 'ai_site_connector_wipe_on_uninstall' => true );
		$this->run_uninstall();
		$this->assertDirectoryDoesNotExist( $sub );
		$this->assertFileExists( $main . '/media-manifest-20260101-120000.json' );
	}

	public function test_default_uninstall_keeps_export_files(): void {
		$dir = $this->fake_exports();
		WP_Mock::userFunction( 'is_multisite', array( 'return' => false ) );
		$this->run_uninstall();
		$this->assertFileExists( $dir . '/site-manifest-20260103-140000.json' );
	}
}
