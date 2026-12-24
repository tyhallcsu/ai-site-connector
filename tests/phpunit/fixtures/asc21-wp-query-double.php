<?php
/**
 * WP_Query double for tests/phpunit/test-asc21-api.php (R21API-01). It
 * orders $rows by post_modified DESC then ID DESC, lets
 * AI_Site_Connector_Export::apply_recent_cursor() rewrite $request as the
 * posts_pre_query filter would, and applies the keyset clause it added.
 *
 * Loaded only in that test's separate processes.
 *
 * @package AI_Site_Connector_Tests
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound, WordPress.NamingConventions

class WP_Query {
	/** @var object[] */
	public static $rows = array();
	/** @var int */
	public static $built = 0;
	/** @var object[] */
	public $posts = array();
	/** @var string */
	public $request = "SELECT wp_posts.* FROM wp_posts WHERE 1=1 AND wp_posts.post_type IN ('post') ORDER BY wp_posts.post_modified DESC, wp_posts.ID DESC";
	/** @var array */
	private $vars;

	public function __construct( $args ) {
		++self::$built;
		$this->vars = $args;
		if ( array( 'modified' => 'DESC', 'ID' => 'DESC' ) !== $args['orderby'] ) {
			throw new RuntimeException( 'recent_changes must order by modified DESC, then ID DESC' );
		}
		$rows = self::$rows;
		usort(
			$rows,
			static function ( $a, $b ) {
				$c = strcmp( $b->post_modified, $a->post_modified );
				return 0 !== $c ? $c : $b->ID - $a->ID;
			}
		);
		$pre = AI_Site_Connector_Export::apply_recent_cursor( null, $this );
		if ( is_array( $pre ) ) {
			$this->posts = $pre;
			return;
		}
		if ( preg_match( "/post_modified < '([^']+)' OR \\( wp_posts\\.post_modified = '[^']+' AND wp_posts\\.ID < (\\d+)/", $this->request, $m ) ) {
			$rows = array_values(
				array_filter(
					$rows,
					static function ( $r ) use ( $m ) {
						return $r->post_modified < $m[1] || ( $r->post_modified === $m[1] && $r->ID < (int) $m[2] );
					}
				)
			);
		}
		$this->posts = array_slice( $rows, 0, (int) $args['posts_per_page'] );
	}

	public function get( $key ) {
		return isset( $this->vars[ $key ] ) ? $this->vars[ $key ] : '';
	}

	public function set( $key, $value ) {
		$this->vars[ $key ] = $value;
	}
}
