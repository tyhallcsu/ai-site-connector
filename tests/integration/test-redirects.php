<?php
/**
 * Redirect create / delete (FEAT-17) for Redirection and Rank Math:
 * dry run by default, admin only, manage_redirects for real writes,
 * source validation, duplicates, delete, REST / MCP / content-update flow.
 *
 * The plugins are simulated through the ai_site_connector_redirect_plugins
 * filter plus their real table shapes, so no third-party code runs and the
 * direct-table fallback is what is exercised.
 *
 * @package AI_Site_Connector_Tests
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

function asc_it_redirect_tables() {
	global $wpdb;
	asc_it_drop_redirect_tables();
	$wpdb->query( "CREATE TABLE {$wpdb->prefix}redirection_items (id int unsigned NOT NULL AUTO_INCREMENT, url mediumtext NOT NULL, match_url varchar(2000) DEFAULT NULL, match_data text, regex int unsigned NOT NULL DEFAULT 0, position int unsigned NOT NULL DEFAULT 0, last_count int unsigned NOT NULL DEFAULT 0, last_access datetime NOT NULL DEFAULT '1970-01-01 00:00:00', group_id int NOT NULL DEFAULT 0, status varchar(20) NOT NULL DEFAULT 'enabled', action_type varchar(20) NOT NULL, action_code int unsigned NOT NULL, action_data mediumtext, match_type varchar(20) NOT NULL, title text, PRIMARY KEY (id))" );
	$wpdb->query( "CREATE TABLE {$wpdb->prefix}redirection_groups (id int NOT NULL AUTO_INCREMENT, name varchar(50) NOT NULL, tracking int NOT NULL DEFAULT 1, module_id int unsigned NOT NULL DEFAULT 0, status varchar(20) NOT NULL DEFAULT 'enabled', position int unsigned NOT NULL DEFAULT 0, PRIMARY KEY (id))" );
	$wpdb->insert( "{$wpdb->prefix}redirection_groups", array( 'name' => 'Modified Posts', 'module_id' => 1, 'status' => 'disabled' ) );
	$wpdb->insert( "{$wpdb->prefix}redirection_groups", array( 'name' => 'Redirections', 'module_id' => 1, 'status' => 'enabled' ) );
	$wpdb->query( "CREATE TABLE {$wpdb->prefix}rank_math_redirections (id bigint unsigned NOT NULL AUTO_INCREMENT, sources text NOT NULL, url_to text NOT NULL, header_code smallint unsigned NOT NULL, hits bigint unsigned NOT NULL DEFAULT 0, status varchar(25) NOT NULL DEFAULT 'active', created datetime NOT NULL, updated datetime NOT NULL, last_accessed datetime NULL, PRIMARY KEY (id))" );
	$wpdb->query( "CREATE TABLE {$wpdb->prefix}rank_math_redirections_cache (id bigint unsigned NOT NULL AUTO_INCREMENT, from_url text NOT NULL, redirection_id bigint unsigned NOT NULL, object_id bigint unsigned NOT NULL DEFAULT 0, object_type varchar(10) NOT NULL DEFAULT 'post', is_redirected tinyint(1) NOT NULL DEFAULT 0, PRIMARY KEY (id))" );
}

function asc_it_drop_redirect_tables() {
	global $wpdb;
	foreach ( array( 'redirection_items', 'redirection_groups', 'rank_math_redirections', 'rank_math_redirections_cache' ) as $t ) {
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$t}" );
	}
}

function asc_it_redirects_as( array $present, $fn ) {
	return asc_it_with_filter(
		'ai_site_connector_redirect_plugins',
		static function ( $candidates ) use ( $present ) {
			foreach ( $candidates as $k => $v ) {
				$candidates[ $k ] = in_array( $k, $present, true );
			}
			return $candidates;
		},
		$fn
	);
}

function asc_it_redirect_count( $table ) {
	global $wpdb;
	return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}{$table}" );
}

asc_it(
	'redirects write: redirection create is dry-run by default, gated by manage_redirects, then deletable (FEAT-17)',
	function () {
		asc_it_redirect_tables();
		try {
			asc_it_redirects_as(
				array( 'redirection' ),
				function () {
					asc_assert_same( array( 'redirection' ), AI_Site_Connector_Redirects::writable_plugins(), 'writable plugins' );

					$dry = asc_it_rest( 'POST', '/redirects', array( 'source' => '/old-page', 'target' => '/new-page' ) );
					asc_assert_same( 200, $dry->get_status(), 'dry run status: ' . wp_json_encode( $dry->get_data() ) );
					asc_assert_same( 'dry_run', $dry->get_data()['reason'], 'dry run reason' );
					asc_assert_same( 301, $dry->get_data()['redirect']['status_code'], 'default 301' );
					asc_assert_same( 0, asc_it_redirect_count( 'redirection_items' ), 'dry run wrote a row' );

					$denied = asc_it_rest( 'POST', '/redirects', array( 'source' => '/old-page', 'target' => '/new-page', 'dry_run' => false ) );
					asc_assert_same( 403, $denied->get_status(), 'write without manage_redirects' );
					asc_assert_same( 'rest_forbidden_tool', $denied->get_data()['code'], 'denial code' );
					asc_assert_same( 0, asc_it_redirect_count( 'redirection_items' ), 'denied write wrote a row' );

					$created = asc_it_with_permissions(
						array( 'manage_redirects' => true ),
						function () {
							return asc_it_rest( 'POST', '/redirects', array( 'source' => '/Old-Page/', 'target' => 'https://example.org/landing', 'status_code' => 308, 'dry_run' => false ) );
						}
					);
					asc_assert_same( 200, $created->get_status(), 'create: ' . wp_json_encode( $created->get_data() ) );
					$row = $created->get_data()['redirect'];
					asc_assert_same( true, $created->get_data()['applied'], 'applied' );
					asc_assert( $row['id'] > 0, 'new id returned' );
					asc_assert_same( '/Old-Page/', $row['source'], 'stored source' );
					asc_assert_same( 'https://example.org/landing', $row['target'], 'stored target' );
					asc_assert_same( 308, $row['status_code'], 'stored code' );
					global $wpdb;
					asc_assert_same( '2', (string) $wpdb->get_var( $wpdb->prepare( "SELECT group_id FROM {$wpdb->prefix}redirection_items WHERE id = %d", $row['id'] ) ), 'first enabled WordPress-module group' );

					$export = AI_Site_Connector_Diagnostics::redirects();
					asc_assert_same( 1, $export['total'], 'visible in the export' );

					$dupe = asc_it_with_permissions(
						array( 'manage_redirects' => true ),
						function () {
							return asc_it_rest( 'POST', '/redirects', array( 'source' => '/old-page', 'target' => '/other', 'dry_run' => false ) );
						}
					);
					asc_assert_same( 409, $dupe->get_status(), 'duplicate source (case and trailing slash ignored)' );
					asc_assert_same( $row['id'], $dupe->get_data()['data']['redirect']['id'], 'duplicate names the existing redirect' );

					$del_dry = asc_it_rest( 'POST', '/redirects/delete', array( 'id' => $row['id'] ) );
					asc_assert_same( 'dry_run', $del_dry->get_data()['reason'], 'delete dry run' );
					asc_assert_same( 1, asc_it_redirect_count( 'redirection_items' ), 'delete dry run removed the row' );
					$del_denied = asc_it_rest( 'POST', '/redirects/delete', array( 'id' => $row['id'], 'dry_run' => false ) );
					asc_assert_same( 403, $del_denied->get_status(), 'delete without manage_redirects' );

					$deleted = asc_it_with_permissions(
						array( 'manage_redirects' => true ),
						function () use ( $row ) {
							return asc_it_rest( 'POST', '/redirects/delete', array( 'id' => $row['id'], 'dry_run' => false ) );
						}
					);
					asc_assert_same( true, $deleted->get_data()['applied'], 'deleted: ' . wp_json_encode( $deleted->get_data() ) );
					asc_assert_same( 0, asc_it_redirect_count( 'redirection_items' ), 'row removed' );
					$missing = asc_it_rest( 'POST', '/redirects/delete', array( 'id' => $row['id'] ) );
					asc_assert_same( 404, $missing->get_status(), 'deleted id is gone' );
				}
			);
		} finally {
			asc_it_drop_redirect_tables();
		}
	}
);

asc_it(
	'redirects write: rank math stores an exact pattern without the leading slash and clears its cache on delete (FEAT-17)',
	function () {
		asc_it_redirect_tables();
		try {
			asc_it_redirects_as(
				array( 'rankmath', 'redirection' ),
				function () {
					global $wpdb;
					$res = asc_it_with_permissions(
						array( 'manage_redirects' => true ),
						function () {
							return AI_Site_Connector_Redirects::create( array( 'source' => '/old-rm', 'target' => '/new-rm', 'plugin' => 'rankmath', 'dry_run' => false ) );
						}
					);
					asc_assert( ! is_wp_error( $res ) && true === $res['applied'], 'rank math create: ' . wp_json_encode( is_wp_error( $res ) ? $res->get_error_message() : $res ) );
					$id      = $res['redirect']['id'];
					$sources = maybe_unserialize( $wpdb->get_var( $wpdb->prepare( "SELECT sources FROM {$wpdb->prefix}rank_math_redirections WHERE id = %d", $id ) ) );
					asc_assert_same( 'old-rm', $sources[0]['pattern'], 'pattern stored without leading slash' );
					asc_assert_same( 'exact', $sources[0]['comparison'], 'exact comparison' );
					asc_assert_same( 'rankmath', $res['plugin'], 'explicit plugin honoured' );

					$dupe = AI_Site_Connector_Redirects::create( array( 'source' => '/old-rm/', 'target' => '/x', 'plugin' => 'rankmath' ) );
					asc_assert( is_wp_error( $dupe ) && 'asc_redirect_exists' === $dupe->get_error_code(), 'rank math duplicate detected' );

					$wpdb->insert( "{$wpdb->prefix}rank_math_redirections_cache", array( 'from_url' => 'old-rm', 'redirection_id' => $id ) );
					$del = asc_it_with_permissions(
						array( 'manage_redirects' => true ),
						function () use ( $id ) {
							return AI_Site_Connector_Redirects::delete( array( 'id' => $id, 'plugin' => 'rankmath', 'dry_run' => false ) );
						}
					);
					asc_assert( ! is_wp_error( $del ) && true === $del['applied'], 'rank math delete' );
					asc_assert_same( 0, asc_it_redirect_count( 'rank_math_redirections' ), 'rank math row removed' );
					asc_assert_same( 0, asc_it_redirect_count( 'rank_math_redirections_cache' ), 'rank math cache row removed' );
				}
			);
		} finally {
			asc_it_drop_redirect_tables();
		}
	}
);

asc_it(
	'redirects write: unsafe sources, bad targets, loops, codes and missing plugins are refused (FEAT-17)',
	function () {
		asc_it_redirect_tables();
		try {
			asc_it_redirects_as(
				array( 'redirection' ),
				function () {
					$cases = array(
						'root'          => array( array( 'source' => '/', 'target' => '/x' ), 'asc_redirect_protected_source' ),
						'wp-admin'      => array( array( 'source' => '/wp-admin/', 'target' => '/x' ), 'asc_redirect_protected_source' ),
						'login'         => array( array( 'source' => '/WP-LOGIN.php', 'target' => '/x' ), 'asc_redirect_protected_source' ),
						'rest'          => array( array( 'source' => '/wp-json/wp/v2/posts', 'target' => '/x' ), 'asc_redirect_protected_source' ),
						'core login'    => array( array( 'source' => '/login', 'target' => 'https://elsewhere.example.org/wp-login.php' ), 'asc_redirect_protected_source' ),
						'core admin'    => array( array( 'source' => '/Dashboard/', 'target' => '/x' ), 'asc_redirect_protected_source' ),
						'encoded login' => array( array( 'source' => '/wp%2Dlogin.php', 'target' => 'https://elsewhere.example.org/' ), 'asc_redirect_protected_source' ),
						'encoded rest'  => array( array( 'source' => '/wp%252Djson/wp/v2/posts', 'target' => '/x' ), 'asc_redirect_protected_source' ),
						'encoded slash' => array( array( 'source' => '/wp-json%2Fwp', 'target' => '/x' ), 'asc_redirect_invalid_source' ),
						'dot segment'   => array( array( 'source' => '/a/%2E%2E/login', 'target' => '/x' ), 'asc_redirect_invalid_source' ),
						'other host'    => array( array( 'source' => 'https://elsewhere.example.org/a', 'target' => '/x' ), 'asc_redirect_invalid_source' ),
						'relative'      => array( array( 'source' => 'old', 'target' => '/x' ), 'asc_redirect_invalid_source' ),
						'whitespace'    => array( array( 'source' => '/a b', 'target' => '/x' ), 'asc_redirect_invalid_source' ),
						'js target'     => array( array( 'source' => '/a', 'target' => 'javascript:alert(1)' ), 'asc_redirect_invalid_target' ),
						'proto-rel'     => array( array( 'source' => '/a', 'target' => '//evil.example.org/' ), 'asc_redirect_invalid_target' ),
						'loop'          => array( array( 'source' => '/a', 'target' => '/A/' ), 'asc_redirect_loop' ),
						'absolute loop' => array( array( 'source' => '/a', 'target' => home_url( '/a' ) ), 'asc_redirect_loop' ),
						'code'          => array( array( 'source' => '/a', 'target' => '/b', 'status_code' => 410 ), 'asc_redirect_invalid_code' ),
						'plugin'        => array( array( 'source' => '/a', 'target' => '/b', 'plugin' => 'aioseo' ), 'asc_redirect_unsupported_plugin' ),
						'inactive'      => array( array( 'source' => '/a', 'target' => '/b', 'plugin' => 'rankmath' ), 'asc_redirect_no_plugin' ),
					);
					foreach ( $cases as $label => $case ) {
						$res = AI_Site_Connector_Redirects::create( $case[0] );
						asc_assert( is_wp_error( $res ) && $case[1] === $res->get_error_code(), $label . ': ' . ( is_wp_error( $res ) ? $res->get_error_code() : 'accepted' ) );
					}
					$same_host = AI_Site_Connector_Redirects::create( array( 'source' => home_url( '/from-url?x=1' ), 'target' => '/b' ) );
					asc_assert( ! is_wp_error( $same_host ) && '/from-url?x=1' === $same_host['redirect']['source'], 'same-host URL becomes a path' );
				}
			);
			asc_it_redirects_as(
				array(),
				function () {
					$res = AI_Site_Connector_Redirects::create( array( 'source' => '/a', 'target' => '/b' ) );
					asc_assert( is_wp_error( $res ) && 'asc_redirect_no_plugin' === $res->get_error_code(), 'no redirect plugin' );
				}
			);
			asc_assert_same( 0, asc_it_redirect_count( 'redirection_items' ), 'refusals wrote nothing' );
		} finally {
			asc_it_drop_redirect_tables();
		}
	}
);

asc_it(
	'redirects write: editors are refused even for dry runs; MCP tool dry-runs (FEAT-17)',
	function () {
		asc_it_redirect_tables();
		$editor = asc_it_user( 'editor' );
		try {
			asc_it_redirects_as(
				array( 'redirection' ),
				function () use ( $editor ) {
					$res = asc_it_as_user(
						$editor,
						function () {
							return array(
								asc_it_rest( 'POST', '/redirects', array( 'source' => '/a', 'target' => '/b' ) ),
								AI_Site_Connector_Redirects::create( array( 'source' => '/a', 'target' => '/b' ) ),
							);
						}
					);
					asc_assert( in_array( $res[0]->get_status(), array( 401, 403 ), true ), 'editor REST dry run status ' . $res[0]->get_status() );
					asc_assert( is_wp_error( $res[1] ) && 'rest_forbidden' === $res[1]->get_error_code(), 'editor service dry run' );

					$mcp = asc_it_mcp_call( 'wp_create_redirect', array( 'source' => '/mcp-old', 'target' => '/mcp-new' ) );
					asc_assert( ! $mcp['is_error'], 'MCP dry run: ' . wp_json_encode( $mcp['data'] ) );
					asc_assert_same( 'dry_run', $mcp['data']['reason'], 'MCP dry run reason' );
					asc_assert_same( 0, asc_it_redirect_count( 'redirection_items' ), 'MCP dry run wrote nothing' );
				}
			);
		} finally {
			asc_it_drop_redirect_tables();
			asc_it_delete_user( $editor );
		}
	}
);

asc_it(
	'redirects write: a published slug change suggests the 301 (FEAT-17)',
	function () {
		$post  = asc_it_post( array( 'post_status' => 'publish', 'post_name' => 'asc-old-slug' ) );
		$draft = asc_it_post( array( 'post_status' => 'draft', 'post_name' => 'asc-draft-slug' ) );
		try {
			$old = (string) wp_parse_url( get_permalink( $post ), PHP_URL_PATH );
			$res = AI_Site_Connector_Content_Update::update( $post, array( 'slug' => 'asc-new-slug' ) );
			asc_assert( ! is_wp_error( $res ), 'dry run update' );
			if ( false !== strpos( $old, 'asc-old-slug' ) ) {
				asc_assert_same( $old, $res['redirect_suggestion']['source'], 'suggested source is the old path' );
				asc_assert_same( str_replace( 'asc-old-slug', 'asc-new-slug', $old ), $res['redirect_suggestion']['target'], 'suggested target' );
				asc_assert_same( 301, $res['redirect_suggestion']['status_code'], 'suggested code' );
			} else {
				// Plain permalinks: the URL does not contain the slug.
				asc_assert( ! isset( $res['redirect_suggestion'] ), 'no suggestion without a slug in the URL' );
			}
			$draft_res = AI_Site_Connector_Content_Update::update( $draft, array( 'slug' => 'asc-draft-new' ) );
			asc_assert( ! isset( $draft_res['redirect_suggestion'] ), 'drafts have no public URL to redirect' );
		} finally {
			wp_delete_post( $post, true );
			wp_delete_post( $draft, true );
		}
	}
);

asc_it(
	'redirects write: with Rank Math and Redirection both active, deleting an id from the export never removes the other plugin\'s redirect (review D1)',
	function () {
		asc_it_redirect_tables();
		try {
			asc_it_redirects_as(
				array( 'rankmath', 'redirection' ),
				function () {
					global $wpdb;
					$now = current_time( 'mysql' );
					$wpdb->insert(
						"{$wpdb->prefix}rank_math_redirections",
						array( 'sources' => maybe_serialize( array( array( 'pattern' => 'rm-only', 'comparison' => 'exact' ) ) ), 'url_to' => '/rm-target', 'header_code' => 301, 'status' => 'active', 'created' => $now, 'updated' => $now )
					);
					$wpdb->insert(
						"{$wpdb->prefix}redirection_items",
						array( 'url' => '/redirection-only', 'action_type' => 'url', 'action_code' => 301, 'action_data' => '/red-target', 'match_type' => 'url', 'group_id' => 2 )
					);

					// The agent reads ids from wp_redirects (the export) ...
					$export = AI_Site_Connector_Diagnostics::redirects();
					asc_assert_same( 1, count( $export['redirects'] ), 'export rows' );
					$listed = $export['redirects'][0];

					// ... and passes that id to wp_delete_redirect without a plugin.
					$res = asc_it_with_permissions(
						array( 'manage_redirects' => true ),
						function () use ( $listed ) {
							return asc_it_rest( 'POST', '/redirects/delete', array( 'id' => $listed['id'], 'dry_run' => false ) );
						}
					);
					$data = $res->get_data();
					if ( 200 === $res->get_status() ) {
						asc_assert_same( $listed['plugin'], $data['plugin'], 'deleted from a different plugin than the export listed: ' . wp_json_encode( $data ) );
						asc_assert_same( $listed['source'], $data['redirect']['source'], 'deleted a different redirect than the export listed' );
					}
					asc_assert_same( $listed['plugin'] === 'redirection' ? 0 : 1, asc_it_redirect_count( 'redirection_items' ), 'unlisted Redirection redirect was deleted' );
				}
			);
		} finally {
			asc_it_drop_redirect_tables();
		}
	}
);

asc_it(
	'redirects write: with Rank Math and Redirection both active, a source the other plugin already redirects is refused, not shadowed (review D2)',
	function () {
		asc_it_redirect_tables();
		try {
			asc_it_redirects_as(
				array( 'rankmath', 'redirection' ),
				function () {
					global $wpdb;
					$now = current_time( 'mysql' );
					// Rank Math has a redirect, so the export (and the default plugin) is Rank Math ...
					$wpdb->insert(
						"{$wpdb->prefix}rank_math_redirections",
						array( 'sources' => maybe_serialize( array( array( 'pattern' => 'rm-other', 'comparison' => 'exact' ) ) ), 'url_to' => '/rm-target', 'header_code' => 301, 'status' => 'active', 'created' => $now, 'updated' => $now )
					);
					// ... while Redirection already redirects /taken-src.
					$wpdb->insert(
						"{$wpdb->prefix}redirection_items",
						array( 'url' => '/taken-src', 'action_type' => 'url', 'action_code' => 301, 'action_data' => '/red-target', 'match_type' => 'url', 'group_id' => 2 )
					);
					$res = AI_Site_Connector_Redirects::create( array( 'source' => '/taken-src', 'target' => '/somewhere-else' ) );
					asc_assert(
						is_wp_error( $res ) && 'asc_redirect_exists' === $res->get_error_code(),
						'a source Redirection already redirects was accepted for ' . ( is_wp_error( $res ) ? $res->get_error_code() : $res['plugin'] . ' (' . $res['reason'] . ')' ) . '; the new rule would shadow or be shadowed by the existing one'
					);
				}
			);
		} finally {
			asc_it_drop_redirect_tables();
		}
	}
);

// phpcs:enable
