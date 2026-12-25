<?php
/**
 * Review of PR #491, round 6 (R33SEC-01): the PR blanks another user's
 * display name wherever it is their login name (core's default) and they
 * are not a public author: core's users routes, XML-RPC, wp_list_users,
 * wp_list_revisions, the audit log. Core's GET /wp/v2/templates and
 * /wp/v2/template-parts (WordPress 6.5+, any edit_theme_options caller,
 * so an Administrator's AI credential) add author_text, which for a
 * template a user created (original_source "user") is
 * get_user_by( 'id', author )->get( 'display_name' ), with no
 * rest_prepare filter in that controller. The plugin hooks none of the
 * filters that response passes through, so an AI client still reads
 * another admin's login name there.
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
class ReviewPr491R6Test extends TestCase {

	const USER   = 7;
	const OTHER  = 9;
	const ISSUER = 'https://auth.example.test';

	/** @var array<string, array<int, array{0: callable, 1: int}>> Filters/actions the plugin added. */
	private $hooks = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once __DIR__ . '/fixtures/wp-user-stub.php';
		foreach ( array( 'permissions', 'app-password-meta', 'app-password-resolver', 'discovery' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		$GLOBALS['asc_ut_user_meta'] = array();
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['wp_rest_auth_cookie'] );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => self::USER ) );
		WP_Mock::userFunction( 'get_current_blog_id', array( 'return' => 1 ) );
		WP_Mock::userFunction( 'get_option', array( 'return' => false ) );
		WP_Mock::passthruFunction( 'wp_unslash' );
		// An Administrator's AI credential: list_users and edit_theme_options.
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
		WP_Mock::userFunction( 'get_post_types', array( 'return' => array( 'post' => 'post', 'page' => 'page' ) ) );
		// OTHER (another administrator) has no published posts.
		WP_Mock::userFunction( 'count_user_posts', array( 'return' => '0' ) );
		$other = static function () {
			$u                = new \WP_User();
			$u->ID            = self::OTHER;
			$u->user_login    = 'ascutsiteboss';
			$u->display_name  = 'ascutsiteboss';
			$u->user_nicename = 'ascutsiteboss';
			return $u;
		};
		WP_Mock::userFunction(
			'get_userdata',
			array(
				'return' => static function ( $id ) use ( $other ) {
					return self::OTHER === (int) $id ? $other() : false;
				},
			)
		);
		WP_Mock::userFunction(
			'get_user_by',
			array(
				'return' => static function ( $field, $value ) use ( $other ) {
					return 'id' === $field && self::OTHER === (int) $value ? $other() : false;
				},
			)
		);
	}

	protected function tearDown(): void {
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['wp_rest_auth_cookie'], $GLOBALS['asc_ut_user_meta'] );
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		WP_Mock::tearDown();
	}

	/**
	 * Run the plugin callbacks on $tag as core would.
	 *
	 * @param string $tag  Hook.
	 * @param mixed  $value Filtered value.
	 * @param array  $rest Further hook arguments.
	 * @return mixed
	 */
	private function apply( string $tag, $value, array $rest ) {
		foreach ( $this->hooks[ $tag ] ?? array() as $hook ) {
			$value = call_user_func_array( $hook[0], array_slice( array_merge( array( $value ), $rest ), 0, max( 1, $hook[1] ) ) );
		}
		return $value;
	}

	/**
	 * The callbacks AI_Site_Connector_Permissions::register_hooks() adds,
	 * read from its source (WP_Mock refuses to mock add_filter and
	 * add_action, and Patchwork cannot redefine them here): every
	 * add_filter / add_action( 'tag', array( __CLASS__, 'method' ), priority, args ).
	 */
	private function record_hooks(): void {
		$m     = new \ReflectionMethod( 'AI_Site_Connector_Permissions', 'register_hooks' );
		$lines = file( (string) $m->getFileName() );
		$src   = implode( '', array_slice( $lines, $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1 ) );
		preg_match_all( "/add_(?:filter|action)\\(\\s*'([^']+)'\\s*,\\s*array\\(\\s*__CLASS__\\s*,\\s*'([A-Za-z0-9_]+)'\\s*\\)\\s*(?:,\\s*([^,)]+)\\s*(?:,\\s*([0-9]+))?)?\\s*\\)/", $src, $found, PREG_SET_ORDER );
		foreach ( $found as $hook ) {
			$this->hooks[ $hook[1] ][] = array( array( 'AI_Site_Connector_Permissions', $hook[2] ), isset( $hook[4] ) && '' !== $hook[4] ? (int) $hook[4] : 1 );
		}
	}

	public function test_templates_author_text_never_carries_another_users_login_to_an_ai_client(): void {
		$this->record_hooks();
		$this->assertNotEmpty( $this->hooks['rest_prepare_user'] ?? array(), 'sanity: the plugin hooks were recorded' );
		WP_Mock::onFilter( 'ai_site_connector_oauth_authorization_servers' )->with( array() )->reply( array( self::ISSUER ) );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer TEST_FAKE_TOKEN';
		$this->assertTrue( \AI_Site_Connector_Permissions::is_ai_request() );
		$this->assertTrue( \AI_Site_Connector_Permissions::hides_user_name_from_ai( get_userdata( self::OTHER ) ), 'baseline: the users routes hide this name' );

		foreach ( array( 'wp_template' => '/wp/v2/templates', 'wp_template_part' => '/wp/v2/template-parts' ) as $type => $route ) {
			$request = new \WP_REST_Request( 'GET', $route );
			// What WP_REST_Templates_Controller::prepare_item_for_response()
			// builds for a template OTHER created in the Site Editor.
			$template = (object) array(
				'id'              => 'twentytwentyfive//asc-ut-custom',
				'type'            => $type,
				'source'          => 'custom',
				'origin'          => null,
				'has_theme_file'  => false,
				'author'          => self::OTHER,
			);
			$item     = new \WP_REST_Response(
				array(
					'id'              => $template->id,
					'type'            => $type,
					'source'          => 'custom',
					'author'          => self::OTHER,
					'author_text'     => 'ascutsiteboss',
					'original_source' => 'user',
				)
			);
			$item     = $this->apply( "rest_prepare_{$type}", $item, array( $template, $request ) );
			$list     = new \WP_REST_Response( array( $item instanceof \WP_HTTP_Response ? $item->get_data() : $item ) );
			$list     = $this->apply( 'rest_request_after_callbacks', $list, array( array(), $request ) );
			$list     = $this->apply( 'rest_post_dispatch', $list, array( null, $request ) );
			$data     = $list instanceof \WP_HTTP_Response ? $list->get_data() : $list;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- wp_json_encode is not loaded in unit tests.
			$this->assertStringNotContainsStringIgnoringCase( 'ascutsiteboss', (string) json_encode( $data ), "GET {$route} still gives an AI client another non-author's login as author_text: " . json_encode( $data ) );
		}
	}
}
