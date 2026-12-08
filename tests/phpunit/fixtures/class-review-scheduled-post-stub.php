<?php
/**
 * WP_Post stub plus the publish date column (declared, not dynamic), for
 * the batch "publish a scheduled post now" review proof.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

if ( ! class_exists( __NAMESPACE__ . '\\ReviewScheduledPost' ) ) {
	class ReviewScheduledPost extends \WP_Post {
		public $post_date_gmt = '';
	}
}
