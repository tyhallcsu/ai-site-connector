<?php
/**
 * Unit tests for AI_Site_Connector_App_Password_Meta matcher helpers.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AppPasswordMetaTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-meta.php';
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_ip_matches_cidr_ipv4_match(): void {
		$this->assertTrue( \AI_Site_Connector_App_Password_Meta::ip_matches_cidr( '192.0.2.42', array( '192.0.2.0/24' ) ) );
	}

	public function test_ip_matches_cidr_ipv4_miss(): void {
		$this->assertFalse( \AI_Site_Connector_App_Password_Meta::ip_matches_cidr( '198.51.100.7', array( '192.0.2.0/24' ) ) );
	}

	public function test_ip_matches_cidr_ipv6_match(): void {
		$this->assertTrue( \AI_Site_Connector_App_Password_Meta::ip_matches_cidr( '2001:db8::abcd', array( '2001:db8::/32' ) ) );
	}

	public function test_ip_matches_cidr_bare_ip_match(): void {
		$this->assertTrue( \AI_Site_Connector_App_Password_Meta::ip_matches_cidr( '203.0.113.5', array( '203.0.113.5' ) ) );
	}

	/**
	 * SEC2-18: dual-stack servers report IPv4 clients as ::ffff:a.b.c.d.
	 */
	public function test_ip_matches_cidr_ipv4_mapped_remote_addr(): void {
		$meta = \AI_Site_Connector_App_Password_Meta::class;
		$this->assertTrue( $meta::ip_matches_cidr( '::ffff:192.0.2.42', array( '192.0.2.0/24' ) ) );
		$this->assertTrue( $meta::ip_matches_cidr( '::ffff:c000:22a', array( '192.0.2.42' ) ) );
		$this->assertFalse( $meta::ip_matches_cidr( '::ffff:198.51.100.7', array( '192.0.2.0/24' ) ) );
		$this->assertTrue( $meta::ip_matches_cidr( '192.0.2.42', array( '::ffff:192.0.2.0/120' ) ) );
		$this->assertTrue( $meta::ip_matches_cidr( '::ffff:192.0.2.42', array( '::ffff:192.0.2.0/120' ) ) );
		$this->assertFalse( $meta::ip_matches_cidr( '2001:db8::c000:22a', array( '192.0.2.0/24' ) ), 'only mapped addresses collapse' );
	}

	public function test_ip_matches_cidr_empty_list_returns_false(): void {
		$this->assertFalse( \AI_Site_Connector_App_Password_Meta::ip_matches_cidr( '192.0.2.1', array() ) );
	}

	public function test_route_matches_scopes_empty_allows(): void {
		$this->assertTrue( \AI_Site_Connector_App_Password_Meta::route_matches_scopes( 'GET', '/wp/v2/posts', array() ) );
	}

	public function test_route_matches_scopes_exact_match(): void {
		$scopes = array( array( 'method' => 'GET', 'route' => '/wp/v2/posts' ) );
		$this->assertTrue( \AI_Site_Connector_App_Password_Meta::route_matches_scopes( 'GET', '/wp/v2/posts', $scopes ) );
		$this->assertFalse( \AI_Site_Connector_App_Password_Meta::route_matches_scopes( 'POST', '/wp/v2/posts', $scopes ) );
	}

	public function test_route_matches_scopes_wildcard(): void {
		$scopes = array( array( 'method' => '*', 'route' => '/wp/v2/posts/*' ) );
		$this->assertTrue( \AI_Site_Connector_App_Password_Meta::route_matches_scopes( 'GET', '/wp/v2/posts/123', $scopes ) );
		$this->assertTrue( \AI_Site_Connector_App_Password_Meta::route_matches_scopes( 'DELETE', '/wp/v2/posts/123', $scopes ) );
		$this->assertFalse( \AI_Site_Connector_App_Password_Meta::route_matches_scopes( 'GET', '/wp/v2/pages', $scopes ) );
	}

	public function test_route_matches_scopes_wildcard_covers_collection_root(): void {
		$scopes = array( array( 'method' => 'POST', 'route' => '/wp/v2/posts/*' ) );
		$this->assertTrue( \AI_Site_Connector_App_Password_Meta::route_matches_scopes( 'POST', '/wp/v2/posts', $scopes ) );
	}

	public function test_route_matches_scopes_wildcard_respects_path_boundary(): void {
		$scopes = array(
			array( 'method' => '*', 'route' => '/wp/v2/post/*' ),
			array( 'method' => '*', 'route' => '/wp/v2/posts*' ),
		);
		$this->assertTrue( \AI_Site_Connector_App_Password_Meta::route_matches_scopes( 'GET', '/wp/v2/posts', $scopes ) );
		$this->assertTrue( \AI_Site_Connector_App_Password_Meta::route_matches_scopes( 'GET', '/wp/v2/posts/7', $scopes ) );
		$this->assertFalse( \AI_Site_Connector_App_Password_Meta::route_matches_scopes( 'GET', '/wp/v2/posts-evil', $scopes ) );
		$this->assertFalse( \AI_Site_Connector_App_Password_Meta::route_matches_scopes( 'GET', '/wp/v2/post-types', $scopes ) );
		$this->assertFalse( \AI_Site_Connector_App_Password_Meta::route_matches_scopes( 'GET', '/wp/v2/postsX/1', $scopes ) );
	}

	public function test_route_matches_scopes_bare_star_allows_everything(): void {
		$scopes = array( array( 'method' => 'GET', 'route' => '/*' ) );
		$this->assertTrue( \AI_Site_Connector_App_Password_Meta::route_matches_scopes( 'GET', '/wp/v2/users', $scopes ) );
	}

	public function test_is_valid_cidr_rejects_bad_masks_and_hostnames(): void {
		$this->assertTrue( \AI_Site_Connector_App_Password_Meta::is_valid_cidr( '192.0.2.0/24' ) );
		$this->assertTrue( \AI_Site_Connector_App_Password_Meta::is_valid_cidr( '192.0.2.1' ) );
		$this->assertTrue( \AI_Site_Connector_App_Password_Meta::is_valid_cidr( '2001:db8::/128' ) );
		$this->assertFalse( \AI_Site_Connector_App_Password_Meta::is_valid_cidr( '10.0.0.1/' ) );
		$this->assertFalse( \AI_Site_Connector_App_Password_Meta::is_valid_cidr( '10.0.0.0/99' ) );
		$this->assertFalse( \AI_Site_Connector_App_Password_Meta::is_valid_cidr( '10.0.0.0/33' ) );
		$this->assertFalse( \AI_Site_Connector_App_Password_Meta::is_valid_cidr( '2001:db8::/129' ) );
		$this->assertFalse( \AI_Site_Connector_App_Password_Meta::is_valid_cidr( 'office.example.com' ) );
		$this->assertFalse( \AI_Site_Connector_App_Password_Meta::is_valid_cidr( '10.0.0.0/-1' ) );
	}

	public function test_validate_cidrs_reports_invalid_lines(): void {
		$result = \AI_Site_Connector_App_Password_Meta::validate_cidrs( array( '192.0.2.0/24', ' ', '10.0.0.1/', 'office.example.com', '192.0.2.0/24' ) );
		$this->assertSame( array( '192.0.2.0/24' ), $result['valid'] );
		$this->assertSame( array( '10.0.0.1/', 'office.example.com' ), $result['invalid'] );
	}
}
