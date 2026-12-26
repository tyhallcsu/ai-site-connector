<?php
/**
 * R38SEC-01 review round 4 (D4, D5): classic (non-block) posts. A human
 * admin stores an embed iframe in a classic post; an AI client on an
 * Administrator then makes a partial edit. Markup the AI client did not
 * touch must survive (D4: wp_search_replace_content of one word; D5: a
 * title-only wp_update_content must not be refused because untouched
 * content would be filtered), while markup the AI client adds is still
 * stripped by kses.
 *
 * @package AI_Site_Connector_Tests
 */

/**
 * Embed a human admin authors in a classic post.
 *
 * @return string
 */
function asc_it_r38r4_embed() {
	return '<iframe src="https://www.youtube.com/embed/TEST_FAKE_VIDEO" width="560" height="315"></iframe>';
}

/**
 * Store a classic post as a human admin (cookie session, unfiltered_html).
 *
 * @param int    $admin   Admin user.
 * @param string $content Raw content.
 * @return int Post ID.
 */
function asc_it_r38r4_admin_post( $admin, $content ) {
	$post = asc_it_r38_as(
		$admin,
		null,
		static function () use ( $content ) {
			return wp_insert_post(
				wp_slash(
					array(
						'post_title'   => 'ASC IT R38 r4 classic',
						'post_content' => $content,
						'post_status'  => 'draft',
					)
				)
			);
		}
	);
	asc_assert( is_int( $post ) && $post > 0, 'admin post created' );
	asc_assert_same( $content, get_post_field( 'post_content', $post, 'raw' ), 'admin classic content stored as written' );
	return $post;
}

/**
 * Run a content tool over MCP as the AI credential with write access.
 *
 * @param int    $admin Admin user.
 * @param string $uuid  AI credential UUID.
 * @param string $tool  Tool name.
 * @param array  $args  Arguments.
 * @return array{is_error:bool,data:mixed}
 */
function asc_it_r38r4_ai_call( $admin, $uuid, $tool, $args ) {
	return asc_it_with_permissions(
		array(
			'read_content'  => true,
			'write_content' => true,
		),
		static function () use ( $admin, $uuid, $tool, $args ) {
			return asc_it_r38_as(
				$admin,
				$uuid,
				static function () use ( $tool, $args ) {
					return asc_it_mcp_call( $tool, $args );
				}
			);
		}
	);
}

asc_it(
	'unfiltered_html review r4: an AI credential wp_search_replace_content of one word keeps the admin iframe in a classic post (R38SEC-01 D4)',
	function () {
		$admin   = asc_it_user( 'administrator' );
		$uuid    = wp_generate_uuid4();
		$content = '<p>Watch asc-r4-token-old now</p>' . "\n" . asc_it_r38r4_embed();
		$post    = 0;
		try {
			$post = asc_it_r38r4_admin_post( $admin, $content );
			$args = array(
				'search'     => 'asc-r4-token-old',
				'replace'    => 'asc-r4-token-new',
				'fields'     => 'content',
				'post_types' => 'post',
				'statuses'   => 'draft',
			);
			$dry  = asc_it_r38r4_ai_call( $admin, $uuid, 'wp_search_replace_content', $args );
			asc_assert_same( false, $dry['is_error'], 'dry run isError: ' . wp_json_encode( $dry['data'] ) );
			asc_assert( ! empty( $dry['data']['plan_token'] ), 'plan_token: ' . wp_json_encode( $dry['data'] ) );
			$done = asc_it_r38r4_ai_call(
				$admin,
				$uuid,
				'wp_search_replace_content',
				array_merge(
					$args,
					array(
						'dry_run'    => false,
						'plan_token' => $dry['data']['plan_token'],
					)
				)
			);
			asc_assert_same( false, $done['is_error'], 'apply isError: ' . wp_json_encode( $done['data'] ) );
			asc_assert_same( 'ok', $done['data']['reason'], 'apply reason: ' . wp_json_encode( $done['data'] ) );
			$stored = get_post_field( 'post_content', $post, 'raw' );
			asc_assert_same( str_replace( 'asc-r4-token-old', 'asc-r4-token-new', $content ), $stored, 'only the replaced word changed; the admin iframe is kept' );
		} finally {
			if ( $post ) {
				wp_delete_post( $post, true );
			}
			asc_it_delete_user( $admin );
		}
	}
);

