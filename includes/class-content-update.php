<?php
/**
 * Safe content update with dry-run, snapshot and rollback (#70).
 *
 * Writable fields: title, excerpt, content, slug, status, date_gmt,
 * featured_image, terms (per taxonomy, replace), seo (via
 * AI_Site_Connector_SEO) and meta (registered show_in_rest single scalar
 * keys only, FEAT-14). status=future plus date_gmt schedules a post
 * (FEAT-02).
 *
 * Safety model:
 *  - Dry-run by default: validates everything and returns the before/after
 *    diff (with the values WordPress would actually store) without writing.
 *  - Real writes need the `write_content` tool permission (default OFF);
 *    SEO fields also need `update_seo`. Both honour read-only mode and the
 *    site-wide disable switch.
 *  - Targets: public, REST-enabled post types in a core status. Per-object
 *    checks: edit_post; publish capability for publish/private; assign_terms;
 *    readable image attachment for the featured image. Rollback re-runs the
 *    same checks on the values it would restore.
 *  - Saving must not alter any column the caller did not change (e.g. kses
 *    stripping markup for users without unfiltered_html); such updates are
 *    refused at planning time.
 *  - A snapshot is stored before any write (one non-autoloaded option per
 *    snapshot + a per-post index row; 100 snapshots site-wide, 30-day TTL
 *    for completed updates). Recovery records are retained and block new
 *    updates if they fill the quota. Meta, terms and thumbnail are written
 *    first; all post columns are written last in a single wp_update_post()
 *    call (one revision, status side effects last). Every step is verified;
 *    on failure everything already written is restored.
 *  - Rollback restores only the fields the update touched, and only while
 *    each still holds the value the update wrote; otherwise it refuses and
 *    lists the conflicts. Interrupted updates can be recovered field by field.
 *
 * Never trashes or deletes (see AI_Site_Connector_Content_Trash). Status
 * 'trash' is not accepted.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Content_Update {

	const MAX_SITE_SNAPSHOTS = 100; // Includes protected recovery snapshots.
	const SNAPSHOT_TTL_DAYS  = 30;
	const LOCK_WAIT          = 5;   // Seconds to wait for the snapshot lock (SEC2-11).
	const LOCK_TTL           = 120; // Seconds before an option-based lock counts as abandoned.
	const LOCK_OPTION        = 'ai_site_connector_snaplock';

	/** Token of the option-based lock this request holds ('' = none / GET_LOCK). */
	private static $lock_token = '';

	const INDEX_META      = '_ai_site_connector_snapshot';
	const OPTION_PREFIX   = 'ai_site_connector_snapshot_';
	const MAX_SNAPSHOTS   = 10;
	const PENDING_GRACE   = 300; // Seconds before a pending snapshot counts as interrupted.
	const MAX_CONTENT     = 1048576; // 1 MB per text field.
	const DIFF_MAX_BYTES  = 204800;  // Readable diff (#122): skip sides larger than 200 KB.
	const DIFF_MAX_LINES  = 400;     // Readable diff: output lines before truncation.
	const DIFF_CONTEXT    = 3;       // Readable diff: unchanged lines around each change.
	const FIELDS          = array( 'title', 'excerpt', 'content', 'slug', 'status', 'date_gmt', 'featured_image', 'terms', 'seo', 'meta' );
	const ALLOWED_STATUS  = array( 'draft', 'pending', 'publish', 'private', 'future' );
	const MIN_SCHEDULE    = 120; // status=future needs a date at least this many seconds ahead.
	const MAX_META_KEYS   = 20;  // Meta keys per update.
	const ZERO_DATE       = '0000-00-00 00:00:00';
	const CORE_STATUSES   = array( 'draft', 'pending', 'publish', 'private', 'future' );
	const POST_COLUMNS    = array(
		'title'    => 'post_title',
		'excerpt'  => 'post_excerpt',
		'content'  => 'post_content',
		'slug'     => 'post_name',
		'status'   => 'post_status',
		'date_gmt' => 'post_date_gmt',
	);
	/** Columns WordPress may set itself when the status changes (snapshotted as implicit). */
	const STATUS_SIDE_COLUMNS = array( 'post_name', 'post_date', 'post_date_gmt' );
	/** Columns compared to detect unintended changes. */
	const GUARDED_COLUMNS = array( 'post_title', 'post_excerpt', 'post_content', 'post_name', 'post_status', 'post_date', 'post_date_gmt', 'post_parent', 'menu_order', 'post_password', 'comment_status', 'ping_status', 'post_author', 'post_type', 'post_mime_type' );

	/**
	 * Post types this tool may write: public, REST-enabled, and in the
	 * content-inventory list.
	 *
	 * @return string[]
	 */
	public static function writable_post_types() {
		return AI_Site_Connector_Content_Inventory::writable_post_types();
	}

	/**
	 * Validate and (optionally) apply a content update.
	 *
	 * @param int   $post_id Target post.
	 * @param array $changes Field => new value. terms: { taxonomy: [int id | string slug] }. seo: { field: value }.
	 * @param array $args { dry_run (default true), expected_modified_gmt }.
	 * @return array|WP_Error
	 */
	public static function update( $post_id, array $changes, $args = array() ) {
		$args    = wp_parse_args(
			$args,
			array(
				'dry_run'               => true,
				'expected_modified_gmt' => '',
				'text_diff'             => false,
			)
		);
		$dry_run = rest_sanitize_boolean( $args['dry_run'] );
		$post    = self::target( $post_id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$unknown = array_diff( array_keys( $changes ), self::FIELDS );
		if ( ! empty( $unknown ) ) {
			return self::error( 'asc_unknown_field', sprintf( 'Unknown field(s): %s.', implode( ',', $unknown ) ), 400 );
		}
		if ( empty( $changes ) ) {
			return self::error( 'asc_no_changes', 'No changes given.', 400 );
		}
		// R22SEC-04: a dry run echoes the current values (diff before sides,
		// text_diff, no_op), so it needs the read_content switch. R23QA-02: a
		// real run checks write_content before the conflict and no_op answers,
		// which also reveal current values (write_gate() adds update_seo).
		$access = self::access_gate( $dry_run, $post->ID );
		if ( is_wp_error( $access ) ) {
			return $access;
		}
		$conflict = self::modified_conflict( $post, $args['expected_modified_gmt'] );
		if ( is_wp_error( $conflict ) ) {
			return $conflict;
		}

		$plan = self::plan( $post, $changes );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}

		$response = array(
			'applied'     => false,
			'dry_run'     => $dry_run,
			'post_id'     => (int) $post->ID,
			'reason'      => '',
			'diff'        => self::public_diff( $plan ),
			'snapshot_id' => '',
		);
		if ( empty( $plan ) ) {
			$response['reason'] = 'no_op';
			return $response;
		}
		// A published post's URL changes with its slug: hand the agent the
		// 301 to pass to wp_create_redirect (FEAT-17, FEAT-18). Nothing is written here.
		if ( isset( $plan['slug'] ) ) {
			$suggestion = AI_Site_Connector_Redirects::suggestion_for_slug_change( $post, (string) $plan['slug']['after_raw'] );
			if ( null !== $suggestion ) {
				$response['redirect_suggestion'] = $suggestion;
			}
		}
		if ( $dry_run ) {
			$response['reason'] = 'dry_run';
			// Opt-in readable preview of the content change (#122), built from
			// the values that would be stored after save filters.
			if ( rest_sanitize_boolean( $args['text_diff'] ) && isset( $plan['content'] ) ) {
				$response['diff']['content']['text_diff'] = self::unified_diff( (string) $plan['content']['before_raw'], (string) $plan['content']['after_raw'] );
			}
			return $response;
		}

		$gate = self::write_gate( $post->ID, isset( $plan['seo'] ) );
		if ( is_wp_error( $gate ) ) {
			return $gate;
		}

		// Implicit columns WordPress may change along with the status or date.
		if ( isset( $plan['status'] ) || isset( $plan['date_gmt'] ) ) {
			$plan['_status_side'] = array(
				'before_raw' => self::read_columns( $post->ID, self::STATUS_SIDE_COLUMNS ),
				'after_raw'  => null,
			);
		}

		$snapshot_id = self::store_snapshot( $post->ID, $plan );
		if ( is_wp_error( $snapshot_id ) ) {
			return $snapshot_id;
		}

		$result = self::apply_plan( $post->ID, $plan, 'after_raw' );
		if ( true !== $result ) {
			$restore = self::restore_written( $post->ID, $plan, $result['written'] );
			if ( ! empty( $result['columns_dirty'] ) ) {
				$restore[] = 'post_columns';
			}
			self::set_snapshot_state( $snapshot_id, empty( $restore ) ? 'reverted' : 'revert_incomplete' );
			self::audit( 'content_update_failed', $post->ID, sprintf( 'Content update failed at %s; %s.', $result['failed'], empty( $restore ) ? 'all written fields restored' : 'restore incomplete for ' . implode( ',', $restore ) ) );
			$response['reason']         = 'write_failed';
			$response['failed_field']   = $result['failed'];
			$response['restored']       = array_values( array_diff( $result['written'], $restore ) );
			$response['restore_failed'] = $restore;
			$response['snapshot_id']    = $snapshot_id;
			return $response;
		}

		// Record what was actually stored, so rollback detects later edits.
		foreach ( $plan as $field => &$row ) {
			$row['after_raw'] = '_status_side' === $field
				? self::read_columns( $post->ID, self::STATUS_SIDE_COLUMNS )
				: self::read_field( $post->ID, $field, $row['before_raw'] );
		}
		unset( $row );
		if ( ! self::finalize_snapshot( $snapshot_id, $plan ) ) {
			// Without a usable snapshot the update must not stand.
			$restore = self::restore_written( $post->ID, $plan, array_keys( $plan ) );
			self::set_snapshot_state( $snapshot_id, empty( $restore ) ? 'reverted' : 'revert_incomplete' );
			$response['reason']         = 'write_failed';
			$response['failed_field']   = 'snapshot';
			$response['restore_failed'] = $restore;
			$response['snapshot_id']    = $snapshot_id;
			return $response;
		}

		clean_post_cache( $post->ID );
		unset( $plan['_status_side'] );
		$response['applied']     = true;
		$response['reason']      = 'ok';
		$response['snapshot_id'] = $snapshot_id;
		$response['diff']        = self::public_diff( $plan );
		if ( class_exists( 'AI_Site_Connector_URL_Resolver' ) ) {
			// FEAT-10: links a human can open to review the change.
			$response = array_merge( $response, AI_Site_Connector_URL_Resolver::review_links( $post->ID ) );
		}
		self::audit( 'content_updated', $post->ID, sprintf( 'Content updated (%s); snapshot %s.', implode( ',', array_keys( $plan ) ), $snapshot_id ) );
		return $response;
	}

	/**
	 * The read_content tool permission a dry run needs before it returns
	 * current post values (R22SEC-04). Shared by the block edit and
	 * search-replace previews, which also echo current values.
	 *
	 * @return true|WP_Error
	 */
	public static function read_gate() {
		return AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_READ_CONTENT );
	}

	/**
	 * The tool permission an update-style call needs before it answers
	 * anything derived from the post's current values: read_content for a
	 * dry run (R22SEC-04), write_content for a real run (R23QA-02), so a
	 * conflict, no_op or block mismatch never reaches a caller who holds
	 * neither switch.
	 *
	 * @param bool $dry_run Whether the call is a dry run.
	 * @param int  $post_id Target post, for the tool filter context.
	 * @return true|WP_Error
	 */
	public static function access_gate( $dry_run, $post_id = 0 ) {
		if ( $dry_run ) {
			return self::read_gate();
		}
		return AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_WRITE_CONTENT, array( 'post_id' => (int) $post_id ) );
	}

	/**
	 * Roll a post back to a snapshot. Dry-run by default.
	 *
	 * Applied snapshots: every touched field must still hold the value the
	 * update wrote, else reason=conflict. Interrupted snapshots (pending,
	 * revert_incomplete): fields still at the written value are restored,
	 * fields already at the original value are skipped, anything else is a
	 * conflict.
	 *
	 * @return array|WP_Error
	 */
	public static function rollback( $post_id, $snapshot_id, $dry_run = true ) {
		$post = self::target( $post_id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		// R24SEC-02 / R24API-01 / R24QA-03: like update_content, no
		// conflict, no_op, field list or restore error reaches a caller
		// without read_content (dry run) or write_content (real run).
		$access = self::access_gate( $dry_run, $post->ID );
		if ( is_wp_error( $access ) ) {
			return $access;
		}
		$snap = self::load_snapshot( (string) $snapshot_id );
		if ( ! $snap || (int) $snap['post_id'] !== (int) $post->ID ) {
			return self::error( 'asc_snapshot_not_found', 'Snapshot not found for this post.', 404 );
		}
		if ( ! in_array( $snap['state'], array( 'applied', 'pending', 'revert_incomplete' ), true ) ) {
			return self::error( 'asc_snapshot_not_rollbackable', sprintf( 'Snapshot is %s and cannot be rolled back.', $snap['state'] ), 409 );
		}
		$interrupted = 'applied' !== $snap['state'];
		if ( 'pending' === $snap['state'] && time() - strtotime( $snap['created_gmt'] . ' UTC' ) < self::PENDING_GRACE ) {
			// It may still be running; recovering now would race it.
			return self::error( 'asc_snapshot_in_progress', 'This update may still be in progress; retry recovery in a few minutes.', 409 );
		}

		$restore   = array();
		$conflicts = array();
		foreach ( $snap['fields'] as $field => $row ) {
			if ( '_status_side' === $field ) {
				continue;
			}
			$current = self::read_field( $post->ID, $field, $row['before_raw'] );
			if ( null !== $row['after_raw'] && self::canon( $current ) === self::canon( $row['after_raw'] ) ) {
				$restore[ $field ] = $row;
			} elseif ( $interrupted && self::canon( $current ) === self::canon( $row['before_raw'] ) ) {
				continue; // Never written, or already restored.
			} elseif ( $interrupted && null === $row['after_raw'] && isset( $row['planned_raw'] ) && self::canon( $current ) === self::canon( $row['planned_raw'] ) ) {
				$restore[ $field ] = $row;
			} else {
				$conflicts[] = $field;
			}
		}
		$side_fields = array_values( array_intersect( array( 'status', 'date_gmt' ), array_keys( $restore ) ) );
		if ( $side_fields && isset( $snap['fields']['_status_side'] ) ) {
			$side = $snap['fields']['_status_side'];
			// The slug/date WordPress set on publish may have been edited since;
			// restoring them would overwrite that edit.
			$now_side = self::canon( self::read_columns( $post->ID, self::STATUS_SIDE_COLUMNS ) );
			// Interrupted updates never recorded the slug/date WordPress set,
			// so they cannot tell a later edit apart: refuse unless unchanged.
			$side_conflict = is_array( $side['after_raw'] )
				? $now_side !== self::canon( $side['after_raw'] )
				: $now_side !== self::canon( $side['before_raw'] );
			if ( $side_conflict ) {
				foreach ( $side_fields as $field ) {
					unset( $restore[ $field ] );
					$conflicts[] = $field;
				}
			} else {
				$restore['_status_side'] = $side;
			}
		}

		$result = array(
			'applied'     => false,
			'dry_run'     => (bool) $dry_run,
			'post_id'     => (int) $post->ID,
			'snapshot_id' => (string) $snapshot_id,
			'fields'      => array_values( array_diff( array_keys( $restore ), array( '_status_side' ) ) ),
			'conflicts'   => $conflicts,
			'reason'      => '',
		);
		if ( ! empty( $conflicts ) ) {
			$result['reason'] = 'conflict';
			return $result;
		}
		if ( empty( $restore ) ) {
			$result['reason'] = 'no_op';
			return $result;
		}

		// The restored values must pass the same checks as an update would.
		$check = self::validate_restore( $post, $restore );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		if ( $dry_run ) {
			$result['reason'] = 'dry_run';
			return $result;
		}
		$gate = self::write_gate( $post->ID, isset( $restore['seo'] ) );
		if ( is_wp_error( $gate ) ) {
			return $gate;
		}

		// Pin the recovery record before writing: a concurrent quota cleanup
		// must not delete an applied snapshot while rollback is using it.
		if ( ! self::lock_snapshots() ) {
			return self::error( 'asc_snapshot_busy', 'Snapshot maintenance is busy; retry the rollback.', 503 );
		}
		try {
			wp_cache_delete( self::OPTION_PREFIX . $snapshot_id, 'options' );
			$pinned = self::load_snapshot( (string) $snapshot_id ) === $snap
				&& self::set_snapshot_state( (string) $snapshot_id, 'revert_incomplete' );
		} finally {
			self::unlock_snapshots();
		}
		if ( ! $pinned ) {
			return self::error( 'asc_snapshot_failed', 'Could not retain the rollback snapshot; nothing was changed.', 500 );
		}

		$applied = self::apply_plan( $post->ID, $restore, 'before_raw' );
		if ( true !== $applied ) {
			// Put back the update for fields already rolled back.
			$reapply = array();
			foreach ( $applied['written'] as $field ) {
				$row = $restore[ $field ];
				if ( null === $row['after_raw'] ) {
					// Interrupted snapshot: the value the update was writing.
					$row['after_raw'] = isset( $row['planned_raw'] ) ? $row['planned_raw'] : null;
				}
				if ( null === $row['after_raw'] ) {
					continue;
				}
				$reapply[ $field ] = $row;
			}
			$again = true === self::apply_plan( $post->ID, $reapply, 'after_raw' );
			if ( ! empty( $applied['columns_dirty'] ) ) {
				$again                    = false;
				$result['restore_failed'] = array( 'post_columns' );
			}
			// Keep mixed states recoverable; otherwise restore the original state.
			self::set_snapshot_state( (string) $snapshot_id, $again ? $snap['state'] : 'revert_incomplete' );
			$result['reason']       = 'rollback_failed';
			$result['failed_field'] = $applied['failed'];
			$result['reapplied']    = $again;
			self::audit( 'content_rollback_failed', $post->ID, sprintf( 'Rollback of %s failed at %s.', $snapshot_id, $applied['failed'] ) );
			return $result;
		}
		self::set_snapshot_state( (string) $snapshot_id, 'rolled_back' );
		clean_post_cache( $post->ID );
		$result['applied'] = true;
		$result['reason']  = 'ok';
		self::audit( 'content_rolled_back', $post->ID, sprintf( 'Rolled back snapshot %s (%s).', $snapshot_id, implode( ',', $result['fields'] ) ) );
		return $result;
	}

	/**
	 * Snapshot summaries for a post (newest first), without stored values.
	 *
	 * @return array|WP_Error
	 */
	public static function snapshots( $post_id ) {
		$post = self::target( $post_id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$out = array();
		foreach ( array_reverse( self::snapshot_ids( $post->ID ) ) as $id ) {
			$snap = self::load_snapshot( $id );
			if ( ! $snap ) {
				continue;
			}
			$out[] = array(
				'snapshot_id' => $id,
				'created_gmt' => $snap['created_gmt'],
				'user_id'     => (int) $snap['user_id'],
				'state'       => $snap['state'],
				'fields'      => array_values( array_diff( array_keys( $snap['fields'] ), array( '_status_side' ) ) ),
			);
		}
		return array(
			'post_id'   => (int) $post->ID,
			'snapshots' => $out,
		);
	}

	// --- validation -----------------------------------------------------------

	/**
	 * The value WordPress will store for a column when this user saves it.
	 * Save filters (kses) expect slashed input and return slashed output,
	 * exactly as wp_insert_post() runs them.
	 */
	private static function stored_value( $col, $value, $post_id ) {
		$stored = (string) wp_unslash( sanitize_post_field( $col, wp_slash( (string) $value ), $post_id, 'db' ) );
		// post_content goes on even when the save filters leave it alone: the
		// save still rebuilds its blocks for an AI client (R58SEC-02).
		if ( ( 'post_content' !== $col && $stored === (string) $value ) || ! in_array( $col, AI_Site_Connector_Permissions::AI_KSES_POST_FIELDS, true ) || ! AI_Site_Connector_Permissions::is_ai_request() ) {
			return $stored;
		}
		$post = get_post( (int) $post_id );
		if ( ! $post instanceof WP_Post ) {
			return $stored;
		}
		// R38SEC-01 review D5: for an AI client, a value equal to the stored
		// one is saved as it is (keep_unchanged_fields_for_ai), so fields it
		// does not change are not compared after kses.
		if ( (string) $value === (string) $post->$col ) {
			return (string) $value;
		}
		// R38SEC-01 review D3, D4: an AI client's partial edit keeps the
		// stored markup it did not change exactly as stored (blocks, or
		// unfiltered fragments of classic content); kses runs on the rest.
		if ( 'post_content' === $col ) {
			$stored = AI_Site_Connector_Permissions::filter_content_for_ai( (string) $post->post_content, (string) $value, $stored );
		}
		return $stored;
	}

	/**
	 * Column of title/excerpt/content that saving would alter although the
	 * caller does not change it, or '' when none would.
	 *
	 * @param WP_Post  $post    Post.
	 * @param string[] $changed Columns being written.
	 */
	private static function untouched_change( WP_Post $post, array $changed ) {
		foreach ( array( 'post_title', 'post_excerpt', 'post_content' ) as $col ) {
			if ( in_array( $col, $changed, true ) ) {
				continue;
			}
			$current = (string) $post->$col;
			if ( self::stored_value( $col, $current, $post->ID ) !== $current ) {
				return $col;
			}
		}
		return '';
	}

	/**
	 * @return WP_Post|WP_Error
	 */
	private static function target( $post_id ) {
		$post = get_post( (int) $post_id );
		if ( ! $post ) {
			return self::error( 'asc_post_not_found', 'Post not found.', 404 );
		}
		if ( ! in_array( $post->post_type, self::writable_post_types(), true ) ) {
			return self::error( 'asc_unsupported_post_type', sprintf( 'Post type %s cannot be changed with this tool.', $post->post_type ), 400 );
		}
		if ( ! in_array( $post->post_status, self::CORE_STATUSES, true ) ) {
			return self::error( 'asc_unsupported_status', sprintf( 'Posts in status %s cannot be changed with this tool.', $post->post_status ), 400 );
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return self::error( 'asc_forbidden_post', 'You cannot edit this post.', 403 );
		}
		return $post;
	}

	private static function write_gate( $post_id, $with_seo ) {
		$gate = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_WRITE_CONTENT, array( 'post_id' => $post_id ) );
		if ( is_wp_error( $gate ) ) {
			return $gate;
		}
		if ( $with_seo ) {
			$gate = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_UPDATE_SEO, array( 'post_id' => $post_id ) );
			if ( is_wp_error( $gate ) ) {
				return $gate;
			}
		}
		return true;
	}

	/**
	 * Build field => { before_raw, after_raw } for every field that changes.
	 *
	 * @return array|WP_Error
	 */
	private static function plan( WP_Post $post, array $changes ) {
		$plan    = array();
		$columns = array();

		foreach ( array( 'title', 'excerpt', 'content' ) as $field ) {
			if ( ! array_key_exists( $field, $changes ) ) {
				continue;
			}
			if ( ! is_string( $changes[ $field ] ) ) {
				return self::error( 'asc_invalid_value', sprintf( '%s must be a string.', $field ), 400 );
			}
			if ( strlen( $changes[ $field ] ) > self::MAX_CONTENT ) {
				return self::error( 'asc_too_large', sprintf( '%s exceeds %d bytes.', $field, self::MAX_CONTENT ), 400 );
			}
			$col = self::POST_COLUMNS[ $field ];
			// What WordPress will actually store (kses etc. for this user).
			$stored = self::stored_value( $col, $changes[ $field ], $post->ID );
			self::add( $plan, $field, (string) $post->$col, $stored );
			$columns[ $col ] = $stored;
		}

		if ( array_key_exists( 'slug', $changes ) ) {
			if ( ! is_string( $changes['slug'] ) ) {
				return self::error( 'asc_invalid_value', 'slug must be a string.', 400 );
			}
			$requested = sanitize_title( $changes['slug'] );
			if ( '' === $requested ) {
				return self::error( 'asc_invalid_slug', 'slug is empty after sanitisation.', 400 );
			}
			// Checked as if published: WordPress skips uniqueness for drafts
			// and would silently append -2 at publish time.
			$unique = wp_unique_post_slug( $requested, $post->ID, 'publish', $post->post_type, $post->post_parent );
			if ( $unique !== $requested ) {
				return self::error( 'asc_slug_conflict', sprintf( 'slug "%s" is already in use (WordPress would use "%s").', $requested, $unique ), 409, array( 'suggested' => $unique ) );
			}
			self::add( $plan, 'slug', (string) $post->post_name, $requested );
			$columns['post_name'] = $requested;
		}

		if ( array_key_exists( 'status', $changes ) ) {
			if ( ! is_string( $changes['status'] ) ) {
				return self::error( 'asc_invalid_status', 'status must be a string.', 400 );
			}
			$check = self::check_status( $post, $changes['status'] );
			if ( is_wp_error( $check ) ) {
				return $check;
			}
			self::add( $plan, 'status', (string) $post->post_status, $changes['status'] );
			$columns['post_status'] = $changes['status'];
		}

		// Publishing date (FEAT-02). status=future schedules the post for
		// date_gmt; publishing a scheduled post without a date publishes now.
		$new_status = isset( $columns['post_status'] ) ? $columns['post_status'] : (string) $post->post_status;
		if ( array_key_exists( 'date_gmt', $changes ) ) {
			$new_gmt = self::parse_gmt( $changes['date_gmt'] );
			if ( is_wp_error( $new_gmt ) ) {
				return $new_gmt;
			}
		} elseif ( 'publish' === $new_status && 'future' === $post->post_status ) {
			$new_gmt = gmdate( 'Y-m-d H:i:s' );
		} else {
			$new_gmt = (string) $post->post_date_gmt;
		}
		$check = self::check_schedule( $new_status, $new_gmt, isset( $columns['post_status'] ) || array_key_exists( 'date_gmt', $changes ), self::MIN_SCHEDULE );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		self::add( $plan, 'date_gmt', (string) $post->post_date_gmt, $new_gmt );
		if ( isset( $plan['date_gmt'] ) ) {
			$columns['post_date_gmt'] = $new_gmt;
		}

		if ( array_key_exists( 'featured_image', $changes ) ) {
			$v = $changes['featured_image'];
			if ( ! ( is_int( $v ) || ( is_string( $v ) && ctype_digit( $v ) ) ) ) {
				return self::error( 'asc_invalid_featured_image', 'featured_image must be an attachment ID (0 removes it).', 400 );
			}
			$check = self::check_featured_image( $post->post_type, (int) $v );
			if ( is_wp_error( $check ) ) {
				return $check;
			}
			self::add( $plan, 'featured_image', (int) get_post_thumbnail_id( $post->ID ), (int) $v );
		}

		if ( array_key_exists( 'terms', $changes ) ) {
			if ( ! is_array( $changes['terms'] ) || empty( $changes['terms'] ) ) {
				return self::error( 'asc_invalid_terms', 'terms must be an object of taxonomy => term list.', 400 );
			}
			$before = array();
			$after  = array();
			foreach ( $changes['terms'] as $tax => $list ) {
				$ids = self::resolve_terms( $post, (string) $tax, $list );
				if ( is_wp_error( $ids ) ) {
					return $ids;
				}
				$before[ (string) $tax ] = self::current_terms( $post->ID, (string) $tax );
				$after[ (string) $tax ]  = $ids;
			}
			ksort( $before );
			ksort( $after );
			self::add( $plan, 'terms', $before, $after );
		}

		if ( array_key_exists( 'seo', $changes ) ) {
			if ( ! is_array( $changes['seo'] ) ) {
				return self::error( 'asc_invalid_seo', 'seo must be an object of field => value.', 400 );
			}
			$dry = AI_Site_Connector_SEO::update_seo_meta( $post->ID, $changes['seo'], true );
			if ( ! empty( $dry['skipped'] ) ) {
				return self::error( 'asc_invalid_seo', 'Some SEO fields cannot be written.', 400, array( 'skipped' => $dry['skipped'], 'plugin' => $dry['plugin'] ) );
			}
			if ( ! empty( $dry['blocked'] ) ) {
				return self::error( 'asc_invalid_seo', 'SEO update refused: ' . $dry['reason'], 403 );
			}
			$before = array();
			$after  = array();
			foreach ( $dry['would_write'] as $f => $row ) {
				$before[ $f ] = array( $row['meta_key'], $row['old'] );
				$after[ $f ]  = array( $row['meta_key'], $row['new'] );
			}
			ksort( $before );
			ksort( $after );
			self::add( $plan, 'seo', $before, $after );
		}

		if ( array_key_exists( 'meta', $changes ) ) {
			$meta = self::plan_meta( $post, $changes['meta'] );
			if ( is_wp_error( $meta ) ) {
				return $meta;
			}
			self::add( $plan, 'meta', $meta[0], $meta[1] );
		}

		// Saving runs every column through this user's filters (kses etc.).
		// Refuse if that would silently change a column the caller did not
		// touch — it could not be shown, snapshotted or rolled back.
		if ( array_intersect_key( $plan, self::POST_COLUMNS ) ) {
			$col = self::untouched_change( $post, array_keys( $columns ) );
			if ( '' !== $col ) {
				return self::error(
					'asc_untouched_field_would_change',
					sprintf( 'Saving would alter %s, which you did not change (your account cannot store its current markup). Ask an administrator to make this edit.', $col ),
					409,
					array( 'field' => $col )
				);
			}
		}

		return $plan;
	}

	private static function check_status( WP_Post $post, $status ) {
		if ( ! in_array( $status, self::ALLOWED_STATUS, true ) ) {
			return self::error( 'asc_invalid_status', sprintf( 'status must be one of: %s.', implode( ', ', self::ALLOWED_STATUS ) ), 400 );
		}
		$type = get_post_type_object( $post->post_type );
		if ( in_array( $status, array( 'publish', 'private', 'future' ), true ) && $status !== $post->post_status && ! current_user_can( $type->cap->publish_posts ) ) {
			return self::error( 'asc_forbidden_transition', sprintf( 'You cannot set status to %s.', $status ), 403 );
		}
		return true;
	}

	/**
	 * The expected_modified_gmt guard. R42API-01: agents read modified_gmt
	 * from wp_get_post (core REST, "Y-m-d\TH:i:s"), wp_resolve_url
	 * ("Y-m-d\TH:i:s\Z") or wp_list_blocks ("Y-m-d H:i:s"), so the value is
	 * parsed as UTC and compared in the DB format instead of byte for byte.
	 *
	 * @param WP_Post $post     Target post.
	 * @param mixed   $expected Caller value ('' = no guard).
	 * @return true|WP_Error asc_invalid_param (400) or asc_conflict (409).
	 */
	private static function modified_conflict( $post, $expected ) {
		$expected = is_scalar( $expected ) || null === $expected ? trim( (string) $expected ) : $expected;
		$current  = (string) $post->post_modified_gmt;
		// An exact match also keeps the zero date a raw read can return.
		if ( '' === $expected || $expected === $current ) {
			return true;
		}
		$parsed = self::parse_gmt( $expected );
		if ( is_wp_error( $parsed ) ) {
			return self::error( 'asc_invalid_param', 'expected_modified_gmt must be the modified_gmt you read, e.g. 2030-01-31 09:00:00 or 2030-01-31T09:00:00Z (UTC).', 400, array( 'param' => 'expected_modified_gmt' ) );
		}
		$accepted = array( $current );
		if ( '0000-00-00 00:00:00' === $current ) {
			// A new draft stores a zero post_modified_gmt. wp_resolve_url
			// derives it with the site timezone at that date, core REST with
			// today's gmt_offset (they differ across a DST change): accept both.
			$local    = (string) $post->post_modified;
			$accepted = array(
				(string) get_gmt_from_date( $local ),
				gmdate( 'Y-m-d H:i:s', (int) strtotime( $local ) - (int) round( (float) get_option( 'gmt_offset' ) * HOUR_IN_SECONDS ) ),
			);
		}
		if ( ! in_array( $parsed, $accepted, true ) ) {
			return self::error( 'asc_conflict', 'The post was modified since expected_modified_gmt.', 409, array( 'current_modified_gmt' => $current ) );
		}
		return true;
	}

	/**
	 * Parse date_gmt: "Y-m-d H:i:s" / "Y-m-dTH:i[:s]" (UTC) or RFC 3339 with
	 * an offset. A day that is not in the calendar is refused (R62QA-02):
	 * strtotime() in rest_parse_date() moves 2030-02-31 to 3 March.
	 *
	 * @param mixed $value Caller value.
	 * @return string|WP_Error "Y-m-d H:i:s" in UTC.
	 */
	private static function parse_gmt( $value ) {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return self::error( 'asc_invalid_date', 'date_gmt must be a UTC date like 2030-01-31 09:00:00 or RFC 3339.', 400 );
		}
		$value = trim( $value );
		if ( preg_match( '/^(\d{4})-(\d{2})-(\d{2})/', $value, $day ) && ! checkdate( (int) $day[2], (int) $day[3], (int) $day[1] ) ) {
			return self::error( 'asc_invalid_date', sprintf( 'date_gmt: %s is not a day in the calendar.', $day[0] ), 400 );
		}
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/', $value, $m ) ) {
			$value = str_replace( ' ', 'T', $value ) . ( empty( $m[1] ) ? ':00' : '' ) . 'Z';
		}
		$ts = rest_parse_date( $value );
		if ( false === $ts ) {
			return self::error( 'asc_invalid_date', 'date_gmt must be a UTC date like 2030-01-31 09:00:00 or RFC 3339.', 400 );
		}
		return gmdate( 'Y-m-d H:i:s', (int) $ts );
	}

	/**
	 * Status/date combinations WordPress would silently rewrite (FEAT-02):
	 * 'future' turns into 'publish' when its date is not ahead, and
	 * 'publish' turns into 'future' when its date is ahead.
	 *
	 * @param string $status  Resulting status.
	 * @param string $gmt     Resulting post_date_gmt.
	 * @param bool   $changed Whether status or date changes.
	 * @param int    $ahead   Seconds a future date must be ahead.
	 * @return true|WP_Error
	 */
	public static function check_schedule( $status, $gmt, $changed, $ahead ) {
		if ( ! $changed ) {
			return true;
		}
		$ts = self::ZERO_DATE === $gmt || '' === $gmt ? 0 : strtotime( $gmt . ' UTC' );
		if ( 'future' === $status && $ts < time() + $ahead ) {
			return self::error( 'asc_schedule_date', sprintf( 'status future needs date_gmt at least %d seconds in the future.', $ahead ), 400 );
		}
		if ( 'publish' === $status && $ts >= time() + MINUTE_IN_SECONDS ) {
			return self::error( 'asc_schedule_date', 'date_gmt is in the future: use status future to schedule the post.', 400 );
		}
		return true;
	}

	/**
	 * Meta keys this tool may write on a post (FEAT-14): registered with
	 * show_in_rest, single, scalar type. Filterable to narrow further.
	 *
	 * @return array<string,array> key => registration args.
	 */
	public static function writable_meta_keys( WP_Post $post ) {
		$keys = array_merge( get_registered_meta_keys( 'post', '' ), get_registered_meta_keys( 'post', $post->post_type ) );
		$out  = array();
		foreach ( $keys as $key => $reg ) {
			$key = (string) $key;
			if ( empty( $reg['show_in_rest'] ) || empty( $reg['single'] ) || 0 === strpos( $key, '_ai_site_connector' ) ) {
				continue;
			}
			if ( ! in_array( isset( $reg['type'] ) ? $reg['type'] : 'string', array( 'string', 'integer', 'number', 'boolean' ), true ) ) {
				continue;
			}
			$out[ $key ] = $reg;
		}
		ksort( $out );
		/**
		 * Filter the meta keys wp_update_content may write on a post.
		 * Only narrowing is honoured: keys added here must still be registered.
		 *
		 * @param array   $out  key => registration args.
		 * @param WP_Post $post Target post.
		 */
		return array_intersect_key( $out, (array) apply_filters( 'ai_site_connector_writable_meta_keys', $out, $post ) );
	}

	/**
	 * Validate a meta change and return array( before, after ), each
	 * key => stored string or null (absent / delete).
	 *
	 * @param WP_Post $post Post.
	 * @param mixed   $meta key => scalar value, or null to delete.
	 * @return array|WP_Error
	 */
	private static function plan_meta( WP_Post $post, $meta ) {
		if ( ! is_array( $meta ) || empty( $meta ) || array_values( $meta ) === $meta ) {
			return self::error( 'asc_invalid_meta', 'meta must be an object of meta key => value (null deletes).', 400 );
		}
		if ( count( $meta ) > self::MAX_META_KEYS ) {
			return self::error( 'asc_invalid_meta', sprintf( 'At most %d meta keys per update.', self::MAX_META_KEYS ), 400 );
		}
		$allowed = self::writable_meta_keys( $post );
		$before  = array();
		$after   = array();
		foreach ( $meta as $key => $value ) {
			$key   = (string) $key;
			$check = self::check_meta_key( $post, $key, $allowed );
			if ( is_wp_error( $check ) ) {
				return $check;
			}
			$current = self::read_meta( $post->ID, $key );
			if ( false === $current ) {
				return self::error( 'asc_invalid_meta', sprintf( 'Meta key %s holds a non-scalar value and cannot be changed with this tool.', $key ), 409 );
			}
			$before[ $key ] = $current;
			if ( null === $value ) {
				$after[ $key ] = null;
				continue;
			}
			$type = isset( $allowed[ $key ]['type'] ) ? $allowed[ $key ]['type'] : 'string';
			$ok   = ( 'string' === $type && is_string( $value ) )
				|| ( 'integer' === $type && ( is_int( $value ) || ( is_string( $value ) && preg_match( '/^-?\d+$/', $value ) ) ) )
				|| ( 'number' === $type && is_numeric( $value ) )
				|| ( 'boolean' === $type && is_bool( $value ) );
			if ( ! $ok ) {
				return self::error( 'asc_invalid_meta', sprintf( 'Meta key %s must be a %s (or null to delete).', $key, $type ), 400 );
			}
			$clean = sanitize_meta( $key, $value, 'post', $post->post_type );
			if ( ! is_scalar( $clean ) && null !== $clean ) {
				return self::error( 'asc_invalid_meta', sprintf( 'Meta key %s did not sanitise to a scalar value.', $key ), 400 );
			}
			$clean = is_bool( $clean ) ? ( $clean ? '1' : '' ) : (string) $clean;
			if ( strlen( $clean ) > self::MAX_CONTENT ) {
				return self::error( 'asc_too_large', sprintf( 'Meta key %s exceeds %d bytes.', $key, self::MAX_CONTENT ), 400 );
			}
			$after[ $key ] = $clean;
		}
		ksort( $before );
		ksort( $after );
		return array( $before, $after );
	}

	private static function check_meta_key( WP_Post $post, $key, array $allowed ) {
		if ( ! isset( $allowed[ $key ] ) ) {
			return self::error(
				'asc_meta_not_allowed',
				sprintf( 'Meta key %s is not writable: only meta registered with show_in_rest (single, scalar) for %s can be changed.', $key, $post->post_type ),
				400,
				array( 'allowed' => array_slice( array_keys( $allowed ), 0, 100 ) )
			);
		}
		if ( ! current_user_can( 'edit_post_meta', $post->ID, $key ) ) {
			return self::error( 'asc_forbidden_meta', sprintf( 'You cannot edit meta key %s on this post.', $key ), 403 );
		}
		return true;
	}

	/**
	 * Stored single meta value as a string, null when absent, false when
	 * the stored value is not scalar.
	 *
	 * @return string|null|false
	 */
	private static function read_meta( $post_id, $key ) {
		if ( ! metadata_exists( 'post', $post_id, $key ) ) {
			return null;
		}
		$value = get_post_meta( $post_id, $key, true );
		if ( is_bool( $value ) ) {
			return $value ? '1' : '';
		}
		return is_scalar( $value ) ? (string) $value : false;
	}

	/**
	 * Whether the current user may set an attachment as the featured image
	 * of a post type. wp_create_post uses it too (R62API-01).
	 *
	 * @param string $post_type Post type slug.
	 * @param int    $att_id    Attachment ID (0 removes the image).
	 * @param string $arg       Argument name for the messages.
	 * @return true|WP_Error
	 */
	public static function check_featured_image( $post_type, $att_id, $arg = 'featured_image' ) {
		if ( $att_id < 0 ) {
			return self::error( 'asc_invalid_featured_image', $arg . ' must be an attachment ID (0 removes it).', 400 );
		}
		if ( 0 === $att_id ) {
			return true;
		}
		if ( ! post_type_supports( $post_type, 'thumbnail' ) ) {
			return self::error( 'asc_invalid_featured_image', 'This post type does not support featured images.', 400 );
		}
		$att = get_post( $att_id );
		if ( ! $att || 'attachment' !== $att->post_type || ! wp_attachment_is_image( $att_id ) ) {
			return self::error( 'asc_invalid_featured_image', $arg . ' must be an existing image attachment.', 400 );
		}
		if ( ! AI_Site_Connector_Export::can_read_attachment( $att ) ) {
			return self::error( 'asc_invalid_featured_image', $arg . ' is not accessible to you.', 403 );
		}
		return true;
	}

	/**
	 * Integers are term IDs; strings are slugs (so a tag slugged "2024" is
	 * never mistaken for term ID 2024). Terms are never created.
	 *
	 * @return int[]|WP_Error Sorted unique IDs.
	 */
	private static function resolve_terms( WP_Post $post, $tax, $list ) {
		if ( ! taxonomy_exists( $tax ) || ! is_object_in_taxonomy( $post->post_type, $tax ) ) {
			return self::error( 'asc_invalid_taxonomy', sprintf( 'Taxonomy %s is not registered for %s.', $tax, $post->post_type ), 400 );
		}
		if ( ! current_user_can( get_taxonomy( $tax )->cap->assign_terms ) ) {
			return self::error( 'asc_forbidden_taxonomy', sprintf( 'You cannot assign %s terms.', $tax ), 403 );
		}
		if ( ! is_array( $list ) ) {
			return self::error( 'asc_invalid_terms', sprintf( 'Terms for %s must be a list.', $tax ), 400 );
		}
		$ids = array();
		foreach ( $list as $ref ) {
			if ( is_int( $ref ) ) {
				$term = get_term( $ref, $tax );
			} elseif ( is_string( $ref ) ) {
				$term = get_term_by( 'slug', $ref, $tax );
			} else {
				$term = null;
			}
			if ( ! $term || is_wp_error( $term ) ) {
				return self::error( 'asc_invalid_term', sprintf( 'Term %s does not exist in %s (terms are never created).', is_scalar( $ref ) ? (string) $ref : '?', $tax ), 400 );
			}
			$ids[] = (int) $term->term_id;
		}
		$ids = array_values( array_unique( $ids ) );
		sort( $ids );
		return $ids;
	}

	/**
	 * Re-run update-time checks on values a rollback would restore.
	 */
	private static function validate_restore( WP_Post $post, array $restore ) {
		$cols = array();
		foreach ( self::POST_COLUMNS as $field => $col ) {
			if ( ! isset( $restore[ $field ] ) ) {
				continue;
			}
			$cols[] = $col;
			// The value being restored must survive this user's save filters,
			// or the guard would trip after hooks fired.
			if ( in_array( $col, array( 'post_title', 'post_excerpt', 'post_content' ), true )
				&& self::stored_value( $col, $restore[ $field ]['before_raw'], $post->ID ) !== (string) $restore[ $field ]['before_raw'] ) {
				return self::error( 'asc_restore_would_change', sprintf( 'Your account cannot store the original %s (it contains markup your role cannot save). Ask an administrator to roll back.', $col ), 409, array( 'field' => $col ) );
			}
		}
		if ( $cols ) {
			$col = self::untouched_change( $post, $cols );
			if ( '' !== $col ) {
				return self::error( 'asc_untouched_field_would_change', sprintf( 'Rolling back would alter %s, which this rollback does not restore. Ask an administrator to roll back.', $col ), 409, array( 'field' => $col ) );
			}
		}
		$slugs = array();
		if ( isset( $restore['slug'] ) ) {
			$slugs[] = (string) $restore['slug']['before_raw'];
		}
		if ( isset( $restore['_status_side'] ) && is_array( $restore['_status_side']['before_raw'] ) && isset( $restore['status'] )
			&& in_array( (string) $restore['status']['before_raw'], array( 'publish', 'private' ), true ) ) {
			$slugs[] = (string) $restore['_status_side']['before_raw']['post_name'];
		}
		foreach ( array_filter( $slugs ) as $slug ) {
			if ( wp_unique_post_slug( $slug, $post->ID, 'publish', $post->post_type, $post->post_parent ) !== $slug ) {
				return self::error( 'asc_slug_conflict', sprintf( 'slug "%s" is now used by another post; rolling back would duplicate it.', $slug ), 409 );
			}
		}
		if ( isset( $restore['status'] ) || isset( $restore['date_gmt'] ) ) {
			$status_after = isset( $restore['status'] ) ? (string) $restore['status']['before_raw'] : (string) $post->post_status;
			if ( isset( $restore['_status_side'] ) && is_array( $restore['_status_side']['before_raw'] ) ) {
				$gmt_after = (string) $restore['_status_side']['before_raw']['post_date_gmt'];
			} elseif ( isset( $restore['date_gmt'] ) ) {
				$gmt_after = (string) $restore['date_gmt']['before_raw'];
			} else {
				$gmt_after = (string) $post->post_date_gmt;
			}
			// A scheduled time that has passed can no longer be restored as future.
			$check = self::check_schedule( $status_after, $gmt_after, true, MINUTE_IN_SECONDS );
			if ( is_wp_error( $check ) ) {
				return self::error( 'asc_restore_schedule', 'Rolling back would restore a schedule WordPress cannot keep: ' . $check->get_error_message(), 409 );
			}
		}
		foreach ( $restore as $field => $row ) {
			if ( '_status_side' === $field ) {
				continue;
			}
			$value = $row['before_raw'];
			if ( 'status' === $field ) {
				$check = self::check_status( $post, (string) $value );
			} elseif ( 'featured_image' === $field ) {
				$check = self::check_featured_image( $post->post_type, (int) $value );
			} elseif ( 'meta' === $field ) {
				$check   = true;
				$allowed = self::writable_meta_keys( $post );
				foreach ( array_keys( (array) $value ) as $key ) {
					$check = self::check_meta_key( $post, (string) $key, $allowed );
					if ( is_wp_error( $check ) ) {
						break;
					}
				}
			} elseif ( 'terms' === $field ) {
				$check = true;
				foreach ( (array) $value as $tax => $ids ) {
					$check = self::resolve_terms( $post, (string) $tax, array_map( 'intval', (array) $ids ) );
					if ( is_wp_error( $check ) ) {
						break;
					}
				}
			} else {
				$check = true;
			}
			if ( is_wp_error( $check ) ) {
				return $check;
			}
		}
		return true;
	}

	private static function add( array &$plan, $field, $before, $after ) {
		if ( self::canon( $before ) !== self::canon( $after ) ) {
			$plan[ $field ] = array(
				'before_raw'  => $before,
				'after_raw'   => $after,
				'planned_raw' => $after,
			);
		}
	}

	// --- applying ----------------------------------------------------------------

	/**
	 * Apply $key ('after_raw' or 'before_raw') of every field: meta, terms and
	 * thumbnail first, then all post columns in one wp_update_post().
	 *
	 * @return true|array{failed:string,written:string[]}
	 */
	private static function apply_plan( $post_id, array $plan, $key ) {
		$written = array();
		foreach ( array( 'seo', 'meta', 'terms', 'featured_image' ) as $field ) {
			if ( ! isset( $plan[ $field ] ) ) {
				continue;
			}
			// Listed before applying: a side field spans several taxonomies or
			// meta keys, and a failure part-way must still be restored in full.
			$written[] = $field;
			if ( ! self::apply_side_field( $post_id, $field, $plan[ $field ][ $key ] ) ) {
				return array(
					'failed'  => $field,
					'written' => $written,
				);
			}
		}

		$columns = array();
		foreach ( self::POST_COLUMNS as $field => $col ) {
			if ( isset( $plan[ $field ] ) ) {
				$columns[ $col ] = $plan[ $field ][ $key ];
			}
		}
		if ( 'before_raw' === $key && isset( $plan['_status_side'] ) && is_array( $plan['_status_side']['before_raw'] ) ) {
			$columns = array_merge( $plan['_status_side']['before_raw'], $columns );
		}
		if ( isset( $columns['post_date_gmt'] ) && ! isset( $columns['post_date'] ) && self::ZERO_DATE !== (string) $columns['post_date_gmt'] ) {
			// Scheduling (FEAT-02): the local date follows the UTC date.
			$columns['post_date'] = get_date_from_gmt( (string) $columns['post_date_gmt'] );
		}
		if ( $columns ) {
			$guard_before = self::read_columns( $post_id, self::GUARDED_COLUMNS );
			$args         = array_merge( array( 'ID' => $post_id ), $columns );
			if ( ! isset( $columns['post_status'] ) && ! isset( $columns['post_date'] ) ) {
				// WordPress re-dates never-published drafts on every save
				// unless the date is passed explicitly; keep it unchanged.
				$args['post_date'] = $guard_before['post_date'];
				$args['edit_date'] = true;
			} elseif ( isset( $columns['post_date'] ) ) {
				$args['edit_date'] = true;
			}
			// Record the exact post_modified_gmt this call writes, so the guard
			// restore below can tell its own write from a later one.
			// Only this post's own write: wp_update_post() also inserts a
			// revision through the same filter. The filter sees slashed data.
			$written_row = null;
			$capture     = static function ( $data, $postarr ) use ( &$written_row, $post_id ) {
				if ( null === $written_row && isset( $postarr['ID'] ) && (int) $postarr['ID'] === (int) $post_id ) {
					$written_row = wp_unslash( $data );
				}
				return $data;
			};
			add_filter( 'wp_insert_post_data', $capture, PHP_INT_MAX, 2 );
			$res = wp_update_post( wp_slash( $args ), true );
			remove_filter( 'wp_insert_post_data', $capture, PHP_INT_MAX );
			clean_post_cache( $post_id );
			$after        = self::read_columns( $post_id, self::GUARDED_COLUMNS );
			$allowed      = array_keys( $columns );
			if ( isset( $columns['post_status'] ) ) {
				$allowed = array_merge( $allowed, self::STATUS_SIDE_COLUMNS );
			}
			$ok = ! is_wp_error( $res ) && $res;
			foreach ( $columns as $col => $value ) {
				// Explicit fields must match exactly; restored date side
				// columns may be normalised by WordPress.
				if ( ! in_array( $col, self::POST_COLUMNS, true ) ) {
					continue;
				}
				if ( (string) $after[ $col ] !== (string) $value ) {
					$ok = false;
				}
			}
			foreach ( self::GUARDED_COLUMNS as $col ) {
				if ( ! in_array( $col, $allowed, true ) && (string) $after[ $col ] !== (string) $guard_before[ $col ] ) {
					$ok = false; // Another column changed unexpectedly.
				}
			}
			if ( ! $ok ) {
				if ( ! is_wp_error( $res ) && $res ) {
					// Put the row back exactly as it was. A direct update, not
					// wp_update_post(): the save filters that caused the
					// mismatch would otherwise alter the restore too.
					// Conditional on the row still being the one this call
					// wrote, so a concurrent save is never overwritten.
					// The WHERE clause matches every guarded column (and the
					// modified time) as this call wrote them, so a concurrent
					// save within the same second is not overwritten either.
					global $wpdb;
					$rows = 0;
					if ( is_array( $written_row ) && isset( $written_row['post_modified_gmt'] ) ) {
						$where = array(
							'ID'                => $post_id,
							'post_modified_gmt' => (string) $written_row['post_modified_gmt'],
						);
						foreach ( self::GUARDED_COLUMNS as $col ) {
							// WordPress fills an empty post_name after the filter.
							if ( 'post_name' === $col && '' === (string) $written_row[ $col ] ) {
								continue;
							}
							if ( array_key_exists( $col, $written_row ) ) {
								$where[ $col ] = (string) $written_row[ $col ];
							}
						}
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
						$rows = $wpdb->update( $wpdb->posts, $guard_before, $where );
					}
					clean_post_cache( $post_id );
					if ( 1 !== (int) $rows && self::canon( self::read_columns( $post_id, self::GUARDED_COLUMNS ) ) !== self::canon( $guard_before ) ) {
						return array(
							'failed'          => 'post_columns',
							'written'         => $written,
							'columns_dirty'   => true,
						);
					}
				}
				return array(
					'failed'  => implode( ',', array_intersect_key( array_flip( self::POST_COLUMNS ), $columns ) ),
					'written' => $written,
				);
			}
			foreach ( self::POST_COLUMNS as $field => $col ) {
				if ( isset( $plan[ $field ] ) ) {
					$written[] = $field;
				}
			}
		}
		return true;
	}

	private static function apply_side_field( $post_id, $field, $value ) {
		switch ( $field ) {
			case 'featured_image':
				if ( (int) $value > 0 ) {
					set_post_thumbnail( $post_id, (int) $value );
				} else {
					delete_post_thumbnail( $post_id );
				}
				wp_cache_delete( $post_id, 'post_meta' );
				return (int) get_post_thumbnail_id( $post_id ) === (int) $value;
			case 'terms':
				foreach ( (array) $value as $tax => $ids ) {
					$res = wp_set_object_terms( $post_id, array_map( 'intval', (array) $ids ), $tax, false );
					if ( is_wp_error( $res ) ) {
						return false;
					}
					clean_object_term_cache( $post_id, get_post_type( $post_id ) );
					if ( self::current_terms( $post_id, $tax ) !== array_values( array_map( 'intval', (array) $ids ) ) ) {
						return false;
					}
				}
				return true;
			case 'meta':
				foreach ( (array) $value as $key => $val ) {
					if ( null === $val ) {
						delete_post_meta( $post_id, (string) $key );
					} else {
						update_post_meta( $post_id, (string) $key, wp_slash( (string) $val ) );
					}
					wp_cache_delete( $post_id, 'post_meta' );
					if ( self::read_meta( $post_id, (string) $key ) !== $val ) {
						return false;
					}
				}
				return true;
			case 'seo':
				// Post meta or the AIOSEO 4 table, per the storage key.
				foreach ( (array) $value as $pair ) {
					list( $key, $val ) = $pair;
					if ( ! AI_Site_Connector_SEO::write_value( $post_id, (string) $key, (string) $val ) ) {
						return false;
					}
				}
				return true;
		}
		return false;
	}

	/**
	 * Restore the given fields to before_raw after a failed update.
	 *
	 * @return string[] Fields that could not be restored.
	 */
	private static function restore_written( $post_id, array $plan, array $fields ) {
		$subset = array();
		foreach ( $fields as $field ) {
			if ( isset( $plan[ $field ] ) ) {
				$subset[ $field ] = $plan[ $field ];
			}
		}
		if ( ( isset( $subset['status'] ) || isset( $subset['date_gmt'] ) ) && isset( $plan['_status_side'] ) ) {
			$subset['_status_side'] = $plan['_status_side'];
		}
		if ( empty( $subset ) ) {
			return array();
		}
		$res = self::apply_plan( $post_id, $subset, 'before_raw' );
		if ( true === $res ) {
			return array();
		}
		// The failed field is listed in `written` (it may be partly applied)
		// but was not restored.
		$done = array_diff( $res['written'], array( $res['failed'] ) );
		return array_values( array_diff( array_keys( $subset ), $done, array( '_status_side' ) ) );
	}

	private static function current_terms( $post_id, $tax ) {
		$ids = wp_get_object_terms( $post_id, $tax, array( 'fields' => 'ids' ) );
		$ids = is_wp_error( $ids ) ? array() : array_map( 'intval', $ids );
		sort( $ids );
		return array_values( $ids );
	}

	private static function read_columns( $post_id, array $cols ) {
		clean_post_cache( $post_id );
		$post = get_post( $post_id );
		$out  = array();
		foreach ( $cols as $col ) {
			$out[ $col ] = $post ? (string) $post->$col : '';
		}
		return $out;
	}

	/**
	 * Current stored value of a field in the same shape as a plan value.
	 */
	private static function read_field( $post_id, $field, $shape ) {
		if ( isset( self::POST_COLUMNS[ $field ] ) ) {
			$cols = self::read_columns( $post_id, array( self::POST_COLUMNS[ $field ] ) );
			return $cols[ self::POST_COLUMNS[ $field ] ];
		}
		switch ( $field ) {
			case 'featured_image':
				wp_cache_delete( $post_id, 'post_meta' );
				return (int) get_post_thumbnail_id( $post_id );
			case 'terms':
				$out = array();
				foreach ( array_keys( (array) $shape ) as $tax ) {
					$out[ $tax ] = self::current_terms( $post_id, $tax );
				}
				ksort( $out );
				return $out;
			case 'meta':
				$out = array();
				wp_cache_delete( $post_id, 'post_meta' );
				foreach ( array_keys( (array) $shape ) as $key ) {
					$now         = self::read_meta( $post_id, (string) $key );
					$out[ $key ] = false === $now ? '' : $now;
				}
				ksort( $out );
				return $out;
			case 'seo':
				$out = array();
				foreach ( (array) $shape as $f => $pair ) {
					$out[ $f ] = array( $pair[0], AI_Site_Connector_SEO::read_value( $post_id, (string) $pair[0] ) );
				}
				ksort( $out );
				return $out;
		}
		return null;
	}

	// --- snapshots (one non-autoloaded option each + per-post index rows) ---

	private static function snapshot_ids( $post_id ) {
		$ids = array_map( 'strval', (array) get_post_meta( $post_id, self::INDEX_META, false ) );
		sort( $ids );
		return $ids;
	}

	private static function load_snapshot( $id ) {
		if ( ! preg_match( '/^[0-9]{14}-[A-Za-z0-9]{6}$/', (string) $id ) ) {
			return null;
		}
		$snap = get_option( self::OPTION_PREFIX . $id, null );
		return is_array( $snap ) ? $snap : null;
	}

	/**
	 * @return string|WP_Error Snapshot ID.
	 */
	private static function store_snapshot( $post_id, array $plan ) {
		$id   = gmdate( 'YmdHis' ) . '-' . wp_generate_password( 6, false, false );
		$data = array(
			'post_id'     => (int) $post_id,
			'created_gmt' => gmdate( 'Y-m-d H:i:s' ),
			'user_id'     => get_current_user_id(),
			'state'       => 'pending',
			'fields'      => self::snapshot_fields( $plan, true ),
		);
		if ( ! self::lock_snapshots() ) {
			return self::error( 'asc_snapshot_busy', 'Snapshot maintenance is busy; retry the update.', 503 );
		}
		try {
			if ( ! self::prune_snapshot_storage( 1 ) ) {
				return self::error( 'asc_snapshot_quota', 'Could not free snapshot capacity. Recover interrupted updates with rollback, or have an administrator review and discard stuck recovery snapshots (wp ai-connector stuck-snapshots); nothing was changed.', 503 );
			}
			// The lock makes quota admission atomic across different posts.
			// Autoload off keeps snapshot payloads out of every page load.
			if ( ! add_option( self::OPTION_PREFIX . $id, $data, '', false ) || ! add_post_meta( $post_id, self::INDEX_META, $id ) ) {
				delete_option( self::OPTION_PREFIX . $id );
				return self::error( 'asc_snapshot_failed', 'Could not store a rollback snapshot; nothing was changed.', 500 );
			}
			wp_cache_delete( $post_id, 'post_meta' );
			if ( ! in_array( $id, self::snapshot_ids( $post_id ), true ) || ! self::load_snapshot( $id ) ) {
				delete_option( self::OPTION_PREFIX . $id );
				delete_post_meta( $post_id, self::INDEX_META, $id );
				return self::error( 'asc_snapshot_failed', 'Could not store a rollback snapshot; nothing was changed.', 500 );
			}
			self::prune( $post_id );
			return $id;
		} finally {
			self::unlock_snapshots();
		}
	}

	/**
	 * Plan rows as stored: before/after values; while pending, after_raw is
	 * unknown (null) and planned_raw holds the intended value.
	 */
	private static function snapshot_fields( array $plan, $pending ) {
		$out = array();
		foreach ( $plan as $field => $row ) {
			$out[ $field ] = array(
				'before_raw'  => $row['before_raw'],
				'after_raw'   => $pending ? null : $row['after_raw'],
				'planned_raw' => isset( $row['planned_raw'] ) ? $row['planned_raw'] : $row['after_raw'],
			);
		}
		return $out;
	}

	private static function finalize_snapshot( $id, array $plan ) {
		$snap = self::load_snapshot( $id );
		if ( ! $snap ) {
			return false;
		}
		$snap['fields'] = self::snapshot_fields( $plan, false );
		$snap['state']  = 'applied';
		update_option( self::OPTION_PREFIX . $id, $snap, false );
		$check = self::load_snapshot( $id );
		return $check && 'applied' === $check['state'];
	}

	private static function set_snapshot_state( $id, $state ) {
		$snap = self::load_snapshot( $id );
		if ( $snap ) {
			$snap['state'] = $state;
			update_option( self::OPTION_PREFIX . $id, $snap, false );
			$check = self::load_snapshot( $id );
			return $check && $state === $check['state'];
		}
		return false;
	}

	private static function prune( $post_id ) {
		$ids = self::snapshot_ids( $post_id );
		$n   = count( $ids );
		foreach ( $ids as $old ) {
			if ( $n <= self::MAX_SNAPSHOTS ) {
				break;
			}
			// As with global retention, respect pins written by other requests.
			wp_cache_delete( self::OPTION_PREFIX . $old, 'options' );
			$snap = self::load_snapshot( $old );
			if ( $snap && in_array( $snap['state'], array( 'pending', 'revert_incomplete' ), true ) ) {
				continue; // Only record needed to recover an interrupted update.
			}
			delete_option( self::OPTION_PREFIX . $old );
			delete_post_meta( $post_id, self::INDEX_META, $old );
			--$n;
		}
	}

	/**
	 * Serialize quota admission and rollback pinning across all site posts.
	 * Connection-scoped locks release automatically if a request dies.
	 */
	private static function snapshot_lock_name() {
		global $wpdb;
		return 'ai_site_connector_snapshots_' . md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . ':' . $wpdb->options );
	}

	/**
	 * Take the site snapshot lock, waiting up to LOCK_WAIT seconds (SEC2-11).
	 *
	 * MySQL/MariaDB: a named GET_LOCK (released with the connection). Where
	 * GET_LOCK is unavailable (some dev hosts return NULL; the SQLite
	 * integration used by Playground returns a dummy '1=1'), an option row inserted with INSERT IGNORE
	 * acts as the lock; it carries an expiry so a crashed request cannot hold
	 * it for longer than LOCK_TTL seconds.
	 *
	 * @return bool
	 */
	private static function lock_snapshots() {
		global $wpdb;
		self::$lock_token = '';
		$wait             = max( 0, (int) apply_filters( 'ai_site_connector_snapshot_lock_wait', self::LOCK_WAIT ) );
		$got              = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::snapshot_lock_name(), $wait ) );
		// MySQL/MariaDB answer 1 (acquired) or 0 (timed out). Anything else
		// means named locks are unsupported: NULL on some hosts, and the
		// SQLite Database Integration (Playground) returns a dummy '1=1'.
		if ( null !== $got && '1' === (string) $got ) {
			return true;
		}
		if ( null !== $got && '0' === (string) $got ) {
			return false;
		}
		// No named locks on this database: fall back to an option row.
		// Bounded: one attempt per 200 ms of the wait, plus a stale-lock retry.
		$attempts = $wait * 5 + 2;
		for ( $i = 0; $i < $attempts; $i++ ) {
			$token = ( time() + self::LOCK_TTL ) . ':' . wp_generate_password( 12, false, false );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::LOCK_OPTION, $token ) );
			if ( 1 === (int) $inserted ) {
				self::$lock_token = $token;
				return true;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$held = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_OPTION ) );
			if ( '' !== $held && (int) strtok( $held, ':' ) < time() ) {
				// Expired: its holder died. Remove exactly that row and retry.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::LOCK_OPTION, $held ) );
				continue;
			}
			if ( $i + 1 < $attempts ) {
				usleep( 200000 );
			}
		}
		return false;
	}

	private static function unlock_snapshots() {
		global $wpdb;
		if ( '' !== self::$lock_token ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::LOCK_OPTION, self::$lock_token ) );
			self::$lock_token = '';
			return;
		}
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::snapshot_lock_name() ) );
	}

	/**
	 * Keep at most 100 snapshots site-wide and expire completed ones at 30
	 * days. Pending/failed recovery records never expire: if they fill the
	 * quota, new updates must wait for recovery instead of losing rollback.
	 * Only option names are loaded together; payloads are read one at a time.
	 * Caller must hold the site snapshot lock.
	 *
	 * @param int $reserve Slots needed for a new snapshot.
	 * @return bool Whether cleanup succeeded and the reserved slots fit.
	 */
	private static function prune_snapshot_storage( $reserve = 0 ) {
		global $wpdb;
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name ASC", $wpdb->esc_like( self::OPTION_PREFIX ) . '%' ) );
		if ( ! is_array( $names ) || '' !== $wpdb->last_error ) {
			return false;
		}
		$count  = count( $names );
		$cutoff = gmdate( 'YmdHis', time() - self::SNAPSHOT_TTL_DAYS * DAY_IN_SECONDS );
		foreach ( $names as $name ) {
			$id = substr( $name, strlen( self::OPTION_PREFIX ) );
			if ( $count + $reserve <= self::MAX_SITE_SNAPSHOTS && substr( $id, 0, 14 ) >= $cutoff ) {
				continue;
			}
			// A previous read in this request may predate another request's pin.
			wp_cache_delete( $name, 'options' );
			$snap = self::load_snapshot( $id );
			if ( ! $snap || ! in_array( $snap['state'], array( 'applied', 'reverted', 'rolled_back' ), true ) ) {
				// get_option otherwise retains every recovery payload in memory.
				wp_cache_delete( $name, 'options' );
				continue;
			}
			if ( ! delete_option( $name ) ) {
				return false;
			}
			delete_post_meta( (int) $snap['post_id'], self::INDEX_META, $id );
			--$count;
		}
		return $count + $reserve <= self::MAX_SITE_SNAPSHOTS;
	}

	/** Daily TTL/quota cleanup, also run before each real content update. */
	public static function prune_snapshots() {
		if ( ! self::lock_snapshots() ) {
			return false;
		}
		try {
			return self::prune_snapshot_storage();
		} finally {
			self::unlock_snapshots();
		}
	}

	/** Site Health warns once stored snapshots reach this share of the quota (SEC2-19). */
	const QUOTA_WARN_PERCENT = 80;

	/**
	 * Whether a snapshot is a stuck recovery record (SEC2-19): a failed
	 * rollback (revert_incomplete) or an update interrupted more than
	 * PENDING_GRACE seconds ago. These never expire on their own.
	 *
	 * @param array    $snap Stored snapshot.
	 * @param int|null $now  Current Unix time.
	 * @return bool
	 */
	public static function is_stuck( array $snap, $now = null ) {
		$state = isset( $snap['state'] ) ? (string) $snap['state'] : '';
		if ( 'revert_incomplete' === $state ) {
			return true;
		}
		if ( 'pending' !== $state ) {
			return false;
		}
		$created = isset( $snap['created_gmt'] ) ? strtotime( $snap['created_gmt'] . ' UTC' ) : false;
		$now     = null === $now ? time() : (int) $now;
		// No readable creation time: treat it as old rather than pinning it forever.
		return false === $created || $now - $created >= self::PENDING_GRACE;
	}

	/**
	 * Site-wide snapshot usage (SEC2-19): how many snapshots are stored
	 * against the MAX_SITE_SNAPSHOTS quota and which are stuck recovery
	 * records. Payloads are read one at a time and never returned.
	 *
	 * @return array{total:int, limit:int, percent:int, stuck:array<int, array{snapshot_id:string, post_id:int, state:string, created_gmt:string}>}|WP_Error
	 */
	public static function snapshot_usage() {
		global $wpdb;
		// Live read of the snapshot store for the admin usage card; caching would report stale quota.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name ASC", $wpdb->esc_like( self::OPTION_PREFIX ) . '%' ) );
		if ( ! is_array( $names ) || '' !== $wpdb->last_error ) {
			return self::error( 'asc_snapshot_usage_failed', 'Could not read the snapshot store.', 500 );
		}
		$stuck = array();
		foreach ( $names as $name ) {
			$id   = substr( $name, strlen( self::OPTION_PREFIX ) );
			$snap = self::load_snapshot( $id );
			wp_cache_delete( $name, 'options' );
			if ( $snap && self::is_stuck( $snap ) ) {
				$stuck[] = array(
					'snapshot_id' => $id,
					'post_id'     => isset( $snap['post_id'] ) ? (int) $snap['post_id'] : 0,
					'state'       => (string) $snap['state'],
					'created_gmt' => isset( $snap['created_gmt'] ) ? (string) $snap['created_gmt'] : '',
				);
			}
		}
		$total = count( $names );
		return array(
			'total'   => $total,
			'limit'   => self::MAX_SITE_SNAPSHOTS,
			'percent' => (int) floor( $total * 100 / self::MAX_SITE_SNAPSHOTS ),
			'stuck'   => $stuck,
		);
	}

	/**
	 * Discard one stuck recovery snapshot (SEC2-19) so it no longer holds a
	 * quota slot. Only stuck records qualify: applied snapshots expire on
	 * their own, and a fresh pending one belongs to an update in progress.
	 * Discarding gives up the ability to roll that update back, so the post
	 * should be checked by hand first; the action is audited.
	 *
	 * @param string $snapshot_id Snapshot ID.
	 * @return array{snapshot_id:string, post_id:int, state:string}|WP_Error
	 */
	public static function discard_stuck_snapshot( $snapshot_id ) {
		$snapshot_id = (string) $snapshot_id;
		if ( ! self::lock_snapshots() ) {
			return self::error( 'asc_snapshot_busy', 'Snapshot maintenance is busy; retry.', 503 );
		}
		try {
			wp_cache_delete( self::OPTION_PREFIX . $snapshot_id, 'options' );
			$snap = self::load_snapshot( $snapshot_id );
			if ( ! $snap ) {
				return self::error( 'asc_snapshot_not_found', 'Snapshot not found.', 404 );
			}
			if ( ! self::is_stuck( $snap ) ) {
				return self::error( 'asc_snapshot_not_stuck', sprintf( 'Snapshot is %s, not a stuck recovery record; only revert_incomplete or interrupted pending snapshots can be discarded.', (string) $snap['state'] ), 409 );
			}
			if ( ! delete_option( self::OPTION_PREFIX . $snapshot_id ) ) {
				return self::error( 'asc_snapshot_discard_failed', 'Could not delete the snapshot.', 500 );
			}
			$post_id = isset( $snap['post_id'] ) ? (int) $snap['post_id'] : 0;
			delete_post_meta( $post_id, self::INDEX_META, $snapshot_id );
			self::audit( 'content_snapshot_discarded', $post_id, sprintf( 'stuck %s snapshot %s discarded; that update can no longer be rolled back.', (string) $snap['state'], $snapshot_id ) );
			return array(
				'snapshot_id' => $snapshot_id,
				'post_id'     => $post_id,
				'state'       => (string) $snap['state'],
			);
		} finally {
			self::unlock_snapshots();
		}
	}

	/**
	 * Remove a post's snapshot options when the post is permanently deleted
	 * (they hold copies of its content).
	 */
	public static function delete_post_snapshots( $post_id ) {
		foreach ( self::snapshot_ids( (int) $post_id ) as $id ) {
			delete_option( self::OPTION_PREFIX . $id );
		}
	}

	public static function register_hooks() {
		add_action( 'before_delete_post', array( __CLASS__, 'delete_post_snapshots' ) );
		// Reuse the plugin's daily retention event and its deactivation cleanup.
		add_action( 'ai_site_connector_audit_log_prune', array( __CLASS__, 'prune_snapshots' ) );
	}

	// --- output helpers --------------------------------------------------------

	/**
	 * Diff for responses: content is summarised (length + sha256); SEO is
	 * shown as field => value.
	 */
	private static function public_diff( array $plan ) {
		$out = array();
		foreach ( $plan as $field => $row ) {
			if ( '_status_side' === $field ) {
				continue;
			}
			$before = $row['before_raw'];
			$after  = $row['after_raw'];
			if ( 'content' === $field ) {
				$before = self::summary( $before );
				$after  = self::summary( $after );
			} elseif ( 'seo' === $field ) {
				$before = wp_list_pluck( array_map( array( __CLASS__, 'pair' ), (array) $before ), 'value' );
				$after  = wp_list_pluck( array_map( array( __CLASS__, 'pair' ), (array) $after ), 'value' );
			}
			$out[ $field ] = array(
				'before' => $before,
				'after'  => $after,
			);
		}
		return $out;
	}

	/**
	 * Bounded unified diff (line based, DIFF_CONTEXT lines of context) for
	 * reviewing a content change before applying it (#122). Sides over
	 * DIFF_MAX_BYTES are not diffed; output stops after DIFF_MAX_LINES with
	 * truncated=true. The length/sha256 summary stays authoritative.
	 *
	 * @param string $before Stored value now.
	 * @param string $after  Value that would be stored.
	 * @return array{format:string, text:string, truncated:bool, omitted:string|null}
	 */
	private static function unified_diff( $before, $after ) {
		$result = array(
			'format'    => 'unified',
			'text'      => '',
			'truncated' => false,
			'omitted'   => null,
		);
		if ( strlen( $before ) > self::DIFF_MAX_BYTES || strlen( $after ) > self::DIFF_MAX_BYTES ) {
			$result['omitted'] = 'content_too_large';
			return $result;
		}
		if ( ! class_exists( 'Text_Diff', false ) ) {
			require_once ABSPATH . WPINC . '/Text/Diff.php';
		}
		$from = '' === $before ? array() : preg_split( '/\r\n|\r|\n/', $before );
		$to   = '' === $after ? array() : preg_split( '/\r\n|\r|\n/', $after );
		$diff = new Text_Diff( 'auto', array( $from, $to ) );

		// Tagged lines with their old/new line numbers.
		$rows = array();
		$old  = 0;
		$new  = 0;
		foreach ( $diff->getDiff() as $op ) {
			$orig  = is_array( $op->orig ) ? $op->orig : array();
			$final = is_array( $op->final ) ? $op->final : array();
			if ( $op instanceof Text_Diff_Op_copy ) {
				foreach ( $orig as $line ) {
					$rows[] = array( ' ', $line, ++$old, ++$new );
				}
				continue;
			}
			foreach ( $orig as $line ) {
				$rows[] = array( '-', $line, ++$old, $new );
			}
			foreach ( $final as $line ) {
				$rows[] = array( '+', $line, $old, ++$new );
			}
		}

		// Group changed rows with their context into hunks.
		$keep = array();
		foreach ( $rows as $i => $row ) {
			if ( ' ' !== $row[0] ) {
				for ( $j = max( 0, $i - self::DIFF_CONTEXT ); $j <= min( count( $rows ) - 1, $i + self::DIFF_CONTEXT ); $j++ ) {
					$keep[ $j ] = true;
				}
			}
		}
		ksort( $keep );
		$out   = array();
		$hunk  = array();
		$lines = 0;
		$flush = static function () use ( &$hunk, &$out ) {
			if ( ! $hunk ) {
				return;
			}
			$old_start = 0;
			$new_start = 0;
			$old_len   = 0;
			$new_len   = 0;
			foreach ( $hunk as $row ) {
				if ( '+' !== $row[0] ) {
					$old_start = $old_start ? $old_start : $row[2];
					++$old_len;
				}
				if ( '-' !== $row[0] ) {
					$new_start = $new_start ? $new_start : $row[3];
					++$new_len;
				}
			}
			$out[] = sprintf( '@@ -%d,%d +%d,%d @@', $old_start, $old_len, $new_start, $new_len );
			foreach ( $hunk as $row ) {
				$out[] = $row[0] . $row[1];
			}
			$hunk = array();
		};
		$previous = -2;
		foreach ( array_keys( $keep ) as $i ) {
			if ( $i !== $previous + 1 ) {
				$flush();
			}
			if ( $lines >= self::DIFF_MAX_LINES ) {
				$result['truncated'] = true;
				break;
			}
			$hunk[] = $rows[ $i ];
			++$lines;
			$previous = $i;
		}
		$flush();
		$result['text'] = implode( "\n", $out );
		return $result;
	}

	private static function summary( $text ) {
		return array(
			'length' => strlen( (string) $text ),
			'sha256' => hash( 'sha256', (string) $text ),
		);
	}

	private static function pair( $pair ) {
		return array( 'value' => is_array( $pair ) && isset( $pair[1] ) ? $pair[1] : '' );
	}

	private static function canon( $v ) {
		return wp_json_encode( $v );
	}

	private static function audit( $action, $post_id, $message ) {
		if ( class_exists( 'AI_Site_Connector_Audit_Log' ) ) {
			AI_Site_Connector_Audit_Log::record(
				$action,
				array(
					'tool'        => AI_Site_Connector_Permissions::TOOL_WRITE_CONTENT,
					'target_type' => 'post',
					'target_id'   => (int) $post_id,
					'message'     => sprintf( 'Post %d: %s', (int) $post_id, $message ),
				)
			);
		}
	}

	private static function error( $code, $message, $status, $extra = array() ) {
		return new WP_Error( $code, $message, array_merge( array( 'status' => $status ), $extra ) );
	}
}
