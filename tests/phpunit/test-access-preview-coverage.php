<?php
/**
 * #124: the access preview knows every MCP tool, including the in-process
 * read tools that have no tools catalog entry. The WordPress-backed check
 * (route registered, check understood) lives in
 * tests/integration/test-access-preview.php.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AccessPreviewCoverageTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'content-batch', 'block-edit', 'integrations', 'network', 'extension-tools', 'rest-controller', 'mcp-server', 'access-preview' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-read-tools.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-application-passwords.php';
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_every_mcp_tool_is_in_the_access_preview() {
		$ops   = \AI_Site_Connector_Access_Preview::operations();
		$names = array_keys( \AI_Site_Connector_MCP_Server::tool_definitions() );
		$this->assertGreaterThanOrEqual( 21, count( $names ) );
		foreach ( $names as $name ) {
			$this->assertArrayHasKey( 'mcp:' . $name, $ops, "MCP tool {$name} is missing from the access preview" );
			$this->assertSame( 'mcp', $ops[ 'mcp:' . $name ]['channel'] );
			$this->assertNotSame( '', $ops[ 'mcp:' . $name ]['route'], "MCP tool {$name} has no route in the access preview" );
		}
	}

	public function test_in_process_read_tools_mirror_their_own_checks() {
		$ops  = \AI_Site_Connector_Access_Preview::operations();
		$read = \AI_Site_Connector_Permissions::TOOL_READ_CONTENT;
		foreach ( \AI_Site_Connector_MCP_Read_Tools::definitions() as $def ) {
			$op = $ops[ 'mcp:' . $def['name'] ];
			$this->assertSame( array( $read ), $op['tools'], $def['name'] );
			$this->assertNotSame( '', $op['in_process'], $def['name'] );
			$this->assertSame( 'GET', $op['method'], $def['name'] );
		}
		$this->assertSame( '/wp/v2/menus', $ops['mcp:wp_list_menus']['route'] );
		$this->assertSame( 'edit_theme_options', $ops['mcp:wp_list_menus']['in_process'] );
		$this->assertSame( '/wp/v2/comments', $ops['mcp:wp_list_comments']['route'] );
		$this->assertSame( 'moderate_comments', $ops['mcp:wp_list_comments']['in_process'] );
		$this->assertSame( '/wp/v2/users', $ops['mcp:wp_list_users']['route'] );
		$this->assertSame( '{base}/{post}/revisions', $ops['mcp:wp_list_revisions']['route'] );
		$this->assertSame( 'edit_post', $ops['mcp:wp_list_revisions']['object'] );
		$this->assertSame( '{base}/{post}', $ops['mcp:wp_get_blocks']['route'] );
		$this->assertSame( 'edit_post', $ops['mcp:wp_get_blocks']['object'] );
		$this->assertSame( '/wp/v2/block-patterns/patterns', $ops['mcp:wp_list_block_parts']['route'] );
	}

	public function test_dry_runs_that_echo_content_check_read_content() {
		// R22SEC-04: these dry runs return current values, so they need read_content.
		$ops  = \AI_Site_Connector_Access_Preview::operations();
		$read = \AI_Site_Connector_Permissions::TOOL_READ_CONTENT;
		// R23SEC-02: trash and media-metadata dry runs too; R24SEC-02: rollback.
		foreach ( array( 'update_content', 'rollback_content', 'edit_block', 'trash_content', 'update_media_metadata' ) as $name ) {
			$this->assertSame( array( $read ), $ops[ 'rest:' . $name ]['dry_tools'], $name );
			$this->assertNotContains( $read, $ops[ 'rest:' . $name ]['tools'], $name );
		}
		$this->assertSame( array( $read ), $ops['mcp:wp_trash_content']['dry_tools'] );
		$this->assertSame( array( $read ), $ops['mcp:wp_update_media_metadata']['dry_tools'] );
		// Media dry runs need no upload_media (only applying does).
		$this->assertSame( array( \AI_Site_Connector_Permissions::TOOL_UPLOAD_MEDIA ), $ops['rest:update_media_metadata']['apply_tools'] );
		$this->assertContains( $read, $ops['rest:batch_update_content']['tools'], 'batch validates every item as a dry run' );
		$this->assertSame( array(), $ops['rest:batch_update_content']['dry_tools'] );
		// Review r2 D2: a real search-replace needs a plan_token only a dry run mints.
		$this->assertContains( $read, $ops['rest:search_replace_content']['tools'], 'every use needs a dry run' );
		$this->assertSame( array(), $ops['rest:search_replace_content']['dry_tools'] );
		$this->assertSame( array( $read ), $ops['mcp:wp_rollback_content']['dry_tools'] );
	}

	/* ---------------------------------------------------------------- R25SEC-02 */

	private static function stub_parse_args(): void {
		WP_Mock::userFunction( 'wp_parse_args' )->andReturnUsing(
			static function ( $args, $defaults ) {
				return array_merge( $defaults, $args );
			}
		);
	}

	public function test_explain_refuses_a_user_the_admin_may_not_manage() {
		self::stub_parse_args();
		// A site admin on multisite: manage_options, no edit_user on user 9.
		WP_Mock::userFunction( 'current_user_can' )->andReturnUsing(
			static function ( $cap ) {
				return 'manage_options' === $cap;
			}
		);
		WP_Mock::userFunction( 'is_multisite' )->andReturn( true );
		WP_Mock::userFunction( 'is_super_admin' )->andReturn( true );
		WP_Mock::userFunction( 'get_userdata' )->never();

		$res = \AI_Site_Connector_Access_Preview::explain(
			array(
				'user_id'   => 9,
				'uuid'      => 'TEST_FAKE_UUID',
				'operation' => \AI_Site_Connector_Access_Preview::CUSTOM,
				'method'    => 'GET',
				'route'     => '/wp/v2/posts',
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'rest_forbidden_target_user', $res->get_error_code() );
		$this->assertSame( 403, $res->get_error_data()['status'] );
	}

	public function test_explain_without_authorize_skips_the_target_check() {
		self::stub_parse_args();
		WP_Mock::userFunction( 'current_user_can' )->andReturn( false );
		WP_Mock::userFunction( 'get_userdata' )->andReturn( false );

		$res = \AI_Site_Connector_Access_Preview::explain(
			array(
				'user_id'   => 9,
				'authorize' => false,
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_preview_user', $res->get_error_code(), 'WP-CLI reaches the user lookup' );
	}

	public function test_admin_lists_and_previews_only_manageable_users() {
		$root  = dirname( __DIR__, 2 );
		$admin = (string) file_get_contents( $root . '/includes/admin/class-admin-app-passwords.php' );
		// The credentials list skips users before reading their passwords.
		$skip = strpos( $admin, "if ( ! AI_Site_Connector_Application_Passwords::may_manage_target( (int) \$u->ID ) ) {\n\t\t\t\t\tcontinue;" );
		$read = strpos( $admin, '$pwds = AI_Site_Connector_Application_Passwords::list_for_user( $u->ID );', (int) $skip );
		$this->assertNotFalse( $skip );
		$this->assertNotFalse( $read );
		// The preview select is built from the filtered list.
		$preview = substr( $admin, (int) strpos( $admin, 'private static function render_access_preview( array $users ) {' ) );
		$this->assertMatchesRegularExpression( '/^[^{]*\{\s*(?:\/\/[^\n]*\n\s*)*\$users = array_values\(\s*array_filter\(/', $preview );
		$this->assertStringContainsString( 'return AI_Site_Connector_Application_Passwords::may_manage_target( (int) $u->ID );', substr( $preview, 0, 800 ) );
		// WP-CLI opts out; the admin call keeps the default.
		$cli = (string) file_get_contents( $root . '/includes/class-wp-cli.php' );
		$this->assertStringContainsString( "'authorize' => false,", $cli );
		$this->assertStringNotContainsString( "'authorize'", substr( $preview, 0, 2000 ) );
	}
}
