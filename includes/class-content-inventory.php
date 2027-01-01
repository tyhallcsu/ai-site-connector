<?php
/**
 * Content inventory export (#63).
 *
 * Paginated, filterable inventory of posts, pages and custom post types with
 * taxonomy terms and SEO fields. Read-only. Shared by REST, MCP and WP-CLI.
 *
 * Items are returned only for posts the current user can `edit_post`;
 * others are counted in `omitted_forbidden` so pagination stays consistent.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Content_Inventory {

	const MAX_LIMIT     = 500;
	/** WP_Query variable carrying the keyset bound (PERF-10). */
	const AFTER_ID_VAR  = 'ai_site_connector_after_id';
	const DEFAULT_LIMIT = 100;

	/** Flattened CSV columns, in output order. */
	const CSV_COLUMNS = array(
		'id',
		'post_type',
		'title',
		'slug',
		'status',
		'author_id',
		'created_gmt',
		'modified_gmt',
		'permalink',
		'excerpt',
		'featured_image_id',
		'featured_image_url',
		'parent_id',
		'menu_order',
		'terms',
		'seo_plugin',
		'seo_title',
		'seo_description',
		'seo_canonical',
	);

	/**
	 * Post types the inventory may export: public or admin-visible, minus
	 * attachments (see the media tools) and internal types.
	 *
	 * @return string[]
	 */
	public static function allowed_post_types() {
		$types = get_post_types( array( 'show_ui' => true ), 'names' );
		unset( $types['attachment'], $types['wp_block'], $types['wp_template'], $types['wp_template_part'], $types['wp_navigation'], $types['wp_global_styles'] );
		$types = array_values( array_map( 'strval', $types ) );
		sort( $types );
		return $types;
	}

	/**
	 * Post types the guarded write tools (wp_update_content and friends)
	 * and the MCP core write proxies may change: the inventory list,
	 * REST-enabled and not declared non-public. Templates, global styles,
	 * navigation, reusable blocks and attachments never qualify
	 * (R5SEC-01).
	 *
	 * @return string[]
	 */
	public static function writable_post_types() {
		$out = array();
		foreach ( self::allowed_post_types() as $type ) {
			$obj = get_post_type_object( $type );
			if ( ! $obj ) {
				continue;
			}
			// WP_Post_Type always declares $public; a missing value is not
			// read as a refusal, but an explicit false is.
			$vars = get_object_vars( $obj );
			if ( empty( $vars['show_in_rest'] ) || ( array_key_exists( 'public', $vars ) && ! $vars['public'] ) ) {
				continue;
			}
			$out[] = $type;
		}
		return $out;
	}

	/**
	 * Author restriction for list queries: callers who cannot edit others'
	 * items of every requested type only see their own, so totals and counts
	 * never reveal other users' drafts or private posts.
	 *
	 * @param string[] $types Post types being queried.
	 * @return int[] Value for WP_Query `author__in` (empty = no restriction;
	 *               array( 0 ) matches nothing for an anonymous caller).
	 */
	public static function author_scope( array $types ) {
		foreach ( $types as $type ) {
			$obj = get_post_type_object( $type );
			if ( ! $obj || ! current_user_can( $obj->cap->edit_others_posts ) ) {
				return array( (int) get_current_user_id() );
			}
		}
		return array();
	}

	/**
	 * Run a WP_Query ordered by ID ASC, resuming after $after_id instead of
	 * skipping OFFSET rows when $after_id > 0 (keyset pagination, PERF-10):
	 * constant cost at any depth, and no rows skipped or repeated when posts
	 * are added or removed between pages. With after_id, found_posts counts
	 * the matching rows after it.
	 *
	 * Third-party query filters never reshape these service listings, so
	 * suppress_filters is always forced on here rather than at each caller.
	 *
	 * @param array $args     WP_Query arguments (must order by ID ASC).
	 * @param int   $after_id Resume after this ID; 0 uses $args as given.
	 * @return WP_Query|WP_Error
	 */
	public static function id_query( array $args, $after_id ) {
		$args['suppress_filters'] = true;
		$after_id                 = (int) $after_id;
		if ( $after_id <= 0 ) {
			return new WP_Query( $args );
		}
		unset( $args['offset'], $args['paged'] );
		$args[ self::AFTER_ID_VAR ] = $after_id;
		add_filter( 'posts_pre_query', array( __CLASS__, 'apply_after_id' ), 10, 2 );
		try {
			$query = new WP_Query( $args );
		} finally {
			remove_filter( 'posts_pre_query', array( __CLASS__, 'apply_after_id' ), 10 );
		}
		if ( $query->get( self::AFTER_ID_VAR . '_failed' ) ) {
			return new WP_Error( 'asc_keyset_unavailable', 'after_id pagination is unavailable on this site; use offset.', array( 'status' => 500 ) );
		}
		return $query;
	}

	/**
	 * posts_pre_query callback for id_query(). Runs even with
	 * suppress_filters (unlike posts_where), so the services keep ignoring
	 * third-party query filters. Adds "AND ID > n" to the request WordPress
	 * is about to run; a changed request also stops WordPress from
	 * rebuilding it for a split query.
	 *
	 * @param array|null    $posts Short-circuit result so far.
	 * @param WP_Query|mixed $query Query (filter input, checked at runtime).
	 * @return array|null
	 */
	public static function apply_after_id( $posts, $query ) {
		global $wpdb;
		$after = (int) $query->get( self::AFTER_ID_VAR );
		if ( null !== $posts || $after <= 0 ) {
			return $posts;
		}
		$count          = 0;
		$query->request = preg_replace( '/\bWHERE 1=1\b/', 'WHERE 1=1 AND ' . $wpdb->posts . '.ID > ' . $after, (string) $query->request, 1, $count );
		if ( 1 !== $count ) {
			// Never return an unrestricted page as if it were the next one.
			$query->set( self::AFTER_ID_VAR . '_failed', true );
			return array();
		}
		return null;
	}

	/**
	 * Validate after_id/offset together.
	 *
	 * @return true|WP_Error
	 */
	public static function check_after_id( $after_id, $offset ) {
		if ( (int) $after_id < 0 ) {
			return AI_Site_Connector_Params::invalid( 'after_id', 'after_id must be >= 0.' );
		}
		if ( (int) $after_id > 0 && (int) $offset > 0 ) {
			return AI_Site_Connector_Params::invalid( 'after_id', 'Use either after_id or offset, not both.' );
		}
		return true;
	}

	/**
	 * The after_id that continues a page, or null when nothing follows.
	 *
	 * @param WP_Post[] $posts Rows scanned on this page, ID ascending.
	 * @param bool      $more  Whether rows remain after them.
	 * @return int|null
	 */
	public static function next_after_id( array $posts, $more ) {
		if ( ! $more || empty( $posts ) ) {
			return null;
		}
		$last = end( $posts );
		return (int) $last->ID;
	}

	/**
	 * Parse a date/time input that must hold a full date (R61API-02).
	 *
	 * strtotime() alone reads a bare year such as 2026 as 20:26 today. The
	 * format check is the audit log's, without its "24h" shorthand.
	 *
	 * @param string $value Y-m-d with an optional time and offset; UTC without one.
	 * @return string|null 'Y-m-d H:i:s' in UTC, or null when invalid.
	 */
	public static function parse_full_date( $value ) {
		$value = trim( (string) $value );
		// checkdate(): strtotime() rolls 2026-02-31 over to March.
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})/', $value, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return null;
		}
		return AI_Site_Connector_Audit_Log::parse_time_filter( $value );
	}

	/**
	 * Run the inventory query.
	 *
	 * @param array $args {
	 *   @type string|string[] $post_type       Default: all allowed types.
	 *   @type string|string[] $status          Default 'any' (excludes trash/auto-draft).
	 *   @type string          $modified_after  ISO-8601 / MySQL datetime, UTC, exclusive.
	 *   @type string          $modified_before ISO-8601 / MySQL datetime, UTC, exclusive.
	 *   @type int             $limit           1..500, default 100.
	 *   @type int             $offset          >= 0.
	 *   @type bool            $include_terms   Default true.
	 *   @type bool            $include_seo     Default true.
	 * }
	 * @return array|WP_Error
	 */
	public static function query( $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'post_type'       => array(),
				'status'          => 'any',
				'modified_after'  => '',
				'modified_before' => '',
				'limit'           => self::DEFAULT_LIMIT,
				'offset'          => 0,
				'after_id'        => 0,
				'include_terms'   => true,
				'include_seo'     => true,
			)
		);

		$allowed = self::allowed_post_types();
		$types   = AI_Site_Connector_Params::key_filter( 'post_type', $args['post_type'] );
		if ( is_wp_error( $types ) ) {
			return $types;
		}
		if ( empty( $types ) ) {
			$types = $allowed;
		}
		$bad = array_diff( $types, $allowed );
		if ( ! empty( $bad ) ) {
			return AI_Site_Connector_Params::invalid( 'post_type', sprintf( 'Unsupported post_type: %s. Allowed: %s.', implode( ',', $bad ), implode( ',', $allowed ) ) );
		}

		$statuses = AI_Site_Connector_Params::key_filter( 'status', $args['status'] );
		if ( is_wp_error( $statuses ) ) {
			return $statuses;
		}
		if ( empty( $statuses ) || array( 'any' ) === $statuses ) {
			$statuses = 'any';
		} else {
			$valid = array_keys( get_post_stati() );
			$bad   = array_diff( $statuses, $valid );
			if ( ! empty( $bad ) ) {
				return AI_Site_Connector_Params::invalid( 'status', sprintf( 'Unsupported status: %s.', implode( ',', $bad ) ) );
			}
		}

		$limit  = (int) $args['limit'];
		$offset = (int) $args['offset'];
		if ( $limit < 1 || $limit > self::MAX_LIMIT ) {
			return AI_Site_Connector_Params::invalid( 'limit', sprintf( 'limit must be between 1 and %d.', self::MAX_LIMIT ) );
		}
		if ( $offset < 0 ) {
			return AI_Site_Connector_Params::invalid( 'offset', 'offset must be >= 0.' );
		}
		$after_id = (int) $args['after_id'];
		$keyset   = self::check_after_id( $after_id, $offset );
		if ( is_wp_error( $keyset ) ) {
			return $keyset;
		}

		$date_query = array();
		foreach ( array(
			'modified_after'  => 'after',
			'modified_before' => 'before',
		) as $key => $op ) {
			$raw = trim( (string) $args[ $key ] );
			if ( '' === $raw ) {
				continue;
			}
			$gmt = self::parse_full_date( $raw );
			if ( null === $gmt ) {
				return AI_Site_Connector_Params::invalid( $key, sprintf( '%s must be a full date (YYYY-MM-DD) with an optional time, for example 2026-01-31T14:00:00Z.', $key ) );
			}
			// Filter on the local column: WordPress leaves post_modified_gmt
			// as 0000-00-00 on never-published drafts, so the GMT column
			// would misplace them.
			$date_query[] = array(
				'column'    => 'post_modified',
				$op         => get_date_from_gmt( $gmt ),
				'inclusive' => false,
			);
		}

		$include_terms = rest_sanitize_boolean( $args['include_terms'] );
		$include_seo   = rest_sanitize_boolean( $args['include_seo'] );

		$query = self::id_query(
			array(
				'author__in'             => self::author_scope( $types ),
				'post_type'              => $types,
				'post_status'            => $statuses,
				'posts_per_page'         => $limit,
				'offset'                 => $offset,
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'date_query'             => $date_query,
				'ignore_sticky_posts'    => true,
				'no_found_rows'          => false,
				'update_post_meta_cache' => true,
				'update_post_term_cache' => $include_terms,
			),
			$after_id
		);
		if ( is_wp_error( $query ) ) {
			return $query;
		}

		// Featured images need post meta even when SEO is omitted. Prime their
		// attachment objects and meta once instead of fetching each row lazily.
		update_post_thumbnail_cache( $query );

		$seo_plugin = $include_seo ? AI_Site_Connector_SEO::detect_seo_plugin() : '';
		// R57QA-01: one AIOSEO table check and one row query for the whole page.
		$aioseo_rows = 'aioseo' === $seo_plugin ? AI_Site_Connector_SEO::aioseo_rows( wp_list_pluck( $query->posts, 'ID' ) ) : null;
		$items       = array();
		$omitted     = 0;
		foreach ( $query->posts as $post ) {
			if ( ! current_user_can( 'edit_post', $post->ID ) ) {
				++$omitted;
				continue;
			}
			$items[] = self::item( $post, $include_terms, $include_seo, $aioseo_rows );
		}

		$scanned = count( $query->posts );
		// With after_id, found_posts counts only the rows after it.
		$total = (int) $query->found_posts;
		$more  = $after_id > 0 ? $scanned < $total : $offset + $scanned < $total;

		return array(
			'generated_at'      => gmdate( 'c' ),
			'site_url'          => home_url(),
			'filters'           => array(
				'post_type'       => $types,
				'status'          => 'any' === $statuses ? array( 'any' ) : $statuses,
				'modified_after'  => (string) $args['modified_after'],
				'modified_before' => (string) $args['modified_before'],
			),
			'seo_plugin'        => $seo_plugin,
			'total'             => $total,
			'count'             => count( $items ),
			'omitted_forbidden' => $omitted,
			'limit'             => $limit,
			'offset'            => $offset,
			'next_offset'       => $more && 0 === $after_id ? $offset + $scanned : null,
			'after_id'          => $after_id,
			'next_after_id'     => self::next_after_id( $query->posts, $more ),
			'items'             => $items,
		);
	}

	/**
	 * One inventory row.
	 *
	 * @param WP_Post    $post          Post.
	 * @param bool       $include_terms Add terms.
	 * @param bool       $include_seo   Add SEO fields.
	 * @param array|null $aioseo_rows   AIOSEO rows preloaded for the page, or null.
	 * @return array
	 */
	private static function item( WP_Post $post, $include_terms, $include_seo, $aioseo_rows = null ) {
		$thumb_id = (int) get_post_thumbnail_id( $post->ID );
		$row      = array(
			'id'             => (int) $post->ID,
			'post_type'      => (string) $post->post_type,
			'title'          => (string) $post->post_title,
			'slug'           => (string) $post->post_name,
			'status'         => (string) $post->post_status,
			'author_id'      => (int) $post->post_author,
			'created_gmt'    => self::gmt( $post->post_date_gmt, $post->post_date ),
			'modified_gmt'   => self::gmt( $post->post_modified_gmt, $post->post_modified ),
			'permalink'      => (string) get_permalink( $post ),
			'excerpt'        => (string) $post->post_excerpt,
			'featured_image' => array(
				'id'  => $thumb_id,
				'url' => $thumb_id ? (string) wp_get_attachment_url( $thumb_id ) : '',
			),
			'parent_id'          => (int) $post->post_parent,
			'menu_order'         => (int) $post->menu_order,
			'password_protected' => '' !== (string) $post->post_password,
		);

		if ( $include_terms ) {
			$terms = array();
			foreach ( get_object_taxonomies( $post->post_type, 'names' ) as $tax ) {
				if ( 'post_format' === $tax && ! current_theme_supports( 'post-formats' ) ) {
					continue;
				}
				$list = get_the_terms( $post, $tax );
				if ( ! is_array( $list ) ) {
					continue;
				}
				$out = array();
				foreach ( $list as $term ) {
					$out[] = array(
						'id'   => (int) $term->term_id,
						'slug' => (string) $term->slug,
						'name' => (string) $term->name,
					);
				}
				usort(
					$out,
					static function ( $a, $b ) {
						return $a['id'] - $b['id'];
					}
				);
				$terms[ $tax ] = $out;
			}
			ksort( $terms );
			$row['terms'] = (object) $terms;
		}

		if ( $include_seo ) {
			$seo        = AI_Site_Connector_SEO::get_seo_meta( $post->ID, $aioseo_rows );
			$row['seo'] = array(
				'title'       => $seo['fields']['title'],
				'description' => $seo['fields']['description'],
				'canonical'   => $seo['fields']['canonical'],
				'noindex'     => '1' === $seo['fields']['noindex'],
			);
		}

		return $row;
	}

	/**
	 * GMT timestamp, derived from the local column when WordPress stored the
	 * zero date (unpublished drafts).
	 */
	private static function gmt( $gmt, $local ) {
		$gmt = (string) $gmt;
		if ( '' === $gmt || '0000-00-00 00:00:00' === $gmt ) {
			return get_gmt_from_date( (string) $local );
		}
		return $gmt;
	}

	/**
	 * Flatten inventory items into CSV text (RFC 4180, formula-injection safe).
	 *
	 * @param array  $items      Items from query().
	 * @param string $seo_plugin Detected SEO plugin, repeated per row.
	 * @return string
	 */
	public static function to_csv( array $items, $seo_plugin = '' ) {
		$lines = array( self::csv_line( self::CSV_COLUMNS ) );
		foreach ( $items as $item ) {
			$terms = array();
			foreach ( isset( $item['terms'] ) ? (array) $item['terms'] : array() as $tax => $list ) {
				foreach ( $list as $t ) {
					$terms[] = $tax . ':' . $t['slug'];
				}
			}
			$lines[] = self::csv_line(
				array(
					$item['id'],
					$item['post_type'],
					$item['title'],
					$item['slug'],
					$item['status'],
					$item['author_id'],
					$item['created_gmt'],
					$item['modified_gmt'],
					$item['permalink'],
					$item['excerpt'],
					$item['featured_image']['id'],
					$item['featured_image']['url'],
					$item['parent_id'],
					$item['menu_order'],
					implode( '|', $terms ),
					$seo_plugin,
					isset( $item['seo'] ) ? $item['seo']['title'] : '',
					isset( $item['seo'] ) ? $item['seo']['description'] : '',
					isset( $item['seo'] ) ? $item['seo']['canonical'] : '',
				)
			);
		}
		return implode( "\r\n", $lines ) . "\r\n";
	}

	/**
	 * One CSV cell made safe to open in a spreadsheet: a value that starts
	 * with a formula trigger (=, +, -, @, also after leading whitespace or
	 * control characters, or a leading tab/CR/LF) gets a ' prefix so it is
	 * shown as text, not run as a formula. Shared by every CSV the plugin
	 * writes outside the audit log: content-inventory and the WP-CLI
	 * --format=csv commands (R19SEC-01).
	 *
	 * @param mixed $value Cell value.
	 * @return string
	 */
	public static function csv_safe_cell( $value ) {
		$value = (string) $value;
		return preg_match( '/^[\x00-\x20]*[=+@-]|^[\t\r\n]/', $value ) ? "'" . $value : $value;
	}

	/**
	 * One CSV line of formula-neutralised, quoted cells.
	 *
	 * @param array $cells Cell values.
	 * @return string
	 */
	public static function csv_line( array $cells ) {
		$out = array();
		foreach ( $cells as $cell ) {
			$out[] = '"' . str_replace( '"', '""', self::csv_safe_cell( $cell ) ) . '"';
		}
		return implode( ',', $out );
	}

}
