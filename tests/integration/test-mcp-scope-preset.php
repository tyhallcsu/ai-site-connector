<?php
/**
 * SEC-24: a password scoped with the "MCP (all tools)" preset can call
 * read and write tools through /mcp; a password scoped only to
 * POST /ai-site-connector/v1/mcp is still refused by the inner scope
 * check (existing passwords are not widened).
 *
 * @package AI_Site_Connector_Tests
 */

/**
 * Scopes the Credentials form stores for the given checkbox values.
 *
 * @param string[] $checked Checkbox values.
 * @return array
 */
function asc_it_scopes_from_form( array $checked ) {
	$m = new ReflectionMethod( 'AI_Site_Connector_Admin_Page', 'parse_scopes_input' );
	if ( PHP_VERSION_ID < 80100 ) {
		$m->setAccessible( true ); // Needed before PHP 8.1; deprecated no-op later.
	}
	$scopes = $m->invoke( null, $checked );
	asc_assert( is_array( $scopes ) && $scopes, 'form scopes did not parse: ' . wp_json_encode( $scopes ) );
	return $scopes;
}

/**
 * Run $fn as the current user authenticated by a fresh Application
 * Password restricted to $scopes, then revoke it.
 *
 * @param array    $scopes Stored route scopes.
 * @param callable $fn     Receives nothing.
 * @return mixed
 */
function asc_it_with_scoped_password( array $scopes, $fn ) {
	$user = get_current_user_id();
	list( , $item ) = WP_Application_Passwords::create_new_application_password( $user, array( 'name' => 'asc-it-sec24' ) );
	$uuid = $item['uuid'];
	AI_Site_Connector_App_Password_Meta::set_extras( $user, $uuid, array( 'scopes' => $scopes ) );
	AI_Site_Connector_App_Password_Resolver::reset_cache();
	AI_Site_Connector_App_Password_Resolver::capture_uuid( wp_get_current_user(), array( 'uuid' => $uuid ) );
	try {
		return $fn();
	} finally {
		AI_Site_Connector_App_Password_Resolver::reset_cache();
		WP_Application_Passwords::delete_application_password( $user, $uuid );
		AI_Site_Connector_App_Password_Meta::delete_extras( $user, $uuid );
	}
}

/**
 * Whether an MCP tool result is a route-scope denial.
 *
 * @param array $res Result of asc_it_mcp_call().
 * @return bool
 */
function asc_it_is_scope_denial( array $res ) {
	$code = isset( $res['data']['code'] ) ? (string) $res['data']['code'] : '';
	return $res['is_error'] && in_array( $code, array( 'rest_forbidden_scope', 'ai_site_connector_forbidden_scope' ), true );
}

