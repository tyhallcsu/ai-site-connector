<?php
/**
 * Static source checks for admin-side conventions.
 *
 * - QAL-29: every admin_post_* handler checks a capability and then the
 *   nonce before doing anything else.
 * - QAL-05: only the admin page writes or reads the flash transient; every
 *   other class goes through Admin_Page::flash_public().
 * - QAL-06: only the admin page knows the parent screen (tools.php); every
 *   other link goes through Admin_Page::tab_url().
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;

class AdminConventionsTest extends TestCase {

	/**
	 * Plugin PHP sources: includes/*.php, the REST route groups in
	 * includes/rest/ (QAL-10) and the main plugin file.
	 *
	 * @return array<string, string> Relative path => source.
	 */
	private static function sources(): array {
		$root  = dirname( __DIR__, 2 );
		$files = array_merge( glob( $root . '/includes/*.php' ), glob( $root . '/includes/rest/*.php' ) );
		$files[] = $root . '/ai-site-connector.php';
		$out = array();
		foreach ( $files as $file ) {
			$out[ substr( $file, strlen( $root ) + 1 ) ] = (string) file_get_contents( $file );
		}
		return $out;
	}

	/**
	 * Every admin_post_* hook: hook name, file, and handler method name.
	 *
	 * @return array<int, array{hook:string, file:string, method:string|null}>
	 */
	private static function admin_post_hooks(): array {
		$hooks = array();
		foreach ( self::sources() as $file => $src ) {
			preg_match_all( "/add_action\\(\\s*'(admin_post_(?:nopriv_)?[a-z0-9_]+)'\\s*,\\s*(.+?)\\)\\s*;/s", $src, $m, PREG_SET_ORDER );
			foreach ( $m as $match ) {
				$method = null;
				if ( preg_match( "/^array\\(\\s*(?:__CLASS__|self::class|'[A-Za-z_]+')\\s*,\\s*'([a-z0-9_]+)'\\s*\\)$/i", trim( $match[2] ), $mm ) ) {
					$method = $mm[1];
				}
				$hooks[] = array(
					'hook'   => $match[1],
					'file'   => $file,
					'method' => $method,
				);
			}
		}
		return $hooks;
	}

	/**
	 * First $count top-level statements of a method body, whitespace and
	 * comments removed.
	 *
	 * @param string $src    File source.
	 * @param string $method Method name.
	 * @param int    $count  Statements to return.
	 * @return string[]|null Null when the method is not found.
	 */
	private static function leading_statements( string $src, string $method, int $count ): ?array {
		$tokens = token_get_all( $src );
		$n      = count( $tokens );
		for ( $i = 0; $i < $n; $i++ ) {
			if ( ! is_array( $tokens[ $i ] ) || T_FUNCTION !== $tokens[ $i ][0] ) {
				continue;
			}
			$j = $i + 1;
			while ( $j < $n && is_array( $tokens[ $j ] ) && T_WHITESPACE === $tokens[ $j ][0] ) {
				$j++;
			}
			if ( ! is_array( $tokens[ $j ] ) || T_STRING !== $tokens[ $j ][0] || $method !== $tokens[ $j ][1] ) {
				continue;
			}
			while ( $j < $n && '{' !== $tokens[ $j ] ) {
				$j++;
			}
			$statements = array();
			$current    = '';
			$depth      = 0;
			for ( $k = $j + 1; $k < $n && count( $statements ) < $count; $k++ ) {
				$t = $tokens[ $k ];
				if ( is_array( $t ) ) {
					if ( in_array( $t[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
						continue;
					}
					if ( in_array( $t[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) {
						$depth++;
					}
					$current .= $t[1];
					continue;
				}
				if ( '{' === $t ) {
					$depth++;
				} elseif ( '}' === $t ) {
					if ( 0 === $depth ) {
						break; // End of the method body.
					}
					$depth--;
					if ( 0 === $depth ) {
						$current     .= $t;
						$statements[] = $current;
						$current      = '';
						continue;
					}
				}
				$current .= $t;
				if ( ';' === $t && 0 === $depth ) {
					$statements[] = $current;
					$current      = '';
				}
			}
			return $statements;
		}
		return null;
	}

	public function test_admin_post_hooks_are_found(): void {
		// Guards the scan itself: a regex that stops matching must not
		// turn the handler check below into a vacuous pass.
		$this->assertGreaterThanOrEqual( 20, count( self::admin_post_hooks() ) );
	}

	/**
	 * QAL-29: capability check first, nonce check second, in every
	 * admin_post_* handler.
	 */
	public function test_every_admin_post_handler_checks_capability_then_nonce(): void {
		$sources = self::sources();
		foreach ( self::admin_post_hooks() as $hook ) {
			$this->assertStringNotContainsString( 'nopriv', $hook['hook'], $hook['hook'] . ' in ' . $hook['file'] . ': unauthenticated admin-post hooks are not allowed' );
			$this->assertNotNull( $hook['method'], $hook['hook'] . ' in ' . $hook['file'] . ' must use a named static method so its checks can be verified' );
			$stmts = self::leading_statements( $sources[ $hook['file'] ], $hook['method'], 2 );
			$this->assertNotNull( $stmts, $hook['method'] . ' not found in ' . $hook['file'] );
			$this->assertCount( 2, $stmts, $hook['method'] . ' is too short to hold the capability and nonce checks' );
			$this->assertMatchesRegularExpression(
				'/^if\(!current_user_can\(\'[a-z_]+\'\)\)\{wp_die\(/',
				$stmts[0],
				$hook['file'] . '::' . $hook['method'] . ' must start with if ( ! current_user_can( ... ) ) { wp_die( ... ) }'
			);
			$this->assertMatchesRegularExpression(
				'/^check_admin_referer\(/',
				$stmts[1],
				$hook['file'] . '::' . $hook['method'] . ' must call check_admin_referer() right after the capability check'
			);
		}
	}

	/**
	 * Admin-post actions that still verify the legacy shared nonce. The
	 * webhook settings forms move in their own change; keep this list
	 * shrinking, never growing.
	 */
	const SHARED_NONCE_ALLOWED = array( 'ai_site_connector_save_webhook', 'ai_site_connector_test_webhook' );

	/**
	 * SEC-25: every handler verifies a nonce for its own admin-post action,
	 * so one leaked nonce cannot authorize a different admin action.
	 */
	public function test_every_admin_post_handler_verifies_its_own_action_nonce(): void {
		$sources = self::sources();
		$checked = 0;
		foreach ( self::admin_post_hooks() as $hook ) {
			$action = substr( $hook['hook'], strlen( 'admin_post_' ) );
			$stmts  = self::leading_statements( $sources[ $hook['file'] ], (string) $hook['method'], 2 );
			$this->assertNotNull( $stmts, $hook['method'] . ' not found' );
			if ( in_array( $action, self::SHARED_NONCE_ALLOWED, true ) ) {
				continue;
			}
			$this->assertMatchesRegularExpression(
				'/^check_admin_referer\(\'' . preg_quote( $action, '/' ) . '\'[,)]/',
				$stmts[1],
				$hook['file'] . '::' . $hook['method'] . " must verify the '" . $action . "' nonce, not a shared one"
			);
			++$checked;
		}
		$this->assertGreaterThanOrEqual( 20, $checked );
	}

	/**
	 * SEC-25: each admin-post form on the admin page signs the action it
	 * posts to.
	 */
	public function test_admin_page_forms_sign_their_own_action(): void {
		$src = self::sources()['includes/class-admin-page.php'];
		preg_match_all( '/self::nonce_field\(([^;]*)\);\s*\?>\s*<input type="hidden" name="action" value="([a-z_]+)"/', $src, $forms, PREG_SET_ORDER );
		$this->assertGreaterThanOrEqual( 15, count( $forms ) );
		foreach ( $forms as $form ) {
			if ( in_array( $form[2], self::SHARED_NONCE_ALLOWED, true ) ) {
				continue;
			}
			$this->assertMatchesRegularExpression( '/^\s*\'' . preg_quote( $form[2], '/' ) . '\'/', $form[1], 'form for ' . $form[2] . ' signs a different nonce action' );
		}
	}

	/**
	 * UX-24 / UX-25: admin screens carry no inline script, inline event
	 * handler or inline style attribute; behaviour lives in assets/admin.js
	 * and presentation in assets/admin.css. The webhook settings card is
	 * excluded until the webhook lane rewrites it.
	 */
	public function test_admin_markup_has_no_inline_script_handlers_or_styles(): void {
		foreach ( array( 'includes/class-admin-page.php', 'includes/class-onboarding.php' ) as $file ) {
			$src = self::sources()[ $file ];
			$start = strpos( $src, 'function render_audit_webhook_card' );
			if ( false !== $start ) {
				$end = strpos( $src, 'private static function', $start + 10 );
				$src = substr( $src, 0, $start ) . substr( $src, (int) $end );
			}
			$this->assertSame( 0, preg_match( '/<script\b/i', $src ), $file . ' prints an inline <script>; move it to assets/admin.js' );
			$this->assertSame( 0, preg_match( '/\son(?:click|submit|change|load)\s*=/i', $src ), $file . ' uses an inline event handler; use a data attribute handled in assets/admin.js' );
			$this->assertSame( 0, preg_match( '/\sstyle\s*=\s*["\']/i', $src ), $file . ' uses an inline style attribute; add a class to assets/admin.css' );
		}
		$js = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/admin.js' );
		$this->assertStringContainsString( 'data-asc-confirm', $js, 'admin.js must handle data-asc-confirm forms' );
		$this->assertStringContainsString( 'asc-try-it', $js, 'admin.js must drive the API Explorer' );
	}

	/**
	 * The parser rejects a handler that does work before its checks.
	 */
	public function test_parser_flags_a_handler_without_a_leading_nonce_check(): void {
		$src   = "<?php class X { public static function h() { if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'no' ); } update_option( 'a', 1 ); check_admin_referer( 'x' ); } }";
		$stmts = self::leading_statements( $src, 'h', 2 );
		$this->assertSame( "if(!current_user_can('manage_options')){wp_die('no');}", $stmts[0] );
		$this->assertDoesNotMatchRegularExpression( '/^check_admin_referer\(/', $stmts[1] );
	}

	/**
	 * QAL-05: the flash transient has one writer and one reader.
	 */
	public function test_only_the_admin_page_touches_the_flash_transient(): void {
		foreach ( self::sources() as $file => $src ) {
			if ( 'includes/class-admin-page.php' === $file ) {
				continue;
			}
			$this->assertStringNotContainsString( 'FLASH_OPTION', $src, $file . ' must use AI_Site_Connector_Admin_Page::flash_public() / consume_flash_public()' );
			$this->assertStringNotContainsString( 'ai_site_connector_flash', $src, $file . ' must not build the flash transient key by hand' );
		}
	}

	/**
	 * QAL-06: tab links go through tab_url(); only the admin page names
	 * the parent screen.
	 */
	public function test_only_the_admin_page_names_the_parent_screen(): void {
		foreach ( self::sources() as $file => $src ) {
			$count = substr_count( $src, "'tools.php" );
			if ( 'includes/class-admin-page.php' === $file ) {
				$this->assertSame( 1, $count, 'class-admin-page.php should name tools.php only in PARENT_FILE' );
				continue;
			}
			$this->assertSame( 0, $count, $file . ' must link to tabs with AI_Site_Connector_Admin_Page::tab_url()' );
			$this->assertSame( 0, preg_match( "/'page'\\s*=>\\s*AI_Site_Connector_Admin_Page::PAGE_SLUG/", $src ), $file . ' builds a page URL by hand; use tab_url()' );
		}
	}
}
