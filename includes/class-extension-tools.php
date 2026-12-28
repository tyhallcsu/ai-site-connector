<?php
/**
 * Tools-catalog entries and REST routes for the extension tools:
 *  - batch content updates (FEAT-25)
 *  - block-level edits (FEAT-28)
 *  - ACF fields and WooCommerce products, only while those plugins are
 *    active (API-26)
 *  - multisite network sites (FEAT-27)
 *
 * The entries are appended to AI_Site_Connector_REST_Controller::tools_catalog(),
 * so GET /tools, MCP tools/list and tools/call, the Abilities API, the
 * access preview, OpenAPI and the MCP scope preset pick them up exactly
 * like the built-in tools. Route permission callbacks reuse the REST
 * controller's, so the access preview understands them.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Extension_Tools {

	/**
	 * Catalog entries (same fields as tools_catalog()).
	 *
	 * @return array[]
	 */
	public static function catalog() {
		$tools = array(
			self::batch_update_entry(),
			self::list_blocks_entry(),
			self::edit_block_entry(),
		);
		if ( AI_Site_Connector_Integrations::acf_active() ) {
			$tools[] = self::acf_fields_entry();
		}
		if ( AI_Site_Connector_Integrations::woocommerce_active() ) {
			$tools[] = self::woocommerce_products_entry();
		}
		$tools[] = self::network_sites_entry();
		$tools[] = self::network_site_entry();
		return $tools;
	}

	/**
	 * Register the routes of every catalog entry above.
	 *
	 * @param string $ns REST namespace.
	 */
	public static function register_routes( $ns ) {
		$controller = 'AI_Site_Connector_REST_Controller';

		register_rest_route(
			$ns,
			'/content/batch-update',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'route_batch_update' ),
				'permission_callback' => array( $controller, 'auth_edit_posts' ),
				'args'                => array(
					'items'      => array(
						'type'     => 'array',
						'required' => true,
						'minItems' => 1,
						'maxItems' => AI_Site_Connector_Content_Batch::MAX_ITEMS,
						// Typed as in the MCP schema so WordPress checks the
						// inner fields (R43QA-01). post_id is left untyped:
						// the REST integer type would turn '1e3' into 1000,
						// so Content_Batch::normalise() checks it, and names
						// unknown keys, more strictly.
						'items'    => array(
							'type'       => 'object',
							'required'   => array( 'post_id', 'changes' ),
							'properties' => array(
								'changes'               => array( 'type' => 'object' ),
								'expected_modified_gmt' => array( 'type' => array( 'string', 'null' ) ),
							),
						),
					),
					'dry_run'    => array(
						'type'    => 'boolean',
						'default' => true,
					),
					'plan_token' => array(
						'type'    => 'string',
						'default' => '',
					),
					'text_diff'  => array(
						'type'        => 'boolean',
						'default'     => false,
						'description' => 'Dry runs only: add a bounded unified diff of each content change.',
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/content/blocks/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_list_blocks' ),
				'permission_callback' => array( $controller, 'auth_edit_posts' ),
				'args'                => array(
					'id' => array( 'type' => 'integer', 'required' => true ),
				),
			)
		);

		register_rest_route(
			$ns,
			'/content/block-edit',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'route_edit_block' ),
				'permission_callback' => array( $controller, 'auth_edit_posts' ),
				'args'                => array(
					'post_id'               => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
					),
					'path'                  => array(
						'type'     => 'string',
						'required' => true,
					),
					'action'                => array(
						'type'    => 'string',
						'enum'    => AI_Site_Connector_Block_Edit::ACTIONS,
						'default' => 'replace',
					),
					'block'                 => array(
						'type'    => 'string',
						'default' => '',
					),
					'expected_block'        => array(
						'type'    => 'string',
						'default' => '',
					),
					'expected_modified_gmt' => array(
						'type'    => 'string',
						'default' => '',
					),
					'dry_run'               => array(
						'type'    => 'boolean',
						'default' => true,
					),
					'text_diff'             => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);

		if ( AI_Site_Connector_Integrations::acf_active() ) {
			register_rest_route(
				$ns,
				'/integrations/acf/(?P<id>\d+)',
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'route_acf_fields' ),
					'permission_callback' => array( $controller, 'auth_edit_posts' ),
					'args'                => array(
						'id'     => array( 'type' => 'integer', 'required' => true ),
						'format' => array(
							'type'    => 'boolean',
							'default' => true,
						),
					),
				)
			);
		}

		if ( AI_Site_Connector_Integrations::woocommerce_active() ) {
			register_rest_route(
				$ns,
				'/integrations/woocommerce/products',
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'route_woocommerce_products' ),
					'permission_callback' => array( $controller, 'auth_edit_posts' ),
					'args'                => self::product_args(),
				)
			);
		}

		register_rest_route(
			$ns,
			'/network/sites',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_network_sites' ),
				'permission_callback' => array( $controller, 'auth_logged_in' ),
				'args'                => array(
					'limit'  => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => AI_Site_Connector_Network::MAX_LIMIT,
						'default' => AI_Site_Connector_Network::DEFAULT_LIMIT,
					),
					'offset' => array(
						'type'    => 'integer',
						'minimum' => 0,
						'default' => 0,
					),
					'search' => array(
						'type'    => 'string',
						'default' => '',
					),
				) + AI_Site_Connector_Paging::alias_args( AI_Site_Connector_Network::MAX_LIMIT ),
			)
		);

		register_rest_route(
			$ns,
			'/network/sites/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_network_site' ),
				'permission_callback' => array( $controller, 'auth_logged_in' ),
				'args'                => array(
					'id' => array( 'type' => 'integer', 'required' => true ),
				),
			)
		);
	}

	// === Route callbacks =====================================================

	public static function route_batch_update( WP_REST_Request $request ) {
		// Real writes are gated inside the service, so dry runs stay
		// available to editors (as with /content/update).
		$res = AI_Site_Connector_Content_Batch::run(
			array(
				'items'      => $request->get_param( 'items' ),
				'dry_run'    => (bool) $request->get_param( 'dry_run' ),
				'plan_token' => (string) $request->get_param( 'plan_token' ),
				'text_diff'  => (bool) $request->get_param( 'text_diff' ),
			)
		);
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	}

	public static function route_list_blocks( WP_REST_Request $request ) {
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_READ_CONTENT );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$res = AI_Site_Connector_Block_Edit::outline( (int) $request->get_param( 'id' ) );
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	}

	public static function route_edit_block( WP_REST_Request $request ) {
		$args = array();
		foreach ( array( 'path', 'action', 'block', 'expected_block', 'expected_modified_gmt' ) as $key ) {
			$args[ $key ] = (string) $request->get_param( $key );
		}
		$args['post_id']   = (int) $request->get_param( 'post_id' );
		$args['dry_run']   = (bool) $request->get_param( 'dry_run' );
		$args['text_diff'] = (bool) $request->get_param( 'text_diff' );
		$res               = AI_Site_Connector_Block_Edit::edit( $args );
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	}

	public static function route_acf_fields( WP_REST_Request $request ) {
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_READ_CONTENT );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$res = AI_Site_Connector_Integrations::acf_fields( (int) $request->get_param( 'id' ), (bool) $request->get_param( 'format' ) );
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	}

	public static function route_woocommerce_products( WP_REST_Request $request ) {
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_READ_CONTENT );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$args = array();
		foreach ( array_keys( self::product_args() ) as $key ) {
			$args[ $key ] = $request->get_param( $key );
		}
		$args = self::product_offset_to_page( $args, AI_Site_Connector_Paging::provided( $request, 'offset' ) && ! AI_Site_Connector_Paging::provided( $request, 'page' ) );
		if ( is_wp_error( $args ) ) {
			return $args;
		}
		$res = AI_Site_Connector_Integrations::products( $args );
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	}

	/**
	 * The product list pages by page number; an offset (R5API-17's shared
	 * vocabulary) selects the page it starts, so it must fall on a page
	 * boundary. page wins when both are given.
	 *
	 * @param array $args       Product arguments.
	 * @param bool  $use_offset Whether the caller paged by offset.
	 * @return array|WP_Error
	 */
	public static function product_offset_to_page( array $args, $use_offset ) {
		if ( ! $use_offset ) {
			return $args;
		}
		$limit  = isset( $args['limit'] ) && (int) $args['limit'] > 0 ? (int) $args['limit'] : AI_Site_Connector_Integrations::PRODUCT_DEFAULT_LIMIT;
		$offset = max( 0, (int) $args['offset'] );
		if ( 0 !== $offset % $limit ) {
			return AI_Site_Connector_Params::invalid( 'offset', sprintf( 'offset must be a multiple of limit (%d) for this tool, which pages by page number.', $limit ) );
		}
		if ( intdiv( $offset, $limit ) >= AI_Site_Connector_Paging::max_page( $limit ) ) {
			// R55API-01: the page this offset starts would overflow.
			return AI_Site_Connector_Params::invalid( 'offset', sprintf( 'offset must be < %d at limit %d.', AI_Site_Connector_Paging::max_page( $limit ) * $limit, $limit ) );
		}
		$args['page'] = intdiv( $offset, $limit ) + 1;
		return $args;
	}

	public static function route_network_sites( WP_REST_Request $request ) {
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_READ_CONTENT );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		return rest_ensure_response(
			AI_Site_Connector_Network::sites(
				array(
					'limit'  => (int) $request->get_param( 'limit' ),
					'offset' => (int) $request->get_param( 'offset' ),
					'search' => (string) $request->get_param( 'search' ),
				)
			)
		);
	}

	public static function route_network_site( WP_REST_Request $request ) {
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_READ_CONTENT );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$res = AI_Site_Connector_Network::site( (int) $request->get_param( 'id' ) );
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	}

	// === Catalog entries =====================================================

	/**
	 * REST args of the product list (also its MCP input schema).
	 *
	 * @return array
	 */
	private static function product_args() {
		return array(
			'limit'               => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => AI_Site_Connector_Integrations::PRODUCT_MAX_LIMIT,
				'default' => AI_Site_Connector_Integrations::PRODUCT_DEFAULT_LIMIT,
			),
			// R55API-01: past this page, (page - 1) * limit overflows.
			'page'                => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => AI_Site_Connector_Paging::max_page( AI_Site_Connector_Integrations::PRODUCT_MAX_LIMIT ),
				'default' => 1,
			),
			// R5API-17: the shared paging vocabulary (per_page = limit;
			// offset selects the page it starts).
			'per_page'            => AI_Site_Connector_Paging::alias_args( AI_Site_Connector_Integrations::PRODUCT_MAX_LIMIT, false )['per_page'],
			'offset'              => array(
				'type'        => 'integer',
				'minimum'     => 0,
				'description' => AI_Site_Connector_Paging::OFFSET_ALIAS,
			),
			'status'              => array(
				'type'    => 'string',
				'enum'    => AI_Site_Connector_Integrations::PRODUCT_STATUSES,
				'default' => 'publish',
			),
			'search'              => array( 'type' => 'string' ),
			'sku'                 => array( 'type' => 'string' ),
			'category'            => array(
				'type'        => 'string',
				'description' => 'Comma-separated product category slugs.',
			),
			'include'             => array(
				'type'        => 'string',
				'description' => 'Comma-separated product IDs.',
			),
			'include_description' => array(
				'type'    => 'boolean',
				'default' => false,
			),
		);
	}

	private static function batch_update_entry() {
		return array(
			'name'             => 'batch_update_content',
			'cli'              => 'batch-update-content',
			'permission'       => AI_Site_Connector_Permissions::TOOL_WRITE_CONTENT,
			// R23QA-01: every call validates each item as a dry run (R22SEC-04).
			'dry_permissions'  => array( AI_Site_Connector_Permissions::TOOL_READ_CONTENT ),
			'dry_run_always'   => true,
			'method'           => 'POST',
			'route'            => '/content/batch-update',
			'expensive'        => true,
			'description'      => 'Apply up to 50 update_content changes (one item per post) in one call. DRY-RUN BY DEFAULT and mandatory: the dry run validates every item and returns each diff, plus a plan_token only when all items are valid. Every call (dry or real) needs the read_content permission, because each item is validated as a dry run. A real run (dry_run=false) needs that plan_token and the write_content permission (update_seo for SEO fields); it is refused if any post changed since. All or report: if any item is invalid nothing is written, and if a write fails the items already applied in the call are rolled back. Each applied post gets its own rollback snapshot.',
			'risk_level'       => 'high',
			'read_only'        => false,
			'supports_dry_run' => true,
			'input_schema'     => array(
				'type'       => 'object',
				'required'   => array( 'items' ),
				'properties' => array(
					'items'      => array(
						'type'     => 'array',
						'minItems' => 1,
						'maxItems' => AI_Site_Connector_Content_Batch::MAX_ITEMS,
						'items'    => array(
							'type'                 => 'object',
							'required'             => array( 'post_id', 'changes' ),
							'properties'           => array(
								'post_id'               => array( 'type' => 'integer', 'minimum' => 1 ),
								'changes'               => array( 'type' => 'object' ),
								'expected_modified_gmt' => array( 'type' => 'string' ),
							),
							'additionalProperties' => false,
						),
					),
					'dry_run'    => array( 'type' => 'boolean', 'default' => true ),
					'plan_token' => array( 'type' => 'string' ),
					'text_diff'  => array( 'type' => 'boolean' ),
				),
			),
			'output_schema'    => array(
				'type'       => 'object',
				'properties' => array(
					'applied'    => array( 'type' => 'boolean' ),
					'reason'     => array( 'type' => 'string' ),
					'valid'      => array( 'type' => 'integer' ),
					'items'      => array( 'type' => 'array' ),
					'plan_token' => array( 'type' => 'string' ),
				),
			),
			'mcp'              => array(
				'name'        => 'wp_batch_update_content',
				'title'       => 'Batch update content (dry run first)',
				'description' => 'Apply many wp_update_content changes at once, e.g. rewriting meta descriptions or excerpts across 30 posts. Required: items, a list of {post_id, changes, expected_modified_gmt?} (at most 50, one per post; changes takes the same fields as wp_update_content). ALWAYS DRY RUN FIRST (the default): review every item\'s diff; when all items are valid you get a plan_token. Then repeat with the same items plus dry_run=false and that plan_token. Optional text_diff=true (dry runs) adds a bounded unified diff of each item\'s content. Every call needs the read_content permission; applying also needs write_content (update_seo for seo fields). All or report: an invalid item blocks the whole batch (reason=invalid_items, each item says why); a post edited since the dry run refuses the run; if a write fails mid-way the earlier items are rolled back (reason=failed_rolled_back). Each applied item returns its own snapshot_id for wp_rollback_content.',
			),
		);
	}

	private static function list_blocks_entry() {
		return array(
			'name'             => 'list_blocks',
			'cli'              => 'list-blocks',
			'permission'       => AI_Site_Connector_Permissions::TOOL_READ_CONTENT,
			'method'           => 'GET',
			'route'            => '/content/blocks/<id>',
			'description'      => 'Block outline of one post the caller can edit: each block\'s path (e.g. 2 or 2.0 for an inner block), name, depth, inner block count, a short text preview and small attrs, plus modified_gmt. Read-only.',
			'risk_level'       => 'read',
			'read_only'        => true,
			'supports_dry_run' => false,
			'input_schema'     => array(
				'type'       => 'object',
				'required'   => array( 'id' ),
				'properties' => array(
					'id' => array( 'type' => 'integer', 'minimum' => 1 ),
				),
			),
			'output_schema'    => array(
				'type'       => 'object',
				'properties' => array(
					'has_blocks'   => array( 'type' => 'boolean' ),
					'modified_gmt' => array( 'type' => 'string' ),
					'blocks'       => array( 'type' => 'array' ),
				),
			),
			'mcp'              => array(
				'name'         => 'wp_list_blocks',
				'title'        => 'List blocks of a post',
				'description'  => 'Canonical block reader for wp_edit_block. Outline the Gutenberg blocks of one post you can edit as a flat list, to find the block to change with wp_edit_block: path ("2" = third top-level block, "2.0" = its first inner block), name (core/paragraph, ...), depth, inner_blocks, a text preview and small attrs. Also returns modified_gmt: pass it to wp_edit_block as expected_modified_gmt. wp_get_blocks returns the same paths and row fields nested as a tree. Required: post_id. Read-only.',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'post_id' => array( 'type' => 'integer', 'minimum' => 1 ),
					),
					'required'   => array( 'post_id' ),
				),
				'path_args'    => array( 'id' => 'post_id' ),
			),
		);
	}

	private static function edit_block_entry() {
		return array(
			'name'             => 'edit_block',
			'cli'              => 'edit-block',
			'permission'       => AI_Site_Connector_Permissions::TOOL_WRITE_CONTENT,
			'dry_permissions'  => array( AI_Site_Connector_Permissions::TOOL_READ_CONTENT ),
			'method'           => 'POST',
			'route'            => '/content/block-edit',
			'description'      => 'Replace, insert before/after, or remove one block of a post by its path instead of sending the whole content. DRY-RUN BY DEFAULT; dry runs need the read_content permission. The edited content is written through update_content, so real writes need dry_run=false plus the write_content permission and get a rollback snapshot. Optional guards: expected_block (the target\'s block name) and expected_modified_gmt.',
			'risk_level'       => 'high',
			'read_only'        => false,
			'supports_dry_run' => true,
			'input_schema'     => array(
				'type'       => 'object',
				'required'   => array( 'post_id', 'path' ),
				'properties' => array(
					'post_id'               => array( 'type' => 'integer', 'minimum' => 1 ),
					'path'                  => array( 'type' => 'string' ),
					'action'                => array(
						'type'    => 'string',
						'enum'    => AI_Site_Connector_Block_Edit::ACTIONS,
						'default' => 'replace',
					),
					'block'                 => array( 'type' => 'string' ),
					'expected_block'        => array( 'type' => 'string' ),
					'expected_modified_gmt' => array( 'type' => 'string' ),
					'dry_run'               => array( 'type' => 'boolean', 'default' => true ),
					'text_diff'             => array( 'type' => 'boolean' ),
				),
			),
			'output_schema'    => array(
				'type'       => 'object',
				'properties' => array(
					'applied'     => array( 'type' => 'boolean' ),
					'reason'      => array( 'type' => 'string' ),
					'diff'        => array( 'type' => 'object' ),
					'snapshot_id' => array( 'type' => 'string' ),
					'block_edit'  => array( 'type' => 'object' ),
				),
			),
			'mcp'              => array(
				'name'        => 'wp_edit_block',
				'title'       => 'Edit one block (dry run by default)',
				'description' => 'Change one Gutenberg block without resending the whole page. First call wp_list_blocks (or wp_get_blocks: same paths) to get the path. Required: post_id, path ("2" or "2.0"). action: replace (default), insert_before, insert_after or remove. block: serialized block markup for the new block(s), e.g. <!-- wp:paragraph --><p>New text</p><!-- /wp:paragraph --> (not needed for remove; up to 20 blocks). Guards: expected_block (e.g. core/paragraph) and expected_modified_gmt from wp_list_blocks. DRY-RUN BY DEFAULT: returns the diff and block_edit {before, after} (dry runs need the read_content permission); text_diff=true adds a unified diff. Set dry_run=false to write (requires write_content); a snapshot_id is returned for wp_rollback_content.',
			),
		);
	}

	private static function acf_fields_entry() {
		return array(
			'name'             => 'acf_fields',
			'cli'              => 'acf-fields',
			'permission'       => AI_Site_Connector_Permissions::TOOL_READ_CONTENT,
			'method'           => 'GET',
			'route'            => '/integrations/acf/<id>',
			'description'      => 'Advanced Custom Fields values of one post the caller can edit: name, label, type, key and value (ACF-formatted by default; format=false for stored values). Password fields are never returned. Only while ACF is active. Read-only.',
			'risk_level'       => 'read',
			'read_only'        => true,
			'supports_dry_run' => false,
			'input_schema'     => array(
				'type'       => 'object',
				'required'   => array( 'id' ),
				'properties' => array(
					'id'     => array( 'type' => 'integer', 'minimum' => 1 ),
					'format' => array( 'type' => 'boolean', 'default' => true ),
				),
			),
			'output_schema'    => array(
				'type'       => 'object',
				'properties' => array(
					'fields' => array( 'type' => 'array' ),
				),
			),
			'mcp'              => array(
				'name'         => 'wp_acf_fields',
				'title'        => 'ACF fields of a post',
				'description'  => 'Read the Advanced Custom Fields (ACF) values of one post you can edit: on many sites the real page content lives here, not in post content. Returns fields [{name, label, type, key, value}]. Required: post_id. Optional: format (default true: values as ACF returns them to themes; false: raw stored values such as attachment IDs). Password fields are never returned. Read-only.',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'post_id' => array( 'type' => 'integer', 'minimum' => 1 ),
						'format'  => array( 'type' => 'boolean', 'default' => true ),
					),
					'required'   => array( 'post_id' ),
				),
				'path_args'    => array( 'id' => 'post_id' ),
			),
		);
	}

	private static function woocommerce_products_entry() {
		return array(
			'name'             => 'woocommerce_products',
			'cli'              => 'woocommerce-products',
			'permission'       => AI_Site_Connector_Permissions::TOOL_READ_CONTENT,
			'method'           => 'GET',
			'route'            => '/integrations/woocommerce/products',
			'description'      => 'WooCommerce products ordered by ID: name, slug, type, status, SKU, prices, stock, categories, tags, attributes, images and variation IDs. Published products by default; other statuses need the edit_products capability. Paged with limit and page. Only while WooCommerce is active. Read-only.',
			'risk_level'       => 'read',
			'read_only'        => true,
			'supports_dry_run' => false,
			'input_schema'     => array(
				'type'       => 'object',
				'properties' => self::product_args(),
			),
			'output_schema'    => array(
				'type'       => 'object',
				'properties' => array(
					'items'     => array( 'type' => 'array' ),
					'total'     => array( 'type' => 'integer' ),
					'has_more'  => array( 'type' => 'boolean' ),
					'next_page'  => array( 'type' => array( 'integer', 'null' ) ),
					'pagination' => array( 'type' => 'object' ),
				),
			),
			'mcp'              => array(
				'name'        => 'wp_woocommerce_products',
				'title'       => 'WooCommerce products',
				'description' => 'List WooCommerce products: id, name, slug, type, status, sku, price/regular_price/sale_price, stock, categories, tags, attributes, image ids, variation_ids, permalink and short_description. Optional: limit or per_page (1-100, default 20), page or offset (a multiple of limit), status (publish default; draft/pending/private/any need edit_products), search, sku, category (slugs, comma-separated), include (ids, comma-separated), include_description. Use has_more and next_page (or pagination.next_offset) to page. Read-only.',
			),
		);
	}

	private static function network_sites_entry() {
		return array(
			'name'             => 'network_sites',
			'cli'              => 'network-sites',
			'permission'       => AI_Site_Connector_Permissions::TOOL_READ_CONTENT,
			'method'           => 'GET',
			'route'            => '/network/sites',
			'description'      => 'Multisite: the sites of the network the caller can reach (all for super admins, otherwise the sites they are a member of) with blog_id, name, URL, the caller\'s roles there, whether the connector is active there, and that site\'s REST base and MCP URL. The same Application Password works on each of those URLs; a password limited to some sites lists only those, and site_allowlist names them. On a single site, returns just this site. Read-only.',
			'risk_level'       => 'read',
			'read_only'        => true,
			'supports_dry_run' => false,
			'input_schema'     => array(
				'type'       => 'object',
				'properties' => array(
					'limit'  => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => AI_Site_Connector_Network::MAX_LIMIT ),
					'offset' => array( 'type' => 'integer', 'minimum' => 0 ),
					'search' => array( 'type' => 'string' ),
				) + AI_Site_Connector_Paging::alias_args( AI_Site_Connector_Network::MAX_LIMIT ),
			),
			'output_schema'    => array(
				'type'       => 'object',
				'properties' => array(
					'multisite'      => array( 'type' => 'boolean' ),
					'site_allowlist' => array( 'type' => array( 'array', 'null' ) ),
					'total'          => array( 'type' => 'integer' ),
					'items'          => array( 'type' => 'array' ),
					'next_offset'    => array( 'type' => array( 'integer', 'null' ) ),
					'pagination'     => array( 'type' => 'object' ),
				),
			),
			'mcp'              => array(
				'name'        => 'wp_network_sites',
				'title'       => 'List network sites',
				'description' => 'On a WordPress multisite network, list the sites you can work on: blog_id, name, url, your roles there, connector_active, rest_api_base and mcp_url. To work on another site, call its mcp_url (or rest_api_base) with the same credentials; that site applies its own permissions. A password limited to some sites lists only those (site_allowlist names them). Optional: limit or per_page (1-100, default 50), offset or page, search (name, domain or path). On a single site it returns multisite=false and this site only. Read-only.',
			),
		);
	}

	private static function network_site_entry() {
		return array(
			'name'             => 'network_site',
			'cli'              => 'network-site',
			'permission'       => AI_Site_Connector_Permissions::TOOL_READ_CONTENT,
			'method'           => 'GET',
			'route'            => '/network/sites/<id>',
			'description'      => 'Multisite: one site by blog_id with the endpoints to target it (REST base, MCP URL), the caller\'s roles there and whether the connector is active there. Sites the caller cannot reach, or that the Application Password site allowlist leaves out, answer 404. Read-only.',
			'risk_level'       => 'read',
			'read_only'        => true,
			'supports_dry_run' => false,
			'input_schema'     => array(
				'type'       => 'object',
				'required'   => array( 'id' ),
				'properties' => array(
					'id' => array( 'type' => 'integer', 'minimum' => 1 ),
				),
			),
			'output_schema'    => array( 'type' => 'object' ),
			'mcp'              => array(
				'name'         => 'wp_network_site',
				'title'        => 'Target a network site',
				'description'  => 'Look up one site of a multisite network by blog_id and get the endpoints to target it: rest_api_base and mcp_url (use them with the same credentials), your roles there, connector_active and status flags. Required: blog_id. Sites you cannot reach, or that your credential site allowlist leaves out, answer 404. Read-only.',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'blog_id' => array( 'type' => 'integer', 'minimum' => 1 ),
					),
					'required'   => array( 'blog_id' ),
				),
				'path_args'    => array( 'id' => 'blog_id' ),
			),
		);
	}
}
