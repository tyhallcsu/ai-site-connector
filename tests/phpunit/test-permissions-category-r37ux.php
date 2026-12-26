<?php
/**
 * R37UX-03: the Permissions tab Category column shows translated category
 * names instead of the raw English slugs, and 'destructive' stands out as
 * a badge. The slug stays as data on the cell.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class PermissionsCategoryR37UxTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-permissions.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-permissions.php';
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_every_catalog_category_has_a_label(): void {
		$labels = \AI_Site_Connector_Permissions::category_labels();
		foreach ( \AI_Site_Connector_Permissions::catalog() as $key => $meta ) {
			$this->assertArrayHasKey( $meta['category'], $labels, $key );
		}
		$this->assertSame( array( 'read', 'write', 'admin', 'destructive' ), array_keys( $labels ) );
	}

	public function test_labels_go_through_the_plugin_text_domain(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-permissions.php' );
		foreach ( array( 'Read', 'Write', 'Admin', 'Destructive' ) as $name ) {
			$this->assertStringContainsString( "__( '" . $name . "', 'ai-site-connector' )", $src );
		}
	}

	public function test_unknown_slug_is_returned_unchanged(): void {
		$this->assertSame( 'custom', \AI_Site_Connector_Permissions::category_label( 'custom' ) );
		$this->assertSame( 'Write', \AI_Site_Connector_Permissions::category_label( 'write' ) );
	}

	public function test_category_cell_shows_label_not_slug(): void {
		$this->assertSame( 'Read', \AI_Site_Connector_Admin_Permissions::category_cell( 'read' ) );
		$this->assertSame( 'Admin', \AI_Site_Connector_Admin_Permissions::category_cell( 'admin' ) );
	}

	public function test_destructive_category_is_a_badge(): void {
		$this->assertSame(
			'<span class="asc-badge asc-bad">Destructive</span>',
			\AI_Site_Connector_Admin_Permissions::category_cell( 'destructive' )
		);
	}

	public function test_permissions_tab_renders_the_cell_and_keeps_the_slug_as_data(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-admin-permissions.php' );
		$this->assertStringContainsString( 'self::category_cell( $row[\'category\'] )', $src );
		$this->assertStringContainsString( 'data-asc-category="<?php echo esc_attr( $row[\'category\'] ); ?>"', $src );
		$this->assertStringNotContainsString( '<code><?php echo esc_html( $row[\'category\'] ); ?></code>', $src );
	}
}
