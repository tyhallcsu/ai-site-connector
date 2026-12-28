<?php
/**
 * Credentialed loopback TLS regression coverage (SEC-14).
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class DiagnosticsAuthTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once __DIR__ . '/fixtures/wp-user-stub.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-diagnostics.php';
		WP_Mock::userFunction( 'rest_url', array( 'return' => 'https://example.com/wp-json/wp/v2/users/me' ) );
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_auth_probe_verifies_tls_and_does_not_retry_certificate_errors(): void {
		WP_Mock::userFunction(
			'wp_remote_get',
			array(
				'times'  => 1,
				'return' => function ( $url, $args ) {
					$this->assertSame( 'https://example.com/wp-json/wp/v2/users/me', $url );
					$this->assertTrue( $args['sslverify'] );
					$this->assertSame( 'Basic ' . base64_encode( 'test_user:TEST_FAKE_KEY' ), $args['headers']['Authorization'] );
					return new \WP_Error( 'http_request_failed', 'Certificate verification failed.' );
				},
			)
		);
		$result = \AI_Site_Connector_Diagnostics::auth_probe( 'test_user', 'TEST_FAKE_KEY' );
		$this->assertSame( 'fail', $result['status'] );
		$this->assertSame( 'http_request_failed', $result['code'] );
		$this->assertStringNotContainsString( 'TEST_FAKE_KEY', $result['hint'] );
	}

	public function test_auth_probe_does_not_follow_redirects_with_credentials(): void {
		$response = array(
			'response' => array( 'code' => 301 ),
			'headers'  => array( 'location' => 'https://other-host.example.net/wp-json/wp/v2/users/me' ),
		);
		WP_Mock::userFunction(
			'wp_remote_get',
			array(
				'times'  => 1,
				'return' => function ( $url, $args ) use ( $response ) {
					$this->assertArrayHasKey( 'redirection', $args );
					$this->assertSame( 0, $args['redirection'] );
					return $response;
				},
			)
		);
		WP_Mock::userFunction( 'wp_remote_retrieve_response_code', array( 'return' => 301 ) );
		WP_Mock::userFunction(
			'wp_remote_retrieve_header',
			array(
				'args'   => array( $response, 'location' ),
				'return' => 'https://other-host.example.net/wp-json/wp/v2/users/me',
			)
		);
		WP_Mock::userFunction(
			'wp_parse_url',
			array(
				'return' => function ( $url, $component = -1 ) {
					return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
				},
			)
		);
		$result = \AI_Site_Connector_Diagnostics::auth_probe( 'test_user', 'TEST_FAKE_KEY' );
		$this->assertSame( 'fail', $result['status'] );
		$this->assertSame( 301, $result['code'] );
		$this->assertStringContainsString( 'other-host.example.net', $result['hint'] );
		$this->assertStringNotContainsString( 'TEST_FAKE_KEY', $result['hint'] );
	}

	/**
	 * R25QA-02: the 401 hint ends its sentence after the hosting-guide URL,
	 * so the next sentence of the Connection message does not run into it.
	 */
	public function test_401_hint_ends_with_a_full_stop_after_the_guide_url(): void {
		$response = array(
			'response' => array( 'code' => 401 ),
			'body'     => '{"code":"rest_not_logged_in"}',
		);
		WP_Mock::userFunction( 'wp_remote_get', array( 'times' => 1, 'return' => $response ) );
		WP_Mock::userFunction( 'wp_remote_retrieve_response_code', array( 'return' => 401 ) );
		WP_Mock::userFunction( 'wp_remote_retrieve_body', array( 'return' => $response['body'] ) );

		$result = \AI_Site_Connector_Diagnostics::auth_probe( 'test_user', 'TEST_FAKE_KEY' );
		$this->assertSame( 'fail', $result['status'] );
		$this->assertSame( 401, $result['code'] );
		$this->assertStringEndsWith( 'docs/HOSTING_LIMITS.md#host-specific-authentication-playbooks.', $result['hint'] );
		$this->assertStringContainsString( \AI_Site_Connector_Admin_Docs::docs_base(), $result['hint'] );
		$this->assertStringNotContainsString( 'TEST_FAKE_KEY', $result['hint'] );

		$message = \AI_Site_Connector_Admin_Connection::live_signin_message( 'test_user', $result + array( 'revocation' => 'revoked' ) );
		$this->assertStringStartsWith( 'Live sign-in check failed for test_user (401). The most common cause', $message );
		$this->assertStringContainsString( '#host-specific-authentication-playbooks. The temporary password was revoked.', $message );
	}

	public function test_live_signin_message_pass_and_skipped(): void {
		$this->assertStringStartsWith(
			'Live sign-in check passed for test_user:',
			\AI_Site_Connector_Admin_Connection::live_signin_message( 'test_user', array( 'status' => 'pass', 'code' => 200, 'hint' => '' ) )
		);
		$this->assertSame(
			'Live sign-in check skipped: Skipped by filter.',
			\AI_Site_Connector_Admin_Connection::live_signin_message( 'test_user', array( 'status' => 'skipped', 'code' => 'filter', 'hint' => 'Skipped by filter.' ) )
		);
	}

	/**
	 * R57UX-03: the message claims a revocation only when it happened, and
	 * warns when the temporary password may still be valid.
	 */
	public function test_live_signin_message_words_the_revocation_state(): void {
		$cases = array(
			array( 'pass', 'revoked', true, false ),
			array( 'pass', 'failed', false, true ),
			array( 'fail', 'revoked', true, false ),
			array( 'fail', 'failed', false, true ),
			array( 'fail', 'not_created', false, false ),
			array( 'fail', null, false, false ),
		);
		foreach ( $cases as list( $status, $revocation, $claims, $warns ) ) {
			$result = array( 'status' => $status, 'code' => 401, 'hint' => 'TEST hint.' );
			if ( null !== $revocation ) {
				$result['revocation'] = $revocation;
			}
			$message = \AI_Site_Connector_Admin_Connection::live_signin_message( 'test_user', $result );
			$label   = $status . '/' . (string) $revocation . ': ' . $message;
			$this->assertSame( $claims, false !== strpos( $message, 'The temporary password was revoked.' ), $label );
			$this->assertSame( $warns, false !== strpos( $message, 'could not be revoked' ), $label );
			$this->assertSame( $warns, false !== strpos( $message, 'on the Credentials tab' ), $label );
		}
	}

	/**
	 * R57UX-03: credential_round_trip() reports what became of the password.
	 *
	 * @dataProvider provide_revocation_states
	 */
	public function test_round_trip_reports_the_revocation_state( bool $available, bool $mints, bool $revokes, string $code, string $expected ): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-application-passwords.php';
		WP_Mock::userFunction( 'wp_is_application_passwords_available_for_user', array( 'return' => true ) );
		$redefine = array(
			'AI_Site_Connector_Plugin::app_passwords_available'      => $available,
			'AI_Site_Connector_Diagnostics::app_passwords_unavailable_hint' => 'TEST unavailable.',
			'AI_Site_Connector_Application_Passwords::create_for_user' => $mints ? array( 'uuid' => 'test-uuid', 'password' => 'TEST_FAKE_KEY' ) : new \WP_Error( 'mint', 'TEST mint error.' ),
			'AI_Site_Connector_Application_Passwords::revoke'        => $revokes ? true : new \WP_Error( 'revoke', 'TEST revoke error.' ),
			'AI_Site_Connector_Diagnostics::auth_probe'              => array( 'status' => 'pass', 'code' => 200, 'hint' => '' ),
		);
		foreach ( $redefine as $callable => $return ) {
			\Patchwork\redefine(
				$callable,
				static function () use ( $return ) {
					return $return;
				}
			);
		}
		$user = new class() extends \WP_User {
			/** @var string */
			public $user_login = 'test_user';
		};
		$user->ID = 42;
		$result   = \AI_Site_Connector_Diagnostics::credential_round_trip( $user, false );
		$this->assertSame( $code, (string) $result['code'] );
		$this->assertSame( $expected, $result['revocation'] );
	}

	public function provide_revocation_states(): array {
		return array(
			'unavailable'   => array( false, false, false, 'app_passwords_unavailable', 'not_created' ),
			'mint failed'   => array( true, false, false, 'mint_failed', 'not_created' ),
			'revoked'       => array( true, true, true, '200', 'revoked' ),
			'revoke failed' => array( true, true, false, '200', 'failed' ),
		);
	}
}
