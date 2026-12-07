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

/**
 * Review of PR #208, round 2, D1: the no-argument tools (whoami, health,
 * site-info, plugins, themes, ...) are registered as abilities with the
 * catalog's no_arguments_schema, whose `properties` is a stdClass. Core's
 * WP_Ability::validate_input() runs rest_validate_value_from_schema(),
 * which indexes `$args['properties'][ $key ]` for every input key, so any
 * stray argument (a common MCP client habit) throws a fatal Error
 * ("Cannot use object of type stdClass as array") instead of a validation
 * error.
 */
asc_it(
	'review r2 D1: an unknown argument to a no-argument ability is refused, not a fatal error (FEAT-26)',
	function () {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			return; // WordPress < 6.9: no abilities.
		}
		foreach ( array( 'ai-site-connector/whoami', 'ai-site-connector/health' ) as $name ) {
			$ability = wp_get_ability( $name );
			asc_assert( null !== $ability, 'ability registered: ' . $name );
			$thrown = '';
			try {
				$ability->execute( array( 'verbose' => true ) );
			} catch ( Throwable $t ) {
				$thrown = get_class( $t ) . ': ' . $t->getMessage();
			}
			asc_assert_same( '', $thrown, $name . ' with a stray argument threw' );
		}
	}
);
