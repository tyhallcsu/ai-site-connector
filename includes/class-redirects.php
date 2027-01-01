<?php
/**
 * Redirect create / delete for the Redirection and Rank Math plugins
 * (FEAT-17). Shared by REST (/redirects, /redirects/delete), MCP
 * (wp_create_redirect, wp_delete_redirect) and WP-CLI
 * (wp ai-connector redirect-create | redirect-delete).
 *
 * Safety:
 *  - Dry run by default: validates and returns what would be written.
 *  - Administrators only (manage_options), dry runs included: redirects
 *    are site configuration and a dry run reveals existing rules.
 *  - Real writes also need the `manage_redirects` tool permission (default
 *    OFF) and are refused in read-only mode.
 *  - Exact-match sources only (no regex), relative to this site; the site
 *    root (and /index.php), wp-admin / wp-login.php and REST paths
 *    (/wp-json and any ?rest_route= query) are refused so a redirect
 *    cannot lock anyone out or hijack the REST / MCP endpoint. A source that already has a
 *    redirect in any writable plugin is refused (409) instead of
 *    shadowing it.
 *  - Uses the plugin's own API when it is loaded, so its caches and hooks
 *    stay consistent; otherwise writes its table directly. Every write is
 *    read back before it is reported as applied.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Redirects {

	/** Plugins this service can write, in preference order. */
	const WRITABLE = array( 'redirection', 'rankmath' );

	/** HTTP status codes accepted for new redirects. */
	const CODES = array( 301, 302, 307, 308 );

	/** Longest accepted source / target. */
	const MAX_URL_LENGTH = 2000;

	/** Existing redirects followed from a new target when checking for loops. */
	const MAX_CHAIN_HOPS = 10;

	/** Source paths that must never be redirected. */
	const PROTECTED_PREFIXES = array( '/wp-admin', '/wp-login.php', '/wp-json', '/xmlrpc.php', '/wp-cron.php' );

	/**
	 * Exact source paths that must never be redirected: core's admin-location
	 * shortcuts (wp_redirect_admin_locations() sends them to wp-login.php or
	 * wp-admin on a 404, but a redirect rule would fire first and could send
	 * people typing site/login or site/admin to another host).
	 */
	const PROTECTED_PATHS = array( '/login', '/login.php', '/wp-login', '/admin', '/dashboard' );

	/**
	 * Active redirect plugins whose data store this service can write.
	 *
	 * @return string[]
	 */
	public static function writable_plugins() {
		$out = array();
		foreach ( AI_Site_Connector_Diagnostics::redirect_plugins_present() as $plugin ) {
			if ( in_array( $plugin, self::WRITABLE, true ) && self::table_exists( self::table( $plugin ) ) ) {
				$out[] = $plugin;
			}
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return array_search( $a, self::WRITABLE, true ) - array_search( $b, self::WRITABLE, true );
			}
		);
		return $out;
	}

	/**
	 * Create a redirect. Dry run by default.
	 *
	 * @param array $args {
	 *   @type string $source      Path on this site (or a URL on this host), e.g. /old-page.
	 *   @type string $target      Path on this site or an absolute http(s) URL.
	 *   @type int    $status_code 301 (default), 302, 307 or 308.
	 *   @type string $plugin      redirection|rankmath. Default: the plugin the redirects
	 *                             export lists, else the first writable one.
	 *   @type bool   $dry_run     Default true.
	 * }
	 * @return array|WP_Error
	 */
	public static function create( array $args ) {
		$dry_run = ! isset( $args['dry_run'] ) || rest_sanitize_boolean( $args['dry_run'] );
		$gate    = self::admin_gate();
		if ( is_wp_error( $gate ) ) {
			return $gate;
		}
		$plugin = self::pick_plugin( isset( $args['plugin'] ) ? (string) $args['plugin'] : '' );
		if ( is_wp_error( $plugin ) ) {
			return $plugin;
		}
		$source = self::normalize_source( isset( $args['source'] ) ? $args['source'] : '' );
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		$target = self::normalize_target( isset( $args['target'] ) ? $args['target'] : '' );
		if ( is_wp_error( $target ) ) {
			return $target;
		}
		if ( self::same_location( $source, $target ) ) {
			return self::error( 'asc_redirect_loop', 'source and target are the same location.', 400 );
		}
		$code = isset( $args['status_code'] ) && '' !== (string) $args['status_code'] ? (int) $args['status_code'] : 301;
		if ( ! in_array( $code, self::CODES, true ) ) {
			return self::error( 'asc_redirect_invalid_code', 'status_code must be one of 301, 302, 307, 308.', 400 );
		}
		// Every writable plugin is checked, not just the chosen one: with two
		// redirect plugins active, a rule in either would shadow (or be
		// shadowed by) the new one.
		$check_plugins = array_unique( array_merge( array( $plugin ), self::writable_plugins() ) );
		foreach ( $check_plugins as $other ) {
			$existing = self::find_by_source( $other, $source );
			if ( null !== $existing ) {
				return self::error( 'asc_redirect_exists', sprintf( 'A %s redirect for this source already exists; delete it first.', $other ), 409, array( 'redirect' => $existing ) );
			}
		}
		$loop = self::find_loop( $check_plugins, $source, $target );
		if ( null !== $loop ) {
			return self::error( 'asc_redirect_loop', 'An existing redirect chain from the target leads back to the source (redirect loop).', 400, array( 'redirect' => $loop ) );
		}

		$redirect = array(
			'id'          => 0,
			'source'      => $source,
			'target'      => $target,
			'status_code' => $code,
			'match_type'  => 'exact',
			'enabled'     => true,
			'plugin'      => $plugin,
		);
		$response = array(
			'applied'  => false,
			'dry_run'  => $dry_run,
			'reason'   => 'dry_run',
			'plugin'   => $plugin,
			'redirect' => $redirect,
		);
		if ( $dry_run ) {
			return $response;
		}
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_MANAGE_REDIRECTS, array( 'source' => $source ) );
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		$id  = 'redirection' === $plugin ? self::insert_redirection( $source, $target, $code ) : self::insert_rankmath( $source, $target, $code );
		$row = $id > 0 ? self::find( $plugin, $id ) : null;
		// Compared loosely: the plugin's own API may normalise case or slashes.
		if ( null === $row || self::compare_key( '/' . ltrim( $row['source'], '/' ) ) !== self::compare_key( $source ) || '' === $row['target'] ) {
			if ( $id > 0 ) {
				self::remove( $plugin, $id );
			}
			self::audit( 'redirect_create_failed', AI_Site_Connector_Audit_Log::STATUS_FAILURE, sprintf( 'Redirect %s -> %s could not be stored in %s.', $source, $target, $plugin ) );
			return self::error( 'asc_redirect_write_failed', 'The redirect could not be stored.', 500 );
		}
		self::audit( 'redirect_created', AI_Site_Connector_Audit_Log::STATUS_SUCCESS, sprintf( 'Redirect #%d %s -> %s (%d) created in %s.', $id, $source, $target, $code, $plugin ) );
		$response['applied']  = true;
		$response['reason']   = 'ok';
		$response['redirect'] = $row;
		return $response;
	}

	/**
	 * Delete one redirect by id. Dry run by default.
	 *
	 * @param array $args { id: int, plugin?: string, dry_run?: bool }
	 * @return array|WP_Error
	 */
	public static function delete( array $args ) {
		$dry_run = ! isset( $args['dry_run'] ) || rest_sanitize_boolean( $args['dry_run'] );
		$gate    = self::admin_gate();
		if ( is_wp_error( $gate ) ) {
			return $gate;
		}
		$plugin = self::pick_plugin( isset( $args['plugin'] ) ? (string) $args['plugin'] : '' );
		if ( is_wp_error( $plugin ) ) {
			return $plugin;
		}
		$id  = isset( $args['id'] ) ? (int) $args['id'] : 0;
		$row = $id > 0 ? self::find( $plugin, $id ) : null;
		if ( null === $row ) {
			return self::error( 'asc_redirect_not_found', sprintf( 'No %s redirect with id %d.', $plugin, $id ), 404 );
		}
		$response = array(
			'applied'  => false,
			'dry_run'  => $dry_run,
			'reason'   => 'dry_run',
			'plugin'   => $plugin,
			'redirect' => $row,
		);
		if ( $dry_run ) {
			return $response;
		}
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_MANAGE_REDIRECTS, array( 'redirect_id' => $id ) );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		self::remove( $plugin, $id );
		if ( null !== self::find( $plugin, $id ) ) {
			self::audit( 'redirect_delete_failed', AI_Site_Connector_Audit_Log::STATUS_FAILURE, sprintf( 'Redirect #%d could not be deleted from %s.', $id, $plugin ) );
			return self::error( 'asc_redirect_write_failed', 'The redirect could not be deleted.', 500 );
		}
		self::audit( 'redirect_deleted', AI_Site_Connector_Audit_Log::STATUS_SUCCESS, sprintf( 'Redirect #%d %s -> %s deleted from %s.', $id, $row['source'], $row['target'], $plugin ) );
		$response['applied'] = true;
		$response['reason']  = 'ok';
		return $response;
	}

	/**
	 * The redirect a published post's slug change calls for, or null
	 * (FEAT-17, FEAT-18). Used by content updates to hand the agent a
	 * ready-made 301: source/target go straight into wp_create_redirect;
	 * from/to are kept for older clients.
	 *
	 * @param WP_Post|null $post     Post before the change.
	 * @param string       $new_slug Slug after the change.
	 * @return array|null { source, target, from, to, old_url, new_url, status_code, note, writable_plugins (administrators only) }
	 */
	public static function suggestion_for_slug_change( $post, $new_slug ) {
		$new_slug = (string) $new_slug;
		if ( ! ( $post instanceof WP_Post ) || 'publish' !== $post->post_status || '' === $new_slug || $new_slug === $post->post_name ) {
			return null;
		}
		$old             = get_permalink( $post );
		$moved           = clone $post;
		$moved->post_name = $new_slug;
		$new             = get_permalink( $moved );
		if ( ! $old || ! $new || $old === $new ) {
			return null; // Plain permalinks: the URL does not carry the slug.
		}
		$from = (string) wp_parse_url( $old, PHP_URL_PATH );
		$to   = (string) wp_parse_url( $new, PHP_URL_PATH );
		$from = '' === $from ? '/' : $from;
		$to   = '' === $to ? '/' : $to;
		if ( $from === $to ) {
			return null;
		}
		$suggestion = array(
			'source'      => $from,
			'target'      => $to,
			'from'        => $from,
			'to'          => $to,
			'old_url'     => $old,
			'new_url'     => $new,
			'status_code' => 301,
			'note'        => 'This post is published, so its old URL will stop working. Pass source and target to wp_create_redirect (or add the 301 in your redirect plugin) to keep links and search rankings. wp_redirects lists existing redirects.',
		);
		// Only administrators can create redirects, so only they see which
		// redirect plugins are writable.
		if ( current_user_can( 'manage_options' ) ) {
			$suggestion['writable_plugins'] = self::writable_plugins();
		}
		return $suggestion;
	}

	// --- validation -----------------------------------------------------------

	private static function admin_gate() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return self::error( 'rest_forbidden', 'Managing redirects needs an administrator (manage_options).', 403 );
		}
		return true;
	}

	/**
	 * @return string|WP_Error
	 */
	private static function pick_plugin( $requested ) {
		$writable = self::writable_plugins();
		if ( '' === $requested ) {
			if ( count( $writable ) > 1 ) {
				// Several writable plugins: default to the one the redirects
				// export (wp_redirects) lists, so an id read from the export
				// always addresses that plugin's row, never another plugin's.
				$export = AI_Site_Connector_Diagnostics::redirects( array( 'limit' => 1 ) );
				if ( isset( $export['plugin_detected'] ) && in_array( $export['plugin_detected'], $writable, true ) ) {
					return $export['plugin_detected'];
				}
			}
			return $writable ? $writable[0] : self::error( 'asc_redirect_no_plugin', 'No supported redirect plugin is active (Redirection or Rank Math with its redirections module).', 409, array( 'supported' => self::WRITABLE ) );
		}
		if ( ! in_array( $requested, self::WRITABLE, true ) ) {
			return self::error( 'asc_redirect_unsupported_plugin', 'plugin must be redirection or rankmath.', 400, array( 'supported' => self::WRITABLE ) );
		}
		if ( ! in_array( $requested, $writable, true ) ) {
			return self::error( 'asc_redirect_no_plugin', sprintf( '%s is not active, or its redirect table is missing.', $requested ), 409, array( 'writable_plugins' => $writable ) );
		}
		return $requested;
	}

	/**
	 * Absolute path (with optional query) on this site.
	 *
	 * @return string|WP_Error
	 */
	private static function normalize_source( $raw ) {
		$raw = is_scalar( $raw ) ? trim( (string) $raw ) : '';
		if ( '' === $raw || strlen( $raw ) > self::MAX_URL_LENGTH || preg_match( '/[\x00-\x20\x7f]/', $raw ) ) {
			return self::error( 'asc_redirect_invalid_source', 'source must be a path on this site, e.g. /old-page (no spaces or control characters).', 400 );
		}
		$parts = wp_parse_url( $raw );
		if ( ! is_array( $parts ) || isset( $parts['fragment'] ) ) {
			return self::error( 'asc_redirect_invalid_source', 'source must be a path on this site, e.g. /old-page.', 400 );
		}
		if ( isset( $parts['host'] ) || isset( $parts['scheme'] ) ) {
			$home = wp_parse_url( home_url() );
			if ( empty( $parts['host'] ) || ! is_array( $home ) || empty( $home['host'] ) || strtolower( $parts['host'] ) !== strtolower( $home['host'] ) ) {
				return self::error( 'asc_redirect_invalid_source', 'source must be on this site.', 400 );
			}
		}
		$path = isset( $parts['path'] ) ? (string) $parts['path'] : '';
		if ( '' === $path || '/' !== $path[0] ) {
			return self::error( 'asc_redirect_invalid_source', 'source must start with /.', 400 );
		}
		// Servers, and redirect plugins that decode before matching, treat
		// /wp%2Dlogin.php as /wp-login.php, so the protected paths are checked
		// on the decoded path as well as the raw one (R62SEC-03).
		$decoded = self::decode_path( $path );
		// An encoded (back)slash changes the path's structure once decoded.
		if ( preg_match_all( '#[/\\\\]#', $path ) !== preg_match_all( '#[/\\\\]#', $decoded ) ) {
			return self::error( 'asc_redirect_invalid_source', 'source must not contain encoded slashes (%2F or %5C).', 400 );
		}
		if ( preg_match( '#[/\\\\]\.{1,2}(?:[/\\\\?\#]|$)#D', $decoded ) ) {
			return self::error( 'asc_redirect_invalid_source', 'source must not contain . or .. path segments, encoded or not.', 400 );
		}
		// An encoded ? or # ends the path once decoded.
		$decoded_main = substr( $decoded, 0, strcspn( $decoded, '?#' ) );
		$candidates   = array_unique( array( strtolower( $path ), strtolower( $decoded_main ) ) );
		// WordPress may live in a subdirectory (subdirectory install or a
		// subdirectory-multisite subsite): guard the root and the protected
		// paths under the domain root, the home path and the site path.
		$prefixes = self::PROTECTED_PREFIXES;
		$rest     = function_exists( 'rest_get_url_prefix' ) ? trim( strtolower( (string) rest_get_url_prefix() ), '/' ) : '';
		if ( '' !== $rest ) {
			$prefixes[] = '/' . $rest;
		}
		// PATH_INFO permalinks (/index.php/%postname%/) serve REST under
		// /index.php/<rest prefix>, which is what rest_url() returns there.
		foreach ( array_unique( array( 'wp-json', $rest ) ) as $rest_prefix ) {
			if ( '' !== $rest_prefix ) {
				$prefixes[] = '/index.php/' . $rest_prefix;
			}
		}
		// rest_route in the query string reaches the REST API (and the MCP
		// endpoint) on any path, and is what rest_url() returns on plain
		// permalinks, so it is protected like the /wp-json prefix.
		$queries = array( isset( $parts['query'] ) ? (string) $parts['query'] : '' );
		if ( '?' === substr( $decoded, strlen( $decoded_main ), 1 ) ) {
			$queries[] = substr( $decoded, strlen( $decoded_main ) + 1 );
		}
		foreach ( $queries as $query_string ) {
			$query = array();
			parse_str( $query_string, $query );
			foreach ( array_keys( $query ) as $key ) {
				if ( 'rest_route' === strtolower( (string) $key ) ) {
					return self::error( 'asc_redirect_protected_source', 'REST API URLs (?rest_route=) cannot be redirected.', 400 );
				}
			}
		}
		foreach ( $candidates as $lower ) {
			foreach ( self::base_paths() as $base ) {
				// index.php is the front controller: it serves the site root
				// (and REST on plain permalinks), so it is guarded like the root.
				if ( in_array( self::compare_key( $lower ), array( self::compare_key( $base . '/' ), self::compare_key( $base . '/index.php' ) ), true ) ) {
					return self::error( 'asc_redirect_protected_source', 'The site root cannot be redirected.', 400 );
				}
				foreach ( self::PROTECTED_PATHS as $shortcut ) {
					$full = $base . $shortcut;
					if ( rtrim( $lower, '/' ) === $full ) {
						return self::error( 'asc_redirect_protected_source', sprintf( '%s cannot be redirected: WordPress sends it to the login screen or dashboard.', $full ), 400 );
					}
				}
				foreach ( $prefixes as $prefix ) {
					$full = $base . $prefix;
					if ( $lower === $full || 0 === strpos( $lower, $full . '/' ) || 0 === strpos( $lower, $full . '?' ) ) {
						return self::error( 'asc_redirect_protected_source', sprintf( '%s cannot be redirected.', $full ), 400 );
					}
				}
			}
		}
		return $path . ( isset( $parts['query'] ) && '' !== $parts['query'] ? '?' . $parts['query'] : '' );
	}

	/** Percent-decode until stable, so double encoding (%252D) is undone too. */
	private static function decode_path( $path ) {
		$path = (string) $path;
		do {
			$before = $path;
			$path   = rawurldecode( $before );
		} while ( $path !== $before );
		return $path;
	}

	/**
	 * Lowercase path prefixes WordPress is served under, without trailing
	 * slash: '' (domain root) plus the home and site URL paths, each as
	 * written and percent-decoded.
	 *
	 * @return string[]
	 */
	private static function base_paths() {
		$bases = array( '' );
		foreach ( array( home_url( '/' ), site_url( '/' ) ) as $url ) {
			$path = (string) wp_parse_url( $url, PHP_URL_PATH );
			foreach ( array( $path, self::decode_path( $path ) ) as $form ) {
				$base = rtrim( strtolower( $form ), '/' );
				if ( ! in_array( $base, $bases, true ) ) {
					$bases[] = $base;
				}
			}
		}
		return $bases;
	}

	/**
	 * Path on this site or absolute http(s) URL.
	 *
	 * @return string|WP_Error
	 */
	private static function normalize_target( $raw ) {
		$raw = is_scalar( $raw ) ? trim( (string) $raw ) : '';
		if ( '' === $raw || strlen( $raw ) > self::MAX_URL_LENGTH || preg_match( '/[\x00-\x20\x7f]/', $raw ) ) {
			return self::error( 'asc_redirect_invalid_target', 'target must be a path starting with / or an absolute http(s) URL.', 400 );
		}
		if ( '/' === $raw[0] && ( ! isset( $raw[1] ) || '/' !== $raw[1] ) ) {
			return $raw;
		}
		$url    = esc_url_raw( $raw, array( 'http', 'https' ) );
		$scheme = '' === $url ? '' : strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$host   = '' === $url ? '' : (string) wp_parse_url( $url, PHP_URL_HOST );
		// Scheme required: a protocol-relative //host target is refused.
		if ( '' === $url || ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === $host || $url !== $raw ) {
			return self::error( 'asc_redirect_invalid_target', 'target must be a path starting with / or an absolute http(s) URL.', 400 );
		}
		return $url;
	}

	private static function same_location( $source, $target ) {
		$local = self::local_path( $target );
		return null !== $local && self::compare_key( $source ) === self::compare_key( $local );
	}

	/**
	 * Path (with query) of a target on this site, or null for an off-site URL.
	 *
	 * @param string $target Path or absolute URL.
	 * @return string|null
	 */
	private static function local_path( $target ) {
		$target = (string) $target;
		if ( '' === $target ) {
			return null;
		}
		if ( '/' === $target[0] && ( ! isset( $target[1] ) || '/' !== $target[1] ) ) {
			return $target;
		}
		$host = (string) wp_parse_url( $target, PHP_URL_HOST );
		$home = wp_parse_url( home_url() );
		if ( '' === $host || ! is_array( $home ) || empty( $home['host'] ) || strtolower( $host ) !== strtolower( $home['host'] ) ) {
			return null;
		}
		$query = (string) wp_parse_url( $target, PHP_URL_QUERY );
		return '/' . ltrim( (string) wp_parse_url( $target, PHP_URL_PATH ), '/' ) . ( '' !== $query ? '?' . $query : '' );
	}

	/**
	 * Follow existing redirects from $target; return the rule that sends the
	 * chain back to $source (a loop once the new rule exists), or null.
	 *
	 * @param string[] $plugins Plugins whose rules are followed.
	 * @param string   $source  New rule's source.
	 * @param string   $target  New rule's target.
	 * @return array|null
	 */
	private static function find_loop( array $plugins, $source, $target ) {
		$source_key = self::compare_key( $source );
		$seen       = array();
		$current    = self::local_path( $target );
		for ( $hop = 0; null !== $current && $hop < self::MAX_CHAIN_HOPS; $hop++ ) {
			$key = self::compare_key( $current );
			if ( isset( $seen[ $key ] ) ) {
				return null;
			}
			$seen[ $key ] = true;
			$next         = null;
			foreach ( $plugins as $plugin ) {
				$next = self::find_by_source( $plugin, $current );
				if ( null !== $next ) {
					break;
				}
			}
			if ( null === $next ) {
				return null;
			}
			$current = self::local_path( $next['target'] );
			if ( null !== $current && self::compare_key( $current ) === $source_key ) {
				return $next;
			}
		}
		return null;
	}

	/** Case- and trailing-slash-insensitive comparison key. */
	private static function compare_key( $path ) {
		$path = strtolower( (string) $path );
		$q    = strpos( $path, '?' );
		$main = false === $q ? $path : substr( $path, 0, $q );
		$rest = false === $q ? '' : substr( $path, $q );
		return '/' . trim( $main, '/' ) . $rest;
	}

	// --- storage --------------------------------------------------------------

	private static function table( $plugin ) {
		global $wpdb;
		return 'redirection' === $plugin ? $wpdb->prefix . 'redirection_items' : $wpdb->prefix . 'rank_math_redirections';
	}

	private static function table_exists( $table ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.DirectQuery
		return (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === (string) $table;
	}

	/** Source as the plugin stores it: Rank Math keeps patterns without the leading slash. */
	private static function stored_source( $plugin, $source ) {
		return 'rankmath' === $plugin ? ltrim( $source, '/' ) : $source;
	}

	/**
	 * One stored redirect in the export row shape, or null. Reads the
	 * database every time.
	 *
	 * @phpstan-impure
	 * @return array|null
	 */
	public static function find( $plugin, $id ) {
		foreach ( self::rows( $plugin, (int) $id ) as $row ) {
			return $row;
		}
		return null;
	}

	/**
	 * Existing redirect whose source matches (any of its sources), or null.
	 */
	private static function find_by_source( $plugin, $source ) {
		$key   = self::compare_key( $source );
		$after = 0;
		do {
			$last = $after;
			foreach ( self::rows( $plugin, 0, $after, $last ) as $row ) {
				$sources = array( $row['source'] );
				foreach ( $row['additional_sources'] as $extra ) {
					$sources[] = $extra['source'];
				}
				foreach ( $sources as $candidate ) {
					if ( self::compare_key( '/' . ltrim( (string) $candidate, '/' ) ) === $key ) {
						return $row;
					}
				}
			}
			$more  = $last > $after;
			$after = $last;
		} while ( $more );
		return null;
	}

	/**
	 * Rows of one plugin's table: one id, or (id 0) one page of exact-match
	 * rows with id greater than $after. Pages hold at most 5000 raw rows;
	 * $last receives the highest raw id read (unchanged when the page is
	 * empty), so callers walk the whole table by keyset.
	 *
	 * @param string $plugin Plugin key.
	 * @param int    $id     Row id, or 0 for a page of rows.
	 * @param int    $after  Keyset cursor for id 0.
	 * @param int    $last   Out: highest raw id read.
	 * @return array[]
	 */
	private static function rows( $plugin, $id, $after = 0, &$last = 0 ) {
		global $wpdb;
		$id    = (int) $id;
		$after = (int) $after;
		$out   = array();
		if ( 'redirection' === $plugin ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is the site prefix plus a fixed name; id 0 selects every row.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, url, action_data, action_code, regex, status FROM {$wpdb->prefix}redirection_items WHERE ( %d = 0 OR id = %d ) AND id > %d ORDER BY id ASC LIMIT 5000", $id, $id, $after ), ARRAY_A );
			foreach ( (array) $rows as $row ) {
				$last = max( (int) $last, (int) $row['id'] );
				if ( 0 === $id && ! empty( $row['regex'] ) ) {
					continue;
				}
				$out[] = array(
					'id'                 => (int) $row['id'],
					'source'             => (string) $row['url'],
					'target'             => (string) $row['action_data'],
					'status_code'        => (int) $row['action_code'],
					'match_type'         => ! empty( $row['regex'] ) ? 'regex' : 'exact',
					'enabled'            => ! isset( $row['status'] ) || 'enabled' === $row['status'],
					'plugin'             => 'redirection',
					'additional_sources' => array(),
				);
			}
			return $out;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is the site prefix plus a fixed name; id 0 selects every row.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, sources, url_to, header_code, status FROM {$wpdb->prefix}rank_math_redirections WHERE ( %d = 0 OR id = %d ) AND id > %d ORDER BY id ASC LIMIT 5000", $id, $id, $after ), ARRAY_A );
		foreach ( (array) $rows as $row ) {
			$last    = max( (int) $last, (int) $row['id'] );
			$raw     = (string) $row['sources'];
			$sources = is_serialized( $raw ) ? @unserialize( $raw, array( 'allowed_classes' => false ) ) : null; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Third-party table; objects refused.
			$parsed  = array();
			foreach ( is_array( $sources ) ? $sources : array() as $src ) {
				if ( is_array( $src ) && isset( $src['pattern'] ) && is_scalar( $src['pattern'] ) ) {
					$parsed[] = array(
						'source'     => (string) $src['pattern'],
						'match_type' => isset( $src['comparison'] ) && is_scalar( $src['comparison'] ) ? (string) $src['comparison'] : 'exact',
					);
				}
			}
			if ( 0 === $id ) {
				$parsed = array_values(
					array_filter(
						$parsed,
						static function ( $s ) {
							return 'exact' === $s['match_type'];
						}
					)
				);
				if ( empty( $parsed ) ) {
					continue;
				}
			}
			$primary = $parsed ? array_shift( $parsed ) : array(
				'source'     => '',
				'match_type' => 'exact',
			);
			$out[]   = array(
				'id'                 => (int) $row['id'],
				'source'             => $primary['source'],
				'target'             => (string) $row['url_to'],
				'status_code'        => (int) $row['header_code'],
				'match_type'         => $primary['match_type'],
				'enabled'            => 'active' === $row['status'],
				'plugin'             => 'rankmath',
				'additional_sources' => $parsed,
			);
		}
		return $out;
	}

	/**
	 * @return int New id, 0 on failure.
	 */
	private static function insert_redirection( $source, $target, $code ) {
		global $wpdb;
		$group = self::redirection_group();
		if ( class_exists( 'Red_Item' ) && is_callable( array( 'Red_Item', 'create' ) ) ) {
			$item = Red_Item::create(
				array(
					'url'         => $source,
					'action_data' => array( 'url' => $target ),
					'action_type' => 'url',
					'action_code' => $code,
					'match_type'  => 'url',
					'group_id'    => $group,
					'regex'       => false,
				)
			);
			return is_object( $item ) && is_callable( array( $item, 'get_id' ) ) ? (int) $item->get_id() : 0;
		}
		$path  = strtolower( (string) wp_parse_url( $source, PHP_URL_PATH ) );
		$match = '/' === $path ? '/' : untrailingslashit( $path );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Redirection's own table; its API is not loaded.
		$ok = $wpdb->insert(
			self::table( 'redirection' ),
			array(
				'url'         => $source,
				'match_url'   => $match,
				'match_data'  => wp_json_encode(
					array(
						'source' => array(
							'flag_query'    => 'exact',
							'flag_case'     => false,
							'flag_trailing' => false,
							'flag_regex'    => false,
						),
					)
				),
				'regex'       => 0,
				'position'    => 0,
				'last_count'  => 0,
				'last_access' => '1970-01-01 00:00:00',
				'group_id'    => $group,
				'status'      => 'enabled',
				'action_type' => 'url',
				'action_code' => $code,
				'action_data' => $target,
				'match_type'  => 'url',
				'title'       => '',
			)
		);
		return false === $ok ? 0 : (int) $wpdb->insert_id;
	}

	/** First enabled Redirection group of the WordPress module, else 1. */
	private static function redirection_group() {
		global $wpdb;
		if ( ! self::table_exists( $wpdb->prefix . 'redirection_groups' ) ) {
			return 1;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$id = (int) $wpdb->get_var( "SELECT id FROM {$wpdb->prefix}redirection_groups WHERE module_id = 1 AND status = 'enabled' ORDER BY id ASC LIMIT 1" );
		return $id > 0 ? $id : 1;
	}

	/**
	 * @return int New id, 0 on failure.
	 */
	private static function insert_rankmath( $source, $target, $code ) {
		global $wpdb;
		$pattern = self::stored_source( 'rankmath', $source );
		if ( class_exists( 'RankMath\\Redirections\\Redirection' ) && is_callable( array( 'RankMath\\Redirections\\Redirection', 'from' ) ) ) {
			$item = \RankMath\Redirections\Redirection::from(
				array(
					'sources'     => array(
						array(
							'pattern'    => $pattern,
							'comparison' => 'exact',
						),
					),
					'url_to'      => $target,
					'header_code' => $code,
					'status'      => 'active',
				)
			);
			$id = is_object( $item ) && is_callable( array( $item, 'save' ) ) ? $item->save() : 0;
			return is_numeric( $id ) ? (int) $id : 0;
		}
		$now = current_time( 'mysql' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Rank Math's own table; its API is not loaded.
		$ok = $wpdb->insert(
			self::table( 'rankmath' ),
			array(
				'sources'     => maybe_serialize(
					array(
						array(
							'pattern'    => $pattern,
							'comparison' => 'exact',
							'ignore'     => '',
						),
					)
				),
				'url_to'      => $target,
				'header_code' => $code,
				'hits'        => 0,
				'status'      => 'active',
				'created'     => $now,
				'updated'     => $now,
			)
		);
		return false === $ok ? 0 : (int) $wpdb->insert_id;
	}

	private static function remove( $plugin, $id ) {
		global $wpdb;
		if ( 'redirection' === $plugin ) {
			if ( class_exists( 'Red_Item' ) && is_callable( array( 'Red_Item', 'get_by_id' ) ) ) {
				$item = Red_Item::get_by_id( $id );
				if ( is_object( $item ) && is_callable( array( $item, 'delete' ) ) ) {
					$item->delete();
					return;
				}
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->delete( self::table( 'redirection' ), array( 'id' => $id ) );
			return;
		}
		if ( class_exists( 'RankMath\\Redirections\\DB' ) && is_callable( array( 'RankMath\\Redirections\\DB', 'delete' ) ) ) {
			\RankMath\Redirections\DB::delete( array( $id ) );
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( self::table( 'rankmath' ), array( 'id' => $id ) );
		$cache = $wpdb->prefix . 'rank_math_redirections_cache';
		if ( self::table_exists( $cache ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->delete( $cache, array( 'redirection_id' => $id ) );
		}
	}

	private static function audit( $action, $status, $summary ) {
		AI_Site_Connector_Audit_Log::record(
			$action,
			array(
				'tool'    => AI_Site_Connector_Permissions::TOOL_MANAGE_REDIRECTS,
				'status'  => $status,
				'summary' => $summary,
			)
		);
	}

	private static function error( $code, $message, $status, array $data = array() ) {
		return new WP_Error( $code, $message, array_merge( array( 'status' => $status ), $data ) );
	}
}
