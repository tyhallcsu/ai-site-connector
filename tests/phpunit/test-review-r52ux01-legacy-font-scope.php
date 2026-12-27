<?php
/**
 * Review of R52UX-01: a password saved with the 0.64.0 "MCP (all tools)"
 * expansion on a site with wp_font_face holds the dead scope
 * "GET /wp/v2/font-families/(?P/*". The preset no longer stores it, so
 * R4-06 must still recognise that password as an older preset expansion
 * (and refresh it), or it drops out of every future preset refresh.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class ReviewR52UX01LegacyFontScopeTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'content-update', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'content-batch', 'block-edit', 'integrations', 'network', 'extension-tools', 'rest-controller', 'mcp-server', 'app-password-meta', 'secret-box', 'admin-page', 'application-passwords' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-read-tools.php';
		$type  = static function ( $name, $base, $public ) {
			return (object) array( 'name' => $name, 'public' => $public, 'show_ui' => true, 'show_in_rest' => true, 'rest_base' => $base, 'rest_namespace' => 'wp/v2' );
		};
		$types = array(
			'post'           => $type( 'post', 'posts', true ),
			'wp_font_family' => $type( 'wp_font_family', 'font-families', false ),
			'wp_font_face'   => $type( 'wp_font_face', 'font-families/(?P<font_family_id>[\d]+)/font-faces', false ),
		);
		WP_Mock::userFunction( 'get_post_types' )->andReturnUsing(
			static function ( $args = array() ) use ( $types ) {
				$out = array();
				foreach ( $types as $name => $obj ) {
					foreach ( (array) $args as $k => $v ) {
						if ( (bool) $obj->$k !== (bool) $v ) {
							continue 2;
						}
					}
					$out[ $name ] = $name;
				}
				return $out;
			}
		);
		WP_Mock::userFunction( 'get_post_type_object' )->andReturnUsing(
			static function ( $pt ) use ( $types ) {
				return isset( $types[ $pt ] ) ? $types[ $pt ] : null;
			}
		);
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_v0640_password_with_regex_fragment_scope_is_still_a_preset_expansion(): void {
		$current = \AI_Site_Connector_MCP_Server::dispatched_scopes();
		// The 0.64.0 expansion: today's list plus the dead regex-fragment scope.
		$stored   = $current;
		$stored[] = array( 'method' => 'GET', 'route' => '/wp/v2/font-families/(?P/*' );
		$this->assertSame(
			'0.65.0',
			\AI_Site_Connector_Admin_App_Passwords::stale_mcp_preset_release( $stored, $current ),
			'a password saved with the 0.64.0 MCP preset is no longer recognised as a preset expansion'
		);
	}
}
