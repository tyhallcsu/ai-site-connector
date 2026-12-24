<?php
/**
 * R22SEC-05: the search-replace plan_token expires, carries a domain tag
 * and is bound to the Application Password and the blog that ran the dry
 * run (the R5SEC-09 batch token format).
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
class ContentSearchReplacePlanTokenR22sec05Test extends TestCase {

	/** @var int */
	public $blog = 1;

	/** @var string */
	public $salt_scheme = '';

	private $previous_wpdb;

	const POST = array(
		'ID'                => 5,
		'post_type'         => 'post',
		'post_status'       => 'draft',
		'post_title'        => 'Hello',
		'post_excerpt'      => '',
		'post_content'      => 'old-phrase here',
		'post_modified_gmt' => '2030-01-01 00:00:00',
	);

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'permissions', 'content-inventory', 'content-update', 'content-search-replace', 'app-password-resolver' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		$self = $this;
		\Patchwork\redefine(
			'AI_Site_Connector_Content_Update::writable_post_types',
			static function () {
				return array( 'post' );
			}
		);
		\Patchwork\redefine(
			'AI_Site_Connector_Content_Update::update',
			static function ( $post_id ) {
				return array( 'applied' => false, 'post_id' => $post_id, 'reason' => 'dry_run', 'diff' => array(), 'snapshot_id' => '' );
			}
		);
		// read_content passes; stop at the write gate: only getting past the token check matters.
		\Patchwork\redefine(
			'AI_Site_Connector_Permissions::require_permission',
			static function ( $tool ) {
				return 'read_content' === $tool ? true : new \WP_Error( 'reached_write_gate', 'token accepted', array( 'status' => 403 ) );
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
		$GLOBALS['wpdb']->shouldReceive( 'get_col' )->andReturn( array( '5' ) );
		WP_Mock::userFunction( 'get_post' )->andReturn( (object) self::POST );
		WP_Mock::userFunction( 'get_post_type_object' )->andReturn( (object) array( 'public' => true, 'show_in_rest' => true ) );
		WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
		WP_Mock::userFunction( 'rest_sanitize_boolean' )->andReturnUsing(
			static function ( $v ) {
				return (bool) $v;
			}
		);
		WP_Mock::userFunction( 'wp_list_pluck' )->andReturnUsing(
			static function ( $list, $field ) {
				return array_column( $list, $field );
			}
		);
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 7 );
		WP_Mock::userFunction( 'get_current_blog_id' )->andReturnUsing(
			static function () use ( $self ) {
				return $self->blog;
			}
		);
		WP_Mock::userFunction( 'wp_salt' )->andReturnUsing(
			static function ( $scheme ) use ( $self ) {
				$self->salt_scheme = $scheme;
				return 'TEST_FAKE_SALT';
			}
		);
		WP_Mock::userFunction( 'wp_json_encode' )->andReturnUsing(
			static function ( $v ) {
				return json_encode( $v );
			}
		);
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->previous_wpdb;
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		\Patchwork\restoreAll();
		WP_Mock::tearDown();
	}

	private static function args() {
		return array(
			'search'  => 'old-phrase',
			'replace' => 'new-phrase',
		);
	}

	private static function apply( $token ) {
		return \AI_Site_Connector_Content_Search_Replace::run( array_merge( self::args(), array( 'dry_run' => false, 'plan_token' => $token ) ) );
	}

	private static function dry_token() {
		$dry = \AI_Site_Connector_Content_Search_Replace::run( self::args() );
		return $dry['plan_token'];
	}

	private static function opts() {
		$normalise = new \ReflectionMethod( 'AI_Site_Connector_Content_Search_Replace', 'normalise' );
		if ( PHP_VERSION_ID < 80100 ) {
			$normalise->setAccessible( true );
		}
		return $normalise->invoke( null, self::args() );
	}

	private static function posts() {
		$current = array(
			'title'   => self::POST['post_title'],
			'excerpt' => self::POST['post_excerpt'],
			'content' => self::POST['post_content'],
		);
		return array(
			array(
				'post_id'      => 5,
				'modified_gmt' => self::POST['post_modified_gmt'],
				'source_hash'  => hash( 'sha256', (string) json_encode( $current ) ),
			),
		);
	}

	/**
	 * A token for the same plan as dry_token(), issued at a chosen time.
	 */
	private static function token_at( $issued_at ) {
		return \AI_Site_Connector_Content_Search_Replace::token( self::opts(), self::posts(), $issued_at );
	}

	private function assert_code( $code, $status, $res ) {
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( $code, $res->get_error_code() );
		$this->assertSame( $status, $res->get_error_data()['status'] );
	}

	public function test_fresh_token_is_accepted_and_carries_its_issue_time(): void {
		$token = self::dry_token();
		$this->assertMatchesRegularExpression( '/^v2\.[0-9]+\.[0-9a-f]{64}$/', $token );
		$this->assertSame( $token, self::token_at( (int) explode( '.', $token )[1] ), 'token_at() builds the same plan' );
		$this->assert_code( 'reached_write_gate', 403, self::apply( $token ) );
		$this->assertSame( 'auth', $this->salt_scheme );
	}

	public function test_hmac_covers_the_domain_tag_credential_and_blog(): void {
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'TEST_FAKE_UUID_A' ) );
		$token = self::dry_token();
		list( , $issued_at, $mac ) = explode( '.', $token );
		$posts = array( array( 5, self::POST['post_modified_gmt'], self::posts()[0]['source_hash'] ) );
		$data  = json_encode( array( (int) $issued_at, 7, 'TEST_FAKE_UUID_A', 1, self::opts(), $posts ) );
		$this->assertSame( hash_hmac( 'sha256', 'asc-search-replace|' . $data, 'TEST_FAKE_SALT' ), $mac );
		$this->assertNotSame( hash_hmac( 'sha256', 'asc-batch|' . $data, 'TEST_FAKE_SALT' ), $mac );
	}

	public function test_token_older_than_an_hour_is_refused_as_expired(): void {
		$this->assert_code( 'reached_write_gate', 403, self::apply( self::token_at( time() - 3500 ) ) );
		$this->assert_code( 'asc_plan_expired', 410, self::apply( self::token_at( time() - 3700 ) ) );
	}

	public function test_token_issued_in_the_future_is_refused(): void {
		$this->assert_code( 'asc_plan_expired', 410, self::apply( self::token_at( time() + 600 ) ) );
	}

	public function test_lifetime_is_filterable(): void {
		WP_Mock::onFilter( 'ai_site_connector_search_replace_plan_ttl' )->with( 3600 )->reply( 2 * 3600 );
		$this->assert_code( 'reached_write_gate', 403, self::apply( self::token_at( time() - 3700 ) ) );
	}

	public function test_edited_issue_time_breaks_the_hmac(): void {
		$parts    = explode( '.', self::token_at( time() - 3700 ) );
		$parts[1] = (string) time();
		$this->assert_code( 'asc_plan_changed', 409, self::apply( implode( '.', $parts ) ) );
	}

	public function test_token_from_another_app_password_is_refused(): void {
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'TEST_FAKE_UUID_A' ) );
		$token = self::dry_token();
		$this->assert_code( 'reached_write_gate', 403, self::apply( $token ) );

		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'TEST_FAKE_UUID_B' ) );
		$this->assert_code( 'asc_plan_changed', 409, self::apply( $token ) );

		// Nor by the same user signed in without an Application Password.
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		$this->assert_code( 'asc_plan_changed', 409, self::apply( $token ) );
	}

	public function test_token_from_another_blog_is_refused(): void {
		$token      = self::dry_token();
		$this->blog = 2;
		$this->assert_code( 'asc_plan_changed', 409, self::apply( $token ) );
		$this->blog = 1;
		$this->assert_code( 'reached_write_gate', 403, self::apply( $token ) );
	}

	public function test_pre_v2_and_malformed_tokens_are_refused(): void {
		foreach ( array( str_repeat( 'a', 64 ), 'v2.x.' . str_repeat( 'a', 64 ), 'v2.1.ZZ', 'v2..' ) as $bad ) {
			$this->assert_code( 'asc_plan_changed', 409, self::apply( $bad ) );
		}
	}
}
