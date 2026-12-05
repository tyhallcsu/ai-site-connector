<?php
/**
 * MCP tools that close REST-only gaps: wp_whoami (API-21), cache purge,
 * media sideload, recent changes and the site report (API-20), and the
 * taxonomy/term lookups (API-24). Each must call the same route, with the
 * same gates, as its REST twin.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'mcp wp_whoami: own capabilities, read-only state and tool permissions, same as /me/capabilities (API-21)',
	function () {
		$editor = asc_it_user( 'editor' );
		try {
			asc_it_as_user(
				$editor,
				function () use ( $editor ) {
					update_option( AI_Site_Connector_Permissions::READ_ONLY_OPTION, 1, false );
					try {
						$mcp = asc_it_mcp_call( 'wp_whoami' );
						asc_assert( ! $mcp['is_error'], 'wp_whoami failed: ' . wp_json_encode( $mcp['data'] ) );
						$me = $mcp['data'];
						asc_assert_same( $editor, $me['user_id'], 'user_id' );
						asc_assert_same( array( 'editor' ), $me['roles'], 'roles' );
						asc_assert_same( true, $me['capabilities']['edit_others_posts'], 'editor can edit others posts' );
						asc_assert_same( false, $me['capabilities']['manage_options'], 'editor cannot manage options' );
						asc_assert_same( true, $me['read_only_mode'], 'read_only_mode' );
						asc_assert_same( true, $me['connector_enabled'], 'connector_enabled' );
						asc_assert_same( false, $me['tool_permissions']['write_content'], 'write_content in read-only mode' );
						asc_assert_same( true, $me['tool_permissions']['read_content'], 'read_content' );
						asc_assert_same( false, $me['tool_permissions']['view_diagnostics'], 'view_diagnostics needs manage_options' );

						$rest = asc_it_rest( 'GET', '/me/capabilities' );
						asc_assert_same( 200, $rest->get_status(), '/me/capabilities status' );
						asc_assert_same( $rest->get_data(), $me, 'wp_whoami differs from /me/capabilities' );
					} finally {
						delete_option( AI_Site_Connector_Permissions::READ_ONLY_OPTION );
					}
				}
			);
		} finally {
			asc_it_delete_user( $editor );
		}
	}
);

asc_it(
	'mcp wp_purge_cache: same gate as POST /cache/purge, layers can be skipped (API-20)',
	function () {
		$off = asc_it_with_permissions(
			array( 'purge_cache' => false ),
			function () {
				return asc_it_mcp_call( 'wp_purge_cache', array( 'object' => false ) );
			}
		);
		asc_assert( $off['is_error'], 'wp_purge_cache ran with purge_cache off' );
		asc_assert_same( 403, $off['data']['status'], 'purge_cache off status' );

		$none = array(
			'object'     => false,
			'rocket'     => false,
			'litespeed'  => false,
			'w3tc'       => false,
			'elementor'  => false,
			'cloudflare' => false,
		);
		$on   = asc_it_with_permissions(
			array( 'purge_cache' => true ),
			function () use ( $none ) {
				return asc_it_mcp_call( 'wp_purge_cache', $none );
			}
		);
		asc_assert( ! $on['is_error'], 'wp_purge_cache failed: ' . wp_json_encode( $on['data'] ) );
		asc_assert_same( array(), $on['data']['purged'], 'skipped layers were purged' );
		asc_assert( in_array( 'object_cache', $on['data']['skipped'], true ), 'object cache not reported as skipped' );

		$editor = asc_it_user( 'editor' );
		try {
			$denied = asc_it_as_user(
				$editor,
				function () use ( $none ) {
					return asc_it_with_permissions(
						array( 'purge_cache' => true ),
						function () use ( $none ) {
							return asc_it_mcp_call( 'wp_purge_cache', $none );
						}
					);
				}
			);
			asc_assert( $denied['is_error'], 'an editor purged caches over MCP' );
		} finally {
			asc_it_delete_user( $editor );
		}
	}
);

asc_it(
	'mcp wp_upload_media: same gate and URL guard as POST /media/sideload (API-20)',
	function () {
		$off = asc_it_with_permissions(
			array( 'upload_media' => false ),
			function () {
				return asc_it_mcp_call( 'wp_upload_media', array( 'url' => 'https://example.com/cat.png' ) );
			}
		);
		asc_assert( $off['is_error'], 'wp_upload_media ran with upload_media off' );
		asc_assert_same( 403, $off['data']['status'], 'upload_media off status' );

		$missing = asc_it_mcp_call( 'wp_upload_media', array() );
		asc_assert( $missing['is_error'] && 'asc_invalid_arguments' === $missing['data']['code'], 'url is not required' );

		$seen   = array();
		$before = (int) wp_count_posts( 'attachment' )->inherit;
		$res    = asc_it_with_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( &$seen ) {
				$seen[] = $url;
				return new WP_Error( 'asc_it_no_http', 'No HTTP in tests.' );
			},
			function () {
				return asc_it_with_permissions(
					array( 'upload_media' => true ),
					function () {
						return asc_it_mcp_call( 'wp_upload_media', array( 'url' => 'http://169.254.169.254/latest/meta-data/' ) );
					}
				);
			},
			10,
			3
		);
		asc_assert( $res['is_error'], 'metadata URL was accepted over MCP' );
		asc_assert_same( 'asc_url_internal', $res['data']['code'], 'URL guard error code' );
		asc_assert_same( array(), $seen, 'the internal URL was requested' );
		asc_assert_same( $before, (int) wp_count_posts( 'attachment' )->inherit, 'an attachment was created' );
	}
);

asc_it(
	'mcp wp_recent_changes: lists edited content since a date, same as /export/recent-changes (API-20)',
	function () {
		$post = asc_it_post( array( 'post_title' => 'ASC IT recent change' ) );
		try {
			$since = gmdate( 'Y-m-d\TH:i:s\Z', time() - HOUR_IN_SECONDS );
			$mcp   = asc_it_mcp_call( 'wp_recent_changes', array( 'since' => $since, 'post_types' => array( 'post' ) ) );
			asc_assert( ! $mcp['is_error'], 'wp_recent_changes failed: ' . wp_json_encode( $mcp['data'] ) );
			asc_assert( in_array( $post, wp_list_pluck( $mcp['data']['items'], 'id' ), true ), 'new post not listed' );

			$rest = asc_it_rest( 'GET', '/export/recent-changes', array( 'since' => $since, 'post_types' => array( 'post' ) ) )->get_data();
			unset( $rest['generated_at'], $mcp['data']['generated_at'] );
			asc_assert_same( $rest, $mcp['data'], 'wp_recent_changes differs from REST' );

			$bad = asc_it_mcp_call( 'wp_recent_changes', array( 'post_types' => 'post' ) );
			asc_assert( $bad['is_error'], 'post_types must be an array' );
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'mcp wp_site_report: admin gets the capability report; editors are refused (API-20)',
	function () {
		$admin = asc_it_mcp_call( 'wp_site_report' );
		asc_assert( ! $admin['is_error'], 'wp_site_report failed: ' . wp_json_encode( $admin['data'] ) );
		$rest = asc_it_rest( 'GET', '/diagnostics/site-report' )->get_data();
		asc_assert_same( array_keys( $rest ), array_keys( $admin['data'] ), 'wp_site_report sections differ from REST' );

		$editor = asc_it_user( 'editor' );
		try {
			$denied = asc_it_as_user(
				$editor,
				function () {
					return asc_it_mcp_call( 'wp_site_report' );
				}
			);
			asc_assert( $denied['is_error'], 'an editor read the site report over MCP' );
		} finally {
			asc_it_delete_user( $editor );
		}
	}
);
