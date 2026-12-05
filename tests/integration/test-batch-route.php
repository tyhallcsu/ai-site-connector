<?php
/**
 * REST batch route (POST /batch/v1) cannot bypass the plugin's gates (SEC-31).
 *
 * Core's batch controller dispatches each sub-request itself: it refuses
 * routes without allow_batch, then runs rest_pre_dispatch and the route's
 * permission_callback per sub-request. No plugin route opts in to batching,
 * so the gate cases make plugin routes batchable for the length of one case
 * (handler-level allow_batch through rest_endpoints) to prove the same
 * checks apply if one ever does.
 *
 * @package AI_Site_Connector_Tests
 */

/**
 * Send a batch request in-process as the current user.
 *
 * @param array  $requests   Sub-requests: method, path, body.
 * @param string $validation 'normal' or 'require-all-validate'.
 * @return WP_REST_Response
 */
function asc_it_batch( array $requests, $validation = 'normal' ) {
	$req = new WP_REST_Request( 'POST', '/batch/v1' );
	$req->set_body_params(
		array(
			'validation' => $validation,
			'requests'   => $requests,
		)
	);
	return asc_it_response( rest_do_request( $req ) );
}

/**
 * The envelope of sub-request $i: array( status, code ).
 */
function asc_it_batch_item( WP_REST_Response $res, $i ) {
	$data = $res->get_data();
	asc_assert( isset( $data['responses'][ $i ] ) && is_array( $data['responses'][ $i ] ), 'no batch envelope ' . $i . ': ' . wp_json_encode( $data ) );
	$item = $data['responses'][ $i ];
	$body = isset( $item['body'] ) ? (array) $item['body'] : array();
	return array(
		'status' => isset( $item['status'] ) ? (int) $item['status'] : 0,
		'code'   => isset( $body['code'] ) ? $body['code'] : null,
		'body'   => $body,
	);
}

/**
 * Run $fn with every plugin route marked batchable (handler level, so
 * nothing persists in the server's route options after the filter is gone).
 */
function asc_it_with_batchable_plugin_routes( $fn ) {
	$prefix = '/' . AI_SITE_CONNECTOR_REST_NAMESPACE;
	$filter = static function ( $endpoints ) use ( $prefix ) {
		foreach ( $endpoints as $route => $handlers ) {
			if ( 0 !== strpos( $route . '/', $prefix . '/' ) || ! is_array( $handlers ) ) {
				continue;
			}
			if ( isset( $handlers['callback'] ) ) {
				$handlers = array( $handlers );
			}
			foreach ( $handlers as $key => $handler ) {
				if ( is_numeric( $key ) && is_array( $handler ) ) {
					$handlers[ $key ]['allow_batch'] = array( 'v1' => true );
				}
			}
			$endpoints[ $route ] = $handlers;
		}
		return $endpoints;
	};
	return asc_it_with_filter( 'rest_endpoints', $filter, $fn, 10, 1 );
}

/**
 * Run $fn with one option set, restoring it afterwards.
 */
function asc_it_batch_with_option( $key, $value, $fn ) {
	$prev = get_option( $key, null );
	update_option( $key, $value );
	try {
		return $fn();
	} finally {
		if ( null === $prev ) {
			delete_option( $key );
		} else {
			update_option( $key, $prev );
		}
	}
}

function asc_it_batch_update( $post_id, $title, $dry_run = null, $path = null ) {
	$body = array(
		'post_id' => $post_id,
		'changes' => array( 'title' => $title ),
	);
	if ( null !== $dry_run ) {
		$body['dry_run'] = $dry_run;
	}
	return array(
		'method' => 'POST',
		'path'   => null === $path ? '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/content/update' : $path,
		'body'   => $body,
	);
}

asc_it(
	'batch: no plugin route opts in to the batch route, and core refuses them (SEC-31)',
	function () {
		$server = rest_get_server();
		foreach ( $server->get_routes( AI_SITE_CONNECTOR_REST_NAMESPACE ) as $route => $handlers ) {
			foreach ( $handlers as $handler ) {
				asc_assert( empty( $handler['allow_batch'] ), 'handler of ' . $route . ' allows batching' );
			}
			$options = (array) $server->get_route_options( $route );
			asc_assert( empty( $options['allow_batch'] ), 'route ' . $route . ' allows batching' );
		}

		$actor = asc_it_user( 'administrator' );
		$post  = asc_it_post( array( 'post_title' => 'Batch untouched' ) );
		try {
			asc_it_as_user(
				$actor,
				static function () use ( $post ) {
					return asc_it_with_permissions(
						array( 'write_content' => true ),
						static function () use ( $post ) {
							$mcp = array(
								'method' => 'POST',
								'path'   => '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp',
								'body'   => array(
									'jsonrpc' => '2.0',
									'id'      => 1,
									'method'  => 'tools/list',
								),
							);
							$res = asc_it_batch( array( asc_it_batch_update( $post, 'Batch wrote', false ), $mcp ) );
							asc_assert_same( 207, $res->get_status(), 'batch status: ' . wp_json_encode( $res->get_data() ) );
							foreach ( array( 0, 1 ) as $i ) {
								$item = asc_it_batch_item( $res, $i );
								asc_assert_same( 400, $item['status'], 'sub-request ' . $i . ' status' );
								asc_assert_same( 'rest_batch_not_allowed', $item['code'], 'sub-request ' . $i . ' code' );
							}

							$res = asc_it_batch( array( asc_it_batch_update( $post, 'Batch wrote', false ) ), 'require-all-validate' );
							$data = $res->get_data();
							asc_assert_same( 'validation', isset( $data['failed'] ) ? $data['failed'] : null, 'require-all-validate refuses the batch' );
						}
					);
				}
			);
			asc_assert_same( 'Batch untouched', get_post_field( 'post_title', $post ), 'a refused batch wrote the post' );
		} finally {
			wp_delete_post( $post, true );
			asc_it_delete_user( $actor );
		}
	}
);

