<?php
/**
 * R5UX-12: digest recipients that are not email addresses are reported
 * back to the operator instead of being dropped behind a "saved" flash.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AuditDigestRecipientsTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-audit-digest.php';
		WP_Mock::userFunction(
			'sanitize_email',
			array(
				'return' => function ( $s ) {
					return (string) preg_replace( '/[^a-z0-9@._+-]/i', '', (string) $s );
				},
			)
		);
		WP_Mock::userFunction(
			'is_email',
			array(
				'return' => function ( $s ) {
					return false !== filter_var( $s, FILTER_VALIDATE_EMAIL ) ? $s : false;
				},
			)
		);
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_valid_and_rejected_entries_are_split(): void {
		$parsed = \AI_Site_Connector_Audit_Digest::parse_recipients( 'ops@example.org, opsexample.org ,, sec@example.com, bob@ ,' );
		$this->assertSame( array( 'ops@example.org', 'sec@example.com' ), $parsed['valid'] );
		$this->assertSame( array( 'opsexample.org', 'bob@' ), $parsed['rejected'] );
	}

	public function test_an_all_valid_list_rejects_nothing(): void {
		$parsed = \AI_Site_Connector_Audit_Digest::parse_recipients( 'ops@example.org' );
		$this->assertSame( array( 'ops@example.org' ), $parsed['valid'] );
		$this->assertSame( array(), $parsed['rejected'] );
		$this->assertSame(
			array(
				'valid'    => array(),
				'rejected' => array(),
			),
			\AI_Site_Connector_Audit_Digest::parse_recipients( '' )
		);
	}

	public function test_save_handler_warns_with_the_rejected_entries_instead_of_saved(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-audit-digest.php' );
		$this->assertSame( 1, preg_match( '/function handle_save_settings\(\)\s*\{(.*?)\n\t\}/s', $src, $m ) );
		$body = $m[1];
		$this->assertStringContainsString( 'self::parse_recipients( $recipients_raw )', $body );
		$this->assertSame(
			1,
			preg_match( "/if \( \\\$parsed\['rejected'\] \) \{.*?self::rejected_recipients_message\( \\\$parsed\['rejected'\].*?'warning'.*?exit;\s*\}\s*AI_Site_Connector_Admin_Page::flash_public\( __\( 'Audit digest settings saved\.'/s", $body ),
			'a rejected recipient must produce a warning naming it, not the plain saved flash'
		);
	}

	/**
	 * R5UX-27: audit rows are stored in English; the test-send flash pluralises with _n().
	 */
	public function test_audit_messages_are_untranslated_and_plural_uses_n(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-audit-digest.php' );
		$this->assertSame( 0, preg_match( "/'message'\s*=>\s*sprintf\(\s*(?:\/\*.*?\*\/\s*)?__\(/s", $src ), 'audit messages must not be translated' );
		$this->assertStringNotContainsString( 'recipient(s)', $src );
		$this->assertStringNotContainsString( 'event(s)', $src );
		$this->assertStringContainsString( "_n( '%d recipient', '%d recipients'", $src );
	}
}
