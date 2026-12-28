<?php
/**
 * R54QA-01: R53QA-02 made the MCP post proxies refuse wp_font_face, whose
 * rest_base "font-families/(?P<font_family_id>[\d]+)/font-faces" holds a
 * regex group, but three other copies of the route builder still returned
 * that raw path. wp_get_blocks, wp_list_revisions and the block outline
 * then scope-checked "/wp/v2/font-families/(?P<...>)/font-faces/<id>",
 * which no real scope matches while a broad "font-families/*" scope did,
 * wp_resolve_url returned a rest_route that 404s, and the access preview
 * named the regex path as the post type's route. Every builder now uses
 * the MCP server's post_rest_route(), so all tools refuse the type the
 * same way wp_get_post does.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class NestedRestBaseInProcessR54QA01Test extends TestCase {

	/** @var string[] Routes the scope check was asked about. */
	private $scoped = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once __DIR__ . '/fixtures/class-wp-post-stub.php';
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'content-update', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'content-batch', 'block-edit', 'integrations', 'network', 'extension-tools', 'rest-controller', 'mcp-server', 'app-password-meta', 'secret-box', 'admin-page', 'url-resolver', 'access-preview' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-read-tools.php';
		if ( class_exists( 'AI_Site_Connector_App_Password_Resolver' ) ) {
			\AI_Site_Connector_App_Password_Resolver::reset_cache();
		}
		$type  = static function ( $name, $base, $public ) {
			return (object) array(
				'name'                  => $name,
				'public'                => $public,
				'show_ui'               => true,
				'show_in_rest'          => true,
				'rest_base'             => $base,
				'rest_namespace'        => 'wp/v2',
				'rest_controller_class' => 'WP_REST_Posts_Controller',
			);
		};
		$types = array(
			'post'           => $type( 'post', 'posts', true ),
			'wp_font_family' => $type( 'wp_font_family', 'font-families', false ),
			'wp_font_face'   => $type( 'wp_font_face', 'font-families/(?P<font_family_id>[\d]+)/font-faces', false ),
			'attachment'     => $type( 'attachment', 'media', true ),
			'media'          => $type( 'media', 'media-items', true ),
		);
		WP_Mock::userFunction( 'get_post_types' )->andReturnUsing(
			static function ( $args = array(), $output = 'names' ) use ( $types ) {
				$out = array();
				foreach ( $types as $name => $obj ) {
					foreach ( (array) $args as $k => $v ) {
						if ( (bool) $obj->$k !== (bool) $v ) {
							continue 2;
						}
					}
					$out[ $name ] = 'objects' === $output ? $obj : $name;
				}
				return $out;
			}
		);
		WP_Mock::userFunction( 'get_post_type_object' )->andReturnUsing(
			static function ( $pt ) use ( $types ) {
				return isset( $types[ $pt ] ) ? $types[ $pt ] : null;
			}
		);
		$face                    = new \WP_Post();
		$face->ID                = 9;
		$face->post_type         = 'wp_font_face';
		$face->post_status       = 'publish';
		$face->post_name         = 'inter-400';
		$face->post_title        = 'Inter 400';
		$face->post_parent       = 5;
		$face->post_content      = '{"fontFamily":"Inter"}';
		$face->post_password     = '';
		$face->post_modified     = '2026-01-01 00:00:00';
		$face->post_modified_gmt = '2026-01-01 00:00:00';
		$post                    = clone $face;
		$post->ID                = 7;
		$post->post_type         = 'post';
		$post->post_parent       = 0;
		$post->post_content      = '';
		$posts                   = array(
			7 => $post,
			9 => $face,
		);
		WP_Mock::userFunction( 'get_post' )->andReturnUsing(
			static function ( $p ) use ( $posts ) {
				if ( is_object( $p ) ) {
					return $p;
				}
				return isset( $posts[ (int) $p ] ) ? $posts[ (int) $p ] : null;
			}
		);
		WP_Mock::userFunction( 'get_option' )->andReturnUsing(
			static function ( $key, $fallback = false ) {
				return $fallback;
			}
		);
		WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
		WP_Mock::userFunction( 'has_blocks' )->andReturn( false );
		WP_Mock::userFunction( 'sanitize_key' )->andReturnUsing(
			static function ( $key ) {
				return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) );
			}
		);
		WP_Mock::userFunction( 'get_permalink' )->andReturnUsing(
			static function ( $p ) {
				return 'https://example.com/?p=' . ( is_object( $p ) ? $p->ID : (int) $p );
			}
		);
		WP_Mock::userFunction( 'mysql2date' )->andReturnUsing(
			static function ( $format, $date ) {
				return (string) $date;
			}
		);
		WP_Mock::userFunction( 'get_gmt_from_date' )->andReturnArg( 0 );
		WP_Mock::userFunction( 'get_edit_post_link' )->andReturn( '' );
		WP_Mock::userFunction( 'get_preview_post_link' )->andReturn( '' );
		$scoped = &$this->scoped;
		WP_Mock::onFilter( 'ai_site_connector_can_execute_tool' )->with( true )->reply( true );
		WP_Mock::userFunction( 'rest_do_request' )->andReturnUsing(
			static function ( $req ) use ( &$scoped ) {
				$scoped[] = $req->get_route();
				return new \WP_REST_Response( array(), 404 );
			}
		);
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	/**
	 * @param string $name Read tool.
	 * @param array  $args Arguments.
	 * @return \AI_Site_Connector_MCP_Tool_Error|null
	 */
	private static function read_tool_error( $name, array $args ) {
		try {
			\AI_Site_Connector_MCP_Read_Tools::call( $name, $args );
		} catch ( \AI_Site_Connector_MCP_Tool_Error $e ) {
			return $e;
		}
		return null;
	}

	/**
	 * @param string $class  Class.
	 * @param string $method Private static method.
	 * @param mixed  ...$args Arguments.
	 * @return mixed
	 */
	private static function call( $class, $method, ...$args ) {
		$m = new \ReflectionMethod( $class, $method );
		if ( PHP_VERSION_ID < 80100 ) {
			$m->setAccessible( true );
		}
		return $m->invoke( null, ...$args );
	}

	public function test_get_blocks_and_list_revisions_refuse_a_font_face_like_wp_get_post(): void {
		foreach ( array( 'wp_get_blocks' => array( 'post_id' => 9 ), 'wp_list_revisions' => array( 'post_id' => 9 ) ) as $name => $args ) {
			$e = self::read_tool_error( $name, $args );
			$this->assertNotNull( $e, "{$name} on a wp_font_face post did not fail" );
			$this->assertSame( 'asc_unsupported_post_type', $e->payload['code'], $name );
			$this->assertSame( 400, $e->payload['status'], $name );
			$this->assertStringContainsString( 'nested under another object', $e->payload['message'], $name );
		}
		$this->assertSame( array(), $this->scoped, 'nothing reached core' );
	}

	public function test_block_outline_refuses_a_font_face(): void {
		$res = \AI_Site_Connector_Block_Edit::outline( 9 );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_unsupported_post_type', $res->get_error_code() );
		$this->assertSame( 400, $res->get_error_data()['status'] );
		$this->assertIsArray( \AI_Site_Connector_Block_Edit::outline( 7 ), 'a post with its own route is still listed' );
	}

	public function test_every_route_builder_agrees_with_the_mcp_server(): void {
		foreach ( array( 'post' => '/wp/v2/posts', 'wp_font_family' => '/wp/v2/font-families', 'wp_font_face' => null, 'missing' => null, 'media' => '/wp/v2/media-items' ) as $pt => $want ) {
			$this->assertSame( $want, \AI_Site_Connector_MCP_Server::post_type_own_route( $pt ), $pt );
			$this->assertSame( $want, \AI_Site_Connector_Block_Edit::rest_route_of( $pt ), "Block_Edit {$pt}" );
			$this->assertSame( (string) $want, \AI_Site_Connector_URL_Resolver::rest_route_for( $pt ), "URL_Resolver {$pt}" );
			$this->assertSame( (string) $want, self::call( 'AI_Site_Connector_Access_Preview', 'post_type_base', $pt ), "Access_Preview {$pt}" );
			if ( 'media' !== $pt ) {
				$this->assertSame( $want, \AI_Site_Connector_MCP_Server::post_rest_route( $pt ), "post_rest_route {$pt}" );
			}
		}
		$this->assertSame( '/wp/v2/media', \AI_Site_Connector_MCP_Server::post_rest_route( 'media' ), 'the MCP argument alias stays' );
	}

	public function test_resolve_url_gives_a_font_face_no_regex_rest_route(): void {
		$res = \AI_Site_Connector_URL_Resolver::resolve( '9' );
		$this->assertIsArray( $res );
		$this->assertTrue( $res['found'] );
		$this->assertSame( 'wp_font_face', $res['post_type'] );
		$this->assertSame( '', $res['rest_route'], 'no route that 404s' );
		$this->assertSame( '/wp/v2/posts/7', \AI_Site_Connector_URL_Resolver::resolve( '7' )['rest_route'] );
	}

	public function test_access_preview_leaves_a_font_face_route_unresolved(): void {
		$op = array(
			'route'     => '{base}/{post}',
			'post_type' => 'post',
		);
		$this->assertSame( '{base}/9', self::call( 'AI_Site_Connector_Access_Preview', 'resolve_route', $op, 9, get_post( 9 ) ), 'left unresolved, so the preview reports asc_unsupported_post_type' );
	}
}
