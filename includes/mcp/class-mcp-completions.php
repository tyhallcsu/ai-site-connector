<?php
/**
 * MCP completion/complete (R5API-29): argument autocompletion for the
 * plugin's prompts and for the wp://post/{id} resource template, so a
 * client can suggest post ids without a separate wp_list_posts call.
 *
 * Suggested post ids are only those the caller may see: a published post
 * the caller can read, or any other status only when the caller can edit
 * it. Drafts, pending, scheduled and private posts the caller cannot edit
 * never appear. Prompt targets need the wp_get_post tool (read_content);
 * the wp://post/{id} template follows its export route (edit_post plus the
 * export_manifest permission). Each suggested id's own route must also be
 * in the Application Password's route scopes, so a scoped credential is
 * only offered posts it could actually read. Completions are not audited,
 * like the other list methods.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_MCP_Completions {

	/** Most values one completion returns (the MCP spec cap). */
	const MAX_VALUES = 100;

	/** Most candidate posts read before permission filtering. */
	const SCAN_LIMIT = 300;

	/** Longest partial value accepted. */
	const MAX_VALUE_LENGTH = 200;

	/** The post resource template completion supports. */
	const POST_TEMPLATE = 'wp://post/{id}';

	/**
	 * Which prompt arguments complete to what: 'post' (readable post ids),
	 * 'post_type' (public REST post types) or 'none' (free text).
	 *
	 * @return array<string, array<string, string>>
	 */
	public static function prompt_argument_kinds() {
		return array(
			'seo_audit'         => array(
				'target'        => 'post',
				'focus_keyword' => 'none',
			),
			'fix_broken_links'  => array(
				'post_type' => 'post_type',
			),
			'safe_content_edit' => array(
				'target' => 'post',
				'change' => 'none',
			),
		);
	}

	/**
	 * completion/complete result for the request params.
	 *
	 * @param mixed $params Request params {ref, argument, context?}.
	 * @return array|WP_Error {completion: {values, total?, hasMore}} or WP_Error 'invalid_params'.
	 */
	public static function complete( $params ) {
		$params = is_array( $params ) ? $params : array();
		$ref    = isset( $params['ref'] ) && is_array( $params['ref'] ) ? $params['ref'] : null;
		$arg    = isset( $params['argument'] ) && is_array( $params['argument'] ) ? $params['argument'] : null;
		if ( null === $ref || ! isset( $ref['type'] ) || ! is_string( $ref['type'] ) ) {
			return self::invalid( 'Missing or invalid ref' );
		}
		if ( null === $arg || ! isset( $arg['name'] ) || ! is_string( $arg['name'] ) || '' === $arg['name'] ) {
			return self::invalid( 'Missing or invalid argument name' );
		}
		$value = isset( $arg['value'] ) ? $arg['value'] : '';
		if ( ! is_string( $value ) ) {
			return self::invalid( 'argument.value must be a string' );
		}
		if ( strlen( $value ) > self::MAX_VALUE_LENGTH ) {
			return self::invalid( 'argument.value is too long' );
		}
		$value = trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', '', $value ) );

		switch ( $ref['type'] ) {
			case 'ref/prompt':
				return self::complete_prompt( $ref, $arg['name'], $value );
			case 'ref/resource':
				return self::complete_resource( $ref, $arg['name'], $value );
			default:
				return self::invalid( 'Unknown ref type: ' . sanitize_text_field( $ref['type'] ) );
		}
	}

	/**
	 * Completion of a prompt argument.
	 *
	 * @param array  $ref   {type, name}.
	 * @param string $name  Argument name.
	 * @param string $value Partial value.
	 * @return array|WP_Error
	 */
	private static function complete_prompt( array $ref, $name, $value ) {
		$prompt = isset( $ref['name'] ) && is_string( $ref['name'] ) ? $ref['name'] : '';
		$kinds  = self::prompt_argument_kinds();
		$defs   = AI_Site_Connector_MCP_Prompts::definitions();
		if ( ! isset( $defs[ $prompt ], $kinds[ $prompt ] ) ) {
			return self::invalid( 'Unknown prompt: ' . sanitize_text_field( $prompt ) );
		}
		if ( ! isset( $kinds[ $prompt ][ $name ] ) ) {
			return self::invalid( 'Unknown argument ' . sanitize_text_field( $name ) . ' for prompt ' . $prompt );
		}
		switch ( $kinds[ $prompt ][ $name ] ) {
			case 'post':
				return self::post_completion( $value, false );
			case 'post_type':
				return self::result( self::prefixed( self::post_types(), $value ), false );
			default:
				return self::result( array(), false );
		}
	}

	/**
	 * Completion of the wp://post/{id} template's id.
	 *
	 * @param array  $ref   {type, uri}.
	 * @param string $name  Argument name.
	 * @param string $value Partial value.
	 * @return array|WP_Error
	 */
	private static function complete_resource( array $ref, $name, $value ) {
		$uri = isset( $ref['uri'] ) && is_string( $ref['uri'] ) ? $ref['uri'] : '';
		if ( self::POST_TEMPLATE !== $uri ) {
			return self::invalid( 'Unknown resource template: ' . sanitize_text_field( $uri ) );
		}
		if ( 'id' !== $name ) {
			return self::invalid( 'Unknown argument ' . sanitize_text_field( $name ) . ' for ' . self::POST_TEMPLATE );
		}
		// A credential that cannot read the template gets nothing, as
		// resources/templates/list would not offer it either.
		if ( ! AI_Site_Connector_MCP_Server::template_readable( self::POST_TEMPLATE ) ) {
			return self::result( array(), false );
		}
		return self::post_completion( $value, true );
	}

	/**
	 * Post ids matching a partial value: an id prefix for digits, a title
	 * search for text, the most recently modified posts when empty.
	 *
	 * @param string $value     Partial value.
	 * @param bool   $edit_only True for wp://post/{id}: only posts the caller
	 *                          can edit and whose export route is in the
	 *                          credential's scope. False for prompt targets:
	 *                          posts wp_get_post could read.
	 * @return array
	 */
	private static function post_completion( $value, $edit_only ) {
		// Prompt targets are read with wp_get_post: no suggestions when the
		// caller cannot use it (read_content off, or out of route scope).
		if ( ! $edit_only && ! AI_Site_Connector_MCP_Server::tool_allowed( 'wp_get_post' ) ) {
			return self::result( array(), false );
		}
		$types = self::post_types();
		if ( ! $types ) {
			return self::result( array(), false );
		}
		$recheck = false;
		if ( '' !== $value && ! ctype_digit( $value ) ) {
			$recheck = ! self::query_matches_titles( $value );
			$ids     = self::search_ids( $value, $types );
		} elseif ( '' !== $value ) {
			if ( '0' === $value[0] || strlen( $value ) > 18 ) {
				return self::result( array(), false );
			}
			$ids = self::prefix_ids( $value, $types );
		} else {
			$ids = self::recent_ids( $types );
		}
		$truncated = count( $ids ) >= self::SCAN_LIMIT;
		$ids       = array_values( array_unique( array_map( 'intval', $ids ) ) );
		// R14QA-01: the id queries do not fill the post cache, so load every
		// candidate in one query instead of one get_post() SELECT each (up
		// to SCAN_LIMIT per keystroke). Term and meta caches are not needed.
		if ( $ids && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $ids, false, false );
		}
		$scopes = self::credential_scopes();
		$values = array();
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( ! $post || ! in_array( $post->post_type, $types, true ) ) {
				continue;
			}
			if ( $recheck && ! AI_Site_Connector_MCP_Read_Tools::contains_text( (string) $post->post_title, $value ) ) {
				continue;
			}
			if ( ! self::visible( $post, $edit_only ) ) {
				continue;
			}
			$route = $edit_only ? '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/export/page/' . $id : AI_Site_Connector_MCP_Server::post_rest_route( $post->post_type );
			if ( null === $route || ( null !== $scopes && ! AI_Site_Connector_App_Password_Meta::route_matches_scopes( 'GET', $edit_only ? $route : $route . '/' . $id, $scopes ) ) ) {
				continue;
			}
			$values[] = (string) $id;
		}
		return self::result( $values, $truncated );
	}

	/**
	 * Route scopes of the Application Password in use, or null when there
	 * is none or it is not scoped (every route allowed).
	 *
	 * @return array|null
	 */
	private static function credential_scopes() {
		if ( ! class_exists( 'AI_Site_Connector_App_Password_Resolver' ) || ! class_exists( 'AI_Site_Connector_App_Password_Meta' ) ) {
			return null;
		}
		$uuid    = AI_Site_Connector_App_Password_Resolver::current_uuid();
		$user_id = (int) get_current_user_id();
		if ( ! $uuid || ! $user_id ) {
			return null;
		}
		$scopes = AI_Site_Connector_App_Password_Meta::get_scopes( $user_id, $uuid );
		return empty( $scopes ) ? null : (array) $scopes;
	}

	/**
	 * Whether the caller may see a post in completions: edit rights, or
	 * (prompt targets only) a published, unprotected post it can read.
	 *
	 * @param object $post      Post.
	 * @param bool   $edit_only Require edit_post whatever the status.
	 * @return bool
	 */
	private static function visible( $post, $edit_only ) {
		$id = (int) $post->ID;
		if ( current_user_can( 'edit_post', $id ) ) {
			return true;
		}
		if ( $edit_only ) {
			return false;
		}
		return 'publish' === $post->post_status && '' === (string) $post->post_password && current_user_can( 'read_post', $id );
	}

	/**
	 * Public REST post types (no attachments): the ones a prompt target or
	 * wp://post/{id} can usefully name.
	 *
	 * @return string[]
	 */
	public static function post_types() {
		$types = array_keys(
			(array) get_post_types(
				array(
					'public'       => true,
					'show_in_rest' => true,
				),
				'names'
			)
		);
		$types = array_values( array_diff( array_map( 'strval', $types ), array( 'attachment' ) ) );
		sort( $types );
		return $types;
	}

	/**
	 * Ids starting with a digit prefix, smallest first.
	 *
	 * R50API-01: matched with primary-key ranges, not CAST(ID AS CHAR) LIKE,
	 * so MySQL reads only the matching id ranges instead of walking every
	 * wp_posts row on each keystroke.
	 *
	 * @param string   $prefix Digits.
	 * @param string[] $types  Post types.
	 * @return int[]
	 */
	private static function prefix_ids( $prefix, array $types ) {
		global $wpdb;
		$ranges = self::prefix_ranges( $prefix );
		if ( ! $ranges ) {
			return array();
		}
		$where = implode( ' OR ', array_fill( 0, count( $ranges ), '(ID BETWEEN %d AND %d)' ) );
		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$args  = array();
		foreach ( $ranges as $range ) {
			$args[] = $range[0];
			$args[] = $range[1];
		}
		$args = array_merge( $args, $types, array( self::SCAN_LIMIT ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE ({$where}) AND post_type IN ({$in}) AND post_status NOT IN ('trash', 'auto-draft', 'inherit') ORDER BY ID ASC LIMIT %d",
				$args
			)
		);
		// phpcs:enable
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Inclusive id ranges whose decimal form starts with a digit prefix:
	 * for a k-digit prefix p, [p * 10^j, (p + 1) * 10^j - 1] for
	 * j = 0 .. D - k, where D is the most digits every PHP int can hold
	 * (18 on 64-bit PHP, 9 on 32-bit), so no bound ever overflows. Empty
	 * for a non-digit, leading-zero or longer-than-D-digit prefix.
	 *
	 * @param string $prefix     Digits.
	 * @param int    $max_digits Longest id in digits; 0 for the platform
	 *                           limit (tests pass 9 to model 32-bit PHP).
	 * @return array<int, int[]> List of array( low, high ), smallest first.
	 */
	public static function prefix_ranges( $prefix, $max_digits = 0 ) {
		$limit  = strlen( (string) PHP_INT_MAX ) - 1;
		$max    = (int) $max_digits > 0 ? min( (int) $max_digits, $limit ) : $limit;
		$prefix = (string) $prefix;
		$len    = strlen( $prefix );
		if ( 0 === $len || $len > $max || ! ctype_digit( $prefix ) || '0' === $prefix[0] ) {
			return array();
		}
		$low    = (int) $prefix;
		$high   = $low + 1;
		$ranges = array();
		for ( $j = 0; $j <= $max - $len; $j++ ) {
			$ranges[] = array( $low, $high - 1 );
			$low     *= 10;
			$high    *= 10;
		}
		return $ranges;
	}

	/**
	 * Whether the database search alone returns only posts whose title
	 * matches. R60API-02: it folds case and accents by the site's collation,
	 * which a PHP comparison cannot repeat, so its matches are kept as they
	 * are. False, so titles are checked in PHP as well, on WordPress before
	 * 6.2 (no search_columns: content matches too) and for a search WP_Query
	 * turns into an exclusion (a term starting with "-"), ignores (more than
	 * 1600 bytes) or strips of backslashes (a lone one matches every title).
	 *
	 * @param string $search Text.
	 * @return bool
	 */
	private static function query_matches_titles( $search ) {
		global $wp_version;
		return version_compare( (string) $wp_version, '6.2', '>=' )
			&& strlen( $search ) <= 1600
			&& false === strpos( $search, '\\' )
			&& ! preg_match( '/(?:^|[\s",+])-/', $search );
	}

	/**
	 * Ids of posts whose title matches a search.
	 *
	 * @param string   $search Text.
	 * @param string[] $types  Post types.
	 * @return int[]
	 */
	private static function search_ids( $search, array $types ) {
		return self::query_ids(
			array(
				's'              => $search,
				'search_columns' => array( 'post_title' ),
				'orderby'        => 'relevance',
			),
			$types
		);
	}

	/**
	 * Ids of the most recently modified posts.
	 *
	 * @param string[] $types Post types.
	 * @return int[]
	 */
	private static function recent_ids( array $types ) {
		return self::query_ids(
			array(
				'orderby' => 'modified',
				'order'   => 'DESC',
			),
			$types
		);
	}

	/**
	 * get_posts() ids over every non-trashed status (filtered later).
	 *
	 * @param array    $args  Extra query args.
	 * @param string[] $types Post types.
	 * @return int[]
	 */
	private static function query_ids( array $args, array $types ) {
		$ids = get_posts(
			array_merge(
				array(
					'post_type'        => $types,
					'post_status'      => 'any',
					'fields'           => 'ids',
					'posts_per_page'   => self::SCAN_LIMIT,
					'no_found_rows'    => true,
					'suppress_filters' => false,
				),
				$args
			)
		);
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Values starting with a prefix (case-insensitive).
	 *
	 * @param string[] $values Candidates.
	 * @param string   $prefix Partial value.
	 * @return string[]
	 */
	private static function prefixed( array $values, $prefix ) {
		if ( '' === $prefix ) {
			return $values;
		}
		return array_values(
			array_filter(
				$values,
				static function ( $v ) use ( $prefix ) {
					return 0 === stripos( $v, $prefix );
				}
			)
		);
	}

	/**
	 * The completion result: at most MAX_VALUES values.
	 *
	 * @param string[] $values    Matches.
	 * @param bool     $truncated Whether more candidates may exist than were scanned (total is then omitted).
	 * @return array
	 */
	private static function result( array $values, $truncated ) {
		$total      = count( $values );
		$completion = array(
			'values'  => array_slice( array_values( $values ), 0, self::MAX_VALUES ),
			'total'   => $total,
			'hasMore' => $truncated || $total > self::MAX_VALUES,
		);
		if ( $truncated ) {
			// More candidates were not scanned: the real total is unknown,
			// and the spec makes total optional.
			unset( $completion['total'] );
		}
		return array( 'completion' => $completion );
	}

	/**
	 * Invalid params error (-32602 in the server).
	 *
	 * @param string $message Message.
	 * @return WP_Error
	 */
	private static function invalid( $message ) {
		return new WP_Error( 'invalid_params', $message );
	}
}
