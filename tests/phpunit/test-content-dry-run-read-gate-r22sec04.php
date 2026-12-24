<?php
/**
 * R22SEC-04: dry runs of update_content, edit_block, batch and
 * search_replace_content echo current post values (titles, diffs, block
 * markup), so they need the read_content tool permission. Real runs stay
 * gated by write_content only.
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
class ContentDryRunReadGateR22sec04Test extends TestCase {

	/** @var bool Whether the read_content switch allows the caller. */
	public $read_on = false;

	/** @var string[] Tools require_permission() was asked about. */
	public $asked = array();

	private $previous_wpdb;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once __DIR__ . '/fixtures/class-wp-post-stub.php';
		foreach ( array( 'permissions', 'redirects', 'content-inventory', 'content-update', 'block-edit', 'content-search-replace' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		$self = $this;
		\Patchwork\redefine(
			'AI_Site_Connector_Permissions::require_permission',
			static function ( $tool ) use ( $self ) {
				$self->asked[] = $tool;
				if ( 'read_content' === $tool && ! $self->read_on ) {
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
		// No changes planned: the response is a no_op that still echoes state.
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
		WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 3 );
		WP_Mock::userFunction( 'get_post' )->andReturnUsing(
			static function ( $id ) {
				return new \WP_Post(
					array(
						'ID'                => (int) $id,
						'post_type'         => 'post',
						'post_status'       => 'draft',
						'post_title'        => 'Secret title',
						'post_excerpt'      => '',
						'post_content'      => 'secret-codeword inside',
						'post_modified_gmt' => '2026-01-01 00:00:00',
					)
				);
			}
		);
		$this->previous_wpdb    = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']        = \Mockery::mock();
		$GLOBALS['wpdb']->posts = 'wp_posts';
		$GLOBALS['wpdb']->shouldReceive( 'esc_like' )->andReturnUsing(
			static function ( $v ) {
				return $v;
			}
		);
		$GLOBALS['wpdb']->shouldReceive( 'prepare' )->andReturnUsing(
			static function ( $q ) {
				return $q;
			}
		);
		$GLOBALS['wpdb']->shouldReceive( 'get_col' )->andReturn( array() );
		WP_Mock::userFunction( 'get_post_type_object' )->andReturn( (object) array( 'public' => true, 'show_in_rest' => true ) );
		WP_Mock::userFunction( 'wp_list_pluck' )->andReturnUsing(
			static function ( $list, $field ) {
				return array_column( $list, $field );
			}
		);
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->previous_wpdb;
		\Patchwork\restoreAll();
		WP_Mock::tearDown();
	}

	private function assert_read_refused( $res ) {
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'rest_forbidden_tool', $res->get_error_code() );
		$this->assertSame( 'read_content', $res->get_error_data()['tool'] );
	}

	public function test_update_dry_run_needs_read_content(): void {
		$res = \AI_Site_Connector_Content_Update::update( 5, array( 'title' => 'Secret title' ) );
		$this->assert_read_refused( $res );

		$this->read_on = true;
		$res           = \AI_Site_Connector_Content_Update::update( 5, array( 'title' => 'Secret title' ) );
		$this->assertIsArray( $res );
		$this->assertSame( 'no_op', $res['reason'] );
	}

	public function test_update_real_run_does_not_need_read_content(): void {
		$res = \AI_Site_Connector_Content_Update::update( 5, array( 'title' => 'Secret title' ), array( 'dry_run' => false ) );
		$this->assertIsArray( $res );
		$this->assertNotContains( 'read_content', $this->asked );
	}

	public function test_block_edit_dry_run_needs_read_content_before_reading_the_post(): void {
		$args = array(
			'post_id' => 5,
			'path'    => '0',
			'action'  => 'remove',
		);
		$this->assert_read_refused( \AI_Site_Connector_Block_Edit::edit( $args ) );

		// A real run is not refused by the read gate (it stops later: no blocks).
		WP_Mock::userFunction( 'has_blocks' )->andReturn( false );
		$this->asked = array();
		$res = \AI_Site_Connector_Block_Edit::edit( array_merge( $args, array( 'dry_run' => false ) ) );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_not_block_content', $res->get_error_code() );
		$this->assertNotContains( 'read_content', $this->asked );
	}

	public function test_search_replace_dry_run_needs_read_content(): void {
		$args = array(
			'search'  => 'secret-codeword',
			'replace' => 'x',
		);
		$this->assert_read_refused( \AI_Site_Connector_Content_Search_Replace::run( $args ) );

		$this->read_on = true;
		$res           = \AI_Site_Connector_Content_Search_Replace::run( $args );
		$this->assertIsArray( $res );
		$this->assertSame( 'no_matches', $res['reason'] );
	}

	public function test_search_replace_real_run_is_not_refused_by_the_read_gate(): void {
		$res = \AI_Site_Connector_Content_Search_Replace::run(
			array(
				'search'  => 'secret-codeword',
				'replace' => 'x',
				'dry_run' => false,
			)
		);
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_plan_token_required', $res->get_error_code() );
		$this->assertNotContains( 'read_content', $this->asked );
	}
}
