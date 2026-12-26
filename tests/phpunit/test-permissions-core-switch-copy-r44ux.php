<?php
/**
 * R44UX-01: the 'apply everywhere' checkbox on the Permissions tab also
 * governs signed-in OAuth Bearer AI clients on core REST routes
 * (require_core_switches(), R21SEC-01), so its description must say so.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;

class PermissionsCoreSwitchCopyR44UxTest extends TestCase {

	private function source(): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-admin-permissions.php' );
	}

	public function test_description_names_oauth_bearer_ai_clients_on_core_rest(): void {
		$src = $this->source();
		$this->assertStringContainsString( 'ai_site_connector_switches_cover_core', $src );
		$this->assertStringContainsString( 'When an OAuth authorization server is configured, signed-in OAuth Bearer AI clients are held to the same rules on core REST routes.', $src );
		$this->assertStringContainsString( 'Untick this and those clients can keep writing through /wp/v2/* while the connector is disabled or read-only.', $src );
	}

	public function test_xml_rpc_stays_tied_to_application_passwords(): void {
		$src = $this->source();
		$this->assertStringContainsString( 'and XML-RPC sign-in is refused.', $src );
		$this->assertStringNotContainsString( 'OAuth Bearer AI clients are held to the same rules on core REST routes and XML-RPC', $src );
	}

	public function test_bearer_clients_really_are_checked_by_the_core_switch(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-permissions.php' );
		$this->assertStringContainsString( "self::is_bearer_ai_request() ? self::check_core_switches(", $src );
	}
}
