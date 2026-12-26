<?php
/**
 * Unit tests for AI_Site_Connector_User_Manager (QA-19): AI user creation
 * validates every input, refuses roles outside the allowlist and never
 * reuses an existing account. UX-32: wizard username/email suggestions.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class UserManagerTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-user-manager.php';
		\AI_Site_Connector_Audit_Log::$recorded = array();

		WP_Mock::userFunction(
			'wp_parse_args',
			array(
				'return' => static function ( $args, $defaults ) {
					return array_merge( $defaults, (array) $args );
				},
			)
		);
		WP_Mock::userFunction(
			'sanitize_email',
			array(
				'return' => static function ( $email ) {
					return (string) preg_replace( '/[^a-z0-9@._+&\-]/i', '', (string) $email );
				},
			)
		);
		WP_Mock::userFunction(
			'is_email',
			array(
				'return' => static function ( $email ) {
					return false !== filter_var( $email, FILTER_VALIDATE_EMAIL );
				},
			)
		);
		WP_Mock::userFunction( 'current_user_can' )->with( 'create_users' )->andReturn( true )->byDefault();
		WP_Mock::userFunction( 'current_user_can' )->with( 'promote_users' )->andReturn( true )->byDefault();
		WP_Mock::userFunction( 'get_editable_roles' )->andReturnUsing(
			static function () {
				return wp_roles()->roles;
			}
		)->byDefault();
		WP_Mock::userFunction(
			'wp_roles',
			array(
				'return' => (object) array(
					'roles' => array(
						'administrator'    => array( 'name' => 'Administrator' ),
						'editor'           => array( 'name' => 'Editor' ),
						'author'           => array( 'name' => 'Author' ),
						'subscriber'       => array( 'name' => 'Subscriber' ),
						'ai_site_operator' => array( 'name' => 'AI Site Operator' ),
					),
				),
			)
		);
	}

	protected function tearDown(): void {
		\AI_Site_Connector_Audit_Log::$recorded = array();
		WP_Mock::tearDown();
	}

	private function code( $result ): string {
		return $result instanceof \WP_Error ? $result->get_error_code() : 'ok';
	}

	private function no_existing_users(): void {
		WP_Mock::userFunction( 'username_exists', array( 'return' => false ) );
		WP_Mock::userFunction( 'email_exists', array( 'return' => false ) );
	}

	public function test_allowed_roles_are_admin_editor_and_operator_only(): void {
		$this->assertSame(
			array(
				'administrator'    => 'Administrator',
				'editor'           => 'Editor',
				'ai_site_operator' => 'AI Site Operator',
			),
			\AI_Site_Connector_User_Manager::allowed_roles()
		);
	}

	public function test_invalid_username_and_email_are_refused_before_any_write(): void {
		WP_Mock::userFunction( 'wp_insert_user', array( 'times' => 0 ) );
		$this->no_existing_users();

		$this->assertSame( 'invalid_username', $this->code( \AI_Site_Connector_User_Manager::create_user( array( 'username' => '***', 'email' => 'ai@example.com' ) ) ) );
		$this->assertSame( 'invalid_email', $this->code( \AI_Site_Connector_User_Manager::create_user( array( 'username' => 'ai-bot', 'email' => '' ) ) ) );
		$this->assertSame( 'invalid_email', $this->code( \AI_Site_Connector_User_Manager::create_user( array( 'username' => 'ai-bot', 'email' => 'not-an-email' ) ) ) );
		$this->assertSame( array(), \AI_Site_Connector_Audit_Log::$recorded );
	}

	/**
	 * R38QA-01: create_user() itself refuses an email over the 100-character
	 * users.user_email column and a display name over the 250-character
	 * display_name column, so WP-CLI is refused like the wizard (R37UX-01).
	 */
	public function test_too_long_email_or_display_name_is_refused_before_any_write(): void {
		WP_Mock::userFunction( 'wp_insert_user', array( 'times' => 0 ) );
		$this->no_existing_users();

		// A valid address (labels under 64 characters) one over the column.
		$long_email = 'ai@' . str_repeat( 'a', 60 ) . '.' . str_repeat( 'b', 24 ) . '.example.test';
		$this->assertSame( 101, strlen( $long_email ) );
		$result = \AI_Site_Connector_User_Manager::create_user( array( 'username' => 'ai-bot', 'email' => $long_email ) );
		$this->assertSame( 'user_email_too_long', $this->code( $result ) );
		$this->assertSame( 'The email address is too long. Use 100 characters or fewer.', $result->get_error_message() );

		$result = \AI_Site_Connector_User_Manager::create_user(
			array(
				'username' => 'ai-bot',
				'email'    => 'ai@example.com',
				'display'  => str_repeat( 'é', 251 ),
			)
		);
		$this->assertSame( 'display_name_too_long', $this->code( $result ) );
		$this->assertSame( 'The display name is too long. Use 250 characters or fewer.', $result->get_error_message() );
		$this->assertSame( array(), \AI_Site_Connector_Audit_Log::$recorded );
	}

	public function test_length_error_counts_characters_at_the_column_limits(): void {
		$this->assertSame( '', \AI_Site_Connector_User_Manager::length_error( str_repeat( 'a', 87 ) . '@example.test', str_repeat( 'é', 250 ) ) );
		$this->assertSame( 'user_email_too_long', \AI_Site_Connector_User_Manager::length_error( str_repeat( 'a', 88 ) . '@example.test', 'AI Agent' ) );
		$this->assertSame( 'display_name_too_long', \AI_Site_Connector_User_Manager::length_error( 'ai@example.com', str_repeat( 'é', 251 ) ) );
	}

	/**
	 * R39QA-02: core's pre_user_email (wp_filter_kses) and
	 * pre_user_display_name (_wp_specialchars) turn '&' into '&amp;', so a
	 * value at the column limit is stored longer and the insert would fail
	 * with db_insert_error. The length check measures the filtered value.
	 */
	public function test_values_core_lengthens_past_the_column_are_refused_before_any_write(): void {
		WP_Mock::userFunction( 'wp_insert_user', array( 'times' => 0 ) );
		$this->no_existing_users();
		$escape = static function ( $value ) {
			return str_replace( '&', '&amp;', $value );
		};

		$email = 'r&d' . str_repeat( 'a', 60 ) . '@' . str_repeat( 'b', 23 ) . '.example.test';
		$this->assertSame( 100, strlen( $email ) );
		WP_Mock::onFilter( 'pre_user_email' )->with( $email )->reply( $escape( $email ) );
		$result = \AI_Site_Connector_User_Manager::create_user( array( 'username' => 'ai-bot', 'email' => $email ) );
		$this->assertSame( 'user_email_too_long', $this->code( $result ) );

		$display = str_repeat( 'R&D ', 62 ) . 'AI';
		$this->assertSame( 250, mb_strlen( $display ) );
		WP_Mock::onFilter( 'pre_user_display_name' )->with( $display )->reply( $escape( $display ) );
		$result = \AI_Site_Connector_User_Manager::create_user(
			array(
				'username' => 'ai-bot',
				'email'    => 'ai@example.com',
				'display'  => $display,
			)
		);
		$this->assertSame( 'display_name_too_long', $this->code( $result ) );
		$this->assertSame( array(), \AI_Site_Connector_Audit_Log::$recorded );
	}

	public function test_length_error_measures_the_filtered_unslashed_value(): void {
		$display = str_repeat( 'a', 249 ) . "'";
		// wp_filter_kses returns the value slashed; wp_insert_user() unslashes it.
		WP_Mock::onFilter( 'pre_user_display_name' )->with( $display )->reply( addslashes( $display ) );
		$this->assertSame( '', \AI_Site_Connector_User_Manager::length_error( 'ai@example.com', $display ) );

		$email = 'r&d' . str_repeat( 'a', 60 ) . '@' . str_repeat( 'b', 23 ) . '.example.test';
		WP_Mock::onFilter( 'pre_user_email' )->with( $email )->reply( str_replace( '&', '&amp;', $email ) );
		$this->assertSame( 'user_email_too_long', \AI_Site_Connector_User_Manager::length_error( $email, 'AI Agent' ) );
	}

	public function test_existing_username_or_email_is_never_reused(): void {
		WP_Mock::userFunction( 'wp_insert_user', array( 'times' => 0 ) );
		WP_Mock::userFunction(
			'username_exists',
			array(
				'return' => static function ( $login ) {
					return 'admin' === $login ? 1 : false;
				},
			)
		);
		WP_Mock::userFunction(
			'email_exists',
			array(
				'return' => static function ( $email ) {
					return 'owner@example.com' === $email ? 1 : false;
				},
			)
		);

		$this->assertSame( 'username_exists', $this->code( \AI_Site_Connector_User_Manager::create_user( array( 'username' => 'admin', 'email' => 'ai@example.com' ) ) ) );
		$this->assertSame( 'email_exists', $this->code( \AI_Site_Connector_User_Manager::create_user( array( 'username' => 'ai-bot', 'email' => 'owner@example.com' ) ) ) );
	}

	public function test_roles_outside_the_allowlist_are_refused(): void {
		WP_Mock::userFunction( 'wp_insert_user', array( 'times' => 0 ) );
		$this->no_existing_users();

		foreach ( array( 'subscriber', 'author', 'shop_manager', '' ) as $role ) {
			$this->assertSame(
				'invalid_role',
				$this->code( \AI_Site_Connector_User_Manager::create_user( array( 'username' => 'ai-bot', 'email' => 'ai@example.com', 'role' => $role ) ) ),
				"role '{$role}'"
			);
		}
	}

	public function test_create_uses_a_strong_random_password_flags_and_audits_the_user(): void {
		$this->no_existing_users();
		WP_Mock::userFunction(
			'wp_generate_password',
			array(
				'times'  => 1,
				'args'   => array( 32, true, true ),
				'return' => 'TEST_FAKE_GENERATED_PASSWORD_000',
			)
		);
		$inserted = null;
		WP_Mock::userFunction(
			'wp_insert_user',
			array(
				'times'  => 1,
				'return' => static function ( $data ) use ( &$inserted ) {
					$inserted = $data;
					return 42;
				},
			)
		);
		WP_Mock::userFunction(
			'update_user_meta',
			array(
				'times' => 1,
				'args'  => array( 42, \AI_Site_Connector_User_Manager::META_KEY_AI_USER, 1 ),
			)
		);

		$id = \AI_Site_Connector_User_Manager::create_user(
			array(
				'username' => 'ai-bot',
				'email'    => 'ai@example.com',
				'role'     => 'editor',
				'display'  => 'AI <b>Bot</b>',
			)
		);

		$this->assertSame( 42, $id );
		$this->assertSame( 'ai-bot', $inserted['user_login'] );
		$this->assertSame( 'ai@example.com', $inserted['user_email'] );
		$this->assertSame( 'editor', $inserted['role'] );
		$this->assertSame( 'TEST_FAKE_GENERATED_PASSWORD_000', $inserted['user_pass'] );
		$this->assertCount( 1, \AI_Site_Connector_Audit_Log::$recorded );
		$this->assertSame( 'ai_user_created', \AI_Site_Connector_Audit_Log::$recorded[0][0] );
		$this->assertSame( 42, \AI_Site_Connector_Audit_Log::$recorded[0][1]['target_user_id'] );
		$this->assertStringNotContainsString( 'TEST_FAKE_GENERATED_PASSWORD_000', (string) wp_json_encode( \AI_Site_Connector_Audit_Log::$recorded ), 'password leaked into the audit log' );
	}

	public function test_insert_failure_is_returned_without_flagging_or_auditing(): void {
		$this->no_existing_users();
		WP_Mock::userFunction( 'wp_generate_password', array( 'return' => 'TEST_FAKE_GENERATED_PASSWORD_000' ) );
		WP_Mock::userFunction( 'wp_insert_user', array( 'return' => new \WP_Error( 'existing_user_login', 'taken' ) ) );
		WP_Mock::userFunction( 'update_user_meta', array( 'times' => 0 ) );

		$this->assertSame( 'existing_user_login', $this->code( \AI_Site_Connector_User_Manager::create_user( array( 'username' => 'ai-bot', 'email' => 'ai@example.com' ) ) ) );
		$this->assertSame( array(), \AI_Site_Connector_Audit_Log::$recorded );
	}

	public function test_is_administrator_checks_the_role(): void {
		WP_Mock::userFunction(
			'get_userdata',
			array(
				'return' => static function ( $id ) {
					if ( 1 === $id ) {
						return (object) array( 'roles' => array( 'administrator' ) );
					}
					return 2 === $id ? (object) array( 'roles' => array( 'editor' ) ) : false;
				},
			)
		);
		$this->assertTrue( \AI_Site_Connector_User_Manager::is_administrator( 1 ) );
		$this->assertFalse( \AI_Site_Connector_User_Manager::is_administrator( 2 ) );
		$this->assertFalse( \AI_Site_Connector_User_Manager::is_administrator( 99 ) );
	}

	/**
	 * A second wizard run is prefilled with a login that is still free,
	 * instead of a fixed "ai-agent" that fails after the redirect.
	 */
	public function test_suggest_username_skips_taken_logins(): void {
		$taken = array( 'ai-agent', 'ai-agent-2' );
		$exists = static function ( $login ) use ( $taken ) {
			return in_array( $login, $taken, true );
		};
		$this->assertSame( 'ai-agent-3', \AI_Site_Connector_User_Manager::suggest_username( 'ai-agent', $exists ) );
		$this->assertSame( 'ai-agent-3', \AI_Site_Connector_User_Manager::suggest_username( 'ai-agent-2', $exists ) );
		$free = static function () {
			return false;
		};
		$this->assertSame( 'ai-agent', \AI_Site_Connector_User_Manager::suggest_username( 'ai-agent', $free ) );
		$this->assertSame( 'ai-agent', \AI_Site_Connector_User_Manager::suggest_username( '!!!', $free ) );
	}

	public function test_suggest_email_tags_the_admin_address(): void {
		$this->assertSame( 'owner+ai-agent-2@example.com', \AI_Site_Connector_User_Manager::suggest_email( 'ai-agent-2', 'owner@example.com' ) );
		$this->assertSame( 'owner+ai-agent@example.com', \AI_Site_Connector_User_Manager::suggest_email( 'ai-agent', 'owner+wp@example.com' ) );
		$this->assertSame( '', \AI_Site_Connector_User_Manager::suggest_email( 'ai-agent', 'not-an-email' ) );
		$this->assertSame( '', \AI_Site_Connector_User_Manager::suggest_email( 'ai-agent', '' ) );
	}

	/**
	 * R18SEC-02: outside WP-CLI, create_user() needs create_users, which
	 * core denies a multisite site admin unless the network allows it.
	 */
	public function test_create_user_without_create_users_is_refused_before_any_write(): void {
		WP_Mock::userFunction( 'current_user_can' )->with( 'create_users' )->andReturn( false );
		WP_Mock::userFunction( 'wp_insert_user', array( 'times' => 0 ) );
		$this->no_existing_users();

		$this->assertFalse( \AI_Site_Connector_User_Manager::current_user_may_create() );
		$this->assertSame(
			'forbidden_create_users',
			$this->code( \AI_Site_Connector_User_Manager::create_user( array( 'username' => 'ai-bot', 'email' => 'ai@example.com', 'role' => 'administrator' ) ) )
		);
		$this->assertSame( array(), \AI_Site_Connector_Audit_Log::$recorded );
	}

	public function test_wp_cli_callers_are_trusted_without_a_current_user(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-user-manager.php' );
		$this->assertStringContainsString( "if ( defined( 'WP_CLI' ) && WP_CLI ) {\n\t\t\treturn true;", $src );
	}
}
