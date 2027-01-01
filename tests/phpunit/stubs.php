<?php
/**
 * WordPress function and class stubs for the unit suite.
 *
 * Required by bootstrap.php AFTER WP_Mock::bootstrap() on purpose: Patchwork
 * only instruments files included after it loads, so functions defined here
 * stay redefinable and a test's WP_Mock::userFunction() overrides the stub.
 * A stub defined in bootstrap.php itself cannot be mocked (the mock is
 * silently ignored). Each stub is function_exists-guarded so the real WP
 * function wins in integration mode.
 *
 * @package AI_Site_Connector_Tests
 */

// --- Minimal WP function stubs used by the production classes under test ---

if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $s ) {
		return is_string( $s ) ? trim( $s ) : '';
	}
}
if ( ! function_exists( 'sanitize_user' ) ) {
	function sanitize_user( $s, $strict = false ) {
		return preg_replace( '/[^a-z0-9_.\-@]/i', '', (string) $s );
	}
}
if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $s ) {
		return strtolower( preg_replace( '/[^a-z0-9_]/i', '', (string) $s ) );
	}
}
if ( ! function_exists( '__' ) ) {
	function __( $s, $domain = '' ) {
		return $s;
	}
}
if ( ! function_exists( 'translate_user_role' ) ) {
	function translate_user_role( $name, $domain = 'default' ) {
		return $name;
	}
}
if ( ! function_exists( 'home_url' ) ) {
	function home_url( $path = '' ) {
		return 'https://example.com' . $path;
	}
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) {
		$parsed = parse_url( $url );
		if ( -1 === $component ) {
			return $parsed;
		}
		$map = array( PHP_URL_SCHEME => 'scheme', PHP_URL_HOST => 'host', PHP_URL_PORT => 'port', PHP_URL_USER => 'user', PHP_URL_PASS => 'pass', PHP_URL_PATH => 'path', PHP_URL_QUERY => 'query', PHP_URL_FRAGMENT => 'fragment' );
		$key = $map[ $component ] ?? null;
		return $key && isset( $parsed[ $key ] ) ? $parsed[ $key ] : null;
	}
}
if ( ! function_exists( 'do_action' ) ) {
	function do_action( $tag ) {
		$args = func_get_args();
		array_shift( $args );
		if ( ! isset( $GLOBALS['__did_actions'] ) ) {
			$GLOBALS['__did_actions'] = array();
		}
		$GLOBALS['__did_actions'][ $tag ][] = $args;
	}
}
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $tag, $value ) {
		return $value;
	}
}
if ( ! function_exists( 'add_action' ) ) {
	function add_action( $tag, $cb = null, $priority = 10, $accepted_args = 1 ) {}
}
if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $tag, $cb = null, $priority = 10, $accepted_args = 1 ) {}
}
if ( ! function_exists( 'remove_action' ) ) {
	function remove_action( $tag, $cb = null, $priority = 10 ) {
		return true;
	}
}
// Records every path in $GLOBALS['__asc_deleted_files'] so tests can assert
// on deletions; WP_Mock can still redefine it per test (Patchwork).
if ( ! function_exists( 'wp_delete_file' ) ) {
	function wp_delete_file( $file ) {
		$GLOBALS['__asc_deleted_files'][] = $file;
		if ( is_file( $file ) ) {
			unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
	}
}
// Tiny in-memory cron fake: $GLOBALS['__asc_cron'][ $hook ] = list of
// array( timestamp, args ). Empty by default, so wp_next_scheduled() is
// false unless a test schedules something.
if ( ! function_exists( 'wp_next_scheduled' ) ) {
	function wp_next_scheduled( $hook, $args = array() ) {
		foreach ( isset( $GLOBALS['__asc_cron'][ $hook ] ) ? $GLOBALS['__asc_cron'][ $hook ] : array() as $event ) {
			if ( $event[1] === $args ) {
				return $event[0];
			}
		}
		return false;
	}
}
if ( ! function_exists( 'wp_schedule_single_event' ) ) {
	function wp_schedule_single_event( $ts, $hook, $args = array() ) {
		$GLOBALS['__asc_cron'][ $hook ][] = array( $ts, $args );
		return true;
	}
}
if ( ! function_exists( 'wp_schedule_event' ) ) {
	function wp_schedule_event( $ts, $recurrence, $hook ) {}
}
if ( ! function_exists( 'wp_unschedule_event' ) ) {
	function wp_unschedule_event( $ts, $hook, $args = array() ) {
		if ( empty( $GLOBALS['__asc_cron'][ $hook ] ) ) {
			return true;
		}
		foreach ( $GLOBALS['__asc_cron'][ $hook ] as $i => $event ) {
			if ( $event[0] === $ts && $event[1] === $args ) {
				unset( $GLOBALS['__asc_cron'][ $hook ][ $i ] );
			}
		}
		$GLOBALS['__asc_cron'][ $hook ] = array_values( $GLOBALS['__asc_cron'][ $hook ] );
		return true;
	}
}
if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
	function wp_clear_scheduled_hook( $hook ) {
		unset( $GLOBALS['__asc_cron'][ $hook ] );
	}
}
// User meta is empty unless a test opts in to an in-memory store by
// setting $GLOBALS['asc_ut_user_meta'] (an array); writes are then kept
// there and counted in $GLOBALS['asc_ut_user_meta_writes'];
// $GLOBALS['asc_ut_user_meta_fail'] makes update_user_meta() fail.
if ( ! function_exists( 'get_user_meta' ) ) {
	function get_user_meta( $user_id, $key, $single = false ) {
		if ( isset( $GLOBALS['asc_ut_user_meta'][ $user_id ][ $key ] ) ) {
			$value = $GLOBALS['asc_ut_user_meta'][ $user_id ][ $key ];
			return $single ? $value : array( $value );
		}
		return $single ? '' : array();
	}
}
if ( ! function_exists( 'update_user_meta' ) ) {
	function update_user_meta( $user_id, $key, $value, $prev_value = '' ) {
		// A test sets $GLOBALS['asc_ut_user_meta_fail'] to make every write fail.
		if ( ! empty( $GLOBALS['asc_ut_user_meta_fail'] ) ) {
			return false;
		}
		// Runs just before the write, as another process would.
		if ( isset( $GLOBALS['asc_ut_user_meta_race'] ) ) {
			$race = $GLOBALS['asc_ut_user_meta_race'];
			unset( $GLOBALS['asc_ut_user_meta_race'] );
			$race();
		}
		// Core only updates a row that still holds $prev_value.
		if ( ! empty( $prev_value ) && get_user_meta( $user_id, $key, true ) !== $prev_value ) {
			return false;
		}
		if ( isset( $GLOBALS['asc_ut_user_meta'] ) && is_array( $GLOBALS['asc_ut_user_meta'] ) ) {
			$GLOBALS['asc_ut_user_meta'][ $user_id ][ $key ] = $value;
			$GLOBALS['asc_ut_user_meta_writes']              = ( isset( $GLOBALS['asc_ut_user_meta_writes'] ) ? $GLOBALS['asc_ut_user_meta_writes'] : 0 ) + 1;
		}
		return true;
	}
}
if ( ! function_exists( 'add_user_meta' ) ) {
	function add_user_meta( $user_id, $key, $value, $unique = false ) {
		if ( $unique && isset( $GLOBALS['asc_ut_user_meta'][ $user_id ][ $key ] ) ) {
			return false;
		}
		return update_user_meta( $user_id, $key, $value );
	}
}
if ( ! function_exists( 'delete_user_meta' ) ) {
	function delete_user_meta( $user_id, $key ) {
		return true;
	}
}

