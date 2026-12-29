<?php
/**
 * Read-only views of third-party content (API-26): Advanced Custom Fields
 * values of a post, and WooCommerce products. Each tool exists only while
 * its plugin is active (see AI_Site_Connector_Extension_Tools::catalog()).
 *
 * Nothing here writes. ACF password fields are never returned; draft,
 * pending and private products need the matching edit capability.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Integrations {

	const PRODUCT_MAX_LIMIT     = 100;
	const PRODUCT_DEFAULT_LIMIT = 20;
	const PRODUCT_STATUSES      = array( 'publish', 'draft', 'pending', 'private', 'any' );
	const PRODUCT_SCOPE_VAR     = 'ai_site_connector_product_scope'; // WP_Query var marking the scoped product query.
	const MAX_STRING            = 20000; // Longer field values are truncated.
	const MAX_FIELDS            = 200;
	/** Keys dropped from any value (ACF user fields can return whole user rows). */
	const SENSITIVE_KEYS = array( 'user_pass', 'user_email', 'user_activation_key', 'user_registered' );

	/**
	 * Whether Advanced Custom Fields (free or Pro) is active.
	 *
	 * @return bool
	 */
	public static function acf_active() {
		/**
		 * Whether the ACF read tool is offered.
		 *
		 * @param bool $active Default: ACF's get_field_objects() exists.
		 */
		return (bool) apply_filters( 'ai_site_connector_acf_active', function_exists( 'get_field_objects' ) );
	}

	/**
	 * Whether WooCommerce is active.
	 *
	 * @return bool
	 */
	public static function woocommerce_active() {
		/**
		 * Whether the WooCommerce product read tool is offered.
		 *
		 * @param bool $active Default: wc_get_products() exists.
		 */
		return (bool) apply_filters( 'ai_site_connector_woocommerce_active', function_exists( 'wc_get_products' ) );
	}

	/**
	 * ACF field values of one post the caller can edit.
	 *
	 * @param int  $post_id Post ID.
	 * @param bool $format  ACF-formatted values (true) or raw stored values.
	 * @return array|WP_Error
	 */
	public static function acf_fields( $post_id, $format = true ) {
		if ( ! self::acf_active() || ! function_exists( 'get_field_objects' ) ) {
			return self::error( 'asc_acf_inactive', 'Advanced Custom Fields is not active on this site.', 404 );
		}
		$post = get_post( (int) $post_id );
		// R18SEC-01: same allowlist and same reply as an unknown id.
		if ( ! $post || ! in_array( $post->post_type, AI_Site_Connector_Content_Inventory::allowed_post_types(), true ) ) {
			return self::error( 'rest_post_invalid_id', 'Post not found.', 404 );
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return self::error( 'rest_forbidden', 'You do not have permission to read this post.', 403 );
		}
		$objects = get_field_objects( $post->ID, (bool) $format );
		$fields  = array();
		foreach ( is_array( $objects ) ? $objects : array() as $object ) {
			if ( count( $fields ) >= self::MAX_FIELDS ) {
				break;
			}
			if ( is_array( $object ) ) {
				$fields[] = self::field_row( $object );
			}
		}
		return array(
			'post_id'   => (int) $post->ID,
			'post_type' => (string) $post->post_type,
			'formatted' => (bool) $format,
			'count'     => count( $fields ),
			'fields'    => $fields,
		);
	}

	/**
	 * One ACF field: name, label, type, key and its value with every
	 * password (sub) field removed.
	 *
	 * @param array $object ACF field object (with value).
	 * @return array
	 */
	public static function field_row( array $object ) {
		$type   = isset( $object['type'] ) ? (string) $object['type'] : '';
		$secret = self::password_names( array( $object ) );
		$value  = array_key_exists( 'value', $object ) ? $object['value'] : null;
		$row    = array(
			'name'  => isset( $object['name'] ) ? (string) $object['name'] : '',
			'label' => isset( $object['label'] ) ? (string) $object['label'] : '',
			'type'  => $type,
			'key'   => isset( $object['key'] ) ? (string) $object['key'] : '',
		);
		if ( 'password' === $type ) {
			$row['value']    = null;
			$row['redacted'] = true;
			return $row;
		}
		$row['value'] = self::scrub( $value, $secret );
		if ( $secret && in_array( $type, array( 'group', 'repeater', 'flexible_content', 'clone' ), true ) ) {
			$row['redacted_subfields'] = array_values( array_unique( $secret ) );
		}
		return $row;
	}

	/**
	 * Names and keys of every password field below a field list.
	 *
	 * @param array $fields ACF field definitions.
	 * @return string[]
	 */
	private static function password_names( array $fields ) {
		$out = array();
		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			if ( isset( $field['type'] ) && 'password' === $field['type'] ) {
				foreach ( array( 'name', 'key' ) as $k ) {
					if ( ! empty( $field[ $k ] ) ) {
						$out[] = (string) $field[ $k ];
					}
				}
			}
			if ( ! empty( $field['sub_fields'] ) && is_array( $field['sub_fields'] ) ) {
				$out = array_merge( $out, self::password_names( $field['sub_fields'] ) );
			}
			if ( ! empty( $field['layouts'] ) && is_array( $field['layouts'] ) ) {
				$out = array_merge( $out, self::password_names( $field['layouts'] ) );
			}
		}
		return $out;
	}

	/**
	 * Drop password sub-field values and bound long strings.
	 *
	 * @param mixed    $value  Field value.
	 * @param string[] $secret Password field names/keys.
	 * @return mixed
	 */
	private static function scrub( $value, array $secret ) {
		if ( is_string( $value ) ) {
			return self::bounded( $value );
		}
		if ( is_object( $value ) ) {
			// WP_Post / WP_Term / WP_User objects from relational fields.
			if ( $value instanceof WP_Post ) {
				return array(
					'id'    => (int) $value->ID,
					'type'  => (string) $value->post_type,
					'title' => (string) $value->post_title,
				);
			}
			if ( $value instanceof WP_Term ) {
				return array(
					'id'       => (int) $value->term_id,
					'taxonomy' => (string) $value->taxonomy,
					'name'     => (string) $value->name,
				);
			}
			if ( $value instanceof WP_User ) {
				return array( 'id' => (int) $value->ID );
			}
			return null;
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$out = array();
		foreach ( $value as $k => $v ) {
			if ( is_string( $k ) && ( in_array( $k, $secret, true ) || in_array( $k, self::SENSITIVE_KEYS, true ) ) ) {
				continue;
			}
			$out[ $k ] = self::scrub( $v, $secret );
		}
		return $out;
	}

	/**
	 * WooCommerce products, ordered by ID.
	 *
	 * Unpublished products are listed only where the caller may read them
	 * (own rows; others' drafts with edit_others_products, scheduled rows
	 * also with edit_published_products; others' private rows with
	 * read_private_products). That rule is applied in the query,
	 * not after it, so total, total_pages and has_more count only rows the
	 * caller can page through (R5API-19, as R5API-01 did for /posts).
	 *
	 * @param array $args { limit, page, status, search, sku, category, include, include_description }.
	 * @return array|WP_Error
	 */
	public static function products( array $args ) {
		if ( ! self::woocommerce_active() || ! function_exists( 'wc_get_products' ) ) {
			return self::error( 'asc_woocommerce_inactive', 'WooCommerce is not active on this site.', 404 );
		}
		$limit  = isset( $args['limit'] ) ? (int) $args['limit'] : self::PRODUCT_DEFAULT_LIMIT;
		$limit  = max( 1, min( self::PRODUCT_MAX_LIMIT, $limit ? $limit : self::PRODUCT_DEFAULT_LIMIT ) );
		$page   = max( 1, isset( $args['page'] ) ? (int) $args['page'] : 1 );
		if ( $page > AI_Site_Connector_Paging::max_page( $limit ) ) {
			// R55API-01: (page - 1) * limit would overflow into a wrapped offset.
			return self::error( 'rest_invalid_param', sprintf( 'page must be <= %d at %d items per page.', AI_Site_Connector_Paging::max_page( $limit ), $limit ), 400 );
		}
		$status = isset( $args['status'] ) && '' !== (string) $args['status'] ? (string) $args['status'] : 'publish';
		if ( ! in_array( $status, self::PRODUCT_STATUSES, true ) ) {
			return self::error( 'rest_invalid_param', sprintf( 'status must be one of: %s.', implode( ', ', self::PRODUCT_STATUSES ) ), 400 );
		}
		if ( 'publish' !== $status && ! current_user_can( 'edit_products' ) && ! current_user_can( 'edit_others_posts' ) ) {
			return self::error( 'rest_forbidden', 'Only users who can edit products may list unpublished products.', 403 );
		}
		$query = array(
			'limit'    => $limit,
			'page'     => $page,
			'status'   => 'any' === $status ? array( 'publish', 'draft', 'pending', 'private', 'future' ) : $status,
			'orderby'  => 'ID',
			'order'    => 'ASC',
			'paginate' => true,
			'return'   => 'objects',
		);
		// R58API-05: "0" is a valid search and SKU, so no empty() here.
		if ( isset( $args['search'] ) && '' !== (string) $args['search'] ) {
			$query['s'] = (string) $args['search'];
		}
		if ( isset( $args['sku'] ) && '' !== (string) $args['sku'] ) {
			// WooCommerce drops a falsy SKU itself. The trailing space gets "0"
			// past that check, and WP_Meta_Query trims it before matching.
			$query['sku'] = '0' === (string) $args['sku'] ? '0 ' : (string) $args['sku'];
		}
		// R57API-02: an invalid filter is refused, never dropped. An empty
		// list would reach wc_get_products() as "no filter".
		$categories = AI_Site_Connector_Params::slug_filter( 'category', isset( $args['category'] ) ? $args['category'] : '' );
		if ( is_wp_error( $categories ) ) {
			return $categories;
		}
		if ( $categories ) {
			$query['category'] = $categories;
		}
		$ids = AI_Site_Connector_Params::id_filter( 'include', isset( $args['include'] ) ? $args['include'] : '' );
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}
		if ( $ids ) {
			$query['include'] = $ids;
		}
		$scope = self::product_read_scope( (array) $query['status'] );
		if ( $scope ) {
			$query[ self::PRODUCT_SCOPE_VAR ] = $scope;
			add_filter( 'posts_where', array( __CLASS__, 'scope_product_where' ), 10, 2 );
		}
		try {
			$found = wc_get_products( $query );
		} finally {
			if ( $scope ) {
				remove_filter( 'posts_where', array( __CLASS__, 'scope_product_where' ), 10 );
			}
		}
		$list  = is_object( $found ) && isset( $found->products ) ? (array) $found->products : ( is_array( $found ) ? $found : array() );
		$total = is_object( $found ) && isset( $found->total ) ? (int) $found->total : count( $list );
		$pages = is_object( $found ) && isset( $found->max_num_pages ) ? (int) $found->max_num_pages : 1;
		$items = array();
		foreach ( $list as $product ) {
			if ( ! is_object( $product ) || ! method_exists( $product, 'get_id' ) ) {
				continue;
			}
			$id = (int) $product->get_id();
			// Belt and braces: map_meta_cap filters may deny more than the query does.
			if ( 'publish' !== $product->get_status() && ! current_user_can( 'read_post', $id ) ) {
				continue;
			}
			$items[] = self::product_row( $product, ! empty( $args['include_description'] ) );
		}
		return array(
			'items'       => $items,
			'total'       => $total,
			'total_pages' => $pages,
			'page'        => $page,
			'per_page'    => $limit,
			'has_more'    => $page < $pages,
			'next_page'   => $page < $pages ? $page + 1 : null,
		);
	}

	/**
	 * Which product rows the current caller may read, for the query.
	 *
	 * @param string[] $statuses Statuses being listed.
	 * @return array|null Null when every listed row is readable; otherwise
	 *                    { user: int, others: string[] } where others are the
	 *                    statuses readable on other authors' products.
	 */
	public static function product_read_scope( array $statuses ) {
		$unpublished = array_values( array_diff( $statuses, array( 'publish' ) ) );
		if ( ! $unpublished ) {
			return null;
		}
		$obj          = function_exists( 'get_post_type_object' ) ? get_post_type_object( 'product' ) : null;
		$edit_others  = $obj && isset( $obj->cap->edit_others_posts ) ? (string) $obj->cap->edit_others_posts : 'edit_others_products';
		$read_private = $obj && isset( $obj->cap->read_private_posts ) ? (string) $obj->cap->read_private_posts : 'read_private_products';
		$edit_pub     = $obj && isset( $obj->cap->edit_published_posts ) ? (string) $obj->cap->edit_published_posts : 'edit_published_products';
		$others       = in_array( 'publish', $statuses, true ) ? array( 'publish' ) : array();
		foreach ( $unpublished as $status ) {
			if ( 'private' === $status ) {
				$ok = current_user_can( $read_private );
			} else {
				// map_meta_cap: reading another author's scheduled row also needs edit_published.
				$ok = current_user_can( $edit_others ) && ( 'future' !== $status || current_user_can( $edit_pub ) );
			}
			if ( $ok ) {
				$others[] = $status;
			}
		}
		if ( count( $others ) === count( $statuses ) ) {
			return null;
		}
		return array(
			'user'   => (int) get_current_user_id(),
			'others' => $others,
		);
	}

	/**
	 * posts_where filter: restrict the marked product query to rows the
	 * caller may read (see product_read_scope()). Other queries are untouched.
	 *
	 * @param string $where SQL WHERE clause.
	 * @param object $query WP_Query.
	 * @return string
	 */
	public static function scope_product_where( $where, $query = null ) {
		if ( ! is_object( $query ) || ! method_exists( $query, 'get' ) ) {
			return $where;
		}
		$scope = $query->get( self::PRODUCT_SCOPE_VAR );
		if ( ! is_array( $scope ) || ! isset( $scope['user'], $scope['others'] ) || ! is_array( $scope['others'] ) ) {
			return $where;
		}
		global $wpdb;
		$own = $wpdb->prepare( "{$wpdb->posts}.post_author = %d", (int) $scope['user'] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		if ( ! $scope['others'] ) {
			return $where . ' AND ' . $own;
		}
		$in = implode( ', ', array_fill( 0, count( $scope['others'] ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name and generated placeholders only.
		$others = $wpdb->prepare( "{$wpdb->posts}.post_status IN ( {$in} )", array_map( 'strval', $scope['others'] ) );
		return $where . ' AND ( ' . $others . ' OR ' . $own . ' )';
	}

	/**
	 * One product as plain data.
	 *
	 * @param object $product        WC_Product.
	 * @param bool   $description    Include the long description.
	 * @return array
	 */
	public static function product_row( $product, $description = false ) {
		$id   = (int) $product->get_id();
		$row  = array(
			'id'                => $id,
			'name'              => (string) $product->get_name(),
			'slug'              => (string) $product->get_slug(),
			'type'              => (string) $product->get_type(),
			'status'            => (string) $product->get_status(),
			'sku'               => (string) $product->get_sku(),
			'price'             => (string) $product->get_price(),
			'regular_price'     => (string) $product->get_regular_price(),
			'sale_price'        => (string) $product->get_sale_price(),
			'on_sale'           => (bool) $product->is_on_sale(),
			'stock_status'      => (string) $product->get_stock_status(),
			'manage_stock'      => (bool) $product->get_manage_stock(),
			'stock_quantity'    => null === $product->get_stock_quantity() ? null : (int) $product->get_stock_quantity(),
			'parent_id'         => (int) $product->get_parent_id(),
			'permalink'         => (string) get_permalink( $id ),
			'short_description' => self::bounded( (string) $product->get_short_description() ),
			'image_id'          => (int) $product->get_image_id(),
			'gallery_image_ids' => array_map( 'intval', (array) $product->get_gallery_image_ids() ),
			'categories'        => self::terms( $id, 'product_cat' ),
			'tags'              => self::terms( $id, 'product_tag' ),
			'attributes'        => array(),
			'variation_ids'     => array_map( 'intval', (array) $product->get_children() ),
			'modified_gmt'      => '',
		);
		$modified = $product->get_date_modified();
		if ( is_object( $modified ) && method_exists( $modified, 'getTimestamp' ) ) {
			$row['modified_gmt'] = gmdate( 'Y-m-d H:i:s', (int) $modified->getTimestamp() );
		}
		foreach ( (array) $product->get_attributes() as $name => $attribute ) {
			if ( is_object( $attribute ) && method_exists( $attribute, 'get_options' ) ) {
				$row['attributes'][] = array(
					'name'      => (string) ( method_exists( $attribute, 'get_name' ) ? $attribute->get_name() : $name ),
					'options'   => array_map( 'strval', (array) $attribute->get_options() ),
					'variation' => method_exists( $attribute, 'get_variation' ) ? (bool) $attribute->get_variation() : false,
				);
			} elseif ( is_scalar( $attribute ) ) {
				$row['attributes'][] = array(
					'name'    => (string) $name,
					'options' => array( (string) $attribute ),
				);
			}
		}
		if ( $description ) {
			$row['description'] = self::bounded( (string) $product->get_description() );
		}
		return $row;
	}

	/**
	 * @param int    $post_id  Post ID.
	 * @param string $taxonomy Taxonomy.
	 * @return array[]
	 */
	private static function terms( $post_id, $taxonomy ) {
		$terms = get_the_terms( $post_id, $taxonomy );
		$out   = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$out[] = array(
				'id'   => (int) $term->term_id,
				'name' => (string) $term->name,
				'slug' => (string) $term->slug,
			);
		}
		return $out;
	}

	/**
	 * Bound a string to MAX_STRING bytes without splitting a UTF-8 character
	 * (a byte substr() can leave a partial sequence that breaks JSON output).
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function bounded( $text ) {
		if ( strlen( $text ) <= self::MAX_STRING ) {
			return $text;
		}
		if ( function_exists( 'mb_strcut' ) ) {
			return mb_strcut( $text, 0, self::MAX_STRING, 'UTF-8' ) . '[truncated]';
		}
		// No mbstring: step back over UTF-8 continuation bytes so the cut lands on a character boundary.
		$cut = self::MAX_STRING;
		while ( $cut > 0 && 0x80 === ( ord( $text[ $cut ] ) & 0xC0 ) ) {
			--$cut;
		}
		return substr( $text, 0, $cut ) . '[truncated]';
	}

	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
