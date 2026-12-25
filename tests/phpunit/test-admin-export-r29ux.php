<?php
/**
 * R29UX-02: the Export tab's "REST routes for AI agents" table lists every
 * registered GET /export/* route (content-inventory and bundle were
 * missing) and says which ones need an administrator.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AdminExportR29uxTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-export.php';
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	/**
	 * Routes registered by AI_Site_Connector_REST_Export, read from source:
	 * path (with (?P<id>\d+) shown as {id}) => capability.
	 *
	 * @return array<string, string>
	 */
	private static function registered_export_routes(): array {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/rest/class-rest-export.php' );
		preg_match_all(
			"/register_rest_route\(\s*\\\$ns,\s*'(\/export\/[^']+)'.*?'permission_callback'\s*=>\s*array\(\s*'AI_Site_Connector_REST_Controller',\s*'(auth_\w+)'/s",
			$src,
			$m,
			PREG_SET_ORDER
		);
		$caps   = array(
			'auth_admin'      => 'manage_options',
			'auth_edit_posts' => 'edit_posts',
		);
		$routes = array();
		foreach ( $m as $row ) {
			$path            = preg_replace( '/\(\?P<(\w+)>[^)]*\)/', '{$1}', $row[1] );
			$routes[ $path ] = $caps[ $row[2] ] ?? $row[2];
		}
		return $routes;
	}

	public function test_table_lists_every_registered_export_route(): void {
		$registered = self::registered_export_routes();
		$this->assertCount( 6, $registered, 'source parse found the wrong number of /export routes' );

		$listed = array();
		foreach ( \AI_Site_Connector_Admin_Export::rest_routes() as $route ) {
			$listed[ $route['path'] ] = $route['cap'];
		}
		ksort( $registered );
		ksort( $listed );
		$this->assertSame( $registered, $listed, 'Export tab table drifted from the registered /export routes or their capabilities' );
	}

	public function test_bundle_and_site_manifest_say_administrators(): void {
		$labels = array();
		foreach ( \AI_Site_Connector_Admin_Export::rest_routes() as $route ) {
			$labels[ $route['path'] ] = \AI_Site_Connector_Admin_Export::route_access_label( $route['cap'] );
		}
		$this->assertSame( 'Administrators', $labels['/export/bundle'] );
		$this->assertSame( 'Administrators', $labels['/export/site-manifest'] );
		$this->assertSame( 'Users who can edit posts', $labels['/export/content-inventory'] );
	}

	public function test_snapshot_shows_the_missing_routes(): void {
		$html = (string) file_get_contents( dirname( __DIR__ ) . '/admin-snapshots/html/export.html' );
		$this->assertStringContainsString( '/ai-site-connector/v1/export/content-inventory</code>', $html );
		$this->assertStringContainsString( '/ai-site-connector/v1/export/bundle</code></td><td>Administrators</td>', $html );
		$this->assertStringContainsString( '<th>Who can call it</th>', $html );
	}
}
