<?php
/**
 * Move a post to the trash, or restore it, safely (FEAT-03).
 *
 * Safety model:
 *  - Dry-run by default: reports what would happen and writes nothing.
 *  - Trashing needs BOTH the write_content and destructive_operations tool
 *    permissions (each off by default); restoring needs write_content.
 *    Both honour read-only mode and the site-wide disable switch.
 *  - Only the trash: never deletes permanently. Refused when the site has
 *    the trash disabled (EMPTY_TRASH_DAYS = 0), because wp_trash_post()
 *    would then delete the post outright.
 *  - Targets: the post types and statuses wp_update_content may change;
 *    per-object delete_post capability. The front page, posts page and
 *    privacy policy page are refused.
 *  - WordPress keeps the trashed post intact (content, meta, terms) and
 *    records its previous status and slug, which is the snapshot: restore
 *    puts back that status (not WordPress's default of draft) and slug.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Content_Trash {

	const ACTIONS = array( 'trash', 'restore' );

	/**
	 * Trash or restore one post. Dry-run by default.
	 *
	 * @param int    $post_id Target post.
	 * @param string $action  trash|restore.
	 * @param bool   $dry_run Report only.
	 * @return array|WP_Error
	 */
	public static function run( $post_id, $action, $dry_run = true ) {
		$action = (string) $action;
		if ( ! in_array( $action, self::ACTIONS, true ) ) {
			return self::error( 'asc_invalid_action', 'action must be trash or restore.', 400 );
		}
		$post = get_post( (int) $post_id );
		if ( ! $post ) {
			return self::error( 'asc_post_not_found', 'Post not found.', 404 );
		}
		if ( ! in_array( $post->post_type, AI_Site_Connector_Content_Update::writable_post_types(), true ) ) {
			return self::error( 'asc_unsupported_post_type', sprintf( 'Post type %s cannot be changed with this tool.', $post->post_type ), 400 );
		}
		if ( ! current_user_can( 'delete_post', $post->ID ) ) {
			return self::error( 'asc_forbidden_post', 'You cannot trash or restore this post.', 403 );
		}
		// R23SEC-02: a dry run returns the title, status, child count and
		// publish warning, so it needs read_content (R22SEC-04); a real run
		// checks write_content before its no_op answer (destructive_operations
		// is still checked before trashing).
		$access = AI_Site_Connector_Content_Update::access_gate( (bool) $dry_run, $post->ID );
		if ( is_wp_error( $access ) ) {
			return $access;
		}
		return 'trash' === $action ? self::trash( $post, (bool) $dry_run ) : self::restore( $post, (bool) $dry_run );
	}

	/**
	 * @return array|WP_Error
	 */
	private static function trash( WP_Post $post, $dry_run ) {
		if ( 'trash' === $post->post_status ) {
			return self::result( $post, 'trash', $dry_run, 'no_op', $post->post_status );
		}
		if ( ! in_array( $post->post_status, AI_Site_Connector_Content_Update::CORE_STATUSES, true ) ) {
			return self::error( 'asc_unsupported_status', sprintf( 'Posts in status %s cannot be trashed with this tool.', $post->post_status ), 400 );
		}
		if ( ! EMPTY_TRASH_DAYS ) {
			return self::error( 'asc_trash_disabled', 'The trash is disabled on this site (EMPTY_TRASH_DAYS is 0), so trashing would delete the post permanently. Refused.', 409 );
		}
		$special = self::special_page( $post->ID );
		if ( '' !== $special ) {
			return self::error( 'asc_protected_page', sprintf( 'This page is the site %s; change that setting before trashing it.', $special ), 409 );
		}

		$result = self::result( $post, 'trash', $dry_run, $dry_run ? 'dry_run' : '', $post->post_status );
		$kids   = get_children(
			array(
				'post_parent' => $post->ID,
				'post_type'   => $post->post_type,
				'post_status' => 'any',
				'fields'      => 'ids',
				'numberposts' => 100,
			)
		);
		if ( $kids ) {
			$result['warnings'][] = sprintf( '%d child item(s) stay in place and will point at a trashed parent.', count( $kids ) );
		}
		if ( 'publish' === $post->post_status ) {
			$result['warnings'][] = 'The post is published: its URL will return 404 while it is in the trash.';
		}
		if ( $dry_run ) {
			return $result;
		}
		$gate = self::gate( $post->ID, true );
		if ( is_wp_error( $gate ) ) {
			return $gate;
		}
		$done = wp_trash_post( $post->ID );
		clean_post_cache( $post->ID );
		if ( ! $done || 'trash' !== get_post_status( $post->ID ) ) {
			$result['reason'] = 'write_failed';
			return $result;
		}
		$result['applied'] = true;
		$result['reason']  = 'ok';
		$result['status']  = 'trash';
		self::audit( 'content_trashed', $post->ID, sprintf( 'Moved to trash (was %s).', $post->post_status ) );
		return $result;
	}

	/**
	 * @return array|WP_Error
	 */
	private static function restore( WP_Post $post, $dry_run ) {
		if ( 'trash' !== $post->post_status ) {
			return self::result( $post, 'restore', $dry_run, 'no_op', $post->post_status );
		}
		$previous = (string) get_post_meta( $post->ID, '_wp_trash_meta_status', true );
		if ( ! in_array( $previous, AI_Site_Connector_Content_Update::CORE_STATUSES, true ) ) {
			$previous = 'draft';
		}
		$type = get_post_type_object( $post->post_type );
		if ( in_array( $previous, array( 'publish', 'private', 'future' ), true ) && ! current_user_can( $type->cap->publish_posts ) ) {
			// Restore it as a draft rather than publish on behalf of a user who cannot.
			$previous = 'draft';
		}
		$warnings = array();
		if ( 'future' === $previous && is_wp_error( AI_Site_Connector_Content_Update::check_schedule( $previous, $post->post_date_gmt, true, MINUTE_IN_SECONDS ) ) ) {
			// The schedule has passed: core would publish it at once. Restore it as a
			// draft (with its date kept) so wp_update_content can reschedule or publish it.
			$previous   = 'draft';
			$warnings[] = sprintf( 'The post was scheduled for %s UTC, which has passed: it is restored as a draft instead. Use wp_update_content with status future and a new date_gmt to schedule it again, or status publish to publish it.', $post->post_date_gmt );
		}
		$result             = self::result( $post, 'restore', $dry_run, $dry_run ? 'dry_run' : '', $previous );
		$result['warnings'] = $warnings;
		if ( $dry_run ) {
			return $result;
		}
		$gate = self::gate( $post->ID, false );
		if ( is_wp_error( $gate ) ) {
			return $gate;
		}
		// Since WordPress 5.6 untrashed posts become drafts; keep the old status.
		$keep = static function () use ( $previous ) {
			return $previous;
		};
		$recovery = array();
		foreach ( array( '_wp_trash_meta_status', '_wp_trash_meta_time' ) as $key ) {
			$recovery[ $key ] = get_post_meta( $post->ID, $key, true );
		}
		try {
			add_filter( 'wp_untrash_post_status', $keep, PHP_INT_MAX );
			$done = wp_untrash_post( $post->ID );
		} finally {
			remove_filter( 'wp_untrash_post_status', $keep, PHP_INT_MAX );
			clean_post_cache( $post->ID );
			// Core deletes these before attempting the update. Repair only missing
			// keys while still trashed; unique inserts preserve newer recovery data.
			if ( 'trash' === get_post_status( $post->ID ) ) {
				foreach ( $recovery as $key => $value ) {
					if ( '' !== $value ) {
						add_post_meta( $post->ID, $key, $value, true );
					}
				}
			}
		}
		clean_post_cache( $post->ID );
		$now = get_post_status( $post->ID );
		if ( ! $done || 'trash' === $now ) {
			$result['reason'] = 'write_failed';
			return $result;
		}
		$result['applied'] = true;
		$result['reason']  = 'ok';
		$result['status']  = (string) $now;
		self::audit( 'content_restored', $post->ID, sprintf( 'Restored from trash as %s.', $now ) );
		return $result;
	}

	private static function result( WP_Post $post, $action, $dry_run, $reason, $status_after ) {
		return array(
			'applied'      => false,
			'dry_run'      => (bool) $dry_run,
			'action'       => $action,
			'post_id'      => (int) $post->ID,
			'post_type'    => $post->post_type,
			'title'        => get_the_title( $post ),
			'status'       => (string) $post->post_status,
			'status_after' => 'trash' === $action ? 'trash' : (string) $status_after,
			'reason'       => $reason,
			'warnings'     => array(),
			'undo'         => 'trash' === $action ? 'Call again with action=restore to bring it back with its previous status.' : '',
		);
	}

	/** Which special page this post is ('' when none). */
	private static function special_page( $post_id ) {
		$map = array(
			'page_on_front'              => 'front page',
			'page_for_posts'             => 'posts page',
			'wp_page_for_privacy_policy' => 'privacy policy page',
		);
		foreach ( $map as $option => $label ) {
			if ( (int) get_option( $option ) === (int) $post_id ) {
				return $label;
			}
		}
		return '';
	}

	private static function gate( $post_id, $destructive ) {
		$gate = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_WRITE_CONTENT, array( 'post_id' => $post_id ) );
		if ( is_wp_error( $gate ) || ! $destructive ) {
			return $gate;
		}
		return AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_DESTRUCTIVE_OPERATION, array( 'post_id' => $post_id ) );
	}

	private static function audit( $action, $post_id, $message ) {
		if ( class_exists( 'AI_Site_Connector_Audit_Log' ) ) {
			AI_Site_Connector_Audit_Log::record(
				$action,
				array(
					'tool'        => AI_Site_Connector_Permissions::TOOL_DESTRUCTIVE_OPERATION,
					'target_type' => 'post',
					'target_id'   => (int) $post_id,
					'message'     => sprintf( 'Post %d: %s', (int) $post_id, $message ),
				)
			);
		}
	}

	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
