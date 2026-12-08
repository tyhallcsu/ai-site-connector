<?php
/**
 * Unit tests for AI_Site_Connector_Url_Guard::request() / download().
 *
 * The HTTP layer is mocked: wp_remote_request() is replaced by a scripted
 * sequence of responses so redirect handling, IP pinning and the size cap
 * can be asserted without network access. Hosts are IP literals or
 * operator-allowed so no DNS lookup happens.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class UrlGuardFetchTest extends TestCase {

	/** @var array Requests seen by the mocked wp_remote_request(). */
	private $calls = array();

	/** @var string */
	private $tmp_dir;

	/**
	 * Whether the mocked transport fires http_api_curl like core's cURL
	 * transport does. False simulates a non-cURL transport.
	 *
	 * @var bool
	 */
	private $fires_curl_hook = true;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-url-guard.php';
		$this->calls           = array();
		$this->fires_curl_hook = true;
		$this->tmp_dir = dirname( __DIR__, 2 ) . '/.tmp/url-guard-fetch';
		if ( ! is_dir( $this->tmp_dir ) ) {
			mkdir( $this->tmp_dir, 0777, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		$dir = $this->tmp_dir;
		WP_Mock::userFunction(
			'wp_tempnam',
			array(
				'return' => function () use ( $dir ) {
					return tempnam( $dir, 'asc' );
				},
			)
		);
		WP_Mock::userFunction(
			'wp_remote_retrieve_response_code',
			array(
				'return' => function ( $r ) {
					return isset( $r['response']['code'] ) ? $r['response']['code'] : '';
				},
			)
		);
		WP_Mock::userFunction(
			'wp_remote_retrieve_header',
			array(
				'return' => function ( $r, $h ) {
					return isset( $r['headers'][ $h ] ) ? $r['headers'][ $h ] : '';
				},
			)
		);
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
		foreach ( glob( $this->tmp_dir . '/asc*' ) as $f ) {
			unlink( $f ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
	}

	/**
	 * Script the responses wp_remote_request() returns, in order.
	 *
	 * @param array $responses Each: array( code, headers, body ).
	 */
	private function script( array $responses ): void {
		$calls = &$this->calls;
		$fires = &$this->fires_curl_hook;
		WP_Mock::userFunction(
			'wp_remote_request',
			array(
				'return' => function ( $url, $args ) use ( &$calls, &$responses, &$fires ) {
					$applied = false;
					if ( $fires && null !== \AI_Site_Connector_Url_Guard::current_pin() ) {
						// What core's cURL transport does right before curl_exec().
						\AI_Site_Connector_Url_Guard::pin_curl_handle( curl_init(), $args, $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init
						$applied = \AI_Site_Connector_Url_Guard::pin_applied();
					}
					$calls[] = array(
						'url'     => $url,
						'args'    => $args,
						'pin'     => \AI_Site_Connector_Url_Guard::current_pin(),
						'applied' => $applied,
					);
					$next = array_shift( $responses );
					if ( null === $next ) {
						throw new \RuntimeException( 'Unexpected extra request to ' . $url ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
					}
					if ( ! empty( $args['filename'] ) && isset( $next[2] ) ) {
						$body = $next[2];
						if ( ! empty( $args['limit_response_size'] ) ) {
							$body = substr( $body, 0, $args['limit_response_size'] );
						}
						file_put_contents( $args['filename'], $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions
					}
					return array(
						'response' => array( 'code' => $next[0] ),
						'headers'  => $next[1],
					);
				},
			)
		);
	}

	public function test_redirect_to_metadata_endpoint_is_rejected_before_second_request(): void {
		// SEC-02: public URL → 302 → cloud metadata. download_url() would
		// have followed it; the guarded download must stop at the hop.
		$this->script(
			array(
				array( 302, array( 'location' => 'http://169.254.169.254/latest/meta-data/iam/' ), '' ),
				array( 200, array(), 'SECRET' ),
			)
		);
		$res = \AI_Site_Connector_Url_Guard::download( 'http://93.184.216.34/image.png', 'test', 1000 );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_url_internal', $res->get_error_code() );
		$this->assertCount( 1, $this->calls, 'The redirect target must never be requested.' );
		$this->assertSame( 0, $this->calls[0]['args']['redirection'], 'HTTP library must not follow redirects itself.' );
	}

	public function test_redirect_to_mapped_ipv6_loopback_is_rejected(): void {
		$this->script(
			array(
				array( 301, array( 'location' => 'http://[::ffff:127.0.0.1]:8080/admin' ), '' ),
			)
		);
		$res = \AI_Site_Connector_Url_Guard::download( 'http://93.184.216.34/a.png', 'test', 1000 );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_url_internal', $res->get_error_code() );
		$this->assertCount( 1, $this->calls );
	}

	public function test_public_redirect_is_followed_and_relative_location_resolved(): void {
		$this->script(
			array(
				array( 302, array( 'location' => '/img/real.png' ), '' ),
				array( 200, array( 'content-length' => '5' ), 'PNGOK' ),
			)
		);
		$res = \AI_Site_Connector_Url_Guard::download( 'http://93.184.216.34/start/a.png', 'test', 1000 );
		$this->assertIsString( $res );
		$this->assertSame( 'PNGOK', file_get_contents( $res ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$this->assertCount( 2, $this->calls );
		$this->assertSame( 'http://93.184.216.34/img/real.png', $this->calls[1]['url'] );
	}

	public function test_too_many_redirects(): void {
		$loop = array();
		for ( $i = 0; $i <= \AI_Site_Connector_Url_Guard::MAX_REDIRECTS; $i++ ) {
			$loop[] = array( 302, array( 'location' => 'http://93.184.216.34/r' . $i ), '' );
		}
		$this->script( $loop );
		$res = \AI_Site_Connector_Url_Guard::download( 'http://93.184.216.34/start', 'test', 1000 );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_download_too_many_redirects', $res->get_error_code() );
	}

	public function test_body_over_size_cap_is_rejected_and_tmp_removed(): void {
		// SEC-22: streamed body larger than the cap.
		$this->script( array( array( 200, array(), str_repeat( 'x', 50 ) ) ) );
		$res = \AI_Site_Connector_Url_Guard::download( 'http://93.184.216.34/big.bin', 'test', 10 );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_download_too_large', $res->get_error_code() );
		$this->assertSame( 11, $this->calls[0]['args']['limit_response_size'] );
		$this->assertTrue( $this->calls[0]['args']['stream'] );
		$this->assertSame( array(), glob( $this->tmp_dir . '/asc*' ), 'Temp file must be deleted.' );
	}

	public function test_declared_content_length_over_cap_is_rejected(): void {
		$this->script( array( array( 200, array( 'content-length' => '999999' ), 'tiny' ) ) );
		$res = \AI_Site_Connector_Url_Guard::download( 'http://93.184.216.34/big.bin', 'test', 10 );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_download_too_large', $res->get_error_code() );
	}

	public function test_body_exactly_at_cap_is_accepted(): void {
		$this->script( array( array( 200, array(), str_repeat( 'x', 10 ) ) ) );
		$res = \AI_Site_Connector_Url_Guard::download( 'http://93.184.216.34/ok.bin', 'test', 10 );
		$this->assertIsString( $res );
	}

	public function test_non_2xx_is_an_error(): void {
		$this->script( array( array( 404, array(), 'nope' ) ) );
		$res = \AI_Site_Connector_Url_Guard::download( 'http://93.184.216.34/missing.png', 'test', 1000 );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_download_http_error', $res->get_error_code() );
	}

	public function test_request_pins_hostname_to_approved_ip_and_clears_pin(): void {
		// SEC-03: the IP the guard approved is the IP curl connects to.
		WP_Mock::onFilter( 'ai_site_connector_url_guard_pre_resolve' )
			->with( null, 'cdn.example.com' )
			->reply( array( '93.184.216.34' ) );
		$this->script( array( array( 200, array(), '' ) ) );
		\AI_Site_Connector_Url_Guard::request( 'GET', 'https://cdn.example.com/a.png', array(), 'test' );
		$this->assertSame(
			array(
				'host' => 'cdn.example.com',
				'port' => 443,
				'ip'   => '93.184.216.34',
			),
			$this->calls[0]['pin']
		);
		$this->assertNull( \AI_Site_Connector_Url_Guard::current_pin(), 'Pin must be cleared after the request.' );
	}

	public function test_redirect_to_hostname_resolving_internal_is_rejected(): void {
		WP_Mock::onFilter( 'ai_site_connector_url_guard_pre_resolve' )
			->with( null, 'rebind.example.com' )
			->reply( array( '10.0.0.7' ) );
		$this->script( array( array( 302, array( 'location' => 'http://rebind.example.com/secret' ), '' ) ) );
		$res = \AI_Site_Connector_Url_Guard::download( 'http://93.184.216.34/a.png', 'test', 1000 );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_url_internal', $res->get_error_code() );
		$this->assertCount( 1, $this->calls );
	}

	public function test_ip_literal_host_is_not_pinned(): void {
		$this->script( array( array( 200, array(), '' ) ) );
		\AI_Site_Connector_Url_Guard::request( 'GET', 'http://93.184.216.34/a.png', array(), 'test' );
		$this->assertNull( $this->calls[0]['pin'] );
	}

	public function test_curl_resolve_entry_format(): void {
		$this->assertSame( 'cdn.example.com:443:93.184.216.34', \AI_Site_Connector_Url_Guard::curl_resolve_entry( 'cdn.example.com', 443, '93.184.216.34' ) );
		$this->assertSame( 'cdn.example.com:80:[2606:4700:4700::1111]', \AI_Site_Connector_Url_Guard::curl_resolve_entry( 'cdn.example.com', 80, '2606:4700:4700::1111' ) );
	}

	public function test_request_rejects_internal_target_without_sending(): void {
		$this->script( array() );
		$res = \AI_Site_Connector_Url_Guard::request( 'POST', 'http://10.1.2.3/hook', array( 'redirection' => 5 ), 'test' );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_url_internal', $res->get_error_code() );
		$this->assertCount( 0, $this->calls );
	}

	public function test_request_forces_redirection_zero(): void {
		$this->script( array( array( 200, array(), '' ) ) );
		\AI_Site_Connector_Url_Guard::request( 'POST', 'http://93.184.216.34/hook', array( 'redirection' => 5 ), 'test' );
		$this->assertSame( 0, $this->calls[0]['args']['redirection'] );
		$this->assertSame( 'POST', $this->calls[0]['args']['method'] );
	}

	public function test_absolute_url_resolution(): void {
		$base = 'https://cdn.example.com:8443/a/b/c.png?x=1';
		$this->assertSame( 'http://other.example.org/x', \AI_Site_Connector_Url_Guard::absolute_url( 'http://other.example.org/x', $base ) );
		$this->assertSame( 'https://other.example.org/x', \AI_Site_Connector_Url_Guard::absolute_url( '//other.example.org/x', $base ) );
		$this->assertSame( 'https://cdn.example.com:8443/root.png', \AI_Site_Connector_Url_Guard::absolute_url( '/root.png', $base ) );
		$this->assertSame( 'https://cdn.example.com:8443/a/b/sib.png', \AI_Site_Connector_Url_Guard::absolute_url( 'sib.png', $base ) );
	}

	public function test_pin_is_applied_to_the_curl_handle(): void {
		WP_Mock::onFilter( 'ai_site_connector_url_guard_pre_resolve' )
			->with( null, 'cdn.example.com' )
			->reply( array( '93.184.216.34' ) );
		$this->script( array( array( 200, array(), '' ) ) );
		$res = \AI_Site_Connector_Url_Guard::request( 'GET', 'https://cdn.example.com/a.png', array(), 'test' );
		$this->assertIsArray( $res );
		$this->assertTrue( $this->calls[0]['applied'] );
		$this->assertFalse( \AI_Site_Connector_Url_Guard::pin_applied(), 'Pin state must be reset after the request.' );
	}

	public function test_response_is_discarded_when_the_transport_skips_the_curl_hook(): void {
		// SEC2-04: a non-cURL transport (fsockopen/streams) never fires
		// http_api_curl, so the connection was resolved again unpinned.
		$this->fires_curl_hook = false;
		WP_Mock::onFilter( 'ai_site_connector_url_guard_pre_resolve' )
			->with( null, 'cdn.example.com' )
			->reply( array( '93.184.216.34' ) );
		$this->script( array( array( 200, array(), 'SECRET' ) ) );
		$res = \AI_Site_Connector_Url_Guard::request( 'GET', 'https://cdn.example.com/a.png', array(), 'test' );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_url_pin_unavailable', $res->get_error_code() );
		$this->assertSame( 'pin_not_applied', $res->get_error_data()['reason'] );
		$this->assertNull( \AI_Site_Connector_Url_Guard::current_pin() );
	}

	public function test_download_removes_tmp_when_pin_not_applied(): void {
		$this->fires_curl_hook = false;
		WP_Mock::onFilter( 'ai_site_connector_url_guard_pre_resolve' )
			->with( null, 'cdn.example.com' )
			->reply( array( '93.184.216.34' ) );
		$this->script( array( array( 200, array(), 'BODY' ) ) );
		$res = \AI_Site_Connector_Url_Guard::download( 'https://cdn.example.com/a.png', 'test', 1000 );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( array(), glob( $this->tmp_dir . '/asc*' ), 'Temp file must be deleted.' );
	}

	public function test_hostname_fetch_is_refused_before_sending_when_pinning_is_unavailable(): void {
		// SEC2-04: no cURL or an HTTP proxy → fail closed, nothing is sent.
		WP_Mock::onFilter( 'ai_site_connector_url_guard_pre_resolve' )
			->with( null, 'cdn.example.com' )
			->reply( array( '93.184.216.34' ) );
		WP_Mock::onFilter( 'ai_site_connector_url_guard_pinning_unavailable' )
			->with( '', 'https://cdn.example.com/a.png' )
			->reply( 'proxy' );
		$this->script( array() );
		$res = \AI_Site_Connector_Url_Guard::request( 'GET', 'https://cdn.example.com/a.png', array(), 'test' );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_url_pin_unavailable', $res->get_error_code() );
		$this->assertSame( 'proxy', $res->get_error_data()['reason'] );
		$this->assertCount( 0, $this->calls );
	}

	public function test_ip_literal_fetch_needs_no_pin_even_without_curl(): void {
		$this->fires_curl_hook = false;
		$this->script( array( array( 200, array(), '' ) ) );
		$res = \AI_Site_Connector_Url_Guard::request( 'GET', 'http://93.184.216.34/a.png', array(), 'test' );
		$this->assertIsArray( $res );
	}

	public function test_pinning_available_with_curl_and_no_proxy(): void {
		$this->assertSame( '', \AI_Site_Connector_Url_Guard::pinning_unavailable_reason( 'https://cdn.example.com/a.png' ) );
	}
	public function test_request_checked_reinspects_when_approval_is_for_another_url(): void {
		$this->script( array() );
		$approved = \AI_Site_Connector_Url_Guard::inspect( 'https://93.184.216.34/hook' );
		$this->assertIsArray( $approved );
		$res = \AI_Site_Connector_Url_Guard::request_checked( 'POST', 'http://127.0.0.1/hook', $approved );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_url_internal', $res->get_error_code() );
		$this->assertSame( array(), $this->calls, 'no request with a stale approval' );
	}

	public function test_request_checked_passes_guard_errors_through(): void {
		$this->script( array() );
		$err = new \WP_Error( 'asc_url_internal', 'TEST_FAKE' );
		$this->assertSame( $err, \AI_Site_Connector_Url_Guard::request_checked( 'POST', 'https://93.184.216.34/hook', $err ) );
		$this->assertSame( array(), $this->calls );
	}
}
