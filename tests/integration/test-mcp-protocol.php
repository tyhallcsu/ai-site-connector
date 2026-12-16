<?php
/**
 * MCP protocol conformance against real WordPress (API-37, QA-16):
 * notifications, version negotiation, JSON-RPC error codes, argument
 * validation, tool results, permission denials and read-only mode.
 *
 * @package AI_Site_Connector_Tests
 */

// phpcs:disable WordPress.WP.AlternativeFunctions

/**
 * POST a raw JSON-RPC message to the MCP route in-process.
 *
 * @param array $message Message, encoded as-is (no id is added).
 * @param array $headers Request headers.
 * @return WP_REST_Response
 */
function asc_it_mcp_raw( array $message, array $headers = array() ) {
	$req = new WP_REST_Request( 'POST', '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp' );
	$req->set_header( 'content-type', 'application/json' );
	foreach ( $headers as $k => $v ) {
		$req->set_header( $k, $v );
	}
	$req->set_body( wp_json_encode( $message ) );
	return asc_it_response( rest_do_request( $req ) );
}

asc_it(
	'mcp protocol: notifications/initialized gets 202 and an empty body (API-02)',
	function () {
		$res = asc_it_mcp_raw( array( 'jsonrpc' => '2.0', 'method' => 'notifications/initialized' ) );
		asc_assert_same( 202, $res->get_status(), 'notification status' );
		asc_assert_same( null, $res->get_data(), 'notification body' );

		// What the REST server prints for it: nothing.
		$req = new WP_REST_Request( 'POST', '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp' );
		ob_start();
		$served = apply_filters( 'rest_pre_serve_request', false, $res, $req, rest_get_server() );
		$out    = ob_get_clean();
		asc_assert( true === $served, 'the 202 body was not suppressed' );
		asc_assert_same( '', $out, 'printed body' );

		$reply = asc_it_mcp_raw( array( 'jsonrpc' => '2.0', 'id' => 'srv-1', 'result' => array() ) );
		asc_assert_same( 202, $reply->get_status(), 'client response status' );
	}
);

asc_it(
	'mcp protocol: ping returns an empty result object (API-37)',
	function () {
		$res = asc_it_mcp_raw( array( 'jsonrpc' => '2.0', 'id' => 'p1', 'method' => 'ping' ) );
		asc_assert_same( 200, $res->get_status(), 'ping status' );
		$data = $res->get_data();
		asc_assert_same( 'p1', $data['id'], 'ping id' );
		asc_assert_same( '{}', wp_json_encode( $data['result'] ), 'ping result' );
	}
);

