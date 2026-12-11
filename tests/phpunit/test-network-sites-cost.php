<?php
/**
 * R5API-08: wp_network_sites fetches WP_Site objects in one get_sites()
 * call (cache primed) and switches to each blog once per row, instead of
 * fields=ids plus get_site/get_blog_details/get_home_url/get_rest_url x2/
 * get_blog_option per row, each of which switched blogs on its own.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class NetworkSitesCostTest extends TestCase {

	/** @var int Blog the request runs on; switch_to_blog() changes it. */
	private $blog = 1;

	/** @var int[] */
	private $switches = array();

	/** @var array[] get_sites() argument lists. */
	private $queries = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-network.php';
		$this->blog     = 1;
		$this->switches = array();
		$this->queries  = array();

		$GLOBALS['wpdb'] = new class() {
			public function get_blog_prefix( $id ) {
				return 1 === (int) $id ? 'wp_' : 'wp_' . (int) $id . '_';
			}
		};

		$self  = $this;
		$sites = array(
			$this->site( 1 ),
			$this->site( 2 ),
			$this->site( 3 ),
		);
		WP_Mock::userFunction( 'is_multisite', array( 'return' => true ) );
		WP_Mock::userFunction( 'is_super_admin', array( 'return' => true ) );
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => 9 ) );
		WP_Mock::userFunction(
			'get_current_blog_id',
			array(
				'return' => static function () use ( $self ) {
					return $self->current();
				},
			)
		);
		WP_Mock::userFunction(
			'get_sites',
			array(
				'return' => static function ( $args ) use ( $self, $sites ) {
					$self->record_query( $args );
					if ( ! empty( $args['count'] ) ) {
						return count( $sites );
					}
					return $sites;
				},
			)
		);
		WP_Mock::userFunction(
			'switch_to_blog',
			array(
				'return' => static function ( $id ) use ( $self ) {
					$self->switch_to( (int) $id );
					return true;
				},
			)
		);
		WP_Mock::userFunction(
			'restore_current_blog',
			array(
				'return' => static function () use ( $self ) {
					$self->switch_to( 0 );
					return true;
				},
			)
		);
		// Inside the row's switch these all see the switched blog.
		WP_Mock::userFunction(
			'get_option',
			array(
				'return' => static function ( $key, $default = false ) use ( $self ) {
					return 'blogname' === $key ? 'Site ' . $self->current() : $default;
				},
			)
		);
		WP_Mock::userFunction(
			'get_home_url',
			array(
				'return' => static function ( $id, $path = '' ) {
					return 'https://example.test/s' . (int) $id . $path;
				},
			)
		);
		WP_Mock::userFunction(
			'get_rest_url',
			array(
				'return' => static function ( $id = null, $path = '' ) {
					return 'https://example.test/s' . (int) $id . '/wp-json/' . $path;
				},
			)
		);
		WP_Mock::userFunction( 'get_site_option', array( 'return' => array( 'ai-site-connector/ai-site-connector.php' => 1 ) ) );
		WP_Mock::userFunction( 'is_user_member_of_blog', array( 'return' => true ) );
		WP_Mock::userFunction( 'get_user_meta', array( 'return' => array( 'administrator' => true ) ) );
		// Neither per-row lookup is needed any more.
		WP_Mock::userFunction( 'get_blog_details', array( 'times' => 0 ) );
		WP_Mock::userFunction( 'get_site', array( 'times' => 0 ) );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		WP_Mock::tearDown();
	}

	public function current(): int {
		return $this->blog;
	}

	public function switch_to( int $id ): void {
		if ( $id > 0 ) {
			$this->switches[] = $id;
			$this->blog       = $id;
		} else {
			$this->blog = 1;
		}
	}

	public function record_query( array $args ): void {
		$this->queries[] = $args;
	}

	private function site( int $id ) {
		$site           = new \WP_Site();
		$site->blog_id  = (string) $id;
		$site->public   = '1';
		$site->archived = '0';
		$site->spam     = '0';
		$site->deleted  = '0';
		return $site;
	}

	public function test_network_page_uses_one_object_query_and_one_switch_per_row(): void {
		$out = \AI_Site_Connector_Network::sites( array( 'limit' => 100 ) );

		$this->assertSame( 'network', $out['scope'] );
		$this->assertSame( array( 1, 2, 3 ), array_column( $out['items'], 'blog_id' ) );
		$this->assertSame( array( 1, 2, 3 ), $this->switches, 'one switch_to_blog per row' );

		$page_queries = array_values(
			array_filter(
				$this->queries,
				static function ( $q ) {
					return empty( $q['count'] );
				}
			)
		);
		$this->assertCount( 1, $page_queries, 'one get_sites() call for the page' );
		$this->assertArrayNotHasKey( 'fields', $page_queries[0], 'full WP_Site objects, not ids' );
	}

	public function test_row_reads_names_and_urls_inside_the_switch(): void {
		$out = \AI_Site_Connector_Network::sites( array() );
		$two = $out['items'][1];

		$this->assertSame( 'Site 2', $two['name'] );
		$this->assertSame( 'https://example.test/s2/', $two['url'] );
		$this->assertSame( 'https://example.test/s2/wp-json/ai-site-connector/v1/mcp', $two['mcp_url'] );
		$this->assertTrue( $two['connector_active'] );
		$this->assertSame( array( 'administrator' ), $two['roles'] );
		$this->assertSame( array( 'public' => true, 'archived' => false, 'spam' => false, 'deleted' => false ), $two['status'] );
		$this->assertSame( 1, $this->current(), 'restored to the request blog' );
	}
}
