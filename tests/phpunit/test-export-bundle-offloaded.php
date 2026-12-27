<?php
/**
 * Offloaded media counters must cover every page collected by the export.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class ExportBundleOffloadedTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-media-audit.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-export-bundle.php';
		WP_Mock::userFunction( 'wp_parse_args' )->andReturnUsing(
			static function ( $args, $defaults ) {
				return array_merge( $defaults, $args );
			}
		);
	}

	protected function tearDown(): void {
		\Patchwork\restoreAll();
		WP_Mock::tearDown();
	}

	public static function counter_cases(): array {
		return array(
			'all offloaded across 500 + 1' => array( 501, 501, true, 501, false, array( 500, 1 ) ),
			'offloaded only on page two'   => array( 501, 501, false, 1, false, array( 500, 1 ) ),
			'single page'                  => array( 3, 3, true, 3, false, array( 3 ) ),
			'truncated before offloaded'   => array( 501, 500, false, 0, true, array( 500 ) ),
			'truncated on second page'     => array( 502, 501, true, 501, true, array( 500, 1 ) ),
		);
	}

	/** @dataProvider counter_cases */
	public function test_build_aggregates_offloaded_within_scan_budget( $total, $budget, $all_offloaded, $expected, $truncated, $limits ): void {
		$calls = array();
		\Patchwork\redefine(
			'AI_Site_Connector_Media_Audit::audit',
			static function ( $args ) use ( $total, $all_offloaded, &$calls ) {
				$calls[] = $args;
				$offset = $args['offset'];
				$scanned = min( $args['limit'], $total - $offset );
				$offloaded = $all_offloaded ? $scanned : ( $offset >= 500 ? $scanned : 0 );
				// Healthy attachments yield no findings: pagination must follow
				// scanned rows, even when the exported item list stays empty.
				return array(
					'generated_at'      => 'run-' . count( $calls ),
					'total'             => $total,
					'scanned'           => $scanned,
					'clean'             => $scanned,
					'omitted_forbidden' => 0,
					'offloaded'         => $offloaded,
					'summary'           => array( 'missing_alt' => 0 ),
					'items'             => array(),
					'offset'            => $offset,
					'limit'             => $args['limit'],
					'next_offset'       => $offset + $scanned < $total ? $offset + $scanned : null,
				);
			}
		);
		$args = array( 'sections' => array( 'media-seo-audit.json' ), 'max_items' => $budget );
		$first = \AI_Site_Connector_Export_Bundle::build( $args );
		$second = \AI_Site_Connector_Export_Bundle::build( $args );
		$expected_calls = array();
		$offset = 0;
		foreach ( $limits as $limit ) {
			$expected_calls[] = array( 'offset' => $offset, 'limit' => $limit, 'mime' => 'all' );
			$offset += $limit;
		}
		$this->assertSame( array_merge( $expected_calls, $expected_calls ), $calls );
		$file = 'media-seo-audit.json';
		$this->assertTrue( $first['index'][ $file ]['ok'] );
		$data = $first['files'][ $file ];
		$this->assertSame( $expected, $data['offloaded'] );
		$this->assertSame( $budget, $data['scanned'] );
		$this->assertSame( $budget, $data['clean'] );
		$this->assertSame( $total, $data['total'] );
		$this->assertSame( 0, $data['omitted_forbidden'] );
		$this->assertSame( array( 'missing_alt' => 0 ), $data['summary'] );
		$this->assertSame( array(), $data['items'] );
		$this->assertSame( 0, $data['count'] );
		$this->assertSame( 0, $first['index'][ $file ]['items'] );
		$this->assertSame( $truncated, $data['truncated'] );
		$this->assertSame( $truncated, $first['index'][ $file ]['truncated'] );
		$this->assertSame( ! $truncated, $first['index'][ $file ]['complete'] );
		$this->assertSame( $truncated ? array( 'truncated' ) : array(), $first['index'][ $file ]['limitations'] );
		$this->assertArrayNotHasKey( 'generated_at', $data );
		$this->assertArrayNotHasKey( 'next_offset', $data );
		$this->assertSame( $data, $second['files'][ $file ] );
		$this->assertSame( $first['index'], $second['index'] );
		$this->assertSame( hash( 'sha256', \AI_Site_Connector_Export_Bundle::encode( $data ) ), $first['index'][ $file ]['sha256'] );
	}
}
