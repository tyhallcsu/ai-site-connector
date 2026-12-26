<?php
/**
 * R22SEC-04: dry runs of update_content, edit_block, batch and
 * search_replace_content echo current post values (titles, diffs, block
 * markup), so they need the read_content tool permission. Real runs stay
 * gated by write_content only.
 *
 * R23QA-02: real runs check write_content before their conflict, no_op
 * and block answers. R23SEC-02: trash and media-metadata dry runs need
 * read_content too.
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

	/** @var bool Whether the write_content switch allows the caller. */
	public $write_on = true;

	/** @var string Status of the stub post. */
	public $status = 'draft';

	/** @var string Post type of the stub post. */
	public $type = 'post';

	/** @var string[] Tools require_permission() was asked about. */
	public $asked = array();

	private $previous_wpdb;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once __DIR__ . '/fixtures/class-wp-post-stub.php';
		foreach ( array( 'permissions', 'redirects', 'content-inventory', 'content-update', 'block-edit', 'content-search-replace', 'content-trash', 'content-batch', 'media' ) as $file ) {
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
			static function ( $id ) use ( $self ) {
				return new \WP_Post(
					array(
						'ID'                => (int) $id,
						'post_type'         => $self->type,
						'post_status'       => $self->status,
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
		$this->assert_tool_refused( $res, 'read_content' );
	}

	private function assert_tool_refused( $res, $tool ) {
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'rest_forbidden_tool', $res->get_error_code() );
		$this->assertSame( $tool, $res->get_error_data()['tool'] );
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

	public function test_update_real_run_checks_write_content_before_no_op_and_conflict_r23qa02(): void {
		$this->write_on = false;
		// Guessed values equal to the current ones: no no_op answer.
		$res = \AI_Site_Connector_Content_Update::update( 5, array( 'title' => 'Secret title' ), array( 'dry_run' => false ) );
		$this->assert_tool_refused( $res, 'write_content' );
		// A stale expected_modified_gmt: no 409 with current_modified_gmt.
		$res = \AI_Site_Connector_Content_Update::update(
			5,
			array( 'title' => 'x' ),
			array(
				'dry_run'               => false,
				'expected_modified_gmt' => '1999-01-01 00:00:00',
			)
		);
		$this->assert_tool_refused( $res, 'write_content' );
		$this->assertNotContains( 'read_content', $this->asked );
	}

	public function test_block_edit_real_run_checks_write_content_before_block_answers_r23qa02(): void {
		$this->write_on = false;
		WP_Mock::userFunction( 'has_blocks' )->andReturn( false );
		$args = array(
			'post_id'        => 5,
			'path'           => '0',
			'action'         => 'remove',
			'expected_block' => 'core/paragraph',
			'dry_run'        => false,
		);
		// Without the gate this would answer asc_not_block_content (or asc_block_mismatch with current_block).
		$this->assert_tool_refused( \AI_Site_Connector_Block_Edit::edit( $args ), 'write_content' );
	}

	public function test_trash_dry_run_needs_read_content_r23sec02(): void {
		WP_Mock::userFunction( 'get_the_title' )->andReturn( 'Secret title' );
		$this->status = 'trash';
		$this->assert_read_refused( \AI_Site_Connector_Content_Trash::run( 5, 'trash', true ) );
		$this->assert_read_refused( \AI_Site_Connector_Content_Trash::run( 5, 'restore', true ) );

		$this->read_on = true;
		$res           = \AI_Site_Connector_Content_Trash::run( 5, 'trash', true );
		$this->assertIsArray( $res );
		$this->assertSame( 'Secret title', $res['title'] );
	}

	public function test_trash_real_run_checks_write_content_before_no_op_r23sec02(): void {
		WP_Mock::userFunction( 'get_the_title' )->andReturn( 'Secret title' );
		$this->status   = 'trash';
		$this->write_on = false;
		$this->assert_tool_refused( \AI_Site_Connector_Content_Trash::run( 5, 'trash', false ), 'write_content' );
		$this->assertNotContains( 'read_content', $this->asked );
	}

	public function test_media_metadata_dry_run_needs_read_content_r23sec02(): void {
		$this->type = 'attachment';
		WP_Mock::userFunction( 'get_post_meta' )->andReturn( 'Secret alt' );
		WP_Mock::userFunction( 'sanitize_text_field' )->andReturnUsing(
			static function ( $v ) {
				return (string) $v;
			}
		);
		$args = array(
			'items' => array(
				array(
					'attachment_id' => 9,
					'alt_text'      => 'New alt',
				),
			),
		);
		$this->assert_read_refused( \AI_Site_Connector_Media::update_metadata( $args ) );

		$this->read_on = true;
		$res           = \AI_Site_Connector_Media::update_metadata( $args );
		$this->assertIsArray( $res );
		$this->assertSame( 'Secret alt', $res['items'][0]['diff']['alt_text']['before'] );
		$this->assertNotContains( 'upload_media', $this->asked, 'dry runs need no upload_media' );
	}

	/**
	 * Review r3 D3 (PR #427): a media-metadata real run with read_content
	 * and upload_media both off skips the new read gate (dry runs only) and
	 * checks upload_media only when an item would change, so guessing an
	 * attachment's current alt text answers no_op instead of a refusal:
	 * the R23QA-02 oracle the PR closed for update_content and trash.
	 */
	public function test_media_metadata_real_run_refused_before_no_op_review_r3_d3(): void {
		$self = $this;
		\Patchwork\redefine(
			'AI_Site_Connector_Permissions::require_permission',
			static function ( $tool ) use ( $self ) {
				$self->asked[] = $tool;
				if ( in_array( $tool, array( 'read_content', 'upload_media' ), true ) ) {
					return new \WP_Error( 'rest_forbidden_tool', 'Tool not enabled.', array( 'status' => 403, 'tool' => $tool ) );
				}
				return true;
			}
		);
		$this->type = 'attachment';
		WP_Mock::userFunction( 'get_post_meta' )->andReturn( 'Secret alt' );
		WP_Mock::userFunction( 'sanitize_text_field' )->andReturnUsing(
			static function ( $v ) {
				return (string) $v;
			}
		);
		$args = array(
			'items'   => array(
				array(
					'attachment_id' => 9,
					'alt_text'      => 'Secret alt',
				),
			),
			'dry_run' => false,
		);
		$res  = \AI_Site_Connector_Media::update_metadata( $args );
		$this->assertInstanceOf( \WP_Error::class, $res, 'a correct guess of the current alt text is confirmed as no_op: ' . json_encode( $res ) );
	}
}
