<?php
/** Restore regressions. @package AI_Site_Connector_Tests */
namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class ContentTrashRestoreTest extends TestCase {
	private $post;
	private $meta;
	private $filters = array();
	private $mode = 'fail';
	private $writes = 0;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once __DIR__ . '/fixtures/class-wp-post-stub.php';
		require_once __DIR__ . '/fixtures/class-review-scheduled-post-stub.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-content-update.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-content-trash.php';
		$this->post = new ReviewScheduledPost( array( 'ID' => 5, 'post_type' => 'post', 'post_status' => 'trash', 'post_date_gmt' => '2001-01-01 00:00:00' ) );
		$this->meta = array( '_wp_trash_meta_status' => 'publish', '_wp_trash_meta_time' => '12345' );
		WP_Mock::userFunction( 'get_post_meta' )->andReturnUsing( function ( $id, $key ) { return $this->meta[ $key ] ?? ''; } );
		WP_Mock::userFunction( 'add_post_meta' )->andReturnUsing( function ( $id, $key, $value, $unique ) {
			$this->assertTrue( $unique );
			if ( isset( $this->meta[ $key ] ) ) { return false; }
			$this->meta[ $key ] = $value;
			return true;
		} );
		WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
		WP_Mock::userFunction( 'get_post_type_object' )->andReturn( (object) array( 'cap' => (object) array( 'publish_posts' => 'publish_posts' ) ) );
		WP_Mock::userFunction( 'get_the_title' )->andReturn( 'Restore test' );
		WP_Mock::userFunction( 'clean_post_cache' )->andReturn( null );
		WP_Mock::userFunction( 'get_post_status' )->andReturnUsing( function () { return $this->post->post_status; } );
		WP_Mock::userFunction( 'remove_filter' )->andReturnUsing( function ( $tag, $callback ) {
			$this->assertSame( $callback, $this->filters[ $tag ] );
			unset( $this->filters[ $tag ] );
		} );
		\Patchwork\redefine( 'AI_Site_Connector_Content_Trash::audit', function () {} );
		\Patchwork\redefine( 'AI_Site_Connector_Content_Trash::gate', function () { return true; } );
		WP_Mock::userFunction( 'wp_untrash_post' )->andReturnUsing( function () {
			++$this->writes;
			$hook = WP_Mock::onFilterAdded( 'wp_untrash_post_status' );
			$property = new \ReflectionProperty( $hook, 'callback' );
			if ( PHP_VERSION_ID < 80100 ) {
				$property->setAccessible( true );
			}
			$this->filters['wp_untrash_post_status'] = $property->getValue( $hook );
			$status = call_user_func( $this->filters['wp_untrash_post_status'] );
			$this->meta = array(); // Core deletes recovery metadata before wp_update_post.
			if ( 'throw' === $this->mode ) { throw new \RuntimeException( 'update failed' ); }
			if ( 'newer' === $this->mode ) { $this->meta = array( '_wp_trash_meta_status' => 'private', '_wp_trash_meta_time' => '99999' ); }
			if ( 'success' !== $this->mode ) { return false; }
			$this->post->post_status = $status;
			return $this->post;
		} );
	}

	protected function tearDown(): void {
		\Patchwork\restoreAll();
		WP_Mock::tearDown();
	}

	public function restore_modes(): array {
		return array( 'preview' => array( true ), 'apply' => array( false ) );
	}

	private function restore( $dry = false ) {
		$method = new \ReflectionMethod( \AI_Site_Connector_Content_Trash::class, 'restore' );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		return $method->invoke( null, $this->post, $dry );
	}

	public function test_expired_schedule_restores_as_draft_in_preview_and_apply(): void {
		$this->meta['_wp_trash_meta_status'] = 'future';
		$this->mode = 'success';
		$dry = $this->restore( true );
		$this->assertIsArray( $dry );
		$this->assertSame( 'dry_run', $dry['reason'] );
		$this->assertSame( 'draft', $dry['status_after'] );
		$this->assertCount( 1, $dry['warnings'] );
		$this->assertStringContainsString( '2001-01-01 00:00:00 UTC', $dry['warnings'][0] );
		$this->assertSame( 0, $this->writes );
		$this->assertSame( 'future', $this->meta['_wp_trash_meta_status'] );

		$done = $this->restore();
		$this->assertTrue( $done['applied'] );
		$this->assertSame( 'draft', $done['status'] );
		$this->assertSame( 'draft', $this->post->post_status );
		$this->assertSame( $dry['warnings'], $done['warnings'] );
		$this->assertSame( 1, $this->writes );
		$this->assertCount( 0, $this->filters );
	}

	public function test_future_schedule_preview_and_apply_agree(): void {
		$this->meta['_wp_trash_meta_status'] = 'future';
		$this->post->post_date_gmt = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );
		$this->mode = 'success';
		$dry = $this->restore( true );
		$this->assertSame( 'future', $dry['status_after'] );
		$this->assertSame( array(), $dry['warnings'] );
		$this->assertSame( 0, $this->writes );
		$this->assertTrue( $this->restore()['applied'] );
		$this->assertSame( 'future', $this->post->post_status );
		$this->assertCount( 0, $this->filters );
	}

	public function test_failed_restore_keeps_metadata_for_retry(): void {
		$before = $this->meta;
		$this->assertSame( 'write_failed', $this->restore()['reason'] );
		$this->assertSame( 'trash', $this->post->post_status );
		$this->assertSame( $before, $this->meta );
		$this->assertCount( 0, $this->filters );
		$this->assertSame( 'publish', $this->restore( true )['status_after'] );
		$this->mode = 'success';
		$this->assertTrue( $this->restore()['applied'] );
		$this->assertSame( 'publish', $this->post->post_status );
	}

	public function test_failed_restore_does_not_replace_newer_metadata(): void {
		$this->mode = 'newer';
		$this->assertSame( 'write_failed', $this->restore()['reason'] );
		$this->assertSame( array( '_wp_trash_meta_status' => 'private', '_wp_trash_meta_time' => '99999' ), $this->meta );
	}

	public function test_exception_removes_filter_and_preserves_recovery(): void {
		$before = $this->meta;
		$this->mode = 'throw';
		try {
			$this->restore();
			$this->fail( 'Exception expected' );
		} catch ( \RuntimeException $error ) {
			$this->assertSame( 'update failed', $error->getMessage() );
		}
		$this->assertCount( 0, $this->filters );
		$this->assertSame( $before, $this->meta );
	}
}
