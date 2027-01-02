<?php
/**
 * MCP read tools: compact lists and filters (FEAT-07/08), wp_resolve_url
 * (FEAT-09), review links on writes (FEAT-10), resources (FEAT-11), the
 * export tools (FEAT-13) and paged REST /posts and /pages (API-32).
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'mcp wp_list_posts: compact=true returns id/title/status/link/modified only; fields picks columns (FEAT-07)',
	function () {
		$post = asc_it_post( array( 'post_title' => 'Compact &amp; small', 'post_content' => str_repeat( '<p>Body text.</p>', 200 ) ) );
		try {
			$full    = asc_it_mcp_call( 'wp_list_posts', array( 'search' => 'Compact', 'per_page' => 5 ) );
			$compact = asc_it_mcp_call( 'wp_list_posts', array( 'search' => 'Compact', 'per_page' => 5, 'compact' => true ) );
			asc_assert( ! $compact['is_error'], 'compact list failed: ' . wp_json_encode( $compact['data'] ) );
			$row = null;
			foreach ( $compact['data'] as $item ) {
				if ( $post === (int) $item['id'] ) {
					$row = $item;
				}
			}
			asc_assert( null !== $row, 'fixture not in compact list' );
			asc_assert_same( array( 'id', 'title', 'status', 'link', 'modified' ), array_keys( $row ), 'compact keys' );
			asc_assert_same( 'Compact & small', $row['title'], 'compact title is a plain string' );
			asc_assert_same( 'publish', $row['status'], 'compact status' );
			asc_assert( strlen( wp_json_encode( $compact['data'] ) ) * 5 < strlen( wp_json_encode( $full['data'] ) ), 'compact list is not much smaller than the full list' );

			$picked = asc_it_mcp_call( 'wp_list_posts', array( 'search' => 'Compact', 'fields' => array( 'id', 'slug' ) ) );
			asc_assert( ! $picked['is_error'], 'fields list failed' );
			asc_assert_same( array( 'id', 'slug' ), array_keys( $picked['data'][0] ), 'fields keys' );
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'mcp wp_list_posts: categories, tags, author, after/before, slug and orderby filter server-side (FEAT-08)',
	function () {
		$cat    = wp_insert_term( 'ASC IT FEAT08 ' . wp_generate_password( 4, false ), 'category' );
		$tag    = wp_insert_term( 'asc-it-feat08-tag-' . strtolower( wp_generate_password( 4, false ) ), 'post_tag' );
		$editor = asc_it_user( 'editor' );
		$ids    = array();
		try {
			asc_assert( ! is_wp_error( $cat ) && ! is_wp_error( $tag ), 'term fixtures' );
			$ids['a'] = asc_it_post( array( 'post_title' => 'FEAT08 Bravo', 'post_date' => '2020-01-10 10:00:00', 'post_category' => array( $cat['term_id'] ) ) );
			$ids['b'] = asc_it_post( array( 'post_title' => 'FEAT08 Alpha', 'post_date' => '2020-03-10 10:00:00', 'post_category' => array( $cat['term_id'] ), 'post_author' => $editor ) );
			$ids['c'] = asc_it_post( array( 'post_title' => 'FEAT08 Charlie', 'post_date' => '2020-05-10 10:00:00' ) );
			wp_set_post_terms( $ids['c'], array( (int) $tag['term_id'] ), 'post_tag' );

			$ids_of = static function ( $call ) {
				asc_assert( ! $call['is_error'], 'filtered list failed: ' . wp_json_encode( $call['data'] ) );
				return array_map( 'intval', array_column( $call['data'], 'id' ) );
			};
			$in_cat = $ids_of( asc_it_mcp_call( 'wp_list_posts', array( 'categories' => array( $cat['term_id'] ), 'orderby' => 'title', 'order' => 'asc', 'compact' => true ) ) );
			asc_assert_same( array( $ids['b'], $ids['a'] ), $in_cat, 'category filter + title order' );

			asc_assert_same( array( $ids['c'] ), $ids_of( asc_it_mcp_call( 'wp_list_posts', array( 'tags' => array( $tag['term_id'] ), 'compact' => true ) ) ), 'tag filter' );
			asc_assert_same( array( $ids['b'] ), $ids_of( asc_it_mcp_call( 'wp_list_posts', array( 'author' => $editor, 'search' => 'FEAT08', 'compact' => true ) ) ), 'author filter' );
			asc_assert_same(
				array( $ids['b'] ),
				$ids_of( asc_it_mcp_call( 'wp_list_posts', array( 'search' => 'FEAT08', 'after' => '2020-02-01', 'before' => '2020-04-01T00:00:00', 'compact' => true ) ) ),
				'after/before filter'
			);
			$slug = get_post_field( 'post_name', $ids['c'] );
			asc_assert_same( array( $ids['c'] ), $ids_of( asc_it_mcp_call( 'wp_list_posts', array( 'slug' => $slug, 'compact' => true ) ) ), 'slug filter' );

			$pages = asc_it_mcp_call( 'wp_list_posts', array( 'post_type' => 'page', 'categories' => array( $cat['term_id'] ) ) );
			asc_assert( $pages['is_error'], 'categories on pages were silently ignored' );
			asc_assert_same( 'asc_invalid_arguments', $pages['data']['code'], 'categories on pages code' );

			$bad_date = asc_it_mcp_call( 'wp_list_posts', array( 'after' => 'last tuesday' ) );
			asc_assert( $bad_date['is_error'], 'invalid after date accepted' );
		} finally {
			foreach ( $ids as $id ) {
				wp_delete_post( $id, true );
			}
			asc_it_delete_user( $editor );
			if ( ! is_wp_error( $cat ) ) {
				wp_delete_term( $cat['term_id'], 'category' );
			}
			if ( ! is_wp_error( $tag ) ) {
				wp_delete_term( $tag['term_id'], 'post_tag' );
			}
		}
	}
);

asc_it(
	'mcp wp_resolve_url: permalinks, paths, slugs, ?p= drafts and ids resolve; other sites and unreadable drafts do not (FEAT-09)',
	function () {
		$post   = asc_it_post( array( 'post_title' => 'Resolve me ' . wp_generate_password( 4, false ) ) );
		$parent = asc_it_post( array( 'post_title' => 'ASC IT parent', 'post_type' => 'page', 'post_name' => 'asc-it-parent' ) );
		$child  = asc_it_post( array( 'post_title' => 'ASC IT child', 'post_type' => 'page', 'post_name' => 'asc-it-child', 'post_parent' => $parent, 'post_status' => 'draft' ) );
		$draft  = asc_it_post( array( 'post_title' => 'Resolve draft', 'post_status' => 'draft' ) );
		$before = asc_it_db_fingerprint();
		try {
			$by_link = asc_it_mcp_call( 'wp_resolve_url', array( 'url' => get_permalink( $post ) ) );
			asc_assert( ! $by_link['is_error'], 'resolve failed: ' . wp_json_encode( $by_link['data'] ) );
			asc_assert_same( true, $by_link['data']['found'], 'permalink found' );
			asc_assert_same( $post, $by_link['data']['id'], 'permalink id' );
			asc_assert_same( 'post', $by_link['data']['post_type'], 'post_type' );
			asc_assert_same( true, $by_link['data']['can_edit'], 'admin can edit' );
			asc_assert_same( '/wp/v2/posts/' . $post, $by_link['data']['rest_route'], 'rest_route' );
			asc_assert( ! isset( $by_link['data']['preview_link'] ), 'published post has a preview link' );
			asc_assert( false !== strpos( $by_link['data']['edit_link'], 'post=' . $post ), 'edit_link' );

			$rest = asc_it_rest( 'GET', '/resolve-url', array( 'url' => get_permalink( $post ) ) );
			asc_assert_same( 200, $rest->get_status(), 'REST /resolve-url status' );
			asc_assert_same( $by_link['data'], $rest->get_data(), 'REST and MCP differ' );

			$slug = asc_it_mcp_call( 'wp_resolve_url', array( 'url' => get_post_field( 'post_name', $post ) ) );
			asc_assert_same( $post, $slug['data']['id'], 'slug' );
			asc_assert_same( 'slug', $slug['data']['matched_by'], 'slug matched_by' );

			$id = asc_it_mcp_call( 'wp_resolve_url', array( 'url' => (string) $post ) );
			asc_assert_same( $post, $id['data']['id'], 'bare id' );

			$path = asc_it_mcp_call( 'wp_resolve_url', array( 'url' => '/asc-it-parent/asc-it-child/' ) );
			asc_assert_same( $child, $path['data']['id'], 'draft child page by path' );
			asc_assert_same( 'draft', $path['data']['status'], 'draft status' );

			$preview = asc_it_mcp_call( 'wp_resolve_url', array( 'url' => home_url( '/?p=' . $draft . '&preview=true' ) ) );
			asc_assert_same( $draft, $preview['data']['id'], 'draft by ?p=' );
			asc_assert( false !== strpos( $preview['data']['preview_link'], 'preview=true' ), 'draft preview_link' );

			$external = asc_it_mcp_call( 'wp_resolve_url', array( 'url' => 'https://example.org/?p=' . $post ) );
			asc_assert_same( false, $external['data']['found'], 'another site resolved' );
			asc_assert_same( 'external_url', $external['data']['reason'], 'external reason' );

			$none = asc_it_mcp_call( 'wp_resolve_url', array( 'url' => '/no-such-page-' . wp_generate_password( 6, false ) . '/' ) );
			asc_assert_same( false, $none['data']['found'], 'missing page found' );

			$empty = asc_it_rest( 'GET', '/resolve-url', array( 'url' => '   ' ) );
			asc_assert_same( 400, $empty->get_status(), 'empty url status' );

			$contributor = asc_it_user( 'contributor' );
			try {
				$hidden = asc_it_as_user(
					$contributor,
					function () use ( $draft, $post ) {
						return array(
							'draft' => asc_it_mcp_call( 'wp_resolve_url', array( 'url' => home_url( '/?p=' . $draft ) ) ),
							'post'  => asc_it_mcp_call( 'wp_resolve_url', array( 'url' => get_permalink( $post ) ) ),
						);
					}
				);
			} finally {
				asc_it_delete_user( $contributor );
			}
			asc_assert_same( false, $hidden['draft']['data']['found'], "contributor resolved another author's draft" );
			asc_assert_same( true, $hidden['post']['data']['found'], 'contributor cannot resolve a published post' );
			asc_assert_same( false, $hidden['post']['data']['can_edit'], 'contributor can_edit' );
			asc_assert( ! isset( $hidden['post']['data']['edit_link'] ), 'edit_link shown to a non-editor' );

			asc_assert_same( $before, asc_it_db_fingerprint(), 'wp_resolve_url changed the database' );
		} finally {
			foreach ( array( $post, $child, $parent, $draft ) as $id ) {
				wp_delete_post( $id, true );
			}
		}
	}
);

asc_it(
	'mcp wp_resolve_url: a URL outside the home path of a subdirectory site is external (R63API-02)',
	function () {
		$post = asc_it_post( array( 'post_title' => 'Subdirectory page', 'post_type' => 'page', 'post_name' => 'asc-it-subdir-page' ) );
		$root = home_url();
		try {
			$found = asc_it_with_filter(
				'option_home',
				function ( $home ) {
					return untrailingslashit( $home ) . '/asc-it-blog';
				},
				function () use ( $root ) {
					return array(
						'inside'  => asc_it_mcp_call( 'wp_resolve_url', array( 'url' => $root . '/asc-it-blog/asc-it-subdir-page/' ) ),
						'outside' => asc_it_mcp_call( 'wp_resolve_url', array( 'url' => $root . '/asc-it-subdir-page/' ) ),
					);
				}
			);
			asc_assert_same( $post, $found['inside']['data']['id'] ?? 0, 'page below the home path' );
			asc_assert_same( false, $found['outside']['data']['found'], 'page of the root site resolved' );
			asc_assert_same( 'external_url', $found['outside']['data']['reason'], 'outside reason' );
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'mcp writes: wp_create_post, wp_update_post and wp_update_content return edit and preview links (FEAT-10)',
	function () {
		$created = asc_it_with_permissions(
			array( 'write_content' => true ),
			function () {
				return asc_it_mcp_call( 'wp_create_post', array( 'title' => 'FEAT10 draft', 'content' => 'Body' ) );
			}
		);
		asc_assert( ! $created['is_error'], 'create failed: ' . wp_json_encode( $created['data'] ) );
		$id = (int) $created['data']['id'];
		try {
			asc_assert_same( 'draft', $created['data']['status'], 'created as draft' );
			asc_assert( false !== strpos( $created['data']['preview_link'], 'preview=true' ), 'create preview_link' );
			asc_assert( false !== strpos( $created['data']['edit_link'], 'post=' . $id ), 'create edit_link' );

			$updated = asc_it_with_permissions(
				array( 'write_content' => true ),
				function () use ( $id ) {
					return array(
						'legacy'  => asc_it_mcp_call( 'wp_update_post', array( 'id' => $id, 'title' => 'FEAT10 renamed' ) ),
						'content' => asc_it_mcp_call( 'wp_update_content', array( 'post_id' => $id, 'changes' => array( 'excerpt' => 'New excerpt' ), 'dry_run' => false ) ),
					);
				}
			);
			asc_assert( false !== strpos( $updated['legacy']['data']['preview_link'], 'preview=true' ), 'wp_update_post preview_link' );
			asc_assert_same( true, $updated['content']['data']['applied'], 'wp_update_content applied' );
			asc_assert( false !== strpos( $updated['content']['data']['preview_link'], 'preview=true' ), 'wp_update_content preview_link' );
			asc_assert( isset( $updated['content']['data']['edit_link'] ), 'wp_update_content edit_link' );
		} finally {
			wp_delete_post( $id, true );
		}
	}
);

asc_it(
	'mcp resources: listed, readable through the REST routes, and gated like their tools (FEAT-11)',
	function () {
		$init = asc_it_mcp( 'initialize', array( 'protocolVersion' => '2025-06-18' ) );
		asc_assert( isset( $init['result']['capabilities']['resources'] ), 'resources capability not declared' );

		$list = asc_it_mcp( 'resources/list' );
		asc_assert_same( array( 'wp://site/manifest', 'wp://media/manifest' ), array_column( $list['result']['resources'], 'uri' ), 'admin resources' );
		$templates = asc_it_mcp( 'resources/templates/list' );
		asc_assert_same( array( 'wp://post/{id}' ), array_column( $templates['result']['resourceTemplates'], 'uriTemplate' ), 'templates' );

		$post = asc_it_post( array( 'post_title' => 'FEAT11 resource', 'post_content' => '<!-- wp:paragraph --><p>Raw</p><!-- /wp:paragraph -->' ) );
		try {
			$read = asc_it_mcp( 'resources/read', array( 'uri' => 'wp://post/' . $post ) );
			asc_assert( isset( $read['result']['contents'][0]['text'] ), 'resources/read failed: ' . wp_json_encode( $read ) );
			asc_assert_same( 'wp://post/' . $post, $read['result']['contents'][0]['uri'], 'content uri' );
			asc_assert_same( 'application/json', $read['result']['contents'][0]['mimeType'], 'mimeType' );
			$data = json_decode( $read['result']['contents'][0]['text'], true );
			asc_assert_same( asc_it_rest( 'GET', '/export/page/' . $post )->get_data(), $data, 'resource differs from REST /export/page' );

			$site = asc_it_mcp( 'resources/read', array( 'uri' => 'wp://site/manifest' ) );
			asc_assert( isset( json_decode( $site['result']['contents'][0]['text'], true )['counts'] ), 'site manifest resource' );

			$missing = asc_it_mcp( 'resources/read', array( 'uri' => 'wp://post/987654321' ) );
			asc_assert_same( -32002, $missing['error']['code'], 'missing post code' );

			$off = asc_it_with_permissions(
				array( 'export_manifest' => false ),
				function () use ( $post ) {
					return array(
						'list' => asc_it_mcp( 'resources/list' ),
						'read' => asc_it_mcp( 'resources/read', array( 'uri' => 'wp://post/' . $post ) ),
					);
				}
			);
			asc_assert_same( array(), $off['list']['result']['resources'], 'resources listed without export_manifest' );
			asc_assert( isset( $off['read']['error'] ), 'resource read without export_manifest' );
			asc_assert_same( 403, $off['read']['error']['data']['status'], 'denied read status' );
			asc_assert_same( -32001, $off['read']['error']['code'], 'denied read is not a -32603 internal error (R17API-03)' );

			$editor = asc_it_user( 'editor' );
			try {
				$editor_list = asc_it_as_user(
					$editor,
					function () {
						return asc_it_mcp( 'resources/list' );
					}
				);
			} finally {
				asc_it_delete_user( $editor );
			}
			asc_assert_same( array( 'wp://media/manifest' ), array_column( $editor_list['result']['resources'], 'uri' ), 'the admin-only site manifest was listed to an editor' );
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'mcp export tools: wp_export_page, wp_site_manifest and wp_media_manifest match their REST routes (FEAT-13)',
	function () {
		$post = asc_it_post( array( 'post_title' => 'FEAT13 export' ) );
		try {
			$page = asc_it_mcp_call( 'wp_export_page', array( 'id' => $post ) );
			asc_assert( ! $page['is_error'], 'wp_export_page failed: ' . wp_json_encode( $page['data'] ) );
			asc_assert_same( asc_it_rest( 'GET', '/export/page/' . $post )->get_data(), $page['data'], 'wp_export_page differs from REST' );

			$site = asc_it_mcp_call( 'wp_site_manifest' );
			asc_assert( ! $site['is_error'] && isset( $site['data']['counts']['posts'] ), 'wp_site_manifest' );

			$media = asc_it_mcp_call( 'wp_media_manifest', array( 'limit' => 5 ) );
			asc_assert( ! $media['is_error'] && isset( $media['data']['items'] ) && 5 === $media['data']['limit'], 'wp_media_manifest: ' . wp_json_encode( $media['data'] ) );

			$off = asc_it_with_permissions(
				array( 'export_manifest' => false ),
				function () use ( $post ) {
					return asc_it_mcp_call( 'wp_export_page', array( 'id' => $post ) );
				}
			);
			asc_assert( $off['is_error'], 'wp_export_page ran without export_manifest' );
			asc_assert_same( 403, $off['data']['status'], 'export_manifest off status' );
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'rest /posts and /pages: page, per_page, post_type and X-WP-Total headers; contributors do not count others\' drafts (API-32)',
	function () {
		$ids = array();
		try {
			for ( $i = 0; $i < 3; $i++ ) {
				$ids[] = asc_it_post( array( 'post_title' => 'API32 post ' . $i ) );
			}
			$ids[] = asc_it_post( array( 'post_title' => 'API32 admin draft', 'post_status' => 'draft' ) );
			$ids[] = asc_it_post( array( 'post_title' => 'API32 page', 'post_type' => 'page' ) );

			$all   = asc_it_rest( 'GET', '/posts', array( 'per_page' => 200 ) );
			$total = (int) $all->get_headers()['X-WP-Total'];
			asc_assert( $total >= 4, 'X-WP-Total missing or too small' );
			asc_assert_same( $total, count( $all->get_data() ), 'total differs from what one big page lists' );

			$p1 = asc_it_rest( 'GET', '/posts', array( 'per_page' => 2, 'page' => 1 ) );
			$p2 = asc_it_rest( 'GET', '/posts', array( 'per_page' => 2, 'page' => 2 ) );
			asc_assert_same( 2, count( $p1->get_data() ), 'page 1 size' );
			asc_assert_same( (string) (int) ceil( $total / 2 ), (string) $p1->get_headers()['X-WP-TotalPages'], 'X-WP-TotalPages' );
			asc_assert_same( array(), array_intersect( array_column( $p1->get_data(), 'id' ), array_column( $p2->get_data(), 'id' ) ), 'pages overlap' );

			$default = asc_it_rest( 'GET', '/posts' );
			asc_assert( count( $default->get_data() ) <= 50, 'default page size changed' );
			asc_assert( isset( $default->get_data()[0]['date'] ), '/posts item shape changed' );

			$pages = asc_it_rest( 'GET', '/posts', array( 'post_type' => 'page', 'per_page' => 200 ) );
			asc_assert( in_array( $ids[4], array_column( $pages->get_data(), 'id' ), true ), 'post_type=page on /posts' );
			$on_pages = asc_it_rest( 'GET', '/pages' );
			asc_assert( isset( $on_pages->get_headers()['X-WP-Total'] ), '/pages totals' );
			asc_assert( array_key_exists( 'parent', $on_pages->get_data()[0] ), '/pages item shape changed' );

			$bad = asc_it_rest( 'GET', '/posts', array( 'post_type' => 'attachment' ) );
			asc_assert_same( 400, $bad->get_status(), 'attachment post_type' );
			$unknown = asc_it_rest( 'GET', '/posts', array( 'post_type' => 'no_such_type' ) );
			asc_assert_same( 400, $unknown->get_status(), 'unknown post_type' );

			$contributor = asc_it_user( 'contributor' );
			try {
				$own = asc_it_as_user(
					$contributor,
					function () {
						return asc_it_post( array( 'post_title' => 'API32 contributor draft', 'post_status' => 'draft', 'post_author' => get_current_user_id() ) );
					}
				);
				$ids[] = $own;
				$seen  = asc_it_as_user(
					$contributor,
					function () {
						return asc_it_rest( 'GET', '/posts', array( 'per_page' => 200 ) );
					}
				);
			} finally {
				asc_it_delete_user( $contributor );
			}
			$listed = array_column( $seen->get_data(), 'id' );
			asc_assert( in_array( $own, $listed, true ), "contributor's own draft missing" );
			asc_assert( ! in_array( $ids[3], $listed, true ), "contributor sees the admin's draft" );
			asc_assert_same( count( $listed ), (int) $seen->get_headers()['X-WP-Total'], 'contributor total counts posts it cannot see' );
		} finally {
			foreach ( $ids as $id ) {
				wp_delete_post( $id, true );
			}
		}
	}
);

asc_it(
	'mcp wp_get_post/wp_list_posts: dotted fields return only that sub-field; invalid names are rejected; an empty projection is {} (R26API-01)',
	function () {
		$post = asc_it_post( array( 'post_title' => 'R26API01 dotted', 'post_content' => '<!-- wp:paragraph --><p>Dotted body.</p><!-- /wp:paragraph -->' ) );
		try {
			asc_it_as_user(
				asc_it_user( 'administrator' ),
				static function () use ( $post ) {
					$one = asc_it_mcp_call( 'wp_get_post', array( 'id' => $post, 'fields' => array( 'id', 'content.raw' ) ) );
					asc_assert( ! $one['is_error'], 'dotted get failed: ' . wp_json_encode( $one['data'] ) );
					asc_assert_same( array( 'id', 'content' ), array_keys( $one['data'] ), 'dotted get keys' );
					asc_assert_same( array( 'raw' ), array_keys( $one['data']['content'] ), 'only content.raw, no rendered' );
					asc_assert( false !== strpos( $one['data']['content']['raw'], '<!-- wp:paragraph -->' ), 'raw keeps block markup' );

					$list = asc_it_mcp_call( 'wp_list_posts', array( 'search' => 'R26API01', 'fields' => array( 'id', 'title.rendered' ) ) );
					asc_assert( ! $list['is_error'], 'dotted list failed: ' . wp_json_encode( $list['data'] ) );
					asc_assert_same( array( 'id', 'title' ), array_keys( $list['data'][0] ), 'dotted list keys' );
					asc_assert_same( array( 'rendered' ), array_keys( $list['data'][0]['title'] ), 'only title.rendered' );

					$bad = asc_it_mcp_call( 'wp_get_post', array( 'id' => $post, 'fields' => array( 'content', 'bad field!' ) ) );
					asc_assert( $bad['is_error'], 'invalid field name was accepted' );
					asc_assert_same( 'asc_invalid_arguments', $bad['data']['code'], 'invalid field error code' );
					$bad_list = asc_it_mcp_call( 'wp_list_posts', array( 'fields' => array( 'x y' ) ) );
					asc_assert( $bad_list['is_error'], 'invalid list field name was accepted' );

					$res = asc_it_mcp(
						'tools/call',
						array(
							'name'      => 'wp_get_post',
							'arguments' => (object) array(
								'id'     => $post,
								'fields' => array( 'nonexistent' ),
							),
						)
					);
					asc_assert( empty( $res['result']['isError'] ), 'empty projection failed: ' . wp_json_encode( $res ) );
					asc_assert_same( '{}', $res['result']['content'][0]['text'], 'empty projection text is {}' );
					asc_assert_same( '{}', wp_json_encode( $res['result']['structuredContent'] ), 'empty projection is an object, not {items: []}' );
				}
			);
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'mcp wp_get_post: media caption.raw keeps the caption (the attachments controller matches _fields exactly) (R26API-01)',
	function () {
		$media = wp_insert_attachment(
			array(
				'post_title'     => 'R26API01 media',
				'post_excerpt'   => 'R26API01 caption',
				'post_mime_type' => 'text/plain',
				'post_status'    => 'inherit',
			)
		);
		try {
			asc_it_as_user(
				asc_it_user( 'administrator' ),
				static function () use ( $media ) {
					$one = asc_it_mcp_call( 'wp_get_post', array( 'id' => $media, 'post_type' => 'attachment', 'fields' => array( 'id', 'caption.raw' ) ) );
					asc_assert( ! $one['is_error'], 'media get failed: ' . wp_json_encode( $one['data'] ) );
					asc_assert_same( array( 'id', 'caption' ), array_keys( $one['data'] ), 'media dotted keys: ' . wp_json_encode( $one['data'] ) );
					asc_assert_same( array( 'raw' => 'R26API01 caption' ), $one['data']['caption'], 'only caption.raw' );
				}
			);
		} finally {
			wp_delete_attachment( $media, true );
		}
	}
);

asc_it(
	'mcp wp_list_posts and wp_list_users: a slug or role that sanitizes to nothing is a 400, never an unfiltered list (R58API-04)',
	function () {
		$post  = asc_it_post( array( 'post_title' => 'R58API04 post' ) );
		$admin = asc_it_user( 'administrator' );
		try {
			asc_it_as_user(
				$admin,
				static function () use ( $post, $admin ) {
					$cases = array(
						array( 'wp_list_posts', 'slug', array( '/', '!!!', ' ' ) ),
						array( 'wp_list_pages', 'slug', array( '/', '!!!', ' ' ) ),
						array( 'wp_list_users', 'role', array( '!!!', '文', ' ', '0' ) ),
					);
					foreach ( $cases as $case ) {
						list( $tool, $param, $values ) = $case;
						foreach ( $values as $value ) {
							$res = asc_it_mcp_call( $tool, array( $param => $value ) );
							asc_assert( $res['is_error'], "{$tool} accepted {$param}={$value}" );
							asc_assert_same( 400, $res['data']['status'], "{$tool} {$param}={$value} status" );
							asc_assert_same( 'asc_invalid_arguments', $res['data']['code'], "{$tool} {$param}={$value} code" );
						}
					}

					$found = asc_it_mcp_call( 'wp_list_posts', array( 'slug' => get_post_field( 'post_name', $post ), 'compact' => true ) );
					asc_assert( ! $found['is_error'], 'valid slug failed: ' . wp_json_encode( $found['data'] ) );
					asc_assert_same( array( $post ), array_map( 'intval', array_column( $found['data'], 'id' ) ), 'valid slug' );

					$users = asc_it_mcp_call( 'wp_list_users', array( 'role' => 'administrator', 'per_page' => 100 ) );
					asc_assert( ! $users['is_error'], 'valid role failed: ' . wp_json_encode( $users['data'] ) );
					asc_assert( in_array( $admin, array_map( 'intval', array_column( $users['data'], 'id' ) ), true ), 'valid role' );
				}
			);
		} finally {
			wp_delete_post( $post, true );
			asc_it_delete_user( $admin );
		}
	}
);
