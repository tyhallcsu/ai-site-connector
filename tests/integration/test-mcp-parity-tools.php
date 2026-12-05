<?php
/**
 * MCP tools that close REST-only gaps: wp_whoami (API-21), cache purge,
 * media sideload, recent changes and the site report (API-20), and the
 * taxonomy/term lookups (API-24). Each must call the same route, with the
 * same gates, as its REST twin.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'mcp wp_whoami: own capabilities, read-only state and tool permissions, same as /me/capabilities (API-21)',
	function () {
		$editor = asc_it_user( 'editor' );
		try {
			asc_it_as_user(
				$editor,
				function () use ( $editor ) {
					update_option( AI_Site_Connector_Permissions::READ_ONLY_OPTION, 1, false );
					try {
						$mcp = asc_it_mcp_call( 'wp_whoami' );
						asc_assert( ! $mcp['is_error'], 'wp_whoami failed: ' . wp_json_encode( $mcp['data'] ) );
						$me = $mcp['data'];
						asc_assert_same( $editor, $me['user_id'], 'user_id' );
						asc_assert_same( array( 'editor' ), $me['roles'], 'roles' );
						asc_assert_same( true, $me['capabilities']['edit_others_posts'], 'editor can edit others posts' );
						asc_assert_same( false, $me['capabilities']['manage_options'], 'editor cannot manage options' );
						asc_assert_same( true, $me['read_only_mode'], 'read_only_mode' );
						asc_assert_same( true, $me['connector_enabled'], 'connector_enabled' );
						asc_assert_same( false, $me['tool_permissions']['write_content'], 'write_content in read-only mode' );
						asc_assert_same( true, $me['tool_permissions']['read_content'], 'read_content' );
						asc_assert_same( false, $me['tool_permissions']['view_diagnostics'], 'view_diagnostics needs manage_options' );

						$rest = asc_it_rest( 'GET', '/me/capabilities' );
						asc_assert_same( 200, $rest->get_status(), '/me/capabilities status' );
						asc_assert_same( $rest->get_data(), $me, 'wp_whoami differs from /me/capabilities' );
					} finally {
						delete_option( AI_Site_Connector_Permissions::READ_ONLY_OPTION );
					}
				}
			);
		} finally {
			asc_it_delete_user( $editor );
		}
	}
);
