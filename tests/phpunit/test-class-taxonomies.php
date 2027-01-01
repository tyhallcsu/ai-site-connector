<?php
/**
 * Unit tests for AI_Site_Connector_Taxonomies.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class TaxonomiesTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-params.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-taxonomies.php';
		WP_Mock::userFunction( 'wp_parse_args', array( 'return' => static function ( $args, $defaults ) { return array_merge( $defaults, $args ); } ) );
		WP_Mock::userFunction( 'sanitize_key' )->andReturnUsing(
			static function ( $key ) {
				return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) );
			}
		);
		WP_Mock::userFunction(
			'get_taxonomies',
			array(
				'return' => array(
					'category'        => $this->tax( true, false, 'manage_categories', true ),
					'asc_admin_only'  => $this->tax( false, true, 'manage_asc_admin_only' ),
					'asc_assignable'  => $this->tax( false, true, 'assign_asc_assignable' ),
					'asc_hidden'      => $this->tax( false, false, 'manage_asc_hidden' ),
				),
			)
		);
		WP_Mock::userFunction(
			'current_user_can',
			array(
				'return' => static function ( $cap ) {
					return 'assign_asc_assignable' === $cap;
				},
			)
		);
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private function tax( $is_public, $show_ui, $cap, $hierarchical = false ) {
		return (object) array(
			'public'  => $is_public,
			'show_ui' => $show_ui,
			'hierarchical' => $hierarchical,
			'label'        => '',
			'object_type'  => $hierarchical ? array( 'post' ) : array( 'page' ),
			'show_in_rest' => false,
			'cap'     => (object) array( 'assign_terms' => $cap, 'manage_terms' => $cap ),
		);
	}

	/**
	 * SEC2-23: the unknown-taxonomy error names only taxonomies the caller
	 * may list.
	 */
	public function test_unknown_taxonomy_error_lists_only_readable_taxonomies(): void {
		$res = \AI_Site_Connector_Taxonomies::list_terms( array( 'taxonomy' => 'nope' ) );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_invalid_param', $res->get_error_code() );
		$this->assertStringContainsString( 'Known: asc_assignable,category.', $res->get_error_message() );
		$this->assertStringNotContainsString( 'asc_admin_only', $res->get_error_message() );
	}

	public function test_admin_only_taxonomy_terms_are_forbidden(): void {
		$res = \AI_Site_Connector_Taxonomies::list_terms( array( 'taxonomy' => 'asc_admin_only' ) );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_forbidden_taxonomy', $res->get_error_code() );
	}

	/**
	 * R57API-02: a filter with an invalid entry is refused before any query,
	 * instead of being dropped and listing every term.
	 *
	 * @dataProvider invalid_filters
	 */
	public function test_invalid_include_or_slug_is_refused_not_dropped( $param, $value ): void {
		WP_Mock::userFunction( 'wp_validate_boolean', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'sanitize_title' )->andReturnUsing(
			static function ( $slug ) {
				return trim( $slug, '!' );
			}
		);
		WP_Mock::userFunction( 'absint' )->andReturnUsing(
			static function ( $n ) {
				return abs( (int) $n );
			}
		);
		WP_Mock::userFunction( 'get_terms', array( 'return' => array() ) );
		$res = \AI_Site_Connector_Taxonomies::list_terms( array( 'taxonomy' => 'category', $param => $value ) );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_invalid_param', $res->get_error_code() );
		$this->assertSame( array( 'status' => 400, 'param' => $param ), $res->get_error_data() );
	}

	public static function invalid_filters(): array {
		return array(
			'include word'     => array( 'include', 'abc' ),
			'include zero'     => array( 'include', '0' ),
			'include negative' => array( 'include', '-5' ),
			'include mixed'    => array( 'include', '5,abc' ),
			'slug punctuation' => array( 'slug', '!!!' ),
		);
	}

	public function test_valid_include_and_slug_reach_the_term_query(): void {
		WP_Mock::userFunction( 'wp_validate_boolean', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'sanitize_title', array( 'return_arg' => 0 ) );
		$queries = array();
		WP_Mock::userFunction( 'get_terms' )->andReturnUsing(
			static function ( $query ) use ( &$queries ) {
				$queries[] = $query;
				return isset( $query['fields'] ) ? '0' : array();
			}
		);
		$res = \AI_Site_Connector_Taxonomies::list_terms( array( 'taxonomy' => 'category', 'include' => '5, 7', 'slug' => 'news' ) );
		$this->assertIsArray( $res );
		$this->assertCount( 2, $queries );
		foreach ( $queries as $query ) {
			$this->assertSame( array( 5, 7 ), $query['include'] );
			$this->assertSame( array( 'news' ), $query['slug'] );
		}
	}

	/**
	 * R59API-01: core ignores number/offset when parent is set on a flat
	 * taxonomy, so parent=0 (every term) must not reach either query there.
	 *
	 * @dataProvider parent_filters
	 */
	public function test_parent_zero_is_dropped_only_for_flat_taxonomies_r59api01( $taxonomy, $parent, $expected ): void {
		WP_Mock::userFunction( 'wp_validate_boolean', array( 'return_arg' => 0 ) );
		$queries = array();
		WP_Mock::userFunction( 'get_terms' )->andReturnUsing(
			static function ( $query ) use ( &$queries ) {
				$queries[] = $query;
				return isset( $query['fields'] ) ? '0' : array();
			}
		);
		$res = \AI_Site_Connector_Taxonomies::list_terms( array( 'taxonomy' => $taxonomy, 'parent' => $parent, 'limit' => 1, 'offset' => 2 ) );
		$this->assertIsArray( $res );
		$this->assertCount( 2, $queries );
		foreach ( $queries as $query ) {
			$this->assertSame( $expected, $query['parent'] ?? null );
		}
		$this->assertSame( 1, $queries[1]['number'] );
		$this->assertSame( 2, $queries[1]['offset'] );
	}

	/**
	 * R62API-02: with hide_empty, core's fields=count leaves out an empty
	 * parent that the page lists for its non-empty child.
	 *
	 * @dataProvider hide_empty_totals
	 */
	public function test_hide_empty_total_matches_the_listed_terms_r62api02( $taxonomy, $hide_empty, $fields, $total, $next ): void {
		WP_Mock::userFunction( 'wp_validate_boolean', array( 'return_arg' => 0 ) );
		$queries = array();
		WP_Mock::userFunction( 'get_terms' )->andReturnUsing(
			static function ( $query ) use ( &$queries ) {
				$queries[] = $query;
				if ( isset( $query['fields'] ) ) {
					return 'ids' === $query['fields'] ? array( 3, 4 ) : '1';
				}
				return array( (object) array( 'term_id' => 3, 'name' => 'Parent', 'slug' => 'parent', 'parent' => 0, 'count' => 0, 'description' => '' ) );
			}
		);
		$res = \AI_Site_Connector_Taxonomies::list_terms( array( 'taxonomy' => $taxonomy, 'hide_empty' => $hide_empty, 'limit' => 1 ) );
		$this->assertSame( $fields, $queries[0]['fields'] );
		$this->assertArrayNotHasKey( 'number', $queries[0] );
		$this->assertSame( $hide_empty, $queries[0]['hide_empty'] );
		$this->assertSame( $total, $res['total'] );
		$this->assertSame( $next, $res['next_offset'] );
	}

	public static function hide_empty_totals(): array {
		return array(
			'hierarchical, hide_empty' => array( 'category', true, 'ids', 2, 1 ),
			'hierarchical, all'        => array( 'category', false, 'count', 1, null ),
			'flat, hide_empty'         => array( 'asc_assignable', true, 'count', 1, null ),
		);
	}

	/**
	 * R60API-03: a post_type that sanitize_key() empties or alters is
	 * refused, not dropped (every taxonomy) or repaired (another type).
	 *
	 * @dataProvider invalid_post_types
	 */
	public function test_malformed_post_type_is_refused_r60api03( $post_type ): void {
		$this->mock_taxonomy_listing();
		$res = \AI_Site_Connector_Taxonomies::list_taxonomies( array( 'post_type' => $post_type ) );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_invalid_param', $res->get_error_code() );
		$this->assertSame( array( 'status' => 400, 'param' => 'post_type' ), $res->get_error_data() );
	}

	public static function invalid_post_types(): array {
		return array(
			'punctuation'    => array( '!!!' ),
			'slash'          => array( '/' ),
			'blank'          => array( '  ' ),
			'repairable'     => array( 'po!st' ),
			'two values'     => array( 'post,page' ),
			'trailing comma' => array( 'post,' ),
			'unknown'        => array( 'no_such_type' ),
		);
	}

	/**
	 * @dataProvider valid_post_types
	 */
	public function test_valid_or_empty_post_type_lists_taxonomies_r60api03( $args, $post_type, $names ): void {
		$this->mock_taxonomy_listing();
		$res = \AI_Site_Connector_Taxonomies::list_taxonomies( $args );
		$this->assertIsArray( $res );
		$this->assertSame( $post_type, $res['post_type'] );
		$this->assertSame( $names, array_column( $res['items'], 'name' ) );
	}

	public static function valid_post_types(): array {
		$all = array( 'asc_admin_only', 'asc_assignable', 'category' );
		return array(
			'omitted'    => array( array(), '', $all ),
			'null'       => array( array( 'post_type' => null ), '', $all ),
			'empty'      => array( array( 'post_type' => '' ), '', $all ),
			'post'       => array( array( 'post_type' => 'post' ), 'post', array( 'category' ) ),
			'upper case' => array( array( 'post_type' => 'POST' ), 'post', array( 'category' ) ),
		);
	}

	/** Mocks list_taxonomies() needs; 'post' and 'page' are the only post types. */
	private function mock_taxonomy_listing(): void {
		WP_Mock::userFunction( 'post_type_exists' )->andReturnUsing(
			static function ( $type ) {
				return in_array( $type, array( 'post', 'page' ), true );
			}
		);
		WP_Mock::userFunction( 'wp_count_terms', array( 'return' => '0' ) );
	}

	public static function parent_filters(): array {
		return array(
			'flat, top level'         => array( 'asc_assignable', 0, null ),
			'flat, any'               => array( 'asc_assignable', -1, null ),
			'flat, children'          => array( 'asc_assignable', 7, 7 ),
			'hierarchical, top level' => array( 'category', 0, 0 ),
			'hierarchical, children'  => array( 'category', 7, 7 ),
		);
	}
}
