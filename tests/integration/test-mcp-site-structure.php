<?php
/**
 * MCP lane asc3 against real WordPress: the in-process read tools
 * (menus, revisions, blocks: API-25; comments, users: API-27; patterns
 * and template parts: FEAT-29), wp_create_post arguments (API-30),
 * prompts (FEAT-12) and the tools.listChanged fingerprint (FEAT-30).
 *
 * @package AI_Site_Connector_Tests
 */

/**
 * R5SEC-16: a post type whose REST controller refuses every read, so
 * wp_list_comments must hide its comments as core's comments route does.
 */
class AI_Site_Connector_Test_Locked_Posts_Controller extends WP_REST_Posts_Controller {

	/**
	 * @param WP_Post $post Post.
	 * @return bool
	 */
	public function check_read_permission( $post ) {
		return false;
	}
}

asc_it(
	'mcp site structure: wp_list_menus lists menus with locations and nests items; editors without edit_theme_options are refused (API-25)',
	function () {
		$menu_id = wp_create_nav_menu( 'ASC IT menu ' . wp_generate_password( 4, false ) );
		asc_assert( is_int( $menu_id ), 'menu fixture' );
		$editor = asc_it_user( 'editor' );
		try {
			$parent = wp_update_nav_menu_item( $menu_id, 0, array( 'menu-item-title' => 'About', 'menu-item-url' => 'https://example.com/about/', 'menu-item-status' => 'publish' ) );
			$child  = wp_update_nav_menu_item( $menu_id, 0, array( 'menu-item-title' => 'Team', 'menu-item-url' => 'https://example.com/about/team/', 'menu-item-parent-id' => $parent, 'menu-item-status' => 'publish' ) );
			asc_assert( is_int( $parent ) && is_int( $child ), 'menu item fixtures' );

			$list = asc_it_mcp_call( 'wp_list_menus' );
			asc_assert( ! $list['is_error'], 'wp_list_menus: ' . wp_json_encode( $list['data'] ) );
			asc_assert( in_array( $menu_id, array_map( 'intval', array_column( $list['data']['menus'], 'id' ) ), true ), 'menu not listed' );
			asc_assert( array_key_exists( 'locations', $list['data'] ) && array_key_exists( 'navigation', $list['data'] ), 'locations / navigation keys' );

			$one = asc_it_mcp_call( 'wp_list_menus', array( 'menu_id' => $menu_id ) );
			asc_assert( ! $one['is_error'], 'wp_list_menus menu_id: ' . wp_json_encode( $one['data'] ) );
			asc_assert_same( 1, count( $one['data']['items'] ), 'one top-level item' );
			asc_assert_same( 'About', $one['data']['items'][0]['title'], 'parent title' );
			asc_assert_same( 'Team', $one['data']['items'][0]['children'][0]['title'], 'child nested under parent' );

			$missing = asc_it_mcp_call( 'wp_list_menus', array( 'menu_id' => 999999 ) );
			asc_assert( $missing['is_error'] && 404 === $missing['data']['status'], 'unknown menu is a 404 tool error' );

			$denied = asc_it_as_user(
				$editor,
				function () {
					return asc_it_mcp_call( 'wp_list_menus' );
				}
			);
			asc_assert( $denied['is_error'] && 403 === $denied['data']['status'], 'editor read menus: ' . wp_json_encode( $denied['data'] ) );
		} finally {
			wp_delete_nav_menu( $menu_id );
			asc_it_delete_user( $editor );
		}
	}
);

asc_it(
	'mcp site structure: wp_list_revisions says which fields changed and needs edit rights (API-25)',
	function () {
		$post        = asc_it_post( array( 'post_title' => 'Rev v1', 'post_content' => 'one', 'post_author' => get_current_user_id() ) );
		$contributor = asc_it_user( 'contributor' );
		try {
			wp_update_post( array( 'ID' => $post, 'post_content' => 'two' ) );
			wp_update_post( array( 'ID' => $post, 'post_title' => 'Rev v3' ) );
			$res = asc_it_mcp_call( 'wp_list_revisions', array( 'post_id' => $post, 'include_content' => true ) );
			asc_assert( ! $res['is_error'], 'wp_list_revisions: ' . wp_json_encode( $res['data'] ) );
			if ( ! wp_revisions_enabled( get_post( $post ) ) ) {
				asc_assert_same( false, $res['data']['enabled'], 'revisions disabled flag' );
				return;
			}
			asc_assert( $res['data']['total'] >= 2, 'revision total' );
			$newest = $res['data']['revisions'][0];
			asc_assert_same( 'Rev v3', $newest['title'], 'newest first' );
			asc_assert( in_array( 'title', (array) $newest['changed'], true ), 'title change detected: ' . wp_json_encode( $newest ) );
			asc_assert( ! in_array( 'content', (array) $newest['changed'], true ), 'content unchanged in newest' );

			$denied = asc_it_as_user(
				$contributor,
				function () use ( $post ) {
					return asc_it_mcp_call( 'wp_list_revisions', array( 'post_id' => $post ) );
				}
			);
			asc_assert( $denied['is_error'] && 403 === $denied['data']['status'], 'contributor read revisions of another user\'s post' );
			$missing = asc_it_mcp_call( 'wp_list_revisions', array( 'post_id' => 99999999 ) );
			asc_assert( $missing['is_error'] && 404 === $missing['data']['status'], 'missing post is 404' );
		} finally {
			wp_delete_post( $post, true );
			asc_it_delete_user( $contributor );
		}
	}
);

