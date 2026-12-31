<?php
/**
 * WP-CLI commands for the agent tools that had no command (R5API-11):
 * batch and block edits, block outlines, the export manifests, ACF and
 * WooCommerce reads, multisite targeting, and the in-process MCP read
 * tools (menus, revisions, block tree, comments, users, block parts).
 *
 * Catalog tools run their own plugin REST route through rest_do_request()
 * exactly as MCP tools/call does, so the capability checks, tool
 * permissions, argument validation, dry-run defaults, plan tokens and audit
 * entries are those of REST and MCP; nothing is reimplemented here. The
 * MCP read tools run through AI_Site_Connector_MCP_Read_Tools::call(), the
 * code MCP runs, after the same inputSchema validation. Every command acts
 * as the WP-CLI --user and prints JSON by default (--format=json|yaml);
 * with --format=json a refusal is one JSON error document on stderr.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait AI_Site_Connector_CLI_Tool_Commands {

	/**
	 * Preview or apply up to 50 update-content changes in one call (same
	 * route as REST POST /content/batch-update and MCP
	 * wp_batch_update_content).
	 *
	 * Dry run by default: validates every item and prints each diff plus a
	 * plan_token when all items are valid. --apply writes, and needs that
	 * --plan-token and the write_content tool permission (update_seo for
	 * SEO fields). An invalid item blocks the whole batch; a write failure
	 * rolls back the items already applied. The result is printed either
	 * way; the command exits 1 when the batch was blocked (invalid_items)
	 * or rolled back (failed_rolled_back, failed_rollback_incomplete).
	 *
	 * ## OPTIONS
	 *
	 * --items-file=<path>
	 * : JSON array of {post_id, changes, expected_modified_gmt?} (or an object with "items"); "-" reads STDIN.
	 *
	 * [--plan-token=<token>]
	 * : plan_token from the dry run. Required with --apply.
	 *
	 * [--apply]
	 * : Write the changes. Without it nothing is written.
	 *
	 * [--text-diff]
	 * : With a dry run, include a bounded unified diff of each content change.
	 *
	 * [--format=<format>]
	 * : json|yaml. Default: json.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector batch-update-content --items-file=changes.json --user=editor
	 *   wp ai-connector batch-update-content --items-file=changes.json --plan-token=<token> --apply --user=editor
	 */
	public function batch_update_content( $args, $assoc ) {
		$items = self::read_json_file( $assoc, 'items-file' );
		if ( isset( $items['items'] ) && is_array( $items['items'] ) ) {
			$items = $items['items'];
		}
		$params = array(
			'items'   => array_values( $items ),
			'dry_run' => ! self::flag_true( $assoc, 'apply' ),
		);
		if ( isset( $assoc['plan-token'] ) ) {
			$params['plan_token'] = (string) $assoc['plan-token'];
		}
		if ( self::flag_true( $assoc, 'text-diff' ) ) {
			$params['text_diff'] = true;
		}
		self::run_catalog_tool( 'batch_update_content', $params, $assoc, array( 'invalid_items', 'failed_rolled_back', 'failed_rollback_incomplete' ) );
	}

	/**
	 * Replace, insert before/after or remove one Gutenberg block of a post
	 * by its path (same route as REST POST /content/block-edit and MCP
	 * wp_edit_block). Get paths from `wp ai-connector list-blocks`.
	 *
	 * Dry run by default: prints the diff and block_edit {before, after}.
	 * --apply writes through update-content, which needs the write_content
	 * tool permission and returns a snapshot_id for rollback-content.
	 *
	 * ## OPTIONS
	 *
	 * <post_id>
	 * : Post ID.
	 *
	 * <path>
	 * : Block path, e.g. 2 or 2.0.
	 *
	 * [--action=<action>]
	 * : replace (default), insert_before, insert_after or remove.
	 *
	 * [--block=<markup>]
	 * : Serialized block markup of the new block(s). Not needed for remove.
	 *
	 * [--block-file=<path>]
	 * : Read the block markup from a file; "-" reads STDIN.
	 *
	 * [--expected-block=<name>]
	 * : Refuse unless the target block has this name, e.g. core/paragraph.
	 *
	 * [--expected-modified-gmt=<datetime>]
	 * : Refuse if the post was modified after this UTC time (modified_gmt from list-blocks).
	 *
	 * [--apply]
	 * : Write the change. Without it nothing is written.
	 *
	 * [--text-diff]
	 * : Include a bounded unified diff of the content change.
	 *
	 * [--format=<format>]
	 * : json|yaml. Default: json.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector edit-block 42 2 --block='<!-- wp:paragraph --><p>New</p><!-- /wp:paragraph -->' --user=editor
	 *   wp ai-connector edit-block 42 2.0 --action=remove --apply --user=editor
	 */
	public function edit_block( $args, $assoc ) {
		$params = array(
			'post_id' => self::positional_id( $args, 0, 'post_id' ),
			'path'    => isset( $args[1] ) ? (string) $args[1] : '',
			'dry_run' => ! self::flag_true( $assoc, 'apply' ),
		);
		if ( isset( $assoc['block-file'] ) ) {
			if ( isset( $assoc['block'] ) ) {
				WP_CLI::error( 'Use either --block or --block-file, not both.' );
			}
			$params['block'] = self::read_text_file( (string) $assoc['block-file'], '--block-file' );
		} elseif ( isset( $assoc['block'] ) ) {
			$params['block'] = (string) $assoc['block'];
		}
		$map = array(
			'action'                => 'action',
			'expected-block'        => 'expected_block',
			'expected-modified-gmt' => 'expected_modified_gmt',
		);
		foreach ( $map as $flag => $field ) {
			if ( isset( $assoc[ $flag ] ) ) {
				$params[ $field ] = (string) $assoc[ $flag ];
			}
		}
		if ( self::flag_true( $assoc, 'text-diff' ) ) {
			$params['text_diff'] = true;
		}
		self::run_catalog_tool( 'edit_block', $params, $assoc );
	}

	/**
	 * Outline the Gutenberg blocks of one post the --user can edit: path,
	 * name, depth, inner block count, text preview and small attrs, plus
	 * modified_gmt (same route as REST GET /content/blocks/<id> and MCP
	 * wp_list_blocks). Read-only; needs the read_content tool permission.
	 *
	 * ## OPTIONS
	 *
	 * <post_id>
	 * : Post ID.
	 *
	 * [--format=<format>]
	 * : json|yaml. Default: json.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector list-blocks 42 --user=editor
	 */
	public function list_blocks( $args, $assoc ) {
		self::run_catalog_tool( 'list_blocks', array( 'id' => self::positional_id( $args, 0, 'post_id' ) ), $assoc );
	}

	/**
	 * List the sites of a multisite network the --user can reach, with
	 * each site's REST base and MCP URL (same route as REST GET
	 * /network/sites and MCP wp_network_sites). On a single site it prints
	 * this site only. Read-only.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<n>]
	 * : 1-100. Default: 50.
	 *
	 * [--offset=<n>]
	 * : Skip this many sites.
	 *
	 * [--search=<text>]
	 * : Match the site name, domain or path.
	 *
	 * [--format=<format>]
	 * : json|yaml. Default: json.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector network-sites --user=admin
	 */
	public function network_sites( $args, $assoc ) {
		self::run_catalog_tool( 'network_sites', self::flag_params( $assoc, array( 'limit', 'offset', 'search' ), 'network_sites' ), $assoc );
	}

	/**
	 * Look up one network site by blog_id with the endpoints to target it
	 * (same route as REST GET /network/sites/<id> and MCP
	 * wp_network_site). Sites the --user cannot reach answer 404. Read-only.
	 *
	 * ## OPTIONS
	 *
	 * <blog_id>
	 * : Site ID.
	 *
	 * [--format=<format>]
	 * : json|yaml. Default: json.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector network-site 2 --user=admin
	 */
	public function network_site( $args, $assoc ) {
		self::run_catalog_tool( 'network_site', array( 'id' => self::positional_id( $args, 0, 'blog_id' ) ), $assoc );
	}

	/**
	 * Print the one-call site overview: published counts, the 20 most
	 * recent changes and detected page builders, SEO and cache plugins
	 * (same route as REST GET /export/site-manifest and MCP
	 * wp_site_manifest). Read-only; needs the export_manifest tool
	 * permission. Run as an administrator.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : json|yaml. Default: json.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector site-manifest --user=admin > site-manifest.json
	 */
	public function site_manifest( $args, $assoc ) {
		self::run_catalog_tool( 'export_site_manifest', array(), $assoc );
	}

	/**
	 * Print the Media Library manifest (attachment_id, url, filename, alt,
	 * caption, mime type, size, optional sha256) for repository sync (same
	 * route as REST GET /export/media-manifest and MCP wp_media_manifest).
	 * Read-only; needs the export_manifest tool permission.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<n>]
	 * : 1-5000. Default: 1000.
	 *
	 * [--offset=<n>]
	 * : Skip this many attachments.
	 *
	 * [--after_id=<id>]
	 * : Keyset paging: next_after_id of the previous page.
	 *
	 * [--include-sha256]
	 * : Hash every file (slower).
	 *
	 * [--format=<format>]
	 * : json|yaml. Default: json.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector media-manifest --user=admin > media-manifest.json
	 *   wp ai-connector media-manifest --after_id=1200 --include-sha256 --user=admin
	 */
	public function media_manifest( $args, $assoc ) {
		self::run_catalog_tool( 'export_media_manifest', self::flag_params( $assoc, array( 'limit', 'offset', 'after_id', 'include_sha256' ), 'export_media_manifest' ), $assoc );
	}

	/**
	 * Export one post or page the --user can edit: raw content, excerpt,
	 * status, slug, permalink, dates, featured image and public meta keys
	 * (same route as REST GET /export/page/<id> and MCP wp_export_page).
	 * Read-only; needs the export_manifest tool permission.
	 *
	 * ## OPTIONS
	 *
	 * <post_id>
	 * : Post ID.
	 *
	 * [--format=<format>]
	 * : json|yaml. Default: json.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector export-page 42 --user=editor > page-42.json
	 */
	public function export_page( $args, $assoc ) {
		self::run_catalog_tool( 'export_page_content', array( 'id' => self::positional_id( $args, 0, 'post_id' ) ), $assoc );
	}

	/**
	 * Print the Advanced Custom Fields values of one post the --user can
	 * edit (same route as REST GET /integrations/acf/<id> and MCP
	 * wp_acf_fields). Password fields are never returned. Only while ACF is
	 * active. Read-only; needs the read_content tool permission.
	 *
	 * ## OPTIONS
	 *
	 * <post_id>
	 * : Post ID.
	 *
	 * [--raw]
	 * : Stored values (e.g. attachment IDs) instead of ACF-formatted ones.
	 *
	 * [--format=<format>]
	 * : json|yaml. Default: json.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector acf-fields 42 --user=editor
	 */
	public function acf_fields( $args, $assoc ) {
		$params = array( 'id' => self::positional_id( $args, 0, 'post_id' ) );
		if ( self::flag_true( $assoc, 'raw' ) ) {
			$params['format'] = false;
		}
		self::run_catalog_tool( 'acf_fields', $params, $assoc );
	}

	/**
	 * List WooCommerce products by ID (same route as REST GET
	 * /integrations/woocommerce/products and MCP wp_woocommerce_products).
	 * Statuses other than publish need edit_products. Only while
	 * WooCommerce is active. Read-only; needs the read_content tool
	 * permission.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<n>]
	 * : 1-100. Default: 20.
	 *
	 * [--page=<n>]
	 * : Page number. Default: 1.
	 *
	 * [--status=<status>]
	 * : publish (default), draft, pending, private or any.
	 *
	 * [--search=<text>]
	 * : Search products.
	 *
	 * [--sku=<sku>]
	 * : Exact SKU.
	 *
	 * [--category=<slugs>]
	 * : Comma-separated product category slugs.
	 *
	 * [--include=<ids>]
	 * : Comma-separated product IDs.
	 *
	 * [--include-description]
	 * : Add each product's description.
	 *
	 * [--format=<format>]
	 * : json|yaml. Default: json.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector woocommerce-products --search=shirt --user=shop-manager
	 */
	public function woocommerce_products( $args, $assoc ) {
		$fields = array( 'limit', 'page', 'status', 'search', 'sku', 'category', 'include', 'include_description' );
		self::run_catalog_tool( 'woocommerce_products', self::flag_params( $assoc, $fields, 'woocommerce_products' ), $assoc );
	}

	/**
	 * Classic navigation menus with their theme locations, and block-theme
	 * Navigation posts; with --menu-id, that menu's items as a tree (same
	 * code as MCP wp_list_menus). Needs edit_theme_options and the
	 * read_content tool permission. Read-only.
	 *
	 * ## OPTIONS
	 *
	 * [--menu-id=<id>]
	 * : Classic menu term ID.
	 *
	 * [--format=<format>]
	 * : json|yaml. Default: json.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector list-menus --user=admin
	 *   wp ai-connector list-menus --menu-id=3 --user=admin
	 */
	public function list_menus( $args, $assoc ) {
		self::run_read_tool( 'wp_list_menus', self::flag_params( $assoc, array( 'menu_id' ) ), $assoc );
	}

	/**
	 * Revisions of one post or page, newest first, with the fields each
	 * changed (same code as MCP wp_list_revisions). Needs permission to edit
	 * the post and the read_content tool permission. Read-only.
	 *
	 * ## OPTIONS
	 *
	 * <post_id>
	 * : Post ID.
	 *
	 * [--per-page=<n>]
	 * : 1-50. Default: 10.
	 *
	 * [--limit=<n>]
	 * : Alias of --per-page.
	 *
	 * [--cursor=<cursor>]
	 * : next_cursor of the previous page.
	 *
	 * [--include-content]
	 * : Add each revision's raw title, excerpt and content.
	 *
	 * [--format=<format>]
	 * : json|yaml. Default: json.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector list-revisions 42 --user=editor
	 */
	public function list_revisions( $args, $assoc ) {
		$params = array( 'post_id' => self::positional_id( $args, 0, 'post_id' ) ) + self::flag_params( $assoc, array( 'per_page', 'limit', 'cursor', 'include_content' ) );
		self::run_read_tool( 'wp_list_revisions', $params, $assoc );
	}

	/**
	 * The nested block tree of one post, page, synced pattern, Navigation
	 * or template part, with the same paths as list-blocks (same code as
	 * MCP wp_get_blocks). Needs permission to edit the post and the
	 * read_content tool permission. Read-only.
	 *
	 * ## OPTIONS
	 *
	 * <post_id>
	 * : Post ID.
	 *
	 * [--include-html]
	 * : Add each block's own HTML.
	 *
	 * [--max-depth=<n>]
	 * : 1-20. Default: 10.
	 *
	 * [--format=<format>]
	 * : json|yaml. Default: json.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector get-blocks 42 --user=editor
	 */
	public function get_blocks( $args, $assoc ) {
		$params = array( 'post_id' => self::positional_id( $args, 0, 'post_id' ) ) + self::flag_params( $assoc, array( 'include_html', 'max_depth' ) );
		self::run_read_tool( 'wp_get_blocks', $params, $assoc );
	}

	/**
	 * Comments for moderation, newest first; never email addresses or IPs
	 * (same code as MCP wp_list_comments). Needs moderate_comments and the
	 * read_content tool permission. Read-only.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : hold (default), approve, spam, trash or all.
	 *
	 * [--type=<type>]
	 * : comment (default), pingback, trackback or all.
	 *
	 * [--post-id=<id>]
	 * : Only comments on this post.
	 *
	 * [--search=<text>]
	 * : Match comment text and author name.
	 *
	 * [--per-page=<n>]
	 * : 1-100. Default: 20.
	 *
	 * [--page=<n>]
	 * : Page number. Default: 1.
	 *
	 * [--limit=<n>]
	 * : Alias of --per-page.
	 *
	 * [--offset=<n>]
	 * : Items to skip, instead of --page.
	 *
	 * [--format=<format>]
	 * : json|yaml. Default: json.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector list-comments --status=hold --user=editor
	 */
	public function list_comments( $args, $assoc ) {
		self::run_read_tool( 'wp_list_comments', self::flag_params( $assoc, array( 'status', 'type', 'post_id', 'search', 'per_page', 'page', 'limit', 'offset' ) ), $assoc );
	}

	/**
	 * Users for author attribution; never email addresses (same code as MCP
	 * wp_list_users). Without list_users only authors with published posts
	 * are listed. Needs the read_content tool permission. Read-only.
	 *
	 * ## OPTIONS
	 *
	 * [--search=<text>]
	 * : Match ID, display name or slug (never login name or email).
	 *
	 * [--role=<role>]
	 * : Only users with this role (needs list_users).
	 *
	 * [--has-published-posts]
	 * : Only authors with published posts.
	 *
	 * [--per-page=<n>]
	 * : 1-100. Default: 20.
	 *
	 * [--page=<n>]
	 * : Page number. Default: 1.
	 *
	 * [--limit=<n>]
	 * : Alias of --per-page.
	 *
	 * [--offset=<n>]
	 * : Items to skip, instead of --page.
	 *
	 * [--format=<format>]
	 * : json|yaml. Default: json.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector list-users --user=editor
	 */
	public function list_users( $args, $assoc ) {
		self::run_read_tool( 'wp_list_users', self::flag_params( $assoc, array( 'search', 'role', 'has_published_posts', 'per_page', 'page', 'limit', 'offset' ) ), $assoc );
	}

	/**
	 * Synced patterns (wp_block), template parts, templates and registered
	 * block patterns (same code as MCP wp_list_block_parts). Templates and
	 * template parts need edit_theme_options, wp_block needs edit_posts;
	 * the read_content tool permission is always needed. Read-only.
	 *
	 * ## OPTIONS
	 *
	 * [--type=<type>]
	 * : wp_block, wp_template_part, wp_template or pattern. Default: all.
	 *
	 * [--search=<text>]
	 * : Match title or slug.
	 *
	 * [--include-content]
	 * : Add the block markup.
	 *
	 * [--page=<n>]
	 * : Page per type, 100 each; then ask for next_page. Default: 1.
	 *
	 * [--format=<format>]
	 * : json|yaml. Default: json.
	 *
	 * ## EXAMPLES
	 *
	 *   wp ai-connector list-block-parts --type=wp_template_part --user=admin
	 *   wp ai-connector list-block-parts --type=wp_block --page=2 --user=admin
	 */
	public function list_block_parts( $args, $assoc ) {
		self::run_read_tool( 'wp_list_block_parts', self::flag_params( $assoc, array( 'type', 'search', 'include_content', 'page' ) ), $assoc );
	}

	/**
	 * Run a catalog tool's own REST route as the --user, as MCP tools/call
	 * does, and print its response; exit 1 on a refusal or error.
	 *
	 * @param string   $name    Catalog tool name.
	 * @param array    $params  Route parameters; path variables by name.
	 * @param array    $assoc   Associative CLI arguments.
	 * @param string[] $failure Result reasons that mean the call failed
	 *                          although the route answered 200: the result
	 *                          is printed, then the command exits 1.
	 */
	private static function run_catalog_tool( $name, array $params, $assoc, array $failure = array() ) {
		self::require_user_context();
		$format = self::format( $assoc, array( 'json', 'yaml' ) );
		$tool   = self::catalog_tool( $name );
		if ( null === $tool ) {
			self::fail( new WP_Error( 'rest_no_route', sprintf( 'The %s tool is not available on this site (its plugin is not active).', $name ), array( 'status' => 404 ) ), self::requested_format( $assoc ) );
			return;
		}
		$route = (string) $tool['route'];
		if ( preg_match_all( '/<([a-z_]+)>/', $route, $vars ) ) {
			foreach ( $vars[1] as $var ) {
				$value = isset( $params[ $var ] ) ? (int) $params[ $var ] : 0;
				$route = str_replace( '<' . $var . '>', (string) $value, $route );
				unset( $params[ $var ] );
			}
		}
		$method  = (string) $tool['method'];
		$request = new WP_REST_Request( $method, '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . $route );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_body_params( $params );
		}
		$response = rest_do_request( $request );
		$error    = self::response_error( $response );
		if ( null !== $error ) {
			self::fail_with_detail( $error, $assoc );
			return;
		}
		$data = $response->get_data();
		WP_CLI::print_value( $data, array( 'format' => $format ) );
		$reason = is_array( $data ) && isset( $data['reason'] ) ? (string) $data['reason'] : '';
		if ( '' !== $reason && in_array( $reason, $failure, true ) ) {
			if ( 'json' === self::requested_format( $assoc ) ) {
				// The printed result already carries reason and per-item detail.
				WP_CLI::halt( 1 );
			}
			WP_CLI::error( sprintf( 'Not applied (reason: %s). See the items above.', $reason ) );
		}
	}

	/**
	 * Run an in-process MCP read tool as the --user after the same
	 * inputSchema validation MCP applies, and print its result.
	 *
	 * @param string $name   MCP tool name.
	 * @param array  $params Arguments.
	 * @param array  $assoc  Associative CLI arguments.
	 */
	private static function run_read_tool( $name, array $params, $assoc ) {
		self::require_user_context();
		$format = self::format( $assoc, array( 'json', 'yaml' ) );
		$schema = null;
		foreach ( AI_Site_Connector_MCP_Read_Tools::definitions() as $def ) {
			if ( $def['name'] === $name ) {
				$schema = $def['input_schema'];
			}
		}
		$errors = is_array( $schema ) ? AI_Site_Connector_MCP_Server::validate_arguments( $schema, $params ) : array( 'unknown tool' );
		if ( $errors ) {
			self::fail_with_detail( new WP_Error( 'rest_invalid_param', 'Invalid arguments: ' . implode( '; ', $errors ), array( 'status' => 400, 'details' => $errors ) ), $assoc );
			return;
		}
		try {
			$result = AI_Site_Connector_MCP_Read_Tools::call( $name, $params );
		} catch ( AI_Site_Connector_MCP_Tool_Error $e ) {
			$payload = $e->payload;
			$code    = isset( $payload['code'] ) ? (string) $payload['code'] : 'error';
			unset( $payload['code'], $payload['message'], $payload['canonical_code'] );
			self::fail_with_detail( new WP_Error( $code, $e->getMessage(), $payload ), $assoc );
			return;
		}
		if ( $result instanceof AI_Site_Connector_MCP_Paged_Result ) {
			$result = array(
				'items'      => $result->items,
				'pagination' => $result->pagination,
			);
		}
		WP_CLI::print_value( $result, array( 'format' => $format ) );
	}

	/**
	 * The catalog entry named $name, or null when it is not registered
	 * (ACF / WooCommerce inactive).
	 *
	 * @param string $name Catalog tool name.
	 * @return array|null
	 */
	private static function catalog_tool( $name ) {
		foreach ( AI_Site_Connector_REST_Controller::tools_catalog() as $tool ) {
			if ( $tool['name'] === $name ) {
				return $tool;
			}
		}
		return null;
	}

	/**
	 * The error of a failed rest_do_request() result, or null on success.
	 *
	 * @param WP_REST_Response|WP_Error $response Result.
	 * @return WP_Error|null
	 */
	private static function response_error( $response ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( $response->get_status() < 400 ) {
			return null;
		}
		$data   = $response->get_data();
		$code   = is_array( $data ) && isset( $data['code'] ) ? (string) $data['code'] : 'error';
		$detail = is_array( $data ) && isset( $data['data'] ) && is_array( $data['data'] ) ? $data['data'] : array();
		return new WP_Error(
			$code,
			is_array( $data ) && isset( $data['message'] ) ? (string) $data['message'] : 'Request failed.',
			array_merge( $detail, array( 'status' => (int) $response->get_status() ) )
		);
	}

	/**
	 * Exit 1 with "code: message {detail}" (or the JSON error document).
	 *
	 * @param WP_Error $error Error.
	 * @param array    $assoc Associative CLI arguments.
	 */
	private static function fail_with_detail( $error, $assoc ) {
		$data   = $error->get_error_data();
		$detail = is_array( $data ) ? array_diff_key( $data, array( 'status' => true ) ) : array();
		self::fail( $error, self::requested_format( $assoc ), $error->get_error_code() . ': ' . $error->get_error_message() . ( $detail ? ' ' . wp_json_encode( $detail ) : '' ) );
	}

	/**
	 * Whether a boolean --flag is on. WP-CLI passes a bare --flag as true,
	 * --no-flag as false and --flag=<value> as the string, so --apply=false
	 * must not count as set: false, 0, no, off and the empty string are
	 * off, anything else is on (R15API-02). Every boolean CLI flag goes
	 * through this one parser (R16API-03); do not test flags with empty()
	 * or WP_CLI\Utils\get_flag_value(), which read --flag=false as on.
	 *
	 * @param array  $assoc Associative CLI arguments.
	 * @param string $flag  Flag name without the leading dashes.
	 * @return bool
	 */
	private static function flag_true( $assoc, $flag ) {
		return isset( $assoc[ $flag ] ) && self::flag_value_true( $assoc[ $flag ] );
	}

	/**
	 * Whether one boolean flag value is on; see flag_true().
	 *
	 * @param mixed $value Flag value as WP-CLI passed it.
	 * @return bool
	 */
	private static function flag_value_true( $value ) {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( ! is_scalar( $value ) ) {
			return false;
		}
		return ! in_array( strtolower( trim( (string) $value ) ), array( '0', 'false', 'no', 'off', '' ), true );
	}

	/**
	 * Tool arguments from --flags: each field may be given as --field or
	 * --field-with-dashes. Integers must be digits; boolean flags are true
	 * unless given as false/0/no. Types come from the catalog tool's input
	 * schema when $tool is given, otherwise from the field name.
	 *
	 * @param array    $assoc  Associative CLI arguments.
	 * @param string[] $fields Argument names.
	 * @param string   $tool   Catalog tool name whose schema types the fields.
	 * @return array
	 */
	private static function flag_params( $assoc, array $fields, $tool = '' ) {
		$types = array();
		if ( '' !== $tool ) {
			$entry = self::catalog_tool( $tool );
			if ( null !== $entry && isset( $entry['input_schema']['properties'] ) && is_array( $entry['input_schema']['properties'] ) ) {
				foreach ( $entry['input_schema']['properties'] as $key => $prop ) {
					$types[ $key ] = isset( $prop['type'] ) ? $prop['type'] : 'string';
				}
			}
		}
		$out = array();
		foreach ( $fields as $field ) {
			$flag = str_replace( '_', '-', $field );
			if ( isset( $assoc[ $flag ] ) ) {
				$value = $assoc[ $flag ];
			} elseif ( isset( $assoc[ $field ] ) ) {
				$value = $assoc[ $field ];
			} else {
				continue;
			}
			$type = isset( $types[ $field ] ) ? $types[ $field ] : self::field_type( $field );
			if ( 'integer' === $type ) {
				$value = self::whole_number( $value, $flag );
			} elseif ( 'boolean' === $type ) {
				$value = self::flag_value_true( $value );
			} else {
				$value = is_bool( $value ) ? '' : (string) $value;
			}
			$out[ $field ] = $value;
		}
		return $out;
	}

	/**
	 * Whole number given for --$flag, or exit 1 (R58API-06): a cast would
	 * read abc as 0 and 1MB as 1. A wp-cli.yml default can arrive as an int.
	 *
	 * @param mixed  $value Raw flag value.
	 * @param string $flag  Flag name for the error.
	 * @return int
	 */
	private static function whole_number( $value, $flag ) {
		if ( ! ( is_int( $value ) && $value >= 0 ) && ! ( is_string( $value ) && ctype_digit( $value ) ) ) {
			WP_CLI::error( sprintf( '--%s must be a whole number.', $flag ) );
		}
		return (int) $value;
	}

	/**
	 * Integer flag, or its default when it was not given.
	 *
	 * @param array    $assoc         Associative CLI arguments.
	 * @param string   $flag          Flag name.
	 * @param int|null $default_value Value without the flag.
	 * @return int|null
	 */
	private static function int_flag( $assoc, $flag, $default_value ) {
		return isset( $assoc[ $flag ] ) ? self::whole_number( $assoc[ $flag ], $flag ) : $default_value;
	}

	/**
	 * Argument type of the MCP read tools' fields, by name.
	 *
	 * @param string $field Argument name.
	 * @return string integer|boolean|string
	 */
	private static function field_type( $field ) {
		if ( in_array( $field, array( 'menu_id', 'post_id', 'per_page', 'page', 'max_depth', 'limit', 'offset', 'after_id' ), true ) ) {
			return 'integer';
		}
		if ( 0 === strpos( $field, 'include_' ) || 'has_published_posts' === $field ) {
			return 'boolean';
		}
		return 'string';
	}

	/**
	 * A positive integer positional argument, or exit 1.
	 *
	 * @param array  $args  Positional arguments.
	 * @param int    $index Position.
	 * @param string $label Name for the error.
	 * @return int
	 */
	private static function positional_id( $args, $index, $label ) {
		$value = isset( $args[ $index ] ) ? (string) $args[ $index ] : '';
		if ( '' === $value || ! ctype_digit( $value ) || (int) $value < 1 ) {
			WP_CLI::error( sprintf( '<%s> must be a positive integer.', $label ) );
		}
		return (int) $value;
	}

	/**
	 * Decoded JSON array from the file (or STDIN, "-") named by --$flag.
	 *
	 * @param array  $assoc Associative CLI arguments.
	 * @param string $flag  Flag name.
	 * @return array
	 */
	private static function read_json_file( $assoc, $flag ) {
		if ( ! isset( $assoc[ $flag ] ) || '' === (string) $assoc[ $flag ] ) {
			WP_CLI::error( sprintf( '--%s is required.', $flag ) );
		}
		$path    = (string) $assoc[ $flag ];
		$decoded = json_decode( self::read_text_file( $path, '--' . $flag ), true );
		if ( ! is_array( $decoded ) ) {
			WP_CLI::error( sprintf( 'Cannot read a JSON array from --%s %s.', $flag, $path ) );
		}
		return $decoded;
	}

	/**
	 * Contents of a local file, or STDIN for "-"; exit 1 when unreadable.
	 *
	 * @param string $path  Path or "-".
	 * @param string $label Flag name for the error.
	 * @return string
	 */
	private static function read_text_file( $path, $label ) {
		$body = '-' === $path ? file_get_contents( 'php://stdin' ) : ( is_readable( $path ) ? file_get_contents( $path ) : false ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file or STDIN chosen by the operator.
		if ( false === $body ) {
			WP_CLI::error( sprintf( 'Cannot read %s %s.', $label, $path ) );
		}
		return (string) $body;
	}
}
