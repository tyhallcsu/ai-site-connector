<?php
/**
 * Round 24 admin copy lane:
 * - R24UX-02: the live sign-in check comes back with the tested user
 *   preselected and the search kept, and preselects a user just found
 *   with "Find another user".
 * - R24UX-03: the Updates status names "Check for updates now" only when
 *   that button is shown.
 * - R24UX-06: the plugin removal help shows wp user delete in a <code>
 *   element, not between Markdown backticks.
 * - R26UX-02: the Generate and live sign-in pickers list only users the
 *   admin may manage, and the live check names that refusal.
 * - R26UX-03: the withdrawn-release advice names only controls shown.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

/** Thrown by the redirect double so the handler stops like exit would. */
class Asc24_Redirect extends \Exception {
	/** @var array Extra query args passed to redirect_back_public(). */
	public $extra = array();
}

class AdminAsc24AdminTest extends TestCase {

	/** @var string[] Messages flashed by the last live_check(). */
	private $flashes = array();

	/** @var string[] Notice types of those messages. */
	private $flash_types = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once __DIR__ . '/fixtures/wp-user-stub.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-user-manager.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-application-passwords.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-diagnostics.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-updater.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-app-passwords.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-connection.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/class-admin-overview.php';
	}

	protected function tearDown(): void {
		$_POST = array();
		WP_Mock::tearDown();
	}

	private static function source( string $rel ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $rel );
	}

	/* ---------------------------------------------------------------- R24UX-02 */

	/**
	 * Run handle_live_signin_check() with $post and return the extra query
	 * args it redirects with.
	 *
	 * @param array  $post   Submitted fields.
	 * @param bool   $known  Whether the user can be picked.
	 * @param string $status Result of the round trip.
	 * @param bool   $manageable Whether the admin may manage the user.
	 * @param string $revocation What became of the temporary password.
	 */
	private function live_check( array $post, bool $known = true, string $status = 'fail', bool $manageable = true, string $revocation = 'revoked' ): array {
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
		WP_Mock::userFunction( 'check_admin_referer', array( 'return' => 1 ) );
		WP_Mock::userFunction( 'wp_unslash', array( 'return_arg' => 0 ) );
		// Whichever WP_User double loaded first; declare the login it lacks.
		$user     = new class() extends \WP_User {
			/** @var string */
			public $user_login = 'found-editor';
		};
		$user->ID = 42;
		WP_Mock::userFunction( 'get_userdata', array( 'return' => $user ) );
		\Patchwork\redefine(
			'AI_Site_Connector_User_Manager::is_pickable',
			static function () use ( $known ) {
				return $known;
			}
		);
		\Patchwork\redefine(
			'AI_Site_Connector_Application_Passwords::authorize_target',
			static function () use ( $manageable ) {
				return $manageable ? true : new \WP_Error( 'rest_forbidden_target_user', 'TEST denied.' );
			}
		);
		\Patchwork\redefine(
			'AI_Site_Connector_Diagnostics::credential_round_trip',
			static function () use ( $status, $revocation ) {
				return array(
					'status'     => $status,
					'code'       => 401,
					'hint'       => 'TEST hint.',
					'revocation' => $revocation,
				);
			}
		);
		$this->flashes = array();
		$flashes       = &$this->flashes;
		$this->flash_types = array();
		$types             = &$this->flash_types;
		\Patchwork\redefine(
			'AI_Site_Connector_Admin_Page::flash_public',
			static function ( $message, $type = 'success' ) use ( &$flashes, &$types ) {
				$flashes[] = $message;
				$types[]   = $type;
			}
		);
		\Patchwork\redefine(
			'AI_Site_Connector_Admin_Page::redirect_back_public',
			static function ( $tab = 'overview', array $extra = array() ) {
				$e        = new Asc24_Redirect( $tab );
				$e->extra = $extra;
				throw $e;
			}
		);
		$_POST = $post;
		try {
			\AI_Site_Connector_Admin_Connection::handle_live_signin_check();
		} catch ( Asc24_Redirect $e ) {
			$this->assertSame( 'connection', $e->getMessage() );
			return $e->extra;
		}
		$this->fail( 'handler did not redirect' );
	}

	public function test_live_check_redirect_keeps_the_user_and_the_search(): void {
		$this->assertSame(
			array(
				'ai_user_search' => 'found',
				'ai_user'        => 42,
			),
			$this->live_check(
				array(
					'ai_user_id'     => '42',
					'ai_user_search' => 'found',
				)
			)
		);
	}

	/** R62UX-01: tab_url() encodes the values, so the handler passes them raw. */
	public function test_live_check_redirect_passes_a_plus_tagged_search_raw(): void {
		$back = $this->live_check(
			array(
				'ai_user_id'     => '42',
				'ai_user_search' => 'admin+ai-agent@example.com',
			)
		);
		$this->assertSame( 'admin+ai-agent@example.com', $back['ai_user_search'] );
	}

	public function test_live_check_redirect_keeps_the_user_after_a_pass_without_search(): void {
		$this->assertSame( array( 'ai_user' => 42 ), $this->live_check( array( 'ai_user_id' => '42' ), true, 'pass' ) );
	}

	/** R57UX-03: a pass whose temporary password may still work is a warning. */
	public function test_live_check_pass_warns_when_the_password_was_not_revoked(): void {
		$this->live_check( array( 'ai_user_id' => '42' ), true, 'pass' );
		$this->assertSame( array( 'success' ), $this->flash_types );
		$this->live_check( array( 'ai_user_id' => '42' ), true, 'pass', true, 'failed' );
		$this->assertSame( array( 'warning' ), $this->flash_types );
		$this->assertStringContainsString( 'could not be revoked', $this->flashes[0] );
	}

	public function test_live_check_refusal_keeps_the_search_only(): void {
		$this->assertSame(
			array( 'ai_user_search' => 'found' ),
			$this->live_check(
				array(
					'ai_user_id'     => '42',
					'ai_user_search' => 'found',
				),
				false
			)
		);
	}

	/**
	 * Run search_hit_id() with get_users() returning $ids; return the
	 * result and the query args it used.
	 *
	 * @param string     $search     Search term.
	 * @param array      $ids        IDs the database matched.
	 * @param array|null $manageable IDs the admin may manage (null: all).
	 */
	private static function search_hit( string $search, array $ids, ?array $manageable = null ): array {
		$asked = array();
		WP_Mock::userFunction( 'is_multisite' )->andReturn( false );
		WP_Mock::userFunction( 'current_user_can' )->andReturnUsing(
			static function ( $cap, $id = 0 ) use ( $manageable ) {
				return 'edit_user' === $cap && ( null === $manageable || in_array( (int) $id, $manageable, true ) );
			}
		);
		WP_Mock::userFunction( 'get_users' )->andReturnUsing(
			static function ( $args ) use ( $ids, &$asked ) {
				$asked[] = $args;
				return $ids;
			}
		);
		return array( \AI_Site_Connector_Admin_Connection::search_hit_id( $search ), $asked );
	}

	public function test_search_hit_is_the_only_user_the_database_matched(): void {
		list( $hit, $asked ) = self::search_hit( ' jane ', array( '42' ) );
		$this->assertSame( 42, $hit );
		$this->assertSame( '*jane*', $asked[0]['search'] );
		$this->assertSame( array( 'user_login', 'user_email', 'display_name' ), $asked[0]['search_columns'] );
		// R29UX-01: the picker's own limit, plus one to see "more".
		$this->assertSame( 51, $asked[0]['number'] );
		$this->assertSame( 'login', $asked[0]['orderby'] );
	}

	public function test_search_hit_skips_a_lone_match_the_admin_may_not_manage(): void {
		// R29UX-01: the check would refuse it and it is not among the options.
		$this->assertSame( 0, self::search_hit( 'boss', array( 7 ), array() )[0] );
	}

	public function test_search_hit_is_the_only_manageable_one_of_several_matches(): void {
		$this->assertSame( 8, self::search_hit( 'team', array( 7, 8 ), array( 8 ) )[0] );
	}

	public function test_no_search_hit_past_the_picker_limit(): void {
		// Another manageable match may be past the 50 the picker lists.
		$this->assertSame( 0, self::search_hit( 'user', range( 100, 150 ), array( 100 ) )[0] );
	}

	public function test_no_search_hit_for_several_matches_none_or_no_search(): void {
		// The database decides what matches (accent- and case-insensitive
		// collations), so two matches stay ambiguous.
		$this->assertSame( 0, self::search_hit( 'elodie', array( 3, 4 ) )[0] );
		$this->assertSame( 0, self::search_hit( 'nobody', array() )[0] );
		list( $hit, $asked ) = self::search_hit( '  ', array( 5 ) );
		$this->assertSame( array( 0, array() ), array( $hit, $asked ) );
	}

	public function test_live_check_form_preselects_and_posts_the_search(): void {
		$src = self::source( 'includes/admin/class-admin-connection.php' );
		$this->assertStringContainsString( "\$live_pick = isset( \$_GET['ai_user'] ) ? absint( \$_GET['ai_user'] ) : 0;", $src );
		$this->assertStringContainsString( 'array( $live_pick, get_current_user_id() )', $src );
		$this->assertStringContainsString( '"<?php selected( $live_pick, (int) $u->ID ); ?>>', $src );
		$this->assertStringContainsString( 'name="<?php echo esc_attr( AI_Site_Connector_Admin_App_Passwords::USER_SEARCH_PARAM ); ?>" value="<?php echo esc_attr( $live_search ); ?>"', $src );
	}

	/* ---------------------------------------------------------------- R24UX-03 */

	/** Render the Updates card status with nothing cached and a check queued. */
	private static function queued_status( bool $can_update ): string {
		$html = self::render_updates( $can_update );
		self::assertSame( 1, preg_match( '#<th>Status</th>\s*<td>(.*?)</td>#s', $html, $s ) );
		self::assertSame( $can_update, false !== strpos( $html, '>Check for updates now</button>' ) );
		return trim( $s[1] );
	}

	/** Mock the two inputs of update_block_cause() (R46UX-01). */
	private static function mock_block_cause( bool $file_mods, bool $multisite ): void {
		WP_Mock::userFunction( 'wp_is_file_mod_allowed', array( 'return' => $file_mods ) );
		WP_Mock::userFunction( 'is_multisite', array( 'return' => $multisite ) );
		WP_Mock::userFunction( '__', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'esc_html', array( 'return_arg' => 0 ) );
	}

	/** Render the Updates card with nothing cached and a check queued. */
	private static function render_updates( bool $can_update, bool $file_mods = true, bool $multisite = false ): string {
		self::mock_block_cause( $file_mods, $multisite );
		WP_Mock::userFunction( 'esc_html__', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'esc_attr', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'esc_url', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'admin_url', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'wp_create_nonce', array( 'return' => 'NONCE' ) );
		WP_Mock::userFunction( 'wp_referer_field', array( 'return' => '' ) );
		WP_Mock::userFunction( 'current_user_can', array( 'return' => $can_update ) );
		WP_Mock::userFunction( 'trailingslashit', array( 'return' => '/nonexistent-asc-test-dir/' ) );
		WP_Mock::userFunction( 'get_site_transient', array( 'return' => false ) );
		WP_Mock::userFunction(
			'esc_html_e',
			array(
				'return' => static function ( $text ) {
					echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test double.
				},
			)
		);
		\Patchwork\redefine(
			'AI_Site_Connector_Updater::schedule_background_check',
			static function () {
				return true;
			}
		);
		$m = new \ReflectionMethod( 'AI_Site_Connector_Admin_Overview', 'render_updates_card' );
		if ( PHP_VERSION_ID < 80100 ) {
			$m->setAccessible( true );
		}
		ob_start();
		$m->invoke( null );
		return (string) ob_get_clean();
	}

	public function test_queued_status_names_the_button_only_when_it_is_shown(): void {
		$this->assertSame(
			'<span class="asc-badge">Checking in the background — reload in a minute, or use Check for updates now</span>',
			self::queued_status( true )
		);
	}

	public function test_queued_status_without_update_plugins_does_not_name_the_button(): void {
		$this->assertSame(
			'<span class="asc-badge">Checking in the background — reload in a minute</span>',
			self::queued_status( false )
		);
	}

	/* ---------------------------------------------------------------- R24UX-06 */

	public function test_removal_help_shows_the_command_in_code_not_backticks(): void {
		$src = self::source( 'includes/admin/class-admin-audit.php' );
		$this->assertStringNotContainsString( '`wp user delete`', $src );
		$this->assertStringContainsString( "via the Users screen or %s if you want them gone.', 'ai-site-connector' ),\n\t\t\t\t\t\t'<code>wp user delete</code>'", $src );
		$this->assertStringContainsString( "/* translators: %s: the WP-CLI command, in a code element. */\n\t\t\t\t\t\tesc_html__( 'Even when ticked,", $src );
	}

	/* ---------------------------------------------------------------- R26UX-02 */

	public function test_live_check_names_an_unmanageable_user_and_keeps_the_search(): void {
		$this->assertSame(
			array( 'ai_user_search' => 'found' ),
			$this->live_check(
				array(
					'ai_user_id'     => '42',
					'ai_user_search' => 'found',
				),
				true,
				'pass',
				false
			)
		);
		$this->assertCount( 1, $this->flashes );
		$this->assertStringContainsString( 'You may not run the live sign-in check as found-editor', $this->flashes[0] );
		$this->assertStringNotContainsString( 'Choose a user for the live sign-in check.', $this->flashes[0] );
	}

	public function test_live_check_without_a_user_still_asks_to_choose_one(): void {
		$this->live_check( array( 'ai_user_id' => '0' ), false );
		$this->assertSame( array( 'Choose a user for the live sign-in check.' ), $this->flashes );
	}

	public function test_manageable_users_drops_users_the_admin_may_not_manage(): void {
		\Patchwork\redefine(
			'AI_Site_Connector_Application_Passwords::may_manage_target',
			static function ( $id ) {
				return 0 === $id % 2;
			}
		);
		$users = array();
		foreach ( array( 1, 2, 3, 4 ) as $id ) {
			$users[] = (object) array( 'ID' => $id );
		}
		$ids = array_map(
			static function ( $u ) {
				return $u->ID;
			},
			\AI_Site_Connector_Admin_App_Passwords::manageable_users( $users )
		);
		$this->assertSame( array( 2, 4 ), $ids );
	}

	public function test_generate_and_live_pickers_list_only_manageable_users(): void {
		$cred = self::source( 'includes/admin/class-admin-app-passwords.php' );
		$this->assertStringContainsString( '$users = self::manageable_users( AI_Site_Connector_User_Manager::list_candidate_users(', $cred );
		$conn = self::source( 'includes/admin/class-admin-connection.php' );
		$this->assertStringContainsString( '$live_users = AI_Site_Connector_Admin_App_Passwords::manageable_users( AI_Site_Connector_User_Manager::list_candidate_users(', $conn );
	}

	/* ---------------------------------------------------------------- R26UX-03 */

	public function test_withdrawn_advice_names_only_the_controls_shown(): void {
		self::mock_block_cause( true, false );
		$advice = array( \AI_Site_Connector_Admin_Overview::class, 'withdrawn_advice' );
		$this->assertSame( 'Use Update now below, or roll back to a backup below.', $advice( false, true, true, true ) );
		$this->assertSame( 'Use Update now below to install the newer release.', $advice( false, true, true, false ) );
		$this->assertSame( 'Roll back to a backup below.', $advice( false, true, false, true ) );
		foreach ( array( $advice( false, true, false, false ), $advice( true, true, true, true ), $advice( false, false, true, true ) ) as $text ) {
			$this->assertStringNotContainsString( 'below.', $text );
			$this->assertStringNotContainsString( 'Update now', $text );
		}
		$this->assertStringContainsString( 'docs/RECOVERY.md', $advice( false, true, false, false ) );
		$this->assertStringContainsString( 'AI_SITE_CONNECTOR_UPDATE_DISABLE', $advice( true, true, true, true ) );
		$this->assertStringContainsString( 'update_plugins', $advice( false, false, true, true ) );
	}

	public function test_withdrawn_row_without_backups_or_update_does_not_point_below(): void {
		\Patchwork\redefine(
			'AI_Site_Connector_Updater::installed_withdrawn',
			static function () {
				return 'TEST reason';
			}
		);
		\Patchwork\redefine(
			'AI_Site_Connector_Updater::update_available',
			static function () {
				return false;
			}
		);
		WP_Mock::userFunction( 'esc_html', array( 'return_arg' => 0 ) );
		$html = self::render_updates( true );
		$this->assertSame( 1, preg_match( '#<th>Installed release</th>\s*<td>(.*?)</td>#s', $html, $row ) );
		$this->assertStringContainsString( 'TEST reason', $row[1] );
		$this->assertStringNotContainsString( 'backup below', $row[1] );
		$this->assertStringContainsString( 'No newer release or backup is available yet.', $row[1] );
		$this->assertStringNotContainsString( 'asc-rollback', $html );
	}

	/* ---------------------------------------------------------------- R46UX-01 */

	public function test_block_cause_prefers_disallowed_file_mods_over_multisite(): void {
		self::mock_block_cause( false, true );
		$this->assertSame( 'file_mods', \AI_Site_Connector_Admin_Overview::update_block_cause() );
	}

	public function test_updates_card_names_disallow_file_mods_not_missing_admins(): void {
		$html = self::render_updates( false, false, false );
		$this->assertStringContainsString( 'File changes are disabled on this site (by DISALLOW_FILE_MODS or a file_mod_allowed filter), so plugins are updated by your deployment process', $html );
		$this->assertStringNotContainsString( 'only super admins / admins', $html );
		$this->assertStringNotContainsString( 'ask an administrator', $html );
	}

	public function test_updates_card_on_a_multisite_sub_site_names_the_network_admin(): void {
		$html = self::render_updates( false, true, true );
		$this->assertStringContainsString( 'On a multisite network only a network (super) administrator can update plugins.', $html );
		$this->assertStringNotContainsString( 'only super admins / admins', $html );
	}

	public function test_updates_card_on_a_single_site_names_the_capability(): void {
		$html = self::render_updates( false, true, false );
		$this->assertStringContainsString( 'Your account does not have the update_plugins capability; ask an administrator who has it to update plugins.', $html );
	}

	public function test_withdrawn_advice_names_the_cause_when_the_admin_cannot_update(): void {
		$advice = array( \AI_Site_Connector_Admin_Overview::class, 'withdrawn_advice' );
		self::mock_block_cause( false, false );
		$text = $advice( false, false, true, true );
		$this->assertStringContainsString( 'DISALLOW_FILE_MODS', $text );
		$this->assertStringContainsString( 'deployment process', $text );
		$this->assertStringNotContainsString( 'Ask an administrator', $text );
	}

	public function test_withdrawn_advice_on_a_multisite_sub_site_asks_the_network_admin(): void {
		$advice = array( \AI_Site_Connector_Admin_Overview::class, 'withdrawn_advice' );
		self::mock_block_cause( true, true );
		$this->assertSame( 'Ask a network (super) administrator to update this plugin or roll it back.', $advice( false, false, false, false ) );
	}
}
