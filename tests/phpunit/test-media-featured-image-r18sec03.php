<?php
/**
 * R18SEC-03: setting the featured image from a media upload needs the
 * write_content tool permission (as wp_update_content does) and records
 * the previous thumbnail ID so the change can be undone.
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
class MediaFeaturedImageR18Sec03Test extends TestCase {

	/** @var array Tools passed to require_permission. */
	public $asked = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-permissions.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-url-guard.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-media.php';
	}

	protected function tearDown(): void {
		\Patchwork\restoreAll();
		WP_Mock::tearDown();
	}

	private function gate( $allowed ) {
		$self = $this;
		\Patchwork\redefine(
			'AI_Site_Connector_Permissions::require_permission',
			static function ( $tool ) use ( $self, $allowed ) {
				$self->asked[] = $tool;
				return $allowed ? true : new \WP_Error( 'rest_forbidden_tool', 'Tool write_content is disabled.', array( 'status' => 403 ) );
			}
		);
	}

	private static function apply( $post_id, $attachment_id ) {
		$m = new \ReflectionMethod( \AI_Site_Connector_Media::class, 'apply_featured_image' );
		if ( PHP_VERSION_ID < 80100 ) {
			$m->setAccessible( true );
		}
		return $m->invoke( null, $post_id, $attachment_id );
	}

	public function test_without_write_content_the_thumbnail_is_left_alone_with_a_warning(): void {
		$this->gate( false );
		WP_Mock::userFunction( 'set_post_thumbnail', array( 'times' => 0 ) );
		WP_Mock::userFunction( 'get_post_thumbnail_id', array( 'times' => 0 ) );

		$out = self::apply( 42, 900 );

		$this->assertSame( array( \AI_Site_Connector_Permissions::TOOL_WRITE_CONTENT ), $this->asked );
		$this->assertFalse( $out['set'] );
		$this->assertNull( $out['previous'] );
		$this->assertCount( 1, $out['warnings'] );
		$this->assertStringStartsWith( 'Featured image not set: ', $out['warnings'][0] );
	}

	public function test_with_write_content_it_sets_the_thumbnail_and_returns_the_previous_id(): void {
		$this->gate( true );
		WP_Mock::userFunction( 'get_post_thumbnail_id', array( 'args' => array( 42 ), 'times' => 1, 'return' => 77 ) );
		WP_Mock::userFunction( 'set_post_thumbnail', array( 'args' => array( 42, 900 ), 'times' => 1, 'return' => true ) );

		$out = self::apply( 42, 900 );

		$this->assertTrue( $out['set'] );
		$this->assertSame( 77, $out['previous'] );
		$this->assertSame( array(), $out['warnings'] );
	}

	public function test_failed_set_post_thumbnail_is_a_warning_and_not_reported_as_set(): void {
		$this->gate( true );
		WP_Mock::userFunction( 'get_post_thumbnail_id', array( 'return' => 0 ) );
		WP_Mock::userFunction( 'set_post_thumbnail', array( 'return' => false ) );

		$out = self::apply( 42, 900 );

		$this->assertFalse( $out['set'] );
		$this->assertSame( 0, $out['previous'] );
		$this->assertCount( 1, $out['warnings'] );
	}

	public function test_insert_file_records_the_previous_thumbnail_in_the_audit_meta(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-media.php' );
		$this->assertMatchesRegularExpression( "/'previous_thumbnail'\s*=>\s*\\\$featured\['previous'\]/", $src );
		$this->assertMatchesRegularExpression( "/'featured_image_set'\s*=>\s*\(bool\) \\\$featured\['set'\]/", $src );
		// No direct set_post_thumbnail() left outside the gated helper.
		$this->assertSame( 1, substr_count( $src, 'set_post_thumbnail(' ) );
	}

	public function test_agents_can_read_the_previous_thumbnail_back_from_the_audit_log(): void {
		// The bootstrap stubs AI_Site_Connector_Audit_Log; load the real
		// class under another name (as test-audit-log-prune-error.php does).
		$real = 'ASC_Test_Real_Audit_Log_R18SEC03';
		if ( ! class_exists( $real, false ) ) {
			$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-audit-log.php' );
			$src = str_replace( 'class AI_Site_Connector_Audit_Log ', 'class ' . $real . ' ', $src, $count );
			$this->assertSame( 1, $count, 'class declaration not found' );
			$file = tempnam( sys_get_temp_dir(), 'asc-audit-log-' );
			file_put_contents( $file, $src );
			require $file;
			unlink( $file );
		}
		$out = $real::public_meta(
			array(
				'parent_post'        => 42,
				'set_featured_image' => true,
				'featured_image_set' => true,
				'previous_thumbnail' => 77,
			)
		);
		$this->assertSame( 77, $out['previous_thumbnail'] );
		$this->assertTrue( $out['featured_image_set'] );
		$this->assertArrayNotHasKey( 'redacted', $out );
	}
}