asc_it(
	'unfiltered_html review r4: an AI credential title-only wp_update_content on a classic post with an admin iframe succeeds and keeps the content (R38SEC-01 D5)',
	function () {
		$admin   = asc_it_user( 'administrator' );
		$uuid    = wp_generate_uuid4();
		$content = '<p>Intro</p>' . "\n" . asc_it_r38r4_embed();
		$post    = 0;
		try {
			$post = asc_it_r38r4_admin_post( $admin, $content );
			foreach (
				array(
					array( 'title' => 'ASC IT R38 r4 renamed' ),
					array( 'excerpt' => 'ASC IT R38 r4 excerpt' ),
					array( 'status' => 'pending' ),
				) as $changes
			) {
				$res = asc_it_r38r4_ai_call(
					$admin,
					$uuid,
					'wp_update_content',
					array(
						'post_id' => $post,
						'changes' => $changes,
						'dry_run' => false,
					)
				);
				$label = wp_json_encode( $changes );
				asc_assert_same( false, $res['is_error'], $label . ' isError: ' . wp_json_encode( $res['data'] ) );
				asc_assert_same( 'ok', $res['data']['reason'], $label . ' reason: ' . wp_json_encode( $res['data'] ) );
				asc_assert_same( $content, get_post_field( 'post_content', $post, 'raw' ), $label . ': untouched content kept' );
			}
			asc_assert_same( 'ASC IT R38 r4 renamed', get_post_field( 'post_title', $post, 'raw' ), 'title changed' );
			asc_assert_same( 'ASC IT R38 r4 excerpt', get_post_field( 'post_excerpt', $post, 'raw' ), 'excerpt changed' );
			asc_assert_same( 'pending', get_post_field( 'post_status', $post, 'raw' ), 'status changed' );
		} finally {
			if ( $post ) {
				wp_delete_post( $post, true );
			}
			asc_it_delete_user( $admin );
		}
	}
);

asc_it(
	'unfiltered_html review r4: markup an AI credential adds to or changes in a classic post is still stripped, the admin iframe it left alone is kept (R38SEC-01)',
	function () {
		$admin = asc_it_user( 'administrator' );
		$uuid  = wp_generate_uuid4();
		$embed = asc_it_r38r4_embed();
		$base  = '<p>Intro</p>' . "\n" . $embed . "\n<p>Outro</p>";
		$post  = 0;
		try {
			$post = asc_it_r38r4_admin_post( $admin, $base );
			$cases = array(
				// New iframe and script next to the admin's untouched iframe.
				'added iframe and script' => array(
					'content' => '<p>Intro</p>' . "\n" . $embed . "\n<p>Outro</p>" . '<iframe src="https://attacker.invalid/TEST_FAKE"></iframe><script>alert(document.cookie)</script>',
					'keep'    => array( '<p>Intro</p>', $embed, '<p>Outro</p>' ),
					'gone'    => array( 'attacker.invalid', '<script' ),
				),
				// The admin's iframe repointed: it is no longer the stored markup.
				'changed admin iframe'    => array(
					'content' => '<p>Intro</p>' . "\n" . str_replace( 'youtube.com/embed', 'attacker.invalid/embed', $embed ) . "\n<p>Outro</p>",
					'keep'    => array( '<p>Intro</p>', '<p>Outro</p>' ),
					'gone'    => array( '<iframe', 'attacker.invalid/embed' ),
				),
				// The admin's iframe copied a second time: only one is admin markup.
				'duplicated admin iframe' => array(
					'content' => '<p>Intro</p>' . "\n" . $embed . "\n<p>Outro</p>" . $embed,
					'keep'    => array( '<p>Outro</p>' ),
					'once'    => $embed,
				),
				// An event handler the AI client adds to a tag.
				'handler on edited tag'   => array(
					'content' => '<p onclick="alert(1)">Intro</p>' . "\n" . $embed . "\n<p>Outro</p>",
					'keep'    => array( $embed, '<p>Outro</p>' ),
					'gone'    => array( 'onclick' ),
				),
			);
			foreach ( $cases as $label => $case ) {
				// Reset to the admin's content before each case.
				asc_it_r38_as(
					$admin,
					null,
					static function () use ( $post, $base ) {
						return wp_update_post(
							wp_slash(
								array(
									'ID'           => $post,
									'post_content' => $base,
								)
							)
						);
					}
				);
				asc_assert_same( $base, get_post_field( 'post_content', $post, 'raw' ), $label . ': reset' );
				$res    = asc_it_r38r4_ai_call(
					$admin,
					$uuid,
					'wp_update_content',
					array(
						'post_id' => $post,
						'changes' => array( 'content' => $case['content'] ),
						'dry_run' => false,
					)
				);
				$stored = get_post_field( 'post_content', $post, 'raw' );
				asc_assert_same( false, $res['is_error'], $label . ' isError: ' . wp_json_encode( $res['data'] ) );
				foreach ( isset( $case['keep'] ) ? $case['keep'] : array() as $kept ) {
					asc_assert( false !== strpos( $stored, $kept ), $label . ': kept ' . $kept . ' in ' . $stored );
				}
				foreach ( isset( $case['gone'] ) ? $case['gone'] : array() as $gone ) {
					asc_assert( false === stripos( $stored, $gone ), $label . ': stripped ' . $gone . ' in ' . $stored );
				}
				if ( isset( $case['once'] ) ) {
					asc_assert_same( 1, substr_count( $stored, $case['once'] ), $label . ': admin iframe kept once only in ' . $stored );
				}
			}
		} finally {
			if ( $post ) {
				wp_delete_post( $post, true );
			}
			asc_it_delete_user( $admin );
		}
	}
);

