<?php
/**
 * Round 21 admin UI fixes.
 *
 * R21UX-04: help text under the webhook secret, webhook format, digest
 * recipients, API Explorer query/body and Access preview route/post fields
 * is tied to its control with aria-describedby.
 * R21UX-05: the API Explorer body label names DELETE, which also sends it.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;

class AdminR21UxTest extends TestCase {

	private static function source( string $rel ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $rel );
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: string[]}>
	 */
	public static function described_controls(): array {
		return array(
			'webhook format'    => array( 'includes/admin/class-admin-audit.php', 'id="webhook_format"', array( 'webhook_format_desc' ) ),
			'try it query'      => array( 'includes/admin/class-admin-api.php', 'id="asc-try-query"', array( 'asc-try-query-desc' ) ),
			'try it body'       => array( 'includes/admin/class-admin-api.php', 'id="asc-try-body"', array( 'asc-try-body-desc' ) ),
			'preview route'     => array( 'includes/admin/class-admin-app-passwords.php', 'id="asc-ap-route"', array( 'asc-ap-route-desc' ) ),
			'preview post'      => array( 'includes/admin/class-admin-app-passwords.php', 'id="asc-ap-post"', array( 'asc-ap-post-desc' ) ),
		);
	}

	/**
	 * @dataProvider described_controls
	 * @param string   $file    Source file.
	 * @param string   $marker  Unique attribute run of the control.
	 * @param string[] $ids     Description ids the control must reference.
	 */
	public function test_control_references_its_help_text( string $file, string $marker, array $ids ): void {
		$src = self::source( $file );
		$pos = strpos( $src, $marker );
		$this->assertNotFalse( $pos, $marker . ' not found' );
		$tag_start = strrpos( substr( $src, 0, $pos ), '<' );
		$tag_end   = strpos( $src, '>', $pos );
		$tag       = substr( $src, (int) $tag_start, $tag_end - $tag_start );
		$this->assertSame( 1, preg_match( '/aria-describedby="([^"]+)"/', $tag, $m ), $marker . ' has no aria-describedby' );
		$this->assertSame( $ids, explode( ' ', $m[1] ) );
		foreach ( $ids as $id ) {
			$this->assertSame( 1, substr_count( $src, 'class="description" id="' . $id . '"' ), $id . ' description missing' );
		}
	}

	/**
	 * The webhook secret's list is built in PHP (R31UX-02 adds the
	 * "not saved" notice to it), so check the list rather than the tag.
	 */
	public function test_webhook_secret_references_its_help_text(): void {
		$src = self::source( 'includes/admin/class-admin-audit.php' );
		$this->assertStringContainsString( 'id="webhook_secret" name="webhook_secret" class="regular-text" value="" autocomplete="new-password" aria-describedby="<?php echo esc_attr( $secret_desc ); ?>"', $src );
		$this->assertStringContainsString( "\$secret_desc  = \$form['secret_dropped'] ? 'webhook_secret_dropped webhook_secret_desc webhook_secret_rule' : 'webhook_secret_desc webhook_secret_rule';", $src );
		foreach ( array( 'webhook_secret_desc', 'webhook_secret_rule' ) as $id ) {
			$this->assertSame( 1, substr_count( $src, 'class="description" id="' . $id . '"' ), $id . ' description missing' );
		}
		$this->assertSame( 1, substr_count( $src, 'id="webhook_secret_dropped"' ) );
	}

	/**
	 * The digest recipients' list is built in PHP (R33UX-01 adds the
	 * inline error to it), so check the list rather than the tag.
	 */
	public function test_digest_recipients_references_its_help_text(): void {
		$src = self::source( 'includes/admin/class-admin-audit.php' );
		$this->assertStringContainsString( 'id="digest_recipients" class="regular-text" aria-describedby="<?php echo esc_attr( $recipients_desc ); ?>"', $src );
		$this->assertStringContainsString( "\$recipients_desc = '' !== \$recipients['error'] ? 'digest_recipients_error digest_recipients_desc' : 'digest_recipients_desc';", $src );
		$this->assertSame( 1, substr_count( $src, 'class="description" id="digest_recipients_desc"' ) );
		$this->assertSame( 1, substr_count( $src, 'class="description" id="digest_recipients_error"' ) );
	}

	public function test_explorer_body_label_names_delete(): void {
		$src = self::source( 'includes/admin/class-admin-api.php' );
		$this->assertStringContainsString( 'JSON body for POST, PUT, PATCH and DELETE (optional)', $src );
		$this->assertStringNotContainsString( 'JSON body for POST, PUT and PATCH', $src );
	}
}
