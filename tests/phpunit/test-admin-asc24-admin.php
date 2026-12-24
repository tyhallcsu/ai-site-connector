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
	 */
	private function live_check( array $post, bool $known = true, string $status = 'fail' ): array {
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
			static function () {
				return true;
			}
		);
		\Patchwork\redefine(
			'AI_Site_Connector_Diagnostics::credential_round_trip',
			static function () use ( $status ) {
				return array(
					'status' => $status,
					'code'   => 401,
					'hint'   => 'TEST hint.',
				);
			}
		);
		\Patchwork\redefine( 'AI_Site_Connector_Admin_Page::flash_public', static function () {} );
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

	public function test_live_check_redirect_keeps_the_user_after_a_pass_without_search(): void {
		$this->assertSame( array( 'ai_user' => 42 ), $this->live_check( array( 'ai_user_id' => '42' ), true, 'pass' ) );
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
	 * @param string $search Search term.
	 * @param array  $ids    IDs the database matched.
	 */
	private static function search_hit( string $search, array $ids ): array {
		$asked = array();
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
		$this->assertSame( 2, $asked[0]['number'] );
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
		$html = (string) ob_get_clean();
		self::assertSame( 1, preg_match( '#<th>Status</th>\s*<td>(.*?)</td>#s', $html, $s ) );
		self::assertSame( $can_update, false !== strpos( $html, '>Check for updates now</button>' ) );
		return trim( $s[1] );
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
}
