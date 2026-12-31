<?php
/**
 * R31SEC-01: the audit-log read tool (REST /diagnostics/audit-log, MCP
 * wp_audit_log) never lets an AI client confirm another user's login or
 * email, map it to a user id, or read another actor's login name. Its
 * actor filter takes a user id, or the caller's own login or email; a
 * login or email resolves without being echoed back; rows carry the
 * display name, and the login name only on the caller's own rows.
 * Non-AI callers (cookie sessions, WP-CLI) keep the full behaviour.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

require_once __DIR__ . '/fixtures/wp-user-stub.php';

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class SecurityR31SecTest extends TestCase {

	/** The unit bootstrap stubs AI_Site_Connector_Audit_Log; the real one loads under this name. */
	const REAL = 'ASC_Test_Real_Audit_Log_R31SEC01';

	const USER   = 7;
	const OTHER  = 9;
	const ISSUER = 'https://auth.example.test';

	/** @var object Fake $wpdb that records every query. */
	private $db;

	/** @var array<int, array{0:string, 1:mixed}> get_user_by() calls. */
	private $lookups = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once __DIR__ . '/fixtures/wp-user-stub.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-permissions.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-meta.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-resolver.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-discovery.php';
		self::load_real_class();
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		$GLOBALS['asc_ut_user_meta'] = array();
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['wp_rest_auth_cookie'] );

		$this->db        = new class() {
			public $prefix = 'wp_';
			public $calls  = array();
			public function prepare( $query, ...$args ) {
				$this->calls[] = array( $query, $args );
				return $query;
			}
			public function esc_like( $text ) {
				return $text;
			}
			public function get_var( $query ) {
				return '2';
			}
			public function get_results( $query ) {
				$row = static function ( $id, $actor ) {
					return (object) array(
						'id'             => $id,
						'created_at'     => '2026-12-25 00:00:00',
						'action'         => 'asc_ut_action',
						'tool'           => 'asc_ut_tool',
						'status'         => 'success',
						'actor_user_id'  => $actor,
						'target_type'    => '',
						'target_id'      => 0,
						'target_user_id' => 0,
						'summary'        => '',
						'message'        => 'Synthetic row.',
						'request_id'     => '',
						'meta'           => '',
					);
				};
				return array( $row( 2, R31Actors::OTHER ), $row( 1, R31Actors::USER ) );
			}
		};
		$GLOBALS['wpdb'] = $this->db;

		$me              = new R31User();
		$me->ID          = self::USER;
		$me->user_login  = 'ascutme';
		$me->user_email  = 'Me@Example.test';
		$me->display_name = 'Me Display';
		WP_Mock::userFunction( 'wp_get_current_user', array( 'return' => $me ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => self::USER ) );
		WP_Mock::userFunction( 'get_current_blog_id', array( 'return' => 1 ) );
		WP_Mock::userFunction( 'is_email', array( 'return' => static function ( $v ) { return false !== strpos( (string) $v, '@' ); } ) );
		WP_Mock::userFunction( 'get_option', array( 'return' => static function ( $name, $fallback = false ) { return $fallback; } ) );
		WP_Mock::passthruFunction( 'wp_unslash' );
		WP_Mock::userFunction(
			'get_userdata',
			array(
				'return' => static function ( $id ) use ( $me ) {
					if ( self::USER === (int) $id ) {
						return $me;
					}
					if ( self::OTHER !== (int) $id ) {
						return false;
					}
					$u               = new R31User();
					$u->ID           = self::OTHER;
					$u->user_login   = 'ascutother';
					$u->user_email   = 'other@example.test';
					$u->display_name = 'Other Display';
					return $u;
				},
			)
		);
		$lookups = &$this->lookups;
		WP_Mock::userFunction(
			'get_user_by',
			array(
				'return' => static function ( $field, $value ) use ( &$lookups ) {
					$lookups[] = array( $field, $value );
					if ( ( 'login' === $field && 'ascutother' === $value ) || ( 'email' === $field && 'other@example.test' === $value ) ) {
						$u     = new R31User();
						$u->ID = self::OTHER;
						return $u;
					}
					return false;
				},
			)
		);
	}

	protected function tearDown(): void {
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['wp_rest_auth_cookie'], $GLOBALS['asc_ut_user_meta'] );
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		WP_Mock::tearDown();
	}

	private static function load_real_class(): void {
		if ( class_exists( self::REAL, false ) ) {
			return;
		}
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-audit-log.php' );
		$src = str_replace( 'class AI_Site_Connector_Audit_Log ', 'class ' . self::REAL . ' ', $src, $count );
		self::assertSame( 1, $count, 'class declaration not found' );
		$file = tempnam( sys_get_temp_dir(), 'asc-audit-log-r31-' );
		file_put_contents( $file, $src );
		require $file;
		unlink( $file );
	}

	/** Sign this PHP request in as an OAuth Bearer AI client. */
	private function ai_client(): void {
		WP_Mock::onFilter( 'ai_site_connector_oauth_authorization_servers' )->with( array() )->reply( array( self::ISSUER ) );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer TEST_FAKE_TOKEN';
		$this->assertTrue( \AI_Site_Connector_Permissions::is_ai_request() );
	}

	/** Sign this PHP request in with an Application Password the plugin minted. */
	private function ai_app_password(): void {
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'test-fake-uuid', 'app_id' => \AI_Site_Connector_Permissions::PLUGIN_APP_ID ) );
		$this->assertTrue( \AI_Site_Connector_Permissions::is_ai_request() );
	}

	private static function query( array $args ) {
		$real = self::REAL;
		return $real::tool_query( $args );
	}

	public function test_ai_client_cannot_look_up_another_users_login_or_email(): void {
		foreach ( array( 'ai_client', 'ai_app_password' ) as $sign_in ) {
			$this->$sign_in();
			$known   = self::query( array( 'actor' => 'ascutother' ) );
			$unknown = self::query( array( 'actor' => 'asc-ut-no-such-user' ) );
			$email   = self::query( array( 'actor' => 'other@example.test' ) );
			foreach ( array( $known, $unknown, $email ) as $res ) {
				$this->assertInstanceOf( \WP_Error::class, $res, $sign_in );
				$this->assertSame( 'asc_audit_unknown_actor', $res->get_error_code(), $sign_in );
			}
			$this->assertSame( array(), $this->lookups, $sign_in . ': no user lookup by login or email' );
			$this->assertSame( array(), $this->db->calls, $sign_in . ': refused before any query' );
		}
	}

	public function test_ai_client_may_filter_by_id_or_its_own_login_or_email_without_an_id_echo(): void {
		$this->ai_app_password();
		$by_id = self::query( array( 'actor' => (string) self::OTHER ) );
		$this->assertSame( self::OTHER, $by_id['filters']['actor_user_id'], 'a numeric id is echoed as given' );

		foreach ( array( 'ascutme', 'AscUtMe', 'me@example.TEST' ) as $own ) {
			$res = self::query( array( 'actor' => $own ) );
			$this->assertIsArray( $res, $own );
			$this->assertArrayNotHasKey( 'actor_user_id', $res['filters'], $own . ': resolved id not echoed' );
			$last = end( $this->db->calls );
			$this->assertContains( self::USER, $last[1][0], $own . ': query still filters on the caller' );
		}
		$this->assertSame( array(), $this->lookups, 'own login/email resolves without get_user_by' );
	}

	/** R58API-03: actor 0 (signed-out, cron, CLI) filters like any other id. */
	public function test_actor_zero_filters_the_query_for_ai_and_other_callers(): void {
		foreach ( array( false, true ) as $ai ) {
			if ( $ai ) {
				$this->ai_app_password();
			}
			$this->db->calls = array();
			$res             = self::query( array( 'actor' => '0' ) );
			$this->assertSame( 0, $res['filters']['actor_user_id'] );
			$this->assertCount( 2, $this->db->calls, 'count and list' );
			foreach ( $this->db->calls as $call ) {
				$this->assertStringContainsString( 'actor_user_id = %d', $call[0] );
				$this->assertSame( 0, $call[1][0][0] );
			}
		}
	}

	public function test_ai_client_gets_display_names_and_only_its_own_login(): void {
		$this->ai_client();
		$res  = self::query( array() );
		$rows = array_column( $res['rows'], null, 'actor_user_id' );
		$this->assertSame( '', $rows[ self::OTHER ]['actor_login'], 'other actor login hidden' );
		$this->assertSame( 'Other Display', $rows[ self::OTHER ]['actor_name'] );
		$this->assertSame( 'ascutme', $rows[ self::USER ]['actor_login'], 'own login kept' );
		$this->assertSame( 'Me Display', $rows[ self::USER ]['actor_name'] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- wp_json_encode is not loaded in unit tests.
		$this->assertStringNotContainsString( 'ascutother', (string) json_encode( $res ) );
	}

	/**
	 * Review D1: rows written by the plugin itself carry the actor's login in
	 * `message` (health_accessed_authenticated: "... authenticated user
	 * <login> (id=<id>)."; application_password_created: "... for user
	 * "<login>" ..."). The tool returns message verbatim and lets `search`
	 * match it, so an AI client still reads, and can probe for, another
	 * user's login mapped to an id.
	 */
	public function test_review_ai_client_cannot_read_other_login_from_message(): void {
		$GLOBALS['wpdb'] = new class() {
			public $prefix = 'wp_';
			public $calls  = array();
			public function prepare( $query, ...$args ) {
				$this->calls[] = array( $query, $args );
				return $query;
			}
			public function esc_like( $text ) {
				return $text;
			}
			public function get_var( $query ) {
				return '1';
			}
			public function get_results( $query ) {
				return array(
					(object) array(
						'id'             => 3,
						'created_at'     => '2026-12-25 00:00:00',
						'action'         => 'health_accessed_authenticated',
						'tool'           => '',
						'status'         => 'success',
						'actor_user_id'  => R31Actors::OTHER,
						'target_type'    => '',
						'target_id'      => 0,
						'target_user_id' => 0,
						'summary'        => '',
						'message'        => sprintf( 'Health endpoint accessed by authenticated user %s (id=%d).', 'ascutother', R31Actors::OTHER ),
						'request_id'     => '',
						'meta'           => '',
					),
				);
			}
		};
		$this->ai_client();
		$res = self::query( array( 'search' => 'user ascutother (' ) );
		$this->assertIsArray( $res );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- wp_json_encode is not loaded in unit tests.
		$this->assertStringNotContainsString( 'ascutother', (string) json_encode( $res['rows'] ), 'another actor login leaks through the row message' );
	}

	/**
	 * Review r2 D2: Diagnostics::credential_round_trip() (admin Connection
	 * "live sign-in check", WP-CLI doctor) records live_signin_check with
	 * "Live sign-in check for <login>: ..." in message but never sets
	 * target_user_id. With actor 0 (WP-CLI) or the caller itself (admin
	 * page), nothing is masked and search reads the message, so an AI
	 * client reads and can probe another user's login.
	 */
	public function test_review_ai_client_cannot_read_other_login_from_live_signin_check(): void {
		foreach ( array( 0, R31Actors::USER ) as $actor ) {
			$GLOBALS['wpdb'] = new class( $actor ) {
				public $prefix = 'wp_';
				public $calls  = array();
				private $actor;
				public function __construct( $actor ) {
					$this->actor = $actor;
				}
				public function prepare( $query, ...$args ) {
					$this->calls[] = array( $query, $args );
					return $query;
				}
				public function esc_like( $text ) {
					return $text;
				}
				public function get_var( $query ) {
					return '1';
				}
				public function get_results( $query ) {
					return array(
						(object) array(
							'id'             => 4,
							'created_at'     => '2026-12-25 00:00:00',
							'action'         => 'live_signin_check',
							'tool'           => '',
							'status'         => 'success',
							'actor_user_id'  => $this->actor,
							'target_type'    => '',
							'target_id'      => 0,
							'target_user_id' => 0,
							'summary'        => '',
							'message'        => sprintf( 'Live sign-in check for %1$s: %2$s (%3$s).', 'ascutother', 'pass', '200' ),
							'request_id'     => '',
							'meta'           => '',
						),
					);
				}
			};
			$this->ai_client();
			$res = self::query( array( 'search' => 'check for ascutother:' ) );
			$this->assertIsArray( $res );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- wp_json_encode is not loaded in unit tests.
			$this->assertStringNotContainsString( 'ascutother', (string) json_encode( $res['rows'] ), 'actor ' . $actor . ': another user login leaks through a live_signin_check message' );
		}
	}

	/**
	 * Review r3 D3: the setup wizard records ai_user_admin_refused with
	 * 'Refused to create AI user with Administrator role for username
	 * "<login>"' in message and no target_user_id. When the admin retries
	 * with the phrase, that login becomes another user's account. The row
	 * names no actor/target to mask, its action is not excluded from
	 * search, so an AI client (here on the admin's own account, which
	 * wrote the row) reads and can probe the other user's login.
	 */
	public function test_review_ai_client_cannot_read_other_login_from_admin_refused_row(): void {
		$GLOBALS['wpdb'] = new class() {
			public $prefix = 'wp_';
			public $calls  = array();
			public function prepare( $query, ...$args ) {
				$this->calls[] = array( $query, $args );
				return $query;
			}
			public function esc_like( $text ) {
				return $text;
			}
			public function get_var( $query ) {
				return '1';
			}
			public function get_results( $query ) {
				return array(
					(object) array(
						'id'             => 5,
						'created_at'     => '2026-12-25 00:00:00',
						'action'         => 'ai_user_admin_refused',
						'tool'           => '',
						'status'         => 'success',
						'actor_user_id'  => R31Actors::USER,
						'target_type'    => '',
						'target_id'      => 0,
						'target_user_id' => 0,
						'summary'        => '',
						'message'        => sprintf( 'Refused to create AI user with Administrator role for username "%s" — typed confirmation missing or wrong.', 'ascutother' ),
						'request_id'     => '',
						'meta'           => '',
					),
				);
			}
		};
		$this->ai_client();
		$res = self::query( array( 'search' => 'username "ascutother"' ) );
		$this->assertIsArray( $res );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- wp_json_encode is not loaded in unit tests.
		$this->assertStringNotContainsString( 'ascutother', (string) json_encode( $res['rows'] ), 'another user login leaks through an ai_user_admin_refused message' );
	}

	public function test_non_ai_caller_keeps_login_lookup_and_actor_logins(): void {
		$this->assertFalse( \AI_Site_Connector_Permissions::is_ai_request() );
		$res = self::query( array( 'actor' => 'ascutother' ) );
		$this->assertSame( self::OTHER, $res['filters']['actor_user_id'] );
		$this->assertSame( array( array( 'login', 'ascutother' ) ), $this->lookups );
		$rows = array_column( $res['rows'], null, 'actor_user_id' );
		$this->assertSame( 'ascutother', $rows[ self::OTHER ]['actor_login'] );
		$this->assertSame( 'Other Display', $rows[ self::OTHER ]['actor_name'] );

		$missing = self::query( array( 'actor' => 'asc-ut-no-such-user' ) );
		$this->assertSame( 'asc_audit_unknown_actor', $missing->get_error_code() );
	}
}

/** Constants the fake $wpdb (an anonymous class) reads. */
final class R31Actors {
	const USER  = 7;
	const OTHER = 9;
}

/** WP_User with the profile fields the audit-log tool reads. */
class R31User extends \WP_User {
	/** @var string */
	public $user_login = '';
	/** @var string */
	public $user_email = '';
	/** @var string */
	public $display_name = '';
}

