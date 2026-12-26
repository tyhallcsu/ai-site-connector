<?php
/**
 * R38SEC-01 review: an AI client on an Administrator that changes only a
 * post's title through core's REST posts route must not destroy markup a
 * human admin stored in the post's content (an embed iframe). Core's
 * wp_update_post() re-saves the whole content through content_save_pre,
 * so with kses on for the AI client the untouched content is filtered and
 * the admin's embed is silently deleted.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'unfiltered_html review: an AI credential title-only REST update keeps the admin-authored content (R38SEC-01)',
	function () {
		$admin   = asc_it_user( 'administrator' );
		$uuid    = wp_generate_uuid4();
		$content = '<p>Intro</p><iframe src="https://www.youtube.com/embed/TEST_FAKE_VIDEO" width="560" height="315"></iframe>';
		$post    = 0;
		try {
			// A human admin (cookie session, unfiltered_html) stores the embed.
			$post = asc_it_r38_as(
				$admin,
				null,
				static function () use ( $content ) {
					return wp_insert_post(
						wp_slash(
							array(
								'post_title'   => 'ASC IT R38 review',
								'post_content' => $content,
								'post_status'  => 'draft',
							)
						)
					);
				}
			);
			asc_assert( false !== strpos( get_post_field( 'post_content', $post, 'raw' ), '<iframe' ), 'admin embed stored' );

			// The AI client renames the post and sends nothing else.
			$res = asc_it_r38_as(
				$admin,
				$uuid,
				static function () use ( $post ) {
					$req = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $post );
					$req->set_body_params( array( 'title' => 'ASC IT R38 review renamed' ) );
					return asc_it_response( rest_do_request( $req ) );
				}
			);
			asc_assert_same( 200, $res->get_status(), 'AI REST title update status' );
			asc_assert_same( 'ASC IT R38 review renamed', get_post_field( 'post_title', $post, 'raw' ), 'title changed' );
			asc_assert_same( $content, get_post_field( 'post_content', $post, 'raw' ), 'content the AI client did not send is unchanged' );
		} finally {
			if ( $post ) {
				wp_delete_post( $post, true );
			}
			asc_it_delete_user( $admin );
		}
	}
);

asc_it(
	'unfiltered_html review: an AI credential wp_edit_block on one paragraph keeps the admin Custom HTML block elsewhere (R38SEC-01)',
	function () {
		$admin   = asc_it_user( 'administrator' );
		$uuid    = wp_generate_uuid4();
		$embed   = "<!-- wp:html -->\n<iframe src=\"https://www.youtube.com/embed/TEST_FAKE_VIDEO\" width=\"560\" height=\"315\"></iframe>\n<!-- /wp:html -->";
		$para    = "<!-- wp:paragraph -->\n<p>Old text</p>\n<!-- /wp:paragraph -->";
		$content = $embed . "\n\n" . $para;
		$post    = 0;
		try {
			// A human admin (cookie session, unfiltered_html) stores the page.
			$post = asc_it_r38_as(
				$admin,
				null,
				static function () use ( $content ) {
					return wp_insert_post(
						wp_slash(
							array(
								'post_title'   => 'ASC IT R38 block review',
								'post_content' => $content,
								'post_status'  => 'draft',
							)
						)
					);
				}
			);
			asc_assert( false !== strpos( get_post_field( 'post_content', $post, 'raw' ), '<iframe' ), 'admin embed stored' );

			// The AI client replaces only the paragraph block (path "1").
			$res = asc_it_with_permissions(
				array(
					'read_content'  => true,
					'write_content' => true,
				),
				static function () use ( $admin, $uuid, $post ) {
					return asc_it_r38_as(
						$admin,
						$uuid,
						static function () use ( $post ) {
							return asc_it_mcp_call(
								'wp_edit_block',
								array(
									'post_id' => $post,
									'path'    => '1',
									'block'   => "<!-- wp:paragraph -->\n<p>New text</p>\n<!-- /wp:paragraph -->",
									'dry_run' => false,
								)
							);
						}
					);
				}
			);
			$stored = get_post_field( 'post_content', $post, 'raw' );
			asc_assert_same( false, $res['is_error'], 'wp_edit_block isError: ' . wp_json_encode( $res['data'] ) );
			asc_assert( false !== strpos( $stored, 'New text' ), 'paragraph replaced: ' . wp_json_encode( $res['data'] ) . ' stored=' . $stored );
			asc_assert( false !== strpos( $stored, '<iframe src="https://www.youtube.com/embed/TEST_FAKE_VIDEO"' ), 'admin Custom HTML block the AI client did not touch is kept: ' . $stored );
		} finally {
			if ( $post ) {
				wp_delete_post( $post, true );
			}
			asc_it_delete_user( $admin );
		}
	}
);

asc_it(
	'unfiltered_html review: an AI credential title-only media update keeps the admin caption and description markup (R40QA-01, R40SEC-01)',
	function () {
		$admin       = asc_it_user( 'administrator' );
		$uuid        = wp_generate_uuid4();
		$description = '<p>Desc</p><iframe src="https://www.youtube.com/embed/TEST_FAKE_VIDEO" width="560" height="315"></iframe>';
		$caption     = 'Caption <iframe src="https://www.youtube.com/embed/TEST_FAKE_VIDEO"></iframe>';
		$att         = 0;
		try {
			// A human admin (cookie session, unfiltered_html) stores the
			// attachment. Core runs wp_insert_attachment_data, not
			// wp_insert_post_data, for it.
			$att = asc_it_r38_as(
				$admin,
				null,
				static function () use ( $description, $caption ) {
					return wp_insert_attachment(
						wp_slash(
							array(
								'post_title'     => 'ASC IT R40 media',
								'post_content'   => $description,
								'post_excerpt'   => $caption,
								'post_mime_type' => 'image/jpeg',
								'post_status'    => 'inherit',
							)
						),
						'asc-it-r40-media.jpg'
					);
				}
			);
			asc_assert( is_int( $att ) && $att > 0, 'attachment stored' );
			asc_assert_same( $description, get_post_field( 'post_content', $att, 'raw' ), 'admin description stored' );
			asc_assert_same( $caption, get_post_field( 'post_excerpt', $att, 'raw' ), 'admin caption stored' );

			// The AI client renames it through the connector's media tool.
			$res = asc_it_with_permissions(
				array(
					'read_content' => true,
					'upload_media' => true,
				),
				static function () use ( $admin, $uuid, $att ) {
					return asc_it_r38_as(
						$admin,
						$uuid,
						static function () use ( $att ) {
							return asc_it_mcp_call(
								'wp_update_media_metadata',
								array(
									'attachment_id' => $att,
									'title'         => 'ASC IT R40 media renamed',
									'dry_run'       => false,
								)
							);
						}
					);
				}
			);
			asc_assert_same( false, $res['is_error'], 'wp_update_media_metadata isError: ' . wp_json_encode( $res['data'] ) );
			asc_assert_same( 'ASC IT R40 media renamed', get_post_field( 'post_title', $att, 'raw' ), 'title changed: ' . wp_json_encode( $res['data'] ) );
			asc_assert_same( $description, get_post_field( 'post_content', $att, 'raw' ), 'description the AI client did not send is unchanged' );
			asc_assert_same( $caption, get_post_field( 'post_excerpt', $att, 'raw' ), 'caption the AI client did not send is unchanged' );

			// Core's media route takes the same wp_update_post() path.
			$rest = asc_it_r38_as(
				$admin,
				$uuid,
				static function () use ( $att ) {
					$req = new WP_REST_Request( 'POST', '/wp/v2/media/' . $att );
					$req->set_body_params( array( 'title' => 'ASC IT R40 media REST' ) );
					return asc_it_response( rest_do_request( $req ) );
				}
			);
			asc_assert_same( 200, $rest->get_status(), 'AI REST media title update status' );
			asc_assert_same( 'ASC IT R40 media REST', get_post_field( 'post_title', $att, 'raw' ), 'REST title changed' );
			asc_assert_same( $description, get_post_field( 'post_content', $att, 'raw' ), 'REST: description unchanged' );
			asc_assert_same( $caption, get_post_field( 'post_excerpt', $att, 'raw' ), 'REST: caption unchanged' );
		} finally {
			if ( $att ) {
				wp_delete_attachment( $att, true );
			}
			asc_it_delete_user( $admin );
		}
	}
);

asc_it(
	'unfiltered_html review: the revision core saves for an AI credential title-only update keeps the admin markup (R42QA-01)',
	function () {
		$admin   = asc_it_user( 'administrator' );
		$uuid    = wp_generate_uuid4();
		$content = '<p>Intro</p><iframe src="https://www.youtube.com/embed/TEST_FAKE_VIDEO" width="560" height="315"></iframe><script>window.ascItR42 = 1;</script>';
		$post    = 0;
		try {
			// A human admin (cookie session, unfiltered_html) stores the markup.
			$post = asc_it_r38_as(
				$admin,
				null,
				static function () use ( $content ) {
					return wp_insert_post(
						wp_slash(
							array(
								'post_title'   => 'ASC IT R42 revision',
								'post_content' => $content,
								'post_status'  => 'draft',
							)
						)
					);
				}
			);
			asc_assert_same( $content, get_post_field( 'post_content', $post, 'raw' ), 'admin markup stored' );

			// The AI client renames the post; core then saves a revision.
			$res = asc_it_r38_as(
				$admin,
				$uuid,
				static function () use ( $post ) {
					$req = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $post );
					$req->set_body_params( array( 'title' => 'ASC IT R42 revision renamed' ) );
					return asc_it_response( rest_do_request( $req ) );
				}
			);
			asc_assert_same( 200, $res->get_status(), 'AI REST title update status' );
			asc_assert_same( $content, get_post_field( 'post_content', $post, 'raw' ), 'post content unchanged' );

			$revisions = wp_get_post_revisions(
				$post,
				array(
					'orderby' => 'ID',
					'order'   => 'DESC',
				)
			);
			asc_assert( ! empty( $revisions ), 'core saved a revision for the AI update' );
			$latest = reset( $revisions );
			asc_assert_same( 'ASC IT R42 revision renamed', $latest->post_title, 'revision has the new title' );
			asc_assert_same( $content, $latest->post_content, 'revision keeps the admin iframe and script the AI client did not send' );
		} finally {
			if ( $post ) {
				wp_delete_post( $post, true );
			}
			asc_it_delete_user( $admin );
		}
	}
);
