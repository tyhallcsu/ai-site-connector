<?php
/**
 * Role capability synchronization avoids writes until the filtered caps change.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'roles: unchanged caps skip option writes and filtered changes resync once',
	function () {
		$writes = 0;
		$grant = static function ( $caps ) {
			$caps['asc_it_fake_cap'] = true;
			return $caps;
		};
		$deny = static function ( $caps ) {
			$caps['asc_it_fake_cap'] = false;
			return $caps;
		};
		AI_Site_Connector_Roles::ensure_role();
		global $wpdb;
		$hook = 'pre_update_option_' . $wpdb->prefix . 'user_roles';
		// Observe attempts too: WordPress may otherwise suppress identical SQL writes.
		$watch = static function ( $value ) use ( &$writes ) {
			++$writes;
			return $value;
		};
		add_filter( $hook, $watch );
		try {
			AI_Site_Connector_Roles::ensure_role();
			AI_Site_Connector_Roles::ensure_role();
			asc_assert_same( 0, $writes, 'unchanged capabilities still serialize/update roles' );
			asc_it_with_filter( 'ai_site_connector_operator_caps', $grant, function () use ( &$writes ) {
				AI_Site_Connector_Roles::ensure_role();
				asc_assert( get_role( AI_SITE_CONNECTOR_OPERATOR_ROLE )->has_cap( 'asc_it_fake_cap' ), 'filtered grant not synchronized' );
				$before = $writes;
				AI_Site_Connector_Roles::ensure_role();
				asc_assert_same( $before, $writes, 'filtered caps synchronized repeatedly' );
			} );
			asc_it_with_filter( 'ai_site_connector_operator_caps', $deny, function () {
				AI_Site_Connector_Roles::ensure_role();
				asc_assert( ! get_role( AI_SITE_CONNECTOR_OPERATOR_ROLE )->has_cap( 'asc_it_fake_cap' ), 'filtered revoke not synchronized' );
			} );
		} finally {
			remove_filter( $hook, $watch );
			get_role( AI_SITE_CONNECTOR_OPERATOR_ROLE )->remove_cap( 'asc_it_fake_cap' );
			AI_Site_Connector_Roles::ensure_role();
		}
	}
);
