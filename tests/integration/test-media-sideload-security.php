<?php
/**
 * Media sideload security regressions: redirect SSRF (SEC-02 / SEC-31),
 * size cap (SEC-22) and parent-post authorization (SEC-06).
 *
 * HTTP is intercepted with pre_http_request, so no real network is used and
 * the "remote" host is a public IP literal (no DNS).
 *
 * @package AI_Site_Connector_Tests
 */

// phpcs:disable WordPress.WP.AlternativeFunctions

/**
 * pre_http_request stub: scripted responses keyed by URL. Writes the body to
 * the stream target like the real transport would.
 *
 * @param array $map  url => array( code, headers, body ).
 * @param array $seen Collects requested URLs.
 * @return callable
 */
function asc_it_http_script( array $map, array &$seen ) {
	return static function ( $pre, $args, $url ) use ( $map, &$seen ) {
		$seen[] = $url;
		if ( ! isset( $map[ $url ] ) ) {
			return new WP_Error( 'asc_it_unexpected', 'unexpected request to ' . $url );
		}
		list( $code, $headers, $body ) = $map[ $url ];
		if ( ! empty( $args['stream'] ) && ! empty( $args['filename'] ) ) {
			if ( ! empty( $args['limit_response_size'] ) ) {
				$body = substr( $body, 0, (int) $args['limit_response_size'] );
			}
			file_put_contents( $args['filename'], $body );
		}
		return array(
			'headers'  => $headers,
			'body'     => '',
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => isset( $args['filename'] ) ? $args['filename'] : null,
		);
	};
}

asc_it(
	'media sideload: redirect to cloud metadata endpoint is refused and never requested',
	function () {
		$seen   = array();
		$script = asc_it_http_script(
			array(
				'http://93.184.216.34/cat.png' => array( 302, array( 'location' => 'http://169.254.169.254/latest/meta-data/iam/security-credentials/' ), '' ),
				'http://169.254.169.254/latest/meta-data/iam/security-credentials/' => array( 200, array(), 'TEST_FAKE_KEY' ),
			),
			$seen
		);
		$before = (int) wp_count_posts( 'attachment' )->inherit;
		$res    = asc_it_with_filter(
			'pre_http_request',
			$script,
			function () {
				return AI_Site_Connector_Media::sideload(
					array(
						'url'               => 'http://93.184.216.34/cat.png',
						'filename_override' => 'x.txt',
					)
				);
			},
			10,
			3
		);
		asc_assert( is_wp_error( $res ), 'redirect to metadata endpoint was accepted' );
		asc_assert_same( 'asc_url_internal', $res->get_error_code(), 'wrong error code' );
		asc_assert_same( array( 'http://93.184.216.34/cat.png' ), $seen, 'redirect target was requested' );
		asc_assert_same( $before, (int) wp_count_posts( 'attachment' )->inherit, 'an attachment was created' );
	}
);

asc_it(
	'media sideload: body over the size cap is refused',
	function () {
		$seen   = array();
		$script = asc_it_http_script(
			array( 'http://93.184.216.34/huge.png' => array( 200, array(), str_repeat( 'x', 4096 ) ) ),
			$seen
		);
		$cap = static function () {
			return 1024;
		};
		$res = asc_it_with_filter(
			'ai_site_connector_sideload_max_bytes',
			$cap,
			function () use ( $script ) {
				return asc_it_with_filter(
					'pre_http_request',
					$script,
					function () {
						return AI_Site_Connector_Media::sideload( array( 'url' => 'http://93.184.216.34/huge.png' ) );
					},
					10,
					3
				);
			}
		);
		asc_assert( is_wp_error( $res ), 'oversized download was accepted' );
		asc_assert_same( 'asc_download_too_large', $res->get_error_code(), 'wrong error code' );
	}
);

asc_it(
	'media sideload: author cannot set featured image on an admin post',
	function () {
		$admin_post = asc_it_post( array( 'post_author' => 1 ) );
		$author     = asc_it_user( 'author' );
		$seen       = array();
		$script     = asc_it_http_script( array(), $seen );
		try {
			$res = asc_it_as_user(
				$author,
				function () use ( $admin_post, $script ) {
					return asc_it_with_filter(
						'pre_http_request',
						$script,
						function () use ( $admin_post ) {
							return AI_Site_Connector_Media::sideload(
								array(
									'url'                => 'http://93.184.216.34/cat.png',
									'post_id'            => $admin_post,
									'set_featured_image' => true,
								)
							);
						},
						10,
						3
					);
				}
			);
			asc_assert( is_wp_error( $res ), 'author changed another user\'s featured image' );
			asc_assert_same( 'rest_cannot_edit', $res->get_error_code(), 'wrong error code' );
			asc_assert_same( array(), $seen, 'download started before the authorization check' );
			asc_assert_same( '', (string) get_post_meta( $admin_post, '_thumbnail_id', true ), 'thumbnail meta was written' );
		} finally {
			wp_delete_post( $admin_post, true );
			asc_it_delete_user( $author );
		}
	}
);

