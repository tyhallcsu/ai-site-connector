<?php
/**
 * The unit-test runtime reports the same version the plugin ships (QA-31).
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;

class BootstrapVersionTest extends TestCase {

	public function test_version_constant_matches_plugin_header(): void {
		$main = (string) file_get_contents( dirname( __DIR__, 2 ) . '/ai-site-connector.php' );
		$this->assertSame( 1, preg_match( '/^\s*\*\s*Version:\s*(\S+)\s*$/m', $main, $m ), 'plugin header Version' );
		$this->assertSame( $m[1], AI_SITE_CONNECTOR_VERSION );
	}
}
