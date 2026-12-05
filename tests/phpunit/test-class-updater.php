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

class UpdaterTest extends TestCase {

	const DL = 'https://github.com/tyhallcsu/ai-site-connector/releases/download/';

	/** @var array<string, array> URL => fake response. */
	private $responses = array();

	/** @var array<int, array{0:string,1:array}> Recorded requests. */
	private $requests = array();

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
		$this->respond( \AI_Site_Connector_Updater::API_BASE . 'releases/latest', 200, array( 'tag_name' => 'v1.0.0' ) );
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
}