asc_it(
	'mcp scope preset: an endpoint-only password is still refused by every tool (SEC-24, no widening)',
	function () {
		$post = asc_it_post( array( 'post_title' => 'SEC-24 read target' ) );
		try {
			asc_it_with_scoped_password(
				array( array( 'method' => 'POST', 'route' => '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp' ) ),
				function () use ( $post ) {
					$list = asc_it_mcp( 'tools/list' );
					asc_assert( ! empty( $list['result']['tools'] ), 'the endpoint itself was refused: ' . wp_json_encode( $list ) );

					$read = asc_it_mcp_call( 'wp_get_post', array( 'id' => $post ) );
					asc_assert( asc_it_is_scope_denial( $read ), 'core read was not scope-denied: ' . wp_json_encode( $read['data'] ) );
					$health = asc_it_mcp_call( 'wp_health' );
					asc_assert( asc_it_is_scope_denial( $health ), 'plugin read was not scope-denied: ' . wp_json_encode( $health['data'] ) );
					// In-process read tools check the core route they mirror themselves.
					foreach ( array( 'wp_list_comments' => array(), 'wp_list_users' => array(), 'wp_list_menus' => array(), 'wp_get_blocks' => array( 'post_id' => $post ), 'wp_list_revisions' => array( 'post_id' => $post ), 'wp_list_block_parts' => array() ) as $tool => $args ) {
						$res = asc_it_mcp_call( $tool, $args );
						asc_assert( asc_it_is_scope_denial( $res ), $tool . ' was not scope-denied: ' . wp_json_encode( $res['data'] ) );
					}

					asc_it_with_permissions(
						array( 'write_content' => true ),
						function () {
							$before = wp_count_posts( 'post' );
							$write  = asc_it_mcp_call( 'wp_create_post', array( 'title' => 'SEC-24 refused', 'content' => 'x' ) );
							asc_assert( asc_it_is_scope_denial( $write ), 'write was not scope-denied: ' . wp_json_encode( $write['data'] ) );
							asc_assert_same( (int) $before->draft, (int) wp_count_posts( 'post' )->draft, 'a refused write created a post' );
						}
					);
				}
			);
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'mcp scope preset: a password saved with "MCP (all tools)" can call read and write tools (SEC-24)',
	function () {
		$scopes = asc_it_scopes_from_form( array( 'preset:' . AI_Site_Connector_Admin_Page::MCP_PRESET_ID ) );
		foreach ( $scopes as $scope ) {
			asc_assert( '*' !== $scope['method'], 'preset stored a wildcard method for ' . $scope['route'] );
		}
		$post    = asc_it_post( array( 'post_title' => 'SEC-24 target', 'post_status' => 'draft' ) );
		$created = 0;
		// Every inner request the tools make must be one the preset allows.
		$seen  = array();
		$probe = static function ( $result, $server, $request ) use ( &$seen ) {
			unset( $server );
			if ( $request instanceof WP_REST_Request ) {
				$seen[] = array( $request->get_method(), $request->get_route() );
			}
			return $result;
		};
		try {
			asc_it_with_scoped_password(
				$scopes,
				function () use ( $post, &$created, $probe, &$seen, $scopes ) {
					asc_it_with_filter(
						'rest_pre_dispatch',
						$probe,
						function () use ( $post, &$created ) {
							$list = asc_it_mcp_call( 'wp_list_posts', array( 'status' => 'draft', 'compact' => true ) );
							asc_assert( ! $list['is_error'], 'wp_list_posts: ' . wp_json_encode( $list['data'] ) );
							$read = asc_it_mcp_call( 'wp_get_post', array( 'id' => $post ) );
							asc_assert( ! $read['is_error'], 'wp_get_post: ' . wp_json_encode( $read['data'] ) );
							asc_assert_same( $post, (int) $read['data']['id'], 'read the wrong post' );
							$health = asc_it_mcp_call( 'wp_health' );
							asc_assert( ! $health['is_error'], 'wp_health: ' . wp_json_encode( $health['data'] ) );
							foreach ( array( 'wp_list_comments' => array(), 'wp_list_users' => array(), 'wp_list_menus' => array(), 'wp_get_blocks' => array( 'post_id' => $post ), 'wp_list_revisions' => array( 'post_id' => $post ), 'wp_list_block_parts' => array( 'type' => 'wp_block' ) ) as $tool => $args ) {
								$res = asc_it_mcp_call( $tool, $args );
								asc_assert( ! asc_it_is_scope_denial( $res ), $tool . ' was scope-denied with the preset: ' . wp_json_encode( $res['data'] ) );
							}

							asc_it_with_permissions(
								array( 'write_content' => true ),
								function () use ( $post, &$created ) {
									$write = asc_it_mcp_call( 'wp_create_post', array( 'title' => 'SEC-24 created', 'content' => 'x' ) );
									asc_assert( ! $write['is_error'], 'wp_create_post: ' . wp_json_encode( $write['data'] ) );
									$created = (int) $write['data']['id'];
									asc_assert( $created > 0, 'no post id returned' );
									$update = asc_it_mcp_call( 'wp_update_post', array( 'id' => $created, 'title' => 'SEC-24 updated' ) );
									asc_assert( ! $update['is_error'], 'wp_update_post: ' . wp_json_encode( $update['data'] ) );
									asc_assert_same( 'SEC-24 updated', get_post( $created )->post_title, 'update not written' );
									$dry = asc_it_mcp_call(
										'wp_update_content',
										array(
											'post_id' => $post,
											'changes' => array( 'title' => 'SEC-24 dry run' ),
										)
									);
									asc_assert( ! $dry['is_error'], 'wp_update_content: ' . wp_json_encode( $dry['data'] ) );
								}
							);
						},
						10,
						3
					);
					asc_assert( count( $seen ) >= 6, 'inner requests were not observed' );
					foreach ( $seen as $req ) {
						asc_assert(
							AI_Site_Connector_App_Password_Meta::route_matches_scopes( $req[0], $req[1], $scopes ),
							'preset does not cover a dispatched route: ' . $req[0] . ' ' . $req[1]
						);
					}
				}
			);
		} finally {
			wp_delete_post( $post, true );
			if ( $created ) {
				wp_delete_post( $created, true );
			}
		}
	}
);

asc_it(
	'mcp scope preset: the preset still refuses routes MCP never calls (SEC-24)',
	function () {
		$scopes = asc_it_scopes_from_form( array( 'preset:' . AI_Site_Connector_Admin_Page::MCP_PRESET_ID ) );
		asc_it_with_scoped_password(
			$scopes,
			function () {
				$res = asc_it_response( rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/users/me' ) ) );
				asc_assert_same( 403, $res->get_status(), 'GET /wp/v2/users/me with the MCP preset' );
				$res = asc_it_response( rest_do_request( new WP_REST_Request( 'POST', '/wp/v2/settings' ) ) );
				asc_assert_same( 403, $res->get_status(), 'POST /wp/v2/settings with the MCP preset' );
				// R5SEC-01: no writes to site structure through the password itself.
				foreach ( array( '/wp/v2/templates', '/wp/v2/global-styles/1', '/wp/v2/navigation', '/wp/v2/blocks', '/wp/v2/media' ) as $route ) {
					$res = asc_it_response( rest_do_request( new WP_REST_Request( 'POST', $route ) ) );
					asc_assert_same( 403, $res->get_status(), "POST {$route} with the MCP preset" );
				}
			}
		);
	}
);

asc_it(
	'mcp scope preset: the stored scopes hold no POST on templates, global styles or font families (R5SEC-23)',
	function () {
		$scopes = asc_it_scopes_from_form( array( 'preset:' . AI_Site_Connector_Admin_Page::MCP_PRESET_ID ) );
		$keys   = array();
		foreach ( $scopes as $scope ) {
			$keys[] = $scope['method'] . ' ' . $scope['route'];
		}
		foreach ( array( 'templates', 'global-styles', 'font-families' ) as $base ) {
			foreach ( $keys as $key ) {
				$is_post = 0 === strpos( $key, 'POST ' );
				asc_assert( ! ( $is_post && false !== strpos( $key, '/wp/v2/' . $base ) ), "preset stores {$key}" );
			}
		}
		asc_assert( in_array( 'POST /wp/v2/posts/*', $keys, true ), 'public content write scope missing: ' . wp_json_encode( $keys ) );
	}
);

asc_it(
	'mcp scope preset: wp_update_post on a wp_template is refused and the template is untouched (R5SEC-23)',
	function () {
		if ( ! post_type_exists( 'wp_template' ) ) {
			return; // Block templates need WordPress 5.8+.
		}
		$template = (int) wp_insert_post(
			array(
				'post_type'    => 'wp_template',
				'post_status'  => 'publish',
				'post_title'   => 'ASC IT template',
				'post_name'    => 'asc-it-template',
				'post_content' => '<!-- wp:paragraph --><p>Original template</p><!-- /wp:paragraph -->',
			)
		);
		asc_assert( $template > 0, 'could not create template fixture' );
		$scopes = asc_it_scopes_from_form( array( 'preset:' . AI_Site_Connector_Admin_Page::MCP_PRESET_ID ) );
		try {
			asc_it_with_permissions(
				array( 'write_content' => true ),
				function () use ( $template, $scopes ) {
					$attempts = function () use ( $template ) {
						$res = asc_it_mcp_call( 'wp_update_post', array( 'id' => $template, 'post_type' => 'wp_template', 'content' => 'overwritten' ) );
						asc_assert( $res['is_error'], 'wp_update_post accepted a wp_template' );
						asc_assert_same( 'asc_unsupported_post_type', $res['data']['code'], 'wp_template update code' );
						// Without post_type the id is looked up as a post and must not reach the template.
						$res = asc_it_mcp_call( 'wp_update_post', array( 'id' => $template, 'content' => 'overwritten' ) );
						asc_assert( $res['is_error'], 'wp_update_post reached a wp_template through the default post type' );
					};
					$attempts();
					// And again as a password scoped with the preset.
					asc_it_with_scoped_password( $scopes, $attempts );
				}
			);
			asc_assert( false !== strpos( (string) get_post_field( 'post_content', $template ), 'Original template' ), 'template content was overwritten' );
		} finally {
			wp_delete_post( $template, true );
		}
	}
);
