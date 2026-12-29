<?php
/**
 * R38SEC-01, against real WordPress: an AI client on an Administrator
 * keeps no unfiltered_html or unfiltered_upload, so kses strips scripts
 * and event handlers from what it saves through core's REST posts route,
 * XML-RPC and the connector's own MCP content tool. The same
 * Administrator in a cookie session keeps them, and the
 * ai_site_connector_allow_ai_unfiltered_html filter opts AI clients back in.
 *
 * @package AI_Site_Connector_Tests
 */

/**
 * Run $fn as $user_id signed in with a plugin-minted Application Password
 * (an AI credential), or as a cookie session when $uuid is null. The user
 * is set after the password is known, as core's sign-in does, so
 * kses_init() (hooked to set_current_user) sees the AI client. Afterwards
 * kses is re-initialised for the runner's own user.
 *
 * @param int         $user_id User to act as.
 * @param string|null $uuid    Application Password UUID, or null.
 * @param callable    $fn      Callback.
 * @return mixed
 */
function asc_it_r38_as( $user_id, $uuid, $fn ) {
	AI_Site_Connector_App_Password_Resolver::reset_cache();
	if ( null !== $uuid ) {
		AI_Site_Connector_App_Password_Resolver::capture_uuid(
			get_userdata( $user_id ),
			array(
				'uuid'   => $uuid,
				'app_id' => AI_Site_Connector_Permissions::PLUGIN_APP_ID,
			)
		);
	}
	try {
		return asc_it_as_user( $user_id, $fn );
	} finally {
		AI_Site_Connector_App_Password_Resolver::reset_cache();
		kses_init();
	}
}

/**
 * Markup kses removes for a user without unfiltered_html.
 *
 * @return string
 */
function asc_it_r38_payload() {
	return '<p onclick="alert(1)">Hello</p><script>alert(document.cookie)</script>';
}

/**
 * Assert stored content kept or lost the script and event handler.
 *
 * @param string $content Stored post_content.
 * @param bool   $kept    Whether the markup should have survived.
 * @param string $label   Assertion label.
 * @return void
 */
function asc_it_r38_assert_filtered( $content, $kept, $label ) {
	$has_script  = false !== stripos( (string) $content, '<script' );
	$has_handler = false !== stripos( (string) $content, 'onclick' );
	asc_assert_same( $kept, $has_script, $label . ': script ' . ( $kept ? 'kept' : 'stripped' ) . ' (' . $content . ')' );
	asc_assert_same( $kept, $has_handler, $label . ': handler ' . ( $kept ? 'kept' : 'stripped' ) . ' (' . $content . ')' );
	asc_assert( false !== strpos( (string) $content, 'Hello' ), $label . ': text kept' );
}

asc_it(
	'unfiltered_html: an Administrator AI credential has no unfiltered_html, so core REST posts are kses-filtered (R38SEC-01)',
	function () {
		$admin = asc_it_user( 'administrator' );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		$uuid  = wp_generate_uuid4();
		$posts = array();
		try {
			$caps = asc_it_r38_as(
				$admin,
				$uuid,
				static function () {
					return array( current_user_can( 'unfiltered_html' ), current_user_can( 'unfiltered_upload' ), current_user_can( 'edit_posts' ) );
				}
			);
			asc_assert_same( array( false, false, true ), $caps, 'AI credential caps' );

			$human_can = asc_it_r38_as(
				$admin,
				null,
				static function () {
					return current_user_can( 'unfiltered_html' );
				}
			);
			$expected_human = ! ( defined( 'DISALLOW_UNFILTERED_HTML' ) && DISALLOW_UNFILTERED_HTML );
			asc_assert_same( $expected_human, $human_can, 'cookie session keeps unfiltered_html' );

			$create = static function () {
				$req = new WP_REST_Request( 'POST', '/wp/v2/posts' );
				$req->set_body_params(
					array(
						'title'   => 'ASC IT R38 REST',
						'content' => asc_it_r38_payload(),
						'status'  => 'draft',
					)
				);
				return asc_it_response( rest_do_request( $req ) );
			};

			$res = asc_it_r38_as( $admin, $uuid, $create );
			asc_assert_same( 201, $res->get_status(), 'AI REST create status' );
			$posts[] = (int) $res->get_data()['id'];
			asc_it_r38_assert_filtered( get_post_field( 'post_content', end( $posts ), 'raw' ), false, 'AI REST create' );

			// Updating an existing post is filtered too.
			$update = asc_it_r38_as(
				$admin,
				$uuid,
				static function () use ( $posts ) {
					$req = new WP_REST_Request( 'POST', '/wp/v2/posts/' . end( $posts ) );
					$req->set_body_params( array( 'content' => asc_it_r38_payload() ) );
					return asc_it_response( rest_do_request( $req ) );
				}
			);
			asc_assert_same( 200, $update->get_status(), 'AI REST update status' );
			asc_it_r38_assert_filtered( get_post_field( 'post_content', end( $posts ), 'raw' ), false, 'AI REST update' );

			if ( $expected_human ) {
				$human = asc_it_r38_as( $admin, null, $create );
				asc_assert_same( 201, $human->get_status(), 'cookie REST create status' );
				$posts[] = (int) $human->get_data()['id'];
				asc_it_r38_assert_filtered( get_post_field( 'post_content', end( $posts ), 'raw' ), true, 'cookie REST create' );
			}

			// The explicit filter gives AI clients the capability back.
			$allow = static function () {
				return true;
			};
			add_filter( 'ai_site_connector_allow_ai_unfiltered_html', $allow );
			try {
				$allowed = asc_it_r38_as(
					$admin,
					$uuid,
					static function () {
						return current_user_can( 'unfiltered_html' );
					}
				);
			} finally {
				remove_filter( 'ai_site_connector_allow_ai_unfiltered_html', $allow );
			}
			asc_assert_same( $expected_human, $allowed, 'filter restores unfiltered_html' );
		} finally {
			foreach ( $posts as $post ) {
				wp_delete_post( $post, true );
			}
			if ( is_multisite() ) {
				revoke_super_admin( $admin );
			}
			asc_it_delete_user( $admin );
		}
	}
);

