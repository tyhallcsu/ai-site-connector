<?php
/**
 * R15UX-02: a partial media-manifest download leaves a visible warning
 * flash (browsers never show response headers) and the resume header
 * stays ASCII. The Export tab explains the limit and after_id.
 *
 * R15UX-05: the export kind radios are a named group (fieldset + legend,
 * WCAG 1.3.1).
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AdminExportR15uxTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-export.php';
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private static function source(): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-admin-export.php' );
	}

	private static function partial_data(): array {
		return array(
			'complete'         => false,
			'truncated_reason' => 'max_items',
			'count'            => 3,
			'total'            => 9,
			'next_after_id'    => 77,
		);
	}

	public function test_partial_export_stores_a_warning_flash(): void {
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => 5 ) );
		$stored = null;
		WP_Mock::userFunction(
			'set_transient',
			array(
				'times'  => 1,
				'return' => function ( $key, $value, $ttl ) use ( &$stored ) {
					$stored = array( $key, $value, $ttl );
					return true;
				},
			)
		);

		\AI_Site_Connector_Admin_Export::note_partial_export( self::partial_data(), 1234 );

		$this->assertNotNull( $stored, 'no flash stored for a partial export' );
		$this->assertSame( \AI_Site_Connector_Admin_Page::FLASH_OPTION . '_5', $stored[0] );
		$this->assertSame( 'warning', $stored[1]['type'] );
		$this->assertSame(
			\AI_Site_Connector_Admin_Export::partial_export_message( self::partial_data(), 1234 ),
			$stored[1]['msg']
		);
		$this->assertStringContainsString( 'after_id=77', $stored[1]['msg'] );
		// The download leaves the page open; a 60-second flash would expire
		// before the admin's next page load (Codex review).
		$this->assertGreaterThanOrEqual( 15 * 60, $stored[2], 'partial warning must outlive a stay on the page' );
	}

	public function test_partial_header_value_is_ascii_and_single_line(): void {
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => 5 ) );
		WP_Mock::userFunction( 'set_transient', array( 'return' => true ) );

		$value = \AI_Site_Connector_Admin_Export::note_partial_export( self::partial_data(), 1234 );

		$this->assertSame( 'count=3; total=9; bytes=1234; next_after_id=77', $value );
		$this->assertMatchesRegularExpression( '/^[\x20-\x7E]+$/', $value );
	}

	public function test_download_handler_flashes_before_streaming(): void {
		$src     = self::source();
		$handler = substr( $src, strpos( $src, 'function handle_export_write' ) );
		$handler = substr( $handler, 0, strpos( $handler, 'exit;' ) );
		$note    = strpos( $handler, 'self::note_partial_export(' );
		$this->assertNotFalse( $note, 'handle_export_write must store the partial warning' );
		$this->assertLessThan( strpos( $handler, 'echo $res[\'body\']' ), $note, 'flash must be stored before the body streams' );
		$this->assertStringNotContainsString( 'X-ASC-Export-Partial: \' . str_replace', $handler, 'header must not carry translated text' );
	}

	public function test_export_tab_mentions_the_limit_and_after_id(): void {
		$render = substr( self::source(), strpos( self::source(), 'function render_export' ) );
		$render = substr( $render, 0, strpos( $render, 'function handle_export_write' ) );
		$this->assertStringContainsString( 'time limit', $render );
		$this->assertStringContainsString( 'after_id=', $render );
	}

	public function test_export_kind_radios_sit_in_a_fieldset_with_legend(): void {
		$src      = self::source();
		$open     = strpos( $src, '<fieldset' );
		$close    = strpos( $src, '</fieldset>' );
		$this->assertNotFalse( $open, 'export kind radios need a <fieldset>' );
		$this->assertNotFalse( $close );
		$group = substr( $src, $open, $close - $open );
		$this->assertMatchesRegularExpression( '/<legend>.*Export type.*<\/legend>/', $group );
		$this->assertSame( 3, substr_count( $group, 'name="export_kind"' ), 'all three radios inside the group' );
	}
}
