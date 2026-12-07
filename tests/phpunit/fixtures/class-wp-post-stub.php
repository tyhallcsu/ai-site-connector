<?php
/**
 * Minimal WP_Post stub for unit tests that need instanceof WP_Post checks.
 * Loaded on demand (not from stubs.php) so other suites keep their own
 * WP_Post assumptions.
 *
 * @package AI_Site_Connector_Tests
 */

if ( ! class_exists( 'WP_Post' ) ) {
	class WP_Post {
		public $ID                = 0;
		public $post_type         = 'post';
		public $post_status       = 'publish';
		public $post_name         = '';
		public $post_title        = '';
		public $post_parent       = 0;
		public $post_password     = '';
		public $post_author       = 0;
		public $post_modified     = '2026-01-01 00:00:00';
		public $post_modified_gmt = '2026-01-01 00:00:00';
		public $post_excerpt      = '';
		public $post_content      = '';

		/**
		 * @param array $props Property overrides.
		 */
		public function __construct( $props = array() ) {
			foreach ( (array) $props as $k => $v ) {
				$this->$k = $v;
			}
		}
	}
}
