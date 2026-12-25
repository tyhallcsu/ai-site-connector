<?php
/**
 * Minimal WP_Comment stub for unit tests that need instanceof WP_Comment
 * checks. Loaded on demand (not from stubs.php).
 *
 * @package AI_Site_Connector_Tests
 */

if ( ! class_exists( 'WP_Comment', false ) ) {
	class WP_Comment {
		/** @var int|string */
		public $user_id = 0;
		/** @var string */
		public $comment_author_email = '';
	}
}
