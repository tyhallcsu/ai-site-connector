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
			$this->assertTrue( $args['meta']['mcp']['public'], $name );
		}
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
