<?php
/**
 * Review proof for PR #231 (r2 D1): wp_list_block_parts type=wp_block runs
 * get_posts() with explicit draft/pending/private/future statuses and no
 * per-post read check (no 'perm' => 'readable', no read_post). WP_Query
 * returns other authors' private and draft posts for an explicit status
 * list unless 'perm' is set, so a contributor (edit_posts, no
 * read_private_posts / edit_others_posts) gets the title and markup of
 * other users' private/draft synced patterns. Core's GET /wp/v2/blocks
 * drops them via check_read_permission().
 *
 * The get_posts mock models WP_Query: the other author's private post is
 * returned unless the query asks for 'perm' => 'readable'.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class Review231R2Test extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'block-edit', 'rest-controller', 'mcp-server' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-read-tools.php';
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_contributor_does_not_see_other_authors_private_synced_patterns(): void {
		$secret = (object) array(
			'ID'                => 501,
			'post_author'       => 1,
			'post_title'        => 'Admin private pattern',
			'post_name'         => 'admin-private',
			'post_status'       => 'private',
			'post_content'      => 'TOP SECRET PRICING',
			'post_modified_gmt' => '2026-01-01 00:00:00',
		);
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 7 );
		WP_Mock::userFunction( 'get_post_type_object' )->andReturn( (object) array( 'name' => 'wp_block', 'show_in_rest' => true, 'rest_base' => 'blocks', 'rest_namespace' => 'wp/v2' ) );
		WP_Mock::userFunction( 'current_user_can' )->andReturnUsing(
			static function ( $cap, $id = null ) {
				// Contributor: edit_posts yes; reading another author's private post no.
				return 'edit_posts' === $cap;
			}
		);
		WP_Mock::userFunction( 'get_post_meta' )->andReturn( '' );
		WP_Mock::userFunction( 'get_posts' )->andReturnUsing(
			static function ( $query ) use ( $secret ) {
				return ( isset( $query['perm'] ) && 'readable' === $query['perm'] ) ? array() : array( $secret );
			}
		);
		$m   = new \ReflectionMethod( 'AI_Site_Connector_MCP_Read_Tools', 'list_block_parts' );
		if ( PHP_VERSION_ID < 80100 ) {
			$m->setAccessible( true );
		}
		$out = $m->invoke( null, array( 'type' => 'wp_block', 'include_content' => true ) );
		$this->assertNotContains( 501, array_column( $out['items'], 'id' ), 'another author\'s private wp_block leaked: ' . json_encode( $out['items'] ) );
	}
}
