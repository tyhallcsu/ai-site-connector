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
	 * Strict ID filter: every entry must be a positive integer (R57API-02).
	 *
	 * Dropping a bad entry would widen the result, up to every row when none
	 * survives, and absint() would turn -5 into the unrelated ID 5.
	 *
	 * @param string $param Parameter name for the error.
	 * @param mixed  $value Comma-separated string or list; null, '' and array() mean no filter.
	 * @return int[]|WP_Error
	 */
	public static function id_filter( $param, $value ) {
		$ids = self::strict_filter(
			$value,
			static function ( $entry ) {
				return preg_match( '/^[0-9]+$/D', $entry ) && (int) $entry > 0 ? (int) $entry : null;
			}
		);
		return null === $ids ? self::invalid( $param, sprintf( '%s must be a comma-separated list of positive integer IDs.', $param ) ) : $ids;
	}

	/**
	 * Strict slug filter: every entry must still be a slug after
	 * sanitize_title() (R57API-02).
	 *
	 * @param string $param Parameter name for the error.
	 * @param mixed  $value Comma-separated string or list; null, '' and array() mean no filter.
	 * @return string[]|WP_Error
	 */
	public static function slug_filter( $param, $value ) {
		$slugs = self::strict_filter(
			$value,
			static function ( $entry ) {
				$slug = (string) sanitize_title( $entry );
				return '' !== $slug ? $slug : null;
			}
		);
		return null === $slugs ? self::invalid( $param, sprintf( '%s must be a comma-separated list of valid slugs.', $param ) ) : $slugs;
	}

	/**
	 * Strict key filter for post types and statuses: every entry must already
	 * be a key, ignoring case (R58API-05, R58QA-02).
	 *
	 * An entry sanitize_key() has to alter is refused, not repaired: "any!"
	 * would otherwise become the wider "any".
	 *
	 * @param string $param Parameter name for the error.
	 * @param mixed  $value Comma-separated string or list; null, '' and array() mean no filter.
	 * @return string[]|WP_Error
	 */
	public static function key_filter( $param, $value ) {
		$keys = self::strict_filter(
			$value,
			static function ( $entry ) {
				$key = (string) sanitize_key( $entry );
				return '' !== $key && strtolower( $entry ) === $key ? $key : null;
			}
		);
		return null === $keys ? self::invalid( $param, sprintf( '%s must be a comma-separated list of valid keys (letters, digits, _ and -).', $param ) ) : $keys;
	}

	/**
	 * Parse a list filter, refusing it as a whole when any entry is invalid.
	 *
	 * Blank entries (a trailing comma) are skipped, but a non-empty value
	 * holding only blanks is invalid: it must not read as "no filter".
	 *
	 * @template T of int|string
	 * @param mixed                      $value Comma-separated string or list.
	 * @param callable(string): (T|null) $parse Returns the parsed entry, or null when invalid.
	 * @return list<T>|null Null when the value is invalid.
	 */
	private static function strict_filter( $value, $parse ) {
		if ( null === $value || '' === $value || array() === $value ) {
			return array();
		}
		$out = array();
		foreach ( is_array( $value ) ? $value : explode( ',', (string) $value ) as $entry ) {
			if ( ! is_string( $entry ) && ! is_int( $entry ) ) {
				return null;
			}
			$entry = trim( (string) $entry );
			if ( '' === $entry ) {
				continue;
			}
			$parsed = $parse( $entry );
			if ( null === $parsed ) {
				return null;
			}
			$out[] = $parsed;
		}
		return $out ? array_values( array_unique( $out ) ) : null;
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
	 * Cut text to at most $max_bytes bytes without splitting a UTF-8 character
	 * (a byte substr() can leave a partial sequence that breaks JSON output).
	 *
	 * @param string $text      Text.
	 * @param int    $max_bytes Maximum length in bytes.
	 * @return string
	 */
	public static function cut_utf8( $text, $max_bytes ) {
		if ( strlen( $text ) <= $max_bytes ) {
			return $text;
		}
		if ( function_exists( 'mb_strcut' ) ) {
			return mb_strcut( $text, 0, $max_bytes, 'UTF-8' );
		}
		// No mbstring: step back over UTF-8 continuation bytes so the cut lands on a character boundary.
		$cut = $max_bytes;
		while ( $cut > 0 && 0x80 === ( ord( $text[ $cut ] ) & 0xC0 ) ) {
			--$cut;
		}
		return substr( $text, 0, $cut );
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
