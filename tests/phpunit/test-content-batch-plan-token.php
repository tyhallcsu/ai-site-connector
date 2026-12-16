<?php
/**
 * R5SEC-09: the batch plan_token expires, and is bound to the Application
 * Password and the blog that ran the dry run.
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
class ContentBatchPlanTokenTest extends TestCase {

	/** @var int */
	public $blog = 1;

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'idempotency', 'permissions', 'redirects', 'content-update', 'content-batch', 'app-password-resolver' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		$self = $this;
		\Patchwork\redefine(
			'AI_Site_Connector_Content_Update::update',
			static function ( $post_id ) {
				return array( 'applied' => false, 'post_id' => $post_id, 'reason' => 'dry_run', 'diff' => array( 'excerpt' => array( 'before' => 'a', 'after' => 'b' ) ), 'snapshot_id' => '' );
			}
		);
		// Stop at the write gate: only getting past the token check matters.
		\Patchwork\redefine(
			'AI_Site_Connector_Permissions::require_permission',
			static function () {
				return new \WP_Error( 'reached_write_gate', 'token accepted', array( 'status' => 403 ) );
			}
		);
		WP_Mock::userFunction( 'rest_sanitize_boolean' )->andReturnUsing(
			static function ( $v ) {
				return (bool) $v;
			}
		);
		WP_Mock::userFunction( 'get_post_field' )->andReturn( '2030-01-01 00:00:00' );
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 7 );
		WP_Mock::userFunction( 'get_current_blog_id' )->andReturnUsing(
			static function () use ( $self ) {
				return $self->blog;
			}
		);
		WP_Mock::userFunction( 'wp_salt' )->andReturn( 'TEST_FAKE_SALT' );
		WP_Mock::userFunction( 'wp_json_encode' )->andReturnUsing(
			static function ( $v ) {
				return json_encode( $v );
			}
		);
	}

	protected function tearDown(): void {
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		\Patchwork\restoreAll();
		WP_Mock::tearDown();
	}

	private static function items() {
		return array( array( 'post_id' => 4, 'changes' => array( 'excerpt' => 'b' ) ) );
	}

	private static function apply( $token ) {
		return \AI_Site_Connector_Content_Batch::run( array( 'items' => self::items(), 'dry_run' => false, 'plan_token' => $token ) );
	}

	private static function dry_token() {
		$dry = \AI_Site_Connector_Content_Batch::run( array( 'items' => self::items() ) );
		return $dry['plan_token'];
	}

	/**
	 * A token for the same plan as dry_token(), issued at a chosen time.
	 */
	private static function token_at( $issued_at ) {
		$items = \AI_Site_Connector_Content_Batch::normalise( self::items() );
		$diff  = hash( 'sha256', (string) json_encode( array( 'excerpt' => array( 'before' => 'a', 'after' => 'b' ) ) ) );
		return \AI_Site_Connector_Content_Batch::token( $items, array( '2030-01-01 00:00:00' ), array( $diff ), $issued_at );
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
	}

	public function test_token_older_than_an_hour_is_refused_as_expired(): void {
		$this->assert_code( 'reached_write_gate', 403, self::apply( self::token_at( time() - 3500 ) ) );
		$this->assert_code( 'asc_plan_expired', 410, self::apply( self::token_at( time() - 3700 ) ) );
	}

	public function test_token_issued_in_the_future_is_refused(): void {
		$this->assert_code( 'asc_plan_expired', 410, self::apply( self::token_at( time() + 600 ) ) );
	}

	public function test_lifetime_is_filterable(): void {
		WP_Mock::onFilter( 'ai_site_connector_batch_plan_ttl' )->with( 3600 )->reply( 2 * 3600 );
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
