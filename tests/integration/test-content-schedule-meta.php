<?php
/**
 * wp_update_content: scheduling (FEAT-02), registered post meta (FEAT-14)
 * and the redirect suggestion for published slug changes (FEAT-18).
 *
 * @package AI_Site_Connector_Tests
 */

function asc_it_cu_apply( $post_id, $changes ) {
	return asc_it_with_permissions(
		array( 'write_content' => true ),
		function () use ( $post_id, $changes ) {
			return AI_Site_Connector_Content_Update::update( $post_id, $changes, array( 'dry_run' => false ) );
		}
	);
}

function asc_it_cu_rollback( $post_id, $snapshot_id ) {
	return asc_it_with_permissions(
		array( 'write_content' => true ),
		function () use ( $post_id, $snapshot_id ) {
			return AI_Site_Connector_Content_Update::rollback( $post_id, $snapshot_id, false );
		}
	);
}

asc_it(
	'content-update: status future + date_gmt schedules a draft; rollback restores the draft; publishing a scheduled post publishes now (FEAT-02)',
	function () {
		$post = asc_it_post( array( 'post_status' => 'draft', 'post_title' => 'To schedule' ) );
		$when = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );
		try {
			$before = asc_it_db_fingerprint();
			$dry    = AI_Site_Connector_Content_Update::update( $post, array( 'status' => 'future', 'date_gmt' => $when ) );
			asc_assert( ! is_wp_error( $dry ), 'schedule dry run: ' . ( is_wp_error( $dry ) ? $dry->get_error_code() : '' ) );
			asc_assert_same( $when, $dry['diff']['date_gmt']['after'], 'date diff' );
			asc_assert_same( 'future', $dry['diff']['status']['after'], 'status diff' );
			asc_assert_same( $before, asc_it_db_fingerprint(), 'schedule dry run mutated the DB' );

			$res = asc_it_cu_apply( $post, array( 'status' => 'future', 'date_gmt' => $when ) );
			asc_assert( ! is_wp_error( $res ) && true === $res['applied'], 'schedule failed: ' . wp_json_encode( is_wp_error( $res ) ? $res->get_error_code() : $res ) );
			asc_assert_same( 'future', get_post_status( $post ), 'post is scheduled' );
			asc_assert_same( $when, get_post_field( 'post_date_gmt', $post ), 'scheduled time stored' );
			asc_assert_same( get_date_from_gmt( $when ), get_post_field( 'post_date', $post ), 'local date follows UTC date' );
			asc_assert( false !== wp_next_scheduled( 'publish_future_post', array( $post ) ), 'publish cron event scheduled' );

			$rb = asc_it_cu_rollback( $post, $res['snapshot_id'] );
			asc_assert( ! is_wp_error( $rb ) && 'ok' === $rb['reason'], 'rollback of schedule: ' . wp_json_encode( is_wp_error( $rb ) ? $rb->get_error_code() : $rb ) );
			asc_assert_same( 'draft', get_post_status( $post ), 'back to draft' );
			asc_assert_same( '0000-00-00 00:00:00', get_post_field( 'post_date_gmt', $post ), 'floating draft date restored' );

			// Schedule again, then publish now without a date.
			$again = asc_it_cu_apply( $post, array( 'status' => 'future', 'date_gmt' => $when ) );
			asc_assert( ! is_wp_error( $again ) && true === $again['applied'], 'second schedule' );
			$now_dry = AI_Site_Connector_Content_Update::update( $post, array( 'status' => 'publish' ) );
			asc_assert( ! is_wp_error( $now_dry ) && isset( $now_dry['diff']['date_gmt'] ), 'publishing a scheduled post shows the new date' );
			$pub = asc_it_cu_apply( $post, array( 'status' => 'publish' ) );
			asc_assert( ! is_wp_error( $pub ) && true === $pub['applied'], 'publish now: ' . wp_json_encode( is_wp_error( $pub ) ? $pub->get_error_code() : $pub ) );
			asc_assert_same( 'publish', get_post_status( $post ), 'published' );
			asc_assert( strtotime( get_post_field( 'post_date_gmt', $post ) . ' UTC' ) <= time(), 'published with the current date' );

			$back = asc_it_cu_rollback( $post, $pub['snapshot_id'] );
			asc_assert( ! is_wp_error( $back ) && 'ok' === $back['reason'], 'rollback to scheduled: ' . wp_json_encode( is_wp_error( $back ) ? $back->get_error_code() : $back ) );
			asc_assert_same( 'future', get_post_status( $post ), 'schedule restored' );
			asc_assert_same( $when, get_post_field( 'post_date_gmt', $post ), 'scheduled time restored' );

			// Reschedule only the date of a scheduled post.
			$later = gmdate( 'Y-m-d H:i:s', time() + 2 * DAY_IN_SECONDS );
			$move  = asc_it_cu_apply( $post, array( 'date_gmt' => $later ) );
			asc_assert( ! is_wp_error( $move ) && true === $move['applied'], 'reschedule' );
			asc_assert_same( $later, get_post_field( 'post_date_gmt', $post ), 'rescheduled' );
			asc_assert_same( 'future', get_post_status( $post ), 'still scheduled' );
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'content-update: schedule validation — past dates, future date on publish, RFC 3339 offsets, contributors (FEAT-02)',
	function () {
		$draft = asc_it_post( array( 'post_status' => 'draft' ) );
		$pub   = asc_it_post();
		try {
			$past = AI_Site_Connector_Content_Update::update( $draft, array( 'status' => 'future', 'date_gmt' => '2001-01-01 00:00:00' ) );
			asc_assert( is_wp_error( $past ) && 'asc_schedule_date' === $past->get_error_code(), 'past schedule accepted' );
			$soon = AI_Site_Connector_Content_Update::update( $draft, array( 'status' => 'future', 'date_gmt' => gmdate( 'Y-m-d H:i:s', time() + 30 ) ) );
			asc_assert( is_wp_error( $soon ) && 'asc_schedule_date' === $soon->get_error_code(), 'schedule under the minimum lead time accepted' );
			$nodate = AI_Site_Connector_Content_Update::update( $draft, array( 'status' => 'future' ) );
			asc_assert( is_wp_error( $nodate ) && 'asc_schedule_date' === $nodate->get_error_code(), 'future without a date accepted' );
			$ahead = AI_Site_Connector_Content_Update::update( $pub, array( 'date_gmt' => gmdate( 'Y-m-d H:i:s', time() + WEEK_IN_SECONDS ) ) );
			asc_assert( is_wp_error( $ahead ) && 'asc_schedule_date' === $ahead->get_error_code(), 'future date on a published post accepted (WordPress would silently unpublish it)' );

			$rfc = AI_Site_Connector_Content_Update::update( $draft, array( 'status' => 'future', 'date_gmt' => '2031-01-01T10:00:00+02:00' ) );
			asc_assert( ! is_wp_error( $rfc ), 'RFC 3339 date rejected' );
			asc_assert_same( '2031-01-01 08:00:00', $rfc['diff']['date_gmt']['after'], 'offset converted to UTC' );
			$short = AI_Site_Connector_Content_Update::update( $draft, array( 'status' => 'future', 'date_gmt' => '2031-01-01 10:00' ) );
			asc_assert( ! is_wp_error( $short ) && '2031-01-01 10:00:00' === $short['diff']['date_gmt']['after'], 'date without seconds' );

			$contrib = asc_it_user( 'contributor' );
			$own     = asc_it_post( array( 'post_author' => $contrib, 'post_status' => 'draft' ) );
			try {
				$res = asc_it_as_user(
					$contrib,
					function () use ( $own ) {
						return AI_Site_Connector_Content_Update::update( $own, array( 'status' => 'future', 'date_gmt' => '2031-01-01 10:00:00' ) );
					}
				);
				asc_assert( is_wp_error( $res ) && 'asc_forbidden_transition' === $res->get_error_code(), 'contributor may schedule' );
			} finally {
				wp_delete_post( $own, true );
				asc_it_delete_user( $contrib );
			}
		} finally {
			wp_delete_post( $draft, true );
			wp_delete_post( $pub, true );
		}
	}
);

asc_it(
	'content-update: registered show_in_rest meta is writable, snapshotted and rolled back; others are refused (FEAT-14)',
	function () {
		register_post_meta( 'post', 'asc_it_meta_str', array( 'type' => 'string', 'single' => true, 'show_in_rest' => true ) );
		register_post_meta( 'post', 'asc_it_meta_int', array( 'type' => 'integer', 'single' => true, 'show_in_rest' => true ) );
		register_post_meta( 'post', 'asc_it_meta_hidden', array( 'type' => 'string', 'single' => true, 'show_in_rest' => false ) );
		register_post_meta(
			'post',
			'_asc_it_meta_locked',
			array(
				'type'          => 'string',
				'single'        => true,
				'show_in_rest'  => true,
				'auth_callback' => '__return_false',
			)
		);
		$post = asc_it_post();
		update_post_meta( $post, 'asc_it_meta_int', 3 );
		try {
			$before = asc_it_db_fingerprint();
			$dry    = AI_Site_Connector_Content_Update::update( $post, array( 'meta' => array( 'asc_it_meta_str' => 'hello', 'asc_it_meta_int' => 5 ) ) );
			asc_assert( ! is_wp_error( $dry ), 'meta dry run: ' . ( is_wp_error( $dry ) ? $dry->get_error_message() : '' ) );
			asc_assert_same(
				array(
					'before' => array( 'asc_it_meta_int' => '3', 'asc_it_meta_str' => null ),
					'after'  => array( 'asc_it_meta_int' => '5', 'asc_it_meta_str' => 'hello' ),
				),
				$dry['diff']['meta'],
				'meta diff'
			);
			asc_assert_same( $before, asc_it_db_fingerprint(), 'meta dry run mutated the DB' );

			$res = asc_it_cu_apply( $post, array( 'meta' => array( 'asc_it_meta_str' => 'hello', 'asc_it_meta_int' => 5 ) ) );
			asc_assert( ! is_wp_error( $res ) && true === $res['applied'], 'meta write: ' . wp_json_encode( is_wp_error( $res ) ? $res->get_error_code() : $res ) );
			asc_assert_same( 'hello', get_post_meta( $post, 'asc_it_meta_str', true ), 'string stored' );
			asc_assert_same( '5', (string) get_post_meta( $post, 'asc_it_meta_int', true ), 'integer stored' );

			$rb = asc_it_cu_rollback( $post, $res['snapshot_id'] );
			asc_assert( ! is_wp_error( $rb ) && 'ok' === $rb['reason'], 'meta rollback: ' . wp_json_encode( is_wp_error( $rb ) ? $rb->get_error_code() : $rb ) );
			asc_assert_same( false, metadata_exists( 'post', $post, 'asc_it_meta_str' ), 'added key removed on rollback' );
			asc_assert_same( '3', (string) get_post_meta( $post, 'asc_it_meta_int', true ), 'old value restored' );

			$del = asc_it_cu_apply( $post, array( 'meta' => array( 'asc_it_meta_int' => null ) ) );
			asc_assert( ! is_wp_error( $del ) && true === $del['applied'] && ! metadata_exists( 'post', $post, 'asc_it_meta_int' ), 'null deletes' );

			$cases = array(
				array( array( 'asc_it_meta_hidden' => 'x' ), 'asc_meta_not_allowed' ),
				array( array( '_ai_site_connector_snapshot' => 'x' ), 'asc_meta_not_allowed' ),
				array( array( '_edit_lock' => 'x' ), 'asc_meta_not_allowed' ),
				array( array( '_asc_it_meta_locked' => 'x' ), 'asc_forbidden_meta' ),
				array( array( 'asc_it_meta_int' => 'five' ), 'asc_invalid_meta' ),
				array( array( 'asc_it_meta_str' => array( 'nested' ) ), 'asc_invalid_meta' ),
				array( array( 'x', 'y' ), 'asc_invalid_meta' ),
			);
			foreach ( $cases as $case ) {
				$err = AI_Site_Connector_Content_Update::update( $post, array( 'meta' => $case[0] ) );
				asc_assert( is_wp_error( $err ) && $case[1] === $err->get_error_code(), 'expected ' . $case[1] . ' for ' . wp_json_encode( $case[0] ) . ', got ' . ( is_wp_error( $err ) ? $err->get_error_code() : 'success' ) );
			}
		} finally {
			wp_delete_post( $post, true );
			foreach ( array( 'asc_it_meta_str', 'asc_it_meta_int', 'asc_it_meta_hidden', '_asc_it_meta_locked' ) as $key ) {
				unregister_post_meta( 'post', $key );
			}
		}
	}
);

asc_it(
	'content-update: changing a published slug suggests a 301 redirect; drafts do not (FEAT-18)',
	function () {
		global $wp_rewrite;
		$prev  = get_option( 'permalink_structure' );
		$wp_rewrite->set_permalink_structure( '/%postname%/' );
		$pub   = asc_it_post( array( 'post_name' => 'asc-it-redirect-old' ) );
		$draft = asc_it_post( array( 'post_status' => 'draft', 'post_name' => 'asc-it-redirect-draft' ) );
		try {
			$res = AI_Site_Connector_Content_Update::update( $pub, array( 'slug' => 'asc-it-redirect-new' ) );
			asc_assert( ! is_wp_error( $res ) && isset( $res['redirect_suggestion'] ), 'no redirect suggestion for a published slug change' );
			$hint = $res['redirect_suggestion'];
			asc_assert_same( 301, $hint['status_code'], 'status code' );
			asc_assert( false !== strpos( $hint['from'], '/asc-it-redirect-old' ), 'from is the old path: ' . $hint['from'] );
			asc_assert( false !== strpos( $hint['to'], '/asc-it-redirect-new' ), 'to is the new path: ' . $hint['to'] );
			asc_assert_same( 'asc-it-redirect-old', get_post_field( 'post_name', $pub ), 'dry run changed the slug' );

			$quiet = AI_Site_Connector_Content_Update::update( $draft, array( 'slug' => 'asc-it-redirect-draft-2' ) );
			asc_assert( ! is_wp_error( $quiet ) && ! isset( $quiet['redirect_suggestion'] ), 'draft slug change suggested a redirect' );
			$title = AI_Site_Connector_Content_Update::update( $pub, array( 'title' => 'Only the title' ) );
			asc_assert( ! is_wp_error( $title ) && ! isset( $title['redirect_suggestion'] ), 'title change suggested a redirect' );
		} finally {
			wp_delete_post( $pub, true );
			wp_delete_post( $draft, true );
			$wp_rewrite->set_permalink_structure( $prev );
		}
	}
);
