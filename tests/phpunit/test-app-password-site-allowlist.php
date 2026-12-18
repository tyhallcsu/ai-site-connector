<?php
/**
 * R5SEC-05: per-credential site allowlist for network-wide Application
 * Passwords. An empty list keeps every site; a non-empty list refuses the
 * password on any other blog with 403 rest_forbidden_site.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AppPasswordSiteAllowlistTest extends TestCase {

	const USER = 7;
	const UUID = 'uuid-site-allowlist';

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-meta.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-permissions.php';
		$GLOBALS['asc_ut_user_meta'] = array();
		\AI_Site_Connector_Audit_Log::$recorded = array();
		$this->set_state( 'wrap_needed', null );
		$this->set_state( 'site_guard_active', null );
	}

	/**
	 * Set a private static per-request cache of the meta class.
	 *
	 * @param string    $name  Property.
	 * @param bool|null $value Value.
	 */
	private function set_state( string $name, $value ): void {
		$prop = new \ReflectionProperty( \AI_Site_Connector_App_Password_Meta::class, $name );
		if ( PHP_VERSION_ID < 80100 ) {
			$prop->setAccessible( true );
		}
		$prop->setValue( null, $value );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['asc_ut_user_meta'], $GLOBALS['asc_ut_user_meta_writes'] );
		WP_Mock::tearDown();
	}

	private function on_blog( int $blog_id ): void {
		WP_Mock::userFunction( 'get_current_blog_id', array( 'return' => $blog_id ) );
	}

	public function test_no_allowlist_allows_every_site(): void {
		\AI_Site_Connector_App_Password_Meta::set_extras( self::USER, self::UUID, array( 'created_by' => 1 ) );
		$this->assertSame( array(), \AI_Site_Connector_App_Password_Meta::get_site_allowlist( self::USER, self::UUID ) );
		$this->assertTrue( \AI_Site_Connector_App_Password_Meta::site_allowed( self::USER, self::UUID, 5 ) );

		$this->on_blog( 5 );
		$this->assertTrue( \AI_Site_Connector_Permissions::check_app_password_extras( self::USER, self::UUID, '/wp/v2/posts', 'GET' ) );
	}

	public function test_allowlisted_site_passes(): void {
		\AI_Site_Connector_App_Password_Meta::set_extras( self::USER, self::UUID, array( 'blog_ids' => array( '3', 1, 3 ) ) );
		$this->assertSame( array( 1, 3 ), \AI_Site_Connector_App_Password_Meta::get_site_allowlist( self::USER, self::UUID ) );

		$this->on_blog( 3 );
		$this->assertTrue( \AI_Site_Connector_Permissions::check_app_password_extras( self::USER, self::UUID, '/wp/v2/posts', 'GET' ) );
	}

	public function test_other_site_is_refused_and_audited(): void {
		\AI_Site_Connector_App_Password_Meta::set_extras( self::USER, self::UUID, array( 'blog_ids' => array( 1 ) ) );

		$this->on_blog( 2 );
		$result = \AI_Site_Connector_Permissions::check_app_password_extras( self::USER, self::UUID, '/wp/v2/posts', 'GET' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'rest_forbidden_site', $result->get_error_code() );
		$this->assertSame( 403, $result->get_error_data()['status'] );
		$this->assertSame( 'site_off', $result->get_error_data()['reason'] );

		$actions = array_column( \AI_Site_Connector_Audit_Log::$recorded, 0 );
		$this->assertContains( 'site_allowlist_denied', $actions );
	}

	public function test_allowlist_survives_rotation_copy(): void {
		\AI_Site_Connector_App_Password_Meta::set_extras( self::USER, self::UUID, array( 'blog_ids' => array( 4 ) ) );
		\AI_Site_Connector_App_Password_Meta::copy_extras( self::USER, self::UUID, 'uuid-rotated' );
		$this->assertSame( array( 4 ), \AI_Site_Connector_App_Password_Meta::get_site_allowlist( self::USER, 'uuid-rotated' ) );
	}

	public function test_all_invalid_stored_list_fails_closed(): void {
		\AI_Site_Connector_App_Password_Meta::set_extras( self::USER, self::UUID, array( 'blog_ids' => array( 'abc', -2 ) ) );
		$this->assertSame( array( 0 ), \AI_Site_Connector_App_Password_Meta::get_site_allowlist( self::USER, self::UUID ) );
		$this->assertFalse( \AI_Site_Connector_App_Password_Meta::site_allowed( self::USER, self::UUID, 1 ) );
	}

	public function test_validate_blog_ids_on_multisite(): void {
		WP_Mock::userFunction( 'is_multisite', array( 'return' => true ) );
		WP_Mock::userFunction(
			'get_site',
			array(
				'return' => static function ( $id ) {
					return in_array( (int) $id, array( 1, 3 ), true ) ? (object) array( 'blog_id' => (string) $id ) : null;
				},
			)
		);
		$result = \AI_Site_Connector_App_Password_Meta::validate_blog_ids( "3, 1\n9 x 3" );
		$this->assertSame( array( 1, 3 ), $result['valid'] );
		$this->assertSame( array( '9', 'x' ), $result['invalid'] );
	}

	public function test_validate_blog_ids_on_single_site_accepts_only_the_site(): void {
		WP_Mock::userFunction( 'is_multisite', array( 'return' => false ) );
		$this->on_blog( 1 );
		$result = \AI_Site_Connector_App_Password_Meta::validate_blog_ids( '1,2' );
		$this->assertSame( array( 1 ), $result['valid'] );
		$this->assertSame( array( '2' ), $result['invalid'] );
	}
	/**
	 * D1: on multisite the stored hash of a site-limited password is wrapped
	 * so core alone (a site where the connector is not active) cannot verify
	 * it; other passwords are stored as given.
	 */
	public function test_site_limited_hash_is_wrapped_on_save(): void {
		\AI_Site_Connector_App_Password_Meta::set_extras( self::USER, self::UUID, array( 'blog_ids' => array( 1 ) ) );
		WP_Mock::userFunction( 'is_multisite', array( 'return' => true ) );
		// Blog 2 is outside the allowlist and does not run the connector.
		WP_Mock::userFunction( 'get_site_option', array( 'return' => array() ) );
		WP_Mock::userFunction( 'get_sites', array( 'return' => array( 2 ) ) );
		WP_Mock::userFunction( 'get_blog_option', array( 'return' => array() ) );
		WP_Mock::userFunction( 'current_filter', array( 'return' => 'update_user_metadata' ) );
		WP_Mock::userFunction( 'wp_slash', array( 'return_arg' => 0 ) );
		$stored = null;
		WP_Mock::userFunction(
			'update_metadata',
			array(
				'return' => static function ( $type, $id, $key, $value ) use ( &$stored ) {
					$stored = $value;
					return true;
				},
			)
		);
		$records = array(
			array( 'uuid' => self::UUID, 'password' => '$generic$abc' ),
			array( 'uuid' => 'uuid-open', 'password' => '$generic$def' ),
		);
		$result = \AI_Site_Connector_App_Password_Meta::filter_save_core_passwords( null, self::USER, '_application_passwords', $records, '' );
		$this->assertTrue( $result );
		$this->assertSame( '$asc-site$$generic$abc', $stored[0]['password'] );
		$this->assertSame( '$generic$def', $stored[1]['password'] );

		// Other meta keys and short-circuited writes are left alone.
		$this->assertNull( \AI_Site_Connector_App_Password_Meta::filter_save_core_passwords( null, self::USER, 'other', $records, '' ) );
		$this->assertFalse( \AI_Site_Connector_App_Password_Meta::filter_save_core_passwords( false, self::USER, '_application_passwords', $records, '' ) );
	}

	/**
	 * D2, D3: the hash stays verifiable by core (so allowlisted sites without
	 * the connector still accept it) only when no site, including one created
	 * later, can run without an allowlist check: the connector is
	 * network-active or the site guard must-use plugin is installed.
	 * Otherwise it is wrapped, even when every current site outside the
	 * allowlist runs the connector (a site created later may not).
	 *
	 * @dataProvider provide_wrap_networks
	 */
	public function test_site_limited_hash_wrapping_follows_network_and_guard( array $sitewide, bool $guard, bool $wrapped ): void {
		\AI_Site_Connector_App_Password_Meta::set_extras( self::USER, self::UUID, array( 'blog_ids' => array( 1, 2 ) ) );
		$this->set_state( 'wrap_needed', null );
		$this->set_state( 'site_guard_active', $guard );
		WP_Mock::userFunction( 'is_multisite', array( 'return' => true ) );
		WP_Mock::userFunction( 'get_site_option', array( 'return' => $sitewide ) );
		WP_Mock::userFunction( 'current_filter', array( 'return' => 'update_user_metadata' ) );
		WP_Mock::userFunction( 'wp_slash', array( 'return_arg' => 0 ) );
		$stored = null;
		WP_Mock::userFunction(
			'update_metadata',
			array(
				'return' => static function ( $type, $id, $key, $value ) use ( &$stored ) {
					$stored = $value;
					return true;
				},
			)
		);
		$records = array( array( 'uuid' => self::UUID, 'password' => '$generic$abc' ) );
		\AI_Site_Connector_App_Password_Meta::filter_save_core_passwords( null, self::USER, '_application_passwords', $records, '' );
		$this->assertSame( $wrapped ? '$asc-site$$generic$abc' : '$generic$abc', $stored[0]['password'] );
	}

	public function provide_wrap_networks(): array {
		$base = 'ai-site-connector/ai-site-connector.php';
		return array(
			'site guard installed'            => array( array(), true, false ),
			'connector network-active'        => array( array( $base => 1 ), false, false ),
			'per-site, no guard (fail closed)' => array( array(), false, true ),
		);
	}

	/**
	 * R16SEC-01: an expiring, scoped or IP-limited password is wrapped like a
	 * site-limited one wherever core alone could accept it without the
	 * guard: on a single site once the connector is no longer active, and on
	 * a network unless the connector is network-active. An unrestricted
	 * password is never wrapped.
	 *
	 * @dataProvider provide_restricted_wrapping
	 */
	public function test_restricted_hash_wrapping_on_single_site_and_network( array $extras, bool $multisite, array $active, bool $guard, bool $wrapped ): void {
		WP_Mock::userFunction( 'is_multisite', array( 'return' => $multisite ) );
		WP_Mock::userFunction(
			'get_site_option',
			array(
				'return' => static function ( $key ) use ( $active ) {
					// No must-use directory here: the guard state stays 'not installed'.
					return 'active_sitewide_plugins' === $key ? $active : \AI_Site_Connector_App_Password_Meta::site_guard_state( false );
				},
			)
		);
		WP_Mock::userFunction( 'get_option', array( 'return' => $active ) );
		\AI_Site_Connector_App_Password_Meta::set_extras( self::USER, self::UUID, $extras );
		$this->set_state( 'wrap_needed', null );
		$this->set_state( 'site_guard_active', $guard );
		WP_Mock::userFunction( 'current_filter', array( 'return' => 'update_user_metadata' ) );
		WP_Mock::userFunction( 'wp_slash', array( 'return_arg' => 0 ) );
		$stored = null;
		WP_Mock::userFunction(
			'update_metadata',
			array(
				'return' => static function ( $type, $id, $key, $value ) use ( &$stored ) {
					$stored = $value;
					return true;
				},
			)
		);
		$records = array( array( 'uuid' => self::UUID, 'password' => '$generic$abc' ) );
		\AI_Site_Connector_App_Password_Meta::filter_save_core_passwords( null, self::USER, '_application_passwords', $records, '' );
		$this->assertSame( $wrapped ? '$asc-site$$generic$abc' : '$generic$abc', $stored[0]['password'] );
	}

	public function provide_restricted_wrapping(): array {
		$base    = 'ai-site-connector/ai-site-connector.php';
		$expiry  = array( 'expires_at' => 1800000000 );
		$scoped  = array( 'scopes' => array( array( 'method' => 'GET', 'route' => '/ai-site-connector/v1/*' ) ) );
		$ip      = array( 'ip_allowlist' => array( '192.0.2.0/24' ) );
		$open    = array( 'created_by' => 1 );
		return array(
			'single, expiring, connector deactivated, no guard' => array( $expiry, false, array(), false, true ),
			'single, scoped, connector deactivated, no guard'   => array( $scoped, false, array(), false, true ),
			'single, ip-limited, connector deactivated, no guard' => array( $ip, false, array(), false, true ),
			'single, expiring, connector active'                => array( $expiry, false, array( $base ), false, false ),
			'single, expiring, guard installed'                 => array( $expiry, false, array(), true, false ),
			'single, unrestricted, no guard'                    => array( $open, false, array(), false, false ),
			'single, blog_ids ignored off multisite'            => array( array( 'blog_ids' => array( 1 ) ), false, array(), false, false ),
			'network, expiring, per-site, no guard'             => array( $expiry, true, array(), false, true ),
			'network, scoped, network-active'                   => array( $scoped, true, array( $base => 1 ), false, false ),
			'network, unrestricted, no guard'                   => array( $open, true, array(), false, false ),
		);
	}

	/**
	 * R16SEC-01: an upgrade re-syncs the wrapping once even when the guard
	 * state is unchanged (a network whose must-use directory was already
	 * unwritable stored a bare 0), so existing expiring, scoped and
	 * IP-limited passwords are wrapped too. A current state does nothing.
	 *
	 * @dataProvider provide_stored_guard_states
	 */
	public function test_guard_state_from_older_rules_triggers_one_resync( $stored, bool $resync ): void {
		WP_Mock::userFunction( 'get_site_option', array( 'return' => $stored ) );
		$updated = null;
		WP_Mock::userFunction(
			'update_site_option',
			array(
				'return' => static function ( $key, $value ) use ( &$updated ) {
					$updated = $value;
					return true;
				},
			)
		);
		WP_Mock::userFunction( 'has_action', array( 'return' => false ) );
		if ( $resync ) {
			WP_Mock::expectActionAdded( 'shutdown', array( \AI_Site_Connector_App_Password_Meta::class, 'resync_all' ) );
		}
		$this->assertFalse( \AI_Site_Connector_App_Password_Meta::ensure_site_guard() );
		$this->assertSame( $resync ? '2:0' : null, $updated );
	}

	public function provide_stored_guard_states(): array {
		return array(
			'never stored'         => array( '', true ),
			'rules v1, no guard'   => array( 0, true ),
			'rules v1, guard'      => array( 1, true ),
			'current, no guard'    => array( '2:0', false ),
		);
	}

	/**
	 * D3: the site guard must-use plugin loads safely beside the connector
	 * and defers to it where the connector runs (the connector class is
	 * loaded in this process). Its refusal on sites without the connector
	 * is exercised end to end on a real multisite by the review repro.
	 */
	public function test_site_guard_defers_to_the_connector_where_it_runs(): void {
		require_once dirname( __DIR__, 2 ) . '/mu-plugin/site-guard.php';
		$this->assertTrue( function_exists( 'ai_site_connector_site_guard_check' ) );
		$error = new class() extends \WP_Error {
			/** @var string[] */
			public $added = array();
			public function add( $code, $message = '', $data = null ) {
				$this->added[] = $code;
			}
		};
		\ai_site_connector_site_guard_check( $error, null, array( 'uuid' => self::UUID ) );
		$this->assertSame( array(), $error->added );
		// The connector's own rest_pre_dispatch check answers here (R17SEC-01).
		$request = new \WP_REST_Request( 'POST', '/wp/v2/users/me/application-passwords' );
		$this->assertNull( \ai_site_connector_site_guard_pre_dispatch( null, null, $request ) );
	}

	/**
	 * R17QA-04: the guard is copied to a temporary name unique to this
	 * request, so a concurrent request's in-flight copy at the old shared
	 * name ($path.tmp) is neither truncated nor published, and no temporary
	 * file is left behind.
	 */
	public function test_site_guard_is_published_through_a_unique_temp_file(): void {
		$dir = sys_get_temp_dir() . '/asc-guard-' . uniqid();
		mkdir( $dir );
		$path   = $dir . '/' . \AI_Site_Connector_App_Password_Meta::SITE_GUARD_FILE;
		$source = dirname( __DIR__, 2 ) . '/mu-plugin/site-guard.php';
		file_put_contents( $path . '.tmp', '<?php // TEST_FAKE in-flight copy' );
		try {
			$this->assertTrue( \AI_Site_Connector_App_Password_Meta::write_site_guard( $source, $path ) );
			$this->assertSame( md5_file( $source ), md5_file( $path ) );
			$this->assertSame( '<?php // TEST_FAKE in-flight copy', file_get_contents( $path . '.tmp' ), 'another request\'s temp file is untouched' );
			$this->assertSame( array( $path . '.tmp' ), glob( $dir . '/*.tmp' ) );
		} finally {
			array_map( 'unlink', glob( $dir . '/*' ) );
			rmdir( $dir );
		}
	}

	public function test_unwritable_site_guard_leaves_no_temp_file(): void {
		$dir = sys_get_temp_dir() . '/asc-guard-' . uniqid();
		mkdir( $dir );
		$path = $dir . '/' . \AI_Site_Connector_App_Password_Meta::SITE_GUARD_FILE;
		try {
			// A missing template: nothing is copied, nothing is published.
			$this->assertFalse( \AI_Site_Connector_App_Password_Meta::write_site_guard( $dir . '/missing.php', $path ) );
			// The guard path is a directory: the copy is complete but the
			// rename fails, and the temp file is removed.
			mkdir( $path );
			$this->assertFalse( \AI_Site_Connector_App_Password_Meta::write_site_guard( dirname( __DIR__, 2 ) . '/mu-plugin/site-guard.php', $path ) );
			$this->assertSame( array(), glob( $dir . '/*.tmp' ) );
		} finally {
			array_map( 'unlink', glob( $dir . '/*.tmp' ) );
			@rmdir( $path );
			rmdir( $dir );
		}
	}

	/**
	 * R17QA-02: after an update by WP-CLI, cron or auto-update (no
	 * admin_init), the first request on the new version refreshes the site
	 * guard and stores the version; later requests only read the option.
	 *
	 * @dataProvider provide_stored_versions
	 */
	public function test_version_change_refreshes_the_site_guard( $stored, bool $refresh ): void {
		$updates = array();
		WP_Mock::userFunction(
			'get_site_option',
			array(
				'return' => static function ( $key ) use ( $stored ) {
					return \AI_Site_Connector_App_Password_Meta::SITE_GUARD_VERSION_OPTION === $key ? $stored : \AI_Site_Connector_App_Password_Meta::site_guard_state( false );
				},
			)
		);
		WP_Mock::userFunction(
			'update_site_option',
			array(
				'return' => static function ( $key, $value ) use ( &$updates ) {
					$updates[ $key ] = $value;
					return true;
				},
			)
		);
		$this->set_state( 'site_guard_active', true );
		\AI_Site_Connector_App_Password_Meta::maybe_refresh_site_guard();
		$this->assertSame(
			$refresh ? array( \AI_Site_Connector_App_Password_Meta::SITE_GUARD_VERSION_OPTION => AI_SITE_CONNECTOR_VERSION ) : array(),
			$updates
		);
		// ensure_site_guard() resets the per-request answer and re-checks
		// the file (no must-use directory here, so it is not installed).
		$prop = new \ReflectionProperty( \AI_Site_Connector_App_Password_Meta::class, 'site_guard_active' );
		if ( PHP_VERSION_ID < 80100 ) {
			$prop->setAccessible( true );
		}
		$this->assertSame( ! $refresh, $prop->getValue() );
	}

	public function provide_stored_versions(): array {
		return array(
			'never stored (update from 0.28.0)' => array( '', true ),
			'older version'                     => array( '0.27.0', true ),
			'current version'                   => array( AI_SITE_CONNECTOR_VERSION, false ),
		);
	}

	public function test_guard_refresh_is_hooked_outside_admin(): void {
		WP_Mock::expectActionAdded( 'init', array( \AI_Site_Connector_App_Password_Meta::class, 'maybe_refresh_site_guard' ) );
		\AI_Site_Connector_App_Password_Meta::register_hooks();
		$this->addToAssertionCount( 1 );
	}

	public function test_wrapped_hash_is_unwrapped_where_the_connector_runs(): void {
		WP_Mock::userFunction(
			'get_metadata_raw',
			array(
				'return' => array(
					array(
						array( 'uuid' => self::UUID, 'password' => '$asc-site$$generic$abc' ),
						array( 'uuid' => 'uuid-open', 'password' => '$generic$def' ),
					),
				),
			)
		);
		$single = \AI_Site_Connector_App_Password_Meta::filter_get_core_passwords( null, self::USER, '_application_passwords', true );
		$this->assertSame( '$generic$abc', $single[0][0]['password'] );
		$this->assertSame( '$generic$def', $single[0][1]['password'] );
		$this->assertNull( \AI_Site_Connector_App_Password_Meta::filter_get_core_passwords( null, self::USER, 'other', true ) );
	}
}
