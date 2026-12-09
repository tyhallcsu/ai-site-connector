<?php
/**
 * Shared service parameter parsing regressions.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class ParamsTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	/** @dataProvider key_lists */
	public function test_key_lists_are_sanitized_deduplicated_and_reindexed( $value, $expected ): void {
		$this->assertSame( $expected, \AI_Site_Connector_Params::list_arg( $value ) );
	}

	public static function key_lists(): array {
		return array(
			'comma separated' => array( ' Post, PAGE,,post,@', array( 'post', 'page' ) ),
			'sparse array' => array( array( 4 => 'DRAFT', 8 => '', 10 => 'draft', 11 => 'Private' ), array( 'draft', 'private' ) ),
			'empty input' => array( '', array() ),
			'zero slug is not empty' => array( '0', array( '0' ) ),
		);
	}

	public function test_list_sanitizer_is_applied_before_deduplication(): void {
		$sanitize = static function ( $value ) {
			return str_replace( ' ', '-', strtolower( trim( $value ) ) );
		};
		$this->assertSame(
			array( 'test-term', '%e6%96%87' ),
			\AI_Site_Connector_Params::list_arg( 'Test Term,test-term,%e6%96%87,', $sanitize )
		);
	}

	public function test_invalid_parameter_retains_the_service_error_contract(): void {
		$error = \AI_Site_Connector_Params::invalid( 'limit', 'limit must be positive.' );
		$this->assertSame( 'asc_invalid_param', $error->get_error_code() );
		$this->assertSame( 'limit must be positive.', $error->get_error_message() );
		$this->assertSame( array( 'status' => 400, 'param' => 'limit' ), $error->get_error_data() );
	}

	/**
	 * HOTFIX-72b: filtered upload_dir values pass through untouched, keys
	 * dropped by a filter stay absent, and the create flag is forwarded.
	 */
	public function test_upload_dir_passes_filtered_values_through(): void {
		WP_Mock::userFunction(
			'wp_upload_dir',
			array(
				'times'  => 1,
				'args'   => array( null, false ),
				'return' => array( 'error' => 'Unable to create directory.' ),
			)
		);
		WP_Mock::userFunction(
			'wp_upload_dir',
			array(
				'times'  => 1,
				'args'   => array( null, true ),
				'return' => array( 'basedir' => '/tmp/uploads', 'error' => false ),
			)
		);

		$this->assertSame( array( 'error' => 'Unable to create directory.' ), \AI_Site_Connector_Params::upload_dir() );
		$this->assertSame( array( 'basedir' => '/tmp/uploads', 'error' => false ), \AI_Site_Connector_Params::upload_dir( true ) );
	}

	public function test_rest_routes_returns_the_server_route_map(): void {
		$routes = array( '/asc/v1/ping' => array( array( 'methods' => array( 'GET' => true ) ) ) );
		$server = new class( $routes ) {
			private $routes;
			public function __construct( $routes ) {
				$this->routes = $routes;
			}
			public function get_routes() {
				return $this->routes;
			}
		};

		$this->assertSame( $routes, \AI_Site_Connector_Params::rest_routes( $server ) );
	}
}
