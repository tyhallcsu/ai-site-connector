<?php
/**
 * R32API-03 (QAL-02): --format=json documents go to stdout with
 * WP_CLI::line() or print_value(), never WP_CLI::log(), which --quiet
 * drops: `wp ai-connector resolve-url <url> --format=json --quiet` must
 * still print the JSON a script reads.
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
class CliJsonOutputTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		$aliases = array(
			Cli_Double::class          => 'WP_CLI',
			Permissions_Double::class  => 'AI_Site_Connector_Permissions',
			Url_Resolver_Double::class => 'AI_Site_Connector_URL_Resolver',
		);
		foreach ( $aliases as $double => $name ) {
			class_alias( $double, $name );
		}
		require_once dirname( __DIR__, 2 ) . '/includes/class-wp-cli.php';
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 1 );
		WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
		WP_Mock::userFunction( 'wp_json_encode' )->andReturnUsing(
			static function ( $value, $flags = 0 ) {
				return json_encode( $value, $flags );
			}
		);
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_resolve_url_json_is_printed_with_line_not_log(): void {
		$result                                          = array(
			'found' => true,
			'id'    => 7,
			'type'  => 'page',
		);
		Service_Calls::$returns['URL_Resolver::resolve'] = array( $result );
		( new \AI_Site_Connector_CLI() )->resolve_url( array( '/about/' ), array( 'format' => 'json' ) );
		$this->assertSame( $result, Cli_Double::last_json() );
		$this->assertSame( array(), Cli_Double::$logs, 'WP_CLI::log() output is dropped by --quiet' );
	}

	/** No JSON document anywhere in includes/ is printed with WP_CLI::log(). */
	public function test_no_json_document_is_printed_with_log(): void {
		$root  = dirname( __DIR__, 2 ) . '/includes';
		$found = array();
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			foreach ( file( $file->getPathname() ) as $i => $line ) {
				if ( preg_match( '/WP_CLI::log\(\s*wp_json_encode/', $line ) ) {
					$found[] = substr( $file->getPathname(), strlen( $root ) + 1 ) . ':' . ( $i + 1 );
				}
			}
		}
		$this->assertSame( array(), $found );
	}
}
