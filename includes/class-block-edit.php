<?php
/**
 * Block-level content edits (FEAT-28): list a post's blocks by path, then
 * replace, insert or remove one block instead of resending the whole
 * content field.
 *
 * A path addresses a block in the parsed tree: "2" is the third top-level
 * block (whitespace between blocks is not counted), "2.0" the first inner
 * block of that block, and so on. The edited tree is serialized and written
 * through AI_Site_Connector_Content_Update, so every edit gets the same
 * dry-run default, permission gates, kses guard, snapshot and rollback as
 * wp_update_content.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Block_Edit {

	const ACTIONS        = array( 'replace', 'insert_before', 'insert_after', 'remove' );
	const MAX_DEPTH      = 10;   // Path segments.
	const MAX_OUTLINE    = 500;  // Blocks listed by outline().
	const MAX_NEW_BLOCKS = 20;   // Blocks one call may insert.
	const PREVIEW_CHARS  = 80;   // Text preview per block in the outline.
	const MAX_ATTRS_JSON = 300;  // Larger attrs are summarised as keys.
	const MAX_ECHO_BYTES = 20000; // Before/after block markup echoed in the response.

	/**
	 * The block outline of one post: path, block name, depth, inner block
	 * count, a short text preview and small attrs, plus modified_gmt to
	 * pass back as expected_modified_gmt.
	 *
	 * @param int $post_id Post ID.
	 * @return array|WP_Error
	 */
	public static function outline( $post_id ) {
		$post = self::outline_post( $post_id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$content    = (string) $post->post_content;
		$has_blocks = function_exists( 'has_blocks' ) ? has_blocks( $content ) : false;
		$rows       = array();
		$truncated  = false;
		if ( $has_blocks ) {
			$blocks = parse_blocks( $content );
			foreach ( self::addressable( $blocks ) as $index => $raw ) {
				if ( ! self::walk( $blocks[ $raw ], (string) $index, 0, $rows, $truncated ) ) {
					$truncated = true;
					break;
				}
			}
		}
		return array(
			'post_id'      => (int) $post->ID,
			'post_type'    => (string) $post->post_type,
			'status'       => (string) $post->post_status,
			'modified_gmt' => (string) $post->post_modified_gmt,
			'has_blocks'   => $has_blocks,
			'count'        => count( $rows ),
			'truncated'    => $truncated,
			'blocks'       => $rows,
		);
	}

	/**
	 * Validate and (optionally) apply one block edit.
	 *
	 * @param array $args {
	 *     @type int    $post_id               Target post.
	 *     @type string $path                  Block path, e.g. "2" or "2.0".
	 *     @type string $action                replace|insert_before|insert_after|remove.
	 *     @type string $block                 Serialized block markup (one or more blocks); not used by remove.
	 *     @type string $expected_block        Optional guard: the target's block name.
	 *     @type string $expected_modified_gmt Optional concurrency guard.
	 *     @type bool   $dry_run               Default true.
	 *     @type bool   $text_diff             Dry runs: add a unified diff of the content.
	 * }
	 * @return array|WP_Error
	 */
	public static function edit( array $args ) {
		$args   = wp_parse_args(
			$args,
			array(
				'post_id'               => 0,
				'path'                  => '',
				'action'                => 'replace',
				'block'                 => '',
				'expected_block'        => '',
				'expected_modified_gmt' => '',
				'dry_run'               => true,
				'text_diff'             => false,
			)
		);
		$action = (string) $args['action'];
		if ( ! in_array( $action, self::ACTIONS, true ) ) {
			return self::error( 'asc_invalid_block_action', sprintf( 'action must be one of: %s.', implode( ', ', self::ACTIONS ) ), 400 );
		}
		$path = self::parse_path( (string) $args['path'] );
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		// R22SEC-04: a dry run echoes the target block's markup and the
		// content diff, so it needs read_content (as list_blocks does).
		$dry_run = rest_sanitize_boolean( $args['dry_run'] );
		if ( $dry_run ) {
			$read = AI_Site_Connector_Content_Update::read_gate();
			if ( is_wp_error( $read ) ) {
				return $read;
			}
		}
		$post = self::readable_post( $args['post_id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		// R23QA-02: a real run checks write_content before the block
		// mismatch and not-block-content answers, which reveal the post's
		// current blocks.
		if ( ! $dry_run ) {
			$write = AI_Site_Connector_Content_Update::access_gate( false, $post->ID );
			if ( is_wp_error( $write ) ) {
				return $write;
			}
		}
		$content = (string) $post->post_content;
		if ( ! has_blocks( $content ) ) {
			return self::error( 'asc_not_block_content', 'This post has no block markup; use wp_update_content to change its content.', 400 );
		}
		$new = array();
		if ( 'remove' !== $action ) {
			$new = self::parse_new_blocks( (string) $args['block'] );
			if ( is_wp_error( $new ) ) {
				return $new;
			}
		}

		$blocks = parse_blocks( $content );
		$result = self::apply( $blocks, $path, $action, $new );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		list( $edited, $target ) = $result;
		$target_name             = self::name( $target );
		$expected                = (string) $args['expected_block'];
		if ( '' !== $expected && $expected !== $target_name ) {
			return self::error(
				'asc_block_mismatch',
				sprintf( 'Block %1$s is %2$s, not %3$s. List the blocks again.', implode( '.', $path ), $target_name, $expected ),
				409,
				array( 'current_block' => $target_name )
			);
		}

		$normalized = serialize_blocks( $blocks ) !== $content;
		$response   = AI_Site_Connector_Content_Update::update(
			$post->ID,
			array( 'content' => serialize_blocks( $edited ) ),
			array(
				'dry_run'               => $args['dry_run'],
				'expected_modified_gmt' => (string) $args['expected_modified_gmt'],
				'text_diff'             => $args['text_diff'],
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$response['block_edit'] = array(
			'path'          => implode( '.', $path ),
			'action'        => $action,
			'target_block'  => $target_name,
			'before'        => self::clip( serialize_block( $target ) ),
			'after'         => 'remove' === $action ? '' : self::clip( implode( "\n\n", array_map( 'serialize_block', $new ) ) ),
			'blocks_placed' => count( $new ),
			'normalized'    => $normalized,
		);
		if ( $normalized ) {
			$response['warnings']   = isset( $response['warnings'] ) ? (array) $response['warnings'] : array();
			$response['warnings'][] = 'Re-serializing the block tree also changes markup outside this block (attribute encoding or whitespace). Review the content diff (text_diff=true) before applying.';
		}
		return $response;
	}

	/**
	 * Parse "2.0.1" into integer segments.
	 *
	 * @param string $path Dot-separated block indexes.
	 * @return int[]|WP_Error
	 */
	public static function parse_path( $path ) {
		$path = trim( (string) $path );
		if ( ! preg_match( '/^[0-9]{1,4}(\.[0-9]{1,4}){0,' . ( self::MAX_DEPTH - 1 ) . '}$/', $path ) ) {
			return self::error( 'asc_invalid_block_path', sprintf( 'path must be dot-separated block indexes such as "2" or "2.0" (at most %d levels).', self::MAX_DEPTH ), 400 );
		}
		return array_map( 'intval', explode( '.', $path ) );
	}

	/**
	 * Apply an action to a parsed block list.
	 *
	 * @param array  $blocks Result of parse_blocks().
	 * @param int[]  $path   Parsed path.
	 * @param string $action One of ACTIONS.
	 * @param array  $new    Parsed blocks to place (empty for remove).
	 * @return array|WP_Error array{0: array edited blocks, 1: array target block}.
	 */
	public static function apply( array $blocks, array $path, $action, array $new ) {
		$map   = self::addressable( $blocks );
		$index = (int) $path[0];
		if ( ! isset( $map[ $index ] ) ) {
			return self::not_found( array( $index ), count( $map ) );
		}
		$raw = $map[ $index ];
		if ( count( $path ) > 1 ) {
			$inner = self::apply_inner( $blocks[ $raw ], array_slice( $path, 1 ), $action, $new, array( $index ) );
			if ( is_wp_error( $inner ) ) {
				return $inner;
			}
			$blocks[ $raw ] = $inner[0];
			return array( $blocks, $inner[1] );
		}

		$target = $blocks[ $raw ];
		$sep    = self::blank( "\n\n" );
		$placed = self::interleave( $new, $sep );
		switch ( $action ) {
			case 'replace':
				array_splice( $blocks, $raw, 1, $placed );
				break;
			case 'insert_before':
				array_splice( $blocks, $raw, 0, array_merge( $placed, array( $sep ) ) );
				break;
			case 'insert_after':
				array_splice( $blocks, $raw + 1, 0, array_merge( array( $sep ), $placed ) );
				break;
			default: // remove: drop the block and one adjoining separator.
				if ( isset( $blocks[ $raw + 1 ] ) && self::is_blank( $blocks[ $raw + 1 ] ) ) {
					array_splice( $blocks, $raw, 2 );
				} elseif ( $raw > 0 && self::is_blank( $blocks[ $raw - 1 ] ) ) {
					array_splice( $blocks, $raw - 1, 2 );
				} else {
					array_splice( $blocks, $raw, 1 );
				}
		}
		return array( array_values( $blocks ), $target );
	}

	/**
	 * Apply an action inside a block's innerBlocks, keeping the
	 * innerContent placeholders (one null per inner block) in step.
	 *
	 * @param array  $block  Parent block.
	 * @param int[]  $path   Remaining path below the parent.
	 * @param string $action One of ACTIONS.
	 * @param array  $new    Parsed blocks to place.
	 * @param int[]  $seen   Path walked so far (for messages).
	 * @return array|WP_Error array{0: array parent block, 1: array target block}.
	 */
	private static function apply_inner( array $block, array $path, $action, array $new, array $seen ) {
		$index   = (int) $path[0];
		$seen[]  = $index;
		$inner   = isset( $block['innerBlocks'] ) ? (array) $block['innerBlocks'] : array();
		$content = isset( $block['innerContent'] ) ? (array) $block['innerContent'] : array();
		if ( ! isset( $inner[ $index ] ) ) {
			return self::not_found( $seen, count( $inner ) );
		}
		if ( count( $path ) > 1 ) {
			$deeper = self::apply_inner( $inner[ $index ], array_slice( $path, 1 ), $action, $new, $seen );
			if ( is_wp_error( $deeper ) ) {
				return $deeper;
			}
			$block['innerBlocks'][ $index ] = $deeper[0];
			return array( $block, $deeper[1] );
		}
		$pos = self::placeholder( $content, $index );
		if ( null === $pos ) {
			return self::error( 'asc_block_structure', sprintf( 'Block %s has inconsistent inner markup; edit the parent block instead.', implode( '.', $seen ) ), 400 );
		}
		$target = $inner[ $index ];
		$nulls  = array_fill( 0, count( $new ), null );
		switch ( $action ) {
			case 'replace':
				array_splice( $inner, $index, 1, $new );
				array_splice( $content, $pos, 1, $nulls );
				break;
			case 'insert_before':
				array_splice( $inner, $index, 0, $new );
				array_splice( $content, $pos, 0, $nulls );
				break;
			case 'insert_after':
				array_splice( $inner, $index + 1, 0, $new );
				array_splice( $content, $pos + 1, 0, $nulls );
				break;
			default:
				array_splice( $inner, $index, 1 );
				array_splice( $content, $pos, 1 );
		}
		$block['innerBlocks']  = array_values( $inner );
		$block['innerContent'] = array_values( $content );
		return array( $block, $target );
	}

	/**
	 * Addressable top-level blocks: index => raw index in the parsed list,
	 * skipping the whitespace-only freeform entries between blocks.
	 *
	 * @param array $blocks Parsed blocks.
	 * @return array<int, int>
	 */
	public static function addressable( array $blocks ) {
		$map = array();
		foreach ( array_values( $blocks ) as $raw => $block ) {
			if ( ! self::is_blank( $block ) ) {
				$map[] = $raw;
			}
		}
		return $map;
	}

	/**
	 * Whether a parsed entry is only whitespace between blocks.
	 *
	 * @param mixed $block Parsed block.
	 * @return bool
	 */
	public static function is_blank( $block ) {
		return is_array( $block )
			&& empty( $block['blockName'] )
			&& empty( $block['innerBlocks'] )
			&& '' === trim( isset( $block['innerHTML'] ) ? (string) $block['innerHTML'] : '' );
	}

	/**
	 * Parse the markup an agent sent: one or more real blocks, nothing else.
	 *
	 * @param string $markup Serialized blocks.
	 * @return array|WP_Error Parsed blocks.
	 */
	private static function parse_new_blocks( $markup ) {
		if ( '' === trim( $markup ) ) {
			return self::error( 'asc_invalid_block', 'block is required: serialized block markup such as <!-- wp:paragraph --><p>Text</p><!-- /wp:paragraph -->.', 400 );
		}
		if ( strlen( $markup ) > AI_Site_Connector_Content_Update::MAX_CONTENT ) {
			return self::error( 'asc_invalid_block', 'block is too large.', 400 );
		}
		$out = array();
		foreach ( parse_blocks( $markup ) as $block ) {
			if ( self::is_blank( $block ) ) {
				continue;
			}
			if ( empty( $block['blockName'] ) ) {
				return self::error( 'asc_invalid_block', 'block must be serialized block markup (<!-- wp:name -->...<!-- /wp:name -->); found HTML outside a block.', 400 );
			}
			$out[] = $block;
		}
		if ( ! $out ) {
			return self::error( 'asc_invalid_block', 'block contains no blocks.', 400 );
		}
		if ( count( $out ) > self::MAX_NEW_BLOCKS ) {
			return self::error( 'asc_invalid_block', sprintf( 'block may contain at most %d blocks.', self::MAX_NEW_BLOCKS ), 400 );
		}
		return $out;
	}

	/**
	 * Outline rows for a block and its inner blocks.
	 *
	 * @param array  $block     Parsed block.
	 * @param string $path      Its path.
	 * @param int    $depth     Nesting depth.
	 * @param array  $rows      Rows collected so far (by reference).
	 * @param bool   $truncated Whether descendants were omitted (by reference).
	 * @return bool False when the outline is full.
	 */
	private static function walk( array $block, $path, $depth, array &$rows, &$truncated ) {
		if ( count( $rows ) >= self::MAX_OUTLINE ) {
			return false;
		}
		$inner = isset( $block['innerBlocks'] ) ? (array) $block['innerBlocks'] : array();
		$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
		$row   = array(
			'path'         => $path,
			'name'         => self::name( $block ),
			'depth'        => $depth,
			'inner_blocks' => count( $inner ),
			'text'         => self::preview( isset( $block['innerHTML'] ) ? (string) $block['innerHTML'] : '' ),
		);
		$json  = (string) wp_json_encode( $attrs );
		if ( $attrs && strlen( $json ) <= self::MAX_ATTRS_JSON ) {
			$row['attrs'] = $attrs;
		} elseif ( $attrs ) {
			$row['attr_keys'] = array_keys( $attrs );
		}
		$rows[] = $row;
		if ( $depth + 1 >= self::MAX_DEPTH ) {
			if ( $inner ) {
				$truncated = true;
			}
			return true;
		}
		foreach ( array_values( $inner ) as $i => $child ) {
			if ( ! self::walk( (array) $child, $path . '.' . $i, $depth + 1, $rows, $truncated ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Position of the $index-th null placeholder in innerContent.
	 *
	 * @param array $content innerContent.
	 * @param int   $index   Inner block index.
	 * @return int|null
	 */
	private static function placeholder( array $content, $index ) {
		$seen = -1;
		foreach ( array_values( $content ) as $pos => $part ) {
			if ( null === $part && ++$seen === $index ) {
				return $pos;
			}
		}
		return null;
	}

	/**
	 * Blocks separated by $sep (top level keeps a blank line between blocks).
	 *
	 * @param array $blocks Blocks.
	 * @param array $sep    Separator entry.
	 * @return array
	 */
	private static function interleave( array $blocks, array $sep ) {
		$out = array();
		foreach ( array_values( $blocks ) as $i => $block ) {
			if ( $i > 0 ) {
				$out[] = $sep;
			}
			$out[] = $block;
		}
		return $out;
	}

	/**
	 * A whitespace-only freeform entry.
	 *
	 * @param string $html Whitespace.
	 * @return array
	 */
	private static function blank( $html ) {
		return array(
			'blockName'    => null,
			'attrs'        => array(),
			'innerBlocks'  => array(),
			'innerHTML'    => $html,
			'innerContent' => array( $html ),
		);
	}

	/**
	 * Block name; classic HTML between blocks reads as core/freeform.
	 *
	 * @param array $block Parsed block.
	 * @return string
	 */
	private static function name( array $block ) {
		return empty( $block['blockName'] ) ? 'core/freeform' : (string) $block['blockName'];
	}

	/**
	 * Short plain-text preview of a block's HTML (also used by wp_get_blocks).
	 *
	 * @param string $html Block innerHTML.
	 * @return string
	 */
	public static function preview( $html ) {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $html ) ) );
		if ( function_exists( 'mb_substr' ) && mb_strlen( $text ) > self::PREVIEW_CHARS ) {
			return mb_substr( $text, 0, self::PREVIEW_CHARS ) . '…';
		}
		return strlen( $text ) > self::PREVIEW_CHARS * 4 ? substr( $text, 0, self::PREVIEW_CHARS * 4 ) . '…' : $text;
	}

	private static function clip( $markup ) {
		$markup = (string) $markup;
		return strlen( $markup ) > self::MAX_ECHO_BYTES ? AI_Site_Connector_Params::cut_utf8( $markup, self::MAX_ECHO_BYTES ) . "\n[truncated]" : $markup;
	}

	/**
	 * The post, when the caller may edit it (block markup of drafts and
	 * private posts is not public).
	 *
	 * @param mixed $post_id Post ID.
	 * @return WP_Post|WP_Error
	 */
	private static function readable_post( $post_id ) {
		$post = get_post( (int) $post_id );
		if ( ! $post ) {
			return self::error( 'asc_post_not_found', 'Post not found.', 404 );
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return self::error( 'asc_forbidden_post', 'You cannot edit this post.', 403 );
		}
		return $post;
	}

	/**
	 * The post whose blocks outline() may list: the rules of wp_get_blocks
	 * (R5SEC-08). A REST-enabled post type only (no customize_changeset or
	 * private non-REST types), the Application Password scoped to the core
	 * item route, then edit_post.
	 *
	 * @param mixed $post_id Post ID.
	 * @return WP_Post|WP_Error
	 */
	private static function outline_post( $post_id ) {
		$post = (int) $post_id > 0 ? get_post( (int) $post_id ) : null;
		if ( ! $post || 'revision' === $post->post_type ) {
			return self::error( 'asc_post_not_found', 'Post not found.', 404 );
		}
		$route = self::rest_route_of( (string) $post->post_type );
		if ( null === $route ) {
			return self::error( 'asc_unsupported_post_type', sprintf( 'Post %1$d is a %2$s, which has no REST route of its own (not registered with show_in_rest, or nested under another object).', (int) $post->ID, (string) $post->post_type ), 400 );
		}
		$scope = AI_Site_Connector_Permissions::require_route_scope( $route . '/' . (int) $post->ID, 'GET' );
		if ( is_wp_error( $scope ) ) {
			return $scope;
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return self::error( 'asc_forbidden_post', 'You cannot edit this post.', 403 );
		}
		return $post;
	}

	/**
	 * Core REST collection route of a post type, or null when the type is
	 * not registered with show_in_rest or its rest_base is nested under
	 * another object (wp_font_face, R54QA-01). Shared with wp_get_blocks and
	 * wp_list_revisions; the rule is the MCP server's post_type_own_route(), so
	 * every tool answers the same for the same post (R53QA-02).
	 *
	 * @param string $post_type Post type slug.
	 * @return string|null Route such as /wp/v2/posts.
	 */
	public static function rest_route_of( $post_type ) {
		return AI_Site_Connector_MCP_Server::post_type_own_route( (string) $post_type );
	}

	private static function not_found( array $path, $count ) {
		return self::error(
			'asc_block_not_found',
			sprintf( 'No block at path %1$s (that level has %2$d block(s), numbered from 0). List the blocks first.', implode( '.', $path ), $count ),
			404
		);
	}

	private static function error( $code, $message, $status, $extra = array() ) {
		return new WP_Error( $code, $message, array_merge( array( 'status' => $status ), $extra ) );
	}
}
