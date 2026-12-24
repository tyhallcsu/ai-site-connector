<?php
/**
 * #124: the access preview knows every MCP tool, including the in-process
 * read tools that have no tools catalog entry. The WordPress-backed check
 * (route registered, check understood) lives in
 * tests/integration/test-access-preview.php.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AccessPreviewCoverageTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'content-batch', 'block-edit', 'integrations', 'network', 'extension-tools', 'rest-controller', 'mcp-server', 'access-preview' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-read-tools.php';
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_every_mcp_tool_is_in_the_access_preview() {
		$ops   = \AI_Site_Connector_Access_Preview::operations();
		$names = array_keys( \AI_Site_Connector_MCP_Server::tool_definitions() );
		$this->assertGreaterThanOrEqual( 21, count( $names ) );
		foreach ( $names as $name ) {
			$this->assertArrayHasKey( 'mcp:' . $name, $ops, "MCP tool {$name} is missing from the access preview" );
			$this->assertSame( 'mcp', $ops[ 'mcp:' . $name ]['channel'] );
			$this->assertNotSame( '', $ops[ 'mcp:' . $name ]['route'], "MCP tool {$name} has no route in the access preview" );
		}
	}

	public function test_in_process_read_tools_mirror_their_own_checks() {
		$ops  = \AI_Site_Connector_Access_Preview::operations();
		$read = \AI_Site_Connector_Permissions::TOOL_READ_CONTENT;
		foreach ( \AI_Site_Connector_MCP_Read_Tools::definitions() as $def ) {
			$op = $ops[ 'mcp:' . $def['name'] ];
			$this->assertSame( array( $read ), $op['tools'], $def['name'] );
			$this->assertNotSame( '', $op['in_process'], $def['name'] );
			$this->assertSame( 'GET', $op['method'], $def['name'] );
		}
		$this->assertSame( '/wp/v2/menus', $ops['mcp:wp_list_menus']['route'] );
		$this->assertSame( 'edit_theme_options', $ops['mcp:wp_list_menus']['in_process'] );
		$this->assertSame( '/wp/v2/comments', $ops['mcp:wp_list_comments']['route'] );
		$this->assertSame( 'moderate_comments', $ops['mcp:wp_list_comments']['in_process'] );
		$this->assertSame( '/wp/v2/users', $ops['mcp:wp_list_users']['route'] );
		$this->assertSame( '{base}/{post}/revisions', $ops['mcp:wp_list_revisions']['route'] );
		$this->assertSame( 'edit_post', $ops['mcp:wp_list_revisions']['object'] );
		$this->assertSame( '{base}/{post}', $ops['mcp:wp_get_blocks']['route'] );
		$this->assertSame( 'edit_post', $ops['mcp:wp_get_blocks']['object'] );
		$this->assertSame( '/wp/v2/block-patterns/patterns', $ops['mcp:wp_list_block_parts']['route'] );
	}

	public function test_dry_runs_that_echo_content_check_read_content() {
		// R22SEC-04: these dry runs return current values, so they need read_content.
		$ops  = \AI_Site_Connector_Access_Preview::operations();
		$read = \AI_Site_Connector_Permissions::TOOL_READ_CONTENT;
		// R23SEC-02: trash and media-metadata dry runs too; R24SEC-02: rollback.
		foreach ( array( 'update_content', 'rollback_content', 'edit_block', 'trash_content', 'update_media_metadata' ) as $name ) {
			$this->assertSame( array( $read ), $ops[ 'rest:' . $name ]['dry_tools'], $name );
			$this->assertNotContains( $read, $ops[ 'rest:' . $name ]['tools'], $name );
		}
		$this->assertSame( array( $read ), $ops['mcp:wp_trash_content']['dry_tools'] );
		$this->assertSame( array( $read ), $ops['mcp:wp_update_media_metadata']['dry_tools'] );
		// Media dry runs need no upload_media (only applying does).
		$this->assertSame( array( \AI_Site_Connector_Permissions::TOOL_UPLOAD_MEDIA ), $ops['rest:update_media_metadata']['apply_tools'] );
		$this->assertContains( $read, $ops['rest:batch_update_content']['tools'], 'batch validates every item as a dry run' );
		$this->assertSame( array(), $ops['rest:batch_update_content']['dry_tools'] );
		// Review r2 D2: a real search-replace needs a plan_token only a dry run mints.
		$this->assertContains( $read, $ops['rest:search_replace_content']['tools'], 'every use needs a dry run' );
		$this->assertSame( array(), $ops['rest:search_replace_content']['dry_tools'] );
		$this->assertSame( array( $read ), $ops['mcp:wp_rollback_content']['dry_tools'] );
	}
}
