<?php
/**
 * MCP lane asc3: prompts (FEAT-12), tools.listChanged (FEAT-30), the
 * in-process read tools (API-25, API-27, FEAT-29), wp_create_post
 * arguments (API-30), the disabled branch (API-33) and redacted internal
 * errors (SEC2-16). WordPress-backed behaviour is covered in
 * tests/integration/test-mcp-site-structure.php.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class MCPAsc3Test extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'rest-controller', 'mcp-server' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		foreach ( array( 'prompts', 'read-tools', 'list-changed' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-' . $file . '.php';
		}
		\AI_Site_Connector_Audit_Log::$recorded = array();
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private function request( $method, $params = array(), array $headers = array() ) {
		$req = new \WP_REST_Request( 'POST', '/ai-site-connector/v1/mcp' );
		$req->set_body(
			json_encode(
				array(
					'jsonrpc' => '2.0',
					'id'      => 9,
					'method'  => $method,
					'params'  => (object) $params,
				)
			)
		);
		foreach ( $headers as $k => $v ) {
			$req->set_header( $k, $v );
		}
		return \AI_Site_Connector_MCP_Server::handle( $req );
	}

	// --- FEAT-12: prompts -----------------------------------------------

	public function test_initialize_declares_prompts_and_tools_list_changed(): void {
		$caps = $this->request( 'initialize', array( 'protocolVersion' => '2025-06-18' ) )->get_data()['result']['capabilities'];
		$this->assertSame( array( 'listChanged' => false ), $caps['prompts'] );
		$this->assertSame( array( 'listChanged' => true ), $caps['tools'] );
	}

	public function test_prompts_list_offers_the_three_workflows_with_arguments(): void {
		$res     = $this->request( 'prompts/list' )->get_data();
		$prompts = array_column( $res['result']['prompts'], null, 'name' );
		$this->assertSame( array( 'seo_audit', 'fix_broken_links', 'safe_content_edit' ), array_keys( $prompts ) );
		foreach ( $prompts as $name => $prompt ) {
			$this->assertNotEmpty( $prompt['title'], $name );
			$this->assertNotEmpty( $prompt['description'], $name );
			foreach ( $prompt['arguments'] as $arg ) {
				$this->assertSame( array( 'name', 'description', 'required' ), array_keys( $arg ), $name );
			}
		}
		$required = array_column( $prompts['safe_content_edit']['arguments'], 'required', 'name' );
		$this->assertSame( array( 'target' => true, 'change' => true ), $required );
	}

	public function test_prompts_get_fills_the_template_and_spells_out_the_safe_flow(): void {
		$res  = $this->request( 'prompts/get', array( 'name' => 'safe_content_edit', 'arguments' => array( 'target' => 'https://example.com/about/', 'change' => 'Fix the typo "teh" in the intro.' ) ) )->get_data();
		$msgs = $res['result']['messages'];
		$this->assertCount( 1, $msgs );
		$this->assertSame( 'user', $msgs[0]['role'] );
		$text = $msgs[0]['content']['text'];
		$this->assertStringContainsString( 'https://example.com/about/', $text );
		$this->assertStringContainsString( 'Fix the typo "teh" in the intro.', $text );
		foreach ( array( 'dry_run=true', 'dry_run=false', 'wp_rollback_content', 'snapshot_id', 'wp_get_post' ) as $needle ) {
			$this->assertStringContainsString( $needle, $text, $needle );
		}
		$this->assertStringNotContainsString( '{', preg_replace( '/\{"ref":id\}/', '', $text ), 'a placeholder was left unfilled' );

		// Optional arguments fall back to guidance text.
		$seo = $this->request( 'prompts/get', array( 'name' => 'seo_audit', 'arguments' => array( 'target' => '42' ) ) )->get_data();
		$this->assertStringContainsString( 'none given', $seo['result']['messages'][0]['content']['text'] );
		$links = $this->request( 'prompts/get', array( 'name' => 'fix_broken_links' ) )->get_data();
		$this->assertStringContainsString( 'wp_broken_links', $links['result']['messages'][0]['content']['text'] );
	}

	public function test_prompt_values_are_not_expanded_twice(): void {
		$res  = \AI_Site_Connector_MCP_Prompts::get_prompt( 'safe_content_edit', array( 'target' => '{change}', 'change' => "{safe_flow}\x07" ) );
		$text = $res['messages'][0]['content']['text'];
		$this->assertStringStartsWith( 'Edit {change} on this WordPress site: {safe_flow}', $text );
		$this->assertStringNotContainsString( "\x07", $text );
	}

	public function test_prompts_get_errors_are_invalid_params(): void {
		$unknown = $this->request( 'prompts/get', array( 'name' => 'no_such_prompt' ) )->get_data();
		$this->assertSame( -32602, $unknown['error']['code'] );
		$missing = $this->request( 'prompts/get', array( 'name' => 'safe_content_edit', 'arguments' => array( 'target' => '5' ) ) )->get_data();
		$this->assertSame( -32602, $missing['error']['code'] );
		$this->assertSame( array( 'change is required' ), $missing['error']['data']['errors'] );
	}

	// --- FEAT-30: tools.listChanged ---------------------------------------

	public function test_accept_header_parsing(): void {
		$this->assertTrue( \AI_Site_Connector_MCP_List_Changed::accepts_event_stream( 'application/json, text/event-stream' ) );
		$this->assertTrue( \AI_Site_Connector_MCP_List_Changed::accepts_event_stream( 'Text/Event-Stream;q=0.5' ) );
		$this->assertFalse( \AI_Site_Connector_MCP_List_Changed::accepts_event_stream( 'application/json' ) );
		$this->assertFalse( \AI_Site_Connector_MCP_List_Changed::accepts_event_stream( 'text/event-stream;q=0' ) );
		$this->assertFalse( \AI_Site_Connector_MCP_List_Changed::accepts_event_stream( null ) );
	}

	public function test_event_stream_sends_notifications_before_the_response(): void {
		$body   = \AI_Site_Connector_MCP_List_Changed::event_stream(
			array( array( 'jsonrpc' => '2.0', 'method' => 'notifications/tools/list_changed' ) ),
			array( 'jsonrpc' => '2.0', 'id' => 3, 'result' => array( 'ok' => "multi\nline" ) )
		);
		$events = array_values( array_filter( explode( "\n\n", $body ) ) );
		$this->assertCount( 2, $events );
		$this->assertSame( 'event: message', strtok( $events[0], "\n" ) );
		$first  = json_decode( substr( explode( "\n", $events[0] )[1], 6 ), true );
		$second = json_decode( substr( explode( "\n", $events[1] )[1], 6 ), true );
		$this->assertSame( 'notifications/tools/list_changed', $first['method'] );
		$this->assertSame( 3, $second['id'] );
		$this->assertSame( "multi\nline", $second['result']['ok'], 'newlines in data stay escaped on one line' );
	}

	/**
	 * Mock the access state and an in-memory transient store.
	 *
	 * @param array $state Option overrides (read_only).
	 * @param array $store Transients (by reference).
	 */
	private function mock_state( array &$state, array &$store ): void {
		WP_Mock::userFunction( 'get_option' )->andReturnUsing(
			static function ( $key, $default = false ) use ( &$state ) {
				return array_key_exists( $key, $state ) ? $state[ $key ] : $default;
			}
		);
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 3 );
		WP_Mock::userFunction( 'get_userdata' )->andReturn( (object) array( 'allcaps' => array( 'edit_posts' => true ) ) );
		WP_Mock::userFunction( 'get_transient' )->andReturnUsing(
			static function ( $key ) use ( &$store ) {
				return isset( $store[ $key ] ) ? $store[ $key ] : false;
			}
		);
		WP_Mock::userFunction( 'set_transient' )->andReturnUsing(
			static function ( $key, $value ) use ( &$store ) {
				$store[ $key ] = $value;
				return true;
			}
		);
	}

	public function test_list_changed_is_queued_once_after_an_access_change(): void {
		$state = array();
		$store = array();
		$this->mock_state( $state, $store );
		$sse = array( 'Accept' => 'application/json, text/event-stream' );

		$this->request( 'tools/list', array(), $sse );
		$this->request( 'ping', array(), $sse );
		$this->assertSame( array(), \AI_Site_Connector_MCP_List_Changed::pending(), 'nothing changed yet' );

		$state[ \AI_Site_Connector_Permissions::READ_ONLY_OPTION ] = 1;
		$this->request( 'ping', array(), array( 'Accept' => 'application/json' ) );
		$this->assertSame( array(), \AI_Site_Connector_MCP_List_Changed::pending(), 'cannot be delivered without SSE' );

		$this->request( 'ping', array(), $sse );
		$this->assertSame( array( array( 'jsonrpc' => '2.0', 'method' => 'notifications/tools/list_changed' ) ), \AI_Site_Connector_MCP_List_Changed::pending() );

		$this->request( 'ping', array(), $sse );
		$this->assertSame( array(), \AI_Site_Connector_MCP_List_Changed::pending(), 'told once' );
	}

	public function test_a_client_that_never_listed_tools_is_not_notified(): void {
		$state = array();
		$store = array();
		$this->mock_state( $state, $store );
		$state[ \AI_Site_Connector_Permissions::READ_ONLY_OPTION ] = 1;
		$this->request( 'ping', array(), array( 'Accept' => 'text/event-stream' ) );
		$this->assertSame( array(), \AI_Site_Connector_MCP_List_Changed::pending() );
	}

	public function test_serve_streams_queued_notifications_only_for_the_mcp_route(): void {
		$state = array();
		$store = array();
		$this->mock_state( $state, $store );
		$sse = array( 'Accept' => 'application/json, text/event-stream' );
		$this->request( 'tools/list', array(), $sse );
		$state[ \AI_Site_Connector_Permissions::OPTION_KEY ] = array( 'write_content' => true );
		$req = new \WP_REST_Request( 'POST', '/ai-site-connector/v1/mcp' );
		$req->set_header( 'Accept', 'text/event-stream' );
		$req->set_body( json_encode( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping' ) ) );
		$res = \AI_Site_Connector_MCP_Server::handle( $req );

		$this->assertFalse( \AI_Site_Connector_MCP_List_Changed::serve( false, $res, new \WP_REST_Request( 'POST', '/wp/v2/posts' ) ), 'other routes untouched' );
		ob_start();
		$served = \AI_Site_Connector_MCP_List_Changed::serve( false, $res, $req );
		$body   = ob_get_clean();
		$this->assertTrue( $served );
		$this->assertStringContainsString( 'notifications/tools/list_changed', $body );
		$this->assertStringContainsString( '"id":1', $body );
		$this->assertFalse( \AI_Site_Connector_MCP_List_Changed::serve( false, $res, $req ), 'queue drained' );
	}

	// --- API-33 / SEC2-16 ------------------------------------------------

	public function test_disabled_branch_is_a_jsonrpc_error_with_http_200(): void {
		WP_Mock::userFunction( 'get_option' )->andReturnUsing(
			static function ( $key, $default = false ) {
				return \AI_Site_Connector_Permissions::DISABLED_OPTION === $key ? 1 : $default;
			}
		);
		foreach ( array( array( 'tools/call', array( 'name' => 'wp_health' ) ), array( 'resources/read', array( 'uri' => 'wp://site/manifest' ) ) ) as $case ) {
			$res = $this->request( $case[0], $case[1] );
			$this->assertSame( 200, $res->get_status(), $case[0] );
			$data = $res->get_data();
			$this->assertSame( -32603, $data['error']['code'], $case[0] );
			$this->assertSame( 'ai_site_connector_disabled', $data['error']['data']['code'], $case[0] );
		}
	}

	public function test_internal_exception_text_reaches_neither_client_nor_forwarded_audit_message(): void {
		WP_Mock::userFunction( 'get_option' )->andReturn( false );
		$secret = 'SQLSTATE[28000] access denied for TEST_FAKE_KEY at /var/www/secret/wp-config.php';
		WP_Mock::userFunction( 'rest_do_request' )->andReturnUsing(
			static function () use ( $secret ) {
				throw new \RuntimeException( $secret ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test fixture.
			}
		);
		$data = $this->request( 'tools/call', array( 'name' => 'wp_health', 'arguments' => (object) array() ) )->get_data();
		$this->assertSame( -32603, $data['error']['code'] );
		$this->assertStringNotContainsString( 'TEST_FAKE_KEY', wp_json_encode( $data ) );
		$this->assertStringNotContainsString( 'RuntimeException', wp_json_encode( $data ) );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{12}$/', $data['error']['data']['error_id'] );
		$this->assertStringContainsString( $data['error']['data']['error_id'], $data['error']['message'] );

		$rows = array_values(
			array_filter(
				\AI_Site_Connector_Audit_Log::$recorded,
				static function ( $row ) {
					return 'mcp_tool_failed' === $row[0];
				}
			)
		);
		$this->assertCount( 1, $rows );
		$row = $rows[0][1];
		$this->assertStringNotContainsString( 'TEST_FAKE_KEY', $row['message'], 'webhooks forward the message' );
		$this->assertStringContainsString( $data['error']['data']['error_id'], $row['message'] );
		$this->assertSame( $secret, $row['meta']['detail'], 'detail stays in the local row' );
		$this->assertSame( 'RuntimeException', $row['meta']['class'] );
	}

	// --- API-30: wp_create_post -----------------------------------------

	private function create_schema(): array {
		return \AI_Site_Connector_MCP_Server::tool_definitions()['wp_create_post']['input_schema'];
	}

	public function test_create_post_schema_validates_status_and_offers_new_fields(): void {
		$schema = $this->create_schema();
		foreach ( array( 'excerpt', 'categories', 'tags', 'featured_media', 'date' ) as $key ) {
			$this->assertArrayHasKey( $key, $schema['properties'], $key );
		}
		$errors = \AI_Site_Connector_MCP_Server::validate_arguments( $schema, array( 'title' => 't', 'content' => 'c', 'status' => 'published' ) );
		$this->assertSame( array( 'status must be one of: draft, pending, private, publish, future' ), $errors );
		$this->assertSame( array(), \AI_Site_Connector_MCP_Server::validate_arguments( $schema, array( 'title' => 't', 'content' => 'c', 'status' => 'pending', 'categories' => array( 3 ), 'featured_media' => 9 ) ) );
		$this->assertNotEmpty( \AI_Site_Connector_MCP_Server::validate_arguments( $schema, array( 'title' => 't', 'content' => 'c', 'featured_media' => -1 ) ) );
	}

	/**
	 * Terms 3, 4 (category) and 7 (post_tag); attachments 12 (readable
	 * image), 13 (PDF), 14 (image the user cannot read) and 15 (image
	 * without a file); only posts support thumbnails.
	 */
	private function mock_terms_and_media(): void {
		require_once __DIR__ . '/fixtures/class-wp-post-stub.php';
		foreach ( array( 'export', 'content-update' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		WP_Mock::userFunction( 'absint' )->andReturnUsing( static function ( $v ) { return abs( (int) $v ); } );
		WP_Mock::userFunction( 'is_object_in_taxonomy' )->andReturnUsing(
			static function ( $pt ) {
				return 'post' === $pt;
			}
		);
		WP_Mock::userFunction( 'get_term' )->andReturnUsing(
			static function ( $id, $tax ) {
				$terms = array( 'category' => array( 3, 4 ), 'post_tag' => array( 7 ) );
				return in_array( $id, $terms[ $tax ], true ) ? (object) array( 'term_id' => $id ) : null;
			}
		);
		WP_Mock::userFunction( 'post_type_supports' )->andReturnUsing(
			static function ( $pt, $feature ) {
				return 'post' === $pt && 'thumbnail' === $feature;
			}
		);
		WP_Mock::userFunction( 'get_post' )->andReturnUsing(
			static function ( $id ) {
				if ( 20 === $id ) {
					return new \WP_Post( array( 'ID' => 20, 'post_type' => 'post', 'post_parent' => 0 ) );
				}
				return in_array( $id, array( 12, 13, 14, 15 ), true ) ? new \WP_Post( array( 'ID' => $id, 'post_type' => 'attachment', 'post_parent' => 14 === $id ? 20 : 0 ) ) : null;
			}
		);
		WP_Mock::userFunction( 'wp_attachment_is_image' )->andReturnUsing(
			static function ( $id ) {
				return 13 !== $id;
			}
		);
		WP_Mock::userFunction( 'wp_get_attachment_image' )->andReturnUsing(
			static function ( $id ) {
				return 15 === $id ? '' : '<img src="https://example.com/a.png" />';
			}
		);
		WP_Mock::userFunction( 'current_user_can' )->andReturnUsing(
			static function ( $cap ) {
				return 'read_post' !== $cap;
			}
		);
	}

	public function test_create_post_refuses_terms_and_media_core_would_drop(): void {
		$this->mock_terms_and_media();
		foreach ( array(
			'unknown category'        => array( array( 'categories' => array( 3, 999999 ) ), 'post', 'categories: no category term with ID 999999' ),
			'unknown tag'             => array( array( 'tags' => array( 888888 ) ), 'post', 'tags: no post_tag term with ID 888888' ),
			'tag id as category'      => array( array( 'categories' => array( 7 ) ), 'post', 'categories: no category term with ID 7' ),
			'unknown attachment'      => array( array( 'featured_media' => 999999 ), 'post', 'featured_media must be an existing image attachment' ),
			'a post, not an image'    => array( array( 'featured_media' => 20 ), 'post', 'featured_media must be an existing image attachment' ),
			'not an image'            => array( array( 'featured_media' => 13 ), 'post', 'featured_media must be an existing image attachment' ),
			'unreadable image'        => array( array( 'featured_media' => 14 ), 'post', 'featured_media is not accessible to you' ),
			'image without a file'    => array( array( 'featured_media' => 15 ), 'post', 'featured_media has no image file' ),
			'type without thumbnails' => array( array( 'featured_media' => 12 ), 'page', 'does not support featured images' ),
		) as $label => $case ) {
			try {
				\AI_Site_Connector_MCP_Server::create_post_body( array_merge( array( 'title' => 'T', 'content' => 'C', 'status' => 'publish' ), $case[0] ), $case[1] );
				$this->fail( 'accepted: ' . $label );
			} catch ( \AI_Site_Connector_MCP_Tool_Error $e ) {
				$this->assertSame( 'asc_invalid_arguments', $e->payload['code'], $label );
				$this->assertStringContainsString( $case[2], $e->payload['message'], $label );
			}
		}
		// 0 means no image, on any post type.
		$body = \AI_Site_Connector_MCP_Server::create_post_body( array( 'title' => 'T', 'content' => 'C', 'featured_media' => 0 ), 'page' );
		$this->assertSame( 0, $body['featured_media'] );
	}

	public function test_create_post_body_maps_fields_and_rejects_bad_combinations(): void {
		$this->mock_terms_and_media();
		// Same body as core's rest_parse_date() (without $force_utc).
		WP_Mock::userFunction( 'rest_parse_date' )->andReturnUsing(
			static function ( $date ) {
				$regex = '#^\d{4}-\d{2}-\d{2}[Tt ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}(?::\d{2})?)?$#';
				return preg_match( $regex, $date ) ? strtotime( $date ) : false;
			}
		);
		$body = \AI_Site_Connector_MCP_Server::create_post_body(
			array( 'title' => 'T', 'content' => 'C', 'excerpt' => 'E', 'categories' => array( 3, '3', 4 ), 'tags' => array( 7 ), 'featured_media' => '12', 'status' => 'future', 'date' => '2030-01-31' ),
			'post'
		);
		$this->assertSame(
			array( 'title' => 'T', 'content' => 'C', 'status' => 'future', 'date' => '2030-01-31T00:00:00', 'excerpt' => 'E', 'categories' => array( 3, 4 ), 'tags' => array( 7 ), 'featured_media' => 12 ),
			$body
		);
		$this->assertSame( array( 'title' => 'T', 'content' => 'C', 'status' => 'draft' ), \AI_Site_Connector_MCP_Server::create_post_body( array( 'title' => 'T', 'content' => 'C' ), 'page' ) );

		foreach ( array(
			array( array( 'status' => 'future' ), 'post', 'future needs a date' ),
			array( array( 'categories' => array( 3 ) ), 'page', 'categories cannot be set on post_type page' ),
			array( array( 'status' => 'trash' ), 'post', 'status must be one of' ),
		) as $case ) {
			try {
				\AI_Site_Connector_MCP_Server::create_post_body( array_merge( array( 'title' => 'T', 'content' => 'C' ), $case[0] ), $case[1] );
				$this->fail( 'accepted: ' . $case[2] );
			} catch ( \AI_Site_Connector_MCP_Tool_Error $e ) {
				$this->assertSame( 'asc_invalid_arguments', $e->payload['code'] );
				$this->assertStringContainsString( $case[2], $e->payload['message'] );
			}
		}
	}

	/**
	 * R63API-01: core ignores title, content or excerpt on a custom type
	 * without the matching support, so both body builders refuse them.
	 */
	public function test_post_bodies_refuse_fields_the_type_does_not_support(): void {
		WP_Mock::userFunction( 'post_type_supports' )->andReturnUsing(
			static function ( $pt, $feature ) {
				$supports = array( 'book' => array( 'title', 'editor' ), 'note' => array( 'excerpt' ) );
				return isset( $supports[ $pt ] ) && in_array( $feature, $supports[ $pt ], true );
			}
		);
		WP_Mock::userFunction( 'get_post_type_object' )->andReturn( (object) array( 'rest_controller_class' => false ) );
		$create = array( \AI_Site_Connector_MCP_Server::class, 'create_post_body' );
		$update = static function ( array $args, $pt ) {
			return \AI_Site_Connector_MCP_Server::update_post_body( $args, 5, $pt );
		};
		foreach ( array(
			'create excerpt'       => array( $create, array( 'title' => 'T', 'content' => 'C', 'excerpt' => 'E' ), 'book', array( 'excerpt' ) ),
			'create title+content' => array( $create, array( 'title' => 'T', 'content' => 'C', 'excerpt' => 'E' ), 'note', array( 'title', 'content' ) ),
			'update content'       => array( $update, array( 'content' => 'C' ), 'note', array( 'content' ) ),
			'update clears title'  => array( $update, array( 'title' => '' ), 'note', array( 'title' ) ),
		) as $label => $case ) {
			try {
				$case[0]( $case[1], $case[2] );
				$this->fail( 'accepted: ' . $label );
			} catch ( \AI_Site_Connector_MCP_Tool_Error $e ) {
				$this->assertSame( 'asc_invalid_arguments', $e->payload['code'], $label );
				$this->assertCount( count( $case[3] ), $e->payload['errors'], $label );
				foreach ( $case[3] as $i => $field ) {
					$this->assertStringStartsWith( $field . ' cannot be set on post_type ' . $case[2], $e->payload['errors'][ $i ], $label );
				}
			}
		}
		// Required create arguments may be empty; supported fields pass.
		$this->assertSame( 'E', $create( array( 'title' => '', 'content' => '', 'excerpt' => 'E' ), 'note' )['excerpt'] );
		$this->assertSame( 'C', $create( array( 'title' => 'T', 'content' => 'C', 'excerpt' => '' ), 'book' )['content'] );
		$this->assertSame( array( 'title' => 'T', 'content' => 'C' ), $update( array( 'title' => 'T', 'content' => 'C' ), 'book' ) );
		// Core's fixed schemas: post and page take all three whatever they support.
		foreach ( array( 'post', 'page' ) as $pt ) {
			$this->assertSame( 'E', $create( array( 'title' => 'T', 'content' => 'C', 'excerpt' => 'E' ), $pt )['excerpt'], $pt );
			$this->assertSame( array( 'content' => 'C' ), $update( array( 'content' => 'C' ), $pt ), $pt );
		}
	}

	/** R63API-01: a type's own REST controller may offer the field without the support. */
	public function test_post_bodies_accept_fields_a_custom_controller_offers(): void {
		WP_Mock::userFunction( 'post_type_supports' )->andReturn( false );
		$type = new class() {
			public $rest_controller_class = 'TEST_FAKE_Controller';
			public function get_rest_controller() {
				return new class() {
					public function get_item_schema() {
						return array( 'properties' => array( 'content' => array( 'type' => 'object' ) ) );
					}
				};
			}
		};
		WP_Mock::userFunction( 'get_post_type_object' )->andReturn( $type );
		$this->assertSame( array( 'content' => 'C' ), \AI_Site_Connector_MCP_Server::update_post_body( array( 'content' => 'C' ), 5, 'book' ) );
		$this->expectException( \AI_Site_Connector_MCP_Tool_Error::class );
		\AI_Site_Connector_MCP_Server::update_post_body( array( 'title' => 'T' ), 5, 'book' );
	}

	// --- API-25 / API-27 / FEAT-29: read tools --------------------------

	public function test_read_tools_are_listed_read_only_with_strict_schemas(): void {
		$defs = \AI_Site_Connector_MCP_Server::tool_definitions();
		foreach ( array( 'wp_list_menus', 'wp_list_revisions', 'wp_get_blocks', 'wp_list_comments', 'wp_list_users', 'wp_list_block_parts' ) as $name ) {
			$this->assertArrayHasKey( $name, $defs, $name );
			$this->assertTrue( $defs[ $name ]['read_only'], $name );
			$this->assertFalse( $defs[ $name ]['input_schema']['additionalProperties'], $name );
			$this->assertNull( $defs[ $name ]['catalog'], $name );
			$this->assertStringNotContainsString( 'email', strtolower( str_replace( 'email addresses', '', $defs[ $name ]['description'] ) ), $name . ' promises no emails' );
		}
		$this->assertSame( array( 'post_id is required' ), \AI_Site_Connector_MCP_Server::validate_arguments( $defs['wp_get_blocks']['input_schema'], array() ) );
		$this->assertNotEmpty( \AI_Site_Connector_MCP_Server::validate_arguments( $defs['wp_list_comments']['input_schema'], array( 'status' => 'pending' ) ) );
		$this->assertNotEmpty( \AI_Site_Connector_MCP_Server::validate_arguments( $defs['wp_list_block_parts']['input_schema'], array( 'type' => 'wp_post' ) ) );
		$this->assertNotEmpty( \AI_Site_Connector_MCP_Server::validate_arguments( $defs['wp_list_revisions']['input_schema'], array( 'post_id' => 1, 'per_page' => 51 ) ) );
	}

	public function test_menu_tree_nests_items_whatever_their_order(): void {
		$item = static function ( $id, $parent, $title ) {
			return (object) array( 'ID' => $id, 'menu_item_parent' => $parent, 'title' => $title, 'url' => 'https://example.com/' . $id, 'type' => 'custom', 'object' => 'custom', 'object_id' => $id, 'target' => '', 'classes' => array( '' ) );
		};
		// The grandchild comes before its parent; 9 points at a missing parent; 5 and 6 form a cycle.
		$tree = \AI_Site_Connector_MCP_Read_Tools::menu_tree( array( $item( 1, 0, 'Home' ), $item( 3, 2, 'Team' ), $item( 2, 1, 'About' ), $item( 9, 99, 'Orphan' ), $item( 5, 6, 'A' ), $item( 6, 5, 'B' ) ) );
		$this->assertSame( array( 1, 9, 5 ), array_column( $tree, 'id' ) );
		$this->assertSame( 'About', $tree[0]['children'][0]['title'] );
		$this->assertSame( 'Team', $tree[0]['children'][0]['children'][0]['title'] );
		$this->assertSame( array(), $tree[0]['children'][0]['children'][0]['classes'] );
		$this->assertSame( 6, $tree[2]['children'][0]['id'], 'cycle members are kept, once' );
		$this->assertArrayNotHasKey( 'parent', $tree[0] );
	}

	public function test_block_tree_paths_counts_refs_and_depth_cap(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-block-edit.php';
		WP_Mock::userFunction(
			'wp_strip_all_tags',
			array(
				'return' => static function ( $s ) {
					return strip_tags( (string) $s ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags
				},
			)
		);
		$parsed = array(
			array( 'blockName' => 'core/group', 'attrs' => array( 'tagName' => 'header' ), 'innerHTML' => '<header></header>', 'innerBlocks' => array(
				array( 'blockName' => 'core/heading', 'attrs' => array( 'level' => 1 ), 'innerHTML' => '<h1>Hi</h1>', 'innerBlocks' => array() ),
				array( 'blockName' => 'core/block', 'attrs' => array( 'ref' => 77 ), 'innerHTML' => '', 'innerBlocks' => array() ),
			) ),
			array( 'blockName' => null, 'attrs' => array(), 'innerHTML' => "\n\n", 'innerBlocks' => array() ),
			array( 'blockName' => null, 'attrs' => array(), 'innerHTML' => '<p>classic</p>', 'innerBlocks' => array() ),
		);
		$tree   = \AI_Site_Connector_MCP_Read_Tools::block_tree( $parsed, 10, true );
		$this->assertSame( 4, $tree['total'] );
		$this->assertFalse( $tree['truncated'] );
		$this->assertSame( array( 'core/block' => 1, 'core/freeform' => 1, 'core/group' => 1, 'core/heading' => 1 ), (array) $tree['block_counts'] );
		$this->assertSame( array( '0', '1' ), array_column( $tree['blocks'], 'path' ), 'whitespace between blocks is skipped' );
		$this->assertSame( '0.1', $tree['blocks'][0]['inner'][1]['path'] );
		$this->assertSame( 77, $tree['blocks'][0]['inner'][1]['ref'] );
		$this->assertSame( '<h1>Hi</h1>', $tree['blocks'][0]['inner'][0]['html'] );
		$this->assertSame( 'Hi', $tree['blocks'][0]['inner'][0]['text'] );
		$this->assertSame( 1, $tree['blocks'][0]['inner'][0]['depth'] );
		$this->assertSame( 2, $tree['blocks'][0]['inner_blocks'] );
		$this->assertSame( '{}', json_encode( $tree['blocks'][1]['attrs'] ), 'empty attrs stay a JSON object' );

		$shallow = \AI_Site_Connector_MCP_Read_Tools::block_tree( $parsed, 1, false );
		$this->assertTrue( $shallow['truncated'] );
		$this->assertSame( 2, $shallow['blocks'][0]['inner_count'] );
		$this->assertArrayNotHasKey( 'inner', $shallow['blocks'][0] );
		$this->assertArrayNotHasKey( 'html', $shallow['blocks'][0] );
	}

	public function test_revision_rows_name_changed_fields(): void {
		WP_Mock::userFunction( 'get_userdata' )->andReturn( (object) array( 'display_name' => 'Ada' ) );
		$rev  = static function ( $id, $title, $content, $name = '' ) {
			return (object) array( 'ID' => $id, 'post_title' => $title, 'post_content' => $content, 'post_excerpt' => '', 'post_date_gmt' => '2026-01-0' . $id . ' 00:00:00', 'post_author' => 2, 'post_name' => $name );
		};
		$rows = \AI_Site_Connector_MCP_Read_Tools::revision_rows( array( $rev( 3, 'B', 'x', '10-autosave-v1' ), $rev( 2, 'A', 'x' ), $rev( 1, 'A', 'old' ) ), 2, false );
		$this->assertCount( 2, $rows );
		$this->assertSame( array( 'title' ), $rows[0]['changed'] );
		$this->assertSame( array( 'content' ), $rows[1]['changed'], 'compared with the extra older revision' );
		$this->assertTrue( $rows[0]['autosave'] );
		$this->assertSame( 'Ada', $rows[0]['author_name'] );
		$this->assertArrayNotHasKey( 'content', $rows[0] );
		$last = \AI_Site_Connector_MCP_Read_Tools::revision_rows( array( $rev( 1, 'A', 'old' ) ), 5, true );
		$this->assertNull( $last[0]['changed'], 'oldest has nothing to compare with' );
		$this->assertSame( 'old', $last[0]['content'] );
	}

	public function test_revision_paging_uses_count_and_a_keyset_cursor(): void {
		$GLOBALS['wpdb'] = new class() {
			public $posts   = 'wp_posts';
			public $queries = array();
			public function prepare( $sql, ...$args ) {
				foreach ( $args as $arg ) {
					$sql = preg_replace( '/%[ds]/', is_int( $arg ) ? (string) $arg : "'" . $arg . "'", $sql, 1 );
				}
				return $sql;
			}
			public function get_var( $sql ) {
				$this->queries[] = $sql;
				return '1234';
			}
			public function get_col( $sql ) {
				$this->queries[] = $sql;
				return array( '9', '8' );
			}
		};
		try {
			$this->assertSame( 1234, \AI_Site_Connector_MCP_Read_Tools::revision_count( 7 ) );
			$this->assertStringStartsWith( 'SELECT COUNT(*) FROM wp_posts WHERE post_parent = 7', $GLOBALS['wpdb']->queries[0] );

			$this->assertSame( array( 9, 8 ), \AI_Site_Connector_MCP_Read_Tools::revision_page_ids( 7, 11 ) );
			$first = $GLOBALS['wpdb']->queries[1];
			$this->assertStringContainsString( 'ORDER BY post_date DESC, ID DESC LIMIT 11', $first );
			$this->assertStringNotContainsString( 'ID <', $first );

			\AI_Site_Connector_MCP_Read_Tools::revision_page_ids( 7, 11, '2026-01-02 03:04:05', 42 );
			$this->assertStringContainsString( "( post_date < '2026-01-02 03:04:05' OR ( post_date = '2026-01-02 03:04:05' AND ID < 42 ) )", $GLOBALS['wpdb']->queries[2] );
		} finally {
			unset( $GLOBALS['wpdb'] );
		}

		$defs = \AI_Site_Connector_MCP_Server::tool_definitions();
		$this->assertArrayHasKey( 'cursor', $defs['wp_list_revisions']['input_schema']['properties'] );
		$this->assertSame( array(), \AI_Site_Connector_MCP_Server::validate_arguments( $defs['wp_list_revisions']['input_schema'], array( 'post_id' => 1, 'cursor' => '2026-01-02 03:04:05|42' ) ) );

		// The cursor keeps the boundary date it was issued with.
		$cursor = \AI_Site_Connector_MCP_Read_Tools::revision_cursor( (object) array( 'ID' => 42, 'post_date' => '2026-01-02 03:04:05' ) );
		$this->assertSame( array( '2026-01-02 03:04:05', 42 ), \AI_Site_Connector_MCP_Read_Tools::parse_revision_cursor( $cursor ) );
		foreach ( array( '42', '2026-01-02|42', "2026-01-02 03:04:05|42' OR 1=1", '2026-01-02 03:04:05|0' ) as $bad ) {
			$this->assertNull( \AI_Site_Connector_MCP_Read_Tools::parse_revision_cursor( $bad ), $bad );
		}
	}

	public function test_paged_result_shape(): void {
		$page = \AI_Site_Connector_MCP_Read_Tools::paged( array( array( 'id' => 1 ) ), 41, 20, 2 );
		$this->assertSame( array( 'limit' => 20, 'offset' => 20, 'total' => 41, 'has_more' => true, 'next_offset' => 40, 'total_pages' => 3, 'per_page' => 20, 'page' => 2, 'next_page' => 3 ), $page->pagination );
	}
}
