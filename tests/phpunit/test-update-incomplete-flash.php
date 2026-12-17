<?php
/**
 * R5UX-08: when a self-update stops without a WP_Error, the admin flash
 * names the reason the upgrader skin gave and links to the audit tab
 * filtered to failed updates, instead of a generic "check the server
 * error log".
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

if ( ! defined( 'AI_SITE_CONNECTOR_BASENAME' ) ) {
	define( 'AI_SITE_CONNECTOR_BASENAME', 'ai-site-connector/ai-site-connector.php' );
}
if ( ! defined( 'AI_SITE_CONNECTOR_DIR' ) ) {
	define( 'AI_SITE_CONNECTOR_DIR', dirname( __DIR__, 2 ) . '/' );
}
if ( ! defined( 'AI_SITE_CONNECTOR_FILE' ) ) {
	define( 'AI_SITE_CONNECTOR_FILE', dirname( __DIR__, 2 ) . '/ai-site-connector.php' );
}

/**
 * WP_Error double with has_errors(), which the shared stub lacks.
 */
class R5UX08_Skin_Errors extends \WP_Error {
	public function has_errors() {
		return '' !== $this->code;
	}
}

class UpdateIncompleteFlashTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-secret-box.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-updater.php';
		WP_Mock::userFunction(
			'wp_strip_all_tags',
			array(
				'return' => function ( $s ) {
					return strip_tags( (string) $s );
				},
			)
		);
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private static function reason( $skin ) {
		$m = new \ReflectionMethod( 'AI_Site_Connector_Updater', 'incomplete_update_reason' );
		if ( PHP_VERSION_ID < 80100 ) {
			$m->setAccessible( true );
		}
		return $m->invoke( null, $skin );
	}

	private static function skin( $errors ) {
		return new class( $errors ) {
			private $errors;
			public function __construct( $errors ) {
				$this->errors = $errors;
			}
			public function get_errors() {
				return $this->errors;
			}
		};
	}

	public function test_reason_is_the_skin_error(): void {
		$skin = self::skin( new R5UX08_Skin_Errors( 'folder_exists', 'Destination folder already exists.' ) );
		$this->assertSame( 'Destination folder already exists.', self::reason( $skin ) );
	}

	public function test_reason_uses_the_last_message_of_a_skin_without_get_errors(): void {
		// Shaped like Automatic_Upgrader_Skin: a message list, no get_errors().
		$skin = new class() {
			public function get_upgrade_messages() {
				return array( 'Downloading update&#8230;', '<p>Could not create directory.</p>', '' );
			}
		};
		$this->assertSame( 'Could not create directory.', self::reason( $skin ) );
	}

	public function test_run_update_uses_a_skin_that_collects_errors(): void {
		$src = (string) file_get_contents( AI_SITE_CONNECTOR_DIR . 'includes/class-updater.php' );
		$this->assertSame( 1, preg_match( '/function handle_run_update\(\)\s*\{(.*?)\n\t\}/s', $src, $m ) );
		$this->assertStringContainsString( 'new WP_Ajax_Upgrader_Skin()', $m[1] );
	}

	public function test_reason_falls_back_when_the_skin_has_nothing(): void {
		$fallback = 'Update reported no result; check error log.';
		$this->assertSame( $fallback, self::reason( self::skin( new R5UX08_Skin_Errors() ) ) );
		$this->assertSame( $fallback, self::reason( self::skin( null ) ) );
		$this->assertSame( $fallback, self::reason( new \stdClass() ) );
	}

	public function test_audit_url_filters_the_audit_tab_to_failed_updates(): void {
		WP_Mock::userFunction( 'admin_url', array( 'return' => 'https://example.com/wp-admin/tools.php' ) );
		WP_Mock::userFunction(
			'add_query_arg',
			array(
				'return' => function ( $args, $url ) {
					return $url . '?' . http_build_query( $args );
				},
			)
		);
		$url = \AI_Site_Connector_Updater::update_audit_url();
		$this->assertStringContainsString( 'tab=audit', $url );
		$this->assertStringContainsString( 'filter_action=update_failed', $url );
	}

	public function test_incomplete_update_flashes_the_reason_and_the_audit_link(): void {
		$src = (string) file_get_contents( AI_SITE_CONNECTOR_DIR . 'includes/class-updater.php' );
		$this->assertSame( 1, preg_match( '/function handle_run_update\(\)\s*\{(.*?)\n\t\}/s', $src, $m ) );
		$body = $m[1];
		$this->assertStringNotContainsString( 'Check the server error log', $body );
		$this->assertSame( 1, preg_match( '/\$msg\s*=\s*self::incomplete_update_reason\(\s*\$skin\s*\)/', $body ) );
		$this->assertSame(
			1,
			preg_match( "/self::flash\(\s*sprintf\(\s*\/\* translators:[^*]*\*\/\s*__\( 'Update did not complete: %s', 'ai-site-connector' \),\s*\\\$msg\s*\),\s*'error',\s*array\( 'audit_url' => self::update_audit_url\(\) \)/", $body ),
			'the did-not-complete flash must carry the skin reason and the audit link'
		);
	}

	public function test_plugins_screen_notice_escapes_the_reason_and_links_the_audit_log(): void {
		$_GET['asc_update_check'] = '1';
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
		WP_Mock::userFunction( 'get_current_screen', array( 'return' => (object) array( 'id' => 'plugins' ) ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => 7 ) );
		WP_Mock::userFunction( 'wp_salt', array( 'return' => 'TEST_FAKE_SALT' ) );
		WP_Mock::userFunction( 'delete_transient', array( 'return' => true ) );
		foreach ( array( 'esc_html', 'esc_html__' ) as $fn ) {
			WP_Mock::userFunction(
				$fn,
				array(
					'return' => function ( $s ) {
						return htmlspecialchars( (string) $s, ENT_QUOTES );
					},
				)
			);
		}
		WP_Mock::userFunction(
			'esc_url',
			array(
				'return' => function ( $s ) {
					return htmlspecialchars( (string) $s, ENT_QUOTES );
				},
			)
		);
		$stored = null;
		WP_Mock::userFunction(
			'set_transient',
			array(
				'return' => function ( $key, $value ) use ( &$stored ) {
					$stored = $value;
					return true;
				},
			)
		);
		\AI_Site_Connector_Admin_Page::flash_public(
			'Update did not complete: <script>x</script>',
			'error',
			array( 'audit_url' => 'https://example.com/wp-admin/tools.php?page=ai-site-connector&tab=audit&filter_action=update_failed' )
		);
		WP_Mock::userFunction( 'get_transient', array( 'return' => $stored ) );

		ob_start();
		try {
			\AI_Site_Connector_Updater::plugins_screen_notice();
		} finally {
			$html = (string) ob_get_clean();
			unset( $_GET['asc_update_check'] );
		}
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( 'Update did not complete: &lt;script&gt;x&lt;/script&gt;', $html );
		$this->assertStringContainsString( 'filter_action=update_failed', $html );
		$this->assertStringContainsString( '>View the audit log</a></p></div>', $html );
	}

	public function test_admin_page_flash_renders_the_audit_link(): void {
		$src = (string) file_get_contents( AI_SITE_CONNECTOR_DIR . 'includes/class-admin-page.php' );
		$this->assertStringContainsString( "esc_url( \$flash['extra']['audit_url'] )", $src );
	}
}
