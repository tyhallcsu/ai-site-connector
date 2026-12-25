<?php
/**
 * Minimal WP_REST_Server stub for unit tests: get_raw_data() returns the
 * raw request body from $GLOBALS['asc_ut_raw_body'] instead of php://input.
 *
 * @package AI_Site_Connector_Tests
 */

if ( ! class_exists( 'WP_REST_Server', false ) ) {
	// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound, Generic.Classes.DuplicateClassName.Found -- Test stub.
	class WP_REST_Server {
		/**
		 * Raw request body.
		 *
		 * @return string
		 */
		public static function get_raw_data() {
			return isset( $GLOBALS['asc_ut_raw_body'] ) ? (string) $GLOBALS['asc_ut_raw_body'] : '';
		}
	}
}
