<?php
/**
 * Abilities API registration arguments (FEAT-26): one valid core ability
 * per tools-catalog entry. Runs without WordPress; execution through
 * WordPress 6.9+ is covered in tests/integration/test-abilities.php.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AbilitiesTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'content-batch', 'block-edit', 'integrations', 'network', 'extension-tools', 'rest-controller', 'abilities' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_names_follow_core_rules_and_map_from_the_catalog(): void {
		$this->assertSame( 'ai-site-connector/content-inventory', \AI_Site_Connector_Abilities::ability_name( 'content_inventory' ) );
		$defs    = \AI_Site_Connector_Abilities::definitions();
		$catalog = \AI_Site_Connector_REST_Controller::tools_catalog();
		$this->assertCount( count( $catalog ), $defs, 'one ability per catalog tool' );
		foreach ( $defs as $name => $args ) {
			// WP_Abilities_Registry::register() rejects anything else.
			$this->assertMatchesRegularExpression( '/^[a-z0-9-]+\/[a-z0-9-]+$/', $name );
			$this->assertSame( 'ai-site-connector', $args['category'], $name );
			$this->assertIsString( $args['label'], $name );
			$this->assertNotSame( '', $args['label'], $name );
			$this->assertNotSame( '', $args['description'], $name );
			$this->assertIsCallable( $args['execute_callback'], $name );
			$this->assertIsCallable( $args['permission_callback'], $name );
			$this->assertSame( 'object', $args['input_schema']['type'], $name );
			$this->assertArrayHasKey( 'default', $args['input_schema'], $name . ' accepts an omitted input' );
			$this->assertArrayNotHasKey( 'output_schema', $args, $name );
			$this->assertTrue( $args['meta']['show_in_rest'], $name );
			$this->assertIsBool( $args['meta']['mcp']['public'], $name );
		}
	}

	/**
	 * R5SEC-07: the official MCP adapter bypasses this plugin's MCP Origin
	 * check and tool-call auditing, so only read-only tools are published
	 * to it unless a site opts in.
	 */
	public function test_only_read_only_tools_are_published_to_the_mcp_adapter_by_default(): void {
		$defs = \AI_Site_Connector_Abilities::definitions();
		foreach ( \AI_Site_Connector_REST_Controller::tools_catalog() as $tool ) {
			$name = \AI_Site_Connector_Abilities::ability_name( $tool['name'] );
			$this->assertSame( ! empty( $tool['read_only'] ), $defs[ $name ]['meta']['mcp']['public'], $name );
		}
		foreach ( array( 'trash-content', 'delete-redirect', 'search-replace-content', 'update-content' ) as $slug ) {
			$this->assertFalse( $defs[ 'ai-site-connector/' . $slug ]['meta']['mcp']['public'], $slug . ' must not reach the adapter by default' );
		}
		$this->assertTrue( $defs['ai-site-connector/whoami']['meta']['mcp']['public'] );
		$this->assertTrue( $defs['ai-site-connector/content-inventory']['meta']['mcp']['public'] );
	}

	public function test_write_tools_can_be_opted_in_to_the_mcp_adapter(): void {
		WP_Mock::onFilter( 'ai_site_connector_ability_mcp_public' )->with( false, \WP_Mock\Functions::type( 'array' ) )->reply( true );
		$defs = \AI_Site_Connector_Abilities::definitions();
		$this->assertTrue( $defs['ai-site-connector/trash-content']['meta']['mcp']['public'] );
		$this->assertTrue( $defs['ai-site-connector/whoami']['meta']['mcp']['public'] );
	}

	private function fake_response( $status, $data, $error = null ) {
		return new class( $data, $status, $error ) extends \WP_REST_Response {
			private $err;
			public function __construct( $data, $status, $err ) {
				parent::__construct( $data, $status );
				$this->err = $err;
			}
			public function is_error() {
				return null !== $this->err;
			}
			public function as_error() {
				return $this->err;
			}
		};
	}

	private function ability_rows(): array {
		return array_values(
			array_filter(
				\AI_Site_Connector_Audit_Log::$recorded,
				static function ( $row ) {
					return 0 === strpos( $row[0], 'ability_' );
				}
			)
		);
	}

	public function test_executions_are_audited_without_argument_values(): void {
		\AI_Site_Connector_Audit_Log::$recorded = array();
		WP_Mock::userFunction( 'rest_do_request' )->andReturn( $this->fake_response( 200, array( 'ok' => true ) ) );
		$out = \AI_Site_Connector_Abilities::execute( 'content_inventory', array( 'search' => 'TEST_FAKE_VALUE' ) );
		$this->assertSame( array( 'ok' => true ), $out );
		$rows = $this->ability_rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'ability_executed', $rows[0][0] );
		$this->assertSame( 'content_inventory', $rows[0][1]['tool'] );
		$this->assertSame( 'success', $rows[0][1]['status'] );
		$this->assertSame( 'abilities_api', $rows[0][1]['meta']['source'] );
		$this->assertSame( array( 'search' ), $rows[0][1]['meta']['arg_names'] );
		$this->assertStringNotContainsString( 'TEST_FAKE_VALUE', wp_json_encode( $rows[0][1] ) );
	}

	public function test_refusals_and_errors_are_audited(): void {
		\AI_Site_Connector_Audit_Log::$recorded = array();
		WP_Mock::userFunction( 'rest_do_request' )->andReturn(
			$this->fake_response( 403, null, new \WP_Error( 'rest_forbidden_tool', 'Tool permission is off.', array( 'status' => 403 ) ) ),
			$this->fake_response( 500, null, new \WP_Error( 'ai_site_connector_boom', 'Failed.', array( 'status' => 500 ) ) )
		);
		$denied = \AI_Site_Connector_Abilities::execute( 'trash_content', array( 'post_id' => 5 ) );
		$failed = \AI_Site_Connector_Abilities::execute( 'trash_content', array( 'post_id' => 5 ) );
		$this->assertInstanceOf( \WP_Error::class, $denied );
		$this->assertInstanceOf( \WP_Error::class, $failed );
		$rows = $this->ability_rows();
		$this->assertCount( 2, $rows );
		$this->assertSame( 'ability_denied', $rows[0][0] );
		$this->assertSame( 'denied', $rows[0][1]['status'] );
		$this->assertSame( 'rest_forbidden_tool', $rows[0][1]['meta']['code'] );
		$this->assertSame( 'ability_error', $rows[1][0] );
		$this->assertSame( 'failure', $rows[1][1]['status'] );
		$this->assertSame( 500, $rows[1][1]['meta']['http'] );
		foreach ( $rows as $row ) {
			$this->assertArrayNotHasKey( 'summary', $row[1], 'route messages can echo argument values' );
		}
	}

	public function test_refused_permission_checks_are_audited(): void {
		\AI_Site_Connector_Audit_Log::$recorded = array();
		WP_Mock::userFunction( 'is_user_logged_in' )->andReturn( true );
		// The disable switch is the first tool-access refusal.
		WP_Mock::userFunction( 'get_option' )->andReturnUsing(
			static function ( $key, $fallback = false ) {
				return \AI_Site_Connector_Permissions::DISABLED_OPTION === $key ? true : $fallback;
			}
		);
		$this->assertFalse( \AI_Site_Connector_Abilities::permitted( 'trash_content' ) );
		$rows = $this->ability_rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'ability_denied', $rows[0][0] );
		$this->assertSame( 'trash_content', $rows[0][1]['tool'] );
		$this->assertSame( 'denied', $rows[0][1]['status'] );
		$this->assertSame( 'connector_disabled', $rows[0][1]['meta']['reason'] );
	}

	public function test_annotations_follow_the_catalog_risk(): void {
		$defs = \AI_Site_Connector_Abilities::definitions();
		$this->assertSame( array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ), $defs['ai-site-connector/whoami']['meta']['annotations'] );
		$this->assertFalse( $defs['ai-site-connector/update-content']['meta']['annotations']['readonly'] );
		$this->assertTrue( $defs['ai-site-connector/update-content']['meta']['annotations']['destructive'] );
		$this->assertTrue( $defs['ai-site-connector/delete-redirect']['meta']['annotations']['destructive'] );
	}

	public function test_registration_can_be_turned_off(): void {
		$this->assertTrue( \AI_Site_Connector_Abilities::enabled() );
		WP_Mock::onFilter( 'ai_site_connector_register_abilities' )->with( true )->reply( false );
		$this->assertFalse( \AI_Site_Connector_Abilities::enabled() );
	}
}
