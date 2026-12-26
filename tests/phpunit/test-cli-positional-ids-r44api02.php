<?php
/**
 * R44API-02: the older WP-CLI write commands (update-content,
 * redirect-delete, update-media, rollback-content, trash-content) and
 * list-snapshots cast their positional id with (int), so "1e3" acted on
 * object 1000 and "12abc" on 12. They now share positional_id() with the
 * newer commands and refuse anything but a positive integer before the
 * service runs; update-content --featured-image takes digits only (0
 * still removes the image).
 *
 * R45QA-01: media-sideload --post-id was still (int)-cast, so 1e3
 * attached the upload to (and with --set-featured-image replaced the
 * featured image of) post 1000. It now takes digits only; 0 or empty
 * leaves the upload unattached.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

require_once __DIR__ . '/fixtures/wp-cli-doubles.php';

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class CliPositionalIdsR44Api02Test extends TestCase {

	/** @var array[] Service calls: array( method, first argument ). */
	public static $calls = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		class_alias( Cli_Double::class, 'WP_CLI' );
		foreach ( array( 'permissions', 'content-update', 'content-trash', 'redirects', 'media', 'rest-controller' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		require_once dirname( __DIR__, 2 ) . '/includes/class-wp-cli.php';
		self::$calls = array();
		WP_Mock::userFunction( 'get_current_user_id' )->andReturn( 1 );
		WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
		\Patchwork\redefine(
			'AI_Site_Connector_Permissions::require_permission',
			static function () {
				return true;
			}
		);
		$record = static function ( $method ) {
			return static function () use ( $method ) {
				$args                                    = func_get_args();
				CliPositionalIdsR44Api02Test::$calls[] = array( $method, $args[0], isset( $args[1] ) ? $args[1] : null );
				return array( 'ok' => true );
			};
		};
		foreach ( array( 'AI_Site_Connector_Content_Update::update', 'AI_Site_Connector_Content_Update::rollback', 'AI_Site_Connector_Content_Update::snapshots', 'AI_Site_Connector_Content_Trash::run', 'AI_Site_Connector_Redirects::delete', 'AI_Site_Connector_Media::update_metadata', 'AI_Site_Connector_REST_Controller::media_metadata_items', 'AI_Site_Connector_Media::sideload' ) as $method ) {
			\Patchwork\redefine( $method, $record( $method ) );
		}
	}

	protected function tearDown(): void {
		\Patchwork\restoreAll();
		WP_Mock::tearDown();
	}

	/** Run a command and return the exit message, or null when it did not exit. */
	private static function run_cli( $method, array $args, array $assoc = array() ) {
		try {
			( new \AI_Site_Connector_CLI() )->$method( $args, $assoc );
		} catch ( Cli_Exit $exit ) {
			return $exit->getMessage();
		}
		return null;
	}

	/** Command, extra positional args, assoc args, label in the error. */
	private static function commands() {
		return array(
			array( 'update_content', array(), array( 'title' => 'T' ), 'post_id' ),
			array( 'redirect_delete', array(), array(), 'id' ),
			array( 'update_media', array(), array( 'alt' => 'A' ), 'attachment_id' ),
			array( 'rollback_content', array( 'snap' ), array(), 'post_id' ),
			array( 'trash_content', array(), array(), 'post_id' ),
			array( 'list_snapshots', array(), array( 'format' => 'json' ), 'post_id' ),
		);
	}

	public function test_non_digit_ids_are_refused_before_the_service_runs(): void {
		foreach ( self::commands() as $cmd ) {
			list( $method, $rest, $assoc, $label ) = $cmd;
			foreach ( array( '1e3', '12abc', '12.9', '-5', '0', ' 12', '' ) as $bad ) {
				$message = self::run_cli( $method, array_merge( array( $bad ), $rest ), $assoc );
				$this->assertSame( '<' . $label . '> must be a positive integer.', $message, $method . ' ' . var_export( $bad, true ) );
			}
		}
		$this->assertSame( array(), self::$calls );
	}

	public function test_digit_ids_reach_the_service_unchanged(): void {
		foreach ( self::commands() as $cmd ) {
			list( $method, $rest, $assoc ) = $cmd;
			$this->assertNull( self::run_cli( $method, array_merge( array( '42' ), $rest ), $assoc ), $method );
		}
		$ids = array();
		foreach ( self::$calls as $call ) {
			if ( 'AI_Site_Connector_Media::update_metadata' === $call[0] ) {
				continue;
			}
			$ids[ $call[0] ] = is_array( $call[1] ) ? ( isset( $call[1]['id'] ) ? $call[1]['id'] : $call[1]['attachment_id'] ) : $call[1];
		}
		$this->assertSame(
			array(
				'AI_Site_Connector_Content_Update::update'                => 42,
				'AI_Site_Connector_Redirects::delete'                     => 42,
				'AI_Site_Connector_REST_Controller::media_metadata_items' => 42,
				'AI_Site_Connector_Content_Update::rollback'              => 42,
				'AI_Site_Connector_Content_Trash::run'                    => 42,
				'AI_Site_Connector_Content_Update::snapshots'             => 42,
			),
			$ids
		);
	}

	public function test_featured_image_takes_digits_only_and_zero_still_removes(): void {
		foreach ( array( '1e3', '12abc', '12.9', '-1', '' ) as $bad ) {
			$message = self::run_cli( 'update_content', array( '42' ), array( 'featured-image' => $bad ) );
			$this->assertSame( '--featured-image must be an attachment ID (0 removes it).', $message, var_export( $bad, true ) );
		}
		$this->assertSame( array(), self::$calls );

		$this->assertNull( self::run_cli( 'update_content', array( '42' ), array( 'featured-image' => '0' ) ) );
		$this->assertNull( self::run_cli( 'update_content', array( '42' ), array( 'featured-image' => '7' ) ) );
		$this->assertCount( 2, self::$calls );
		$this->assertSame( 0, self::$calls[0][2]['featured_image'] );
		$this->assertSame( 7, self::$calls[1][2]['featured_image'] );
	}

	public function test_media_sideload_post_id_takes_digits_only(): void {
		$base = array( 'set-featured-image' => true );
		foreach ( array( '1e3', '12abc', '12.9', '-5', ' 12', 'abc', true, -5, 1000.0 ) as $bad ) {
			$message = self::run_cli( 'media_sideload', array( 'https://example.com/a.jpg' ), $base + array( 'post-id' => $bad ) );
			$this->assertSame( '--post-id must be a post ID (0 or empty leaves the upload unattached).', $message, var_export( $bad, true ) );
		}
		$this->assertSame( array(), self::$calls );

		foreach ( array( '42' => 42, '0' => 0, '' => 0 ) as $raw => $expected ) {
			$this->assertNull( self::run_cli( 'media_sideload', array( 'https://example.com/a.jpg' ), $base + array( 'post-id' => (string) $raw ) ), var_export( $raw, true ) );
			$this->assertSame( $expected, self::$calls[ count( self::$calls ) - 1 ][1]['post_id'] );
		}
		// wp-cli.yml defaults reach the command as ints.
		foreach ( array( 42, 0 ) as $raw ) {
			$this->assertNull( self::run_cli( 'media_sideload', array( 'https://example.com/a.jpg' ), $base + array( 'post-id' => $raw ) ), var_export( $raw, true ) );
			$this->assertSame( $raw, self::$calls[ count( self::$calls ) - 1 ][1]['post_id'] );
		}
		$this->assertNull( self::run_cli( 'media_sideload', array( 'https://example.com/a.jpg' ), array() ) );
		$this->assertSame( 0, self::$calls[ count( self::$calls ) - 1 ][1]['post_id'] );
	}
}
