<?php
/**
 * MCP tool descriptions match the tools (R5API-26) and tools/list stays
 * small (R5API-30). Models act on the description, not the schema, so a
 * description that skips an argument or claims a wrong default is a bug.
 * The live tools/list size and route-map budget are covered in
 * tests/integration/test-mcp-catalog.php.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class MCPDescriptionsR5API26Test extends TestCase {

	/**
	 * Ceiling for the JSON of every tools/list descriptor (R5API-30).
	 * tools/list is loaded into every agent's context, so growth must be a
	 * visible decision. About 57 KB at 0.24.0; the ceiling leaves roughly
	 * 40% headroom for new tools. Raise it deliberately, never to make a
	 * description longer than it needs to be.
	 */
	const TOOLS_LIST_MAX_BYTES = 80000;

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'content-batch', 'block-edit', 'integrations', 'network', 'extension-tools', 'rest-controller', 'mcp-server' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		foreach ( array( 'prompts', 'read-tools', 'list-changed' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-' . $file . '.php';
		}
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	/**
	 * @return array<string, array>
	 */
	private function definitions() {
		$defs = \AI_Site_Connector_MCP_Server::tool_definitions();
		$this->assertGreaterThan( 40, count( $defs ) );
		return $defs;
	}

	/**
	 * @param array $def Tool definition.
	 * @return array<string, array> Property name => schema.
	 */
	private function properties( array $def ) {
		$props = isset( $def['input_schema']['properties'] ) ? (array) $def['input_schema']['properties'] : array();
		return array_map(
			static function ( $schema ) {
				return (array) $schema;
			},
			$props
		);
	}

	/**
	 * Shared paging aliases (R5API-17) document themselves in the schema
	 * and only mirror a property the description already names.
	 *
	 * @param array $schema Property schema.
	 * @return bool
	 */
	private function is_paging_alias( array $schema ) {
		$aliases = array(
			\AI_Site_Connector_Paging::LIMIT_ALIAS,
			\AI_Site_Connector_Paging::PAGE_ALIAS,
			\AI_Site_Connector_Paging::OFFSET_ALIAS,
			\AI_Site_Connector_Paging::PER_PAGE_LIMIT_ALIAS,
			\AI_Site_Connector_Paging::PAGE_OFFSET_ALIAS,
		);
		return isset( $schema['description'] ) && in_array( $schema['description'], $aliases, true );
	}

	public function test_every_input_property_is_named_in_the_mcp_description() {
		$missing = array();
		foreach ( $this->definitions() as $name => $def ) {
			foreach ( $this->properties( $def ) as $prop => $schema ) {
				if ( $this->is_paging_alias( $schema ) ) {
					continue;
				}
				if ( ! preg_match( '/(?<![A-Za-z0-9_])' . preg_quote( $prop, '/' ) . '(?![A-Za-z0-9_])/', $def['description'] ) ) {
					$missing[] = $name . '.' . $prop;
				}
			}
		}
		$this->assertSame( array(), $missing, 'MCP descriptions must name every argument' );
	}

	/**
	 * A "prop (…, default X)" claim must equal the schema default.
	 */
	public function test_described_defaults_match_schema_defaults() {
		$checked    = 0;
		$mismatched = array();
		foreach ( $this->definitions() as $name => $def ) {
			foreach ( $this->properties( $def ) as $prop => $schema ) {
				if ( ! array_key_exists( 'default', $schema ) || ! is_scalar( $schema['default'] ) ) {
					continue;
				}
				if ( ! preg_match_all( '/(?<![A-Za-z0-9_])' . preg_quote( $prop, '/' ) . '\s*\(([^()]*)\)/', $def['description'], $groups ) ) {
					continue;
				}
				foreach ( $groups[1] as $inside ) {
					if ( ! preg_match( '/\bdefaults?\s+(?:to\s+|is\s+)?([A-Za-z0-9_.\-]+)/', $inside, $m ) ) {
						continue;
					}
					++$checked;
					$expected = is_bool( $schema['default'] ) ? ( $schema['default'] ? 'true' : 'false' ) : (string) $schema['default'];
					if ( $expected !== $m[1] ) {
						$mismatched[] = sprintf( '%s.%s: description says %s, schema says %s', $name, $prop, $m[1], $expected );
					}
				}
			}
		}
		$this->assertGreaterThan( 5, $checked, 'the default check found nothing to compare' );
		$this->assertSame( array(), $mismatched );
	}

	public function test_purge_cache_description_names_every_layer_and_the_object_global_default() {
		$def    = $this->definitions()['wp_purge_cache'];
		$text   = $def['description'];
		$layers = array_keys( $this->properties( $def ) );
		$this->assertContains( 'object_global', $layers );
		$this->assertSame( false, $this->properties( $def )['object_global']['default'] );
		$this->assertStringNotContainsString( 'Each layer defaults to true', $text );
		$this->assertMatchesRegularExpression( '/object_global \(default false\)/', $text );
		foreach ( array( 'siteground', 'super_cache', 'breeze', 'nginx_helper', 'kinsta', 'wp_engine' ) as $layer ) {
			$this->assertContains( $layer, $layers );
			$this->assertSame( true, $this->properties( $def )[ $layer ]['default'], $layer );
		}
	}

	public function test_health_and_site_info_descriptions_match_their_payloads() {
		$defs   = $this->definitions();
		$health = $defs['wp_health']['description'];
		$this->assertStringNotContainsString( 'returns role,', $health );
		foreach ( array( 'plugin version', 'HTTPS', 'Application Passwords', 'roles' ) as $needle ) {
			$this->assertStringContainsString( $needle, $health );
		}
		$info = $defs['wp_site_info']['description'];
		foreach ( array( 'language', 'multisite', 'admin_email' ) as $needle ) {
			$this->assertStringContainsString( $needle, $info );
		}
	}

	public function test_tools_list_descriptors_stay_under_the_byte_ceiling() {
		$method = new \ReflectionMethod( 'AI_Site_Connector_MCP_Server', 'descriptor_for' );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		$tools = array();
		foreach ( $this->definitions() as $def ) {
			$tools[] = $method->invoke( null, $def );
		}
		$bytes = strlen( (string) json_encode( array( 'tools' => $tools ) ) );
		$this->assertLessThanOrEqual( self::TOOLS_LIST_MAX_BYTES, $bytes, 'tools/list grew past the documented ceiling; trim descriptions or raise the ceiling deliberately' );
	}
}