// Plugin stubs reused by Application_Passwords tests.
if ( ! class_exists( 'AI_Site_Connector_Plugin' ) ) {
	class AI_Site_Connector_Plugin {
		public static function app_passwords_available() { return true; }
		public static function require_https() { return true; }
		public static function rest_api_restrictions() { return array(); }
		/** @var true|WP_Error|null What restore_activation() returns. */
		public static $restore_result = null;
		public static function restore_activation( $state, $silent ) { return self::$restore_result; }
	}
}
if ( ! class_exists( 'WP_Upgrader' ) ) {
	/** Only the option lock, kept in memory (R61UX-02). */
	class WP_Upgrader {
		/** @var array<string, int> Lock name => release timeout. */
		public static $locks = array();
		public static function create_lock( $lock_name, $release_timeout = null ) {
			if ( isset( self::$locks[ $lock_name ] ) ) {
				return false;
			}
			self::$locks[ $lock_name ] = (int) $release_timeout;
			return true;
		}
		public static function release_lock( $lock_name ) {
			unset( self::$locks[ $lock_name ] );
			return true;
		}
	}
}
if ( ! class_exists( 'AI_Site_Connector_Audit_Log' ) ) {
	class AI_Site_Connector_Audit_Log {
		const STATUS_SUCCESS = 'success';
		const STATUS_FAILURE = 'failure';
		const STATUS_INFO = 'info';
		const STATUS_DENIED = 'denied';
		// Mirrors of the real class's constants that the tools catalog reads.
		const TOOL_DEFAULT_LIMIT = 50;
		const TOOL_MAX_LIMIT     = 200;
		const DEFAULT_RETENTION  = 90;
		const RETENTION_OPTION   = 'ai_site_connector_log_retention_days';
		public static $recorded = array();
		public static $rows     = array();
		/** @var callable|null Test hook run after each record() (fires like the audit hook). */
		public static $on_record = null;
		public static function record( $action, $args = array() ) {
			self::$recorded[] = array( $action, $args );
			if ( null !== self::$on_record ) {
				call_user_func( self::$on_record, $action );
			}
		}
		public static function hash_ip( $ip ) { return ''; }
		/** @var array[] Arguments of every tool_query() call. */
		public static $tool_queries = array();
		/** @var array|WP_Error|null What tool_query() returns; null means an empty page. */
		public static $tool_result = null;
		public static function tool_query( $args = array() ) {
			self::$tool_queries[] = $args;
			if ( null !== self::$tool_result ) {
				return self::$tool_result;
			}
			return array( 'total' => 0, 'count' => 0, 'next_offset' => null, 'rows' => array() );
		}
		public static function table_name() { return 'wp_ai_site_connector_log'; }
		/** The real parser (R61API-02), loaded from the plugin source under another class name. */
		public static function parse_time_filter( $value ) {
			$real = 'ASC_Test_Real_Audit_Log_Time_Filter';
			if ( ! class_exists( $real, false ) ) {
				$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-audit-log.php' );
				$src = str_replace( 'class AI_Site_Connector_Audit_Log ', 'class ' . $real . ' ', $src, $count );
				if ( 1 !== $count ) {
					throw new RuntimeException( 'Audit log class declaration not found.' );
				}
				$file = tempnam( sys_get_temp_dir(), 'asc-audit-log-' );
				file_put_contents( $file, $src );
				require $file;
				unlink( $file );
			}
			return call_user_func( array( $real, 'parse_time_filter' ), $value );
		}
		/** @var array Rows since() returns (digest tests). */
		public static $since_rows = array();
		public static function since( $cutoff, $limit = 1000 ) {
			return array_slice( self::$since_rows, 0, (int) $limit );
		}
		public static function count( $filters = array() ) {
			return count( self::$since_rows );
		}
		public static function get_row( $id ) {
			return isset( self::$rows[ $id ] ) ? self::$rows[ $id ] : null;
		}
		// Retention card and handlers (R49UX-01, R49UX-02); tests redefine these.
		const MIN_KEEP_ROWS = 100;
		public static function prune_skipped() {
			return (bool) apply_filters( 'ai_site_connector_log_skip_prune', false );
		}
		public static function prune() {
			return 0;
		}
		public static function last_prune_error() {
			return '';
		}
		public static function retention_days() {
			return self::DEFAULT_RETENTION;
		}
		public static function clamp_retention( $days ) {
			$days = is_scalar( $days ) ? (int) $days : 0;
			return max( 1, min( 3650, $days <= 0 ? self::DEFAULT_RETENTION : $days ) );
		}
	}
}
if ( ! class_exists( 'WP_Site' ) ) {
	class WP_Site {
		public $blog_id  = '0';
		public $public   = '1';
		public $archived = '0';
		public $spam     = '0';
		public $deleted  = '0';
	}
}
if ( ! class_exists( 'WP_Application_Passwords' ) ) {
	class WP_Application_Passwords {
		public static $deleted_with = null;
		public static $items = array();
		/** @var array|null [ plaintext, item ] to return from a mint; null makes a mint fail the test. */
		public static $mint = null;
		public static function create_new_application_password( $user_id, $args = array() ) {
			if ( null === self::$mint ) {
				throw new \LogicException( 'Unexpected Application Password mint in a test that did not allow one.' );
			}
			return self::$mint;
		}
		/** @var mixed What delete_application_password() returns; a test may set a WP_Error. */
		public static $delete_result = true;
		public static function delete_application_password( $user_id, $uuid ) {
			self::$deleted_with = array( $user_id, $uuid );
			return self::$delete_result;
		}
		public static function get_user_application_passwords( $user_id ) {
			return self::$items;
		}
		public static function get_user_application_password( $user_id, $uuid ) {
			foreach ( self::$items as $item ) {
				if ( isset( $item['uuid'] ) && $item['uuid'] === $uuid ) {
					return $item;
				}
			}
			return null;
		}
	}
}
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public $code, $message, $data;
		public function __construct( $code = '', $message = '', $data = null ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}
		public function get_error_code() { return $this->code; }
		public function get_error_message() { return $this->message; }
		public function get_error_data() { return $this->data; }
	}
}
if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $v ) { return $v instanceof WP_Error; }
}

