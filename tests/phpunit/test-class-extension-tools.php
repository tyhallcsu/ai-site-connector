<?php
/**
 * Extension tools without WordPress: block-tree edits (FEAT-28), the
 * all-or-report batch flow (FEAT-25), ACF value redaction and product rows
 * (API-26), and the conditional catalog entries. WordPress behaviour
 * (parse/serialize, real writes, multisite) is covered in
 * tests/integration/test-extension-tools.php and tests/multisite/network-sites.php.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class ExtensionToolsTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'content-update', 'content-batch', 'block-edit', 'integrations', 'network', 'extension-tools', 'rest-controller', 'mcp-server' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
	}

	protected function tearDown(): void {
		\Patchwork\restoreAll();
		WP_Mock::tearDown();
	}

	// --- FEAT-28: block tree edits ------------------------------------------

	private static function block( $name, $html, array $inner = array(), $content = null ) {
		return array(
			'blockName'    => $name,
			'attrs'        => array(),
			'innerBlocks'  => $inner,
			'innerHTML'    => $html,
			'innerContent' => null === $content ? array( $html ) : $content,
		);
	}

	private static function gap() {
		return self::block( null, "\n\n" );
	}

	/** Top level: p0, gap, columns(colA, colB), gap, p2. */
	private static function tree() {
		$col_a   = self::block( 'core/column', '<div>A</div>' );
		$col_b   = self::block( 'core/column', '<div>B</div>' );
		$columns = self::block( 'core/columns', '<div></div>', array( $col_a, $col_b ), array( '<div>', null, "\n", null, '</div>' ) );
		return array( self::block( 'core/paragraph', '<p>Zero</p>' ), self::gap(), $columns, self::gap(), self::block( 'core/paragraph', '<p>Two</p>' ) );
	}

	public function test_paths_parse_and_reject_garbage(): void {
		$this->assertSame( array( 2, 0, 1 ), \AI_Site_Connector_Block_Edit::parse_path( '2.0.1' ) );
		foreach ( array( '', 'a', '1..2', '-1', '1.', str_repeat( '1.', 10 ) . '1' ) as $bad ) {
			$this->assertInstanceOf( \WP_Error::class, \AI_Site_Connector_Block_Edit::parse_path( $bad ), var_export( $bad, true ) );
		}
	}

	public function test_whitespace_between_blocks_is_not_addressable(): void {
		$this->assertSame( array( 0, 2, 4 ), \AI_Site_Connector_Block_Edit::addressable( self::tree() ) );
	}

	public function test_replace_top_level_block_changes_only_that_block(): void {
		$new = array( self::block( 'core/heading', '<h2>New</h2>' ) );
		list( $out, $target ) = \AI_Site_Connector_Block_Edit::apply( self::tree(), array( 2 ), 'replace', $new );
		$this->assertSame( 'core/paragraph', $target['blockName'] );
		$this->assertSame( '<p>Two</p>', $target['innerHTML'] );
		$this->assertCount( 5, $out );
		$this->assertSame( 'core/heading', $out[4]['blockName'] );
		$this->assertSame( self::tree()[0], $out[0] );
		$this->assertSame( self::tree()[2], $out[2] );
	}

	public function test_insert_and_remove_top_level_keep_separators(): void {
		$new = array( self::block( 'core/heading', '<h2>H</h2>' ) );
		list( $after ) = \AI_Site_Connector_Block_Edit::apply( self::tree(), array( 0 ), 'insert_after', $new );
		$this->assertSame( array( 'core/paragraph', null, 'core/heading', null, 'core/columns', null, 'core/paragraph' ), array_column( $after, 'blockName' ) );
		list( $before ) = \AI_Site_Connector_Block_Edit::apply( self::tree(), array( 0 ), 'insert_before', $new );
		$this->assertSame( array( 'core/heading', null, 'core/paragraph', null, 'core/columns', null, 'core/paragraph' ), array_column( $before, 'blockName' ) );
		list( $removed, $target ) = \AI_Site_Connector_Block_Edit::apply( self::tree(), array( 1 ), 'remove', array() );
		$this->assertSame( 'core/columns', $target['blockName'] );
		$this->assertSame( array( 'core/paragraph', null, 'core/paragraph' ), array_column( $removed, 'blockName' ) );
		list( $last ) = \AI_Site_Connector_Block_Edit::apply( self::tree(), array( 2 ), 'remove', array() );
		$this->assertSame( array( 'core/paragraph', null, 'core/columns' ), array_column( $last, 'blockName' ) );
	}

	public function test_inner_edits_keep_inner_content_placeholders_in_step(): void {
		$new = array( self::block( 'core/column', '<div>N</div>' ), self::block( 'core/column', '<div>M</div>' ) );
		list( $out, $target ) = \AI_Site_Connector_Block_Edit::apply( self::tree(), array( 1, 0 ), 'insert_after', $new );
		$this->assertSame( '<div>A</div>', $target['innerHTML'] );
		$columns = $out[2];
		$this->assertSame( array( '<div>A</div>', '<div>N</div>', '<div>M</div>', '<div>B</div>' ), array_column( $columns['innerBlocks'], 'innerHTML' ) );
		$this->assertSame( array( '<div>', null, null, null, "\n", null, '</div>' ), $columns['innerContent'] );
		$this->assertCount( count( $columns['innerBlocks'] ), array_filter( $columns['innerContent'], 'is_null' ) );

		list( $out ) = \AI_Site_Connector_Block_Edit::apply( self::tree(), array( 1, 1 ), 'remove', array() );
		$this->assertSame( array( '<div>A</div>' ), array_column( $out[2]['innerBlocks'], 'innerHTML' ) );
		$this->assertSame( array( '<div>', null, "\n", '</div>' ), $out[2]['innerContent'] );

		list( $out ) = \AI_Site_Connector_Block_Edit::apply( self::tree(), array( 1, 1 ), 'replace', array( $new[0] ) );
		$this->assertSame( array( '<div>A</div>', '<div>N</div>' ), array_column( $out[2]['innerBlocks'], 'innerHTML' ) );
		$this->assertSame( self::tree()[2]['innerContent'], $out[2]['innerContent'] );
	}

	public function test_missing_paths_are_404(): void {
		foreach ( array( array( 3 ), array( 1, 2 ), array( 0, 0 ), array( 1, 0, 0 ) ) as $path ) {
			$res = \AI_Site_Connector_Block_Edit::apply( self::tree(), $path, 'replace', array( self::gap() ) );
			$this->assertInstanceOf( \WP_Error::class, $res, implode( '.', $path ) );
			$this->assertSame( 'asc_block_not_found', $res->get_error_code() );
			$this->assertSame( 404, $res->get_error_data()['status'] );
		}
	}

	/**
	 * R60API-06: the before/after echo is cut on a character boundary.
	 */
	public function test_edit_echo_is_cut_on_a_utf8_character_boundary(): void {
		$limit = \AI_Site_Connector_Block_Edit::MAX_ECHO_BYTES;
		// One ASCII byte, then 3-byte characters: the byte limit is mid-character.
		$old  = 'a' . str_repeat( '€', 8000 );
		$new  = 'b' . str_repeat( '€', 8000 );
		$post = (object) array(
			'ID'           => 42,
			'post_content' => $old,
		);
		\Patchwork\redefine(
			'AI_Site_Connector_Content_Update::read_gate',
			static function () {
				return true;
			}
		);
		\Patchwork\redefine(
			'AI_Site_Connector_Content_Update::update',
			static function () {
				return array( 'snapshot_id' => 'test-snapshot' );
			}
		);
		WP_Mock::userFunction( 'wp_parse_args' )->andReturnUsing(
			static function ( $args, $defaults ) {
				return array_merge( $defaults, $args );
			}
		);
		WP_Mock::userFunction( 'rest_sanitize_boolean', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'get_post', array( 'return' => $post ) );
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
		WP_Mock::userFunction( 'has_blocks', array( 'return' => true ) );
		WP_Mock::userFunction( 'parse_blocks' )->andReturnUsing(
			static function ( $content ) {
				return array( self::block( 'core/paragraph', $content ) );
			}
		);
		WP_Mock::userFunction( 'serialize_block' )->andReturnUsing(
			static function ( $block ) {
				return $block['innerHTML'];
			}
		);
		WP_Mock::userFunction( 'serialize_blocks' )->andReturnUsing(
			static function ( $blocks ) {
				return implode( '', array_column( $blocks, 'innerHTML' ) );
			}
		);

		$res = \AI_Site_Connector_Block_Edit::edit(
			array(
				'post_id' => 42,
				'path'    => '0',
				'block'   => $new,
			)
		);
		$this->assertIsArray( $res );
		$kept = str_repeat( '€', intdiv( $limit - 1, 3 ) );
		$this->assertSame( 'a' . $kept . "\n[truncated]", $res['block_edit']['before'] );
		$this->assertSame( 'b' . $kept . "\n[truncated]", $res['block_edit']['after'] );
		$this->assertNotFalse( json_encode( $res ), 'the response stays JSON-encodable, snapshot_id included' );
	}

	// --- FEAT-25: batch updates ---------------------------------------------

	/** @var array[] Calls to Content_Update::update. */
	private $updates = array();

	/** @var array[] Calls to Content_Update::rollback. */
	private $rollbacks = array();

	/**
	 * Fake Content_Update: post 13 is invalid; post $fail_on fails to write.
	 */
	private function fake_updates( $fail_on = 0 ) {
		$this->updates   = array();
		$this->rollbacks = array();
		$self            = $this;
		\Patchwork\redefine(
			'AI_Site_Connector_Content_Update::update',
			function ( $post_id, array $changes, $args = array() ) use ( $self, $fail_on ) {
				$self->updates[] = array( $post_id, (bool) $args['dry_run'], (string) $args['expected_modified_gmt'] );
				if ( 13 === (int) $post_id ) {
					return new \WP_Error( 'asc_forbidden_post', 'You cannot edit this post.', array( 'status' => 403 ) );
				}
				if ( ! $args['dry_run'] && (int) $post_id === $fail_on ) {
					return array( 'applied' => false, 'reason' => 'write_failed', 'post_id' => $post_id, 'snapshot_id' => 's' . $post_id );
				}
				return array(
					'applied'     => ! $args['dry_run'],
					'dry_run'     => (bool) $args['dry_run'],
					'post_id'     => $post_id,
					'reason'      => $args['dry_run'] ? 'dry_run' : 'ok',
					'diff'        => array( 'excerpt' => array( 'before' => 'a', 'after' => 'b' ) ),
					'snapshot_id' => $args['dry_run'] ? '' : 'snap-' . $post_id,
				);
			}
		);
		\Patchwork\redefine(
			'AI_Site_Connector_Content_Update::rollback',
			function ( $post_id, $snapshot_id, $dry_run = true ) use ( $self ) {
				$self->rollbacks[] = array( $post_id, $snapshot_id, $dry_run );
				return array( 'applied' => true, 'reason' => 'ok' );
			}
		);
		\Patchwork\redefine(
			'AI_Site_Connector_Permissions::require_permission',
			function () {
				return true;
			}
		);
		WP_Mock::userFunction( 'rest_sanitize_boolean' )->andReturnUsing(
			function ( $v ) {
				return (bool) $v;
			}
		);
		WP_Mock::userFunction( 'get_post_field' )->andReturnUsing(
			function ( $field, $id ) {
				return '2030-01-01 00:00:0' . ( (int) $id % 10 );
			}
		);
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 7 );
		WP_Mock::userFunction( 'get_current_blog_id' )->andReturn( 1 );
		WP_Mock::userFunction( 'wp_salt' )->andReturn( 'TEST_FAKE_SALT' );
	}

	private static function items( array $ids ) {
		$out = array();
		foreach ( $ids as $id ) {
			$out[] = array( 'post_id' => $id, 'changes' => array( 'excerpt' => 'b' ) );
		}
		return $out;
	}

	public function test_batch_items_are_validated(): void {
		$cases = array(
			'empty'     => array(),
			'not list'  => array( 'a' => array( 'post_id' => 1, 'changes' => array( 'title' => 'x' ) ) ),
			'no id'     => array( array( 'changes' => array( 'title' => 'x' ) ) ),
			'no change' => array( array( 'post_id' => 1, 'changes' => array() ) ),
			'duplicate' => self::items( array( 4, 4 ) ),
			'too many'  => self::items( range( 1, \AI_Site_Connector_Content_Batch::MAX_ITEMS + 1 ) ),
		);
		foreach ( $cases as $label => $items ) {
			$res = \AI_Site_Connector_Content_Batch::normalise( $items );
			$this->assertInstanceOf( \WP_Error::class, $res, $label );
			$this->assertSame( 'asc_batch_items', $res->get_error_code(), $label );
		}
	}

	public function test_batch_items_refuse_unknown_keys_instead_of_dropping_them(): void {
		// R41API-01: a mistyped guard used to be dropped, so the item ran unguarded.
		$res = \AI_Site_Connector_Content_Batch::normalise(
			array(
				array( 'post_id' => 4, 'changes' => array( 'excerpt' => 'b' ) ),
				array( 'post_id' => 5, 'changes' => array( 'excerpt' => 'b' ), 'expected_modified' => '2001-01-01 00:00:00', 'note' => 'x' ),
			)
		);
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_batch_items', $res->get_error_code() );
		$this->assertStringStartsWith( 'items[1]: unknown field(s) expected_modified,note;', $res->get_error_message() );

		$ok = \AI_Site_Connector_Content_Batch::normalise(
			array(
				array( 'post_id' => 4, 'changes' => array( 'excerpt' => 'b' ), 'expected_modified_gmt' => '2001-01-01 00:00:00' ),
				array( 'post_id' => 5, 'changes' => array( 'excerpt' => 'b' ), 'expected_modified' => null ),
			)
		);
		$this->assertIsArray( $ok, 'declared keys pass; null means not given, as in MCP' );
		$this->assertSame( '2001-01-01 00:00:00', $ok[0]['expected_modified_gmt'] );
	}

	public function test_batch_items_refuse_a_wrong_typed_guard_or_post_id(): void {
		// R43QA-01: a non-string guard became '' (no guard), and is_numeric()
		// let '12.9' target post 12 and '1e3' post 1000.
		$guards = array(
			'false'  => false,
			'true'   => true,
			'int'    => 20300101,
			'list'   => array( '2030-01-01 00:00:00' ),
			'object' => array( 'gmt' => '2030-01-01 00:00:00' ),
		);
		foreach ( $guards as $label => $guard ) {
			$res = \AI_Site_Connector_Content_Batch::normalise(
				array(
					array( 'post_id' => 4, 'changes' => array( 'excerpt' => 'b' ) ),
					array( 'post_id' => 5, 'changes' => array( 'excerpt' => 'b' ), 'expected_modified_gmt' => $guard ),
				)
			);
			$this->assertInstanceOf( \WP_Error::class, $res, $label );
			$this->assertSame( 'asc_batch_items', $res->get_error_code(), $label );
			$this->assertSame( 'items[1].expected_modified_gmt must be a string.', $res->get_error_message(), $label );
		}

		foreach ( array( '12.9', '1e3', ' 12', '12abc', '-4', '+7', 12.9, true, array( 12 ) ) as $id ) {
			$res = \AI_Site_Connector_Content_Batch::normalise( array( array( 'post_id' => $id, 'changes' => array( 'excerpt' => 'b' ) ) ) );
			$this->assertInstanceOf( \WP_Error::class, $res, var_export( $id, true ) );
			$this->assertSame( 'items[0].post_id must be a positive integer.', $res->get_error_message(), var_export( $id, true ) );
		}

		$ok = \AI_Site_Connector_Content_Batch::normalise(
			array(
				array( 'post_id' => 4, 'changes' => array( 'excerpt' => 'b' ) ),
				array( 'post_id' => '5', 'changes' => array( 'excerpt' => 'b' ), 'expected_modified_gmt' => null ),
				array( 'post_id' => 6.0, 'changes' => array( 'excerpt' => 'b' ), 'expected_modified_gmt' => '' ),
			)
		);
		$this->assertIsArray( $ok, 'an int, a digit string or a whole float id; a null or string guard' );
		$this->assertSame( array( 4, 5, 6 ), array_column( $ok, 'post_id' ) );
		$this->assertSame( array( '', '', '' ), array_column( $ok, 'expected_modified_gmt' ) );
	}

	public function test_batch_dry_run_returns_a_token_only_when_every_item_is_valid(): void {
		$this->fake_updates();
		$ok = \AI_Site_Connector_Content_Batch::run( array( 'items' => self::items( array( 4, 5 ) ) ) );
		$this->assertSame( 'dry_run', $ok['reason'] );
		$this->assertSame( 2, $ok['valid'] );
		$this->assertNotSame( '', $ok['plan_token'] );
		$this->assertFalse( $ok['applied'] );

		$bad = \AI_Site_Connector_Content_Batch::run( array( 'items' => self::items( array( 4, 13, 5 ) ) ) );
		$this->assertSame( 'invalid_items', $bad['reason'] );
		$this->assertSame( '', $bad['plan_token'] );
		$this->assertSame( 'asc_forbidden_post', $bad['items'][1]['error']['code'] );
		$this->assertSame( 'ok', $bad['items'][0]['status'] );

		// Applying a batch with an invalid item writes nothing.
		$this->updates = array();
		$real          = \AI_Site_Connector_Content_Batch::run( array( 'items' => self::items( array( 4, 13 ) ), 'dry_run' => false, 'plan_token' => 'x' ) );
		$this->assertSame( 'invalid_items', $real['reason'] );
		$this->assertSame( array(), array_filter( array_column( $this->updates, 1 ), function ( $dry ) {
			return ! $dry;
		} ), 'no real write' );
	}

	public function test_batch_apply_needs_the_matching_plan_token(): void {
		$this->fake_updates();
		$missing = \AI_Site_Connector_Content_Batch::run( array( 'items' => self::items( array( 4 ) ), 'dry_run' => false ) );
		$this->assertSame( 'asc_plan_token_required', $missing->get_error_code() );

		$dry   = \AI_Site_Connector_Content_Batch::run( array( 'items' => self::items( array( 4, 5 ) ) ) );
		$other = \AI_Site_Connector_Content_Batch::run( array( 'items' => self::items( array( 4, 6 ) ), 'dry_run' => false, 'plan_token' => $dry['plan_token'] ) );
		$this->assertSame( 'asc_plan_changed', $other->get_error_code() );
		$this->assertSame( 409, $other->get_error_data()['status'] );

		$this->updates = array();
		$applied       = \AI_Site_Connector_Content_Batch::run( array( 'items' => self::items( array( 4, 5 ) ), 'dry_run' => false, 'plan_token' => $dry['plan_token'] ) );
		$this->assertSame( 'ok', $applied['reason'] );
		$this->assertTrue( $applied['applied'] );
		$this->assertSame( 2, $applied['changed'] );
		$this->assertSame( array( 'snap-4', 'snap-5' ), array_column( $applied['items'], 'snapshot_id' ) );
		// Each real write is pinned to the version reviewed in the dry run.
		$writes = array_values( array_filter( $this->updates, function ( $u ) {
			return ! $u[1];
		} ) );
		$this->assertSame( array( array( 4, false, '2030-01-01 00:00:04' ), array( 5, false, '2030-01-01 00:00:05' ) ), $writes );
	}

	public function test_batch_token_binds_the_reviewed_values(): void {
		$this->fake_updates();
		$dry = \AI_Site_Connector_Content_Batch::run( array( 'items' => self::items( array( 4 ) ) ) );
		// Same post, same modified second, but its current value changed.
		\Patchwork\redefine(
			'AI_Site_Connector_Content_Update::update',
			function ( $post_id, array $changes, $args = array() ) {
				return array( 'applied' => false, 'post_id' => $post_id, 'reason' => 'dry_run', 'diff' => array( 'excerpt' => array( 'before' => 'edited meanwhile', 'after' => 'b' ) ), 'snapshot_id' => '' );
			}
		);
		$res = \AI_Site_Connector_Content_Batch::run( array( 'items' => self::items( array( 4 ) ), 'dry_run' => false, 'plan_token' => $dry['plan_token'] ) );
		$this->assertSame( 'asc_plan_changed', $res->get_error_code() );
	}

	public function test_batch_write_failure_rolls_back_earlier_items(): void {
		$this->fake_updates( 6 );
		$items = self::items( array( 4, 5, 6, 7 ) );
		$dry   = \AI_Site_Connector_Content_Batch::run( array( 'items' => $items ) );
		$res   = \AI_Site_Connector_Content_Batch::run( array( 'items' => $items, 'dry_run' => false, 'plan_token' => $dry['plan_token'] ) );
		$this->assertFalse( $res['applied'] );
		$this->assertSame( 'failed_rolled_back', $res['reason'] );
		$this->assertSame( 2, $res['failed_index'] );
		$this->assertSame( array( array( 5, 'snap-5', false ), array( 4, 'snap-4', false ) ), $this->rollbacks, 'newest first' );
		$this->assertTrue( $res['items'][0]['rolled_back'] );
		$this->assertSame( 'not_attempted', $res['items'][3]['status'] );
		$this->assertSame( 0, $res['changed'] );
	}

	// --- API-26: ACF and WooCommerce ----------------------------------------

	public function test_acf_password_fields_and_user_emails_are_never_returned(): void {
		$top = \AI_Site_Connector_Integrations::field_row( array( 'name' => 'api_pass', 'label' => 'Pass', 'type' => 'password', 'key' => 'field_1', 'value' => 'TEST_FAKE_KEY' ) );
		$this->assertNull( $top['value'] );
		$this->assertTrue( $top['redacted'] );

		$group = \AI_Site_Connector_Integrations::field_row(
			array(
				'name'       => 'settings',
				'type'       => 'repeater',
				'key'        => 'field_2',
				'sub_fields' => array(
					array( 'name' => 'label', 'key' => 'field_3', 'type' => 'text' ),
					array( 'name' => 'secret', 'key' => 'field_4', 'type' => 'password' ),
				),
				'value'      => array(
					array( 'label' => 'One', 'secret' => 'TEST_FAKE_KEY', 'field_4' => 'TEST_FAKE_KEY' ),
					array( 'label' => 'Owner', 'user' => array( 'ID' => 3, 'display_name' => 'Ann', 'user_email' => 'ann@example.com' ) ),
				),
			)
		);
		$json = json_encode( $group );
		$this->assertStringNotContainsString( 'TEST_FAKE_KEY', $json );
		$this->assertStringNotContainsString( 'ann@example.com', $json );
		$this->assertSame( 'One', $group['value'][0]['label'] );
		$this->assertSame( 'Ann', $group['value'][1]['user']['display_name'] );
		$this->assertContains( 'secret', $group['redacted_subfields'] );
	}

	public function test_product_row_is_plain_data(): void {
		WP_Mock::userFunction( 'get_permalink' )->andReturn( 'https://example.com/product/mug/' );
		WP_Mock::userFunction( 'get_the_terms' )->andReturnUsing(
			function ( $id, $tax ) {
				return 'product_cat' === $tax ? array( (object) array( 'term_id' => 9, 'name' => 'Mugs', 'slug' => 'mugs' ) ) : false;
			}
		);
		$row = \AI_Site_Connector_Integrations::product_row( new FakeProduct(), true );
		$this->assertSame( 42, $row['id'] );
		$this->assertSame( 'MUG-1', $row['sku'] );
		$this->assertSame( '12.50', $row['price'] );
		$this->assertTrue( $row['on_sale'] );
		$this->assertNull( $row['stock_quantity'] );
		$this->assertSame( array( array( 'id' => 9, 'name' => 'Mugs', 'slug' => 'mugs' ) ), $row['categories'] );
		$this->assertSame( array(), $row['tags'] );
		$this->assertSame( array( array( 'name' => 'Color', 'options' => array( 'Red' ), 'variation' => false ) ), $row['attributes'] );
		$this->assertSame( 'Long text', $row['description'] );
		$this->assertSame( '2030-01-01 00:00:00', $row['modified_gmt'] );
	}

	// --- Catalog ------------------------------------------------------------

	private static function names() {
		return array_column( \AI_Site_Connector_Extension_Tools::catalog(), 'name' );
	}

	public function test_acf_and_woocommerce_tools_exist_only_while_their_plugins_are_active(): void {
		$base = array( 'batch_update_content', 'list_blocks', 'edit_block', 'network_sites', 'network_site' );
		$this->assertSame( $base, self::names() );

		WP_Mock::onFilter( 'ai_site_connector_acf_active' )->with( false )->reply( true );
		WP_Mock::onFilter( 'ai_site_connector_woocommerce_active' )->with( false )->reply( true );
		$names = self::names();
		$this->assertContains( 'acf_fields', $names );
		$this->assertContains( 'woocommerce_products', $names );
		foreach ( \AI_Site_Connector_Extension_Tools::catalog() as $tool ) {
			$this->assertStringStartsWith( 'wp_', $tool['mcp']['name'], $tool['name'] );
			$this->assertSame( 'object', $tool['input_schema']['type'], $tool['name'] );
			$this->assertSame( ! $tool['read_only'], $tool['supports_dry_run'], $tool['name'] . ': writes dry-run by default' );
		}
		$this->assertSame( 'wp_edit_block', \AI_Site_Connector_MCP_Server::tool_definitions()['wp_edit_block']['name'] );
	}

	public function test_mcp_validates_batch_items(): void {
		$schema = \AI_Site_Connector_MCP_Server::tool_definitions()['wp_batch_update_content']['input_schema'];
		$this->assertSame( array(), \AI_Site_Connector_MCP_Server::validate_arguments( $schema, array( 'items' => self::items( array( 1 ) ) ) ) );
		$this->assertNotEmpty( \AI_Site_Connector_MCP_Server::validate_arguments( $schema, array() ) );
		$this->assertNotEmpty( \AI_Site_Connector_MCP_Server::validate_arguments( $schema, array( 'items' => array( 'post_id' => 1 ) ) ) );
		$this->assertNotEmpty( \AI_Site_Connector_MCP_Server::validate_arguments( $schema, array( 'items' => self::items( range( 1, 51 ) ) ) ) );
	}
}

