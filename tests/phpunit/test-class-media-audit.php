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

	private $previous_wpdb;

	protected function setUp(): void {
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-media-audit.php';
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->previous_wpdb;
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
			self::assertFalse( $autoload ); // R5-10: bool, not the legacy 'no' string.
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

	public function test_hash_queue_resumes_across_the_250_entry_chunk_boundary(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-export.php';
		$class   = \AI_Site_Connector_Media_Audit::class;
		$scan_id = '20990101000000-abcdefgh-u1';
		$key     = $class::DUP_STATE_PREFIX . $scan_id;
		$state   = $this->scan_metadata();
		$queue   = array();
		for ( $id = 1; $id <= 251; ++$id ) {
			// Mock stat results use 2 MB to exhaust the 500 MB budget after
			// exactly 250 entries; each ID shares the tiny on-disk fixture.
			$queue[] = array( $id, 2097152 );
		}
		$state['chunks']['queue'] = 2;
		$state['counts']['queue'] = 251;
		$options = array(
			$key => $state,
			$key . '_queue_0' => array_slice( $queue, 0, 250 ),
			$key . '_queue_1' => array_slice( $queue, 250 ),
		);
		$this->mock_scan_options( $options );
		$this->mock_scan_caller();
		WP_Mock::userFunction( '_prime_post_caches', array( 'return' => null ) );
		WP_Mock::userFunction( 'get_post', array( 'return' => static function ( $id ) {
			return (object) array( 'ID' => $id, 'post_type' => 'attachment', 'post_parent' => 0 );
		} ) );
		$file = tmpfile();
		try {
			fwrite( $file, 'TEST_FAKE_CHUNK_BYTES' );
			$path    = stream_get_meta_data( $file )['uri'];
			$visited = array();
			$primed  = array();
			WP_Mock::userFunction( 'update_meta_cache', array( 'return' => static function ( $type, $ids ) use ( &$primed, &$visited ) {
				self::assertSame( 'post', $type );
				$primed[] = array( count( $visited ), $ids );
				return array();
			} ) );
			WP_Mock::userFunction( 'get_attached_file', array( 'return' => static function ( $id ) use ( $path, &$visited ) {
				$visited[] = $id;
				return $path;
			} ) );
			WP_Mock::userFunction( 'wp_upload_dir', array( 'return' => array( 'basedir' => dirname( $path ) ) ) );
			WP_Mock::userFunction( 'wp_normalize_path', array( 'return' => static function ( $value ) {
				return str_replace( '\\', '/', $value );
			} ) );
			WP_Mock::userFunction( 'trailingslashit', array( 'return' => static function ( $value ) {
				return rtrim( $value, '/\\' ) . '/';
			} ) );
			$first = $class::duplicates( array( 'scan_id' => $scan_id ) );
			$this->assertIsArray( $first );
			$this->assertFalse( $first['complete'] );
			$this->assertSame( $scan_id, $first['scan_id'] );
			$this->assertSame( 250, $first['hashed_files'] );
			$this->assertSame( 1, $first['unhashed_count'] );
			$this->assertSame( 250, $options[ $key ]['qpos'] );
			$this->assertSame( 1, $options[ $key ]['qchunk'] );
			$this->assertSame( 0, $options[ $key ]['qoffset'] );
			$this->assertCount( 250, $options[ $key . '_hashes_0' ] );
			$done = $class::duplicates( array( 'scan_id' => $scan_id ) );
			$this->assertTrue( $done['complete'] );
			$this->assertSame( 251, $done['hashed_files'] );
			$this->assertSame( 0, $done['unhashed_count'] );
			$this->assertSame( range( 1, 251 ), $visited, 'Queue boundary skipped or repeated an attachment.' );
			// R51QA-02: one postmeta load per queue chunk a call reads, before
			// its files are resolved, never one cold-cache query per hashed
			// file. The first call loads chunk 1 before its budget check stops
			// it, so each call primes that chunk once.
			$this->assertSame(
				array( array( 0, range( 1, 250 ) ), array( 250, array( 251 ) ), array( 250, array( 251 ) ) ),
				$primed
			);
			$this->assertCount( 1, $done['by_hash'] );
			$this->assertSame( range( 1, 251 ), $done['by_hash'][0]['attachment_ids'] );
			$this->assertSame( hash( 'sha256', 'TEST_FAKE_CHUNK_BYTES' ), $done['by_hash'][0]['sha256'] );
			$this->assertSame( array(), $options, 'Completed scan left chunk rows behind.' );
		} finally {
			fclose( $file );
		}
	}

	/**
	 * R51QA-02: the stat window loads attachment meta in bounded batches
	 * before resolving any path, so get_attached_file() never runs a
	 * cold-cache postmeta query per attachment.
	 */
	public function test_stat_window_primes_attachment_meta_in_batches_before_resolving_paths(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-export.php';
		$class = \AI_Site_Connector_Media_Audit::class;
		$count = $class::DUP_META_BATCH + 1;
		$rows  = array();
		for ( $id = 1; $id <= $count; ++$id ) {
			$rows[] = array( 'ID' => (string) $id, 'post_parent' => 1 === $id ? '9999' : '0', 'file' => 'fake/image-' . $id . '.jpg' );
		}
		$wpdb             = \Mockery::mock();
		$wpdb->posts      = 'wp_posts';
		$wpdb->postmeta   = 'wp_postmeta';
		$wpdb->last_error = '';
		$wpdb->shouldReceive( 'prepare' )->andReturn( 'TEST_FAKE_SQL' );
		$wpdb->shouldReceive( 'get_results' )->once()->andReturn( $rows );
		$GLOBALS['wpdb'] = $wpdb;
		$this->mock_scan_caller();
		$prime_posts = array();
		WP_Mock::userFunction( '_prime_post_caches', array( 'return' => static function ( $ids ) use ( &$prime_posts ) {
			$prime_posts = $ids;
		} ) );
		WP_Mock::userFunction( 'get_post', array( 'return' => static function ( $id ) {
			return (object) array( 'ID' => $id, 'post_type' => 'attachment', 'post_parent' => 0 );
		} ) );
		WP_Mock::userFunction( 'wp_basename', array( 'return' => static function ( $path ) {
			return basename( $path );
		} ) );
		$file = tmpfile();
		try {
			fwrite( $file, 'TEST_FAKE_STAT_BYTES' );
			$path     = stream_get_meta_data( $file )['uri'];
			$resolved = 0;
			$primed   = array();
			WP_Mock::userFunction( 'update_meta_cache', array( 'return' => static function ( $type, $ids ) use ( &$primed, &$resolved ) {
				self::assertSame( 'post', $type );
				$primed[] = array( $resolved, $ids );
				return array();
			} ) );
			WP_Mock::userFunction( 'get_attached_file', array( 'return' => static function () use ( $path, &$resolved ) {
				++$resolved;
				return $path;
			} ) );
			WP_Mock::userFunction( 'wp_upload_dir', array( 'return' => array( 'basedir' => dirname( $path ) ) ) );
			WP_Mock::userFunction( 'wp_normalize_path', array( 'return' => static function ( $value ) {
				return str_replace( '\\', '/', $value );
			} ) );
			WP_Mock::userFunction( 'trailingslashit', array( 'return' => static function ( $value ) {
				return rtrim( $value, '/\\' ) . '/';
			} ) );
			$state = array( 'last_id' => 0, 'scanned' => 0, 'omitted' => 0, 'names' => array(), 'sizes' => array(), 'unread' => array() );
			$stat  = new \ReflectionMethod( $class, 'scan_stat_window' );
			if ( PHP_VERSION_ID < 80100 ) {
				$stat->setAccessible( true );
			}
			$this->assertFalse( $stat->invokeArgs( null, array( &$state, $count ) ) );
			$this->assertSame( $count, $resolved );
			$this->assertCount( $count, $state['sizes'] );
			$this->assertContains( 9999, $prime_posts, 'Parents are still primed for the read check.' );
			$this->assertSame(
				array(
					array( 0, range( 1, $class::DUP_META_BATCH ) ),
					array( 0, array( $count ) ),
				),
				$primed,
				'Attachment meta (never parent meta) must be loaded in batches before the first path lookup.'
			);
		} finally {
			fclose( $file );
		}
	}

	/** @dataProvider failed_scan_writes */
	public function test_failed_writes_remove_metadata_and_all_scan_chunks( $failure ): void {
		$class   = \AI_Site_Connector_Media_Audit::class;
		$scan_id = '20990101000000-abcdefgh-u1';
		$key     = $class::DUP_STATE_PREFIX . $scan_id;
		$options = array(
			'other_scan' => 'TEST_FAKE_UNRELATED',
			$key . '_hashes_9' => array( 'orphaned interrupted write' ),
		);
		if ( 'metadata_update' === $failure ) {
			$options[ $key ] = $this->scan_metadata();
		}
		$fail_key = 'chunk' === $failure ? $key . '_names_1' : $key;
		$this->mock_scan_options( $options, $fail_key );
		$state = $this->scan_metadata();
		foreach ( $class::DUP_CHUNK_FIELDS as $field ) {
			$state[ $field ] = array();
		}
		$state['names'] = array_fill( 1, 251, 'example.jpg' );
		$save = new \ReflectionMethod( $class, 'save_scan' );
		if ( PHP_VERSION_ID < 80100 ) {
			$save->setAccessible( true );
		}
		$result = $save->invokeArgs( null, array( $scan_id, &$state ) );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'asc_scan_state_failed', $result->get_error_code() );
		$this->assertSame( array( 'other_scan' => 'TEST_FAKE_UNRELATED' ), $options, 'Failed write left partial scan state.' );
	}

	public static function failed_scan_writes(): array {
		return array(
			'chunk insert' => array( 'chunk' ),
			'metadata insert' => array( 'metadata_insert' ),
			'metadata update' => array( 'metadata_update' ),
		);
	}

	/** @dataProvider missing_scan_chunks */
	public function test_missing_chunks_fail_closed_and_remove_the_scan( $missing_field ): void {
		$class   = \AI_Site_Connector_Media_Audit::class;
		$scan_id = '20990101000000-abcdefgh-u1';
		$key     = $class::DUP_STATE_PREFIX . $scan_id;
		$state   = $this->scan_metadata();
		$state['chunks'][ $missing_field ] = 1;
		$state['counts'][ $missing_field ] = 1;
		$options = array(
			$key => $state,
			$key . '_unread_9' => array( 123 => 'orphaned interrupted write' ),
			'other_scan' => 'TEST_FAKE_UNRELATED',
		);
		$this->mock_scan_options( $options );
		$this->mock_scan_caller();
		$result = $class::duplicates( array( 'scan_id' => $scan_id ) );
		$this->assertInstanceOf( \WP_Error::class, $result, 'Missing chunk produced partial success.' );
		$this->assertSame( 'asc_scan_state_failed', $result->get_error_code() );
		$this->assertSame( array( 'other_scan' => 'TEST_FAKE_UNRELATED' ), $options );
	}

	public static function missing_scan_chunks(): array {
		return array(
			'pending hash queue' => array( 'queue' ),
			'completed result index' => array( 'names' ),
		);
	}

	/** @dataProvider stat_query_failures */
	public function test_stat_query_failure_abandons_scan_without_exposing_database_details( $resumed ): void {
		$options = array( 'other_scan' => 'TEST_FAKE_UNRELATED' );
		$scan_id = '20990101000000-abcdefgh-u1';
		$key     = \AI_Site_Connector_Media_Audit::DUP_STATE_PREFIX . $scan_id;
		if ( $resumed ) {
			$state = $this->scan_metadata();
			$state['phase'] = 'stat';
			$state['chunks']['names'] = 1;
			$state['counts']['names'] = 1;
			$options[ $key ] = $state;
			$options[ $key . '_names_0' ] = array( 251 => 'previous.jpg' );
			$options[ $key . '_unread_9' ] = array( 999 => 'orphan' );
		}
		$this->mock_stat_query( $options, true, $resumed ? 251 : 0 );
		$result = \AI_Site_Connector_Media_Audit::duplicates( $resumed ? array( 'scan_id' => $scan_id ) : array() );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'asc_scan_query_failed', $result->get_error_code() );
		$this->assertSame( 'Could not read attachments for the duplicate scan; start a new scan.', $result->get_error_message() );
		$this->assertSame( array( 'status' => 500 ), $result->get_error_data() );
		$this->assertSame( array( 'other_scan' => 'TEST_FAKE_UNRELATED' ), $options );
	}

	public static function stat_query_failures(): array {
		return array( 'initial window' => array( false ), 'resumed window' => array( true ) );
	}

	public function test_empty_library_completes_after_successful_stat_query(): void {
		$options = array();
		$this->mock_stat_query( $options, false );
		$first = \AI_Site_Connector_Media_Audit::duplicates();
		$this->assertFalse( $first['complete'] );
		$done = \AI_Site_Connector_Media_Audit::duplicates( array( 'scan_id' => $first['scan_id'] ) );
		$this->assertTrue( $done['complete'] );
		$this->assertFalse( $done['truncated'] );
		$this->assertSame( 0, $done['scanned'] );
		$this->assertSame( array(), $done['by_hash'] );
		$this->assertSame( array(), $done['by_filename'] );
		$this->assertSame( array(), $options );
	}

	public function test_export_bundle_propagates_stat_query_failure(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-export-bundle.php';
		$options = array();
		$this->mock_stat_query( $options, true );
		WP_Mock::userFunction( 'home_url', array( 'return' => 'https://example.org' ) );
		WP_Mock::userFunction( 'wp_strip_all_tags', array( 'return' => static function ( $value ) {
			return strip_tags( $value );
		} ) );
		$bundle = \AI_Site_Connector_Export_Bundle::build( array( 'sections' => array( 'duplicate-media.json' ) ) );
		$this->assertFalse( $bundle['index']['duplicate-media.json']['ok'] );
		$this->assertArrayNotHasKey( 'duplicate-media.json', $bundle['files'] );
		$this->assertStringNotContainsString( 'TEST_FAKE_PRIVATE_DB', json_encode( $bundle ) );
		$this->assertSame( array(), $options );
	}

	private function mock_stat_query( array &$options, $failed, $after_id = 0 ): void {
		$this->mock_scan_options( $options );
		$this->mock_scan_caller();
		WP_Mock::userFunction( 'wp_generate_password', array( 'return' => 'abcdefgh' ) );
		$wpdb = $GLOBALS['wpdb'];
		$wpdb->posts = 'wp_posts';
		$wpdb->postmeta = 'wp_postmeta';
		$wpdb->last_error = '';
		$wpdb->shouldReceive( 'get_results' )->once()->with( $after_id, ARRAY_A )->andReturnUsing( static function () use ( $wpdb, $failed ) {
			$wpdb->last_error = $failed ? 'TEST_FAKE_PRIVATE_DB SELECT wp_posts /private/database' : '';
			return array();
		} );
	}

	/** Compact persisted metadata for a scan entering the hash phase. */
	private function scan_metadata(): array {
		$class = \AI_Site_Connector_Media_Audit::class;
		return array(
			'format' => 2,
			'chunks' => array_fill_keys( $class::DUP_CHUNK_FIELDS, 0 ),
			'counts' => array_fill_keys( $class::DUP_CHUNK_FIELDS, 0 ),
			'qchunk' => 0,
			'qoffset' => 0,
			'qpos' => 0,
			'user_id' => 1,
			'created' => time(),
			'max_file' => $class::DUP_MAX_FILE_BYTES,
			'phase' => 'hash',
			'last_id' => 251,
			'scanned' => 251,
			'omitted' => 0,
			'hashed_b' => 0,
			'calls' => 1,
		);
	}

	private function mock_scan_caller(): void {
		WP_Mock::userFunction( 'wp_parse_args', array( 'return' => static function ( $args, $defaults ) {
			return array_merge( $defaults, $args );
		} ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => 1 ) );
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
	}

	/** In-memory option storage with targeted failures and cleanup queries. */
	private function mock_scan_options( array &$options, $fail_key = '' ): void {
		WP_Mock::userFunction( 'get_option', array( 'return' => static function ( $key, $default = false ) use ( &$options ) {
			return $options[ $key ] ?? $default;
		} ) );
		WP_Mock::userFunction( 'add_option', array( 'return' => static function ( $key, $value ) use ( &$options, $fail_key ) {
			if ( $fail_key === $key || isset( $options[ $key ] ) ) {
				return false;
			}
			$options[ $key ] = $value;
			return true;
		} ) );
		WP_Mock::userFunction( 'update_option', array( 'return' => static function ( $key, $value ) use ( &$options, $fail_key ) {
			if ( $fail_key === $key ) {
				return false;
			}
			$options[ $key ] = $value;
			return true;
		} ) );
		WP_Mock::userFunction( 'delete_option', array( 'return' => static function ( $key ) use ( &$options ) {
			unset( $options[ $key ] );
			return true;
		} ) );
		$wpdb = \Mockery::mock();
		$wpdb->options = 'wp_options';
		$wpdb->shouldReceive( 'esc_like' )->andReturnUsing( static function ( $value ) {
			return $value;
		} );
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( static function ( $sql, $like ) {
			return $like;
		} );
		$wpdb->shouldReceive( 'get_col' )->andReturnUsing( static function ( $like ) use ( &$options, $wpdb ) {
			// Cleanup must not erase a query error before the service checks it.
			$wpdb->last_error = '';
			$prefix = substr( $like, 0, -1 );
			return array_values( array_filter( array_keys( $options ), static function ( $key ) use ( $prefix ) {
				return 0 === strpos( $key, $prefix );
			} ) );
		} );
		$GLOBALS['wpdb'] = $wpdb;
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

	public function test_image_position_finds_the_block_and_skips_its_caption(): void {
		$content = '<p>Before text.</p><!-- wp:image {"id":12} --><figure><img class="wp-image-12" src="x.jpg"/><figcaption>Cap</figcaption></figure><!-- /wp:image --><p>After text.</p>';
		$pos     = \AI_Site_Connector_Media_Audit::image_position( $content, 12, '2026/01/x.jpg' );
		$this->assertSame( '<p>Before text.</p>', substr( $content, 0, $pos[0] ) );
		$this->assertSame( '<p>After text.</p>', substr( $content, $pos[1] ) );
		// wp-image-1 must not match wp-image-12.
		$this->assertNull( \AI_Site_Connector_Media_Audit::image_position( '<img class="wp-image-12">', 1, '' ) );
		// Classic content: found by file path.
		$classic = '<p>Hello</p><img src="https://example.com/wp-content/uploads/2026/01/photo-300x200.jpg"><p>World</p>';
		$pos     = \AI_Site_Connector_Media_Audit::image_position( $classic, 99, '2026/01/photo.jpg' );
		$this->assertSame( '<p>Hello</p>', substr( $classic, 0, $pos[0] ) );
		$this->assertSame( '<p>World</p>', substr( $classic, $pos[1] ) );
	}

	public function test_plain_text_strips_markup_and_cuts_at_word_boundaries(): void {
		WP_Mock::userFunction( 'strip_shortcodes', array( 'return' => static function ( $s ) {
			return preg_replace( '/\[[^\]]+\]/', '', $s );
		} ) );
		WP_Mock::userFunction( 'wp_strip_all_tags', array( 'return' => static function ( $s ) {
			return strip_tags( $s );
		} ) );
		$this->assertSame( 'One two', \AI_Site_Connector_Media_Audit::plain_text( "<p>One</p>\n[gallery] <b>two</b>", 50, false ) );
		$this->assertSame( 'alpha beta…', \AI_Site_Connector_Media_Audit::plain_text( 'alpha beta gamma', 12, false ) );
		$this->assertSame( '…beta gamma', \AI_Site_Connector_Media_Audit::plain_text( 'alpha beta gamma', 12, true ) );
	}
}
