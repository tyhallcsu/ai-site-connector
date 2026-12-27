<?php
/**
 * R50API-02 (continues R14SEC-03): GET /health and MCP wp_health add
 * WordPress/PHP versions, the multisite flag, the active theme and the
 * active plugin count only for callers with edit_posts. The tools catalog
 * description (also GET /tools, OpenAPI and docs/FEATURES.md) and the MCP
 * tools/list description must say so, not promise them to any caller.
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
class RestHealthDescriptionTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'content-batch', 'block-edit', 'integrations', 'network', 'extension-tools', 'params', 'rest-controller' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	/** @return array The health entry of the tools catalog. */
	private function health_tool(): array {
		foreach ( \AI_Site_Connector_REST_Controller::tools_catalog() as $tool ) {
			if ( 'health' === $tool['name'] ) {
				return $tool;
			}
		}
		$this->fail( 'health is missing from the tools catalog' );
	}

	/** @return array<string, string> Both descriptions agents read, by surface. */
	private function descriptions(): array {
		$tool = $this->health_tool();
		$this->assertSame( 'wp_health', $tool['mcp']['name'] );
		return array(
			'catalog' => $tool['description'],
			'mcp'     => $tool['mcp']['description'],
		);
	}

	public function test_route_still_gates_stack_details_on_edit_posts(): void {
		// The wording below is only true while the handler keeps this gate.
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/rest/class-rest-read.php' );
		$this->assertMatchesRegularExpression(
			"/if \\( current_user_can\\( 'edit_posts' \\) \\) \\{\\s*[^}]*\\\$payload\\['wp_version'\\]/",
			$src,
			'health no longer gates wp_version on edit_posts; update the health descriptions'
		);
	}

	public function test_descriptions_state_the_edit_posts_gate_for_stack_details(): void {
		foreach ( $this->descriptions() as $surface => $text ) {
			$this->assertStringContainsString( 'edit_posts', $text, "$surface description does not name the edit_posts gate" );
			$this->assertMatchesRegularExpression(
				'/WordPress\/PHP versions|WordPress and PHP versions/',
				$text,
				"$surface description no longer mentions the gated versions"
			);
			$this->assertMatchesRegularExpression(
				'/(WordPress\/PHP versions|WordPress and PHP versions)[^.;]*only for callers with edit_posts/',
				$text,
				"$surface description does not tie the versions to edit_posts"
			);
		}
	}

	public function test_descriptions_do_not_promise_versions_to_any_authenticated_caller(): void {
		foreach ( $this->descriptions() as $surface => $text ) {
			$this->assertStringNotContainsString( 'WordPress/PHP versions and the calling user when authenticated', $text, $surface );
			$this->assertStringNotContainsString( 'Authenticated callers also get WordPress and PHP versions', $text, $surface );
		}
	}

	public function test_mcp_description_lists_what_every_signed_in_caller_gets(): void {
		$text = $this->descriptions()['mcp'];
		$this->assertMatchesRegularExpression( '/Any authenticated caller also gets[^;]*user id, login and roles/', $text );
		$this->assertMatchesRegularExpression( '/Any authenticated caller also gets[^;]*Application Passwords availability/', $text );
	}
}
