<?php
/**
 * Taxonomy and term lookups (API-24).
 *
 * Read-only. Lets an agent find the term IDs and slugs that content
 * updates accept ("terms": { taxonomy: [id|slug] }, existing terms only)
 * instead of guessing. Shared by REST (/taxonomies, /terms), MCP
 * (wp_list_taxonomies, wp_list_terms) and WP-CLI (taxonomies, terms).
 *
 * Listed taxonomies are the public or admin-visible ones (show_ui).
 * Terms of a taxonomy that is not public are listed only to users who may
 * assign or manage them.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Taxonomies {

	const MAX_LIMIT     = 500;
	const DEFAULT_LIMIT = 100;

	/**
	 * Taxonomies an agent may look up, keyed by name.
	 *
	 * @return WP_Taxonomy[]
	 */
	private static function visible() {
		$out = array();
		foreach ( get_taxonomies( array(), 'objects' ) as $name => $tax ) {
			if ( ! empty( $tax->public ) || ! empty( $tax->show_ui ) ) {
				$out[ $name ] = $tax;
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Whether the current user may list a taxonomy's terms: public ones, or
	 * ones the user may assign or manage.
	 *
	 * @param WP_Taxonomy $tax Taxonomy.
	 * @return bool
	 */
	private static function can_list( $tax ) {
		return ! empty( $tax->public ) || current_user_can( $tax->cap->assign_terms ) || current_user_can( $tax->cap->manage_terms );
	}

	/**
	 * List taxonomies.
	 *
	 * @param array<string,mixed> $args {
	 *   @type string $post_type Only taxonomies registered for this post type.
	 * }
	 * @return array{post_type: string, count: int, items: list<array{name: string, label: string, hierarchical: bool, public: bool, object_types: list<string>, rest_base: string, term_count: int, can_assign: bool}>}|WP_Error
	 */
	public static function list_taxonomies( $args = array() ) {
		$args = wp_parse_args( $args, array( 'post_type' => '' ) );
		$raw  = (string) $args['post_type'];
		// One value only, so it is passed as a single list entry: a comma
		// makes it an invalid key instead of a second post type (R60API-03).
		$keys = '' === $raw ? array() : AI_Site_Connector_Params::key_filter( 'post_type', array( $raw ) );
		if ( is_wp_error( $keys ) ) {
			return AI_Site_Connector_Params::invalid( 'post_type', 'post_type must be one valid post type key (letters, digits, _ and -).' );
		}
		$post_type = $keys ? $keys[0] : '';
		if ( '' !== $post_type && ! post_type_exists( $post_type ) ) {
			return AI_Site_Connector_Params::invalid( 'post_type', sprintf( 'Unknown post_type: %s.', $post_type ) );
		}
		$items = array();
		foreach ( self::visible() as $name => $tax ) {
			$types = array_values( (array) $tax->object_type );
			if ( '' !== $post_type && ! in_array( $post_type, $types, true ) ) {
				continue;
			}
			$count   = wp_count_terms(
				array(
					'taxonomy'   => $name,
					'hide_empty' => false,
				)
			);
			$items[] = array(
				'name'         => (string) $name,
				'label'        => (string) $tax->label,
				'hierarchical' => (bool) $tax->hierarchical,
				'public'       => (bool) $tax->public,
				'object_types' => $types,
				'rest_base'    => ! empty( $tax->show_in_rest ) ? (string) ( $tax->rest_base ? $tax->rest_base : $name ) : '',
				'term_count'   => is_wp_error( $count ) ? 0 : (int) $count,
				'can_assign'   => current_user_can( $tax->cap->assign_terms ),
			);
		}
		return array(
			'post_type' => $post_type,
			'count'     => count( $items ),
			'items'     => $items,
		);
	}

	/**
	 * List or look up terms of one taxonomy, ordered by term ID.
	 *
	 * @param array<string,mixed> $args {
	 *   @type string     $taxonomy   Required.
	 *   @type string     $search     Name/slug substring.
	 *   @type string|array $slug     Exact slug(s), comma-separated or list.
	 *   @type string|array $include  Term ID(s), comma-separated or list.
	 *   @type int        $parent     Direct children of this term ID; -1 (default) any.
	 *   @type bool       $hide_empty Default false.
	 *   @type int        $limit      1..500, default 100.
	 *   @type int        $offset     >= 0.
	 * }
	 * @return array{taxonomy: string, total: int, count: int, limit: int, offset: int, next_offset: int|null, items: list<array{id: int, name: string, slug: string, parent: int, count: int, description: string}>}|WP_Error
	 */
	public static function list_terms( $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'taxonomy'   => '',
				'search'     => '',
				'slug'       => '',
				'include'    => '',
				'parent'     => -1,
				'hide_empty' => false,
				'limit'      => self::DEFAULT_LIMIT,
				'offset'     => 0,
			)
		);
		$name    = sanitize_key( (string) $args['taxonomy'] );
		$visible = self::visible();
		if ( '' === $name || ! isset( $visible[ $name ] ) ) {
			// Name only taxonomies the caller may list (SEC2-23).
			$known = array_keys( array_filter( $visible, array( __CLASS__, 'can_list' ) ) );
			return AI_Site_Connector_Params::invalid( 'taxonomy', sprintf( 'Unknown taxonomy: %s. Known: %s.', $name, implode( ',', $known ) ) );
		}
		$tax = $visible[ $name ];
		if ( ! self::can_list( $tax ) ) {
			return new WP_Error( 'asc_forbidden_taxonomy', sprintf( 'You cannot list %s terms.', $name ), array( 'status' => 403 ) );
		}
		$limit  = (int) $args['limit'];
		$offset = (int) $args['offset'];
		if ( $limit < 1 || $limit > self::MAX_LIMIT ) {
			return AI_Site_Connector_Params::invalid( 'limit', sprintf( 'limit must be between 1 and %d.', self::MAX_LIMIT ) );
		}
		if ( $offset < 0 ) {
			return AI_Site_Connector_Params::invalid( 'offset', 'offset must be >= 0.' );
		}

		$query = array(
			'taxonomy'   => $name,
			'hide_empty' => wp_validate_boolean( $args['hide_empty'] ),
		);
		$search = trim( (string) $args['search'] );
		if ( '' !== $search ) {
			$query['search'] = $search;
		}
		$slugs = AI_Site_Connector_Params::slug_filter( 'slug', $args['slug'] );
		if ( is_wp_error( $slugs ) ) {
			return $slugs;
		}
		if ( $slugs ) {
			$query['slug'] = $slugs;
		}
		$ids = AI_Site_Connector_Params::id_filter( 'include', $args['include'] );
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}
		if ( $ids ) {
			$query['include'] = $ids;
		}
		$parent = (int) $args['parent'];
		// Every term of a flat taxonomy is top level, and core ignores number
		// and offset when parent is set on one, so parent=0 returned every
		// term on every page (R59API-01).
		if ( $parent > 0 || ( 0 === $parent && ! empty( $tax->hierarchical ) ) ) {
			$query['parent'] = $parent;
		}

		// On a hierarchical taxonomy core's hide_empty keeps an empty parent
		// that has a non-empty descendant, except for fields=count, which
		// counts only terms with posts of their own. Count the ids there, so
		// the total follows the same rule as the page (R62API-02).
		$count_ids = $query['hide_empty'] && ! empty( $tax->hierarchical );
		$total     = get_terms( array_merge( $query, array( 'fields' => $count_ids ? 'ids' : 'count' ) ) );
		if ( $count_ids && is_array( $total ) ) {
			$total = count( $total );
		}
		$terms = get_terms(
			array_merge(
				$query,
				array(
					'orderby' => 'term_id',
					'order'   => 'ASC',
					'number'  => $limit,
					'offset'  => $offset,
				)
			)
		);
		if ( is_wp_error( $terms ) ) {
			return $terms;
		}
		$items = array();
		foreach ( $terms as $term ) {
			$items[] = array(
				'id'          => (int) $term->term_id,
				'name'        => (string) $term->name,
				'slug'        => (string) $term->slug,
				'parent'      => (int) $term->parent,
				'count'       => (int) $term->count,
				'description' => (string) $term->description,
			);
		}
		$total = is_wp_error( $total ) ? count( $items ) : (int) $total;
		$next  = $offset + count( $items );
		return array(
			'taxonomy'    => $name,
			'total'       => $total,
			'count'       => count( $items ),
			'limit'       => $limit,
			'offset'      => $offset,
			'next_offset' => $next < $total && count( $items ) > 0 ? $next : null,
			'items'       => $items,
		);
	}

}
