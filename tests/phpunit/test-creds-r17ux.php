<?php
/**
 * R17UX-01: the user pickers list AI users, connector-password holders,
 * the preselected user and search hits, not the first 200 logins.
 *
 * R17UX-02: a credential's 4th+ scopes, IPs and sites are in a native
 * <details> disclosure, not only a hover title.
 *
 * R17UX-03: the Credentials table shows a password's multisite allowlist.
 *
 * R17UX-04: the last four count strings use _n().
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class CredsR17uxTest extends TestCase {

	/** Calls made to get_users(), in order. */
	private $get_users_calls = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-application-passwords.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-meta.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-user-manager.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-onboarding.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-app-passwords.php';
		$this->get_users_calls = array();
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private static function source( string $rel ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $rel );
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
	 * A site with 500 customers (user-001 … user-500) and one AI user
	 * "zz-ai-agent" (ID 900) that sorts after all of them.
	 */
	private function mock_big_site(): void {
		$calls = &$this->get_users_calls;
		WP_Mock::userFunction(
			'get_users',
			array(
				'return' => static function ( $args ) use ( &$calls ) {
					$calls[] = $args;
					if ( isset( $args['role'] ) ) {
						return array( 900 );
					}
					if ( isset( $args['meta_key'] ) ) {
						return array();
					}
					if ( isset( $args['include'] ) ) {
						$out = array();
						foreach ( $args['include'] as $id ) {
							$out[] = 900 === $id ? self::user( 900, 'zz-ai-agent' ) : self::user( $id, sprintf( 'user-%03d', $id ) );
						}
						return $out;
					}
					if ( isset( $args['search'] ) ) {
						return array( self::user( 42, 'user-042' ), self::user( 900, 'zz-ai-agent' ) );
					}
					// "Every user": the 200-login list R17UX-01 removed.
					$out = array();
					for ( $i = 1; $i <= min( 500, (int) $args['number'] ); $i++ ) {
						$out[] = self::user( $i, sprintf( 'user-%03d', $i ) );
					}
					return $out;
				},
			)
		);
	}

	/* ---------------------------------------------------------------- R17UX-01 */

	public function test_picker_includes_an_ai_user_that_sorts_after_200_logins(): void {
		$this->mock_big_site();
		$users = \AI_Site_Connector_User_Manager::list_candidate_users();
		$this->assertSame( array( 900 ), array_map( 'intval', wp_list_pluck_ids( $users ) ) );
		foreach ( $this->get_users_calls as $args ) {
			$this->assertTrue(
				isset( $args['role'] ) || isset( $args['meta_key'] ) || ! empty( $args['include'] ) || isset( $args['search'] ),
				'get_users() was asked for every user: ' . wp_json_encode_test( $args )
			);
		}
	}

	public function test_picker_adds_preselected_user_and_bounded_search_hits(): void {
		$this->mock_big_site();
		$users = \AI_Site_Connector_User_Manager::list_candidate_users( array( 350, 0 ), 'user-04' );
		// De-duplicated (900 came from both the AI list and the search) and sorted by login.
		$this->assertSame( array( 42, 350, 900 ), wp_list_pluck_ids( $users ) );
		$search = array_values(
			array_filter(
				$this->get_users_calls,
				static function ( $args ) {
					return isset( $args['search'] );
				}
			)
		);
		$this->assertCount( 1, $search );
		$this->assertSame( '*user-04*', $search[0]['search'] );
		$this->assertSame( \AI_Site_Connector_User_Manager::PICKER_SEARCH_LIMIT, $search[0]['number'] );
		$this->assertSame( array( 'user_login', 'user_email', 'display_name' ), $search[0]['search_columns'] );
	}

	public function test_picker_never_queries_with_an_empty_include(): void {
		$calls = &$this->get_users_calls;
		WP_Mock::userFunction(
			'get_users',
			array(
				'return' => static function ( $args ) use ( &$calls ) {
					$calls[] = $args;
					return array();
				},
			)
		);
		$this->assertSame( array(), \AI_Site_Connector_User_Manager::list_candidate_users( array( 0 ), '  ' ) );
		// Only the two ai_user_ids() lookups; no include => everyone query, no search.
		$this->assertCount( 2, $this->get_users_calls );
	}

	public function test_credential_holders_are_found_by_connector_app_id_or_extras(): void {
		$seen = null;
		WP_Mock::userFunction(
			'get_users',
			array(
				'times'  => 1,
				'return' => static function ( $args ) use ( &$seen ) {
					$seen = $args;
					return array( '12', 5, 12 );
				},
			)
		);
		$this->assertSame( array( 5, 12 ), \AI_Site_Connector_User_Manager::credential_holder_ids() );
		$this->assertSame( \AI_Site_Connector_User_Manager::CREDENTIAL_HOLDER_LIMIT, $seen['number'] );
		$this->assertSame( 'OR', $seen['meta_query']['relation'] );
		$this->assertSame( '_application_passwords', $seen['meta_query'][0]['key'] );
		$this->assertSame( '"ai-site-connector"', $seen['meta_query'][0]['value'] );
		$this->assertSame( 'LIKE', $seen['meta_query'][0]['compare'] );
		$this->assertSame( \AI_Site_Connector_App_Password_Meta::META_KEY, $seen['meta_query'][1]['key'] );
		$this->assertSame( 'EXISTS', $seen['meta_query'][1]['compare'] );
	}

	public function test_is_pickable_requires_an_existing_member_of_this_site(): void {
		WP_Mock::userFunction(
			'get_userdata',
			array(
				'return' => static function ( $id ) {
					return 404 === $id ? false : self::user( $id, 'u' . $id );
				},
			)
		);
		WP_Mock::userFunction( 'is_multisite', array( 'return_in_order' => array( false, true, true ) ) );
		WP_Mock::userFunction(
			'is_user_member_of_blog',
			array(
				'return' => static function ( $id ) {
					return 7 === $id;
				},
			)
		);
		$this->assertFalse( \AI_Site_Connector_User_Manager::is_pickable( 0 ) );
		$this->assertFalse( \AI_Site_Connector_User_Manager::is_pickable( 404 ) );
		$this->assertTrue( \AI_Site_Connector_User_Manager::is_pickable( 950 ) ); // Single site: any user.
		$this->assertTrue( \AI_Site_Connector_User_Manager::is_pickable( 7 ) );
		$this->assertFalse( \AI_Site_Connector_User_Manager::is_pickable( 8 ) );
	}

	public function test_admin_screens_build_pickers_from_ai_users_not_the_first_200(): void {
		$um = self::source( 'includes/class-user-manager.php' );
		$this->assertStringNotContainsString( "'number'  => 200", $um );
		$creds = self::source( 'includes/admin/class-admin-app-passwords.php' );
		$this->assertStringContainsString( 'AI_Site_Connector_User_Manager::list_candidate_users( array_merge( $managed_ids, array( $preselect, $preview_user, get_current_user_id() ) ), $user_search )', $creds );
		$this->assertStringContainsString( 'AI_Site_Connector_Onboarding::ai_user_ids(), AI_Site_Connector_User_Manager::credential_holder_ids()', $creds );
		// The Existing passwords list skips search hits.
		$this->assertStringContainsString( 'if ( ! in_array( (int) $u->ID, $managed_ids, true ) && ! self::has_connector_password( $pwds ) ) {', $creds );
		$conn = self::source( 'includes/admin/class-admin-connection.php' );
		$this->assertStringContainsString( '$user = AI_Site_Connector_User_Manager::is_pickable( $user_id ) ? get_userdata( $user_id ) : false;', $conn );
		$this->assertStringContainsString( "AI_Site_Connector_Admin_App_Passwords::render_user_search( 'connection', \$live_search, array(), \$live_result );", $conn );
		$this->assertStringNotContainsString( 'list_candidate_users()', $conn );
	}

	public function test_searched_user_with_a_connector_password_is_listed(): void {
		$this->assertTrue(
			\AI_Site_Connector_Admin_App_Passwords::has_connector_password(
				array(
					array( 'app_id' => '' ),
					array( 'app_id' => 'ai-site-connector' ),
				)
			)
		);
		$this->assertFalse( \AI_Site_Connector_Admin_App_Passwords::has_connector_password( array( array( 'app_id' => 'other-app' ), array( 'name' => 'x' ) ) ) );
		$this->assertFalse( \AI_Site_Connector_Admin_App_Passwords::has_connector_password( array() ) );
	}

	public function test_user_search_form_is_a_labelled_get_form(): void {
		$this->echo_mocks();
		$this->mock_search( array(), array() );
		WP_Mock::userFunction( 'admin_url', array( 'return' => 'https://example.test/wp-admin/admin.php' ) );
		ob_start();
		\AI_Site_Connector_Admin_App_Passwords::render_user_search( 'credentials', 'shop', array( 'ai_user' => 900 ) );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '<form method="get"', $html );
		$this->assertStringContainsString( '<label for="asc-user-search-credentials">Find another user</label>', $html );
		$this->assertStringContainsString( 'name="ai_user_search" value="shop"', $html );
		$this->assertStringContainsString( '<input type="hidden" name="ai_user" value="900" />', $html );
		$this->assertStringContainsString( 'add up to 50 other users', $html );
	}

	/* ---------------------------------------------------------------- R61UX-03 */

	public function test_credentials_search_belongs_to_the_generate_form(): void {
		$this->echo_mocks();
		$this->mock_search( array(), array() );
		ob_start();
		\AI_Site_Connector_Admin_App_Passwords::render_user_search( 'credentials', 'shop', array(), null, 'asc-generate-form' );
		$html = (string) ob_get_clean();
		$this->assertStringNotContainsString( '<form', $html );
		$this->assertStringNotContainsString( '</form>', $html );
		$this->assertStringContainsString( '<div class="asc-user-search" role="search">', $html );
		$this->assertStringContainsString( '<input type="hidden" name="ai_user_search_previous" value="shop" form="asc-generate-form" />', $html );
		$this->assertSame( 1, preg_match( '#<input type="search" [^>]*name="ai_user_search" value="shop"[^>]* form="asc-generate-form" />#', $html ) );
		$this->assertStringContainsString( '<button type="submit" class="button" name="ai_find_user" value="1" formnovalidate data-asc-submit-plain form="asc-generate-form">', $html );
		$this->assertStringContainsString( '<form method="post" id="<?php echo esc_attr( self::GENERATE_FORM_ID ); ?>"', self::source( 'includes/admin/class-admin-app-passwords.php' ) );
	}

	/**
	 * Send the Generate form with the Search users button.
	 *
	 * @param array $post    Form fields besides the button.
	 * @param array $matches User ids the search finds; the admin may manage all.
	 * @return array{0: array, 1: array|null, 2: array|null} Redirect args, kept input, flash.
	 */
	private function search_from_form( array $post, array $matches ): array {
		$stored = array();
		WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
		WP_Mock::userFunction( 'check_admin_referer' )->once()->with( 'ai_site_connector_generate_password', \AI_Site_Connector_Admin_Page::NONCE_FIELD )->andReturn( 1 );
		WP_Mock::userFunction( 'is_multisite' )->andReturn( false );
		WP_Mock::userFunction( 'get_users' )->andReturn( $matches );
		WP_Mock::userFunction( 'get_current_blog_id' )->andReturn( 1 );
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 7 );
		WP_Mock::userFunction( 'wp_unslash', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'sanitize_textarea_field', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'absint', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( '__', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'admin_url', array( 'return' => 'https://example.test/wp-admin/tools.php' ) );
		WP_Mock::userFunction( 'home_url', array( 'return' => 'https://example.test' ) );
		WP_Mock::userFunction( 'set_transient' )->andReturnUsing(
			static function ( $key, $value ) use ( &$stored ) {
				$stored[ $key ] = $value;
				return true;
			}
		);
		WP_Mock::userFunction( 'get_transient' )->andReturnUsing(
			static function ( $key ) use ( &$stored ) {
				return $stored[ $key ] ?? false;
			}
		);
		WP_Mock::userFunction( 'delete_transient' )->andReturn( true );
		$args = array();
		WP_Mock::userFunction( 'add_query_arg' )->andReturnUsing(
			static function ( $query ) use ( &$args ) {
				$args = $query;
				return 'https://example.test/';
			}
		);
		WP_Mock::userFunction( 'wp_safe_redirect' )->andReturnUsing(
			static function () {
				throw new \RuntimeException( 'r61ux03_redirect' );
			}
		);
		$backup = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test fixture.
		$_POST  = $post + array( 'ai_find_user' => '1' );
		try {
			\AI_Site_Connector_Admin_App_Passwords::handle_generate_password();
			$this->fail( 'handler did not redirect' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'r61ux03_redirect', $e->getMessage() );
		} finally {
			$_POST = $backup;
		}
		return array( $args, \AI_Site_Connector_Admin_App_Passwords::take_generate_input(), $stored['ai_site_connector_flash_7'] ?? null );
	}

	/** Limits typed before the search; the unfinished CIDR must not be refused. */
	private const TYPED = array(
		'ai_user_id'        => '12',
		'ai_app_name'       => 'Agent laptop',
		'ai_expires_at'     => '2099-01-02T03:04',
		'ai_ip_allowlist'   => "192.0.2.0/24\n198.51.",
		'ai_site_allowlist' => '3',
		'ai_scopes'         => array( 'GET:/wp/v2/posts' ),
	);

	public function test_user_search_keeps_every_generate_field(): void {
		list( $args, $kept, $flash ) = $this->search_from_form( self::TYPED + array( 'ai_user_search' => 'shop & co', 'ai_user_search_previous' => '' ), array( 41, 42 ) );
		$this->assertSame(
			array(
				'user_id'        => 12,
				'app_name'       => 'Agent laptop',
				'expires_at'     => '2099-01-02T03:04',
				'ip_allowlist'   => "192.0.2.0/24\n198.51.",
				'site_allowlist' => '3',
				'scopes'         => array( 'GET:/wp/v2/posts' ),
				'error'          => '',
				'error_message'  => '',
			),
			$kept
		);
		$this->assertSame( 'credentials', $args['tab'] );
		$this->assertSame( 'shop%20%26%20co', $args['ai_user_search'] );
		$this->assertSame( '12', $args['ai_user'] );
		$this->assertNull( $flash );
	}

	public function test_only_match_of_a_new_search_replaces_the_selected_user(): void {
		list( $args, $kept ) = $this->search_from_form( self::TYPED + array( 'ai_user_search' => 'shop', 'ai_user_search_previous' => 'other' ), array( 42 ) );
		$this->assertSame( 42, $kept['user_id'] );
		$this->assertSame( '42', $args['ai_user'] );
		$this->assertSame( array( 'GET:/wp/v2/posts' ), $kept['scopes'] );
	}

	/** Enter in another field presses the search button: keep the chosen user and say nothing was created. */
	public function test_unchanged_search_keeps_the_user_and_says_nothing_was_created(): void {
		list( , $kept, $flash ) = $this->search_from_form( self::TYPED + array( 'ai_user_search' => 'shop', 'ai_user_search_previous' => 'shop' ), array( 42 ) );
		$this->assertSame( 12, $kept['user_id'] );
		$this->assertSame( 'info', $flash['type'] );
		$this->assertStringContainsString( 'No Application Password was created', $flash['msg'] );
	}

	/* ---------------------------------------------------------------- R29UX-01 */

	/**
	 * Mock a search where the database matches $ids and the admin may
	 * manage $manageable.
	 *
	 * @param array $ids        IDs the database matched.
	 * @param array $manageable IDs the admin may manage.
	 */
	private function mock_search( array $ids, array $manageable ): void {
		WP_Mock::userFunction( 'is_multisite' )->andReturn( false );
		WP_Mock::userFunction( 'current_user_can' )->andReturnUsing(
			static function ( $cap, $id = 0 ) use ( $manageable ) {
				return 'edit_user' === $cap && in_array( (int) $id, $manageable, true );
			}
		);
		WP_Mock::userFunction( 'get_users' )->andReturn( $ids );
		WP_Mock::userFunction( '__', array( 'return_arg' => 0 ) );
	}

	/** Render the Credentials search form for "shop"; return its HTML. */
	private function search_form( array $ids, array $manageable ): string {
		$this->echo_mocks();
		$this->mock_search( $ids, $manageable );
		WP_Mock::userFunction( 'admin_url', array( 'return' => 'https://example.test/wp-admin/admin.php' ) );
		ob_start();
		\AI_Site_Connector_Admin_App_Passwords::render_user_search( 'credentials', 'shop' );
		return (string) ob_get_clean();
	}

	private static function status_of( string $html ): string {
		self::assertSame( 1, preg_match( '#<p class="asc-user-search-status" id="asc-user-search-credentials-status" role="status">(.*?)</p>#s', $html, $m ), $html );
		self::assertStringContainsString( 'aria-describedby="asc-user-search-credentials-help asc-user-search-credentials-status"', $html );
		return $m[1];
	}

	public function test_search_with_no_match_says_so(): void {
		$this->assertSame( 'No user matches “shop”.', self::status_of( $this->search_form( array(), array() ) ) );
	}

	public function test_search_counts_the_users_it_adds(): void {
		$this->assertSame( '“shop” matches 2 users, added to the list below.', self::status_of( $this->search_form( array( 4, 5 ), array( 4, 5 ) ) ) );
	}

	public function test_search_says_when_the_only_match_may_not_be_managed(): void {
		$this->assertSame(
			'“shop” matches 1 user, but you may not manage that user’s Application Passwords, so it is not listed.',
			self::status_of( $this->search_form( array( 7 ), array() ) )
		);
	}

	public function test_search_counts_unmanageable_and_over_limit_matches(): void {
		$status = self::status_of( $this->search_form( range( 100, 150 ), range( 101, 150 ) ) );
		$this->assertStringContainsString( '“shop” matches 49 users, added to the list below.', $status );
		$this->assertStringContainsString( '1 more matching user is not listed because you may not manage that user’s Application Passwords.', $status );
		$this->assertStringContainsString( 'Only the first 50 matching users are shown; refine the search to find the others.', $status );
	}

	public function test_over_limit_hint_follows_an_all_unmanageable_page(): void {
		$status = self::status_of( $this->search_form( range( 100, 150 ), array( 150 ) ) );
		$this->assertStringContainsString( '“shop” matches 50 users, but you may not manage their Application Passwords, so none is listed.', $status );
		$this->assertStringContainsString( 'Only the first 50 matching users are shown; refine the search to find the others.', $status );
	}

	public function test_preselected_search_hit_is_called_selected(): void {
		$this->mock_search( array( 9 ), array( 9 ) );
		$result = \AI_Site_Connector_Admin_App_Passwords::user_search_result( ' shop ' );
		$this->assertSame( 9, $result['hit'] );
		$this->assertSame( 'shop', $result['search'] );
		$result['selected'] = true;
		$this->assertSame( '“shop” matches 1 user you may manage, selected in the list below.', \AI_Site_Connector_Admin_App_Passwords::user_search_status( $result ) );
	}

	public function test_no_status_line_without_a_search(): void {
		$this->echo_mocks();
		WP_Mock::userFunction( 'admin_url', array( 'return' => 'https://example.test/wp-admin/admin.php' ) );
		ob_start();
		\AI_Site_Connector_Admin_App_Passwords::render_user_search( 'credentials', '' );
		$html = (string) ob_get_clean();
		$this->assertStringNotContainsString( 'role="status"', $html );
		$this->assertStringContainsString( 'aria-describedby="asc-user-search-credentials-help" />', $html );
	}

	public function test_credentials_preselects_the_single_manageable_search_match(): void {
		$creds = self::source( 'includes/admin/class-admin-app-passwords.php' );
		$this->assertStringContainsString( "\$search_result = self::user_search_result( \$user_search );\n\t\tif ( \$search_result['hit'] ) {\n\t\t\t\$preselect = \$search_result['hit'];", $creds );
		// A refused submission's user still wins over the search.
		$this->assertLessThan(
			strpos( $creds, "if ( \$kept && \$kept['user_id'] ) {\n\t\t\t\$preselect = \$kept['user_id'];" ),
			strpos( $creds, "\$preselect = \$search_result['hit'];" )
		);
		$this->assertStringContainsString( "self::render_user_search( 'credentials', \$user_search, array(), \$search_result, self::GENERATE_FORM_ID );", $creds );
		$this->assertStringContainsString( '<?php selected( $preselect, (int) $u->ID ); ?>', $creds );
	}

	/* ---------------------------------------------------------------- R17UX-02 */

	private function echo_mocks(): void {
		WP_Mock::userFunction( 'esc_html', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'esc_attr', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'esc_url', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'sanitize_key', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction(
			'_n',
			array(
				'return' => static function ( $single, $plural, $n ) {
					return 1 === (int) $n ? $single : $plural;
				},
			)
		);
		WP_Mock::userFunction(
			'esc_html_e',
			array(
				'return' => static function ( $text ) {
					echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test double.
				},
			)
		);
	}

	private function short_list( array $items ): string {
		ob_start();
		\AI_Site_Connector_Admin_App_Passwords::render_short_list( $items, 'Any IP' );
		return (string) ob_get_clean();
	}

	public function test_overflow_items_are_in_a_details_disclosure_not_a_title(): void {
		$this->echo_mocks();
		$html = $this->short_list( array( 'a', 'b', 'c', 'd', 'e' ) );
		$this->assertStringNotContainsString( 'title=', $html );
		$this->assertStringContainsString( '<code>a</code><br /><code>b</code><br /><code>c</code>', $html );
		$this->assertStringContainsString( '<details class="asc-short-list-more"><summary>+2 more</summary><ul><li><code>d</code></li><li><code>e</code></li></ul></details>', $html );
	}

	public function test_short_lists_without_overflow_have_no_disclosure(): void {
		$this->echo_mocks();
		$this->assertSame( '<code>a</code><br /><code>b</code><br /><code>c</code>', $this->short_list( array( 'a', 'b', 'c' ) ) );
		$this->assertSame( '<span class="description">Any IP</span>', $this->short_list( array() ) );
	}

	/* ---------------------------------------------------------------- R17UX-03 */

	public function test_restrictions_include_the_site_allowlist(): void {
		$out = \AI_Site_Connector_Admin_App_Passwords::credential_restrictions( array( 'blog_ids' => array( '3', 1, 3, 0 ) ), 1900000000 );
		$this->assertSame( array( 1, 3 ), $out['sites'] );
		$this->assertSame( array(), \AI_Site_Connector_Admin_App_Passwords::credential_restrictions( array(), 1900000000 )['sites'] );
	}

	public function test_credentials_table_has_a_sites_column_on_multisite(): void {
		$src = self::source( 'includes/admin/class-admin-app-passwords.php' );
		$this->assertStringContainsString( "<?php if ( \$network ) : ?><th><?php esc_html_e( 'Sites', 'ai-site-connector' ); ?></th><?php endif; ?>", $src );
		$this->assertStringContainsString( "<td class=\"asc-cred-sites\"><?php self::render_short_list( array_map( 'strval', \$limits['sites'] ), __( 'All sites', 'ai-site-connector' ) ); ?></td>", $src );
		$this->assertStringContainsString( '$network = is_multisite();', $src );
	}

	/* ---------------------------------------------------------------- R17UX-04 */

	public function test_remaining_count_strings_use_plural_forms(): void {
		$cases = array(
			'includes/admin/class-admin-audit.php'         => "_n( 'Showing %1\$d of %2\$d row. Page %3\$d of %4\$d.', 'Showing %1\$d of %2\$d rows. Page %3\$d of %4\$d.', \$total_rows,",
			'includes/class-onboarding.php'                => "_n( '%1\$d of %2\$d step complete.",
			'includes/admin/class-admin-app-passwords.php' => "_n( '+%d more', '+%d more', count( \$rest ),",
			'includes/admin/class-admin-export.php'        => "'Partial export: %1\$d of %2\$d media item (%3\$d bytes)",
		);
		foreach ( $cases as $file => $needle ) {
			$this->assertStringContainsString( $needle, self::source( $file ), $file );
		}
		$this->assertStringNotContainsString( "__( 'Showing %1\$d of %2\$d rows.", self::source( 'includes/admin/class-admin-audit.php' ) );
		$this->assertStringNotContainsString( "__( '%1\$d of %2\$d steps complete.", self::source( 'includes/class-onboarding.php' ) );
		$this->assertStringNotContainsString( "__( '+%d more'", self::source( 'includes/admin/class-admin-app-passwords.php' ) );
		$this->assertStringNotContainsString( "__( 'Partial export:", self::source( 'includes/admin/class-admin-export.php' ) );
	}

	public function test_partial_export_message_picks_the_form_by_total(): void {
		WP_Mock::userFunction(
			'_n',
			array(
				'return' => static function ( $single, $plural, $n ) {
					return 1 === (int) $n ? $single : $plural;
				},
			)
		);
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-export.php';
		$one = \AI_Site_Connector_Admin_Export::partial_export_message(
			array(
				'count'         => 0,
				'total'         => 1,
				'next_after_id' => 0,
			),
			0
		);
		$this->assertStringStartsWith( 'Partial export: 0 of 1 media item (0 bytes)', $one );
	}
}

/**
 * IDs of picker users, as ints.
 *
 * @param object[] $users Users.
 * @return int[]
 */
function wp_list_pluck_ids( array $users ): array {
	return array_map(
		static function ( $u ) {
			return (int) $u->ID;
		},
		$users
	);
}

/**
 * JSON for an assertion message.
 *
 * @param mixed $value Value.
 * @return string
 */
function wp_json_encode_test( $value ): string {
	return (string) json_encode( $value );
}
