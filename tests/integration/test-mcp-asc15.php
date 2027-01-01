<?php
/**
 * MCP lane asc15 against real WordPress: wp_update_post refuses status
 * future without a future date instead of publishing the draft at once
 * (R15API-01), and schedules it when a future date is given; a non-string
 * JSON-RPC method is -32600 (R15API-04).
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'mcp asc15: wp_update_post status future needs a future date (R15API-01)',
	function () {
		$post = (int) wp_insert_post(
			array(
				'post_title'   => 'ASC15 draft',
				'post_content' => 'Draft body',
				'post_status'  => 'draft',
			)
		);
		asc_assert( $post > 0, 'draft not created' );
		try {
			asc_it_with_permissions(
				array( 'write_content' => true ),
				function () use ( $post ) {
					$res = asc_it_mcp_call( 'wp_update_post', array( 'id' => $post, 'status' => 'future' ) );
					asc_assert( $res['is_error'], 'future without a date was accepted: ' . wp_json_encode( $res['data'] ) );
					asc_assert_same( 'asc_invalid_arguments', $res['data']['code'], 'no date code' );
					asc_assert_same( 'draft', get_post_status( $post ), 'draft was published' );

					$res = asc_it_mcp_call( 'wp_update_post', array( 'id' => $post, 'status' => 'future', 'date' => '2001-01-01T09:00:00' ) );
					asc_assert( $res['is_error'], 'future with a past date was accepted' );
					asc_assert_same( 'draft', get_post_status( $post ), 'draft was published (past date)' );

					$when = wp_date( 'Y-m-d\TH:i:s', time() + 7 * DAY_IN_SECONDS );
					$res  = asc_it_mcp_call( 'wp_update_post', array( 'id' => $post, 'status' => 'future', 'date' => $when ) );
					asc_assert( ! $res['is_error'], 'future with a future date failed: ' . wp_json_encode( $res['data'] ) );
					asc_assert_same( 'future', get_post_status( $post ), 'not scheduled' );

					// Already scheduled: a later edit may restate status future without a date.
					$res = asc_it_mcp_call( 'wp_update_post', array( 'id' => $post, 'status' => 'future', 'title' => 'ASC15 scheduled' ) );
					asc_assert( ! $res['is_error'], 'restating future on a scheduled post failed: ' . wp_json_encode( $res['data'] ) );
					asc_assert_same( 'future', get_post_status( $post ), 'scheduled post changed status' );
				}
			);
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'mcp asc15: wp_update_post schedules a floating draft whose date repeats its own local date (R15API-01)',
	function () {
		$local = wp_date( 'Y-m-d H:i:s', time() + 7 * DAY_IN_SECONDS );
		$post  = (int) wp_insert_post(
			array(
				'post_title'   => 'ASC15 floating draft',
				'post_content' => 'Draft body',
				'post_status'  => 'draft',
				'post_date'    => $local,
			)
		);
		asc_assert( $post > 0, 'draft not created' );
		try {
			asc_assert_same( '0000-00-00 00:00:00', get_post_field( 'post_date_gmt', $post ), 'draft date is not floating' );
			asc_it_with_permissions(
				array( 'write_content' => true ),
				function () use ( $post, $local ) {
					$res = asc_it_mcp_call( 'wp_update_post', array( 'id' => $post, 'status' => 'future', 'date' => str_replace( ' ', 'T', $local ) ) );
					asc_assert( ! $res['is_error'], 'scheduling failed: ' . wp_json_encode( $res['data'] ) );
					asc_assert_same( 'future', get_post_status( $post ), 'floating draft was published instead of scheduled' );
					asc_assert_same( $local, get_post_field( 'post_date', $post ), 'publish date changed' );
				}
			);
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'mcp asc15: wp_update_post refuses a date only PHP can read (R61API-01)',
	function () {
		$post = (int) wp_insert_post(
			array(
				'post_title'   => 'ASC15 loose date',
				'post_content' => 'Draft body',
				'post_status'  => 'draft',
			)
		);
		asc_assert( $post > 0, 'draft not created' );
		try {
			$before = get_post_field( 'post_date', $post );
			asc_it_with_permissions(
				array( 'write_content' => true ),
				function () use ( $post, $before ) {
					foreach ( array( '2030', '2030-01', 'tomorrow' ) as $date ) {
						$res = asc_it_mcp_call( 'wp_update_post', array( 'id' => $post, 'status' => 'future', 'date' => $date ) );
						asc_assert( $res['is_error'], 'future accepted ' . $date . ': ' . wp_json_encode( $res['data'] ) );
						$res = asc_it_mcp_call( 'wp_update_post', array( 'id' => $post, 'date' => $date ) );
						asc_assert( $res['is_error'], 'date accepted ' . $date . ': ' . wp_json_encode( $res['data'] ) );
						clean_post_cache( $post );
						asc_assert_same( 'draft', get_post_status( $post ), 'status changed by ' . $date );
						asc_assert_same( $before, get_post_field( 'post_date', $post ), 'date changed by ' . $date );
					}
				}
			);
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'mcp asc15: the post tools refuse a day that is not in the calendar (R62QA-02)',
	function () {
		$post = (int) wp_insert_post( array( 'post_title' => 'ASC15 impossible day', 'post_content' => 'Draft body', 'post_status' => 'draft' ) );
		asc_assert( $post > 0, 'draft not created' );
		try {
			$before = get_post_field( 'post_date', $post );
			asc_it_with_permissions(
				array( 'write_content' => true ),
				function () use ( $post, $before ) {
					foreach ( array( '2030-02-31', '2030-02-31T09:00:00', '2030-02-31T09:00:00+02:00' ) as $date ) {
						$count = (array) wp_count_posts( 'post' );
						foreach (
							array(
								array( 'wp_update_post', array( 'id' => $post, 'date' => $date ) ),
								array( 'wp_update_post', array( 'id' => $post, 'status' => 'future', 'date' => $date ) ),
								array( 'wp_create_post', array( 'title' => 'ASC15 impossible day', 'content' => 'Body', 'status' => 'future', 'date' => $date ) ),
								array( 'wp_list_posts', array( 'after' => $date ) ),
							) as $call
						) {
							$res = asc_it_mcp_call( $call[0], $call[1] );
							asc_assert( $res['is_error'] && 'asc_invalid_arguments' === $res['data']['code'], $call[0] . ' accepted ' . $date . ': ' . wp_json_encode( $res['data'] ) );
						}
						clean_post_cache( $post );
						asc_assert_same( 'draft', get_post_status( $post ), 'status changed by ' . $date );
						asc_assert_same( $before, get_post_field( 'post_date', $post ), 'date changed by ' . $date );
						asc_assert_same( $count, (array) wp_count_posts( 'post' ), 'a refused create wrote a post' );
					}
				}
			);
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'mcp asc15: the post tools accept complete dates outside core\'s format (R61API-01)',
	function () {
		$ids = array();
		try {
			asc_it_with_permissions(
				array( 'write_content' => true ),
				function () use ( &$ids ) {
					foreach ( array( '2030-01-31T09:00Z', '2030-01-31T09:00:00+0000', '20300131T090000Z' ) as $date ) {
						$res = asc_it_mcp_call( 'wp_create_post', array( 'title' => 'ASC15 date', 'content' => 'Body', 'status' => 'future', 'date' => $date ) );
						asc_assert( ! $res['is_error'], 'create refused ' . $date . ': ' . wp_json_encode( $res['data'] ) );
						$id    = (int) $res['data']['id'];
						$ids[] = $id;
						asc_assert_same( '2030-01-31 09:00:00', get_post_field( 'post_date_gmt', $id ), 'create date ' . $date );

						$draft = (int) wp_insert_post( array( 'post_title' => 'ASC15 date', 'post_content' => 'Body', 'post_status' => 'draft' ) );
						$ids[] = $draft;
						$res   = asc_it_mcp_call( 'wp_update_post', array( 'id' => $draft, 'status' => 'future', 'date' => $date ) );
						asc_assert( ! $res['is_error'], 'update refused ' . $date . ': ' . wp_json_encode( $res['data'] ) );
						clean_post_cache( $draft );
						asc_assert_same( 'future', get_post_status( $draft ), 'update status ' . $date );
						asc_assert_same( '2030-01-31 09:00:00', get_post_field( 'post_date_gmt', $draft ), 'update date ' . $date );
					}
				}
			);
		} finally {
			foreach ( $ids as $id ) {
				wp_delete_post( $id, true );
			}
		}
	}
);

asc_it(
	'mcp asc15: a non-string JSON-RPC method is -32600 (R15API-04)',
	function () {
		foreach ( array( '["x"]', '{"a":1}', '5' ) as $method ) {
			$req = new WP_REST_Request( 'POST', '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp' );
			$req->set_header( 'content-type', 'application/json' );
			$req->set_body( '{"jsonrpc":"2.0","id":1,"method":' . $method . '}' );
			$res = (array) asc_it_response( rest_do_request( $req ) )->get_data();
			asc_assert_same( -32600, $res['error']['code'], $method . ': ' . wp_json_encode( $res ) );
		}
	}
);