asc_it(
	'batch: App Password scopes, expiry and IP allowlist gate the batch route and each sub-request (SEC-31)',
	function () {
		$editor = asc_it_user( 'editor' );
		$post   = asc_it_post( array( 'post_title' => 'Scoped batch' ) );
		list( , $item ) = WP_Application_Passwords::create_new_application_password( $editor, array( 'name' => 'asc-it-batch' ) );
		$uuid        = $item['uuid'];
		$prev_remote = isset( $_SERVER['REMOTE_ADDR'] ) ? $_SERVER['REMOTE_ADDR'] : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Saved verbatim and restored in finally.
		$ns          = '/' . AI_SITE_CONNECTOR_REST_NAMESPACE;
		$set         = static function ( array $extras ) use ( $editor, $uuid ) {
			AI_Site_Connector_App_Password_Meta::delete_extras( $editor, $uuid );
			AI_Site_Connector_App_Password_Meta::set_extras( $editor, $uuid, $extras );
		};
		$batch       = static function ( array $requests ) use ( $editor, $uuid ) {
			return asc_it_as_user(
				$editor,
				static function () use ( $editor, $requests, $uuid ) {
					AI_Site_Connector_App_Password_Resolver::reset_cache();
					AI_Site_Connector_App_Password_Resolver::capture_uuid( get_userdata( $editor ), array( 'uuid' => $uuid ) );
					try {
						return asc_it_with_batchable_plugin_routes(
							static function () use ( $requests ) {
								return asc_it_batch( $requests );
							}
						);
					} finally {
						AI_Site_Connector_App_Password_Resolver::reset_cache();
					}
				}
			);
		};
		try {
			$_SERVER['REMOTE_ADDR'] = '192.0.2.10';

			// The batch route is itself scope-checked.
			$set( array( 'scopes' => array( array( 'method' => '*', 'route' => $ns . '/*' ) ) ) );
			$res = $batch( array( asc_it_batch_update( $post, 'Scope bypass' ) ) );
			asc_assert_same( 403, $res->get_status(), 'batch route outside the scopes' );
			asc_assert_same( 'rest_forbidden_scope', $res->get_data()['code'], 'batch route scope code' );

			// A scope for the batch route does not cover its sub-requests.
			$set( array( 'scopes' => array( array( 'method' => 'POST', 'route' => '/batch/v1' ), array( 'method' => 'GET', 'route' => $ns . '/*' ) ) ) );
			$res = $batch(
				array(
					asc_it_batch_update( $post, 'Scope bypass', false ),
					asc_it_batch_update( $post, 'Scope bypass', false, strtoupper( $ns ) . '/content/update' ),
				)
			);
			asc_assert_same( 207, $res->get_status(), 'batch with out-of-scope sub-requests: ' . wp_json_encode( $res->get_data() ) );
			foreach ( array( 0, 1 ) as $i ) {
				$sub = asc_it_batch_item( $res, $i );
				asc_assert_same( 403, $sub['status'], 'out-of-scope sub-request ' . $i );
				asc_assert_same( 'rest_forbidden_scope', $sub['code'], 'out-of-scope sub-request ' . $i . ' code' );
			}

			// In scope: the sub-request runs, and still defaults to a dry run.
			$set( array( 'scopes' => array( array( 'method' => 'POST', 'route' => '/batch/v1' ), array( 'method' => 'POST', 'route' => $ns . '/content/update' ) ) ) );
			$sub = asc_it_batch_item( $batch( array( asc_it_batch_update( $post, 'Scoped dry run' ) ) ), 0 );
			asc_assert_same( 200, $sub['status'], 'in-scope sub-request: ' . wp_json_encode( $sub['body'] ) );
			asc_assert_same( 'dry_run', isset( $sub['body']['reason'] ) ? $sub['body']['reason'] : null, 'in-scope sub-request is a dry run' );

			// Expired: refused before any sub-request runs.
			$set( array( 'expires_at' => time() - 60 ) );
			$res = $batch( array( asc_it_batch_update( $post, 'Expired bypass', false ) ) );
			asc_assert_same( 401, $res->get_status(), 'expired password on the batch route' );
			asc_assert_same( 'rest_application_password_expired', $res->get_data()['code'], 'expired code' );

			// Off the IP allowlist: refused too.
			$set( array( 'ip_allowlist' => array( '198.51.100.0/24' ) ) );
			$res = $batch( array( asc_it_batch_update( $post, 'IP bypass', false ) ) );
			asc_assert_same( 403, $res->get_status(), 'off-allowlist IP on the batch route' );
			asc_assert_same( 'rest_forbidden_ip', $res->get_data()['code'], 'IP allowlist code' );
			$_SERVER['REMOTE_ADDR'] = '198.51.100.20';
			$sub                    = asc_it_batch_item( $batch( array( asc_it_batch_update( $post, 'IP dry run' ) ) ), 0 );
			asc_assert_same( 200, $sub['status'], 'on-allowlist IP sub-request' );

			asc_assert_same( 'Scoped batch', get_post_field( 'post_title', $post ), 'a gated batch wrote the post' );
		} finally {
			if ( null === $prev_remote ) {
				unset( $_SERVER['REMOTE_ADDR'] );
			} else {
				$_SERVER['REMOTE_ADDR'] = $prev_remote;
			}
			AI_Site_Connector_App_Password_Resolver::reset_cache();
			WP_Application_Passwords::delete_application_password( $editor, $uuid );
			AI_Site_Connector_App_Password_Meta::delete_extras( $editor, $uuid );
			wp_delete_post( $post, true );
			asc_it_delete_user( $editor );
		}
	}
);

