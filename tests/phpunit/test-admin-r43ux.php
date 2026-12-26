<?php
/**
 * Round 43 Audit tab UX fix.
 *
 * R43UX-01: the Tool filter lists every recorded tool (the old LIMIT 50
 * cut off tools late in the alphabet such as wp_update_post), and a
 * filter_tool value that is not among the recorded tools still shows as
 * the selected option instead of "(any)".
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AdminR43UxTest extends TestCase {

	/** The unit bootstrap stubs AI_Site_Connector_Audit_Log; the real one loads under this name. */
	const REAL = 'ASC_Test_Real_Audit_Log_R43UX01';

	private $previous_wpdb;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-secret-box.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-form-state.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-audit-digest.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-audit.php';
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->previous_wpdb;
		WP_Mock::tearDown();
	}

	private static function load_real_audit_log(): void {
		if ( class_exists( self::REAL, false ) ) {
			return;
		}
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-audit-log.php' );
		$src = str_replace( 'class AI_Site_Connector_Audit_Log ', 'class ' . self::REAL . ' ', $src, $count );
		self::assertSame( 1, $count, 'class declaration not found' );
		$file = tempnam( sys_get_temp_dir(), 'asc-audit-log-' );
		file_put_contents( $file, $src );
		require $file;
		unlink( $file );
	}

	/** Every tool slug in the catalog doc, plus room for REST and permission slugs. */
	private static function catalog_size(): int {
		$doc = (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/FEATURES.md' );
		return (int) preg_match_all( '/`wp_[a-z0-9_]+`/', $doc );
	}

	public function test_distinct_tools_cap_exceeds_the_tool_catalog(): void {
		self::load_real_audit_log();
		$db              = new class() {
			public $prefix  = 'wp_';
			public $queries = array();
			public function get_col( $query ) {
				$this->queries[] = $query;
				$tools = array();
				for ( $i = 0; $i < 80; $i++ ) {
					$tools[] = sprintf( 'wp_tool_%03d', $i );
				}
				$tools[] = 'wp_whoami';
				return $tools;
			}
		};
		$GLOBALS['wpdb'] = $db;

		$real  = self::REAL;
		$tools = $real::distinct_tools();

		$this->assertCount( 1, $db->queries );
		$this->assertMatchesRegularExpression( '/ORDER BY tool ASC LIMIT (\d+)$/', $db->queries[0] );
		preg_match( '/LIMIT (\d+)$/', $db->queries[0], $m );
		$limit = (int) $m[1];
		$this->assertGreaterThan( 50, self::catalog_size(), 'catalog doc lists more than 50 wp_* names' );
		$this->assertGreaterThanOrEqual( 4 * self::catalog_size(), $limit, 'the dropdown cap must sit well above the tool catalog' );
		$this->assertCount( 81, $tools );
		$this->assertContains( 'wp_whoami', $tools );
	}

	public function test_tool_choices_keep_a_filter_missing_from_the_list(): void {
		$choices = \AI_Site_Connector_Admin_Audit::audit_tool_choices( array( 'wp_create_post', 'wp_list_posts' ), 'wp_update_post' );
		$this->assertSame( array( 'wp_create_post', 'wp_list_posts', 'wp_update_post' ), $choices );

		$choices = \AI_Site_Connector_Admin_Audit::audit_tool_choices( array( 'wp_list_posts', 'wp_whoami' ), 'wp_create_post' );
		$this->assertSame( array( 'wp_create_post', 'wp_list_posts', 'wp_whoami' ), $choices, 'the extra choice sorts with the rest' );
	}

	public function test_tool_choices_unchanged_when_filter_is_listed_or_empty(): void {
		$tools = array( 'wp_create_post', 'wp_list_posts' );
		$this->assertSame( $tools, \AI_Site_Connector_Admin_Audit::audit_tool_choices( $tools, 'wp_list_posts' ) );
		$this->assertSame( $tools, \AI_Site_Connector_Admin_Audit::audit_tool_choices( $tools, '' ) );
		$this->assertSame( array(), \AI_Site_Connector_Admin_Audit::audit_tool_choices( array(), '' ) );
	}

	public function test_render_audit_builds_the_tool_select_from_the_choices(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-admin-audit.php' );
		$this->assertStringContainsString( "foreach ( self::audit_tool_choices( \$tools, \$filters['tool'] ) as \$tool_slug )", $src );
		$this->assertStringContainsString( "selected( \$filters['tool'], \$tool_slug )", $src );
	}
}
