<?php
/**
 * MCP completion/complete (R5API-29): argument autocompletion for the
 * plugin's prompts and for the wp://post/{id} resource template, so a
 * client can suggest post ids without a separate wp_list_posts call.
 *
 * Suggested post ids are only those the caller may see: a published post
 * the caller can read, or any other status only when the caller can edit
 * it. Drafts, pending, scheduled and private posts the caller cannot edit
 * never appear. The wp://post/{id} template additionally follows its
 * export route (edit_post plus the export_manifest permission), so it only
 * suggests posts resources/read would return. Completions are not audited,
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
	 * @return array|WP_Error {completion: {values, total, hasMore}} or WP_Error 'invalid_params'.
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
	 * @param bool   $edit_only Only posts the caller can edit (export route rule).
	 * @return array
	 */
	private static function post_completion( $value, $edit_only ) {
		$types = self::post_types();
		if ( ! $types ) {
			return self::result( array(), false );
		}
		if ( '' !== $value && ! ctype_digit( $value ) ) {
			$ids = self::search_ids( $value, $types );
		} elseif ( '' !== $value ) {
			if ( '0' === $value[0] || strlen( $value ) > 18 ) {
				return self::result( array(), false );
			}
			$ids = self::prefix_ids( $value, $types );
		} else {
			$ids = self::recent_ids( $types );
		}
		$truncated = count( $ids ) >= self::SCAN_LIMIT;
		$values    = array();
		foreach ( $ids as $id ) {
			if ( self::visible( (int) $id, $edit_only ) ) {
				$values[] = (string) (int) $id;
			}
		}
		return self::result( $values, $truncated );
	}

	/**
	 * Whether the caller may see a post in completions.
	 *
	 * @param int  $id        Post id.
	 * @param bool $edit_only Require edit_post whatever the status.
	 * @return bool
	 */
	public static function visible( $id, $edit_only ) {
		$post = get_post( $id );
		if ( ! $post || ! in_array( $post->post_type, self::post_types(), true ) ) {
			return false;
		}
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
	 * @param string   $prefix Digits.
	 * @param string[] $types  Post types.
	 * @return int[]
	 */
	private static function prefix_ids( $prefix, array $types ) {
		global $wpdb;
		$in   = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$args = array_merge( array( $wpdb->esc_like( $prefix ) . '%' ), $types, array( self::SCAN_LIMIT ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE CAST(ID AS CHAR) LIKE %s AND post_type IN ({$in}) AND post_status NOT IN ('trash', 'auto-draft', 'inherit') ORDER BY ID ASC LIMIT %d",
				$args
			)
		);
		// phpcs:enable
		return array_map( 'intval', (array) $ids );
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
	 * @param bool     $truncated Whether more candidates may exist than were scanned.
	 * @return array
	 */
	private static function result( array $values, $truncated ) {
		$total = count( $values );
		return array(
			'completion' => array(
				'values'  => array_slice( array_values( $values ), 0, self::MAX_VALUES ),
				'total'   => $total,
				'hasMore' => $truncated || $total > self::MAX_VALUES,
			),
		);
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
