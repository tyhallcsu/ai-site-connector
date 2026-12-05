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
