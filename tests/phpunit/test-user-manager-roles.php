<?php
/**
 * R24SEC-01: creating an AI user with a role needs promote_users and a
 * role from get_editable_roles(), as on core's Add New User screen.
 *
 * A custom role (an agency "site manager") with manage_options and
 * create_users, whose editable_roles filter leaves out administrator,
 * used to be able to create an Administrator account through the wizard.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class User_Roles_R24_Redirect extends \RuntimeException {
}

class UserManagerRolesR24SecTest extends TestCase {

	/** Every role on the fake site. */
	const ROLES = array(
		'administrator'    => array( 'name' => 'Administrator' ),
		'editor'           => array( 'name' => 'Editor' ),
		'author'           => array( 'name' => 'Author' ),
		'ai_site_operator' => array( 'name' => 'AI Site Operator' ),
	);

	/** @var array<string, mixed> Fake transient store. */
	private $transients = array();

	/** @var array<string, mixed> */
	private $post_backup = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-user-manager.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		$this->transients  = array();
		$this->post_backup = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test fixture.
		\AI_Site_Connector_Audit_Log::$recorded = array();

		WP_Mock::userFunction( 'wp_roles' )->andReturn( (object) array( 'roles' => self::ROLES ) );
		WP_Mock::userFunction( 'current_user_can' )->with( 'manage_options' )->andReturn( true );
		WP_Mock::userFunction( 'current_user_can' )->with( 'create_users' )->andReturn( true );
		WP_Mock::userFunction( 'wp_parse_args' )->andReturnUsing(
			static function ( $args, $defaults ) {
				return array_merge( $defaults, (array) $args );
			}
		);
		WP_Mock::userFunction( 'sanitize_email' )->andReturnArg( 0 );
		WP_Mock::userFunction( 'is_email' )->andReturn( true );
		WP_Mock::userFunction( 'username_exists' )->andReturn( false );
		WP_Mock::userFunction( 'email_exists' )->andReturn( false );

		$echo = static function ( $s ) {
			echo $s; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test double.
		};
		WP_Mock::userFunction( 'esc_html_e' )->andReturnUsing( $echo );
		WP_Mock::userFunction( 'esc_attr' )->andReturnUsing(
			static function ( $s ) {
				return htmlspecialchars( (string) $s, ENT_QUOTES );
			}
		);
		WP_Mock::userFunction( 'esc_url' )->andReturnArg( 0 );
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 7 );
		WP_Mock::userFunction( 'set_transient' )->andReturnUsing(
			function ( $key, $value ) {
				$this->transients[ $key ] = $value;
				return true;
			}
		);
		WP_Mock::userFunction( 'get_transient' )->andReturnUsing(
			function ( $key ) {
				return array_key_exists( $key, $this->transients ) ? $this->transients[ $key ] : false;
			}
		);
		WP_Mock::userFunction( 'delete_transient' )->andReturnUsing(
			function ( $key ) {
				unset( $this->transients[ $key ] );
				return true;
			}
		);
	}

	protected function tearDown(): void {
		$_POST = $this->post_backup;
		\AI_Site_Connector_Audit_Log::$recorded = array();
		WP_Mock::tearDown();
	}

	/**
	 * The current user's promote_users and the roles editable_roles leaves.
	 *
	 * @param bool          $promote   Whether the user has promote_users.
	 * @param array<string> $editable  Role slugs get_editable_roles() returns.
	 * @param bool          $multisite Whether the site is part of a network.
	 * @param bool          $network   Whether the user has manage_network_users.
	 */
	private function can( bool $promote, array $editable, bool $multisite = false, bool $network = false ): void {
		WP_Mock::userFunction( 'is_multisite' )->andReturn( $multisite );
		WP_Mock::userFunction( 'current_user_can' )->with( 'manage_network_users' )->andReturn( $network );
		WP_Mock::userFunction( 'current_user_can' )->with( 'promote_users' )->andReturn( $promote );
		WP_Mock::userFunction( 'get_editable_roles' )->andReturn( array_intersect_key( self::ROLES, array_flip( $editable ) ) );
	}

	private function code( $result ): string {
		return $result instanceof \WP_Error ? $result->get_error_code() : 'ok';
	}

	private function create( string $role ) {
		return \AI_Site_Connector_User_Manager::create_user(
			array(
				'username' => 'ai-bot',
				'email'    => 'ai@example.com',
				'role'     => $role,
			)
		);
	}

	private function render(): string {
		WP_Mock::userFunction( 'admin_url' )->andReturn( 'https://example.com/wp-admin/admin-post.php' );
		WP_Mock::userFunction( 'get_option' )->with( 'admin_email', '' )->andReturn( 'owner@example.com' );
		WP_Mock::userFunction( 'wp_create_nonce' )->andReturn( 'NONCE' );
		WP_Mock::userFunction( 'wp_referer_field' )->andReturn( '' );
		WP_Mock::userFunction( 'selected' )->andReturnUsing(
			static function ( $a, $b ) {
				$out = $a === $b ? " selected='selected'" : '';
				echo $out; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test double of selected().
				return $out;
			}
		);
		ob_start();
		\AI_Site_Connector_Admin_Wizard::render_wizard();
		return (string) ob_get_clean();
	}

	/* ------------------------------------------------------- User_Manager */

	public function test_assignable_roles_follow_the_editable_roles_filter(): void {
		$this->can( true, array( 'editor', 'author', 'ai_site_operator' ) );
		$this->assertSame(
			array(
				'editor'           => 'Editor',
				'ai_site_operator' => 'AI Site Operator',
			),
			\AI_Site_Connector_User_Manager::assignable_roles()
		);
	}

	public function test_assignable_roles_are_empty_without_promote_users(): void {
		$this->can( false, array_keys( self::ROLES ) );
		$this->assertSame( array(), \AI_Site_Connector_User_Manager::assignable_roles() );
	}

	public function test_administrator_left_out_of_editable_roles_is_refused_before_any_write(): void {
		$this->can( true, array( 'editor', 'author', 'ai_site_operator' ) );
		WP_Mock::userFunction( 'wp_insert_user', array( 'times' => 0 ) );
		WP_Mock::userFunction( 'update_user_meta', array( 'times' => 0 ) );

		$result = $this->create( 'administrator' );
		$this->assertSame( 'forbidden_role', $this->code( $result ) );
		$this->assertStringContainsString( 'Administrator', $result->get_error_message() );
		$this->assertSame( array(), \AI_Site_Connector_Audit_Log::$recorded );
	}

	public function test_any_role_is_refused_without_promote_users(): void {
		$this->can( false, array_keys( self::ROLES ) );
		WP_Mock::userFunction( 'wp_insert_user', array( 'times' => 0 ) );

		foreach ( array( 'administrator', 'editor', 'ai_site_operator' ) as $role ) {
			$this->assertSame( 'forbidden_promote_users', $this->code( $this->create( $role ) ), $role );
		}
		$this->assertSame( array(), \AI_Site_Connector_Audit_Log::$recorded );
	}

	public function test_an_editable_role_is_still_created(): void {
		$this->can( true, array( 'editor', 'ai_site_operator' ) );
		WP_Mock::userFunction( 'wp_generate_password' )->andReturn( 'TEST_FAKE_GENERATED_PASSWORD_000' );
		WP_Mock::userFunction( 'wp_insert_user', array( 'times' => 1, 'return' => 42 ) );
		WP_Mock::userFunction( 'update_user_meta', array( 'times' => 1 ) );

		$this->assertSame( 42, $this->create( 'editor' ) );
	}

	/* ------------------------------------------------------------- Wizard */

	public function test_wizard_offers_only_editable_roles_and_no_admin_confirmation(): void {
		$this->can( true, array( 'editor', 'author', 'ai_site_operator' ) );
		$html = $this->render();

		$this->assertStringContainsString( '<form', $html );
		$this->assertStringContainsString( 'value="editor"', $html );
		$this->assertStringContainsString( "value=\"ai_site_operator\"  selected='selected'", $html );
		$this->assertStringNotContainsString( 'value="administrator"', $html );
		$this->assertStringNotContainsString( 'ai_admin_confirm', $html );
	}

	/**
	 * R25UX-01: with the operator role left out, Editor is preselected over
	 * Administrator (which core lists first), and the copy no longer
	 * recommends a role that is not on the page.
	 */
	public function test_wizard_preselects_editor_when_operator_role_is_not_offered(): void {
		$this->can( true, array( 'editor', 'administrator' ) );
		$html = $this->render();

		$this->assertStringContainsString( "value=\"editor\"  selected='selected'", $html );
		$this->assertStringNotContainsString( "value=\"administrator\"  selected='selected'", $html );
		$this->assertStringNotContainsString( 'value="ai_site_operator"', $html );
		$this->assertStringNotContainsString( 'We recommend "AI Site Operator"', $html );
		$this->assertStringNotContainsString( 'AI Site Operator is the recommended least-privilege option.', $html );
		$this->assertStringContainsString( 'AI Site Operator, the recommended least-privilege role, is not offered', $html );
		$this->assertStringContainsString( 'The lowest role you may give is selected by default.', $html );
	}

	public function test_wizard_keeps_the_operator_recommendation_when_operator_is_offered(): void {
		$this->can( true, array_keys( self::ROLES ) );
		$html = $this->render();

		$this->assertStringContainsString( "value=\"ai_site_operator\"  selected='selected'", $html );
		$this->assertStringContainsString( 'AI Site Operator is the recommended least-privilege option.', $html );
		$this->assertStringNotContainsString( 'is not offered', $html );
	}

	public function test_default_role_falls_back_through_least_privilege_order(): void {
		$this->assertSame( 'ai_site_operator', \AI_Site_Connector_Admin_Wizard::default_role( array( 'administrator' => 'A', 'editor' => 'E', 'ai_site_operator' => 'O' ) ) );
		$this->assertSame( 'editor', \AI_Site_Connector_Admin_Wizard::default_role( array( 'administrator' => 'A', 'editor' => 'E' ) ) );
		$this->assertSame( 'administrator', \AI_Site_Connector_Admin_Wizard::default_role( array( 'administrator' => 'A' ) ) );
		$this->assertSame( '', \AI_Site_Connector_Admin_Wizard::default_role( array() ) );
	}

	public function test_wizard_keeps_the_admin_confirmation_when_administrator_is_editable(): void {
		$this->can( true, array_keys( self::ROLES ) );
		$html = $this->render();

		$this->assertStringContainsString( 'value="administrator"', $html );
		$this->assertStringContainsString( 'id="asc-admin-warn-row"', $html );
	}

	public function test_wizard_hides_the_form_when_no_role_may_be_given(): void {
		$this->can( false, array_keys( self::ROLES ) );
		$html = $this->render();

		$this->assertStringNotContainsString( '<form', $html );
		$this->assertStringNotContainsString( 'ai_site_connector_create_user', $html );
		$this->assertStringContainsString( 'cannot give new users any of the roles', $html );
	}

	/**
	 * A forged POST with the Administrator role and the right phrase is
	 * still refused when Administrator is not an editable role.
	 */
	public function test_handler_refuses_a_forged_administrator_post(): void {
		$this->can( true, array( 'editor', 'ai_site_operator' ) );
		WP_Mock::userFunction( 'check_admin_referer' )->once()->andReturn( 1 );
		WP_Mock::userFunction( 'wp_unslash' )->andReturnArg( 0 );
		WP_Mock::userFunction( 'admin_url' )->andReturn( 'https://example.com/wp-admin/tools.php' );
		WP_Mock::userFunction( 'add_query_arg' )->andReturn( 'https://example.com/wp-admin/tools.php?page=ai-site-connector' );
		WP_Mock::userFunction( 'wp_insert_user', array( 'times' => 0 ) );
		WP_Mock::userFunction( 'wp_safe_redirect' )->andReturnUsing(
			static function () {
				throw new User_Roles_R24_Redirect( 'redirect' );
			}
		);
		$_POST = array(
			'ai_username'      => 'ai-takeover',
			'ai_email'         => 'attacker@example.test',
			'ai_role'          => 'administrator',
			'ai_admin_confirm' => \AI_Site_Connector_Admin_Page::ADMIN_CONFIRM_PHRASE,
		);
		try {
			\AI_Site_Connector_Admin_Wizard::handle_create_user();
			$this->fail( 'handler did not redirect' );
		} catch ( User_Roles_R24_Redirect $e ) {
			$this->assertSame( 'redirect', $e->getMessage() );
		}

		$kept = \AI_Site_Connector_Admin_Wizard::take_wizard_input();
		$this->assertSame( 'forbidden_role', $kept['error'] );
		$this->assertSame( array(), \AI_Site_Connector_Audit_Log::$recorded );
	}

	/* ----------------------------------------- R26UX-01: multisite site admin */

	/**
	 * R26UX-01: on multisite a site admin without manage_network_users can
	 * mint Application Passwords only for operator-only users, so the wizard
	 * offers AI Site Operator alone and says why.
	 */
	public function test_multisite_site_admin_is_offered_only_the_operator_role(): void {
		$this->can( true, array_keys( self::ROLES ), true, false );

		$this->assertTrue( \AI_Site_Connector_User_Manager::limited_to_operator_role() );
		$this->assertSame( array( 'ai_site_operator' => 'AI Site Operator' ), \AI_Site_Connector_User_Manager::assignable_roles() );

		$html = $this->render();
		$this->assertStringContainsString( "value=\"ai_site_operator\"  selected='selected'", $html );
		$this->assertStringNotContainsString( 'value="editor"', $html );
		$this->assertStringNotContainsString( 'value="administrator"', $html );
		$this->assertStringNotContainsString( 'ai_admin_confirm', $html );
		$this->assertStringContainsString( 'Only AI Site Operator is offered', $html );
		$this->assertStringContainsString( 'can only manage Application Passwords of AI Site Operator users', $html );
	}

	public function test_multisite_site_admin_is_refused_an_editor_ai_user_before_any_write(): void {
		$this->can( true, array_keys( self::ROLES ), true, false );
		WP_Mock::userFunction( 'wp_insert_user', array( 'times' => 0 ) );
		WP_Mock::userFunction( 'update_user_meta', array( 'times' => 0 ) );

		foreach ( array( 'editor', 'administrator' ) as $role ) {
			$result = $this->create( $role );
			$this->assertSame( 'forbidden_role_multisite', $this->code( $result ), $role );
			$this->assertStringContainsString( 'AI Site Operator', $result->get_error_message() );
		}
		$this->assertSame( array(), \AI_Site_Connector_Audit_Log::$recorded );
	}

	public function test_multisite_site_admin_may_still_create_an_operator_ai_user(): void {
		$this->can( true, array_keys( self::ROLES ), true, false );
		WP_Mock::userFunction( 'wp_generate_password' )->andReturn( 'TEST_FAKE_GENERATED_PASSWORD_000' );
		WP_Mock::userFunction( 'wp_insert_user', array( 'times' => 1, 'return' => 43 ) );
		WP_Mock::userFunction( 'update_user_meta', array( 'times' => 1 ) );

		$this->assertSame( 43, $this->create( 'ai_site_operator' ) );
	}

	public function test_multisite_site_admin_without_the_operator_role_gets_a_network_notice(): void {
		$this->can( true, array( 'editor', 'administrator' ), true, false );
		$html = $this->render();

		$this->assertStringNotContainsString( '<form', $html );
		$this->assertStringContainsString( 'Ask a network administrator to create the AI user.', $html );
		$this->assertStringNotContainsString( 'cannot give new users any of the roles', $html );
	}

	public function test_network_admin_on_multisite_keeps_every_editable_role(): void {
		$this->can( true, array_keys( self::ROLES ), true, true );

		$this->assertFalse( \AI_Site_Connector_User_Manager::limited_to_operator_role() );
		$this->assertSame(
			array(
				'administrator'    => 'Administrator',
				'editor'           => 'Editor',
				'ai_site_operator' => 'AI Site Operator',
			),
			\AI_Site_Connector_User_Manager::assignable_roles()
		);
		$html = $this->render();
		$this->assertStringContainsString( 'value="editor"', $html );
		$this->assertStringNotContainsString( 'Only AI Site Operator is offered', $html );
	}

	/* ------------------------------------- R34UX-01: translated role names */

	/**
	 * A German site: translate_user_role() (the 'default' text domain)
	 * translates the core role names, and the plugin's own text domain
	 * translates the operator name, which add_role() stored in English.
	 */
	private function german(): void {
		$core = array(
			'Administrator' => 'Administrator (de)',
			'Editor'        => 'Redakteur',
		);
		WP_Mock::userFunction( 'translate_user_role' )->andReturnUsing(
			static function ( $name ) use ( $core ) {
				return isset( $core[ $name ] ) ? $core[ $name ] : $name;
			}
		);
		WP_Mock::userFunction( '__' )->andReturnUsing(
			static function ( $text, $domain = 'default' ) {
				if ( 'ai-site-connector' === $domain && 'AI Site Operator' === $text ) {
					return 'KI-Website-Operator';
				}
				// translate_user_role() is the only way core names may be translated.
				return isset( self::ROLES[ strtolower( (string) $text ) ] ) ? 'UNTRANSLATED:' . $text : $text;
			}
		);
	}

	public function test_role_label_translates_core_roles_and_the_operator_role(): void {
		$this->german();
		$this->assertSame( 'Redakteur', \AI_Site_Connector_User_Manager::role_label( 'editor' ) );
		$this->assertSame( 'Redakteur', \AI_Site_Connector_User_Manager::role_label( 'editor', 'Editor' ) );
		$this->assertSame( 'KI-Website-Operator', \AI_Site_Connector_User_Manager::role_label( 'ai_site_operator' ) );
		$this->assertSame( 'KI-Website-Operator', \AI_Site_Connector_User_Manager::role_label( 'ai_site_operator', 'AI Site Operator' ) );
		$this->assertSame( 'removed_role', \AI_Site_Connector_User_Manager::role_label( 'removed_role' ) );
	}

	public function test_allowed_and_assignable_roles_are_translated(): void {
		$this->german();
		$this->can( true, array_keys( self::ROLES ) );
		$expected = array(
			'administrator'    => 'Administrator (de)',
			'editor'           => 'Redakteur',
			'ai_site_operator' => 'KI-Website-Operator',
		);
		$this->assertSame( $expected, \AI_Site_Connector_User_Manager::allowed_roles() );
		$this->assertSame( $expected, \AI_Site_Connector_User_Manager::assignable_roles() );
	}

	public function test_wizard_role_dropdown_shows_translated_names(): void {
		$this->german();
		$this->can( true, array_keys( self::ROLES ) );
		$html = $this->render();

		$this->assertMatchesRegularExpression( '#<option value="editor"[^>]*>Redakteur</option>#', $html );
		$this->assertMatchesRegularExpression( '#<option value="ai_site_operator"[^>]*>KI-Website-Operator</option>#', $html );
		$this->assertMatchesRegularExpression( '#<option value="administrator"[^>]*>Administrator \(de\)</option>#', $html );
	}

	public function test_forbidden_role_refusal_names_the_translated_role(): void {
		$this->german();
		$this->can( true, array( 'editor', 'ai_site_operator' ) );
		WP_Mock::userFunction( 'wp_insert_user', array( 'times' => 0 ) );

		$result = $this->create( 'administrator' );
		$this->assertSame( 'forbidden_role', $this->code( $result ) );
		$this->assertStringContainsString( 'the Administrator (de) role', $result->get_error_message() );
	}

	public function test_multisite_refusal_names_the_translated_roles(): void {
		$this->german();
		$this->can( true, array_keys( self::ROLES ), true, false );
		WP_Mock::userFunction( 'wp_insert_user', array( 'times' => 0 ) );

		$result = $this->create( 'editor' );
		$this->assertSame( 'forbidden_role_multisite', $this->code( $result ) );
		$message = $result->get_error_message();
		$this->assertStringContainsString( 'the Redakteur role', $message );
		$this->assertStringContainsString( 'KI-Website-Operator users', $message );
		$this->assertStringNotContainsString( 'AI Site Operator', $message );
	}
}
