<?php
/**
 * #560: the desktop MCP setup copy names a Node.js runtime that mcp-remote
 * can actually run on. mcp-remote 0.19.x depends on undici ^7.30.1, whose
 * engines field is node >=20.18.1, and Node 18 and 20 are end-of-life, so the
 * Claude Desktop and Cursor / VS Code hints and the Docs tab quick start say
 * Node.js 22 LTS or later. Claude Code uses the HTTP transport and needs no
 * Node at all. bin/check-node-runtime.py compares this documented minimum
 * with the npm registry when run with --network.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class NodeRuntime560Test extends TestCase {

	const RUNTIME = 'Node.js 22 LTS or later';

	protected function setUp(): void {
		WP_Mock::setUp();
		WP_Mock::userFunction( 'trailingslashit' )->andReturnUsing(
			function ( $s ) {
				return rtrim( (string) $s, '/\\' ) . '/';
			}
		);
		require_once dirname( __DIR__, 2 ) . '/includes/class-connection-formats.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-secret-box.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	/**
	 * @return array<string, array>
	 */
	private function formats(): array {
		$pack = array(
			'username'             => 'asc-test',
			'application_password' => 'TEST_FAKE_KEY',
			'site_url'             => 'https://example.com',
			'rest_api_base'        => 'https://example.com/wp-json/',
			'mcp_endpoint'         => 'https://example.com/wp-json/ai-site-connector/v1/mcp',
			'site_host'            => 'example.com',
		);
		$out  = array();
		foreach ( \AI_Site_Connector_Connection_Formats::all( $pack ) as $format ) {
			$out[ $format['id'] ] = $format;
		}
		return $out;
	}

	public function test_desktop_mcp_hints_name_a_runtime_mcp_remote_supports(): void {
		$formats = $this->formats();
		foreach ( array( 'claude_desktop_mcp', 'cursor_mcp' ) as $id ) {
			$hint = $formats[ $id ]['hint'];
			$this->assertStringContainsString( 'mcp-remote', $formats[ $id ]['code'], $id );
			$this->assertStringContainsString( self::RUNTIME, $hint, $id );
			$this->assertStringContainsString( 'does not run on Node 18', $hint, $id );
			$this->assertDoesNotMatchRegularExpression( '/Node(?:\.js)? 18(?:\+| or later)/', $hint, $id );
		}
	}

	public function test_claude_code_http_transport_still_needs_no_node(): void {
		$cli = $this->formats()['claude_code_cli'];
		$this->assertStringContainsString( '--transport http', $cli['code'] );
		$this->assertStringContainsString( 'no Node, npx or mcp-remote', $cli['hint'] );
	}

	public function test_docs_tab_claude_desktop_quick_start_names_the_same_runtime(): void {
		$steps = implode( "\n", \AI_Site_Connector_Admin_Page::quick_starts()['claude_desktop']['steps'] );
		$this->assertStringContainsString( 'Install ' . self::RUNTIME, $steps );
		$this->assertDoesNotMatchRegularExpression( '/Node(?:\.js)? 18(?:\+| or later)/', $steps );
	}

	/**
	 * The in-tree stdio bridge is a separate runtime: its engines field follows
	 * the MCP SDK's declared range, and its README recommends a supported LTS.
	 */
	public function test_bridge_docs_distinguish_the_bridge_from_mcp_remote(): void {
		$root   = dirname( __DIR__, 2 );
		$readme = (string) file_get_contents( $root . '/examples/mcp-server/README.md' );
		$this->assertStringContainsString( self::RUNTIME, $readme );
		$this->assertDoesNotMatchRegularExpression( '/Requires Node 18\+|Node 18\+ stdio|^- Node 18\+$/m', $readme );
		$main = (string) file_get_contents( $root . '/README.md' );
		$this->assertStringNotContainsString( 'Node 18+ stdio MCP bridge', $main );
	}
}
