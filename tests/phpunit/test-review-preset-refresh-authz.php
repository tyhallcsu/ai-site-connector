<?php
/**
 * Review proof (PR #251, D1): the "Update MCP preset scopes" admin action
 * must apply the SEC-01 object-level check (authorize_target) like the
 * revoke and rotate actions do. A multisite site admin has manage_options
 * but not edit_user on a super admin, and must not rewrite that account's
 * Application Password scopes.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class Review_Preset_Stop extends \RuntimeException {
}

class ReviewPresetRefreshAuthzTest extends TestCase {

	const SUPER_ADMIN = 1;
	const UUID        = '00000000-0000-4000-8000-0000000000aa';

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'content-batch', 'block-edit', 'integrations', 'network', 'extension-tools', 'rest-controller', 'mcp-server', 'app-password-meta', 'secret-box', 'admin-page', 'application-passwords' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-read-tools.php';
		$types = array(
			'post' => (object) array( 'name' => 'post', 'show_in_rest' => true, 'rest_base' => 'posts', 'rest_namespace' => 'wp/v2' ),
		);
		WP_Mock::userFunction( 'get_post_types' )->andReturn( array( 'post' => 'post' ) );
		WP_Mock::userFunction( 'get_post_type_object' )->andReturnUsing(
			static function ( $pt ) use ( $types ) {
				return isset( $types[ $pt ] ) ? $types[ $pt ] : null;
			}
		);
		\AI_Site_Connector_Audit_Log::$recorded = array();

		// The super admin's password holds the pre-0.17.0 "MCP (all tools)" expansion.
		$removed = array();
		foreach ( \AI_Site_Connector_Admin_App_Passwords::mcp_preset_additions() as $keys ) {
			foreach ( $keys as $key ) {
				$removed[] = str_replace( '{ns}', 'ai-site-connector/v1', $key );
			}
		}
		$legacy = array();
		foreach ( \AI_Site_Connector_MCP_Server::dispatched_scopes() as $scope ) {
			if ( ! in_array( $scope['method'] . ' ' . $scope['route'], $removed, true ) ) {
				$legacy[] = $scope;
			}
		}
		$GLOBALS['asc_ut_user_meta']        = array(
			self::SUPER_ADMIN => array(
				\AI_Site_Connector_App_Password_Meta::META_KEY => array(
					self::UUID => array( 'scopes' => $legacy ),
				),
			),
		);
		$GLOBALS['asc_ut_user_meta_writes'] = 0;
		$GLOBALS['wpdb']                    = new class() {
			public $usermeta = 'wp_usermeta';

			public function prepare( $query, ...$args ) {
				return $query;
			}

			public function get_col( $query ) {
				return array( (string) ReviewPresetRefreshAuthzTest::SUPER_ADMIN );
			}
		};
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'], $GLOBALS['asc_ut_user_meta'], $GLOBALS['asc_ut_user_meta_writes'] );
		WP_Mock::tearDown();
	}

	public function test_site_admin_cannot_rewrite_a_super_admins_password_scopes(): void {
		$before = $GLOBALS['asc_ut_user_meta'];
		// Multisite site admin: manage_options yes, edit_user on the super admin no.
		WP_Mock::userFunction( 'current_user_can' )->andReturnUsing(
			static function ( $cap ) {
				return 'manage_options' === $cap;
			}
		);
		WP_Mock::userFunction( 'is_multisite' )->andReturn( true );
		WP_Mock::userFunction( 'is_super_admin' )->andReturn( true );
		WP_Mock::userFunction( 'check_admin_referer' )->andReturn( 1 );
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 2 );
		WP_Mock::userFunction( 'set_transient' )->andReturn( true );
		WP_Mock::userFunction( 'admin_url' )->andReturn( 'https://example.com/wp-admin/tools.php' );
		WP_Mock::userFunction( 'add_query_arg' )->andReturn( 'https://example.com/wp-admin/tools.php?page=ai-site-connector&tab=credentials' );
		WP_Mock::userFunction( 'wp_die' )->andReturnUsing(
			static function () {
				throw new Review_Preset_Stop( 'died' );
			}
		);
		WP_Mock::userFunction( 'wp_safe_redirect' )->andReturnUsing(
			static function () {
				throw new Review_Preset_Stop( 'redirect' );
			}
		);
		// Same caller is refused by the existing per-user check (SEC-01).
		$this->assertInstanceOf( \WP_Error::class, \AI_Site_Connector_Application_Passwords::authorize_target( self::SUPER_ADMIN ) );

		try {
			\AI_Site_Connector_Admin_Page::handle_refresh_mcp_preset();
		} catch ( Review_Preset_Stop $e ) {
			unset( $e );
		}
		$this->assertSame( $before, $GLOBALS['asc_ut_user_meta'], 'site admin rewrote the scopes of a super admin\'s Application Password' );
	}
}
