<?php
/**
 * Read-only MCP tools that answer common site-editing questions without a
 * REST route of their own (API-25, API-27, FEAT-29):
 *
 * - wp_list_menus        classic navigation menus, locations and items, plus
 *                        block-theme wp_navigation posts;
 * - wp_list_revisions    a post's revisions and which fields each changed;
 * - wp_get_blocks        the parse_blocks() tree of a post: the same paths
 *                        and row fields as wp_list_blocks (the canonical
 *                        source of wp_edit_block paths), nested;
 * - wp_list_comments     the comment moderation queue;
 * - wp_list_users        authors (everyone with list_users);
 * - wp_list_block_parts  synced patterns (wp_block), FSE template parts and
 *                        templates, and registered block patterns.
 *
 * They run in-process rather than through rest_do_request(), so each one
 * names the core REST route it mirrors (GET /wp/v2/menus, /wp/v2/comments,
 * /wp/v2/users, the post type's item route, ...) and checks it against the
 * Application Password's route scopes itself: a password scoped only to
 * the MCP endpoint is refused, as for every other tool (SEC-24), and
 * scopes() feeds those routes to the "MCP (all tools)" preset. Each also
 * checks the read_content tool permission plus the WordPress capability
 * core's own route would require (edit_theme_options, edit_post,
 * moderate_comments, list_users), and returns no email addresses, IPs or
 * user agents.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_MCP_Read_Tools {

	/** Most nodes wp_get_blocks returns before it stops and sets truncated. */
	const MAX_BLOCK_NODES = 2000;

	/** Longest content / HTML string returned per item. */
	const MAX_TEXT = 50000;

	/** Most items wp_list_block_parts returns per type and page. */
	const MAX_PARTS_PER_TYPE = 100;

	/** wp_block posts read per query while wp_list_block_parts filters for readability. */
	const PART_SCAN_CHUNK = 200;

	/**
	 * wp_block posts wp_list_block_parts reads before it stops counting
	 * past a full page and reports the total as a lower bound.
	 */
	const PART_SCAN_LIMIT = 2000;

	/**
	 * Hard cap on the wp_block posts one wp_list_block_parts call reads,
	 * whatever the page (R30API-01), in whole chunks. Past it the wp_block
	 * type returns what it found, not truncated, with scan_limit_reached
	 * true instead of reading the whole table; deeper pages need a search.
	 */
	const PART_SCAN_MAX = 12200;

	/**
	 * Largest page wp_list_block_parts accepts (R30API-01): the last page
	 * that starts before PART_SCAN_MAX.
	 */
	const PART_MAX_PAGE = 122;

	/** Query var marking the wp_block query whose search is limited to title and slug (R60API-04). */
	const PART_SEARCH_VAR = 'ai_site_connector_part_search';

	/** Most wp_navigation posts wp_list_menus lists. */
	const MAX_NAVIGATION = 100;

	/** wp_list_block_parts types. */
	const PART_TYPES = array( 'wp_block', 'wp_template_part', 'wp_template', 'pattern' );

	/** Comment statuses wp_list_comments accepts. */
	const COMMENT_STATUSES = array( 'hold', 'approve', 'spam', 'trash', 'all' );

	/**
	 * Comment types wp_list_comments lists (R5SEC-16): core's public
	 * types only, never internal ones such as block notes or plugin
	 * notes. 'all' means every type on this list.
	 */
	const COMMENT_TYPES = array( 'comment', 'pingback', 'trackback' );

	/** Comments read per query while wp_list_comments filters for readability. */
	const COMMENT_SCAN_CHUNK = 200;

	/**
	 * Comments wp_list_comments checks for readability beyond the requested
	 * page (R5SEC-16). A call scans at most this many plus the comments up to
	 * the end of the page; within that the total is exact, past it the total
	 * counts only the readable comments seen so far and is flagged inexact.
	 */
	const COMMENT_SCAN_LIMIT = 2000;

	/**
	 * Hard cap on the comments one wp_list_comments call reads, whatever the
	 * offset or page (R29API-01), in whole chunks. Past it the call returns
	 * what it found with has_more false and scan_limit_reached true instead
	 * of reading the whole table; deeper pages need a narrower status,
	 * post_id or search.
	 */
	const COMMENT_SCAN_MAX = 12200;

	/**
	 * Largest offset (and page) wp_list_comments accepts (R29API-01): no
	 * comment at or past COMMENT_SCAN_MAX can be listed.
	 */
	const COMMENT_MAX_OFFSET = self::COMMENT_SCAN_MAX;

	/** Query var tagging the wp_list_comments search for comments_clauses. */
	const COMMENT_SEARCH_VAR = 'ai_site_connector_comment_search';

	/**
	 * Tool definitions, in the field layout of
	 * AI_Site_Connector_MCP_Server::tool_definitions().
	 *
	 * @return array[]
	 */
	public static function definitions() {
		$post_id  = array( 'type' => 'integer', 'minimum' => 1 );
		$per_page = array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100 );
		$page     = array( 'type' => 'integer', 'minimum' => 1 );
		// R5API-17: the shared paging aliases (limit = per_page, offset).
		$limit  = $per_page + array( 'description' => AI_Site_Connector_Paging::PER_PAGE_LIMIT_ALIAS );
		$offset = array(
			'type'        => 'integer',
			'minimum'     => 0,
			'description' => AI_Site_Connector_Paging::PAGE_OFFSET_ALIAS,
		);
		$tools    = array(
			array(
				'name'         => 'wp_list_menus',
				'title'        => 'List navigation menus',
				'description'  => 'Navigation menus. Without menu_id: every classic menu (id, name, slug, item count, theme locations), the registered theme locations with the menu assigned to each, and block-theme Navigation posts (wp_navigation, at most 100; navigation_total and navigation_truncated say when there are more; read their blocks with wp_get_blocks). With menu_id: that menu\'s items as a tree (title, url, type, object, object_id, target, classes, children). Needs the edit_theme_options capability. Read-only.',
				'input_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'menu_id' => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => 'Classic menu term id from the list.',
						),
					),
					'additionalProperties' => false,
				),
				'output'       => 'object',
			),
			array(
				'name'         => 'wp_list_revisions',
				'title'        => 'List post revisions',
				'description'  => 'Revisions of one post or page, newest first: id, date_gmt, author, author_name (empty for another user who is not a public author, unless you have list_users and the name is not their login name), whether it is an autosave, and changed (title/content/excerpt compared with the next older revision; null for the oldest one returned). Required: post_id. Optional: per_page or limit (1-50, default 10), cursor (keyset cursor: pass next_cursor from the previous page to get the next older page; stable while revisions are added or an autosave is updated), include_content (adds each revision\'s raw title, excerpt and content; large). Also returns total, has_more, next_cursor (null on the last page) and the shared pagination block. Needs permission to edit the post. Read-only; restore with wp_update_content.',
				'input_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'post_id'         => $post_id,
						'per_page'        => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 50 ),
						'limit'           => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'maximum'     => 50,
							'description' => AI_Site_Connector_Paging::PER_PAGE_LIMIT_ALIAS,
						),
						'cursor'          => array(
							'type'        => 'string',
							'maxLength'   => 64,
							'description' => 'Opaque keyset cursor: next_cursor of the previous page. Only revisions after it (older) are returned.',
						),
						'include_content' => array( 'type' => 'boolean' ),
					),
					'required'             => array( 'post_id' ),
					'additionalProperties' => false,
				),
				'output'       => 'object',
			),
			array(
				'name'         => 'wp_get_blocks',
				'title'        => 'Get block tree',
				'description'  => 'Nested view of wp_list_blocks: the block tree of one post, page, synced pattern (wp_block), Navigation or template part. Every node has the same path as wp_list_blocks ("2.0" = first inner block of the third block; pass it to wp_edit_block as path) and the same row fields (path, name, depth, inner_blocks, text), plus full attrs and inner (child nodes); core/block references carry ref (the wp_block id). Also block_counts per block name and modified_gmt (wp_edit_block\'s expected_modified_gmt). Required: post_id. Optional: include_html (adds each block\'s own HTML), max_depth (1-20, default 10). Classic (non-block) content comes back as one core/freeform block with has_blocks=false; change that with wp_update_content. Needs permission to edit the post. Read-only; for a flat list of paths to edit prefer wp_list_blocks.',
				'input_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'post_id'      => $post_id,
						'include_html' => array( 'type' => 'boolean' ),
						'max_depth'    => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 20 ),
					),
					'required'             => array( 'post_id' ),
					'additionalProperties' => false,
				),
				'output'       => 'object',
			),
			array(
				'name'         => 'wp_list_comments',
				'title'        => 'List comments',
				'description'  => 'Comments for moderation, newest first. Optional: status (hold = the moderation queue, the default; approve, spam, trash or all), type (comment, the default; pingback, trackback or all of those three), post_id, search (matches comment text and author name only), per_page or limit (1-100, default 20), page or offset (at most 12200: one call reads at most 12200 comments, and when that cap cuts the listing short it sets scan_limit_reached and has_more false; narrow with status, post_id or search). Only comments the caller may read are listed, as in the REST comments endpoint. Each item: id, post_id, post_title, parent, status, type, date_gmt, author_name, author_url, user_id, content and link; never email addresses or IPs. The second text block gives pagination. Needs the moderate_comments capability. Read-only.',
				'input_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'status'   => array(
							'type' => 'string',
							'enum' => self::COMMENT_STATUSES,
						),
						'type'     => array(
							'type' => 'string',
							'enum' => array_merge( self::COMMENT_TYPES, array( 'all' ) ),
						),
						'post_id'  => $post_id,
						'search'   => array( 'type' => 'string' ),
						'per_page' => $per_page,
						'page'     => $page + array( 'maximum' => self::COMMENT_MAX_OFFSET ),
						'limit'    => $limit,
						'offset'   => array( 'maximum' => self::COMMENT_MAX_OFFSET ) + $offset,
					),
					'additionalProperties' => false,
				),
				'output'       => 'paged',
			),
			array(
				'name'         => 'wp_list_users',
				'title'        => 'List users and authors',
				'description'  => 'Users for author attribution: id, name (display name), slug, url (author archive) and post_count (published items of every REST post type, as has_published_posts counts them); roles too with the list_users capability. Without list_users only authors with published posts are listed (as public author archives show them) and role is refused. With list_users, a user without published posts other than you gets an empty slug and url, and an empty name when it is the login name (login names are never returned). Optional: search (name; slug too without list_users), role, has_published_posts (default false with list_users), per_page or limit (1-100, default 20), page or offset. Never returns email addresses. The second text block gives pagination. Read-only.',
				'input_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'search'              => array( 'type' => 'string' ),
						'role'                => array( 'type' => 'string' ),
						'has_published_posts' => array( 'type' => 'boolean' ),
						'per_page'            => $per_page,
						// R53API-01: (page - 1) * per_page must stay an integer.
						'page'                => array( 'maximum' => AI_Site_Connector_Paging::max_page( 100 ) ) + $page,
						'limit'               => $limit,
						'offset'              => $offset,
					),
					'additionalProperties' => false,
				),
				'output'       => 'paged',
			),
			array(
				'name'         => 'wp_list_block_parts',
				'title'        => 'List patterns and template parts',
				'description'  => 'Where shared content lives: synced patterns / reusable blocks (wp_block: id, title, sync_status; referenced in content as <!-- wp:block {"ref":id} /-->), block-theme template parts (header, footer, ...: id like theme//slug, area, source theme|custom, wp_id once customised) and templates (wp_template), and registered block patterns (pattern: name, categories). Optional: type (one of wp_block, wp_template_part, wp_template, pattern; default all), search (title/slug), include_content (adds the block markup), page (per type, default 1, at most 122). At most 100 per type per page: totals gives each type\'s total, returned and truncated (more on the next page), truncated is true when any type has more, and next_page is the page to ask for then. One call reads at most 12200 synced patterns: when that cap cuts the wp_block listing short, its totals entry and the result set scan_limit_reached and it is not truncated; narrow with search. Templates and template parts need edit_theme_options; wp_block needs edit_posts. Read the blocks of a wp_block or customised part with wp_get_blocks (post_id = id or wp_id). Read-only.',
				'input_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'type'            => array(
							'type' => 'string',
							'enum' => self::PART_TYPES,
						),
						'search'          => array( 'type' => 'string' ),
						'include_content' => array( 'type' => 'boolean' ),
						'page'            => $page + array( 'maximum' => self::PART_MAX_PAGE ),
					),
					'additionalProperties' => false,
				),
				'output'       => 'object',
			),
		);
		foreach ( $tools as &$tool ) {
			$tool['read_only']   = true;
			$tool['destructive'] = false;
			$tool['permission']  = AI_Site_Connector_Permissions::TOOL_READ_CONTENT;
			$tool['catalog']     = null;
			$tool['path_args']   = array();
		}
		unset( $tool );
		return $tools;
	}

	/**
	 * Route scopes these tools check that the post type routes of
	 * AI_Site_Connector_MCP_Server::dispatched_scopes() do not already
	 * cover. wp_list_users is the exact collection route, so the preset
	 * still does not reach /wp/v2/users/me or a single user.
	 *
	 * @return array<int, array{method:string, route:string}>
	 */
	public static function scopes() {
		$out = array();
		foreach ( array( '/wp/v2/menus', '/wp/v2/comments', '/wp/v2/users', '/wp/v2/block-patterns/patterns' ) as $route ) {
			$out[] = array(
				'method' => 'GET',
				'route'  => $route,
			);
		}
		return $out;
	}

	/**
	 * Whether a tool name is one of these tools.
	 *
	 * @param string $name Tool name.
	 * @return bool
	 */
	public static function handles( $name ) {
		return in_array( $name, array_column( self::definitions(), 'name' ), true );
	}

	/**
	 * Run a tool. Arguments were validated against its inputSchema.
	 *
	 * @param string $name Tool name.
	 * @param array  $args Arguments.
	 * @return mixed
	 * @throws AI_Site_Connector_MCP_Tool_Error When refused or invalid.
	 */
	public static function call( $name, array $args ) {
		$gate = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_READ_CONTENT );
		if ( is_wp_error( $gate ) ) {
			$data = $gate->get_error_data();
			// JSON-encoded into the MCP result, never echoed as HTML.
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw self::error( 403, $gate->get_error_code(), $gate->get_error_message(), array( 'reason' => is_array( $data ) && isset( $data['reason'] ) ? (string) $data['reason'] : '' ) );
		}
		switch ( $name ) {
			case 'wp_list_menus':
				return self::list_menus( $args );
			case 'wp_list_revisions':
				return self::list_revisions( $args );
			case 'wp_get_blocks':
				return self::get_blocks( $args );
			case 'wp_list_comments':
				return self::list_comments( $args );
			case 'wp_list_users':
				return self::list_users( $args );
			case 'wp_list_block_parts':
				return self::list_block_parts( $args );
		}
		throw self::error( 400, 'asc_unknown_tool', 'Unknown tool: ' . sanitize_key( $name ) );
	}

	// --- API-25: menus ---------------------------------------------------

	/**
	 * @param array $args Arguments.
	 * @return array
	 */
	private static function list_menus( array $args ) {
		self::require_scope( '/wp/v2/menus' );
		self::require_cap( 'edit_theme_options', 'Listing navigation menus needs the edit_theme_options capability.' );
		$assigned = (array) get_nav_menu_locations();
		$by_menu  = array();
		foreach ( $assigned as $location => $menu_id ) {
			$by_menu[ (int) $menu_id ][] = (string) $location;
		}
		if ( ! empty( $args['menu_id'] ) ) {
			$menu = wp_get_nav_menu_object( (int) $args['menu_id'] );
			if ( ! $menu ) {
				throw self::error( 404, 'asc_menu_not_found', 'No navigation menu with that id.' );
			}
			$items = wp_get_nav_menu_items( $menu->term_id, array( 'update_post_term_cache' => false ) );
			return array(
				'menu'  => self::menu_row( $menu, $by_menu ),
				'items' => self::menu_tree( is_array( $items ) ? $items : array() ),
			);
		}
		$menus = array();
		foreach ( wp_get_nav_menus() as $menu ) {
			$menus[] = self::menu_row( $menu, $by_menu );
		}
		$locations = array();
		foreach ( (array) get_registered_nav_menus() as $location => $description ) {
			$locations[] = array(
				'location'    => (string) $location,
				'description' => (string) $description,
				'menu_id'     => isset( $assigned[ $location ] ) && $assigned[ $location ] ? (int) $assigned[ $location ] : null,
			);
		}
		$navigation = array();
		$nav_total  = 0;
		$nav_more   = false;
		if ( post_type_exists( 'wp_navigation' ) ) {
			// R5API-18: one extra row tells a capped list from a complete one.
			$posts     = (array) get_posts(
				array(
					'post_type'        => 'wp_navigation',
					'post_status'      => array( 'publish', 'draft' ),
					'numberposts'      => self::MAX_NAVIGATION + 1,
					'orderby'          => 'ID',
					'order'            => 'ASC',
					'suppress_filters' => false,
				)
			);
			$nav_more  = count( $posts ) > self::MAX_NAVIGATION;
			$posts     = array_slice( $posts, 0, self::MAX_NAVIGATION );
			$nav_total = count( $posts );
			if ( $nav_more ) {
				// Only a capped list needs the unfiltered count; at least one more.
				$counts    = wp_count_posts( 'wp_navigation' );
				$counted   = (int) ( isset( $counts->publish ) ? $counts->publish : 0 ) + (int) ( isset( $counts->draft ) ? $counts->draft : 0 );
				$nav_total = max( $counted, self::MAX_NAVIGATION + 1 );
			}
			foreach ( $posts as $post ) {
				$navigation[] = array(
					'id'     => (int) $post->ID,
					'title'  => (string) $post->post_title,
					'status' => (string) $post->post_status,
				);
			}
		}
		return array(
			'menus'                => $menus,
			'locations'            => $locations,
			'navigation'           => $navigation,
			'navigation_total'     => $nav_total,
			'navigation_truncated' => $nav_more,
		);
	}

	/**
	 * @param object $menu    Menu term.
	 * @param array  $by_menu Menu id => location slugs.
	 * @return array
	 */
	private static function menu_row( $menu, array $by_menu ) {
		$id = (int) $menu->term_id;
		return array(
			'id'        => $id,
			'name'      => (string) $menu->name,
			'slug'      => (string) $menu->slug,
			'count'     => isset( $menu->count ) ? (int) $menu->count : 0,
			'locations' => isset( $by_menu[ $id ] ) ? $by_menu[ $id ] : array(),
		);
	}

	/**
	 * Nest flat menu items under their menu_item_parent. Items whose parent
	 * is missing stay at the top level, so none are lost.
	 *
	 * @param array $items wp_get_nav_menu_items() result.
	 * @return array[]
	 */
	public static function menu_tree( array $items ) {
		$nodes = array();
		$order = array();
		foreach ( $items as $item ) {
			if ( ! is_object( $item ) || empty( $item->ID ) ) {
				continue;
			}
			$id           = (int) $item->ID;
			$nodes[ $id ] = array(
				'id'        => $id,
				'title'     => isset( $item->title ) ? (string) $item->title : '',
				'url'       => isset( $item->url ) ? (string) $item->url : '',
				'type'      => isset( $item->type ) ? (string) $item->type : '',
				'object'    => isset( $item->object ) ? (string) $item->object : '',
				'object_id' => isset( $item->object_id ) ? (int) $item->object_id : 0,
				'target'    => isset( $item->target ) ? (string) $item->target : '',
				'classes'   => isset( $item->classes ) ? array_values( array_filter( array_map( 'strval', (array) $item->classes ) ) ) : array(),
				'parent'    => isset( $item->menu_item_parent ) ? (int) $item->menu_item_parent : 0,
				'children'  => array(),
			);
			$order[]      = $id;
		}
		$kids  = array();
		$roots = array();
		foreach ( $order as $id ) {
			$parent = $nodes[ $id ]['parent'];
			if ( $parent && $parent !== $id && isset( $nodes[ $parent ] ) ) {
				$kids[ $parent ][] = $id;
			} else {
				$roots[] = $id;
			}
		}
		$seen = array();
		$tree = self::menu_branch( $roots, $nodes, $kids, $seen );
		// Items caught in a parent cycle never hang off a root: keep them on top.
		$rest = array_values( array_diff( $order, array_keys( $seen ) ) );
		return array_merge( $tree, self::menu_branch( $rest, $nodes, $kids, $seen ) );
	}

	/**
	 * @param int[]   $ids   Item ids at this level.
	 * @param array[] $nodes Id => node.
	 * @param array   $kids  Parent id => child ids.
	 * @param array   $seen  Ids already placed (by reference).
	 * @return array[]
	 */
	private static function menu_branch( array $ids, array $nodes, array $kids, array &$seen ) {
		$out = array();
		foreach ( $ids as $id ) {
			if ( isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			$node        = $nodes[ $id ];
			unset( $node['parent'] );
			$node['children'] = isset( $kids[ $id ] ) ? self::menu_branch( $kids[ $id ], $nodes, $kids, $seen ) : array();
			$out[]            = $node;
		}
		return $out;
	}

	// --- API-25: revisions -----------------------------------------------

	/**
	 * @param array $args Arguments.
	 * @return array
	 */
	private static function list_revisions( array $args ) {
		$post     = self::editable_post( (int) $args['post_id'], '/revisions' );
		// R5API-17: limit is accepted as an alias of per_page. Revisions
		// page by keyset cursor only (stable while autosaves change).
		$per_page = AI_Site_Connector_Paging::normalize( $args, 10, 50, 'per_page' )['limit'];
		$with     = ! empty( $args['include_content'] ) && in_array( $args['include_content'], array( true, 'true', '1', 1 ), true );
		$enabled  = (bool) wp_revisions_enabled( $post );
		$cursor   = null;
		if ( isset( $args['cursor'] ) && '' !== (string) $args['cursor'] ) {
			$cursor = self::parse_revision_cursor( (string) $args['cursor'] );
			if ( null === $cursor ) {
				throw self::error( 400, 'rest_invalid_param', 'cursor is not a next_cursor value from wp_list_revisions.' );
			}
		}
		$total     = 0;
		$revisions = array();
		// Matches wp_get_post_revisions(): nothing when revisions are off.
		if ( $enabled ) {
			$total = self::revision_count( (int) $post->ID );
			// One extra revision, so the oldest one on this page can be
			// compared too and has_more is known without another query.
			$ids = self::revision_page_ids( (int) $post->ID, $per_page + 1, $cursor ? $cursor[0] : '', $cursor ? $cursor[1] : 0 );
			if ( $ids && function_exists( '_prime_post_caches' ) ) {
				_prime_post_caches( $ids, false, false );
			}
			foreach ( $ids as $id ) {
				$rev = get_post( $id );
				if ( $rev instanceof WP_Post ) {
					$revisions[] = $rev;
				}
			}
		}
		$has_more = count( $revisions ) > $per_page;
		$rows     = self::revision_rows( $revisions, $per_page, $with );
		// The cursor carries the boundary's (post_date, ID) as read now, so
		// an autosave updated in place later cannot move it.
		$last = $has_more ? $revisions[ $per_page - 1 ] : null;
		return array(
			'post_id'        => (int) $post->ID,
			'post_type'      => (string) $post->post_type,
			'modified_gmt'   => (string) $post->post_modified_gmt,
			'enabled'        => $enabled,
			'total'          => $total,
			'per_page'       => $per_page,
			'has_more'       => $has_more,
			'next_cursor'    => $last ? self::revision_cursor( $last ) : null,
			'revisions'      => $rows,
			// Keyset paging: next_offset stays null, follow next_cursor.
			'pagination'     => AI_Site_Connector_Paging::block( $per_page, 0, $total, $has_more, null ),
		);
	}

	/**
	 * Keyset cursor for the revision after which the next page starts:
	 * "<post_date>|<ID>".
	 *
	 * @param WP_Post|object $rev Revision.
	 * @return string
	 */
	public static function revision_cursor( $rev ) {
		return (string) $rev->post_date . '|' . (int) $rev->ID;
	}

	/**
	 * Parse revision_cursor() output.
	 *
	 * @param string $cursor Cursor.
	 * @return array{0: string, 1: int}|null [post_date, ID], or null when malformed.
	 */
	public static function parse_revision_cursor( $cursor ) {
		if ( 1 !== preg_match( '/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\|([1-9]\d{0,19})$/', $cursor, $m ) ) {
			return null;
		}
		return array( $m[1], (int) $m[2] );
	}

	/**
	 * Number of revisions of a post: one COUNT query instead of loading
	 * every revision id (R5API-07).
	 *
	 * @param int $post_id Parent post id.
	 * @return int
	 */
	public static function revision_count( $post_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One indexed COUNT per call; a cache would go stale on every save.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'revision' AND post_status = 'inherit'", (int) $post_id ) );
	}

	/**
	 * Ids of one page of revisions, newest first in wp_get_post_revisions()
	 * order (post_date DESC, ID DESC). With a cursor, only revisions after
	 * it in that order: a keyset, so pages stay stable while new revisions
	 * are added (R5API-07).
	 *
	 * @param int    $post_id     Parent post id.
	 * @param int    $limit       Rows to fetch.
	 * @param string $before_date Cursor revision's post_date ('' for the first page).
	 * @param int    $before_id   Cursor revision's ID (0 for the first page).
	 * @return int[]
	 */
	public static function revision_page_ids( $post_id, $limit, $before_date = '', $before_id = 0 ) {
		global $wpdb;
		$limit = max( 1, (int) $limit );
		if ( $before_id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Keyset page of ids; posts are then read through the object cache.
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'revision' AND post_status = 'inherit' AND ( post_date < %s OR ( post_date = %s AND ID < %d ) ) ORDER BY post_date DESC, ID DESC LIMIT %d", (int) $post_id, (string) $before_date, (string) $before_date, (int) $before_id, $limit ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- First page of ids; posts are then read through the object cache.
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'revision' AND post_status = 'inherit' ORDER BY post_date DESC, ID DESC LIMIT %d", (int) $post_id, $limit ) );
		}
		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Revision rows, newest first, each with the fields that differ from the
	 * next older revision (null when that one is not in $revisions).
	 *
	 * @param array $revisions    Revision posts, newest first (up to $limit + 1).
	 * @param int   $limit        Rows to return.
	 * @param bool  $with_content Include raw title/excerpt/content.
	 * @return array[]
	 */
	public static function revision_rows( array $revisions, $limit, $with_content ) {
		$rows   = array();
		$fields = array(
			'title'   => 'post_title',
			'content' => 'post_content',
			'excerpt' => 'post_excerpt',
		);
		$is_ai  = AI_Site_Connector_Permissions::is_ai_request();
		foreach ( array_slice( $revisions, 0, $limit ) as $i => $rev ) {
			$older   = isset( $revisions[ $i + 1 ] ) ? $revisions[ $i + 1 ] : null;
			$changed = null;
			if ( $older ) {
				$changed = array();
				foreach ( $fields as $label => $field ) {
					if ( (string) $rev->$field !== (string) $older->$field ) {
						$changed[] = $label;
					}
				}
			}
			$author = (int) $rev->post_author;
			$user   = $author ? get_userdata( $author ) : false;
			$row    = array(
				'id'          => (int) $rev->ID,
				'date_gmt'    => (string) $rev->post_date_gmt,
				'author'      => $author,
				// R33SEC-01: an AI client sees no name of another user who is
				// not a public author (only one that is not the login name,
				// with list_users), as wp_list_users and core's users route.
				// R34QA-01: AI clients only; WP-CLI and other callers see it.
				'author_name' => $user && ! ( $is_ai && AI_Site_Connector_Permissions::hides_user_name_from_ai( $user ) ) ? (string) $user->display_name : '',
				'autosave'    => false !== strpos( (string) $rev->post_name, 'autosave' ),
				'changed'     => $changed,
			);
			if ( $with_content ) {
				$row['title']   = (string) $rev->post_title;
				$row['excerpt'] = (string) $rev->post_excerpt;
				$row['content'] = self::cap_text( (string) $rev->post_content );
			}
			$rows[] = $row;
		}
		return $rows;
	}

	// --- API-25: block tree ----------------------------------------------

	/**
	 * @param array $args Arguments.
	 * @return array
	 */
	private static function get_blocks( array $args ) {
		$post   = self::editable_post( (int) $args['post_id'], '' );
		$depth  = isset( $args['max_depth'] ) ? max( 1, min( 20, (int) $args['max_depth'] ) ) : 10;
		$html   = ! empty( $args['include_html'] ) && in_array( $args['include_html'], array( true, 'true', '1', 1 ), true );
		$parsed = function_exists( 'parse_blocks' ) ? parse_blocks( (string) $post->post_content ) : array();
		$out    = self::block_tree( $parsed, $depth, $html );
		return array_merge(
			array(
				'post_id'      => (int) $post->ID,
				'post_type'    => (string) $post->post_type,
				'modified_gmt' => (string) $post->post_modified_gmt,
				'has_blocks'   => false !== strpos( (string) $post->post_content, '<!-- wp:' ),
			),
			$out
		);
	}

	/**
	 * Shape a parse_blocks() result: whitespace between blocks dropped,
	 * classic content named core/freeform, depth and node count capped.
	 *
	 * @param array $parsed       parse_blocks() output.
	 * @param int   $max_depth    Deepest level returned (1 = top level only).
	 * @param bool  $include_html Add each block's own innerHTML.
	 * @return array{blocks: array, block_counts: object, total: int, truncated: bool}
	 */
	public static function block_tree( array $parsed, $max_depth, $include_html ) {
		$state  = array(
			'counts'    => array(),
			'total'     => 0,
			'truncated' => false,
		);
		$blocks = self::block_nodes( $parsed, '', 1, (int) $max_depth, (bool) $include_html, $state );
		ksort( $state['counts'] );
		return array(
			'blocks'       => $blocks,
			'block_counts' => (object) $state['counts'],
			'total'        => (int) $state['total'],
			'truncated'    => (bool) $state['truncated'],
		);
	}

	/**
	 * @param array  $parsed  Blocks at one level.
	 * @param string $prefix  Path of the parent ('' at the top).
	 * @param int    $depth   Level of these blocks.
	 * @param int    $max     Deepest level returned.
	 * @param bool   $html    Include innerHTML.
	 * @param array  $state   Counters (by reference).
	 * @return array[]
	 */
	private static function block_nodes( array $parsed, $prefix, $depth, $max, $html, array &$state ) {
		$nodes = array();
		$index = 0;
		foreach ( $parsed as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			// Skip exactly what wp_list_blocks / wp_edit_block skip, so a
			// path read here addresses the same block there (R4-05).
			if ( AI_Site_Connector_Block_Edit::is_blank( $block ) ) {
				continue;
			}
			$name  = isset( $block['blockName'] ) && is_string( $block['blockName'] ) && '' !== $block['blockName'] ? $block['blockName'] : 'core/freeform';
			$inner = isset( $block['innerHTML'] ) ? (string) $block['innerHTML'] : '';
			$path = '' === $prefix ? (string) $index : $prefix . '.' . $index;
			++$index;
			if ( $state['total'] >= self::MAX_BLOCK_NODES ) {
				$state['truncated'] = true;
				break;
			}
			++$state['total'];
			$state['counts'][ $name ] = isset( $state['counts'][ $name ] ) ? $state['counts'][ $name ] + 1 : 1;
			$attrs                    = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
			$children                 = isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ? $block['innerBlocks'] : array();
			// The fields of a wp_list_blocks row, then the tree extras.
			$node = array(
				'path'         => $path,
				'name'         => $name,
				'depth'        => $depth - 1,
				'inner_blocks' => count( $children ),
				'text'         => AI_Site_Connector_Block_Edit::preview( $inner ),
				'attrs'        => (object) $attrs,
			);
			if ( 'core/block' === $name && isset( $attrs['ref'] ) ) {
				$node['ref'] = (int) $attrs['ref'];
			}
			if ( $html ) {
				$node['html'] = self::cap_text( trim( $inner ) );
			}
			if ( $children ) {
				if ( $depth < $max ) {
					$node['inner'] = self::block_nodes( $children, $path, $depth + 1, $max, $html, $state );
				} else {
					$node['inner_count'] = count( $children );
					$state['truncated']  = true;
				}
			}
			$nodes[] = $node;
		}
		return $nodes;
	}

	// --- API-27: comments ------------------------------------------------

	/**
	 * @param array $args Arguments.
	 * @return AI_Site_Connector_MCP_Paged_Result
	 */
	private static function list_comments( array $args ) {
		self::require_scope( '/wp/v2/comments' );
		self::require_cap( 'moderate_comments', 'Listing comments needs the moderate_comments capability.' );
		$paging   = AI_Site_Connector_Paging::normalize( $args, 20, 100, 'per_page' );
		$per_page = $paging['limit'];
		$status   = isset( $args['status'] ) && in_array( $args['status'], self::COMMENT_STATUSES, true ) ? (string) $args['status'] : 'hold';
		$type     = isset( $args['type'] ) && in_array( $args['type'], array_merge( self::COMMENT_TYPES, array( 'all' ) ), true ) ? (string) $args['type'] : 'comment';
		$query    = array(
			'status'   => $status,
			// R5SEC-16: public comment types only; core matches 'comment'
			// against both '' and 'comment'.
			'type__in' => 'all' === $type ? self::COMMENT_TYPES : array( $type ),
			'orderby'  => 'comment_date_gmt',
			'order'    => 'DESC',
		);
		if ( ! empty( $args['post_id'] ) ) {
			$query['post_id'] = (int) $args['post_id'];
		}
		$search = isset( $args['search'] ) ? trim( (string) $args['search'] ) : '';
		if ( '' !== $search ) {
			// R5SEC-15: core's search also matches author email, URL and IP,
			// so hit counts would confirm an email or IP the tool never
			// shows. Keep 'search' (it varies the query cache key) and AND a
			// content/author-only clause onto it in comments_clauses.
			$query['search']                   = $search;
			$query[ self::COMMENT_SEARCH_VAR ] = $search;
			// Keeps these results out of the cache entry an unfiltered
			// query with the same arguments would share (the cache key
			// covers only core's query vars).
			$query['comment__not_in'] = array( 0 );
		}
		add_filter( 'comments_clauses', array( __CLASS__, 'restrict_comment_search' ), 10, 2 );
		try {
			$result = self::scan_comments( $query, $per_page, $paging['offset'], $paging['page'] );
		} finally {
			remove_filter( 'comments_clauses', array( __CLASS__, 'restrict_comment_search' ), 10 );
		}
		return $result;
	}

	/**
	 * Page through the matching comments, dropping those the caller may not
	 * read (R5SEC-16), so the page and the total count readable comments.
	 *
	 * @param array    $query    get_comments() arguments.
	 * @param int      $per_page Page size.
	 * @param int      $skip     Readable comments to skip.
	 * @param int|null $page     Page number, or null when paged by offset.
	 * @return AI_Site_Connector_MCP_Paged_Result
	 */
	private static function scan_comments( array $query, $per_page, $skip, $page ) {
		$offset = null === $page ? $skip : null;
		$page   = null === $page ? 1 : $page;
		if ( $skip >= self::COMMENT_SCAN_MAX ) {
			// R29API-01: no comment at or past the hard cap can be listed, so
			// read nothing, and answer the same whether or not anything
			// (readable or not) matches.
			return self::scan_capped( self::paged( array(), 0, $per_page, $page, $offset ), $offset );
		}
		$matched  = (int) get_comments( array_merge( $query, array( 'count' => true ) ) );
		$budget   = min( self::COMMENT_SCAN_LIMIT + $skip + $per_page, self::COMMENT_SCAN_MAX );
		$readable = 0;
		$scanned  = 0;
		$items    = array();
		$posts    = array();
		while ( $scanned < $matched && $scanned < $budget ) {
			if ( $scanned >= self::COMMENT_SCAN_LIMIT && $readable >= $skip + $per_page ) {
				break;
			}
			$chunk = (array) get_comments(
				array_merge(
					$query,
					array(
						'number'                    => self::COMMENT_SCAN_CHUNK,
						'offset'                    => $scanned,
						// R5API-06: one query primes every parent post, so
						// the readability check, get_the_title() and
						// get_permalink() per row hit the cache.
						'update_comment_post_cache' => true,
					)
				)
			);
			foreach ( $chunk as $comment ) {
				++$scanned;
				if ( ! self::comment_readable( $comment, $posts ) ) {
					continue;
				}
				if ( $readable >= $skip && count( $items ) < $per_page ) {
					$items[] = self::comment_row( $comment );
				}
				++$readable;
			}
			if ( count( $chunk ) < self::COMMENT_SCAN_CHUNK ) {
				$matched = $scanned;
				break;
			}
		}
		if ( $scanned >= $matched ) {
			$result                            = self::paged( $items, $readable, $per_page, $page, $offset );
			$result->pagination['total_exact'] = true;
			return $result;
		}
		// Stopped before the end: the unchecked rest may hold unreadable
		// comments, so count none of them (their number would itself leak)
		// and report the total as a lower bound with more to come.
		$result = self::paged( $items, $readable, $per_page, $page, $offset );
		if ( ( $scanned >= self::COMMENT_SCAN_MAX && $readable < $skip + $per_page ) || $skip + $per_page >= self::COMMENT_SCAN_MAX ) {
			// R29API-01: the hard cap cut the scan short of this page, or
			// the next page starts past it; a deeper page would hit the same
			// cap, so offer none.
			return self::scan_capped( $result, $offset );
		}
		$result->pagination['has_more']    = true;
		// Always a full page on, as next_page: the next call's scan budget
		// grows with it, so a page with no readable comment cannot loop.
		$result->pagination['next_offset'] = $skip + $per_page;
		$result->pagination['total_exact'] = false;
		if ( null === $offset ) {
			$result->pagination['total_pages'] = max( $page + 1, (int) $result->pagination['total_pages'] );
			$result->pagination['next_page']   = $page + 1;
		}
		return $result;
	}

	/**
	 * Mark a wp_list_comments page as cut short by COMMENT_SCAN_MAX
	 * (R29API-01): inexact total and no next page.
	 *
	 * @param AI_Site_Connector_MCP_Paged_Result $result Page built by paged().
	 * @param int|null                           $offset Offset, or null when paged by page number.
	 * @return AI_Site_Connector_MCP_Paged_Result
	 */
	private static function scan_capped( $result, $offset ) {
		$result->pagination['has_more']           = false;
		$result->pagination['next_offset']        = null;
		$result->pagination['total_exact']        = false;
		$result->pagination['scan_limit_reached'] = true;
		if ( null === $offset ) {
			$result->pagination['next_page'] = null;
		}
		return $result;
	}

	/**
	 * comments_clauses callback for the wp_list_comments query only (it
	 * carries COMMENT_SEARCH_VAR): the search must also match comment_content
	 * or comment_author, never only the author email, URL or IP (R5SEC-15).
	 *
	 * @param mixed $clauses Query clauses (filter input, so unchecked).
	 * @param mixed $query   WP_Comment_Query.
	 * @return mixed The clauses, restricted when the query is tagged.
	 */
	public static function restrict_comment_search( $clauses, $query ) {
		$vars = is_object( $query ) && isset( $query->query_vars ) && is_array( $query->query_vars ) ? $query->query_vars : array();
		if ( ! isset( $vars[ self::COMMENT_SEARCH_VAR ] ) || ! is_array( $clauses ) ) {
			return $clauses;
		}
		global $wpdb;
		$like             = '%' . $wpdb->esc_like( (string) $vars[ self::COMMENT_SEARCH_VAR ] ) . '%';
		$where            = isset( $clauses['where'] ) ? (string) $clauses['where'] : '';
		$clauses['where'] = ( '' === trim( $where ) ? '' : $where . ' AND ' ) . $wpdb->prepare(
			"( {$wpdb->comments}.comment_content LIKE %s OR {$wpdb->comments}.comment_author LIKE %s )",
			$like,
			$like
		);
		return $clauses;
	}

	/**
	 * Mirror of WP_REST_Comments_Controller::check_read_permission() for a
	 * caller already holding moderate_comments (R5SEC-16).
	 *
	 * @param object $comment WP_Comment.
	 * @param array  $posts   Per-post readability memo (by reference).
	 * @return bool
	 */
	private static function comment_readable( $comment, array &$posts ) {
		$post_id = (int) $comment->comment_post_ID;
		if ( $post_id ) {
			if ( ! isset( $posts[ $post_id ] ) ) {
				$posts[ $post_id ] = self::comment_post_readable( $post_id );
			}
			if ( $posts[ $post_id ] && 1 === (int) $comment->comment_approved ) {
				return true;
			}
		}
		$user_id = (int) get_current_user_id();
		if ( 0 === $user_id ) {
			return false;
		}
		if ( ! $post_id && ! current_user_can( 'moderate_comments' ) ) {
			return false;
		}
		if ( ! empty( $comment->user_id ) && $user_id === (int) $comment->user_id ) {
			return true;
		}
		return current_user_can( 'edit_comment', (int) $comment->comment_ID );
	}

	/**
	 * Mirror of WP_REST_Comments_Controller::check_read_post_permission():
	 * may the caller read the post a comment belongs to.
	 *
	 * @param int $post_id Post ID.
	 * @param int $depth   Recursion guard for inherit-status parents.
	 * @return bool
	 */
	private static function comment_post_readable( $post_id, $depth = 0 ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return false;
		}
		$type = get_post_type_object( $post->post_type );
		if ( ! $type ) {
			return false;
		}
		if ( '' !== (string) $post->post_password && ! current_user_can( 'edit_post', (int) $post->ID ) ) {
			return false;
		}
		// Ask the post type's own REST controller, as core does, so a
		// custom controller's read restrictions apply here too.
		if ( class_exists( 'WP_REST_Posts_Controller' ) ) {
			$controller = $type->get_rest_controller();
			if ( ! $controller instanceof WP_REST_Posts_Controller ) {
				$controller = new WP_REST_Posts_Controller( $post->post_type );
			}
			return (bool) $controller->check_read_permission( $post );
		}
		// Without the REST classes: WP_REST_Posts_Controller::check_read_permission().
		if ( empty( $type->show_in_rest ) ) {
			return false;
		}
		if ( 'publish' === $post->post_status || current_user_can( 'read_post', (int) $post->ID ) ) {
			return true;
		}
		$status = get_post_status_object( $post->post_status );
		if ( $status && ! empty( $status->public ) ) {
			return true;
		}
		if ( 'inherit' === $post->post_status ) {
			if ( (int) $post->post_parent > 0 ) {
				return $depth < 1 && self::comment_post_readable( (int) $post->post_parent, $depth + 1 );
			}
			return true;
		}
		return false;
	}

	/**
	 * @param object $comment WP_Comment.
	 * @return array
	 */
	private static function comment_row( $comment ) {
		$post_id = (int) $comment->comment_post_ID;
		return array(
			'id'          => (int) $comment->comment_ID,
			'post_id'     => $post_id,
			'post_title'  => $post_id ? (string) get_the_title( $post_id ) : '',
			'parent'      => (int) $comment->comment_parent,
			'status'      => (string) wp_get_comment_status( $comment ),
			'type'        => '' === (string) $comment->comment_type ? 'comment' : (string) $comment->comment_type,
			'date_gmt'    => (string) $comment->comment_date_gmt,
			'author_name' => (string) $comment->comment_author,
			'author_url'  => (string) $comment->comment_author_url,
			'user_id'     => (int) $comment->user_id,
			'content'     => self::cap_text( (string) $comment->comment_content ),
			// cpage 0: no get_page_of_comment() COUNT query per row when
			// comments are paged (R5API-06); the link is the post permalink
			// plus #comment-ID and still passes the get_comment_link filter.
			'link'        => (string) get_comment_link( $comment, array( 'cpage' => 0 ) ),
		);
	}

	// --- API-27: users ---------------------------------------------------

	/**
	 * @param array $args Arguments.
	 * @return AI_Site_Connector_MCP_Paged_Result
	 */
	private static function list_users( array $args ) {
		self::require_scope( '/wp/v2/users' );
		$full     = current_user_can( 'list_users' );
		$is_ai    = AI_Site_Connector_Permissions::is_ai_request();
		$paging   = AI_Site_Connector_Paging::normalize( $args, 20, 100, 'per_page' );
		$per_page = $paging['limit'];
		$query    = array(
			'number'      => $per_page,
			'offset'      => $paging['offset'],
			// R37API-01: display_name is not unique, so ID breaks ties
			// and offset pages never overlap or skip a user.
			'orderby'     => array(
				'display_name' => 'ASC',
				'ID'           => 'ASC',
			),
			'count_total' => true,
			'fields'      => 'all',
		);
		if ( isset( $args['role'] ) && '' !== (string) $args['role'] ) {
			if ( ! $full ) {
				throw self::error( 403, 'rest_user_cannot_view', 'Filtering users by role needs the list_users capability.' );
			}
			$role = sanitize_key( (string) $args['role'] );
			if ( empty( $role ) ) {
				// R58API-04: WP_User_Query skips an empty() role, "0" too,
				// and would list every user.
				throw self::error( 400, 'asc_invalid_arguments', 'Invalid arguments: role must be a valid role slug.' );
			}
			$query['role'] = $role;
		}
		$published = isset( $args['has_published_posts'] ) && in_array( $args['has_published_posts'], array( true, 'true', '1', 1 ), true );
		$types     = array_values( (array) get_post_types( array( 'show_in_rest' => true ), 'names' ) );
		if ( ! $full || $published ) {
			// Without list_users only public authors, as core's view context.
			$query['has_published_posts'] = $types;
		}
		if ( isset( $args['search'] ) && '' !== trim( (string) $args['search'] ) ) {
			$query['search']         = '*' . trim( (string) $args['search'] ) . '*';
			// R30SEC-01: this tool never returns login names or emails, so
			// even with list_users its search (and so its total) stays off
			// user_login and user_email, the same columns rest_user_query
			// allows on core's users route.
			// R33SEC-02: with list_users, off user_nicename too, for an AI
			// client only (R34QA-01): WP-CLI and other callers see slugs.
			$query['search_columns'] = $is_ai ? AI_Site_Connector_Permissions::ai_user_search_columns() : AI_Site_Connector_Permissions::AI_USER_SEARCH_COLUMNS;
		}
		if ( $is_ai && $full ) {
			// R56SEC-01: the search and the display-name order run on the
			// name this client sees, never on one blanked below (a login).
			$query = AI_Site_Connector_Permissions::mask_login_name_query_args( $query );
		}
		$user_query = new WP_User_Query( $query );
		$users      = (array) $user_query->get_results();
		$ids        = array();
		foreach ( $users as $user ) {
			$ids[] = (int) $user->ID;
		}
		// R5API-20: count the same post types has_published_posts uses, so
		// an author of only pages or custom posts is not listed with 0.
		$counts = $ids && $types ? count_many_users_posts( $ids, $types, true ) : array();
		$items  = array();
		foreach ( $users as $user ) {
			$posts = isset( $counts[ $user->ID ] ) ? (int) $counts[ $user->ID ] : 0;
			// R33SEC-02: a user who is not a public author (listed only with
			// list_users) shows an AI client no slug or author URL (both
			// carry the login name by default), and no name that is the
			// login name. Other callers (WP-CLI) see them (R34QA-01).
			$no_slug = $is_ai && AI_Site_Connector_Permissions::hides_user_slug_from_ai( $user, $posts > 0 );
			$row     = array(
				'id'         => (int) $user->ID,
				'name'       => $is_ai && AI_Site_Connector_Permissions::hides_user_name_from_ai( $user, $posts > 0 ) ? '' : (string) $user->display_name,
				'slug'       => $no_slug ? '' : (string) $user->user_nicename,
				'url'        => $no_slug ? '' : (string) get_author_posts_url( (int) $user->ID, (string) $user->user_nicename ),
				'post_count' => $posts,
			);
			if ( $full ) {
				$row['roles'] = array_values( (array) $user->roles );
			}
			$items[] = $row;
		}
		return self::paged( $items, (int) $user_query->get_total(), $per_page, (int) $paging['page'], null === $paging['page'] ? $paging['offset'] : null );
	}

	// --- FEAT-29: patterns and template parts ----------------------------

	/**
	 * @param array $args Arguments.
	 * @return array
	 */
	private static function list_block_parts( array $args ) {
		$types   = isset( $args['type'] ) && in_array( $args['type'], self::PART_TYPES, true ) ? array( (string) $args['type'] ) : self::PART_TYPES;
		$search  = isset( $args['search'] ) ? trim( (string) $args['search'] ) : '';
		$content = ! empty( $args['include_content'] ) && in_array( $args['include_content'], array( true, 'true', '1', 1 ), true );
		$page    = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
		$items   = array();
		$totals  = array();
		$more    = false;
		$skipped = array();
		$denied  = null;
		$capped  = false;
		foreach ( $types as $type ) {
			$scope = self::scope_error( self::part_route( $type ) );
			if ( null !== $scope ) {
				$denied    = $scope;
				$skipped[] = array(
					'type'   => $type,
					'reason' => 'not allowed by this Application Password\'s route scopes',
				);
				continue;
			}
			$reason = self::part_type_unavailable( $type );
			if ( null !== $reason ) {
				$skipped[] = array(
					'type'   => $type,
					'reason' => $reason,
				);
				continue;
			}
			switch ( $type ) {
				case 'wp_block':
					$found = self::synced_patterns( $search, $content, $page );
					break;
				case 'pattern':
					$found = self::registered_patterns( $search, $content, $page );
					break;
				default:
					$found = self::templates( $type, $search, $content, $page );
			}
			$items    = array_merge( $items, $found['rows'] );
			$more     = $more || $found['truncated'];
			$total    = array(
				'type'        => $type,
				'total'       => $found['total'],
				'total_exact' => $found['exact'],
				'returned'    => count( $found['rows'] ),
				'truncated'   => $found['truncated'],
			);
			if ( ! empty( $found['capped'] ) ) {
				// R30API-01: PART_SCAN_MAX cut this type's scan short.
				$total['scan_limit_reached'] = true;
				$capped                      = true;
			}
			$totals[] = $total;
		}
		if ( null !== $denied && count( $skipped ) === count( $types ) ) {
			throw $denied;
		}
		$result = array(
			'block_theme' => function_exists( 'wp_is_block_theme' ) ? (bool) wp_is_block_theme() : false,
			'items'       => $items,
			'page'        => $page,
			'per_type'    => self::MAX_PARTS_PER_TYPE,
			'totals'      => $totals,
			'truncated'   => $more,
			// R30API-01: never offer a page past the schema maximum.
			'next_page'   => $more && $page < self::PART_MAX_PAGE ? $page + 1 : null,
			'skipped'     => $skipped,
		);
		if ( $capped ) {
			$result['scan_limit_reached'] = true;
		}
		return $result;
	}

	/**
	 * The core REST route a part type mirrors, for the scope check.
	 *
	 * @param string $type Part type.
	 * @return string
	 */
	private static function part_route( $type ) {
		if ( 'pattern' === $type ) {
			return '/wp/v2/block-patterns/patterns';
		}
		$route = self::rest_route_of( $type );
		if ( null !== $route ) {
			return $route;
		}
		$bases = array(
			'wp_block'         => 'blocks',
			'wp_template_part' => 'template-parts',
			'wp_template'      => 'templates',
		);
		return '/wp/v2/' . ( isset( $bases[ $type ] ) ? $bases[ $type ] : $type );
	}

	/**
	 * Why a part type cannot be listed for this caller on this site, or null.
	 *
	 * @param string $type Part type.
	 * @return string|null
	 */
	private static function part_type_unavailable( $type ) {
		switch ( $type ) {
			case 'wp_block':
				return current_user_can( 'edit_posts' ) ? null : 'needs the edit_posts capability';
			case 'pattern':
				if ( ! class_exists( 'WP_Block_Patterns_Registry' ) ) {
					return 'block patterns are not supported by this WordPress version';
				}
				return current_user_can( 'edit_posts' ) ? null : 'needs the edit_posts capability';
			default:
				if ( ! function_exists( 'get_block_templates' ) ) {
					return 'block templates need WordPress 5.9 or later';
				}
				return current_user_can( 'edit_theme_options' ) ? null : 'needs the edit_theme_options capability';
		}
	}

	/**
	 * One page of readable synced patterns. R5API-18: the posts are read in
	 * chunks until the page is full, so unreadable posts never starve a
	 * page, and every readable one is counted. Once the page is full and
	 * more than PART_SCAN_LIMIT posts were read, the count stops and the
	 * total is a lower bound (total_exact false). Unreadable posts are
	 * never counted. R30API-01: one call reads at most PART_SCAN_MAX posts;
	 * when that cap cuts the scan short of the page, or the next page would
	 * start past it, the page is returned as found with truncated false and
	 * capped true, and a page starting past the cap reads nothing.
	 *
	 * @param string $search  Search, or ''.
	 * @param bool   $content Include markup.
	 * @param int    $page    Page, from 1.
	 * @return array{rows: array[], total: int, exact: bool, truncated: bool, capped: bool}
	 */
	private static function synced_patterns( $search, $content, $page = 1 ) {
		$query = array(
			'post_type'        => 'wp_block',
			'post_status'      => array( 'publish', 'draft', 'pending', 'private', 'future' ),
			'numberposts'      => self::PART_SCAN_CHUNK,
			'orderby'          => array(
				'title' => 'ASC',
				'ID'    => 'ASC',
			),
			'perm'             => 'readable',
			'suppress_filters' => false,
		);
		if ( '' !== $search ) {
			$query['s']                     = $search;
			$query[ self::PART_SEARCH_VAR ] = $search;
		}
		$page = max( 1, (int) $page );
		if ( $page > self::PART_MAX_PAGE ) {
			// R30API-01: no post at or past the hard cap can be listed, so
			// read nothing, and answer the same whether or not anything
			// (readable or not) matches.
			return array(
				'rows'      => array(),
				'total'     => 0,
				'exact'     => false,
				'truncated' => false,
				'capped'    => true,
			);
		}
		$skip     = ( $page - 1 ) * self::MAX_PARTS_PER_TYPE;
		$wanted   = $skip + self::MAX_PARTS_PER_TYPE;
		$rows     = array();
		$readable = 0;
		$scanned  = 0;
		$done     = false;
		while ( $scanned < self::PART_SCAN_MAX ) {
			$chunk = self::synced_pattern_chunk( array_merge( $query, array( 'offset' => $scanned ) ) );
			foreach ( $chunk as $post ) {
				++$scanned;
				if ( ! self::synced_pattern_readable( $post ) ) {
					continue;
				}
				if ( $readable >= $skip && count( $rows ) < self::MAX_PARTS_PER_TYPE ) {
					$rows[] = self::synced_pattern_row( $post, $content );
				}
				++$readable;
			}
			if ( count( $chunk ) < self::PART_SCAN_CHUNK ) {
				$done = true;
				break;
			}
			if ( $scanned >= self::PART_SCAN_LIMIT && $readable > $wanted ) {
				break;
			}
		}
		if ( ! $done && ( ( $scanned >= self::PART_SCAN_MAX && $readable <= $wanted ) || $wanted >= self::PART_SCAN_MAX ) ) {
			// R30API-01: the hard cap cut the scan short of knowing whether
			// more follows, or the next page starts past it; a deeper page
			// would hit the same cap, so offer none.
			return array(
				'rows'      => $rows,
				'total'     => $readable,
				'exact'     => false,
				'truncated' => false,
				'capped'    => true,
			);
		}
		return array(
			'rows'      => $rows,
			'total'     => $readable,
			'exact'     => $done,
			'truncated' => $readable > $wanted || ! $done,
			'capped'    => false,
		);
	}

	/**
	 * One chunk of wp_block posts, its search limited to title and slug.
	 *
	 * @param array $query get_posts() arguments.
	 * @return array
	 */
	private static function synced_pattern_chunk( array $query ) {
		if ( ! isset( $query[ self::PART_SEARCH_VAR ] ) ) {
			return (array) get_posts( $query );
		}
		add_filter( 'posts_search', array( __CLASS__, 'synced_pattern_search' ), 10, 2 );
		try {
			return (array) get_posts( $query );
		} finally {
			remove_filter( 'posts_search', array( __CLASS__, 'synced_pattern_search' ), 10 );
		}
	}

	/**
	 * posts_search filter (R60API-04): the marked wp_block query matches
	 * each search term in the title or slug. Core searches title, excerpt
	 * and content, and its search_columns cannot name post_name. Other
	 * queries are untouched.
	 *
	 * @param string $sql   Search SQL.
	 * @param object $query WP_Query.
	 * @return string
	 */
	public static function synced_pattern_search( $sql, $query = null ) {
		if ( ! is_object( $query ) || ! method_exists( $query, 'get' ) ) {
			return $sql;
		}
		$search = $query->get( self::PART_SEARCH_VAR );
		if ( ! is_string( $search ) || '' === $search ) {
			return $sql;
		}
		global $wpdb;
		// Core's own split; it sets no terms for a search it ignores ("0",
		// or more than 1600 bytes), which must not list every pattern.
		$terms = array_diff( array_map( 'strval', (array) $query->get( 'search_terms' ) ), array( '' ) );
		$where = '';
		foreach ( $terms ? $terms : array( $search ) as $term ) {
			$like   = '%' . $wpdb->esc_like( $term ) . '%';
			$where .= $wpdb->prepare( " AND ( {$wpdb->posts}.post_title LIKE %s OR {$wpdb->posts}.post_name LIKE %s )", $like, $like ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		}
		return $where;
	}

	/**
	 * @param \WP_Post|object $post    wp_block post.
	 * @param bool            $content Include markup.
	 * @return array
	 */
	private static function synced_pattern_row( $post, $content ) {
		$sync = (string) get_post_meta( $post->ID, 'wp_pattern_sync_status', true );
		$row  = array(
			'type'         => 'wp_block',
			'id'           => (int) $post->ID,
			'title'        => (string) $post->post_title,
			'slug'         => (string) $post->post_name,
			'status'       => (string) $post->post_status,
			'sync_status'  => 'unsynced' === $sync ? 'unsynced' : 'synced',
			'modified_gmt' => (string) $post->post_modified_gmt,
		);
		if ( $content ) {
			$row['content'] = self::cap_text( (string) $post->post_content );
		}
		return $row;
	}

	/**
	 * Mirror core's REST check_read_permission(): published patterns are
	 * readable by any lister; drafts, pending, future and private ones only
	 * by a user who may edit (or, for private, read) that specific post.
	 *
	 * @param \WP_Post|object $post Post.
	 * @return bool
	 */
	private static function synced_pattern_readable( $post ) {
		$id     = (int) $post->ID;
		$status = (string) $post->post_status;
		if ( 'publish' === $status ) {
			return true;
		}
		if ( current_user_can( 'edit_post', $id ) ) {
			return true;
		}
		return 'private' === $status && current_user_can( 'read_post', $id );
	}

	/**
	 * One page of templates or template parts; R5API-18: every match is
	 * counted so a capped page reports its total and truncated.
	 *
	 * @param string $type    wp_template or wp_template_part.
	 * @param string $search  Search, or ''.
	 * @param bool   $content Include markup.
	 * @param int    $page    Page, from 1.
	 * @return array{rows: array[], total: int, exact: bool, truncated: bool}
	 */
	private static function templates( $type, $search, $content, $page = 1 ) {
		$skip  = ( max( 1, (int) $page ) - 1 ) * self::MAX_PARTS_PER_TYPE;
		$rows  = array();
		$total = 0;
		foreach ( get_block_templates( array(), $type ) as $template ) {
			$title = (string) $template->title;
			$slug  = (string) $template->slug;
			if ( '' !== $search && ! self::matches( $search, array( $title, $slug ) ) ) {
				continue;
			}
			++$total;
			if ( $total <= $skip || count( $rows ) >= self::MAX_PARTS_PER_TYPE ) {
				continue;
			}
			$row = array(
				'type'           => $type,
				'id'             => (string) $template->id,
				'slug'           => $slug,
				'title'          => $title,
				'source'         => (string) $template->source,
				'theme'          => (string) $template->theme,
				'wp_id'          => ! empty( $template->wp_id ) ? (int) $template->wp_id : null,
				'has_theme_file' => ! empty( $template->has_theme_file ),
			);
			if ( 'wp_template_part' === $type ) {
				$row['area'] = isset( $template->area ) ? (string) $template->area : '';
			}
			if ( $content ) {
				$row['content'] = self::cap_text( (string) $template->content );
			}
			$rows[] = $row;
		}
		return self::part_page( $rows, $total, $skip );
	}

	/**
	 * Result of a fully counted part type.
	 *
	 * @param array[] $rows  This page's rows.
	 * @param int     $total Every match.
	 * @param int     $skip  Matches before this page.
	 * @return array{rows: array[], total: int, exact: bool, truncated: bool}
	 */
	private static function part_page( array $rows, $total, $skip ) {
		return array(
			'rows'      => $rows,
			'total'     => (int) $total,
			'exact'     => true,
			'truncated' => $total > $skip + count( $rows ),
		);
	}

	/**
	 * One page of registered block patterns; R5API-18: every match is
	 * counted so a capped page reports its total and truncated.
	 *
	 * @param string $search  Search, or ''.
	 * @param bool   $content Include markup.
	 * @param int    $page    Page, from 1.
	 * @return array{rows: array[], total: int, exact: bool, truncated: bool}
	 */
	private static function registered_patterns( $search, $content, $page = 1 ) {
		$skip  = ( max( 1, (int) $page ) - 1 ) * self::MAX_PARTS_PER_TYPE;
		$rows  = array();
		$total = 0;
		foreach ( (array) WP_Block_Patterns_Registry::get_instance()->get_all_registered() as $pattern ) {
			if ( empty( $pattern['name'] ) ) {
				continue;
			}
			$title = isset( $pattern['title'] ) ? (string) $pattern['title'] : '';
			$name  = (string) $pattern['name'];
			if ( '' !== $search && ! self::matches( $search, array( $title, $name ) ) ) {
				continue;
			}
			++$total;
			if ( $total <= $skip || count( $rows ) >= self::MAX_PARTS_PER_TYPE ) {
				continue;
			}
			$row = array(
				'type'       => 'pattern',
				'name'       => $name,
				'title'      => $title,
				'categories' => isset( $pattern['categories'] ) ? array_values( array_map( 'strval', (array) $pattern['categories'] ) ) : array(),
			);
			if ( $content ) {
				$row['content'] = self::cap_text( isset( $pattern['content'] ) ? (string) $pattern['content'] : '' );
			}
			$rows[] = $row;
		}
		return self::part_page( $rows, $total, $skip );
	}

	/**
	 * Case-insensitive substring match against any haystack.
	 *
	 * @param string   $needle    Needle.
	 * @param string[] $haystacks Values.
	 * @return bool
	 */
	private static function matches( $needle, array $haystacks ) {
		foreach ( $haystacks as $value ) {
			if ( self::contains_text( $value, $needle ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Case-insensitive substring match. R60API-02: folds non-ASCII letters
	 * too when mbstring is available.
	 *
	 * @param string $text   Text searched.
	 * @param string $needle Non-empty needle.
	 * @return bool
	 */
	public static function contains_text( $text, $needle ) {
		return false !== ( function_exists( 'mb_stripos' ) ? mb_stripos( $text, $needle, 0, 'UTF-8' ) : stripos( $text, $needle ) );
	}

	// --- shared ----------------------------------------------------------

	/**
	 * A post the caller may edit (raw content and revisions are edit data),
	 * of a REST-enabled post type like wp_get_post, after the scope check
	 * of its item route plus $suffix.
	 *
	 * @param int    $id     Post id.
	 * @param string $suffix Route below the item, e.g. /revisions.
	 * @return WP_Post
	 * @throws AI_Site_Connector_MCP_Tool_Error 404 when missing, 400 for a
	 *         type without REST, 403 when out of scope or not editable.
	 */
	private static function editable_post( $id, $suffix ) {
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post instanceof WP_Post || 'revision' === $post->post_type ) {
			throw self::error( 404, 'rest_post_invalid_id', 'Invalid post ID.' );
		}
		$route = self::rest_route_of( (string) $post->post_type );
		if ( null === $route ) {
			// JSON-encoded into the MCP result, never echoed as HTML.
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw self::error( 400, 'asc_unsupported_post_type', sprintf( 'Post %d is a %s, which has no REST route of its own (not registered with show_in_rest, or nested under another object).', (int) $post->ID, (string) $post->post_type ) );
		}
		self::require_scope( $route . '/' . (int) $post->ID . $suffix );
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			throw self::error( 403, 'rest_forbidden', 'Sorry, you are not allowed to edit this post.' );
		}
		return $post;
	}

	/**
	 * REST collection route of a post type, or null when it has none of
	 * its own (not REST-enabled, or a nested rest_base, R54QA-01).
	 *
	 * @param string $post_type Post type slug.
	 * @return string|null Route such as /wp/v2/posts.
	 */
	private static function rest_route_of( $post_type ) {
		return AI_Site_Connector_Block_Edit::rest_route_of( $post_type );
	}

	/**
	 * Refuse a route the current Application Password is not scoped to,
	 * exactly as the REST gate would for the core route this tool mirrors.
	 *
	 * @param string $route Core REST route.
	 * @throws AI_Site_Connector_MCP_Tool_Error When out of scope.
	 */
	private static function require_scope( $route ) {
		$error = self::scope_error( $route );
		if ( null !== $error ) {
			throw $error;
		}
	}

	/**
	 * @param string $route Core REST route.
	 * @return AI_Site_Connector_MCP_Tool_Error|null Error when out of scope.
	 */
	private static function scope_error( $route ) {
		$ok = AI_Site_Connector_Permissions::require_route_scope( $route, 'GET' );
		if ( ! is_wp_error( $ok ) ) {
			return null;
		}
		$data = $ok->get_error_data();
		return self::error(
			is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 403,
			$ok->get_error_code(),
			$ok->get_error_message(),
			array( 'reason' => is_array( $data ) && isset( $data['reason'] ) ? (string) $data['reason'] : '' )
		);
	}

	/**
	 * @param string $cap     Capability.
	 * @param string $message Refusal message.
	 * @throws AI_Site_Connector_MCP_Tool_Error When the caller lacks it.
	 */
	private static function require_cap( $cap, $message ) {
		if ( ! current_user_can( $cap ) ) {
			// JSON-encoded into the MCP result, never echoed as HTML.
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw self::error( 403, 'rest_forbidden', $message, array( 'data' => array( 'capability' => $cap ) ) );
		}
	}

	/**
	 * One page with the shared pagination block (R5API-17: limit, offset,
	 * total, has_more, next_offset) plus total_pages and per_page, and
	 * page / next_page when the caller paged by page number.
	 *
	 * @param array[]  $items    Page items.
	 * @param int      $total    Total matches.
	 * @param int      $per_page Page size.
	 * @param int      $page     Page number (ignored when $offset is given).
	 * @param int|null $offset   Items skipped, when the caller paged by offset.
	 * @return AI_Site_Connector_MCP_Paged_Result
	 */
	public static function paged( array $items, $total, $per_page, $page, $offset = null ) {
		$total_pages = $per_page > 0 ? (int) ceil( $total / $per_page ) : 1;
		if ( null === $offset ) {
			$skip     = ( (int) $page - 1 ) * (int) $per_page;
			$has_more = $page < $total_pages;
			$next     = $skip + (int) $per_page;
		} else {
			$skip     = (int) $offset;
			$has_more = $skip + count( $items ) < $total;
			$next     = $skip + count( $items );
		}
		$pagination = AI_Site_Connector_Paging::block( $per_page, $skip, $total, $has_more, $has_more ? $next : null ) + array(
			'total_pages' => $total_pages,
			'per_page'    => (int) $per_page,
		);
		if ( null === $offset ) {
			$pagination['page']      = (int) $page;
			$pagination['next_page'] = $has_more ? $page + 1 : null;
		}
		return new AI_Site_Connector_MCP_Paged_Result( $items, $pagination );
	}

	/**
	 * @param string $text Text.
	 * @return string At most MAX_TEXT bytes, cut on a UTF-8 boundary.
	 */
	private static function cap_text( $text ) {
		if ( strlen( $text ) <= self::MAX_TEXT ) {
			return $text;
		}
		return ( function_exists( 'mb_strcut' ) ? mb_strcut( $text, 0, self::MAX_TEXT, 'UTF-8' ) : substr( $text, 0, self::MAX_TEXT ) ) . '…[truncated]';
	}

	/**
	 * @param int    $status  HTTP-like status.
	 * @param string $code    Error code.
	 * @param string $message Message.
	 * @param array  $extra   Extra payload members.
	 * @return AI_Site_Connector_MCP_Tool_Error
	 */
	private static function error( $status, $code, $message, array $extra = array() ) {
		return new AI_Site_Connector_MCP_Tool_Error(
			array_merge(
				array(
					'status'  => (int) $status,
					'code'    => (string) $code,
					'message' => (string) $message,
				),
				$extra
			)
		);
	}
}