asc_it(
	'mcp site structure: wp_get_blocks returns the parsed block tree with paths and reusable-block refs (API-25)',
	function () {
		$markup = "<!-- wp:group {\"tagName\":\"header\"} -->\n<header class=\"wp-block-group\"><!-- wp:heading {\"level\":1} -->\n<h1>Hello</h1>\n<!-- /wp:heading --></header>\n<!-- /wp:group -->\n\n<!-- wp:block {\"ref\":4242} /-->";
		$post   = asc_it_post( array( 'post_content' => $markup, 'post_author' => get_current_user_id() ) );
		try {
			$res = asc_it_mcp_call( 'wp_get_blocks', array( 'post_id' => $post, 'include_html' => true ) );
			asc_assert( ! $res['is_error'], 'wp_get_blocks: ' . wp_json_encode( $res['data'] ) );
			$data = $res['data'];
			asc_assert( $data['has_blocks'], 'has_blocks' );
			asc_assert_same( array( 'core/group', 'core/block' ), array_column( $data['blocks'], 'name' ), 'top-level blocks (whitespace skipped)' );
			asc_assert_same( '0.0', $data['blocks'][0]['inner'][0]['path'], 'inner path' );
			asc_assert_same( 1, $data['blocks'][0]['inner'][0]['attrs']['level'], 'heading attrs' );
			asc_assert_same( 4242, $data['blocks'][1]['ref'], 'core/block ref' );
			asc_assert_same( 1, $data['block_counts']['core/heading'], 'block_counts' );
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'mcp site structure: wp_list_comments shows the moderation queue without emails or IPs, for moderators only (API-27)',
	function () {
		$post    = asc_it_post();
		$author  = asc_it_user( 'author' );
		$comment = wp_insert_comment(
			array(
				'comment_post_ID'      => $post,
				'comment_author'       => 'ASC IT Commenter',
				'comment_author_email' => 'commenter-asc-it@example.test',
				'comment_author_IP'    => '192.0.2.44',
				'comment_content'      => 'Please moderate me.',
				'comment_approved'     => 0,
			)
		);
		try {
			$res = asc_it_mcp( 'tools/call', array( 'name' => 'wp_list_comments', 'arguments' => (object) array( 'post_id' => $post ) ) );
			asc_assert( empty( $res['result']['isError'] ), 'wp_list_comments: ' . wp_json_encode( $res ) );
			$items = $res['result']['structuredContent']['items'];
			asc_assert_same( array( $comment ), array_map( 'intval', array_column( $items, 'id' ) ), 'held comment listed' );
			asc_assert_same( 'unapproved', $items[0]['status'], 'status' );
			asc_assert_same( 'ASC IT Commenter', $items[0]['author_name'], 'author name' );
			$json = wp_json_encode( $res );
			asc_assert( false === strpos( $json, 'commenter-asc-it@example.test' ), 'email leaked' );
			asc_assert( false === strpos( $json, '192.0.2.44' ), 'IP leaked' );
			asc_assert_same( 1, $res['result']['structuredContent']['total'], 'pagination total' );

			$approved = asc_it_mcp_call( 'wp_list_comments', array( 'post_id' => $post, 'status' => 'approve' ) );
			asc_assert_same( array(), $approved['data'], 'no approved comments' );

			$denied = asc_it_as_user(
				$author,
				function () {
					return asc_it_mcp_call( 'wp_list_comments' );
				}
			);
			asc_assert( $denied['is_error'] && 403 === $denied['data']['status'], 'author without moderate_comments' );
		} finally {
			wp_delete_comment( $comment, true );
			wp_delete_post( $post, true );
			asc_it_delete_user( $author );
		}
	}
);

asc_it(
	'mcp site structure: wp_list_users lists authors without emails; roles and role filter need list_users (API-27)',
	function () {
		$editor = asc_it_user( 'editor' );
		$post   = asc_it_post( array( 'post_author' => $editor ) );
		try {
			$res = asc_it_mcp( 'tools/call', array( 'name' => 'wp_list_users', 'arguments' => (object) array( 'per_page' => 100 ) ) );
			asc_assert( empty( $res['result']['isError'] ), 'wp_list_users: ' . wp_json_encode( $res ) );
			$rows = array_column( $res['result']['structuredContent']['items'], null, 'id' );
			asc_assert( isset( $rows[ $editor ] ), 'editor listed' );
			asc_assert_same( array( 'editor' ), $rows[ $editor ]['roles'], 'roles for list_users' );
			asc_assert( $rows[ $editor ]['post_count'] >= 1, 'post_count' );
			asc_assert( false === strpos( wp_json_encode( $res ), '@example.test' ), 'email leaked' );

			$as_editor = asc_it_as_user(
				$editor,
				function () {
					return array(
						'list' => asc_it_mcp( 'tools/call', array( 'name' => 'wp_list_users', 'arguments' => (object) array( 'per_page' => 100 ) ) ),
						'role' => asc_it_mcp_call( 'wp_list_users', array( 'role' => 'administrator' ) ),
					);
				}
			);
			$items = $as_editor['list']['result']['structuredContent']['items'];
			asc_assert( count( $items ) >= 1, 'public authors listed' );
			foreach ( $items as $item ) {
				asc_assert( ! isset( $item['roles'] ), 'roles shown without list_users' );
				asc_assert( $item['post_count'] >= 1 || count_user_posts( $item['id'], get_post_types( array( 'show_in_rest' => true ) ), true ) >= 1, 'a user without published posts was listed' );
			}
			asc_assert( $as_editor['role']['is_error'] && 403 === $as_editor['role']['data']['status'], 'role filter without list_users' );
		} finally {
			wp_delete_post( $post, true );
			asc_it_delete_user( $editor );
		}
	}
);

asc_it(
	'mcp site structure: wp_list_block_parts finds synced patterns and reports template support (FEAT-29)',
	function () {
		$block = wp_insert_post(
			array(
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_title'   => 'ASC IT shared CTA',
				'post_content' => '<!-- wp:paragraph --><p>Call us</p><!-- /wp:paragraph -->',
			)
		);
		asc_assert( is_int( $block ) && $block > 0, 'wp_block fixture' );
		try {
			$res = asc_it_mcp_call( 'wp_list_block_parts', array( 'type' => 'wp_block', 'search' => 'ASC IT shared', 'include_content' => true ) );
			asc_assert( ! $res['is_error'], 'wp_list_block_parts: ' . wp_json_encode( $res['data'] ) );
			$ids = array_map( 'intval', array_column( $res['data']['items'], 'id' ) );
			asc_assert_same( array( $block ), $ids, 'synced pattern listed' );
			asc_assert_same( 'synced', $res['data']['items'][0]['sync_status'], 'sync_status' );
			asc_assert( false !== strpos( $res['data']['items'][0]['content'], 'Call us' ), 'content included' );

			$blocks = asc_it_mcp_call( 'wp_get_blocks', array( 'post_id' => $block ) );
			asc_assert( ! $blocks['is_error'] && 'core/paragraph' === $blocks['data']['blocks'][0]['name'], 'wp_get_blocks reads a wp_block' );

			$parts = asc_it_mcp_call( 'wp_list_block_parts', array( 'type' => 'wp_template_part' ) );
			asc_assert( ! $parts['is_error'], 'template parts: ' . wp_json_encode( $parts['data'] ) );
			if ( ! function_exists( 'get_block_templates' ) ) {
				asc_assert_same( 'wp_template_part', $parts['data']['skipped'][0]['type'], 'old WordPress reports the type as skipped' );
			} else {
				foreach ( $parts['data']['items'] as $item ) {
					asc_assert_same( 'wp_template_part', $item['type'], 'part type' );
					asc_assert( array_key_exists( 'area', $item ), 'part area' );
				}
			}
		} finally {
			wp_delete_post( $block, true );
		}
	}
);

asc_it(
	'mcp site structure: wp_list_block_parts search matches synced patterns by title or slug, never by content (R60API-04, R60API-02)',
	function () {
		$ids = array();
		try {
			foreach (
				array(
					'slug'    => array( 'ASC IT plain name', 'asc-it-r60api04-hero', 'x' ),
					'title'   => array( 'ASC IT r60api04 École', 'asc-it-other', 'x' ),
					'content' => array( 'ASC IT unrelated', 'asc-it-unrelated', 'mentions r60api04 and asc-it-r60api04-hero' ),
				) as $key => $row
			) {
				$ids[ $key ] = wp_insert_post(
					array(
						'post_type'    => 'wp_block',
						'post_status'  => 'publish',
						'post_title'   => $row[0],
						'post_name'    => $row[1],
						'post_content' => '<!-- wp:paragraph --><p>' . $row[2] . '</p><!-- /wp:paragraph -->',
					)
				);
				asc_assert( is_int( $ids[ $key ] ) && $ids[ $key ] > 0, $key . ' fixture' );
			}
			$expected = array(
				'asc-it-r60api04-hero' => array( $ids['slug'] ),
				'r60api04'             => array( $ids['slug'], $ids['title'] ),
				'r60api04 école'       => array( $ids['title'] ),
				'mentions r60api04'    => array(),
			);
			foreach ( $expected as $search => $want ) {
				$res = asc_it_mcp_call( 'wp_list_block_parts', array( 'type' => 'wp_block', 'search' => $search ) );
				asc_assert( ! $res['is_error'], $search . ': ' . wp_json_encode( $res['data'] ) );
				$got = array_map( 'intval', array_column( $res['data']['items'], 'id' ) );
				sort( $got );
				sort( $want );
				asc_assert_same( $want, $got, 'search ' . $search );
				asc_assert_same( count( $want ), $res['data']['totals'][0]['total'], 'total for ' . $search );
			}
			asc_assert( ! has_filter( 'posts_search', array( 'AI_Site_Connector_MCP_Read_Tools', 'synced_pattern_search' ) ), 'search filter left on' );
		} finally {
			foreach ( $ids as $id ) {
				wp_delete_post( $id, true );
			}
		}
	}
);

asc_it(
	'mcp site structure: wp_list_users post_count counts pages too; list tools report totals and truncation (R5API-18, R5API-20)',
	function () {
		$author = asc_it_user( 'editor' );
		$page   = asc_it_post( array( 'post_author' => $author, 'post_type' => 'page' ) );
		$block  = wp_insert_post(
			array(
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_title'   => 'ASC IT totals pattern',
				'post_content' => '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->',
			)
		);
		try {
			// wp_list_users is paged: the first text block is the bare item list.
			$res  = asc_it_mcp( 'tools/call', array( 'name' => 'wp_list_users', 'arguments' => (object) array( 'search' => get_userdata( $author )->user_nicename ) ) );
			asc_assert( empty( $res['result']['isError'] ), 'wp_list_users: ' . wp_json_encode( $res ) );
			$rows = array_column( $res['result']['structuredContent']['items'], null, 'id' );
			asc_assert( isset( $rows[ $author ] ), 'page-only author listed' );
			asc_assert_same( 1, $rows[ $author ]['post_count'], 'a published page counts toward post_count' );

			$parts = asc_it_mcp_call( 'wp_list_block_parts', array( 'type' => 'wp_block', 'search' => 'ASC IT totals' ) );
			asc_assert( ! $parts['is_error'], 'wp_list_block_parts: ' . wp_json_encode( $parts['data'] ) );
			asc_assert_same( 1, $parts['data']['page'], 'page' );
			asc_assert_same( false, $parts['data']['truncated'], 'complete list not truncated' );
			asc_assert_same( null, $parts['data']['next_page'], 'no next page' );
			asc_assert_same( 1, $parts['data']['totals'][0]['total'], 'wp_block total' );
			asc_assert_same( 1, $parts['data']['totals'][0]['returned'], 'wp_block returned' );

			$menus = asc_it_mcp_call( 'wp_list_menus' );
			asc_assert( ! $menus['is_error'], 'wp_list_menus: ' . wp_json_encode( $menus['data'] ) );
			asc_assert( array_key_exists( 'navigation_total', $menus['data'] ) && array_key_exists( 'navigation_truncated', $menus['data'] ), 'navigation totals keys' );
			asc_assert( $menus['data']['navigation_total'] >= count( $menus['data']['navigation'] ), 'navigation_total covers the listed posts' );
		} finally {
			wp_delete_post( $block, true );
			wp_delete_post( $page, true );
			asc_it_delete_user( $author );
		}
	}
);

asc_it(
	'mcp wp_create_post: rejects unknown statuses clearly and sets excerpt, terms and featured image in one call (API-30)',
	function () {
		$cat     = wp_insert_term( 'ASC IT API30 ' . wp_generate_password( 4, false ), 'category' );
		$image   = wp_insert_attachment( array( 'post_title' => 'ASC IT image', 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ) );
		$created = 0;
		try {
			asc_assert( ! is_wp_error( $cat ) && $image > 0, 'fixtures' );
			// set_post_thumbnail() needs an image URL, which comes from the attached file.
			update_post_meta( $image, '_wp_attached_file', 'asc-it-api30.png' );
			asc_it_with_permissions(
				array( 'write_content' => true ),
				function () use ( $cat, $image, &$created ) {
					$before = wp_count_posts( 'post' );
					$bad    = asc_it_mcp_call( 'wp_create_post', array( 'title' => 'x', 'content' => 'y', 'status' => 'published' ) );
					asc_assert( $bad['is_error'] && 'asc_invalid_arguments' === $bad['data']['code'], 'bad status: ' . wp_json_encode( $bad['data'] ) );
					asc_assert( false !== strpos( $bad['data']['message'], 'draft, pending, private, publish, future' ), 'allowed statuses named' );
					$future = asc_it_mcp_call( 'wp_create_post', array( 'title' => 'x', 'content' => 'y', 'status' => 'future' ) );
					asc_assert( $future['is_error'] && 'asc_invalid_arguments' === $future['data']['code'], 'future without date' );
					$page = asc_it_mcp_call( 'wp_create_post', array( 'title' => 'x', 'content' => 'y', 'post_type' => 'page', 'categories' => array( $cat['term_id'] ) ) );
					asc_assert( $page['is_error'] && 'asc_invalid_arguments' === $page['data']['code'], 'categories on a page' );
					// R62API-01: core drops these without an error.
					foreach (
						array(
							array( 'categories' => array( $cat['term_id'], 999999999 ) ),
							array( 'tags' => array( $cat['term_id'] ) ),
							array( 'featured_media' => 999999999 ),
						) as $dropped
					) {
						$res = asc_it_mcp_call( 'wp_create_post', array_merge( array( 'title' => 'x', 'content' => 'y', 'status' => 'publish' ), $dropped ) );
						asc_assert( $res['is_error'] && 'asc_invalid_arguments' === $res['data']['code'], 'accepted ' . wp_json_encode( $dropped ) . ': ' . wp_json_encode( $res['data'] ) );
					}
					asc_assert_same( (int) $before->publish, (int) wp_count_posts( 'post' )->publish, 'a refused create published a post' );
					asc_assert_same( (int) $before->draft, (int) wp_count_posts( 'post' )->draft, 'a refused create wrote a post' );

					$ok = asc_it_mcp_call(
						'wp_create_post',
						array(
							'title'          => 'API-30 full',
							'content'        => 'Body',
							'excerpt'        => 'Short summary',
							'categories'     => array( $cat['term_id'] ),
							'featured_media' => $image,
						)
					);
					asc_assert( ! $ok['is_error'], 'create: ' . wp_json_encode( $ok['data'] ) );
					$created = (int) $ok['data']['id'];
					asc_assert_same( 'draft', get_post_status( $created ), 'default status' );
					asc_assert_same( 'Short summary', get_post_field( 'post_excerpt', $created ), 'excerpt' );
					asc_assert_same( array( (int) $cat['term_id'] ), wp_get_post_categories( $created ), 'categories' );
					asc_assert_same( $image, (int) get_post_thumbnail_id( $created ), 'featured image' );
				}
			);
		} finally {
			if ( $created ) {
				wp_delete_post( $created, true );
			}
			wp_delete_post( $image, true );
			if ( ! is_wp_error( $cat ) ) {
				wp_delete_term( $cat['term_id'], 'category' );
			}
		}
	}
);

asc_it(
	'mcp writes: fields a custom type does not support are refused, not dropped (R63API-01)',
	function () {
		// Default supports: title and editor, no excerpt.
		register_post_type(
			'asc_it_r63',
			array(
				'public'       => true,
				'show_in_rest' => true,
				'label'        => 'ASC IT R63',
			)
		);
		rest_get_server(); // Routes are registered on first use; add only this type's.
		( new WP_REST_Posts_Controller( 'asc_it_r63' ) )->register_routes();
		$id = 0;
		try {
			asc_it_with_permissions(
				array( 'write_content' => true ),
				function () use ( &$id ) {
					$args = array( 'title' => 'R63', 'content' => 'Body', 'post_type' => 'asc_it_r63' );
					$res  = asc_it_mcp_call( 'wp_create_post', array_merge( $args, array( 'status' => 'publish', 'excerpt' => 'Lost' ) ) );
					asc_assert( $res['is_error'] && 'asc_invalid_arguments' === $res['data']['code'], 'excerpt accepted: ' . wp_json_encode( $res['data'] ) );
					asc_assert_same( 0, (int) wp_count_posts( 'asc_it_r63' )->publish, 'a refused create published a post' );

					$res = asc_it_mcp_call( 'wp_create_post', $args );
					asc_assert( ! $res['is_error'], 'supported fields refused: ' . wp_json_encode( $res['data'] ) );
					$id = (int) $res['data']['id'];

					remove_post_type_support( 'asc_it_r63', 'editor' );
					$res = asc_it_mcp_call( 'wp_update_post', array( 'id' => $id, 'post_type' => 'asc_it_r63', 'title' => 'Changed', 'content' => 'Lost' ) );
					asc_assert( $res['is_error'] && 'asc_invalid_arguments' === $res['data']['code'], 'content accepted: ' . wp_json_encode( $res['data'] ) );
					asc_assert_same( 'R63', get_post_field( 'post_title', $id ), 'a refused update changed the title' );
				}
			);
		} finally {
			if ( $id ) {
				wp_delete_post( $id, true );
			}
			unregister_post_type( 'asc_it_r63' );
		}
	}
);

asc_it(
	'mcp prompts: prompts/list and prompts/get return the safe-edit workflows (FEAT-12)',
	function () {
		$init = asc_it_mcp( 'initialize', array( 'protocolVersion' => '2025-06-18' ) );
		asc_assert( isset( $init['result']['capabilities']['prompts'] ), 'prompts capability' );
		asc_assert_same( true, $init['result']['capabilities']['tools']['listChanged'], 'tools.listChanged' );
		$list = asc_it_mcp( 'prompts/list' );
		asc_assert_same( array( 'seo_audit', 'fix_broken_links', 'safe_content_edit' ), array_column( $list['result']['prompts'], 'name' ), 'prompt names' );
		$get = asc_it_mcp( 'prompts/get', array( 'name' => 'seo_audit', 'arguments' => (object) array( 'target' => '/about/' ) ) );
		$text = $get['result']['messages'][0]['content']['text'];
		asc_assert( false !== strpos( $text, '/about/' ) && false !== strpos( $text, 'dry_run=false' ), 'prompt text' );
		// Every tool a prompt names exists.
		$tools = array_keys( AI_Site_Connector_MCP_Server::tool_definitions() );
		foreach ( AI_Site_Connector_MCP_Prompts::definitions() as $name => $def ) {
			preg_match_all( '/\bwp_[a-z_]+\b/', $def['template'] . AI_Site_Connector_MCP_Prompts::SAFE_FLOW, $m );
			foreach ( array_unique( $m[0] ) as $tool ) {
				if ( in_array( $tool, array( 'wp_block', 'wp_template_part' ), true ) ) {
					continue;
				}
				asc_assert( in_array( $tool, $tools, true ), "prompt {$name} names unknown tool {$tool}" );
			}
		}
	}
);

asc_it(
	'mcp tools.listChanged: a permission toggle after tools/list queues one notification for SSE clients (FEAT-30)',
	function () {
		// Start from a credential that has listed nothing: since R16API-04 an
		// earlier test's resources/list leaves its own fingerprint, which
		// rightly queues notifications/resources/list_changed once the
		// access state it recorded is gone.
		$keys = array_map( array( 'AI_Site_Connector_MCP_List_Changed', 'storage_key' ), array_keys( AI_Site_Connector_MCP_List_Changed::LISTS ) );
		array_map( 'delete_transient', $keys );
		$req = new WP_REST_Request( 'POST', '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp' );
		$req->set_header( 'accept', 'application/json, text/event-stream' );
		try {
			asc_it_mcp( 'tools/list' );
			AI_Site_Connector_MCP_List_Changed::observe( $req, 'ping' );
			asc_assert_same( array(), AI_Site_Connector_MCP_List_Changed::pending(), 'nothing changed' );
			$on = ! AI_Site_Connector_Permissions::can( AI_Site_Connector_Permissions::TOOL_WRITE_CONTENT );
			asc_it_with_permissions(
				array( 'write_content' => $on ),
				function () use ( $req ) {
					AI_Site_Connector_MCP_List_Changed::observe( $req, 'ping' );
					asc_assert_same( array( 'notifications/tools/list_changed' ), array_column( AI_Site_Connector_MCP_List_Changed::pending(), 'method' ), 'one tools notification queued (resources never listed)' );
					AI_Site_Connector_MCP_List_Changed::observe( $req, 'ping' );
					asc_assert_same( array(), AI_Site_Connector_MCP_List_Changed::pending(), 'notified once' );
				}
			);
		} finally {
			array_map( 'delete_transient', $keys );
		}
	}
);

asc_it(
	'mcp site structure: wp_list_comments primes posts and skips per-row comment-page queries (R5API-06)',
	function () {
		global $wpdb;
		$posts    = array( asc_it_post(), asc_it_post() );
		$comments = array();
		foreach ( $posts as $post ) {
			for ( $i = 0; $i < 2; $i++ ) {
				$comments[] = wp_insert_comment(
					array(
						'comment_post_ID'  => $post,
						'comment_author'   => 'ASC IT Commenter',
						'comment_content'  => 'asc-it-r5api06 comment ' . $i,
						'comment_approved' => 1,
					)
				);
			}
		}
		$count_rows = function ( $per_page ) use ( $wpdb ) {
			$queries = 0;
			$watch   = function ( $sql ) use ( &$queries, $wpdb ) {
				if ( false !== strpos( $sql, $wpdb->comments ) || false !== strpos( $sql, $wpdb->posts ) ) {
					++$queries;
				}
				return $sql;
			};
			wp_cache_flush();
			add_filter( 'query', $watch );
			try {
				$res = asc_it_mcp_call( 'wp_list_comments', array( 'status' => 'approve', 'search' => 'asc-it-r5api06', 'per_page' => $per_page ) );
			} finally {
				remove_filter( 'query', $watch );
			}
			asc_assert( ! $res['is_error'], 'wp_list_comments: ' . wp_json_encode( $res ) );
			return array( $queries, $res['data'] );
		};
		$page_comments = get_option( 'page_comments' );
		$per_page_opt  = get_option( 'comments_per_page' );
		update_option( 'page_comments', 1 );
		update_option( 'comments_per_page', 1 );
		try {
			list( $one ) = $count_rows( 1 );
			list( $four, $items ) = $count_rows( 4 );
			asc_assert_same( 4, count( $items ), 'four comments listed' );
			asc_assert( $four - $one <= 1, sprintf( 'comment/post queries grow with rows: %d for 1 row, %d for 4', $one, $four ) );
			foreach ( $items as $item ) {
				asc_assert_same( get_permalink( $item['post_id'] ) . '#comment-' . $item['id'], $item['link'], 'link without a comment-page lookup' );
			}
		} finally {
			update_option( 'page_comments', $page_comments );
			update_option( 'comments_per_page', $per_page_opt );
			foreach ( $comments as $comment ) {
				wp_delete_comment( $comment, true );
			}
			foreach ( $posts as $post ) {
				wp_delete_post( $post, true );
			}
		}
	}
);

asc_it(
	'mcp site structure: wp_list_comments search ignores email/IP, lists public types only and hides unreadable posts (R5SEC-15, R5SEC-16)',
	function () {
		$moderator = asc_it_user( 'author' );
		$other     = asc_it_user( 'author' );
		( new WP_User( $moderator ) )->add_cap( 'moderate_comments' );
		$public    = asc_it_post( array( 'post_author' => $moderator ) );
		$private   = asc_it_post( array( 'post_author' => $other, 'post_status' => 'private' ) );
		$insert    = function ( $post, $content, $extra = array() ) {
			return wp_insert_comment(
				array_merge(
					array(
						'comment_post_ID'      => $post,
						'comment_author'       => 'ASC IT Commenter',
						'comment_author_email' => 'r5sec15-hidden@example.test',
						'comment_author_IP'    => '192.0.2.155',
						'comment_content'      => $content,
						'comment_approved'     => 1,
					),
					$extra
				)
			);
		};
		$comments = array(
			'visible' => $insert( $public, 'asc-it-r5sec visible' ),
			'note'    => $insert( $public, 'asc-it-r5sec internal note', array( 'comment_type' => 'note' ) ),
			'ping'    => $insert( $public, 'asc-it-r5sec ping', array( 'comment_type' => 'pingback' ) ),
			'private' => $insert( $private, 'asc-it-r5sec on a private post' ),
		);
		try {
			$list = function ( $arguments ) use ( $moderator ) {
				return asc_it_as_user(
					$moderator,
					function () use ( $arguments ) {
						$res = asc_it_mcp( 'tools/call', array( 'name' => 'wp_list_comments', 'arguments' => (object) $arguments ) );
						asc_assert( empty( $res['result']['isError'] ), 'wp_list_comments: ' . wp_json_encode( $res ) );
						return $res['result']['structuredContent'];
					}
				);
			};

			// R5SEC-15: an email or IP search finds nothing, a content search does.
			foreach ( array( 'r5sec15-hidden@example.test', '192.0.2.155' ) as $probe ) {
				$res = $list( array( 'status' => 'all', 'type' => 'all', 'search' => $probe ) );
				asc_assert_same( 0, $res['total'], 'search matched ' . $probe );
			}
			$res = $list( array( 'status' => 'all', 'search' => 'asc-it-r5sec visible' ) );
			asc_assert_same( array( $comments['visible'] ), array_map( 'intval', array_column( $res['items'], 'id' ) ), 'content search' );
			$res = $list( array( 'status' => 'all', 'post_id' => $public, 'search' => 'ASC IT Commenter' ) );
			asc_assert_same( array( $comments['visible'] ), array_map( 'intval', array_column( $res['items'], 'id' ) ), 'author name search' );

			// R5SEC-16: type defaults to comment; internal types never listed.
			$res = $list( array( 'status' => 'all', 'search' => 'asc-it-r5sec' ) );
			asc_assert_same( array( $comments['visible'] ), array_map( 'intval', array_column( $res['items'], 'id' ) ), 'default type, readable posts only' );
			asc_assert_same( 1, $res['total'], 'total counts readable comments only' );
			asc_assert_same( true, $res['total_exact'], 'exact total' );
			$res = $list( array( 'status' => 'all', 'type' => 'all', 'search' => 'asc-it-r5sec' ) );
			$ids = array_map( 'intval', array_column( $res['items'], 'id' ) );
			sort( $ids );
			$expected = array( $comments['visible'], $comments['ping'] );
			sort( $expected );
			asc_assert_same( $expected, $ids, 'type all: public types on readable posts' );
			$note = asc_it_as_user(
				$moderator,
				function () {
					return asc_it_mcp_call( 'wp_list_comments', array( 'type' => 'note' ) );
				}
			);
			asc_assert( $note['is_error'], 'internal type accepted' );

			// An administrator still sees the private post's comment.
			$res = asc_it_mcp( 'tools/call', array( 'name' => 'wp_list_comments', 'arguments' => (object) array( 'status' => 'all', 'post_id' => $private ) ) );
			asc_assert_same( array( $comments['private'] ), array_map( 'intval', array_column( $res['result']['structuredContent']['items'], 'id' ) ), 'admin reads private post comments' );
			asc_assert( false === strpos( wp_json_encode( $res ), 'r5sec15-hidden@example.test' ), 'email leaked' );

			// The post type's own REST controller decides, as in core.
			register_post_type(
				'asc_it_locked',
				array(
					'public'                => true,
					'show_in_rest'          => true,
					'rest_controller_class' => 'AI_Site_Connector_Test_Locked_Posts_Controller',
				)
			);
			$locked             = asc_it_post( array( 'post_type' => 'asc_it_locked', 'post_author' => $other ) );
			$comments['locked'] = $insert( $locked, 'asc-it-r5sec locked' );
			$res                = $list( array( 'status' => 'approve', 'post_id' => $locked ) );
			asc_assert_same( array(), $res['items'], 'comment on a post its REST controller refuses' );
			asc_assert_same( 0, $res['total'], 'locked total' );
		} finally {
			foreach ( $comments as $comment ) {
				wp_delete_comment( $comment, true );
			}
			if ( isset( $locked ) ) {
				wp_delete_post( $locked, true );
			}
			unregister_post_type( 'asc_it_locked' );
			wp_delete_post( $public, true );
			wp_delete_post( $private, true );
			asc_it_delete_user( $moderator );
			asc_it_delete_user( $other );
		}
	}
);

asc_it(
	'mcp site structure: wp_list_revisions pages older revisions with a stable keyset cursor (R5API-07)',
	function () {
		$post = asc_it_post( array( 'post_title' => 'Paged rev', 'post_content' => 'v0', 'post_author' => get_current_user_id() ) );
		try {
			if ( ! wp_revisions_enabled( get_post( $post ) ) ) {
				return;
			}
			for ( $i = 1; $i <= 5; $i++ ) {
				wp_update_post( array( 'ID' => $post, 'post_content' => 'v' . $i ) );
			}
			$all = wp_get_post_revisions( $post, array( 'fields' => 'ids' ) );
			$res = asc_it_mcp_call( 'wp_list_revisions', array( 'post_id' => $post, 'per_page' => 2 ) );
			asc_assert( ! $res['is_error'], 'page 1: ' . wp_json_encode( $res['data'] ) );
			asc_assert_same( count( $all ), $res['data']['total'], 'COUNT total matches core' );
			asc_assert_same( 2, count( $res['data']['revisions'] ), 'page 1 size' );
			asc_assert_same( true, $res['data']['has_more'], 'page 1 has_more' );
			$seen   = array_column( $res['data']['revisions'], 'id' );
			$cursor = $res['data']['next_cursor'];
			asc_assert( is_string( $cursor ) && '|' . end( $seen ) === substr( $cursor, -strlen( '|' . end( $seen ) ) ), 'cursor ends with the last id on the page: ' . wp_json_encode( $cursor ) );

			// A new revision after page 1 must not shift the next page.
			wp_update_post( array( 'ID' => $post, 'post_content' => 'v6' ) );
			$guard = 0;
			while ( null !== $cursor && $guard++ < 10 ) {
				$next = asc_it_mcp_call( 'wp_list_revisions', array( 'post_id' => $post, 'per_page' => 2, 'cursor' => $cursor ) );
				asc_assert( ! $next['is_error'], 'next page: ' . wp_json_encode( $next['data'] ) );
				$ids = array_column( $next['data']['revisions'], 'id' );
				asc_assert_same( array(), array_values( array_intersect( $seen, $ids ) ), 'a revision repeated across pages' );
				$seen   = array_merge( $seen, $ids );
				$cursor = $next['data']['next_cursor'];
			}
			asc_assert_same( array_map( 'intval', array_values( $all ) ), $seen, 'every revision reached exactly once, newest first' );

			$bad = asc_it_mcp_call( 'wp_list_revisions', array( 'post_id' => $post, 'cursor' => 'not-a-cursor' ) );
			asc_assert( $bad['is_error'] && 400 === $bad['data']['status'], 'malformed cursor is a 400' );
		} finally {
			wp_delete_post( $post, true );
		}
	}
);
