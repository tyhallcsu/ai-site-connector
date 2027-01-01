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

asc_it(
	'mcp wp_purge_cache: same gate as POST /cache/purge, layers can be skipped (API-20)',
	function () {
		$off = asc_it_with_permissions(
			array( 'purge_cache' => false ),
			function () {
				return asc_it_mcp_call( 'wp_purge_cache', array( 'object' => false ) );
			}
		);
		asc_assert( $off['is_error'], 'wp_purge_cache ran with purge_cache off' );
		asc_assert_same( 403, $off['data']['status'], 'purge_cache off status' );

		$none = array(
			'object'     => false,
			'rocket'     => false,
			'litespeed'  => false,
			'w3tc'       => false,
			'elementor'  => false,
			'cloudflare' => false,
		);
		$on   = asc_it_with_permissions(
			array( 'purge_cache' => true ),
			function () use ( $none ) {
				return asc_it_mcp_call( 'wp_purge_cache', $none );
			}
		);
		asc_assert( ! $on['is_error'], 'wp_purge_cache failed: ' . wp_json_encode( $on['data'] ) );
		asc_assert_same( array(), $on['data']['purged'], 'skipped layers were purged' );
		asc_assert( in_array( 'object_cache', $on['data']['skipped'], true ), 'object cache not reported as skipped' );

		$editor = asc_it_user( 'editor' );
		try {
			$denied = asc_it_as_user(
				$editor,
				function () use ( $none ) {
					return asc_it_with_permissions(
						array( 'purge_cache' => true ),
						function () use ( $none ) {
							return asc_it_mcp_call( 'wp_purge_cache', $none );
						}
					);
				}
			);
			asc_assert( $denied['is_error'], 'an editor purged caches over MCP' );
		} finally {
			asc_it_delete_user( $editor );
		}
	}
);

asc_it(
	'mcp wp_upload_media: same gate and URL guard as POST /media/sideload (API-20)',
	function () {
		$off = asc_it_with_permissions(
			array( 'upload_media' => false ),
			function () {
				return asc_it_mcp_call( 'wp_upload_media', array( 'url' => 'https://example.com/cat.png' ) );
			}
		);
		asc_assert( $off['is_error'], 'wp_upload_media ran with upload_media off' );
		asc_assert_same( 403, $off['data']['status'], 'upload_media off status' );

		$missing = asc_it_mcp_call( 'wp_upload_media', array() );
		asc_assert( $missing['is_error'] && 'asc_invalid_arguments' === $missing['data']['code'], 'url is not required' );

		$seen   = array();
		$before = (int) wp_count_posts( 'attachment' )->inherit;
		$res    = asc_it_with_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( &$seen ) {
				$seen[] = $url;
				return new WP_Error( 'asc_it_no_http', 'No HTTP in tests.' );
			},
			function () {
				return asc_it_with_permissions(
					array( 'upload_media' => true ),
					function () {
						return asc_it_mcp_call( 'wp_upload_media', array( 'url' => 'http://169.254.169.254/latest/meta-data/' ) );
					}
				);
			},
			10,
			3
		);
		asc_assert( $res['is_error'], 'metadata URL was accepted over MCP' );
		asc_assert_same( 'asc_url_internal', $res['data']['code'], 'URL guard error code' );
		asc_assert_same( array(), $seen, 'the internal URL was requested' );
		asc_assert_same( $before, (int) wp_count_posts( 'attachment' )->inherit, 'an attachment was created' );
	}
);

