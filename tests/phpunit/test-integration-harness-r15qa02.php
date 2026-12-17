<?php
/**
 * R15QA-02: the in-WordPress integration harness fails a case that raises a
 * deprecation or warning from plugin or test code, not only one that throws.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class IntegrationHarnessR15QA02Test extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__ ) . '/integration/bootstrap.php';
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_clean_case_passes() {
		$this->assertNull( \asc_it_run_case( static function () {} ) );
	}

	public function test_deprecation_from_test_code_fails_the_case() {
		$failure = \asc_it_run_case(
			static function () {
				trigger_error( 'synthetic R15QA-02 deprecation', E_USER_DEPRECATED ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error
			}
		);
		$this->assertIsString( $failure );
		$this->assertStringContainsString( 'E_USER_DEPRECATED: synthetic R15QA-02 deprecation', $failure );
		$this->assertStringContainsString( 'test-integration-harness-r15qa02.php', $failure );
	}

	public function test_warning_from_test_code_fails_the_case() {
		$failure = \asc_it_run_case(
			static function () {
				trigger_error( 'synthetic R15QA-02 warning', E_USER_WARNING ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error
			}
		);
		$this->assertIsString( $failure );
		$this->assertStringContainsString( 'E_USER_WARNING: synthetic R15QA-02 warning', $failure );
	}

	public function test_silenced_error_does_not_fail_the_case() {
		$this->assertNull(
			\asc_it_run_case(
				static function () {
					@trigger_error( 'silenced', E_USER_DEPRECATED ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.PHP.DevelopmentFunctions.error_log_trigger_error
				}
			)
		);
	}

	public function test_thrown_failure_is_reported_and_handler_restored() {
		$before = set_error_handler( 'var_dump' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
		restore_error_handler();
		$failure = \asc_it_run_case(
			static function () {
				\asc_assert( false, 'expected failure' );
			}
		);
		$this->assertSame( 'expected failure', $failure );
		$after = set_error_handler( 'var_dump' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
		restore_error_handler();
		$this->assertSame( $before, $after, 'asc_it_run_case() must restore the previous error handler' );
	}

	public function test_only_plugin_and_test_files_count() {
		$root = '/srv/wp/wp-content/plugins/ai-site-connector/';
		$this->assertTrue( \asc_it_is_own_file( $root . 'includes/class-mcp-server.php', $root ) );
		$this->assertTrue( \asc_it_is_own_file( $root . 'tests/integration/test-updater.php', $root ) );
		$this->assertFalse( \asc_it_is_own_file( $root . 'vendor/antecedent/patchwork/Patchwork.php', $root ) );
		$this->assertFalse( \asc_it_is_own_file( $root . 'node_modules/x/index.php', $root ) );
		$this->assertFalse( \asc_it_is_own_file( '/srv/wp/wp-includes/functions.php', $root ) );
		$this->assertFalse( \asc_it_is_own_file( '/srv/wp/wp-content/plugins/ai-site-connector-other/x.php', $root ) );
	}
}
