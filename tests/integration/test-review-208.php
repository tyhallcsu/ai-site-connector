<?php
/**
 * Review of PR #208, round 1, D1: a twitter_image write leaves the plugin's
 * paired twitter attachment-id meta pointing at the old image. Rank Math and
 * Yoast render the attachment id in preference to the URL (the reason
 * og_image moves rank_math_facebook_image_id / _yoast_wpseo_opengraph-image-id),
 * so the write is reported applied while the old Twitter image keeps rendering.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'review r1 D1: twitter_image change moves the paired attachment-id meta (rank math, yoast)',
	function () {
		$keys = array(
			'rankmath' => array( 'rank_math_twitter_image', 'rank_math_twitter_image_id' ),
			'yoast'    => array( '_yoast_wpseo_twitter-image', '_yoast_wpseo_twitter-image-id' ),
		);
		foreach ( $keys as $plugin => $pair ) {
			$post = asc_it_post();
			update_post_meta( $post, $pair[0], 'https://example.test/old-tw.jpg' );
			update_post_meta( $post, $pair[1], '55' );
			try {
				asc_it_as_seo_plugin(
					$plugin,
					function () use ( $post ) {
						$res = asc_it_with_permissions(
							array( 'update_seo' => true ),
							function () use ( $post ) {
								return AI_Site_Connector_SEO::update_seo_meta( $post, array( 'twitter_image' => 'https://example.test/new-tw.jpg' ), false );
							}
						);
						asc_assert_same( true, $res['applied'], 'twitter_image write applied' );
					}
				);
				asc_assert_same( 'https://example.test/new-tw.jpg', get_post_meta( $post, $pair[0], true ), $plugin . ' url written' );
				asc_assert_same( '', (string) get_post_meta( $post, $pair[1], true ), $plugin . ': stale twitter image id still set, so the old image keeps rendering' );
			} finally {
				wp_delete_post( $post, true );
			}
		}
	}
);
