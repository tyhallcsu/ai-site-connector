<?php
/**
 * R5SEC-24: the audit-log list/count queries interpolate only the fixed
 * table name and literal WHERE fragments; every filter value is bound
 * through $wpdb->prepare(). This pins the review behind the per-line
 * PluginCheck.Security.DirectDB.UnescapedDBParameter ignores.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AuditLogFilterSqlTest extends TestCase {

	/** The unit bootstrap stubs AI_Site_Connector_Audit_Log; the real one loads under this name. */
	const REAL = 'ASC_Test_Real_Audit_Log_R5SEC24';

	/** Hostile input that must never reach the SQL template. */
	const HOSTILE = "x' OR 1=1; DROP TABLE wp_users; -- ";

	/** Every fragment build_filter_where() may emit. */
	const ALLOWED_FRAGMENTS = array(
		'1=1',
		'action = %s',
		'tool = %s',
		'status = %s',
		'actor_user_id = %d',
		'app_password_uuid = %s',
		'request_id = %s',
		'id < %d',
		'created_at >= %s',
		'created_at <= %s',
		'(message LIKE %s OR summary LIKE %s OR tool LIKE %s OR action LIKE %s OR request_id = %s)',
	);

	private $previous_wpdb;

	/** @var object Fake $wpdb that records every call. */
	private $db;

	protected function setUp(): void {
		WP_Mock::setUp();
		self::load_real_class();
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$this->db            = new class() {
			public $prefix = 'wp_';
			public $calls  = array();
			public function prepare( $query, ...$args ) {
				if ( 1 === count( $args ) && is_array( $args[0] ) ) {
					$args = $args[0];
				}
				$this->calls[] = array( 'prepare', $query, $args );
				return 'PREPARED:' . $query;
			}
			public function esc_like( $text ) {
				return addcslashes( $text, '_%\\' );
			}
			public function get_var( $query ) {
				$this->calls[] = array( 'get_var', $query );
				return '7';
			}
			public function get_results( $query ) {
				$this->calls[] = array( 'get_results', $query );
				return array();
			}
		};
		$GLOBALS['wpdb'] = $this->db;
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->previous_wpdb;
		WP_Mock::tearDown();
	}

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

	private static function hostile_filters(): array {
		return array(
			'action'            => self::HOSTILE,
			'tool'              => self::HOSTILE,
			'status'            => self::HOSTILE,
			'actor_user_id'     => '5 OR 1=1',
			'app_password_uuid' => 'abcdef01-2345-6789-abcd-ef0123456789',
			'request_id'        => 'req_TEST_FAKE_0001',
			'before_id'         => '9 OR 1=1',
			'since'             => self::HOSTILE,
			'until'             => self::HOSTILE,
			'search'            => self::HOSTILE,
		);
	}

	/**
	 * Assert a prepare() template holds only the table name and allowlisted
	 * fragments, and that its placeholder count matches the bound values.
	 */
	private function assert_safe_template( string $template, array $args, string $prefix, string $suffix ): void {
		$this->assertStringNotContainsString( 'DROP', $template );
		$this->assertStringNotContainsString( "'", $template );
		$this->assertStringStartsWith( $prefix, $template );
		if ( '' !== $suffix ) {
			$this->assertStringEndsWith( $suffix, $template );
		}
		$where = substr( $template, strlen( $prefix ), strlen( $template ) - strlen( $prefix ) - strlen( $suffix ) );
		foreach ( explode( ' AND ', $where ) as $fragment ) {
			$this->assertContains( $fragment, self::ALLOWED_FRAGMENTS, 'unexpected WHERE fragment: ' . $fragment );
		}
		$this->assertSame( preg_match_all( '/%[sd]/', $template ), count( $args ), 'placeholder count must match bound values' );
	}

	public function test_recent_binds_every_filter_value(): void {
		$real = self::REAL;
		$real::recent( 25, self::hostile_filters() + array( 'offset' => 50 ) );

		$this->assertCount( 2, $this->db->calls );
		list( $kind, $template, $args ) = $this->db->calls[0];
		$this->assertSame( 'prepare', $kind );
		$this->assert_safe_template( $template, $args, 'SELECT * FROM wp_ai_site_connector_log WHERE ', ' ORDER BY id DESC LIMIT %d OFFSET %d' );
		$this->assertContains( 'xor11droptablewp_users', $args, 'sanitized action/tool/status values travel as bound args' );
		$this->assertContains( self::HOSTILE, $args, 'raw since/until/search values travel as bound args' );
		$this->assertSame( array( 25, 50 ), array_slice( $args, -2 ) );
		$this->assertSame( 'get_results', $this->db->calls[1][0] );
	}

	public function test_count_with_filters_binds_every_filter_value(): void {
		$real = self::REAL;
		$this->assertSame( 7, $real::count( self::hostile_filters() ) );

		$this->assertCount( 2, $this->db->calls );
		list( $kind, $template, $args ) = $this->db->calls[0];
		$this->assertSame( 'prepare', $kind );
		$this->assert_safe_template( $template, $args, 'SELECT COUNT(*) FROM wp_ai_site_connector_log WHERE ', '' );
		$this->assertContains( self::HOSTILE, $args );
		$this->assertSame( array( 'get_var', 'PREPARED:' . $template ), $this->db->calls[1] );
	}

	/** R58API-03: 0 is a real filter value, not "no filter". */
	public function test_zero_filter_values_keep_their_clause(): void {
		$real  = self::REAL;
		$cases = array(
			array( 'actor_user_id', 0, 'actor_user_id = %d', array( 0 ) ),
			array( 'actor_user_id', '0', 'actor_user_id = %d', array( 0 ) ),
			array( 'tool', '0', 'tool = %s', array( '0' ) ),
			array( 'action', '0', 'action = %s', array( '0' ) ),
			array( 'status', '0', 'status = %s', array( '0' ) ),
			array( 'search', '0', '(message LIKE %s OR summary LIKE %s OR tool LIKE %s OR action LIKE %s OR request_id = %s)', array( '%0%', '%0%', '%0%', '%0%', '0' ) ),
		);
		foreach ( $cases as list( $key, $value, $clause, $bound ) ) {
			$this->db->calls = array();
			$real::count( array( $key => $value ) );
			$this->assertSame( array( 'prepare', 'SELECT COUNT(*) FROM wp_ai_site_connector_log WHERE 1=1 AND ' . $clause, $bound ), $this->db->calls[0], $key . ' count' );

			$this->db->calls = array();
			$real::recent( 25, array( $key => $value ) );
			$this->assertSame( array( 'prepare', 'SELECT * FROM wp_ai_site_connector_log WHERE 1=1 AND ' . $clause . ' ORDER BY id DESC LIMIT %d OFFSET %d', array_merge( $bound, array( 25, 0 ) ) ), $this->db->calls[0], $key . ' recent' );
		}
	}

	/** The admin page passes '' for every filter left blank. */
	public function test_blank_and_null_filters_add_no_clause(): void {
		$real = self::REAL;
		foreach ( array( '', null ) as $blank ) {
			$this->db->calls = array();
			$real::count( array_fill_keys( array( 'action', 'tool', 'status', 'actor_user_id', 'search' ), $blank ) );
			$this->assertSame( array( array( 'get_var', 'SELECT COUNT(*) FROM wp_ai_site_connector_log' ) ), $this->db->calls );
		}
	}

	/** R58API-03: a slug filter that sanitises to nothing is refused before any query. */
	public function test_tool_query_refuses_slug_filters_that_sanitise_to_empty(): void {
		$real = self::REAL;
		foreach ( array( 'tool', 'action', 'status' ) as $key ) {
			$res = $real::tool_query( array( $key => '!!!' ) );
			$this->assertInstanceOf( \WP_Error::class, $res, $key );
			$this->assertSame( 'asc_invalid_param', $res->get_error_code(), $key );
			$this->assertSame( array( 'status' => 400, 'param' => $key ), $res->get_error_data(), $key );
		}
		$this->assertSame( array(), $this->db->calls, 'refused before any query' );
	}

	/** R62QA-05: strtotime() alone rolls 2026-02-31 over to March. */
	public function test_tool_query_refuses_impossible_since_and_until_dates(): void {
		$real = self::REAL;
		foreach ( array( 'since', 'until' ) as $key ) {
			foreach ( array( '2026-02-31', '2026-02-29 10:00:00', '2026-04-31T00:00:00Z', '2026-13-01', '2026-00-10' ) as $value ) {
				$res = $real::tool_query( array( $key => $value ) );
				$this->assertInstanceOf( \WP_Error::class, $res, $key . ' ' . $value );
				$this->assertSame( 'asc_audit_bad_time', $res->get_error_code(), $key . ' ' . $value );
			}
		}
		$this->assertSame( array(), $this->db->calls, 'refused before any query' );
	}

	public function test_time_filter_keeps_real_dates_and_relative_windows(): void {
		$real = self::REAL;
		$this->assertSame( '2028-02-29 00:00:00', $real::parse_time_filter( '2028-02-29' ) );
		$this->assertSame( '2026-01-31 12:05:06', $real::parse_time_filter( '2026-01-31T14:05:06+02:00' ) );
		$before = time() - DAY_IN_SECONDS;
		$window = strtotime( $real::parse_time_filter( '24h' ) . ' UTC' );
		$this->assertGreaterThanOrEqual( $before, $window );
		$this->assertLessThanOrEqual( time() - DAY_IN_SECONDS, $window );
	}

	public function test_count_without_filters_runs_one_fixed_query(): void {
		$real = self::REAL;
		$this->assertSame( 7, $real::count( array() ) );
		$this->assertSame(
			array( array( 'get_var', 'SELECT COUNT(*) FROM wp_ai_site_connector_log' ) ),
			$this->db->calls
		);
	}

	public function test_unescaped_db_parameter_ignores_carry_a_review_note(): void {
		$src   = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-audit-log.php' );
		$lines = explode( "\n", $src );
		$hits  = 0;
		foreach ( $lines as $i => $line ) {
			if ( false === strpos( $line, 'PluginCheck.Security.DirectDB.UnescapedDBParameter' ) ) {
				continue;
			}
			++$hits;
			$this->assertStringContainsString( ' -- ', $line, 'ignore on line ' . ( $i + 1 ) . ' needs a justification' );
			$context = implode( "\n", array_slice( $lines, max( 0, $i - 5 ), 5 ) );
			$this->assertStringContainsString( 'R5SEC-24 reviewed', $context, 'ignore on line ' . ( $i + 1 ) . ' needs the review note' );
		}
		$this->assertSame( 2, $hits, 'only recent() and count() may carry the reviewed ignore' );
	}
}
