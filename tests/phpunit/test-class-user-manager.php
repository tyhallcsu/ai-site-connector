<?php
/**
 * Unit tests for AI_Site_Connector_User_Manager wizard helpers (UX-32).
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;

class UserManagerTest extends TestCase {

	protected function setUp(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-user-manager.php';
	}

	/**
	 * A second wizard run is prefilled with a login that is still free,
	 * instead of a fixed "ai-agent" that fails after the redirect.
	 */
	public function test_suggest_username_skips_taken_logins(): void {
		$taken = array( 'ai-agent', 'ai-agent-2' );
		$exists = static function ( $login ) use ( $taken ) {
			return in_array( $login, $taken, true );
		};
		$this->assertSame( 'ai-agent-3', \AI_Site_Connector_User_Manager::suggest_username( 'ai-agent', $exists ) );
		$this->assertSame( 'ai-agent-3', \AI_Site_Connector_User_Manager::suggest_username( 'ai-agent-2', $exists ) );
		$free = static function () {
			return false;
		};
		$this->assertSame( 'ai-agent', \AI_Site_Connector_User_Manager::suggest_username( 'ai-agent', $free ) );
		$this->assertSame( 'ai-agent', \AI_Site_Connector_User_Manager::suggest_username( '!!!', $free ) );
	}

	public function test_suggest_email_tags_the_admin_address(): void {
		$this->assertSame( 'owner+ai-agent-2@example.com', \AI_Site_Connector_User_Manager::suggest_email( 'ai-agent-2', 'owner@example.com' ) );
		$this->assertSame( 'owner+ai-agent@example.com', \AI_Site_Connector_User_Manager::suggest_email( 'ai-agent', 'owner+wp@example.com' ) );
		$this->assertSame( '', \AI_Site_Connector_User_Manager::suggest_email( 'ai-agent', 'not-an-email' ) );
		$this->assertSame( '', \AI_Site_Connector_User_Manager::suggest_email( 'ai-agent', '' ) );
	}
}
