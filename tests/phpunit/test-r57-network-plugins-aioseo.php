<?php
/**
 * Round 57: network-activated plugins count as active on every surface
 * (R57API-01), and AIOSEO rows load in one batch (R57QA-01).
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class R57NetworkPluginsAioseoTest extends TestCase {

	/** @var mixed */
	private $wpdb;

	protected function setUp(): void {
		WP_Mock::setUp();
		$root = dirname( __DIR__, 2 ) . '/includes/';
		require_once $root . 'class-diagnostics.php';
		require_once $root . 'class-permissions.php';
		require_once $root . 'class-seo-abstraction.php';
		require_once $root . 'rest/class-rest-read.php';
		$this->wpdb = isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null;
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->wpdb;
		WP_Mock::tearDown();
	}

	private function mock_plugins( bool $multisite ): void {
		WP_Mock::userFunction( 'is_multisite', array( 'return' => $multisite ) );
		WP_Mock::userFunction( 'get_option', array( 'return' => array( 'site/site.php', 'both/both.php' ) ) );
		WP_Mock::userFunction(
			'get_site_option',
			array(
				'return' => array(
					'wordpress-seo/wp-seo.php' => 1700000000,
					'both/both.php'            => 1700000000,
				),
			)
		);
	}

	public function test_active_plugin_files_merges_the_network_list_once(): void {
		$this->mock_plugins( true );
		$this->assertSame(
			array( 'site/site.php', 'both/both.php', 'wordpress-seo/wp-seo.php' ),
			\AI_Site_Connector_Diagnostics::active_plugin_files()
		);
	}

	public function test_active_plugin_files_ignores_the_network_list_on_a_single_site(): void {
		$this->mock_plugins( false );
		$this->assertSame( array( 'site/site.php', 'both/both.php' ), \AI_Site_Connector_Diagnostics::active_plugin_files() );
	}

	public function test_plugins_route_reports_network_activated_plugins_active(): void {
		$this->mock_plugins( true );
		\Patchwork\redefine(
			'AI_Site_Connector_Permissions::require_permission',
			static function () {
				return true;
			}
		);
		WP_Mock::userFunction(
			'get_plugins',
			array(
				'return' => array(
					'site/site.php'            => array( 'Name' => 'Site' ),
					'wordpress-seo/wp-seo.php' => array( 'Name' => 'Yoast' ),
					'off/off.php'              => array( 'Name' => 'Off' ),
				),
			)
		);
		WP_Mock::userFunction( 'rest_ensure_response', array( 'return_arg' => 0 ) );
		$rows = \AI_Site_Connector_REST_Read::route_plugins( new \WP_REST_Request() );
		$this->assertSame(
			array(
				'site/site.php'            => true,
				'wordpress-seo/wp-seo.php' => true,
				'off/off.php'              => false,
			),
			array_column( $rows, 'active', 'file' )
		);
	}

	public function test_aioseo_rows_use_one_table_check_and_one_row_query(): void {
		$GLOBALS['wpdb'] = new class() {
			/** @var string */
			public $prefix = 'wp_';
			/** @var array */
			public $queries = array();
			/** @var bool */
			public $table = true;
			public function prepare( $query, ...$args ) {
				$args = isset( $args[0] ) && is_array( $args[0] ) ? $args[0] : $args;
				return vsprintf( $query, $args );
			}
			public function esc_like( $text ) {
				return $text;
			}
			public function get_var( $query ) {
				$this->queries[] = $query;
				return $this->table ? 'wp_aioseo_posts' : null;
			}
			public function get_results( $query ) {
				$this->queries[] = $query;
				return array(
					array( 'post_id' => '7', 'title' => 'Seven' ),
					array( 'post_id' => '9', 'title' => 'Nine' ),
					array( 'post_id' => '9', 'title' => 'Duplicate' ),
				);
			}
		};
		WP_Mock::userFunction( 'esc_sql', array( 'return_arg' => 0 ) );

		$rows = \AI_Site_Connector_SEO::aioseo_rows( array( 7, '8', 9, 9, 0 ) );
		$this->assertSame( array( 7, 9 ), array_keys( $rows ) );
		$this->assertSame( 'Nine', $rows[9]['title'], 'the first row wins' );
		$this->assertSame(
			array( 'SHOW TABLES LIKE wp_aioseo_posts', 'SELECT * FROM wp_aioseo_posts WHERE post_id IN (7,8,9)' ),
			$GLOBALS['wpdb']->queries
		);

		$GLOBALS['wpdb']->queries = array();
		$this->assertSame( array(), \AI_Site_Connector_SEO::aioseo_rows( array() ) );
		$this->assertSame( array(), $GLOBALS['wpdb']->queries, 'an empty page asks nothing' );

		$GLOBALS['wpdb']->table = false;
		$this->assertSame( array(), \AI_Site_Connector_SEO::aioseo_rows( array( 7 ) ) );
		$this->assertCount( 1, $GLOBALS['wpdb']->queries, 'no row query without the table' );
	}
}
