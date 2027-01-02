<?php
/**
 * Resolve a URL, path or slug to a post (FEAT-09), and the links a human
 * needs to review an agent's draft (FEAT-10).
 *
 * Read-only and local: the URL is parsed and matched against this site's
 * own permalinks, never fetched, so there is no outbound HTTP (and no SSRF
 * path). Posts the caller may not read are reported as not found rather
 * than revealing that they exist. Shared by REST (GET /resolve-url), MCP
 * (wp_resolve_url) and WP-CLI (resolve-url).
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_URL_Resolver {

	/** Longest input accepted. */
	const MAX_LENGTH = 2048;

	/** Most slug matches returned as candidates. */
	const MAX_CANDIDATES = 10;

	/** Statuses a slug lookup may find (never trash or auto-draft). */
	const STATUSES = array( 'publish', 'future', 'draft', 'pending', 'private' );

	/**
	 * Resolve a full URL on this site, a site-relative path, a slug or a
	 * numeric ID to a post.
	 *
	 * @param string $input URL, path, slug or ID.
	 * @return array|WP_Error {found, input, matched_by, ...post fields, candidates?, reason?}
	 */
	public static function resolve( $input ) {
		$input = trim( (string) $input );
		if ( '' === $input ) {
			return new WP_Error( 'rest_invalid_param', 'url is required: a URL on this site, a path such as /about/, a slug or a post ID.', array( 'status' => 400 ) );
		}
		if ( strlen( $input ) > self::MAX_LENGTH ) {
			return new WP_Error( 'rest_invalid_param', sprintf( 'url must be at most %d characters.', self::MAX_LENGTH ), array( 'status' => 400 ) );
		}

		if ( 1 === preg_match( '/^[0-9]{1,18}$/', $input ) ) {
			return self::result( $input, (int) $input, 'id' );
		}

		$is_url = 1 === preg_match( '#^https?://#i', $input );
		if ( ! $is_url && false === strpos( $input, '/' ) && false === strpos( $input, '?' ) ) {
			return self::by_slug( $input, $input, 'slug' );
		}

		$url = $is_url ? $input : home_url( '/' . ltrim( $input, '/' ) );
		if ( $is_url && ! self::is_own_host( $url ) ) {
			return self::not_found( $input, 'external_url' );
		}
		if ( $is_url && ! self::is_in_home_path( $url ) ) {
			return self::outside_home( $input, $url );
		}

		$id = url_to_postid( $url );
		if ( $id > 0 ) {
			return self::result( $input, $id, 'permalink' );
		}

		$id = self::query_id( $url );
		if ( null !== $id ) {
			return self::result( $input, $id, 'query' );
		}

		$id = attachment_url_to_postid( $url );
		if ( $id > 0 ) {
			return self::result( $input, $id, 'attachment_url' );
		}

		$path = self::site_path( $url );
		if ( '' === $path ) {
			// The home URL shows a single page only while a static front page
			// is set; with show_on_front = posts, page_on_front may be stale.
			$front = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
			return $front > 0 ? self::result( $input, $front, 'front_page' ) : self::not_found( $input, 'no_match' );
		}

		// Unpublished pages under a parent: url_to_postid() only sees published ones.
		$page = get_page_by_path( $path, OBJECT, self::hierarchical_types() );
		if ( $page instanceof WP_Post ) {
			return self::result( $input, (int) $page->ID, 'path' );
		}

		// Fall back to the last segment as a slug only when it can be the
		// whole URL. A deeper path (a tag or category archive such as
		// /tag/roofing/, or parents that do not exist) shows no single post,
		// so a slug match there must also live at exactly that path, or an
		// unrelated post sharing the last segment would be reported as found.
		$segments = explode( '/', $path );
		$require  = count( $segments ) > 1 ? $path : '';
		return self::by_slug( $input, (string) end( $segments ), 'slug', $require );
	}

	/**
	 * Resolve a URL on this site's host but outside its home path (R63API-02):
	 * with home https://example.com/blog, https://example.com/about belongs to
	 * the root or a sibling site, so its path must never be matched against
	 * this site's permalinks. Two such URLs still are this site's: a file in
	 * its media library, and a ?p= style link to the WordPress directory
	 * itself (site_url()) when that is not below the home path.
	 *
	 * @param string $input Original input.
	 * @param string $url   Absolute URL.
	 * @return array
	 */
	private static function outside_home( $input, $url ) {
		$id = attachment_url_to_postid( $url );
		if ( $id > 0 ) {
			return self::result( $input, $id, 'attachment_url' );
		}
		$wp_dir = self::path_segments( site_url() );
		$path   = self::path_segments( $url );
		if ( $path === $wp_dir || array_merge( $wp_dir, array( 'index.php' ) ) === $path ) {
			$id = self::query_id( $url );
			if ( null !== $id ) {
				return self::result( $input, $id, 'query' );
			}
		}
		return self::not_found( $input, 'external_url' );
	}

	/**
	 * The post ID in a URL's query string (?p=, ?page_id= and so on).
	 *
	 * @param string $url Absolute URL.
	 * @return int|null Null when the query names no post.
	 */
	private static function query_id( $url ) {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $vars );
		foreach ( array( 'p', 'page_id', 'preview_id', 'attachment_id' ) as $key ) {
			if ( isset( $vars[ $key ] ) && is_string( $vars[ $key ] ) && 1 === preg_match( '/^[0-9]{1,18}$/', $vars[ $key ] ) ) {
				return (int) $vars[ $key ];
			}
		}
		return null;
	}

	/**
	 * Links for a human to review a post the caller can edit: the admin
	 * edit screen and, while it is not published, a preview link (opens for
	 * anyone signed in who may edit it). Empty when the caller cannot edit.
	 *
	 * @param int|WP_Post $post Post or ID.
	 * @return array {edit_link?, preview_link?}
	 */
	public static function review_links( $post ) {
		$post = get_post( $post );
		if ( ! $post instanceof WP_Post || ! current_user_can( 'edit_post', $post->ID ) ) {
			return array();
		}
		$links = array();
		$edit  = get_edit_post_link( $post->ID, 'raw' );
		if ( is_string( $edit ) && '' !== $edit ) {
			$links['edit_link'] = $edit;
		}
		if ( 'publish' !== $post->post_status && 'attachment' !== $post->post_type ) {
			$preview = get_preview_post_link( $post );
			if ( is_string( $preview ) && '' !== $preview ) {
				$links['preview_link'] = $preview;
			}
		}
		return $links;
	}

	/**
	 * Core REST item collection route of a post type, e.g. /wp/v2/pages,
	 * or '' when the type is not exposed over REST or its rest_base is
	 * nested under another object, such as wp_font_face (R54QA-01): the
	 * MCP server's post_type_own_route() rule, so the hint never names a
	 * regex path that 404s.
	 *
	 * @param string $post_type Post type.
	 * @return string
	 */
	public static function rest_route_for( $post_type ) {
		return (string) AI_Site_Connector_MCP_Server::post_type_own_route( (string) $post_type );
	}

	/**
	 * Look a post up by slug across the REST-visible post types.
	 *
	 * @param string $input      Original input.
	 * @param string $slug       Slug.
	 * @param string $matched_by How the slug was obtained.
	 * @param string $at_path    When set, keep only posts whose permalink
	 *                           path (relative to home) is exactly this.
	 * @return array
	 */
	private static function by_slug( $input, $slug, $matched_by, $at_path = '' ) {
		$slug = sanitize_title( rawurldecode( $slug ) );
		if ( '' === $slug ) {
			return self::not_found( $input, 'no_match' );
		}
		$ids = get_posts(
			array(
				'name'                   => $slug,
				'post_type'              => self::post_types(),
				'post_status'            => array_merge( self::STATUSES, array( 'inherit' ) ),
				'posts_per_page'         => 50,
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		$readable = array();
		foreach ( $ids as $id ) {
			if ( ! self::can_read( (int) $id ) ) {
				continue;
			}
			if ( '' !== $at_path && self::site_path( (string) get_permalink( (int) $id ) ) !== $at_path ) {
				continue;
			}
			$readable[] = (int) $id;
		}
		if ( ! $readable ) {
			return self::not_found( $input, 'no_match' );
		}
		$result = self::result( $input, $readable[0], $matched_by );
		if ( count( $readable ) > 1 ) {
			$result['ambiguous']  = true;
			$result['candidates'] = array();
			foreach ( array_slice( $readable, 0, self::MAX_CANDIDATES ) as $id ) {
				$post                   = get_post( $id );
				$result['candidates'][] = array(
					'id'        => $id,
					'post_type' => $post->post_type,
					'status'    => $post->post_status,
					'title'     => $post->post_title,
					'link'      => (string) get_permalink( $id ),
				);
			}
		}
		return $result;
	}

	/**
	 * The resolved post, or not found when it does not exist or the caller
	 * may not read it.
	 *
	 * @param string $input      Original input.
	 * @param int    $id         Post ID.
	 * @param string $matched_by Match method.
	 * @return array
	 */
	private static function result( $input, $id, $matched_by ) {
		if ( ! self::can_read( $id ) ) {
			return self::not_found( $input, 'no_match' );
		}
		$post     = get_post( $id );
		$can_edit = current_user_can( 'edit_post', $id );
		return array_merge(
			array(
				'found'        => true,
				'input'        => $input,
				'matched_by'   => $matched_by,
				'id'           => (int) $post->ID,
				'post_type'    => $post->post_type,
				'status'       => $post->post_status,
				'slug'         => $post->post_name,
				'title'        => $post->post_title,
				'parent'       => (int) $post->post_parent,
				'link'         => (string) get_permalink( $post ),
				'modified_gmt' => mysql2date( 'Y-m-d\TH:i:s\Z', '0000-00-00 00:00:00' === $post->post_modified_gmt ? get_gmt_from_date( $post->post_modified ) : $post->post_modified_gmt, false ),
				'can_edit'     => $can_edit,
				'rest_route'   => ( '' !== self::rest_route_for( $post->post_type ) ) ? self::rest_route_for( $post->post_type ) . '/' . (int) $post->ID : '',
			),
			self::review_links( $post )
		);
	}

	/**
	 * @param string $input  Original input.
	 * @param string $reason no_match|external_url.
	 * @return array
	 */
	private static function not_found( $input, $reason ) {
		return array(
			'found'  => false,
			'input'  => $input,
			'reason' => $reason,
		);
	}

	/**
	 * Whether the post exists, is not trashed or an auto-draft, and the
	 * caller may read it.
	 *
	 * @param int $id Post ID.
	 * @return bool
	 */
	private static function can_read( $id ) {
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post instanceof WP_Post || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
			return false;
		}
		if ( ! in_array( $post->post_type, self::post_types(), true ) ) {
			return false;
		}
		// An attached file is only as readable as its parent (core REST and
		// AI_Site_Connector_Export::can_read_attachment): an attachment of a
		// draft the caller cannot read must not leak its title, link or parent ID.
		$parent = (int) $post->post_parent;
		if ( 'attachment' === $post->post_type && $parent > 0 && get_post( $parent ) ) {
			return current_user_can( 'read_post', $parent );
		}
		if ( 'publish' === $post->post_status || ( 'inherit' === $post->post_status && 'attachment' === $post->post_type ) ) {
			$type = get_post_type_object( $post->post_type );
			if ( $type && ! empty( $type->public ) && '' === $post->post_password ) {
				return true;
			}
		}
		return current_user_can( 'read_post', $id ) && current_user_can( 'edit_post', $id );
	}

	/**
	 * Post types a URL may resolve to: REST-enabled and public or admin-visible.
	 *
	 * @return string[]
	 */
	private static function post_types() {
		$out = array();
		foreach ( get_post_types( array( 'show_in_rest' => true ), 'objects' ) as $name => $obj ) {
			if ( ! empty( $obj->public ) || ! empty( $obj->show_ui ) ) {
				$out[] = $name;
			}
		}
		return $out;
	}

	/**
	 * @return string[]
	 */
	private static function hierarchical_types() {
		$out = array();
		foreach ( self::post_types() as $name ) {
			if ( is_post_type_hierarchical( $name ) ) {
				$out[] = $name;
			}
		}
		return $out ? $out : array( 'page' );
	}

	/**
	 * Whether a URL points at this site (home or site URL host).
	 *
	 * @param string $url Absolute URL.
	 * @return bool
	 */
	private static function is_own_host( $url ) {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( '' === $host ) {
			return false;
		}
		foreach ( array( home_url(), site_url() ) as $own ) {
			$own_host = strtolower( (string) wp_parse_url( $own, PHP_URL_HOST ) );
			if ( $host === $own_host || 'www.' . $host === $own_host || $host === 'www.' . $own_host ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a URL's path is the home path or below it. Always true for a
	 * site at the root of its host.
	 *
	 * @param string $url Absolute URL.
	 * @return bool
	 */
	private static function is_in_home_path( $url ) {
		$home = self::path_segments( home_url() );
		return array_slice( self::path_segments( $url ), 0, count( $home ) ) === $home;
	}

	/**
	 * A URL's decoded path segments with "\" read as "/" and "." and ".."
	 * applied, as a browser would before the request, so /blog/../about is
	 * not taken for /blog/.
	 *
	 * @param string $url Absolute URL.
	 * @return string[]
	 */
	private static function path_segments( $url ) {
		$out  = array();
		$path = str_replace( '\\', '/', (string) wp_parse_url( $url, PHP_URL_PATH ) );
		foreach ( explode( '/', $path ) as $segment ) {
			$segment = rawurldecode( $segment );
			if ( '..' === $segment ) {
				array_pop( $out );
			} elseif ( '' !== $segment && '.' !== $segment ) {
				$out[] = $segment;
			}
		}
		return $out;
	}

	/**
	 * The URL's path relative to the home URL, without slashes at either end.
	 *
	 * @param string $url Absolute URL.
	 * @return string
	 */
	private static function site_path( $url ) {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$home = (string) wp_parse_url( home_url(), PHP_URL_PATH );
		$home = trim( $home, '/' );
		$path = trim( $path, '/' );
		if ( '' !== $home && ( $path === $home || 0 === strpos( $path, $home . '/' ) ) ) {
			$path = trim( substr( $path, strlen( $home ) ), '/' );
		}
		return $path;
	}
}
