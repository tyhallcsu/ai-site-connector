<?php
/**
 * R5API-19: WooCommerce product listings apply the per-row read rule in the
 * query (a posts_where clause on the marked WP_Query), so total,
 * total_pages and has_more count only products the caller can read.
 *
 * Runs in separate processes: mocking wc_get_products() defines it, which
 * would make WooCommerce look active to every later test.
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
class IntegrationsProductScopeTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-integrations.php';
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		\Patchwork\restoreAll();
		WP_Mock::tearDown();
	}

	/**
	 * Run products() as a caller holding $caps; returns the wc_get_products() args.
	 */
	private static function product_query_for( array $caps, array $args ) {
		$seen = null;
		WP_Mock::userFunction( 'get_post_type_object' )->andReturn( null );
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 7 );
		WP_Mock::userFunction( 'current_user_can' )->andReturnUsing(
			function ( $cap ) use ( $caps ) {
				return in_array( $cap, $caps, true );
			}
		);
		$removed = array();
		WP_Mock::userFunction( 'remove_filter' )->andReturnUsing(
			function ( $hook ) use ( &$removed ) {
				$removed[] = $hook;
				return true;
			}
		);
		WP_Mock::userFunction( 'wc_get_products' )->andReturnUsing(
			function ( $query ) use ( &$seen, &$removed ) {
				self::assertSame( array(), $removed, 'the scope filter is active while the query runs' );
				$seen = $query;
				return (object) array(
					'products'      => array(),
					'total'         => 0,
					'max_num_pages' => 0,
				);
			}
		);
		$res = \AI_Site_Connector_Integrations::products( $args );
		self::assertIsArray( $res );
		self::assertFalse( $res['has_more'] );
		self::assertSame( isset( $seen[ \AI_Site_Connector_Integrations::PRODUCT_SCOPE_VAR ] ) ? array( 'posts_where' ) : array(), $removed, 'the scope filter never outlives the call' );
		return $seen;
	}

	/**
	 * R55API-01: page=PHP_INT_MAX (what REST makes of a 20-digit page)
	 * would make (page - 1) * limit wrap into a bogus offset. products()
	 * refuses it before querying; the last valid page still runs.
	 */
	public function test_products_refuse_a_page_whose_offset_overflows_r55api01(): void {
		WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
		$calls = 0;
		WP_Mock::userFunction( 'wc_get_products' )->andReturnUsing(
			function () use ( &$calls ) {
				++$calls;
				return (object) array(
					'products'      => array(),
					'total'         => 0,
					'max_num_pages' => 0,
				);
			}
		);
		$res = \AI_Site_Connector_Integrations::products( array( 'limit' => 3, 'page' => PHP_INT_MAX ) );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'rest_invalid_param', $res->get_error_code() );
		$this->assertSame( 400, $res->get_error_data()['status'] );
		$this->assertSame( 0, $calls, 'no query runs for an overflowing page' );

		$last = \AI_Site_Connector_Paging::max_page( 3 );
		$res  = \AI_Site_Connector_Integrations::products( array( 'limit' => 3, 'page' => $last ) );
		$this->assertIsArray( $res );
		$this->assertSame( $last, $res['page'] );
		$this->assertSame( 1, $calls );
	}

	/**
	 * R57API-02: an invalid include or category is refused before querying;
	 * an emptied list would reach wc_get_products() as "no filter".
	 */
	public function test_products_refuse_invalid_include_and_category_r57api02(): void {
		WP_Mock::userFunction( 'sanitize_title' )->andReturnUsing(
			static function ( $slug ) {
				return trim( $slug, '!' );
			}
		);
		WP_Mock::userFunction( 'absint' )->andReturnUsing(
			static function ( $n ) {
				return abs( (int) $n );
			}
		);
		WP_Mock::userFunction( 'wc_get_products', array( 'return' => array() ) );
		$cases = array(
			array( 'include', 'abc' ),
			array( 'include', '0' ),
			array( 'include', '-5' ),
			array( 'include', '5,abc' ),
			array( 'category', '!!!' ),
			array( 'category', 'shirts,!!!' ),
		);
		foreach ( $cases as list( $param, $value ) ) {
			$res = \AI_Site_Connector_Integrations::products( array( $param => $value ) );
			$this->assertInstanceOf( \WP_Error::class, $res, "$param=$value" );
			$this->assertSame( array( 'status' => 400, 'param' => $param ), $res->get_error_data(), "$param=$value" );
		}
	}

	public function test_products_pass_valid_include_and_category_r57api02(): void {
		WP_Mock::userFunction( 'sanitize_title', array( 'return_arg' => 0 ) );
		$query = self::product_query_for( array(), array( 'include' => '5, 7', 'category' => 'shirts,0' ) );
		$this->assertSame( array( 5, 7 ), $query['include'] );
		$this->assertSame( array( 'shirts', '0' ), $query['category'] );
	}

	public function test_products_without_include_or_category_stay_unfiltered_r57api02(): void {
		$query = self::product_query_for( array(), array( 'include' => null, 'category' => '' ) );
		$this->assertArrayNotHasKey( 'include', $query );
		$this->assertArrayNotHasKey( 'category', $query );
	}

	/**
	 * R58API-05: "0" is a filter, not "no filter". WooCommerce ignores a
	 * falsy SKU, so the value must be truthy and still trim to "0".
	 */
	public function test_products_pass_zero_search_and_sku_r58api05(): void {
		$query = self::product_query_for( array(), array( 'search' => '0', 'sku' => '0' ) );
		$this->assertSame( '0', $query['s'] );
		$this->assertTrue( (bool) $query['sku'], 'WooCommerce would drop a falsy SKU' );
		$this->assertSame( '0', trim( $query['sku'] ) );
	}

	public function test_products_without_search_or_sku_stay_unfiltered_r58api05(): void {
		$query = self::product_query_for( array(), array( 'search' => '', 'sku' => null ) );
		$this->assertArrayNotHasKey( 's', $query );
		$this->assertArrayNotHasKey( 'sku', $query );
	}

	public function test_products_pass_other_skus_unchanged_r58api05(): void {
		$query = self::product_query_for( array(), array( 'sku' => 'AB-10' ) );
		$this->assertSame( 'AB-10', $query['sku'] );
	}

	public function test_products_scope_unreadable_rows_in_the_query_so_totals_match(): void {
		WP_Mock::expectFilterAdded( 'posts_where', array( \AI_Site_Connector_Integrations::class, 'scope_product_where' ), 10, 2 );
		$query = self::product_query_for( array( 'edit_products' ), array( 'status' => 'any' ) );
		$this->assertSame(
			array(
				'user'   => 7,
				'others' => array( 'publish' ),
			),
			$query[ \AI_Site_Connector_Integrations::PRODUCT_SCOPE_VAR ],
			'a caller who cannot edit others\' products only counts published rows and their own'
		);

		$GLOBALS['wpdb'] = new FakeProductWpdb();
		$marked          = new FakeProductQuery( $query[ \AI_Site_Connector_Integrations::PRODUCT_SCOPE_VAR ] );
		$this->assertSame(
			" AND 1=1 AND ( wp_posts.post_status IN ( 'publish' ) OR wp_posts.post_author = 7 )",
			\AI_Site_Connector_Integrations::scope_product_where( ' AND 1=1', $marked )
		);
		$this->assertSame( ' AND 1=1', \AI_Site_Connector_Integrations::scope_product_where( ' AND 1=1', new FakeProductQuery( null ) ), 'unmarked queries are untouched' );
		unset( $GLOBALS['wpdb'] );
	}

	public function test_products_scope_lets_editors_see_others_drafts_but_not_private_rows(): void {
		$query = self::product_query_for( array( 'edit_products', 'edit_others_products' ), array( 'status' => 'any' ) );
		$this->assertSame( array( 'publish', 'draft', 'pending' ), $query[ \AI_Site_Connector_Integrations::PRODUCT_SCOPE_VAR ]['others'], 'others\' scheduled rows also need edit_published_products' );
	}

	public function test_products_scope_includes_others_scheduled_rows_with_edit_published(): void {
		$query = self::product_query_for( array( 'edit_products', 'edit_others_products', 'edit_published_products' ), array( 'status' => 'any' ) );
		$this->assertSame( array( 'publish', 'draft', 'pending', 'future' ), $query[ \AI_Site_Connector_Integrations::PRODUCT_SCOPE_VAR ]['others'] );
	}

	public function test_products_scope_limits_a_draft_listing_to_own_rows(): void {
		$query = self::product_query_for( array( 'edit_products' ), array( 'status' => 'draft' ) );
		$this->assertSame( array(), $query[ \AI_Site_Connector_Integrations::PRODUCT_SCOPE_VAR ]['others'], 'own drafts only' );
		$GLOBALS['wpdb'] = new FakeProductWpdb();
		$this->assertSame(
			' AND wp_posts.post_author = 7',
			\AI_Site_Connector_Integrations::scope_product_where( '', new FakeProductQuery( $query[ \AI_Site_Connector_Integrations::PRODUCT_SCOPE_VAR ] ) )
		);
		unset( $GLOBALS['wpdb'] );
	}

	public function test_products_query_is_unscoped_for_published_listings(): void {
		$query = self::product_query_for( array(), array() );
		$this->assertArrayNotHasKey( \AI_Site_Connector_Integrations::PRODUCT_SCOPE_VAR, $query );
	}

	public function test_products_query_is_unscoped_for_shop_managers(): void {
		$query = self::product_query_for( array( 'edit_products', 'edit_others_products', 'edit_published_products', 'read_private_products' ), array( 'status' => 'any' ) );
		$this->assertArrayNotHasKey( \AI_Site_Connector_Integrations::PRODUCT_SCOPE_VAR, $query );
	}
}

/**
 * WP_Query stand-in carrying the product read-scope var.
 */
class FakeProductQuery {
	private $scope;
	public function __construct( $scope ) { $this->scope = $scope; }
	public function get( $key ) { return \AI_Site_Connector_Integrations::PRODUCT_SCOPE_VAR === $key ? $this->scope : ''; }
}

/**
 * Minimal wpdb for prepare().
 */
class FakeProductWpdb {
	public $posts = 'wp_posts';
	public function prepare( $sql, ...$args ) {
		$args = ( 1 === count( $args ) && is_array( $args[0] ) ) ? $args[0] : $args;
		$args = array_map(
			function ( $a ) {
				return is_int( $a ) ? $a : "'" . addslashes( (string) $a ) . "'";
			},
			$args
		);
		return vsprintf( $sql, $args );
	}
}
