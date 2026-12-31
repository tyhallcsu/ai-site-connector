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
			preg_match( "/if \( \\\$parsed\['rejected'\] \) \{.*?self::rejected_recipients_message\( \\\$parsed\['rejected'\].*?'warning'.*?exit;\s*\}.*?AI_Site_Connector_Admin_Page::flash_public\( __\( 'Audit digest settings saved\.'/s", $body ),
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

	/** R58UX-03: a partly failed test send names who got nothing. */
	public function test_partial_test_send_is_a_warning_naming_the_failed_addresses(): void {
		$result = array(
			'sent'       => true,
			'recipients' => 1,
			'events'     => 5,
			'total'      => 3,
			'failed'     => array( 'sec@example.com', 'bob@example.org' ),
		);
		$notice = \AI_Site_Connector_Audit_Digest::test_send_notice( $result );
		$this->assertSame( 'warning', $notice['type'] );
		$this->assertStringContainsString( 'Test digest sent to 1 recipient covering 5 events.', $notice['msg'] );
		$this->assertStringContainsString( 'failed for 2 of 3: sec@example.com, bob@example.org.', $notice['msg'] );

		$notice = \AI_Site_Connector_Audit_Digest::test_send_notice( array( 'recipients' => 3, 'failed' => array() ) + $result );
		$this->assertSame( 'success', $notice['type'] );
		$this->assertSame( 'Test digest sent to 3 recipients covering 5 events.', $notice['msg'] );

		$notice = \AI_Site_Connector_Audit_Digest::test_send_notice( array( 'sent' => false, 'recipients' => 0, 'events' => 5, 'total' => 1, 'failed' => array( 'a@example.org' ) ) );
		$this->assertSame( 'error', $notice['type'] );
		$this->assertStringContainsString( 'could not be sent', $notice['msg'] );
		$notice = \AI_Site_Connector_Audit_Digest::test_send_notice( array( 'sent' => false, 'recipients' => 0, 'events' => 0, 'skipped' => 'no_recipients' ) );
		$this->assertStringContainsString( 'No recipients', $notice['msg'] );
	}

	/**
	 * R58UX-02: the event is replaced only when it does not run at the saved cadence.
	 *
	 * @dataProvider cadence_changes
	 */
	public function test_event_is_kept_when_the_cadence_did_not_change( string $cadence, $scheduled, int $cleared, array $created ): void {
		$event = $scheduled;
		$calls = 0;
		$new   = array();
		WP_Mock::userFunction( 'get_option' )->andReturn( $cadence );
		WP_Mock::userFunction( 'wp_get_schedule' )->andReturnUsing(
			static function () use ( &$event ) {
				return $event;
			}
		);
		WP_Mock::userFunction( 'wp_next_scheduled' )->andReturnUsing(
			static function () use ( &$event ) {
				return $event ? 2000000000 : false;
			}
		);
		WP_Mock::userFunction( 'wp_unschedule_event' )->andReturn( true );
		WP_Mock::userFunction( 'wp_clear_scheduled_hook' )->andReturnUsing(
			static function () use ( &$event, &$calls ) {
				$calls += $event ? 1 : 0;
				$event  = false;
				return 1;
			}
		);
		WP_Mock::userFunction( 'wp_schedule_event' )->andReturnUsing(
			static function ( $time, $recurrence ) use ( &$new ) {
				$new[] = $recurrence;
				return true;
			}
		);
		\AI_Site_Connector_Audit_Digest::apply_cadence();
		$this->assertSame( $cleared, $calls, 'events removed' );
		$this->assertSame( $created, $new, 'events created' );
	}

	public static function cadence_changes(): array {
		return array(
			'weekly kept'      => array( 'weekly', 'weekly', 0, array() ),
			'daily kept'       => array( 'daily', 'daily', 0, array() ),
			'daily to weekly'  => array( 'weekly', 'daily', 1, array( 'weekly' ) ),
			'weekly to off'    => array( 'off', 'weekly', 1, array() ),
			'nothing yet'      => array( 'daily', false, 0, array( 'daily' ) ),
			'off stays absent' => array( 'off', false, 0, array() ),
		);
	}
}
