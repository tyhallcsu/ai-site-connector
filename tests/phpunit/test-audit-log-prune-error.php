<?php
/**
 * R5UX-07: a failed audit-log prune keeps the database error, writes it
 * to the PHP error log and shows it in the admin flash.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AuditLogPruneErrorTest extends TestCase {

	/** The unit bootstrap stubs AI_Site_Connector_Audit_Log; the real one loads under this name. */
	const REAL = 'ASC_Test_Real_Audit_Log_R5UX07';

	private $log_file;
	private $previous_error_log;
	private $previous_wpdb;

	protected function setUp(): void {
		WP_Mock::setUp();
		self::load_real_class();
		WP_Mock::userFunction( 'apply_filters', array( 'return' => function ( $hook, $value ) {
			return $value;
		} ) );
		WP_Mock::userFunction( 'get_option', array( 'return' => function ( $name, $fallback = false ) {
			return $fallback;
		} ) );
		$this->previous_wpdb      = $GLOBALS['wpdb'] ?? null;
		$this->log_file           = tempnam( sys_get_temp_dir(), 'asc-prune-' );
		$this->previous_error_log = ini_set( 'error_log', $this->log_file );
	}

	protected function tearDown(): void {
		ini_set( 'error_log', (string) $this->previous_error_log );
		if ( $this->log_file && is_file( $this->log_file ) ) {
			unlink( $this->log_file );
		}
		$GLOBALS['wpdb'] = $this->previous_wpdb;
		WP_Mock::tearDown();
	}

	/**
	 * Load includes/class-audit-log.php under another class name, so the
	 * real prune() runs beside the bootstrap stub.
	 */
	private static function load_real_class(): void {
		if ( class_exists( self::REAL, false ) ) {
			return;
		}
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-audit-log.php' );
		$src = str_replace( 'class AI_Site_Connector_Audit_Log ', 'class ' . self::REAL . ' ', $src, $count );
		self::assertSame( 1, $count, 'class declaration not found' );
		$file = tempnam( sys_get_temp_dir(), 'asc-audit-log-' );
		file_put_contents( $file, $src );
		require $file;
		unlink( $file );
	}

	/**
	 * Fake $wpdb: one floor row, then DELETE answers from $answers in order.
	 *
	 * @param array<int, int|false> $answers DELETE results; false fails with $db_error.
	 */
	private function fake_wpdb( string $db_error, array $answers ): void {
		$GLOBALS['wpdb'] = new class( $db_error, $answers ) {
			public $prefix     = 'wp_';
			public $last_error = '';
			private $db_error;
			private $answers;
			public function __construct( $db_error, $answers ) {
				$this->db_error = $db_error;
				$this->answers  = $answers;
			}
			public function prepare( $query ) {
				return $query;
			}
			public function get_var( $query ) {
				return '500';
			}
			public function query( $query ) {
				$answer           = array_shift( $this->answers );
				$this->last_error = false === $answer ? $this->db_error : '';
				return $answer;
			}
		};
	}

	public function test_failed_prune_keeps_and_logs_the_database_error(): void {
		$real = self::REAL;
		$this->fake_wpdb( 'TEST_FAKE Lock wait timeout exceeded', array( false ) );
		$this->assertFalse( $real::prune() );
		$this->assertSame( 'TEST_FAKE Lock wait timeout exceeded', $real::last_prune_error() );
		$logged = (string) file_get_contents( $this->log_file );
		$this->assertStringContainsString( 'audit log prune failed', $logged );
		$this->assertStringContainsString( 'TEST_FAKE Lock wait timeout exceeded', $logged );
	}

	public function test_failed_prune_without_a_database_message_still_logs(): void {
		$real = self::REAL;
		$this->fake_wpdb( '', array( false ) );
		$this->assertFalse( $real::prune() );
		$this->assertSame( 'unknown database error', $real::last_prune_error() );
		$this->assertStringContainsString( 'unknown database error', (string) file_get_contents( $this->log_file ) );
	}

	public function test_successful_prune_clears_the_previous_error(): void {
		$real = self::REAL;
		$this->fake_wpdb( 'TEST_FAKE Deadlock found', array( false, 0 ) );
		$this->assertFalse( $real::prune() );
		$this->assertSame( 'TEST_FAKE Deadlock found', $real::last_prune_error() );
		$this->assertSame( 0, $real::prune() );
		$this->assertSame( '', $real::last_prune_error() );
	}

	public function test_flash_carries_the_database_error(): void {
		$msg = \AI_Site_Connector_Admin_Audit::prune_failure_message( 'TEST_FAKE Deadlock found' );
		$this->assertStringContainsString( 'TEST_FAKE Deadlock found', $msg );
		$this->assertStringContainsString( 'error log', $msg );
		$this->assertStringNotContainsString( 'See server error log for details', $msg );

		$empty = \AI_Site_Connector_Admin_Audit::prune_failure_message( '' );
		$this->assertStringContainsString( 'error log', $empty );
	}

	public function test_prune_handler_flashes_the_recorded_error(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-admin-audit.php' );
		$this->assertStringContainsString( 'prune_failure_message( AI_Site_Connector_Audit_Log::last_prune_error() )', $src );
	}
}