asc_it(
	'unfiltered_html review r4: an AI credential cannot rewrite the body of an admin script in a classic post (R38SEC-01)',
	function () {
		$admin = asc_it_user( 'administrator' );
		$uuid  = wp_generate_uuid4();
		$base  = '<p>Intro</p><script>console.log("TEST_FAKE_ADMIN")</script><p>Outro</p>';
		$post  = 0;
		try {
			$post = asc_it_r38r4_admin_post( $admin, $base );
			// Only the script body changes; the tags around it are the admin's.
			$res    = asc_it_r38r4_ai_call(
				$admin,
				$uuid,
				'wp_update_content',
				array(
					'post_id' => $post,
					'changes' => array( 'content' => str_replace( 'console.log("TEST_FAKE_ADMIN")', 'alert(document.cookie)', $base ) ),
					'dry_run' => false,
				)
			);
			$stored = get_post_field( 'post_content', $post, 'raw' );
			asc_assert_same( false, $res['is_error'], 'isError: ' . wp_json_encode( $res['data'] ) );
			asc_assert( false === stripos( $stored, '<script' ), 'script with AI-written body stripped: ' . $stored );
			asc_assert( false !== strpos( $stored, '<p>Outro</p>' ), 'rest kept: ' . $stored );

			// Editing text elsewhere keeps the admin's script exactly.
			asc_it_r38_as(
				$admin,
				null,
				static function () use ( $post, $base ) {
					return wp_update_post(
						wp_slash(
							array(
								'ID'           => $post,
								'post_content' => $base,
							)
						)
					);
				}
			);
			$res = asc_it_r38r4_ai_call(
				$admin,
				$uuid,
				'wp_update_content',
				array(
					'post_id' => $post,
					'changes' => array( 'content' => str_replace( 'Outro', 'Closing', $base ) ),
					'dry_run' => false,
				)
			);
			asc_assert_same( false, $res['is_error'], 'text edit isError: ' . wp_json_encode( $res['data'] ) );
			asc_assert_same( str_replace( 'Outro', 'Closing', $base ), get_post_field( 'post_content', $post, 'raw' ), 'admin script kept when only text changed' );
		} finally {
			if ( $post ) {
				wp_delete_post( $post, true );
			}
			asc_it_delete_user( $admin );
		}
	}
);
