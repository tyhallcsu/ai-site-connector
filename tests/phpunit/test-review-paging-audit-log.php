<?php
/**
 * Review proof (PR #325, R5API-17): the audit-log listing route and its
 * wp_audit_log MCP tool must speak the shared paging vocabulary the
 * COOKBOOK promises for "every listing route": per_page / page aliases.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class Review_Audit_Fake_Request extends \WP_REST_Request {
	/** @var array */
	public $params = array();

	public function get_param( $key ) {
		return array_key_exists( $key, $this->params ) ? $this->params[ $key ] : null;
	}

	public function set_param( $key, $value ) {
		$this->params[ $key ] = $value;
	}

	public function get_query_params() {
		return $this->query;
	}

	public function get_body_params() {
		return array();
	}

	public function get_json_params() {
		return null;
	}
}

class ReviewPagingAuditLogTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'content-batch', 'block-edit', 'integrations', 'network', 'extension-tools', 'rest-controller' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private static function audit_route_args() {
		$found = null;
		WP_Mock::userFunction(
			'register_rest_route',
			array(
				'return' => function ( $ns, $route, $args = array() ) use ( &$found ) {
					if ( '/diagnostics/audit-log' === $route ) {
						$found = $args['args'];
					}
					return true;
				},
			)
		);
		\AI_Site_Connector_REST_Controller::register_routes();
		return $found;
	}

	public function test_audit_log_route_maps_per_page_and_page(): void {
		$args = self::audit_route_args();
		$this->assertIsArray( $args, 'audit-log route registered' );

		$request         = new Review_Audit_Fake_Request( 'GET', '/ai-site-connector/v1/diagnostics/audit-log' );
		$request->query  = array( 'per_page' => 5, 'page' => 2 );
		$request->params = array( 'per_page' => 5, 'page' => 2, 'limit' => 50, 'offset' => 0 );
		\AI_Site_Connector_Paging::apply_aliases( null, array( 'args' => $args ), $request );

		$this->assertSame( 5, $request->get_param( 'limit' ), 'per_page=5 is silently ignored: the route returns 50 rows' );
		$this->assertSame( 5, $request->get_param( 'offset' ), 'page=2 is silently ignored: the route returns page 1' );
	}

	public function test_wp_audit_log_tool_declares_the_aliases(): void {
		$entry = null;
		foreach ( \AI_Site_Connector_REST_Controller::tools_catalog() as $e ) {
			if ( 'audit_log_read' === $e['name'] ) {
				$entry = $e;
			}
		}
		$this->assertNotNull( $entry );
		$props = $entry['input_schema']['properties'];
		$this->assertArrayHasKey( 'per_page', $props );
		$this->assertArrayHasKey( 'page', $props );
	}
}
