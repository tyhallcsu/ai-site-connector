<?php
/**
 * R38SEC-01: an AI client (an AI credential's Application Password or an
 * OAuth Bearer AI client) does not hold unfiltered_html or
 * unfiltered_upload for its own user, even on an Administrator, so core's
 * kses_init() (which asks current_user_can( 'unfiltered_html' ) when the
 * user is set) turns kses on for whatever it saves. Cookie sessions and
 * ordinary Application Passwords keep them; the
 * ai_site_connector_allow_ai_unfiltered_html filter opts AI clients in.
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
class SecurityR38SecTest extends TestCase {

	const USER   = 7;
	const ISSUER = 'https://auth.example.test';

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once __DIR__ . '/fixtures/wp-user-stub.php';
		foreach ( array( 'permissions', 'app-password-resolver', 'discovery' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['wp_rest_auth_cookie'] );

		$me               = new \WP_User();
		$me->ID           = self::USER;
		$me->roles        = array( 'administrator' );
		$me->user_login   = 'aiop';
		$GLOBALS['current_user'] = $me;
		WP_Mock::userFunction( 'wp_get_current_user', array( 'return' => $me ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => self::USER ) );
		WP_Mock::userFunction( 'get_userdata', array( 'return' => $me ) );
		WP_Mock::userFunction( 'get_option', array( 'return' => false ) );
		WP_Mock::passthruFunction( 'wp_unslash' );
	}

	protected function tearDown(): void {
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['wp_rest_auth_cookie'], $GLOBALS['current_user'] );
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		WP_Mock::tearDown();
	}

	/** Sign this PHP request in with an Application Password the plugin minted. */
	private function ai_app_password(): void {
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'test-fake-uuid', 'app_id' => \AI_Site_Connector_Permissions::PLUGIN_APP_ID ) );
		$this->assertTrue( \AI_Site_Connector_Permissions::is_ai_request() );
	}

	/** Sign this PHP request in as an OAuth Bearer AI client. */
	private function ai_bearer(): void {
		WP_Mock::onFilter( 'ai_site_connector_oauth_authorization_servers' )->with( array() )->reply( array( self::ISSUER ) );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer TEST_FAKE_TOKEN';
		$this->assertTrue( \AI_Site_Connector_Permissions::is_ai_request() );
	}

	/**
	 * What core's map_meta_cap() would have required, after the filter.
	 *
	 * @param string $cap     Capability.
	 * @param int    $user_id User being checked.
	 * @return string[]
	 */
	private static function caps( string $cap, int $user_id = self::USER ): array {
		return \AI_Site_Connector_Permissions::drop_unfiltered_caps_for_ai( array( $cap ), $cap, $user_id, array() );
	}

	public function test_hook_is_registered_last_on_map_meta_cap(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-permissions.php' );
		$this->assertSame( 1, preg_match( "/add_filter\\(\\s*'map_meta_cap',\\s*array\\(\\s*__CLASS__,\\s*'drop_unfiltered_caps_for_ai'\\s*\\),\\s*PHP_INT_MAX,\\s*4\\s*\\)/", $source ) );
	}

	/**
	 * R40QA-01 / R40SEC-01: core's wp_insert_post() runs
	 * wp_insert_attachment_data, not wp_insert_post_data, for attachments,
	 * so the keep-unchanged-fields rule must be on both, or an AI
	 * title-only media update strips an admin's iframe from the stored
	 * caption (post_excerpt) and description (post_content).
	 */
	public function test_keep_unchanged_fields_also_runs_for_attachments(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-permissions.php' );
		$this->assertSame( 1, preg_match( "/add_filter\\(\\s*'wp_insert_post_data',\\s*array\\(\\s*__CLASS__,\\s*'keep_unchanged_fields_for_ai'\\s*\\),\\s*PHP_INT_MAX,\\s*4\\s*\\)/", $source ) );
		$this->assertSame( 1, preg_match( "/add_filter\\(\\s*'wp_insert_attachment_data',\\s*array\\(\\s*__CLASS__,\\s*'keep_unchanged_fields_for_ai'\\s*\\),\\s*PHP_INT_MAX,\\s*4\\s*\\)/", $source ), 'attachments too' );

		require_once __DIR__ . '/fixtures/class-wp-post-stub.php';
		$description = '<p>Desc</p><iframe src="https://example.invalid/embed/TEST_FAKE_VIDEO"></iframe>';
		$caption     = 'Caption <iframe src="https://example.invalid/embed/TEST_FAKE_VIDEO"></iframe>';
		WP_Mock::userFunction(
			'get_post',
			array(
				'return' => new \WP_Post(
					array(
						'ID'           => 42,
						'post_type'    => 'attachment',
						'post_title'   => 'Old title',
						'post_content' => $description,
						'post_excerpt' => $caption,
					)
				),
			)
		);
		WP_Mock::userFunction( 'wp_slash', array( 'return_arg' => 0 ) );
		// What core hands the filter after kses ran on the merged update.
		$data        = array(
			'post_type'    => 'attachment',
			'post_title'   => 'New title',
			'post_content' => '<p>Desc</p>',
			'post_excerpt' => 'Caption ',
		);
		$unsanitized = array(
			'ID'           => 42,
			'post_type'    => 'attachment',
			'post_title'   => 'New title',
			'post_content' => $description,
			'post_excerpt' => $caption,
		);
		$kept        = array_merge(
			$data,
			array(
				'post_content' => $description,
				'post_excerpt' => $caption,
			)
		);

		$this->assertSame( $data, \AI_Site_Connector_Permissions::keep_unchanged_fields_for_ai( $data, array(), $unsanitized, true ), 'human session left alone' );
		$this->ai_app_password();
		$this->assertSame( $kept, \AI_Site_Connector_Permissions::keep_unchanged_fields_for_ai( $data, array(), $unsanitized, true ) );
		$changed = array_merge( $unsanitized, array( 'post_excerpt' => $caption . '<script>x</script>' ) );
		$this->assertSame( 'Caption ', \AI_Site_Connector_Permissions::keep_unchanged_fields_for_ai( $data, array(), $changed, true )['post_excerpt'], 'a caption the client changed stays filtered' );
	}

	/**
	 * R42QA-01: core saves a revision after an AI update through
	 * _wp_put_post_revision(), a wp_insert_post() with no ID and post_type
	 * 'revision', so kses runs on it as a fresh insert. A revision field
	 * equal to the parent's stored value keeps it as it is; a changed one
	 * (an autosave of new content) stays filtered.
	 */
	public function test_ai_revision_of_unchanged_fields_keeps_the_parent_markup(): void {
		require_once __DIR__ . '/fixtures/class-wp-post-stub.php';
		$content = '<p>Intro</p><iframe src="https://example.invalid/embed/TEST_FAKE_VIDEO"></iframe><script>TEST_FAKE_SCRIPT()</script>';
		WP_Mock::userFunction(
			'get_post',
			array(
				'args'   => array( 42 ),
				'return' => new \WP_Post(
					array(
						'ID'           => 42,
						'post_type'    => 'post',
						'post_title'   => 'Renamed',
						'post_content' => $content,
						'post_excerpt' => '',
					)
				),
			)
		);
		WP_Mock::userFunction( 'wp_slash', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'has_filter', array( 'return' => false ) );
		// What core hands the filter for the revision after kses ran on it.
		$data        = array(
			'post_type'    => 'revision',
			'post_parent'  => 42,
			'post_title'   => 'Renamed',
			'post_content' => '<p>Intro</p>TEST_FAKE_SCRIPT()',
			'post_excerpt' => '',
		);
		$unsanitized = array(
			'post_type'    => 'revision',
			'post_parent'  => 42,
			'post_title'   => 'Renamed',
			'post_content' => $content,
			'post_excerpt' => '',
		);

		$this->assertSame( $data, \AI_Site_Connector_Permissions::keep_unchanged_fields_for_ai( $data, array(), $unsanitized, false ), 'human session left alone' );
		$this->ai_app_password();
		$this->assertSame( $content, \AI_Site_Connector_Permissions::keep_unchanged_fields_for_ai( $data, array(), $unsanitized, false )['post_content'], 'revision keeps the parent markup' );
		$this->assertSame( $content, \AI_Site_Connector_Permissions::keep_unchanged_fields_for_ai( $data, array(), $unsanitized )['post_content'], 'pre-6.0 three-argument call too' );
		$changed = array_merge( $unsanitized, array( 'post_content' => $content . '<script>TEST_FAKE_NEW()</script>' ) );
		$this->assertSame( $data['post_content'], \AI_Site_Connector_Permissions::keep_unchanged_fields_for_ai( $data, array(), $changed, false )['post_content'], 'changed revision content stays filtered' );
		$plain = array_merge( $data, array( 'post_type' => 'post', 'post_parent' => 42 ) );
		$this->assertSame( $plain, \AI_Site_Connector_Permissions::keep_unchanged_fields_for_ai( $plain, array(), array_merge( $unsanitized, array( 'post_type' => 'post' ) ), false ), 'a new non-revision child post is left to kses' );
	}

	public function test_ai_app_password_on_an_administrator_loses_unfiltered_caps(): void {
		$this->ai_app_password();
		$this->assertSame( array( 'do_not_allow' ), self::caps( 'unfiltered_html' ) );
		$this->assertSame( array( 'do_not_allow' ), self::caps( 'unfiltered_upload' ) );
		$this->assertSame( array( 'edit_posts' ), self::caps( 'edit_posts' ), 'other capabilities are untouched' );
	}

	/**
	 * What core's map_meta_cap() requires for edit_css (the primitive
	 * unfiltered_html), after the filter.
	 */
	private static function edit_css_caps(): array {
		return \AI_Site_Connector_Permissions::drop_unfiltered_caps_for_ai( array( 'unfiltered_html' ), 'edit_css', self::USER, array() );
	}

	/**
	 * R58SEC-02: core maps edit_css to unfiltered_html but passes the
	 * filter 'edit_css', so an AI client on an Administrator kept it and
	 * could store site-wide custom CSS.
	 */
	public function test_ai_app_password_loses_edit_css(): void {
		$this->assertSame( array( 'unfiltered_html' ), self::edit_css_caps(), 'cookie session' );
		$this->ai_app_password();
		$this->assertSame( array( 'do_not_allow' ), self::edit_css_caps() );
		WP_Mock::onFilter( 'ai_site_connector_allow_ai_unfiltered_html' )->with( false, 'edit_css', self::USER )->reply( true );
		$this->assertSame( array( 'unfiltered_html' ), self::edit_css_caps(), 'opted in' );
	}

	public function test_bearer_ai_client_loses_edit_css(): void {
		$this->ai_bearer();
		$this->assertSame( array( 'do_not_allow' ), self::edit_css_caps() );
	}

	/**
	 * R58SEC-02: without edit_css core drops every css string from the
	 * global styles an AI client saves. One it left as stored is put back;
	 * one it added or changed is not, also when the stored CSS holds a '>'
	 * that kses would alter.
	 */
	public function test_global_styles_keep_only_unchanged_css(): void {
		require_once __DIR__ . '/fixtures/class-wp-post-stub.php';
		$doc    = static function ( array $styles ): string {
			return (string) json_encode( array( 'styles' => $styles, 'isGlobalStylesUserThemeJSON' => true, 'version' => 3 ), JSON_UNESCAPED_SLASHES );
		};
		$stored = $doc(
			array(
				'css'    => 'nav > a{color:red}',
				'blocks' => array( 'core/quote' => array( 'css' => 'margin:0' ) ),
			)
		);
		WP_Mock::userFunction( 'get_post', array( 'return' => new \WP_Post( array( 'ID' => 42, 'post_type' => 'wp_global_styles', 'post_content' => $stored ) ) ) );
		WP_Mock::userFunction( 'wp_slash', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'has_filter', array( 'return' => 10 ) );
		WP_Mock::userFunction(
			'wp_filter_post_kses',
			array(
				'return' => static function ( $html ) {
					return str_replace( '>', '&gt;', $html );
				},
			)
		);
		WP_Mock::userFunction(
			'wp_json_encode',
			array(
				'return' => static function ( $value, $flags = 0 ) {
					return json_encode( $value, $flags );
				},
			)
		);
		$color    = array( 'color' => array( 'text' => '#123456' ) );
		$filtered = array( 'post_type' => 'wp_global_styles', 'post_content' => $doc( $color ) );
		$save     = static function ( array $styles ) use ( $doc, $filtered ): array {
			$data = \AI_Site_Connector_Permissions::keep_unchanged_fields_for_ai( $filtered, array(), array( 'ID' => 42, 'post_type' => 'wp_global_styles', 'post_content' => $doc( $styles ) ), true );
			return json_decode( $data['post_content'], true )['styles'];
		};
		$quote    = array( 'core/quote' => array( 'css' => 'margin:0' ) );

		$this->ai_app_password();
		$this->assertSame(
			$color + array( 'css' => 'nav > a{color:red}', 'blocks' => $quote ),
			$save( $color + array( 'css' => 'nav > a{color:red}', 'blocks' => $quote ) ),
			'unchanged css survives a color change'
		);
		$this->assertSame(
			$color + array( 'blocks' => $quote ),
			$save( $color + array( 'css' => 'body{display:none}', 'blocks' => $quote ) ),
			'changed css stays removed'
		);
		$this->assertSame(
			$color,
			$save( $color + array( 'blocks' => array( 'core/quote' => array( 'css' => 'nav > a{color:red}' ), 'core/code' => array( 'css' => 'margin:0' ) ) ) ),
			'stored css moved elsewhere stays removed'
		);
		$this->assertSame( $color, $save( $color ), 'css the client left out is not brought back' );
	}

	public function test_bearer_ai_client_loses_unfiltered_caps(): void {
		$this->ai_bearer();
		$this->assertSame( array( 'do_not_allow' ), self::caps( 'unfiltered_html' ) );
		$this->assertSame( array( 'do_not_allow' ), self::caps( 'unfiltered_upload' ) );
	}

	public function test_operator_role_credential_loses_unfiltered_html(): void {
		$GLOBALS['current_user']->roles = array( 'ai_site_operator' );
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'test-fake-uuid', 'app_id' => 'TEST_FAKE_APP' ) );
		$this->assertSame( array( 'do_not_allow' ), self::caps( 'unfiltered_html' ) );
	}

	public function test_human_sign_ins_keep_unfiltered_caps(): void {
		// Cookie session (no Application Password, no token).
		$this->assertSame( array( 'unfiltered_html' ), self::caps( 'unfiltered_html' ) );
		// An ordinary Application Password on a human user.
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'test-fake-uuid', 'app_id' => 'TEST_FAKE_APP' ) );
		$this->assertFalse( \AI_Site_Connector_Permissions::is_ai_request() );
		$this->assertSame( array( 'unfiltered_html' ), self::caps( 'unfiltered_html' ) );
		$this->assertSame( array( 'unfiltered_upload' ), self::caps( 'unfiltered_upload' ) );
	}

	public function test_only_the_signed_in_users_own_checks_change(): void {
		$this->ai_app_password();
		$this->assertSame( array( 'unfiltered_html' ), self::caps( 'unfiltered_html', self::USER + 1 ), 'another user' );
		// Before the user is resolved there is nothing to decide, and asking
		// must not resolve it.
		unset( $GLOBALS['current_user'] );
		$this->assertSame( array( 'unfiltered_html' ), self::caps( 'unfiltered_html' ) );
	}

	public function test_filter_gives_ai_clients_the_capability_back(): void {
		$this->ai_app_password();
		WP_Mock::onFilter( 'ai_site_connector_allow_ai_unfiltered_html' )->with( false, 'unfiltered_html', self::USER )->reply( true );
		$this->assertSame( array( 'unfiltered_html' ), self::caps( 'unfiltered_html' ) );
		$this->assertSame( array( 'do_not_allow' ), self::caps( 'unfiltered_upload' ), 'decided per capability' );
	}

	public function test_already_denied_stays_denied(): void {
		// Core already answered do_not_allow (DISALLOW_UNFILTERED_HTML, or a
		// site admin who is not a super admin): a human keeps that.
		$this->assertSame(
			array( 'do_not_allow' ),
			\AI_Site_Connector_Permissions::drop_unfiltered_caps_for_ai( array( 'do_not_allow' ), 'unfiltered_html', self::USER, array() )
		);
	}

	public function test_re_entry_while_deciding_leaves_caps_alone(): void {
		$inner = null;
		WP_Mock::onFilter( 'ai_site_connector_is_ai_credential' )->with( true, $GLOBALS['current_user'], \AI_Site_Connector_Permissions::PLUGIN_APP_ID )->reply(
			new \WP_Mock\InvokedFilterValue(
				static function () use ( &$inner ) {
					$inner = \AI_Site_Connector_Permissions::drop_unfiltered_caps_for_ai( array( 'unfiltered_html' ), 'unfiltered_html', self::USER, array() );
					return true;
				}
			)
		);
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'test-fake-uuid', 'app_id' => \AI_Site_Connector_Permissions::PLUGIN_APP_ID ) );
		$this->assertSame( array( 'do_not_allow' ), self::caps( 'unfiltered_html' ) );
		$this->assertSame( array( 'unfiltered_html' ), $inner, 'the nested check is not decided again' );
	}

	/**
	 * R38SEC-01 review: a client another authentication plugin signed in
	 * at init (before REST_REQUEST, so before it counted as an AI client)
	 * had kses left off by core's kses_init(); the REST dispatch turns it
	 * on once it is known as one.
	 *
	 * @dataProvider provide_kses_refresh_cases
	 */
	public function test_rest_dispatch_turns_kses_on_for_late_recognised_ai_clients( bool $ai, $kses_on, int $expected ): void {
		$this->assertSame( 1, preg_match( "/add_filter\\(\\s*'rest_pre_dispatch',\\s*array\\(\\s*__CLASS__,\\s*'refresh_kses_for_ai'\\s*\\),\\s*0,/", (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-permissions.php' ) ) );
		if ( $ai ) {
			$this->ai_app_password();
		}
		WP_Mock::userFunction( 'has_filter', array( 'args' => array( 'content_save_pre', 'wp_filter_post_kses' ), 'return' => $kses_on ) );
		WP_Mock::userFunction(
			'current_user_can',
			array(
				'return' => static function ( $cap ) {
					// What core's has_cap() answers through the map_meta_cap filter.
					return array( 'do_not_allow' ) !== \AI_Site_Connector_Permissions::drop_unfiltered_caps_for_ai( array( $cap ), $cap, self::USER, array() );
				},
			)
		);
		WP_Mock::userFunction( 'kses_init', array( 'times' => $expected ) );
		$this->assertSame( 'TEST_FAKE_RESULT', \AI_Site_Connector_Permissions::refresh_kses_for_ai( 'TEST_FAKE_RESULT' ) );
		$this->assertNull( \AI_Site_Connector_Permissions::refresh_kses_for_ai( null ) );
	}

	/**
	 * R58SEC-02: core's block custom CSS filters (WordPress 7.0+) have an
	 * init function of their own, which the refresh calls even when kses is
	 * already on.
	 */
	public function test_rest_dispatch_turns_block_css_filters_on_for_late_recognised_ai_clients(): void {
		WP_Mock::userFunction( 'has_filter', array( 'args' => array( 'content_save_pre', 'wp_filter_post_kses' ), 'return' => 10 ) );
		WP_Mock::userFunction( 'has_filter', array( 'args' => array( 'content_save_pre', 'wp_strip_custom_css_from_blocks' ), 'return' => false ) );
		WP_Mock::userFunction( 'current_user_can', array( 'return' => false ) );
		$calls = 0;
		WP_Mock::userFunction(
			'wp_custom_css_kses_init',
			array(
				'return' => static function () use ( &$calls ) {
					++$calls;
				},
			)
		);
		\AI_Site_Connector_Permissions::refresh_kses_for_ai( null );
		$this->assertSame( 0, $calls, 'cookie session' );
		$this->ai_app_password();
		\AI_Site_Connector_Permissions::refresh_kses_for_ai( null );
		$this->assertSame( 1, $calls, 'AI client' );
	}

	public function provide_kses_refresh_cases(): array {
		return array(
			'AI client, kses off'     => array( true, false, 2 ),
			'AI client, kses on'      => array( true, 10, 0 ),
			'human session, kses off' => array( false, false, 0 ),
		);
	}
}
