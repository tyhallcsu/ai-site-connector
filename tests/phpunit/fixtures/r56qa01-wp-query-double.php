<?php
/**
 * WP_Query double for tests/phpunit/test-media-parent-prime-r56qa01.php
 * (R56QA-01): returns the fixture attachment page and counts nothing else.
 *
 * Loaded only in that test's separate processes.
 *
 * @package AI_Site_Connector_Tests
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound, WordPress.NamingConventions

class WP_Query {
	/** @var object[] */
	public static $rows = array();
	/** @var object[] */
	public $posts = array();
	/** @var int */
	public $found_posts = 0;
	/** @var array */
	private $vars;

	public function __construct( $args ) {
		$this->vars        = $args;
		$this->posts       = array_slice( self::$rows, 0, (int) $args['posts_per_page'] );
		$this->found_posts = count( self::$rows );
	}

	public function get( $key ) {
		return isset( $this->vars[ $key ] ) ? $this->vars[ $key ] : '';
	}
}
