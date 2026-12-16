<?php
/**
 * Idempotency keys for write tools (FEAT-23).
 *
 * MCP and HTTP clients retry a call that timed out, so a slow create or
 * media sideload could otherwise run twice and leave duplicate posts or
 * images. A caller that sends the same key again within a day gets the
 * stored result of the first successful run instead of a second write.
 *
 * - Keys are scoped to the user, the Application Password and the
 *   operation, so callers can never see each other's results.
 * - The same key with different arguments is refused (422), not replayed.
 * - While the first run is still in progress a retry gets 409 and may try
 *   again shortly; the in-flight guard is a MySQL named lock, released when
 *   the run ends or the connection dies.
 * - Only successful results are stored; a failed run can be retried with
 *   the same key.
 * - Only a minimal envelope (object id, status, type, HTTP code) is stored,
 *   never the result itself (R5SEC-17). A replay hands the envelope to the
 *   caller's $replay callable, which re-reads the object through the normal
 *   read path with the current caller's permission checks, so draft content
 *   never sits in wp_options and a caller who lost access gets 403, not a
 *   stale copy.
 *
 * Shared by REST (POST /media/sideload and /media/upload, Idempotency-Key
 * header or idempotency_key parameter) and MCP (wp_create_post,
 * wp_upload_media, wp_upload_media_inline).
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Idempotency {

	/** Transient prefix of stored results. */
	const PREFIX = 'ai_site_connector_idem_';

	/** How long a key is remembered, in seconds. */
	const TTL = 86400;

	/** Longest accepted key. */
	const MAX_KEY_LENGTH = 255;

	/** @var bool Whether the last run() returned a stored result. */
	private static $replayed = false;

	/**
	 * Check a client-supplied key: 1-255 printable ASCII characters, no
	 * spaces (a UUID is the usual choice).
	 *
	 * @param mixed $key Key.
	 * @return true|WP_Error
	 */
	public static function validate_key( $key ) {
		if ( is_string( $key ) && strlen( $key ) <= self::MAX_KEY_LENGTH && 1 === preg_match( '/^[\x21-\x7E]+$/', $key ) ) {
			return true;
		}
		return new WP_Error(
			'asc_invalid_idempotency_key',
			/* translators: %d: maximum key length. */
			sprintf( __( 'idempotency_key must be 1-%d printable ASCII characters without spaces, e.g. a UUID.', 'ai-site-connector' ), self::MAX_KEY_LENGTH ),
			array(
				'status' => 400,
				'param'  => 'idempotency_key',
			)
		);
	}

	/**
	 * Run a write once per key.
	 *
	 * @param string      $operation Operation name, e.g. mcp:wp_create_post.
	 * @param string|null $key       Client key; '' or null runs $fn without idempotency.
	 * @param array       $args      Arguments that define the request (fingerprinted).
	 * @param callable    $fn        The write. Returns its result or a WP_Error; may throw.
	 * @param callable    $replay    Rebuilds the result of an earlier run from its
	 *                               envelope (see envelope()) with the current caller's
	 *                               permission checks. Returns the result or a WP_Error
	 *                               (403 when access was lost); may throw.
	 * @return mixed|WP_Error The result, the re-read result of an earlier run, or
	 *                        a WP_Error (invalid key 400, key reused 422, in progress 409).
	 */
	public static function run( $operation, $key, array $args, callable $fn, callable $replay ) {
		self::$replayed = false;
		if ( null === $key || '' === $key ) {
			return $fn();
		}
		$valid = self::validate_key( $key );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		$hash        = self::hash( $operation, (string) $key );
		$fingerprint = self::fingerprint( $args );

		$stored = self::stored( $hash, $fingerprint );
		if ( null !== $stored ) {
			return is_wp_error( $stored ) ? $stored : $replay( $stored );
		}

		$lock = self::lock( $hash );
		if ( false === $lock ) {
			return new WP_Error(
				'asc_idempotency_in_progress',
				__( 'A request with this idempotency_key is still running. Retry in a few seconds to get its result.', 'ai-site-connector' ),
				array( 'status' => 409 )
			);
		}
		try {
			// The first run may have finished while this one waited.
			$stored = self::stored( $hash, $fingerprint );
			if ( null !== $stored ) {
				return is_wp_error( $stored ) ? $stored : $replay( $stored );
			}
			$result = $fn();
			if ( ! is_wp_error( $result ) ) {
				// The envelope only: never the post or attachment data (R5SEC-17).
				set_transient(
					self::PREFIX . $hash,
					array(
						'fingerprint' => $fingerprint,
						'envelope'    => self::envelope( $result ),
					),
					self::TTL
				);
			}
			return $result;
		} finally {
			self::unlock( $lock );
		}
	}

	/**
	 * Whether the last run() answered with a stored result.
	 *
	 * @return bool
	 */
	public static function last_replayed() {
		return self::$replayed;
	}

	/**
	 * The minimal replay envelope of a result: { id, status, type, code }.
	 * id comes from "id" or "attachment_id"; status and type are kept only
	 * when they are short slugs; code is the HTTP status (200 unless the
	 * result is a response object).
	 *
	 * @param mixed $result Result of the write.
	 * @return array{id:int,status:string,type:string,code:int}
	 */
	public static function envelope( $result ) {
		$code = 200;
		if ( is_object( $result ) && method_exists( $result, 'get_data' ) ) {
			$code   = method_exists( $result, 'get_status' ) ? (int) $result->get_status() : 200;
			$result = $result->get_data();
		}
		$data = is_array( $result ) ? $result : array();
		$id   = 0;
		foreach ( array( 'id', 'attachment_id' ) as $k ) {
			if ( isset( $data[ $k ] ) && is_numeric( $data[ $k ] ) && (int) $data[ $k ] > 0 ) {
				$id = (int) $data[ $k ];
				break;
			}
		}
		$short = function ( $k ) use ( $data ) {
			return isset( $data[ $k ] ) && is_string( $data[ $k ] ) && 1 === preg_match( '/^[a-z0-9_-]{1,64}$/', $data[ $k ] ) ? $data[ $k ] : '';
		};
		return array(
			'id'     => $id,
			'status' => $short( 'status' ),
			'type'   => $short( 'type' ),
			'code'   => $code,
		);
	}

	/**
	 * Stored envelope for a key, a WP_Error when the key was used with other
	 * arguments, or null when the key is unused.
	 *
	 * Entries written before R5SEC-17 hold the full result; only its
	 * envelope is used, so the replay re-reads the object either way.
	 *
	 * @param string $hash        Key hash.
	 * @param string $fingerprint Fingerprint of this request's arguments.
	 * @return array|WP_Error|null
	 */
	private static function stored( $hash, $fingerprint ) {
		$entry = get_transient( self::PREFIX . $hash );
		if ( ! is_array( $entry ) ) {
			return null;
		}
		if ( isset( $entry['envelope'] ) && is_array( $entry['envelope'] ) ) {
			$envelope = $entry['envelope'];
		} elseif ( array_key_exists( 'result', $entry ) ) {
			$envelope = self::envelope( $entry['result'] );
		} else {
			return null;
		}
		if ( ! isset( $entry['fingerprint'] ) || ! hash_equals( (string) $entry['fingerprint'], $fingerprint ) ) {
			return new WP_Error(
				'asc_idempotency_key_reused',
				__( 'This idempotency_key was already used with different arguments. Use a new key for a new request.', 'ai-site-connector' ),
				array(
					'status' => 422,
					'param'  => 'idempotency_key',
				)
			);
		}
		self::$replayed = true;
		return array(
			'id'     => isset( $envelope['id'] ) ? (int) $envelope['id'] : 0,
			'status' => isset( $envelope['status'] ) ? (string) $envelope['status'] : '',
			'type'   => isset( $envelope['type'] ) ? (string) $envelope['type'] : '',
			'code'   => isset( $envelope['code'] ) ? (int) $envelope['code'] : 200,
		);
	}

	/**
	 * Error for a replay whose object the current caller may no longer see.
	 *
	 * @return WP_Error 403.
	 */
	public static function replay_forbidden() {
		return new WP_Error(
			'asc_idempotency_replay_forbidden',
			__( 'The result of this idempotency_key belongs to an object you can no longer access.', 'ai-site-connector' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Error for a replay whose object no longer exists.
	 *
	 * @return WP_Error 404.
	 */
	public static function replay_missing() {
		return new WP_Error(
			'asc_idempotency_replay_missing',
			__( 'The object created with this idempotency_key no longer exists. Use a new key to create it again.', 'ai-site-connector' ),
			array( 'status' => 404 )
		);
	}

	/**
	 * Key hash, scoped to the user, the Application Password and the operation.
	 *
	 * @param string $operation Operation.
	 * @param string $key       Client key.
	 * @return string 40 hex characters.
	 */
	private static function hash( $operation, $key ) {
		$uuid = class_exists( 'AI_Site_Connector_App_Password_Resolver' ) ? (string) AI_Site_Connector_App_Password_Resolver::current_uuid() : '';
		return substr( hash( 'sha256', get_current_user_id() . '|' . $uuid . '|' . $operation . '|' . $key ), 0, 40 );
	}

	/**
	 * Stable fingerprint of request arguments (key order does not matter).
	 *
	 * @param array $args Arguments.
	 * @return string
	 */
	public static function fingerprint( array $args ) {
		return hash( 'sha256', (string) wp_json_encode( self::canonical( $args ) ) );
	}

	/**
	 * @param mixed $value Value.
	 * @return mixed Same value with object keys sorted, recursively.
	 */
	private static function canonical( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$is_list = array() === $value || array_keys( $value ) === range( 0, count( $value ) - 1 );
		if ( ! $is_list ) {
			ksort( $value, SORT_STRING );
		}
		return array_map( array( __CLASS__, 'canonical' ), $value );
	}

	/**
	 * Take the in-flight lock without waiting.
	 *
	 * @param string $hash Key hash.
	 * @return string|null|false Lock name; null when named locks are unavailable
	 *                           (the run is not guarded); false when held elsewhere.
	 */
	private static function lock( $hash ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return null;
		}
		// Named locks are server-wide: scope the name to this database and table prefix (max 64 chars).
		$name = 'asc_idem_' . md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . $wpdb->prefix . '|' . $hash );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory lock, not data.
		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, 0 ) );
		if ( '1' === (string) $got ) {
			return $name;
		}
		return '0' === (string) $got ? false : null;
	}

	/**
	 * @param string|null $name Lock name from lock().
	 */
	private static function unlock( $name ) {
		global $wpdb;
		if ( ! is_string( $name ) || '' === $name ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory lock, not data.
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
	}
}
