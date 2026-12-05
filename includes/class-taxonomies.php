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
	 * List taxonomies.
	 *
	 * @param array $args {
	 *   @type string $post_type Only taxonomies registered for this post type.
	 * }
	 * @return array|WP_Error
	 */
	public static function list_taxonomies( $args = array() ) {
		$args      = wp_parse_args( $args, array( 'post_type' => '' ) );
		$post_type = sanitize_key( (string) $args['post_type'] );
		if ( '' !== $post_type && ! post_type_exists( $post_type ) ) {
			return self::invalid( 'post_type', sprintf( 'Unknown post_type: %s.', $post_type ) );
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
	 * @param array $args {
	 *   @type string     $taxonomy   Required.
	 *   @type string     $search     Name/slug substring.
	 *   @type string|array $slug     Exact slug(s), comma-separated or list.
	 *   @type string|array $include  Term ID(s), comma-separated or list.
	 *   @type int        $parent     Direct children of this term ID; -1 (default) any.
	 *   @type bool       $hide_empty Default false.
	 *   @type int        $limit      1..500, default 100.
	 *   @type int        $offset     >= 0.
	 * }
	 * @return array|WP_Error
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
			return self::invalid( 'taxonomy', sprintf( 'Unknown taxonomy: %s. Known: %s.', $name, implode( ',', array_keys( $visible ) ) ) );
		}
		$tax = $visible[ $name ];
		if ( empty( $tax->public ) && ! current_user_can( $tax->cap->assign_terms ) && ! current_user_can( $tax->cap->manage_terms ) ) {
			return new WP_Error( 'asc_forbidden_taxonomy', sprintf( 'You cannot list %s terms.', $name ), array( 'status' => 403 ) );
		}
		$limit  = (int) $args['limit'];
		$offset = (int) $args['offset'];
		if ( $limit < 1 || $limit > self::MAX_LIMIT ) {
			return self::invalid( 'limit', sprintf( 'limit must be between 1 and %d.', self::MAX_LIMIT ) );
		}
		if ( $offset < 0 ) {
			return self::invalid( 'offset', 'offset must be >= 0.' );
		}

		$query = array(
			'taxonomy'   => $name,
			'hide_empty' => rest_sanitize_boolean( $args['hide_empty'] ),
		);
		$search = trim( (string) $args['search'] );
		if ( '' !== $search ) {
			$query['search'] = $search;
		}
		$slugs = array_values( array_filter( array_map( 'sanitize_title', self::list_arg( $args['slug'] ) ) ) );
		if ( $slugs ) {
			$query['slug'] = $slugs;
		}
		$ids = array_values( array_filter( array_map( 'absint', self::list_arg( $args['include'] ) ) ) );
		if ( $ids ) {
			$query['include'] = $ids;
		}
		if ( (int) $args['parent'] >= 0 ) {
			$query['parent'] = (int) $args['parent'];
		}

		$total = get_terms( array_merge( $query, array( 'fields' => 'count' ) ) );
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

	/**
	 * @param mixed $value Comma-separated string or list.
	 * @return string[]
	 */
	private static function list_arg( $value ) {
		if ( is_array( $value ) ) {
			$parts = $value;
		} else {
			$parts = explode( ',', (string) $value );
		}
		return array_values(
			array_filter(
				array_map( 'trim', array_map( 'strval', $parts ) ),
				static function ( $part ) {
					return '' !== $part;
				}
			)
		);
	}

	private static function invalid( $param, $message ) {
		return new WP_Error(
			'asc_invalid_param',
			$message,
			array(
				'status' => 400,
				'param'  => $param,
			)
		);
	}
}
