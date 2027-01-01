<?php
/**
 * Review proof for PR #231 (D1): wp_create_post must refuse status=future
 * with a date that is not in the future. wp_insert_post() silently turns
 * such a "scheduled" post into a published one, and create_post_body's own
 * error text promises "a date in the future".
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class Review231Test extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'rest-controller', 'mcp-server' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_future_status_with_past_date_is_refused(): void {
		// Same body as core's rest_parse_date() (without $force_utc).
		WP_Mock::userFunction( 'rest_parse_date' )->andReturnUsing(
			static function ( $date ) {
				$regex = '#^\d{4}-\d{2}-\d{2}[Tt ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}(?::\d{2})?)?$#';
				return preg_match( $regex, $date ) ? strtotime( $date ) : false;
			}
		);
		WP_Mock::userFunction( 'absint' )->andReturnUsing( static function ( $v ) { return abs( (int) $v ); } );
		WP_Mock::userFunction( 'is_object_in_taxonomy' )->andReturn( true );
		try {
			$body = \AI_Site_Connector_MCP_Server::create_post_body(
				array( 'title' => 'T', 'content' => 'C', 'status' => 'future', 'date' => '2001-01-01T09:00:00' ),
				'post'
			);
			$this->fail( 'status=future with a past date was accepted; core would publish immediately: ' . json_encode( $body ) );
		} catch ( \AI_Site_Connector_MCP_Tool_Error $e ) {
			$this->assertSame( 'asc_invalid_arguments', $e->payload['code'] );
		}
	}
}
