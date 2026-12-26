<?php
/**
 * Minimal assertion harness for the in-WordPress integration suite.
 *
 * Deliberately tiny: no PHPUnit/WP test-suite install, so it runs in the
 * same disposable site the runtime smoke test already builds.
 *
 * @package AI_Site_Connector_Tests
 */

// phpcs:disable WordPress.WP.AlternativeFunctions,WordPress.Security.EscapeOutput,WordPress.PHP.DevelopmentFunctions

class ASC_IT_Failure extends Exception {}

$GLOBALS['asc_it_cases'] = array();

// Cases purge caches back to back; the agent purge cooldown (SEC2-17) is
// re-enabled only by the case that tests it.
add_filter( 'ai_site_connector_cache_purge_cooldown', '__return_zero' );

/**
 * Register a test case.
 *
 * @param string   $name Case name, shown in output.
 * @param callable $fn   Throws ASC_IT_Failure (via asc_assert*) on failure.
 */
function asc_it( $name, $fn ) {
	$GLOBALS['asc_it_cases'][] = array( $name, $fn );
}

function asc_assert( $cond, $message ) {
	if ( ! $cond ) {
		throw new ASC_IT_Failure( $message );
	}
}

function asc_assert_same( $expected, $actual, $message ) {
	if ( $expected !== $actual ) {
		throw new ASC_IT_Failure( $message . ' — expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
	}
}

/**
 * Snapshot everything a read-only/dry-run tool could plausibly mutate:
 * posts, postmeta, term relationships, options touched by the plugin.
 * Compared before/after to prove zero mutation.
 *
 * Bookkeeping rows are excluded: transients, cron, the last-request stamp,
 * dupscan caches and the per-credential rate-limit counters (asc_rl_*,
 * R5SEC-18), which every request, including a denied one, bumps.
 */
function asc_it_db_fingerprint() {
	global $wpdb;
	// phpcs:disable WordPress.DB.DirectDatabaseQuery
	$parts = array(
		$wpdb->get_var( "SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(post_modified_gmt), ''), ':', COALESCE(SUM(CRC32(CONCAT_WS('|', ID, post_title, post_name, post_status, post_content, post_excerpt, post_parent))), 0)) FROM {$wpdb->posts}" ),
		$wpdb->get_var( "SELECT CONCAT(COUNT(*), ':', COALESCE(SUM(CRC32(CONCAT_WS('|', post_id, meta_key, meta_value))), 0)) FROM {$wpdb->postmeta}" ),
		$wpdb->get_var( "SELECT CONCAT(COUNT(*), ':', COALESCE(SUM(CRC32(CONCAT_WS('|', object_id, term_taxonomy_id))), 0)) FROM {$wpdb->term_relationships}" ),
		$wpdb->get_var( "SELECT CONCAT(COUNT(*), ':', COALESCE(SUM(CRC32(CONCAT_WS('|', option_name, option_value))), 0)) FROM {$wpdb->options} WHERE option_name NOT LIKE '\\_transient%' AND option_name NOT LIKE '\\_site\\_transient%' AND option_name NOT LIKE 'ai\\_site\\_connector\\_dupscan\\_%' AND option_name NOT LIKE 'asc\\_rl\\_%' AND option_name NOT IN ('cron', 'ai_site_connector_last_request_at')" ),
	);
	// phpcs:enable
	return implode( '#', $parts );
}

/**
 * Dispatch a REST request in-process as the current user.
 *
 * @return WP_REST_Response
 */
function asc_it_rest( $method, $route, $params = array() ) {
	$req = new WP_REST_Request( $method, '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . $route );
	if ( 'GET' === $method ) {
		$req->set_query_params( $params );
	} else {
		$req->set_body_params( $params );
	}
	return asc_it_response( rest_do_request( $req ) );
}

/**
 * WordPress < 5.7 returns a rest_pre_dispatch WP_Error from dispatch()
 * unconverted; normalise to a WP_REST_Response like newer versions.
 *
 * @return WP_REST_Response
 */
function asc_it_response( $res ) {
	if ( is_wp_error( $res ) ) {
		$data   = $res->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 500;
		return new WP_REST_Response(
			array(
				'code'    => $res->get_error_code(),
				'message' => $res->get_error_message(),
				'data'    => $data,
			),
			$status
		);
	}
	return $res;
}

/**
 * Run a callable as a specific user, restoring the previous user afterwards.
 */
function asc_it_as_user( $user_id, $fn ) {
	$prev = get_current_user_id();
	wp_set_current_user( $user_id );
	try {
		return $fn();
	} finally {
		wp_set_current_user( $prev );
	}
}

/**
 * Create a user fixture with a role; returns the user ID.
 */
function asc_it_user( $role ) {
	$id = wp_insert_user(
		array(
			'user_login' => 'asc_it_' . $role . '_' . wp_generate_password( 6, false ),
			'user_pass'  => wp_generate_password( 24 ),
			'user_email' => 'asc-it-' . $role . '-' . wp_generate_password( 6, false ) . '@example.test',
			'role'       => $role,
		)
	);
	asc_assert( is_int( $id ), 'could not create ' . $role . ' fixture' );
	return $id;
}

/**
 * Block until at least $needed seconds remain in the current fixed window of
 * length $window (AI_Site_Connector_Rate_Limiter buckets by floor(time() /
 * $window)), so a check that makes several requests cannot straddle a window
 * edge. Sleeps at most $needed + 1 seconds, and only near an edge.
 *
 * @param int $window Window length in seconds.
 * @param int $needed Seconds the check needs inside one window.
 */
function asc_it_wait_for_window_room( $window, $needed = 15 ) {
	$window = max( 1, (int) $window );
	$left   = $window - ( time() % $window );
	if ( $left <= $needed ) {
		sleep( $left + 1 );
	}
}

function asc_it_delete_user( $id ) {
	require_once ABSPATH . 'wp-admin/includes/user.php';
	wp_delete_user( $id );
}

/**
 * Create a post fixture; returns the post ID.
 */
function asc_it_post( $args = array() ) {
	$id = wp_insert_post(
		array_merge(
			array(
				'post_title'   => 'ASC IT fixture',
				'post_content' => 'Fixture body.',
				'post_status'  => 'publish',
				'post_type'    => 'post',
			),
			$args
		),
		true
	);
	asc_assert( is_int( $id ) && $id > 0, 'could not create post fixture' );
	return $id;
}

/**
 * Run $fn with a filter attached, always detaching it afterwards.
 */
function asc_it_with_filter( $hook, $callback, $fn, $priority = 10, $accepted_args = 1 ) {
	add_filter( $hook, $callback, $priority, $accepted_args );
	try {
		return $fn();
	} finally {
		remove_filter( $hook, $callback, $priority );
	}
}

/**
 * Run $fn with tool permissions overridden, restoring the stored option.
 */
function asc_it_with_permissions( array $overrides, $fn ) {
	$key  = AI_Site_Connector_Permissions::OPTION_KEY;
	$prev = get_option( $key, null );
	update_option( $key, array_merge( (array) $prev, $overrides ) );
	try {
		return $fn();
	} finally {
		if ( null === $prev ) {
			delete_option( $key );
		} else {
			update_option( $key, $prev );
		}
	}
}

/**
 * Send a JSON-RPC message to the MCP endpoint in-process.
 *
 * @return array Decoded JSON-RPC response.
 */
function asc_it_mcp( $method, $params = array() ) {
	$req = new WP_REST_Request( 'POST', '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp' );
	$req->set_header( 'content-type', 'application/json' );
	$req->set_body(
		wp_json_encode(
			array(
				'jsonrpc' => '2.0',
				'id'      => 1,
				'method'  => $method,
				'params'  => (object) $params,
			)
		)
	);
	return (array) asc_it_response( rest_do_request( $req ) )->get_data();
}

/**
 * Decode the JSON text payload of an MCP tools/call result.
 *
 * @return array { is_error: bool, data: mixed }
 */
function asc_it_mcp_call( $tool, $arguments = array() ) {
	$res = asc_it_mcp(
		'tools/call',
		array(
			'name'      => $tool,
			'arguments' => (object) $arguments,
		)
	);
	asc_assert( isset( $res['result']['content'][0]['text'] ), 'MCP tools/call returned no content: ' . wp_json_encode( $res ) );
	return array(
		'is_error' => ! empty( $res['result']['isError'] ),
		'data'     => json_decode( $res['result']['content'][0]['text'], true ),
	);
}

/**
 * Drive a resumable duplicate scan to completion.
 *
 * @return array|WP_Error
 */
function asc_it_duplicates( $args = array() ) {
	$scan_id = '';
	for ( $i = 0; $i < 200; $i++ ) {
		$res = AI_Site_Connector_Media_Audit::duplicates( array_merge( $args, array( 'scan_id' => $scan_id ) ) );
		if ( is_wp_error( $res ) || $res['complete'] ) {
			return $res;
		}
		$scan_id = $res['scan_id'];
	}
	asc_assert( false, 'duplicate scan did not complete' );
}

/**
 * Run one case and return null on success or the failure text.
 *
 * R15QA-02: a deprecation or warning raised from plugin or test code while
 * the case runs fails the case. Before, only thrown Throwables counted, so a
 * PHP 8.5 deprecation printed and the suite still passed. Errors silenced
 * with @ or excluded by error_reporting, and errors from WordPress core,
 * vendor/ or node_modules/, keep PHP's normal handling.
 *
 * @param callable $fn Case body.
 * @return string|null
 */
function asc_it_run_case( $fn ) {
	$root     = str_replace( '\\', '/', dirname( __DIR__, 2 ) ) . '/';
	$recorded = array();
	$levels   = E_DEPRECATED | E_USER_DEPRECATED | E_WARNING | E_USER_WARNING;
	set_error_handler(
		static function ( $errno, $errstr, $errfile = '', $errline = 0 ) use ( $root, $levels, &$recorded ) {
			if ( ! ( $errno & $levels ) || ! ( error_reporting() & $errno ) ) {
				return false;
			}
			$file = str_replace( '\\', '/', (string) $errfile );
			if ( ! asc_it_is_own_file( $file, $root ) ) {
				return false;
			}
			$recorded[] = sprintf( '%s: %s at %s:%d', asc_it_error_label( $errno ), $errstr, $file, $errline );
			return true;
		}
	);
	$failure = null;
	try {
		$fn();
	} catch ( Throwable $e ) {
		$failure = $e->getMessage();
		if ( ! ( $e instanceof ASC_IT_Failure ) ) {
			$failure .= "\n       at " . $e->getFile() . ':' . $e->getLine();
		}
	} finally {
		restore_error_handler();
		// A case that signed in as an AI client must not leave it behind:
		// the next case runs as the runner's own user, and since R38SEC-01
		// an AI client loses unfiltered_html, so kses is re-initialised too.
		if ( class_exists( 'AI_Site_Connector_App_Password_Resolver' ) ) {
			AI_Site_Connector_App_Password_Resolver::reset_cache();
		}
		if ( function_exists( 'kses_init' ) ) {
			kses_init();
		}
	}
	if ( null === $failure && $recorded ) {
		$failure = 'raised ' . implode( "\n       raised ", $recorded );
	}
	return $failure;
}

/**
 * Whether a file belongs to the plugin or its tests (not vendor/, node_modules/
 * or anything outside the plugin directory), or is the site guard the plugin
 * installs as a must-use plugin (R17QA-03).
 *
 * @param string $file Normalized path.
 * @param string $root Normalized plugin root with a trailing slash.
 * @return bool
 */
function asc_it_is_own_file( $file, $root ) {
	if ( '/mu-plugins/ai-site-connector-site-guard.php' === substr( $file, -strlen( '/mu-plugins/ai-site-connector-site-guard.php' ) ) ) {
		return true;
	}
	if ( 0 !== strpos( $file, $root ) ) {
		return false;
	}
	return ! preg_match( '#^(vendor|node_modules)/#', substr( $file, strlen( $root ) ) );
}

function asc_it_error_label( $errno ) {
	switch ( $errno ) {
		case E_DEPRECATED:
			return 'E_DEPRECATED';
		case E_USER_DEPRECATED:
			return 'E_USER_DEPRECATED';
		case E_WARNING:
			return 'E_WARNING';
		case E_USER_WARNING:
			return 'E_USER_WARNING';
	}
	return 'E_' . $errno;
}

function asc_it_run() {
	$filter = (string) getenv( 'ASC_IT_FILTER' );
	$pass   = 0;
	$fail   = 0;
	foreach ( $GLOBALS['asc_it_cases'] as $case ) {
		list( $name, $fn ) = $case;
		if ( '' !== $filter && false === strpos( $name, $filter ) ) {
			continue;
		}
		$failure = asc_it_run_case( $fn );
		if ( null === $failure ) {
			++$pass;
			fwrite( STDOUT, "  ok   {$name}\n" );
		} else {
			++$fail;
			fwrite( STDOUT, "  FAIL {$name}: {$failure}\n" );
		}
	}
	fwrite( STDOUT, sprintf( "integration: %d passed, %d failed\n", $pass, $fail ) );
	if ( 0 === $pass + $fail ) {
		fwrite( STDERR, "integration: no cases executed\n" );
		return 1;
	}
	return $fail > 0 ? 1 : 0;
}
