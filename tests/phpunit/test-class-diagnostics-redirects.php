<?php
/**
 * Redirect query bounds and explicit projection regression tests (OPS-17).
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class DiagnosticsRedirectsTest extends TestCase {
	/** @var string[] Values passed through esc_sql(). */
	private $escaped = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-diagnostics.php';
		$this->escaped = array();
		WP_Mock::userFunction( 'esc_sql', array( 'return' => function ( $value ) {
			$this->escaped[] = $value;
			return addslashes( $value );
		} ) );
		WP_Mock::userFunction( 'is_serialized', array( 'return' => false ) );
		if ( ! defined( 'ARRAY_A' ) ) {
			define( 'ARRAY_A', 'ARRAY_A' );
		}
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public static function table_adapters(): array {
		return array(
			array( 'rankmath', 'rank_math_redirections', 'id, sources, url_to, header_code, status' ),
			array( 'redirection', 'redirection_items', 'id, url, action_data, action_code, regex, match_type, status' ),
			array( 'aioseo', 'aioseo_redirects', 'id, source_url, target_url, type, regex, enabled' ),
		);
	}

	private function database( $table ) {
		$db = \Mockery::mock();
		$db->prefix = 'wp_';
		$db->shouldReceive( 'esc_like' )->once()->with( $table )->andReturn( $table );
		$db->shouldReceive( 'prepare' )->with( 'SHOW TABLES LIKE %s', $table )->andReturn( 'table_probe' );
		$db->shouldReceive( 'get_var' )->once()->with( 'table_probe' )->andReturn( $table );
		return $db;
	}

	/** @dataProvider table_adapters */
	public function test_cursor_query_projects_columns_and_avoids_count_and_offset( $adapter, $suffix, $columns ): void {
		$table = 'wp_' . $suffix;
		$db = $this->database( $table );
		$db->shouldReceive( 'prepare' )->once()->with( "SELECT {$columns} FROM {$table} WHERE id > %d ORDER BY id ASC LIMIT %d", 200, 3 )->andReturn( 'cursor_query' );
		$db->shouldReceive( 'get_results' )->once()->with( 'cursor_query', ARRAY_A )->andReturn( array( array( 'id' => 201 ), array( 'id' => 205 ), array( 'id' => 999 ) ) );
		$method = new \ReflectionMethod( \AI_Site_Connector_Diagnostics::class, 'redirects_' . $adapter );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		$page = $method->invoke( null, $db, 2, 0, 200 );
		$this->assertSame( array( 201, 205 ), array_column( $page['rows'], 'id' ) );
		$this->assertNull( $page['total'] );
		$this->assertTrue( $page['has_more'] );
		$this->assertTrue( $page['has_rows'] );
	}

	/** @dataProvider table_adapters */
	public function test_legacy_offset_keeps_counts_but_projects_only_used_columns( $adapter, $suffix, $columns ): void {
		$table = 'wp_' . $suffix;
		$db = $this->database( $table );
		$db->shouldReceive( 'get_var' )->once()->with( "SELECT COUNT(*) FROM {$table}" )->andReturn( '10' );
		$db->shouldReceive( 'prepare' )->once()->with( "SELECT {$columns} FROM {$table} ORDER BY id ASC LIMIT %d OFFSET %d", 2, 3 )->andReturn( 'offset_query' );
		$db->shouldReceive( 'get_results' )->once()->with( 'offset_query', ARRAY_A )->andReturn( array( array( 'id' => 4 ), array( 'id' => 5 ) ) );
		$method = new \ReflectionMethod( \AI_Site_Connector_Diagnostics::class, 'redirects_' . $adapter );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		$page = $method->invoke( null, $db, 2, 3, null );
		$this->assertSame( 10, $page['total'] );
		$this->assertSame( array( 4, 5 ), array_column( $page['rows'], 'id' ) );
		$this->assertTrue( $page['has_more'] );
	}

	/**
	 * R5-10: the interpolated table and column identifiers go through
	 * esc_sql() before reaching the query (Plugin Check UnescapedDBParameter).
	 *
	 * @dataProvider table_adapters
	 */
	public function test_table_and_columns_are_escaped_before_interpolation( $adapter, $suffix, $columns ): void {
		$table = 'wp_' . $suffix;
		$db = $this->database( $table );
		$db->shouldReceive( 'get_var' )->once()->with( "SELECT COUNT(*) FROM {$table}" )->andReturn( '0' );
		$db->shouldReceive( 'prepare' )->once()->with( "SELECT {$columns} FROM {$table} ORDER BY id ASC LIMIT %d OFFSET %d", 2, 0 )->andReturn( 'offset_query' );
		$db->shouldReceive( 'get_results' )->once()->with( 'offset_query', ARRAY_A )->andReturn( array() );
		$method = new \ReflectionMethod( \AI_Site_Connector_Diagnostics::class, 'redirects_' . $adapter );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		$method->invoke( null, $db, 2, 0, null );
		$this->assertSame( array( $table, $columns ), $this->escaped );
	}

	public function test_escaped_identifiers_are_what_reach_the_query(): void {
		$db = \Mockery::mock();
		$db->shouldReceive( 'get_var' )->once()->with( "SELECT COUNT(*) FROM wp_x\\'y" )->andReturn( '0' );
		$db->shouldReceive( 'prepare' )->once()->with( "SELECT id FROM wp_x\\'y ORDER BY id ASC LIMIT %d OFFSET %d", 2, 0 )->andReturn( 'offset_query' );
		$db->shouldReceive( 'get_results' )->once()->with( 'offset_query', ARRAY_A )->andReturn( array() );
		$method = new \ReflectionMethod( \AI_Site_Connector_Diagnostics::class, 'redirects_table_page' );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		$page = $method->invoke( null, $db, "wp_x'y", 'id', 2, 0, null );
		$this->assertSame( 0, $page['total'] );
	}

	public function test_cursor_rejects_offset_even_when_cursor_starts_at_zero(): void {
		$result = \AI_Site_Connector_Diagnostics::redirects( array( 'after_id' => 0, 'offset' => 1 ) );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 400, $result->get_error_data()['status'] );
	}
}