asc_it(
	'unfiltered_html: an Administrator AI credential is kses-filtered on XML-RPC wp.newPost (R38SEC-01)',
	function () {
		if ( ! class_exists( 'IXR_Value' ) ) {
			require_once ABSPATH . WPINC . '/class-IXR.php';
		}
		if ( ! class_exists( 'wp_xmlrpc_server' ) ) {
			require_once ABSPATH . WPINC . '/class-wp-xmlrpc-server.php';
		}
		$admin = asc_it_user( 'administrator' );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		$login  = get_userdata( $admin )->user_login;
		$minted = WP_Application_Passwords::create_new_application_password(
			$admin,
			array(
				'name'   => 'asc-it-r38-xmlrpc',
				'app_id' => AI_Site_Connector_Permissions::PLUGIN_APP_ID,
			)
		);
		$prev   = get_current_user_id();
		$api    = static function () {
			return true;
		};
		$post   = 0;
		try {
			asc_assert( is_array( $minted ), 'could not mint an Application Password' );
			AI_Site_Connector_App_Password_Resolver::reset_cache();
			add_filter( 'application_password_is_api_request', $api );
			try {
				$server = new wp_xmlrpc_server();
				// Core's real login (wp_authenticate), as xmlrpc.php does: the
				// plugin learns the password from application_password_did_authenticate
				// before wp_set_current_user() runs kses_init().
				$post = $server->wp_newPost(
					array(
						1,
						$login,
						$minted[0],
						array(
							'post_title'   => 'ASC IT R38 XML-RPC',
							'post_content' => asc_it_r38_payload(),
							'post_status'  => 'draft',
						),
					)
				);
			} finally {
				remove_filter( 'application_password_is_api_request', $api );
				AI_Site_Connector_App_Password_Resolver::reset_cache();
				wp_set_current_user( $prev );
				kses_init();
			}
			asc_assert( is_numeric( $post ) && (int) $post > 0, 'wp.newPost failed: ' . wp_json_encode( $post ) );
			asc_it_r38_assert_filtered( get_post_field( 'post_content', (int) $post, 'raw' ), false, 'AI XML-RPC wp.newPost' );
		} finally {
			if ( is_numeric( $post ) && (int) $post > 0 ) {
				wp_delete_post( (int) $post, true );
			}
			if ( is_multisite() ) {
				revoke_super_admin( $admin );
			}
			asc_it_delete_user( $admin );
		}
	}
);

asc_it(
	'unfiltered_html: an Administrator AI credential is kses-filtered by the MCP wp_update_content tool (R38SEC-01)',
	function () {
		$admin = asc_it_user( 'administrator' );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		$uuid = wp_generate_uuid4();
		$post = asc_it_post(
			array(
				'post_author'  => $admin,
				'post_status'  => 'draft',
				'post_title'   => 'ASC IT R38 MCP',
				'post_content' => '<p>Before</p>',
			)
		);
		try {
			$res = asc_it_with_permissions(
				array( 'write_content' => true ),
				static function () use ( $admin, $uuid, $post ) {
					return asc_it_r38_as(
						$admin,
						$uuid,
						static function () use ( $post ) {
							return asc_it_mcp_call(
								'wp_update_content',
								array(
									'post_id' => $post,
									'changes' => array( 'content' => asc_it_r38_payload() ),
									'dry_run' => false,
								)
							);
						}
					);
				}
			);
			asc_assert_same( false, $res['is_error'], 'MCP update isError: ' . wp_json_encode( $res['data'] ) );
			asc_it_r38_assert_filtered( get_post_field( 'post_content', $post, 'raw' ), false, 'AI MCP wp_update_content' );
		} finally {
			wp_delete_post( $post, true );
			if ( is_multisite() ) {
				revoke_super_admin( $admin );
			}
			asc_it_delete_user( $admin );
		}
	}
);

