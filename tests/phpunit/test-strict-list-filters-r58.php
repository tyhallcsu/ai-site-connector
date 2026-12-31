<?php
/**
 * R58API-05, R58QA-02: inventory, link scan, recent-changes and
 * page-builder refuse a malformed list filter before querying, instead of
 * dropping the bad entry and returning a wider (or another post's) result.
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
class StrictListFiltersR58Test extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'params', 'content-inventory', 'link-scanner', 'export', 'diagnostics' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		WP_Mock::userFunction( 'wp_parse_args' )->andReturnUsing(
			static function ( $args, $defaults ) {
				return array_merge( $defaults, $args );
			}
		);
		WP_Mock::userFunction( 'get_post_types' )->andReturn(
			array(
				'post' => 'post',
				'page' => 'page',
			)
		);
		WP_Mock::userFunction( 'get_post_stati' )->andReturn(
			array(
				'publish' => 'publish',
				'draft'   => 'draft',
			)
		);
	}

	protected function tearDown(): void {
		\Patchwork\restoreAll();
		WP_Mock::tearDown();
	}

	/** @dataProvider bad_filters */
	public function test_service_refuses_a_malformed_filter( $callback, $param, $value, $code ): void {
		$res = call_user_func( $callback, array( $param => $value ) );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( $code, $res->get_error_code() );
		$this->assertSame( array( 'status' => 400, 'param' => $param ), $res->get_error_data() );
	}

	public static function bad_filters(): array {
		$cases = array();
		foreach ( array( 'AI_Site_Connector_Content_Inventory::query', 'AI_Site_Connector_Link_Scanner::scan' ) as $callback ) {
			foreach ( array( 'post_type' => 'page,!!!', 'status' => 'draft,!!!' ) as $param => $mixed ) {
				foreach ( array( '!!!', $mixed ) as $value ) {
					$cases[ "$callback $param=$value" ] = array( $callback, $param, $value, 'asc_invalid_param' );
				}
			}
			$cases[ "$callback status=any!" ] = array( $callback, 'status', 'any!', 'asc_invalid_param' );
		}
		foreach ( array( array( '!!!' ), array( 'page', '!!!' ) ) as $value ) {
			$cases[ 'recent_changes ' . implode( ',', $value ) ] = array( 'AI_Site_Connector_Export::recent_changes', 'post_types', $value, 'rest_invalid_param' );
		}
		foreach ( array( '-5', '5,abc', array( -5 ), array( 5, 0 ) ) as $value ) {
			$cases[ 'page_builder ' . json_encode( $value ) ] = array( 'AI_Site_Connector_Diagnostics::page_builder', 'post_ids', $value, 'asc_invalid_param' );
		}
		return $cases;
	}
}