asc_it(
	'batch: connector switch, read-only mode, tool whitelist and dry-run gate each sub-request (SEC-31)',
	function () {
		$actor = asc_it_user( 'administrator' );
		$post  = asc_it_post( array( 'post_title' => 'Gated batch' ) );
		$sub   = static function ( array $request ) use ( $actor ) {
			return asc_it_as_user(
				$actor,
				static function () use ( $request ) {
					return asc_it_with_batchable_plugin_routes(
						static function () use ( $request ) {
							return asc_it_batch_item( asc_it_batch( array( $request ) ), 0 );
						}
					);
				}
			);
		};
		$title = static function () use ( $post ) {
			clean_post_cache( $post );
			return get_post_field( 'post_title', $post );
		};
		try {
			// Whitelist off: dry runs only.
			asc_it_with_permissions(
				array( 'write_content' => false ),
				static function () use ( $sub, $post, $title ) {
					$dry = $sub( asc_it_batch_update( $post, 'Default dry run' ) );
					asc_assert_same( 200, $dry['status'], 'default sub-request: ' . wp_json_encode( $dry['body'] ) );
					asc_assert_same( 'dry_run', isset( $dry['body']['reason'] ) ? $dry['body']['reason'] : null, 'batch sub-request defaults to a dry run' );
					$write = $sub( asc_it_batch_update( $post, 'Whitelist bypass', false ) );
					asc_assert_same( 403, $write['status'], 'write with write_content off' );
					asc_assert_same( 'Gated batch', $title(), 'whitelist-off batch wrote the post' );
				}
			);

			asc_it_with_permissions(
				array( 'write_content' => true ),
				static function () use ( $sub, $post, $title ) {
					// Read-only mode wins over the whitelist.
					asc_it_batch_with_option(
						AI_Site_Connector_Permissions::READ_ONLY_OPTION,
						1,
						static function () use ( $sub, $post ) {
							$write = $sub( asc_it_batch_update( $post, 'Read-only bypass', false ) );
							asc_assert_same( 403, $write['status'], 'write in read-only mode' );
						}
					);
					asc_assert_same( 'Gated batch', $title(), 'read-only batch wrote the post' );

					// Connector switched off: the sub-request gets the 503.
					asc_it_batch_with_option(
						AI_Site_Connector_Permissions::DISABLED_OPTION,
						1,
						static function () use ( $sub, $post ) {
							$write = $sub( asc_it_batch_update( $post, 'Disabled bypass', false ) );
							asc_assert_same( 503, $write['status'], 'write while disabled' );
							asc_assert_same( 'ai_site_connector_disabled', $write['code'], 'disabled code' );
						}
					);
					asc_assert_same( 'Gated batch', $title(), 'disabled batch wrote the post' );

					// Control: with every gate open the batched write lands,
					// so the denials above were the gates, not a dead route.
					$write = $sub( asc_it_batch_update( $post, 'Batched write', false ) );
					asc_assert_same( 200, $write['status'], 'allowed batched write: ' . wp_json_encode( $write['body'] ) );
					asc_assert_same( 'Batched write', $title(), 'allowed batched write did not land' );
				}
			);
		} finally {
			wp_delete_post( $post, true );
			asc_it_delete_user( $actor );
		}
	}
);