asc_it(
	'unfiltered_html: an Administrator AI credential has no edit_css, so it cannot store custom CSS in global styles (R58SEC-02)',
	function () {
		$admin = asc_it_user( 'administrator' );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		$uuid = wp_generate_uuid4();
		$post = 0;
		$can  = static function () {
			return current_user_can( 'edit_css' );
		};
		try {
			$human = ! ( defined( 'DISALLOW_UNFILTERED_HTML' ) && DISALLOW_UNFILTERED_HTML );
			asc_assert_same( $human, asc_it_r38_as( $admin, null, $can ), 'cookie session edit_css' );
			asc_assert_same( false, asc_it_r38_as( $admin, $uuid, $can ), 'AI credential edit_css' );
			$opted_in = asc_it_with_filter(
				'ai_site_connector_allow_ai_unfiltered_html',
				'__return_true',
				static function () use ( $admin, $uuid, $can ) {
					return asc_it_r38_as( $admin, $uuid, $can );
				}
			);
			asc_assert_same( $human, $opted_in, 'filter restores edit_css' );

			// Custom CSS in global styles came with WordPress 6.2.
			if ( ! $human || version_compare( get_bloginfo( 'version' ), '6.2', '<' ) ) {
				return;
			}
			$post = wp_insert_post(
				array(
					'post_type'    => 'wp_global_styles',
					'post_status'  => 'publish',
					'post_title'   => 'ASC IT R58 styles',
					'post_name'    => 'asc-it-r58-styles',
					'post_content' => '{"version":2,"isGlobalStylesUserThemeJSON":true}',
				)
			);
			asc_assert( is_int( $post ) && $post > 0, 'global styles fixture' );
			$save = static function ( $as, array $params ) use ( $admin, $post ) {
				$res = asc_it_r38_as(
					$admin,
					$as,
					static function () use ( $post, $params ) {
						$req = new WP_REST_Request( 'POST', '/wp/v2/global-styles/' . $post );
						$req->set_body_params( $params );
						return asc_it_response( rest_do_request( $req ) );
					}
				);
				asc_assert_same( 200, $res->get_status(), 'global styles save status: ' . wp_json_encode( $res->get_data() ) );
				$config = json_decode( get_post_field( 'post_content', $post, 'raw' ), true );
				asc_assert( is_array( $config ), 'stored global styles are JSON' );
				return isset( $config['styles'] ) ? $config['styles'] : array();
			};
			$color = static function ( $text ) {
				return array( 'color' => array( 'text' => $text ) );
			};
			$css   = 'nav > a{color:red}';
			$evil  = 'body{display:none}';

			$styles = $save( $uuid, array( 'styles' => $color( '#111111' ) + array( 'css' => $evil ) ) );
			asc_assert( ! isset( $styles['css'] ), 'AI css dropped' );
			asc_assert_same( '#111111', $styles['color']['text'], 'AI color saved' );

			$styles = $save( null, array( 'styles' => $color( '#222222' ) + array( 'css' => $css ) ) );
			asc_assert_same( $css, $styles['css'], 'cookie session css saved' );

			$styles = $save( $uuid, array( 'styles' => $color( '#333333' ) + array( 'css' => $css ) ) );
			asc_assert_same( $css, isset( $styles['css'] ) ? $styles['css'] : null, 'stored css survives an AI color change' );
			asc_assert_same( '#333333', $styles['color']['text'], 'AI color change saved' );

			$styles = $save( $uuid, array( 'settings' => array( 'color' => array( 'custom' => false ) ) ) );
			asc_assert_same( $css, isset( $styles['css'] ) ? $styles['css'] : null, 'stored css survives an AI settings change' );

			$styles = $save( $uuid, array( 'styles' => $color( '#444444' ) + array( 'css' => $evil ) ) );
			asc_assert( ! isset( $styles['css'] ), 'AI replacement css dropped' );
		} finally {
			if ( $post ) {
				wp_delete_post( $post, true );
			}
			if ( is_multisite() ) {
				revoke_super_admin( $admin );
			}
			asc_it_delete_user( $admin );
		}
	}
);
