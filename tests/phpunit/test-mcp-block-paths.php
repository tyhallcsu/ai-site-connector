<?php
/**
 * R4-05: wp_get_blocks and wp_list_blocks describe a post's blocks with the
 * same paths and row fields, so a path read from either tool is the path
 * wp_edit_block edits. wp_list_blocks is the canonical reader; wp_get_blocks
 * is its nested view.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class McpBlockPathsTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'content-update', 'content-batch', 'block-edit', 'integrations', 'network', 'extension-tools', 'rest-controller', 'mcp-server' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		foreach ( array( 'prompts', 'read-tools', 'list-changed' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-' . $file . '.php';
		}
		WP_Mock::userFunction(
			'wp_strip_all_tags',
			array(
				'return' => static function ( $s ) {
					return strip_tags( (string) $s ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags
				},
			)
		);
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private static function block( $name, $html, array $inner = array(), $content = null, array $attrs = array() ) {
		return array(
			'blockName'    => $name,
			'attrs'        => $attrs,
			'innerBlocks'  => $inner,
			'innerHTML'    => $html,
			'innerContent' => null === $content ? array( $html ) : $content,
		);
	}

	/**
	 * Leading whitespace, a paragraph, classic HTML between blocks, nested
	 * columns with a group inside, a synced-pattern reference.
	 */
	private static function tree() {
		$gap    = self::block( null, "\n\n" );
		$inner  = self::block( 'core/paragraph', '<p>Deep</p>' );
		$group  = self::block( 'core/group', '<div></div>', array( $inner ), array( '<div>', null, '</div>' ) );
		$col_a  = self::block( 'core/column', '<div>A</div>' );
		$col_b  = self::block( 'core/column', '<div></div>', array( $group ), array( '<div>', null, '</div>' ) );
		$cols   = self::block( 'core/columns', '<div></div>', array( $col_a, $col_b ), array( '<div>', null, "\n", null, '</div>' ) );
		$ref    = self::block( 'core/block', '', array(), null, array( 'ref' => 42 ) );
		return array( $gap, self::block( 'core/paragraph', '<p>Zero <b>bold</b></p>' ), $gap, self::block( null, '<p>classic</p>' ), $gap, $cols, $gap, $ref, $gap );
	}

	private static function flatten( array $nodes ) {
		$out = array();
		foreach ( $nodes as $node ) {
			$out[] = $node;
			if ( isset( $node['inner'] ) ) {
				$out = array_merge( $out, self::flatten( $node['inner'] ) );
			}
		}
		return $out;
	}

	private function outline_for_tree( array $tree ) {
		WP_Mock::userFunction( 'get_post', array( 'return' => (object) array(
			'ID' => 7,
			'post_type' => 'post',
			'post_status' => 'draft',
			'post_content' => '<!-- wp:group /-->',
			'post_modified_gmt' => '2026-01-01 00:00:00',
		) ) );
		WP_Mock::userFunction( 'get_post_type_object', array( 'return' => (object) array( 'name' => 'post', 'show_in_rest' => true, 'rest_base' => 'posts' ) ) );
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
		WP_Mock::userFunction( 'has_blocks', array( 'return' => true ) );
		WP_Mock::userFunction( 'parse_blocks', array( 'return' => $tree ) );
		return \AI_Site_Connector_Block_Edit::outline( 7 );
	}

	public static function outline_depth_cases() {
		return array(
			'exact depth, no omissions' => array( 10, false, false ),
			'deeper tree' => array( 11, false, true ),
			'deeper tree with later siblings' => array( 12, true, true ),
		);
	}

	/** @dataProvider outline_depth_cases */
	public function test_outline_depth_truncation_matches_mcp_tree( $levels, $siblings, $truncated ): void {
		$block = self::block( 'core/paragraph', '<p>Leaf</p>' );
		for ( $level = 1; $level < $levels; ++$level ) {
			$block = self::block( 'core/group', '', array( $block ) );
		}
		$tree = array( $block );
		$paths = array();
		for ( $level = 1; $level <= 10; ++$level ) {
			$paths[] = implode( '.', array_fill( 0, $level, '0' ) );
		}
		if ( $siblings ) {
			$tree[] = self::block( null, "\n\n" );
			$tree[] = self::block( 'core/paragraph', '<p>Later</p>' );
			$tree[] = self::block( 'core/paragraph', '<p>Last</p>' );
			$paths[] = '1';
			$paths[] = '2';
		}
		$outline = $this->outline_for_tree( $tree );
		$mcp = \AI_Site_Connector_MCP_Read_Tools::block_tree( $tree, 10, false );
		$nodes = self::flatten( $mcp['blocks'] );
		$this->assertSame( $paths, array_column( $outline['blocks'], 'path' ) );
		$this->assertSame( $paths, array_column( $nodes, 'path' ) );
		$this->assertSame( count( $paths ), $outline['count'] );
		$this->assertSame( $mcp['total'], $outline['count'] );
		foreach ( $outline['blocks'] as $index => $row ) {
			foreach ( array( 'path', 'name', 'depth', 'inner_blocks', 'text' ) as $key ) {
				$this->assertSame( $nodes[ $index ][ $key ], $row[ $key ] );
			}
		}
		$this->assertSame( $truncated, $mcp['truncated'] );
		$this->assertSame( $truncated, $outline['truncated'] );
	}

	public static function outline_row_limit_cases() {
		return array( 'exact limit' => array( false ), 'over limit' => array( true ) );
	}

	/** @dataProvider outline_row_limit_cases */
	public function test_outline_row_limit_still_stops_traversal( $extra ): void {
		$tree = array_fill( 0, \AI_Site_Connector_Block_Edit::MAX_OUTLINE, self::block( 'core/paragraph', '<p>Row</p>' ) );
		if ( $extra ) {
			$tree[] = self::block( 'core/group', '', array( self::block( 'core/paragraph', '<p>Omitted</p>' ) ) );
		}
		$outline = $this->outline_for_tree( $tree );
		$this->assertSame( $extra, $outline['truncated'] );
		$this->assertCount( 500, $outline['blocks'] );
		$this->assertSame( 500, $outline['count'] );
		$this->assertSame( '499', $outline['blocks'][499]['path'] );
	}

	public function test_every_wp_get_blocks_path_addresses_the_same_block_in_wp_edit_block(): void {
		$tree  = self::tree();
		$nodes = self::flatten( \AI_Site_Connector_MCP_Read_Tools::block_tree( $tree, 10, false )['blocks'] );
		$this->assertSame( array( '0', '1', '2', '2.0', '2.1', '2.1.0', '2.1.0.0', '3' ), array_column( $nodes, 'path' ) );
		foreach ( $nodes as $node ) {
			$path   = \AI_Site_Connector_Block_Edit::parse_path( $node['path'] );
			$result = \AI_Site_Connector_Block_Edit::apply( $tree, $path, 'remove', array() );
			$this->assertIsArray( $result, $node['path'] );
			$target = $result[1];
			$name   = empty( $target['blockName'] ) ? 'core/freeform' : $target['blockName'];
			$this->assertSame( $name, $node['name'], 'path ' . $node['path'] . ' names the block wp_edit_block edits' );
		}
	}

	public function test_wp_get_blocks_nodes_carry_the_wp_list_blocks_row_fields(): void {
		$nodes = self::flatten( \AI_Site_Connector_MCP_Read_Tools::block_tree( self::tree(), 10, false )['blocks'] );
		foreach ( $nodes as $node ) {
			foreach ( array( 'path', 'name', 'depth', 'inner_blocks', 'text' ) as $key ) {
				$this->assertArrayHasKey( $key, $node, $node['path'] . ' ' . $key );
			}
			$this->assertSame( substr_count( $node['path'], '.' ), $node['depth'], $node['path'] );
		}
		$by_path = array_column( $nodes, null, 'path' );
		$this->assertSame( 'Zero bold', $by_path['0']['text'] );
		$this->assertSame( 'core/freeform', $by_path['1']['name'] );
		$this->assertSame( 2, $by_path['2']['inner_blocks'] );
		$this->assertSame( 42, $by_path['3']['ref'] );
	}

	public function test_descriptions_name_wp_list_blocks_canonical_and_wp_get_blocks_its_tree_view(): void {
		$defs = \AI_Site_Connector_MCP_Server::tool_definitions();
		$this->assertArrayHasKey( 'wp_get_blocks', $defs );
		$this->assertArrayHasKey( 'wp_list_blocks', $defs );
		$this->assertStringContainsString( 'Canonical block reader for wp_edit_block', $defs['wp_list_blocks']['description'] );
		$this->assertStringContainsString( 'wp_get_blocks', $defs['wp_list_blocks']['description'] );
		$this->assertStringContainsString( 'Nested view of wp_list_blocks', $defs['wp_get_blocks']['description'] );
		$this->assertStringContainsString( 'pass it to wp_edit_block as path', $defs['wp_get_blocks']['description'] );
		$this->assertStringNotContainsString( 'edit the markup with wp_update_content', $defs['wp_get_blocks']['description'] );
	}
}
