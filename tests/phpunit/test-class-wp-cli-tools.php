<?php
/**
 * R5API-11: WP-CLI commands for the agent tools that had none. Catalog
 * tools must dispatch their own REST route (the real tools catalog is
 * loaded, rest_do_request() is a double) with the flags mapped to the
 * route's arguments, dry run by default; MCP read tools must run through
 * AI_Site_Connector_MCP_Read_Tools::call() after inputSchema validation.
 * Refusals exit 1 with the REST/MCP error code, or a JSON error document
 * with --format=json. Real WordPress behaviour is covered by the
 * integration parity test (tests/integration/test-surface-parity.php).
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

require_once __DIR__ . '/fixtures/wp-cli-doubles.php';

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class CliToolCommandsTest extends TestCase {

	/** @var int Current CLI user id (0 = no --user). */
	public static $user_id = 1;

	/** @var \WP_REST_Request[] Requests passed to rest_do_request(). */
	public static $requests = array();

	/** @var array<int, \WP_REST_Response|\WP_Error> Queued rest_do_request() results. */
	public static $responses = array();

	/** @var array[] MCP read tool calls: array( name, args ). */
	public static $read_calls = array();

	/** @var mixed Next MCP read tool result, or an exception to throw. */
	public static $read_result = array();

	/** @var resource */
	private $stream;

	protected function setUp(): void {
		WP_Mock::setUp();
		class_alias( Cli_Double::class, 'WP_CLI' );
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'content-update', 'content-batch', 'block-edit', 'integrations', 'network', 'extension-tools', 'rest-controller', 'mcp-server' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-read-tools.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-wp-cli.php';
		WP_Mock::userFunction( 'get_current_user_id' )->andReturnUsing(
			static function () {
				return CliToolCommandsTest::$user_id;
			}
		);
		WP_Mock::userFunction( 'rest_do_request' )->andReturnUsing(
			static function ( $request ) {
				CliToolCommandsTest::$requests[] = $request;
				return CliToolCommandsTest::$responses ? array_shift( CliToolCommandsTest::$responses ) : new \WP_REST_Response( array( 'ok' => true ), 200 );
			}
		);
		\Patchwork\redefine(
			'AI_Site_Connector_MCP_Read_Tools::call',
			static function ( $name, array $args ) {
				CliToolCommandsTest::$read_calls[] = array( $name, $args );
				if ( CliToolCommandsTest::$read_result instanceof \Exception ) {
					throw CliToolCommandsTest::$read_result;
				}
				return CliToolCommandsTest::$read_result;
			}
		);
		$this->stream                          = fopen( 'php://memory', 'w+' );
		\AI_Site_Connector_CLI::$error_stream = $this->stream;
	}

	protected function tearDown(): void {
		\Patchwork\restoreAll();
		WP_Mock::tearDown();
	}

	/** Run a command and return the exit message, or null when it did not exit. */
	private static function run_cli( $method, array $args = array(), array $assoc = array() ) {
		try {
			( new \AI_Site_Connector_CLI() )->$method( $args, $assoc );
		} catch ( Cli_Exit $exit ) {
			return $exit->getMessage();
		}
		return null;
	}

	/** The only request dispatched: array( method, route, query, body ). */
	private function dispatched() {
		$this->assertCount( 1, self::$requests );
		$req = self::$requests[0];
		return array( $req->get_method(), $req->get_route(), $req->get_query_params(), $req->body_params );
	}

	// --- Catalog tools: same REST route as MCP tools/call -------------------

	public function test_list_blocks_dispatches_the_block_outline_route_and_prints_json(): void {
		self::$responses[] = new \WP_REST_Response( array( 'has_blocks' => true, 'blocks' => array() ), 200 );
		$this->assertNull( self::run_cli( 'list_blocks', array( '42' ) ) );
		$this->assertSame( array( 'GET', '/ai-site-connector/v1/content/blocks/42', array(), array() ), $this->dispatched() );
		$this->assertSame( array( 'value' => array( 'has_blocks' => true, 'blocks' => array() ), 'format' => 'json' ), Cli_Double::$printed[0] );
	}

	public function test_path_variable_commands_hit_their_routes(): void {
		$routes = array(
			array( 'network_site', '/ai-site-connector/v1/network/sites/3' ),
			array( 'export_page', '/ai-site-connector/v1/export/page/3' ),
			array( 'site_manifest', '/ai-site-connector/v1/export/site-manifest' ),
		);
		foreach ( $routes as $route ) {
			self::$requests = array();
			$this->assertNull( self::run_cli( $route[0], array( '3' ) ), $route[0] );
			$this->assertSame( array( 'GET', $route[1], array(), array() ), $this->dispatched(), $route[0] );
		}
	}

	public function test_edit_block_is_a_dry_run_unless_apply(): void {
		self::run_cli( 'edit_block', array( '42', '2.0' ), array( 'block' => '<!-- wp:paragraph --><p>New</p><!-- /wp:paragraph -->', 'expected-block' => 'core/paragraph' ) );
		self::run_cli( 'edit_block', array( '42', '1' ), array( 'action' => 'remove', 'expected-modified-gmt' => '2026-01-31T09:00:00', 'apply' => true, 'text-diff' => true ) );
		$this->assertCount( 2, self::$requests );
		$this->assertSame( 'POST', self::$requests[0]->get_method() );
		$this->assertSame( '/ai-site-connector/v1/content/block-edit', self::$requests[0]->get_route() );
		$this->assertSame(
			array(
				'post_id'        => 42,
				'path'           => '2.0',
				'dry_run'        => true,
				'block'          => '<!-- wp:paragraph --><p>New</p><!-- /wp:paragraph -->',
				'expected_block' => 'core/paragraph',
			),
			self::$requests[0]->body_params
		);
		$this->assertSame(
			array(
				'post_id'               => 42,
				'path'                  => '1',
				'dry_run'               => false,
				'action'                => 'remove',
				'expected_modified_gmt' => '2026-01-31T09:00:00',
				'text_diff'             => true,
			),
			self::$requests[1]->body_params
		);
	}

	public function test_batch_update_reads_items_and_needs_apply_to_write(): void {
		$file = __DIR__ . '/fixtures/cli-batch-items.json';
		self::run_cli( 'batch_update_content', array(), array( 'items-file' => $file ) );
		self::run_cli( 'batch_update_content', array(), array( 'items-file' => $file, 'plan-token' => 'TEST_FAKE_PLAN', 'apply' => true ) );
		$this->assertSame( '/ai-site-connector/v1/content/batch-update', self::$requests[0]->get_route() );
		$dry = self::$requests[0]->body_params;
		$this->assertTrue( $dry['dry_run'] );
		$this->assertArrayNotHasKey( 'plan_token', $dry );
		$this->assertSame( array( 12, 14 ), array_column( $dry['items'], 'post_id' ) );
		$this->assertSame( '2026-01-31T09:00:00', $dry['items'][1]['expected_modified_gmt'] );
		$this->assertFalse( self::$requests[1]->body_params['dry_run'] );
		$this->assertSame( 'TEST_FAKE_PLAN', self::$requests[1]->body_params['plan_token'] );
	}

	/**
	 * --apply=false/no/0 keeps batch-update-content and edit-block dry
	 * (R15API-02); --apply=true/yes/1 writes.
	 */
	public function test_apply_false_spellings_stay_dry_runs(): void {
		$file  = __DIR__ . '/fixtures/cli-batch-items.json';
		$cases = array(
			'false' => true,
			'no'    => true,
			'0'     => true,
			'true'  => false,
			'yes'   => false,
			'1'     => false,
		);
		foreach ( $cases as $apply => $dry_run ) {
			self::$requests = array();
			self::run_cli( 'batch_update_content', array(), array( 'items-file' => $file, 'apply' => (string) $apply ) );
			self::run_cli( 'edit_block', array( '42', '1' ), array( 'action' => 'remove', 'apply' => (string) $apply ) );
			$this->assertCount( 2, self::$requests, (string) $apply );
			$this->assertSame( $dry_run, self::$requests[0]->body_params['dry_run'], 'batch-update-content --apply=' . $apply );
			$this->assertSame( $dry_run, self::$requests[1]->body_params['dry_run'], 'edit-block --apply=' . $apply );
		}
	}

	/**
	 * --text-diff=false/no/0 leaves text_diff off on batch-update-content and
	 * edit-block (R16API-03, R16QA-01); --text-diff/=yes turns it on.
	 */
	public function test_text_diff_false_spellings_stay_off(): void {
		$file  = __DIR__ . '/fixtures/cli-batch-items.json';
		$cases = array(
			'false' => false,
			'no'    => false,
			'0'     => false,
			'off'   => false,
			'true'  => true,
			'yes'   => true,
			'1'     => true,
		);
		foreach ( $cases as $flag => $on ) {
			self::$requests = array();
			self::run_cli( 'batch_update_content', array(), array( 'items-file' => $file, 'text-diff' => (string) $flag ) );
			self::run_cli( 'edit_block', array( '42', '1' ), array( 'action' => 'remove', 'text-diff' => (string) $flag ) );
			$this->assertCount( 2, self::$requests, (string) $flag );
			$this->assertSame( $on, ! empty( self::$requests[0]->body_params['text_diff'] ), 'batch-update-content --text-diff=' . $flag );
			$this->assertSame( $on, ! empty( self::$requests[1]->body_params['text_diff'] ), 'edit-block --text-diff=' . $flag );
		}
	}

	public function test_batch_update_exits_non_zero_when_blocked_or_rolled_back(): void {
		$file = __DIR__ . '/fixtures/cli-batch-items.json';
		foreach ( array( 'invalid_items', 'failed_rolled_back', 'failed_rollback_incomplete' ) as $i => $reason ) {
			self::$responses[] = new \WP_REST_Response( array( 'applied' => false, 'reason' => $reason, 'items' => array( array( 'post_id' => 12 ) ) ), 200 );
			$this->assertSame( 'Not applied (reason: ' . $reason . '). See the items above.', self::run_cli( 'batch_update_content', array(), array( 'items-file' => $file, 'plan-token' => 'TEST_FAKE_PLAN', 'apply' => true ) ), $reason );
			$this->assertSame( $reason, Cli_Double::$printed[ $i ]['value']['reason'], 'result printed before exiting' );
		}
		self::$responses[] = new \WP_REST_Response( array( 'applied' => false, 'reason' => 'invalid_items', 'items' => array() ), 200 );
		$this->assertSame( 'halt', self::run_cli( 'batch_update_content', array(), array( 'items-file' => $file, 'format' => 'json' ) ) );
		foreach ( array( 'dry_run', 'ok', 'no_op' ) as $reason ) {
			self::$responses[] = new \WP_REST_Response( array( 'applied' => 'ok' === $reason, 'reason' => $reason ), 200 );
			$this->assertNull( self::run_cli( 'batch_update_content', array(), array( 'items-file' => $file ) ), $reason );
		}
	}

	public function test_batch_update_refuses_a_missing_or_unreadable_items_file(): void {
		$this->assertStringContainsString( '--items-file is required', self::run_cli( 'batch_update_content' ) );
		$this->assertStringContainsString( 'Cannot read --items-file', self::run_cli( 'batch_update_content', array(), array( 'items-file' => __DIR__ . '/fixtures/does-not-exist.json' ) ) );
		$this->assertSame( array(), self::$requests );
	}

	public function test_flags_are_typed_from_the_catalog_schema(): void {
		self::run_cli( 'media_manifest', array(), array( 'limit' => '10', 'after_id' => '5', 'include-sha256' => true ) );
		$this->assertSame( array( 'GET', '/ai-site-connector/v1/export/media-manifest', array( 'limit' => 10, 'after_id' => 5, 'include_sha256' => true ), array() ), $this->dispatched() );
		self::$requests = array();
		self::run_cli( 'network_sites', array(), array( 'search' => 'shop', 'offset' => '50' ) );
		$this->assertSame( array( 'offset' => 50, 'search' => 'shop' ), self::$requests[0]->get_query_params() );
		$this->assertStringContainsString( '--limit must be a whole number', self::run_cli( 'network_sites', array(), array( 'limit' => '1e3' ) ) );
	}

	public function test_integration_tools_report_unavailable_while_their_plugin_is_inactive(): void {
		$this->assertStringContainsString( 'acf_fields tool is not available', self::run_cli( 'acf_fields', array( '7' ) ) );
		$this->assertStringContainsString( 'woocommerce_products tool is not available', self::run_cli( 'woocommerce_products' ) );
		$this->assertSame( array(), self::$requests );
	}

	public function test_rest_refusal_exits_with_the_route_error_code_and_reason(): void {
		self::$responses[] = new \WP_REST_Response(
			array(
				'code'    => 'rest_forbidden_tool',
				'message' => 'This tool is disabled.',
				'data'    => array( 'status' => 403, 'reason' => 'whitelist_off' ),
			),
			403
		);
		$message = self::run_cli( 'list_blocks', array( '42' ) );
		$this->assertStringStartsWith( 'rest_forbidden_tool: This tool is disabled.', $message );
		$this->assertStringContainsString( '"reason":"whitelist_off"', $message );
		$this->assertSame( array(), Cli_Double::$printed );
	}

	public function test_json_format_errors_are_one_document_on_stderr(): void {
		self::$responses[] = new \WP_REST_Response( array( 'code' => 'rest_forbidden', 'message' => 'Sorry.', 'data' => array( 'status' => 403 ) ), 403 );
		$this->assertSame( 'halt', self::run_cli( 'export_page', array( '9' ), array( 'format' => 'json' ) ) );
		rewind( $this->stream );
		$doc = json_decode( (string) stream_get_contents( $this->stream ), true );
		$this->assertSame( 'rest_forbidden', $doc['code'] );
		$this->assertSame( 403, $doc['data']['status'] );
	}

	public function test_commands_need_a_user_a_valid_id_and_a_supported_format(): void {
		self::$user_id = 0;
		$this->assertStringContainsString( '--user', self::run_cli( 'site_manifest' ) );
		$this->assertStringContainsString( '--user', self::run_cli( 'list_menus' ) );
		self::$user_id = 1;
		$this->assertStringContainsString( '<post_id> must be a positive integer', self::run_cli( 'list_blocks', array( 'abc' ) ) );
		$this->assertStringContainsString( '<blog_id> must be a positive integer', self::run_cli( 'network_site', array( '0' ) ) );
		$this->assertStringContainsString( 'Unsupported --format=table', self::run_cli( 'site_manifest', array(), array( 'format' => 'table' ) ) );
		$this->assertSame( array(), self::$requests );
		$this->assertSame( array(), self::$read_calls );
	}

	// --- MCP read tools: same code as MCP tools/call ------------------------

	/**
	 * R34QA-01: the R33SEC name and slug hiding is for AI clients only, so
	 * a WP-CLI --user admin (no Application Password, no Bearer token) gets
	 * every user's name, slug and author URL from list-users, and its
	 * search may match the slug, as the command help says.
	 */
	public function test_list_users_shows_names_and_slugs_to_a_cli_admin(): void {
		require_once __DIR__ . '/fixtures/wp-user-stub.php';
		require_once __DIR__ . '/fixtures/wp-user-query-pre-stub.php';
		\Patchwork\restoreAll();
		\Patchwork\redefine(
			'AI_Site_Connector_Permissions::require_permission',
			static function () {
				return true;
			}
		);
		$this->assertFalse( \AI_Site_Connector_Permissions::is_ai_request() );
		$admin                   = new \WP_User();
		$admin->ID               = 2;
		$admin->user_login       = 'siteboss';
		$admin->display_name     = 'siteboss';
		$admin->user_nicename    = 'siteboss';
		$admin->roles            = array( 'administrator' );
		\WP_User_Query::$results = array( $admin );
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
		WP_Mock::userFunction( 'get_post_types', array( 'return' => array( 'post' => 'post' ) ) );
		WP_Mock::userFunction( 'count_many_users_posts', array( 'return' => array() ) );
		WP_Mock::userFunction( 'count_user_posts', array( 'times' => 0 ) );
		WP_Mock::userFunction(
			'get_author_posts_url',
			array(
				'return' => static function ( $id, $nicename ) {
					return 'https://example.test/author/' . $nicename . '/';
				},
			)
		);
		$this->assertNull( self::run_cli( 'list_users', array(), array( 'search' => 'boss' ) ) );
		$this->assertSame( \AI_Site_Connector_Permissions::AI_USER_SEARCH_COLUMNS, \WP_User_Query::$last['search_columns'] );
		$row = Cli_Double::$printed[0]['value']['items'][0];
		$this->assertSame( array( 'siteboss', 'siteboss', 'https://example.test/author/siteboss/' ), array( $row['name'], $row['slug'], $row['url'] ) );
	}


	public function test_read_tools_call_the_mcp_read_tool_with_typed_arguments(): void {
		$cases = array(
			array( 'list_menus', array(), array( 'menu-id' => '3' ), 'wp_list_menus', array( 'menu_id' => 3 ) ),
			array( 'list_revisions', array( '42' ), array( 'per-page' => '5', 'cursor' => 'abc', 'include-content' => true ), 'wp_list_revisions', array( 'post_id' => 42, 'per_page' => 5, 'cursor' => 'abc', 'include_content' => true ) ),
			array( 'get_blocks', array( '42' ), array( 'include-html' => true, 'max-depth' => '3' ), 'wp_get_blocks', array( 'post_id' => 42, 'include_html' => true, 'max_depth' => 3 ) ),
			array( 'list_comments', array(), array( 'status' => 'all', 'post-id' => '9', 'page' => '2' ), 'wp_list_comments', array( 'status' => 'all', 'post_id' => 9, 'page' => 2 ) ),
			array( 'list_users', array(), array( 'role' => 'author', 'has-published-posts' => 'false' ), 'wp_list_users', array( 'role' => 'author', 'has_published_posts' => false ) ),
			array( 'list_block_parts', array(), array( 'type' => 'wp_template_part', 'include-content' => true ), 'wp_list_block_parts', array( 'type' => 'wp_template_part', 'include_content' => true ) ),
			// R19API-01: the MCP tools' paging reaches WP-CLI.
			array( 'list_block_parts', array(), array( 'type' => 'wp_block', 'page' => '2' ), 'wp_list_block_parts', array( 'type' => 'wp_block', 'page' => 2 ) ),
			array( 'list_comments', array(), array( 'limit' => '10', 'offset' => '30' ), 'wp_list_comments', array( 'limit' => 10, 'offset' => 30 ) ),
			array( 'list_users', array(), array( 'limit' => '5', 'offset' => '0' ), 'wp_list_users', array( 'limit' => 5, 'offset' => 0 ) ),
			array( 'list_revisions', array( '42' ), array( 'limit' => '7' ), 'wp_list_revisions', array( 'post_id' => 42, 'limit' => 7 ) ),
		);
		foreach ( $cases as $case ) {
			self::$read_calls = array();
			$this->assertNull( self::run_cli( $case[0], $case[1], $case[2] ), $case[0] );
			$this->assertSame( array( array( $case[3], $case[4] ) ), self::$read_calls, $case[0] );
		}
		$this->assertSame( array(), self::$requests );
	}

	/** R19API-01: every MCP read tool argument is a documented CLI option that reaches the tool. */
	public function test_every_read_tool_argument_is_a_cli_option(): void {
		$commands = array(
			'wp_list_menus'       => 'list_menus',
			'wp_list_revisions'   => 'list_revisions',
			'wp_get_blocks'       => 'get_blocks',
			'wp_list_comments'    => 'list_comments',
			'wp_list_users'       => 'list_users',
			'wp_list_block_parts' => 'list_block_parts',
		);
		$samples  = array(
			'string'  => 'x',
			'integer' => '1',
			'boolean' => true,
		);
		foreach ( \AI_Site_Connector_MCP_Read_Tools::definitions() as $def ) {
			$this->assertArrayHasKey( $def['name'], $commands );
			$method = $commands[ $def['name'] ];
			$doc    = (string) ( new \ReflectionMethod( \AI_Site_Connector_CLI::class, $method ) )->getDocComment();
			foreach ( $def['input_schema']['properties'] as $field => $prop ) {
				if ( 'post_id' === $field && false !== strpos( $doc, '<post_id>' ) ) {
					continue;
				}
				$flag = str_replace( '_', '-', $field );
				$this->assertMatchesRegularExpression( '/\[--' . preg_quote( $flag, '/' ) . '[\]=]/', $doc, "{$method}: --{$flag} is not documented" );
				self::$read_calls = array();
				$args             = 'post_id' === $field ? array() : ( false !== strpos( $doc, '<post_id>' ) ? array( '42' ) : array() );
				$value            = isset( $prop['enum'] ) ? $prop['enum'][0] : $samples[ $prop['type'] ];
				self::run_cli( $method, $args, array( $flag => $value ) );
				$this->assertNotEmpty( self::$read_calls, "{$method} --{$flag}" );
				$this->assertArrayHasKey( $field, self::$read_calls[0][1], "{$method}: --{$flag} does not reach {$def['name']}" );
			}
		}
	}

	public function test_paged_read_results_print_items_and_pagination(): void {
		self::$read_result = new \AI_Site_Connector_MCP_Paged_Result( array( array( 'id' => 5 ) ), array( 'total' => 1, 'page' => 1 ) );
		self::run_cli( 'list_comments', array(), array( 'format' => 'yaml' ) );
		$this->assertSame(
			array(
				'value'  => array(
					'items'      => array( array( 'id' => 5 ) ),
					'pagination' => array( 'total' => 1, 'page' => 1 ),
				),
				'format' => 'yaml',
			),
			Cli_Double::$printed[0]
		);
	}

	public function test_read_tool_arguments_are_validated_against_the_input_schema(): void {
		$this->assertSame( '--page must be a whole number.', self::run_cli( 'list_block_parts', array(), array( 'page' => 'two' ) ) );
		$this->assertStringContainsString( 'page', (string) self::run_cli( 'list_block_parts', array(), array( 'page' => '0' ) ) );
		$this->assertSame( '--offset must be a whole number.', self::run_cli( 'list_users', array(), array( 'offset' => '-1' ) ) );
		$message = self::run_cli( 'list_comments', array(), array( 'status' => 'bogus' ) );
		$this->assertStringStartsWith( 'rest_invalid_param: Invalid arguments: status', $message );
		$this->assertStringContainsString( 'per_page', (string) self::run_cli( 'list_users', array(), array( 'per-page' => '500' ) ) );
		$this->assertSame( array(), self::$read_calls );
	}

	public function test_read_tool_refusal_exits_with_the_mcp_error_code(): void {
		self::$read_result = new \AI_Site_Connector_MCP_Tool_Error(
			array(
				'status'  => 403,
				'code'    => 'rest_forbidden',
				'message' => 'You cannot edit this post.',
				'reason'  => 'capability',
			)
		);
		$message = self::run_cli( 'list_revisions', array( '42' ) );
		$this->assertStringStartsWith( 'rest_forbidden: You cannot edit this post.', $message );
		$this->assertStringContainsString( '"reason":"capability"', $message );
		$this->assertSame( array(), Cli_Double::$printed );
	}
}
