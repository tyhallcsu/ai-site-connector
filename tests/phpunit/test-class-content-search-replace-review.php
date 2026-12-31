<?php
/**
 * Review proof (PR #201, D1): search-replace must not disclose posts the
 * caller cannot edit. A contributor's dry run currently lists other users'
 * matching drafts/private posts under `skipped`, which turns the search
 * string into a content oracle for posts the caller may not read.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class ContentSearchReplaceReviewTest extends TestCase {

	private $previous_wpdb;

	/** @var array Post cache priming and get_post() calls, in order. */
	private $events = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'content-inventory', 'content-update', 'content-search-replace' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		// Dry runs need read_content (R22SEC-04); this test is about edit_post.
		\Patchwork\redefine(
			'AI_Site_Connector_Content_Update::read_gate',
			static function () {
				return true;
			}
		);
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']        = \Mockery::mock();
		$GLOBALS['wpdb']->posts = 'wp_posts';
		$GLOBALS['wpdb']->shouldReceive( 'esc_like' )->andReturnUsing( static function ( $v ) { return $v; } );
		$GLOBALS['wpdb']->shouldReceive( 'prepare' )->andReturnUsing( static function ( $q ) { return $q; } );
		// Post 7 belongs to another user (private draft); post 5 is the caller's own.
		$GLOBALS['wpdb']->shouldReceive( 'get_col' )->andReturn( array( '5', '7' ) );

		WP_Mock::userFunction( 'get_post_types', array( 'return' => array( 'post' => 'post' ) ) );
		WP_Mock::userFunction( 'get_post_type_object', array( 'return' => (object) array( 'public' => true, 'show_in_rest' => true ) ) );
		WP_Mock::userFunction( 'rest_sanitize_boolean', array( 'return' => static function ( $v ) { return (bool) $v; } ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => 3 ) );
		WP_Mock::userFunction( 'wp_salt', array( 'return' => 'TEST_FAKE_SALT' ) );
		WP_Mock::userFunction( 'wp_list_pluck', array( 'return' => static function ( $list, $field ) { return array_column( $list, $field ); } ) );
		$this->events = array();
		$events       = &$this->events;
		WP_Mock::userFunction( '_prime_post_caches' )->andReturnUsing(
			static function ( $ids, $terms, $meta ) use ( &$events ) {
				$events[] = array( 'prime', $ids, $terms, $meta );
			}
		);
		WP_Mock::userFunction( 'get_post', array( 'return' => static function ( $id ) use ( &$events ) {
			$events[] = array( 'get_post', $id );
			return (object) array(
				'ID'                => (int) $id,
				'post_type'         => 'post',
				'post_status'       => 5 === (int) $id ? 'draft' : 'private',
				'post_title'        => 'Title ' . $id,
				'post_excerpt'      => '',
				'post_content'      => 5 === (int) $id ? 'nothing here' : 'secret-codeword inside',
				'post_modified_gmt' => '2026-01-01 00:00:00',
			);
		} ) );
		// Contributor: may edit only their own post 5.
		WP_Mock::userFunction( 'current_user_can', array( 'return' => static function ( $cap, $id = 0 ) {
			return 'edit_post' === $cap && 5 === (int) $id;
		} ) );
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->previous_wpdb;
		\Patchwork\restoreAll();
		WP_Mock::tearDown();
	}

	public function test_dry_run_does_not_reveal_posts_the_caller_cannot_edit(): void {
		$res = \AI_Site_Connector_Content_Search_Replace::run(
			array(
				'search'  => 'secret-codeword',
				'replace' => 'x',
			)
		);
		$this->assertIsArray( $res );
		$this->assertSame( 0, $res['matched'] );
		$this->assertSame(
			array(),
			$res['skipped'],
			'Other users\' posts that contain the search string are disclosed (IDs listed under skipped): a contributor can probe the content of drafts/private posts they cannot read.'
		);
	}

	/** @return array<string, array{0: string, 1: mixed}> */
	public static function blank_filters(): array {
		$cases = array();
		foreach ( array( 'fields', 'post_types', 'statuses' ) as $arg ) {
			$cases[ $arg . ' comma' ]         = array( $arg, ',' );
			$cases[ $arg . ' spaced commas' ] = array( $arg, ' , , ' );
			$cases[ $arg . ' space' ]         = array( $arg, ' ' );
			$cases[ $arg . ' blank entry' ]   = array( $arg, array( '' ) );
		}
		return $cases;
	}

	/**
	 * R59QA-01: a non-empty filter holding only blanks must not widen the plan.
	 *
	 * @dataProvider blank_filters
	 * @param mixed $value
	 */
	public function test_blank_only_filter_is_refused( string $arg, $value ): void {
		$res = $this->run_with( array( $arg => $value ) );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_invalid_' . $arg, $res->get_error_code() );
		$this->assertSame( 400, $res->get_error_data()['status'] );
	}

	public function test_empty_filters_still_mean_all_and_trailing_commas_are_skipped(): void {
		foreach ( array( '', array() ) as $all ) {
			$res = $this->run_with(
				array(
					'fields'     => $all,
					'post_types' => $all,
					'statuses'   => $all,
				)
			);
			$this->assertIsArray( $res );
			$this->assertSame( array( 'title', 'excerpt', 'content' ), $res['fields'] );
		}
		$this->assertSame( array( 'title' ), $this->run_with( array( 'fields' => 'title,' ) )['fields'] );
	}

	/** R59QA-03: each round loads its candidates with one priming call, before get_post(). */
	public function test_candidates_are_primed_once_per_round(): void {
		$rounds = array( array( '7', '8' ), array( '9', '10' ), array( '11' ) );
		$GLOBALS['wpdb']        = \Mockery::mock();
		$GLOBALS['wpdb']->posts = 'wp_posts';
		$GLOBALS['wpdb']->shouldReceive( 'esc_like' )->andReturnArg( 0 );
		$GLOBALS['wpdb']->shouldReceive( 'prepare' )->andReturnArg( 0 );
		$GLOBALS['wpdb']->shouldReceive( 'get_col' )->times( 3 )->andReturnValues( $rounds );
		// The caller may edit none of these posts, so every round runs.
		$this->assertSame( 0, $this->run_with( array( 'limit' => 1 ) )['matched'] );
		$this->assertSame(
			array(
				array( 'prime', array( 7, 8 ), false, false ),
				array( 'get_post', 7 ),
				array( 'get_post', 8 ),
				array( 'prime', array( 9, 10 ), false, false ),
				array( 'get_post', 9 ),
				array( 'get_post', 10 ),
				array( 'prime', array( 11 ), false, false ),
				array( 'get_post', 11 ),
			),
			$this->events
		);
	}

	/** @return array|\WP_Error */
	private function run_with( array $args ) {
		return \AI_Site_Connector_Content_Search_Replace::run(
			array_merge(
				array(
					'search'  => 'secret-codeword',
					'replace' => 'x',
				),
				$args
			)
		);
	}
}