asc_it(
	'mcp wp_recent_changes: lists edited content since a date, same as /export/recent-changes (API-20)',
	function () {
		$post = asc_it_post( array( 'post_title' => 'ASC IT recent change' ) );
		try {
			$since = gmdate( 'Y-m-d\TH:i:s\Z', time() - HOUR_IN_SECONDS );
			$mcp   = asc_it_mcp_call( 'wp_recent_changes', array( 'since' => $since, 'post_types' => array( 'post' ) ) );
			asc_assert( ! $mcp['is_error'], 'wp_recent_changes failed: ' . wp_json_encode( $mcp['data'] ) );
			asc_assert( in_array( $post, wp_list_pluck( $mcp['data']['items'], 'id' ), true ), 'new post not listed' );

			$rest = asc_it_rest( 'GET', '/export/recent-changes', array( 'since' => $since, 'post_types' => array( 'post' ) ) )->get_data();
			unset( $rest['generated_at'], $mcp['data']['generated_at'] );
			asc_assert_same( $rest, $mcp['data'], 'wp_recent_changes differs from REST' );

			$bad = asc_it_mcp_call( 'wp_recent_changes', array( 'post_types' => 'post' ) );
			asc_assert( $bad['is_error'], 'post_types must be an array' );
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'mcp wp_site_report: admin gets the capability report; editors are refused (API-20)',
	function () {
		$admin = asc_it_mcp_call( 'wp_site_report' );
		asc_assert( ! $admin['is_error'], 'wp_site_report failed: ' . wp_json_encode( $admin['data'] ) );
		$rest = asc_it_rest( 'GET', '/diagnostics/site-report' )->get_data();
		asc_assert_same( array_keys( $rest ), array_keys( $admin['data'] ), 'wp_site_report sections differ from REST' );

		$editor = asc_it_user( 'editor' );
		try {
			$denied = asc_it_as_user(
				$editor,
				function () {
					return asc_it_mcp_call( 'wp_site_report' );
				}
			);
			asc_assert( $denied['is_error'], 'an editor read the site report over MCP' );
		} finally {
			asc_it_delete_user( $editor );
		}
	}
);

asc_it(
	'taxonomies and terms: list, look up by slug/search/id, page, and feed wp_update_content (API-24)',
	function () {
		$cat  = wp_insert_term( 'ASC IT Category', 'category', array( 'slug' => 'asc-it-category' ) );
		$cat2 = wp_insert_term( 'ASC IT Other', 'category', array( 'slug' => 'asc-it-other' ) );
		asc_assert( ! is_wp_error( $cat ) && ! is_wp_error( $cat2 ), 'could not create term fixtures' );
		$post = asc_it_post();
		try {
			$taxes = asc_it_mcp_call( 'wp_list_taxonomies', array( 'post_type' => 'post' ) );
			asc_assert( ! $taxes['is_error'], 'wp_list_taxonomies failed: ' . wp_json_encode( $taxes['data'] ) );
			$by_name = array();
			foreach ( $taxes['data']['items'] as $item ) {
				$by_name[ $item['name'] ] = $item;
			}
			asc_assert( isset( $by_name['category'], $by_name['post_tag'] ), 'post taxonomies missing' );
			asc_assert( in_array( 'post', $by_name['category']['object_types'], true ), 'category object_types' );
			asc_assert_same( true, $by_name['category']['hierarchical'], 'category hierarchical' );
			asc_assert_same( true, $by_name['category']['can_assign'], 'admin can assign categories' );
			asc_assert_same( $taxes['data'], asc_it_rest( 'GET', '/taxonomies', array( 'post_type' => 'post' ) )->get_data(), 'wp_list_taxonomies differs from REST' );

			$pages = asc_it_rest( 'GET', '/taxonomies', array( 'post_type' => 'page' ) )->get_data();
			asc_assert( ! in_array( 'category', wp_list_pluck( $pages['items'], 'name' ), true ), 'post_type filter ignored' );
			asc_assert_same( 400, asc_it_rest( 'GET', '/taxonomies', array( 'post_type' => 'no_such_type' ) )->get_status(), 'unknown post_type' );
			// R60API-03: a malformed filter is refused, not dropped or repaired.
			foreach ( array( '!!!', '/', 'po!st', 'post,page' ) as $bad ) {
				asc_assert_same( 400, asc_it_rest( 'GET', '/taxonomies', array( 'post_type' => $bad ) )->get_status(), "REST malformed post_type {$bad}" );
				$refused = asc_it_mcp_call( 'wp_list_taxonomies', array( 'post_type' => $bad ) );
				asc_assert( $refused['is_error'] && 400 === $refused['data']['status'], "MCP malformed post_type {$bad} accepted" );
			}
			asc_assert_same( $taxes['data'], asc_it_rest( 'GET', '/taxonomies', array( 'post_type' => 'POST' ) )->get_data(), 'post_type case is ignored' );

			$by_slug = asc_it_mcp_call( 'wp_list_terms', array( 'taxonomy' => 'category', 'slug' => 'asc-it-category' ) );
			asc_assert( ! $by_slug['is_error'], 'wp_list_terms failed: ' . wp_json_encode( $by_slug['data'] ) );
			asc_assert_same( 1, $by_slug['data']['total'], 'slug lookup total' );
			asc_assert_same( (int) $cat['term_id'], $by_slug['data']['items'][0]['id'], 'slug lookup id' );

			$search = asc_it_mcp_call( 'wp_list_terms', array( 'taxonomy' => 'category', 'search' => 'ASC IT' ) );
			asc_assert_same( 2, $search['data']['total'], 'search total' );

			$page1 = asc_it_mcp_call( 'wp_list_terms', array( 'taxonomy' => 'category', 'search' => 'ASC IT', 'limit' => 1 ) );
			asc_assert_same( 1, $page1['data']['next_offset'], 'first page next_offset' );
			$page2 = asc_it_mcp_call( 'wp_list_terms', array( 'taxonomy' => 'category', 'search' => 'ASC IT', 'limit' => 1, 'offset' => 1 ) );
			asc_assert_same( null, $page2['data']['next_offset'], 'last page next_offset' );
			asc_assert( $page1['data']['items'][0]['id'] < $page2['data']['items'][0]['id'], 'terms are not ordered by id' );

			$by_id = asc_it_rest( 'GET', '/terms', array( 'taxonomy' => 'category', 'include' => (string) $cat2['term_id'] ) )->get_data();
			asc_assert_same( array( 'asc-it-other' ), wp_list_pluck( $by_id['items'], 'slug' ), 'include lookup' );

			$unknown = asc_it_mcp_call( 'wp_list_terms', array( 'taxonomy' => 'no_such_tax' ) );
			asc_assert( $unknown['is_error'] && 400 === $unknown['data']['status'], 'unknown taxonomy accepted' );
			$missing = asc_it_mcp_call( 'wp_list_terms', array() );
			asc_assert( $missing['is_error'] && 'asc_invalid_arguments' === $missing['data']['code'], 'taxonomy is not required' );

			// The slug it found is accepted by a content update.
			$plan = asc_it_mcp_call(
				'wp_update_content',
				array(
					'post_id' => $post,
					'changes' => array( 'terms' => array( 'category' => array( $by_slug['data']['items'][0]['slug'] ) ) ),
				)
			);
			asc_assert( ! $plan['is_error'], 'dry run with the looked-up slug failed: ' . wp_json_encode( $plan['data'] ) );
		} finally {
			wp_delete_post( $post, true );
			wp_delete_term( (int) $cat['term_id'], 'category' );
			wp_delete_term( (int) $cat2['term_id'], 'category' );
		}
	}
);

asc_it(
	'terms: parent=0 on a flat taxonomy honours limit and offset (R59API-01)',
	function () {
		$ids = array();
		try {
			foreach ( array( 'one', 'two', 'three' ) as $suffix ) {
				$term = wp_insert_term( 'ASC IT R59 ' . $suffix, 'post_tag' );
				asc_assert( ! is_wp_error( $term ), 'could not create tag fixture' );
				$ids[] = (int) $term['term_id'];
			}
			$args = array( 'taxonomy' => 'post_tag', 'search' => 'ASC IT R59', 'parent' => 0, 'limit' => 1 );
			foreach ( $ids as $offset => $id ) {
				$page = asc_it_rest( 'GET', '/terms', $args + array( 'offset' => $offset ) )->get_data();
				asc_assert_same( array( $id ), wp_list_pluck( $page['items'], 'id' ), "page at offset {$offset}" );
				asc_assert_same( 3, $page['total'], "total at offset {$offset}" );
				asc_assert_same( $offset < 2 ? $offset + 1 : null, $page['next_offset'], "next_offset at offset {$offset}" );
				$mcp = asc_it_mcp_call( 'wp_list_terms', $args + array( 'offset' => $offset ) );
				asc_assert_same( $page, $mcp['data'], "wp_list_terms differs from REST at offset {$offset}" );
			}
			$past = asc_it_rest( 'GET', '/terms', $args + array( 'offset' => 100 ) )->get_data();
			asc_assert_same( array(), $past['items'], 'offset past the end' );
		} finally {
			foreach ( $ids as $id ) {
				wp_delete_term( $id, 'post_tag' );
			}
		}
	}
);

asc_it(
	'terms: hide_empty totals count an empty parent of a non-empty child, so paging reaches the child (R62API-02)',
	function () {
		$ids  = array();
		$post = 0;
		try {
			foreach ( array( 'parent', 'child', 'empty' ) as $name ) {
				$term = wp_insert_term( 'ASC IT R62 ' . $name, 'category', array( 'parent' => 'child' === $name ? $ids['parent'] : 0 ) );
				asc_assert( ! is_wp_error( $term ), "could not create {$name} category fixture" );
				$ids[ $name ] = (int) $term['term_id'];
			}
			$post = asc_it_post( array( 'post_status' => 'publish' ) );
			wp_set_post_terms( $post, array( $ids['child'] ), 'category' );

			$args = array( 'taxonomy' => 'category', 'search' => 'ASC IT R62', 'hide_empty' => true, 'limit' => 1 );
			foreach ( array( $ids['parent'], $ids['child'] ) as $offset => $id ) {
				$page = asc_it_rest( 'GET', '/terms', $args + array( 'offset' => $offset ) )->get_data();
				asc_assert_same( array( $id ), wp_list_pluck( $page['items'], 'id' ), "page at offset {$offset}" );
				asc_assert_same( 2, $page['total'], "total at offset {$offset}" );
				asc_assert_same( 0 === $offset ? 1 : null, $page['next_offset'], "next_offset at offset {$offset}" );
				$mcp = asc_it_mcp_call( 'wp_list_terms', $args + array( 'offset' => $offset ) );
				asc_assert_same( $page, $mcp['data'], "wp_list_terms differs from REST at offset {$offset}" );
			}
		} finally {
			if ( $post ) {
				wp_delete_post( $post, true );
			}
			foreach ( array_reverse( $ids ) as $id ) {
				wp_delete_term( $id, 'category' );
			}
		}
	}
);

asc_it(
	'terms: a non-public taxonomy is listed only to users who may assign or manage its terms (API-24)',
	function () {
		register_taxonomy(
			'asc_it_private',
			'post',
			array(
				'public'       => false,
				'show_ui'      => true,
				'capabilities' => array(
					'manage_terms' => 'manage_options',
					'edit_terms'   => 'manage_options',
					'delete_terms' => 'manage_options',
					'assign_terms' => 'manage_options',
				),
			)
		);
		$contributor = asc_it_user( 'contributor' );
		try {
			asc_assert_same( 200, asc_it_rest( 'GET', '/terms', array( 'taxonomy' => 'asc_it_private' ) )->get_status(), 'admin cannot list private terms' );
			$denied = asc_it_as_user(
				$contributor,
				function () {
					return asc_it_rest( 'GET', '/terms', array( 'taxonomy' => 'asc_it_private' ) );
				}
			);
			asc_assert_same( 403, $denied->get_status(), 'contributor listed private terms' );
			$public = asc_it_as_user(
				$contributor,
				function () {
					return asc_it_rest( 'GET', '/terms', array( 'taxonomy' => 'category' ) );
				}
			);
			asc_assert_same( 200, $public->get_status(), 'contributor cannot list categories' );
		} finally {
			unregister_taxonomy( 'asc_it_private' );
			asc_it_delete_user( $contributor );
		}
	}
);
