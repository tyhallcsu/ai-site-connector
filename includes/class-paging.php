<?php
/**
 * One paging contract for every listing tool (R5API-17).
 *
 * Canonical arguments are limit (page size) and offset (items to skip).
 * Every listing tool also accepts the aliases per_page (= limit) and page
 * (1-based; offset = (page - 1) * limit). When both forms are sent, the
 * canonical one wins. Keyset tools keep after_id / cursor as well.
 *
 * Results carry one pagination block with the same keys everywhere:
 * limit, offset, total (null when not counted), has_more and next_offset
 * (null on the last page or when the tool pages by keyset only).
 *
 * The plugin's own REST routes declare the aliases through alias_args()
 * (REST_Controller::paging_args() adds them), and register_hooks() maps
 * them onto limit/offset before the route callback runs and adds the
 * pagination block to the route's response. In-process MCP tools call
 * normalize() and block() directly.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Paging {

	/** Description that marks a per_page argument as the limit alias. */
	const LIMIT_ALIAS = 'Alias of limit (page size). limit wins when both are given.';

	/** Description that marks a page argument as the offset alias. */
	const PAGE_ALIAS = 'Alias of offset: 1-based page number, offset = (page - 1) * limit. offset wins when both are given.';

	/** Description of offset on tools that page by page number natively. */
	const OFFSET_ALIAS = 'Items to skip; must be a multiple of limit here (it selects page offset / limit + 1). page wins when both are given.';

	/** Description of limit on tools whose native page size is per_page. */
	const PER_PAGE_LIMIT_ALIAS = 'Alias of per_page (page size). per_page wins when both are given.';

	/** Description of offset on tools whose native paging is per_page + page. */
	const PAGE_OFFSET_ALIAS = 'Items to skip (alternative to page). Wins over page when both are given.';

	/**
	 * Schema of the per_page and page aliases for a route or tool whose
	 * canonical paging is limit + offset.
	 *
	 * @param int  $maximum   Largest limit accepted.
	 * @param bool $with_page Whether the tool accepts offset (so page can map to it).
	 * @return array<string, array<string, int|string>>
	 */
	public static function alias_args( $maximum, $with_page = true ) {
		$args = array(
			'per_page' => array(
				'type'        => 'integer',
				'minimum'     => 1,
				'maximum'     => (int) $maximum,
				'description' => self::LIMIT_ALIAS,
			),
		);
		if ( $with_page ) {
			$args['page'] = array(
				'type'        => 'integer',
				'minimum'     => 1,
				'maximum'     => self::max_page( $maximum ),
				'description' => self::PAGE_ALIAS,
			);
		}
		return $args;
	}

	/**
	 * Largest page number whose items still have an integer offset at the
	 * given page size (R53API-01): page * limit stays within PHP_INT_MAX,
	 * so (page - 1) * limit, and the next page's offset, never overflow to
	 * a float that casts back to a wrong or negative offset.
	 *
	 * @param int $limit Page size (the largest one a schema accepts).
	 * @return int
	 */
	public static function max_page( $limit ) {
		return intdiv( PHP_INT_MAX, max( 1, (int) $limit ) );
	}

	/**
	 * Resolve limit and offset from tool arguments in either vocabulary.
	 * Aliases fill in only when the canonical argument is absent.
	 *
	 * @param array  $args      Tool arguments.
	 * @param int    $default   Default page size.
	 * @param int    $maximum   Largest page size.
	 * @param string $size_key  Native page-size argument (limit or per_page).
	 * @return array{limit: int, offset: int, page: int|null}
	 *               page is the 1-based page when paging by page number
	 *               (no offset given), null when an offset was given.
	 * @throws AI_Site_Connector_MCP_Tool_Error 400 rest_invalid_param when page
	 *                                          is past max_page() (R53API-01).
	 */
	public static function normalize( array $args, $default, $maximum, $size_key = 'limit' ) {
		$alias = 'limit' === $size_key ? 'per_page' : 'limit';
		$size  = null;
		if ( isset( $args[ $size_key ] ) && '' !== $args[ $size_key ] ) {
			$size = (int) $args[ $size_key ];
		} elseif ( isset( $args[ $alias ] ) && '' !== $args[ $alias ] ) {
			$size = (int) $args[ $alias ];
		}
		$limit = null === $size ? (int) $default : max( 1, min( (int) $maximum, $size ) );
		if ( isset( $args['offset'] ) && '' !== $args['offset'] ) {
			return array(
				'limit'  => $limit,
				'offset' => max( 0, (int) $args['offset'] ),
				'page'   => null,
			);
		}
		$page = isset( $args['page'] ) && '' !== $args['page'] ? max( 1, (int) $args['page'] ) : 1;
		if ( $page > self::max_page( $limit ) ) {
			// JSON-encoded into the MCP result, never echoed as HTML.
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new AI_Site_Connector_MCP_Tool_Error(
				array(
					'status'  => 400,
					'code'    => 'rest_invalid_param',
					'message' => sprintf( 'page must be <= %d at %d items per page.', self::max_page( $limit ), $limit ),
				)
			);
			// phpcs:enable
		}
		return array(
			'limit'  => $limit,
			'offset' => ( $page - 1 ) * $limit,
			'page'   => $page,
		);
	}

	/**
	 * The shared pagination block.
	 *
	 * @param int      $limit       Page size used.
	 * @param int      $offset      Items skipped.
	 * @param int|null $total       Total matches, or null when not counted.
	 * @param bool     $has_more    Whether more items follow.
	 * @param int|null $next_offset Offset of the next page, null when none
	 *                              (or the tool pages by keyset only).
	 * @return array{limit: int, offset: int, total: int|null, has_more: bool, next_offset: int|null}
	 */
	public static function block( $limit, $offset, $total, $has_more, $next_offset ) {
		return array(
			'limit'       => (int) $limit,
			'offset'      => (int) $offset,
			'total'       => null === $total ? null : (int) $total,
			'has_more'    => (bool) $has_more,
			'next_offset' => null === $next_offset ? null : (int) $next_offset,
		);
	}

	/**
	 * Build the pagination block from a listing route's own result keys
	 * (total, has_more, next_offset, next_after_id, truncated, page,
	 * per_page), so every route reports paging the same way.
	 *
	 * @param array $data   Route result.
	 * @param int   $limit  Requested limit.
	 * @param int   $offset Requested offset.
	 * @return array See block().
	 */
	public static function block_from_result( array $data, $limit, $offset ) {
		$page_based = isset( $data['page'], $data['per_page'] ) && is_int( $data['page'] ) && is_int( $data['per_page'] );
		if ( $page_based ) {
			$limit  = max( 1, $data['per_page'] );
			$offset = ( max( 1, $data['page'] ) - 1 ) * $limit;
		}
		$total = isset( $data['total'] ) && is_int( $data['total'] ) ? $data['total'] : null;
		if ( isset( $data['has_more'] ) && is_bool( $data['has_more'] ) ) {
			$has_more = $data['has_more'];
		} elseif ( array_key_exists( 'next_offset', $data ) || array_key_exists( 'next_after_id', $data ) ) {
			// A keyset page reports next_offset=null but a next_after_id.
			$has_more = isset( $data['next_offset'] ) || isset( $data['next_after_id'] );
		} elseif ( isset( $data['truncated'] ) && is_bool( $data['truncated'] ) ) {
			$has_more = $data['truncated'];
		} elseif ( null !== $total && isset( $data['items'] ) && is_array( $data['items'] ) ) {
			$has_more = $offset + count( $data['items'] ) < $total;
		} else {
			$has_more = false;
		}
		if ( array_key_exists( 'next_offset', $data ) ) {
			$next = is_int( $data['next_offset'] ) ? $data['next_offset'] : null;
		} elseif ( $page_based || ! array_key_exists( 'next_after_id', $data ) ) {
			$next = $has_more ? $offset + $limit : null;
		} else {
			// Keyset-only result: the next page is next_after_id, not an offset.
			$next = null;
		}
		return self::block( $limit, $offset, $total, $has_more, $next );
	}

	public static function register_hooks() {
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'apply_aliases' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'add_block' ), 10, 3 );
	}

	/**
	 * rest_request_before_callbacks: map per_page onto limit and page onto
	 * offset for this plugin's routes that declare those aliases. Runs after
	 * WordPress validated every argument against its schema.
	 *
	 * @param mixed           $response Response so far (WP_Error on a validation failure).
	 * @param array           $handler  Route handler.
	 * @param mixed           $request  Request (a WP_REST_Request from core).
	 * @return mixed Unchanged $response, or a 400 rest_invalid_param
	 *               WP_Error when page * limit would pass PHP_INT_MAX
	 *               (R53API-01).
	 */
	public static function apply_aliases( $response, $handler, $request ) {
		if ( is_wp_error( $response ) || ! $request instanceof WP_REST_Request || ! self::ours( $request ) ) {
			return $response;
		}
		$args = isset( $handler['args'] ) && is_array( $handler['args'] ) ? $handler['args'] : array();
		if ( isset( $args['limit'] ) && self::is_alias( $args, 'per_page', self::LIMIT_ALIAS )
			&& ! self::provided( $request, 'limit' ) && self::provided( $request, 'per_page' ) ) {
			$request->set_param( 'limit', (int) $request->get_param( 'per_page' ) );
		}
		if ( isset( $args['offset'] ) && self::is_alias( $args, 'page', self::PAGE_ALIAS )
			&& ! self::provided( $request, 'offset' ) && self::provided( $request, 'page' ) ) {
			$limit = max( 1, (int) $request->get_param( 'limit' ) );
			$page  = max( 1, (int) $request->get_param( 'page' ) );
			if ( $page > self::max_page( $limit ) ) {
				return new WP_Error(
					'rest_invalid_param',
					sprintf(
						/* translators: 1: largest page number, 2: items per page. */
						__( 'page must be <= %1$d at %2$d items per page.', 'ai-site-connector' ),
						self::max_page( $limit ),
						$limit
					),
					array(
						'status' => 400,
						'params' => array( 'page' => __( 'page is too large.', 'ai-site-connector' ) ),
					)
				);
			}
			$request->set_param( 'offset', ( $page - 1 ) * $limit );
		}
		return $response;
	}

	/**
	 * rest_request_after_callbacks: add the shared pagination block to the
	 * result of this plugin's listing routes (those with a limit argument
	 * plus offset, page or after_id), unless the route set one itself.
	 *
	 * @param mixed           $response Route result.
	 * @param array           $handler  Route handler.
	 * @param mixed           $request  Request (a WP_REST_Request from core).
	 * @return mixed
	 */
	public static function add_block( $response, $handler, $request ) {
		if ( ! $response instanceof WP_REST_Response || ! $request instanceof WP_REST_Request || ! self::ours( $request ) ) {
			return $response;
		}
		$args = isset( $handler['args'] ) && is_array( $handler['args'] ) ? $handler['args'] : array();
		if ( ! isset( $args['limit'] ) || ( ! isset( $args['offset'] ) && ! isset( $args['page'] ) && ! isset( $args['after_id'] ) ) ) {
			return $response;
		}
		$data = $response->get_data();
		if ( ! is_array( $data ) || array() === $data || isset( $data['pagination'] ) || array_keys( $data ) === range( 0, count( $data ) - 1 ) ) {
			return $response;
		}
		$offset             = isset( $args['offset'] ) ? (int) $request->get_param( 'offset' ) : 0;
		$data['pagination'] = self::block_from_result( $data, (int) $request->get_param( 'limit' ), max( 0, $offset ) );
		$response->set_data( $data );
		return $response;
	}

	/**
	 * Whether the client sent a parameter (as opposed to its schema default).
	 *
	 * @param WP_REST_Request $request Request.
	 * @param string          $key     Parameter.
	 * @return bool
	 */
	public static function provided( $request, $key ) {
		foreach ( array( $request->get_query_params(), $request->get_body_params(), $request->get_json_params() ) as $params ) {
			if ( is_array( $params ) && isset( $params[ $key ] ) && '' !== $params[ $key ] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array  $args        Route args.
	 * @param string $key         Alias argument.
	 * @param string $description Marker description.
	 * @return bool
	 */
	private static function is_alias( array $args, $key, $description ) {
		return isset( $args[ $key ]['description'] ) && $description === $args[ $key ]['description'];
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return bool Whether the request is for this plugin's namespace.
	 */
	private static function ours( $request ) {
		$ns = defined( 'AI_SITE_CONNECTOR_REST_NAMESPACE' ) ? AI_SITE_CONNECTOR_REST_NAMESPACE : 'ai-site-connector/v1';
		// WordPress matches routes case-insensitively, so the mixed-case
		// path core dispatches is ours too (R19API-04).
		return 0 === stripos( (string) $request->get_route(), '/' . $ns . '/' );
	}
}