// Minimal REST stubs for the MCP transport tests (real WordPress wins when loaded).
if ( ! class_exists( 'WP_HTTP_Response' ) ) {
	class WP_HTTP_Response {
		public $data, $status, $headers = array();
		public function __construct( $data = null, $status = 200, $headers = array() ) {
			$this->data    = $data;
			$this->status  = $status;
			$this->headers = $headers;
		}
		public function get_data() { return $this->data; }
		public function set_data( $data ) { $this->data = $data; }
		public function get_status() { return $this->status; }
		public function set_status( $code ) { $this->status = (int) $code; }
		public function get_headers() { return $this->headers; }
		public function header( $key, $value ) { $this->headers[ $key ] = $value; }
	}
}
if ( ! class_exists( 'WP_REST_Response' ) ) {
	class WP_REST_Response extends WP_HTTP_Response {}
}
if ( ! class_exists( 'WP_REST_Request' ) ) {
	class WP_REST_Request {
		public $method, $route, $body = '', $headers = array(), $query = array(), $body_params = array();
		public function __construct( $method = '', $route = '' ) {
			$this->method = $method;
			$this->route  = $route;
		}
		public static function canonicalize_header_name( $key ) {
			return str_replace( '-', '_', strtolower( $key ) );
		}
		public function get_method() { return $this->method; }
		public function get_route() { return $this->route; }
		public function get_body() { return $this->body; }
		public function set_body( $body ) { $this->body = $body; }
		public function set_header( $key, $value ) { $this->headers[ self::canonicalize_header_name( $key ) ] = $value; }
		public function get_header( $key ) {
			$key = self::canonicalize_header_name( $key );
			return isset( $this->headers[ $key ] ) ? $this->headers[ $key ] : null;
		}
		public function get_query_params() { return $this->query; }
		public function set_query_params( $p ) { $this->query = $p; }
		public function set_body_params( $p ) { $this->body_params = $p; }
		public function get_params() { return array_merge( (array) $this->query, (array) $this->body_params ); }
	}
}
if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $data, $options = 0, $depth = 512 ) {
		return json_encode( $data, $options, $depth );
	}
}
if ( ! function_exists( 'rawurlencode_deep' ) ) {
	function rawurlencode_deep( $value ) {
		return is_array( $value ) ? array_map( 'rawurlencode_deep', $value ) : rawurlencode( (string) $value );
	}
}
if ( ! function_exists( 'untrailingslashit' ) ) {
	function untrailingslashit( $s ) {
		return rtrim( (string) $s, '/\\' );
	}
}
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $s ) {
		return htmlspecialchars( (string) $s, ENT_QUOTES );
	}
}

// Reset between tests via the testCase tearDown wherever needed.
$GLOBALS['__did_actions'] = array();
$GLOBALS['__asc_cron']     = array();
