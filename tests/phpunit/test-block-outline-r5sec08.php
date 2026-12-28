<?php
/**
 * R5SEC-08: GET /content/blocks/<id> (wp_list_blocks) reads a post only
 * under the rules of wp_get_blocks: a show_in_rest post type, the core item
 * route in the Application Password's scope, then edit_post. A changeset or
 * a non-REST private type is refused even when the caller can edit it.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class BlockOutlineR5sec08Test extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'permissions', 'content-update', 'block-edit', 'mcp-server' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		if ( class_exists( 'AI_Site_Connector_App_Password_Resolver' ) ) {
			\AI_Site_Connector_App_Password_Resolver::reset_cache();
		}
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
		WP_Mock::userFunction( 'has_blocks', array( 'return' => false ) );
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private function post_of_type( $type, $type_object ) {
		$post                    = new \stdClass();
		$post->ID                = 7;
		$post->post_type         = $type;
		$post->post_status       = 'draft';
		$post->post_content      = '';
		$post->post_modified_gmt = '2026-01-01 00:00:00';
		WP_Mock::userFunction( 'get_post', array( 'return' => $post ) );
		WP_Mock::userFunction(
			'get_post_type_object',
			array(
				'return' => static function ( $slug ) use ( $type, $type_object ) {
					return $slug === $type ? $type_object : null;
				},
			)
		);
	}

	private static function type( $name, $show_in_rest, $rest_base = '' ) {
		$obj               = new \stdClass();
		$obj->name         = $name;
		$obj->show_in_rest = $show_in_rest;
		$obj->rest_base    = $rest_base;
		return $obj;
	}

	public function test_customize_changeset_is_refused_even_when_editable(): void {
		$this->post_of_type( 'customize_changeset', self::type( 'customize_changeset', false ) );
		$res = \AI_Site_Connector_Block_Edit::outline( 7 );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_unsupported_post_type', $res->get_error_code() );
		$this->assertSame( 400, $res->get_error_data()['status'] );
	}

	public function test_non_rest_private_cpt_is_refused(): void {
		$this->post_of_type( 'acme_private', self::type( 'acme_private', false ) );
		$res = \AI_Site_Connector_Block_Edit::outline( 7 );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_unsupported_post_type', $res->get_error_code() );
	}

	public function test_unregistered_post_type_is_refused(): void {
		$this->post_of_type( 'gone_type', null );
		$res = \AI_Site_Connector_Block_Edit::outline( 7 );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_unsupported_post_type', $res->get_error_code() );
	}

	public function test_revision_reads_as_not_found(): void {
		$this->post_of_type( 'revision', self::type( 'revision', false ) );
		$res = \AI_Site_Connector_Block_Edit::outline( 7 );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 404, $res->get_error_data()['status'] );
	}

	public function test_normal_post_is_listed(): void {
		$this->post_of_type( 'post', self::type( 'post', true, 'posts' ) );
		$res = \AI_Site_Connector_Block_Edit::outline( 7 );
		$this->assertIsArray( $res );
		$this->assertSame( 7, $res['post_id'] );
		$this->assertSame( 'post', $res['post_type'] );
	}

	public function test_rest_route_of_matches_the_core_collection_route(): void {
		WP_Mock::userFunction(
			'get_post_type_object',
			array(
				'return' => static function ( $slug ) {
					$map = array(
						'post'  => (object) array( 'name' => 'post', 'show_in_rest' => true, 'rest_base' => 'posts' ),
						'book'  => (object) array( 'name' => 'book', 'show_in_rest' => true, 'rest_base' => '', 'rest_namespace' => 'acme/v1' ),
						'hide'  => (object) array( 'name' => 'hide', 'show_in_rest' => false ),
					);
					return isset( $map[ $slug ] ) ? $map[ $slug ] : null;
				},
			)
		);
		$this->assertSame( '/wp/v2/posts', \AI_Site_Connector_Block_Edit::rest_route_of( 'post' ) );
		$this->assertSame( '/acme/v1/book', \AI_Site_Connector_Block_Edit::rest_route_of( 'book' ) );
		$this->assertNull( \AI_Site_Connector_Block_Edit::rest_route_of( 'hide' ) );
		$this->assertNull( \AI_Site_Connector_Block_Edit::rest_route_of( 'missing' ) );
	}
}
