<?php
/**
 * Duplicate scan persistence regressions.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class MediaAuditTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-media-audit.php';
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_scan_windows_append_bounded_rows_without_reloading_previous_indexes(): void {
		$options = array();
		$reads   = array();
		$writes  = array();
		WP_Mock::userFunction( 'get_option', array( 'return' => static function ( $key, $default = false ) use ( &$options, &$reads ) {
			$reads[] = $key;
			return $options[ $key ] ?? $default;
		} ) );
		WP_Mock::userFunction( 'add_option', array( 'return' => static function ( $key, $value, $deprecated = '', $autoload = 'yes' ) use ( &$options, &$writes ) {
			$writes[] = $key;
			self::assertSame( 'no', $autoload );
			self::assertArrayNotHasKey( $key, $options );
			$options[ $key ] = $value;
			return true;
		} ) );
		WP_Mock::userFunction( 'update_option', array( 'return' => static function ( $key, $value, $autoload = null ) use ( &$options, &$writes ) {
			$writes[] = $key;
			self::assertFalse( $autoload );
			$options[ $key ] = $value;
			return true;
		} ) );
		$class = \AI_Site_Connector_Media_Audit::class;
		$state = array(
			'format' => 2,
			'chunks' => array_fill_keys( $class::DUP_CHUNK_FIELDS, 0 ),
			'counts' => array_fill_keys( $class::DUP_CHUNK_FIELDS, 0 ),
			'calls'  => 1,
		);
		foreach ( $class::DUP_CHUNK_FIELDS as $field ) {
			$state[ $field ] = array();
		}
		for ( $id = 1; $id <= 501; ++$id ) {
			$state['names'][ $id ] = 'example-' . $id . '.jpg';
		}
		$scan_id = '20990101000000-abcdefgh-u1';
		$key     = $class::DUP_STATE_PREFIX . $scan_id;
		$save    = new \ReflectionMethod( $class, 'save_scan' );
		if ( PHP_VERSION_ID < 80100 ) {
			$save->setAccessible( true );
		}
		$this->assertTrue( $save->invokeArgs( null, array( $scan_id, &$state ) ) );
		$this->assertCount( 4, $options );
		$this->assertSame( 3, $state['chunks']['names'] );
		$this->assertSame( 501, $state['counts']['names'] );
		$this->assertArrayNotHasKey( 'names', $options[ $key ] );
		$this->assertLessThan( 1024, strlen( serialize( $options[ $key ] ) ) );
		foreach ( $options as $option_key => $value ) {
			if ( $key !== $option_key ) {
				$this->assertLessThanOrEqual( 250, count( $value ) );
			}
		}

		$reads  = array();
		$writes = array();
		$state['names'][502] = 'last.jpg';
		++$state['calls'];
		$this->assertTrue( $save->invokeArgs( null, array( $scan_id, &$state ) ) );
		$this->assertSame( array( $key ), $reads, 'Saving a window must not reload earlier chunks.' );
		$this->assertSame( array( $key . '_names_3', $key ), $writes, 'Saving a window must not rewrite earlier chunks.' );
		$this->assertSame( 502, $state['counts']['names'] );
		$read = new \ReflectionMethod( $class, 'read_scan_chunks' );
		if ( PHP_VERSION_ID < 80100 ) {
			$read->setAccessible( true );
		}
		$this->assertCount( 502, $read->invoke( null, $scan_id, $state, 'names' ) );
	}

	public function test_deadline_hash_matches_sha256_and_rejects_expired_work(): void {
		$file = tmpfile();
		try {
			$bytes = str_repeat( 'TEST_FAKE_MEDIA_BYTES', 100000 );
			fwrite( $file, $bytes );
			$path = stream_get_meta_data( $file )['uri'];
			$this->assertSame( hash( 'sha256', $bytes ), \AI_Site_Connector_Media_Audit::hash_file_until( $path, microtime( true ) + 20 ) );
			$this->assertNull( \AI_Site_Connector_Media_Audit::hash_file_until( $path, microtime( true ) - 1 ) );
			$this->assertFalse( \AI_Site_Connector_Media_Audit::hash_file_until( $path . '-missing', microtime( true ) + 20 ) );
		} finally {
			fclose( $file );
		}
	}

	public function test_hash_stops_during_a_slow_file_and_closes_the_stream(): void {
		AI_Site_Connector_Test_Slow_Stream::$reads  = 0;
		AI_Site_Connector_Test_Slow_Stream::$closed = false;
		stream_wrapper_register( 'ascslow', AI_Site_Connector_Test_Slow_Stream::class );
		try {
			$this->assertNull( \AI_Site_Connector_Media_Audit::hash_file_until( 'ascslow://fixture', microtime( true ) + 0.1 ) );
			$this->assertLessThanOrEqual( 1, AI_Site_Connector_Test_Slow_Stream::$reads, 'Read another block after the deadline.' );
			$this->assertTrue( AI_Site_Connector_Test_Slow_Stream::$closed, 'Timed-out stream was left open.' );
		} finally {
			stream_wrapper_unregister( 'ascslow' );
		}
	}

}


/** Controlled slow storage: one read exceeds the caller's time budget. */
class AI_Site_Connector_Test_Slow_Stream {
	public $context;
	public static $reads = 0;
	public static $closed = false;

	public function stream_open( $path, $mode, $options, &$opened_path ) {
		return true;
	}

	public function stream_read( $count ) {
		++self::$reads;
		usleep( 150000 );
		return str_repeat( 'x', $count );
	}

	public function stream_eof() {
		return false;
	}

	public function stream_close() {
		self::$closed = true;
	}
}
