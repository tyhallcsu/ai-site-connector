<?php
/**
 * Round 27 Audit tab UX fix.
 *
 * R27UX-01: a filter with no matching rows shows "Nothing to export for
 * this filter" instead of a "Download all 0 filtered rows as CSV" button.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AdminAuditR27UxTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		WP_Mock::userFunction(
			'_n',
			array(
				'return' => function ( $single, $plural, $n ) {
					return 1 === (int) $n ? $single : $plural;
				},
			)
		);
		WP_Mock::userFunction(
			'number_format_i18n',
			array(
				'return' => function ( $n ) {
					return number_format( (float) $n );
				},
			)
		);
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_zero_rows_has_no_export_label(): void {
		$this->assertSame( '', \AI_Site_Connector_Admin_Audit::audit_csv_export_label( 0 ) );
		$this->assertSame( '', \AI_Site_Connector_Admin_Audit::audit_csv_export_label( -3 ) );
		$this->assertSame( '', \AI_Site_Connector_Admin_Audit::audit_csv_export_label( '0' ) );
	}

	public function test_one_or_more_rows_keep_the_counted_label(): void {
		$this->assertSame( 'Download 1 filtered row as CSV', \AI_Site_Connector_Admin_Audit::audit_csv_export_label( 1 ) );
		$this->assertSame( 'Download all 1,234 filtered rows as CSV', \AI_Site_Connector_Admin_Audit::audit_csv_export_label( 1234 ) );
	}

	public function test_render_swaps_the_button_for_a_note_when_nothing_matches(): void {
		$src  = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-admin-audit.php' );
		$note = strpos( $src, "'Nothing to export for this filter.'" );
		$form = strpos( $src, 'class="asc-export-csv-form"' );
		$this->assertNotFalse( $note, 'The zero-row note must be in the audit tab' );
		$this->assertNotFalse( $form );
		$this->assertStringContainsString( "<?php if ( '' === \$csv_label ) : ?>", $src );
		$this->assertLessThan( $form, $note, 'The note replaces the export form, so it comes first in the if/else' );
	}

	public function test_filtered_snapshot_shows_the_note_not_a_zero_row_button(): void {
		$html = (string) file_get_contents( dirname( __DIR__ ) . '/admin-snapshots/html/audit-filtered.html' );
		$this->assertStringContainsString( 'Nothing to export for this filter.', $html );
		$this->assertStringNotContainsString( 'Download all 0 filtered rows as CSV', $html );
		$this->assertStringNotContainsString( 'asc-export-csv-form', $html );
	}
}
