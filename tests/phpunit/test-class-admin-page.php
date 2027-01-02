<?php
/**
 * Unit tests for pure helpers on AI_Site_Connector_Admin_Page.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AdminPageTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-secret-box.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
	}

	/**
	 * UX-19 / SEC-11: the flash that carries a new connection pack across
	 * the admin-post redirect stores it encrypted, and the next page load
	 * still gets the pack back.
	 */
	public function test_flash_stores_the_connection_pack_encrypted(): void {
		WP_Mock::userFunction( 'wp_salt', array( 'return' => 'TEST_FAKE_SALT' ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => 7 ) );
		$stored = null;
		WP_Mock::userFunction(
			'set_transient',
			array(
				'times'  => 1,
				'return' => function ( $key, $value, $ttl ) use ( &$stored ) {
					$this->assertSame( 'ai_site_connector_flash_secret_7', $key );
					$this->assertSame( 60, $ttl );
					$stored = $value;
					return true;
				},
			)
		);
		$extra = array(
			'connection_pack' => array( 'application_password' => 'TEST_FAKE_KEY' ),
			'download_url'    => 'https://example.com/wp-json/x/TESTFAKETOKEN',
		);
		\AI_Site_Connector_Admin_Page::flash_public( 'Generated.', 'success', $extra );
		$this->assertIsArray( $stored );
		$this->assertArrayNotHasKey( 'extra', $stored );
		$this->assertStringNotContainsString( 'TEST_FAKE_KEY', serialize( $stored ) );
		$this->assertStringNotContainsString( 'TESTFAKETOKEN', serialize( $stored ) );

		WP_Mock::userFunction( 'get_transient', array( 'return' => $stored ) );
		WP_Mock::userFunction( 'delete_transient', array( 'times' => 1, 'return' => true ) );
		$flash = \AI_Site_Connector_Admin_Page::consume_secret_flash();
		$this->assertSame( 'Generated.', $flash['msg'] );
		$this->assertSame( $extra, $flash['extra'] );
	}

	public function test_flash_from_another_user_does_not_decrypt(): void {
		WP_Mock::userFunction( 'wp_salt', array( 'return' => 'TEST_FAKE_SALT' ) );
		$sealed = \AI_Site_Connector_Secret_Box::seal( array( 'connection_pack' => array( 'application_password' => 'TEST_FAKE_KEY' ) ), 'admin-flash|8' );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => 7 ) );
		WP_Mock::userFunction( 'get_transient', array( 'return' => array( 'msg' => 'm', 'type' => 'success', 'extra_sealed' => $sealed ) ) );
		WP_Mock::userFunction( 'delete_transient', array( 'return' => true ) );
		$flash = \AI_Site_Connector_Admin_Page::consume_flash_public();
		$this->assertSame( array( 'secrets_withheld' => true ), $flash['extra'] );
	}

	public function test_flash_without_extras_stores_no_extra_key(): void {
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => 7 ) );
		WP_Mock::userFunction(
			'set_transient',
			array(
				'times' => 1,
				'args'  => array( 'ai_site_connector_flash_7', array( 'msg' => 'Saved.', 'type' => 'success' ), 60 ),
			)
		);
		\AI_Site_Connector_Admin_Page::flash_public( 'Saved.' );
		$this->assertTrue( true );
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	/**
	 * UX-02: a datetime-local value is a wall-clock time in the site
	 * timezone. 17:00 in Denver (UTC-6 in June) is 23:00 UTC, not 17:00 UTC.
	 */
	public function test_expiry_is_read_in_the_site_timezone(): void {
		$tz  = new \DateTimeZone( 'America/Denver' );
		$now = gmmktime( 0, 0, 0, 1, 1, 2030 );
		$ts  = \AI_Site_Connector_Admin_Page::parse_expires_input( '2030-06-01T17:00', $tz, $now );
		$this->assertSame( gmmktime( 23, 0, 0, 6, 1, 2030 ), $ts );
	}

	public function test_expiry_accepts_seconds_and_fixed_offset_zones(): void {
		$tz  = new \DateTimeZone( '+05:30' );
		$now = gmmktime( 0, 0, 0, 1, 1, 2030 );
		$ts  = \AI_Site_Connector_Admin_Page::parse_expires_input( '2030-06-01T17:00:30', $tz, $now );
		$this->assertSame( gmmktime( 11, 30, 30, 6, 1, 2030 ), $ts );
	}

	public function test_expiry_defaults_to_wp_timezone(): void {
		WP_Mock::userFunction( 'wp_timezone' )->andReturn( new \DateTimeZone( 'America/Los_Angeles' ) );
		$ts = \AI_Site_Connector_Admin_Page::parse_expires_input( '2030-06-01T17:00', null, gmmktime( 0, 0, 0, 1, 1, 2030 ) );
		$this->assertSame( gmmktime( 0, 0, 0, 6, 2, 2030 ), $ts );
	}

	/**
	 * UX-22: an audit Since/Until date is a whole day in the site timezone.
	 * Denver is UTC-7 in December, so Dec 5 runs 07:00 UTC to 06:59:59 UTC
	 * the next day, not 00:00-23:59 UTC.
	 */
	public function test_audit_day_filters_use_the_site_timezone(): void {
		$tz = new \DateTimeZone( 'America/Denver' );
		$this->assertSame( '2026-12-05 07:00:00', \AI_Site_Connector_Admin_Page::audit_filter_bound( '2026-12-05', false, $tz ) );
		$this->assertSame( '2026-12-06 06:59:59', \AI_Site_Connector_Admin_Page::audit_filter_bound( '2026-12-05', true, $tz ) );
	}

	public function test_audit_day_filter_keeps_dst_days_whole(): void {
		// 2026-03-08 is 23 hours long in Denver.
		$tz = new \DateTimeZone( 'America/Denver' );
		$this->assertSame( '2026-03-08 07:00:00', \AI_Site_Connector_Admin_Page::audit_filter_bound( '2026-03-08', false, $tz ) );
		$this->assertSame( '2026-03-09 05:59:59', \AI_Site_Connector_Admin_Page::audit_filter_bound( '2026-03-08', true, $tz ) );
	}

	public function test_audit_filter_passes_explicit_datetimes_and_garbage_through(): void {
		$tz = new \DateTimeZone( 'America/Denver' );
		$this->assertSame( '2026-12-05 10:00:00', \AI_Site_Connector_Admin_Page::audit_filter_bound( '2026-12-05 10:00:00', false, $tz ) );
		$this->assertSame( '', \AI_Site_Connector_Admin_Page::audit_filter_bound( '', true, $tz ) );
		$this->assertSame( '2026-02-31', \AI_Site_Connector_Admin_Page::audit_filter_bound( '2026-02-31', true, $tz ) );
	}

	public function test_audit_rows_show_in_the_site_timezone_and_format(): void {
		WP_Mock::userFunction(
			'get_option',
			array(
				'return' => function ( $name ) {
					return 'date_format' === $name ? 'Y-m-d' : 'H:i';
				},
			)
		);
		WP_Mock::userFunction(
			'wp_date',
			array(
				'return' => function ( $format, $ts ) {
					return ( new \DateTimeImmutable( '@' . $ts ) )->setTimezone( new \DateTimeZone( 'America/Denver' ) )->format( $format );
				},
			)
		);
		$this->assertSame( '2026-12-04 17:30', \AI_Site_Connector_Admin_Page::format_local_mysql( '2026-12-05 00:30:00' ) );
		$this->assertSame( 'not a date', \AI_Site_Connector_Admin_Page::format_local_mysql( 'not a date' ) );
	}

	/**
	 * UX-26: tabs come in labelled groups, every tab key appears exactly
	 * once, and Get Started only while onboarding is open.
	 */
	public function test_nav_groups_cover_every_tab_once(): void {
		$keys = function ( array $groups ): array {
			$out = array();
			foreach ( $groups as $group ) {
				$this->assertNotSame( '', $group['label'] );
				$out = array_merge( $out, array_keys( $group['tabs'] ) );
			}
			return $out;
		};
		$with    = $keys( \AI_Site_Connector_Admin_Page::nav_groups( true ) );
		$without = $keys( \AI_Site_Connector_Admin_Page::nav_groups( false ) );
		$this->assertCount( 3, \AI_Site_Connector_Admin_Page::nav_groups( false ) );
		$this->assertSame( $with, array_unique( $with ) );
		$this->assertSame( 'onboarding', $with[0] );
		$this->assertNotContains( 'onboarding', $without );
		$expected = array( 'overview', 'wizard', 'credentials', 'connection', 'permissions', 'audit', 'api', 'diagnostics', 'export', 'docs' );
		$this->assertSame( $expected, $without );
	}

	/**
	 * UX-27: an unknown or hidden ?tab= renders Overview with Overview
	 * highlighted; Get Started only while onboarding is open.
	 */
	public function test_resolve_tab_normalises_against_the_nav(): void {
		$open   = \AI_Site_Connector_Admin_Page::nav_groups( true );
		$closed = \AI_Site_Connector_Admin_Page::nav_groups( false );
		$this->assertSame( 'audit', \AI_Site_Connector_Admin_Page::resolve_tab( 'audit', $closed ) );
		$this->assertSame( 'docs', \AI_Site_Connector_Admin_Page::resolve_tab( 'docs', $closed ) );
		$this->assertSame( 'overview', \AI_Site_Connector_Admin_Page::resolve_tab( 'no-such-tab', $closed ) );
		$this->assertSame( 'overview', \AI_Site_Connector_Admin_Page::resolve_tab( '', $closed ) );
		$this->assertSame( 'overview', \AI_Site_Connector_Admin_Page::resolve_tab( 'onboarding', $closed ) );
		$this->assertSame( 'onboarding', \AI_Site_Connector_Admin_Page::resolve_tab( 'onboarding', $open ) );
	}

	/**
	 * UX-20: warning and info keep their type, notices are dismissible,
	 * and one carrying a new password is not.
	 */
	public function test_flash_notice_classes(): void {
		$this->assertSame( 'notice notice-success is-dismissible', \AI_Site_Connector_Admin_Page::notice_classes( 'success' ) );
		$this->assertSame( 'notice notice-warning is-dismissible', \AI_Site_Connector_Admin_Page::notice_classes( 'warning' ) );
		$this->assertSame( 'notice notice-info is-dismissible', \AI_Site_Connector_Admin_Page::notice_classes( 'info' ) );
		$this->assertSame( 'notice notice-error is-dismissible', \AI_Site_Connector_Admin_Page::notice_classes( 'error' ) );
		$this->assertSame( 'notice notice-error is-dismissible', \AI_Site_Connector_Admin_Page::notice_classes( 'bogus' ) );
		$this->assertSame( 'notice notice-warning is-dismissible', \AI_Site_Connector_Admin_Page::notice_classes( 'warning', array( 'cache_report' => array( 'purged' => array() ) ) ) );
		$this->assertSame( 'notice notice-success', \AI_Site_Connector_Admin_Page::notice_classes( 'success', array( 'connection_pack' => array( 'username' => 'ai-agent' ) ) ) );
		$this->assertSame( 'notice notice-success', \AI_Site_Connector_Admin_Page::notice_classes( 'success', array( 'download_url' => 'https://example.com/x' ) ) );
		$this->assertSame( 'notice notice-success is-dismissible', \AI_Site_Connector_Admin_Page::notice_classes( 'success', array( 'download_url' => null ) ) );
	}

	public function test_expiry_blank_is_null(): void {
		$this->assertNull( \AI_Site_Connector_Admin_Page::parse_expires_input( '  ', new \DateTimeZone( 'UTC' ) ) );
	}

	public function test_expiry_in_the_past_is_refused_in_site_time(): void {
		$tz  = new \DateTimeZone( 'America/Denver' );
		$now = gmmktime( 20, 0, 0, 6, 1, 2030 ); // 14:00 in Denver.
		$this->assertInstanceOf( \WP_Error::class, \AI_Site_Connector_Admin_Page::parse_expires_input( '2030-06-01T13:59', $tz, $now ) );
		$this->assertIsInt( \AI_Site_Connector_Admin_Page::parse_expires_input( '2030-06-01T14:01', $tz, $now ) );
	}

	public function test_expiry_garbage_is_refused(): void {
		$this->assertInstanceOf( \WP_Error::class, \AI_Site_Connector_Admin_Page::parse_expires_input( 'not a date', new \DateTimeZone( 'UTC' ) ) );
	}

	/**
	 * R63QA-02: PHP would read these as another date instead of failing.
	 */
	public function test_expiry_that_php_would_shift_is_refused(): void {
		$tz  = new \DateTimeZone( 'America/Denver' );
		$now = gmmktime( 12, 0, 0, 1, 1, 2020 );
		foreach ( array( '2030-02-31', '2030-02-31T17:00', '2030-02-31T17:00:00Z', '2030-02-31 17:00 +02:00', '2029-02-29T17:00', '2030-00-10', '2030/02/31', '20300231', 'February 31', '2030' ) as $raw ) {
			$res = \AI_Site_Connector_Admin_Page::parse_expires_input( $raw, $tz, $now );
			$this->assertInstanceOf( \WP_Error::class, $res, $raw );
			$this->assertSame( 'Expiration date is not a valid date/time.', $res->get_error_message(), $raw );
		}
	}

	public function test_expiry_offsets_relative_values_and_dst_gap_still_work(): void {
		$tz  = new \DateTimeZone( 'America/Denver' );
		$now = gmmktime( 12, 0, 0, 1, 1, 2020 );
		$this->assertSame( gmmktime( 15, 0, 0, 6, 1, 2030 ), \AI_Site_Connector_Admin_Page::parse_expires_input( '2030-06-01T17:00+02:00', $tz, $now ) );
		$this->assertSame( gmmktime( 17, 0, 0, 2, 29, 2028 ), \AI_Site_Connector_Admin_Page::parse_expires_input( '2028-02-29T17:00Z', $tz, $now ) );
		// 02:30 does not exist on this day in Denver; it is read as 03:30 MDT.
		$this->assertSame( gmmktime( 9, 30, 0, 3, 10, 2030 ), \AI_Site_Connector_Admin_Page::parse_expires_input( '2030-03-10T02:30', $tz, $now ) );
		$week = \AI_Site_Connector_Admin_Page::parse_expires_input( '+1 week', $tz );
		$this->assertIsInt( $week );
		$this->assertEqualsWithDelta( time() + 7 * 86400, $week, 3700 );
	}

	/**
	 * UX-18: the Credentials table shows each password's restrictions.
	 */
	public function test_credential_restrictions_summarises_extras(): void {
		$now = 1900000000;
		$out = \AI_Site_Connector_Admin_Page::credential_restrictions(
			array(
				'scopes'       => array(
					array( 'method' => 'get', 'route' => '/wp/v2/posts' ),
					array( 'route' => '/ai-site-connector/v1/*' ),
				),
				'ip_allowlist' => array( '192.0.2.0/24' ),
				'expires_at'   => $now + 3 * 86400,
			),
			$now
		);
		$this->assertSame( array( 'GET /wp/v2/posts', '* /ai-site-connector/v1/*' ), $out['scopes'] );
		$this->assertSame( array( '192.0.2.0/24' ), $out['ips'] );
		$this->assertSame( $now + 3 * 86400, $out['expires_at'] );
		$this->assertSame( 'soon', $out['expiry_state'] );
	}

	public function test_credential_restrictions_expiry_states(): void {
		$now = 1900000000;
		$this->assertSame( 'none', \AI_Site_Connector_Admin_Page::credential_restrictions( array(), $now )['expiry_state'] );
		$this->assertSame( 'ok', \AI_Site_Connector_Admin_Page::credential_restrictions( array( 'expires_at' => $now + 30 * 86400 ), $now )['expiry_state'] );
		$this->assertSame( 'expired', \AI_Site_Connector_Admin_Page::credential_restrictions( array( 'expires_at' => $now - 1 ), $now )['expiry_state'] );
		$empty = \AI_Site_Connector_Admin_Page::credential_restrictions( array( 'scopes' => array(), 'ip_allowlist' => array() ), $now );
		$this->assertSame( array(), $empty['scopes'] );
		$this->assertSame( array(), $empty['ips'] );
	}

	/**
	 * UX-07 / UX-21: every key admin.js reads is localized and translatable.
	 */
	public function test_script_strings_cover_admin_js_keys(): void {
		$strings = \AI_Site_Connector_Admin_Page::script_strings();
		$js      = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/admin.js' );
		preg_match_all( "/\\bt\\('([a-zA-Z]+)'/", $js, $m );
		$this->assertNotEmpty( $m[1], 'admin.js has no t() lookups' );
		foreach ( array_unique( $m[1] ) as $key ) {
			$this->assertArrayHasKey( $key, $strings, "admin.js string {$key} is not localized" );
			$this->assertNotSame( '', $strings[ $key ] );
		}
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-admin-page.php' );
		$this->assertStringContainsString( "wp_localize_script( 'ai-site-connector-admin', 'aiSiteConnectorAdmin'", $src );
	}

	/**
	 * UX-24: the API Explorer gets its endpoint and nonce from the
	 * localized config instead of an inline script.
	 */
	public function test_script_config_carries_the_explorer_endpoint(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-api-explorer.php';
		WP_Mock::userFunction( 'admin_url', array( 'return' => 'https://example.com/wp-admin/admin-ajax.php' ) );
		WP_Mock::userFunction( 'wp_create_nonce', array( 'args' => array( \AI_Site_Connector_API_Explorer::NONCE ), 'return' => 'TEST_FAKE_NONCE' ) );
		$config = \AI_Site_Connector_Admin_Page::script_config();
		$this->assertSame( 'https://example.com/wp-admin/admin-ajax.php', $config['explorer']['ajaxUrl'] );
		$this->assertSame( \AI_Site_Connector_API_Explorer::AJAX_ACTION, $config['explorer']['action'] );
		$this->assertSame( 'TEST_FAKE_NONCE', $config['explorer']['nonce'] );
		$this->assertArrayHasKey( 'confirmWrite', $config['i18n'] );
	}

	/**
	 * UX-34: documentation links match the installed release tag, and the
	 * Docs tab carries an offline quick start for each client.
	 */
	public function test_docs_link_to_the_installed_release(): void {
		$this->assertSame( 'https://github.com/tyhallcsu/ai-site-connector/blob/v0.16.1/', \AI_Site_Connector_Admin_Page::docs_base( '0.16.1' ) );
		$this->assertSame( \AI_Site_Connector_Admin_Page::DOCS_BASE, \AI_Site_Connector_Admin_Page::docs_base( '0.17.0-beta.1' ) );
		$this->assertSame( \AI_Site_Connector_Admin_Page::DOCS_BASE, \AI_Site_Connector_Admin_Page::docs_base( 'dev' ) );
		$this->assertStringEndsWith( '/blob/v' . AI_SITE_CONNECTOR_VERSION . '/', \AI_Site_Connector_Admin_Page::docs_base() );
		$guides = \AI_Site_Connector_Admin_Page::quick_starts();
		$this->assertSame( array( 'claude_desktop', 'claude_code', 'cursor', 'other' ), array_keys( $guides ) );
		foreach ( $guides as $guide ) {
			$this->assertNotSame( '', $guide['label'] );
			$this->assertGreaterThanOrEqual( 3, count( $guide['steps'] ) );
		}
		foreach ( array( 'includes/class-admin-page.php', 'includes/admin/class-admin-docs.php' ) as $file ) {
			$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $file );
			$this->assertSame( 0, preg_match( '/(?:self|AI_Site_Connector_Admin_Page)::DOCS_BASE\s*\./', $src ), $file . ': build documentation links with docs_base()' );
		}
	}

	/**
	 * R50UX-02: every quick start ends with a signed-in check (wp_whoami or
	 * GET /me/capabilities), not the public health tool, which proves no
	 * sign-in and never stamps the Connection Test row.
	 */
	public function test_docs_quick_starts_verify_with_a_signed_in_call(): void {
		foreach ( \AI_Site_Connector_Admin_Page::quick_starts() as $key => $guide ) {
			$last = (string) end( $guide['steps'] );
			$this->assertStringContainsString( 'wp_whoami', $last, $key );
			$this->assertStringContainsString( 'GET /me/capabilities', $last, $key );
			$this->assertStringContainsString( 'anonymous calls', $last, $key );
			$this->assertStringNotContainsString( 'call the health tool', $last, $key );
		}
	}

	/**
	 * R5UX-15: the Docs tab links every operator guide, and each repo link
	 * points at a file that exists in docs/.
	 */
	public function test_docs_tab_links_operator_guides_that_exist(): void {
		$base  = 'https://github.com/tyhallcsu/ai-site-connector/blob/v1.2.3/';
		$links = \AI_Site_Connector_Admin_Page::docs_links( $base );
		foreach ( array( 'RECOVERY', 'HOSTING_LIMITS', 'ERROR_CODES', 'WEBHOOKS', 'COOKBOOK', 'SECURITY_MODEL', 'FEATURES' ) as $doc ) {
			$this->assertArrayHasKey( $base . 'docs/' . $doc . '.md', $links, "Docs tab does not link docs/{$doc}.md" );
		}
		$root = dirname( __DIR__, 2 );
		foreach ( $links as $href => $label ) {
			$this->assertNotSame( '', $label );
			if ( 0 !== strpos( $href, $base ) ) {
				continue;
			}
			$file = strtok( substr( $href, strlen( $base ) ), '#' );
			$this->assertFileExists( $root . '/' . $file, "Docs tab links a missing file: {$file}" );
		}
		$src = (string) file_get_contents( $root . '/includes/admin/class-admin-docs.php' );
		$this->assertStringContainsString( '$links = self::docs_links();', $src, 'render_docs() must render docs_links()' );
	}

	/**
	 * R5UX-14: the API Explorer response is announced, Try it is disabled
	 * while a request runs, and the request times out.
	 */
	public function test_api_explorer_announces_and_guards_try_it(): void {
		$root = dirname( __DIR__, 2 );
		$html = (string) file_get_contents( $root . '/includes/admin/class-admin-api.php' );
		// R18UX-04: the role=status region sits outside the hidden result wrapper.
		$this->assertMatchesRegularExpression( '/id="asc-try-it-status"[^>]*role="status"/', $html, 'response status needs role=status' );
		$this->assertMatchesRegularExpression( '/id="asc-try-it-result"[^>]*tabindex="-1"/', $html, 'result region must be focusable for the focus move' );
		$js = (string) file_get_contents( $root . '/assets/admin.js' );
		$this->assertStringContainsString( 'new AbortController()', $js );
		$this->assertStringContainsString( 'TRY_IT_TIMEOUT_MS = 30000', $js );
		$this->assertStringContainsString( 'Promise.race([request, timeout])', $js, 'the timeout must cover the response body, not only the headers' );
		$this->assertStringContainsString( 'b.disabled = running;', $js );
		$this->assertStringContainsString( 'setRunning(true);', $js );
		$this->assertStringContainsString( 'setRunning(false);', $js );
		$this->assertStringContainsString( 'if (tryItRunning || btn.disabled) return;', $js );
		$this->assertStringContainsString( 'aria-busy', $js );
		$this->assertStringContainsString( 'wrap.focus()', $js );
		$this->assertArrayHasKey( 'timedOut', \AI_Site_Connector_Admin_Page::script_strings() );
	}

	/**
	 * R17UX-05: the focused response container is a named region. ARIA 1.2
	 * prohibits aria-labelledby on a role-less (generic) div, so without
	 * role="region" screen readers announce nothing useful on the focus move.
	 */
	public function test_api_explorer_result_is_named_region(): void {
		$html = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-admin-api.php' );
		$this->assertSame( 1, preg_match( '/<div id="asc-try-it-result"[^>]*>/', $html, $m ), 'result container not found' );
		$this->assertStringContainsString( 'role="region"', $m[0], 'a named, focused container needs role=region' );
		$this->assertStringContainsString( 'aria-labelledby="asc-try-it-heading"', $m[0] );
		$this->assertStringContainsString( 'id="asc-try-it-heading"', $html );
	}

	/**
	 * UX-07: stored slugs map to labels; unknown slugs stay out.
	 */
	public function test_status_and_webhook_labels_cover_stored_slugs(): void {
		$this->assertSame( array( 'success', 'failure', 'denied', 'info' ), array_keys( \AI_Site_Connector_Admin_Page::audit_status_labels() ) );
		$this->assertSame( array( 'auto', 'generic', 'slack', 'discord', 'datadog' ), array_keys( \AI_Site_Connector_Admin_Page::webhook_format_labels() ) );
	}

	/**
	 * UX-06: the header names the languages folder and the POT ships.
	 */
	public function test_domain_path_and_pot_exist(): void {
		$root   = dirname( __DIR__, 2 );
		$header = (string) file_get_contents( $root . '/ai-site-connector.php', false, null, 0, 2048 );
		$this->assertMatchesRegularExpression( '/^\s*\*\s*Domain Path:\s*\/languages\s*$/m', $header );
		$pot = $root . '/languages/ai-site-connector.pot';
		$this->assertFileExists( $pot );
		$this->assertStringContainsString( '"X-Domain: ai-site-connector\n"', (string) file_get_contents( $pot ) );
	}

	/**
	 * R5UX-21: the Installed Plugins row links to this page for users who
	 * can open it, ahead of the core links, with an escaped URL.
	 */
	public function test_plugin_action_links_open_the_admin_page(): void {
		WP_Mock::userFunction( 'current_user_can' )->with( 'manage_options' )->andReturn( true );
		WP_Mock::userFunction( 'admin_url' )->andReturnUsing( static function ( $path = '' ) {
			return 'https://example.test/wp-admin/' . $path;
		} );
		WP_Mock::userFunction( 'add_query_arg' )->andReturnUsing( static function ( $args, $url ) {
			return $url . '?' . http_build_query( $args );
		} );
		WP_Mock::userFunction( 'esc_url' )->andReturnUsing( static function ( $url ) {
			return htmlspecialchars( $url, ENT_QUOTES );
		} );
		WP_Mock::userFunction( 'esc_html__' )->andReturnArg( 0 );

		$links = \AI_Site_Connector_Admin_Page::plugin_action_links( array( 'deactivate' => '<a href="#">Deactivate</a>' ) );
		$this->assertSame( array( 'settings', 'deactivate' ), array_keys( $links ) );
		$this->assertSame(
			'<a href="https://example.test/wp-admin/tools.php?page=ai-site-connector&amp;tab=overview">Settings</a>',
			$links['settings']
		);
	}

	/** @return array<string, array{0: string}> */
	public function provide_search_terms(): array {
		return array(
			'ampersand' => array( 'Q&A' ),
			'hash'      => array( 'issue #12' ),
			'plus'      => array( 'admin+ai-agent@example.com' ),
			'percent'   => array( '100%25 a=b' ),
		);
	}

	/**
	 * R62UX-01: a search term arrives unchanged, and the link stays on the
	 * plugin page. add_query_arg() joins values as they are, like core.
	 *
	 * @dataProvider provide_search_terms
	 */
	public function test_tab_url_keeps_special_characters_in_values( string $term ): void {
		WP_Mock::userFunction( 'admin_url' )->andReturnUsing( static function ( $path = '' ) {
			return 'https://example.test/wp-admin/' . $path;
		} );
		WP_Mock::userFunction( 'add_query_arg' )->andReturnUsing( static function ( $args, $url ) {
			$pairs = array();
			foreach ( $args as $key => $value ) {
				$pairs[] = $key . '=' . $value;
			}
			return $url . '?' . implode( '&', $pairs );
		} );

		$url = \AI_Site_Connector_Admin_Page::tab_url( 'audit', array( 'filter_search' => $term, 'paged' => 2 ) );
		$this->assertNull( parse_url( $url, PHP_URL_FRAGMENT ) );
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertSame(
			array(
				'filter_search' => $term,
				'paged'         => '2',
				'page'          => 'ai-site-connector',
				'tab'           => 'audit',
			),
			$query
		);
	}

	/**
	 * R5UX-21: no link for users who cannot open the page.
	 */
	public function test_plugin_action_links_skip_users_without_manage_options(): void {
		WP_Mock::userFunction( 'current_user_can' )->with( 'manage_options' )->andReturn( false );
		$links = array( 'deactivate' => '<a href="#">Deactivate</a>' );
		$this->assertSame( $links, \AI_Site_Connector_Admin_Page::plugin_action_links( $links ) );
	}

	/**
	 * R5UX-21: the filter is registered by the admin page, which both the
	 * GitHub and the WordPress.org builds ship (the WP.org build drops
	 * class-updater.php).
	 */
	public function test_plugin_action_link_is_registered_in_both_builds(): void {
		$root = dirname( __DIR__, 2 );
		$src  = (string) file_get_contents( $root . '/includes/class-admin-page.php' );
		$this->assertMatchesRegularExpression(
			"/add_filter\\(\\s*'plugin_action_links_'\\s*\\.\\s*AI_SITE_CONNECTOR_BASENAME,\\s*array\\(\\s*__CLASS__,\\s*'plugin_action_links'\\s*\\)/",
			$src
		);
		$build = (string) file_get_contents( $root . '/bin/build-release-zip.sh' );
		$this->assertStringContainsString( "--exclude='/includes/class-updater.php'", $build, 'the WP.org exclude list moved; re-check this test' );
		$this->assertStringNotContainsString( 'class-admin-page.php', $build, 'the WP.org build must keep the admin page' );
	}

	/**
	 * R5UX-13: the Overview cards are h2 under the page h1, like every other
	 * tab, so heading navigation does not skip a level.
	 */
	public function test_overview_headings_do_not_skip_a_level(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-admin-overview.php' );
		$this->assertSame( 0, preg_match( '/<h[3-6]\b/', $src ), 'Overview cards must use h2' );
		foreach ( array( 'Site', 'Connectivity checks', 'Recommended next steps', 'Updates' ) as $title ) {
			$this->assertStringContainsString( "<h2><?php esc_html_e( '" . $title . "', 'ai-site-connector' ); ?></h2>", $src );
		}
	}
}
