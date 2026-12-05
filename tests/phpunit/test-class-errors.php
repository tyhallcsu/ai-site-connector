<?php
/**
 * Stable error vocabulary without changing legacy wire codes.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;

class ErrorsTest extends TestCase {
	public function test_aliases_are_idempotent_and_documented(): void {
		$docs = file_get_contents( dirname( __DIR__, 2 ) . '/docs/ERROR_CODES.md' );
		foreach ( \AI_Site_Connector_Errors::ALIASES as $legacy => $canonical ) {
			$this->assertStringStartsWith( 'ai_site_connector_', $canonical );
			$this->assertSame( $canonical, \AI_Site_Connector_Errors::canonical_code( $legacy ) );
			$this->assertSame( $canonical, \AI_Site_Connector_Errors::canonical_code( $canonical ) );
			$this->assertStringContainsString( '| `' . $legacy . '` | `' . $canonical . '` |', $docs );
		}
		$this->assertSame( 'ai_site_connector_invalid_param', \AI_Site_Connector_Errors::canonical_code( 'asc_invalid_param' ) );
		$this->assertSame( 'ai_site_connector_invalid_param', \AI_Site_Connector_Errors::canonical_code( 'rest_invalid_param' ) );
		$this->assertSame( 'ai_site_connector_http_502', \AI_Site_Connector_Errors::canonical_code( 'http_502' ) );
		$this->assertSame( 'upstream_custom', \AI_Site_Connector_Errors::canonical_code( 'upstream_custom' ) );
	}

	public function test_annotation_preserves_wire_code_and_error_details(): void {
		$error = array( 'code' => 'asc_invalid_param', 'message' => 'Synthetic invalid parameter', 'data' => array( 'status' => 400, 'param' => 'limit' ) );
		$actual = \AI_Site_Connector_Errors::annotate_data( $error );
		$this->assertSame( 'ai_site_connector_invalid_param', $actual['data']['canonical_code'] );
		unset( $actual['data']['canonical_code'] );
		$this->assertSame( $error, $actual );
		$this->assertSame( array( 'code' => 'custom', 'data' => 'opaque' ), \AI_Site_Connector_Errors::annotate_data( array( 'code' => 'custom', 'data' => 'opaque' ) ) );
	}

	public function test_annotation_handles_multiple_errors_without_rewriting_them(): void {
		$error = array( 'code' => 'rest_invalid_param', 'additional_errors' => array( array( 'code' => 'https_required' ) ) );
		$actual = \AI_Site_Connector_Errors::annotate_data( $error );
		$this->assertSame( 'ai_site_connector_https_required', $actual['additional_errors'][0]['data']['canonical_code'] );
		$this->assertSame( 'https_required', $actual['additional_errors'][0]['code'] );
	}
}
