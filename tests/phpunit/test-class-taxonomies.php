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
		WP_Mock::userFunction( 'sanitize_key', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction(
			'get_taxonomies',
			array(
				'return' => array(
					'category'        => $this->tax( true, false, 'manage_categories' ),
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

	private function tax( $is_public, $show_ui, $cap ) {
		return (object) array(
			'public'  => $is_public,
			'show_ui' => $show_ui,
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
}
