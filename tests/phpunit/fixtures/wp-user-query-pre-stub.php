<?php
/**
 * Minimal WP_User_Query double, as pre_user_query actions see it: the
 * prepared SQL pieces and query vars, never run (R31QA-01). Required only
 * by tests that run in a separate process.
 *
 * @package AI_Site_Connector_Tests
 */

if ( ! class_exists( 'WP_User_Query', false ) ) {
	/**
	 * Core's WP_User_Query, reduced to what pre_user_query reads.
	 */
	class WP_User_Query {
		/** @var string */
		public $query_fields = '';
		/** @var string */
		public $query_orderby = '';
		/** @var array<string, mixed> */
		public $query_vars = array();

		/**
		 * @param array<string, mixed> $vars    Query vars.
		 * @param string               $fields  SELECT list.
		 * @param string               $orderby ORDER BY clause.
		 */
		public function __construct( array $vars = array(), string $fields = '', string $orderby = '' ) {
			$this->query_vars    = $vars;
			$this->query_fields  = $fields;
			$this->query_orderby = $orderby;
		}
	}
}
