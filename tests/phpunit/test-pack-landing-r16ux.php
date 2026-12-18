<?php
/**
 * One-time connection-pack landing page: friendly expired page on a failed
 * browser POST (R16UX-02) and lang/dir on <html> (R16UX-08).
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * WP_REST_Request stub with the route's token param.
 */
class PackLandingRequest extends \WP_REST_Request {
	/**
	 * @var array<string,string>
	 */
	public $params = array();

	/**
	 * @param string $key Param name.
	 * @return mixed
	 */
	public function get_param( $key ) {
		return isset( $this->params[ $key ] ) ? $this->params[ $key ] : null;
	}
}

class PackLandingR16UxTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-secret-box.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-connection-pack-token.php';
		require_once dirname( __DIR__, 2 ) . '/includes/rest/class-rest-connection.php';
		WP_Mock::userFunction( 'wp_salt', array( 'return' => 'TEST_FAKE_SALT' ) );
		WP_Mock::passthruFunction( '__' );
		WP_Mock::passthruFunction( 'esc_html__' );
		WP_Mock::passthruFunction( 'esc_url' );
		WP_Mock::userFunction(
			'rest_url',
			array(
				'return' => function ( $p ) {
					return 'https://example.test/wp-json/' . $p;
				},
			)
		);
		WP_Mock::userFunction( 'get_language_attributes', array( 'return' => 'dir="rtl" lang="ar"' ) );
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private function post_request( $accept ) {
		$req                  = new PackLandingRequest( 'POST', '/ai-site-connector/v1/connection-pack/TESTFAKETOKEN' );
		$req->params['token'] = 'TESTFAKETOKEN';
		if ( null !== $accept ) {
			$req->set_header( 'Accept', $accept );
		}
		return $req;
	}

	private function sealed_row() {
		return array(
			'user_id'     => 5,
			'uuid'        => 'uuid-test',
			'pack_sealed' => \AI_Site_Connector_Secret_Box::seal( array( 'application_password' => 'TEST_FAKE_KEY' ), 'pack-token|TESTFAKETOKEN' ),
			'minted_at'   => time(),
		);
	}

	/**
	 * R16UX-08: <html> carries lang and dir.
	 */
	public function test_landing_html_sets_lang_and_dir_on_html(): void {
		foreach ( array( true, false ) as $pending ) {
			$html = \AI_Site_Connector_Connection_Pack_Token::landing_html( 'TESTFAKETOKEN', $pending );
			$this->assertStringStartsWith( '<!DOCTYPE html><html dir="rtl" lang="ar"><head>', $html );
		}
	}

	/**
	 * R16UX-02: a browser POST after the pack is gone gets the expired HTML
	 * page (410), not raw REST JSON, and never a Download form.
	 */
	public function test_failed_browser_post_returns_the_expired_landing_page(): void {
		WP_Mock::userFunction( 'get_site_transient', array( 'return' => false ) );
		WP_Mock::userFunction( 'delete_site_transient', array( 'times' => 0 ) );

		$res = \AI_Site_Connector_REST_Connection::route_consume_pack_token(
			$this->post_request( 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8' )
		);

		$this->assertInstanceOf( \WP_REST_Response::class, $res );
		$this->assertSame( 410, $res->get_status() );
		$headers = $res->get_headers();
		$this->assertSame( '1', $headers[ \AI_Site_Connector_Connection_Pack_Token::LANDING_HEADER ] );
		$this->assertStringStartsWith( 'text/html', $headers['Content-Type'] );
		$this->assertStringContainsString( 'no-store', $headers['Cache-Control'] );
		$data = $res->get_data();
		$this->assertSame( 'expired', $data['status'] );
		$this->assertSame( 'pack_token_invalid', $data['code'] );
		$this->assertStringContainsString( 'expired or already been used', $data['html'] );
		$this->assertStringNotContainsString( '<form', $data['html'] );
		$this->assertStringNotContainsString( 'TEST_FAKE_KEY', (string) json_encode( $data ) );

		// The REST server prints it as HTML.
		ob_start();
		$served = \AI_Site_Connector_REST_Connection::serve_pack_landing_html( false, $res );
		$out    = (string) ob_get_clean();
		$this->assertTrue( $served );
		$this->assertStringStartsWith( '<!DOCTYPE html>', $out );
	}

	/**
	 * Scripts that do not ask for HTML keep the JSON WP_Error.
	 */
	public function test_failed_api_post_keeps_the_json_error(): void {
		WP_Mock::userFunction( 'get_site_transient', array( 'return' => false ) );
		foreach ( array( null, 'application/json', '*/*', 'application/json,text/html;q=0', 'text/html-fake' ) as $accept ) {
			$res = \AI_Site_Connector_REST_Connection::route_consume_pack_token( $this->post_request( $accept ) );
			$this->assertInstanceOf( \WP_Error::class, $res );
			$this->assertSame( 'pack_token_invalid', $res->get_error_code() );
		}
	}

	/**
	 * A successful browser POST still downloads the pack once; the second
	 * click gets the expired page without the pack.
	 */
	public function test_browser_post_downloads_once_then_shows_expired_page(): void {
		$row = $this->sealed_row();
		WP_Mock::userFunction(
			'get_site_transient',
			array(
				'return' => function () use ( &$row ) {
					return $row;
				},
			)
		);
		WP_Mock::userFunction(
			'delete_site_transient',
			array(
				'return' => function () use ( &$row ) {
					$had = false !== $row;
					$row = false;
					return $had;
				},
			)
		);

		$first = \AI_Site_Connector_REST_Connection::route_consume_pack_token( $this->post_request( 'text/html' ) );
		$this->assertSame( 200, $first->get_status() );
		$this->assertSame( array( 'application_password' => 'TEST_FAKE_KEY' ), $first->get_data() );
		$this->assertArrayNotHasKey( \AI_Site_Connector_Connection_Pack_Token::LANDING_HEADER, $first->get_headers() );

		$second = \AI_Site_Connector_REST_Connection::route_consume_pack_token( $this->post_request( 'text/html' ) );
		$this->assertSame( 410, $second->get_status() );
		$this->assertStringNotContainsString( 'TEST_FAKE_KEY', (string) json_encode( $second->get_data() ) );
	}
}
