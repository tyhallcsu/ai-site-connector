<?php
/**
 * R5UX-03: the Connection tab agent prompt names the AI user, not the
 * signed-in administrator.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AdminConnectionPromptTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_single_ai_user_is_used(): void {
		$this->assertSame(
			'ai-agent',
			\AI_Site_Connector_Admin_Connection::select_prompt_username(
				array( array( 'login' => 'ai-agent', 'has_password' => false ) )
			)
		);
	}

	public function test_the_only_ai_user_with_a_password_wins(): void {
		$this->assertSame(
			'ai-writer',
			\AI_Site_Connector_Admin_Connection::select_prompt_username(
				array(
					array( 'login' => 'ai-reader', 'has_password' => false ),
					array( 'login' => 'ai-writer', 'has_password' => true ),
				)
			)
		);
	}

	public function test_ambiguous_or_missing_ai_user_falls_back_to_placeholder(): void {
		$placeholder = \AI_Site_Connector_Admin_Connection::PROMPT_USERNAME_PLACEHOLDER;
		$this->assertSame( $placeholder, \AI_Site_Connector_Admin_Connection::select_prompt_username( array() ) );
		$this->assertSame(
			$placeholder,
			\AI_Site_Connector_Admin_Connection::select_prompt_username(
				array(
					array( 'login' => 'ai-one', 'has_password' => true ),
					array( 'login' => 'ai-two', 'has_password' => true ),
				)
			)
		);
	}

	public function test_prompt_username_reads_ai_users_not_the_current_user(): void {
		$src  = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-admin-connection.php' );
		$from = strpos( $src, 'function prompt_username(' );
		$to   = strpos( $src, 'function select_prompt_username(' );
		$this->assertNotFalse( $from );
		$this->assertNotFalse( $to );
		$body = substr( $src, $from, $to - $from );
		$this->assertStringContainsString( 'AI_Site_Connector_Onboarding::ai_user_ids()', $body );
		$this->assertStringNotContainsString( 'wp_get_current_user', $body );
	}

	public function test_username_line_uses_the_ai_login(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-admin-connection.php' );
		$this->assertSame( 1, preg_match( '/^Username: <\?php echo esc_html\( (\$[a-z_]+(?:->[a-z_]+)?) \); \?>$/m', $src, $m ) );
		$this->assertSame( '$ai_login', $m[1], 'the prompt must not name the signed-in admin login' );
	}

	/**
	 * R50UX-01: the prompt is pasted into chat, so it must not ask the
	 * operator to put the Application Password into it.
	 */
	public function test_prompt_never_asks_for_the_password_in_chat(): void {
		$src  = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-admin-connection.php' );
		$from = strpos( $src, 'id="asc-agent-prompt-heading"' );
		$to   = strpos( $src, '</pre>', (int) $from );
		$this->assertNotFalse( $from );
		$this->assertNotFalse( $to );
		$card = substr( $src, $from, $to - $from );
		$this->assertStringNotContainsString( 'APPLICATION_PASSWORD', $card );
		$this->assertStringNotContainsString( 'base64(', $card );
		$this->assertStringNotContainsString( 'replacing the password', $card );
		$this->assertStringContainsString( 'private configuration', $card );
		$this->assertStringContainsString( 'into the chat', $card );
	}
}
