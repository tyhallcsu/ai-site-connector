<?php
/**
 * R24SEC-02 / R24API-01 / R24QA-03: rollback_content follows the
 * update_content gate model (R22SEC-04, R23QA-02). A dry run needs
 * read_content and a real run needs write_content before the snapshot is
 * loaded, so no conflict, no_op, field list or restore error reaches a
 * caller without them.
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
class ContentRollbackGateTest extends TestCase {

	/** @var bool Whether the read_content switch allows the caller. */
	public $read_on = false;

	/** @var bool Whether the write_content switch allows the caller. */
	public $write_on = false;

	/** @var string[] Tools require_permission() was asked about. */
	public $asked = array();

	/** @var int How often the snapshot was loaded. */
	public $loaded = 0;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once __DIR__ . '/fixtures/class-wp-post-stub.php';
		foreach ( array( 'permissions', 'redirects', 'content-inventory', 'content-update' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		$self = $this;
		\Patchwork\redefine(
			'AI_Site_Connector_Permissions::require_permission',
			static function ( $tool ) use ( $self ) {
				$self->asked[] = $tool;
				if ( ( 'read_content' === $tool && ! $self->read_on ) || ( 'write_content' === $tool && ! $self->write_on ) ) {
					return new \WP_Error( 'rest_forbidden_tool', 'Tool not enabled.', array( 'status' => 403, 'tool' => $tool ) );
				}
				return true;
			}
		);
		\Patchwork\redefine(
			'AI_Site_Connector_Content_Update::writable_post_types',
			static function () {
				return array( 'post' );
			}
		);
		// The title was edited after the update: a conflict naming the field.
		\Patchwork\redefine(
			'AI_Site_Connector_Content_Update::load_snapshot',
			static function () use ( $self ) {
				++$self->loaded;
				return array(
					'post_id'     => 5,
					'created_gmt' => '2026-01-01 00:00:00',
					'user_id'     => 3,
					'state'       => 'applied',
					'fields'      => array(
						'title' => array(
							'before_raw' => 'Old secret title',
							'after_raw'  => 'AI title',
						),
					),
				);
			}
		);
		\Patchwork\redefine(
			'AI_Site_Connector_Content_Update::read_field',
			static function () {
				return 'Edited since';
			}
		);
		WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 3 );
		WP_Mock::userFunction( 'get_post_type_object' )->andReturn( (object) array( 'public' => true, 'show_in_rest' => true ) );
		WP_Mock::userFunction( 'get_post' )->andReturnUsing(
			static function ( $id ) {
				return new \WP_Post(
					array(
						'ID'                => (int) $id,
						'post_type'         => 'post',
						'post_status'       => 'draft',
						'post_title'        => 'Edited since',
						'post_excerpt'      => '',
						'post_content'      => '',
						'post_modified_gmt' => '2026-01-01 00:00:00',
					)
				);
			}
		);
	}

	protected function tearDown(): void {
		\Patchwork\restoreAll();
		WP_Mock::tearDown();
	}

	private function assert_tool_refused( $res, $tool ) {
		$this->assertInstanceOf( \WP_Error::class, $res, 'state-derived answer leaked: ' . json_encode( $res ) );
		$this->assertSame( 'rest_forbidden_tool', $res->get_error_code() );
		$this->assertSame( $tool, $res->get_error_data()['tool'] );
	}

	public function test_dry_run_with_both_switches_off_is_refused_before_the_snapshot(): void {
		$this->assert_tool_refused( \AI_Site_Connector_Content_Update::rollback( 5, '20260101000000-abcdef', true ), 'read_content' );
		$this->assertSame( 0, $this->loaded );
	}

	public function test_real_run_with_both_switches_off_is_refused_before_the_snapshot(): void {
		$this->assert_tool_refused( \AI_Site_Connector_Content_Update::rollback( 5, '20260101000000-abcdef', false ), 'write_content' );
		$this->assertSame( 0, $this->loaded );
		$this->assertNotContains( 'read_content', $this->asked );
	}

	public function test_real_run_with_write_off_is_refused_even_with_read_on(): void {
		$this->read_on = true;
		$this->assert_tool_refused( \AI_Site_Connector_Content_Update::rollback( 5, '20260101000000-abcdef', false ), 'write_content' );
		$this->assertSame( 0, $this->loaded );
	}

	public function test_dry_run_with_read_on_still_reports_the_conflict(): void {
		$this->read_on = true;
		$res           = \AI_Site_Connector_Content_Update::rollback( 5, '20260101000000-abcdef', true );
		$this->assertIsArray( $res );
		$this->assertSame( 'conflict', $res['reason'] );
		$this->assertSame( array( 'title' ), $res['conflicts'] );
		$this->assertNotContains( 'write_content', $this->asked, 'dry runs need no write_content' );
	}

	public function test_real_run_with_write_on_reaches_the_conflict_check(): void {
		$this->write_on = true;
		$res            = \AI_Site_Connector_Content_Update::rollback( 5, '20260101000000-abcdef', false );
		$this->assertIsArray( $res );
		$this->assertSame( 'conflict', $res['reason'] );
		$this->assertNotContains( 'read_content', $this->asked, 'real runs need no read_content' );
	}
}
