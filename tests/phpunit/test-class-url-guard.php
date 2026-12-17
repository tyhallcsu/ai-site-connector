<?php
/**
 * Unit tests for AI_Site_Connector_Url_Guard::is_blocked_ip.
 *
 * Pure-function coverage of the SSRF blocklist — the IP categorization layer
 * underneath check_outbound_safe(). The DNS-resolving paths need a network
 * mock and are exercised at runtime-smoke level instead.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class UrlGuardTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-url-guard.php';
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_public_ipv4_addresses_are_allowed(): void {
		$this->assertFalse( \AI_Site_Connector_Url_Guard::is_blocked_ip( '8.8.8.8' ) );
		$this->assertFalse( \AI_Site_Connector_Url_Guard::is_blocked_ip( '1.1.1.1' ) );
		$this->assertFalse( \AI_Site_Connector_Url_Guard::is_blocked_ip( '93.184.216.34' ) );
	}

	public function test_public_ipv6_addresses_are_allowed(): void {
		$this->assertFalse( \AI_Site_Connector_Url_Guard::is_blocked_ip( '2001:4860:4860::8888' ) ); // Google DNS
		$this->assertFalse( \AI_Site_Connector_Url_Guard::is_blocked_ip( '2606:4700:4700::1111' ) ); // Cloudflare DNS
	}

	public function test_loopback_addresses_are_blocked(): void {
		$this->assertTrue( \AI_Site_Connector_Url_Guard::is_blocked_ip( '127.0.0.1' ) );
		$this->assertTrue( \AI_Site_Connector_Url_Guard::is_blocked_ip( '127.255.255.254' ) );
		$this->assertTrue( \AI_Site_Connector_Url_Guard::is_blocked_ip( '::1' ) );
	}

	public function test_rfc1918_private_addresses_are_blocked(): void {
		$this->assertTrue( \AI_Site_Connector_Url_Guard::is_blocked_ip( '10.0.0.1' ) );
		$this->assertTrue( \AI_Site_Connector_Url_Guard::is_blocked_ip( '10.255.255.255' ) );
		$this->assertTrue( \AI_Site_Connector_Url_Guard::is_blocked_ip( '172.16.0.1' ) );
		$this->assertTrue( \AI_Site_Connector_Url_Guard::is_blocked_ip( '172.31.255.255' ) );
		$this->assertTrue( \AI_Site_Connector_Url_Guard::is_blocked_ip( '192.168.1.1' ) );
	}

	public function test_link_local_and_metadata_addresses_are_blocked(): void {
		// 169.254.0.0/16 — link-local. 169.254.169.254 is the AWS/GCP metadata endpoint.
		$this->assertTrue( \AI_Site_Connector_Url_Guard::is_blocked_ip( '169.254.169.254' ) );
		$this->assertTrue( \AI_Site_Connector_Url_Guard::is_blocked_ip( '169.254.0.1' ) );
		// IPv6 fe80::/10 link-local.
		$this->assertTrue( \AI_Site_Connector_Url_Guard::is_blocked_ip( 'fe80::1' ) );
	}

	public function test_ipv6_unique_local_addresses_are_blocked(): void {
		// fc00::/7
		$this->assertTrue( \AI_Site_Connector_Url_Guard::is_blocked_ip( 'fc00::1' ) );
		$this->assertTrue( \AI_Site_Connector_Url_Guard::is_blocked_ip( 'fd12:3456:789a::1' ) );
	}

	public function test_ipv4_mapped_ipv6_addresses_are_blocked(): void {
		// SEC-23: PHP's filter flags only catch some of these, version-dependent.
		$this->assertTrue( \AI_Site_Connector_Url_Guard::is_blocked_ip( '::ffff:127.0.0.1' ) );
		$this->assertTrue( \AI_Site_Connector_Url_Guard::is_blocked_ip( '::ffff:169.254.169.254' ) );
		$this->assertTrue( \AI_Site_Connector_Url_Guard::is_blocked_ip( '::ffff:a9fe:a9fe' ) ); // Hex form of the metadata IP.
		$this->assertTrue( \AI_Site_Connector_Url_Guard::is_blocked_ip( '::ffff:10.0.0.1' ) );
		$this->assertTrue( \AI_Site_Connector_Url_Guard::is_blocked_ip( '::127.0.0.1' ) ); // IPv4-compatible.
		$this->assertTrue( \AI_Site_Connector_Url_Guard::is_blocked_ip( '64:ff9b::a9fe:a9fe' ) ); // NAT64 → 169.254.169.254.
		$this->assertTrue( \AI_Site_Connector_Url_Guard::is_blocked_ip( '::ffff:100.64.0.1' ) );
	}

	public function test_embedded_ipv4_extraction(): void {
		// Mapped public addresses may or may not be blocked depending on the
		// PHP build's reserved-range list; only the extraction is asserted.
		$this->assertSame( '169.254.169.254', \AI_Site_Connector_Url_Guard::embedded_ipv4( '::ffff:169.254.169.254' ) );
		$this->assertSame( '8.8.8.8', \AI_Site_Connector_Url_Guard::embedded_ipv4( '::ffff:808:808' ) );
		$this->assertNull( \AI_Site_Connector_Url_Guard::embedded_ipv4( '2001:4860:4860::8888' ) );
	}

	/**
	 * SEC2-14: 6to4, Teredo and local-use NAT64 addresses route to the IPv4
	 * they embed, so a private embedded IPv4 must be refused.
	 */
	public function test_transition_addresses_embedding_private_ipv4_are_blocked(): void {
		$guard = \AI_Site_Connector_Url_Guard::class;
		$this->assertTrue( $guard::is_blocked_ip( '2002:7f00:1::' ), '6to4 loopback' );
		$this->assertTrue( $guard::is_blocked_ip( '2002:a9fe:a9fe::1' ), '6to4 metadata' );
		$this->assertTrue( $guard::is_blocked_ip( '2002:c0a8:101::' ), '6to4 RFC1918' );
		$this->assertTrue( $guard::is_blocked_ip( '2001:0:4136:e378:8000:63bf:80ff:fffe' ), 'Teredo client 127.0.0.1' );
		$this->assertTrue( $guard::is_blocked_ip( '2001:0:a9fe:a9fe::1' ), 'Teredo server 169.254.169.254' );
		$this->assertTrue( $guard::is_blocked_ip( '64:ff9b:1::a9fe:a9fe' ), 'local-use NAT64 metadata' );
		$this->assertTrue( $guard::is_blocked_ip( '64:ff9b:1:7f00:0:100::' ), 'local-use NAT64, non-/96 layout' );
		$this->assertTrue( $guard::is_blocked_ip( '2001:db8::1' ), 'documentation range' );

		$this->assertFalse( $guard::is_blocked_ip( '2002:808:808::1' ), '6to4 public' );
		$this->assertFalse( $guard::is_blocked_ip( '2001:0:4136:e378:8000:63bf:f7f7:f7f7' ), 'Teredo public' );
		$this->assertFalse( $guard::is_blocked_ip( '64:ff9b:1::808:808' ), 'local-use NAT64 public' );

		$this->assertSame( array( '127.0.0.1' ), $guard::embedded_ipv4s( '2002:7f00:1::' ) );
		$this->assertSame( array( '65.54.227.120', '8.8.8.8' ), $guard::embedded_ipv4s( '2001:0:4136:e378:8000:63bf:f7f7:f7f7' ) );
		$this->assertSame( array(), $guard::embedded_ipv4s( '2001:4860:4860::8888' ) );
	}

	public function test_cgnat_and_unspecified_addresses_are_blocked(): void {
		$this->assertTrue( \AI_Site_Connector_Url_Guard::is_blocked_ip( '100.64.0.1' ) );
		$this->assertTrue( \AI_Site_Connector_Url_Guard::is_blocked_ip( '100.127.255.254' ) );
		$this->assertFalse( \AI_Site_Connector_Url_Guard::is_blocked_ip( '100.128.0.1' ) ); // Just past /10.
		$this->assertFalse( \AI_Site_Connector_Url_Guard::is_blocked_ip( '100.63.255.255' ) );
		$this->assertTrue( \AI_Site_Connector_Url_Guard::is_blocked_ip( '0.0.0.0' ) );
		$this->assertTrue( \AI_Site_Connector_Url_Guard::is_blocked_ip( '0.1.2.3' ) );
		$this->assertTrue( \AI_Site_Connector_Url_Guard::is_blocked_ip( '::' ) );
		$this->assertTrue( \AI_Site_Connector_Url_Guard::is_blocked_ip( '198.18.0.1' ) );
	}

	public function test_ip_in_cidr_handles_partial_bytes_and_family_mismatch(): void {
		$this->assertTrue( \AI_Site_Connector_Url_Guard::ip_in_cidr( '172.31.0.1', '172.16.0.0/12' ) );
		$this->assertFalse( \AI_Site_Connector_Url_Guard::ip_in_cidr( '172.32.0.1', '172.16.0.0/12' ) );
		$this->assertTrue( \AI_Site_Connector_Url_Guard::ip_in_cidr( 'fdff::1', 'fc00::/7' ) );
		$this->assertFalse( \AI_Site_Connector_Url_Guard::ip_in_cidr( '10.0.0.1', 'fc00::/7' ) );
	}

	public function test_check_outbound_safe_rejects_mapped_ipv6_literal(): void {
		$result = \AI_Site_Connector_Url_Guard::check_outbound_safe( 'http://[::ffff:169.254.169.254]/latest/meta-data/' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'asc_url_internal', $result->get_error_code() );
	}

	public function test_check_outbound_safe_rejects_cgnat_literal(): void {
		$result = \AI_Site_Connector_Url_Guard::check_outbound_safe( 'http://100.100.100.200/latest/meta-data/' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'asc_url_internal', $result->get_error_code() );
	}

	public function test_garbage_inputs_are_blocked_conservatively(): void {
		$this->assertTrue( \AI_Site_Connector_Url_Guard::is_blocked_ip( '' ) );
		$this->assertTrue( \AI_Site_Connector_Url_Guard::is_blocked_ip( 'not-an-ip' ) );
		$this->assertTrue( \AI_Site_Connector_Url_Guard::is_blocked_ip( '999.999.999.999' ) );
	}

	public function test_resolve_all_short_circuits_on_ip_literal(): void {
		$this->assertSame( array( '93.184.216.34' ), \AI_Site_Connector_Url_Guard::resolve_all( '93.184.216.34' ) );
		$this->assertSame( array( '2001:4860:4860::8888' ), \AI_Site_Connector_Url_Guard::resolve_all( '[2001:4860:4860::8888]' ) );
	}

	public function test_check_outbound_safe_rejects_bad_scheme(): void {
		// file:///etc/passwd has no host, so it fails the malformed check
		// first; use a hostful non-http scheme to reach the scheme gate.
		$result = \AI_Site_Connector_Url_Guard::check_outbound_safe( 'ftp://example.com/file' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'asc_url_bad_scheme', $result->get_error_code() );
	}

	public function test_check_outbound_safe_rejects_malformed_url(): void {
		$result = \AI_Site_Connector_Url_Guard::check_outbound_safe( 'not a url' );
		$this->assertInstanceOf( \WP_Error::class, $result );
	}

	public function test_check_outbound_safe_rejects_loopback_literal(): void {
		$result = \AI_Site_Connector_Url_Guard::check_outbound_safe( 'http://127.0.0.1:80/' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'asc_url_internal', $result->get_error_code() );
	}

	public function test_check_outbound_safe_rejects_metadata_endpoint(): void {
		$result = \AI_Site_Connector_Url_Guard::check_outbound_safe( 'http://169.254.169.254/latest/meta-data/' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'asc_url_internal', $result->get_error_code() );
	}

	public function test_check_outbound_safe_filter_can_allow_a_host(): void {
		// WP_Mock defines apply_filters itself, so userFunction() cannot
		// replace it; register the filter reply through WP_Mock instead.
		WP_Mock::onFilter( 'ai_site_connector_url_guard_allow_host' )
			->with( false, '10.0.0.5', 'http://10.0.0.5/internal', '' )
			->reply( true );
		$result = \AI_Site_Connector_Url_Guard::check_outbound_safe( 'http://10.0.0.5/internal' );
		$this->assertTrue( $result );
	}

	// --- R5SEC-11: port policy ------------------------------------------------

	public function test_default_web_ports_are_allowed(): void {
		$this->assertTrue( \AI_Site_Connector_Url_Guard::check_outbound_safe( 'http://93.184.216.34/file.jpg' ) );
		$this->assertTrue( \AI_Site_Connector_Url_Guard::check_outbound_safe( 'https://93.184.216.34/file.jpg' ) );
		$this->assertTrue( \AI_Site_Connector_Url_Guard::check_outbound_safe( 'http://93.184.216.34:8080/file.jpg' ) );
		$this->assertTrue( \AI_Site_Connector_Url_Guard::check_outbound_safe( 'https://93.184.216.34:8443/hook' ) );
		$this->assertSame( array( 80, 443, 8080, 8443 ), \AI_Site_Connector_Url_Guard::allowed_ports() );
	}

	public function test_non_web_ports_on_public_hosts_are_refused(): void {
		foreach ( array( 25, 6379, 9200, 22, 3306 ) as $port ) {
			$result = \AI_Site_Connector_Url_Guard::check_outbound_safe( 'http://93.184.216.34:' . $port . '/', 'webhook_delivery' );
			$this->assertInstanceOf( \WP_Error::class, $result, "port $port" );
			$this->assertSame( 'asc_url_port_not_allowed', $result->get_error_code() );
			$data = $result->get_error_data();
			$this->assertSame( 400, $data['status'] );
			$this->assertSame( $port, $data['port'] );
		}
	}

	public function test_inspect_refuses_non_web_port_before_resolving(): void {
		$result = \AI_Site_Connector_Url_Guard::inspect( 'https://93.184.216.34:6379/hook', 'media_sideload' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'asc_url_port_not_allowed', $result->get_error_code() );
	}

	public function test_allowed_ports_filter_can_add_a_port(): void {
		WP_Mock::onFilter( 'ai_site_connector_allowed_ports' )
			->with( array( 80, 443, 8080, 8443 ), '93.184.216.34', 'webhook_delivery' )
			->reply( array( 80, 443, '9443', 'junk', 70000 ) );
		$this->assertTrue( \AI_Site_Connector_Url_Guard::check_outbound_safe( 'https://93.184.216.34:9443/hook', 'webhook_delivery' ) );
		$this->assertSame( array( 80, 443, 9443 ), \AI_Site_Connector_Url_Guard::allowed_ports( '93.184.216.34', 'webhook_delivery' ) );
	}

	public function test_allowed_ports_filter_can_remove_a_port(): void {
		WP_Mock::onFilter( 'ai_site_connector_allowed_ports' )
			->with( array( 80, 443, 8080, 8443 ), '93.184.216.34', '' )
			->reply( array( 443 ) );
		$result = \AI_Site_Connector_Url_Guard::check_outbound_safe( 'http://93.184.216.34/' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'asc_url_port_not_allowed', $result->get_error_code() );
	}

	public function test_operator_allowed_host_skips_the_port_policy(): void {
		WP_Mock::onFilter( 'ai_site_connector_url_guard_allow_host' )
			->with( false, '10.0.0.5', 'http://10.0.0.5:9000/internal', '' )
			->reply( true );
		$this->assertTrue( \AI_Site_Connector_Url_Guard::check_outbound_safe( 'http://10.0.0.5:9000/internal' ) );
	}
}
