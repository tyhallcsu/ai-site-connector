<?php
/**
 * R14UX-05: Get Started step 5, the access preview and the expiry
 * reminder email show times in the site timezone and date/time formats
 * with the timezone name (UX-22, R5UX-16/17), not raw UTC or ISO 8601.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

/** Minimal WP_User stand-in for the private credential_checks() type hint. */
class LocalTimesR14UX05TestUser {
	/** @var int */
	public $ID = 0;
	/** @var string */
	public $user_email = '';
}

if ( ! class_exists( 'WP_User' ) ) {
	class_alias( LocalTimesR14UX05TestUser::class, 'WP_User' );
}

class LocalTimesR14UX05Test extends TestCase {

	/** 2026-12-18 00:00 UTC = 2026-12-17 17:00 in Denver. */
	const EXPIRES = 1797552000;

	public static function setUpBeforeClass(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-onboarding.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-access-preview.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-meta.php';
	}

	protected function setUp(): void {
		WP_Mock::setUp();
		WP_Mock::userFunction(
			'get_option',
			array(
				'return' => function ( $name, $default = false ) {
					if ( 'date_format' === $name ) {
						return 'F j, Y';
					}
					return 'time_format' === $name ? 'g:i a' : $default;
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
		WP_Mock::userFunction( 'wp_timezone_string', array( 'return' => 'America/Denver' ) );
		WP_Mock::userFunction(
			'_n',
			array(
				'return' => function ( $single, $plural, $n ) {
					return 1 === (int) $n ? $single : $plural;
				},
			)
		);
		$GLOBALS['asc_ut_user_meta'] = array();
		\WP_Application_Passwords::$items = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['asc_ut_user_meta'] );
		\WP_Application_Passwords::$items = array();
		WP_Mock::tearDown();
	}

	public function test_onboarding_last_request_is_local_time(): void {
		$this->assertSame( 'December 17, 2026 5:00 pm', \AI_Site_Connector_Onboarding::local_time( '2026-12-18T00:00:00+00:00' ) );
		$this->assertSame( 'not a date', \AI_Site_Connector_Onboarding::local_time( 'not a date' ) );
		$this->assertSame( '', \AI_Site_Connector_Onboarding::local_time( array() ) );
	}

	public function test_onboarding_step_five_does_not_print_the_raw_iso_value(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-onboarding.php' );
		$this->assertStringNotContainsString( "\$progress['last_request']\n", $src, 'Step 5 must format last_request with local_time()' );
		$this->assertStringContainsString( "self::local_time( \$progress['last_request'] )", $src );
	}

	/**
	 * @return string[] Credential check details, keyed by label.
	 */
	private function credential_details( int $expires ): array {
		WP_Mock::userFunction( 'wp_is_application_passwords_available', array( 'return' => true ) );
		WP_Mock::userFunction( 'wp_is_application_passwords_available_for_user', array( 'return' => true ) );
		WP_Mock::userFunction( 'get_current_blog_id', array( 'return' => 1 ) );
		\WP_Application_Passwords::$items = array(
			array(
				'uuid'    => 'test-uuid',
				'name'    => 'Claude',
				'created' => self::EXPIRES - 30 * DAY_IN_SECONDS,
			),
		);
		$GLOBALS['asc_ut_user_meta'][7][ \AI_Site_Connector_App_Password_Meta::META_KEY ] = array( 'test-uuid' => array( 'expires_at' => $expires ) );

		$user     = new \WP_User();
		$user->ID = 7;
		$method   = new \ReflectionMethod( \AI_Site_Connector_Access_Preview::class, 'credential_checks' );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		$out = array();
		foreach ( $method->invoke( null, $user, 'test-uuid', array() ) as $check ) {
			$out[ $check['label'] ] = $check['detail'];
		}
		return $out;
	}

	public function test_access_preview_expiry_and_creation_use_site_time(): void {
		// 2100-01-01 00:00 UTC: far enough ahead to stay in the future.
		$details = $this->credential_details( 4102444800 );
		$this->assertSame( '"Claude", created November 17, 2026.', $details['Application Password'] );
		$this->assertSame( 'Valid until December 31, 2099 5:00 pm (America/Denver).', $details['Expiry'] );
	}

	public function test_access_preview_expired_password_uses_site_time(): void {
		$details = $this->credential_details( 1000000000 );
		$this->assertStringStartsWith( 'Expired on September 8, 2001 7:46 pm (America/Denver);', $details['Expiry'] );
		$this->assertStringNotContainsString( 'UTC', $details['Expiry'] );
	}

	/**
	 * @return string The reminder email body.
	 */
	private function reminder_body( int $days ): string {
		$user             = new \WP_User();
		$user->ID         = 7;
		$user->user_email = 'ai-user@example.test';
		$sent             = array();
		WP_Mock::userFunction( 'get_userdata', array( 'return' => $user ) );
		WP_Mock::userFunction( 'get_bloginfo', array( 'return' => 'Test Site' ) );
		WP_Mock::userFunction( 'wp_specialchars_decode', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction(
			'wp_mail',
			array(
				'return' => function ( $to, $subject, $body ) use ( &$sent ) {
					$sent[] = $body;
					return true;
				},
			)
		);
		$method = new \ReflectionMethod( \AI_Site_Connector_App_Password_Meta::class, 'send_reminder_email' );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		$expires = time() + $days * DAY_IN_SECONDS - 60;
		$this->assertTrue( $method->invoke( null, 7, 'test-uuid', $expires ) );
		$this->assertCount( 1, $sent );
		$this->assertStringContainsString( ' on ' . wp_date( 'F j, Y g:i a', $expires ) . ' (America/Denver).', $sent[0] );
		$this->assertStringNotContainsString( 'UTC', $sent[0] );
		// R60UX-01: rotating keeps the expiry and nothing extends it, so the
		// advice is a new password with a later expiry.
		$this->assertStringContainsString( 'generate a new Application Password with a later expiry', $sent[0] );
		$this->assertStringContainsString( 'switch the AI client to it, then revoke this one.', $sent[0] );
		$this->assertStringContainsString( 'Rotating this password does not help: it keeps the same expiry.', $sent[0] );
		$this->assertStringNotContainsString( 'extend', $sent[0] );
		return $sent[0];
	}

	public function test_reminder_email_uses_site_time_and_plural_days(): void {
		$this->assertStringContainsString( 'will expire in 3 days, on ', $this->reminder_body( 3 ) );
	}

	public function test_reminder_email_uses_singular_day(): void {
		$body = $this->reminder_body( 1 );
		$this->assertStringContainsString( 'will expire in 1 day, on ', $body );
		$this->assertStringNotContainsString( 'day(s)', $body );
	}
}
