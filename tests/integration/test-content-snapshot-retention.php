<?php
/**
 * Site-wide snapshot storage limits and recovery safety (PERF-06).
 *
 * @package AI_Site_Connector_Tests
 */

/** Seed an existing option-format snapshot without making content writes. */
function asc_it_cu_retention_fixture( $post, $number, $state, $created ) {
	$id = gmdate( 'YmdHis', $created ) . '-' . sprintf( '%06d', $number );
	add_option(
		AI_Site_Connector_Content_Update::OPTION_PREFIX . $id,
		array(
			'post_id'     => $post,
			'created_gmt' => gmdate( 'Y-m-d H:i:s', $created ),
			'user_id'     => get_current_user_id(),
			'state'       => $state,
			'fields'      => array( 'title' => array( 'before_raw' => 'Before', 'after_raw' => 'After', 'planned_raw' => 'After' ) ),
		),
		'',
		'no'
	);
	add_post_meta( $post, AI_Site_Connector_Content_Update::INDEX_META, $id );
	return $id;
}

asc_it(
	'content-update: global quota evicts oldest completed snapshots across posts',
	function () {
		$old = asc_it_post();
		$post = asc_it_post( array( 'post_title' => 'Before' ) );
		$created = time() - DAY_IN_SECONDS;
		$ids = array();
		try {
			for ( $i = 1; $i <= AI_Site_Connector_Content_Update::MAX_SITE_SNAPSHOTS; ++$i ) {
				$ids[] = asc_it_cu_retention_fixture( $old, $i, 'applied', $created );
			}
			$result = asc_it_with_write( function () use ( $post ) {
				return asc_it_cu( $post, array( 'title' => 'After' ), array( 'dry_run' => false ) );
			} );
			asc_assert( ! is_wp_error( $result ) && $result['applied'], 'quota admission failed' );
			asc_assert_same( false, get_option( AI_Site_Connector_Content_Update::OPTION_PREFIX . $ids[0] ), 'oldest completed snapshot retained above the global quota' );
			asc_assert_same( 99, count( get_post_meta( $old, AI_Site_Connector_Content_Update::INDEX_META ) ), 'evicted index retained' );
			asc_assert( false !== get_option( AI_Site_Connector_Content_Update::OPTION_PREFIX . $result['snapshot_id'] ), 'new rollback snapshot missing' );
		} finally {
			wp_delete_post( $old, true );
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'content-update: daily TTL removes completed snapshots but preserves interrupted recovery',
	function () {
		global $wpdb;
		$post = asc_it_post();
		$created = time() - 31 * DAY_IN_SECONDS;
		try {
			$expired = asc_it_cu_retention_fixture( $post, 1, 'applied', $created );
			$pending = asc_it_cu_retention_fixture( $post, 2, 'pending', $created );
			$failed = asc_it_cu_retention_fixture( $post, 3, 'revert_incomplete', $created );
			$recent = asc_it_cu_retention_fixture( $post, 4, 'applied', time() );
			$stale = asc_it_cu_retention_fixture( $post, 5, 'applied', $created );
			$stale_key = AI_Site_Connector_Content_Update::OPTION_PREFIX . $stale;
			$pinned = get_option( $stale_key );
			$pinned['state'] = 'revert_incomplete';
			// Simulate a concurrent request pinning after our option cache was read.
			$wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( $pinned ) ), array( 'option_name' => $stale_key ) );
			asc_assert( false !== has_action( 'ai_site_connector_audit_log_prune', array( 'AI_Site_Connector_Content_Update', 'prune_snapshots' ) ), 'TTL cleanup is not scheduled with daily retention' );
			asc_assert_same( true, AI_Site_Connector_Content_Update::prune_snapshots(), 'TTL cleanup failed' );
			asc_assert_same( false, get_option( AI_Site_Connector_Content_Update::OPTION_PREFIX . $expired ), 'expired snapshot remains' );
			foreach ( array( $pending, $failed, $recent, $stale ) as $id ) {
				asc_assert( false !== get_option( AI_Site_Connector_Content_Update::OPTION_PREFIX . $id ), 'retained snapshot was removed' );
			}
			asc_assert_same( 4, count( get_post_meta( $post, AI_Site_Connector_Content_Update::INDEX_META ) ), 'expired index remains' );
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'content-update: recovery-only quota refuses writes until capacity can be freed',
	function () {
		$old = asc_it_post();
		$post = asc_it_post( array( 'post_title' => 'Before' ) );
		$created = time() - 31 * DAY_IN_SECONDS;
		$ids = array();
		try {
			for ( $i = 1; $i <= AI_Site_Connector_Content_Update::MAX_SITE_SNAPSHOTS; ++$i ) {
				$ids[] = asc_it_cu_retention_fixture( $old, $i, $i % 2 ? 'pending' : 'revert_incomplete', $created );
			}
			$result = asc_it_with_write( function () use ( $post ) {
				return asc_it_cu( $post, array( 'title' => 'After' ), array( 'dry_run' => false ) );
			} );
			asc_assert( is_wp_error( $result ) && 'asc_snapshot_quota' === $result->get_error_code(), 'protected quota did not refuse write' );
			asc_assert_same( 'Before', get_post_field( 'post_title', $post ), 'quota refusal mutated content' );
			foreach ( $ids as $id ) {
				asc_assert( false !== get_option( AI_Site_Connector_Content_Update::OPTION_PREFIX . $id ), 'quota deleted recovery data' );
			}
			$key = AI_Site_Connector_Content_Update::OPTION_PREFIX . $ids[0];
			$snapshot = get_option( $key );
			$snapshot['state'] = 'rolled_back';
			update_option( $key, $snapshot, false );
			$retry = asc_it_with_write( function () use ( $post ) {
				return asc_it_cu( $post, array( 'title' => 'After' ), array( 'dry_run' => false ) );
			} );
			asc_assert( ! is_wp_error( $retry ) && $retry['applied'], 'freed quota did not allow retry' );
		} finally {
			wp_delete_post( $old, true );
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'content-update: snapshot lock contention aborts before any content write',
	function () {
		$post = asc_it_post( array( 'post_title' => 'Before' ) );
		try {
			$result = asc_it_with_filter( 'query', static function ( $sql ) {
				return 0 === strpos( $sql, 'SELECT GET_LOCK(' ) ? 'SELECT 0' : $sql;
			}, function () use ( $post ) {
				return asc_it_with_write( function () use ( $post ) {
					return asc_it_cu( $post, array( 'title' => 'After' ), array( 'dry_run' => false ) );
				} );
			} );
			asc_assert( is_wp_error( $result ) && 'asc_snapshot_busy' === $result->get_error_code(), 'busy lock did not refuse update' );
			asc_assert_same( 'Before', get_post_field( 'post_title', $post ), 'busy lock mutated content' );
			asc_assert_same( array(), get_post_meta( $post, AI_Site_Connector_Content_Update::INDEX_META ), 'busy lock created a snapshot' );
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'content-update: snapshot is pinned against cleanup while rollback writes run',
	function () {
		$post = asc_it_post( array( 'post_title' => 'Before' ) );
		try {
			$update = asc_it_with_write( function () use ( $post ) {
				return asc_it_cu( $post, array( 'title' => 'After' ), array( 'dry_run' => false ) );
			} );
			$key = AI_Site_Connector_Content_Update::OPTION_PREFIX . $update['snapshot_id'];
			$observed = null;
			$inspect = function ( $post_id ) use ( $post, $key, &$observed ) {
				if ( $post_id === $post ) {
					$observed = get_option( $key )['state'];
				}
			};
			add_action( 'pre_post_update', $inspect );
			try {
				$rollback = asc_it_with_write( function () use ( $post, $update ) {
					return AI_Site_Connector_Content_Update::rollback( $post, $update['snapshot_id'], false );
				} );
			} finally {
				remove_action( 'pre_post_update', $inspect );
			}
			asc_assert( ! is_wp_error( $rollback ) && $rollback['applied'], 'rollback failed' );
			asc_assert_same( 'revert_incomplete', $observed, 'active rollback snapshot was eligible for quota pruning' );
			asc_assert_same( 'rolled_back', get_option( $key )['state'], 'rollback did not finalize state' );
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'content-update: per-post pruning respects a concurrent rollback pin despite stale cache',
	function () {
		global $wpdb;
		$post = asc_it_post( array( 'post_title' => 'Before' ) );
		try {
			$ids = array();
			for ( $i = 1; $i <= 10; ++$i ) {
				$ids[] = asc_it_cu_retention_fixture( $post, $i, 'applied', time() - DAY_IN_SECONDS );
			}
			$key = AI_Site_Connector_Content_Update::OPTION_PREFIX . $ids[0];
			$cached = get_option( $key );
			$pinned = $cached;
			$pinned['state'] = 'revert_incomplete';
			$wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( $pinned ) ), array( 'option_name' => $key ) );
			wp_cache_set( $key, $cached, 'options' );
			$result = asc_it_with_write( function () use ( $post ) {
				return asc_it_cu( $post, array( 'title' => 'After' ), array( 'dry_run' => false ) );
			} );
			asc_assert( ! is_wp_error( $result ) && $result['applied'], 'content update failed' );
			asc_assert( false !== get_option( $key ), 'per-post pruning deleted a pinned rollback' );
			asc_assert_same( 'revert_incomplete', get_option( $key )['state'], 'recovery state lost' );
			asc_assert_same( false, get_option( AI_Site_Connector_Content_Update::OPTION_PREFIX . $ids[1] ), 'next eligible snapshot was not evicted' );
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'content-update: snapshot lock falls back to an option row where GET_LOCK is unavailable (SEC2-11)',
	function () {
		$post = asc_it_post( array( 'post_title' => 'Lock fallback' ) );
		// Emulate the SQLite integration: GET_LOCK yields NULL.
		$no_get_lock = static function ( $query ) {
			return false !== strpos( $query, 'GET_LOCK(' ) ? 'SELECT NULL' : $query;
		};
		try {
			$res = asc_it_with_filter(
				'query',
				$no_get_lock,
				function () use ( $post ) {
					return asc_it_with_permissions(
						array( 'write_content' => true ),
						function () use ( $post ) {
							return AI_Site_Connector_Content_Update::update( $post, array( 'title' => 'Lock fallback 2' ), array( 'dry_run' => false ) );
						}
					);
				}
			);
			asc_assert( ! is_wp_error( $res ), 'update without GET_LOCK failed: ' . ( is_wp_error( $res ) ? $res->get_error_code() : '' ) );
			asc_assert_same( true, $res['applied'], 'applied without GET_LOCK' );
			asc_assert_same( 'Lock fallback 2', get_post_field( 'post_title', $post ), 'title written' );
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$held = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", AI_Site_Connector_Content_Update::LOCK_OPTION ) );
			asc_assert_same( '0', (string) $held, 'option lock released' );

			// A live lock held by another request is respected (no wait).
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->insert( $wpdb->options, array( 'option_name' => AI_Site_Connector_Content_Update::LOCK_OPTION, 'option_value' => ( time() + 60 ) . ':TESTFAKEOTHR', 'autoload' => 'no' ) );
			try {
				$busy = asc_it_with_filter(
					'ai_site_connector_snapshot_lock_wait',
					'__return_zero',
					function () use ( $no_get_lock ) {
						return asc_it_with_filter( 'query', $no_get_lock, array( 'AI_Site_Connector_Content_Update', 'prune_snapshots' ) );
					}
				);
				asc_assert_same( false, $busy, 'live option lock ignored' );
			} finally {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->delete( $wpdb->options, array( 'option_name' => AI_Site_Connector_Content_Update::LOCK_OPTION ) );
			}
		} finally {
			wp_delete_post( $post, true ); // Also deletes its snapshots.
		}
	}
);

asc_it(
	'content-update: a full quota of stuck recovery snapshots is reported and can be discarded (SEC2-19)',
	function () {
		$stuck_post = asc_it_post();
		$post       = asc_it_post( array( 'post_title' => 'Before' ) );
		$created    = time() - DAY_IN_SECONDS;
		$ids        = array();
		try {
			for ( $i = 1; $i <= AI_Site_Connector_Content_Update::MAX_SITE_SNAPSHOTS; ++$i ) {
				$ids[] = asc_it_cu_retention_fixture( $stuck_post, $i, 1 === $i % 2 ? 'pending' : 'revert_incomplete', $created );
			}
			$blocked = asc_it_with_write( function () use ( $post ) {
				return asc_it_cu( $post, array( 'title' => 'After' ), array( 'dry_run' => false ) );
			} );
			asc_assert( is_wp_error( $blocked ) && 'asc_snapshot_quota' === $blocked->get_error_code(), 'full stuck quota blocks the update' );
			asc_assert( false !== strpos( $blocked->get_error_message(), 'stuck-snapshots' ), 'quota error names the recovery command' );

			$usage = AI_Site_Connector_Content_Update::snapshot_usage();
			asc_assert_same( AI_Site_Connector_Content_Update::MAX_SITE_SNAPSHOTS, count( $usage['stuck'] ), 'every stuck record listed' );
			$health = AI_Site_Connector_Site_Health::snapshot_test();
			asc_assert_same( 'recommended', $health['status'], 'Site Health warns' );

			$applied = asc_it_cu_retention_fixture( $stuck_post, 999, 'applied', $created );
			$ids[]   = $applied;
			$refused = AI_Site_Connector_Content_Update::discard_stuck_snapshot( $applied );
			asc_assert( is_wp_error( $refused ) && 'asc_snapshot_not_stuck' === $refused->get_error_code(), 'applied snapshot is not discardable' );

			$discarded = AI_Site_Connector_Content_Update::discard_stuck_snapshot( $ids[0] );
			asc_assert( ! is_wp_error( $discarded ), 'stuck snapshot discarded' );
			asc_assert_same( false, get_option( AI_Site_Connector_Content_Update::OPTION_PREFIX . $ids[0] ), 'discarded option removed' );
			asc_assert( ! in_array( $ids[0], get_post_meta( $stuck_post, AI_Site_Connector_Content_Update::INDEX_META ), true ), 'discarded index removed' );
			AI_Site_Connector_Content_Update::discard_stuck_snapshot( $ids[1] );

			$result = asc_it_with_write( function () use ( $post ) {
				return asc_it_cu( $post, array( 'title' => 'After' ), array( 'dry_run' => false ) );
			} );
			asc_assert( ! is_wp_error( $result ) && $result['applied'], 'update succeeds once slots are free' );
			if ( ! is_wp_error( $result ) ) {
				$ids[] = $result['snapshot_id'];
			}
		} finally {
			foreach ( $ids as $id ) {
				delete_option( AI_Site_Connector_Content_Update::OPTION_PREFIX . $id );
			}
			wp_delete_post( $stuck_post, true );
			wp_delete_post( $post, true );
		}
	}
);
