<?php
/**
 * R31UX-01: the Connection tab's "Sign in as" list includes AI users that
 * hold no connector Application Password yet, as its search help says.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AdminConnectionR31uxTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-application-passwords.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-meta.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-user-manager.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-onboarding.php';
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private static function user( int $id, string $login ) {
		return (object) array(
			'ID'           => $id,
			'user_login'   => $login,
			'user_email'   => $login . '@example.test',
			'display_name' => $login,
		);
	}

	/**
	 * A site where the wizard just made an operator-role AI user (900) and a
	 * managed-meta AI user (901), neither holding a connector password, and
	 * nobody else holds one either.
	 */
	public function test_sign_in_as_candidates_include_password_less_ai_users(): void {
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => 1 ) );
		WP_Mock::userFunction(
			'get_users',
			array(
				'return' => static function ( $args ) {
					if ( isset( $args['meta_query'] ) ) {
						return array(); // credential_holder_ids(): no connector passwords yet.
					}
					if ( isset( $args['role'] ) ) {
						return array( 900 );
					}
					if ( isset( $args['meta_key'] ) ) {
						return array( 901 );
					}
					if ( isset( $args['include'] ) ) {
						$logins = array(
							1   => 'admin',
							900 => 'ai-operator',
							901 => 'ai-managed',
						);
						$out    = array();
						foreach ( $args['include'] as $id ) {
							$out[] = self::user( $id, $logins[ $id ] );
						}
						return $out;
					}
					return array();
				},
			)
		);
		$this->assertSame( array(), \AI_Site_Connector_User_Manager::credential_holder_ids() );

		// The same candidate IDs the Connection tab passes (no last-tested user).
		$users = \AI_Site_Connector_User_Manager::list_candidate_users( array_merge( \AI_Site_Connector_User_Manager::credential_holder_ids(), array( 0, get_current_user_id() ) ), '' );
		$ids   = array_map(
			static function ( $u ) {
				return (int) $u->ID;
			},
			$users
		);
		sort( $ids );
		$this->assertSame( array( 1, 900, 901 ), $ids );
	}

	public function test_connection_tab_builds_sign_in_as_from_list_candidate_users(): void {
		$conn = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-admin-connection.php' );
		$this->assertStringContainsString(
			'$live_users = AI_Site_Connector_Admin_App_Passwords::manageable_users( AI_Site_Connector_User_Manager::list_candidate_users( array_merge( AI_Site_Connector_User_Manager::credential_holder_ids(), array( $live_pick, get_current_user_id() ) ), $live_search ) );',
			$conn
		);
		$um = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-user-manager.php' );
		// The AI users come from list_candidate_users() itself, for every picker.
		$this->assertStringContainsString( "\$ids    = array_map( 'intval', array_merge( AI_Site_Connector_Onboarding::ai_user_ids(), \$include ) );", $um );
	}
}
