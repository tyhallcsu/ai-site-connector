<?php
/**
 * R38QA-01: `wp ai-connector create-user --email=<101+ characters>` is
 * refused with user_email_too_long by the shared
 * AI_Site_Connector_User_Manager::create_user() check (R37UX-01 was
 * wizard-only) instead of failing in wp_insert_user() with a database error.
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
class CliCreateUserLengthR38Qa01Test extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		class_alias( Cli_Double::class, 'WP_CLI' );
		if ( ! defined( 'WP_CLI' ) ) {
			define( 'WP_CLI', true );
		}
		require_once dirname( __DIR__, 2 ) . '/includes/class-user-manager.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-wp-cli.php';
		WP_Mock::userFunction( 'home_url' )->andReturn( 'https://example.com' );
		WP_Mock::userFunction( 'wp_parse_url' )->andReturnUsing(
			static function ( $url, $component = -1 ) {
				return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Test double for wp_parse_url().
			}
		);
		WP_Mock::userFunction( 'wp_parse_args' )->andReturnUsing(
			static function ( $args, $defaults ) {
				return array_merge( $defaults, (array) $args );
			}
		);
		WP_Mock::userFunction( 'sanitize_email' )->andReturnArg( 0 );
		WP_Mock::userFunction( 'is_email' )->andReturnUsing(
			static function ( $email ) {
				return false !== filter_var( $email, FILTER_VALIDATE_EMAIL );
			}
		);
		WP_Mock::userFunction( 'username_exists' )->andReturn( false );
		WP_Mock::userFunction( 'email_exists' )->andReturn( false );
		WP_Mock::userFunction( 'wp_insert_user', array( 'times' => 0 ) );
		\AI_Site_Connector_Audit_Log::$recorded = array();
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_cli_create_user_refuses_a_101_character_email(): void {
		$email = 'ai@' . str_repeat( 'a', 60 ) . '.' . str_repeat( 'b', 24 ) . '.example.test';
		$this->assertSame( 101, strlen( $email ) );
		$message = null;
		try {
			( new \AI_Site_Connector_CLI() )->create_user(
				array(),
				array(
					'username' => 'ai-agent',
					'email'    => $email,
				)
			);
		} catch ( Cli_Exit $exit ) {
			$message = $exit->getMessage();
		}
		$this->assertSame( 'The email address is too long. Use 100 characters or fewer.', $message );
		$this->assertSame( array(), Cli_Double::$success );
	}
}
