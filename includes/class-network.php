<?php
/**
 * Multisite network view (FEAT-27): which sites of the network the caller
 * can reach, and the endpoints to target one by blog_id.
 *
 * Application Passwords and this plugin's per-credential settings (scopes,
 * expiry) live in network-wide user meta, so the same credential works on
 * every site the user belongs to unless its site allowlist (blog_ids,
 * R5SEC-05) names only some of them. To act on another site an agent calls
 * that site's own REST base or MCP URL from this list: each site then
 * applies its own roles, tool permissions and read-only mode. Nothing here
 * switches blogs for a request, and nothing is written.
 *
 * Super admins see every site; other users see the sites they are a member
 * of, minus any the network has flagged deleted, spam or archived
 * (R5SEC-21). A request made with an Application Password whose site
 * allowlist is set sees only the listed sites, super admin or not
 * (R25SEC-03), and the response reports that list as site_allowlist. Sites
 * outside that set are reported as not found.
 *
 * Cost (R5API-08): one get_sites() call returns WP_Site objects with the
 * site cache primed, and each row switches to its blog once, so the home,
 * blogname and active_plugins reads come from that blog's autoloaded
 * options and the URL helpers' own same-blog switches are no-ops.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Network {

	const MAX_LIMIT     = 100;
	const DEFAULT_LIMIT = 50;

	/**
	 * Sites the caller can reach.
	 *
	 * @param array $args { limit, offset, search }.
	 * @return array
	 */
	public static function sites( array $args ) {
		$limit  = isset( $args['limit'] ) ? (int) $args['limit'] : self::DEFAULT_LIMIT;
		$limit  = max( 1, min( self::MAX_LIMIT, $limit ? $limit : self::DEFAULT_LIMIT ) );
		$offset = max( 0, isset( $args['offset'] ) ? (int) $args['offset'] : 0 );
		$search = isset( $args['search'] ) ? trim( (string) $args['search'] ) : '';

		$current = (int) get_current_blog_id();
		if ( ! is_multisite() ) {
			return array(
				'multisite'       => false,
				'current_blog_id' => $current,
				'scope'           => 'site',
				'site_allowlist'  => null,
				'total'           => 1,
				'items'           => array( self::row( $current ) ),
				'next_offset'     => null,
			);
		}

		$allowlist = self::credential_site_allowlist();
		if ( self::sees_all() ) {
			$query = array(
				'number'  => $limit,
				'offset'  => $offset,
				'orderby' => 'id',
				'order'   => 'ASC',
			);
			if ( '' !== $search ) {
				$query['search'] = $search;
			}
			if ( $allowlist ) {
				// The password reaches only these sites (R25SEC-03).
				$query['site__in'] = $allowlist;
			}
			$sites = (array) get_sites( array_merge( $query, array( 'update_site_meta_cache' => false ) ) );
			$total = (int) get_sites( array_merge( $query, array( 'count' => true, 'number' => 0, 'offset' => 0 ) ) );
			$scope = 'network';
		} else {
			// get_blogs_of_user() already loads each blog's name, domain,
			// path and status flags, so the search needs no extra lookups.
			// Members never get endpoints for sites the network disabled
			// (R5SEC-21): $all = false already skips them, and the filter
			// keeps that true if a plugin adds them back.
			$blogs = array_filter(
				(array) get_blogs_of_user( get_current_user_id(), false ),
				array( __CLASS__, 'is_live' )
			);
			if ( $allowlist ) {
				// Leave out sites the password may not be used on (R25SEC-03).
				$blogs = array_filter(
					$blogs,
					static function ( $blog_id ) {
						return self::credential_allows( (int) $blog_id );
					},
					ARRAY_FILTER_USE_KEY
				);
			}
			ksort( $blogs );
			if ( '' !== $search ) {
				$blogs = array_filter(
					$blogs,
					static function ( $blog ) use ( $search ) {
						return false !== stripos( $blog->blogname . ' ' . $blog->domain . $blog->path, $search );
					}
				);
			}
			$total = count( $blogs );
			$ids   = array_map( 'intval', array_keys( array_slice( $blogs, $offset, $limit, true ) ) );
			// One query for the page's WP_Site objects, cache primed.
			$sites = $ids ? (array) get_sites(
				array(
					'site__in'               => $ids,
					'number'                 => count( $ids ),
					'orderby'                => 'id',
					'order'                  => 'ASC',
					'update_site_meta_cache' => false,
				)
			) : array();
			$scope = 'member';
		}

		$items = array();
		foreach ( $sites as $site ) {
			$items[] = self::row( $site );
		}
		return array(
			'multisite'       => true,
			'current_blog_id' => $current,
			'scope'           => $scope,
			'site_allowlist'  => $allowlist ? $allowlist : null,
			'total'           => $total,
			'items'           => $items,
			'next_offset'     => $offset + count( $items ) < $total ? $offset + count( $items ) : null,
		);
	}

	/**
	 * One site by blog_id, with the endpoints to target it.
	 *
	 * @param int $blog_id Blog ID.
	 * @return array|WP_Error
	 */
	public static function site( $blog_id ) {
		$blog_id = (int) $blog_id;
		if ( ! is_multisite() ) {
			if ( (int) get_current_blog_id() !== $blog_id ) {
				return self::not_found();
			}
			return self::row( $blog_id );
		}
		$site = $blog_id > 0 ? get_site( $blog_id ) : null;
		if ( ! $site ) {
			return self::not_found();
		}
		if ( ! self::sees_all() && ( ! self::is_live( $site ) || ! is_user_member_of_blog( get_current_user_id(), $blog_id ) ) ) {
			// Same answer as a missing site: do not reveal other sites, nor
			// that a disabled one exists (R5SEC-21).
			return self::not_found();
		}
		if ( ! self::credential_allows( $blog_id ) ) {
			// Nor a site the password's allowlist keeps it off (R25SEC-03).
			return self::not_found();
		}
		return self::row( $site );
	}

	/**
	 * Site allowlist (blog_ids, R5SEC-05) of the Application Password behind
	 * this request, sorted; empty when the request did not use one, the
	 * password has no list, or this is not a multisite network.
	 *
	 * @return int[]
	 */
	public static function credential_site_allowlist() {
		$uuid = self::credential_uuid();
		if ( '' === $uuid ) {
			return array();
		}
		$ids = array_values( array_unique( array_map( 'intval', AI_Site_Connector_App_Password_Meta::get_site_allowlist( get_current_user_id(), $uuid ) ) ) );
		sort( $ids );
		return $ids;
	}

	/**
	 * Whether the Application Password behind this request may be used on
	 * a site (R25SEC-03). True when the request used none.
	 *
	 * @param int $blog_id Blog ID.
	 * @return bool
	 */
	private static function credential_allows( $blog_id ) {
		$uuid = self::credential_uuid();
		return '' === $uuid || AI_Site_Connector_App_Password_Meta::site_allowed( get_current_user_id(), $uuid, (int) $blog_id );
	}

	/**
	 * UUID of the Application Password behind this request on a multisite
	 * network, or '' (single site, cookie or CLI request, or a user-less
	 * request).
	 *
	 * @return string
	 */
	private static function credential_uuid() {
		if ( ! is_multisite() || ! class_exists( 'AI_Site_Connector_App_Password_Resolver' ) || ! class_exists( 'AI_Site_Connector_App_Password_Meta' ) || ! get_current_user_id() ) {
			return '';
		}
		return (string) AI_Site_Connector_App_Password_Resolver::current_uuid();
	}

	/**
	 * Whether a site is not flagged deleted, spam or archived.
	 *
	 * @param object|null $site WP_Site, a get_blogs_of_user() entry, or null.
	 * @return bool
	 */
	public static function is_live( $site ) {
		if ( ! is_object( $site ) ) {
			return false;
		}
		foreach ( array( 'deleted', 'spam', 'archived' ) as $flag ) {
			if ( ! empty( $site->$flag ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether the caller sees the whole network.
	 *
	 * @return bool
	 */
	private static function sees_all() {
		return is_super_admin() || current_user_can( 'manage_sites' );
	}

	/**
	 * Site summary and its endpoints.
	 *
	 * @param int|WP_Site $blog_id Blog ID, or the site object when the caller
	 *                             already has it.
	 * @return array
	 */
	public static function row( $blog_id ) {
		$site    = $blog_id instanceof WP_Site ? $blog_id : null;
		$blog_id = $site ? (int) $site->blog_id : (int) $blog_id;
		$ns      = AI_SITE_CONNECTOR_REST_NAMESPACE;
		$row     = array(
			'blog_id'          => $blog_id,
			'name'             => '',
			'url'              => '',
			'is_current'       => (int) get_current_blog_id() === $blog_id,
			'member'           => true,
			'roles'            => array(),
			'connector_active' => true,
			'rest_api_base'    => '',
			'mcp_url'          => '',
			'status'           => array(),
		);
		if ( ! is_multisite() ) {
			$row['name']          = html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' );
			$row['url']           = (string) home_url( '/' );
			$row['roles']         = array_values( (array) wp_get_current_user()->roles );
			$row['rest_api_base'] = (string) get_rest_url();
			$row['mcp_url']       = (string) get_rest_url( null, $ns . '/mcp' );
			return $row;
		}

		if ( ! $site ) {
			$site = get_site( $blog_id );
		}
		$user_id = get_current_user_id();
		$prefix  = $GLOBALS['wpdb']->get_blog_prefix( $blog_id );
		$caps    = get_user_meta( $user_id, $prefix . 'capabilities', true );

		$row['member'] = is_user_member_of_blog( $user_id, $blog_id );
		$row['roles']  = is_array( $caps ) ? array_keys( array_filter( $caps ) ) : array();

		// One switch per row (R5API-08). Inside it, get_home_url(),
		// get_rest_url() and get_blog_option() for this blog_id see the
		// current blog and read its cached options without switching again.
		switch_to_blog( $blog_id );
		$row['name']             = html_entity_decode( (string) get_option( 'blogname' ), ENT_QUOTES, 'UTF-8' );
		$row['url']              = (string) get_home_url( $blog_id, '/' );
		$row['connector_active'] = self::connector_active( $blog_id );
		$row['rest_api_base']    = (string) get_rest_url( $blog_id );
		$row['mcp_url']          = (string) get_rest_url( $blog_id, $ns . '/mcp' );
		restore_current_blog();
		if ( $site ) {
			$row['status'] = array(
				'public'   => (bool) (int) $site->public,
				'archived' => (bool) (int) $site->archived,
				'spam'     => (bool) (int) $site->spam,
				'deleted'  => (bool) (int) $site->deleted,
			);
		}
		return $row;
	}

	/**
	 * Whether this plugin runs on a site: network-active, or active there.
	 *
	 * @param int $blog_id Blog ID.
	 * @return bool
	 */
	public static function connector_active( $blog_id ) {
		$basename = defined( 'AI_SITE_CONNECTOR_BASENAME' ) ? AI_SITE_CONNECTOR_BASENAME : 'ai-site-connector/ai-site-connector.php';
		$network  = (array) get_site_option( 'active_sitewide_plugins', array() );
		if ( isset( $network[ $basename ] ) ) {
			return true;
		}
		return in_array( $basename, (array) get_blog_option( (int) $blog_id, 'active_plugins', array() ), true );
	}

	private static function not_found() {
		return new WP_Error( 'asc_site_not_found', 'No site with that blog_id that you can access.', array( 'status' => 404 ) );
	}
}
