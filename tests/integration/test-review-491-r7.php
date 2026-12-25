<?php
/**
 * Review of PR #491, round 7 (R33SEC-01): core's templates controller adds
 * author and author_text independently per _fields, so
 * GET /wp/v2/templates?_fields=id,author_text (and template-parts, list
 * and single item) gave an AI credential another admin's login name as
 * author_text, the round 6 fix reading the creator from author only.
 *
 * @package AI_Site_Connector_Tests
 */

/**
 * GET $route as $user_id, through the AI credential $uuid.
 *
 * @param int    $user_id User.
 * @param string $uuid    Application Password UUID.
 * @param string $route   Route.
 * @param array  $params  Query params.
 * @return WP_REST_Response
 */
function asc_it_r491r7_get( $user_id, $uuid, $route, array $params ) {
	AI_Site_Connector_App_Password_Resolver::reset_cache();
	AI_Site_Connector_App_Password_Resolver::capture_uuid(
		get_userdata( $user_id ),
		array(
			'uuid'   => $uuid,
			'app_id' => AI_Site_Connector_Permissions::PLUGIN_APP_ID,
		)
	);
	try {
		return asc_it_as_user(
			$user_id,
			static function () use ( $route, $params ) {
				$req = new WP_REST_Request( 'GET', $route );
				$req->set_query_params( $params );
				return asc_it_response( rest_do_request( $req ) );
			}
		);
	} finally {
		AI_Site_Connector_App_Password_Resolver::reset_cache();
	}
}

asc_it(
	'review 491 r7: core templates and template-parts give an AI credential no author_text that is a non-author\'s login, with or without author in _fields (R33SEC-01)',
	function () {
		if ( ! class_exists( 'WP_REST_Templates_Controller' ) || ! function_exists( 'get_block_template' ) || version_compare( get_bloginfo( 'version' ), '6.5', '<' ) ) {
			return; // No author_text before WordPress 6.5.
		}
		$admin  = asc_it_user( 'administrator' );
		$suffix = strtolower( wp_generate_password( 6, false, false ) );
		$login  = 'ascitr491tpl' . $suffix;
		// Another administrator: display name is core's default (the login), no published posts.
		$target = wp_insert_user(
			array(
				'user_login' => $login,
				'user_pass'  => wp_generate_password( 24 ),
				'user_email' => 'asc-it-r491-tpl-' . $suffix . '@example.test',
				'role'       => 'administrator',
			)
		);
		asc_assert( is_int( $target ), 'could not create target user' );
		$theme = get_stylesheet();
		$posts = array();
		$types = array(
			'wp_template'      => '/wp/v2/templates',
			'wp_template_part' => '/wp/v2/template-parts',
		);
		foreach ( $types as $type => $route ) {
			$post = wp_insert_post(
				array(
					'post_type'    => $type,
					'post_name'    => 'asc-it-r491-' . $suffix,
					'post_title'   => 'ASC IT R491 ' . $type,
					// A draft: a published template is a published post of a
					// show_in_rest type, which makes its creator a public
					// author whose name core's users route already shows.
					'post_status'  => 'draft',
					'post_author'  => $target,
					'post_content' => '<!-- wp:paragraph --><p>ASC IT</p><!-- /wp:paragraph -->',
				)
			);
			asc_assert( is_int( $post ) && $post > 0, "could not create {$type}" );
			$posts[] = $post;
			wp_set_post_terms( $post, array( $theme ), 'wp_theme' );
			if ( 'wp_template_part' === $type ) {
				wp_set_post_terms( $post, array( 'uncategorized' ), 'wp_template_part_area' );
			}
		}
		$minted = WP_Application_Passwords::create_new_application_password(
			$admin,
			array(
				'name'   => 'asc-it-r491-templates',
				'app_id' => AI_Site_Connector_Permissions::PLUGIN_APP_ID,
			)
		);
		try {
			asc_assert( ! AI_Site_Connector_Permissions::is_public_author( $target ), 'target is not a public author' );
			asc_assert( is_array( $minted ) && isset( $minted[1]['uuid'] ), 'could not mint an Application Password' );
			$uuid = $minted[1]['uuid'];
			$id   = $theme . '//asc-it-r491-' . $suffix;
			foreach ( $types as $type => $route ) {
				// Baseline: core does give this login as author_text.
				$baseline = asc_it_as_user(
					$admin,
					static function () use ( $route, $id ) {
						$req = new WP_REST_Request( 'GET', $route . '/' . $id );
						$req->set_query_params( array( '_fields' => 'id,author_text' ) );
						return asc_it_response( rest_do_request( $req ) );
					}
				);
				asc_assert_same( 200, $baseline->get_status(), "cookie GET {$route}/<id>: " . wp_json_encode( $baseline->get_data() ) );
				asc_assert_same( $login, $baseline->get_data()['author_text'] ?? null, "baseline: core gives the creator's login as author_text on {$route}" );
				foreach ( array( 'id,author_text', 'author_text', 'id,author,author_text', '' ) as $fields ) {
					$params = '' === $fields ? array() : array( '_fields' => $fields );
					$one    = asc_it_r491r7_get( $admin, $uuid, $route . '/' . $id, $params );
					asc_assert_same( 200, $one->get_status(), "AI GET {$route}/<id>?_fields={$fields}: " . wp_json_encode( $one->get_data() ) );
					asc_assert( false === stripos( wp_json_encode( $one->get_data() ), $login ), "AI GET {$route}/<id>?_fields={$fields} leaked a non-author login as author_text: " . wp_json_encode( $one->get_data() ) );
					$list = asc_it_r491r7_get( $admin, $uuid, $route, $params );
					asc_assert_same( 200, $list->get_status(), "AI GET {$route}?_fields={$fields}: " . wp_json_encode( $list->get_data() ) );
					asc_assert( false === stripos( wp_json_encode( $list->get_data() ), $login ), "AI GET {$route}?_fields={$fields} leaked a non-author login as author_text" );
				}
			}
		} finally {
			AI_Site_Connector_App_Password_Resolver::reset_cache();
			if ( is_array( $minted ) && isset( $minted[1]['uuid'] ) ) {
				WP_Application_Passwords::delete_application_password( $admin, $minted[1]['uuid'] );
			}
			foreach ( $posts as $post ) {
				wp_delete_post( $post, true );
			}
			asc_it_delete_user( $target );
			asc_it_delete_user( $admin );
		}
	}
);