asc_it(
	'mcp protocol: initialize negotiates the version and checks MCP-Protocol-Version (API-03)',
	function () {
		foreach ( array( '2025-03-26', '2025-06-18', '2025-11-25' ) as $version ) {
			$res = asc_it_mcp( 'initialize', array( 'protocolVersion' => $version ) );
			asc_assert_same( $version, $res['result']['protocolVersion'], "negotiated {$version}" );
		}
		$res = asc_it_mcp( 'initialize', array( 'protocolVersion' => '1999-01-01' ) );
		asc_assert_same( AI_Site_Connector_MCP_Server::SUPPORTED_PROTOCOL_VERSIONS[0], $res['result']['protocolVersion'], 'unsupported version fallback' );

		$ok = asc_it_mcp_raw( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping' ), array( 'MCP-Protocol-Version' => '2025-06-18' ) );
		asc_assert_same( 200, $ok->get_status(), 'supported header' );
		$bad = asc_it_mcp_raw( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping' ), array( 'MCP-Protocol-Version' => '1999-01-01' ) );
		asc_assert_same( 400, $bad->get_status(), 'unsupported header' );
	}
);

/**
 * Count audit-log rows for one action.
 */
function asc_it_audit_count( $action ) {
	global $wpdb;
	$table = AI_Site_Connector_Audit_Log::table_name();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE action = %s", $action ) );
}

asc_it(
	'mcp protocol: unknown tool is -32602, bad arguments are an isError result (API-04)',
	function () {
		$res = asc_it_mcp( 'tools/call', array( 'name' => 'wp_no_such_tool', 'arguments' => (object) array() ) );
		asc_assert_same( -32602, $res['error']['code'], 'unknown tool code' );

		$bad = asc_it_mcp_call( 'wp_get_post', array( 'id' => 'not-a-number' ) );
		asc_assert( $bad['is_error'], 'bad id was not a tool error' );
		asc_assert_same( 'asc_invalid_arguments', $bad['data']['code'], 'bad id code' );
		asc_assert_same( 400, $bad['data']['status'], 'bad id status' );

		$missing = asc_it_mcp_call( 'wp_list_content_snapshots', array() );
		asc_assert( $missing['is_error'] && 'asc_invalid_arguments' === $missing['data']['code'], 'missing post_id: ' . wp_json_encode( $missing['data'] ) );
	}
);

asc_it(
	'mcp protocol: arguments are validated against inputSchema before acting (API-05)',
	function () {
		$post = asc_it_post( array( 'post_title' => 'Validation target' ) );
		try {
			// Before: (int) array(5) === 1, so this fetched post 1.
			$arr = asc_it_mcp_call( 'wp_get_post', array( 'id' => array( $post ) ) );
			asc_assert( $arr['is_error'] && 'asc_invalid_arguments' === $arr['data']['code'], 'array id accepted: ' . wp_json_encode( $arr['data'] ) );

			asc_it_with_permissions(
				array( 'write_content' => true ),
				function () use ( $post ) {
					$before = asc_it_db_fingerprint();
					// Before: (string) array() === "Array" became the post title.
					$create = asc_it_mcp_call( 'wp_create_post', array( 'title' => array( 'x' ), 'content' => 'body' ) );
					asc_assert( $create['is_error'] && 'asc_invalid_arguments' === $create['data']['code'], 'array title accepted' );
					$update = asc_it_mcp_call( 'wp_update_post', array( 'id' => $post, 'title' => array( 'x' ) ) );
					asc_assert( $update['is_error'], 'array title accepted on update' );
					$content = asc_it_mcp_call( 'wp_update_content', array( 'post_id' => $post, 'changes' => array( 'a', 'b' ), 'dry_run' => false ) );
					asc_assert( $content['is_error'] && 'asc_invalid_arguments' === $content['data']['code'], 'list changes accepted' );
					asc_assert_same( $before, asc_it_db_fingerprint(), 'rejected arguments mutated the DB' );
				}
			);
			asc_assert_same( 'Validation target', get_post_field( 'post_title', $post ), 'post title changed' );

			$ok = asc_it_mcp_call( 'wp_get_post', array( 'id' => (string) $post ) );
			asc_assert( ! $ok['is_error'] && $post === $ok['data']['id'], 'numeric-string id rejected' );
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'mcp protocol: a PHP Error in a tool is a JSON-RPC -32603 and is audit-logged (API-06)',
	function () {
		// Thrown from inside the tool (sanitize_key on post_type), not from a
		// nested rest_do_request(), so the REST server's dispatch stack stays clean.
		$boom   = function ( $sanitized, $raw ) {
			if ( 'asc-it-type-error' === $raw ) {
				throw new TypeError( 'synthetic type error' );
			}
			return $sanitized;
		};
		$before = asc_it_audit_count( 'mcp_tool_failed' );
		$res    = asc_it_with_filter(
			'sanitize_key',
			$boom,
			function () {
				return asc_it_mcp( 'tools/call', array( 'name' => 'wp_get_post', 'arguments' => (object) array( 'id' => 1, 'post_type' => 'asc-it-type-error' ) ) );
			},
			10,
			2
		);
		asc_assert_same( -32603, $res['error']['code'], 'TypeError not mapped to -32603: ' . wp_json_encode( $res ) );
		asc_assert( false === strpos( $res['error']['message'], 'synthetic type error' ), 'Error message leaked to the client' );
		asc_assert_same( $before + 1, asc_it_audit_count( 'mcp_tool_failed' ), 'failure not audit-logged' );
	}
);

asc_it(
	'mcp protocol: wp_get_post returns raw block markup to editors and view context to readers (API-12, SEC-04)',
	function () {
		$markup = "<!-- wp:paragraph -->\n<p>Raw body [gallery ids=\"1\"]</p>\n<!-- /wp:paragraph -->";
		// Authored by the admin running the suite, so the contributor below can read it but not edit it.
		$post = asc_it_post( array( 'post_title' => 'Raw content', 'post_content' => $markup, 'post_author' => get_current_user_id() ) );
		// read_content needs edit_posts (SEC-04): a contributor passes the tool gate
		// but cannot edit another user's published post, so gets the view context.
		$contrib = asc_it_user( 'contributor' );
		$sub     = asc_it_user( 'subscriber' );
		try {
			$res = asc_it_mcp_call( 'wp_get_post', array( 'id' => $post ) );
			asc_assert( ! $res['is_error'], 'admin get failed: ' . wp_json_encode( $res['data'] ) );
			asc_assert( isset( $res['data']['content']['raw'] ), 'edit context not used: no content.raw' );
			asc_assert_same( $markup, $res['data']['content']['raw'], 'raw content' );
			asc_assert_same( 'Raw content', $res['data']['title']['raw'], 'raw title' );

			$reader = asc_it_as_user(
				$contrib,
				function () use ( $post ) {
					asc_assert( current_user_can( 'edit_posts' ) && ! current_user_can( 'edit_post', $post ), 'contributor fixture has the wrong capabilities' );
					return asc_it_mcp_call( 'wp_get_post', array( 'id' => $post ) );
				}
			);
			asc_assert( ! $reader['is_error'], 'contributor could not read a published post: ' . wp_json_encode( $reader['data'] ) );
			asc_assert( ! isset( $reader['data']['content']['raw'] ), 'contributor got raw content of a post they cannot edit' );
			asc_assert( ! isset( $reader['data']['title']['raw'] ), 'contributor got the raw title of a post they cannot edit' );
			asc_assert( isset( $reader['data']['content']['rendered'] ), 'contributor got no rendered content' );

			// A subscriber lacks edit_posts, so the read_content tool itself is refused (SEC-04).
			$denied = asc_it_as_user(
				$sub,
				function () use ( $post ) {
					return asc_it_mcp_call( 'wp_get_post', array( 'id' => $post ) );
				}
			);
			asc_assert( $denied['is_error'], 'subscriber was allowed to use wp_get_post: ' . wp_json_encode( $denied['data'] ) );
			asc_assert_same( 'rest_forbidden_tool', $denied['data']['code'], 'subscriber refusal code' );
			asc_assert_same( 403, $denied['data']['status'], 'subscriber refusal status' );
			asc_assert( false === strpos( wp_json_encode( $denied ), 'Raw body' ), 'post content leaked to a subscriber' );
		} finally {
			wp_delete_post( $post, true );
			asc_it_delete_user( $contrib );
			asc_it_delete_user( $sub );
		}
	}
);

asc_it(
	'mcp protocol: tool results carry structuredContent that matches outputSchema (API-08)',
	function () {
		$res = asc_it_mcp( 'tools/call', array( 'name' => 'wp_health', 'arguments' => (object) array() ) );
		asc_assert( isset( $res['result']['structuredContent'] ), 'no structuredContent: ' . wp_json_encode( $res ) );
		asc_assert_same( json_decode( $res['result']['content'][0]['text'], true ), $res['result']['structuredContent'], 'structuredContent differs from the text block' );

		$plugins = asc_it_mcp( 'tools/call', array( 'name' => 'wp_list_plugins', 'arguments' => (object) array() ) );
		$items   = $plugins['result']['structuredContent']['items'];
		asc_assert( is_array( $items ) && count( $items ) > 0, 'plugin list not wrapped in items' );
		asc_assert_same( json_decode( $plugins['result']['content'][0]['text'], true ), $items, 'plugin text block changed shape' );

		$missing = asc_it_mcp( 'tools/call', array( 'name' => 'wp_get_post', 'arguments' => (object) array( 'id' => 987654321 ) ) );
		asc_assert( ! empty( $missing['result']['isError'] ), 'missing post not an error' );
		asc_assert_same( 404, $missing['result']['structuredContent']['status'], 'error structuredContent' );

		foreach ( asc_it_mcp( 'tools/list' )['result']['tools'] as $tool ) {
			asc_assert_same( 'object', $tool['outputSchema']['type'], $tool['name'] . ' outputSchema' );
		}
	}
);

asc_it(
	'mcp protocol: wp_list_posts reports totals and pages past the first page (API-11)',
	function () {
		$ids = array();
		for ( $i = 1; $i <= 5; $i++ ) {
			$ids[] = asc_it_post( array( 'post_title' => 'ASC paging ' . $i, 'post_status' => 'draft', 'post_date' => '2020-01-0' . $i . ' 10:00:00' ) );
		}
		try {
			$args  = array( 'status' => 'draft', 'search' => 'ASC paging', 'per_page' => 2 );
			$first = asc_it_mcp( 'tools/call', array( 'name' => 'wp_list_posts', 'arguments' => (object) $args ) );
			$sc    = $first['result']['structuredContent'];
			asc_assert_same( 5, $sc['total'], 'total' );
			asc_assert_same( 3, $sc['total_pages'], 'total_pages' );
			asc_assert_same( 2, count( $sc['items'] ), 'page size' );
			asc_assert_same( true, $sc['has_more'], 'has_more' );
			asc_assert_same( 2, $sc['next_page'], 'next_page' );
			asc_assert_same( 2, count( json_decode( $first['result']['content'][0]['text'], true ) ), 'text block 1 is still the item array' );
			$text_paging = json_decode( $first['result']['content'][1]['text'], true );
			asc_assert_same( 5, $text_paging['pagination']['total'], 'text pagination' );

			$seen = array();
			for ( $page = 1; $page <= 3; $page++ ) {
				$res  = asc_it_mcp_call( 'wp_list_posts', array_merge( $args, array( 'page' => $page ) ) );
				$seen = array_merge( $seen, array_map( 'intval', wp_list_pluck( $res['data'], 'id' ) ) );
			}
			sort( $seen );
			asc_assert_same( $ids, $seen, 'paging by page did not visit every post exactly once' );

			$off = asc_it_mcp( 'tools/call', array( 'name' => 'wp_list_posts', 'arguments' => (object) array_merge( $args, array( 'offset' => 4 ) ) ) );
			$osc = $off['result']['structuredContent'];
			asc_assert_same( 1, count( $osc['items'] ), 'offset page size' );
			asc_assert_same( false, $osc['has_more'], 'offset has_more' );
			asc_assert_same( null, $osc['next_offset'], 'offset next_offset' );
		} finally {
			foreach ( $ids as $id ) {
				wp_delete_post( $id, true );
			}
		}
	}
);

asc_it(
	'mcp protocol: readOnlyHint is false for every tool that needs write_content (API-07)',
	function () {
		// A tool is read-only exactly when every permission it needs is in the
		// 'read' category. write_content is a 'write' permission, so every
		// tool that needs it must say readOnlyHint=false; so must the other
		// write tools (purge_cache, upload_media), which an MCP client must
		// never auto-approve as read-only.
		$ops     = AI_Site_Connector_Access_Preview::operations();
		$catalog = AI_Site_Connector_Permissions::catalog();
		$saw     = false;
		foreach ( asc_it_mcp( 'tools/list' )['result']['tools'] as $tool ) {
			$op     = $ops[ 'mcp:' . $tool['name'] ];
			$perms  = array_merge( (array) $op['tools'], isset( $op['apply_tools'] ) ? (array) $op['apply_tools'] : array() );
			$writes = false;
			foreach ( $perms as $perm ) {
				asc_assert( isset( $catalog[ $perm ] ), $tool['name'] . ' needs unknown permission ' . $perm );
				$writes = $writes || 'read' !== $catalog[ $perm ]['category'];
			}
			if ( in_array( AI_Site_Connector_Permissions::TOOL_WRITE_CONTENT, $perms, true ) ) {
				$saw = true;
				asc_assert_same( false, $tool['annotations']['readOnlyHint'], $tool['name'] . ' needs write_content but claims readOnlyHint' );
			}
			asc_assert( '' !== $tool['title'], $tool['name'] . ' has no title' );
			asc_assert_same( ! $writes, $tool['annotations']['readOnlyHint'], $tool['name'] . ' readOnlyHint' );
		}
		asc_assert( $saw, 'no tool needs write_content' );
	}
);

asc_it(
	'mcp protocol: text blocks are compact JSON and wp_get_post honours fields and compact (R5API-13, R5API-14)',
	function () {
		$post = asc_it_post( array( 'post_title' => 'Lean', 'post_content' => '<!-- wp:paragraph --><p>Body</p><!-- /wp:paragraph -->', 'post_author' => get_current_user_id() ) );
		try {
			$full = asc_it_mcp( 'tools/call', array( 'name' => 'wp_get_post', 'arguments' => (object) array( 'id' => $post ) ) );
			$text = $full['result']['content'][0]['text'];
			asc_assert( false === strpos( $text, "\n" ), 'text block is pretty-printed' );
			asc_assert_same( json_decode( $text, true ), $full['result']['structuredContent'], 'structuredContent still matches the text' );

			$lean = asc_it_mcp_call( 'wp_get_post', array( 'id' => $post, 'fields' => array( 'id', 'content' ) ) );
			asc_assert( ! $lean['is_error'], 'fields: ' . wp_json_encode( $lean['data'] ) );
			asc_assert_same( array( 'id', 'content' ), array_keys( $lean['data'] ), 'only the requested fields' );
			asc_assert( isset( $lean['data']['content']['raw'] ), 'edit context kept with fields' );

			$compact = asc_it_mcp_call( 'wp_get_post', array( 'id' => $post, 'fields' => array( 'id', 'title', 'content' ), 'compact' => true ) );
			asc_assert_same( 'Lean', $compact['data']['title'], 'compact title is the raw string' );
			asc_assert_same( '<!-- wp:paragraph --><p>Body</p><!-- /wp:paragraph -->', $compact['data']['content'], 'compact content is the raw markup' );
		} finally {
			wp_delete_post( $post, true );
		}
	}
);
