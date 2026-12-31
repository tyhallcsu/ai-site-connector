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

/**
 * Per-block custom CSS (the style.css block attribute) came with WordPress
 * 7.0: core strips it on save for a user without edit_css.
 *
 * @param string $css  CSS, or '' for none.
 * @param string $text Paragraph text.
 * @return string Serialized paragraph block.
 */
function asc_it_r58_block( $css, $text ) {
	$attrs = '' === $css ? '' : wp_json_encode( array( 'style' => array( 'css' => $css ) ) ) . ' ';
	return '<!-- wp:paragraph ' . $attrs . '--><p>' . $text . '</p><!-- /wp:paragraph -->';
}

/**
 * Store $old as a human admin, save $new over it through core REST as an AI
 * client on that admin, and return the stored content.
 *
 * @param string $old  Stored content.
 * @param string $new  Content the AI client submits.
 * @param bool   $late Recognise the AI client only after its user was set.
 * @return string Raw post_content after the AI save.
 */
function asc_it_r58_ai_save( $old, $new, $late = false ) {
	$admin = asc_it_user( 'administrator' );
	if ( is_multisite() ) {
		grant_super_admin( $admin );
	}
	$uuid = wp_generate_uuid4();
	$post = 0;
	try {
		$post = asc_it_r38_as(
			$admin,
			null,
			static function () use ( $old, $admin ) {
				return wp_insert_post(
					wp_slash(
						array(
							'post_author'  => $admin,
							'post_status'  => 'publish',
							'post_title'   => 'ASC IT R58 block css',
							'post_content' => $old,
						)
					)
				);
			}
		);
		asc_assert_same( $old, get_post_field( 'post_content', $post, 'raw' ), 'fixture stored as written' );
		$res = asc_it_r38_as(
			$admin,
			$late ? null : $uuid,
			static function () use ( $admin, $uuid, $post, $new, $late ) {
				if ( $late ) {
					AI_Site_Connector_App_Password_Resolver::capture_uuid(
						get_userdata( $admin ),
						array(
							'uuid'   => $uuid,
							'app_id' => AI_Site_Connector_Permissions::PLUGIN_APP_ID,
						)
					);
				}
				$req = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $post );
				$req->set_body_params( array( 'content' => $new ) );
				return asc_it_response( rest_do_request( $req ) );
			}
		);
		asc_assert_same( 200, $res->get_status(), 'AI save status' );
		return (string) get_post_field( 'post_content', $post, 'raw' );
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

/**
 * Does this WordPress strip block custom CSS, and may admins store it?
 *
 * @return bool
 */
function asc_it_r58_has_block_css() {
	return function_exists( 'wp_strip_custom_css_from_blocks' ) && ! ( defined( 'DISALLOW_UNFILTERED_HTML' ) && DISALLOW_UNFILTERED_HTML );
}

asc_it(
	'block css D1: an AI edit of one block keeps the custom CSS of a block it did not change (R58SEC-02)',
	function () {
		if ( ! asc_it_r58_has_block_css() ) {
			return;
		}
		$styled = asc_it_r58_block( 'color:red', 'Human block' );
		$saved  = asc_it_r58_ai_save( $styled . asc_it_r58_block( '', 'Before' ), $styled . asc_it_r58_block( '', 'After' ) );
		asc_assert( false !== strpos( $saved, 'After' ), 'AI edit saved: ' . $saved );
		asc_assert( false !== strpos( $saved, 'color:red' ), 'unchanged block keeps its css: ' . $saved );
	}
);

asc_it(
	'block css D2: an AI client cannot add block custom CSS to a post that stores a script block (R58SEC-02)',
	function () {
		if ( ! asc_it_r58_has_block_css() ) {
			return;
		}
		$script = '<!-- wp:html --><script>var a=1;</script><!-- /wp:html -->';
		// Control: with nothing for kses to strip, core drops the css.
		$clean = asc_it_r58_ai_save( asc_it_r58_block( '', 'Before' ), asc_it_r58_block( 'display:none', 'After' ) );
		asc_assert( false === strpos( $clean, 'display:none' ), 'control: css stripped: ' . $clean );
		$saved = asc_it_r58_ai_save( $script . asc_it_r58_block( '', 'Before' ), $script . asc_it_r58_block( 'display:none', 'After' ) );
		asc_assert( false !== strpos( $saved, 'After' ), 'AI edit saved: ' . $saved );
		asc_assert( false === strpos( $saved, 'display:none' ), 'AI css stripped: ' . $saved );
	}
);

asc_it(
	'block css D3: an AI client cannot add block custom CSS to a classic post that stores a script (R58SEC-02)',
	function () {
		if ( ! asc_it_r58_has_block_css() ) {
			return;
		}
		$script = '<script>var a=1;</script>';
		$saved  = asc_it_r58_ai_save( '<p>Before</p>' . $script, $script . asc_it_r58_block( 'display:none', 'After' ) );
		asc_assert( false !== strpos( $saved, 'After' ), 'AI edit saved: ' . $saved );
		asc_assert( false === strpos( $saved, 'display:none' ), 'AI css stripped: ' . $saved );
	}
);

asc_it(
	'block css D4: an AI client recognised only after its user was set cannot store block custom CSS (R58SEC-02)',
	function () {
		if ( ! asc_it_r58_has_block_css() ) {
			return;
		}
		$saved = asc_it_r58_ai_save( asc_it_r58_block( '', 'Before' ), asc_it_r58_block( 'display:none', 'After' ) . '<p onclick="alert(1)">x</p>', true );
		asc_assert( false === strpos( $saved, 'onclick' ), 'kses refreshed before dispatch: ' . $saved );
		asc_assert( false === strpos( $saved, 'display:none' ), 'AI css stripped: ' . $saved );
	}
);

asc_it(
	'block css: custom CSS an AI edit left alone survives in changed, nested and escaped forms, and is never added or copied (R58SEC-02)',
	function () {
		if ( ! asc_it_r58_has_block_css() ) {
			return;
		}
		$red = asc_it_r58_block( 'color:red', 'Human' );

		// Only the text of the styled block changed.
		asc_assert_same( asc_it_r58_block( 'color:red', 'After' ), asc_it_r58_ai_save( $red, asc_it_r58_block( 'color:red', 'After' ) ), 'text edit keeps the css' );
		// CSS with characters kses escapes.
		$nested = '&:hover > a{color:red}';
		asc_assert_same( asc_it_r58_css( $nested, 'After' ), asc_it_r58_ai_save( asc_it_r58_css( $nested, 'Before' ), asc_it_r58_css( $nested, 'After' ) ), 'text edit keeps css with & and >' );
		// A styled container around the edited block.
		$group = static function ( $css, $inner ) {
			return '<!-- wp:group {"style":{"css":"' . $css . '"}} --><div class="wp-block-group">' . $inner . '</div><!-- /wp:group -->';
		};
		asc_assert_same(
			$group( 'color:red', asc_it_r58_block( '', 'After' ) ),
			asc_it_r58_ai_save( $group( 'color:red', asc_it_r58_block( '', 'Before' ) ), $group( 'color:red', asc_it_r58_block( '', 'After' ) ) ),
			'container css survives an edit inside it'
		);
		// Added css inside a kept container, next to a stored script.
		$script = '<!-- wp:html --><script>var a=1;</script><!-- /wp:html -->';
		$saved  = asc_it_r58_ai_save( $group( 'color:red', $script . asc_it_r58_block( '', 'Before' ) ), $group( 'color:red', $script . asc_it_r58_block( 'display:none', 'After' ) ) );
		asc_assert( false !== strpos( $saved, 'color:red' ) && false !== strpos( $saved, '<script>' ), 'container css and script kept: ' . $saved );
		asc_assert( false === strpos( $saved, 'display:none' ), 'nested AI css stripped: ' . $saved );
		// Changed css is dropped, other styles stay.
		$saved = asc_it_r58_ai_save( $red, '<!-- wp:paragraph {"style":{"css":"display:none","color":{"text":"#111111"}}} --><p>After</p><!-- /wp:paragraph -->' );
		asc_assert( false === strpos( $saved, '"css"' ) && false !== strpos( $saved, '#111111' ), 'changed css stripped, color kept: ' . $saved );
		// A copy ahead of the original does not take its css.
		$saved = asc_it_r58_ai_save( $red, asc_it_r58_block( 'color:red', 'Copy' ) . $red );
		asc_assert_same( '<!-- wp:paragraph --><p>Copy</p><!-- /wp:paragraph -->' . $red, $saved, 'only the original keeps its css' );
		// CSS under a state or breakpoint.
		$saved = asc_it_r58_ai_save( $red, '<!-- wp:paragraph {"style":{"@mobile":{":hover":{"css":"display:none"}}}} --><p>After</p><!-- /wp:paragraph -->' );
		asc_assert( false === strpos( $saved, 'display:none' ), 'nested css stripped: ' . $saved );
	}
);

/**
 * A paragraph with custom CSS, written the way serialize_blocks() writes it.
 *
 * @param string $css  CSS.
 * @param string $text Paragraph text.
 * @return string
 */
function asc_it_r58_css( $css, $text ) {
	return get_comment_delimited_block_content( 'core/paragraph', array( 'style' => array( 'css' => $css ) ), '<p>' . $text . '</p>' );
}

asc_it(
	'block css: an AI client stores none in new posts, patterns, template parts or block widgets, and stored CSS survives its tool, batch and widget edits (R58SEC-02)',
	function () {
		if ( ! asc_it_r58_has_block_css() ) {
			return;
		}
		$admin = asc_it_user( 'administrator' );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		$uuid   = wp_generate_uuid4();
		$posts  = array();
		$evil   = asc_it_r58_block( 'display:none', 'New' );
		$red    = asc_it_r58_block( 'color:red', 'Human' );
		$insert = static function ( $as, $content, $type = 'post', $update = 0 ) use ( $admin, &$posts ) {
			$id = asc_it_r38_as(
				$admin,
				$as,
				static function () use ( $content, $type, $update ) {
					$args = array( 'post_type' => $type, 'post_status' => 'publish', 'post_title' => 'ASC IT R58', 'post_content' => $content );
					return $update ? wp_update_post( wp_slash( array( 'ID' => $update ) + $args ) ) : wp_insert_post( wp_slash( $args ) );
				}
			);
			if ( ! $update ) {
				$posts[] = $id;
			}
			return (string) get_post_field( 'post_content', $id, 'raw' );
		};
		try {
			foreach ( array( 'post', 'wp_block', 'wp_template_part', 'wp_navigation' ) as $type ) {
				asc_assert( false === strpos( $insert( $uuid, $evil, $type ), 'display:none' ), 'new ' . $type . ': css stripped' );
				asc_assert( false !== strpos( $insert( null, $evil, $type ), 'display:none' ), 'new ' . $type . ' by a human keeps css' );
				asc_assert_same( $red, $insert( null, $red, $type ), $type . ' fixture' );
				asc_assert_same( $red . asc_it_r58_block( '', 'x' ), $insert( $uuid, $red . asc_it_r58_block( '', 'x' ), $type, end( $posts ) ), $type . ' edit keeps the css' );
			}
			// Delimiter spellings core only normalizes while it saves.
			foreach ( array( '<!--  wp:paragraph {"style":{"css":"display:none"}} --><p>x</p><!--  /wp:paragraph -->', '<!-- wp:paragraph {"style":{"css":"display:none"}} ---><p>x</p><!-- /wp:paragraph -->' ) as $odd ) {
				foreach ( parse_blocks( $insert( $uuid, $odd ) ) as $block ) {
					asc_assert( empty( $block['attrs']['style']['css'] ), 'no css after normalization' );
				}
			}
			// First edit of a template part that ships in the theme.
			$file          = new WP_Block_Template();
			$file->content = $red . asc_it_r58_block( '', 'Before' );
			$part          = asc_it_with_filter(
				'pre_get_block_file_template',
				static function () use ( $file ) {
					return $file;
				},
				static function () use ( $insert, $uuid, $red, $evil ) {
					return $insert( $uuid, $red . $evil, 'wp_template_part' );
				}
			);
			asc_assert_same( $red . '<!-- wp:paragraph --><p>New</p><!-- /wp:paragraph -->', $part, 'only the css in the theme file is kept' );

			// The site owner's opt-in.
			$opted = asc_it_with_filter(
				'ai_site_connector_allow_ai_unfiltered_html',
				'__return_true',
				static function () use ( $insert, $uuid, $evil ) {
					return $insert( $uuid, $evil );
				}
			);
			asc_assert_same( $evil, $opted, 'opted-in client keeps css' );

			// The connector's own content tool, with its revision row.
			$insert( null, $red . asc_it_r58_block( '', 'Before' ) );
			$id    = end( $posts );
			$saved = asc_it_r38_as(
				$admin,
				$uuid,
				static function () use ( $id, $red, $evil ) {
					$res = asc_it_with_permissions(
						array( 'write_content' => true ),
						static function () use ( $id, $red, $evil ) {
							return AI_Site_Connector_Content_Update::update( $id, array( 'content' => $red . $evil ), array( 'dry_run' => false ) );
						}
					);
					asc_assert( ! is_wp_error( $res ), 'tool save: ' . ( is_wp_error( $res ) ? $res->get_error_message() : '' ) );
					return (string) get_post_field( 'post_content', $id, 'raw' );
				}
			);
			asc_assert_same( $red . '<!-- wp:paragraph --><p>New</p><!-- /wp:paragraph -->', $saved, 'tool edit' );
			$revisions = wp_get_post_revisions( $id );
			asc_assert_same( $saved, $revisions ? reset( $revisions )->post_content : null, 'revision matches the post' );

			// Core batch requests.
			asc_it_r38_as(
				$admin,
				$uuid,
				static function () use ( $id, $red, $evil ) {
					$req = new WP_REST_Request( 'POST', '/batch/v1' );
					$req->set_body_params( array( 'requests' => array( array( 'path' => '/wp/v2/posts/' . $id, 'body' => array( 'content' => $evil . $red ) ) ) ) );
					asc_assert_same( 207, asc_it_response( rest_do_request( $req ) )->get_status(), 'batch status' );
				}
			);
			asc_assert_same( '<!-- wp:paragraph --><p>New</p><!-- /wp:paragraph -->' . $red, get_post_field( 'post_content', $id, 'raw' ), 'batch edit' );

			// Block widgets.
			$widget = new WP_Widget_Block();
			$save   = static function ( $as, $content, $old ) use ( $admin, $widget ) {
				return asc_it_r38_as(
					$admin,
					$as,
					static function () use ( $content, $old, $widget ) {
						$new      = array( 'content' => $content );
						$old      = array( 'content' => $old );
						$instance = $widget->update( $new, $old );
						return apply_filters( 'widget_update_callback', $instance, $new, $old, $widget )['content'];
					}
				);
			};
			asc_assert_same( $evil, $save( null, $evil, '' ), 'human widget css' );
			asc_assert( false === strpos( $save( $uuid, $evil, '' ), 'display:none' ), 'AI widget css stripped' );
			asc_assert_same( $red . asc_it_r58_block( '', 'x' ), $save( $uuid, $red . asc_it_r58_block( '', 'x' ), $red ), 'stored widget css kept' );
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

/**
 * Store $old as a human admin, send $new through the connector's content
 * tool as an AI client on that admin, and check that the tool applied it.
 *
 * @param string $old   Stored content.
 * @param string $new   Content the AI client submits.
 * @param string $label Case name.
 * @return string Raw post_content after the tool ran.
 */
function asc_it_r58_tool_save( $old, $new, $label ) {
	$admin = asc_it_user( 'administrator' );
	if ( is_multisite() ) {
		grant_super_admin( $admin );
	}
	$post = 0;
	try {
		$post = asc_it_r38_as(
			$admin,
			null,
			static function () use ( $old ) {
				return wp_insert_post( wp_slash( array( 'post_status' => 'publish', 'post_title' => 'ASC IT R58 tool', 'post_content' => $old ) ) );
			}
		);
		asc_assert_same( $old, get_post_field( 'post_content', $post, 'raw' ), $label . ': fixture stored as written' );
		return asc_it_r38_as(
			$admin,
			wp_generate_uuid4(),
			static function () use ( $post, $old, $new, $label ) {
				$res = asc_it_with_permissions(
					array( 'write_content' => true ),
					static function () use ( $post, $new ) {
						return AI_Site_Connector_Content_Update::update( $post, array( 'content' => $new ), array( 'dry_run' => false ) );
					}
				);
				asc_assert( is_array( $res ) && ! empty( $res['applied'] ), $label . ': tool applied its own plan: ' . ( is_wp_error( $res ) ? $res->get_error_message() : wp_json_encode( $res ) ) );
				$saved = (string) get_post_field( 'post_content', $post, 'raw' );
				asc_assert_same( $saved, AI_Site_Connector_Permissions::filter_content_for_ai( $old, $saved, wp_unslash( sanitize_post_field( 'post_content', wp_slash( $saved ), $post, 'db' ) ) ), $label . ': saving the result again changes nothing' );
				return $saved;
			}
		);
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

asc_it(
	'block css r1 D1: the content tool applies a copy of a block with custom CSS and an iframe, without the copied CSS (R58SEC-02)',
	function () {
		if ( ! asc_it_r58_has_block_css() ) {
			return;
		}
		$iframe = '<iframe src="https://example.test/map"></iframe>';
		$group  = static function ( $style, $inner ) {
			return get_comment_delimited_block_content( 'core/group', $style ? array( 'style' => $style ) : array(), '<div class="wp-block-group">' . $inner . '</div>' );
		};
		$html   = '<!-- wp:html -->' . $iframe . '<!-- /wp:html -->';
		$color  = array( 'color' => array( 'text' => '#111111' ) );
		$css    = array( 'css' => 'color:red' );
		$cases  = array(
			'iframe in the block itself'    => array( $group( $css, $iframe ), $group( array(), $iframe ) ),
			'iframe in an inner block'      => array( $group( $css, $html ), $group( array(), $html ) ),
			'css on an inner block'         => array( $group( array(), $group( $css, $iframe ) ), $group( array(), $group( array(), $iframe ) ) ),
			'css that kses escapes'         => array( $group( array( 'css' => '&:hover > a{color:red}' ), $iframe ), $group( array(), $iframe ) ),
			'css under a state, and colors' => array( $group( array( '@mobile' => $css ) + $color, $iframe ), $group( $color, $iframe ) ),
		);
		foreach ( $cases as $label => $case ) {
			list( $old, $copy ) = $case;
			asc_assert_same( $old . $copy, asc_it_r58_tool_save( $old, $old . $old, $label ), $label . ': the copy keeps its iframe, not its css' );
		}
		// A copy whose css was replaced gets neither that css nor new markup.
		$old   = $group( $css, $iframe );
		$saved = asc_it_r58_tool_save( $old, $old . $group( array( 'css' => 'display:none' ), $iframe . '<script>x</script>' ), 'changed copy' );
		asc_assert( false === strpos( $saved, 'display:none' ) && false === strpos( $saved, '<script>' ) && 1 === substr_count( $saved, '<iframe' ), 'changed copy is filtered: ' . $saved );
	}
);

asc_it(
	'unfiltered_html: the content tool applies an edit that one filter pass does not settle (R58SEC-02)',
	function () {
		if ( defined( 'DISALLOW_UNFILTERED_HTML' ) && DISALLOW_UNFILTERED_HTML ) {
			return;
		}
		$iframe = '<!-- wp:html --><iframe src="https://example.test/map"></iframe><!-- /wp:html -->';
		// kses empties the new block; the next pass writes it self-closing.
		$saved = asc_it_r58_tool_save( $iframe, $iframe . '<!-- wp:html --><iframe src="https://example.test/new"></iframe><!-- /wp:html -->', 'emptied block' );
		asc_assert( 0 === strpos( $saved, $iframe ) && false === strpos( $saved, '/new' ), 'stored iframe kept, new one stripped: ' . $saved );
		// Content kses leaves alone, which the save still rebuilds.
		$saved = asc_it_r58_tool_save( $iframe, '<!-- wp:html --><!-- /wp:html -->', 'empty block' );
		asc_assert( false === strpos( $saved, '<iframe' ), 'iframe removed: ' . $saved );
	}
);
