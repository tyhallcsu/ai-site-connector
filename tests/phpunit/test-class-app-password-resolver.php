<?php
/**
 * Unit tests for AI_Site_Connector_App_Password_Resolver (QA-19): a request
 * is attributed to an Application Password only when WordPress reported a
 * successful App Password authentication with a UUID.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AppPasswordResolverTest extends TestCase {

	const UUID = '11111111-2222-3333-4444-555555555555';

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-resolver.php';
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
	}

	protected function tearDown(): void {
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		WP_Mock::tearDown();
	}

	public function test_registers_on_the_core_authentication_action(): void {
		WP_Mock::expectActionAdded( 'application_password_did_authenticate', array( \AI_Site_Connector_App_Password_Resolver::class, 'capture_uuid' ), 10, 2 );
		\AI_Site_Connector_App_Password_Resolver::register_hooks();
		$this->addToAssertionCount( 1 );
	}

	public function test_no_app_password_auth_resolves_to_none(): void {
		$this->assertNull( \AI_Site_Connector_App_Password_Resolver::current_uuid() );
		$this->assertSame( '', \AI_Site_Connector_App_Password_Resolver::current_app_id() );
	}

	public function test_captured_password_is_attributed(): void {
		\AI_Site_Connector_App_Password_Resolver::capture_uuid(
			(object) array( 'ID' => 3 ),
			array(
				'uuid'   => self::UUID,
				'app_id' => 'ai-site-connector',
				'name'   => 'Claude',
			)
		);
		$this->assertSame( self::UUID, \AI_Site_Connector_App_Password_Resolver::current_uuid() );
		$this->assertSame( 'ai-site-connector', \AI_Site_Connector_App_Password_Resolver::current_app_id() );
	}

	public function test_password_without_app_id_has_empty_app_id(): void {
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => self::UUID ) );
		$this->assertSame( self::UUID, \AI_Site_Connector_App_Password_Resolver::current_uuid() );
		$this->assertSame( '', \AI_Site_Connector_App_Password_Resolver::current_app_id() );
	}

	/**
	 * A malformed item must never be attributed: scopes, IP allowlists and
	 * expiry are keyed by this UUID.
	 */
	public function test_malformed_items_are_ignored(): void {
		foreach ( array( null, 'uuid', array(), array( 'uuid' => '' ), array( 'app_id' => 'ai-site-connector' ) ) as $item ) {
			\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, $item );
			$this->assertNull( \AI_Site_Connector_App_Password_Resolver::current_uuid(), wp_json_encode( $item ) );
			$this->assertSame( '', \AI_Site_Connector_App_Password_Resolver::current_app_id() );
			\AI_Site_Connector_App_Password_Resolver::reset_cache();
		}
	}

	public function test_reset_cache_forgets_the_password(): void {
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => self::UUID, 'app_id' => 'ai-site-connector' ) );
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		$this->assertNull( \AI_Site_Connector_App_Password_Resolver::current_uuid() );
		$this->assertSame( '', \AI_Site_Connector_App_Password_Resolver::current_app_id() );
	}
}
