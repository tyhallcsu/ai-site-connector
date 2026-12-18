<?php
/**
 * Minimal WP_User double for tests that run in a separate process
 * (required only there, so other tests never see it).
 *
 * @package AI_Site_Connector_Tests
 */

if ( ! class_exists( 'WP_User', false ) ) {
	/**
	 * Core's WP_User, reduced to the ID.
	 */
	class WP_User {
		/** @var int */
		public $ID = 0;
	}
}
