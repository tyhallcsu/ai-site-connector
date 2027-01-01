<?php
/**
 * R59QA-01: a blank-only sections list must not read as "every section".
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class ExportBundleSectionsR59QA01Test extends TestCase {

	/** @var string[] Sections the build ran. */
	private $ran = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-export-bundle.php';
		WP_Mock::userFunction( 'wp_parse_args' )->andReturnUsing(
			static function ( $args, $defaults ) {
				return array_merge( $defaults, $args );
			}
		);
		$this->ran = array();
		$ran       = &$this->ran;
		\Patchwork\redefine(
			'AI_Site_Connector_Export_Bundle::section',
			static function ( $file ) use ( &$ran ) {
				$ran[] = $file;
				return array(
					'data'      => array(),
					'truncated' => false,
					'items'     => 0,
				);
			}
		);
	}

	protected function tearDown(): void {
		\Patchwork\restoreAll();
		WP_Mock::tearDown();
	}

	public static function refused(): array {
		return array(
			'comma'         => array( ',' ),
			'spaced commas' => array( ' , , ' ),
			'space'         => array( ' ' ),
			'blank entry'   => array( array( '' ) ),
			'zero'          => array( '0' ),
		);
	}

	/**
	 * @dataProvider refused
	 * @param mixed $sections
	 */
	public function test_non_empty_value_without_a_section_is_refused( $sections ): void {
		$res = \AI_Site_Connector_Export_Bundle::build( array( 'sections' => $sections ) );
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'asc_invalid_param', $res->get_error_code() );
		$this->assertSame(
			array(
				'status' => 400,
				'param'  => 'sections',
			),
			$res->get_error_data()
		);
		$this->assertSame( array(), $this->ran );
	}

	public function test_empty_value_means_every_section_and_trailing_comma_is_skipped(): void {
		foreach ( array( '', array(), null ) as $all ) {
			$this->ran = array();
			\AI_Site_Connector_Export_Bundle::build( array( 'sections' => $all ) );
			$this->assertSame( \AI_Site_Connector_Export_Bundle::FILES, $this->ran );
		}
		$this->ran = array();
		\AI_Site_Connector_Export_Bundle::build( array( 'sections' => 'redirects.json, ' ) );
		$this->assertSame( array( 'redirects.json' ), $this->ran );
	}
}
