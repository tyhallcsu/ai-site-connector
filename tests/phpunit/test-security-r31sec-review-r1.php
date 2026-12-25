<?php
/**
 * Review r1 D4 (R31SEC-01): public_row() masks another actor's login with a
 * case-insensitive substring replace, so the login is also blanked inside
 * unrelated words. The default "admin" login turns the wizard's
 * ai_user_admin_refused message "... with Administrator role ..." into
 * "... with [user]istrator role ...", which tells an AI client the actor's
 * login is "admin" — the very thing actor_login is emptied to hide.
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
class SecurityR31SecReviewR1Test extends TestCase {

	const REAL   = 'ASC_Test_Real_Audit_Log_R31SEC01_R1';
	const USER   = 7;
	const ADMIN  = 1;
	const ISSUER = 'https://auth.example.test';

	const MESSAGE = 'Refused to create AI user with Administrator role for username "ascutme" — typed confirmation missing or wrong.';

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-permissions.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-meta.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-resolver.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-discovery.php';
		if ( ! class_exists( self::REAL, false ) ) {
			$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-audit-log.php' );
			$src = str_replace( 'class AI_Site_Connector_Audit_Log ', 'class ' . self::REAL . ' ', $src, $count );
			self::assertSame( 1, $count );
			$file = tempnam( sys_get_temp_dir(), 'asc-audit-log-r31-r1-' );
			file_put_contents( $file, $src );
			require $file;
			unlink( $file );
		}
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		$GLOBALS['asc_ut_user_meta'] = array();
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['wp_rest_auth_cookie'] );

		$GLOBALS['wpdb'] = new class() {
			public $prefix = 'wp_';
			public function prepare( $query, ...$args ) {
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
						'actor_user_id'  => SecurityR31SecReviewR1Test::ADMIN,
						'target_type'    => '',
						'target_id'      => 0,
						'target_user_id' => 0,
						'summary'        => '',
						'message'        => SecurityR31SecReviewR1Test::MESSAGE,
						'request_id'     => '',
						'meta'           => '',
					),
				);
			}
		};

		$me               = new R31R1User();
		$me->ID           = self::USER;
		$me->user_login   = 'ascutme';
		$me->user_email   = 'me@example.test';
		$me->display_name = 'Me Display';
		WP_Mock::userFunction( 'wp_get_current_user', array( 'return' => $me ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => self::USER ) );
		WP_Mock::userFunction( 'get_current_blog_id', array( 'return' => 1 ) );
		WP_Mock::userFunction( 'get_option', array( 'return' => static function ( $name, $fallback = false ) { return $fallback; } ) );
		WP_Mock::passthruFunction( 'wp_unslash' );
		WP_Mock::userFunction(
			'get_userdata',
			array(
				'return' => static function ( $id ) use ( $me ) {
					if ( self::USER === (int) $id ) {
						return $me;
					}
					if ( self::ADMIN !== (int) $id ) {
						return false;
					}
					$u               = new R31R1User();
					$u->ID           = self::ADMIN;
					$u->user_login   = 'admin';
					$u->user_email   = 'owner@example.test';
					$u->display_name = 'Site Owner';
					return $u;
				},
			)
		);
	}

	protected function tearDown(): void {
		unset( $_SERVER['HTTP_AUTHORIZATION'], $GLOBALS['asc_ut_user_meta'] );
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		WP_Mock::tearDown();
	}

	public function test_review_masking_does_not_reveal_other_actor_login_inside_words(): void {
		WP_Mock::onFilter( 'ai_site_connector_oauth_authorization_servers' )->with( array() )->reply( array( self::ISSUER ) );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer TEST_FAKE_TOKEN';
		$this->assertTrue( \AI_Site_Connector_Permissions::is_ai_request() );

		$real = self::REAL;
		$res  = $real::tool_query( array() );
		$this->assertIsArray( $res );
		$row = $res['rows'][0];
		$this->assertSame( '', $row['actor_login'], 'actor login is hidden from the AI client' );
		$this->assertStringNotContainsString( '[user]istrator', $row['message'], 'masking marks the "admin" inside "Administrator", revealing the actor login' );
		$this->assertSame( self::MESSAGE, $row['message'], 'a row that never names the actor login must come back unchanged' );
	}
}

/** WP_User with the profile fields the audit-log tool reads. */
class R31R1User extends \WP_User {
	/** @var string */
	public $user_login = '';
	/** @var string */
	public $user_email = '';
	/** @var string */
	public $display_name = '';
}
