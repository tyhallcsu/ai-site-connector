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
 * QAL-11 splits the admin page into per-tab classes under includes/admin/.
 * The hooks stay on AI_Site_Connector_Admin_Page as thin delegating
 * wrappers, so the handler checks follow a wrapper to the method that
 * does the work and check that body instead.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;

class AdminConventionsTest extends TestCase {

	/** The admin page facade. */
	const FACADE = 'includes/class-admin-page.php';

	/**
	 * Plugin PHP sources: includes/*.php, the REST route groups in
	 * includes/rest/ (QAL-10), the admin tab classes in includes/admin/
	 * (QAL-11) and the main plugin file.
	 *
	 * @return array<string, string> Relative path => source.
	 */
	private static function sources(): array {
		$root  = dirname( __DIR__, 2 );
		$files = array();
		foreach ( array( '/includes/*.php', '/includes/rest/*.php', '/includes/admin/*.php' ) as $pattern ) {
			$files = array_merge( $files, glob( $root . $pattern ) ?: array() );
		}
		$files[] = $root . '/ai-site-connector.php';
		$out = array();
		foreach ( $files as $file ) {
			$out[ substr( $file, strlen( $root ) + 1 ) ] = (string) file_get_contents( $file );
		}
		return $out;
	}

	/**
	 * Files that make up the admin page: the facade and every tab class
	 * under includes/admin/.
	 *
	 * @param array<string, string> $sources {@see sources()}.
	 * @return array<string, string> Relative path => source.
	 */
	private static function admin_page_sources( array $sources ): array {
		$out = array();
		foreach ( $sources as $file => $src ) {
			if ( self::FACADE === $file || 0 === strpos( $file, 'includes/admin/' ) ) {
				$out[ $file ] = $src;
			}
		}
		return $out;
	}

	/**
	 * Class name => file for every class declared in $sources.
	 *
	 * @param array<string, string> $sources {@see sources()}.
	 * @return array<string, string>
	 */
	private static function class_files( array $sources ): array {
		$map = array();
		foreach ( $sources as $file => $src ) {
			preg_match_all( '/^\\s*(?:final\\s+|abstract\\s+)?class\\s+([A-Za-z_][A-Za-z0-9_]*)/m', $src, $m );
			foreach ( $m[1] as $class ) {
				$map[ $class ] = $file;
			}
		}
		return $map;
	}

	/**
	 * Every admin_post_* hook: hook name, file, handler class and method.
	 *
	 * @param array<string, string> $sources {@see sources()}.
	 * @return array<int, array{hook:string, file:string, class:string|null, method:string|null}>
	 */
	private static function admin_post_hooks( array $sources ): array {
		$hooks = array();
		foreach ( $sources as $file => $src ) {
			preg_match_all( "/add_action\\(\\s*'(admin_post_(?:nopriv_)?[a-z0-9_]+)'\\s*,\\s*(.+?)\\)\\s*;/s", $src, $m, PREG_SET_ORDER );
			$own_class = preg_match( '/^\\s*(?:final\\s+|abstract\\s+)?class\\s+([A-Za-z_][A-Za-z0-9_]*)/m', $src, $cm ) ? $cm[1] : null;
			foreach ( $m as $match ) {
				$class  = null;
				$method = null;
				if ( preg_match( "/^array\\(\\s*(__CLASS__|self::class|'[A-Za-z_]+')\\s*,\\s*'([a-z0-9_]+)'\\s*\\)$/i", trim( $match[2] ), $mm ) ) {
					$class  = "'" === $mm[1][0] ? trim( $mm[1], "'" ) : $own_class;
					$method = $mm[2];
				}
				$hooks[] = array(
					'hook'   => $match[1],
					'file'   => $file,
					'class'  => $class,
					'method' => $method,
				);
			}
		}
		return $hooks;
	}

