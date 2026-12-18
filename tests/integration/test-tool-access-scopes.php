<?php
/**
 * One access model for scoped credentials (round 5, asc6-tools):
 * MCP tools/list, resources/list, wp_whoami and GET /tools all apply the
 * Application Password's route scopes (R5API-01, R5API-03), and the
 * tools.listChanged fingerprint moves when the scopes or the ACF and
 * WooCommerce integrations change (R5API-04).
 *
 * @package AI_Site_Connector_Tests
 */

/**
 * Run $fn as the current user signed in with a fresh Application Password
 * limited to $scopes, then revoke it.
 *
 * @param array    $scopes Stored route scopes.
 * @param callable $fn     Receives the password UUID.
 * @return mixed
 */
function asc_it_r5api_scoped( array $scopes, $fn ) {
	$user = get_current_user_id();
	list( , $item ) = WP_Application_Passwords::create_new_application_password( $user, array( 'name' => 'asc-it-r5api' ) );
	$uuid = $item['uuid'];
	AI_Site_Connector_App_Password_Meta::set_extras( $user, $uuid, array( 'scopes' => $scopes ) );
	AI_Site_Connector_App_Password_Resolver::reset_cache();
	AI_Site_Connector_App_Password_Resolver::capture_uuid( wp_get_current_user(), array( 'uuid' => $uuid ) );
	try {
		return $fn( $uuid );
	} finally {
		AI_Site_Connector_App_Password_Resolver::reset_cache();
		WP_Application_Passwords::delete_application_password( $user, $uuid );
		AI_Site_Connector_App_Password_Meta::delete_extras( $user, $uuid );
	}
}

/**
 * Scopes for the MCP endpoint plus the given extra routes.
 *
 * @param array $extra Extra scopes.
 * @return array
 */
function asc_it_r5api_scopes( array $extra ) {
	return array_merge( array( array( 'method' => 'POST', 'route' => '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp' ) ), $extra );
}

asc_it(
	'tool access: a scoped password sees out-of-scope tools as UNAVAILABLE in tools/list, GET /tools and whoami (R5API-01, R5API-03)',
	function () {
		$ns     = '/' . AI_SITE_CONNECTOR_REST_NAMESPACE;
		$scopes = asc_it_r5api_scopes(
			array(
				array( 'method' => 'GET', 'route' => $ns . '/me/capabilities' ),
				array( 'method' => 'GET', 'route' => $ns . '/tools' ),
				array( 'method' => 'GET', 'route' => '/wp/v2/pages' ),
			)
		);
		asc_it_r5api_scoped(
			$scopes,
			function () {
				$tools = array();
				foreach ( asc_it_mcp( 'tools/list' )['result']['tools'] as $tool ) {
					$tools[ $tool['name'] ] = $tool;
				}
				// Plugin route outside the scopes.
				asc_assert_same( false, $tools['wp_health']['_meta']['ai-site-connector/allowed'], 'wp_health flag' );
				asc_assert_same( 'scope_off', $tools['wp_health']['_meta']['ai-site-connector/reason'], 'wp_health reason' );
				asc_assert_same( 0, strpos( $tools['wp_health']['description'], 'UNAVAILABLE' ), 'wp_health description' );
				// Plugin route inside the scopes.
				asc_assert_same( true, $tools['wp_whoami']['_meta']['ai-site-connector/allowed'], 'wp_whoami flag' );
				// Core proxy: /wp/v2/pages is in scope, so wp_list_posts can list pages.
				asc_assert_same( true, $tools['wp_list_posts']['_meta']['ai-site-connector/allowed'], 'wp_list_posts flag' );
				// In-process read tool on a fixed core route outside the scopes.
				asc_assert_same( 'scope_off', $tools['wp_list_comments']['_meta']['ai-site-connector/reason'], 'wp_list_comments reason' );

				// The flag predicts the real outcome.
				$health = asc_it_mcp_call( 'wp_health' );
				asc_assert( $health['is_error'], 'flagged wp_health was not refused' );
				asc_assert( ! asc_it_mcp_call( 'wp_whoami' )['is_error'], 'allowed whoami was refused' );

				// GET /tools gives the same verdict.
				$res = asc_it_rest( 'GET', '/tools' );
				asc_assert_same( 200, $res->get_status(), 'GET /tools status' );
				$rest = array();
				foreach ( $res->get_data()['tools'] as $tool ) {
					$rest[ $tool['name'] ] = $tool;
				}
				asc_assert_same( false, $rest['health']['allowed'], 'GET /tools health allowed' );
				asc_assert_same( 'scope_off', $rest['health']['reason'], 'GET /tools health reason' );
				asc_assert_same( true, $rest['whoami']['allowed'], 'GET /tools whoami allowed' );
				// MCP-only tools are listed too, with the tools/list verdict (R5API-25).
				asc_assert_same( 'mcp', $rest['wp_list_comments']['surface'], 'GET /tools wp_list_comments surface' );
				asc_assert_same( 'scope_off', $rest['wp_list_comments']['reason'], 'GET /tools wp_list_comments reason' );
				asc_assert_same( true, $rest['wp_list_posts']['allowed'], 'GET /tools wp_list_posts allowed' );

				// whoami reports it too.
				$me = asc_it_rest( 'GET', '/me/capabilities' )->get_data();
				asc_assert_same( true, $me['route_scoped'], 'whoami route_scoped' );
				asc_assert_same( false, $me['tools']['health']['allowed'], 'whoami tools.health' );
				asc_assert_same( 'scope_off', $me['tools']['health']['reason'], 'whoami tools.health reason' );
				asc_assert_same( true, $me['tools']['whoami']['allowed'], 'whoami tools.whoami' );
			}
		);
	}
);

