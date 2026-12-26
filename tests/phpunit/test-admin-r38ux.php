<?php
/**
 * Round 38 admin UI fixes.
 *
 * R38UX-02: the Audit tab's V2-only checkbox, the constant-locked webhook
 * secret, the filter-locked retention window and its Save button, and the
 * wipe-on-uninstall checkbox are tied to their notes with aria-describedby.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;

class AdminR38UxTest extends TestCase {

	private static function source(): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-admin-audit.php' );
	}

	/**
	 * The opening tag that contains $marker.
	 *
	 * @param string $src    Source.
	 * @param string $marker Unique attribute run of the control.
	 */
	private static function tag( string $src, string $marker ): string {
		$pos = strpos( $src, $marker );
		self::assertNotFalse( $pos, $marker . ' not found' );
		self::assertSame( 1, substr_count( $src, $marker ), $marker . ' is not unique' );
		$tag_start = strrpos( substr( $src, 0, $pos ), '<' );
		$tag_end   = strpos( $src, '/>', $pos );
		return substr( $src, (int) $tag_start, $tag_end - $tag_start );
	}

	public function test_locked_webhook_secret_references_its_note(): void {
		$src = self::source();
		$tag = self::tag( $src, 'placeholder="<?php esc_attr_e( \'Set in wp-config.php\'' );
		$this->assertStringContainsString( 'aria-describedby="webhook_secret_locked"', $tag );
		$this->assertSame( 1, substr_count( $src, '<p class="description" id="webhook_secret_locked"><?php esc_html_e( \'Defined by the AI_SITE_CONNECTOR_WEBHOOK_SECRET constant' ) );
	}

	public function test_v2_only_checkbox_references_both_notes(): void {
		$src = self::source();
		$tag = self::tag( $src, 'id="webhook_v2_only"' );
		$this->assertStringContainsString( 'aria-describedby="webhook_v2_only_desc"', $tag );
		// Exactly one of the two notes renders (locked vs guidance); both carry the id.
		$this->assertSame( 1, substr_count( $src, '<p class="description" id="webhook_v2_only_desc"><?php esc_html_e( \'Set by the AI_SITE_CONNECTOR_WEBHOOK_V2_ONLY constant' ) );
		$this->assertSame( 1, substr_count( $src, '<p class="description" id="webhook_v2_only_desc"><?php esc_html_e( \'Tick this once your receiver verifies V2.' ) );
	}

	public function test_locked_retention_controls_reference_the_reason(): void {
		$src    = self::source();
		$attr   = "<?php echo \$retention_form['locked'] ? ' aria-describedby=\"retention_days_locked\"' : ''; ?>";
		$input  = self::tag( $src, 'id="retention_days"' );
		$this->assertStringContainsString( $attr, $input );
		$button = substr( $src, (int) strpos( $src, '<button type="submit" class="button button-secondary" <?php disabled( $retention_form[\'locked\'] ); ?>' ), 200 );
		$this->assertStringContainsString( $attr . '>', $button );
		$this->assertSame( 1, substr_count( $src, '<span class="description" id="retention_days_locked">' ) );
	}

	public function test_wipe_on_uninstall_checkbox_references_its_note(): void {
		$src = self::source();
		$tag = self::tag( $src, 'id="ai_wipe_on_uninstall"' );
		$this->assertStringContainsString( 'aria-describedby="ai_wipe_on_uninstall_desc"', $tag );
		$note = substr( $src, (int) strpos( $src, '<p class="description" id="ai_wipe_on_uninstall_desc">' ), 900 );
		$this->assertStringContainsString( 'the AI user and any Application Passwords are NOT deleted automatically', $note );
		$this->assertStringContainsString( 'Locked ON by the AI_SITE_CONNECTOR_WIPE_ON_UNINSTALL constant', $note );
	}
}
