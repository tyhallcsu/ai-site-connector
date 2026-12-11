<?php
/**
 * R5SEC-01: a password saved with the 0.17.0 "MCP (all tools)" expansion
 * still holds write scopes on attachments and reusable blocks. R4-06 must
 * flag it as stale so the refresh can drop them, and must leave hand-made
 * scope lists alone.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class MCPPresetR5Sec01RemovalTest extends TestCase {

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
			'post'       => $type( 'post', 'posts', true ),
			'attachment' => $type( 'attachment', 'media', true ),
			'wp_block'   => $type( 'wp_block', 'blocks', false ),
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

	private static function keys( array $scopes ) {
		$keys = array();
		foreach ( $scopes as $s ) {
			$keys[ $s['method'] . ' ' . $s['route'] ] = true;
		}
		return $keys;
	}

	private static function scopes( array $keys ) {
		$out = array();
		foreach ( array_keys( $keys ) as $key ) {
			list( $method, $route ) = explode( ' ', $key, 2 );
			$out[]                  = array( 'method' => $method, 'route' => $route );
		}
		return $out;
	}

	public function test_preset_withholds_structural_writes_but_keeps_reads(): void {
		$keys = self::keys( \AI_Site_Connector_MCP_Server::dispatched_scopes() );
		$this->assertArrayHasKey( 'POST /wp/v2/posts/*', $keys );
		$this->assertArrayHasKey( 'GET /wp/v2/media/*', $keys );
		$this->assertArrayHasKey( 'GET /wp/v2/blocks/*', $keys );
		$this->assertArrayNotHasKey( 'POST /wp/v2/media/*', $keys );
		$this->assertArrayNotHasKey( 'POST /wp/v2/blocks/*', $keys );
		$withheld = \AI_Site_Connector_MCP_Server::withheld_write_scopes();
		sort( $withheld );
		$this->assertSame( array( 'POST /wp/v2/blocks/*', 'POST /wp/v2/media/*' ), $withheld );
	}

	public function test_v0170_password_with_structural_writes_is_stale(): void {
		$current                      = \AI_Site_Connector_MCP_Server::dispatched_scopes();
		$keys                         = self::keys( $current );
		$keys['POST /wp/v2/media/*']  = true;
		$keys['POST /wp/v2/blocks/*'] = true;
		$this->assertSame( '0.17.1', \AI_Site_Connector_Admin_App_Passwords::stale_mcp_preset_release( self::scopes( $keys ), $current ) );
	}

	public function test_hand_edited_lists_are_not_stale(): void {
		$current                     = \AI_Site_Connector_MCP_Server::dispatched_scopes();
		$keys                        = self::keys( $current );
		$keys['POST /wp/v2/media/*'] = true; // Only one of the two withheld scopes.
		$this->assertNull( \AI_Site_Connector_Admin_App_Passwords::stale_mcp_preset_release( self::scopes( $keys ), $current ) );
		$this->assertNull( \AI_Site_Connector_Admin_App_Passwords::stale_mcp_preset_release( $current, $current ) );
	}
}