/**
 * Minimal WC_Product stand-in.
 */
class FakeProduct {
	public function get_id() { return 42; }
	public function get_name() { return 'Mug'; }
	public function get_slug() { return 'mug'; }
	public function get_type() { return 'simple'; }
	public function get_status() { return 'publish'; }
	public function get_sku() { return 'MUG-1'; }
	public function get_price() { return '12.50'; }
	public function get_regular_price() { return '15.00'; }
	public function get_sale_price() { return '12.50'; }
	public function is_on_sale() { return true; }
	public function get_stock_status() { return 'instock'; }
	public function get_manage_stock() { return false; }
	public function get_stock_quantity() { return null; }
	public function get_parent_id() { return 0; }
	public function get_short_description() { return 'Short'; }
	public function get_description() { return 'Long text'; }
	public function get_image_id() { return 0; }
	public function get_gallery_image_ids() { return array(); }
	public function get_children() { return array(); }
	public function get_attributes() { return array( 'Color' => new FakeAttribute() ); }
	public function get_date_modified() { return new \DateTimeImmutable( '2030-01-01 00:00:00', new \DateTimeZone( 'UTC' ) ); }
}

/**
 * Minimal WC_Product_Attribute stand-in.
 */
class FakeAttribute {
	public function get_name() { return 'Color'; }
	public function get_options() { return array( 'Red' ); }
}
