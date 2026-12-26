<?php
/**
 * Extension tools on real WordPress: block-level edits (FEAT-28), batch
 * content updates (FEAT-25), the single-site answer of the network tools
 * (FEAT-27; the multisite path is tests/multisite/network-sites.php) and
 * the absence of the ACF / WooCommerce tools when those plugins are not
 * installed (API-26).
 *
 * @package AI_Site_Connector_Tests
 */

/**
 * Block markup fixture: paragraph, group(paragraph), paragraph.
 *
 * @return string
 */
function asc_it_block_fixture() {
	return "<!-- wp:paragraph -->\n<p>First</p>\n<!-- /wp:paragraph -->\n\n"
		. "<!-- wp:group -->\n<div class=\"wp-block-group\"><!-- wp:paragraph -->\n<p>Inner</p>\n<!-- /wp:paragraph --></div>\n<!-- /wp:group -->\n\n"
		. "<!-- wp:paragraph -->\n<p>Last</p>\n<!-- /wp:paragraph -->";
}

asc_it(
	'block edit: list blocks by path, dry run writes nothing, apply changes only the target block (FEAT-28)',
	function () {
		$fixture = asc_it_block_fixture();
		$post    = asc_it_post( array( 'post_content' => $fixture ) );
		try {
			$outline = asc_it_rest( 'GET', '/content/blocks/' . $post );
			asc_assert_same( 200, $outline->get_status(), 'list blocks status' );
			$data = $outline->get_data();
			asc_assert_same( true, $data['has_blocks'], 'has_blocks' );
			asc_assert_same( array( '0', '1', '1.0', '2' ), array_column( $data['blocks'], 'path' ), 'paths' );
			asc_assert_same( array( 'core/paragraph', 'core/group', 'core/paragraph', 'core/paragraph' ), array_column( $data['blocks'], 'name' ), 'names' );
			asc_assert_same( 'Inner', $data['blocks'][2]['text'], 'preview' );

			$mcp = asc_it_mcp_call( 'wp_list_blocks', array( 'post_id' => $post ) );
			asc_assert( ! $mcp['is_error'], 'wp_list_blocks: ' . wp_json_encode( $mcp['data'] ) );
			asc_assert_same( 4, $mcp['data']['count'], 'MCP outline count' );

			// R4-05: wp_get_blocks is the nested view of the same rows.
			$tree = asc_it_mcp_call( 'wp_get_blocks', array( 'post_id' => $post ) );
			asc_assert( ! $tree['is_error'], 'wp_get_blocks: ' . wp_json_encode( $tree['data'] ) );
			$flat = array();
			$walk = static function ( array $nodes ) use ( &$walk, &$flat ) {
				foreach ( $nodes as $node ) {
					$flat[] = array( $node['path'], $node['name'], $node['depth'], $node['inner_blocks'], $node['text'] );
					if ( isset( $node['inner'] ) ) {
						$walk( $node['inner'] );
					}
				}
			};
			$walk( $tree['data']['blocks'] );
			$rows = array();
			foreach ( $mcp['data']['blocks'] as $row ) {
				$rows[] = array( $row['path'], $row['name'], $row['depth'], $row['inner_blocks'], $row['text'] );
			}
			asc_assert_same( $rows, $flat, 'wp_get_blocks and wp_list_blocks agree on paths and row fields' );
			asc_assert_same( $mcp['data']['modified_gmt'], $tree['data']['modified_gmt'], 'same modified_gmt' );

			$new    = "<!-- wp:paragraph -->\n<p>Changed</p>\n<!-- /wp:paragraph -->";
			$edit   = array(
				'post_id'               => $post,
				'path'                  => '1.0',
				'block'                 => $new,
				'expected_block'        => 'core/paragraph',
				'expected_modified_gmt' => $data['modified_gmt'],
			);
			$before = asc_it_db_fingerprint();
			$dry    = asc_it_rest( 'POST', '/content/block-edit', $edit );
			asc_assert_same( 200, $dry->get_status(), 'dry run status: ' . wp_json_encode( $dry->get_data() ) );
			$dry = $dry->get_data();
			asc_assert_same( 'dry_run', $dry['reason'], 'dry run by default' );
			asc_assert_same( false, $dry['block_edit']['normalized'], 'fixture round-trips' );
			asc_assert( false !== strpos( $dry['block_edit']['before'], 'Inner' ), 'before markup' );
			asc_assert_same( $before, asc_it_db_fingerprint(), 'dry run mutated the DB' );

			$mismatch = asc_it_rest( 'POST', '/content/block-edit', array_merge( $edit, array( 'path' => '1', 'expected_block' => 'core/paragraph' ) ) );
			asc_assert_same( 409, $mismatch->get_status(), 'expected_block guard' );
			$missing = asc_it_rest( 'POST', '/content/block-edit', array_merge( $edit, array( 'path' => '7' ) ) );
			asc_assert_same( 404, $missing->get_status(), 'missing path' );
			$html = asc_it_rest( 'POST', '/content/block-edit', array_merge( $edit, array( 'block' => '<p>no block comment</p>' ) ) );
			asc_assert_same( 400, $html->get_status(), 'markup outside a block is refused' );

			$gated = asc_it_rest( 'POST', '/content/block-edit', array_merge( $edit, array( 'dry_run' => false ) ) );
			asc_assert_same( 403, $gated->get_status(), 'apply needs write_content' );
			asc_assert_same( $fixture, get_post_field( 'post_content', $post, 'raw' ), 'refused apply changed the post' );

			$applied = asc_it_with_permissions(
				array( 'write_content' => true ),
				function () use ( $edit ) {
					return asc_it_rest( 'POST', '/content/block-edit', array_merge( $edit, array( 'dry_run' => false ) ) )->get_data();
				}
			);
			asc_assert_same( true, $applied['applied'], 'applied: ' . wp_json_encode( $applied ) );
			asc_assert( '' !== $applied['snapshot_id'], 'snapshot taken' );
			$expected = str_replace( '<p>Inner</p>', '<p>Changed</p>', $fixture );
			asc_assert_same( $expected, get_post_field( 'post_content', $post, 'raw' ), 'only the target block changed' );

			// Insert after the first block, then remove the last one.
			asc_it_with_permissions(
				array( 'write_content' => true ),
				function () use ( $post ) {
					$ins = AI_Site_Connector_Block_Edit::edit(
						array(
							'post_id' => $post,
							'path'    => '0',
							'action'  => 'insert_after',
							'block'   => "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Added</h2>\n<!-- /wp:heading -->",
							'dry_run' => false,
						)
					);
					asc_assert( ! is_wp_error( $ins ) && $ins['applied'], 'insert_after applied' );
					$del = AI_Site_Connector_Block_Edit::edit(
						array(
							'post_id'        => $post,
							'path'           => '3',
							'action'         => 'remove',
							'expected_block' => 'core/paragraph',
							'dry_run'        => false,
						)
					);
					asc_assert( ! is_wp_error( $del ) && $del['applied'], 'remove applied: ' . wp_json_encode( is_wp_error( $del ) ? $del->get_error_code() : $del ) );
				}
			);
			$names = array_column( AI_Site_Connector_Block_Edit::outline( $post )['blocks'], 'name' );
			asc_assert_same( array( 'core/paragraph', 'core/heading', 'core/group', 'core/paragraph' ), $names, 'blocks after insert and remove' );
			asc_assert( false === strpos( get_post_field( 'post_content', $post, 'raw' ), 'Last' ), 'removed block gone' );

			// The snapshot of the first edit still rolls back through update_content.
			$snaps = AI_Site_Connector_Content_Update::snapshots( $post );
			asc_assert( ! is_wp_error( $snaps ), 'snapshots readable' );
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'block edit: classic content and posts the caller cannot edit are refused (FEAT-28)',
	function () {
		$classic     = asc_it_post( array( 'post_content' => '<p>Classic HTML</p>' ) );
		$contributor = asc_it_user( 'contributor' );
		$blocks      = asc_it_post( array( 'post_content' => asc_it_block_fixture() ) );
		try {
			$res = asc_it_rest( 'POST', '/content/block-edit', array( 'post_id' => $classic, 'path' => '0', 'action' => 'remove' ) );
			asc_assert_same( 400, $res->get_status(), 'classic content' );
			asc_assert_same( 'asc_not_block_content', $res->get_data()['code'], 'classic content code' );
			asc_it_as_user(
				$contributor,
				function () use ( $blocks ) {
					asc_assert_same( 403, asc_it_rest( 'GET', '/content/blocks/' . $blocks )->get_status(), 'outline of an uneditable post' );
					asc_assert_same( 403, asc_it_rest( 'POST', '/content/block-edit', array( 'post_id' => $blocks, 'path' => '0', 'action' => 'remove' ) )->get_status(), 'edit of an uneditable post' );
				}
			);
		} finally {
			wp_delete_post( $classic, true );
			wp_delete_post( $blocks, true );
			asc_it_delete_user( $contributor );
		}
	}
);

asc_it(
	'batch update: dry run reviews every item, apply needs the plan_token, invalid items block the batch (FEAT-25)',
	function () {
		$a = asc_it_post( array( 'post_excerpt' => 'Old A' ) );
		$b = asc_it_post( array( 'post_excerpt' => 'Old B', 'post_status' => 'draft' ) );
		try {
			$items  = array(
				array( 'post_id' => $a, 'changes' => array( 'excerpt' => 'New A' ) ),
				array( 'post_id' => $b, 'changes' => array( 'excerpt' => 'New B' ) ),
			);
			$before = asc_it_db_fingerprint();
			$dry    = asc_it_rest( 'POST', '/content/batch-update', array( 'items' => $items ) );
			asc_assert_same( 200, $dry->get_status(), 'dry run status: ' . wp_json_encode( $dry->get_data() ) );
			$dry = $dry->get_data();
			asc_assert_same( 'dry_run', $dry['reason'], 'reason' );
			asc_assert_same( 2, $dry['valid'], 'valid items' );
			asc_assert( '' !== $dry['plan_token'], 'plan_token' );
			asc_assert_same( 'New A', $dry['items'][0]['diff']['excerpt']['after'], 'item diff' );
			asc_assert_same( $before, asc_it_db_fingerprint(), 'dry run mutated the DB' );

			$mcp = asc_it_mcp_call( 'wp_batch_update_content', array( 'items' => $items ) );
			asc_assert( ! $mcp['is_error'], 'MCP batch dry run: ' . wp_json_encode( $mcp['data'] ) );
			// The token carries its issue time, so compare the plan, not the second (R5SEC-09).
			asc_assert( 1 === preg_match( '/^v2\\.[0-9]+\\.[0-9a-f]{64}$/', $mcp['data']['plan_token'] ), 'MCP plan_token format' );
			asc_assert_same( 'dry_run', $mcp['data']['reason'], 'same plan over MCP' );

			$bad = AI_Site_Connector_Content_Batch::run( array( 'items' => array_merge( $items, array( array( 'post_id' => PHP_INT_MAX, 'changes' => array( 'excerpt' => 'x' ) ) ) ) ) );
			asc_assert_same( 'invalid_items', $bad['reason'], 'invalid item blocks the batch' );
			asc_assert_same( '', $bad['plan_token'], 'no token for an invalid batch' );
			asc_assert_same( 'asc_post_not_found', $bad['items'][2]['error']['code'], 'invalid item reason' );

			$gated = AI_Site_Connector_Content_Batch::run( array( 'items' => $items, 'dry_run' => false, 'plan_token' => $dry['plan_token'] ) );
			asc_assert( is_wp_error( $gated ) && 'rest_forbidden_tool' === $gated->get_error_code(), 'apply without write_content' );

			// An edit after the review (even within the same second) invalidates the plan.
			wp_update_post( array( 'ID' => $b, 'post_excerpt' => 'Edited meanwhile' ) );
			$stale = asc_it_with_permissions(
				array( 'write_content' => true ),
				function () use ( $items, $dry ) {
					return AI_Site_Connector_Content_Batch::run( array( 'items' => $items, 'dry_run' => false, 'plan_token' => $dry['plan_token'] ) );
				}
			);
			asc_assert( is_wp_error( $stale ) && 'asc_plan_changed' === $stale->get_error_code(), 'stale plan applied' );
			asc_assert_same( 'Old A', get_post_field( 'post_excerpt', $a, 'raw' ), 'stale run wrote post a' );

			$fresh = AI_Site_Connector_Content_Batch::run( array( 'items' => $items ) );
			$done  = asc_it_with_permissions(
				array( 'write_content' => true ),
				function () use ( $items, $fresh ) {
					return asc_it_rest( 'POST', '/content/batch-update', array( 'items' => $items, 'dry_run' => false, 'plan_token' => $fresh['plan_token'] ) )->get_data();
				}
			);
			asc_assert_same( 'ok', $done['reason'], 'applied: ' . wp_json_encode( $done ) );
			asc_assert_same( 2, $done['changed'], 'changed' );
			asc_assert_same( 'New A', get_post_field( 'post_excerpt', $a, 'raw' ), 'post a' );
			asc_assert_same( 'New B', get_post_field( 'post_excerpt', $b, 'raw' ), 'post b' );
			foreach ( $done['items'] as $row ) {
				asc_assert( '' !== $row['snapshot_id'], 'each item has a snapshot' );
			}
		} finally {
			wp_delete_post( $a, true );
			wp_delete_post( $b, true );
		}
	}
);

asc_it(
	'batch update: REST refuses a wrong-typed guard or post_id instead of running unguarded (R43QA-01)',
	function () {
		$a = asc_it_post( array( 'post_excerpt' => 'Typed A' ) );
		try {
			$before = asc_it_db_fingerprint();
			$cases  = array(
				'false guard'  => array( 'post_id' => $a, 'changes' => array( 'excerpt' => 'x' ), 'expected_modified_gmt' => false ),
				'list guard'   => array( 'post_id' => $a, 'changes' => array( 'excerpt' => 'x' ), 'expected_modified_gmt' => array( '2030-01-01 00:00:00' ) ),
				'object guard' => array( 'post_id' => $a, 'changes' => array( 'excerpt' => 'x' ), 'expected_modified_gmt' => array( 'gmt' => '2030-01-01 00:00:00' ) ),
				'fraction id'  => array( 'post_id' => $a . '.9', 'changes' => array( 'excerpt' => 'x' ) ),
				'exponent id'  => array( 'post_id' => '1e3', 'changes' => array( 'excerpt' => 'x' ) ),
				'list changes' => array( 'post_id' => $a, 'changes' => 'x' ),
			);
			foreach ( $cases as $label => $item ) {
				$res = asc_it_rest( 'POST', '/content/batch-update', array( 'items' => array( $item ) ) );
				asc_assert_same( 400, $res->get_status(), $label . ': ' . wp_json_encode( $res->get_data() ) );
				$code = $res->get_data()['code'];
				asc_assert( in_array( $code, array( 'rest_invalid_param', 'asc_batch_items' ), true ), $label . ' code ' . $code );
			}
			asc_assert_same( $before, asc_it_db_fingerprint(), 'a refused batch touched the DB' );

			$ok = asc_it_rest(
				'POST',
				'/content/batch-update',
				array( 'items' => array( array( 'post_id' => (string) $a, 'changes' => array( 'excerpt' => 'y' ), 'expected_modified_gmt' => null ) ) )
			);
			asc_assert_same( 200, $ok->get_status(), 'digit-string id, null guard: ' . wp_json_encode( $ok->get_data() ) );
			asc_assert_same( 'dry_run', $ok->get_data()['reason'], 'dry run' );
		} finally {
			wp_delete_post( $a, true );
		}
	}
);

asc_it(
	'batch update: a failed write rolls back the items already applied in the call (FEAT-25)',
	function () {
		$a = asc_it_post( array( 'post_excerpt' => 'Keep A' ) );
		$b = asc_it_post( array( 'post_excerpt' => 'Keep B' ) );
		try {
			$items = array(
				array( 'post_id' => $a, 'changes' => array( 'excerpt' => 'Changed A' ) ),
				array( 'post_id' => $b, 'changes' => array( 'excerpt' => 'Changed B' ) ),
			);
			$dry   = AI_Site_Connector_Content_Batch::run( array( 'items' => $items ) );
			asc_assert( '' !== $dry['plan_token'], 'plan_token' );
			$fail = static function ( $maybe_empty, $postarr ) use ( $b ) {
				return isset( $postarr['ID'] ) && (int) $postarr['ID'] === $b ? true : $maybe_empty;
			};
			$res  = asc_it_with_filter(
				'wp_insert_post_empty_content',
				$fail,
				function () use ( $items, $dry ) {
					return asc_it_with_permissions(
						array( 'write_content' => true ),
						function () use ( $items, $dry ) {
							return AI_Site_Connector_Content_Batch::run( array( 'items' => $items, 'dry_run' => false, 'plan_token' => $dry['plan_token'] ) );
						}
					);
				},
				10,
				2
			);
			asc_assert( ! is_wp_error( $res ), 'batch error: ' . ( is_wp_error( $res ) ? $res->get_error_code() : '' ) );
			asc_assert_same( 'failed_rolled_back', $res['reason'], 'reason: ' . wp_json_encode( $res ) );
			asc_assert_same( 1, $res['failed_index'], 'failed index' );
			asc_assert_same( true, $res['items'][0]['rolled_back'], 'first item rolled back' );
			asc_assert_same( 'Keep A', get_post_field( 'post_excerpt', $a, 'raw' ), 'post a restored' );
			asc_assert_same( 'Keep B', get_post_field( 'post_excerpt', $b, 'raw' ), 'post b untouched' );
		} finally {
			wp_delete_post( $a, true );
			wp_delete_post( $b, true );
		}
	}
);

asc_it(
	'network sites: a single site lists itself with its endpoints; other blog ids are not found (FEAT-27)',
	function () {
		if ( is_multisite() ) {
			return; // Covered by tests/multisite/network-sites.php.
		}
		$res = asc_it_rest( 'GET', '/network/sites' );
		asc_assert_same( 200, $res->get_status(), 'status' );
		$data = $res->get_data();
		asc_assert_same( false, $data['multisite'], 'multisite flag' );
		asc_assert_same( 1, count( $data['items'] ), 'one site' );
		asc_assert_same( get_current_blog_id(), $data['items'][0]['blog_id'], 'blog id' );
		asc_assert_same( rest_url( AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp' ), $data['items'][0]['mcp_url'], 'mcp url' );
		asc_assert_same( 404, asc_it_rest( 'GET', '/network/sites/' . ( get_current_blog_id() + 1 ) )->get_status(), 'other blog id' );
		$one = asc_it_mcp_call( 'wp_network_site', array( 'blog_id' => get_current_blog_id() ) );
		asc_assert( ! $one['is_error'], 'wp_network_site: ' . wp_json_encode( $one['data'] ) );
		asc_assert_same( true, $one['data']['is_current'], 'is_current' );
	}
);

asc_it(
	'integrations: ACF and WooCommerce tools are absent while those plugins are not active (API-26)',
	function () {
		$names = array_column( AI_Site_Connector_REST_Controller::tools_catalog(), 'name' );
		if ( ! function_exists( 'get_field_objects' ) ) {
			asc_assert( ! in_array( 'acf_fields', $names, true ), 'acf_fields listed without ACF' );
			asc_assert_same( 404, asc_it_rest( 'GET', '/integrations/acf/1' )->get_status(), 'ACF route registered without ACF' );
		}
		if ( ! function_exists( 'wc_get_products' ) ) {
			asc_assert( ! in_array( 'woocommerce_products', $names, true ), 'woocommerce_products listed without WooCommerce' );
			asc_assert_same( 404, asc_it_rest( 'GET', '/integrations/woocommerce/products' )->get_status(), 'Woo route registered without WooCommerce' );
		}
	}
);

asc_it(
	'block outline: wp_get_blocks rules, a non-REST type or an out-of-scope core route is refused (R5SEC-08)',
	function () {
		$fixture   = asc_it_block_fixture();
		$post      = asc_it_post( array( 'post_content' => $fixture ) );
		$changeset = wp_insert_post(
			array(
				'post_type'    => 'customize_changeset',
				'post_status'  => 'auto-draft',
				'post_title'   => 'ASC IT changeset',
				'post_content' => $fixture,
			)
		);
		register_post_type( 'asc_it_private', array( 'public' => false, 'show_in_rest' => false, 'capability_type' => 'post', 'map_meta_cap' => true ) );
		$private = wp_insert_post( array( 'post_type' => 'asc_it_private', 'post_status' => 'publish', 'post_title' => 'ASC IT private', 'post_content' => $fixture ) );
		$user    = get_current_user_id();
		// Core only grants edit_post on a changeset while WP_Customize_Manager is loaded
		// (grant_edit_post_capability_for_changeset); mirror that filter so the fixture
		// user can really edit the changeset and the refusal below is the type rule.
		$grant_changeset = static function ( $caps, $cap, $user_id, $args ) use ( $changeset ) {
			if ( 'edit_post' === $cap && isset( $args[0] ) && (int) $args[0] === (int) $changeset ) {
				return map_meta_cap( 'customize', $user_id );
			}
			return $caps;
		};
		add_filter( 'map_meta_cap', $grant_changeset, 10, 4 );
		$created = WP_Application_Passwords::create_new_application_password( $user, array( 'name' => 'ASC IT R5SEC-08' ) );
		asc_assert( ! is_wp_error( $created ), 'could not mint fixture password' );
		$uuid = (string) $created[1]['uuid'];
		try {
			asc_assert( current_user_can( 'edit_post', $changeset ), 'fixture: changeset is editable' );
			foreach ( array( 'changeset' => $changeset, 'private CPT' => $private ) as $label => $id ) {
				$res = asc_it_rest( 'GET', '/content/blocks/' . $id );
				asc_assert_same( 400, $res->get_status(), $label . ' outline status' );
				asc_assert_same( 'asc_unsupported_post_type', $res->get_data()['code'], $label . ' outline code' );
				$mcp = asc_it_mcp_call( 'wp_get_blocks', array( 'post_id' => $id ) );
				asc_assert( $mcp['is_error'], $label . ': wp_get_blocks refuses it too' );
			}
			asc_assert_same( 200, asc_it_rest( 'GET', '/content/blocks/' . $post )->get_status(), 'normal post outline' );

			// Scoped Application Password: the core item route decides, as for wp_get_blocks.
			AI_Site_Connector_App_Password_Resolver::reset_cache();
			AI_Site_Connector_App_Password_Resolver::capture_uuid( get_userdata( $user ), array( 'uuid' => $uuid ) );
			AI_Site_Connector_App_Password_Meta::set_scopes( $user, $uuid, array( array( 'method' => 'GET', 'route' => '/wp/v2/pages/*' ) ) );
			$res = AI_Site_Connector_Block_Edit::outline( $post );
			asc_assert( is_wp_error( $res ), 'outline outside the /wp/v2/posts scope is refused' );
			asc_assert_same( 'rest_forbidden_scope', $res->get_error_code(), 'out-of-scope code' );
			AI_Site_Connector_App_Password_Meta::set_scopes( $user, $uuid, array( array( 'method' => 'GET', 'route' => '/wp/v2/posts/*' ) ) );
			$res = AI_Site_Connector_Block_Edit::outline( $post );
			asc_assert( ! is_wp_error( $res ), 'outline inside the /wp/v2/posts scope: ' . ( is_wp_error( $res ) ? $res->get_error_code() : '' ) );
			asc_assert_same( 4, $res['count'], 'scoped outline count' );
		} finally {
			remove_filter( 'map_meta_cap', $grant_changeset, 10 );
			AI_Site_Connector_App_Password_Resolver::reset_cache();
			WP_Application_Passwords::delete_application_password( $user, $uuid );
			AI_Site_Connector_App_Password_Meta::delete_extras( $user, $uuid );
			wp_delete_post( $post, true );
			wp_delete_post( $changeset, true );
			wp_delete_post( $private, true );
			unregister_post_type( 'asc_it_private' );
		}
	}
);
