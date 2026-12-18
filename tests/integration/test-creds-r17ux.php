<?php
/**
 * R17UX-01: the user pickers list AI users and connector-password holders
 * (however their logins sort) and reach other users only by search.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'creds: pickers list AI users and connector-password holders, others by search (R17UX-01)',
	function () {
		$suffix   = strtolower( wp_generate_password( 6, false ) );
		$ai_user  = wp_insert_user(
			array(
				'user_login' => 'zzzz_asc_it_ai_' . $suffix,
				'user_pass'  => wp_generate_password( 24 ),
				'user_email' => 'zzzz-asc-it-ai-' . $suffix . '@example.test',
				'role'       => AI_SITE_CONNECTOR_OPERATOR_ROLE,
			)
		);
		$customer = wp_insert_user(
			array(
				'user_login' => 'aaaa_asc_it_customer_' . $suffix,
				'user_pass'  => wp_generate_password( 24 ),
				'user_email' => 'aaaa-asc-it-customer-' . $suffix . '@example.test',
				'role'       => 'subscriber',
			)
		);
		$holder   = asc_it_user( 'editor' );
		asc_assert( is_int( $ai_user ) && is_int( $customer ), 'could not create fixtures' );
		try {
			$minted = AI_Site_Connector_Application_Passwords::create_for_user( $holder, 'asc-it-r17ux01' );
			asc_assert( is_array( $minted ), 'could not mint' );

			$ids = wp_list_pluck( AI_Site_Connector_User_Manager::list_candidate_users(), 'ID' );
			$ids = array_map( 'intval', $ids );
			asc_assert( in_array( $ai_user, $ids, true ), 'AI user missing from the picker' );
			asc_assert( ! in_array( $customer, $ids, true ), 'unrelated customer listed without a search' );

			asc_assert( in_array( $holder, AI_Site_Connector_User_Manager::credential_holder_ids(), true ), 'holder of a connector password not found' );

			$found = array_map( 'intval', wp_list_pluck( AI_Site_Connector_User_Manager::list_candidate_users( array(), 'asc_it_customer_' . $suffix ), 'ID' ) );
			asc_assert( in_array( $customer, $found, true ), 'search did not find the customer' );
			asc_assert( in_array( $ai_user, $found, true ), 'search dropped the AI user' );

			$pre = array_map( 'intval', wp_list_pluck( AI_Site_Connector_User_Manager::list_candidate_users( array( $customer ) ), 'ID' ) );
			asc_assert( in_array( $customer, $pre, true ), 'preselected user missing' );

			asc_assert( AI_Site_Connector_User_Manager::is_pickable( $customer ), 'existing user not pickable' );
			asc_assert( ! AI_Site_Connector_User_Manager::is_pickable( 0 ), 'user 0 pickable' );
		} finally {
			asc_it_delete_user( $ai_user );
			asc_it_delete_user( $customer );
			asc_it_delete_user( $holder );
		}
	}
);
