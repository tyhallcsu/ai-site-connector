<?php
/**
 * Multisite network view (FEAT-27): which sites of the network the caller
 * can reach, and the endpoints to target one by blog_id.
 *
 * Application Passwords and this plugin's per-credential settings (scopes,
 * expiry) live in network-wide user meta, so the same credential works on
 * every site the user belongs to. To act on another site an agent calls
 * that site's own REST base or MCP URL from this list: each site then
 * applies its own roles, tool permissions and read-only mode. Nothing here
 * switches blogs for a request, and nothing is written.
 *
 * Super admins see every site; other users see the sites they are a member
 * of. Sites outside that set are reported as not found.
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
				'total'           => 1,
				'items'           => array( self::row( $current ) ),
				'next_offset'     => null,
			);
		}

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
			$ids   = array_map( 'intval', (array) get_sites( array_merge( $query, array( 'fields' => 'ids' ) ) ) );
			$total = (int) get_sites( array_merge( $query, array( 'count' => true, 'number' => 0, 'offset' => 0 ) ) );
			$scope = 'network';
		} else {
			$ids = array_map( 'intval', array_keys( (array) get_blogs_of_user( get_current_user_id(), true ) ) );
			sort( $ids );
			if ( '' !== $search ) {
				$ids = array_values(
					array_filter(
						$ids,
						static function ( $id ) use ( $search ) {
							$details = get_blog_details( $id );
							$hay     = $details ? $details->blogname . ' ' . $details->domain . $details->path : '';
							return false !== stripos( $hay, $search );
						}
					)
				);
			}
			$total = count( $ids );
			$ids   = array_slice( $ids, $offset, $limit );
			$scope = 'member';
		}

		$items = array();
		foreach ( $ids as $id ) {
			$items[] = self::row( $id );
		}
		return array(
			'multisite'       => true,
			'current_blog_id' => $current,
			'scope'           => $scope,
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
		if ( $blog_id <= 0 || ! get_site( $blog_id ) ) {
			return self::not_found();
		}
		if ( ! self::sees_all() && ! is_user_member_of_blog( get_current_user_id(), $blog_id ) ) {
			// Same answer as a missing site: do not reveal other sites.
			return self::not_found();
		}
		return self::row( $blog_id );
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
	 * @param int $blog_id Blog ID.
	 * @return array
	 */
	public static function row( $blog_id ) {
		$blog_id = (int) $blog_id;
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

		$site    = get_site( $blog_id );
		$details = get_blog_details( $blog_id );
		$user_id = get_current_user_id();
		$prefix  = $GLOBALS['wpdb']->get_blog_prefix( $blog_id );
		$caps    = get_user_meta( $user_id, $prefix . 'capabilities', true );

		$row['name']             = $details ? html_entity_decode( (string) $details->blogname, ENT_QUOTES, 'UTF-8' ) : '';
		$row['url']              = (string) get_home_url( $blog_id, '/' );
		$row['member']           = is_user_member_of_blog( $user_id, $blog_id );
		$row['roles']            = is_array( $caps ) ? array_keys( array_filter( $caps ) ) : array();
		$row['connector_active'] = self::connector_active( $blog_id );
		$row['rest_api_base']    = (string) get_rest_url( $blog_id );
		$row['mcp_url']          = (string) get_rest_url( $blog_id, $ns . '/mcp' );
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
