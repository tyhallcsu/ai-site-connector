<?php
/**
 * Batch content updates (FEAT-25): review N update_content dry runs in one
 * call, then apply all of them with one plan_token, or none.
 *
 * Safety model ("all or report"):
 *  - Dry-run by default. The dry run validates every item through
 *    AI_Site_Connector_Content_Update and returns each diff. A plan_token
 *    is returned only when every item is valid.
 *  - A real run (dry_run=false) needs that plan_token; it binds the run to
 *    the same user, Application Password, site (blog id), items and post
 *    versions, so anything edited since the review is refused (409
 *    asc_plan_changed). A plan expires an hour after the dry run (filter
 *    ai_site_connector_batch_plan_ttl); an expired one is refused with 410
 *    asc_plan_expired.
 *  - Every item is validated again before the first write; if any fails,
 *    nothing is written and each item's reason is reported.
 *  - Items are applied in order, each with its own snapshot. If one fails,
 *    the items already applied in this call are rolled back (newest first)
 *    and the response says which were restored.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Content_Batch {

	const MAX_ITEMS = 50;

	/** Version prefix of the plan_token format (issued_at + HMAC). */
	const TOKEN_VERSION = 'v2';

	/** Domain tag mixed into the HMAC so no other plugin token can collide. */
	const TOKEN_DOMAIN = 'asc-batch|';

	/** Default plan lifetime in seconds (filter: ai_site_connector_batch_plan_ttl). */
	const TOKEN_TTL = 3600;

	/** Clock skew tolerated for an issued_at in the future, in seconds. */
	const TOKEN_SKEW = 60;

	/**
	 * Validate and (optionally) apply a batch of content updates.
	 *
	 * @param array $args {
	 *     @type array  $items      List of { post_id, changes, expected_modified_gmt? }.
	 *     @type bool   $dry_run    Default true.
	 *     @type string $plan_token From the dry run; required to apply.
	 *     @type bool   $text_diff  Dry runs: add a unified diff of each content change.
	 * }
	 * @return array|WP_Error
	 */
	public static function run( array $args ) {
		$dry_run = rest_sanitize_boolean( isset( $args['dry_run'] ) ? $args['dry_run'] : true );
		$items   = self::normalise( isset( $args['items'] ) ? $args['items'] : null );
		if ( is_wp_error( $items ) ) {
			return $items;
		}

		// Validate every item (a dry run of each) before anything is written.
		$rows     = array();
		$versions = array();
		$reviewed = array();
		$valid    = 0;
		$no_op    = 0;
		foreach ( $items as $item ) {
			$res = AI_Site_Connector_Content_Update::update(
				$item['post_id'],
				$item['changes'],
				array(
					'dry_run'               => true,
					'expected_modified_gmt' => $item['expected_modified_gmt'],
					'text_diff'             => $dry_run && ! empty( $args['text_diff'] ),
				)
			);
			$ok         = ! is_wp_error( $res );
			$versions[] = $ok ? (string) get_post_field( 'post_modified_gmt', $item['post_id'], 'raw' ) : '';
			// The before/after values reviewed (modified_gmt alone has one-second resolution).
			// The optional text_diff is presentation only (dry runs add it, the
			// re-validation does not), so leave it out of the hash.
			$hashed = $ok ? $res['diff'] : array();
			if ( isset( $hashed['content'] ) && is_array( $hashed['content'] ) ) {
				unset( $hashed['content']['text_diff'] );
			}
			// Publishing a scheduled post without date_gmt publishes "now":
			// the planned date is the clock at plan time, so it differs on the
			// real run. Bind the reviewed intent (publish now), not the second.
			if ( isset( $hashed['date_gmt'] ) && is_array( $hashed['date_gmt'] ) && ! array_key_exists( 'date_gmt', $item['changes'] ) ) {
				$hashed['date_gmt']['after'] = 'now';
			}
			$reviewed[] = $ok ? hash( 'sha256', (string) wp_json_encode( $hashed ) ) : '';
			$rows[]     = self::row( $item, $res );
			$valid     += $ok ? 1 : 0;
			$no_op     += $ok && 'no_op' === $res['reason'] ? 1 : 0;
		}

		$result = array(
			'dry_run'    => $dry_run,
			'applied'    => false,
			'count'      => count( $items ),
			'valid'      => $valid,
			'items'      => $rows,
			'plan_token' => '',
			'reason'     => '',
		);
		if ( $valid < count( $items ) ) {
			// All or report: one invalid item blocks the whole batch.
			$result['reason'] = 'invalid_items';
			return $result;
		}
		if ( count( $items ) === $no_op ) {
			$result['reason'] = 'no_op';
			return $result;
		}
		if ( $dry_run ) {
			$result['plan_token'] = self::token( $items, $versions, $reviewed );
			$result['reason']     = 'dry_run';
			return $result;
		}

		$given = isset( $args['plan_token'] ) ? (string) $args['plan_token'] : '';
		if ( '' === $given ) {
			return self::error( 'asc_plan_token_required', 'Run a dry run first and pass its plan_token with dry_run=false.', 400 );
		}
		$check = self::verify( $given, $items, $versions, $reviewed );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$gate = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_WRITE_CONTENT );
		if ( is_wp_error( $gate ) ) {
			return $gate;
		}
		foreach ( $items as $item ) {
			if ( isset( $item['changes']['seo'] ) ) {
				$gate = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_UPDATE_SEO );
				if ( is_wp_error( $gate ) ) {
					return $gate;
				}
				break;
			}
		}

		$applied = array(); // Index => snapshot_id, in apply order.
		$failed  = null;
		foreach ( $items as $i => $item ) {
			$res        = AI_Site_Connector_Content_Update::update(
				$item['post_id'],
				$item['changes'],
				array(
					'dry_run'               => false,
					'expected_modified_gmt' => $versions[ $i ],
				)
			);
			$rows[ $i ] = self::row( $item, $res );
			if ( ! is_wp_error( $res ) && ( ! empty( $res['applied'] ) || 'no_op' === $res['reason'] ) ) {
				if ( ! empty( $res['applied'] ) ) {
					$applied[ $i ] = (string) $res['snapshot_id'];
				}
				continue;
			}
			$failed = $i;
			break;
		}

		$result['items'] = $rows;
		if ( null === $failed ) {
			$result['applied'] = true;
			$result['changed'] = count( $applied );
			$result['reason']  = 'ok';
			self::audit( sprintf( 'Batch update applied to %d post(s); each has its own snapshot.', count( $applied ) ) );
			return $result;
		}

		// Undo this call's earlier writes, newest first.
		$incomplete = array();
		foreach ( array_reverse( $applied, true ) as $i => $snapshot_id ) {
			$undo = AI_Site_Connector_Content_Update::rollback( $items[ $i ]['post_id'], $snapshot_id, false );
			$done = ! is_wp_error( $undo ) && ! empty( $undo['applied'] );
			$result['items'][ $i ]['rolled_back'] = $done;
			if ( ! $done ) {
				$result['items'][ $i ]['rollback_error'] = is_wp_error( $undo ) ? $undo->get_error_code() : (string) $undo['reason'];
				$incomplete[]                            = $items[ $i ]['post_id'];
			}
		}
		$count = count( $items );
		for ( $i = $failed + 1; $i < $count; $i++ ) {
			$result['items'][ $i ]['status'] = 'not_attempted';
		}
		$result['failed_index'] = $failed;
		$result['reason']       = $incomplete ? 'failed_rollback_incomplete' : 'failed_rolled_back';
		$result['changed']      = count( $incomplete );
		self::audit(
			$incomplete
				? sprintf( 'Batch update failed at item %1$d; rollback incomplete for post(s) %2$s.', $failed, implode( ',', $incomplete ) )
				: sprintf( 'Batch update failed at item %d; %d earlier item(s) rolled back.', $failed, count( $applied ) )
		);
		return $result;
	}

	/**
	 * Validate the items list shape.
	 *
	 * @param mixed $items Raw items.
	 * @return array|WP_Error List of { post_id, changes, expected_modified_gmt }.
	 */
	public static function normalise( $items ) {
		if ( ! is_array( $items ) || ! $items || array_keys( $items ) !== range( 0, count( $items ) - 1 ) ) {
			return self::error( 'asc_batch_items', 'items must be a non-empty list of { post_id, changes } objects.', 400 );
		}
		if ( count( $items ) > self::MAX_ITEMS ) {
			return self::error( 'asc_batch_items', sprintf( 'At most %d items per batch.', self::MAX_ITEMS ), 400 );
		}
		$out  = array();
		$seen = array();
		foreach ( $items as $i => $item ) {
			$post_id = is_array( $item ) && isset( $item['post_id'] ) ? self::post_id( $item['post_id'] ) : 0;
			if ( $post_id <= 0 ) {
				return self::error( 'asc_batch_items', sprintf( 'items[%d].post_id must be a positive integer.', $i ), 400 );
			}
			// Only these keys are read: anything else (a mistyped
			// expected_modified_gmt guard, say) is refused rather than
			// silently dropped (R41API-01). As in MCP, null means not given.
			$unknown = array();
			foreach ( $item as $key => $value ) {
				if ( null !== $value && ! in_array( $key, array( 'post_id', 'changes', 'expected_modified_gmt' ), true ) ) {
					$unknown[] = sanitize_key( (string) $key );
				}
			}
			if ( $unknown ) {
				return self::error( 'asc_batch_items', sprintf( 'items[%1$d]: unknown field(s) %2$s; allowed: post_id, changes, expected_modified_gmt.', $i, implode( ',', $unknown ) ), 400 );
			}
			if ( ! isset( $item['changes'] ) || ! is_array( $item['changes'] ) || ! $item['changes'] ) {
				return self::error( 'asc_batch_items', sprintf( 'items[%d].changes must be a non-empty object.', $i ), 400 );
			}
			// A guard of the wrong type (false, a list, an object) used to
			// become '' and so no guard at all; refuse it as the single
			// update and MCP do (R43QA-01).
			if ( isset( $item['expected_modified_gmt'] ) && ! is_string( $item['expected_modified_gmt'] ) ) {
				return self::error( 'asc_batch_items', sprintf( 'items[%d].expected_modified_gmt must be a string.', $i ), 400 );
			}
			if ( isset( $seen[ $post_id ] ) ) {
				return self::error( 'asc_batch_items', sprintf( 'items[%1$d]: post %2$d appears more than once; merge its changes into one item.', $i, $post_id ), 400 );
			}
			$seen[ $post_id ] = true;
			$out[]            = array(
				'post_id'               => $post_id,
				'changes'               => $item['changes'],
				'expected_modified_gmt' => isset( $item['expected_modified_gmt'] ) ? $item['expected_modified_gmt'] : '',
			);
		}
		return $out;
	}

	/**
	 * A batch item's post_id as an int, or 0 when it is not a whole number
	 * (R43QA-01): is_numeric() let '12.9' target post 12 and '1e3' post
	 * 1000. Accepts an int, a digit-only string, or a whole float (JSON
	 * 12.0), as MCP's integer check does. Media metadata items parse
	 * attachment_id with it too (R44API-01).
	 *
	 * @param mixed $value Raw post_id.
	 * @return int
	 */
	public static function post_id( $value ) {
		if ( is_int( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) && 1 === preg_match( '/^[0-9]{1,18}$/', $value ) ) {
			return (int) $value;
		}
		if ( is_float( $value ) && floor( $value ) === $value && $value < PHP_INT_MAX ) {
			return (int) $value;
		}
		return 0;
	}

	/**
	 * Binds a real run to the dry run: same user, Application Password,
	 * blog, items, post versions and reviewed diffs, issued at a known time.
	 *
	 * Format: "v2.<issued_at>.<hmac>". The HMAC (wp_salt auth) covers the
	 * 'asc-batch|' domain tag and issued_at, so neither can be altered.
	 *
	 * @param array    $items     Normalised items.
	 * @param string[] $versions  post_modified_gmt per item.
	 * @param string[] $reviewed  Hash of each item's dry-run diff.
	 * @param int|null $issued_at Unix time the plan was issued; default now.
	 * @return string
	 */
	public static function token( array $items, array $versions, array $reviewed, $issued_at = null ) {
		$issued_at = null === $issued_at ? time() : (int) $issued_at;
		return self::TOKEN_VERSION . '.' . $issued_at . '.' . self::mac( $issued_at, $items, $versions, $reviewed );
	}

	/**
	 * Check a plan_token against the current request and plan.
	 *
	 * @param string   $given    Token from the caller.
	 * @param array    $items    Normalised items.
	 * @param string[] $versions post_modified_gmt per item.
	 * @param string[] $reviewed Hash of each item's dry-run diff.
	 * @return true|WP_Error
	 */
	private static function verify( $given, array $items, array $versions, array $reviewed ) {
		$changed = self::error( 'asc_plan_changed', 'The items, the posts or the credential changed since the dry run. Run the dry run again and review it.', 409 );
		// Pre-v2 tokens (a bare HMAC) carry no issue time: refuse them like a changed plan.
		if ( ! preg_match( '/^' . self::TOKEN_VERSION . '\.([0-9]{1,12})\.([0-9a-f]{64})$/D', $given, $m ) ) {
			return $changed;
		}
		$issued_at = (int) $m[1];
		if ( ! hash_equals( self::mac( $issued_at, $items, $versions, $reviewed ), $m[2] ) ) {
			return $changed;
		}
		/**
		 * Filters how long a batch plan_token stays valid, in seconds.
		 *
		 * @param int $ttl Default 3600 (one hour). Values below 1 use the default.
		 */
		$ttl = (int) apply_filters( 'ai_site_connector_batch_plan_ttl', self::TOKEN_TTL );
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
	 * @param int      $issued_at Unix time the plan was issued.
	 * @param array    $items     Normalised items.
	 * @param string[] $versions  post_modified_gmt per item.
	 * @param string[] $reviewed  Hash of each item's dry-run diff.
	 * @return string
	 */
	private static function mac( $issued_at, array $items, array $versions, array $reviewed ) {
		$uuid = class_exists( 'AI_Site_Connector_App_Password_Resolver' ) ? AI_Site_Connector_App_Password_Resolver::current_uuid() : null;
		$data = wp_json_encode(
			array(
				(int) $issued_at,
				get_current_user_id(),
				null === $uuid ? '' : (string) $uuid,
				(int) get_current_blog_id(),
				$items,
				$versions,
				$reviewed,
			)
		);
		return hash_hmac( 'sha256', self::TOKEN_DOMAIN . (string) $data, wp_salt( 'auth' ) );
	}

	/**
	 * Response row for one item: the update result, or its error.
	 *
	 * @param array          $item Normalised item.
	 * @param array|WP_Error $res  Content update result.
	 * @return array
	 */
	private static function row( array $item, $res ) {
		if ( is_wp_error( $res ) ) {
			$data = $res->get_error_data();
			return array(
				'post_id' => $item['post_id'],
				'status'  => 'error',
				'error'   => array(
					'code'    => $res->get_error_code(),
					'message' => $res->get_error_message(),
					'status'  => is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 400,
				),
			);
		}
		$row = $res;
		if ( ! empty( $res['applied'] ) ) {
			$row['status'] = 'applied';
		} elseif ( 'no_op' === $res['reason'] || 'dry_run' === $res['reason'] ) {
			$row['status'] = 'ok';
		} else {
			$row['status'] = 'error';
		}
		return $row;
	}

	private static function audit( $message ) {
		if ( class_exists( 'AI_Site_Connector_Audit_Log' ) ) {
			AI_Site_Connector_Audit_Log::record(
				'content_batch_update',
				array(
					'tool'    => AI_Site_Connector_Permissions::TOOL_WRITE_CONTENT,
					'message' => $message,
				)
			);
		}
	}

	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
