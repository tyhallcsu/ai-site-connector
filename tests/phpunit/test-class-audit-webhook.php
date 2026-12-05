<?php
/**
 * Unit tests for AI_Site_Connector_Audit_Webhook delivery.
 *
 * Network is never touched: wp_remote_post is replaced by a WP_Mock user
 * function that records its arguments and returns a canned response. The
 * webhook URL is a public IP literal so the URL guard resolves it without DNS.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AuditWebhookTest extends TestCase {

	const URL = 'https://93.184.216.34/hook';

	/** @var array Options returned by the get_option mock. */
	private $options = array();

	/** @var array Each wp_remote_post call: array( url, args ). */
	private $posts = array();

	/** @var int Status code the fake receiver answers with. */
	private $status = 200;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-url-guard.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-audit-webhook.php';

		\AI_Site_Connector_Audit_Log::$recorded = array();
		\AI_Site_Connector_Audit_Log::$rows     = array( 7 => $this->row( 7 ) );

		$this->options = array(
			'ai_site_connector_webhook_url'    => self::URL,
			'ai_site_connector_webhook_format' => 'generic',
			'ai_site_connector_webhook_secret' => 'TEST_FAKE_SECRET',
		);
		$this->posts   = array();
		$this->status  = 200;

		$self = $this;
		WP_Mock::userFunction(
			'get_option',
			array(
				'return' => function ( $name, $fallback = false ) use ( $self ) {
					return $self->option( $name, $fallback );
				},
			)
		);
		WP_Mock::userFunction(
			'wp_remote_post',
			array(
				'return' => function ( $url, $args ) use ( $self ) {
					return $self->fake_post( $url, $args );
				},
			)
		);
		WP_Mock::userFunction(
			'wp_remote_retrieve_response_code',
			array(
				'return' => function ( $response ) {
					return $response['response']['code'];
				},
			)
		);
		WP_Mock::userFunction( 'get_bloginfo', array( 'return' => 'Example Site' ) );
		WP_Mock::userFunction(
			'wp_specialchars_decode',
			array(
				'return' => function ( $s ) {
					return $s;
				},
			)
		);
		WP_Mock::userFunction(
			'wp_json_encode',
			array(
				'return' => function ( $data ) {
					return json_encode( $data );
				},
			)
		);
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function option( $name, $fallback ) {
		return array_key_exists( $name, $this->options ) ? $this->options[ $name ] : $fallback;
	}

	public function fake_post( $url, $args ) {
		$this->posts[] = array( $url, $args );
		return array( 'response' => array( 'code' => $this->status ) );
	}

	private function row( $id ) {
		return (object) array(
			'id'            => $id,
			'created_at'    => '2026-01-01 00:00:00',
			'action'        => 'update_failed',
			'tool'          => 'updater',
			'status'        => 'failure',
			'actor_user_id' => 1,
			'message'       => 'Synthetic test row.',
			'summary'       => '',
		);
	}

	private function failure_codes() {
		$codes = array();
		foreach ( \AI_Site_Connector_Audit_Log::$recorded as $rec ) {
			if ( 'webhook_delivery_failed' === $rec[0] ) {
				$codes[] = $rec[1]['meta']['code'];
			}
		}
		return $codes;
	}

	public function test_delivery_never_follows_redirects(): void {
		\AI_Site_Connector_Audit_Webhook::deliver( 7 );
		$this->assertCount( 1, $this->posts );
		$this->assertSame( self::URL, $this->posts[0][0] );
		$this->assertArrayHasKey( 'redirection', $this->posts[0][1] );
		$this->assertSame( 0, $this->posts[0][1]['redirection'] );
	}

	public function test_redirect_response_is_logged_as_failure(): void {
		$this->status = 302;
		\AI_Site_Connector_Audit_Webhook::deliver( 7 );
		$this->assertSame( array( 'http_302' ), $this->failure_codes() );
	}

	public function test_2xx_is_success_without_audit_row(): void {
		$this->status = 204;
		\AI_Site_Connector_Audit_Webhook::deliver( 7 );
		$this->assertSame( array(), $this->failure_codes() );
	}

	public function test_signature_is_hmac_sha256_of_exact_body(): void {
		\AI_Site_Connector_Audit_Webhook::deliver( 7 );
		$args = $this->posts[0][1];
		$this->assertSame( 'sha256=' . hash_hmac( 'sha256', $args['body'], 'TEST_FAKE_SECRET' ), $args['headers']['X-AISC-Signature'] );
	}

	public function test_internal_url_is_refused_before_any_request(): void {
		$this->options['ai_site_connector_webhook_url'] = 'http://169.254.169.254/latest/meta-data/';
		\AI_Site_Connector_Audit_Webhook::deliver( 7 );
		$this->assertSame( array(), $this->posts );
		$this->assertSame( array( 'url_guard_asc_url_internal' ), $this->failure_codes() );
	}
}
