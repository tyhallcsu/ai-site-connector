<?php
/**
 * Site-wide search and replace in post titles, excerpts and content (FEAT-06).
 *
 * Safety model:
 *  - Dry-run by default, and mandatory: a real run must pass the plan_token
 *    of a dry run with the same arguments. The token covers the matched
 *    posts and their modification times, so if anything changed since the
 *    preview the real run is refused (asc_plan_changed) and must be
 *    previewed again.
 *  - Each post goes through AI_Site_Connector_Content_Update::update():
 *    the same validation, per-post edit_post check, kses guard, snapshot
 *    and rollback as wp_update_content. Every changed post gets its own
 *    snapshot_id for wp_rollback_content.
 *  - Bounded: at most MAX_LIMIT posts per call, paged by after_id. Only
 *    post_title, post_excerpt and post_content are searched and changed:
 *    never post meta, options or serialized data.
 *  - Real writes need the write_content tool permission. Dry runs list
 *    titles and diffs of current values, so they need read_content
 *    (R22SEC-04).
 *  - The plan_token ("v2.<issued_at>.<hmac>") expires an hour after the
 *    dry run (filter ai_site_connector_search_replace_plan_ttl; 410
 *    asc_plan_expired) and is bound to the user, Application Password and
 *    blog that ran it (R22SEC-05, as R5SEC-09 did for batch).
 *  - Only posts the caller can edit are searched: others' posts are never
 *    listed and never affect has_more/next_after_id, so the search string
 *    cannot probe drafts or private posts the caller may not read.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Content_Search_Replace {

	const FIELDS        = array( 'title', 'excerpt', 'content' );
	const COLUMNS       = array(
		'title'   => 'post_title',
		'excerpt' => 'post_excerpt',
		'content' => 'post_content',
	);
	const MIN_SEARCH    = 3;
	const MAX_STRING    = 1000;
	const MAX_LIMIT     = 50;
	const DEFAULT_LIMIT = 20;
	const MAX_ROUNDS    = 20;

	/** Version prefix of the plan_token format (issued_at + HMAC). */
	const TOKEN_VERSION = 'v2';

	/** Domain tag mixed into the HMAC so no other plugin token can collide. */
	const TOKEN_DOMAIN = 'asc-search-replace|';

	/** Default plan lifetime in seconds (filter: ai_site_connector_search_replace_plan_ttl). */
	const TOKEN_TTL = 3600;

	/** Clock skew tolerated for an issued_at in the future, in seconds. */
	const TOKEN_SKEW = 60;

	/**
	 * Preview (default) or apply a search and replace.
	 *
	 * @param array $args {
	 *     @type string          $search         Text to find (case-sensitive by default).
	 *     @type string          $replace        Replacement ('' removes).
	 *     @type string[]|string $fields         title, excerpt, content (default all).
	 *     @type string[]|string $post_types     Default: every type wp_update_content may change.
	 *     @type string[]|string $statuses       Default: draft, pending, publish, private, future.
	 *     @type bool            $case_sensitive Default true.
	 *     @type int             $limit          Posts per call (1-50, default 20).
	 *     @type int             $after_id       Resume after this post ID.
	 *     @type bool            $dry_run        Default true.
	 *     @type string          $plan_token     From the dry run; required to apply.
	 *     @type bool            $text_diff      Dry runs: add a unified diff of each content change.
	 * }
	 * @return array|WP_Error
	 */
	public static function run( array $args ) {
		$opts = self::normalise( $args );
		if ( is_wp_error( $opts ) ) {
			return $opts;
		}
		$dry_run = rest_sanitize_boolean( isset( $args['dry_run'] ) ? $args['dry_run'] : true );
		if ( $dry_run ) {
			// R22SEC-04: the preview lists titles, statuses and diffs.
			$read = AI_Site_Connector_Content_Update::read_gate();
			if ( is_wp_error( $read ) ) {
				return $read;
			}
		}

		list( $posts, $has_more, $next_after_id ) = self::find_editable( $opts );
		$items = array();
		foreach ( $posts as $post ) {
			$changes     = array();
			$occurrences = 0;
			$current     = array();
			foreach ( $opts['fields'] as $field ) {
				$col               = self::COLUMNS[ $field ];
				$current[ $field ] = (string) $post->$col;
				$n   = 0;
				$new = $opts['case_sensitive']
					? str_replace( $opts['search'], $opts['replace'], (string) $post->$col, $n )
					: str_ireplace( $opts['search'], $opts['replace'], (string) $post->$col, $n );
				if ( $n > 0 ) {
					$changes[ $field ] = $new;
					$occurrences      += $n;
				}
			}
			if ( ! $changes ) {
				continue; // Matched only through the database collation.
			}
			$items[] = array(
				'post_id'      => (int) $post->ID,
				'post_type'    => $post->post_type,
				'status'       => $post->post_status,
				'title'        => $post->post_title,
				'fields'       => array_keys( $changes ),
				'occurrences'  => $occurrences,
				'modified_gmt' => (string) $post->post_modified_gmt,
				'source_hash'  => hash( 'sha256', (string) wp_json_encode( $current ) ),
				'changes'      => $changes,
			);
		}

		$result = array(
			'dry_run'       => $dry_run,
			'applied'       => false,
			'search'        => $opts['search'],
			'replace'       => $opts['replace'],
			'fields'        => $opts['fields'],
			'matched'       => count( $items ),
			'occurrences'   => array_sum( wp_list_pluck( $items, 'occurrences' ) ),
			'items'         => array(),
			'skipped'       => array(),
			'has_more'      => $has_more,
			'next_after_id' => $next_after_id,
			'plan_token'    => '',
		);

		if ( $dry_run ) {
			foreach ( $items as $item ) {
				$res = AI_Site_Connector_Content_Update::update(
					$item['post_id'],
					$item['changes'],
					array(
						'dry_run'   => true,
						'text_diff' => ! empty( $args['text_diff'] ),
					)
				);
				$result['items'][] = self::item( $item, $res );
			}
			$result['plan_token'] = $items ? self::token( $opts, $items ) : '';
			$result['reason']     = $items ? 'dry_run' : 'no_matches';
			return $result;
		}

		$given = isset( $args['plan_token'] ) ? (string) $args['plan_token'] : '';
		if ( '' === $given ) {
			return self::error( 'asc_plan_token_required', 'Run a dry run first and pass its plan_token with dry_run=false.', 400 );
		}
		$check = self::verify( $given, $opts, $items );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$gate = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_WRITE_CONTENT );
		if ( is_wp_error( $gate ) ) {
			return $gate;
		}
		$changed = 0;
		foreach ( $items as $item ) {
			$res = AI_Site_Connector_Content_Update::update(
				$item['post_id'],
				$item['changes'],
				array(
					'dry_run'               => false,
					'expected_modified_gmt' => $item['modified_gmt'],
				)
			);
			$row               = self::item( $item, $res );
			$changed          += ! empty( $row['applied'] ) ? 1 : 0;
			$result['items'][] = $row;
		}
		$result['applied'] = $changed > 0;
		$result['changed'] = $changed;
		$result['reason']  = count( $items ) === $changed ? 'ok' : ( $changed ? 'partial' : 'none_applied' );
		if ( class_exists( 'AI_Site_Connector_Audit_Log' ) ) {
			AI_Site_Connector_Audit_Log::record(
				'content_search_replace',
				array(
					'tool'    => AI_Site_Connector_Permissions::TOOL_WRITE_CONTENT,
					'message' => sprintf( 'Search and replace changed %d of %d post(s) (%s); each has its own snapshot.', $changed, count( $items ), implode( ',', $opts['fields'] ) ),
				)
			);
		}
		return $result;
	}

	/**
	 * Response row for one post: the update result without the new values.
	 */
	private static function item( array $item, $res ) {
		unset( $item['changes'], $item['modified_gmt'], $item['source_hash'] );
		if ( is_wp_error( $res ) ) {
			$item['applied'] = false;
			$item['error']   = array(
				'code'    => $res->get_error_code(),
				'message' => $res->get_error_message(),
			);
			return $item;
		}
		$item['applied']     = ! empty( $res['applied'] );
		$item['reason']      = (string) $res['reason'];
		$item['diff']        = $res['diff'];
		$item['snapshot_id'] = (string) $res['snapshot_id'];
		return $item;
	}

	/**
	 * Validate and normalise arguments.
	 *
	 * @return array|WP_Error
	 */
	private static function normalise( array $args ) {
		$search  = isset( $args['search'] ) ? $args['search'] : null;
		$replace = isset( $args['replace'] ) ? $args['replace'] : null;
		if ( ! is_string( $search ) || strlen( $search ) < self::MIN_SEARCH || strlen( $search ) > self::MAX_STRING ) {
			return self::error( 'asc_invalid_search', sprintf( 'search must be a string of %d to %d bytes.', self::MIN_SEARCH, self::MAX_STRING ), 400 );
		}
		if ( ! is_string( $replace ) || strlen( $replace ) > self::MAX_STRING ) {
			return self::error( 'asc_invalid_replace', sprintf( 'replace must be a string of at most %d bytes (empty removes the text).', self::MAX_STRING ), 400 );
		}
		if ( $search === $replace ) {
			return self::error( 'asc_invalid_replace', 'replace is the same as search.', 400 );
		}
		$fields = self::list_arg( isset( $args['fields'] ) ? $args['fields'] : array(), self::FIELDS );
		$types  = self::list_arg( isset( $args['post_types'] ) ? $args['post_types'] : array(), AI_Site_Connector_Content_Update::writable_post_types() );
		$status = self::list_arg( isset( $args['statuses'] ) ? $args['statuses'] : array(), AI_Site_Connector_Content_Update::CORE_STATUSES );
		foreach ( array(
			'fields'     => $fields,
			'post_types' => $types,
			'statuses'   => $status,
		) as $name => $list ) {
			if ( is_wp_error( $list ) ) {
				return self::error( 'asc_invalid_' . $name, sprintf( '%s: %s', $name, $list->get_error_message() ), 400 );
			}
		}
		$limit = isset( $args['limit'] ) ? (int) $args['limit'] : self::DEFAULT_LIMIT;
		return array(
			'search'         => $search,
			'replace'        => $replace,
			'fields'         => $fields,
			'post_types'     => $types,
			'statuses'       => $status,
			'case_sensitive' => isset( $args['case_sensitive'] ) ? rest_sanitize_boolean( $args['case_sensitive'] ) : true,
			'limit'          => max( 1, min( self::MAX_LIMIT, $limit ) ),
			'after_id'       => max( 0, isset( $args['after_id'] ) ? (int) $args['after_id'] : 0 ),
		);
	}

	/**
	 * A list argument (array or comma-separated string) restricted to $allowed;
	 * '' and array() mean all of $allowed. As in Params::strict_filter(), a
	 * non-empty value holding only blanks (',') is refused: it must not read
	 * as "no filter" (R59QA-01). Returned in $allowed order.
	 *
	 * @return string[]|WP_Error
	 */
	private static function list_arg( $value, array $allowed ) {
		if ( '' === $value || array() === $value ) {
			return array_values( $allowed );
		}
		if ( is_string( $value ) ) {
			$value = array_map( 'trim', explode( ',', $value ) );
		}
		if ( ! is_array( $value ) ) {
			return new WP_Error( 'invalid', 'must be a list.' );
		}
		$value = array_values(
			array_filter(
				array_map( 'strval', $value ),
				static function ( $item ) {
					return '' !== $item;
				}
			)
		);
		if ( ! $value ) {
			return new WP_Error( 'invalid', sprintf( 'must name at least one value (allowed: %s).', implode( ', ', $allowed ) ) );
		}
		$bad = array_diff( $value, $allowed );
		if ( $bad ) {
			return new WP_Error( 'invalid', sprintf( 'not allowed: %s (allowed: %s).', implode( ', ', $bad ), implode( ', ', $allowed ) ) );
		}
		return array_values( array_intersect( $allowed, $value ) );
	}

	/**
	 * The first limit + 1 matching posts the caller can edit, after after_id.
	 *
	 * Posts the caller cannot edit are dropped silently: they are not listed,
	 * do not count towards has_more and do not move next_after_id, so the
	 * search string cannot be used to probe other users' drafts or private
	 * posts. The scan is bounded (MAX_ROUNDS queries); when the bound is hit
	 * the cursor resumes after the last scanned row.
	 *
	 * @return array{0: WP_Post[], 1: bool, 2: int|null} Posts (at most limit), has_more, next_after_id.
	 */
	private static function find_editable( array $opts ) {
		$batch     = $opts['limit'] + 1;
		$after     = $opts['after_id'];
		$found     = array();
		$exhausted = false;
		for ( $round = 0; $round < self::MAX_ROUNDS && count( $found ) <= $opts['limit']; $round++ ) {
			$ids = self::find( $opts, $after, $batch );
			// One query for the whole round instead of one per get_post() (R59QA-03).
			if ( $ids && function_exists( '_prime_post_caches' ) ) {
				_prime_post_caches( $ids, false, false );
			}
			foreach ( $ids as $id ) {
				$after = max( $after, (int) $id );
				$post  = get_post( (int) $id );
				if ( $post && current_user_can( 'edit_post', $post->ID ) ) {
					$found[] = $post;
					if ( count( $found ) > $opts['limit'] ) {
						break;
					}
				}
			}
			if ( count( $ids ) < $batch ) {
				$exhausted = true;
				break;
			}
		}
		if ( count( $found ) > $opts['limit'] ) {
			$found = array_slice( $found, 0, $opts['limit'] );
			$last  = end( $found );
			return array( $found, true, (int) $last->ID );
		}
		if ( ! $exhausted ) {
			return array( $found, true, (int) $after );
		}
		return array( $found, false, null );
	}

	/**
	 * Candidate post IDs (at most $batch). The LIKE pre-filter follows the
	 * column collation; exact matching is in PHP. Post types the caller
	 * cannot edit others' posts of are limited to the caller's own posts, and
	 * others' private posts are left out unless the caller may edit them.
	 *
	 * @return int[]
	 */
	private static function find( array $opts, $after_id, $batch ) {
		global $wpdb;
		$like   = '%' . $wpdb->esc_like( $opts['search'] ) . '%';
		$where  = array();
		$params = array();
		foreach ( $opts['fields'] as $field ) {
			$where[]  = self::COLUMNS[ $field ] . ' LIKE %s';
			$params[] = $like;
		}
		$user   = (int) get_current_user_id();
		$scopes = array();
		$scoped = array();
		foreach ( $opts['post_types'] as $type ) {
			$cap = self::type_caps( $type );
			if ( ! $cap['edit_others_posts'] ) {
				$scopes[] = '(post_type = %s AND post_author = %d)';
				$scoped[] = $type;
				$scoped[] = $user;
			} elseif ( ! $cap['edit_private_posts'] ) {
				$scopes[] = "(post_type = %s AND (post_status <> 'private' OR post_author = %d))";
				$scoped[] = $type;
				$scoped[] = $user;
			} else {
				$scopes[] = '(post_type = %s)';
				$scoped[] = $type;
			}
		}
		$status = implode( ',', array_fill( 0, count( $opts['statuses'] ), '%s' ) );
		$sql    = "SELECT ID FROM {$wpdb->posts} WHERE (" . implode( ' OR ', $scopes ) . ") AND post_status IN ({$status}) AND ID > %d AND (" . implode( ' OR ', $where ) . ') ORDER BY ID ASC LIMIT %d';
		$params = array_merge( $scoped, $opts['statuses'], array( (int) $after_id ), $params, array( (int) $batch ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Placeholders only; columns come from a fixed map.
		$ids = $wpdb->get_col( $wpdb->prepare( $sql, $params ) );
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Whether the caller holds the type's edit_others_posts and
	 * edit_private_posts capabilities (false when the type does not say).
	 *
	 * @return array{edit_others_posts: bool, edit_private_posts: bool}
	 */
	private static function type_caps( $type ) {
		$obj  = get_post_type_object( $type );
		$vars = $obj ? get_object_vars( $obj ) : array();
		$caps = isset( $vars['cap'] ) && is_object( $vars['cap'] ) ? get_object_vars( $vars['cap'] ) : array();
		$out  = array();
		foreach ( array( 'edit_others_posts', 'edit_private_posts' ) as $name ) {
			$out[ $name ] = ! empty( $caps[ $name ] ) && is_string( $caps[ $name ] ) && current_user_can( $caps[ $name ] );
		}
		return $out;
	}

	/**
	 * Binds a real run to the dry run: same user, Application Password,
	 * blog, arguments, posts, post versions and searched field values,
	 * issued at a known time.
	 *
	 * Format: "v2.<issued_at>.<hmac>". The HMAC (wp_salt auth) covers the
	 * 'asc-search-replace|' domain tag and issued_at, so neither can be altered.
	 *
	 * @param array    $opts      Normalised arguments.
	 * @param array    $items     Matched items.
	 * @param int|null $issued_at Unix time the plan was issued; default now.
	 * @return string
	 */
	public static function token( array $opts, array $items, $issued_at = null ) {
		$issued_at = null === $issued_at ? time() : (int) $issued_at;
		return self::TOKEN_VERSION . '.' . $issued_at . '.' . self::mac( $issued_at, $opts, $items );
	}

	/**
	 * Check a plan_token against the current request and matches.
	 *
	 * @param string $given Token from the caller.
	 * @param array  $opts  Normalised arguments.
	 * @param array  $items Matched items.
	 * @return true|WP_Error
	 */
	private static function verify( $given, array $opts, array $items ) {
		$changed = self::error( 'asc_plan_changed', 'The matching posts, the arguments or the credential changed since the dry run. Run the dry run again and review it.', 409 );
		// Pre-v2 tokens (a bare HMAC) carry no issue time: refuse them like a changed plan.
		if ( ! preg_match( '/^' . self::TOKEN_VERSION . '\.([0-9]{1,12})\.([0-9a-f]{64})$/D', $given, $m ) ) {
			return $changed;
		}
		$issued_at = (int) $m[1];
		if ( ! hash_equals( self::mac( $issued_at, $opts, $items ), $m[2] ) ) {
			return $changed;
		}
		/**
		 * Filters how long a search-replace plan_token stays valid, in seconds.
		 *
		 * @param int $ttl Default 3600 (one hour). Values below 1 use the default.
		 */
		$ttl = (int) apply_filters( 'ai_site_connector_search_replace_plan_ttl', self::TOKEN_TTL );
		$ttl = $ttl > 0 ? $ttl : self::TOKEN_TTL;
		$now = time();
		if ( $issued_at > $now + self::TOKEN_SKEW || $now - $issued_at > $ttl ) {
			return self::error( 'asc_plan_expired', 'The plan_token has expired. Run the dry run again and review it.', 410 );
		}
		return true;
	}

	/**
	 * HMAC over the domain tag, issue time, caller, credential, site and plan.
	 *
	 * @param int   $issued_at Unix time the plan was issued.
	 * @param array $opts      Normalised arguments.
	 * @param array $items     Matched items.
	 * @return string
	 */
	private static function mac( $issued_at, array $opts, array $items ) {
		$posts = array();
		foreach ( $items as $item ) {
			$posts[] = array( $item['post_id'], $item['modified_gmt'], $item['source_hash'] );
		}
		$uuid = class_exists( 'AI_Site_Connector_App_Password_Resolver' ) ? AI_Site_Connector_App_Password_Resolver::current_uuid() : null;
		$data = wp_json_encode(
			array(
				(int) $issued_at,
				get_current_user_id(),
				null === $uuid ? '' : (string) $uuid,
				(int) get_current_blog_id(),
				$opts,
				$posts,
			)
		);
		return hash_hmac( 'sha256', self::TOKEN_DOMAIN . (string) $data, wp_salt( 'auth' ) );
	}

	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
