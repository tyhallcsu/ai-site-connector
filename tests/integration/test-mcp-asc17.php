<?php
/**
 * MCP lane asc17 against real WordPress: the listChanged fingerprint is
 * stable between requests and moves when a plugin registers a post
 * status or a REST post type (R17API-02), and a refused resources/read is
 * -32001, not -32603 (R17API-03).
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'mcp asc17: a new post status or REST post type notifies tools/list clients once (R17API-02)',
	function () {
		$keys = array_map( array( 'AI_Site_Connector_MCP_List_Changed', 'storage_key' ), array_keys( AI_Site_Connector_MCP_List_Changed::LISTS ) );
		array_map( 'delete_transient', $keys );
		$req = new WP_REST_Request( 'POST', '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp' );
		$req->set_header( 'accept', 'application/json, text/event-stream' );
		$admin = asc_it_user( 'administrator' );
		try {
			asc_it_as_user(
				$admin,
				function () use ( $req ) {
					asc_it_mcp( 'tools/list' );
					asc_it_mcp( 'resources/list' );
					AI_Site_Connector_MCP_List_Changed::observe( $req, 'ping' );
					asc_assert_same( array(), AI_Site_Connector_MCP_List_Changed::pending(), 'fingerprint not stable between requests' );
					$state = AI_Site_Connector_MCP_List_Changed::state();
					asc_assert_same( AI_SITE_CONNECTOR_VERSION, $state['version'], 'plugin version in the fingerprint' );

					register_post_status( 'asc17_review', array( 'label' => 'ASC17 review' ) );
					try {
						AI_Site_Connector_MCP_List_Changed::observe( $req, 'ping' );
						asc_assert_same( array( 'notifications/tools/list_changed', 'notifications/resources/list_changed' ), array_column( AI_Site_Connector_MCP_List_Changed::pending(), 'method' ), 'new status not notified' );
						AI_Site_Connector_MCP_List_Changed::observe( $req, 'ping' );
						asc_assert_same( array(), AI_Site_Connector_MCP_List_Changed::pending(), 'notified more than once' );
					} finally {
						unset( $GLOBALS['wp_post_statuses']['asc17_review'] );
					}

					asc_it_mcp( 'tools/list' );
					register_post_type(
						'asc17_book',
						array(
							'public'       => true,
							'show_in_rest' => true,
							'label'        => 'ASC17 books',
						)
					);
					try {
						AI_Site_Connector_MCP_List_Changed::observe( $req, 'ping' );
						asc_assert( in_array( 'notifications/tools/list_changed', array_column( AI_Site_Connector_MCP_List_Changed::pending(), 'method' ), true ), 'new REST post type not notified' );
						AI_Site_Connector_MCP_List_Changed::observe( $req, 'ping' );
						asc_assert_same( array(), AI_Site_Connector_MCP_List_Changed::pending(), 'notified more than once' );
					} finally {
						unregister_post_type( 'asc17_book' );
					}
				}
			);
		} finally {
			array_map( 'delete_transient', $keys );
			asc_it_delete_user( $admin );
		}
	}
);

asc_it(
	'mcp asc17: a refused resources/read is -32001 with the HTTP status and WordPress code in data (R17API-03)',
	function () {
		$post  = asc_it_post( array( 'post_title' => 'R17API-03 resource' ) );
		$admin = asc_it_user( 'administrator' );
		try {
			asc_it_as_user(
				$admin,
				function () use ( $post ) {
					asc_it_with_permissions(
						array( 'export_manifest' => false ),
						function () use ( $post ) {
							$read = asc_it_mcp( 'resources/read', array( 'uri' => 'wp://post/' . $post ) );
							asc_assert( isset( $read['error'] ), 'read without export_manifest succeeded' );
							asc_assert_same( -32001, $read['error']['code'], 'refusal code: ' . wp_json_encode( $read ) );
							asc_assert_same( 403, $read['error']['data']['status'], 'HTTP status in data' );
							asc_assert( is_string( $read['error']['data']['code'] ) && '' !== $read['error']['data']['code'], 'WordPress error code in data' );
						}
					);
					$missing = asc_it_mcp( 'resources/read', array( 'uri' => 'wp://post/987654321' ) );
					asc_assert_same( -32002, $missing['error']['code'], 'missing post stays -32002' );
				}
			);
		} finally {
			asc_it_delete_user( $admin );
			wp_delete_post( $post, true );
		}
	}
);
