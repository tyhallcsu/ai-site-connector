<?php
/**
 * R18SEC-01: export_page_content and acf_fields refuse post types outside
 * the content inventory allowlist with the same 404 as an unknown id.
 * R18API-01: recent-changes rejects an unparseable since with a 400
 * instead of dropping the filter and echoing it back.
 * R61API-02: a since or modified_after/before without a full date, such as
 * a bare year strtotime() reads as a time today, is a 400 too.
 *
 * Runs in separate processes: mocking get_field_objects() defines it,
 * which would make ACF look active to every later test.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class ExportR18Test extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'params', 'content-inventory', 'export', 'integrations' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
	}

	protected function tearDown(): void {
		\Patchwork\restoreAll();
		WP_Mock::tearDown();
	}

	/**
	 * Mock a post of $type with id 12 and a site where post and page are
	 * the inventory types (user_request has show_ui false in core).
	 */
	private static function mock_post( $type ) {
		WP_Mock::userFunction( 'get_post' )->andReturn(
			(object) array(
				'ID'         => 12,
				'post_type'  => $type,
				'post_title' => 'requester@example.com',
			)
		);
		WP_Mock::userFunction( 'get_post_types' )->andReturn(
			array(
				'post' => 'post',
				'page' => 'page',
			)
		);
	}

	private static function assert_not_found( $res ) {
		self::assertInstanceOf( \WP_Error::class, $res );
		self::assertSame( 'rest_post_invalid_id', $res->get_error_code() );
		$data = $res->get_error_data();
		self::assertSame( 404, $data['status'] );
	}

	public function test_page_content_refuses_privacy_request_like_an_unknown_id(): void {
		self::mock_post( 'user_request' );
		// An editor can edit_post a user_request through map_meta_cap.
		WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
		self::assert_not_found( \AI_Site_Connector_Export::page_content( 12 ) );
	}

	public function test_page_content_still_checks_edit_post_for_allowed_types(): void {
		self::mock_post( 'page' );
		WP_Mock::userFunction( 'current_user_can' )->andReturn( false );
		$res = \AI_Site_Connector_Export::page_content( 12 );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'rest_forbidden', $res->get_error_code() );
	}

	public function test_acf_fields_refuses_privacy_request_like_an_unknown_id(): void {
		WP_Mock::userFunction( 'get_field_objects' )->andReturn( array() );
		self::mock_post( 'user_request' );
		WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
		self::assert_not_found( \AI_Site_Connector_Integrations::acf_fields( 12 ) );
	}

	public function test_acf_fields_reads_allowed_types(): void {
		WP_Mock::userFunction( 'get_field_objects' )->andReturn( array() );
		self::mock_post( 'post' );
		WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
		$res = \AI_Site_Connector_Integrations::acf_fields( 12 );
		$this->assertIsArray( $res );
		$this->assertSame( 12, $res['post_id'] );
	}

	/** @dataProvider provide_bad_dates */
	public function test_recent_changes_rejects_unparseable_since( string $since ): void {
		self::mock_service_args();
		WP_Mock::userFunction( 'get_posts' )->never();
		$res = \AI_Site_Connector_Export::recent_changes( array( 'since' => $since ) );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'rest_invalid_param', $res->get_error_code() );
		$data = $res->get_error_data();
		$this->assertSame( 400, $data['status'] );
		$this->assertSame( 'since', $data['param'] );
	}

	/** @dataProvider provide_bad_dates */
	public function test_inventory_rejects_a_date_without_year_month_and_day( string $value ): void {
		self::mock_service_args();
		WP_Mock::userFunction( 'get_post_stati' )->andReturn( array( 'publish' => 'publish' ) );
		foreach ( array( 'modified_after', 'modified_before' ) as $param ) {
			$res = \AI_Site_Connector_Content_Inventory::query( array( $param => $value ) );
			$this->assertInstanceOf( \WP_Error::class, $res );
			$this->assertSame( array( 'status' => 400, 'param' => $param ), $res->get_error_data() );
		}
	}

	public static function provide_bad_dates(): array {
		return array(
			'words'           => array( 'not-a-date-xyz' ),
			'bare year'       => array( '2026' ),
			'year and month'  => array( '2026-01' ),
			'time only'       => array( '20:26' ),
			'audit shorthand' => array( '24h' ),
			'impossible date' => array( '2026-02-31' ),
			'trailing year'   => array( '2026-01-31 2026' ),
		);
	}

	/** @dataProvider provide_full_dates */
	public function test_full_dates_parse_to_utc( string $value, string $expected ): void {
		$this->assertSame( $expected, \AI_Site_Connector_Content_Inventory::parse_full_date( $value ) );
	}

	public static function provide_full_dates(): array {
		return array(
			'date'   => array( ' 2026-01-31 ', '2026-01-31 00:00:00' ),
			'mysql'  => array( '2026-01-31 14:05:06', '2026-01-31 14:05:06' ),
			'zulu'   => array( '2026-01-31T14:05:06Z', '2026-01-31 14:05:06' ),
			'offset' => array( '2026-01-31T14:05:06-07:00', '2026-01-31 21:05:06' ),
			'millis' => array( '2026-01-31T14:05:06.000Z', '2026-01-31 14:05:06' ),
		);
	}

	private static function mock_service_args(): void {
		WP_Mock::userFunction( 'get_post_types' )->andReturn(
			array(
				'post' => 'post',
				'page' => 'page',
			)
		);
		WP_Mock::userFunction( 'wp_parse_args' )->andReturnUsing(
			function ( $args, $defaults ) {
				return array_merge( $defaults, $args );
			}
		);
		WP_Mock::userFunction( 'sanitize_key' )->andReturnArg( 0 );
	}
}
