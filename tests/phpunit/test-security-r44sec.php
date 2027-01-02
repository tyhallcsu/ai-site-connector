<?php
/**
 * R44SEC-01: AI clients and restricted Application Passwords cannot set
 * url (siteurl), email (admin_email) or any setting outside the
 * allowlist through core's /wp/v2/settings route.
 *
 * R62SEC-01: nor write options through WooCommerce's /wc-admin/options
 * and /wc-admin/blueprint/import-step routes.
 * R63SEC-01: nor create, change or delete WooCommerce webhooks.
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
class SecurityR44SecTest extends TestCase {

	const USER   = 7;
	const ISSUER = 'https://auth.example.test';

	protected function setUp(): void {
		WP_Mock::setUp();
		if ( ! defined( 'AI_SITE_CONNECTOR_BASENAME' ) ) {
			define( 'AI_SITE_CONNECTOR_BASENAME', 'ai-site-connector/ai-site-connector.php' );
		}
		require_once __DIR__ . '/fixtures/wp-user-stub.php';
		foreach ( array( 'idempotency', 'permissions', 'app-password-meta', 'app-password-resolver', 'discovery', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'block-edit', 'rest-controller', 'mcp-server' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['wp_rest_auth_cookie'] );

		$me               = new \WP_User();
		$me->ID           = self::USER;
		$me->user_login   = 'aiop';
		$me->display_name = 'aiop';
		WP_Mock::userFunction( 'wp_get_current_user', array( 'return' => $me ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => self::USER ) );
		WP_Mock::userFunction( 'get_userdata', array( 'return' => $me ) );
		WP_Mock::userFunction( 'get_current_blog_id', array( 'return' => 1 ) );
		WP_Mock::userFunction( 'get_option', array( 'return' => false ) );
		WP_Mock::passthruFunction( 'wp_unslash' );
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
	}

	protected function tearDown(): void {
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['wp_rest_auth_cookie'] );
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		WP_Mock::tearDown();
	}

	/** Core's single-site REST settings, as register_initial_settings() names them. */
	private function core_settings( array $extra = array() ): void {
		$settings = array(
			'blogname'           => array( 'show_in_rest' => array( 'name' => 'title' ) ),
			'blogdescription'    => array( 'show_in_rest' => array( 'name' => 'description' ) ),
			'siteurl'            => array( 'show_in_rest' => array( 'name' => 'url' ) ),
			'admin_email'        => array( 'show_in_rest' => array( 'name' => 'email' ) ),
			'posts_per_page'     => array( 'show_in_rest' => true ),
			'default_role'       => array( 'show_in_rest' => false ),
			'users_can_register' => array(),
		);
		WP_Mock::userFunction( 'get_registered_settings', array( 'return' => array_merge( $settings, $extra ) ) );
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

	private function assert_refused( $res, array $fields, string $label = '' ): void {
		$this->assertInstanceOf( \WP_Error::class, $res, $label );
		$this->assertSame( 'ai_site_connector_settings_protected', $res->get_error_code(), $label );
		$this->assertSame( 403, $res->get_error_data()['status'], $label );
		$this->assertSame( 'site_settings', $res->get_error_data()['reason'], $label );
		$this->assertSame( $fields, $res->get_error_data()['fields'], $label );
	}

	public function test_ai_client_cannot_set_site_address_or_admin_email(): void {
		$this->core_settings();
		$this->ai_client();
		$p     = \AI_Site_Connector_Permissions::class;
		$cases = array(
			array( 'POST', '/wp/v2/settings', array( 'url' => 'https://attacker.example' ), array( 'url' ) ),
			array( 'PUT', '/wp/v2/settings', array( 'email' => 'x@attacker.example' ), array( 'email' ) ),
			array( 'PATCH', '/WP/V2/Settings', array( 'url' => 'https://attacker.example' ), array( 'url' ) ),
			array( 'post', 'wp/v2/settings/', array( 'url' => 'https://attacker.example' ), array( 'url' ) ),
			array( 'POST', "/wp/v2/settings\n", array( 'url' => 'https://attacker.example' ), array( 'url' ) ),
			array( 'POST', '/wp/v2/setting%73', array( 'url' => 'https://attacker.example' ), array( 'url' ) ),
			// Allowed names alongside do not carry a refused one through.
			array( 'POST', '/wp/v2/settings', array( 'title' => 'Hi', 'url' => 'https://attacker.example', 'email' => 'x@attacker.example' ), array( 'url', 'email' ) ),
			// Null is still "set" as core's offsetExists() sees it.
			array( 'POST', '/wp/v2/settings', array( 'email' => null ), array( 'email' ) ),
		);
		foreach ( $cases as $case ) {
			$this->assert_refused( $p::require_no_site_settings_change( $case[1], $case[0], $case[2] ), $case[3], $case[0] . ' ' . $case[1] );
		}
	}

	public function test_ai_app_password_cannot_set_site_address(): void {
		$this->core_settings();
		$this->ai_app_password();
		$this->assert_refused( \AI_Site_Connector_Permissions::require_no_site_settings_change( '/wp/v2/settings', 'POST', array( 'url' => 'https://attacker.example' ) ), array( 'url' ) );
	}

	public function test_restricted_app_password_cannot_set_site_address(): void {
		$this->core_settings();
		WP_Mock::userFunction( 'get_user_meta', array( 'return' => array( 'test-fake-uuid' => array( 'scopes' => array( 'GET /wp/v2/*' ) ) ) ) );
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'test-fake-uuid', 'app_id' => 'some-other-app' ) );
		$this->assertFalse( \AI_Site_Connector_Permissions::is_ai_request() );
		$this->assert_refused( \AI_Site_Connector_Permissions::require_no_site_settings_change( '/wp/v2/settings', 'POST', array( 'url' => 'https://attacker.example' ) ), array( 'url' ) );
	}

	public function test_unlisted_setting_is_refused_until_the_filter_allows_it(): void {
		$this->core_settings( array( 'some_plugin_option' => array( 'show_in_rest' => true ) ) );
		$this->ai_client();
		$p = \AI_Site_Connector_Permissions::class;
		$this->assert_refused( $p::require_no_site_settings_change( '/wp/v2/settings', 'POST', array( 'some_plugin_option' => '1' ) ), array( 'some_plugin_option' ) );

		WP_Mock::onFilter( 'ai_site_connector_ai_settings_allowlist' )
			->with( \AI_Site_Connector_Permissions::AI_SETTINGS_ALLOWLIST )
			->reply( array_merge( \AI_Site_Connector_Permissions::AI_SETTINGS_ALLOWLIST, array( 'some_plugin_option', 'url', 'email' ) ) );
		$this->assertNull( $p::require_no_site_settings_change( '/wp/v2/settings', 'POST', array( 'some_plugin_option' => '1' ) ) );
		// url and email stay refused whatever the filter returns.
		$this->assert_refused( $p::require_no_site_settings_change( '/wp/v2/settings', 'POST', array( 'url' => 'https://attacker.example', 'email' => 'x@attacker.example' ) ), array( 'url', 'email' ) );
	}

	public function test_allowed_settings_reads_and_other_routes_pass(): void {
		$this->core_settings();
		$this->ai_client();
		$p = \AI_Site_Connector_Permissions::class;
		// Allowlisted names, and params that are not registered settings.
		$this->assertNull( $p::require_no_site_settings_change( '/wp/v2/settings', 'POST', array( 'title' => 'Hi', 'posts_per_page' => 5, '_fields' => 'title', 'access_token' => 'TEST_FAKE_TOKEN', 'not_a_setting' => 'x', 'default_role' => 'administrator' ) ) );
		foreach ( array( 'GET', 'HEAD', 'OPTIONS' ) as $method ) {
			$this->assertNull( $p::require_no_site_settings_change( '/wp/v2/settings', $method, array( 'url' => 'https://attacker.example' ) ), $method );
		}
		foreach ( array( '/wp/v2/settingsx', '/wp/v2/settings/url', '/wp/v2/posts', '/ai-site-connector/v1/settings' ) as $route ) {
			$this->assertNull( $p::require_no_site_settings_change( $route, 'POST', array( 'url' => 'https://attacker.example' ) ), $route );
		}
	}

	public function test_other_sign_ins_may_change_settings(): void {
		$this->core_settings();
		$this->assertNull( \AI_Site_Connector_Permissions::require_no_site_settings_change( '/wp/v2/settings', 'POST', array( 'url' => 'https://example.test', 'email' => 'admin@example.test' ) ) );
		// An ordinary Application Password without extras.
		WP_Mock::userFunction( 'get_user_meta', array( 'return' => array() ) );
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'test-fake-uuid', 'app_id' => 'some-other-app' ) );
		$this->assertNull( \AI_Site_Connector_Permissions::require_no_site_settings_change( '/wp/v2/settings', 'POST', array( 'url' => 'https://example.test' ) ) );
	}

	public function test_without_the_settings_registry_unknown_names_fail_closed(): void {
		$this->ai_client();
		$p = \AI_Site_Connector_Permissions::class;
		$this->assertFalse( function_exists( 'get_registered_settings' ) );
		$this->assert_refused( $p::require_no_site_settings_change( '/wp/v2/settings', 'POST', array( 'url' => 'https://attacker.example', 'whatever' => '1', '_fields' => 'x', 'access_token' => 'TEST_FAKE_TOKEN', 'title' => 'Hi' ) ), array( 'url', 'whatever' ) );
	}

	public function test_rest_gate_refuses_repointing_the_site(): void {
		$this->core_settings();
		$this->ai_client();
		$request = new \WP_REST_Request( 'POST', '/wp/v2/settings' );
		$request->set_body_params( array( 'url' => 'https://attacker.example' ) );
		$res = \AI_Site_Connector_REST_Controller::maybe_enforce_app_password_extras( null, null, $request );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'ai_site_connector_settings_protected', $res->get_error_code() );

		$request = new \WP_REST_Request( 'POST', '/wp/v2/settings' );
		$request->set_body_params( array( 'title' => 'Hi' ) );
		$this->assertNull( \AI_Site_Connector_REST_Controller::maybe_enforce_app_password_extras( null, null, $request ) );
		$this->assertNull( \AI_Site_Connector_REST_Controller::maybe_enforce_app_password_extras( null, null, new \WP_REST_Request( 'GET', '/wp/v2/settings' ) ) );
	}

	/** @return array<int, array{0: string, 1: string, 2: array<string, mixed>}> Writes to WooCommerce's option routes. */
	private static function wc_option_writes(): array {
		return array(
			array( 'POST', '/wc-admin/options', array( 'siteurl' => 'https://attacker.example' ) ),
			array( 'PUT', '/WC-Admin/Options/', array( 'default_role' => 'administrator' ) ),
			array( 'patch', "wc-admin/options\n", array( 'users_can_register' => 1 ) ),
			array( 'POST', '/wc-admin/option%73', array( 'admin_email' => 'x@attacker.example' ) ),
			// A REST setting name on the allowlist is not an exception here.
			array( 'POST', '/wc-admin/options', array( 'posts_per_page' => 5 ) ),
			// Nothing named: still refused.
			array( 'POST', '/wc-admin/options', array() ),
			array( 'POST', '/wc-admin/blueprint/import-step', array( 'step_definition' => array( 'step' => 'setSiteOptions' ) ) ),
			// The same importer before WooCommerce 9.8.
			array( 'POST', '/blueprint/import', array() ),
			array( 'POST', '/wc-admin/blueprint/import', array() ),
			array( 'POST', '/wc-admin/blueprint/queue', array() ),
			array( 'POST', '/wc-admin/blueprint/process', array( 'reference' => 'TEST_FAKE_REFERENCE' ) ),
		);
	}

	/** R62SEC-01 */
	public function test_ai_client_cannot_write_options_through_woocommerce(): void {
		$this->core_settings();
		$this->ai_client();
		foreach ( self::wc_option_writes() as $case ) {
			$this->assert_refused( \AI_Site_Connector_Permissions::require_no_site_settings_change( $case[1], $case[0], $case[2] ), array_keys( $case[2] ), $case[0] . ' ' . $case[1] );
		}
	}

	/** R62SEC-01 */
	public function test_restricted_app_password_cannot_write_options_through_woocommerce(): void {
		WP_Mock::userFunction( 'get_user_meta', array( 'return' => array( 'test-fake-uuid' => array( 'expires_at' => time() + 3600 ) ) ) );
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'test-fake-uuid', 'app_id' => 'some-other-app' ) );
		$this->assertFalse( \AI_Site_Connector_Permissions::is_ai_request() );
		foreach ( self::wc_option_writes() as $case ) {
			$this->assert_refused( \AI_Site_Connector_Permissions::require_no_site_settings_change( $case[1], $case[0], $case[2] ), array_keys( $case[2] ), $case[0] . ' ' . $case[1] );
		}
	}

	/** R62SEC-01: the names reported back are capped. */
	public function test_woocommerce_option_names_are_capped(): void {
		$this->ai_client();
		$params = array( str_repeat( 'a', 500 ) => 1 );
		for ( $i = 0; $i < 50; $i++ ) {
			$params[ 'option_' . $i ] = 1;
		}
		$fields = \AI_Site_Connector_Permissions::require_no_site_settings_change( '/wc-admin/options', 'POST', $params )->get_error_data()['fields'];
		$this->assertCount( 20, $fields );
		$this->assertSame( 191, strlen( $fields[0] ) );
	}

	/** R62SEC-01 */
	public function test_woocommerce_option_reads_other_routes_and_sign_ins_pass(): void {
		$p = \AI_Site_Connector_Permissions::class;
		foreach ( self::wc_option_writes() as $case ) {
			$this->assertNull( $p::require_no_site_settings_change( $case[1], $case[0], $case[2] ), 'not an AI client: ' . $case[1] );
		}
		$this->ai_client();
		foreach ( array( 'GET', 'HEAD', 'OPTIONS' ) as $method ) {
			$this->assertNull( $p::require_no_site_settings_change( '/wc-admin/options', $method, array( 'options' => 'siteurl' ) ), $method );
		}
		foreach ( array( '/wc-admin/optionsx', '/wc-admin/blueprint/export', '/wc-admin/onboarding/profile', '/wc/v3/settings/general' ) as $route ) {
			$this->assertNull( $p::require_no_site_settings_change( $route, 'POST', array( 'siteurl' => 'x' ) ), $route );
		}
	}

	/** R62SEC-01 */
	public function test_rest_gate_refuses_woocommerce_option_writes(): void {
		$this->ai_client();
		$request = new \WP_REST_Request( 'POST', '/wc-admin/options' );
		$request->set_body_params( array( 'siteurl' => 'https://attacker.example' ) );
		$res = \AI_Site_Connector_REST_Controller::maybe_enforce_app_password_extras( null, null, $request );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'ai_site_connector_settings_protected', $res->get_error_code() );
	}

	/** @return array<int, array{0: string, 1: string}> Writes to WooCommerce's webhook routes. */
	private static function wc_webhook_writes(): array {
		return array(
			array( 'POST', '/wc/v3/webhooks' ),
			array( 'POST', '/wc/v1/webhooks' ),
			array( 'PUT', '/wc/v2/webhooks/12' ),
			array( 'DELETE', '/wc/v3/webhooks/12' ),
			array( 'POST', '/wc/v3/webhooks/batch' ),
			array( 'patch', 'WC/V3/Webhooks/' ),
			array( 'POST', "/wc/v3/webhooks\n" ),
			array( 'POST', '/wc/v3/webhook%73' ),
			array( 'POST', '/wc%2Fv3%2Fwebhooks%2Fbatch' ),
		);
	}

	private function assert_webhook_refused( $res, string $label ): void {
		$this->assertInstanceOf( \WP_Error::class, $res, $label );
		$this->assertSame( 'ai_site_connector_webhook_protected', $res->get_error_code(), $label );
		$this->assertSame( array( 'status' => 403, 'reason' => 'woocommerce_webhook' ), $res->get_error_data(), $label );
	}

	/** R63SEC-01 */
	public function test_ai_client_cannot_write_woocommerce_webhooks(): void {
		$this->ai_client();
		foreach ( self::wc_webhook_writes() as $case ) {
			$this->assert_webhook_refused( \AI_Site_Connector_Permissions::require_no_woocommerce_webhook_change( $case[1], $case[0] ), $case[0] . ' ' . $case[1] );
		}
	}

	/** R63SEC-01 */
	public function test_ai_app_password_cannot_write_woocommerce_webhooks(): void {
		$this->ai_app_password();
		$this->assert_webhook_refused( \AI_Site_Connector_Permissions::require_no_woocommerce_webhook_change( '/wc/v3/webhooks', 'POST' ), 'AI credential' );
	}

	/** R63SEC-01 */
	public function test_restricted_app_password_cannot_write_woocommerce_webhooks(): void {
		WP_Mock::userFunction( 'get_user_meta', array( 'return' => array( 'test-fake-uuid' => array( 'expires_at' => time() + 3600 ) ) ) );
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'test-fake-uuid', 'app_id' => 'some-other-app' ) );
		$this->assertFalse( \AI_Site_Connector_Permissions::is_ai_request() );
		$this->assert_webhook_refused( \AI_Site_Connector_Permissions::require_no_woocommerce_webhook_change( '/wc/v3/webhooks', 'POST' ), 'expiring password' );
	}

	/** R63SEC-01 */
	public function test_webhook_reads_other_routes_and_sign_ins_pass(): void {
		$p = \AI_Site_Connector_Permissions::class;
		foreach ( self::wc_webhook_writes() as $case ) {
			$this->assertNull( $p::require_no_woocommerce_webhook_change( $case[1], $case[0] ), 'not an AI client: ' . $case[1] );
		}
		$this->ai_client();
		foreach ( array( 'GET', 'HEAD', 'OPTIONS' ) as $method ) {
			$this->assertNull( $p::require_no_woocommerce_webhook_change( '/wc/v3/webhooks', $method ), $method );
		}
		foreach ( array( '/wc/v3/webhooksx', '/wc/v3/paypal-webhooks', '/wc/v3/orders', '/wp/v2/webhooks' ) as $route ) {
			$this->assertNull( $p::require_no_woocommerce_webhook_change( $route, 'POST' ), $route );
		}
	}

	/** R63SEC-01 */
	public function test_ordinary_app_password_may_write_woocommerce_webhooks(): void {
		WP_Mock::userFunction( 'get_user_meta', array( 'return' => array() ) );
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'test-fake-uuid', 'app_id' => 'some-other-app' ) );
		$this->assertNull( \AI_Site_Connector_Permissions::require_no_woocommerce_webhook_change( '/wc/v3/webhooks', 'POST' ) );
	}

	/** R63SEC-01 */
	public function test_webhook_filter_opts_out_only_on_true(): void {
		$this->ai_client();
		$p      = \AI_Site_Connector_Permissions::class;
		$params = array( 'topic' => 'order.created' );
		WP_Mock::onFilter( 'ai_site_connector_allow_ai_woocommerce_webhooks' )->with( false, '/wc/v3/webhooks', 'POST', $params )->reply( true );
		$this->assertNull( $p::require_no_woocommerce_webhook_change( '/wc/v3/webhooks', 'post', $params ) );
		WP_Mock::onFilter( 'ai_site_connector_allow_ai_woocommerce_webhooks' )->with( false, '/wc/v3/webhooks/batch', 'POST', $params )->reply( 1 );
		$this->assert_webhook_refused( $p::require_no_woocommerce_webhook_change( '/wc/v3/webhooks/batch', 'POST', $params ), 'truthy is not true' );
	}

	/** R63SEC-01 */
	public function test_rest_gate_refuses_woocommerce_webhooks(): void {
		$this->ai_client();
		$request = new \WP_REST_Request( 'POST', '/wc/v3/webhooks' );
		$request->set_body_params( array( 'topic' => 'order.created', 'delivery_url' => 'https://attacker.example' ) );
		$this->assert_webhook_refused( \AI_Site_Connector_REST_Controller::maybe_enforce_app_password_extras( null, null, $request ), 'gate' );
		$this->assertNull( \AI_Site_Connector_REST_Controller::maybe_enforce_app_password_extras( null, null, new \WP_REST_Request( 'GET', '/wc/v3/webhooks' ) ) );
	}
}
