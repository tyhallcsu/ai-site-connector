<?php
/**
 * Review proof for PR #262 (R5SEC-01): narrowing the MCP preset's write
 * scopes must not stop R4-06 from recognising passwords that hold an older
 * preset expansion. On a real site the v0.16.1 expansion carried POST
 * scopes for attachments and reusable blocks, so after this change a
 * v0.16.1 password matches no "older expansion" and is never offered the
 * refresh (and keeps its structural write scopes).
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class ReviewR5Sec01StalePresetTest extends TestCase {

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

	public function test_v0161_password_on_a_site_with_media_and_blocks_is_still_detected_as_stale(): void {
		$current = \AI_Site_Connector_MCP_Server::dispatched_scopes();
		$keys    = array();
		foreach ( $current as $s ) {
			$keys[ $s['method'] . ' ' . $s['route'] ] = true;
		}
		// Before R5SEC-01 the preset granted POST on every show_in_rest type.
		$keys['POST /wp/v2/media/*']  = true;
		$keys['POST /wp/v2/blocks/*'] = true;
		// A v0.16.1 password lacks every route 0.17.0 added.
		foreach ( \AI_Site_Connector_Admin_App_Passwords::mcp_preset_additions()['0.17.0'] as $key ) {
			unset( $keys[ str_replace( '{ns}', 'ai-site-connector/v1', $key ) ] );
		}
		$stored = array();
		foreach ( array_keys( $keys ) as $key ) {
			list( $method, $route ) = explode( ' ', $key, 2 );
			$stored[]               = array( 'method' => $method, 'route' => $route );
		}
		$this->assertSame(
			'0.17.0',
			\AI_Site_Connector_Admin_App_Passwords::stale_mcp_preset_release( $stored, $current ),
			'a v0.16.1 MCP-preset password is no longer recognised as an older expansion'
		);
	}
}
