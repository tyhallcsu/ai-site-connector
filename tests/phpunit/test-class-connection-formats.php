<?php
/**
 * Unit tests for AI_Site_Connector_Connection_Formats and the format picker
 * assets (UX-08, UX-09, UX-10, UX-21, UX-31).
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class ConnectionFormatsTest extends TestCase {

	const MCP_URL = 'https://example.com/wp-json/ai-site-connector/v1/mcp';
	const USER    = 'asc-test';
	const PASS    = 'TEST FAKE PASS WORD';

	protected function setUp(): void {
		WP_Mock::setUp();
		WP_Mock::userFunction( 'trailingslashit' )->andReturnUsing(
			function ( $s ) {
				return rtrim( (string) $s, '/\\' ) . '/';
			}
		);
		require_once dirname( __DIR__, 2 ) . '/includes/class-connection-formats.php';
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	/**
	 * @return array<string, array>
	 */
	private function formats(): array {
		$pack = array(
			'username'               => self::USER,
			'application_password'   => self::PASS,
			'site_url'               => 'https://example.com',
			'rest_api_base'          => 'https://example.com/wp-json/',
			'mcp_endpoint'           => self::MCP_URL,
			'plugin_health_endpoint' => 'https://example.com/wp-json/ai-site-connector/v1/health',
			'site_host'              => 'example.com',
		);
		$out = array();
		foreach ( \AI_Site_Connector_Connection_Formats::all( $pack ) as $format ) {
			$out[ $format['id'] ] = $format;
		}
		return $out;
	}

	private function expected_header(): string {
		return 'Basic ' . base64_encode( self::USER . ':' . self::PASS );
	}

	public function test_format_ids_are_unique_and_complete(): void {
		$all = \AI_Site_Connector_Connection_Formats::all( array( 'site_host' => 'example.com' ) );
		$ids = array_column( $all, 'id' );
		$this->assertSame( array_unique( $ids ), $ids );
		foreach ( $all as $format ) {
			foreach ( array( 'id', 'label', 'language', 'hint', 'code' ) as $key ) {
				$this->assertArrayHasKey( $key, $format );
				$this->assertIsString( $format[ $key ] );
			}
			$this->assertMatchesRegularExpression( '/^[a-z0-9_]+$/', $format['id'] );
		}
	}

	/**
	 * UX-10: Claude Code connects to the HTTP endpoint natively.
	 */
	public function test_claude_code_cli_command(): void {
		$formats = $this->formats();
		$this->assertArrayHasKey( 'claude_code_cli', $formats );
		$code = $formats['claude_code_cli']['code'];
		$this->assertSame(
			'claude mcp add --transport http --scope user "example.com" "' . self::MCP_URL . '" --header "Authorization: ' . $this->expected_header() . '"',
			$code
		);
		$this->assertStringNotContainsString( 'npx', $code );
		$this->assertStringNotContainsString( 'mcp-remote', $code );
	}

	/**
	 * UX-31: no space inside any mcp-remote argument; the header comes from env.
	 */
	public function test_mcp_json_keeps_the_auth_header_out_of_args(): void {
		$formats = $this->formats();
		foreach ( array( 'claude_desktop_mcp', 'cursor_mcp' ) as $id ) {
			$config = json_decode( $formats[ $id ]['code'], true );
			$server = $config['mcpServers']['example.com'];
			$this->assertSame( 'npx', $server['command'], $id );
			$this->assertSame( array( '-y', 'mcp-remote', self::MCP_URL, '--header', 'Authorization:${AUTH_HEADER}' ), $server['args'], $id );
			foreach ( $server['args'] as $arg ) {
				$this->assertStringNotContainsString( ' ', $arg, "{$id} arg would be split on Windows" );
			}
			$this->assertSame( array( 'AUTH_HEADER' => $this->expected_header() ), $server['env'], $id );
			$this->assertStringContainsString( '"cmd"', $formats[ $id ]['hint'], "{$id} hint lacks the Windows cmd /c note" );
		}
	}

	/**
	 * UX-09: admin.css must not enumerate format ids, so any format all()
	 * returns gets a working tab and panel. The old radio-hack selectors
	 * listed the ids one by one, and a new id rendered an empty tab.
	 */
	public function test_css_does_not_hard_code_format_ids(): void {
		$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/admin.css' );
		foreach ( array_keys( $this->formats() ) as $id ) {
			$this->assertDoesNotMatchRegularExpression( '/asc-fmt-[a-z]+-' . preg_quote( $id, '/' ) . '\b/', $css, "admin.css names format {$id}" );
		}
		$this->assertStringNotContainsString( '.asc-fmt-radio', $css, 'radio-hack selectors are back' );
		$this->assertStringContainsString( '.asc-fmt-panel[hidden]', $css );
		$this->assertStringContainsString( '.asc-fmt-tab[aria-selected="true"]', $css );
		$this->assertStringContainsString( '.asc-fmt-tab:focus-visible', $css, 'tabs need a visible focus ring (UX-08)' );
	}

	/**
	 * UX-08 / UX-21: admin.js drives the tablist and reports copy failures.
	 */
	public function test_admin_js_handles_tabs_and_copy_failure(): void {
		$js = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/admin.js' );
		foreach ( array( "'ArrowRight'", "'ArrowLeft'", "'Home'", "'End'", 'aria-selected', '[data-asc-tabs]' ) as $needle ) {
			$this->assertStringContainsString( $needle, $js, "admin.js lacks {$needle}" );
		}
		$this->assertStringContainsString( '.catch(', $js, 'clipboard promise has no failure path' );
		$this->assertStringContainsString( "t('copyFailed'", $js );
		$this->assertStringContainsString( 'aiSiteConnectorAdmin', $js, 'strings are not localized' );
	}

	/**
	 * UX-30: a login with ' or " (possible outside the wizard) still gives
	 * snippets whose literals decode back to the exact credential.
	 */
	public function test_snippets_quote_awkward_usernames(): void {
		$user = "o'brien\"x";
		$pass = 'TEST FAKE PASS WORD';
		$pack = array(
			'username'             => $user,
			'application_password' => $pass,
			'rest_api_base'        => 'https://example.com/wp-json/',
			'site_url'             => 'https://example.com',
			'mcp_endpoint'         => self::MCP_URL,
			'site_host'            => 'example.com',
		);
		$formats = array();
		foreach ( \AI_Site_Connector_Connection_Formats::all( $pack ) as $format ) {
			$formats[ $format['id'] ] = $format['code'];
		}
		$cred = $user . ':' . $pass;

		$shell = \AI_Site_Connector_Connection_Formats::shell_quote( $cred );
		$this->assertStringContainsString( 'curl -s -u ' . $shell . ' ', $formats['curl'] );
		// POSIX: close the quote, add a double-quoted ', reopen.
		$this->assertSame( "'o'\"'\"'brien\"x:TEST FAKE PASS WORD'", $shell );

		$py_user = \AI_Site_Connector_Connection_Formats::code_string( $user );
		$this->assertSame( $user, json_decode( $py_user ) );
		$this->assertStringContainsString( 'auth=(' . $py_user . ', "' . $pass . '")', $formats['python'] );

		$js_cred = \AI_Site_Connector_Connection_Formats::code_string( $cred );
		$this->assertSame( $cred, json_decode( $js_cred ) );
		$this->assertStringContainsString( 'Buffer.from(' . $js_cred . ')', $formats['node'] );

		// Line separators would end a JavaScript string literal in older engines.
		$this->assertStringNotContainsString( "\u{2028}", \AI_Site_Connector_Connection_Formats::code_string( "a\u{2028}b" ) );
	}
}