asc_it(
	'tool access: GET /tools allowed matches MCP for admin-only tools and dry-run-only tools (R5API-03)',
	function () {
		$editor = asc_it_user( 'editor' );
		try {
			asc_it_as_user(
				$editor,
				function () {
					$rest = array();
					foreach ( asc_it_rest( 'GET', '/tools' )->get_data()['tools'] as $tool ) {
						$rest[ $tool['name'] ] = $tool;
					}
					$mcp = array();
					foreach ( asc_it_mcp( 'tools/list' )['result']['tools'] as $tool ) {
						$mcp[ $tool['name'] ] = $tool;
					}
					foreach ( $rest as $name => $tool ) {
						if ( empty( $tool['mcp_tool'] ) || ! isset( $mcp[ $tool['mcp_tool'] ] ) ) {
							continue;
						}
						$meta = $mcp[ $tool['mcp_tool'] ]['_meta'];
						asc_assert_same( $meta['ai-site-connector/allowed'], $tool['allowed'], $name . ' allowed' );
						asc_assert_same( ! empty( $meta['ai-site-connector/dry_run_only'] ), $tool['dry_run_only'], $name . ' dry_run_only' );
					}
					// wp_self_test needs manage_options: refused on both surfaces.
					asc_assert_same( 'wp_cap', $rest['mcp_self_test']['reason'], 'mcp_self_test reason' );
				}
			);
		} finally {
			asc_it_delete_user( $editor );
		}
	}
);

asc_it(
	'tool access: resources/list drops resources whose route is out of scope (R5API-01)',
	function () {
		asc_it_r5api_scoped(
			asc_it_r5api_scopes( array() ),
			function () {
				$list = asc_it_mcp( 'resources/list' );
				asc_assert_same( array(), $list['result']['resources'], 'endpoint-only password listed resources' );
			}
		);
	}
);

asc_it(
	'mcp tools.listChanged: a scope edit or an ACF toggle after tools/list queues a notification (R5API-04)',
	function () {
		$req = new WP_REST_Request( 'POST', '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp' );
		$req->set_header( 'accept', 'application/json, text/event-stream' );
		asc_it_r5api_scoped(
			asc_it_r5api_scopes( array( array( 'method' => 'GET', 'route' => '/wp/v2/posts' ) ) ),
			function ( $uuid ) use ( $req ) {
				$key  = AI_Site_Connector_MCP_List_Changed::TRANSIENT_PREFIX . md5( get_current_user_id() . '|' . $uuid );
				$keys = array_map( array( 'AI_Site_Connector_MCP_List_Changed', 'storage_key' ), array_keys( AI_Site_Connector_MCP_List_Changed::LISTS ) );
				asc_assert_same( $key, $keys[0], 'tools/list fingerprint key is unchanged (R16API-04)' );
				array_map( 'delete_transient', $keys );
				try {
					asc_it_mcp( 'tools/list' );
					AI_Site_Connector_MCP_List_Changed::observe( $req, 'ping' );
					asc_assert_same( array(), AI_Site_Connector_MCP_List_Changed::pending(), 'nothing changed' );

					AI_Site_Connector_App_Password_Meta::set_scopes( get_current_user_id(), $uuid, asc_it_r5api_scopes( array( array( 'method' => 'GET', 'route' => '/wp/v2/pages' ) ) ) );
					AI_Site_Connector_MCP_List_Changed::observe( $req, 'ping' );
					asc_assert_same( 'notifications/tools/list_changed', AI_Site_Connector_MCP_List_Changed::pending()[0]['method'], 'scope edit notified' );

					$flip = AI_Site_Connector_Integrations::acf_active() ? '__return_false' : '__return_true';
					asc_it_with_filter(
						'ai_site_connector_acf_active',
						$flip,
						function () use ( $req ) {
							AI_Site_Connector_MCP_List_Changed::observe( $req, 'ping' );
							asc_assert_same( 'notifications/tools/list_changed', AI_Site_Connector_MCP_List_Changed::pending()[0]['method'], 'ACF toggle notified' );
						}
					);
				} finally {
					array_map( 'delete_transient', $keys );
				}
			}
		);
	}
);
