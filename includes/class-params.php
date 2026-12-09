<?php
/**
 * Shared parameter parsing for REST, MCP and WP-CLI services.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Params {

	/**
	 * Normalize a comma-separated string or list, preserving first-seen order.
	 *
	 * Keys use sanitize_key by default. Slugs must use sanitize_title instead
	 * so non-ASCII and percent-encoded term slugs remain valid.
	 *
	 * @param mixed                   $value    Comma-separated string or list.
	 * @param callable(string):string $sanitize Sanitizer for each list entry.
	 * @return string[]
	 */
	public static function list_arg( $value, $sanitize = 'sanitize_key' ) {
		$parts = is_array( $value ) ? $value : explode( ',', (string) $value );
		$parts = array_map( $sanitize, array_map( 'strval', $parts ) );
		$parts = array_filter(
			$parts,
			static function ( $part ) {
				return '' !== $part;
			}
		);
		return array_values( array_unique( $parts ) );
	}

	/**
	 * Build the common service validation error.
	 *
	 * @param string $param   Invalid parameter name.
	 * @param string $message Explanation of the validation failure.
	 * @return WP_Error
	 */
	public static function invalid( $param, $message ) {
		return new WP_Error(
			'asc_invalid_param',
			$message,
			array(
				'status' => 400,
				'param'  => $param,
			)
		);
	}

	/**
	 * Uploads directory info as WordPress returned it, typed loosely.
	 *
	 * The upload_dir filter lets any plugin rewrite or drop keys, so callers
	 * must not trust the core stub shape (which changes between
	 * php-stubs/wordpress-stubs releases). Read keys with isset() and treat a
	 * non-empty 'error' as failure.
	 *
	 * @param bool $create Whether WordPress may create the month directory.
	 * @return array<string, mixed>
	 */
	public static function upload_dir( $create = false ) {
		return (array) wp_upload_dir( null, $create );
	}

	/**
	 * REST route map as the server returned it, typed loosely.
	 *
	 * The rest_endpoints filter can inject handlers of any shape, so callers
	 * must keep validating each handler instead of trusting the stub shape.
	 *
	 * @param WP_REST_Server $server REST server.
	 * @return array<string, mixed>
	 */
	public static function rest_routes( $server ) {
		return (array) $server->get_routes();
	}
}
