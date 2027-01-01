<?php
/**
 * Unit tests for AI_Site_Connector_Link_Scanner site-context caching (PERF-13).
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class LinkScannerTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-link-scanner.php';
		$this->set_static( 'cache', array() );
		$this->set_static( 'context', null );
		$this->set_static( 'scanning', false );
	}

	protected function tearDown(): void {
		$this->set_static( 'cache', array() );
		$this->set_static( 'context', null );
		$this->set_static( 'scanning', false );
		WP_Mock::tearDown();
	}

	private function set_static( string $name, $value ): void {
		$prop = new \ReflectionProperty( \AI_Site_Connector_Link_Scanner::class, $name );
		if ( PHP_VERSION_ID < 80100 ) {
			$prop->setAccessible( true );
		}
		$prop->setValue( null, $value );
	}

	/**
	 * Mocks the site-wide lookups resolve() needs for a path that matches
	 * nothing, expecting each to run $times times.
	 */
	private function mock_site( int $times, ?array $uploads = null ): void {
		WP_Mock::userFunction(
			'wp_upload_dir',
			array(
				'times'  => $times,
				'args'   => array( null, false ),
				'return' => null !== $uploads ? $uploads : array(
					'baseurl' => 'https://example.com/wp-content/uploads',
					'basedir' => __DIR__,
				),
			)
		);
		WP_Mock::userFunction(
			'get_post_types',
			array(
				'times'  => $times,
				'return' => array(
					'post'    => (object) array( 'name' => 'post' ),
					'product' => (object) array( 'name' => 'product' ),
				),
			)
		);
		WP_Mock::userFunction(
			'get_post_type_archive_link',
			array(
				'times'  => $times * 2,
				'return' => static function ( $name ) {
					return 'product' === $name ? 'https://example.com/shop/' : false;
				},
			)
		);
		WP_Mock::userFunction(
			'get_taxonomies',
			array(
				'times'  => $times,
				'return' => array(
					'category' => (object) array(
						'name'    => 'category',
						'rewrite' => array( 'slug' => 'category' ),
					),
				),
			)
		);
		WP_Mock::userFunction(
			'trailingslashit',
			array(
				'return' => static function ( $s ) {
					return rtrim( (string) $s, '/' ) . '/';
				},
			)
		);
		WP_Mock::userFunction( 'url_to_postid', array( 'return' => 0 ) );
	}

	/**
	 * PERF-13: a scan resolving many distinct unresolved links builds the
	 * uploads / post-type / taxonomy context once, not once per link.
	 */
	public function test_context_is_built_once_per_scan(): void {
		$this->mock_site( 1 );
		$this->set_static( 'scanning', true );

		for ( $i = 0; $i < 5; $i++ ) {
			$res = \AI_Site_Connector_Link_Scanner::classify( '/asc-missing-' . $i . '/' );
			$this->assertSame( 'broken', $res['status'] );
			$this->assertSame( 'not_found', $res['reason'] );
		}
		$this->assertSame( 'ok', \AI_Site_Connector_Link_Scanner::classify( '/shop/' )['status'], 'cached archive list still matches' );
	}

	/**
	 * Outside a scan, classify() reads the current site state on every call
	 * so a changed permalink structure is never served stale.
	 */
	public function test_direct_classify_outside_a_scan_is_not_cached(): void {
		$this->mock_site( 2 );

		$this->assertSame( 'broken', \AI_Site_Connector_Link_Scanner::classify( '/asc-missing-a/' )['status'] );
		$this->assertSame( 'broken', \AI_Site_Connector_Link_Scanner::classify( '/asc-missing-b/' )['status'] );
	}

	/**
	 * HOTFIX-72b: an upload_dir filter that drops basedir must not make
	 * realpath('') resolve the uploads base to the working directory, which
	 * would report any file there as an existing upload.
	 */
	public function test_missing_upload_basedir_rejects_upload_links(): void {
		$this->mock_site( 1, array( 'baseurl' => 'https://example.com/wp-content/uploads' ) );

		$res = \AI_Site_Connector_Link_Scanner::classify( '/wp-content/uploads/' . basename( __FILE__ ) );
		$this->assertSame( 'invalid', $res['status'] );
		$this->assertSame( 'bad_upload_path', $res['reason'] );
	}

	private function mock_strip_tags(): void {
		WP_Mock::userFunction(
			'wp_strip_all_tags',
			array(
				'return' => static function ( $s ) {
					return trim( strip_tags( (string) $s ) );
				},
			)
		);
	}

	/**
	 * R62QA-04: the search for </a stops at the link text limit, so unclosed
	 * anchors do not each read to the end of a long post.
	 */
	public function test_unclosed_anchors_do_not_scan_the_whole_post(): void {
		$this->mock_strip_tags();
		$html  = str_repeat( '<a href="/u">x', 3000 ) . str_repeat( '</', 400000 );
		$start = microtime( true );
		$links = \AI_Site_Connector_Link_Scanner::extract_links( $html );
		$took  = microtime( true ) - $start;
		$this->assertCount( 3000, $links );
		$this->assertSame( 'x', $links[0]['text'] );
		$this->assertLessThan( 2.0, $took );
	}

	/** R62QA-04: link text still ends at </a, the next anchor or 4000 bytes. */
	public function test_link_text_boundaries(): void {
		$this->mock_strip_tags();
		$text = static function ( $html ) {
			return array_column( \AI_Site_Connector_Link_Scanner::extract_links( $html ), 'text' );
		};
		$this->assertSame( array( 'one', 'two' ), $text( '<a href="/1">one</A> gap <a href="/2">two</a> tail' ) );
		$this->assertSame( array( 'one', 'two' ), $text( '<a href="/1">one<a href="/2">two</a>' ) );
		$this->assertSame( array( 'open' ), $text( '<a href="/1">open' ) );
		// </a straddles the 4000-byte limit, or starts right at it.
		foreach ( array( 3997, 3998, 3999, 4000 ) as $pad ) {
			$this->assertSame( array( 'end' ), $text( '<a href="/1">' . str_repeat( ' ', $pad - 3 ) . 'end</a> after' ), (string) $pad );
		}
		$this->assertSame( array( '' ), $text( '<a href="/1">' . str_repeat( ' ', 4000 ) . 'past</a>' ) );
	}
}
