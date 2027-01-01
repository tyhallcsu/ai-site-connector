<?php
/**
 * Cloudflare purge request and result coverage (QA-18).
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * Constants and optional cache plugin functions cannot be undefined.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class CacheCloudflareTest extends TestCase {
	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-cache.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-permissions.php';
		WP_Mock::userFunction( 'wp_parse_args', array( 'return' => static function ( $args, $defaults ) { return array_merge( $defaults, $args ); } ) );
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private function purge() {
		return \AI_Site_Connector_Cache::purge( array( 'object' => false, 'rocket' => false, 'litespeed' => false, 'w3tc' => false, 'elementor' => false, 'cloudflare' => true, 'siteground' => false, 'super_cache' => false, 'breeze' => false, 'nginx_helper' => false, 'kinsta' => false, 'wp_engine' => false ) );
	}

	private function options( $token = ' TEST_FAKE_KEY ', $zone = ' TEST_FAKE_ZONE ' ): void {
		WP_Mock::userFunction( 'get_option', array( 'args' => array( 'ai_site_connector_cloudflare_api_token', '' ), 'return' => $token ) );
		WP_Mock::userFunction( 'get_option', array( 'args' => array( 'ai_site_connector_cloudflare_zone_id', '' ), 'return' => $zone ) );
	}

	public function test_request_uses_encoded_zone_bearer_json_and_timeout(): void {
		$this->options( ' TEST_FAKE_KEY ', ' TEST/FAKE ZONE ' );
		WP_Mock::userFunction(
			'wp_remote_post',
			array(
				'times' => 1,
				'args' => array(
					'https://api.cloudflare.com/client/v4/zones/TEST%2FFAKE%20ZONE/purge_cache',
					array( 'timeout' => 12, 'headers' => array( 'Authorization' => 'Bearer TEST_FAKE_KEY', 'Content-Type' => 'application/json' ), 'body' => '{"purge_everything":true}' ),
				),
				'return' => array( 'response' => array( 'code' => 200 ) ),
			)
		);
		WP_Mock::userFunction( 'wp_remote_retrieve_response_code', array( 'return' => 200 ) );
		$result = $this->purge();
		$this->assertSame( array( 'cloudflare' ), $result['purged'] );
		$this->assertSame( array(), $result['warnings'] );
	}

	public function test_constants_override_options(): void {
		define( 'AI_SITE_CONNECTOR_CLOUDFLARE_TOKEN', 'TEST_FAKE_CONSTANT_KEY' );
		define( 'AI_SITE_CONNECTOR_CLOUDFLARE_ZONE_ID', 'TEST_FAKE_CONSTANT_ZONE' );
		WP_Mock::userFunction( 'get_option', array( 'times' => 0 ) );
		WP_Mock::userFunction( 'wp_remote_post', array( 'times' => 1, 'return' => function ( $url, $args ) {
			$this->assertSame( 'https://api.cloudflare.com/client/v4/zones/TEST_FAKE_CONSTANT_ZONE/purge_cache', $url );
			$this->assertSame( 'Bearer TEST_FAKE_CONSTANT_KEY', $args['headers']['Authorization'] );
			return array();
		} ) );
		WP_Mock::userFunction( 'wp_remote_retrieve_response_code', array( 'return' => 204 ) );
		$this->assertSame( array( 'cloudflare' ), $this->purge()['purged'] );
	}

	/** @dataProvider missing_credentials */
	public function test_missing_credentials_skip_http( $token, $zone ): void {
		$this->options( $token, $zone );
		WP_Mock::userFunction( 'wp_remote_post', array( 'times' => 0 ) );
		$result = $this->purge();
		$this->assertSame( array(), $result['purged'] );
		$this->assertContains( 'cloudflare', $result['skipped'] );
		$this->assertSame( array(), $result['warnings'] );
	}

	public static function missing_credentials(): array {
		return array( array( '', 'TEST_FAKE_ZONE' ), array( 'TEST_FAKE_KEY', ' ' ) );
	}

	public function test_http_transport_failure_is_reported_as_skipped(): void {
		$this->options();
		WP_Mock::userFunction( 'wp_remote_post', array( 'times' => 1, 'return' => new \WP_Error( 'http_request_failed', 'Synthetic network failure.' ) ) );
		$result = $this->purge();
		$this->assertSame( array(), $result['purged'] );
		$this->assertContains( 'cloudflare', $result['skipped'] );
		$this->assertSame( array( 'Cloudflare purge HTTP error: Synthetic network failure.' ), $result['warnings'] );
		$this->assertSame( array( array( 'code' => 'cloudflare_http_error', 'args' => array( 'Synthetic network failure.' ) ) ), $result['warning_details'] );
	}

	public function test_api_rejection_is_reported_as_skipped(): void {
		$this->options();
		WP_Mock::userFunction( 'wp_remote_post', array( 'times' => 1, 'return' => array() ) );
		WP_Mock::userFunction( 'wp_remote_retrieve_response_code', array( 'return' => 403 ) );
		WP_Mock::userFunction( 'wp_remote_retrieve_body', array( 'return' => '{"errors":[{"code":10000,"message":"Synthetic rejection"}]}' ) );
		$result = $this->purge();
		$this->assertSame( array(), $result['purged'] );
		$this->assertContains( 'cloudflare', $result['skipped'] );
		$this->assertStringContainsString( 'HTTP 403', $result['warnings'][0] );
		$this->assertStringContainsString( 'Synthetic rejection', $result['warnings'][0] );
		$this->assertSame( 'cloudflare_rejected', $result['warning_details'][0]['code'] );
		$this->assertSame( array( 403, '[{"code":10000,"message":"Synthetic rejection"}]' ), $result['warning_details'][0]['args'] );
	}
}
