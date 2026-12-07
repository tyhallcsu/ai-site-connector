<?php
/**
 * Repo-sync downloads never write private manifests into public uploads.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class ExportDownloadTest extends TestCase {
	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-export.php';
		// These calls were required by the old publicly served disk export.
		WP_Mock::userFunction( 'wp_upload_dir', array( 'times' => 0 ) );
		WP_Mock::userFunction( 'wp_mkdir_p', array( 'times' => 0 ) );
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_download_prepares_private_json_without_apache_or_uploads(): void {
		$data = array( 'title' => 'Synthetic private draft', 'author_id' => 42 );
		WP_Mock::userFunction( 'wp_json_encode', array( 'return' => json_encode( $data ) ) );
		foreach ( array( 'recent-changes', 'site-manifest', 'media-manifest' ) as $kind ) {
			$result = \AI_Site_Connector_Export::prepare_download( $kind, $data );
			$this->assertSame( $data, json_decode( $result['body'], true ) );
			$this->assertSame( strlen( $result['body'] ), $result['bytes'] );
			$this->assertMatchesRegularExpression( '/^' . $kind . '-[0-9]{8}-[0-9]{6}\.json$/', $result['filename'] );
			$this->assertArrayNotHasKey( 'url', $result );
			$this->assertArrayNotHasKey( 'path', $result );
		}
	}

	public function test_download_propagates_service_and_encoding_errors(): void {
		$error = new \WP_Error( 'asc_invalid_param', 'Synthetic error' );
		$this->assertSame( $error, \AI_Site_Connector_Export::prepare_download( 'media-manifest', $error ) );
		WP_Mock::userFunction( 'wp_json_encode', array( 'return' => false ) );
		$this->assertSame( 'rest_export_failed', \AI_Site_Connector_Export::prepare_download( 'site-manifest', array() )->get_error_code() );
		$this->assertSame( 'rest_invalid_param', \AI_Site_Connector_Export::prepare_download( "site-manifest\r\nX-Fake: injected", array() )->get_error_code() );
	}
}
