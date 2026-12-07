<?php
/**
 * Review of PR #208, round 5, D1: wp_create_redirect promises to refuse the
 * site root, wp-admin, wp-login.php and REST paths so a redirect "cannot
 * lock anyone out", but the guard compares the source against the fixed
 * prefixes /, /wp-admin, /wp-login.php, /wp-json as if WordPress always
 * lived at the domain root. On a site in a subdirectory (a subdirectory
 * install, or every subsite of a subdirectory multisite network) the real
 * paths are /<dir>/, /<dir>/wp-login.php, /<dir>/wp-admin/ and
 * /<dir>/wp-json/, and all of them are accepted and written. The source
 * paths the plugin itself suggests after a slug change carry that same
 * /<dir>/ prefix, so the subdirectory form is the form sources take.
 *
 * Uses the table helpers from test-redirects.php.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'review r5 D1: on a site in a subdirectory, its root, wp-login.php, wp-admin and REST paths are refused as redirect sources',
	function () {
		asc_it_redirect_tables();
		$dir    = static function ( $url ) {
			$parts = wp_parse_url( $url );
			$path  = isset( $parts['path'] ) ? $parts['path'] : '';
			if ( 0 === strpos( $path, '/blog' ) ) {
				return $url;
			}
			$base = $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
			return $base . '/blog' . ( '' === $path ? '' : $path ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
		};
		add_filter( 'home_url', $dir, 999 );
		add_filter( 'site_url', $dir, 999 );
		try {
			asc_assert_same( '/blog/', (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), 'site lives in /blog' );
			asc_it_redirects_as(
				array( 'redirection' ),
				function () {
					$accepted = array();
					foreach ( array( '/blog/', '/blog/wp-login.php', '/blog/wp-admin/', '/blog/wp-json/wp/v2/posts' ) as $source ) {
						$res = AI_Site_Connector_Redirects::create( array( 'source' => $source, 'target' => 'https://example.org/elsewhere' ) );
						if ( ! is_wp_error( $res ) ) {
							$accepted[] = $source;
						}
					}
					asc_assert_same( array(), $accepted, 'protected subdirectory paths accepted as redirect sources' );
				}
			);
		} finally {
			remove_filter( 'home_url', $dir, 999 );
			remove_filter( 'site_url', $dir, 999 );
			asc_it_drop_redirect_tables();
		}
	}
);