	/**
	 * Follow thin delegating wrappers (a method whose whole body is
	 * [return] Other_Class::method(); or self::method();) to the method
	 * that does the work.
	 *
	 * @param array<string, string> $sources {@see sources()}.
	 * @param string                $class   Class the hook names.
	 * @param string                $method  Method the hook names.
	 * @return array{file:string, method:string, statements:string[]}|null Null when a method in the chain is missing.
	 */
	private static function resolve_handler( array $sources, string $class, string $method ): ?array {
		$classes = self::class_files( $sources );
		for ( $hops = 0; $hops < 5; $hops++ ) {
			if ( ! isset( $classes[ $class ] ) ) {
				return null;
			}
			$file  = $classes[ $class ];
			$stmts = self::leading_statements( $sources[ $file ], $method, 3 );
			if ( null === $stmts ) {
				return null;
			}
			if ( 1 === count( $stmts ) && preg_match( '/^(?:return)?(self|[A-Za-z_][A-Za-z0-9_]*)::([a-z0-9_]+)\\(\\);$/', $stmts[0], $call ) ) {
				$class  = 'self' === $call[1] ? $class : $call[1];
				$method = $call[2];
				continue;
			}
			return array(
				'file'       => $file,
				'method'     => $method,
				'statements' => $stmts,
			);
		}
		return null;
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

	/**
	 * QAL-29 and SEC-25 violations in $sources: every admin_post_* handler,
	 * after following delegating wrappers, starts with a capability check
	 * and then verifies the nonce of its own admin-post action.
	 *
	 * @param array<string, string> $sources {@see sources()}.
	 * @param int                   $checked Set to the number of handlers checked.
	 * @return string[] One message per violation.
	 */
	private static function handler_violations( array $sources, ?int &$checked = 0 ): array {
		$errors  = array();
		$checked = 0;
		foreach ( self::admin_post_hooks( $sources ) as $hook ) {
			$where = $hook['hook'] . ' in ' . $hook['file'];
			if ( false !== strpos( $hook['hook'], 'nopriv' ) ) {
				$errors[] = $where . ': unauthenticated admin-post hooks are not allowed';
				continue;
			}
			if ( null === $hook['method'] || null === $hook['class'] ) {
				$errors[] = $where . ' must use a named static method so its checks can be verified';
				continue;
			}
			$handler = self::resolve_handler( $sources, $hook['class'], $hook['method'] );
			if ( null === $handler ) {
				$errors[] = $hook['class'] . '::' . $hook['method'] . ' (' . $where . ') not found';
				continue;
			}
			++$checked;
			$name  = $handler['file'] . '::' . $handler['method'];
			$stmts = $handler['statements'];
			if ( count( $stmts ) < 2 ) {
				$errors[] = $name . ' is too short to hold the capability and nonce checks';
				continue;
			}
			// QAL-29: capability check first, nonce check second.
			if ( ! preg_match( '/^if\(!current_user_can\(\'[a-z_]+\'\)\)\{wp_die\(/', $stmts[0] ) ) {
				$errors[] = $name . ' must start with if ( ! current_user_can( ... ) ) { wp_die( ... ) }';
			}
			if ( ! preg_match( '/^check_admin_referer\(/', $stmts[1] ) ) {
				$errors[] = $name . ' must call check_admin_referer() right after the capability check';
				continue;
			}
			// SEC-25: the nonce is the handler's own admin-post action.
			$action = substr( $hook['hook'], strlen( 'admin_post_' ) );
			if ( ! preg_match( '/^check_admin_referer\(\'' . preg_quote( $action, '/' ) . '\'[,)]/', $stmts[1] ) ) {
				$errors[] = $name . " must verify the '" . $action . "' nonce, not a shared one";
			}
		}
		return $errors;
	}

	public function test_admin_post_hooks_are_found(): void {
		// Guards the scan itself: a regex that stops matching must not
		// turn the handler check below into a vacuous pass.
		$this->assertGreaterThanOrEqual( 20, count( self::admin_post_hooks( self::sources() ) ) );
	}

	/**
	 * QAL-29 / SEC-25: capability check first, then a nonce check for the
	 * handler's own action, in every admin_post_* handler, wherever the
	 * handler body lives (facade or includes/admin/).
	 */
	public function test_every_admin_post_handler_checks_capability_then_its_own_nonce(): void {
		$checked = 0;
		$errors  = self::handler_violations( self::sources(), $checked );
		$this->assertSame( array(), $errors, implode( "\n", $errors ) );
		$this->assertGreaterThanOrEqual( 20, $checked );
	}

	/**
	 * SEC-25: each admin-post form on the admin page (facade or a tab class
	 * under includes/admin/) signs the action it posts to.
	 */
	public function test_admin_page_forms_sign_their_own_action(): void {
		$count  = 0;
		$errors = self::form_violations( self::admin_page_sources( self::sources() ), $count );
		$this->assertSame( array(), $errors, implode( "\n", $errors ) );
		$this->assertGreaterThanOrEqual( 17, $count );
	}

	/**
	 * SEC-25 violations in admin page forms: a form whose nonce_field() call
	 * does not sign the admin-post action it posts to (no argument means the
	 * legacy shared NONCE_ACTION).
	 *
	 * @param array<string, string> $sources Relative path => source.
	 * @param int                   $count   Set to the number of forms checked.
	 * @return string[] One message per violation.
	 */
	private static function form_violations( array $sources, ?int &$count = 0 ): array {
		$errors = array();
		$count  = 0;
		foreach ( $sources as $file => $src ) {
			preg_match_all( '/(?:self|AI_Site_Connector_Admin_Page)::nonce_field\(([^;]*)\);\s*\?>\s*<input type="hidden" name="action" value="([a-z_]+)"/', $src, $forms, PREG_SET_ORDER );
			$count += count( $forms );
			foreach ( $forms as $form ) {
				if ( ! preg_match( '/^\s*\'' . preg_quote( $form[2], '/' ) . '\'/', $form[1] ) ) {
					$errors[] = $file . ': form for ' . $form[2] . ' signs a different nonce action';
				}
			}
		}
		return $errors;
	}

	/**
	 * R4-01: the webhook forms were the last on the shared nonce. A form
	 * that falls back to nonce_field()'s default, or names NONCE_ACTION,
	 * fails the form check; a form signing its own action passes.
	 */
	public function test_form_check_flags_a_form_on_the_shared_nonce(): void {
		$form = static function ( string $args ): array {
			return array( 'includes/admin/class-admin-demo.php' => "<?php ?>\n<form>\n\t<?php AI_Site_Connector_Admin_Page::nonce_field(" . $args . "); ?>\n\t<input type=\"hidden\" name=\"action\" value=\"ai_site_connector_save_webhook\" />\n</form>\n" );
		};
		$expected = array( 'includes/admin/class-admin-demo.php: form for ai_site_connector_save_webhook signs a different nonce action' );
		$this->assertSame( $expected, self::form_violations( $form( '' ) ) );
		$this->assertSame( $expected, self::form_violations( $form( ' AI_Site_Connector_Admin_Page::NONCE_ACTION ' ) ) );
		$this->assertSame( $expected, self::form_violations( $form( " 'ai_site_connector_test_webhook' " ) ) );
		$count = 0;
		$this->assertSame( array(), self::form_violations( $form( " 'ai_site_connector_save_webhook' " ), $count ) );
		$this->assertSame( 1, $count );
	}

	/**
	 * R4-01: a handler that verifies the legacy shared nonce fails the
	 * handler check; no admin-post action is exempt any more.
	 */
	public function test_checker_flags_a_handler_on_the_shared_nonce(): void {
		$errors = self::handler_violations( self::split_sources( "if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'no' ); }\ncheck_admin_referer( AI_Site_Connector_Admin_Page::NONCE_ACTION, AI_Site_Connector_Admin_Page::NONCE_FIELD );\nupdate_option( 'a', 1 );" ) );
		$this->assertSame( array( "includes/admin/class-admin-demo.php::handle_save must verify the 'demo_save' nonce, not a shared one" ), $errors );
	}

	/**
	 * R4-01: no plugin source verifies or signs the legacy shared nonce.
	 */
	public function test_no_source_uses_the_shared_nonce_action(): void {
		foreach ( self::sources() as $file => $src ) {
			$this->assertSame( 0, preg_match( '/(?:check_admin_referer|wp_verify_nonce|wp_create_nonce|nonce_field)\(\s*(?:self|AI_Site_Connector_Admin_Page)::NONCE_ACTION/', $src ), $file . ' uses the shared NONCE_ACTION; sign the admin-post action instead' );
			$this->assertSame( 0, preg_match( '/::nonce_field\(\s*\)/', $src ), $file . ' calls nonce_field() without an action; pass the admin-post action' );
		}
	}

	/**
	 * UX-24 / UX-25: admin screens carry no inline script, inline event
	 * handler or inline style attribute; behaviour lives in assets/admin.js
	 * and presentation in assets/admin.css. No card is exempt (R4-10: the
	 * webhook card was the last one).
	 */
	public function test_admin_markup_has_no_inline_script_handlers_or_styles(): void {
		$sources = self::sources();
		$files   = self::admin_page_sources( $sources );
		$files['includes/class-onboarding.php'] = $sources['includes/class-onboarding.php'];
		foreach ( $files as $file => $src ) {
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
	 * Synthetic facade + tab class: the hook stays on the facade as a thin
	 * wrapper, the work happens in a class under includes/admin/.
	 *
	 * @param string $body Body of the tab class handler.
	 * @return array<string, string>
	 */
	private static function split_sources( string $body ): array {
		return array(
			'includes/class-admin-page.php'    => "<?php\nclass Facade {\n\tpublic static function register_hooks() {\n\t\tadd_action( 'admin_post_demo_save', array( __CLASS__, 'handle_save' ) );\n\t}\n\tpublic static function handle_save() {\n\t\tDemo_Tab::handle_save();\n\t}\n}\n",
			'includes/admin/class-admin-demo.php' => "<?php\nclass Demo_Tab {\n\tpublic static function handle_save() {\n" . $body . "\n\t}\n}\n",
		);
	}

	/**
	 * QAL-11: a wrapper on the facade is followed into includes/admin/, so a
	 * moved handler is still checked, and passes when it is correct.
	 */
	public function test_checker_follows_a_facade_wrapper_into_the_tab_class(): void {
		$checked = 0;
		$errors  = self::handler_violations( self::split_sources( "if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'no' ); }\ncheck_admin_referer( 'demo_save', 'n' );\nupdate_option( 'a', 1 );" ), $checked );
		$this->assertSame( array(), $errors );
		$this->assertSame( 1, $checked );
	}

	/**
	 * QAL-11: a moved handler that skips its nonce check fails the check,
	 * and the message names the tab class file, not the facade wrapper.
	 */
	public function test_checker_flags_a_moved_handler_that_skips_its_nonce(): void {
		$errors = self::handler_violations( self::split_sources( "if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'no' ); }\nupdate_option( 'a', 1 );" ) );
		$this->assertSame( array( "includes/admin/class-admin-demo.php::handle_save must call check_admin_referer() right after the capability check" ), $errors );

		$errors = self::handler_violations( self::split_sources( "if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'no' ); }\ncheck_admin_referer( 'other_action', 'n' );\nupdate_option( 'a', 1 );" ) );
		$this->assertSame( array( "includes/admin/class-admin-demo.php::handle_save must verify the 'demo_save' nonce, not a shared one" ), $errors );

		$errors = self::handler_violations( self::split_sources( "check_admin_referer( 'demo_save', 'n' );\nupdate_option( 'a', 1 );" ) );
		$this->assertContains( 'includes/admin/class-admin-demo.php::handle_save must start with if ( ! current_user_can( ... ) ) { wp_die( ... ) }', $errors );
	}

	/**
	 * A wrapper that points at a missing class or method is a violation,
	 * not a silent pass.
	 */
	public function test_checker_flags_a_wrapper_to_a_missing_handler(): void {
		$sources = self::split_sources( '' );
		unset( $sources['includes/admin/class-admin-demo.php'] );
		$this->assertSame( array( 'Facade::handle_save (admin_post_demo_save in includes/class-admin-page.php) not found' ), self::handler_violations( $sources ) );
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

	/** Gettext calls that return text in the current locale. */
	const I18N_CALLS = array( '__', '_x', '_n', '_nx', 'esc_html__', 'esc_html_x', 'esc_attr__', 'esc_attr_x', 'translate' );

	/**
	 * R14QA-02 / R14UX-04: audit rows store English text, never the
	 * locale of whichever admin or request wrote them. Flags a gettext
	 * call inside a ...::record( ... ) call, and inside an assignment to
	 * a variable that the record() call then stores.
	 *
	 * @param array<string, string> $sources {@see sources()}.
	 * @param int                   $checked Set to the number of record() calls checked.
	 * @return string[] One message per violation.
	 */
	private static function translated_audit_messages( array $sources, ?int &$checked = 0 ): array {
		$errors  = array();
		$checked = 0;
		foreach ( $sources as $file => $src ) {
			$tokens = token_get_all( $src );
			$n      = count( $tokens );
			for ( $i = 0; $i < $n; $i++ ) {
				if ( ! is_array( $tokens[ $i ] ) || T_STRING !== $tokens[ $i ][0] || 'record' !== $tokens[ $i ][1] ) {
					continue;
				}
				$prev = self::skip_ws( $tokens, $i - 1, -1 );
				$open = self::skip_ws( $tokens, $i + 1, 1 );
				if ( ! is_array( $tokens[ $prev ] ) || T_DOUBLE_COLON !== $tokens[ $prev ][0] || '(' !== $tokens[ $open ] ) {
					continue;
				}
				++$checked;
				$line  = $tokens[ $i ][2];
				$depth = 0;
				$vars  = array();
				for ( $k = $open; $k < $n; $k++ ) {
					$t = $tokens[ $k ];
					if ( '(' === $t ) {
						$depth++;
					} elseif ( ')' === $t && 0 === --$depth ) {
						break;
					} elseif ( self::is_i18n_call( $tokens, $k ) ) {
						$errors[] = $file . ':' . $t[2] . ' (record() at line ' . $line . '): ' . $t[1] . '() stores a translated audit message';
					} elseif ( is_array( $t ) && T_VARIABLE === $t[0] && ! self::is_error_code_use( $tokens, $k ) ) {
						$vars[ $t[1] ] = true;
					}
				}
				self::translated_assignments( $tokens, $vars, $i, $file . ':%d (record() at line ' . $line . '): ', $errors );
			}

			// R15-02: helpers such as rollback_failed( $v, $message, $log )
			// that pass a parameter on to record(). A call site must not
			// hand them translated text in a parameter that reaches the row.
			$wrappers = self::audit_wrappers( $tokens );
			for ( $i = 0; $i < $n; $i++ ) {
				if ( ! is_array( $tokens[ $i ] ) || T_STRING !== $tokens[ $i ][0] || ! isset( $wrappers[ $tokens[ $i ][1] ] ) ) {
					continue;
				}
				$prev = self::skip_ws( $tokens, $i - 1, -1 );
				$open = self::skip_ws( $tokens, $i + 1, 1 );
				if ( ! is_array( $tokens[ $prev ] ) || T_DOUBLE_COLON !== $tokens[ $prev ][0] || '(' !== $tokens[ $open ] ) {
					continue;
				}
				$name = $tokens[ $i ][1];
				$line = $tokens[ $i ][2];
				foreach ( self::call_arguments( $tokens, $open ) as $pos => $range ) {
					if ( ! in_array( $pos, $wrappers[ $name ], true ) ) {
						continue;
					}
					$vars = array();
					for ( $k = $range[0]; $k <= $range[1]; $k++ ) {
						if ( self::is_i18n_call( $tokens, $k ) ) {
							$errors[] = $file . ':' . $tokens[ $k ][2] . ' (' . $name . '() at line ' . $line . ', argument ' . ( $pos + 1 ) . '): ' . $tokens[ $k ][1] . '() reaches an audit message';
						} elseif ( is_array( $tokens[ $k ] ) && T_VARIABLE === $tokens[ $k ][0] && ! self::is_error_code_use( $tokens, $k ) ) {
							$vars[ $tokens[ $k ][1] ] = true;
						}
					}
					self::translated_assignments( $tokens, $vars, $i, $file . ':%d (' . $name . '() at line ' . $line . ', argument ' . ( $pos + 1 ) . '): ', $errors );
				}
			}
		}
		return $errors;
	}

	/**
	 * Flag assignments of gettext output, earlier in the same function as
	 * token $before, to any of $vars.
	 *
	 * @param array<int, mixed>   $tokens token_get_all() output.
	 * @param array<string, bool> $vars   Variable names (with $) to check.
	 * @param int                 $before Index of the call that uses them.
	 * @param string              $prefix Error prefix; %d becomes the line.
	 * @param string[]            $errors Appended to.
	 */
	private static function translated_assignments( array $tokens, array $vars, int $before, string $prefix, array &$errors ): void {
		for ( $k = $before - 1; $k >= 0; $k-- ) {
			$t = $tokens[ $k ];
			if ( is_array( $t ) && T_FUNCTION === $t[0] ) {
				break;
			}
			if ( ! is_array( $t ) || T_VARIABLE !== $t[0] || ! isset( $vars[ $t[1] ] ) || '=' !== $tokens[ self::skip_ws( $tokens, $k + 1, 1 ) ] ) {
				continue;
			}
			for ( $m = $k + 1; $m < $before && ';' !== $tokens[ $m ]; $m++ ) {
				if ( self::is_i18n_call( $tokens, $m ) ) {
					$errors[] = sprintf( $prefix, $tokens[ $m ][2] ) . $t[1] . ' holds ' . $tokens[ $m ][1] . '() output stored as an audit message';
				}
			}
		}
	}

	/**
	 * Functions in one file that pass one of their parameters to a
	 * ...::record( ... ) call.
	 *
	 * @param array<int, mixed> $tokens token_get_all() output.
	 * @return array<string, int[]> Function name => zero-based positions of those parameters.
	 */
	private static function audit_wrappers( array $tokens ): array {
		$wrappers = array();
		$n        = count( $tokens );
		for ( $i = 0; $i < $n; $i++ ) {
			if ( ! is_array( $tokens[ $i ] ) || T_FUNCTION !== $tokens[ $i ][0] ) {
				continue;
			}
			$k = self::skip_ws( $tokens, $i + 1, 1 );
			if ( '&' === $tokens[ $k ] ) {
				$k = self::skip_ws( $tokens, $k + 1, 1 );
			}
			if ( ! is_array( $tokens[ $k ] ) || T_STRING !== $tokens[ $k ][0] || 'record' === $tokens[ $k ][1] ) {
				continue;
			}
			$name = $tokens[ $k ][1];
			$open = self::skip_ws( $tokens, $k + 1, 1 );
			if ( '(' !== $tokens[ $open ] ) {
				continue;
			}
			$params = array();
			foreach ( self::call_arguments( $tokens, $open ) as $range ) {
				$var = null;
				for ( $m = $range[0]; $m <= $range[1]; $m++ ) {
					if ( is_array( $tokens[ $m ] ) && T_VARIABLE === $tokens[ $m ][0] ) {
						$var = $tokens[ $m ][1];
						break;
					}
				}
				$params[] = $var;
			}
			// Function body.
			for ( $b = $open; $b < $n && '{' !== $tokens[ $b ] && ';' !== $tokens[ $b ]; $b++ ) {
				if ( ')' === $tokens[ $b ] ) {
					continue;
				}
			}
			if ( ! isset( $tokens[ $b ] ) || '{' !== $tokens[ $b ] ) {
				continue;
			}
			$depth    = 0;
			$recorded = array();
			for ( $m = $b; $m < $n; $m++ ) {
				$t = $tokens[ $m ];
				if ( '{' === $t || ( is_array( $t ) && in_array( $t[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
					$depth++;
				} elseif ( '}' === $t && 0 === --$depth ) {
					break;
				} elseif ( is_array( $t ) && T_STRING === $t[0] && 'record' === $t[1] ) {
					$p = self::skip_ws( $tokens, $m - 1, -1 );
					$o = self::skip_ws( $tokens, $m + 1, 1 );
					if ( ! is_array( $tokens[ $p ] ) || T_DOUBLE_COLON !== $tokens[ $p ][0] || '(' !== $tokens[ $o ] ) {
						continue;
					}
					foreach ( self::call_arguments( $tokens, $o ) as $range ) {
						for ( $v = $range[0]; $v <= $range[1]; $v++ ) {
							if ( is_array( $tokens[ $v ] ) && T_VARIABLE === $tokens[ $v ][0] && ! self::is_error_code_use( $tokens, $v ) ) {
								$recorded[ $tokens[ $v ][1] ] = true;
							}
						}
					}
				}
			}
			$positions = array();
			foreach ( $params as $pos => $var ) {
				if ( null !== $var && isset( $recorded[ $var ] ) ) {
					$positions[] = $pos;
				}
			}
			if ( $positions ) {
				$wrappers[ $name ] = $positions;
			}
		}
		return $wrappers;
	}

	/**
	 * Whether the variable at token $k is read only for its error code
	 * ($error->get_error_code()), which is never translated.
	 *
	 * @param array<int, mixed> $tokens token_get_all() output.
	 */
	private static function is_error_code_use( array $tokens, int $k ): bool {
		$arrow = self::skip_ws( $tokens, $k + 1, 1 );
		if ( ! is_array( $tokens[ $arrow ] ) || T_OBJECT_OPERATOR !== $tokens[ $arrow ][0] ) {
			return false;
		}
		$method = $tokens[ self::skip_ws( $tokens, $arrow + 1, 1 ) ];
		return is_array( $method ) && 'get_error_code' === $method[1];
	}

	/**
	 * Token ranges of the top-level arguments of the call or parameter
	 * list whose "(" is at $open.
	 *
	 * @param array<int, mixed> $tokens token_get_all() output.
	 * @return array<int, array{0:int, 1:int}> First and last token index per argument.
	 */
	private static function call_arguments( array $tokens, int $open ): array {
		$args  = array();
		$depth = 0;
		$start = $open + 1;
		$n     = count( $tokens );
		for ( $k = $open; $k < $n; $k++ ) {
			$t = $tokens[ $k ];
			if ( '(' === $t || '[' === $t || '{' === $t || ( is_array( $t ) && in_array( $t[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
				$depth++;
			} elseif ( ')' === $t || ']' === $t || '}' === $t ) {
				if ( 0 === --$depth ) {
					if ( $k > $start ) {
						$args[] = array( $start, $k - 1 );
					}
					break;
				}
			} elseif ( ',' === $t && 1 === $depth ) {
				$args[] = array( $start, $k - 1 );
				$start  = $k + 1;
			}
		}
		return $args;
	}

	/**
	 * Index of the next non-whitespace, non-comment token from $i in $step direction.
	 *
	 * @param array<int, mixed> $tokens token_get_all() output.
	 */
	private static function skip_ws( array $tokens, int $i, int $step ): int {
		while ( isset( $tokens[ $i ] ) && is_array( $tokens[ $i ] ) && in_array( $tokens[ $i ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
			$i += $step;
		}
		return $i;
	}

	/**
	 * Whether token $k starts a gettext function call (not a method call).
	 *
	 * @param array<int, mixed> $tokens token_get_all() output.
	 */
	private static function is_i18n_call( array $tokens, int $k ): bool {
		$t = $tokens[ $k ];
		if ( ! is_array( $t ) || T_STRING !== $t[0] || ! in_array( $t[1], self::I18N_CALLS, true ) ) {
			return false;
		}
		$prev = $tokens[ self::skip_ws( $tokens, $k - 1, -1 ) ];
		if ( is_array( $prev ) && in_array( $prev[0], array( T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION ), true ) ) {
			return false;
		}
		return '(' === $tokens[ self::skip_ws( $tokens, $k + 1, 1 ) ];
	}

	public function test_audit_messages_are_stored_in_english(): void {
		$errors = self::translated_audit_messages( self::sources(), $checked );
		$this->assertGreaterThan( 50, $checked, 'record() calls not found; the checker is broken' );
		$this->assertSame( array(), $errors, "Store audit messages in English (R14QA-02); translate only for display:\n" . implode( "\n", $errors ) );
	}

	public function test_audit_message_checker_flags_translated_messages(): void {
		$src = <<<'PHP'
<?php
class Demo {
	public static function a() {
		AI_Site_Connector_Audit_Log::record( 'x', array( 'message' => __( 'Translated.', 'ai-site-connector' ) ) );
	}
	public static function b( $n ) {
		$message = sprintf( _n( '%d row', '%d rows', $n, 'ai-site-connector' ), $n );
		self::record( 'y', array( 'message' => $message ) );
	}
	public static function c( $n ) {
		$message = sprintf( 'Stored %d rows.', $n );
		AI_Site_Connector_Audit_Log::record( 'z', array( 'message' => $message ) );
		$obj->record( 'not-static', __( 'Ignored.', 'ai-site-connector' ) );
	}
}
PHP;
		$errors = self::translated_audit_messages( array( 'demo.php' => $src ), $checked );
		$this->assertSame( 3, $checked );
		$this->assertCount( 2, $errors, implode( "\n", $errors ) );
		$this->assertStringContainsString( 'demo.php:4 ', $errors[0] );
		$this->assertStringContainsString( 'demo.php:7 ', $errors[1] );
	}

	/**
	 * R15-02: translated text handed to a helper that stores it, such as
	 * Backup_Manager::rollback_failed() or backup_failed().
	 */
	public function test_audit_message_checker_follows_wrapper_parameters(): void {
		$src = <<<'PHP'
<?php
class Demo {
	public static function a( $v ) {
		return self::failed( $v, __( 'Shown.', 'ai-site-connector' ), 'Stored.' );
	}
	public static function b( $v ) {
		return self::failed( $v, 'Shown.', sprintf( __( 'Stored %s.', 'ai-site-connector' ), $v ) );
	}
	public static function c( $v ) {
		$log = __( 'Stored.', 'ai-site-connector' );
		return self::failed( $v, 'Shown.', sprintf( $log, $v ) );
	}
	public static function d( $v ) {
		return self::legacy( $v, __( 'Shown and stored.', 'ai-site-connector' ) );
	}
	private static function failed( $version, $message, $log_message ) {
		AI_Site_Connector_Audit_Log::record( 'x', array( 'message' => (string) $log_message ) );
		return new WP_Error( 'x', $message );
	}
	public static function e() {
		return self::refused( new WP_Error( 'code', __( 'Shown.', 'ai-site-connector' ) ) );
	}
	private static function refused( WP_Error $error ) {
		AI_Site_Connector_Audit_Log::record( 'z', array( 'message' => sprintf( 'Refused (%s).', $error->get_error_code() ) ) );
		return $error;
	}
	private static function legacy( $version, $message, $log_message = null ) {
		AI_Site_Connector_Audit_Log::record( 'y', array( 'message' => null === $log_message ? $message : $log_message ) );
	}
}
PHP;
		$errors = self::translated_audit_messages( array( 'demo.php' => $src ), $checked );
		$this->assertCount( 3, $errors, implode( "\n", $errors ) );
		$this->assertStringContainsString( 'demo.php:7 (failed() at line 7, argument 3)', $errors[0] );
		$this->assertStringContainsString( 'demo.php:10 (failed() at line 11, argument 3): $log holds __()', $errors[1] );
		$this->assertStringContainsString( 'demo.php:14 (legacy() at line 14, argument 2)', $errors[2] );
	}
}