/**
 * Sideload one scripted response as the current user.
 *
 * @param string $url  Remote URL.
 * @param string $body Response body.
 * @param array  $args Extra sideload() arguments.
 * @return array|WP_Error
 */
function asc_it_sideload_body( $url, $body, array $args = array() ) {
	$seen = array();
	return asc_it_with_filter(
		'pre_http_request',
		asc_it_http_script( array( $url => array( 200, array(), $body ) ), $seen ),
		function () use ( $url, $args ) {
			return AI_Site_Connector_Media::sideload( array( 'url' => $url ) + $args );
		},
		10,
		3
	);
}

asc_it(
	'media sideload (R63API-04): a URL or override without an extension takes it from the content',
	function () {
		$png     = AI_Site_Connector_Media::decode_base64( ASC_IT_PNG_BASE64, 1024 );
		$created = array();
		try {
			foreach ( array(
				'photo-123' => array( 'http://93.184.216.34/photo-123?w=1200', array() ),
				'hero'      => array( 'http://93.184.216.34/photo-456', array( 'filename_override' => 'hero' ) ),
				'media-'    => array( 'http://93.184.216.34/', array() ),
			) as $prefix => $case ) {
				$res = asc_it_sideload_body( $case[0], $png, $case[1] );
				asc_assert( ! is_wp_error( $res ), $prefix . ': ' . ( is_wp_error( $res ) ? $res->get_error_message() : '' ) );
				$created[] = (int) $res['attachment_id'];
				asc_assert_same( 'image/png', $res['mime_type'], $prefix . ' mime type' );
				asc_assert_same( 0, strpos( $res['filename'], $prefix ), 'name: ' . $res['filename'] );
				asc_assert_same( 'png', pathinfo( get_attached_file( $res['attachment_id'] ), PATHINFO_EXTENSION ), $prefix . ' stored extension' );
			}

			$before = (int) wp_count_posts( 'attachment' )->inherit;
			foreach ( array( "\x00\x01\x02\x03\xfe\xff\x00\x9c", '<!DOCTYPE html><html><head><title>x</title></head><body>x</body></html>' ) as $body ) {
				$bad = asc_it_sideload_body( 'http://93.184.216.34/unknown', $body );
				asc_assert( is_wp_error( $bad ), 'unusable content was accepted' );
				asc_assert_same( 415, $bad->get_error_data()['status'], 'status' );
				asc_assert( false !== strpos( $bad->get_error_message(), 'filename_override' ), 'message: ' . $bad->get_error_message() );
			}
			asc_assert_same( $before, (int) wp_count_posts( 'attachment' )->inherit, 'an attachment was created' );
		} finally {
			foreach ( $created as $id ) {
				wp_delete_attachment( $id, true );
			}
		}
	}
);

asc_it(
	'media upload (R63API-05): backslashes in title, caption, description and alt text survive both upload paths',
	function () {
		$text    = 'C:\new\table and \frac{1}{2}';
		$fields  = array(
			'title'       => $text,
			'caption'     => $text,
			'description' => $text,
			'alt_text'    => $text,
		);
		$created = array();
		try {
			$results = array(
				'sideload' => asc_it_sideload_body( 'http://93.184.216.34/slashes.png', AI_Site_Connector_Media::decode_base64( ASC_IT_PNG_BASE64, 1024 ), $fields ),
				'inline'   => AI_Site_Connector_Media::upload_inline(
					$fields + array(
						'data'     => ASC_IT_PNG_BASE64,
						'filename' => 'slashes-inline.png',
					)
				),
			);
			foreach ( $results as $label => $res ) {
				asc_assert( ! is_wp_error( $res ), $label . ': ' . ( is_wp_error( $res ) ? $res->get_error_message() : '' ) );
				$created[] = (int) $res['attachment_id'];
			}
			foreach ( $results as $label => $res ) {
				$post = get_post( $res['attachment_id'] );
				asc_assert_same( $text, $post->post_title, $label . ' title' );
				asc_assert_same( $text, $post->post_excerpt, $label . ' caption' );
				asc_assert_same( $text, $post->post_content, $label . ' description' );
				asc_assert_same( $text, get_post_meta( $post->ID, '_wp_attachment_image_alt', true ), $label . ' alt text' );
			}
		} finally {
			foreach ( $created as $id ) {
				wp_delete_attachment( $id, true );
			}
		}
	}
);
