<?php
/**
 * MCP completion/complete (R5API-29): the completions capability, prompt
 * argument completion, wp://post/{id} id completion with read and edit
 * filtering, the 100-value cap and -32602 for unknown refs. WordPress-backed
 * behaviour is covered in tests/integration/test-mcp-completions.php.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class MCPCompletionsR5API29Test extends TestCase {

	/** @var mixed Previous $wpdb. */
	private $prev_wpdb;

	/** @var string|null Previous $wp_version. */
	private $prev_wp_version;

	/** @var array<int, object> Fake posts by id. */
	private $posts = array();

	/** @var int[] Post ids the current user can edit. */
	private $editable = array();

	/** @var array<string, mixed> Option overrides. */
	private $options = array();

	/** @var array Last get_posts() args. */
	private $get_posts_args = array();

	/** @var array<int, array> Post cache calls in order: [name, ids or id]. */
	private $cache_calls = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'rest-controller', 'mcp-server' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		foreach ( array( 'prompts', 'read-tools', 'list-changed', 'completions' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-' . $file . '.php';
		}
		\AI_Site_Connector_Audit_Log::$recorded = array();
		$this->prev_wpdb = isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null;
		$this->prev_wp_version = isset( $GLOBALS['wp_version'] ) ? $GLOBALS['wp_version'] : null;
		$GLOBALS['wp_version'] = '6.1';

		WP_Mock::userFunction( 'get_option' )->andReturnUsing(
			function ( $name, $fallback = false ) {
				return array_key_exists( $name, $this->options ) ? $this->options[ $name ] : $fallback;
			}
		);
		WP_Mock::userFunction( 'get_post_types' )->andReturn(
			array(
				'post'       => 'post',
				'page'       => 'page',
				'attachment' => 'attachment',
				'product'    => 'product',
			)
		);
		WP_Mock::userFunction( '_prime_post_caches' )->andReturnUsing(
			function ( $ids, $terms = true, $meta = true ) {
				$this->cache_calls[] = array( 'prime', $ids, $terms, $meta );
			}
		);
		WP_Mock::userFunction( 'get_post' )->andReturnUsing(
			function ( $id ) {
				$this->cache_calls[] = array( 'get_post', (int) $id );
				return isset( $this->posts[ (int) $id ] ) ? $this->posts[ (int) $id ] : null;
			}
		);
		WP_Mock::userFunction( 'current_user_can' )->andReturnUsing(
			function ( $cap, $id = 0 ) {
				if ( 'edit_post' === $cap ) {
					return in_array( (int) $id, $this->editable, true );
				}
				if ( 'read_post' === $cap ) {
					return isset( $this->posts[ (int) $id ] );
				}
				return false;
			}
		);
		WP_Mock::userFunction( 'get_post_type_object' )->andReturnUsing(
			static function ( $pt ) {
				return (object) array(
					'name'         => $pt,
					'show_in_rest' => true,
					'rest_base'    => 'page' === $pt ? 'pages' : ( 'post' === $pt ? 'posts' : $pt ),
				);
			}
		);
		WP_Mock::userFunction( 'get_posts' )->andReturnUsing(
			function ( $args ) {
				$this->get_posts_args = $args;
				return array_keys( $this->posts );
			}
		);
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->prev_wpdb;
		if ( null === $this->prev_wp_version ) {
			unset( $GLOBALS['wp_version'] );
		} else {
			$GLOBALS['wp_version'] = $this->prev_wp_version;
		}
		WP_Mock::tearDown();
	}

	private function request( $method, $params = array() ) {
		$req = new \WP_REST_Request( 'POST', '/ai-site-connector/v1/mcp' );
		$req->set_body(
			json_encode(
				array(
					'jsonrpc' => '2.0',
					'id'      => 3,
					'method'  => $method,
					'params'  => (object) $params,
				)
			)
		);
		return \AI_Site_Connector_MCP_Server::handle( $req )->get_data();
	}

	private function complete( array $ref, $name, $value ) {
		return $this->request(
			'completion/complete',
			array(
				'ref'      => $ref,
				'argument' => array(
					'name'  => $name,
					'value' => $value,
				),
			)
		);
	}

	private function post( $id, $status, $type = 'post', $password = '', $title = 'Fixture' ) {
		$this->posts[ $id ] = (object) array(
			'ID'            => $id,
			'post_title'    => $title,
			'post_status'   => $status,
			'post_type'     => $type,
			'post_password' => $password,
		);
	}

	/**
	 * A $wpdb whose get_col() returns the given ids and records the query.
	 *
	 * @param int[] $ids Ids returned.
	 * @return object
	 */
	private function fake_wpdb( array $ids ) {
		$GLOBALS['wpdb'] = new class( $ids ) {
			public $posts = 'wp_posts';
			public $prepared = array();
			private $ids;
			public function __construct( $ids ) {
				$this->ids = $ids;
			}
			public function esc_like( $text ) {
				return addcslashes( $text, '_%\\' );
			}
			public function prepare( $sql, $args ) {
				$this->prepared = array( $sql, $args );
				return $sql;
			}
			public function get_col( $sql ) {
				return array_map( 'strval', $this->ids );
			}
		};
		return $GLOBALS['wpdb'];
	}

	public function test_initialize_declares_completions(): void {
		$caps = $this->request( 'initialize', array( 'protocolVersion' => '2025-06-18' ) )['result']['capabilities'];
		$this->assertArrayHasKey( 'completions', $caps );
		$this->assertSame( '{}', json_encode( $caps['completions'] ) );
	}

	public function test_post_type_argument_completes_public_types_by_prefix(): void {
		$res = $this->complete( array( 'type' => 'ref/prompt', 'name' => 'fix_broken_links' ), 'post_type', 'p' );
		$this->assertSame( array( 'page', 'post', 'product' ), $res['result']['completion']['values'] );
		$this->assertSame( 3, $res['result']['completion']['total'] );
		$this->assertFalse( $res['result']['completion']['hasMore'] );

		$res = $this->complete( array( 'type' => 'ref/prompt', 'name' => 'fix_broken_links' ), 'post_type', 'PA' );
		$this->assertSame( array( 'page' ), $res['result']['completion']['values'] );
	}

	public function test_free_text_prompt_argument_has_no_suggestions(): void {
		$res = $this->complete( array( 'type' => 'ref/prompt', 'name' => 'safe_content_edit' ), 'change', 'fix' );
		$this->assertSame(
			array(
				'values'  => array(),
				'total'   => 0,
				'hasMore' => false,
			),
			$res['result']['completion']
		);
	}

	public function test_post_template_id_prefix_only_suggests_editable_posts(): void {
		$this->post( 5, 'publish' );
		$this->post( 50, 'draft' );
		$this->post( 51, 'draft' );
		$this->post( 52, 'publish' );
		$this->post( 53, 'publish', 'nav_menu_item' );
		$this->editable = array( 5, 50, 53 );
		$wpdb           = $this->fake_wpdb( array( 5, 50, 51, 52, 53 ) );

		$res = $this->complete( array( 'type' => 'ref/resource', 'uri' => 'wp://post/{id}' ), 'id', '5' );
		// 51 is a draft the caller cannot edit, 52 is readable but not
		// editable (export needs edit_post), 53 is not a public post type.
		$this->assertSame( array( '5', '50' ), $res['result']['completion']['values'] );
		$this->assertSame( 2, $res['result']['completion']['total'] );
		$this->assertFalse( $res['result']['completion']['hasMore'] );
		// R50API-01: indexed primary-key ranges, never a CAST LIKE scan.
		$this->assertStringNotContainsString( 'CAST(', $wpdb->prepared[0] );
		$this->assertStringNotContainsString( 'LIKE', $wpdb->prepared[0] );
		$this->assertSame( 18, substr_count( $wpdb->prepared[0], '(ID BETWEEN %d AND %d)' ) );
		$this->assertSame( array( 5, 5, 50, 59, 500, 599 ), array_slice( $wpdb->prepared[1], 0, 6 ) );
		$this->assertSame( array( 'page', 'post', 'product' ), array_slice( $wpdb->prepared[1], 36, 3 ) );
		$this->assertSame( 300, $wpdb->prepared[1][39] );
		$this->assertCount( 40, $wpdb->prepared[1] );
	}

	/**
	 * R50API-01: a digit prefix maps to primary-key ranges that cover
	 * exactly the ids (up to 18 digits) whose decimal form starts with it.
	 */
	public function test_prefix_ranges_cover_exactly_the_prefixed_ids(): void {
		$ranges = \AI_Site_Connector_MCP_Completions::prefix_ranges( '12' );
		$this->assertCount( 17, $ranges );
		$this->assertSame( array( 12, 12 ), $ranges[0] );
		$this->assertSame( array( 120, 129 ), $ranges[1] );
		$this->assertSame( array( 1200, 1299 ), $ranges[2] );
		$this->assertSame( array( 120000000000000000, 129999999999999999 ), $ranges[16] );

		$ranges = \AI_Site_Connector_MCP_Completions::prefix_ranges( '9' );
		$this->assertCount( 18, $ranges );
		$this->assertSame( array( 900000000000000000, 999999999999999999 ), $ranges[17] );

		$max = str_repeat( '9', 18 );
		$this->assertSame( array( array( (int) $max, (int) $max ) ), \AI_Site_Connector_MCP_Completions::prefix_ranges( $max ) );

		foreach ( array( '', '0', '012', 'a1', '1a', '-1', str_repeat( '1', 19 ) ) as $bad ) {
			$this->assertSame( array(), \AI_Site_Connector_MCP_Completions::prefix_ranges( $bad ), 'rejects ' . $bad );
		}

		// 32-bit PHP (9-digit ints): bounds stop below 10^9, never overflow.
		$ranges = \AI_Site_Connector_MCP_Completions::prefix_ranges( '9', 9 );
		$this->assertCount( 9, $ranges );
		$this->assertSame( array( 900000000, 999999999 ), $ranges[8] );
		$this->assertSame( array(), \AI_Site_Connector_MCP_Completions::prefix_ranges( str_repeat( '1', 10 ), 9 ) );
		foreach ( \AI_Site_Connector_MCP_Completions::prefix_ranges( '1' ) as $r ) {
			$this->assertIsInt( $r[1] );
			$this->assertLessThanOrEqual( PHP_INT_MAX, $r[1] );
		}

		// Brute-force check against string prefixes for small ids.
		foreach ( array( '1', '7', '10', '99', '305' ) as $prefix ) {
			$ranges = \AI_Site_Connector_MCP_Completions::prefix_ranges( $prefix );
			$wrong  = array();
			for ( $id = 1; $id <= 20000; $id++ ) {
				$in = false;
				foreach ( $ranges as $r ) {
					if ( $id >= $r[0] && $id <= $r[1] ) {
						$in = true;
						break;
					}
				}
				if ( ( 0 === strpos( (string) $id, $prefix ) ) !== $in ) {
					$wrong[] = $id;
				}
			}
			$this->assertSame( array(), $wrong, 'prefix ' . $prefix );
		}
	}

	public function test_prompt_target_adds_readable_published_posts_but_never_unedited_drafts(): void {
		$this->post( 5, 'publish' );
		$this->post( 50, 'draft' );
		$this->post( 51, 'private' );
		$this->post( 52, 'publish' );
		$this->post( 54, 'publish', 'post', 'TEST_FAKE_PASSWORD' );
		$this->editable = array( 50 );
		$this->fake_wpdb( array( 5, 50, 51, 52, 54 ) );

		foreach ( array( 'seo_audit', 'safe_content_edit' ) as $prompt ) {
			$res = $this->complete( array( 'type' => 'ref/prompt', 'name' => $prompt ), 'target', '5' );
			$this->assertSame( array( '5', '50', '52' ), $res['result']['completion']['values'], $prompt );
		}
	}

	public function test_values_are_capped_at_100_with_has_more(): void {
		$ids = range( 1000, 1149 );
		foreach ( $ids as $id ) {
			$this->post( $id, 'publish' );
		}
		$this->editable = $ids;
		$this->fake_wpdb( $ids );
		$res = $this->complete( array( 'type' => 'ref/resource', 'uri' => 'wp://post/{id}' ), 'id', '1' );
		$this->assertCount( 100, $res['result']['completion']['values'] );
		$this->assertSame( '1000', $res['result']['completion']['values'][0] );
		$this->assertSame( 150, $res['result']['completion']['total'] );
		$this->assertTrue( $res['result']['completion']['hasMore'] );
	}

	public function test_scan_limit_omits_total_and_reports_has_more(): void {
		$ids = range( 2000, 2299 );
		foreach ( $ids as $id ) {
			$this->post( $id, 'draft' );
		}
		$this->editable = array( 2000 );
		$this->fake_wpdb( $ids );
		$res = $this->complete( array( 'type' => 'ref/resource', 'uri' => 'wp://post/{id}' ), 'id', '2' );
		$this->assertSame( array( '2000' ), $res['result']['completion']['values'] );
		$this->assertArrayNotHasKey( 'total', $res['result']['completion'] );
		$this->assertTrue( $res['result']['completion']['hasMore'] );
	}

	public function test_text_searches_titles_and_empty_lists_recent_posts(): void {
		$this->post( 7, 'publish', 'post', '', 'About us' );
		$this->post( 8, 'draft', 'post', '', 'About the draft' );
		// Matched by content only (WordPress before 6.2 ignores search_columns).
		$this->post( 9, 'publish', 'post', '', 'Contact' );
		$this->editable = array( 7, 9 );

		$res = $this->complete( array( 'type' => 'ref/resource', 'uri' => 'wp://post/{id}' ), 'id', 'About' );
		$this->assertSame( array( '7' ), $res['result']['completion']['values'] );
		$this->assertSame( 'About', $this->get_posts_args['s'] );
		$this->assertSame( array( 'post_title' ), $this->get_posts_args['search_columns'] );
		$this->assertSame( 'any', $this->get_posts_args['post_status'] );
		$this->assertSame( 'ids', $this->get_posts_args['fields'] );

		$res = $this->complete( array( 'type' => 'ref/prompt', 'name' => 'seo_audit' ), 'target', '' );
		$this->assertSame( array( '7', '9' ), $res['result']['completion']['values'] );
		$this->assertSame( 'modified', $this->get_posts_args['orderby'] );
		$this->assertArrayNotHasKey( 's', $this->get_posts_args );
	}

	/** R60API-02: the title check before WordPress 6.2 folds non-ASCII case. */
	public function test_title_check_on_old_wordpress_folds_non_ascii_case(): void {
		$this->post( 7, 'publish', 'post', '', 'École primaire' );
		$this->post( 8, 'publish', 'post', '', 'Москва' );
		$this->post( 9, 'publish', 'post', '', 'Contact' );
		$this->editable = array( 7, 8, 9 );
		$ref            = array( 'type' => 'ref/resource', 'uri' => 'wp://post/{id}' );
		$this->assertSame( array( '7' ), $this->complete( $ref, 'id', 'école' )['result']['completion']['values'] );
		$this->assertSame( array( '8' ), $this->complete( $ref, 'id', 'москва' )['result']['completion']['values'] );
	}

	/**
	 * R60API-02: from WordPress 6.2 the query searches titles only, so a
	 * match PHP cannot repeat (accent-insensitive collation) is kept, except
	 * for searches WP_Query turns into an exclusion, ignores or unslashes.
	 */
	public function test_database_title_matches_are_kept_from_wordpress_62(): void {
		$GLOBALS['wp_version'] = '6.2';
		$this->post( 7, 'publish', 'post', '', 'École primaire' );
		$this->editable = array( 7 );
		$ref            = array( 'type' => 'ref/resource', 'uri' => 'wp://post/{id}' );
		$this->assertSame( array( '7' ), $this->complete( $ref, 'id', 'ecole' )['result']['completion']['values'] );
		foreach ( array( '-contact', 'ecole -contact', '\\' ) as $excluding ) {
			$this->assertSame( array(), $this->complete( $ref, 'id', $excluding )['result']['completion']['values'], $excluding );
		}
		$long = $this->complete( $ref, 'id', str_repeat( 'x', 1601 ) );
		$this->assertTrue( isset( $long['error'] ) || array() === $long['result']['completion']['values'], 'an ignored search suggests nothing' );
	}

	/**
	 * R14QA-01: every candidate is loaded by one _prime_post_caches() call
	 * (no term or meta cache) before any per-candidate get_post(), for the
	 * empty, text and digit-prefix paths alike.
	 */
	public function test_candidates_are_primed_in_one_call_before_the_loop(): void {
		$ids = range( 1000, 1299 );
		foreach ( $ids as $id ) {
			$this->post( $id, 'publish' );
		}
		$this->editable = $ids;
		$this->fake_wpdb( $ids );
		$cases = array(
			'empty'  => array( array( 'type' => 'ref/prompt', 'name' => 'seo_audit' ), 'target', '' ),
			'text'   => array( array( 'type' => 'ref/resource', 'uri' => 'wp://post/{id}' ), 'id', 'Fixture' ),
			'digits' => array( array( 'type' => 'ref/resource', 'uri' => 'wp://post/{id}' ), 'id', '1' ),
		);
		foreach ( $cases as $label => $case ) {
			$this->cache_calls = array();
			$res               = $this->complete( $case[0], $case[1], $case[2] );
			$this->assertCount( 100, $res['result']['completion']['values'], $label );
			$this->assertTrue( $res['result']['completion']['hasMore'], $label );
			$primes = array_values(
				array_filter(
					$this->cache_calls,
					static function ( $c ) {
						return 'prime' === $c[0];
					}
				)
			);
			$this->assertCount( 1, $primes, $label . ': one prime call' );
			$this->assertSame( array( 'prime', $ids, false, false ), $primes[0], $label . ': prime args' );
			$this->assertSame( 'prime', $this->cache_calls[0][0], $label . ': primed before any get_post' );
		}
	}

	public function test_leading_zero_or_overlong_ids_complete_to_nothing(): void {
		$this->fake_wpdb( array( 1 ) );
		$res = $this->complete( array( 'type' => 'ref/resource', 'uri' => 'wp://post/{id}' ), 'id', '0' );
		$this->assertSame( array(), $res['result']['completion']['values'] );
		$res = $this->complete( array( 'type' => 'ref/resource', 'uri' => 'wp://post/{id}' ), 'id', str_repeat( '9', 19 ) );
		$this->assertSame( array(), $res['result']['completion']['values'] );
	}

	public function test_unknown_refs_and_arguments_are_invalid_params(): void {
		$cases = array(
			'unknown ref type'  => array( array( 'type' => 'ref/tool', 'name' => 'x' ), 'id', '' ),
			'unknown prompt'    => array( array( 'type' => 'ref/prompt', 'name' => 'nope' ), 'target', '' ),
			'unknown prompt arg' => array( array( 'type' => 'ref/prompt', 'name' => 'seo_audit' ), 'nope', '' ),
			'static resource'   => array( array( 'type' => 'ref/resource', 'uri' => 'wp://site/manifest' ), 'id', '' ),
			'unknown template'  => array( array( 'type' => 'ref/resource', 'uri' => 'wp://user/{id}' ), 'id', '' ),
			'wrong template arg' => array( array( 'type' => 'ref/resource', 'uri' => 'wp://post/{id}' ), 'slug', '' ),
			'non-string value'  => array( array( 'type' => 'ref/resource', 'uri' => 'wp://post/{id}' ), 'id', 5 ),
		);
		foreach ( $cases as $label => $case ) {
			$res = $this->complete( $case[0], $case[1], $case[2] );
			$this->assertArrayNotHasKey( 'result', $res, $label );
			$this->assertSame( -32602, $res['error']['code'], $label );
		}
		$res = $this->request( 'completion/complete', array() );
		$this->assertSame( -32602, $res['error']['code'], 'missing ref' );
		$res = $this->request( 'completion/complete', array( 'ref' => array( 'type' => 'ref/prompt', 'name' => 'seo_audit' ) ) );
		$this->assertSame( -32602, $res['error']['code'], 'missing argument' );
	}

	public function test_disabled_connector_refuses_completion(): void {
		$this->options[ \AI_Site_Connector_Permissions::DISABLED_OPTION ] = true;
		$res = $this->complete( array( 'type' => 'ref/prompt', 'name' => 'fix_broken_links' ), 'post_type', '' );
		$this->assertSame( -32603, $res['error']['code'] );
		$this->assertSame( 503, $res['error']['data']['status'] );
	}
}
