<?php
/**
 * Lane asc12-paging: one paging contract across tools (R5API-17) and
 * core-proxy schemas that declare the bounds and statuses the code
 * enforces (R5API-15). WordPress-backed behaviour (REST alias mapping on
 * real routes, MCP validation end to end) is covered in
 * tests/integration/test-paging-contract.php.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * WP_REST_Request with the parameter API the unit stub leaves out.
 */
class Paging_Fake_Request extends \WP_REST_Request {
	/** @var array */
	public $params = array();
	/** @var array */
	public $defaults = array();

	public function get_param( $key ) {
		if ( array_key_exists( $key, $this->params ) ) {
			return $this->params[ $key ];
		}
		return isset( $this->defaults[ $key ] ) ? $this->defaults[ $key ] : null;
	}

	public function set_param( $key, $value ) {
		$this->params[ $key ] = $value;
	}

	public function get_query_params() {
		return $this->query;
	}

	public function get_body_params() {
		return $this->body_params;
	}

	public function get_json_params() {
		return null;
	}
}

class PagingR5API17Test extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once __DIR__ . '/fixtures/wp-user-stub.php';
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'content-batch', 'block-edit', 'integrations', 'network', 'extension-tools', 'rest-controller', 'mcp-server', 'app-password-resolver' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		foreach ( array( 'prompts', 'read-tools', 'list-changed' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-' . $file . '.php';
		}
	}

	protected function tearDown(): void {
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		WP_Mock::tearDown();
	}

	/**
	 * @param string $route  Route.
	 * @param array  $query  Query params the client sent.
	 * @param array  $defaults Schema defaults.
	 * @return Paging_Fake_Request
	 */
	private static function request( $route, array $query, array $defaults = array() ) {
		$request           = new Paging_Fake_Request( 'GET', $route );
		$request->query    = $query;
		$request->params   = $query;
		$request->defaults = $defaults;
		return $request;
	}

	/**
	 * @param string $name Tool name.
	 * @return array Tool definition.
	 */
	private static function core_tool( $name ) {
		foreach ( \AI_Site_Connector_MCP_Server::core_tools() as $def ) {
			if ( $name === $def['name'] ) {
				return $def;
			}
		}
		self::fail( 'no core tool ' . $name );
	}

	/**
	 * @param string $name Tool name.
	 * @return array Tool definition.
	 */
	private static function read_tool( $name ) {
		foreach ( \AI_Site_Connector_MCP_Read_Tools::definitions() as $def ) {
			if ( $name === $def['name'] ) {
				return $def;
			}
		}
		self::fail( 'no read tool ' . $name );
	}

	/**
	 * @param string $name Catalog tool name.
	 * @return array Catalog entry.
	 */
	private static function catalog_entry( $name ) {
		foreach ( \AI_Site_Connector_Extension_Tools::catalog() as $entry ) {
			if ( $name === $entry['name'] ) {
				return $entry;
			}
		}
		self::fail( 'no catalog entry ' . $name );
	}

	// --- R5API-17: the shared contract --------------------------------------

	public function test_normalize_accepts_both_vocabularies(): void {
		$p = '\AI_Site_Connector_Paging';
		$this->assertSame( array( 'limit' => 50, 'offset' => 0, 'page' => 1 ), $p::normalize( array(), 50, 100 ) );
		$this->assertSame( array( 'limit' => 20, 'offset' => 40, 'page' => null ), $p::normalize( array( 'limit' => 20, 'offset' => 40 ), 50, 100 ) );
		$this->assertSame( array( 'limit' => 20, 'offset' => 40, 'page' => 3 ), $p::normalize( array( 'per_page' => 20, 'page' => 3 ), 50, 100 ), 'per_page aliases limit, page maps to offset' );
		$this->assertSame( 7, $p::normalize( array( 'limit' => 7, 'per_page' => 30 ), 50, 100 )['limit'], 'canonical limit wins' );
		$this->assertSame( 5, $p::normalize( array( 'offset' => 5, 'page' => 9 ), 50, 100 )['offset'], 'offset wins over page' );
		$this->assertSame( 100, $p::normalize( array( 'limit' => 500 ), 50, 100 )['limit'] );
		$this->assertSame( 1, $p::normalize( array( 'limit' => 0 ), 50, 100 )['limit'] );
		$tools = $p::normalize( array( 'per_page' => 30, 'limit' => 12, 'page' => 2 ), 20, 100, 'per_page' );
		$this->assertSame( array( 'limit' => 30, 'offset' => 30, 'page' => 2 ), $tools, 'per_page is canonical on the per_page tools' );
		$this->assertSame( 12, $p::normalize( array( 'limit' => 12 ), 20, 100, 'per_page' )['limit'], 'limit aliases per_page' );
	}

	public function test_block_from_result_reads_each_route_shape(): void {
		$p = '\AI_Site_Connector_Paging';
		$this->assertSame(
			array( 'limit' => 10, 'offset' => 20, 'total' => 45, 'has_more' => true, 'next_offset' => 30 ),
			$p::block_from_result( array( 'items' => array(), 'total' => 45, 'next_offset' => 30, 'next_after_id' => 99 ), 10, 20 ),
			'offset route'
		);
		$this->assertSame(
			array( 'limit' => 10, 'offset' => 0, 'total' => null, 'has_more' => true, 'next_offset' => null ),
			$p::block_from_result( array( 'items' => array(), 'total' => null, 'next_after_id' => 99 ), 10, 0 ),
			'keyset-only route: no offset to follow'
		);
		$this->assertSame(
			array( 'limit' => 10, 'offset' => 0, 'total' => 50, 'has_more' => true, 'next_offset' => null ),
			$p::block_from_result( array( 'items' => array(), 'total' => 50, 'next_offset' => null, 'next_after_id' => 99 ), 10, 0 ),
			'keyset page: next_offset null but next_after_id set still has more (Codex review)'
		);
		$this->assertSame(
			array( 'limit' => 20, 'offset' => 40, 'total' => 61, 'has_more' => true, 'next_offset' => 60 ),
			$p::block_from_result( array( 'items' => array(), 'total' => 61, 'page' => 3, 'per_page' => 20, 'has_more' => true, 'next_page' => 4 ), 20, 0 ),
			'page-number route (WooCommerce products)'
		);
		$this->assertSame(
			array( 'limit' => 5, 'offset' => 0, 'total' => 3, 'has_more' => false, 'next_offset' => null ),
			$p::block_from_result( array( 'items' => array( 1, 2, 3 ), 'total' => 3 ), 5, 0 )
		);
	}

	public function test_rest_hook_maps_aliases_on_plugin_routes(): void {
		$args = \AI_Site_Connector_REST_Controller::paging_args( 100, 500 );

		$request = self::request( '/ai-site-connector/v1/export/content-inventory', array( 'per_page' => 25, 'page' => 3 ), array( 'limit' => 100, 'offset' => 0 ) );
		$this->assertNull( \AI_Site_Connector_Paging::apply_aliases( null, array( 'args' => $args ), $request ) );
		$this->assertSame( 25, $request->get_param( 'limit' ), 'per_page -> limit' );
		$this->assertSame( 50, $request->get_param( 'offset' ), 'page 3 of 25 -> offset 50' );

		$request = self::request( '/ai-site-connector/v1/export/content-inventory', array( 'limit' => 10, 'per_page' => 25, 'offset' => 7, 'page' => 3 ), array( 'limit' => 100, 'offset' => 0 ) );
		\AI_Site_Connector_Paging::apply_aliases( null, array( 'args' => $args ), $request );
		$this->assertSame( 10, $request->get_param( 'limit' ), 'limit wins' );
		$this->assertSame( 7, $request->get_param( 'offset' ), 'offset wins' );

		$request = self::request( '/wp/v2/posts', array( 'per_page' => 25, 'page' => 3 ), array( 'limit' => 100, 'offset' => 0 ) );
		\AI_Site_Connector_Paging::apply_aliases( null, array( 'args' => $args ), $request );
		$this->assertSame( 100, $request->get_param( 'limit' ), 'core routes are left alone' );

		// A native page argument (WooCommerce products) is not an offset alias.
		$native  = array(
			'limit'  => array( 'type' => 'integer' ),
			'offset' => array( 'type' => 'integer' ),
			'page'   => array( 'type' => 'integer', 'default' => 1 ),
		);
		$request = self::request( '/ai-site-connector/v1/integrations/woocommerce/products', array( 'page' => 3 ), array( 'limit' => 20 ) );
		\AI_Site_Connector_Paging::apply_aliases( null, array( 'args' => $native ), $request );
		$this->assertNull( $request->get_param( 'offset' ) );

		$error = new \WP_Error( 'rest_invalid_param', 'bad' );
		$this->assertSame( $error, \AI_Site_Connector_Paging::apply_aliases( $error, array( 'args' => $args ), $request ), 'validation errors pass through' );
	}

	public function test_rest_hook_adds_the_pagination_block(): void {
		$args     = \AI_Site_Connector_REST_Controller::paging_args( 100, 500 );
		$request  = self::request( '/ai-site-connector/v1/export/content-inventory', array( 'limit' => 2, 'offset' => 4 ) );
		$response = new \WP_REST_Response(
			array(
				'items'       => array( 1, 2 ),
				'total'       => 9,
				'next_offset' => 6,
			)
		);
		$out      = \AI_Site_Connector_Paging::add_block( $response, array( 'args' => $args ), $request );
		$this->assertSame(
			array( 'limit' => 2, 'offset' => 4, 'total' => 9, 'has_more' => true, 'next_offset' => 6 ),
			$out->get_data()['pagination']
		);
		$this->assertSame( 6, $out->get_data()['next_offset'], 'route fields stay' );

		// Not a listing route, a list body, or a route that set its own block.
		$plain = new \WP_REST_Response( array( 'ok' => true ) );
		\AI_Site_Connector_Paging::add_block( $plain, array( 'args' => array( 'id' => array() ) ), $request );
		$this->assertArrayNotHasKey( 'pagination', $plain->get_data() );
		$list = new \WP_REST_Response( array( 1, 2 ) );
		\AI_Site_Connector_Paging::add_block( $list, array( 'args' => $args ), $request );
		$this->assertSame( array( 1, 2 ), $list->get_data() );
	}

	public function test_paging_args_declare_the_aliases_with_the_same_bounds(): void {
		$args = \AI_Site_Connector_REST_Controller::paging_args( 100, 500 );
		$this->assertSame( 500, $args['per_page']['maximum'] );
		$this->assertSame( 1, $args['per_page']['minimum'] );
		$this->assertSame( \AI_Site_Connector_Paging::LIMIT_ALIAS, $args['per_page']['description'] );
		$this->assertSame( \AI_Site_Connector_Paging::PAGE_ALIAS, $args['page']['description'] );
		$this->assertArrayNotHasKey( 'default', $args['per_page'], 'an alias must not shadow the limit default' );

		$no_offset = \AI_Site_Connector_REST_Controller::paging_args( 50, 500, false, false );
		$this->assertArrayHasKey( 'per_page', $no_offset );
		$this->assertArrayNotHasKey( 'page', $no_offset, 'page needs an offset to map to' );
	}

	public function test_every_listing_tool_accepts_limit_and_offset_or_their_aliases(): void {
		foreach ( array( 'wp_list_posts', 'wp_list_pages' ) as $name ) {
			$props = self::core_tool( $name )['input_schema']['properties'];
			foreach ( array( 'limit', 'offset', 'per_page', 'page' ) as $key ) {
				$this->assertArrayHasKey( $key, $props, $name . ' ' . $key );
			}
		}
		foreach ( array( 'wp_list_comments', 'wp_list_users' ) as $name ) {
			$props = self::read_tool( $name )['input_schema']['properties'];
			foreach ( array( 'limit', 'offset', 'per_page', 'page' ) as $key ) {
				$this->assertArrayHasKey( $key, $props, $name . ' ' . $key );
			}
			$this->assertSame( 100, $props['limit']['maximum'] );
		}
		$revisions = self::read_tool( 'wp_list_revisions' )['input_schema']['properties'];
		$this->assertSame( 50, $revisions['limit']['maximum'], 'revisions: limit aliases per_page (1-50)' );

		$network = self::catalog_entry( 'network_sites' )['input_schema']['properties'];
		foreach ( array( 'limit', 'offset', 'per_page', 'page' ) as $key ) {
			$this->assertArrayHasKey( $key, $network, 'network_sites ' . $key );
		}
		// Listed only while WooCommerce is active; read the entry directly.
		$entry = new \ReflectionMethod( \AI_Site_Connector_Extension_Tools::class, 'woocommerce_products_entry' );
		if ( PHP_VERSION_ID < 80100 ) {
			$entry->setAccessible( true );
		}
		$products = $entry->invoke( null )['input_schema']['properties'];
		foreach ( array( 'limit', 'offset', 'per_page', 'page' ) as $key ) {
			$this->assertArrayHasKey( $key, $products, 'woocommerce_products ' . $key );
		}
		$this->assertSame( \AI_Site_Connector_Paging::LIMIT_ALIAS, $products['per_page']['description'], 'the REST hook maps it onto limit' );
	}

	public function test_list_query_takes_limit_as_per_page(): void {
		$this->assertSame( 25, \AI_Site_Connector_MCP_Server::list_query( array( 'limit' => 25 ) )['per_page'] );
		$this->assertSame( 30, \AI_Site_Connector_MCP_Server::list_query( array( 'limit' => 25, 'per_page' => 30 ) )['per_page'], 'per_page wins' );
	}

	/**
	 * R23API-02: offset wins over page. Core uses paged whenever offset is
	 * empty (so offset=0 with page=3 returned page 3) and refuses a page
	 * past the last one with 400 even when the offset is valid.
	 */
	public function test_list_query_offset_wins_over_page_r23api02(): void {
		$zero = \AI_Site_Connector_MCP_Server::list_query( array( 'offset' => 0, 'page' => 3 ) );
		$this->assertSame( 0, $zero['offset'] );
		$this->assertSame( 1, $zero['page'], 'offset=0 must not let core page to 3' );
		$far = \AI_Site_Connector_MCP_Server::list_query( array( 'offset' => 5, 'page' => 99 ) );
		$this->assertSame( 5, $far['offset'] );
		$this->assertSame( 1, $far['page'], 'a page past the last one would make core refuse a valid offset' );
		$this->assertSame( 3, \AI_Site_Connector_MCP_Server::list_query( array( 'page' => 3 ) )['page'], 'page alone still pages' );
	}

	/**
	 * R25API-01: offset mode steps by the rows core read (per_page), not by
	 * the items it returned. Core drops rows the user cannot read (another
	 * author's draft for a contributor) but X-WP-Total still counts them.
	 */
	public function test_list_offset_paging_steps_by_rows_read_r25api01(): void {
		$query = \AI_Site_Connector_MCP_Server::list_query( array( 'status' => 'draft', 'limit' => 10, 'offset' => 20 ) );

		// Rows 20-29 were all other authors' drafts: no items came back.
		$empty = \AI_Site_Connector_MCP_Server::list_pagination( $query, 40, 4 );
		$this->assertSame( 30, $empty['next_offset'], 'an empty page must not send the client back to offset 20' );
		$this->assertTrue( $empty['has_more'] );
		$this->assertSame( 20, $empty['offset'] );
		$this->assertArrayNotHasKey( 'page', $empty, 'offset mode reports no page' );

		// Last page by rows, whatever was dropped from it.
		$last = \AI_Site_Connector_MCP_Server::list_pagination( $query, 30, 3 );
		$this->assertFalse( $last['has_more'], 'has_more must turn false once every row was read' );
		$this->assertNull( $last['next_offset'] );

		// Page mode is unchanged.
		$paged = \AI_Site_Connector_MCP_Server::list_pagination( \AI_Site_Connector_MCP_Server::list_query( array( 'per_page' => 10, 'page' => 2 ) ), 30, 3 );
		$this->assertSame( 10, $paged['offset'] );
		$this->assertSame( 20, $paged['next_offset'] );
		$this->assertSame( 3, $paged['next_page'] );
		$this->assertTrue( $paged['has_more'] );
	}

	public function test_read_tools_page_by_offset_too(): void {
		$page = \AI_Site_Connector_MCP_Read_Tools::paged( array( array( 'id' => 1 ), array( 'id' => 2 ) ), 10, 2, 1, 5 );
		$this->assertSame(
			array( 'limit' => 2, 'offset' => 5, 'total' => 10, 'has_more' => true, 'next_offset' => 7, 'total_pages' => 5, 'per_page' => 2 ),
			$page->pagination,
			'offset mode: no page fields'
		);
		$last = \AI_Site_Connector_MCP_Read_Tools::paged( array( array( 'id' => 1 ) ), 10, 2, 1, 9 );
		$this->assertFalse( $last->pagination['has_more'] );
		$this->assertNull( $last->pagination['next_offset'] );
	}

	public function test_product_offset_selects_its_page(): void {
		$args = array( 'limit' => 20, 'offset' => 40, 'page' => 1 );
		$this->assertSame( 3, \AI_Site_Connector_Extension_Tools::product_offset_to_page( $args, true )['page'] );
		$this->assertSame( 1, \AI_Site_Connector_Extension_Tools::product_offset_to_page( $args, false )['page'], 'page wins / no offset sent' );
		$bad = \AI_Site_Connector_Extension_Tools::product_offset_to_page( array( 'limit' => 20, 'offset' => 30 ), true );
		$this->assertInstanceOf( \WP_Error::class, $bad );
		$this->assertSame( 'asc_invalid_param', $bad->get_error_code() );
	}

	// --- R53API-01: page has a maximum, so (page - 1) * limit never overflows

	/**
	 * R53API-01: page=500000000000000001 at 20 per page made
	 * (page - 1) * limit a float that wrapped to a negative offset
	 * (a negative LIMIT in WP_User_Query). normalize() refuses it.
	 */
	public function test_normalize_refuses_a_page_whose_offset_overflows_r53api01(): void {
		$p   = '\AI_Site_Connector_Paging';
		$max = $p::max_page( 20 );
		$this->assertSame( intdiv( PHP_INT_MAX, 20 ), $max );
		$ok = $p::normalize( array( 'per_page' => 20, 'page' => $max ), 20, 100, 'per_page' );
		$this->assertSame( ( $max - 1 ) * 20, $ok['offset'] );
		$this->assertIsInt( $ok['offset'] );
		try {
			$p::normalize( array( 'per_page' => 20, 'page' => '500000000000000001' ), 20, 100, 'per_page' );
			$this->fail( 'an overflowing page must be refused' );
		} catch ( \AI_Site_Connector_MCP_Tool_Error $e ) {
			$this->assertSame( 400, $e->payload['status'] );
			$this->assertSame( 'rest_invalid_param', $e->payload['code'] );
		}
	}

	/**
	 * R53API-01: WordPress sanitizes a 20-digit page to PHP_INT_MAX; at
	 * limit 1000 the offset wrapped to -2000. The REST hook refuses it.
	 */
	public function test_rest_hook_refuses_a_page_whose_offset_overflows_r53api01(): void {
		$args    = \AI_Site_Connector_REST_Controller::paging_args( 1000, 1000 );
		$request = self::request( '/ai-site-connector/v1/export/media-manifest', array( 'per_page' => 1000, 'page' => PHP_INT_MAX ), array( 'limit' => 1000, 'offset' => 0 ) );
		$out     = \AI_Site_Connector_Paging::apply_aliases( null, array( 'args' => $args ), $request );
		$this->assertInstanceOf( \WP_Error::class, $out );
		$this->assertSame( 'rest_invalid_param', $out->get_error_code() );
		$this->assertSame( 400, $out->get_error_data()['status'] );
		$this->assertSame( 0, $request->get_param( 'offset' ), 'no wrapped offset is set' );

		$last    = \AI_Site_Connector_Paging::max_page( 1000 );
		$request = self::request( '/ai-site-connector/v1/export/media-manifest', array( 'per_page' => 1000, 'page' => $last ), array( 'limit' => 1000, 'offset' => 0 ) );
		$this->assertNull( \AI_Site_Connector_Paging::apply_aliases( null, array( 'args' => $args ), $request ) );
		$this->assertSame( ( $last - 1 ) * 1000, $request->get_param( 'offset' ) );
	}

	/**
	 * R53API-01: the page alias, wp_list_posts page and wp_list_users page
	 * declare a maximum at which page * the largest limit is still an
	 * integer, and the MCP validator refuses anything past it.
	 */
	public function test_page_schemas_declare_a_maximum_r53api01(): void {
		$alias = \AI_Site_Connector_REST_Controller::paging_args( 100, 1000 );
		$this->assertSame( intdiv( PHP_INT_MAX, 1000 ), $alias['page']['maximum'] );
		$tools = array(
			'wp_list_posts' => self::core_tool( 'wp_list_posts' ),
			'wp_list_pages' => self::core_tool( 'wp_list_pages' ),
			'wp_list_users' => self::read_tool( 'wp_list_users' ),
		);
		foreach ( $tools as $name => $def ) {
			$page = $def['input_schema']['properties']['page'];
			$this->assertSame( 1, $page['minimum'], $name );
			$this->assertSame( intdiv( PHP_INT_MAX, 100 ), $page['maximum'], $name );
			$this->assertIsInt( $page['maximum'] * 100, $name . ': page * per_page stays an integer' );
			$errors = \AI_Site_Connector_MCP_Server::validate_arguments( $def['input_schema'], array( 'page' => '500000000000000001' ) );
			$this->assertNotEmpty( $errors, $name . ' accepts an overflowing page' );
			$this->assertSame( array(), \AI_Site_Connector_MCP_Server::validate_arguments( $def['input_schema'], array( 'page' => 2 ) ), $name );
		}
	}

	/**
	 * R55QA-01 / R55API-01: the native page argument of the legacy GET
	 * /posts and /pages routes and of the WooCommerce product list is
	 * capped too, at the page where page * the largest page size is still
	 * an integer, so REST refuses a 20-digit page before WP_Query sees it.
	 */
	public function test_native_page_args_declare_a_maximum_r55qa01(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/rest/class-rest-read.php';
		$legacy = new \ReflectionMethod( \AI_Site_Connector_REST_Read::class, 'legacy_list_args' );
		if ( PHP_VERSION_ID < 80100 ) {
			$legacy->setAccessible( true );
		}
		$max = \AI_Site_Connector_REST_Controller::LEGACY_LIST_MAX;
		foreach ( array( 'post' => 50, 'page' => 200 ) as $type => $size ) {
			$page = $legacy->invoke( null, $type, $size )['page'];
			$this->assertSame( 1, $page['minimum'], $type );
			$this->assertSame( intdiv( PHP_INT_MAX, $max ), $page['maximum'], '/' . $type . 's page has a maximum' );
			$this->assertIsInt( $page['maximum'] * $max, $type . ': page * per_page stays an integer' );
		}
		// Same args as the REST route and the MCP inputSchema.
		$args = new \ReflectionMethod( \AI_Site_Connector_Extension_Tools::class, 'product_args' );
		if ( PHP_VERSION_ID < 80100 ) {
			$args->setAccessible( true );
		}
		$product = array(
			'type'       => 'object',
			'properties' => $args->invoke( null ),
		);
		$page    = $product['properties']['page'];
		$this->assertSame( intdiv( PHP_INT_MAX, \AI_Site_Connector_Integrations::PRODUCT_MAX_LIMIT ), $page['maximum'] );
		$this->assertNotEmpty( \AI_Site_Connector_MCP_Server::validate_arguments( $product, array( 'page' => '500000000000000001' ) ), 'an overflowing product page is refused' );
		$this->assertSame( array(), \AI_Site_Connector_MCP_Server::validate_arguments( $product, array( 'page' => 2 ) ) );
	}

	/**
	 * R55QA-01 / R55API-01: at per_page 3, page=PHP_INT_MAX made WP_Query's
	 * LIMIT a float (a database error); at an even per_page it wrapped to
	 * earlier rows. legacy_list() refuses the page before querying.
	 */
	public function test_legacy_list_refuses_a_page_whose_offset_overflows_r55qa01(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/rest/class-rest-read.php';
		WP_Mock::userFunction( 'get_post_type_object' )->andReturn(
			(object) array(
				'public' => true,
				'cap'    => (object) array(
					'edit_posts'        => 'edit_posts',
					'edit_others_posts' => 'edit_others_posts',
				),
			)
		);
		WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
		$list = new \ReflectionMethod( \AI_Site_Connector_REST_Read::class, 'legacy_list' );
		if ( PHP_VERSION_ID < 80100 ) {
			$list->setAccessible( true );
		}
		foreach ( array( 3, 100 ) as $per_page ) {
			$request = self::request( '/ai-site-connector/v1/posts', array( 'per_page' => $per_page, 'page' => PHP_INT_MAX ) );
			$out     = $list->invoke(
				null,
				$request,
				'post',
				array( 'publish' ),
				array( 'ID' => 'DESC' ),
				static function () {
					return array();
				}
			);
			$this->assertInstanceOf( \WP_Error::class, $out, 'per_page ' . $per_page );
			$this->assertSame( 'rest_invalid_param', $out->get_error_code() );
			$this->assertSame( 400, $out->get_error_data()['status'] );
		}
	}

	/**
	 * R55API-01: an offset whose page would overflow is refused rather than
	 * turned into a float page.
	 */
	public function test_product_offset_past_the_last_page_is_refused_r55api01(): void {
		$out = \AI_Site_Connector_Extension_Tools::product_offset_to_page( array( 'limit' => 1, 'offset' => PHP_INT_MAX ), true );
		$this->assertInstanceOf( \WP_Error::class, $out );
		$this->assertSame( 400, $out->get_error_data()['status'] );
		$last = ( \AI_Site_Connector_Paging::max_page( 20 ) - 1 ) * 20;
		$this->assertSame( \AI_Site_Connector_Paging::max_page( 20 ), \AI_Site_Connector_Extension_Tools::product_offset_to_page( array( 'limit' => 20, 'offset' => $last ), true )['page'] );
	}

	// --- R5API-15: core-proxy schemas declare what the code enforces -------

	public function test_core_proxy_per_page_declares_the_clamp(): void {
		foreach ( array( 'wp_list_posts', 'wp_list_pages' ) as $name ) {
			$def      = self::core_tool( $name );
			$per_page = $def['input_schema']['properties']['per_page'];
			$this->assertSame( 1, $per_page['minimum'], $name );
			$this->assertSame( 100, $per_page['maximum'], $name );
			$errors = \AI_Site_Connector_MCP_Server::validate_arguments( $def['input_schema'], array( 'per_page' => 500 ) );
			$this->assertSame( array( 'per_page must be <= 100' ), $errors, 'per_page=500 is refused, not silently cut to 100' );
			$this->assertNotEmpty( \AI_Site_Connector_MCP_Server::validate_arguments( $def['input_schema'], array( 'per_page' => 0 ) ) );
			$this->assertNotEmpty( \AI_Site_Connector_MCP_Server::validate_arguments( $def['input_schema'], array( 'limit' => 101 ) ) );
			$this->assertSame( array(), \AI_Site_Connector_MCP_Server::validate_arguments( $def['input_schema'], array( 'per_page' => 100 ) ) );
		}
	}

	public function test_status_enums_follow_registered_statuses(): void {
		WP_Mock::userFunction(
			'get_post_stati',
			array(
				'return' => function ( $args = array() ) {
					$all = array(
						'publish'  => 'publish',
						'draft'    => 'draft',
						'trash'    => 'trash',
						'inherit'  => 'inherit',
						'in-review' => 'in-review',
					);
					if ( isset( $args['internal'] ) && false === $args['internal'] ) {
						unset( $all['trash'], $all['inherit'] );
					}
					return $all;
				},
			)
		);
		$list = self::core_tool( 'wp_list_posts' )['input_schema'];
		$this->assertSame( array( 'publish', 'draft', 'trash', 'inherit', 'in-review', 'any' ), $list['properties']['status']['enum'] );
		$this->assertSame( array(), \AI_Site_Connector_MCP_Server::validate_arguments( $list, array( 'status' => 'in-review' ) ), 'custom statuses stay valid' );
		$this->assertNotEmpty( \AI_Site_Connector_MCP_Server::validate_arguments( $list, array( 'status' => 'publsh' ) ) );

		$update = self::core_tool( 'wp_update_post' )['input_schema'];
		$this->assertSame( array( 'publish', 'draft', 'in-review' ), $update['properties']['status']['enum'], 'updates take non-internal statuses only, as core' );
		$this->assertNotEmpty( \AI_Site_Connector_MCP_Server::validate_arguments( $update, array( 'id' => 1, 'status' => 'inherit' ) ) );
	}
	/**
	 * R19API-04: core matches routes case-insensitively, so the mixed-case
	 * path it dispatches gets the aliases and the pagination block too.
	 */
	public function test_mixed_case_route_gets_aliases_and_block_r19api04(): void {
		$args    = \AI_Site_Connector_REST_Controller::paging_args( 100, 500 );
		$request = self::request( '/AI-Site-Connector/v1/media/audit', array( 'per_page' => 5, 'page' => 2 ), array( 'limit' => 100, 'offset' => 0 ) );
		\AI_Site_Connector_Paging::apply_aliases( null, array( 'args' => $args ), $request );
		$this->assertSame( 5, $request->get_param( 'limit' ), 'per_page -> limit on a mixed-case route' );
		$this->assertSame( 5, $request->get_param( 'offset' ), 'page 2 of 5 -> offset 5' );

		$response = new \WP_REST_Response(
			array(
				'items'       => array( 1 ),
				'total'       => 9,
				'next_offset' => 6,
			)
		);
		$request  = self::request( '/AI-SITE-CONNECTOR/V1/media/audit', array( 'limit' => 1, 'offset' => 5 ) );
		$out      = \AI_Site_Connector_Paging::add_block( $response, array( 'args' => $args ), $request );
		$this->assertArrayHasKey( 'pagination', $out->get_data() );

		$request = self::request( '/WP/v2/posts', array( 'per_page' => 25 ), array( 'limit' => 100 ) );
		\AI_Site_Connector_Paging::apply_aliases( null, array( 'args' => $args ), $request );
		$this->assertSame( 100, $request->get_param( 'limit' ), 'other namespaces stay alone' );
	}

	/**
	 * R19API-04: a successful call on the mixed-case path stamps
	 * last_successful_request; a JSON-RPC error on a mixed-case /mcp path
	 * does not.
	 */
	public function test_mixed_case_route_stamps_last_request_r19api04(): void {
		$stamped = array();
		WP_Mock::userFunction( 'is_user_logged_in', array( 'return' => true ) );
		WP_Mock::userFunction( 'get_option', array( 'return' => '' ) );
		WP_Mock::userFunction(
			'update_option',
			array(
				'return' => static function ( $key ) use ( &$stamped ) {
					$stamped[] = $key;
					return true;
				},
			)
		);
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'TEST_FAKE_UUID' ) );
		$ok = new \WP_REST_Response( array( 'ok' => true ) );
		\AI_Site_Connector_REST_Controller::maybe_stamp_last_request( $ok, array(), new Paging_Fake_Request( 'GET', '/AI-Site-Connector/v1/site-info' ) );
		$this->assertSame( array( \AI_Site_Connector_REST_Controller::LAST_REQUEST_OPTION ), $stamped, 'mixed-case success is stamped' );

		$stamped = array();
		$rpc     = new \WP_REST_Response( array( 'error' => array( 'code' => -32601 ) ) );
		\AI_Site_Connector_REST_Controller::maybe_stamp_last_request( $rpc, array(), new Paging_Fake_Request( 'POST', '/AI-Site-Connector/v1/MCP' ) );
		$this->assertSame( array(), $stamped, 'JSON-RPC error on mixed-case /mcp is not a success' );

		\AI_Site_Connector_REST_Controller::maybe_stamp_last_request( $ok, array(), new Paging_Fake_Request( 'GET', '/wp/v2/posts' ) );
		$this->assertSame( array(), $stamped, 'other namespaces are not stamped' );
	}

	/**
	 * R20UX-01: a signed-in request without an Application Password (the
	 * admin's API Explorer Try it via admin-ajax, a cookie REST call from
	 * wp-admin, WP-CLI --user) never stamps the AI's last request, so
	 * onboarding step 5 stays open until an AI client really connects.
	 */
	public function test_admin_dispatch_without_app_password_is_not_stamped_r20ux01(): void {
		$stamped = array();
		WP_Mock::userFunction( 'is_user_logged_in', array( 'return' => true ) );
		WP_Mock::userFunction( 'get_option', array( 'return' => '' ) );
		WP_Mock::userFunction( 'rest_get_authenticated_app_password', array( 'return' => null ) );
		WP_Mock::userFunction(
			'update_option',
			array(
				'return' => static function ( $key ) use ( &$stamped ) {
					$stamped[] = $key;
					return true;
				},
			)
		);
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		$ok = new \WP_REST_Response( array( 'ok' => true ) );
		\AI_Site_Connector_REST_Controller::maybe_stamp_last_request( $ok, array(), new Paging_Fake_Request( 'GET', '/ai-site-connector/v1/health' ) );
		$this->assertSame( array(), $stamped, 'admin dispatch without an Application Password is not an AI connection' );

		// WordPress 5.6: only core's status global records the sign-in.
		$GLOBALS['wp_rest_application_password_status'] = new \WP_Error( 'incorrect_password', 'TEST_FAKE' );
		\AI_Site_Connector_REST_Controller::maybe_stamp_last_request( $ok, array(), new Paging_Fake_Request( 'GET', '/ai-site-connector/v1/health' ) );
		$this->assertSame( array(), $stamped, 'a failed Application Password sign-in is not stamped' );
		$GLOBALS['wp_rest_application_password_status'] = new \WP_User();
		try {
			\AI_Site_Connector_REST_Controller::maybe_stamp_last_request( $ok, array(), new Paging_Fake_Request( 'GET', '/ai-site-connector/v1/health' ) );
		} finally {
			unset( $GLOBALS['wp_rest_application_password_status'] );
		}
		$this->assertSame( array( \AI_Site_Connector_REST_Controller::LAST_REQUEST_OPTION ), $stamped, 'a WordPress 5.6 Application Password sign-in is stamped' );

		$stamped = array();
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'TEST_FAKE_UUID' ) );
		\AI_Site_Connector_REST_Controller::maybe_stamp_last_request( $ok, array(), new Paging_Fake_Request( 'GET', '/ai-site-connector/v1/health' ) );
		$this->assertSame( array( \AI_Site_Connector_REST_Controller::LAST_REQUEST_OPTION ), $stamped, 'Application Password request is stamped' );
	}
	/**
	 * Review of PR #405 (R20UX-01): an AI client that signs in with an OAuth
	 * Bearer token (auth_methods advertises oauth2_bearer when an issuer is
	 * configured; an OAuth server plugin authenticates it through
	 * determine_current_user) has no Application Password, yet it is an AI
	 * tool connecting. Its successful MCP call must still stamp the last
	 * request, or onboarding step 5 never completes on OAuth sites.
	 */
	public function test_oauth_bearer_ai_request_is_stamped_review405(): void {
		$stamped = array();
		WP_Mock::userFunction( 'is_user_logged_in', array( 'return' => true ) );
		WP_Mock::userFunction( 'get_option', array( 'return' => '' ) );
		WP_Mock::userFunction( 'rest_get_authenticated_app_password', array( 'return' => null ) );
		WP_Mock::userFunction(
			'update_option',
			array(
				'return' => static function ( $key ) use ( &$stamped ) {
					$stamped[] = $key;
					return true;
				},
			)
		);
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		unset( $GLOBALS['wp_rest_application_password_status'] );
		$request = new Paging_Fake_Request( 'POST', '/ai-site-connector/v1/mcp' );
		$request->set_header( 'Authorization', 'Bearer TEST_FAKE_KEY' );
		$ok = new \WP_REST_Response( array( 'jsonrpc' => '2.0', 'id' => 1, 'result' => array( 'tools' => array() ) ) );
		\AI_Site_Connector_REST_Controller::maybe_stamp_last_request( $ok, array(), $request );
		$this->assertSame( array( \AI_Site_Connector_REST_Controller::LAST_REQUEST_OPTION ), $stamped, 'an OAuth Bearer AI client request was not stamped' );
	}

	/**
	 * R57API-04: a JSON-RPC batch reply is a list of responses. It stamps
	 * the last request only when at least one of them succeeded.
	 *
	 * @dataProvider batch_replies_r57api04
	 *
	 * @param array $replies  Batch reply body.
	 * @param bool  $expected Whether it is stamped.
	 */
	public function test_mcp_batch_stamps_only_with_a_success_r57api04( array $replies, bool $expected ): void {
		$stamped = array();
		WP_Mock::userFunction( 'is_user_logged_in', array( 'return' => true ) );
		WP_Mock::userFunction( 'get_option', array( 'return' => '' ) );
		WP_Mock::userFunction(
			'update_option',
			array(
				'return' => static function ( $key ) use ( &$stamped ) {
					$stamped[] = $key;
					return true;
				},
			)
		);
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'TEST_FAKE_UUID' ) );
		$response = new \WP_REST_Response( $replies );
		$out      = \AI_Site_Connector_REST_Controller::maybe_stamp_last_request( $response, array(), new Paging_Fake_Request( 'POST', '/ai-site-connector/v1/mcp' ) );
		$this->assertSame( $response, $out, 'response is returned unchanged' );
		$this->assertSame( $expected ? array( \AI_Site_Connector_REST_Controller::LAST_REQUEST_OPTION ) : array(), $stamped );
	}

	/**
	 * @return array<string, array{0: array, 1: bool}>
	 */
	public static function batch_replies_r57api04(): array {
		$error  = array( 'jsonrpc' => '2.0', 'id' => 1, 'error' => array( 'code' => -32601, 'message' => 'Method not found' ) );
		$failed = array( 'jsonrpc' => '2.0', 'id' => 2, 'result' => array( 'content' => array(), 'isError' => true ) );
		$tool   = array( 'jsonrpc' => '2.0', 'id' => 3, 'result' => array( 'content' => array(), 'isError' => false ) );
		$ping   = array( 'jsonrpc' => '2.0', 'id' => 4, 'result' => new \stdClass() );
		return array(
			'one error'                 => array( array( $error ), false ),
			'one failed tool'           => array( array( $failed ), false ),
			'errors and failed tools'   => array( array( $error, $failed, $error ), false ),
			'failures then a tool'      => array( array( $error, $failed, $tool ), true ),
			'a ping then failures'      => array( array( $ping, $error, $failed ), true ),
			'every message successful'  => array( array( $tool, $ping ), true ),
		);
	}
}
