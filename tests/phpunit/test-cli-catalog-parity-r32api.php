<?php
/**
 * REST / MCP / WP-CLI parity of the catalog tools' WP-CLI commands,
 * against the real tools catalog:
 *
 * - R32API-01: every catalog command applies its tool's permission gate
 *   (catalog permission plus extra_permissions) before it does any work,
 *   whether it calls require_tool() itself, goes through the REST route
 *   (run_catalog_tool) or calls a service that gates the call itself.
 * - R32API-02: every catalog input_schema property is a documented option
 *   of the command, and the new flags reach the service.
 *
 * tests/integration/test-surface-parity.php repeats the docblock check on
 * a real WordPress install.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

require_once __DIR__ . '/fixtures/wp-cli-doubles.php';

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class CliCatalogParityTest extends TestCase {

	/** @var string|null Tool the permission double refuses; null refuses none. */
	public static $deny = null;

	/** @var string[] Tools require_permission() was asked about. */
	public static $asked = array();

	/** @var array[] Service calls: array( 'Class::method', args ). */
	public static $service = array();

	/** @var \WP_REST_Request[] Requests passed to rest_do_request(). */
	public static $requests = array();

	/**
	 * Catalog commands whose service applies the tool gate itself, after
	 * validating the input, so dry runs work with only read_content (same
	 * as their REST routes, which call the service without a gate first).
	 */
	const SERVICE_GATED = array(
		'update-content'   => 'AI_Site_Connector_Content_Update::update',
		'rollback-content' => 'AI_Site_Connector_Content_Update::rollback',
		'trash-content'    => 'AI_Site_Connector_Content_Trash::run',
		'search-replace'   => 'AI_Site_Connector_Content_Search_Replace::run',
		'redirect-create'  => 'AI_Site_Connector_Redirects::create',
		'redirect-delete'  => 'AI_Site_Connector_Redirects::delete',
		'update-media'     => 'AI_Site_Connector_Media::update_metadata',
	);

	protected function setUp(): void {
		WP_Mock::setUp();
		class_alias( Cli_Double::class, 'WP_CLI' );
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'export', 'diagnostics', 'taxonomies', 'url-resolver', 'content-trash', 'content-search-replace', 'redirects', 'content-update', 'content-batch', 'block-edit', 'integrations', 'network', 'extension-tools', 'cache', 'rest-controller', 'mcp-server' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-read-tools.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-wp-cli.php';
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 1 );
		WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
		WP_Mock::userFunction( 'wp_json_encode' )->andReturnUsing(
			static function ( $value, $flags = 0 ) {
				return json_encode( $value, $flags );
			}
		);
		WP_Mock::userFunction( 'rest_do_request' )->andReturnUsing(
			static function ( $request ) {
				CliCatalogParityTest::$requests[] = $request;
				return new \WP_REST_Response( array( 'ok' => true ), 200 );
			}
		);
		\Patchwork\redefine(
			'AI_Site_Connector_Permissions::require_permission',
			static function ( $tool, $context = array() ) {
				CliCatalogParityTest::$asked[] = $tool;
				if ( CliCatalogParityTest::$deny === $tool ) {
					return new \WP_Error( 'rest_forbidden_tool', 'Denied for test.', array( 'status' => 403, 'reason' => 'whitelist_off' ) );
				}
				return true;
			}
		);
		$services = array_merge(
			array_values( self::SERVICE_GATED ),
			array(
				'AI_Site_Connector_Diagnostics::generate',
				'AI_Site_Connector_Diagnostics::self_test',
				'AI_Site_Connector_Diagnostics::rest_routes',
				'AI_Site_Connector_Diagnostics::page_builder',
				'AI_Site_Connector_Diagnostics::redirects',
				'AI_Site_Connector_Taxonomies::list_taxonomies',
				'AI_Site_Connector_Taxonomies::list_terms',
				'AI_Site_Connector_URL_Resolver::resolve',
				'AI_Site_Connector_Content_Update::snapshots',
				'AI_Site_Connector_Content_Inventory::query',
				'AI_Site_Connector_Media_Audit::audit',
				'AI_Site_Connector_Media_Audit::duplicates',
				'AI_Site_Connector_Link_Scanner::scan',
				'AI_Site_Connector_Export_Bundle::build',
				'AI_Site_Connector_Export::recent_changes',
				'AI_Site_Connector_Cache::purge',
				'AI_Site_Connector_Media::sideload',
			)
		);
		foreach ( $services as $service ) {
			\Patchwork\redefine(
				$service,
				static function () use ( $service ) {
					CliCatalogParityTest::$service[] = array( $service, func_get_args() );
					return new \WP_Error( 'test_stop', 'Service reached.', array( 'status' => 500 ) );
				}
			);
		}
	}

	protected function tearDown(): void {
		\Patchwork\restoreAll();
		WP_Mock::tearDown();
	}

	/** Run a command; return the exit message, or null when it did not exit. */
	private static function run_cli( $method, array $args = array(), array $assoc = array() ) {
		try {
			( new \AI_Site_Connector_CLI() )->$method( $args, $assoc );
		} catch ( Cli_Exit $exit ) {
			return $exit->getMessage();
		}
		return null;
	}

	/** Catalog tools with a WP-CLI command, by command. */
	private static function catalog_commands() {
		$out = array();
		foreach ( \AI_Site_Connector_REST_Controller::tools_catalog() as $tool ) {
			if ( ! empty( $tool['cli'] ) ) {
				$out[ $tool['cli'] ] = $tool;
			}
		}
		return $out;
	}

	/** CLI method behind a command, e.g. content-inventory => content_inventory. */
	private static function method_of( $command ) {
		return str_replace( '-', '_', $command );
	}

	/** Positional arguments that get each command past argument checks. */
	private static function args_for( $command ) {
		$args = array(
			'terms'            => array( 'category' ),
			'resolve-url'      => array( '/about/' ),
			'list-snapshots'   => array( '42' ),
			'media-sideload'   => array( 'https://example.com/a.jpg' ),
			'export-page'      => array( '42' ),
			'list-blocks'      => array( '42' ),
			'edit-block'       => array( '42', '1' ),
			'update-content'   => array( '42' ),
			'rollback-content' => array( '42', 'TEST_FAKE_SNAPSHOT' ),
			'trash-content'    => array( '42' ),
			'search-replace'   => array( 'aaa', 'bbb' ),
			'redirect-create'  => array( '/a', '/b' ),
			'redirect-delete'  => array( '3' ),
			'update-media'     => array( '7' ),
			'network-site'     => array( '2' ),
			'acf-fields'       => array( '42' ),
		);
		return isset( $args[ $command ] ) ? $args[ $command ] : array();
	}

	/** Flags that get each command past input checks. */
	private static function assoc_for( $command ) {
		$assoc = array(
			'batch-update-content' => array( 'items-file' => __DIR__ . '/fixtures/cli-batch-items.json' ),
			'edit-block'           => array( 'action' => 'remove' ),
		);
		return isset( $assoc[ $command ] ) ? $assoc[ $command ] : array();
	}

	/**
	 * R32API-01: refusing a catalog command's tool stops it before any
	 * service runs, for every tool permission its REST route checks; a
	 * command that dispatches the REST route itself is gated there.
	 */
	public function test_every_catalog_command_applies_its_tool_gate(): void {
		$checked = 0;
		foreach ( self::catalog_commands() as $command => $tool ) {
			$method = self::method_of( $command );
			$this->assertTrue( method_exists( 'AI_Site_Connector_CLI', $method ), $command );
			$tools = array_filter( array_merge( array( (string) $tool['permission'] ), isset( $tool['extra_permissions'] ) ? (array) $tool['extra_permissions'] : array() ) );
			if ( ! $tools || isset( self::SERVICE_GATED[ $command ] ) ) {
				continue; // No gate (health), or gated inside the service: see below.
			}
			$file = ( new \ReflectionMethod( 'AI_Site_Connector_CLI', $method ) )->getFileName();
			if ( false !== strpos( (string) $file, 'trait-cli-tool-commands.php' ) ) {
				// Dispatches the catalog route, whose handler gates the call.
				self::$requests = array();
				self::run_cli( $method, self::args_for( $command ), self::assoc_for( $command ) );
				$this->assertCount( 1, self::$requests, $command . ' dispatches its REST route' );
				$route = preg_replace( '/<[a-z_]+>/', '\d+', $tool['route'] );
				$this->assertMatchesRegularExpression( '#^/ai-site-connector/v1' . $route . '$#', self::$requests[0]->get_route(), $command );
				++$checked;
				continue;
			}
			foreach ( $tools as $slug ) {
				self::$deny    = $slug;
				self::$asked   = array();
				self::$service = array();
				$message       = (string) self::run_cli( $method, self::args_for( $command ), self::assoc_for( $command ) );
				$this->assertStringContainsString( 'tool: ' . $slug, $message, "wp ai-connector {$command} must check the {$slug} tool permission" );
				$this->assertSame( array(), self::$service, "wp ai-connector {$command} ran its service although {$slug} is refused" );
				++$checked;
			}
		}
		$this->assertGreaterThan( 20, $checked );
	}

	/** The service-gated commands' services do check the gate. */
	public function test_service_gated_commands_are_catalog_commands(): void {
		$commands = self::catalog_commands();
		foreach ( self::SERVICE_GATED as $command => $service ) {
			$this->assertArrayHasKey( $command, $commands );
			list( $class, $fn ) = explode( '::', $service );
			$source             = (string) file_get_contents( ( new \ReflectionMethod( $class, $fn ) )->getFileName() );
			$this->assertStringContainsString( 'AI_Site_Connector_Permissions::require_permission(', $source, $service );
		}
	}

	/**
	 * R32API-02: every argument REST and MCP accept is an option of the
	 * WP-CLI command (--name, or --name-with-dashes as the trait commands
	 * spell them; optional or required), a positional <name>, or has an
	 * alias in integration/fixtures/cli-option-aliases.php.
	 */
	public function test_every_catalog_argument_is_a_cli_option(): void {
		$aliases = require dirname( __DIR__ ) . '/integration/fixtures/cli-option-aliases.php';
		$missing = array();
		foreach ( self::catalog_commands() as $command => $tool ) {
			$doc    = (string) ( new \ReflectionMethod( 'AI_Site_Connector_CLI', self::method_of( $command ) ) )->getDocComment();
			$fields = array_keys( isset( $tool['input_schema']['properties'] ) ? (array) $tool['input_schema']['properties'] : array() );
			if ( isset( $tool['mcp']['input_schema']['properties'] ) ) {
				$fields = array_unique( array_merge( $fields, array_keys( (array) $tool['mcp']['input_schema']['properties'] ) ) );
			}
			$map = ( isset( $aliases['commands'][ $command ] ) ? $aliases['commands'][ $command ] : array() ) + $aliases['common'];
			foreach ( $fields as $field ) {
				if ( isset( $map[ $field ] ) && '' === $map[ $field ] ) {
					continue;
				}
				$found = false;
				foreach ( array_filter( array( $field, isset( $map[ $field ] ) ? $map[ $field ] : '' ) ) as $name ) {
					foreach ( array_unique( array( $name, str_replace( '_', '-', $name ) ) ) as $flag ) {
						$found = $found || false !== strpos( $doc, "[--{$flag}]" ) || false !== strpos( $doc, "[--{$flag}=" ) || false !== strpos( $doc, "* --{$flag}=" ) || false !== strpos( $doc, "<{$flag}>" );
					}
				}
				if ( ! $found ) {
					$missing[] = "{$command} {$field}";
				}
			}
		}
		$this->assertSame( array(), $missing, 'catalog arguments with no WP-CLI option' );
	}

	/** R32API-02: the new flags reach the services; unset ones keep the service defaults. */
	public function test_new_flags_reach_the_service(): void {
		self::run_cli( 'broken_links', array(), array( 'max_links' => '200' ) );
		self::run_cli( 'media_audit', array(), array( 'max_dimension' => '4000', 'max_bytes' => '0' ) );
		self::run_cli( 'media_duplicates', array(), array( 'max_file_bytes' => '1000' ) );
		self::run_cli( 'content_inventory', array(), array( 'include_terms' => false, 'include_seo' => 'no' ) );
		$this->assertSame( 'AI_Site_Connector_Link_Scanner::scan', self::$service[0][0] );
		$this->assertSame( 200, self::$service[0][1][0]['max_links'] );
		$this->assertSame( 4000, self::$service[1][1][0]['max_dimension'] );
		$this->assertSame( 0, self::$service[1][1][0]['max_bytes'] );
		$this->assertSame( 1000, self::$service[2][1][0]['max_file_bytes'] );
		$this->assertSame( 'AI_Site_Connector_Content_Inventory::query', self::$service[3][0] );
		$this->assertFalse( self::$service[3][1][0]['include_terms'] );
		$this->assertFalse( self::$service[3][1][0]['include_seo'] );

		self::$service = array();
		self::run_cli( 'broken_links' );
		self::run_cli( 'media_audit' );
		self::run_cli( 'media_duplicates' );
		self::run_cli( 'content_inventory' );
		$this->assertArrayNotHasKey( 'max_links', self::$service[0][1][0] );
		$this->assertArrayNotHasKey( 'max_dimension', self::$service[1][1][0] );
		$this->assertArrayNotHasKey( 'max_bytes', self::$service[1][1][0] );
		$this->assertArrayNotHasKey( 'max_file_bytes', self::$service[2][1][0] );
		$this->assertTrue( self::$service[3][1][0]['include_terms'] );
		$this->assertTrue( self::$service[3][1][0]['include_seo'] );
	}
}
