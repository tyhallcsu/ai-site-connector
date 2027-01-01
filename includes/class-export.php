<?php
/**
 * Export / GitHub-sync helper.
 *
 * Generates structured JSON manifests of the things AI agents need to
 * keep a sibling repo in sync with a live WP install: media library,
 * recent content changes, individual page bodies, and a site overview.
 *
 * Does not call the GitHub API. Outputs are intended for a downstream
 * agent / script to commit. Admin downloads are generated in memory; private
 * content is never persisted to a publicly served uploads directory.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Export {

	public static function register_hooks() {
		// REST routes wired in class-rest-controller.php.
	}

	/**
	 * Export every (or page-limited) attachment as a media manifest array.
	 *
	 * @param array $args {
	 *   @type int $limit    Max attachments (default 1000, hard cap 5000).
	 *   @type int $offset   Skip first N.
	 *   @type int $after_id Resume after this attachment ID (keyset; not with offset).
	 *   @type bool $include_sha256 Compute SHA-256 of local file (default false; skipped for remote-hosted media).
	 * }
	 * @return array|WP_Error
	 */
	public static function media_manifest( $args = array() ) {
		$started = microtime( true );
		$args = wp_parse_args(
			$args,
			array(
				'limit'          => 1000,
				'offset'         => 0,
				'include_sha256' => false,
			)
		);
		$limit    = max( 1, min( 5000, (int) $args['limit'] ) );
		$offset   = max( 0, (int) $args['offset'] );
		$after_id = isset( $args['after_id'] ) ? (int) $args['after_id'] : 0;
		$keyset   = AI_Site_Connector_Content_Inventory::check_after_id( $after_id, $offset );
		if ( is_wp_error( $keyset ) ) {
			return $keyset;
		}
		/** Filter the per-request hash time budget; at most 20 seconds. */
		$seconds  = max( 0.001, min( 20.0, (float) apply_filters( 'ai_site_connector_media_manifest_time_budget', 20.0 ) ) );
		$deadline = $started + $seconds;

		// Keyset paging with after_id (PERF-10).
		$query = AI_Site_Connector_Content_Inventory::id_query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => $limit,
				'offset'         => $offset,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'no_found_rows'  => false,
				'ignore_sticky_posts' => true,
			),
			$after_id
		);
		if ( is_wp_error( $query ) ) {
			return $query;
		}

		$items   = array();
		$omitted = 0;
		$scanned = 0;
		$time_exhausted = false;
		self::prime_attachment_parents( $query->posts );
		foreach ( $query->posts as $att ) {
			if ( $args['include_sha256'] && microtime( true ) >= $deadline ) {
				$time_exhausted = true;
				break;
			}
			if ( ! self::can_read_attachment( $att ) ) {
				++$omitted;
				++$scanned;
				continue;
			}
			$item = self::build_media_item( $att, (bool) $args['include_sha256'], $deadline );
			if ( null === $item ) {
				// Retry this attachment at next_offset; a partial hash is invalid.
				$time_exhausted = true;
				break;
			}
			$items[] = $item;
			++$scanned;
		}
		// With after_id, found_posts counts only the attachments after it.
		$total = (int) $query->found_posts;
		$more  = $after_id > 0 ? $scanned < $total : $offset + $scanned < $total;

		return array(
			'generated_at'      => gmdate( 'c' ),
			'site_url'          => home_url(),
			'count'             => count( $items ),
			'total'             => $total,
			'omitted_forbidden' => $omitted,
			'limit'             => $limit,
			'offset'            => $offset,
			'next_offset'       => $more && 0 === $after_id ? $offset + $scanned : null,
			'after_id'          => $after_id,
			// Attachments processed so far; a time-budget stop resumes at the unfinished one.
			'next_after_id'     => 0 === $scanned && $more && $after_id > 0 ? $after_id : AI_Site_Connector_Content_Inventory::next_after_id( array_slice( $query->posts, 0, $scanned ), $more ),
			'time_budget_exhausted' => $time_exhausted,
			'items'             => $items,
		);
	}

	/** Defaults for media_manifest_all(). */
	const FULL_MANIFEST_PAGE_SIZE = 1000;
	const FULL_MANIFEST_MAX_ITEMS = 50000;
	const FULL_MANIFEST_SECONDS   = 20.0;

	/**
	 * WP_Query var carrying the recent-changes keyset cursor (R21API-01).
	 */
	const RECENT_CURSOR_VAR = 'ai_site_connector_recent_cursor';

	/**
	 * The whole media manifest in one array, for writing to disk (QAL-04):
	 * walks media_manifest() pages with keyset paging until the library is
	 * done, the item cap or the time budget is reached. When it stops early
	 * `complete` is false and `next_after_id` says where to resume, so the
	 * caller can warn instead of silently saving a partial manifest.
	 *
	 * @param array $args {
	 *   @type int   $page_size Attachments per page (1..5000, default 1000).
	 *   @type int   $max_items Stop after this many items (default 50000; filterable).
	 *   @type float $seconds   Wall-clock budget (default 20).
	 * }
	 * @return array|WP_Error media_manifest() shape plus complete, truncated_reason, pages.
	 */
	public static function media_manifest_all( $args = array() ) {
		$started = microtime( true );
		$args    = wp_parse_args(
			$args,
			array(
				'page_size' => self::FULL_MANIFEST_PAGE_SIZE,
				/** Filter the most media items an admin "Download export" includes. */
				'max_items' => (int) apply_filters( 'ai_site_connector_media_export_max_items', self::FULL_MANIFEST_MAX_ITEMS ),
				'seconds'   => self::FULL_MANIFEST_SECONDS,
			)
		);
		$page_size = max( 1, min( 5000, (int) $args['page_size'] ) );
		$max_items = max( 1, (int) $args['max_items'] );
		$seconds   = max( 0.001, (float) $args['seconds'] );

		$items    = array();
		$omitted  = 0;
		$after_id = 0;
		$pages    = 0;
		$total    = null;
		$reason   = '';
		while ( true ) {
			$page = self::media_manifest(
				array(
					'limit'    => min( $page_size, $max_items - count( $items ) ),
					'after_id' => $after_id,
				)
			);
			if ( is_wp_error( $page ) ) {
				return $page;
			}
			++$pages;
			if ( null === $total ) {
				// The first page counts the whole library.
				$total = (int) $page['total'];
			}
			$items    = array_merge( $items, $page['items'] );
			$omitted += (int) $page['omitted_forbidden'];
			$next     = $page['next_after_id'];
			if ( null === $next ) {
				break;
			}
			$after_id = (int) $next;
			if ( count( $items ) >= $max_items ) {
				$reason = 'max_items';
				break;
			}
			if ( microtime( true ) - $started >= $seconds ) {
				$reason = 'time_budget';
				break;
			}
		}

		return array(
			'generated_at'      => gmdate( 'c' ),
			'site_url'          => home_url(),
			'count'             => count( $items ),
			'total'             => (int) $total,
			'omitted_forbidden' => $omitted,
			'complete'          => '' === $reason,
			'truncated_reason'  => $reason,
			'next_after_id'     => '' === $reason ? null : $after_id,
			'pages'             => $pages,
			'items'             => $items,
		);
	}

	private static function build_media_item( $att, $include_sha256, $deadline ) {
		$id       = (int) $att->ID;
		$url      = (string) wp_get_attachment_url( $id );
		$path     = (string) get_attached_file( $id );
		$alt      = (string) get_post_meta( $id, '_wp_attachment_image_alt', true );
		$mime     = (string) get_post_mime_type( $id );
		$size     = 0;
		$sha256   = '';
		if ( $path && file_exists( $path ) ) {
			$size = (int) filesize( $path );
			if ( $include_sha256 && $size > 0 && $size <= 200 * 1024 * 1024 ) {
				// Skip very large files to avoid 30+ second hashing — the
				// caller can request individual hashes via a follow-up if needed.
				$h = AI_Site_Connector_Media_Audit::hash_file_until( $path, $deadline );
				if ( null === $h ) {
					return null;
				}
				if ( is_string( $h ) ) {
					$sha256 = $h;
				}
			}
		}

		return array(
			'attachment_id' => $id,
			'url'           => $url,
			'filename'      => $path ? basename( $path ) : basename( $url ),
			'title'         => (string) $att->post_title,
			'alt'           => $alt,
			'caption'       => (string) $att->post_excerpt,
			'description'   => (string) $att->post_content,
			'attached_to'   => (int) $att->post_parent,
			'mime_type'     => $mime,
			'size_bytes'    => $size,
			'sha256'        => $sha256,
			'modified_gmt'  => self::gmt_date( $att->post_modified_gmt, $att->post_modified ),
		);
	}

	/**
	 * Load every distinct parent post of a page of attachments in one query,
	 * so can_read_attachment() does not run one SELECT per parent (R56QA-01).
	 * WP_Query caches only the attachment rows themselves.
	 *
	 * @param array $attachments Attachment posts.
	 */
	public static function prime_attachment_parents( $attachments ) {
		$parents = array();
		foreach ( (array) $attachments as $att ) {
			$parent = is_object( $att ) ? (int) $att->post_parent : 0;
			if ( $parent > 0 ) {
				$parents[ $parent ] = $parent;
			}
		}
		if ( $parents ) {
			_prime_post_caches( array_values( $parents ), false, false );
		}
	}

	/**
	 * Attached media follows its parent post's visibility; unattached media
	 * is visible to anyone who can use the Media Library. Explicit because
	 * read_post only maps inherit-status attachments to the parent on newer
	 * WordPress versions (on 5.6 it falls through to edit_post).
	 *
	 * @param WP_Post $att Attachment.
	 */
	public static function can_read_attachment( $att ) {
		$parent = (int) $att->post_parent;
		if ( $parent > 0 && get_post( $parent ) ) {
			return current_user_can( 'read_post', $parent );
		}
		return current_user_can( 'upload_files' ) || current_user_can( 'edit_post', $att->ID );
	}

	/**
	 * GMT date, derived from the local column when WordPress stored the zero
	 * date (never-published drafts).
	 */
	private static function gmt_date( $gmt, $local ) {
		$gmt = (string) $gmt;
		return ( '' === $gmt || '0000-00-00 00:00:00' === $gmt ) ? get_gmt_from_date( (string) $local ) : $gmt;
	}

	/**
	 * Recent content changes across posts + pages. Useful to surface "what
	 * changed since the last sync" without scanning everything.
	 *
	 * @param array $args {
	 *   @type int $limit  default 50, cap 500
	 *   @type string $since  ISO-8601 datetime (UTC). When set, only newer rows.
	 *   @type string[] $post_types  default ['post','page']. Must be content
	 *                               types the inventory exports (no wp_block,
	 *                               wp_template, wp_navigation, changesets...).
	 *   @type string $cursor  next_cursor of the previous page (R21API-01).
	 * }
	 * @return array|WP_Error WP_Error (400) for an unsupported post type or
	 *                        an invalid cursor.
	 */
	public static function recent_changes( $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'limit'      => 50,
				'since'      => '',
				'post_types' => array( 'post', 'page' ),
				'cursor'     => '',
			)
		);
		$cursor = null;
		if ( '' !== (string) $args['cursor'] ) {
			$cursor = self::resolve_recent_cursor( (string) $args['cursor'] );
			if ( null === $cursor ) {
				return new WP_Error(
					'rest_invalid_param',
					__( 'cursor is not a valid recent-changes cursor, or it has expired. Pass next_cursor from the previous page unchanged, or start again without a cursor.', 'ai-site-connector' ),
					array( 'status' => 400, 'param' => 'cursor' )
				);
			}
		}
		$limit = max( 1, min( 500, (int) $args['limit'] ) );
		$types = AI_Site_Connector_Params::key_filter( 'post_types', $args['post_types'] );
		if ( is_wp_error( $types ) ) {
			// Keep this listing's error code for every bad argument.
			return new WP_Error( 'rest_invalid_param', $types->get_error_message(), $types->get_error_data() );
		}
		if ( empty( $types ) ) {
			$types = array( 'post', 'page' );
		}
		// Same allowlist as the content inventory (SEC2-12): internal types
		// such as wp_block, wp_template, wp_navigation or customize_changeset
		// are never listed.
		$allowed = AI_Site_Connector_Content_Inventory::allowed_post_types();
		$bad     = array_diff( $types, $allowed );
		if ( ! empty( $bad ) ) {
			return new WP_Error(
				'rest_invalid_param',
				sprintf(
					/* translators: 1: rejected post types, 2: allowed post types. */
					__( 'Unsupported post_types: %1$s. Allowed: %2$s.', 'ai-site-connector' ),
					implode( ',', $bad ),
					implode( ',', $allowed )
				),
				array( 'status' => 400, 'param' => 'post_types' )
			);
		}
		$query_args = array(
			'post_type'      => $types,
			'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
			// One extra row tells whether another page exists (R21API-01).
			'posts_per_page' => $limit + 1,
			// ID breaks ties so the keyset cursor never skips or repeats rows.
			'orderby'        => array(
				'modified' => 'DESC',
				'ID'       => 'DESC',
			),
		);
		if ( '' !== (string) $args['since'] ) {
			$since_gmt = AI_Site_Connector_Content_Inventory::parse_full_date( $args['since'] );
			if ( null === $since_gmt ) {
				// R18API-01: never drop the filter silently and echo it
				// back as if it applied; match the content inventory.
				// R61API-02: a bare year is not a date either.
				return new WP_Error(
					'rest_invalid_param',
					__( 'since must be a full date (YYYY-MM-DD) with an optional time, for example 2026-01-31T14:00:00Z.', 'ai-site-connector' ),
					array( 'status' => 400, 'param' => 'since' )
				);
			}
			// Local column: never-published drafts keep a zero
			// post_modified_gmt, so the GMT column would drop them.
			$query_args['date_query'] = array(
				array(
					'column' => 'post_modified',
					'after'  => get_date_from_gmt( $since_gmt ),
				),
			);
		}
		if ( null !== $cursor ) {
			$query_args[ self::RECENT_CURSOR_VAR ] = $cursor;
			add_filter( 'posts_pre_query', array( __CLASS__, 'apply_recent_cursor' ), 10, 2 );
		}
		try {
			// Third-party query filters must not reshape this service listing; the posts_pre_query cursor still runs.
			// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters
			$query = new WP_Query( $query_args + array( 'suppress_filters' => true, 'no_found_rows' => true, 'ignore_sticky_posts' => true ) );
		} finally {
			if ( null !== $cursor ) {
				remove_filter( 'posts_pre_query', array( __CLASS__, 'apply_recent_cursor' ), 10 );
			}
		}
		if ( null !== $cursor && $query->get( self::RECENT_CURSOR_VAR . '_failed' ) ) {
			return new WP_Error( 'asc_keyset_unavailable', 'cursor pagination is unavailable on this site.', array( 'status' => 500 ) );
		}
		$posts    = is_array( $query->posts ) ? $query->posts : array();
		$has_more = count( $posts ) > $limit;
		$posts    = array_slice( $posts, 0, $limit );
		$last     = $has_more ? end( $posts ) : false;
		$items    = array();
		$omitted  = 0;
		$hidden   = array();
		foreach ( $posts as $p ) {
			if ( ! current_user_can( 'edit_post', $p->ID ) ) {
				++$omitted;
				$hidden[ (int) $p->ID ] = true;
				continue;
			}
			$items[] = array(
				'id'             => (int) $p->ID,
				'type'           => $p->post_type,
				'status'         => $p->post_status,
				'title'          => $p->post_title,
				'slug'           => $p->post_name,
				'permalink'      => get_permalink( $p->ID ),
				'modified_gmt'   => self::gmt_date( $p->post_modified_gmt, $p->post_modified ),
				'author_id'      => (int) $p->post_author,
				'content_length' => strlen( (string) $p->post_content ),
				'content_hash'   => hash( 'sha256', (string) $p->post_content ),
			);
		}

		return array(
			'generated_at' => gmdate( 'c' ),
			'site_url'     => home_url(),
			'since'             => (string) $args['since'],
			'count'             => count( $items ),
			'omitted_forbidden' => $omitted,
			// count < limit does not prove the list is complete (omitted
			// rows count toward the page); has_more does.
			'has_more'          => $has_more,
			'next_cursor'       => $last ? self::next_recent_cursor( $last, isset( $hidden[ (int) $last->ID ] ) ) : null,
			'items'             => $items,
		);
	}

	/**
	 * Opaque recent-changes cursor: the (post_modified, ID) of the last row
	 * of a page, as YYYYMMDDhhmmss-ID.
	 *
	 * @param string $modified Local post_modified of the last row.
	 * @param int    $id       Its ID.
	 * @return string
	 */
	public static function encode_recent_cursor( $modified, $id ) {
		return preg_replace( '/\D/', '', (string) $modified ) . '-' . (int) $id;
	}

	/**
	 * @param string $cursor Cursor from encode_recent_cursor().
	 * @return array|null { modified: string, id: int }, or null when invalid.
	 */
	public static function decode_recent_cursor( $cursor ) {
		if ( ! preg_match( '/^(\d{4})(\d{2})(\d{2})(\d{2})(\d{2})(\d{2})-([1-9]\d{0,18})$/D', (string) $cursor, $m ) ) {
			return null;
		}
		return array(
			'modified' => sprintf( '%s-%s-%s %s:%s:%s', $m[1], $m[2], $m[3], $m[4], $m[5], $m[6] ),
			'id'       => (int) $m[7],
		);
	}

	/**
	 * next_cursor for a page ending at $last (R22SEC-06, R22API-02).
	 *
	 * Every issued cursor is bound to the user and cannot be forged, so a
	 * caller can only resume at positions this plugin handed them:
	 * - an editable last row: its plain position plus an HMAC
	 *   (YYYYMMDDhhmmss-ID.sig), which reveals nothing the caller could
	 *   not already see;
	 * - a row the caller cannot edit: the position sealed with
	 *   AI_Site_Connector_Secret_Box ('s' + hex), so no server state is
	 *   stored and its ID and modified time stay hidden;
	 * - the same, without libsodium: a deterministic token ('t' + 32 hex)
	 *   derived from (user, position) whose transient is written once and
	 *   reused, so repeated pages never add rows.
	 *
	 * @param object $last   Last row of the page.
	 * @param bool   $hidden Whether the caller cannot edit it.
	 * @return string
	 */
	private static function next_recent_cursor( $last, $hidden ) {
		$plain = self::encode_recent_cursor( (string) $last->post_modified, (int) $last->ID );
		$user  = (int) get_current_user_id();
		if ( ! $hidden ) {
			return $plain . '.' . self::recent_cursor_mac( 'plain', $user, $plain );
		}
		$sealed = AI_Site_Connector_Secret_Box::seal( array( 'p' => $plain ), self::recent_cursor_context( $user ) );
		if ( '' !== $sealed && 0 === strpos( $sealed, AI_Site_Connector_Secret_Box::PREFIX ) ) {
			return 's' . substr( $sealed, strlen( AI_Site_Connector_Secret_Box::PREFIX ) );
		}
		$token  = self::recent_cursor_mac( 'token', $user, $plain );
		$key    = self::RECENT_CURSOR_VAR . '_' . $token;
		$stored = get_transient( $key );
		if ( ! is_array( $stored ) || ! isset( $stored['modified'], $stored['id'], $stored['user'] ) || (int) $stored['user'] !== $user ) {
			set_transient(
				$key,
				array(
					'modified' => (string) $last->post_modified,
					'id'       => (int) $last->ID,
					'user'     => $user,
				),
				DAY_IN_SECONDS
			);
		}
		return 't' . $token;
	}

	/**
	 * Secret_Box context for one user's hidden-row cursors.
	 *
	 * @param int $user User ID.
	 * @return string
	 */
	private static function recent_cursor_context( $user ) {
		return 'recent-cursor|' . (int) $user;
	}

	/**
	 * 32-hex HMAC over (purpose, user, plain cursor), keyed by wp_salt().
	 *
	 * @param string $purpose 'plain' (signature) or 'token' (transient key).
	 * @param int    $user    User ID.
	 * @param string $plain   encode_recent_cursor() output.
	 * @return string
	 */
	private static function recent_cursor_mac( $purpose, $user, $plain ) {
		return substr( hash_hmac( 'sha256', 'ai-site-connector-recent-cursor|' . $purpose . '|' . (int) $user . '|' . $plain, wp_salt( 'auth' ) ), 0, 32 );
	}

	/**
	 * Resolve a cursor to its (post_modified, ID) position.
	 *
	 * An unsigned plain cursor (issued by 0.33.0) is accepted only when it
	 * points at an existing row the caller can edit, at that row's current
	 * modified time: otherwise any crafted position would let a caller
	 * binary-search hidden rows through has_more and omitted_forbidden.
	 *
	 * @param string $cursor next_cursor from a previous page.
	 * @return array|null { modified: string, id: int }, or null when invalid,
	 *                    expired, forged or issued to another user.
	 */
	private static function resolve_recent_cursor( $cursor ) {
		if ( preg_match( '/^(\d{14}-[1-9]\d{0,18})\.([a-f0-9]{32})$/D', $cursor, $m ) ) {
			return hash_equals( self::recent_cursor_mac( 'plain', (int) get_current_user_id(), $m[1] ), $m[2] ) ? self::decode_recent_cursor( $m[1] ) : null;
		}
		if ( preg_match( '/^s([a-f0-9]{2,1024})$/D', $cursor, $m ) ) {
			$open = AI_Site_Connector_Secret_Box::open( AI_Site_Connector_Secret_Box::PREFIX . $m[1], self::recent_cursor_context( (int) get_current_user_id() ) );
			return is_array( $open ) && isset( $open['p'] ) && is_string( $open['p'] ) ? self::decode_recent_cursor( $open['p'] ) : null;
		}
		if ( preg_match( '/^t([a-f0-9]{32})$/D', $cursor, $m ) ) {
			$stored = get_transient( self::RECENT_CURSOR_VAR . '_' . $m[1] );
			if ( ! is_array( $stored ) || ! isset( $stored['modified'], $stored['id'], $stored['user'] ) || (int) $stored['user'] !== (int) get_current_user_id() ) {
				return null;
			}
			return self::decode_recent_cursor( self::encode_recent_cursor( (string) $stored['modified'], (int) $stored['id'] ) );
		}
		$pos = self::decode_recent_cursor( $cursor );
		if ( null === $pos ) {
			return null;
		}
		$post = get_post( $pos['id'] );
		if ( ! is_object( $post ) || (string) $post->post_modified !== $pos['modified'] || ! current_user_can( 'edit_post', $pos['id'] ) ) {
			return null;
		}
		return $pos;
	}

	/**
	 * posts_pre_query callback for recent_changes(): resume strictly after
	 * the cursor row in (post_modified DESC, ID DESC) order. Runs even with
	 * suppress_filters, like Content_Inventory::apply_after_id().
	 *
	 * @param array|null     $posts Short-circuit result so far.
	 * @param WP_Query|mixed $query Query.
	 * @return array|null
	 */
	public static function apply_recent_cursor( $posts, $query ) {
		global $wpdb;
		if ( null !== $posts || ! is_object( $query ) || ! method_exists( $query, 'get' ) ) {
			return $posts;
		}
		$cursor = $query->get( self::RECENT_CURSOR_VAR );
		if ( ! is_array( $cursor ) || ! isset( $cursor['modified'], $cursor['id'] ) ) {
			return $posts;
		}
		$col   = $wpdb->posts . '.post_modified';
		$cond  = $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- column name only.
			"( {$col} < %s OR ( {$col} = %s AND {$wpdb->posts}.ID < %d ) )",
			(string) $cursor['modified'],
			(string) $cursor['modified'],
			(int) $cursor['id']
		);
		$count = 0;
		// $cond holds only digits, dashes, colons and spaces from the
		// validated cursor, so it is safe as a replacement string.
		$query->request = preg_replace( '/\bWHERE 1=1\b/', 'WHERE 1=1 AND ' . $cond, (string) $query->request, 1, $count );
		if ( 1 !== $count ) {
			// Never return the first page again as if it were the next one.
			$query->set( self::RECENT_CURSOR_VAR . '_failed', true );
			return array();
		}
		return null;
	}

	/**
	 * Export a single page/post's content for repo storage.
	 *
	 * @param int $post_id
	 * @return array|WP_Error
	 */
	public static function page_content( $post_id ) {
		$post = get_post( (int) $post_id );
		// R18SEC-01: types outside the inventory allowlist (privacy
		// requests, hidden plugin types, templates) answer exactly like
		// an unknown id, so the reply never reveals that the post exists.
		if ( ! $post || ! in_array( $post->post_type, AI_Site_Connector_Content_Inventory::allowed_post_types(), true ) ) {
			return new WP_Error( 'rest_post_invalid_id', __( 'Post not found.', 'ai-site-connector' ), array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return new WP_Error( 'rest_forbidden', __( 'You do not have permission to read this post.', 'ai-site-connector' ), array( 'status' => 403 ) );
		}

		return array(
			'id'              => (int) $post->ID,
			'type'            => $post->post_type,
			'status'          => $post->post_status,
			'title'           => $post->post_title,
			'slug'            => $post->post_name,
			'author_id'       => (int) $post->post_author,
			'permalink'       => get_permalink( $post->ID ),
			'modified_gmt'    => self::gmt_date( $post->post_modified_gmt, $post->post_modified ),
			'created_gmt'     => self::gmt_date( $post->post_date_gmt, $post->post_date ),
			'content'         => (string) $post->post_content,
			'excerpt'         => (string) $post->post_excerpt,
			'featured_image'  => array(
				'attachment_id' => (int) get_post_thumbnail_id( $post->ID ),
				'url'           => (string) get_the_post_thumbnail_url( $post->ID, 'full' ),
			),
			'meta_keys'       => array_values( array_filter( array_keys( (array) get_post_meta( $post->ID ) ), array( __CLASS__, 'is_public_meta_key' ) ) ),
		);
	}

	/**
	 * Whole-site overview manifest — combines counts, recent changes, and
	 * detected capabilities into one snapshot.
	 *
	 * @return array
	 */
	public static function site_manifest() {
		$counts = array(
			'posts'       => (int) wp_count_posts( 'post' )->publish,
			'pages'       => (int) wp_count_posts( 'page' )->publish,
			'attachments' => (int) wp_count_posts( 'attachment' )->inherit,
		);
		return array(
			'generated_at'   => gmdate( 'c' ),
			'site_url'       => home_url(),
			'plugin_version' => defined( 'AI_SITE_CONNECTOR_VERSION' ) ? AI_SITE_CONNECTOR_VERSION : '',
			'counts'         => $counts,
			'recent_changes' => self::recent_changes( array( 'limit' => 20 ) ),
			'detected'       => class_exists( 'AI_Site_Connector_Diagnostics' )
				? AI_Site_Connector_Diagnostics::generate()['detected']
				: array(),
		);
	}

	/**
	 * Prepare an authenticated JSON download without writing public files.
	 *
	 * @param string         $kind Export kind.
	 * @param array|WP_Error $data Manifest or generation error.
	 * @return array|WP_Error Filename, JSON body and byte count.
	 */
	public static function prepare_download( $kind, $data ) {
		if ( ! in_array( $kind, array( 'media-manifest', 'recent-changes', 'site-manifest' ), true ) ) {
			return new WP_Error( 'rest_invalid_param', __( 'Unknown export kind.', 'ai-site-connector' ), array( 'status' => 400 ) );
		}
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$json = wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		if ( false === $json ) {
			return new WP_Error( 'rest_export_failed', __( 'Could not JSON-encode export.', 'ai-site-connector' ), array( 'status' => 500 ) );
		}
		return array(
			'filename' => $kind . '-' . gmdate( 'Ymd-His' ) . '.json',
			'body'     => $json,
			'bytes'    => strlen( $json ),
		);
	}

	/** Public-meta filter callback — drop private `_meta` keys from the list. */
	public static function is_public_meta_key( $key ) {
		return is_string( $key ) && '' !== $key && '_' !== substr( $key, 0, 1 );
	}
}
