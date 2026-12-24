<?php
/**
 * Unit tests for the /.well-known/ai-site-connector.json payload shape.
 *
 * The payload is the public contract documented in docs/DISCOVERY.md.
 * Renaming or removing a field requires a spec_version bump — these tests
 * pin the current shape so accidental drift fails CI.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class DiscoveryTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-discovery.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-mcp-server.php';

		WP_Mock::userFunction(
			'rest_url',
			array(
				'return' => function ( $path = '' ) {
					return 'https://example.com/wp-json/' . ltrim( (string) $path, '/' );
				},
			)
		);
		WP_Mock::userFunction(
			'trailingslashit',
			array(
				'return' => function ( $s ) {
					return rtrim( (string) $s, '/' ) . '/';
				},
			)
		);
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_payload_pins_top_level_keys(): void {
		$payload = \AI_Site_Connector_Discovery::build_payload();
		$expected = array(
			'spec_version',
			'plugin',
			'version',
			'homepage',
			'rest_namespace',
			'rest_base',
			'openapi_url',
			'tools_catalog_url',
			'mcp',
			'auth_methods',
			'status',
		);
		foreach ( $expected as $key ) {
			$this->assertArrayHasKey( $key, $payload, "Discovery payload is missing required key '{$key}'." );
		}
	}

	public function test_payload_identifies_the_plugin(): void {
		$payload = \AI_Site_Connector_Discovery::build_payload();
		$this->assertSame( '1', $payload['spec_version'] );
		$this->assertSame( 'ai-site-connector', $payload['plugin'] );
		$this->assertSame( AI_SITE_CONNECTOR_REST_NAMESPACE, $payload['rest_namespace'] );
	}

	public function test_payload_resolves_full_urls(): void {
		$payload = \AI_Site_Connector_Discovery::build_payload();
		$this->assertSame( 'https://example.com/wp-json/ai-site-connector/v1', $payload['rest_base'] );
		$this->assertSame( 'https://example.com/wp-json/ai-site-connector/v1/openapi.json', $payload['openapi_url'] );
		$this->assertSame( 'https://example.com/wp-json/ai-site-connector/v1/tools', $payload['tools_catalog_url'] );
		$this->assertIsArray( $payload['mcp'] );
		$this->assertSame( 'https://example.com/wp-json/ai-site-connector/v1/mcp', $payload['mcp']['http'] );
	}

	public function test_payload_advertises_basic_auth_application_password(): void {
		$payload = \AI_Site_Connector_Discovery::build_payload();
		$this->assertIsArray( $payload['auth_methods'] );
		$this->assertContains( 'basic_auth_application_password', $payload['auth_methods'] );
	}

	public function test_payload_json_encodes_cleanly(): void {
		$encoded = json_encode( \AI_Site_Connector_Discovery::build_payload(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		$this->assertIsString( $encoded );
		$decoded = json_decode( $encoded, true );
		$this->assertIsArray( $decoded );
		$this->assertSame( 'ai-site-connector', $decoded['plugin'] );
	}

	public function test_payload_advertises_mcp_protocol_and_capabilities_url(): void {
		$payload = \AI_Site_Connector_Discovery::build_payload();
		$this->assertSame( \AI_Site_Connector_MCP_Server::SUPPORTED_PROTOCOL_VERSIONS, $payload['mcp']['protocol_versions'] );
		$this->assertSame( \AI_Site_Connector_MCP_Server::SUPPORTED_PROTOCOL_VERSIONS[0], $payload['mcp']['protocol_version'] );
		$this->assertSame( 'https://example.com/wp-json/ai-site-connector/v1/me/capabilities', $payload['capabilities_url'] );
	}

	public function test_public_documents_send_no_conflicting_cache_headers(): void {
		$headers = \AI_Site_Connector_Discovery::public_json_headers();
		$this->assertSame( 'public, max-age=300', $headers['Cache-Control'] );
		$this->assertArrayNotHasKey( 'Expires', $headers );
		$this->assertArrayNotHasKey( 'Pragma', $headers );
		// nocache_headers() would add Expires/Pragma next to max-age; the HTTP
		// headers themselves are checked in tests/runtime-smoke.sh.
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-discovery.php' );
		$this->assertDoesNotMatchRegularExpression( '/^\s*nocache_headers\(\);/m', $source );
	}

	private function with_issuers( array $issuers ): void {
		WP_Mock::onFilter( 'ai_site_connector_oauth_authorization_servers' )->with( array() )->reply( $issuers );
	}

	public function test_without_oauth_only_basic_is_advertised(): void {
		$payload = \AI_Site_Connector_Discovery::build_payload();
		$this->assertSame( array( 'basic_auth_application_password' ), $payload['auth_methods'] );
		$this->assertNull( $payload['oauth_protected_resource'] );
		$this->assertNull( \AI_Site_Connector_Discovery::protected_resource_metadata() );
		$this->assertSame( 'Basic realm="example.com", charset="UTF-8"', \AI_Site_Connector_Discovery::www_authenticate_header() );
	}

	public function test_oauth_issuers_publish_rfc9728_metadata_and_bearer_challenge(): void {
		$this->with_issuers( array( 'https://auth.example.org', ' https://auth.example.org ', 'http://evil.example.org', 'https://x.example.org/?q=1', 42 ) );
		$meta = \AI_Site_Connector_Discovery::protected_resource_metadata();
		$this->assertSame( 'https://example.com/wp-json/ai-site-connector/v1/mcp', $meta['resource'] );
		$this->assertSame( array( 'https://auth.example.org' ), $meta['authorization_servers'], 'only valid, de-duplicated https issuers' );
		$this->assertSame( array( 'header' ), $meta['bearer_methods_supported'] );

		$url = 'https://example.com/.well-known/oauth-protected-resource/wp-json/ai-site-connector/v1/mcp';
		$this->assertSame( $url, \AI_Site_Connector_Discovery::protected_resource_metadata_url() );
		$this->assertSame( 'Bearer resource_metadata="' . $url . '", Basic realm="example.com", charset="UTF-8"', \AI_Site_Connector_Discovery::www_authenticate_header() );

		$payload = \AI_Site_Connector_Discovery::build_payload();
		$this->assertSame( array( 'basic_auth_application_password', 'oauth2_bearer' ), $payload['auth_methods'] );
		$this->assertSame( $url, $payload['oauth_protected_resource'] );
	}

	public function test_loopback_http_issuer_is_allowed_for_local_development(): void {
		$this->with_issuers( array( 'http://localhost:9000', 'http://127.0.0.1' ) );
		$this->assertSame( array( 'http://localhost:9000', 'http://127.0.0.1' ), \AI_Site_Connector_Discovery::oauth_authorization_servers() );
	}

	public function test_protected_resource_paths(): void {
		$this->assertTrue( \AI_Site_Connector_Discovery::is_protected_resource_path( '/.well-known/oauth-protected-resource' ) );
		$this->assertTrue( \AI_Site_Connector_Discovery::is_protected_resource_path( '/.well-known/oauth-protected-resource/wp-json/ai-site-connector/v1/mcp' ) );
		$this->assertFalse( \AI_Site_Connector_Discovery::is_protected_resource_path( '/.well-known/oauth-protected-resource/wp-json/wp/v2/posts' ) );
		$this->assertFalse( \AI_Site_Connector_Discovery::is_protected_resource_path( '/.well-known/ai-site-connector.json' ) );
	}
	/**
	 * R22API-01: on a subdirectory install the metadata URL puts the
	 * well-known segment right after the host (RFC 9728 section 3.1), and
	 * that path is recognised when it reaches WordPress.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_subdirectory_install_metadata_url_starts_at_the_host_r22api01(): void {
		WP_Mock::tearDown();
		WP_Mock::setUp();
		WP_Mock::userFunction(
			'rest_url',
			array(
				'return' => function ( $path = '' ) {
					return 'https://example.com:8443/blog/wp-json/' . ltrim( (string) $path, '/' );
				},
			)
		);
		WP_Mock::userFunction(
			'home_url',
			array(
				'return' => function ( $path = '' ) {
					return 'https://example.com:8443/blog' . $path;
				},
			)
		);
		$this->with_issuers( array( 'https://auth.example.org' ) );

		$url = 'https://example.com:8443/.well-known/oauth-protected-resource/blog/wp-json/ai-site-connector/v1/mcp';
		$this->assertSame( $url, \AI_Site_Connector_Discovery::protected_resource_metadata_url() );
		$this->assertStringContainsString( 'resource_metadata="' . $url . '"', \AI_Site_Connector_Discovery::www_authenticate_header() );
		$this->assertSame( 'https://example.com:8443/blog/wp-json/ai-site-connector/v1/mcp', \AI_Site_Connector_Discovery::protected_resource_metadata()['resource'] );
		$this->assertTrue( \AI_Site_Connector_Discovery::is_protected_resource_path( '/.well-known/oauth-protected-resource/blog/wp-json/ai-site-connector/v1/mcp' ) );

		// A site without the host-root rewrite can advertise the in-WordPress form.
		WP_Mock::onFilter( 'ai_site_connector_oauth_protected_resource_metadata_url' )->with( $url )->reply( 'https://example.com:8443/blog/.well-known/oauth-protected-resource' );
		$this->assertSame( 'https://example.com:8443/blog/.well-known/oauth-protected-resource', \AI_Site_Connector_Discovery::protected_resource_metadata_url() );
	}

	public function test_mcp_object_reports_enabled_by_default_r19api03(): void {
		$payload = \AI_Site_Connector_Discovery::build_payload();
		$this->assertTrue( $payload['mcp']['enabled'] );
		$this->assertFalse( \AI_Site_Connector_Discovery::mcp_disabled() );
	}

	/**
	 * R19API-03: with AI_SITE_CONNECTOR_MCP_DISABLE the /mcp route is not
	 * registered, so discovery must not advertise its URL.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_mcp_disable_constant_withdraws_the_mcp_url_r19api03(): void {
		define( 'AI_SITE_CONNECTOR_MCP_DISABLE', true );
		$payload = \AI_Site_Connector_Discovery::build_payload();
		$this->assertSame(
			array(
				'enabled'           => false,
				'http'              => null,
				'protocol_version'  => null,
				'protocol_versions' => array(),
			),
			$payload['mcp']
		);
		$this->assertSame( '1', $payload['spec_version'], 'same keys, so no spec_version bump' );
	}
}
