<?php
/**
 * Issue #561: `wp ai-connector create-user` without --email gave every
 * login the same ai-agent@<host> default, so a second login (agent-two
 * after agent-one) was refused with email_exists and no way forward
 * named. The default now keeps ai-agent@<host> for the ai-agent login
 * and gives any other login the plus address ai-agent+<login>@<host>;
 * an email that is taken is still refused (never attached to the
 * existing account) and the refusal names --email.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

require_once __DIR__ . '/fixtures/wp-cli-doubles.php';

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class CliCreateUserDefaultEmail561Test extends TestCase {

	/** Emails create_user() asked email_exists() about, in order. */
	private static $checked = array();

	/** Emails that already belong to a user. */
	private static $taken = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		class_alias( Cli_Double::class, 'WP_CLI' );
		if ( ! defined( 'WP_CLI' ) ) {
			define( 'WP_CLI', true );
		}
		require_once dirname( __DIR__, 2 ) . '/includes/class-user-manager.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-wp-cli.php';
		self::$checked = array();
		self::$taken   = array();
		WP_Mock::userFunction( 'home_url' )->andReturn( 'https://example.com' );
		WP_Mock::userFunction( 'wp_parse_url' )->andReturnUsing(
			static function ( $url, $component = -1 ) {
				return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Test double for wp_parse_url().
			}
		);
		WP_Mock::userFunction( 'wp_parse_args' )->andReturnUsing(
			static function ( $args, $defaults ) {
				return array_merge( $defaults, (array) $args );
			}
		);
		WP_Mock::userFunction( 'sanitize_user' )->andReturnArg( 0 );
		WP_Mock::userFunction( 'sanitize_key' )->andReturnArg( 0 );
		WP_Mock::userFunction( 'sanitize_text_field' )->andReturnArg( 0 );
		WP_Mock::userFunction( 'sanitize_email' )->andReturnArg( 0 );
		WP_Mock::userFunction( 'is_email' )->andReturnUsing(
			static function ( $email ) {
				return false !== filter_var( $email, FILTER_VALIDATE_EMAIL );
			}
		);
		WP_Mock::userFunction( 'apply_filters' )->andReturnUsing(
			static function ( $hook, $value ) {
				return $value;
			}
		);
		WP_Mock::userFunction( 'wp_unslash' )->andReturnArg( 0 );
		WP_Mock::userFunction( 'username_exists' )->andReturn( false );
		// Every case stops at the email check: a free email is reported as
		// taken by a sentinel so the test sees the address without
		// creating anything.
		WP_Mock::userFunction( 'email_exists' )->andReturnUsing(
			static function ( $email ) {
				self::$checked[] = $email;
				return 7;
			}
		);
		WP_Mock::userFunction( 'wp_insert_user', array( 'times' => 0 ) );
		\AI_Site_Connector_Audit_Log::$recorded = array();
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	/**
	 * Run create-user and return the refusal message.
	 *
	 * @param array $assoc Associative args.
	 * @return string|null
	 */
	private function run_create_user( array $assoc ) {
		try {
			( new \AI_Site_Connector_CLI() )->create_user( array(), $assoc );
		} catch ( Cli_Exit $exit ) {
			return $exit->getMessage();
		}
		return null;
	}

	public function test_ai_agent_default_email_is_unchanged(): void {
		$this->run_create_user( array( 'username' => 'ai-agent' ) );
		$this->assertSame( array( 'ai-agent@example.com' ), self::$checked );
	}

	public function test_two_distinct_logins_get_distinct_default_emails(): void {
		$this->run_create_user( array( 'username' => 'agent-one' ) );
		$this->run_create_user( array( 'username' => 'agent-two' ) );
		$this->assertSame(
			array( 'ai-agent+agent-one@example.com', 'ai-agent+agent-two@example.com' ),
			self::$checked
		);
	}

	public function test_login_characters_outside_an_email_local_part_are_replaced(): void {
		$this->run_create_user( array( 'username' => 'Bot Two@Example' ) );
		$this->assertSame( array( 'ai-agent+bot-two-example@example.com' ), self::$checked );
	}

	public function test_explicit_email_overrides_the_default(): void {
		$this->run_create_user(
			array(
				'username' => 'agent-two',
				'email'    => 'ops-two@example.test',
			)
		);
		$this->assertSame( array( 'ops-two@example.test' ), self::$checked );
	}

	public function test_taken_email_is_refused_with_an_email_hint(): void {
		$message = $this->run_create_user(
			array(
				'username' => 'agent-three',
				'email'    => 'ai-agent@example.com',
			)
		);
		$this->assertSame(
			'A user with the email address ai-agent@example.com already exists. Choose a different address with --email=<address>.',
			$message
		);
		$this->assertSame( array(), Cli_Double::$success );
	}
}
