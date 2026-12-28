<?php
/**
 * R56QA-01: the media manifest, the media audit and the completed duplicate
 * scan load every attachment's parent post with one _prime_post_caches()
 * call before the per-attachment permission check, instead of one
 * get_post() SELECT per uncached parent.
 *
 * The query budget on a real database is covered by
 * tests/integration/test-large-library-performance.php.
 *
 * Runs in separate processes: the WP_Query double must not leak into other
 * suites.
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
class MediaParentPrimeR56qa01Test extends TestCase {

	/** @var array[] Ordered calls: array( name, args ). */
	private $events = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'params', 'content-inventory', 'export', 'media-audit' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		require_once __DIR__ . '/fixtures/r56qa01-wp-query-double.php';
		$rows = array();
		// Parents 10 and 11 shared across attachments; 0 is unattached.
		foreach ( array( 1 => 10, 2 => 10, 3 => 11, 4 => 0, 5 => 11 ) as $id => $parent ) {
			$rows[] = (object) array(
				'ID'             => $id,
				'post_type'      => 'attachment',
				'post_parent'    => $parent,
				'post_mime_type' => 'image/jpeg',
			);
		}
		\WP_Query::$rows = $rows;
		$this->events    = array();
		$events          = &$this->events;
		WP_Mock::userFunction( 'wp_parse_args' )->andReturnUsing(
			static function ( $args, $defaults ) {
				return array_merge( $defaults, $args );
			}
		);
		WP_Mock::userFunction( 'rest_sanitize_boolean' )->andReturnUsing(
			static function ( $value ) {
				return (bool) $value;
			}
		);
		WP_Mock::userFunction( '_prime_post_caches' )->andReturnUsing(
			static function ( $ids, $terms = true, $meta = true ) use ( &$events ) {
				$events[] = array( '_prime_post_caches', array( $ids, $terms, $meta ) );
			}
		);
		WP_Mock::userFunction( 'get_post' )->andReturnUsing(
			static function ( $id ) use ( &$events ) {
				$events[] = array( 'get_post', array( (int) $id ) );
				foreach ( \WP_Query::$rows as $row ) {
					if ( (int) $id === $row->ID ) {
						return $row;
					}
				}
				return (object) array( 'ID' => (int) $id, 'post_type' => 'post' );
			}
		);
		// Nobody may read anything, so neither loop builds an item.
		WP_Mock::userFunction( 'current_user_can' )->andReturn( false );
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_media_manifest_primes_parents_once_before_permission_checks(): void {
		$result = \AI_Site_Connector_Export::media_manifest( array( 'limit' => 100 ) );
		$this->assertIsArray( $result );
		$this->assertSame( 5, $result['omitted_forbidden'] );
		$this->assert_parents_primed_first();
	}

	public function test_media_audit_primes_parents_once_before_permission_checks(): void {
		$result = \AI_Site_Connector_Media_Audit::audit(
			array(
				'limit'         => 100,
				'max_dimension' => 2560,
			)
		);
		$this->assertIsArray( $result );
		$this->assertSame( 5, $result['omitted_forbidden'] );
		$this->assert_parents_primed_first();
	}

	public function test_completed_duplicate_scan_primes_parents_once_before_permission_checks(): void {
		$class  = \AI_Site_Connector_Media_Audit::class;
		$fields = $class::DUP_CHUNK_FIELDS;
		$state  = array(
			'chunks'   => array_fill_keys( $fields, 0 ),
			'counts'   => array_fill_keys( $fields, 0 ),
			'qpos'     => 0,
			'phase'    => 'hash',
			'calls'    => 2,
			'scanned'  => 5,
			'omitted'  => 0,
			'hashed_b' => 0,
		);
		foreach ( $fields as $field ) {
			$state[ $field ] = array();
		}
		foreach ( \WP_Query::$rows as $row ) {
			$state['names'][ $row->ID ] = 'image-' . $row->ID . '.jpg';
		}
		$respond = new \ReflectionMethod( $class, 'scan_response' );
		if ( PHP_VERSION_ID < 80100 ) {
			$respond->setAccessible( true );
		}
		$result = $respond->invoke( null, '20990101000000-abcdefgh-u1', $state, true );
		$this->assertIsArray( $result );
		$this->assertSame( 5, $result['omitted_forbidden'] );
		$primes = array_values(
			array_filter(
				$this->events,
				static function ( $event ) {
					return '_prime_post_caches' === $event[0];
				}
			)
		);
		$this->assertCount( 2, $primes, 'One call for the attachments, one for their parents.' );
		$this->assertSame( array( array( 10, 11 ), false, false ), $primes[1][1] );
		$parent_reads = array_filter(
			array_slice( $this->events, (int) array_search( $primes[1], $this->events, true ) ),
			static function ( $event ) {
				return 'get_post' === $event[0] && $event[1][0] >= 10;
			}
		);
		$before = array_filter(
			array_slice( $this->events, 0, (int) array_search( $primes[1], $this->events, true ) ),
			static function ( $event ) {
				return 'get_post' === $event[0] && $event[1][0] >= 10;
			}
		);
		$this->assertSame( array(), array_values( $before ), 'No parent may be read before the parents are primed.' );
		$this->assertNotEmpty( $parent_reads );
	}

	public function test_page_without_attached_media_primes_nothing(): void {
		\AI_Site_Connector_Export::prime_attachment_parents(
			array( (object) array( 'ID' => 7, 'post_parent' => 0 ) )
		);
		$this->assertSame( array(), $this->events );
	}

	private function assert_parents_primed_first(): void {
		$primes = array_values(
			array_filter(
				$this->events,
				static function ( $event ) {
					return '_prime_post_caches' === $event[0];
				}
			)
		);
		$this->assertCount( 1, $primes, 'Parents must be primed with exactly one call per page.' );
		$this->assertSame( array( array( 10, 11 ), false, false ), $primes[0][1] );
		$this->assertSame( '_prime_post_caches', $this->events[0][0], 'Parents must be primed before the first get_post().' );
	}
}
