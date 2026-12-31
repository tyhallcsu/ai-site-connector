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

	/**
	 * Hosts WordPress or cURL would rewrite before connecting.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function rewritten_hosts(): array {
		return array(
			'unicode label'         => array( "http://\u{fc}.example.com/a.png" ),
			'unicode dot'           => array( "http://cdn\u{3002}example.com/a.png" ),
			'percent-encoded label' => array( 'http://%61.example.com/a.png' ),
			'percent-encoded utf-8' => array( 'http://%C3%BC.example.com/a.png' ),
			'control character'     => array( "http://a\x01b.example.com/a.png" ),
			'backslash'             => array( 'http://a.example.com\\@b.example.com/a.png' ),
			'trailing dot'          => array( 'http://cdn.example.com./a.png' ),
			'short IPv4'            => array( 'http://127.1/a.png' ),
			'decimal IPv4'          => array( 'http://2130706433/a.png' ),
			'hex IPv4'              => array( 'http://0x7f.0.0.0x1/a.png' ),
			'octal IPv4'            => array( 'http://0177.0.0.1/a.png' ),
			'leading hyphen'        => array( 'http://-x.example.com/a.png' ),
		);
	}

	/**
	 * R58SEC-01: the pin is matched by name, so a host that reaches cURL under
	 * another spelling would be resolved again, unchecked.
	 *
	 * @dataProvider rewritten_hosts
	 * @param string $url URL to refuse.
	 */
	public function test_host_that_curl_would_see_differently_is_refused( string $url ): void {
		// Even when the raw spelling resolves to a public address.
		WP_Mock::onFilter( 'ai_site_connector_url_guard_pre_resolve' )
			->with( null, (string) parse_url( $url, PHP_URL_HOST ) ) // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
			->reply( array( '93.184.216.34' ) );
		$this->script( array( array( 200, array(), 'SECRET' ) ) );
		$res = \AI_Site_Connector_Url_Guard::request( 'GET', $url, array(), 'test' );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_url_invalid', $res->get_error_code() );
		$this->assertSame( 'host_not_canonical', $res->get_error_data()['reason'] );
		$this->assertSame( 400, $res->get_error_data()['status'] );
		$this->assertCount( 0, $this->calls );
	}

	public function test_redirect_to_unicode_host_is_refused_before_second_request(): void {
		$url = "http://\u{fc}.example.com/a.png";
		WP_Mock::onFilter( 'ai_site_connector_url_guard_pre_resolve' )
			->with( null, "\u{fc}.example.com" )
			->reply( array( '93.184.216.34' ) );
		$this->script(
			array(
				array( 302, array( 'location' => $url ), '' ),
				array( 200, array(), 'SECRET' ),
			)
		);
		$res = \AI_Site_Connector_Url_Guard::download( 'http://93.184.216.34/a.png', 'test', 1000 );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_url_invalid', $res->get_error_code() );
		$this->assertSame( 'host_not_canonical', $res->get_error_data()['reason'] );
		$this->assertCount( 1, $this->calls );
	}

	public function test_plain_ascii_hosts_are_still_pinned(): void {
		$hosts = array( 'xn--tda.example.com', 'CDN-1.Example.com', 'my_bucket.example.com', '1.2.3.example.com' );
		$this->script( array_fill( 0, count( $hosts ), array( 200, array(), '' ) ) );
		foreach ( $hosts as $i => $host ) {
			WP_Mock::onFilter( 'ai_site_connector_url_guard_pre_resolve' )
				->with( null, $host )
				->reply( array( '93.184.216.34' ) );
			$res = \AI_Site_Connector_Url_Guard::request( 'GET', 'https://' . $host . '/a.png', array(), 'test' );
			$this->assertIsArray( $res, $host );
			$this->assertSame( $host, $this->calls[ $i ]['pin']['host'] );
			$this->assertTrue( $this->calls[ $i ]['applied'], $host );
		}
	}

	public function test_bracketed_ipv6_literal_is_accepted(): void {
		$res = \AI_Site_Connector_Url_Guard::inspect( 'https://[2606:4700:4700::1111]/a.png' );
		$this->assertIsArray( $res );
		$this->assertSame( '2606:4700:4700::1111', $res['host'] );
	}

	public function test_operator_allowed_host_skips_the_spelling_check(): void {
		$url = "http://\u{fc}.intranet.example/hook";
		WP_Mock::onFilter( 'ai_site_connector_url_guard_allow_host' )
			->with( false, "\u{fc}.intranet.example", $url, '' )
			->reply( true );
		$this->assertTrue( \AI_Site_Connector_Url_Guard::check_outbound_safe( $url ) );
	}

	/**
	 * R58SEC-01: in a CURLOPT_RESOLVE entry a leading "-" means "remove this
	 * entry", so "-x.example.com:8080:IP" pins nothing and cURL resolves the
	 * name again. Such a host must be refused or really pinned.
	 */
	public function test_host_with_leading_hyphen_is_refused_or_really_pinned(): void {
		$host = '-x.asc-pin-test.invalid';
		$url  = 'http://' . $host . ':8080/a.png';
		WP_Mock::onFilter( 'ai_site_connector_url_guard_pre_resolve' )
			->with( null, $host )
			->reply( array( '93.184.216.34' ) );
		$this->script( array( array( 200, array(), '' ) ) );
		$res = \AI_Site_Connector_Url_Guard::request( 'GET', $url, array(), 'test' );
		if ( $res instanceof \WP_Error ) {
			$this->assertCount( 0, $this->calls );
			return;
		}
		// Same entry, loopback address: cURL may fail to connect, but it must
		// not go back to DNS for the name.
		$pin = $this->calls[0]['pin'];
		// phpcs:disable WordPress.WP.AlternativeFunctions
		$ch = curl_init( $url );
		curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
		curl_setopt( $ch, CURLOPT_TIMEOUT, 5 );
		curl_setopt( $ch, CURLOPT_PROXY, '' );
		curl_setopt( $ch, CURLOPT_RESOLVE, array( \AI_Site_Connector_Url_Guard::curl_resolve_entry( $pin['host'], $pin['port'], '127.0.0.1' ) ) );
		curl_exec( $ch );
		$this->assertNotSame( CURLE_COULDNT_RESOLVE_HOST, curl_errno( $ch ), 'cURL ignored the pin and looked the host up again' );
		// phpcs:enable
	}

	/**
	 * R58SEC-01: parse_url() reads ":8080x" as port 8080, but core's Requests
	 * library drops the bad port and connects to port 80, which the
	 * "host:8080:IP" pin does not cover.
	 */
	public function test_port_with_trailing_junk_is_refused_or_sent_as_the_pinned_port(): void {
		WP_Mock::onFilter( 'ai_site_connector_url_guard_pre_resolve' )
			->with( null, 'cdn.example.com' )
			->reply( array( '93.184.216.34' ) );
		$this->script( array( array( 200, array(), '' ) ) );
		$res = \AI_Site_Connector_Url_Guard::request( 'GET', 'http://cdn.example.com:8080x/a.png', array(), 'test' );
		if ( $res instanceof \WP_Error ) {
			$this->assertCount( 0, $this->calls );
			return;
		}
		$this->assertSame( 8080, $this->calls[0]['pin']['port'] );
		$this->assertMatchesRegularExpression( '#^http://cdn\.example\.com:8080/#', $this->calls[0]['url'], 'URL sent does not name the pinned port' );
	}

	/**
	 * Ports parse_url() and core's Requests library read differently.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function rewritten_ports(): array {
		return array(
			'trailing junk'               => array( 'http://cdn.example.com:8080x/a.png' ),
			'trailing junk, no path'      => array( 'https://cdn.example.com:8443x' ),
			'trailing junk, query'        => array( 'http://cdn.example.com:8080x?a=1' ),
			'trailing junk and user info' => array( 'http://user:pass@cdn.example.com:8080x/a.png' ),
			'percent-encoded digit'       => array( 'http://cdn.example.com:80%38/a.png' ),
			'decimal'                     => array( 'http://cdn.example.com:80.5/a.png' ),
			'plus sign'                   => array( 'http://cdn.example.com:+80/a.png' ),
			'zero'                        => array( 'http://cdn.example.com:0/a.png' ),
			'https default on http'       => array( 'http://cdn.example.com:443/a.png' ),
			'http default on https'       => array( 'HTTPS://cdn.example.com:080/a.png' ),
			'IPv4 literal'                => array( 'http://93.184.216.34:8080x/a.png' ),
			'IPv6 literal'                => array( 'http://[2606:4700:4700::1111]:8080x/a.png' ),
		);
	}

	/**
	 * R58SEC-01: whatever the port looks like, cURL must get the checked one.
	 *
	 * @dataProvider rewritten_ports
	 * @param string $url URL to refuse.
	 */
	public function test_port_that_curl_would_see_differently_is_refused( string $url ): void {
		WP_Mock::onFilter( 'ai_site_connector_url_guard_pre_resolve' )
			->with( null, 'cdn.example.com' )
			->reply( array( '93.184.216.34' ) );
		$this->script( array( array( 200, array(), 'SECRET' ) ) );
		$res = \AI_Site_Connector_Url_Guard::request( 'GET', $url, array(), 'test' );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_url_invalid', $res->get_error_code() );
		$this->assertCount( 0, $this->calls );
	}

	public function test_redirect_to_port_with_trailing_junk_is_refused_before_second_request(): void {
		WP_Mock::onFilter( 'ai_site_connector_url_guard_pre_resolve' )
			->with( null, 'cdn.example.com' )
			->reply( array( '93.184.216.34' ) );
		$this->script(
			array(
				array( 302, array( 'location' => '//cdn.example.com:8080x/a.png' ), '' ),
				array( 200, array(), 'SECRET' ),
			)
		);
		$res = \AI_Site_Connector_Url_Guard::download( 'http://93.184.216.34/a.png', 'test', 1000 );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'port_not_canonical', $res->get_error_data()['reason'] );
		$this->assertCount( 1, $this->calls );
	}

	/**
	 * R58SEC-01: Requests caches "host:443" from the https hop without its
	 * port, so the http hop would connect to port 80 instead of the pinned 443.
	 */
	public function test_redirect_from_https_443_to_http_443_is_refused(): void {
		WP_Mock::onFilter( 'ai_site_connector_url_guard_pre_resolve' )
			->with( null, 'cdn.example.com' )
			->reply( array( '93.184.216.34' ) );
		$this->script(
			array(
				array( 302, array( 'location' => 'http://cdn.example.com:443/b.png' ), '' ),
				array( 200, array(), 'SECRET' ),
			)
		);
		$res = \AI_Site_Connector_Url_Guard::download( 'https://cdn.example.com:443/a.png', 'test', 1000 );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'port_not_canonical', $res->get_error_data()['reason'] );
		$this->assertCount( 1, $this->calls );
	}

	/**
	 * URLs parse_url() reads as the host and port of an approved URL.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public static function lookalike_urls(): array {
		return array(
			'port with trailing junk' => array( 'http://cdn.example.com:8080/a', 'cdn.example.com', 'http://cdn.example.com:8080x/a' ),
			'control character'       => array( 'http://a_b.example.com/a', 'a_b.example.com', "http://a\x01b.example.com/a" ),
		);
	}

	/**
	 * R58SEC-01: a check made for a clean URL must not approve a URL that only
	 * looks the same to parse_url().
	 *
	 * @dataProvider lookalike_urls
	 * @param string $clean URL that was inspected.
	 * @param string $host  Its host.
	 * @param string $url   URL to refuse.
	 */
	public function test_reused_check_does_not_approve_a_lookalike_url( string $clean, string $host, string $url ): void {
		WP_Mock::onFilter( 'ai_site_connector_url_guard_pre_resolve' )
			->with( null, $host )
			->reply( array( '93.184.216.34' ) );
		$check = \AI_Site_Connector_Url_Guard::inspect( $clean, 'test' );
		$this->assertIsArray( $check );
		$this->script( array( array( 200, array(), 'SECRET' ) ) );
		$res = \AI_Site_Connector_Url_Guard::request_checked( 'POST', $url, $check, array(), 'test' );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_url_invalid', $res->get_error_code() );
		$this->assertCount( 0, $this->calls );
	}

	public function test_plain_ports_are_still_pinned(): void {
		$urls = array(
			'http://cdn.example.com:8080/a'         => 8080,
			'https://cdn.example.com:8443?a=b:9x'   => 8443,
			'http://cdn.example.com:/a'             => 80,
			'http://cdn.example.com:080/a'          => 80,
			'https://us@er:p:w@cdn.example.com:443' => 443,
			'https://cdn.example.com/a:8080x@b'     => 443,
		);
		WP_Mock::onFilter( 'ai_site_connector_url_guard_pre_resolve' )
			->with( null, 'cdn.example.com' )
			->reply( array( '93.184.216.34' ) );
		$this->script( array_fill( 0, count( $urls ), array( 200, array(), '' ) ) );
		foreach ( $urls as $url => $port ) {
			$res = \AI_Site_Connector_Url_Guard::request( 'GET', $url, array(), 'test' );
			$this->assertIsArray( $res, $url );
			$call = $this->calls[ count( $this->calls ) - 1 ];
			$this->assertSame( $port, $call['pin']['port'], $url );
			$this->assertTrue( $call['applied'], $url );
		}
	}
}
