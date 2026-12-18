<?php
/**
 * R16SEC-01: the must-use site guard enforces expiry, IP allowlist and
 * route scopes (not only the site allowlist) wherever the connector does
 * not run, on single-site and multisite, and an unrestricted password
 * keeps working. Runs in separate processes so the connector's classes
 * are not loaded, as on a site where the connector is inactive.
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
class SiteGuardLimitsTest extends TestCase {

	const USER = 7;
	const UUID = 'uuid-guard-limits';
	const NOW  = 1800000000;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once __DIR__ . '/fixtures/wp-user-stub.php';
		require_once dirname( __DIR__, 2 ) . '/mu-plugin/site-guard.php';
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
	}

	protected function tearDown(): void {
		unset( $_SERVER['REMOTE_ADDR'] );
		WP_Mock::tearDown();
	}

	private static function refusal( $entry, bool $multisite = false, int $blog_id = 1, string $ip = '203.0.113.9' ): string {
		return \ai_site_connector_site_guard_refusal( $entry, $blog_id, $multisite, $ip, self::NOW );
	}

	public function test_unrestricted_password_keeps_working(): void {
		$this->assertSame( '', self::refusal( null ) );
		$this->assertSame( '', self::refusal( array() ) );
		$this->assertSame( '', self::refusal( array( 'created_by' => 1, 'scopes' => array(), 'ip_allowlist' => array(), 'blog_ids' => array(), 'expires_at' => null ) ) );
		$this->assertSame( '', self::refusal( array( 'created_by' => 1 ), true, 3 ) );
	}

	public function test_expired_password_is_refused(): void {
		$this->assertSame( 'rest_application_password_expired', self::refusal( array( 'expires_at' => self::NOW - 1 ) ) );
		$this->assertSame( 'rest_application_password_expired', self::refusal( array( 'expires_at' => self::NOW ) ) );
		$this->assertSame( '', self::refusal( array( 'expires_at' => self::NOW + DAY_IN_SECONDS ) ) );
	}

	public function test_scoped_password_is_refused_outside_the_connector(): void {
		$scopes = array( array( 'method' => 'GET', 'route' => '/ai-site-connector/v1/*' ) );
		$this->assertSame( 'rest_forbidden_scope', self::refusal( array( 'scopes' => $scopes ) ) );
		$this->assertSame( 'rest_forbidden_scope', self::refusal( array( 'scopes' => $scopes ), true, 1 ) );
	}

	public function test_ip_limited_password_only_works_from_its_allowlist(): void {
		$this->assertSame( '', self::refusal( array( 'ip_allowlist' => array( '203.0.113.0/24' ) ) ) );
		$this->assertSame( '', self::refusal( array( 'ip_allowlist' => array( '198.51.100.7', '203.0.113.9' ) ) ) );
		$this->assertSame( 'rest_forbidden_ip', self::refusal( array( 'ip_allowlist' => array( '198.51.100.0/24' ) ) ) );
		$this->assertSame( 'rest_forbidden_ip', self::refusal( array( 'ip_allowlist' => array( '203.0.113.0/24' ) ), false, 1, '' ) );
		$this->assertSame( 'rest_forbidden_ip', self::refusal( array( 'ip_allowlist' => 'junk' ) ) );
	}

	public function test_site_allowlist_applies_on_multisite_only(): void {
		$this->assertSame( 'rest_forbidden_site', self::refusal( array( 'blog_ids' => array( 1 ) ), true, 2 ) );
		$this->assertSame( '', self::refusal( array( 'blog_ids' => array( 1, 2 ) ), true, 2 ) );
		$this->assertSame( '', self::refusal( array( 'blog_ids' => array( 2 ) ), false, 1 ) );
	}

	/**
	 * The guard's self-contained CIDR matcher answers like the connector's.
	 *
	 * @dataProvider provide_ip_cases
	 */
	public function test_ip_matcher_matches_the_connector( string $ip, array $cidrs ): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-meta.php';
		$this->assertSame(
			\AI_Site_Connector_App_Password_Meta::ip_matches_cidr( $ip, $cidrs ),
			\ai_site_connector_site_guard_ip_matches( $ip, $cidrs )
		);
	}

	public function provide_ip_cases(): array {
		return array(
			'v4 in /24'            => array( '192.0.2.10', array( '192.0.2.0/24' ) ),
			'v4 out of /24'        => array( '192.0.3.10', array( '192.0.2.0/24' ) ),
			'v4 /23 partial byte'  => array( '192.0.3.10', array( '192.0.2.0/23' ) ),
			'v4 /0'                => array( '8.8.8.8', array( '0.0.0.0/0' ) ),
			'v4 bare equal'        => array( '192.0.2.1', array( '192.0.2.1' ) ),
			'v4 bare other'        => array( '192.0.2.2', array( '192.0.2.1' ) ),
			'v6 in /32'            => array( '2001:db8::1', array( '2001:db8::/32' ) ),
			'v6 out of /32'        => array( '2001:db9::1', array( '2001:db8::/32' ) ),
			'mapped ip, v4 cidr'   => array( '::ffff:192.0.2.5', array( '192.0.2.0/24' ) ),
			'v4 ip, mapped cidr'   => array( '192.0.2.5', array( '::ffff:192.0.2.0/120' ) ),
			'family mismatch'      => array( '192.0.2.5', array( '2001:db8::/32' ) ),
			'bad mask'             => array( '192.0.2.5', array( '192.0.2.0/40' ) ),
			'invalid ip'           => array( 'not-an-ip', array( '192.0.2.0/24' ) ),
			'empty list'           => array( '192.0.2.5', array() ),
		);
	}

	/**
	 * Run the real hook callback with the connector not loaded.
	 *
	 * @param mixed $entry     Stored extras for the password.
	 * @param bool  $multisite Network or single site.
	 * @return string[] Error codes the guard added.
	 */
	private function run_guard( $entry, bool $multisite = false ): array {
		$this->assertFalse( class_exists( 'AI_Site_Connector_App_Password_Meta', false ) );
		WP_Mock::userFunction( 'get_user_meta', array( 'return' => null === $entry ? '' : array( self::UUID => $entry ) ) );
		WP_Mock::userFunction( 'get_current_blog_id', array( 'return' => 2 ) );
		WP_Mock::userFunction( 'is_multisite', array( 'return' => $multisite ) );
		WP_Mock::userFunction( 'wp_unslash', array( 'return_arg' => 0 ) );
		$error = new class() extends \WP_Error {
			/** @var string[] */
			public $added = array();
			public function add( $code, $message = '', $data = null ) {
				$this->added[] = $code;
			}
		};
		$user     = new \WP_User();
		$user->ID = self::USER;
		\ai_site_connector_site_guard_check( $error, $user, array( 'uuid' => self::UUID ) );
		return $error->added;
	}

	/**
	 * Behind a declared trusted proxy the guard cannot tell the client IP
	 * from REMOTE_ADDR, so an IP-limited password is refused even when the
	 * proxy's own address is in the allowlist.
	 */
	public function test_forwarded_request_behind_trusted_proxy_fails_closed(): void {
		define( 'WP_TRUSTED_PROXIES', '203.0.113.9' );
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.20';
		try {
			$this->assertSame( array( 'rest_forbidden_ip' ), $this->run_guard( array( 'ip_allowlist' => array( '203.0.113.0/24' ) ) ) );
		} finally {
			unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );
		}
	}

	/**
	 * @dataProvider provide_hook_cases
	 */
	public function test_hook_enforces_limits_where_the_connector_is_not_loaded( $entry, bool $multisite, array $expected ): void {
		if ( is_array( $entry ) && isset( $entry['expires_at'] ) ) {
			$entry['expires_at'] += time();
		}
		$this->assertSame( $expected, $this->run_guard( $entry, $multisite ) );
	}

	public function provide_hook_cases(): array {
		return array(
			'expired'                 => array( array( 'expires_at' => -60 ), false, array( 'rest_application_password_expired' ) ),
			'scoped'                  => array( array( 'scopes' => array( array( 'method' => 'GET', 'route' => '/*' ) ) ), false, array( 'rest_forbidden_scope' ) ),
			'ip outside allowlist'    => array( array( 'ip_allowlist' => array( '198.51.100.0/24' ) ), false, array( 'rest_forbidden_ip' ) ),
			'other site of network'   => array( array( 'blog_ids' => array( 1 ) ), true, array( 'rest_forbidden_site' ) ),
			'scoped on network'       => array( array( 'scopes' => array( array( 'method' => '*', 'route' => '/*' ) ) ), true, array( 'rest_forbidden_scope' ) ),
			'no extras'               => array( null, false, array() ),
			'unrestricted extras'     => array( array( 'created_by' => 1 ), false, array() ),
			'unexpired, ip allowed'   => array( array( 'expires_at' => DAY_IN_SECONDS, 'ip_allowlist' => array( '203.0.113.0/24' ) ), false, array() ),
			'allowlisted site'        => array( array( 'blog_ids' => array( 2 ) ), true, array() ),
		);
	}
}
