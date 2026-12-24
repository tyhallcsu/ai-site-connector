<?php
/**
 * MCP lane asc24: initialize instructions follow the read_content rule for
 * dry runs (R24API-02), and the wp://post/{id} template no longer matches
 * a URI with a trailing newline (R24API-03).
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class MCPAsc24Test extends TestCase {

	/** @var bool Read-only mode. */
	public $read_only = false;

	/** @var array<string,bool> Tool switches. */
	public $tools = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'content-batch', 'block-edit', 'integrations', 'network', 'extension-tools', 'rest-controller', 'mcp-server' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		foreach ( array( 'prompts', 'read-tools', 'list-changed' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-' . $file . '.php';
		}
		$self = $this;
		\Patchwork\redefine(
			'AI_Site_Connector_Permissions::is_read_only',
			static function () use ( $self ) {
				return $self->read_only;
			}
		);
		\Patchwork\redefine(
			'AI_Site_Connector_Permissions::can',
			static function ( $tool ) use ( $self ) {
				return ! empty( $self->tools[ $tool ] );
			}
		);
		WP_Mock::userFunction( 'rest_get_server' )->andReturn( null );
	}

	protected function tearDown(): void {
		\Patchwork\restoreAll();
		WP_Mock::tearDown();
	}

	public function test_write_off_promises_dry_runs_only_when_read_content_is_on(): void {
		$this->tools = array( 'read_content' => true );
		$text        = \AI_Site_Connector_MCP_Server::instructions();
		$this->assertStringContainsString( 'wp_update_content and wp_rollback_content only dry-run', $text );

		$this->tools = array();
		$text        = \AI_Site_Connector_MCP_Server::instructions();
		$this->assertStringNotContainsString( 'only dry-run', $text );
		$this->assertStringContainsString( 'read_content is off too', $text );
		$this->assertStringContainsString( 'unavailable, dry runs included', $text );
	}

	public function test_read_only_mode_promises_dry_runs_only_when_read_content_is_on(): void {
		$this->read_only = true;
		$this->tools     = array( 'read_content' => true );
		$this->assertStringContainsString( 'content updates only dry-run', \AI_Site_Connector_MCP_Server::instructions() );

		$this->tools = array();
		$text        = \AI_Site_Connector_MCP_Server::instructions();
		$this->assertStringContainsString( 'READ-ONLY MODE is on', $text );
		$this->assertStringNotContainsString( 'only dry-run', $text );
		$this->assertStringContainsString( 'content tools are unavailable', $text );
	}

	public function test_post_resource_uri_with_trailing_newline_is_not_found(): void {
		$this->assertSame( '/export/page/5', \AI_Site_Connector_MCP_Server::resource_route( 'wp://post/5' ) );
		$this->assertNull( \AI_Site_Connector_MCP_Server::resource_route( "wp://post/5\n" ) );

		WP_Mock::userFunction( 'sanitize_text_field' )->andReturnUsing(
			static function ( $v ) {
				return trim( (string) $v );
			}
		);
		$req = new \WP_REST_Request( 'POST', '/ai-site-connector/v1/mcp' );
		$req->set_body( json_encode( array( 'jsonrpc' => '2.0', 'id' => 3, 'method' => 'resources/read', 'params' => array( 'uri' => "wp://post/5\n" ) ) ) );
		$data = \AI_Site_Connector_MCP_Server::handle( $req )->get_data();
		$this->assertSame( -32002, $data['error']['code'] );
	}
}
