<?php
/**
 * Unit tests for the GitHub self-updater: release parsing, version and
 * asset validation, the GitHub fetch (status codes, rate limit, JSON) and
 * what the updater sends to GitHub.
 *
 * HTTP is faked through WP_Mock user functions: $this->responses maps a
 * URL to a response array, every request is recorded in $this->requests.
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

// Loaded up front: the class constants below refer to the updater's own.
require_once dirname( __DIR__, 2 ) . '/includes/class-updater.php';

class UpdaterTest extends TestCase {

	const DL = 'https://github.com/tyhallcsu/ai-site-connector/releases/download/';

	/** @var array<string, array> URL => fake response. */
	private $responses = array();

	/** @var array<int, array{0:string,1:array}> Recorded requests. */
	private $requests = array();

	/** @var mixed Value get_site_transient() returns. */
	private $transient = false;

	/** @var mixed The update_plugins site transient, kept apart from $transient. */
	private $update_plugins = false;

	/** @var array<string, string> URL => body served by download_url(). */
	private $files = array();

	/** @var string[] URLs passed to download_url(). */
	private $downloads = array();

	/** @var array<int, array{0:string,1:mixed,2:int}> set_site_transient() calls. */
	private $stored = array();

	/** @var string[] Temp files to remove after each test. */
	private $temp_files = array();

	/** @var array{cron:bool, ajax:bool, admin:bool} Request context the updater sees. */
	private $context = array(
		'cron'  => false,
		'ajax'  => false,
		'admin' => false,
	);

	/** @var array Notice stored by the last run_update(). */
	private $flash = array();

	/** @var array<int, string> Hooks passed to wp_schedule_single_event(). */
	private $scheduled = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-updater.php';

		$this->responses = array();
		$this->requests  = array();

		WP_Mock::userFunction(
			'wp_remote_get',
			array(
				'return' => function ( $url, $args = array() ) {
					$this->requests[] = array( $url, $args );
					if ( isset( $this->responses[ $url ] ) ) {
						return $this->responses[ $url ];
					}
					return new \WP_Error( 'http_request_failed', 'no fake response for ' . $url );
				},
			)
		);
		WP_Mock::userFunction(
			'wp_remote_retrieve_response_code',
			array(
				'return' => function ( $r ) {
					return is_array( $r ) ? $r['code'] : '';
				},
			)
		);
		WP_Mock::userFunction(
			'wp_remote_retrieve_header',
			array(
				'return' => function ( $r, $name ) {
					return is_array( $r ) && isset( $r['headers'][ $name ] ) ? $r['headers'][ $name ] : '';
				},
			)
		);
		$this->transient = false;
		$this->downloads = array();
		WP_Mock::userFunction(
			'get_site_transient',
			array(
				'return' => function ( $key = '' ) {
					return 'update_plugins' === $key ? $this->update_plugins : $this->transient;
				},
			)
		);
		$this->stored         = array();
		$this->update_plugins = false;
		WP_Mock::userFunction(
			'set_site_transient',
			array(
				'return' => function ( $key, $value, $ttl = 0 ) {
					if ( 'update_plugins' === $key ) {
						$this->update_plugins = $value;
						return true;
					}
					$this->stored[] = array( $key, $value, $ttl );
					$this->transient = $value;
					return true;
				},
			)
		);
		WP_Mock::userFunction(
			'download_url',
			array(
				'return' => function ( $url ) {
					$this->downloads[] = $url;
					if ( ! isset( $this->files[ $url ] ) ) {
						return new \WP_Error( 'http_404', 'Not Found' );
					}
					$tmp = tempnam( sys_get_temp_dir(), 'asc-ut-' );
					file_put_contents( $tmp, $this->files[ $url ] );
					$this->temp_files[] = $tmp;
					return $tmp;
				},
			)
		);
		$this->context   = array(
			'cron'  => false,
			'ajax'  => false,
			'admin' => false,
		);
		$this->scheduled = array();
		WP_Mock::userFunction(
			'wp_doing_cron',
			array(
				'return' => function () {
					return $this->context['cron'];
				},
			)
		);
		WP_Mock::userFunction(
			'wp_doing_ajax',
			array(
				'return' => function () {
					return $this->context['ajax'];
				},
			)
		);
		WP_Mock::userFunction(
			'is_admin',
			array(
				'return' => function () {
					return $this->context['admin'];
				},
			)
		);
		WP_Mock::userFunction(
			'wp_schedule_single_event',
			array(
				'return' => function ( $time, $hook ) {
					$this->scheduled[] = $hook;
					return true;
				},
			)
		);
		WP_Mock::userFunction( 'wp_next_scheduled', array( 'return' => false ) );
		// The wp_delete_file() stub (stubs.php) records each deleted path here.
		$GLOBALS['__asc_deleted_files'] = array();
		WP_Mock::userFunction(
			'wp_remote_retrieve_body',
			array(
				'return' => function ( $r ) {
					return is_array( $r ) ? $r['body'] : '';
				},
			)
		);
	}

	protected function tearDown(): void {
		foreach ( $this->temp_files as $f ) {
			if ( file_exists( $f ) ) {
				unlink( $f );
			}
		}
		$this->temp_files = array();
		$this->files      = array();
		WP_Mock::tearDown();
	}

	private function respond( $url, $code, $body, $headers = array() ) {
		$this->responses[ $url ] = array(
			'code'    => $code,
			'body'    => is_string( $body ) ? $body : json_encode( $body ),
			'headers' => $headers,
		);
	}

	private static function call( $method, ...$args ) {
		$m = new \ReflectionMethod( 'AI_Site_Connector_Updater', $method );
		if ( PHP_VERSION_ID < 80100 ) {
			$m->setAccessible( true );
		}
		return $m->invoke( null, ...$args );
	}

	/* ---------------------------------------------------------------- COMPAT-11 */

	public function test_github_request_user_agent_does_not_contain_the_site_url(): void {
		$this->respond( \AI_Site_Connector_Updater::RELEASES_URL, 200, array( array( 'tag_name' => 'v1.0.0' ) ) );
		self::call( 'fetch_from_github', false );
		$this->assertCount( 1, $this->requests );
		$ua = $this->requests[0][1]['user-agent'];
		$this->assertSame( 'ai-site-connector/' . AI_SITE_CONNECTOR_VERSION, $ua );
		$this->assertStringNotContainsString( 'example.com', $ua );
	}

	public function test_http_request_args_strips_site_url_only_for_this_repository(): void {
		$default = array( 'user-agent' => 'WordPress/6.9; https://example.com/' );
		foreach ( array(
			self::DL . 'v1.0.0/ai-site-connector-v1.0.0.zip',
			'https://raw.githubusercontent.com/tyhallcsu/ai-site-connector/v1.0.0/readme.txt',
			\AI_Site_Connector_Updater::API_BASE . 'releases/latest',
		) as $url ) {
			$args = \AI_Site_Connector_Updater::http_request_args( $default, $url );
			$this->assertSame( 'ai-site-connector/' . AI_SITE_CONNECTOR_VERSION, $args['user-agent'], $url );
		}
		foreach ( array( 'https://api.wordpress.org/plugins/update-check/1.1/', 'https://github.com/someone-else/repo/x.zip' ) as $url ) {
			$this->assertSame( $default, \AI_Site_Connector_Updater::http_request_args( $default, $url ), $url );
		}
	}

	/* ------------------------------------------------------------- parse_release */

	private static function release( array $overrides = array() ) {
		return array_merge(
			array(
				'tag_name'     => 'v1.2.3',
				'body'         => 'Notes',
				'published_at' => '2026-12-01T00:00:00Z',
				'prerelease'   => false,
				'html_url'     => 'https://github.com/tyhallcsu/ai-site-connector/releases/tag/v1.2.3',
				'zipball_url'  => 'https://api.github.com/repos/tyhallcsu/ai-site-connector/zipball/v1.2.3',
				'assets'       => array(
					array(
						'name'                 => 'ai-site-connector-v1.2.3.zip',
						'browser_download_url' => self::DL . 'v1.2.3/ai-site-connector-v1.2.3.zip',
					),
					array(
						'name'                 => 'ai-site-connector-v1.2.3.zip.sha256',
						'browser_download_url' => self::DL . 'v1.2.3/ai-site-connector-v1.2.3.zip.sha256',
					),
				),
			),
			$overrides
		);
	}

	public function test_parse_release_normalises_a_published_release(): void {
		$parsed = self::call( 'parse_release', self::release() );
		$this->assertIsArray( $parsed );
		$this->assertSame( '1.2.3', $parsed['version'] );
		$this->assertSame( 'v1.2.3', $parsed['tag'] );
		$this->assertSame( self::DL . 'v1.2.3/ai-site-connector-v1.2.3.zip', $parsed['zip_url'] );
		$this->assertSame( 'ai-site-connector-v1.2.3.zip', $parsed['asset_name'] );
		$this->assertSame( 'Notes', $parsed['body'] );
		$this->assertFalse( $parsed['is_prerelease'] );
	}

	public function test_parse_release_refuses_the_zipball_when_the_zip_asset_is_missing(): void {
		foreach ( array(
			'no assets'        => array(),
			'only checksum'    => array( self::release()['assets'][1] ),
			'wrong asset name' => array(
				array(
					'name'                 => 'source-code.zip',
					'browser_download_url' => self::DL . 'v1.2.3/source-code.zip',
				),
			),
		) as $label => $assets ) {
			$parsed = self::call( 'parse_release', self::release( array( 'assets' => $assets ) ) );
			$this->assertInstanceOf( \WP_Error::class, $parsed, $label );
			$this->assertSame( 'no_release_zip', $parsed->get_error_code(), $label );
		}
	}

	public function test_parse_release_refuses_assets_outside_this_repositorys_releases(): void {
		foreach ( array(
			'http://github.com/tyhallcsu/ai-site-connector/releases/download/v1.2.3/ai-site-connector-v1.2.3.zip',
			'https://github.com/someone-else/ai-site-connector/releases/download/v1.2.3/ai-site-connector-v1.2.3.zip',
			'https://example.com/ai-site-connector-v1.2.3.zip',
		) as $url ) {
			$release                                      = self::release();
			$release['assets'][0]['browser_download_url'] = $url;
			$parsed = self::call( 'parse_release', $release );
			$this->assertInstanceOf( \WP_Error::class, $parsed, $url );
			$this->assertSame( 'invalid_asset_url', $parsed->get_error_code(), $url );
		}
	}

	public function test_parse_release_rejects_invalid_tags(): void {
		foreach ( array( '', 'latest', 'v1', 'v1.2.3; rm -rf', 'release-1.2.3', 'v1.2.3-' ) as $tag ) {
			$parsed = self::call( 'parse_release', self::release( array( 'tag_name' => $tag ) ) );
			$this->assertInstanceOf( \WP_Error::class, $parsed, $tag );
			$this->assertSame( 'invalid_release', $parsed->get_error_code(), $tag );
		}
	}

	public function test_is_valid_version(): void {
		foreach ( array( '1.2', '1.2.3', '0.14.0', '1.0.0-beta.1', '2.0.0-rc-1' ) as $ok ) {
			$this->assertTrue( self::call( 'is_valid_version', $ok ), $ok );
		}
		foreach ( array( '', '1', 'v1.2.3', '1.2.3.4', '1.2.3-', '1.2.3 ', '1.2.3/../x', '1.2.3-beta_1' ) as $bad ) {
			$this->assertFalse( self::call( 'is_valid_version', $bad ), $bad );
		}
	}

	public function test_asset_pattern_matches_only_release_zips(): void {
		$p = \AI_Site_Connector_Updater::ASSET_PATTERN;
		$this->assertSame( 1, preg_match( $p, 'ai-site-connector-v0.14.0.zip' ) );
		$this->assertSame( 1, preg_match( $p, 'ai-site-connector-v1.0.0-beta.1.zip' ) );
		foreach ( array( 'ai-site-connector-v0.14.0.zip.sha256', 'ai-site-connector.zip', 'ai-site-connector-0.14.0.zip', 'x-ai-site-connector-v1.zip' ) as $name ) {
			$this->assertSame( 0, preg_match( $p, $name ), $name );
		}
	}

	/* -------------------------------------------------------- QA-01 checksums */

	const ZIP = self::DL . 'v1.2.3/ai-site-connector-v1.2.3.zip';

	public function test_parse_release_requires_the_published_checksum_asset(): void {
		$release = self::release();
		unset( $release['assets'][1] );
		$parsed = self::call( 'parse_release', $release );
		$this->assertInstanceOf( \WP_Error::class, $parsed );
		$this->assertSame( 'no_release_checksum', $parsed->get_error_code() );

		$parsed = self::call( 'parse_release', self::release() );
		$this->assertSame( self::ZIP . '.sha256', $parsed['sha256_url'] );
	}

	public function test_parse_release_ignores_the_wporg_zip_published_beside_the_release_zip(): void {
		// release-zip.yml attaches the WordPress.org variant (no self-updater)
		// and its checksum too. The updater must never install that one.
		$release           = self::release();
		$release['assets'] = array_merge(
			array(
				array(
					'name'                 => 'ai-site-connector-wporg-v1.2.3.zip',
					'browser_download_url' => self::DL . 'v1.2.3/ai-site-connector-wporg-v1.2.3.zip',
				),
				array(
					'name'                 => 'ai-site-connector-wporg-v1.2.3.zip.sha256',
					'browser_download_url' => self::DL . 'v1.2.3/ai-site-connector-wporg-v1.2.3.zip.sha256',
				),
			),
			$release['assets']
		);
		$parsed = self::call( 'parse_release', $release );
		$this->assertIsArray( $parsed );
		$this->assertSame( 'ai-site-connector-v1.2.3.zip', $parsed['asset_name'] );
		$this->assertSame( self::ZIP, $parsed['zip_url'] );
		$this->assertSame( self::ZIP . '.sha256', $parsed['sha256_url'] );

		// Only the WordPress.org ZIP published: no update is offered.
		$release['assets'] = array_slice( $release['assets'], 0, 2 );
		$parsed            = self::call( 'parse_release', $release );
		$this->assertInstanceOf( \WP_Error::class, $parsed );
		$this->assertSame( 'no_release_zip', $parsed->get_error_code() );
	}

	private function cache_release() {
		$this->transient = self::call( 'parse_release', self::release() );
	}

	public function test_verify_package_accepts_a_package_matching_the_published_sha256(): void {
		$this->cache_release();
		$this->files[ self::ZIP ] = 'PK fake release zip';
		$this->respond( self::ZIP . '.sha256', 200, hash( 'sha256', 'PK fake release zip' ) . "  ai-site-connector-v1.2.3.zip\n" );

		$file = \AI_Site_Connector_Updater::verify_package( false, self::ZIP );
		$this->assertIsString( $file );
		$this->assertSame( 'PK fake release zip', file_get_contents( $file ) );
		$this->assertSame( array( self::ZIP ), $this->downloads );
		$this->assertSame( array(), $GLOBALS['__asc_deleted_files'] );
	}

	public function test_verify_package_refuses_and_deletes_a_tampered_package(): void {
		$this->cache_release();
		$this->files[ self::ZIP ] = 'PK tampered';
		$this->respond( self::ZIP . '.sha256', 200, hash( 'sha256', 'PK original' ) . "  ai-site-connector-v1.2.3.zip\n" );

		$result = \AI_Site_Connector_Updater::verify_package( false, self::ZIP );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'ai_site_connector_checksum_mismatch', $result->get_error_code() );
		$this->assertCount( 1, $GLOBALS['__asc_deleted_files'] );
		$this->assertFileDoesNotExist( $GLOBALS['__asc_deleted_files'][0] );
	}

	public function test_verify_package_fails_closed_when_the_checksum_is_unavailable_or_malformed(): void {
		$this->cache_release();
		$this->files[ self::ZIP ] = 'PK fake release zip';
		$cases = array(
			'ai_site_connector_checksum_unavailable' => array( 404, 'Not Found' ),
			'ai_site_connector_checksum_invalid'     => array( 200, 'not a checksum' ),
		);
		foreach ( $cases as $code => $response ) {
			$this->respond( self::ZIP . '.sha256', $response[0], $response[1] );
			$result = \AI_Site_Connector_Updater::verify_package( false, self::ZIP );
			$this->assertInstanceOf( \WP_Error::class, $result, $code );
			$this->assertSame( $code, $result->get_error_code() );
		}
		// A checksum line for some other file is not this package's checksum.
		$this->respond( self::ZIP . '.sha256', 200, hash( 'sha256', 'PK fake release zip' ) . "  ai-site-connector-v9.9.9.zip\n" );
		$result = \AI_Site_Connector_Updater::verify_package( false, self::ZIP );
		$this->assertSame( 'ai_site_connector_checksum_invalid', $result->get_error_code() );
		$this->assertSame( array(), $this->downloads, 'package downloaded before its checksum was known' );
	}

	public function test_verify_package_checks_release_downloads_even_without_a_cached_release(): void {
		$this->transient          = false;
		$this->files[ self::ZIP ] = 'PK tampered';
		$this->respond( self::ZIP . '.sha256', 200, hash( 'sha256', 'PK original' ) . "  ai-site-connector-v1.2.3.zip\n" );
		$result = \AI_Site_Connector_Updater::verify_package( false, self::ZIP );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'ai_site_connector_checksum_mismatch', $result->get_error_code() );
	}

	public function test_verify_package_verifies_a_cached_local_package_without_deleting_it(): void {
		$local = tempnam( sys_get_temp_dir(), 'asc-ut-' );
		file_put_contents( $local, 'PK local zip' );
		$this->temp_files[] = $local;
		$this->transient    = array(
			'version' => '1.2.3',
			'zip_url' => $local,
			'sha256'  => hash( 'sha256', 'PK local zip' ),
		);
		$this->assertSame( $local, \AI_Site_Connector_Updater::verify_package( false, $local ) );

		$this->transient['sha256'] = hash( 'sha256', 'something else' );
		$result = \AI_Site_Connector_Updater::verify_package( false, $local );
		$this->assertSame( 'ai_site_connector_checksum_mismatch', $result->get_error_code() );
		$this->assertFileExists( $local, 'a local package was deleted' );
		$this->assertSame( array(), $this->downloads );
	}

	public function test_verify_package_leaves_other_packages_and_earlier_replies_alone(): void {
		$this->cache_release();
		$this->assertFalse( \AI_Site_Connector_Updater::verify_package( false, 'https://downloads.wordpress.org/plugin/hello-dolly.zip' ) );
		$this->assertSame( '/already/handled.zip', \AI_Site_Connector_Updater::verify_package( '/already/handled.zip', self::ZIP ) );
		$this->assertSame( array(), $this->requests );
		$this->assertSame( array(), $this->downloads );
	}

	/* ------------------------------------- QA-03 requirements of the new release */

	const LATEST = \AI_Site_Connector_Updater::RELEASES_URL;
	const README = 'https://raw.githubusercontent.com/tyhallcsu/ai-site-connector/v1.2.3/readme.txt';

	private static function readme( $requires_php = '8.1', $requires = '6.3', $tested = '7.2' ) {
		return "=== AI Site Connector ===\nContributors: sharmanhall\nRequires at least: {$requires}\nTested up to: {$tested}\nRequires PHP: {$requires_php}\nStable tag: 1.2.3\n\nShort.\n\n== Description ==\nBody.\n";
	}

	public function test_newer_release_reports_requirements_from_its_own_readme(): void {
		$this->respond( self::LATEST, 200, array( self::release() ) );
		$this->respond( self::README, 200, self::readme() );

		$remote = self::call( 'get_remote_release' );
		$this->assertSame( '8.1', $remote['requires_php'], 'local readme (7.4) was used instead of the release readme' );
		$this->assertSame( '6.3', $remote['requires'] );
		$this->assertSame( '7.2', $remote['tested'] );
		$this->assertSame( array( self::LATEST, self::README ), array_column( $this->requests, 0 ) );

		$transient = \AI_Site_Connector_Updater::inject_update( (object) array( 'response' => array() ) );
		$offer     = $transient->response[ AI_SITE_CONNECTOR_BASENAME ];
		$this->assertSame( '8.1', $offer->requires_php );
		$this->assertSame( '6.3', $offer->requires );
		$this->assertSame( '7.2', $offer->tested );
		$this->assertSame( self::DL . 'v1.2.3/ai-site-connector-v1.2.3.zip', $offer->package );
	}

	public function test_release_is_not_offered_when_its_readme_cannot_be_read(): void {
		$this->respond( self::LATEST, 200, array( self::release() ) );
		foreach ( array( array( 404, 'Not Found' ), array( 200, '<html>not a readme</html>' ) ) as $response ) {
			$this->transient = false;
			$this->stored    = array();
			$this->respond( self::README, $response[0], $response[1] );
			$this->assertFalse( self::call( 'get_remote_release' ) );
			$this->assertSame( 'readme_unavailable', $this->stored[0][1]['error'] );
			$this->assertSame( \AI_Site_Connector_Updater::ERROR_TTL, $this->stored[0][2] );
		}
	}

	public function test_requirement_values_that_are_not_versions_are_dropped(): void {
		$this->respond( self::LATEST, 200, array( self::release() ) );
		$this->respond( self::README, 200, self::readme( '8.1<script>', '6.3', 'latest' ) );
		$remote = self::call( 'get_remote_release' );
		$this->assertSame( '', $remote['requires_php'] );
		$this->assertSame( '', $remote['tested'] );
		$this->assertSame( '6.3', $remote['requires'] );
	}

	public function test_release_that_is_not_newer_skips_the_readme_fetch(): void {
		$release             = self::release( array( 'tag_name' => 'v0.9.0' ) );
		$release['assets'][0] = array(
			'name'                 => 'ai-site-connector-v0.9.0.zip',
			'browser_download_url' => self::DL . 'v0.9.0/ai-site-connector-v0.9.0.zip',
		);
		$release['assets'][1] = array(
			'name'                 => 'ai-site-connector-v0.9.0.zip.sha256',
			'browser_download_url' => self::DL . 'v0.9.0/ai-site-connector-v0.9.0.zip.sha256',
		);
		$this->respond( self::LATEST, 200, array( $release ) );
		$remote = self::call( 'get_remote_release' );
		$this->assertSame( '0.9.0', $remote['version'] );
		$this->assertCount( 1, $this->requests );
	}

	public function test_readme_parser_reads_headers_below_the_plugin_name_line(): void {
		$parsed = self::call( 'parse_readme', self::readme() );
		$this->assertSame( '8.1', $parsed['headers']['requires_php'] );
		$this->assertSame( '7.2', $parsed['headers']['tested_up_to'] );
		$this->assertSame( '6.3', $parsed['headers']['requires_at_least'] );
		$this->assertSame( 'Body.', $parsed['sections']['description'] );

		$local = self::call( 'parse_readme', file_get_contents( AI_SITE_CONNECTOR_DIR . 'readme.txt' ) );
		$this->assertArrayHasKey( 'stable_tag', $local['headers'] );
		$this->assertArrayHasKey( 'description', $local['sections'] );
	}

	/* ------------------------------------ QA-05 fetch_from_github + error cache */

	public function test_fetch_maps_github_failures_to_error_codes(): void {
		$cases = array(
			'rate_limited'     => array( 403, '{}', array( 'x-ratelimit-remaining' => '0' ) ),
			'http_403'         => array( 403, '{}', array( 'x-ratelimit-remaining' => '12' ) ),
			'http_404'         => array( 404, '{}', array() ),
			'http_500'         => array( 500, '', array() ),
			'json_decode'      => array( 200, 'not json', array() ),
			'no_valid_release' => array( 200, '{"message":"x"}', array() ),
		);
		foreach ( $cases as $code => $r ) {
			$this->respond( self::LATEST, $r[0], $r[1], $r[2] );
			$result = self::call( 'fetch_from_github', false );
			$this->assertInstanceOf( \WP_Error::class, $result, $code );
			$this->assertSame( $code, $result->get_error_code() );
		}
		unset( $this->responses[ self::LATEST ] );
		$this->assertSame( 'http_error', self::call( 'fetch_from_github', false )->get_error_code() );
	}

	public function test_prerelease_listing_returns_the_highest_valid_version_and_skips_drafts(): void {
		$list = \AI_Site_Connector_Updater::RELEASES_URL;
		// API order is creation date: a later hotfix tag must not hide a newer pre-release (QA-22).
		$this->respond(
			$list,
			200,
			array(
				array( 'tag_name' => 'nightly' ),
				'junk',
				self::release( array( 'tag_name' => 'v1.2.4' ) ),
				self::release( array( 'tag_name' => 'v1.4.0-beta.1', 'draft' => true ) ),
				self::release( array( 'tag_name' => 'v1.3.0-beta.1', 'prerelease' => true ) ),
				self::release(),
			)
		);
		$this->assertSame( 'v1.3.0-beta.1', self::call( 'fetch_from_github', true )['tag_name'] );
		$this->assertSame( 'v1.2.4', self::call( 'fetch_from_github', false )['tag_name'], 'stable channel offered a pre-release' );

		$this->respond( $list, 200, array( array( 'tag_name' => 'nightly' ) ) );
		$this->assertSame( 'no_valid_release', self::call( 'fetch_from_github', true )->get_error_code() );
	}

	public function test_failed_check_is_cached_for_error_ttl_and_not_retried(): void {
		$this->respond( self::LATEST, 500, '' );
		$this->assertFalse( self::call( 'get_remote_release' ) );
		$this->assertCount( 1, $this->stored );
		$this->assertSame( \AI_Site_Connector_Updater::TRANSIENT_KEY, $this->stored[0][0] );
		$this->assertSame( 'http_500', $this->stored[0][1]['error'] );
		$this->assertSame( \AI_Site_Connector_Updater::ERROR_TTL, $this->stored[0][2] );

		// Second call is served from the error sentinel: no new request.
		$this->assertFalse( self::call( 'get_remote_release' ) );
		$this->assertCount( 1, $this->requests );

		// An unusable release (no ZIP asset) is cached the same way, with its reason.
		$this->transient = false;
		$this->stored    = array();
		$this->respond( self::LATEST, 200, array( self::release( array( 'assets' => array() ) ) ) );
		$this->assertFalse( self::call( 'get_remote_release' ) );
		$this->assertSame( 'no_release_zip', $this->stored[0][1]['error'] );
		$this->assertSame( \AI_Site_Connector_Updater::ERROR_TTL, $this->stored[0][2] );
	}

	public function test_successful_check_is_cached_for_transient_ttl(): void {
		$this->respond( self::LATEST, 200, array( self::release() ) );
		$this->respond( self::README, 200, self::readme() );
		self::call( 'get_remote_release' );
		$this->assertSame( \AI_Site_Connector_Updater::TRANSIENT_TTL, $this->stored[0][2] );
		$this->assertSame( '1.2.3', $this->stored[0][1]['version'] );
	}

	/* ------------------------------------------------------ OPS-02 Update URI */

	public function test_plugin_header_pins_updates_to_this_repository(): void {
		$main = (string) file_get_contents( AI_SITE_CONNECTOR_FILE );
		$this->assertMatchesRegularExpression( '/^\s*\*\s*Update URI:\s*https:\/\/github\.com\/tyhallcsu\/ai-site-connector\s*$/m', $main );
	}

	public function test_failed_check_drops_an_offer_that_is_not_from_this_repository(): void {
		$this->respond( self::LATEST, 500, '' );
		$foreign   = (object) array(
			'slug'        => 'ai-site-connector',
			'new_version' => '9.9.9',
			'package'     => 'https://downloads.wordpress.org/plugin/ai-site-connector.9.9.9.zip',
		);
		$other     = (object) array( 'package' => 'https://downloads.wordpress.org/plugin/hello-dolly.zip' );
		$transient = (object) array(
			'response' => array(
				AI_SITE_CONNECTOR_BASENAME => $foreign,
				'hello-dolly/hello.php'    => $other,
			),
		);
		$result = \AI_Site_Connector_Updater::inject_update( $transient );
		$this->assertArrayNotHasKey( AI_SITE_CONNECTOR_BASENAME, $result->response, 'a WordPress.org package was left on offer for this slug' );
		$this->assertSame( $other, $result->response['hello-dolly/hello.php'] );

		// An offer from this repository's own releases is kept.
		$ours      = (object) array( 'package' => self::ZIP );
		$transient = (object) array( 'response' => array( AI_SITE_CONNECTOR_BASENAME => $ours ) );
		$this->assertSame( $ours, \AI_Site_Connector_Updater::inject_update( $transient )->response[ AI_SITE_CONNECTOR_BASENAME ] );
	}

	/* ------------------------------------------- OPS-19 no GitHub on page load */

	public function test_admin_page_load_never_calls_github_from_the_update_filter(): void {
		$this->context['admin'] = true;
		$this->respond( self::LATEST, 200, array( self::release() ) );
		$this->respond( self::README, 200, self::readme() );

		$transient = \AI_Site_Connector_Updater::inject_update( (object) array( 'response' => array() ) );
		$this->assertSame( array(), $this->requests, 'GitHub was called while a wp-admin page rendered' );
		$this->assertSame( array(), $transient->response );
		$this->assertSame( array( \AI_Site_Connector_Updater::CRON_HOOK ), $this->scheduled, 'no background check queued' );

		// WP-Cron may call GitHub, and then offers the release.
		$this->context['cron'] = true;
		$transient             = \AI_Site_Connector_Updater::inject_update( (object) array( 'response' => array() ) );
		$this->assertSame( array( self::LATEST, self::README ), array_column( $this->requests, 0 ) );
		$this->assertSame( self::ZIP, $transient->response[ AI_SITE_CONNECTOR_BASENAME ]->package );

		// Back in wp-admin, the cached release is offered without a request.
		$this->context['cron'] = false;
		$this->requests        = array();
		$transient             = \AI_Site_Connector_Updater::inject_update( (object) array( 'response' => array() ) );
		$this->assertSame( array(), $this->requests );
		$this->assertSame( self::ZIP, $transient->response[ AI_SITE_CONNECTOR_BASENAME ]->package );
	}

	public function test_github_requests_use_short_timeouts(): void {
		$this->respond( self::LATEST, 200, array( self::release() ) );
		$this->respond( self::README, 200, self::readme() );
		self::call( 'get_remote_release' );
		$this->assertLessThanOrEqual( 8, $this->requests[0][1]['timeout'] );
		$this->assertLessThanOrEqual( 5, $this->requests[1][1]['timeout'] );
	}

	/* ----------------------------------------------- OPS-13 pin + soak window */

	private static function versions( array $versions, array $extra = array() ) {
		$out = array();
		foreach ( $versions as $v => $published ) {
			$out[] = self::release(
				array_merge(
					array(
						'tag_name'     => 'v' . $v,
						'published_at' => $published,
					),
					isset( $extra[ $v ] ) ? $extra[ $v ] : array()
				)
			);
		}
		return $out;
	}

	public function test_pin_limits_the_offer_to_the_pinned_line(): void {
		$list = self::versions(
			array(
				'0.16.0'  => '2026-12-03T00:00:00Z',
				'0.15.10' => '2026-12-02T00:00:00Z',
				'0.15.2'  => '2026-12-01T00:00:00Z',
				'0.1.5'   => '2026-01-01T00:00:00Z',
			)
		);
		$now  = strtotime( '2026-12-05T00:00:00Z' );
		$pick = function ( $pin ) use ( $list, $now ) {
			$r = self::call( 'select_release', $list, array( 'prerelease' => false, 'pin' => $pin, 'min_age_hours' => 0 ), $now );
			return is_array( $r ) ? $r['tag_name'] : $r->get_error_code();
		};
		$this->assertSame( 'v0.16.0', $pick( '' ) );
		$this->assertSame( 'v0.15.10', $pick( '0.15' ), '0.15.10 sorts above 0.15.2 by version, not by string' );
		$this->assertSame( 'v0.15.2', $pick( '0.15.2' ) );
		$this->assertSame( 'v0.16.0', $pick( '0' ) );
		$this->assertSame( 'no_valid_release', $pick( '0.17' ) );
		$this->assertSame( 'v0.1.5', $pick( '0.1' ), 'pin 0.1 matched the 0.15 line' );
	}

	public function test_soak_window_holds_back_young_releases(): void {
		$list = self::versions(
			array(
				'1.3.0' => '2026-12-04T20:00:00Z',
				'1.2.9' => '2026-12-01T00:00:00Z',
			)
		);
		$now    = strtotime( '2026-12-05T00:00:00Z' );
		$policy = array( 'prerelease' => false, 'pin' => '', 'min_age_hours' => 24 );
		$this->assertSame( 'v1.2.9', self::call( 'select_release', $list, $policy, $now )['tag_name'], 'a 4-hour-old release skipped the 24h soak' );
		$this->assertSame( 'v1.3.0', self::call( 'select_release', $list, $policy, $now + DAY_IN_SECONDS )['tag_name'] );
		$policy['min_age_hours'] = 0;
		$this->assertSame( 'v1.3.0', self::call( 'select_release', $list, $policy, $now )['tag_name'] );
	}

	/* --------------------------------------------- OPS-14 withdrawn releases */

	public function test_withdrawn_release_is_never_offered_and_flags_sites_running_it(): void {
		$list = self::versions(
			array(
				'1.3.0'                  => '2026-12-04T00:00:00Z',
				AI_SITE_CONNECTOR_VERSION => '2026-11-01T00:00:00Z',
				'0.8.0'                  => '2026-10-01T00:00:00Z',
			),
			array(
				'1.3.0'                  => array( 'body' => "Notes\n\nai-site-connector: withdrawn - fatal on PHP 7.4\n" ),
				AI_SITE_CONNECTOR_VERSION => array( 'body' => '<!-- ai-site-connector: withdrawn: data loss in export -->' ),
			)
		);
		$r = self::call( 'select_release', $list, array( 'prerelease' => false, 'pin' => '', 'min_age_hours' => 0 ), time() );
		$this->assertSame( 'v0.8.0', $r['tag_name'], 'a withdrawn release was selected' );
		$this->assertSame( 'data loss in export', $r['_installed_withdrawn'] );

		// Through the full check: the reason is cached for the admin screens.
		$this->respond( self::LATEST, 200, $list );
		$this->transient = false;
		$remote          = self::call( 'get_remote_release' );
		$this->assertSame( '0.8.0', $remote['version'] );
		$this->assertSame( 'data loss in export', \AI_Site_Connector_Updater::installed_withdrawn() );

		// Not withdrawn: null.
		$this->transient = self::call( 'parse_release', self::release() );
		$this->assertNull( \AI_Site_Connector_Updater::installed_withdrawn() );
	}

	/* --------------------------------------------- QA-23 package URL hardening */

	public function test_release_download_urls_must_stay_inside_this_repositorys_releases(): void {
		$this->assertTrue( self::call( 'is_release_download_url', self::ZIP ) );
		$this->assertTrue( self::call( 'is_release_download_url', self::ZIP . '.sha256' ) );
		foreach ( array(
			self::DL . '../../../other/repo/releases/download/v1/x.zip',
			self::DL . 'v1.2.3/../../../../evil/x.zip',
			self::DL . 'v1.2.3/%2e%2e/x.zip',
			self::DL . 'v1.2.3/x.zip?redirect=https://example.com/',
			self::DL . 'v1.2.3/x.zip#frag',
			self::DL . 'v1.2.3\\x.zip',
			self::DL . 'x.zip',
			'https://example.com/ai-site-connector-v1.2.3.zip',
		) as $url ) {
			$this->assertFalse( self::call( 'is_release_download_url', $url ), $url );
		}
	}

	/* -------------------------------------- OPS-03 post-update health check */

	private static function health_response( $code, $body ) {
		return array(
			'code'    => $code,
			'body'    => is_string( $body ) ? $body : json_encode( $body ),
			'headers' => array(),
		);
	}

	public function test_health_probe_answers_only_the_one_time_token(): void {
		$token           = str_repeat( 'a', 40 );
		$this->transient = $token;
		$this->assertSame( array( 'version' => AI_SITE_CONNECTOR_VERSION ), \AI_Site_Connector_Updater::health_payload( $token ) );
		foreach ( array( '', 'wrong', str_repeat( 'b', 40 ) ) as $bad ) {
			$this->assertInstanceOf( \WP_Error::class, \AI_Site_Connector_Updater::health_payload( $bad ), $bad );
		}
		// No token stored (no check running): nobody gets an answer.
		$this->transient = false;
		$this->assertInstanceOf( \WP_Error::class, \AI_Site_Connector_Updater::health_payload( '' ) );
		$this->transient = 'short';
		$this->assertInstanceOf( \WP_Error::class, \AI_Site_Connector_Updater::health_payload( 'short' ) );
	}

	public function test_evaluate_health_needs_a_200_json_success_with_a_version(): void {
		$ok = \AI_Site_Connector_Updater::evaluate_health( self::health_response( 200, array( 'success' => true, 'data' => array( 'version' => '1.2.3' ) ) ) );
		$this->assertTrue( $ok['ok'] );
		$this->assertSame( '1.2.3', $ok['version'] );
		foreach ( array(
			'fatal error page' => self::health_response( 500, '<p>There has been a critical error on this website.</p>' ),
			'denied'           => self::health_response( 403, array( 'success' => false ) ),
			'html 200'         => self::health_response( 200, '<html>login</html>' ),
			'no version'       => self::health_response( 200, array( 'success' => true, 'data' => array() ) ),
			'transport error'  => new \WP_Error( 'http_request_failed', 'cURL error 28' ),
		) as $label => $response ) {
			$this->assertFalse( \AI_Site_Connector_Updater::evaluate_health( $response )['ok'], $label );
		}
	}

	private static function probe( array $results ) {
		return static function () use ( &$results ) {
			return array_shift( $results );
		};
	}

	public function test_health_failure_rolls_back_only_on_evidence_from_the_new_code(): void {
		$up     = array( 'ok' => true, 'version' => '1.2.3', 'error' => '' );
		$down   = array( 'ok' => false, 'version' => '', 'error' => 'http_500' );
		$old    = array( 'ok' => true, 'version' => '1.2.2', 'error' => '' );
		$failed = function ( $baseline, $reactivation, array $probes ) {
			return \AI_Site_Connector_Updater::health_failure( $baseline, $reactivation, '1.2.3', self::probe( $probes ), 0 );
		};

		$this->assertSame( '', $failed( $old, null, array( $up ) ), 'healthy update rolled back' );
		$this->assertSame( '', $failed( $old, null, array( $down, $up ) ), 'one dropped request rolled back' );
		$this->assertStringContainsString( 'http_500', $failed( $old, null, array( $down, $down ) ) );
		$this->assertStringContainsString( '1.2.2', $failed( $old, null, array( $old, $old ) ), 'old code still answering was accepted' );
		$this->assertStringContainsString( 'Plugin file does not exist', $failed( $old, 'Plugin file does not exist.', array() ) );
		// The loopback never worked on this host: no rollback on loopback evidence.
		$this->assertSame( '', $failed( $down, null, array( $down, $down ) ) );
	}

	/** @return array<string, array{0: bool, 1: bool, 2: string|null}> */
	public static function reactivations(): array {
		return array(
			'activated'                  => array( false, true, null ),
			'active despite output'      => array( true, true, null ),
			'refused'                    => array( true, false, 'TEST_FAKE_REASON' ),
			'inactive without any error' => array( false, false, 'WordPress did not activate the plugin.' ),
		);
	}

	/**
	 * R60QA-02: activate_plugin() returns unexpected_output after it activated
	 * the plugin; only an inactive plugin is a failed re-activation.
	 *
	 * @dataProvider reactivations
	 */
	public function test_reactivation_fails_only_when_the_plugin_is_inactive( bool $reported, bool $active, ?string $error ): void {
		WP_Mock::userFunction( 'is_plugin_active', array( 'return' => $active ) );
		$reported_error                              = $reported ? new \WP_Error( 'unexpected_output', 'TEST_FAKE_REASON' ) : null;
		\AI_Site_Connector_Plugin::$restore_result = $reported_error;
		try {
			$result = self::call( 'reactivate', array( 'active' => true, 'network' => false ) );
		} finally {
			\AI_Site_Connector_Plugin::$restore_result = null;
		}
		$this->assertSame( $error, $result['error'] );
		$this->assertSame( $active ? $reported_error : null, $result['notice'] );
	}

	/** @return array<string, array{0: string, 1: bool, 2: string, 3: string}> */
	public static function failed_updates(): array {
		return array(
			'folder untouched'           => array( 'none', true, 'update_reactivated', 'after the failed self-update to 2.0.0.' ),
			'folder in core temp backup' => array( 'moved', true, 'update_reactivated', 'after the failed self-update to 2.0.0.' ),
			'activation refused'         => array( 'none', false, 'update_reactivation_failed', 'WordPress did not activate the plugin.' ),
			'file missing'               => array( 'missing', true, 'update_reactivation_failed', 'files are missing or changed' ),
			'file changed'               => array( 'changed', true, 'update_reactivation_failed', 'files are missing or changed' ),
		);
	}

	/**
	 * R63QA-01: an upgrade that fails after the upgrader deactivated the
	 * plugin switches it back on, but only over the files it had before.
	 *
	 * @dataProvider failed_updates
	 */
	public function test_failed_update_reactivates_only_an_intact_plugin( string $damage, bool $activates, string $action, string $log ): void {
		require_once AI_SITE_CONNECTOR_DIR . 'includes/class-backup-manager.php';
		WP_Mock::userFunction( 'untrailingslashit', array( 'return' => static function ( $p ) { return rtrim( $p, '/' ); } ) );
		WP_Mock::userFunction( 'is_plugin_active', array( 'return' => $activates ) );
		WP_Mock::userFunction( 'wp_clean_plugins_cache', array( 'times' => 1, 'args' => array( false ) ) );
		$dir = sys_get_temp_dir() . '/asc-failed-' . uniqid();
		mkdir( $dir );
		file_put_contents( $dir . '/main.php', 'old' );
		file_put_contents( $dir . '/other.php', 'old' );
		$files    = \AI_Site_Connector_Backup_Manager::file_hashes( $dir );
		$upgrader = new class( $dir ) {
			private $dir;
			public function __construct( $dir ) {
				$this->dir = $dir;
			}
			public function restore_temp_backup() {
				if ( is_dir( $this->dir . '.aside' ) ) {
					rename( $this->dir . '.aside', $this->dir );
				}
			}
		};
		if ( 'moved' === $damage ) {
			rename( $dir, $dir . '.aside' );
		} elseif ( 'missing' === $damage ) {
			unlink( $dir . '/other.php' );
		} elseif ( 'changed' === $damage ) {
			file_put_contents( $dir . '/other.php', 'new' );
		}
		// A stray log file is no reason to leave the plugin off.
		file_put_contents( ( 'moved' === $damage ? $dir . '.aside' : $dir ) . '/error_log', 'x' );
		\AI_Site_Connector_Audit_Log::$recorded = array();
		try {
			$active = self::call( 'reactivate_after_failure', $upgrader, array( 'active' => true, 'network' => false ), $dir, $files, '2.0.0' );
			$rows = \AI_Site_Connector_Audit_Log::$recorded;
		} finally {
			\AI_Site_Connector_Audit_Log::$recorded = array();
			foreach ( array( $dir, $dir . '.aside' ) as $d ) {
				if ( is_dir( $d ) ) {
					array_map( 'unlink', (array) glob( $d . '/*' ) );
					rmdir( $d );
				}
			}
		}
		$this->assertSame( 'update_reactivated' === $action, $active );
		$this->assertSame( array( $action ), array_column( $rows, 0 ) );
		$this->assertStringContainsString( $log, $rows[0][1]['message'] );
	}

	/**
	 * R60QA-01: an automatic rollback that leaves the plugin inactive is a
	 * failure in the audit log and in the notice.
	 */
	public function test_auto_rollback_is_a_success_only_when_the_plugin_is_active(): void {
		$record = function ( $inactive ) {
			\AI_Site_Connector_Audit_Log::$recorded = array();
			$message                                = self::call( 'record_auto_rollback', '1.0.0', '2.0.0', 'http_500', $inactive );
			$rows                                   = \AI_Site_Connector_Audit_Log::$recorded;
			\AI_Site_Connector_Audit_Log::$recorded = array();
			$this->assertCount( 1, $rows );
			return array( $message, $rows[0][0], $rows[0][1]['message'] );
		};

		list( $message, $action ) = $record( null );
		$this->assertSame( 'update_auto_rollback', $action );
		$this->assertStringContainsString( 'v1.0.0 was restored automatically', $message );

		list( $message, $action, $log ) = $record( 'TEST_FAKE_REASON' );
		$this->assertSame( 'update_rollback_failed', $action );
		$this->assertStringContainsString( 'TEST_FAKE_REASON', $log );
		$this->assertStringContainsString( 'TEST_FAKE_REASON', $message );
		$this->assertStringContainsString( 'http_500', $message );
		$this->assertStringNotContainsString( 'restored automatically', $message );
	}

	/** A network activation can only be restored in the network admin. */
	public function test_inactive_plugin_lands_where_it_can_be_activated(): void {
		WP_Mock::userFunction( 'admin_url', array( 'return' => static function ( $path ) { return 'site:' . $path; } ) );
		WP_Mock::userFunction( 'network_admin_url', array( 'return' => static function ( $path ) { return 'network:' . $path; } ) );
		$path = 'plugins.php?plugin_status=inactive&s=ai-site-connector';
		$this->assertSame( 'site:' . $path, self::call( 'inactive_plugins_url', array( 'active' => true, 'network' => false ) ) );
		$this->assertSame( 'network:' . $path, self::call( 'inactive_plugins_url', array( 'active' => true, 'network' => true ) ) );
	}

	/* ------------------------------------------------- R61UX-01, R61UX-02 */

	/** Run "Update now" up to its redirect. @return array{0: array, 1: array} Notice and audit rows. */
	private function run_update(): array {
		require_once AI_SITE_CONNECTOR_DIR . 'includes/class-admin-page.php';
		require_once AI_SITE_CONNECTOR_DIR . 'includes/class-backup-manager.php';
		$this->flash = array();
		foreach ( array( 'current_user_can' => true, 'check_admin_referer' => 1, 'is_multisite' => false, 'get_current_user_id' => 1, 'admin_url' => 'admin', 'add_query_arg' => 'tab', 'human_time_diff' => '25 mins' ) as $name => $value ) {
			WP_Mock::userFunction( $name, array( 'return' => $value ) );
		}
		WP_Mock::userFunction( 'set_transient', array( 'return' => function ( $key, $data ) { $this->flash = $data; return true; } ) );
		WP_Mock::userFunction( 'wp_safe_redirect', array( 'return' => static function () { throw new \RuntimeException( 'redirect' ); } ) );
		\AI_Site_Connector_Audit_Log::$recorded = array();
		try {
			\AI_Site_Connector_Updater::handle_run_update();
			$this->fail( 'handler did not redirect' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirect', $e->getMessage() );
		} finally {
			\AI_Site_Connector_Backup_Manager::release_lock();
			$rows                                   = \AI_Site_Connector_Audit_Log::$recorded;
			\AI_Site_Connector_Audit_Log::$recorded = array();
		}
		return array( $this->flash, $rows );
	}

	public function test_update_now_reports_a_failed_lookup_instead_of_latest_version(): void {
		// GitHub cannot be reached.
		list( $flash, $rows ) = $this->run_update();
		$this->assertSame( 'error', $flash['type'] );
		$this->assertStringStartsWith( 'The update check failed. ', $flash['msg'] );
		$this->assertSame( array( 'update_failed' ), array_column( $rows, 0 ) );
		$this->assertStringContainsString( 'Code: http_error.', $rows[0][1]['message'] );

		// Every release is held back by the rollout settings: nothing is broken.
		$this->transient      = array( 'error' => 'no_valid_release', 'retry_at' => time() + 60 );
		list( $flash, $rows ) = $this->run_update();
		$this->assertSame( 'info', $flash['type'] );
		$this->assertStringNotContainsString( 'latest version', $flash['msg'] );
		$this->assertSame( array( 'update_failed' ), array_column( $rows, 0 ) );
	}

	public function test_update_now_says_latest_version_for_a_release_that_was_read(): void {
		$this->transient = array( 'version' => AI_SITE_CONNECTOR_VERSION, 'policy' => self::call( 'policy_key' ) );
		list( $flash, $rows ) = $this->run_update();
		$this->assertSame( 'success', $flash['type'] );
		$this->assertStringContainsString( 'already on the latest version', $flash['msg'] );
		$this->assertSame( array(), $rows );
	}

	public function test_update_now_during_another_swap_only_says_so(): void {
		require_once AI_SITE_CONNECTOR_DIR . 'includes/class-backup-manager.php';
		\WP_Upgrader::$locks = array( \AI_Site_Connector_Backup_Manager::LOCK => 1 );
		try {
			list( $flash, $rows ) = $this->run_update();
		} finally {
			\WP_Upgrader::$locks = array();
		}
		$this->assertSame( array( 'msg' => \AI_Site_Connector_Backup_Manager::busy_message(), 'type' => 'info' ), $flash );
		$this->assertSame( array(), $rows );
		$this->assertSame( array(), $this->requests, 'GitHub was called' );
	}

	/* ----------------------------------------------- OPS-01 release signing */

	private function signed_package( $contents ) {
		if ( ! function_exists( 'sodium_crypto_sign_keypair' ) ) {
			$this->markTestSkipped( 'sodium is not available' );
		}
		$pair = sodium_crypto_sign_keypair();
		$file = tempnam( sys_get_temp_dir(), 'asc-ut-' );
		file_put_contents( $file, $contents );
		$this->temp_files[] = $file;
		return array(
			'file' => $file,
			'key'  => bin2hex( sodium_crypto_sign_publickey( $pair ) ),
			'sig'  => bin2hex( sodium_crypto_sign_detached( $contents, sodium_crypto_sign_secretkey( $pair ) ) ),
		);
	}

	public function test_no_pinned_key_means_no_signature_is_required(): void {
		$this->assertSame( array(), \AI_Site_Connector_Updater::signing_keys(), 'a key is pinned: update this test and the release checklist' );
		$this->assertTrue( \AI_Site_Connector_Updater::verify_release_signature( __FILE__, self::ZIP, array(), array() ) );
		$this->assertSame( array(), $this->requests );
	}

	public function test_signature_from_the_release_must_match_a_pinned_key(): void {
		$p = $this->signed_package( 'PK signed release zip' );
		$this->respond( self::ZIP . '.sig', 200, $p['sig'] . "\n" );
		$this->assertTrue( \AI_Site_Connector_Updater::verify_release_signature( $p['file'], self::ZIP, array(), array( $p['key'] ) ) );
		$this->assertSame( array( self::ZIP . '.sig' ), array_column( $this->requests, 0 ) );

		// Signed by another key (a release published without the private key).
		$other = $this->signed_package( 'PK signed release zip' );
		$this->respond( self::ZIP . '.sig', 200, $other['sig'] );
		$result = \AI_Site_Connector_Updater::verify_release_signature( $p['file'], self::ZIP, array(), array( $p['key'] ) );
		$this->assertSame( 'ai_site_connector_signature_mismatch', $result->get_error_code() );

		// Same key, different bytes.
		file_put_contents( $p['file'], 'PK tampered' );
		$this->respond( self::ZIP . '.sig', 200, $p['sig'] );
		$result = \AI_Site_Connector_Updater::verify_release_signature( $p['file'], self::ZIP, array(), array( $p['key'] ) );
		$this->assertSame( 'ai_site_connector_signature_mismatch', $result->get_error_code() );
	}

	public function test_missing_or_malformed_signature_fails_closed_once_a_key_is_pinned(): void {
		$p = $this->signed_package( 'PK signed release zip' );
		$this->assertSame( 'ai_site_connector_signature_missing', \AI_Site_Connector_Updater::verify_release_signature( $p['file'], self::ZIP, array(), array( $p['key'] ) )->get_error_code() );
		$this->respond( self::ZIP . '.sig', 200, 'not hex !!' );
		$this->assertSame( 'ai_site_connector_signature_invalid', \AI_Site_Connector_Updater::verify_release_signature( $p['file'], self::ZIP, array(), array( $p['key'] ) )->get_error_code() );
		// A local package can only be checked with a signature known up front.
		$this->assertSame( 'ai_site_connector_signature_missing', \AI_Site_Connector_Updater::verify_release_signature( $p['file'], $p['file'], array(), array( $p['key'] ) )->get_error_code() );
		$this->assertTrue( \AI_Site_Connector_Updater::verify_release_signature( $p['file'], $p['file'], array( 'signature' => $p['sig'] ), array( $p['key'] ) ) );
	}

	public function test_parse_release_records_the_signature_asset(): void {
		$release             = self::release();
		$release['assets'][] = array(
			'name'                 => 'ai-site-connector-v1.2.3.zip.sig',
			'browser_download_url' => self::ZIP . '.sig',
		);
		$this->assertSame( self::ZIP . '.sig', self::call( 'parse_release', $release )['sig_url'] );
		$this->assertSame( '', self::call( 'parse_release', self::release() )['sig_url'] );
	}

	public function test_cache_written_before_rollout_settings_is_still_used(): void {
		// Shape written by 0.15.0 and by tests/zip-upgrade-smoke.sh: no policy key.
		$this->transient = self::call( 'parse_release', self::release() );
		unset( $this->transient['policy'] );
		$this->assertSame( '1.2.3', self::call( 'get_remote_release' )['version'] );
		$this->assertSame( array(), $this->requests, 'a valid cache from the previous version was refetched' );

		// A cache stamped with other settings is refetched.
		$this->transient['policy'] = 'stale';
		$this->respond( self::LATEST, 200, array( self::release() ) );
		$this->respond( self::README, 200, self::readme() );
		self::call( 'get_remote_release' );
		$this->assertSame( self::LATEST, $this->requests[0][0] );
	}

	/* -------- Review D1: admin path ignores the rollout policy of the cache */

	public function test_review_d1_admin_page_load_does_not_offer_a_release_chosen_under_other_rollout_settings(): void {
		// A release cached before the operator set AI_SITE_CONNECTOR_UPDATE_PIN /
		// MIN_AGE_HOURS (stamped with another policy). get_remote_release()
		// refetches such a cache; the wp-admin path of inject_update() and the
		// Updates card must not keep offering it for up to TRANSIENT_TTL.
		$this->context['admin']    = true;
		$this->transient           = self::call( 'parse_release', self::release() );
		$this->transient['policy'] = 'chosen-under-other-settings';

		$transient = \AI_Site_Connector_Updater::inject_update( (object) array( 'response' => array() ) );
		$this->assertSame( array(), $this->requests, 'GitHub was called while a wp-admin page rendered' );
		$this->assertArrayNotHasKey( AI_SITE_CONNECTOR_BASENAME, $transient->response, 'a release chosen under other rollout settings (e.g. outside a newly set pin) is still offered in wp-admin' );
		$this->assertFalse( \AI_Site_Connector_Updater::update_available(), 'the Updates card still reports the out-of-policy release as available' );
	}

	/* -------- Review r2 D2: a policy-mismatched cache never queues the refetch */

	public function test_review_r2_d2_policy_mismatched_cache_queues_a_background_check(): void {
		// The cache was written under other rollout settings, or by the
		// previously installed version (policy_key() includes the version, so
		// every update through Dashboard -> Updates / wp plugin update leaves
		// such a cache). cached_release() now ignores it, so the Updates card
		// says "Not checked yet" and inject_update() asks for a background
		// check -- which schedule_background_check() refuses because the
		// transient still holds a version. Nothing refreshes until the 6h TTL
		// or the daily cron.
		$this->context['admin']    = true;
		$this->transient           = self::call( 'parse_release', self::release() );
		$this->transient['policy'] = 'chosen-by-the-previous-version-or-settings';

		\AI_Site_Connector_Updater::inject_update( (object) array( 'response' => array() ) );
		$this->assertNull( \AI_Site_Connector_Updater::cached_release(), 'precondition: the mismatched cache is ignored' );
		$this->assertSame( array( \AI_Site_Connector_Updater::CRON_HOOK ), $this->scheduled, 'no background check queued for a cache the updater itself ignores' );
		$this->assertTrue( \AI_Site_Connector_Updater::schedule_background_check(), 'Updates card: no check queued, card stays "Not checked yet"' );
	}

	/* ------------------------------------- QA-24 secondary rate limits + Retry-After */

	public function test_secondary_rate_limits_and_429_are_reported_as_rate_limited(): void {
		$cases = array(
			'429 without headers'           => array( 429, '{}', array() ),
			'429 with Retry-After'          => array( 429, '{}', array( 'retry-after' => '60' ) ),
			'403 with Retry-After'          => array( 403, '{}', array( 'retry-after' => '120', 'x-ratelimit-remaining' => '4000' ) ),
			'403 secondary limit message'   => array( 403, '{"message":"You have exceeded a secondary rate limit."}', array( 'x-ratelimit-remaining' => '4000' ) ),
		);
		foreach ( $cases as $label => $r ) {
			$this->respond( self::LATEST, $r[0], $r[1], $r[2] );
			$result = self::call( 'fetch_from_github', false );
			$this->assertInstanceOf( \WP_Error::class, $result, $label );
			$this->assertSame( 'rate_limited', $result->get_error_code(), $label );
		}
		// A plain 403 (no limit signal) stays a generic HTTP error.
		$this->respond( self::LATEST, 403, '{"message":"Forbidden"}', array( 'x-ratelimit-remaining' => '4000' ) );
		$this->assertSame( 'http_403', self::call( 'fetch_from_github', false )->get_error_code() );
	}

	public function test_rate_limit_error_is_cached_until_github_allows_requests_again(): void {
		$now   = time();
		$cases = array(
			'Retry-After seconds'      => array( 429, array( 'retry-after' => '7200' ), 7200 ),
			'Retry-After below floor'  => array( 429, array( 'retry-after' => '10' ), \AI_Site_Connector_Updater::ERROR_TTL ),
			'Retry-After above cap'    => array( 403, array( 'retry-after' => '999999' ), \AI_Site_Connector_Updater::TRANSIENT_TTL ),
			'Retry-After HTTP-date'    => array( 429, array( 'retry-after' => gmdate( 'D, d M Y H:i:s', $now + 5400 ) . ' GMT' ), 5400 ),
			'primary limit reset time' => array( 403, array( 'x-ratelimit-remaining' => '0', 'x-ratelimit-reset' => (string) ( $now + 3000 ) ), 3000 ),
			'no hint'                  => array( 429, array(), \AI_Site_Connector_Updater::ERROR_TTL ),
		);
		foreach ( $cases as $label => $c ) {
			$this->transient = false;
			$this->stored    = array();
			$this->respond( self::LATEST, $c[0], '{}', $c[1] );
			$this->assertFalse( self::call( 'get_remote_release' ), $label );
			$this->assertSame( 'rate_limited', $this->stored[0][1]['error'], $label );
			$this->assertEqualsWithDelta( $c[2], $this->stored[0][2], 5, $label );
		}

		// Other failures keep the fixed ERROR_TTL.
		$this->transient = false;
		$this->stored    = array();
		$this->respond( self::LATEST, 500, '', array( 'retry-after' => '7200' ) );
		self::call( 'get_remote_release' );
		$this->assertSame( \AI_Site_Connector_Updater::ERROR_TTL, $this->stored[0][2] );
	}

	/* -------------------------------------------- QA-25 multibyte truncation */

	public function test_release_teaser_never_splits_a_multibyte_character(): void {
		WP_Mock::userFunction(
			'wp_strip_all_tags',
			array(
				'return' => function ( $s ) {
					return strip_tags( $s );
				},
			)
		);
		$body   = str_repeat( 'a', 279 ) . str_repeat( 'é', 5 );
		$teaser = self::call( 'release_teaser', $body );
		$this->assertTrue( mb_check_encoding( $teaser, 'UTF-8' ), 'teaser is not valid UTF-8' );
		$this->assertSame( str_repeat( 'a', 279 ) . 'é…', $teaser );
		$this->assertSame( 'Short notes', self::call( 'release_teaser', "<p>Short\n\n notes</p>" ) );
	}

	public function test_withdrawn_reason_never_splits_a_multibyte_character(): void {
		$reason = self::call( 'withdrawn_reason', array( 'body' => 'ai-site-connector: withdrawn ' . str_repeat( 'b', 199 ) . 'ü broken' ) );
		$this->assertTrue( mb_check_encoding( $reason, 'UTF-8' ), 'reason is not valid UTF-8' );
		$this->assertSame( str_repeat( 'b', 199 ) . 'ü', $reason );
	}

	public function test_translator_comments_match_the_placeholders_that_follow(): void {
		$src = (string) file_get_contents( AI_SITE_CONNECTOR_DIR . 'includes/class-updater.php' );
		preg_match_all( "#/\\* translators: (.*?)\\*/\\s*[^']*'((?:[^'\\\\]|\\\\.)*)'#s", $src, $m, PREG_SET_ORDER );
		$this->assertNotEmpty( $m );
		foreach ( $m as $hit ) {
			preg_match_all( '/%(\d)\$/', $hit[2], $numbered );
			preg_match_all( '/(\d):/', $hit[1], $described );
			$numbered  = array_values( array_unique( $numbered[1] ) );
			$described = array_values( array_unique( $described[1] ) );
			sort( $numbered );
			sort( $described );
			$this->assertSame( $numbered, $described, 'translators comment does not describe: ' . $hit[2] );
		}
	}

	/* --------------------------------------------- QA-26 plugin info defaults */

	public function test_plugin_info_falls_back_to_the_installed_readme_not_stale_defaults(): void {
		foreach ( array( 'wpautop', 'wp_kses_post' ) as $fn ) {
			WP_Mock::userFunction(
				$fn,
				array(
					'return' => function ( $s ) {
						return (string) $s;
					},
				)
			);
		}
		$readme = (string) file_get_contents( AI_SITE_CONNECTOR_DIR . 'readme.txt' );
		$this->assertSame( 1, preg_match( '/^Tested up to:\s*(\S+)/m', $readme, $tested ) );
		$this->assertSame( 1, preg_match( '/^Requires at least:\s*(\S+)/m', $readme, $requires ) );
		$this->assertSame( 1, preg_match( '/^Requires PHP:\s*(\S+)/m', $readme, $php ) );

		$remote = self::call( 'parse_release', self::release() );
		$info   = self::call( 'build_plugin_info', $remote );
		$this->assertSame( $tested[1], $info->tested );
		$this->assertSame( $requires[1], $info->requires );
		$this->assertSame( $php[1], $info->requires_php );

		// With the readme unreadable, "tested" is left empty rather than a hard-coded old version.
		$src = (string) file_get_contents( AI_SITE_CONNECTOR_DIR . 'includes/class-updater.php' );
		$this->assertSame( 1, preg_match( "/->tested\s*=.*readme_field\(\s*'tested_up_to',\s*'([^']*)'\s*\)/", $src, $default ) );
		$this->assertSame( '', $default[1] );
	}

	/* ---------------------------------------- OPS-20 no in-request wp_update_plugins */

	public function test_run_update_does_not_recheck_every_plugin_in_the_request(): void {
		$src = (string) file_get_contents( AI_SITE_CONNECTOR_DIR . 'includes/class-updater.php' );
		$this->assertSame( 1, preg_match( '/function handle_run_update\(\)\s*\{(.*?)\n\t\}/s', $src, $m ) );
		$this->assertStringNotContainsString( 'wp_update_plugins(', $m[1] );
		$this->assertStringNotContainsString( "delete_site_transient( 'update_plugins' )", $m[1] );
		$this->assertStringContainsString( 'self::prime_update_transient()', $m[1] );
	}

	public function test_prime_update_transient_adds_this_offer_and_keeps_other_plugins(): void {
		WP_Mock::userFunction( 'wp_update_plugins', array( 'times' => 0 ) );
		$this->context['admin'] = true;
		$this->transient        = self::call( 'parse_release', self::release() );
		$this->transient['policy'] = self::call( 'policy_key' );

		$other                = (object) array( 'package' => 'https://downloads.wordpress.org/plugin/hello-dolly.zip' );
		$this->update_plugins = (object) array(
			'last_checked' => 1234,
			'response'     => array( 'hello-dolly/hello.php' => $other ),
			'checked'      => array( 'hello-dolly/hello.php' => '1.7' ),
		);
		self::call( 'prime_update_transient' );
		$this->assertSame( array(), $this->requests, 'GitHub was called' );
		$this->assertSame( $other, $this->update_plugins->response['hello-dolly/hello.php'], 'another plugin\'s offer was lost' );
		$this->assertSame( 1234, $this->update_plugins->last_checked );
		$this->assertSame( self::ZIP, $this->update_plugins->response[ AI_SITE_CONNECTOR_BASENAME ]->package );

		// No transient yet: one is created that still lets WordPress run its own check.
		$this->update_plugins = false;
		self::call( 'prime_update_transient' );
		$this->assertSame( 0, $this->update_plugins->last_checked );
		$this->assertSame( self::ZIP, $this->update_plugins->response[ AI_SITE_CONNECTOR_BASENAME ]->package );
	}

	/* ---------------------------------------------------------------- R15-02 */

	/**
	 * The "requires PHP / WordPress" refusal is translated for the admin
	 * notice but stored in English in the audit row and webhooks.
	 */
	public function test_incompatibility_keeps_an_english_audit_message(): void {
		WP_Mock::userFunction( '__', array( 'return' => static function ( $s ) { return '[fr] ' . $s; } ) );
		WP_Mock::userFunction( 'get_bloginfo', array( 'return' => '6.0' ) );

		$php = self::call( 'incompatibility', array( 'version' => '9.9.9', 'requires_php' => '99.0', 'requires' => '' ) );
		$this->assertStringStartsWith( '[fr] AI Site Connector 9.9.9 requires PHP 99.0', $php['message'] );
		$this->assertSame( 'AI Site Connector 9.9.9 requires PHP 99.0; this site runs PHP ' . PHP_VERSION . '. The update was not installed.', $php['log'] );

		$wp = self::call( 'incompatibility', array( 'version' => '9.9.9', 'requires_php' => '', 'requires' => '99.0' ) );
		$this->assertStringStartsWith( '[fr] ', $wp['message'] );
		$this->assertSame( 'AI Site Connector 9.9.9 requires WordPress 99.0; this site runs WordPress 6.0. The update was not installed.', $wp['log'] );

		$this->assertNull( self::call( 'incompatibility', array( 'version' => '9.9.9', 'requires_php' => '', 'requires' => '' ) ) );
	}

	/* --------------------------------------------------------------- R19UX-03 */

	/**
	 * A failed check used to cache only the code: the transport error text
	 * and the time the cached failure expires were dropped.
	 */
	public function test_failed_check_caches_the_transport_error_and_retry_time(): void {
		unset( $this->responses[ self::LATEST ] );
		$before = time();
		$this->assertFalse( self::call( 'get_remote_release' ) );
		$cached = $this->stored[0][1];
		$this->assertSame( 'http_error', $cached['error'] );
		$this->assertSame( 'no fake response for ' . self::LATEST, $cached['detail'] );
		$this->assertGreaterThanOrEqual( $before + \AI_Site_Connector_Updater::ERROR_TTL, $cached['retry_at'] );
		$this->assertLessThanOrEqual( time() + \AI_Site_Connector_Updater::ERROR_TTL, $cached['retry_at'] );

		// A rate limit is kept until GitHub allows requests again.
		$this->transient = false;
		$this->stored    = array();
		$this->respond( self::LATEST, 429, '{}', array( 'retry-after' => '3600' ) );
		$this->assertFalse( self::call( 'get_remote_release' ) );
		$this->assertSame( 'rate_limited', $this->stored[0][1]['error'] );
		$this->assertSame( '', $this->stored[0][1]['detail'] );
		$this->assertGreaterThanOrEqual( $before + 3600, $this->stored[0][1]['retry_at'] );
	}

	public function test_describe_error_explains_each_known_code(): void {
		WP_Mock::userFunction( 'human_time_diff', array( 'return' => '25 mins' ) );
		$none = array( 'prerelease' => false, 'pin' => '', 'min_age_hours' => 0 );
		$say  = static function ( array $error, ?array $policy = null ) use ( $none ) {
			return \AI_Site_Connector_Updater::describe_error( $error, $policy ?? $none );
		};

		$pin = $say( array( 'error' => 'invalid_update_pin' ) );
		$this->assertStringContainsString( 'AI_SITE_CONNECTOR_UPDATE_PIN', $pin['message'] );
		$this->assertStringContainsString( 'wp-config.php', $pin['message'] );
		$this->assertFalse( $pin['neutral'] );

		$http = $say( array( 'error' => 'http_error', 'detail' => 'cURL error 28: Operation timed out' ) );
		$this->assertSame( 'Could not connect to GitHub: cURL error 28: Operation timed out', $http['message'] );
		$this->assertSame( 'Could not connect to GitHub.', $say( array( 'error' => 'http_error' ) )['message'] );

		$this->assertStringContainsString( 'rate limit', $say( array( 'error' => 'rate_limited' ) )['message'] );
		$this->assertSame( 'GitHub answered with HTTP status 503.', $say( array( 'error' => 'http_503' ) )['message'] );
		$this->assertStringContainsString( '(no_release_zip)', $say( array( 'error' => 'no_release_zip' ) )['message'] );
		$this->assertSame( 'The update check failed (something_new).', $say( array( 'error' => 'something_new' ) )['message'] );

		// No release under the rollout settings is not a failure.
		$held = $say( array( 'error' => 'no_valid_release' ), array( 'prerelease' => false, 'pin' => '0.15', 'min_age_hours' => 48 ) );
		$this->assertTrue( $held['neutral'] );
		$this->assertStringContainsString( 'AI_SITE_CONNECTOR_UPDATE_PIN, AI_SITE_CONNECTOR_UPDATE_MIN_AGE_HOURS', $held['message'] );
		$this->assertStringContainsString( 'This is not an error.', $held['message'] );
		$soak = $say( array( 'error' => 'no_valid_release' ), array( 'prerelease' => false, 'pin' => '', 'min_age_hours' => 24 ) );
		$this->assertStringNotContainsString( 'AI_SITE_CONNECTOR_UPDATE_PIN', $soak['message'] );
		$plain = $say( array( 'error' => 'no_valid_release' ) );
		$this->assertTrue( $plain['neutral'] );
		$this->assertStringNotContainsString( 'AI_SITE_CONNECTOR_', $plain['message'] );

		// When the cached result expires.
		$this->assertSame( 'Automatic checks resume in about 25 mins.', $say( array( 'error' => 'http_500', 'retry_at' => time() + 1500 ) )['retry'] );
		$this->assertSame( '', $say( array( 'error' => 'http_500', 'retry_at' => time() - 1 ) )['retry'] );
		$this->assertSame( '', $say( array( 'error' => 'http_500' ) )['retry'], 'a cache written before R19UX-03 has no retry time' );
	}

	public function test_plugins_row_explains_a_failed_check(): void {
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
		WP_Mock::userFunction( 'esc_html__', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'esc_url', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'self_admin_url', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'human_time_diff', array( 'return' => '20 mins' ) );
		$this->transient = array(
			'error'    => 'http_error',
			'detail'   => 'cURL error 6: Could not resolve host',
			'retry_at' => time() + 1200,
		);
		$meta = \AI_Site_Connector_Updater::plugin_row_meta( array(), AI_SITE_CONNECTOR_BASENAME );
		$this->assertSame( 'Update check failed: Could not connect to GitHub: cURL error 6: Could not resolve host Automatic checks resume in about 20 mins.', $meta[0] );
	}

	public function test_plugins_row_github_release_link_announces_new_tab(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
		WP_Mock::userFunction( 'esc_html__', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'esc_url', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'self_admin_url', array( 'return_arg' => 0 ) );
		$this->transient = array(
			'version'  => '99.0.0',
			'html_url' => 'https://github.com/tyhallcsu/ai-site-connector/releases/tag/v99.0.0',
		);
		$meta = \AI_Site_Connector_Updater::plugin_row_meta( array(), AI_SITE_CONNECTOR_BASENAME );
		$link = end( $meta );
		$this->assertStringContainsString( 'GitHub release', $link );
		$this->assertStringContainsString( 'rel="noopener noreferrer"', $link );
		$this->assertStringContainsString( \AI_Site_Connector_Admin_Page::new_tab_cue() . '</a>', $link, 'R30UX-02: the new-tab cue must sit inside the link' );
	}

	public function test_transport_error_text_is_cut_on_a_character_boundary(): void {
		$this->responses[ self::LATEST ] = new \WP_Error( 'http_request_failed', str_repeat( 'a', 199 ) . 'éé tail' );
		self::call( 'get_remote_release' );
		$detail = $this->stored[0][1]['detail'];
		$this->assertTrue( mb_check_encoding( $detail, 'UTF-8' ), 'the cut split a multibyte character' );
		$this->assertSame( 200, mb_strlen( $detail, 'UTF-8' ) );
	}
}
