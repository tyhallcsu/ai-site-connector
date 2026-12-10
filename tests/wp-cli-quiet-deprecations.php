<?php
/**
 * R4-16: drop PHP deprecation notices raised by WP-CLI's own phar code.
 *
 * Loaded with php -d auto_prepend_file by tests/wp-cli.sh. WP-CLI 2.12 on
 * PHP 8.5 prints notices such as "Case statements followed by a semicolon"
 * from phar://.../wp/vendor/... onto stdout, which breaks every jq check in
 * the smoke scripts. Only deprecations whose file is inside a phar are
 * dropped: notices from WordPress core, the plugin under test or any other
 * file on disk fall through to PHP's normal display and error_log handling.
 *
 * @package AI_Site_Connector
 */

set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- test harness only.
	static function ( $errno, $errstr, $errfile ) {
		unset( $errstr );
		if ( 0 === ( $errno & ( E_DEPRECATED | E_USER_DEPRECATED ) ) ) {
			return false;
		}
		return 0 === strpos( (string) $errfile, 'phar://' );
	}
);
