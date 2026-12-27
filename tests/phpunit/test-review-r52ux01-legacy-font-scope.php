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

	/**
	 * R53UX-01: the 0.17.0 preset cut every route at "<" only and granted
	 * GET and POST on every REST post type, so on a site with
	 * wp_font_face a password saved then holds POST on the font family
	 * scope and both GET and POST on the dead "(?P" fragment. The 0.17.1
	 * removal entry must restore that POST fragment, or the password is
	 * never flagged and keeps the write scopes R5SEC-01 withdrew.
	 */
	public function test_v0170_password_with_write_regex_fragment_is_a_preset_expansion(): void {
		$current  = \AI_Site_Connector_MCP_Server::dispatched_scopes();
		$fragment = array(
			array( 'method' => 'POST', 'route' => '/wp/v2/font-families/*' ),
			array( 'method' => 'GET', 'route' => '/wp/v2/font-families/(?P/*' ),
			array( 'method' => 'POST', 'route' => '/wp/v2/font-families/(?P/*' ),
		);
		$this->assertSame(
			'0.17.1',
			\AI_Site_Connector_Admin_App_Passwords::stale_mcp_preset_release( array_merge( $current, $fragment ), $current ),
			'a password saved with the 0.17.0 MCP preset on a wp_font_face site is not recognised'
		);

		// Saved before 0.17.0: also without the routes 0.17.0 added.
		$ns    = 'ai-site-connector/v1';
		$added = array();
		foreach ( \AI_Site_Connector_Admin_App_Passwords::mcp_preset_additions()['0.17.0'] as $key ) {
			$added[ str_replace( '{ns}', $ns, $key ) ] = true;
		}
		$older = array();
		foreach ( $current as $scope ) {
			if ( ! isset( $added[ $scope['method'] . ' ' . $scope['route'] ] ) ) {
				$older[] = $scope;
			}
		}
		$this->assertSame(
			'0.17.0',
			\AI_Site_Connector_Admin_App_Passwords::stale_mcp_preset_release( array_merge( $older, $fragment ), $current )
		);

		// The withheld list itself stays free of pattern fragments.
		$this->assertNotContains( 'POST /wp/v2/font-families/(?P/*', \AI_Site_Connector_MCP_Server::withheld_write_scopes() );
		$this->assertContains( 'POST /wp/v2/font-families/(?P/*', \AI_Site_Connector_MCP_Server::withheld_write_scopes( true ) );
	}

	/**
	 * @param array[] $rows stale_mcp_preset_passwords() rows.
	 * @return string The stale-preset notice's first sentence.
	 */
	private static function summary( array $rows ) {
		$m = new \ReflectionMethod( 'AI_Site_Connector_Admin_App_Passwords', 'stale_mcp_preset_summary' );
		if ( PHP_VERSION_ID < 80100 ) {
			$m->setAccessible( true );
		}
		return $m->invoke( null, $rows );
	}

	/**
	 * R53UX-02: 0.65.0 flags 0.17.1-0.64.0 preset passwords on a WP 6.5+
	 * site only to drop the dead "GET /wp/v2/font-families/(?P/*". The
	 * notice must not claim they lack routes or hold write access.
	 */
	public function test_notice_names_only_what_the_refresh_changes(): void {
		$row = static function ( array $added, array $removed ) {
			return array(
				'user_id'        => 7,
				'uuid'           => '00000000-0000-4000-8000-00000000000a',
				'release'        => '0.65.0',
				'missing'        => count( $added ),
				'removed'        => count( $removed ),
				'routes_added'   => $added,
				'routes_removed' => $removed,
			);
		};
		$dead = self::summary( array( $row( array(), array( 'GET /wp/v2/font-families/(?P/*' ) ) ) );
		$this->assertStringStartsWith( '1 Application Password was saved', $dead );
		$this->assertStringContainsString( 'never matched a route', $dead );
		$this->assertStringContainsString( 'does not change what the password can reach', $dead );
		$this->assertStringNotContainsString( 'lacks', $dead );
		$this->assertStringNotContainsString( 'write access', $dead );

		$lacks = self::summary( array( $row( array( 'GET /wp/v2/comments' ), array() ) ) );
		$this->assertStringContainsString( 'lacks the current MCP tool routes.', $lacks );
		$this->assertStringNotContainsString( 'write access', $lacks );

		$writes = self::summary( array( $row( array(), array( 'POST /wp/v2/templates/*', 'GET /wp/v2/font-families/(?P/*' ) ) ) );
		$this->assertStringContainsString( 'still holds write access the preset no longer grants', $writes );
		$this->assertStringNotContainsString( 'lacks', $writes );

		$both = self::summary( array( $row( array( 'GET /wp/v2/comments' ), array() ), $row( array(), array( 'POST /wp/v2/templates/*' ) ) ) );
		$this->assertStringStartsWith( '2 Application Passwords were saved', $both );
		$this->assertStringContainsString( 'lack the current MCP tool routes or still hold write access', $both );
	}
}
