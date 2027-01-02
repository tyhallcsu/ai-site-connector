<?php
/**
 * R5UX-23: each Audit tab row has a details view with the CSV-only
 * columns (IP hash, user agent, credential) and redacted, pretty-printed
 * meta.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AdminAuditDetailsTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-secret-box.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private function row( array $fields = array() ) {
		return (object) array_merge(
			array(
				'id'                => 42,
				'created_at'        => '2026-01-02 03:04:05',
				'action'            => 'mcp_tool_error',
				'tool'              => 'wp_update_post',
				'status'            => 'failure',
				'actor_user_id'     => 7,
				'app_password_uuid' => '11111111-2222-3333-4444-555555555555',
				'target_type'       => '',
				'target_id'         => 0,
				'target_user_id'    => 0,
				'ip'                => '203.0.113.9',
				'ip_hash'           => str_repeat( 'ab', 32 ),
				'user_agent'        => 'TestAgent/1.0 <script>',
				'summary'           => 'Short summary',
				'message'           => 'Full message text',
				'request_id'        => 'req-1',
				'meta'              => null,
			),
			$fields
		);
	}

	private function details( $row, $cred_name = 'Snapshot agent' ) {
		$out = array();
		foreach ( \AI_Site_Connector_Admin_Audit::audit_row_details( $row, $cred_name ) as $d ) {
			$out[ $d['label'] ] = $d;
		}
		return $out;
	}

	public function test_details_carry_the_csv_only_columns(): void {
		$d = $this->details( $this->row() );
		$this->assertSame( '42', $d['Event ID']['value'] );
		$this->assertSame( '2026-01-02 03:04:05', $d['Time (UTC)']['value'] );
		$this->assertSame( str_repeat( 'ab', 32 ), $d['IP hash']['value'] );
		$this->assertSame( 'TestAgent/1.0 <script>', $d['User agent']['value'] );
		$this->assertSame( 'Snapshot agent', $d['Credential']['value'] );
		$this->assertSame( '11111111-2222-3333-4444-555555555555', $d['Credential UUID']['value'] );
		$this->assertSame( 'Short summary', $d['Summary']['value'] );
		$this->assertSame( 'Full message text', $d['Message']['value'] );
		$this->assertArrayNotHasKey( 'Meta', $d, 'no meta row when the row has no meta' );
	}

	/**
	 * R63UX-01: a deleted account is not shown like cron or signed-out.
	 */
	public function test_actor_label_names_a_deleted_user(): void {
		WP_Mock::userFunction( 'get_userdata' )->andReturnUsing(
			static function ( $id ) {
				return 7 === $id ? (object) array( 'user_login' => 'ai-agent' ) : false;
			}
		);
		$this->assertSame( 'ai-agent', \AI_Site_Connector_Admin_Audit::audit_actor_label( 7 ) );
		$this->assertSame( 'Deleted user (ID 99)', \AI_Site_Connector_Admin_Audit::audit_actor_label( 99 ) );
		$this->assertSame( '—', \AI_Site_Connector_Admin_Audit::audit_actor_label( 0 ) );
	}

	public function test_details_carry_the_actor_id(): void {
		$this->assertSame( 'User ID 7', $this->details( $this->row() )['Actor']['value'] );
		$this->assertSame( '—', $this->details( $this->row( array( 'actor_user_id' => 0 ) ) )['Actor']['value'] );
	}

	public function test_raw_ip_is_never_listed(): void {
		foreach ( \AI_Site_Connector_Admin_Audit::audit_row_details( $this->row(), '' ) as $d ) {
			$this->assertStringNotContainsString( '203.0.113.9', $d['value'], $d['label'] );
		}
	}

	public function test_credential_fallbacks(): void {
		$revoked = $this->details( $this->row(), '' );
		$this->assertSame( 'Revoked or rotated Application Password', $revoked['Credential']['value'] );
		$this->assertSame( '11111111-2222-3333-4444-555555555555', $revoked['Credential UUID']['value'] );

		$none = $this->details( $this->row( array( 'app_password_uuid' => '' ) ), '' );
		$this->assertSame( 'None (cookie, WP-CLI or cron)', $none['Credential']['value'] );
		$this->assertArrayNotHasKey( 'Credential UUID', $none );

		$empty = $this->details( $this->row( array( 'ip_hash' => '', 'user_agent' => '' ) ) );
		$this->assertSame( '—', $empty['IP hash']['value'] );
		$this->assertSame( '—', $empty['User agent']['value'] );
	}

	public function test_meta_is_pretty_printed_and_redacted(): void {
		$meta = json_encode(
			array(
				'code'      => 'rest_forbidden',
				'http'      => 403,
				'arguments' => array( 'id', 'title' ),
				'password'  => 'TEST_FAKE_PASSWORD',
				'headers'   => array(
					'Authorization' => 'Basic TEST_FAKE_KEY',
					'X-WP-Nonce'    => 'TEST_FAKE_NONCE',
					'accept'        => 'application/json',
				),
				'api_key'   => 'TEST_FAKE_KEY',
				'webhook_secret' => 'TEST_FAKE_SECRET',
				'note'      => 'Bearer TEST_FAKE_BEARER_VALUE',
				'app_pass'  => 'abcd EFGH 1234 ijkl MNOP 5678',
				'url'       => 'https://example.com/a/b',
			)
		);
		$d    = $this->details( $this->row( array( 'meta' => $meta ) ) );
		$this->assertSame( 'pre', $d['Meta']['kind'] );
		$shown = $d['Meta']['value'];

		$this->assertStringContainsString( "\n    \"code\": \"rest_forbidden\"", $shown, 'pretty-printed' );
		$this->assertStringContainsString( '"accept": "application/json"', $shown );
		$this->assertStringContainsString( '"url": "https://example.com/a/b"', $shown, 'slashes unescaped' );
		foreach ( array( 'TEST_FAKE_PASSWORD', 'TEST_FAKE_KEY', 'TEST_FAKE_NONCE', 'TEST_FAKE_SECRET', 'TEST_FAKE_BEARER_VALUE', 'abcd EFGH' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $shown, $secret . ' leaked' );
		}
		$this->assertSame( 7, substr_count( $shown, '[redacted]' ) );
	}

	public function test_meta_that_is_not_json_is_withheld(): void {
		$shown = \AI_Site_Connector_Admin_Audit::audit_meta_display( '{"password":"TEST_FAKE_PASSWORD","cut' );
		$this->assertStringNotContainsString( 'TEST_FAKE_PASSWORD', $shown );
		$this->assertStringContainsString( 'not valid JSON', $shown );
		$this->assertSame( '', \AI_Site_Connector_Admin_Audit::audit_meta_display( '' ) );
		$this->assertSame( '', \AI_Site_Connector_Admin_Audit::audit_meta_display( null ) );
	}

	public function test_long_meta_is_capped(): void {
		$meta  = json_encode( array( 'items' => array_fill( 0, 2000, 'abcdefghij' ) ) );
		$shown = \AI_Site_Connector_Admin_Audit::audit_meta_display( $meta );
		$this->assertLessThanOrEqual( \AI_Site_Connector_Admin_Audit::AUDIT_META_DISPLAY_MAX + 8, strlen( $shown ) );
		$this->assertStringEndsWith( "\n…", $shown );
	}

	public function test_long_meta_is_cut_on_a_utf8_boundary(): void {
		// Put a 3-byte character across the cut at every possible offset.
		for ( $pad = 0; $pad < 3; $pad++ ) {
			$meta  = json_encode( array( 'k' => str_repeat( 'a', $pad ) . str_repeat( '€', 5000 ) ), JSON_UNESCAPED_UNICODE );
			$shown = \AI_Site_Connector_Admin_Audit::audit_meta_display( $meta );
			$this->assertSame( 1, preg_match( '//u', $shown ), 'valid UTF-8 at pad ' . $pad );
			$this->assertGreaterThan( \AI_Site_Connector_Admin_Audit::AUDIT_META_DISPLAY_MAX - 4, strlen( $shown ) - strlen( "\n…" ), 'preview kept at pad ' . $pad );
			$this->assertStringEndsWith( "€\n…", $shown );
		}
	}

	public function test_innocent_keys_are_not_redacted(): void {
		$out = \AI_Site_Connector_Admin_Audit::audit_redact_meta(
			array(
				'author'  => 3,
				'bypass_cache' => true,
				'passed'  => 2,
				'reason'  => 'scope',
			)
		);
		$this->assertSame(
			array(
				'author'  => 3,
				'bypass_cache' => true,
				'passed'  => 2,
				'reason'  => 'scope',
			),
			$out
		);
	}
}
