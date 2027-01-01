<?php
/**
 * R42API-01: the expected_modified_gmt guard accepts the modified_gmt
 * formats the plugin's own read tools return (core REST "Y-m-d\TH:i:s"
 * from wp_get_post, "Y-m-d\TH:i:s\Z" from wp_resolve_url, the DB format
 * from wp_list_blocks), still refuses a stale value with 409, and refuses
 * an unparseable one with 400 asc_invalid_param instead of a false 409.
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
class ContentUpdateModifiedGmtR42api01Test extends TestCase {

	/** @var string Stored post_modified_gmt of the stub post. */
	public $modified_gmt = '2026-03-04 05:06:07';

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once __DIR__ . '/fixtures/class-wp-post-stub.php';
		foreach ( array( 'permissions', 'redirects', 'content-update' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		$self = $this;
		\Patchwork\redefine(
			'AI_Site_Connector_Permissions::require_permission',
			static function () {
				return true;
			}
		);
		\Patchwork\redefine(
			'AI_Site_Connector_Content_Update::writable_post_types',
			static function () {
				return array( 'post' );
			}
		);
		// Nothing to change: a guard that passes answers no_op.
		\Patchwork\redefine(
			'AI_Site_Connector_Content_Update::plan',
			static function () {
				return array();
			}
		);
		WP_Mock::userFunction( 'wp_parse_args' )->andReturnUsing(
			static function ( $args, $defaults ) {
				return array_merge( $defaults, $args );
			}
		);
		WP_Mock::userFunction( 'rest_sanitize_boolean' )->andReturnUsing(
			static function ( $v ) {
				return (bool) $v;
			}
		);
		// Same body as core's rest_parse_date() (without $force_utc).
		WP_Mock::userFunction( 'rest_parse_date' )->andReturnUsing(
			static function ( $date ) {
				$regex = '#^\d{4}-\d{2}-\d{2}[Tt ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}(?::\d{2})?)?$#';
				if ( ! preg_match( $regex, $date ) ) {
					return false;
				}
				return strtotime( $date );
			}
		);
		WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
		WP_Mock::userFunction( 'get_post' )->andReturnUsing(
			static function ( $id ) use ( $self ) {
				return new \WP_Post(
					array(
						'ID'                => (int) $id,
						'post_type'         => 'post',
						'post_status'       => 'draft',
						'post_modified_gmt' => $self->modified_gmt,
					)
				);
			}
		);
	}

	protected function tearDown(): void {
		\Patchwork\restoreAll();
		WP_Mock::tearDown();
	}

	private function update( $expected ) {
		return \AI_Site_Connector_Content_Update::update( 9, array( 'title' => 'x' ), array( 'expected_modified_gmt' => $expected ) );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public function matching_formats(): array {
		return array(
			'db format (wp_list_blocks)'        => array( '2026-03-04 05:06:07' ),
			'core REST (wp_get_post)'           => array( '2026-03-04T05:06:07' ),
			'wp_resolve_url Z'                  => array( '2026-03-04T05:06:07Z' ),
			'RFC 3339 +00:00'                   => array( '2026-03-04T05:06:07+00:00' ),
			'RFC 3339 other offset, same instant' => array( '2026-03-04T07:06:07+02:00' ),
			'surrounding whitespace'            => array( " 2026-03-04T05:06:07Z\n" ),
		);
	}

	/**
	 * @dataProvider matching_formats
	 */
	public function test_unchanged_post_passes_the_guard_in_every_read_format( string $expected ): void {
		$res = $this->update( $expected );
		$this->assertIsArray( $res, is_wp_error( $res ) ? $res->get_error_code() : '' );
		$this->assertSame( 'no_op', $res['reason'] );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public function stale_values(): array {
		return array(
			'db format'   => array( '2026-03-04 05:06:06' ),
			'core REST'   => array( '2026-03-04T05:06:08' ),
			'Z'           => array( '2025-03-04T05:06:07Z' ),
			'local +02 read as UTC' => array( '2026-03-04T05:06:07+02:00' ),
		);
	}

	/**
	 * @dataProvider stale_values
	 */
	public function test_stale_value_is_still_a_conflict( string $expected ): void {
		$res = $this->update( $expected );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_conflict', $res->get_error_code() );
		$this->assertSame( 409, $res->get_error_data()['status'] );
		$this->assertSame( '2026-03-04 05:06:07', $res->get_error_data()['current_modified_gmt'] );
	}

	/**
	 * @return array<string, array{mixed}>
	 */
	public function unparseable_values(): array {
		return array(
			'words'      => array( 'yesterday' ),
			'date only'  => array( '2026-03-04' ),
			'unix time'  => array( '1772600767' ),
			'impossible day (R62QA-02)' => array( '2026-02-31T05:06:07Z' ),
			'array'      => array( array( '2026-03-04 05:06:07' ) ),
		);
	}

	/**
	 * @dataProvider unparseable_values
	 *
	 * @param mixed $expected Caller value.
	 */
	public function test_unparseable_value_is_a_400_not_a_conflict( $expected ): void {
		$res = $this->update( $expected );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_invalid_param', $res->get_error_code() );
		$this->assertSame( 400, $res->get_error_data()['status'] );
		$this->assertSame( 'expected_modified_gmt', $res->get_error_data()['param'] );
	}

	public function test_zero_date_still_matches_exactly(): void {
		$this->modified_gmt = '0000-00-00 00:00:00';
		$res                = $this->update( '0000-00-00 00:00:00' );
		$this->assertIsArray( $res );
		$this->assertSame( 'no_op', $res['reason'] );
	}

	/**
	 * A new draft stores a zero post_modified_gmt. Site in Europe/Berlin,
	 * post_modified 2026-01-01 00:00:00 (UTC+1 then), read in summer (UTC+2):
	 * wp_resolve_url says 2025-12-31T23:00:00Z, core REST 2025-12-31T22:00:00.
	 */
	public function test_zero_date_matches_what_either_read_tool_derives(): void {
		$this->modified_gmt = '0000-00-00 00:00:00';
		WP_Mock::userFunction( 'get_gmt_from_date' )->andReturn( '2025-12-31 23:00:00' );
		WP_Mock::userFunction( 'get_option' )->with( 'gmt_offset' )->andReturn( '2' );
		foreach ( array( '2025-12-31T23:00:00Z', '2025-12-31T22:00:00' ) as $read ) {
			$res = $this->update( $read );
			$this->assertIsArray( $res, $read . ': ' . ( is_wp_error( $res ) ? $res->get_error_code() : '' ) );
			$this->assertSame( 'no_op', $res['reason'] );
		}
		$stale = $this->update( '2025-12-31T21:59:59Z' );
		$this->assertInstanceOf( \WP_Error::class, $stale );
		$this->assertSame( 'asc_conflict', $stale->get_error_code() );
	}
}
