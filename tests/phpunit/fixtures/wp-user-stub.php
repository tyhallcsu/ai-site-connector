<?php
/**
 * Minimal WP_User double for tests that run in a separate process
 * (required only there, so other tests never see it).
 *
 * @package AI_Site_Connector_Tests
 */

if ( ! class_exists( 'WP_User', false ) ) {
	/**
	 * Core's WP_User, reduced to the ID, roles, caps and names.
	 */
	class WP_User {
		/** @var int */
		public $ID = 0;
		/** @var string[] */
		public $roles = array();
		/** @var array<string, bool> */
		public $caps = array();
		/** @var string */
		public $user_login = '';
		/** @var string */
		public $display_name = '';
		/** @var string */
		public $user_nicename = '';
	}
}
