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

	/** @dataProvider key_filters */
	public function test_key_filter_refuses_any_entry_that_is_not_a_key_r58api05_r58qa02( $value, $expected ): void {
		$this->assert_filter( $expected, 'status', \AI_Site_Connector_Params::key_filter( 'status', $value ) );
	}

	public static function key_filters(): array {
		return array(
			'no filter'       => array( '', array() ),
			'null'            => array( null, array() ),
			'empty list'      => array( array(), array() ),
			'comma separated' => array( ' Post, PAGE,,post,', array( 'post', 'page' ) ),
			'sparse array'    => array( array( 4 => 'DRAFT', 8 => '', 10 => 'draft', 11 => 'Private' ), array( 'draft', 'private' ) ),
			'zero'            => array( '0', array( '0' ) ),
			'punctuation'     => array( '!!!', null ),
			'one bad entry'   => array( 'page,!!!', null ),
			'bad list entry'  => array( array( 'page', '!!!' ), null ),
			'repaired to any' => array( 'any!', null ),
			'only separators' => array( ' , ', null ),
			'nested list'     => array( array( array( 'page' ) ), null ),
		);
	}

	/** @dataProvider id_filters */
	public function test_id_filter_refuses_any_entry_that_is_not_a_positive_integer_r57api02( $value, $expected ): void {
		$this->assert_filter( $expected, 'include', \AI_Site_Connector_Params::id_filter( 'include', $value ) );
	}

	public static function id_filters(): array {
		return array(
			'no filter'       => array( '', array() ),
			'null'            => array( null, array() ),
			'empty list'      => array( array(), array() ),
			'ids'             => array( ' 5, 7,5,', array( 5, 7 ) ),
			'list'            => array( array( 5, '7' ), array( 5, 7 ) ),
			'word'            => array( 'abc', null ),
			'zero'            => array( '0', null ),
			'negative'        => array( '-5', null ),
			'decimal'         => array( '5.5', null ),
			'numeric prefix'  => array( '5abc', null ),
			'one bad entry'   => array( '5,abc', null ),
			'only separators' => array( ' , ', null ),
			'nested list'     => array( array( array( 5 ) ), null ),
			'boolean'         => array( array( true ), null ),
		);
	}

	/** @dataProvider slug_filters */
	public function test_slug_filter_refuses_any_entry_that_is_not_a_slug_r57api02( $value, $expected ): void {
		WP_Mock::userFunction( 'sanitize_title' )->andReturnUsing(
			static function ( $slug ) {
				return trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( $slug ) ), '-' );
			}
		);
		$this->assert_filter( $expected, 'slug', \AI_Site_Connector_Params::slug_filter( 'slug', $value ) );
	}

	public static function slug_filters(): array {
		return array(
			'no filter'       => array( '', array() ),
			'slugs'           => array( 'News, sale,news,,', array( 'news', 'sale' ) ),
			'zero slug'       => array( '0', array( '0' ) ),
			'punctuation'     => array( '!!!', null ),
			'one bad entry'   => array( 'news,!!!', null ),
			'only separators' => array( ',', null ),
		);
	}

	private function assert_filter( $expected, $param, $actual ): void {
		if ( null !== $expected ) {
			$this->assertSame( $expected, $actual );
			return;
		}
		$this->assertInstanceOf( \WP_Error::class, $actual );
		$this->assertSame( 'asc_invalid_param', $actual->get_error_code() );
		$this->assertSame( array( 'status' => 400, 'param' => $param ), $actual->get_error_data() );
		$this->assertStringContainsString( $param, $actual->get_error_message() );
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
