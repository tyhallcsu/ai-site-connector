<?php
/**
 * QAL-11: render every admin tab and flash notice to normalised HTML.
 *
 * Run through WP-CLI against a disposable site with the plugin active:
 *
 *     wp eval-file tests/admin-snapshots/render.php <out-dir> --path=<wp> --user=admin
 *
 * tests/admin-snapshot.sh wraps this and compares the result with the
 * committed tests/admin-snapshots/*.html. Fixtures are created once (an AI
 * user, one Application Password with scopes, IP allowlist and expiry, and
 * a few audit rows) and reused, so repeated runs see the same data.
 * Nonces, UUIDs, dates, times, user ids and other per-install values are
 * replaced with placeholders so two renders of the same code match byte
 * for byte.
 *
 * @package AI_Site_Connector_Tests
 */

// phpcs:disable -- Developer harness run through WP-CLI, never loaded by the plugin.

if ( ! defined( 'ABSPATH' ) || ! class_exists( 'AI_Site_Connector_Admin_Page' ) ) {
	fwrite( STDERR, "Run with wp eval-file on a site where AI Site Connector is active.\n" );
	exit( 1 );
}

$asc_snap_out = isset( $args[0] ) ? rtrim( (string) $args[0], '/' ) : '';
if ( '' === $asc_snap_out || ! is_dir( $asc_snap_out ) ) {
	fwrite( STDERR, "Usage: wp eval-file render.php <existing-output-dir>\n" );
	exit( 1 );
}

$asc_admin = get_user_by( 'login', 'admin' );
if ( ! $asc_admin ) {
	fwrite( STDERR, "The site needs an administrator named admin.\n" );
	exit( 1 );
}
wp_set_current_user( $asc_admin->ID );

// The admin screen helpers render_page() relies on.
require_once ABSPATH . 'wp-admin/includes/admin.php';

/*
 * Fixtures, created once.
 */
$asc_ai_user = get_user_by( 'login', 'ai-snapshot' );
if ( ! $asc_ai_user ) {
	$asc_ai_id = AI_Site_Connector_User_Manager::create_user(
		array(
			'username' => 'ai-snapshot',
			'email'    => 'ai-snapshot@example.test',
			'role'     => AI_SITE_CONNECTOR_OPERATOR_ROLE,
			'display'  => 'AI Snapshot',
		)
	);
	if ( is_wp_error( $asc_ai_id ) ) {
		fwrite( STDERR, 'Fixture user: ' . $asc_ai_id->get_error_message() . "\n" );
		exit( 1 );
	}
	$asc_ai_user = get_userdata( $asc_ai_id );
}
$asc_ai_id = (int) $asc_ai_user->ID;
$asc_pwds  = AI_Site_Connector_Application_Passwords::list_for_user( $asc_ai_id );
if ( ! $asc_pwds ) {
	$asc_cred = AI_Site_Connector_Application_Passwords::create_for_user( $asc_ai_id, 'Snapshot agent' );
	if ( is_wp_error( $asc_cred ) ) {
		fwrite( STDERR, 'Fixture password: ' . $asc_cred->get_error_message() . "\n" );
		exit( 1 );
	}
	AI_Site_Connector_App_Password_Meta::set_extras(
		$asc_ai_id,
		$asc_cred['uuid'],
		array(
			'created_by'   => $asc_admin->ID,
			'scopes'       => array(
				array(
					'method' => 'GET',
					'route'  => '/wp/v2/posts',
				),
			),
			'ip_allowlist' => array( '203.0.113.7' ),
			'expires_at'   => 4102444800, // 2100-01-01.
		)
	);
	foreach ( array( 'connection_pack_generated', 'ai_user_created', 'plugin_activated' ) as $asc_action ) {
		AI_Site_Connector_Audit_Log::record(
			$asc_action,
			array(
				'target_user_id' => $asc_ai_id,
				'message'        => 'Snapshot fixture: ' . $asc_action,
			)
		);
	}
	$asc_pwds = AI_Site_Connector_Application_Passwords::list_for_user( $asc_ai_id );
}
$asc_uuid = $asc_pwds[0]['uuid'];

// The Updates card reads a cached GitHub release. Seed "this version is the
// latest" every run so the card never depends on the network, on whether a
// previous check ran, or on the release being tested.
set_site_transient(
	AI_Site_Connector_Updater::TRANSIENT_KEY,
	array(
		'version'             => AI_SITE_CONNECTOR_VERSION,
		'tag'                 => 'v' . AI_SITE_CONNECTOR_VERSION,
		'published_at'        => '2026-01-01T00:00:00Z',
		'html_url'            => 'https://github.com/tyhallcsu/ai-site-connector/releases/tag/v' . AI_SITE_CONNECTOR_VERSION,
		'is_prerelease'       => false,
		'installed_withdrawn' => null,
	),
	DAY_IN_SECONDS
);

/*
 * Flash fixtures: one per notice shape render_page() knows. Shared with
 * the axe gate (tests/a11y/asc-a11y-fixtures.php, R5UX-05) so both check
 * the same post-action states.
 */
require_once __DIR__ . '/flashes.php';
$asc_flashes = asc_snapshot_flashes( $asc_uuid );

/*
 * Screens: name => GET args (plus an optional flash key). Credentials
 * screens are named app-passwords: tests/security-grep.sh rejects tracked
 * file names containing "credentials".
 */
$asc_screens = array(
	'onboarding'          => array( 'tab' => 'onboarding' ),
	'overview'            => array( 'tab' => 'overview' ),
	'wizard'              => array( 'tab' => 'wizard' ),
	'app-passwords'       => array( 'tab' => 'credentials' ),
	'app-passwords-user'  => array(
		'tab'     => 'credentials',
		'ai_user' => $asc_ai_id,
	),
	'app-passwords-preview' => array(
		'tab'        => 'credentials',
		'asc_cred'   => $asc_ai_id . ':' . $asc_uuid,
		'asc_op'     => 'route',
		'asc_method' => 'get',
		'asc_route'  => '/wp/v2/posts',
	),
	'connection'          => array( 'tab' => 'connection' ),
	'permissions'         => array( 'tab' => 'permissions' ),
	'audit'               => array( 'tab' => 'audit' ),
	'audit-filtered'      => array(
		'tab'           => 'audit',
		'filter_action' => 'ai_user_created',
		'filter_status' => 'success',
		'filter_since'  => '2000-01-01',
		'filter_until'  => '2099-12-31',
		'filter_search' => 'Snapshot',
		'paged'         => 1,
	),
	'api'                 => array( 'tab' => 'api' ),
	'diagnostics'         => array( 'tab' => 'diagnostics' ),
	'export'              => array( 'tab' => 'export' ),
	'docs'                => array( 'tab' => 'docs' ),
	'unknown-tab'         => array( 'tab' => 'no-such-tab' ),
	// R18UX-01: the kill switch notice and rows. The option is set directly,
	// not through set_disabled(), so no audit row changes the other screens.
	'overview-disabled'   => array(
		'tab'       => 'overview',
		'_disabled' => true,
	),
	'connection-disabled' => array(
		'tab'       => 'connection',
		'_disabled' => true,
	),
	// R49UX-01 / R49UX-02: pruning turned off and the retention window
	// pinned in code to the stored default, so the card says so, Prune now
	// is disabled and the retention form is locked.
	'audit-pruning-off'   => array(
		'tab'          => 'audit',
		'_pruning_off' => true,
	),
);
foreach ( array_keys( $asc_flashes ) as $asc_key ) {
	$asc_screens[ 'notice-' . $asc_key ] = array(
		'tab'    => 'overview',
		'_flash' => $asc_key,
	);
}

/**
 * Retention filter that pins the window to the default (R49UX-02).
 *
 * @return int
 */
function asc_snapshot_pin_retention() {
	return AI_Site_Connector_Audit_Log::DEFAULT_RETENTION;
}

/**
 * Replace per-install and per-run values with placeholders.
 *
 * @param string $html Rendered HTML.
 * @return string
 */
function asc_snapshot_normalise( $html, array $known ) {
	$html = strtr( $html, $known );
	$html = preg_replace( '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', '{UUID}', $html );
	// Audit details (R5UX-23): the IP hash is keyed by the install's salt,
	// and WP-CLI sends its own version as the user agent.
	$html = preg_replace( '/\b[0-9a-f]{64}\b/', '{SHA256}', $html );
	$html = preg_replace( '/\bWP CLI \d+(?:\.\d+)+(?:-[0-9A-Za-z.-]+)?/', 'WP CLI {WP_CLI_VERSION}', $html );
	// Nonces: hidden fields, query args and data attributes.
	$html = preg_replace( '/(name="(?:[a-z_]*nonce[a-z_]*)" value=")[0-9a-f]{10}"/i', '$1{NONCE}"', $html );
	$html = preg_replace( '/((?:_wpnonce|nonce)(?:=|&#038;|%3D))[0-9a-f]{10}\b/i', '$1{NONCE}', $html );
	$html = preg_replace( '/\b[0-9a-f]{10}\b(?=["&])/', '{HEX10}', $html );
	// Random per-render id prefix of the connection format tabs.
	$html = preg_replace( '/asc-fmt-[0-9a-f]{8}-/', 'asc-fmt-{RAND}-', $html );
	// Dates and times in any of the formats the page prints.
	$html = preg_replace( '/\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2})?(?:[+-]\d{2}:\d{2}|Z| UTC)?/', '{DATETIME}', $html );
	$html = preg_replace( '/\d{4}-\d{2}-\d{2}/', '{DATE}', $html );
	$html = preg_replace( '/\b(?:January|February|March|April|May|June|July|August|September|October|November|December) \d{1,2}, \d{4}(?: (?:at )?\d{1,2}:\d{2}(?::\d{2})?(?: ?[ap]m)?)?/i', '{DATETIME}', $html );
	$html = preg_replace( '/\b\d{1,2}:\d{2}(?::\d{2})?(?: ?[ap]m)?\b/i', '{TIME}', $html );
	$html = preg_replace( '/\b\d+ (?:sec|secs|second|seconds|min|mins|minute|minutes|hour|hours|day|days)( ago)?\b/', '{AGO}$1', $html );
	$html = preg_replace( '/\b1[6-9]\d{8}\b/', '{UNIX}', $html );
	// Application Password labels end in the first 8 hex digits of the UUID.
	$html = preg_replace( '/\([0-9a-f]{8}\x{2026}\)/u', "({UUID8}\u{2026})", $html );
	return asc_snapshot_normalise_release( $html );
}

/**
 * Replace release- and machine-varying values (R4-03): the plugin version
 * (asset ?ver=, GitHub blob/tag links, the Overview version cell, the
 * Diagnostics report) and the PHP ini / theme values in the Diagnostics
 * report. Without this every version bump rewrites most snapshots.
 *
 * @param string $html Rendered HTML.
 * @return string
 */
function asc_snapshot_normalise_release( $html ) {
	$versions = array(
		AI_SITE_CONNECTOR_VERSION => '{PLUGIN_VERSION}',
		get_bloginfo( 'version' ) => '{WP_VERSION}',
		PHP_VERSION               => '{PHP_VERSION}',
	);
	// The plugin header can briefly disagree with the constant mid-bump.
	if ( ! function_exists( 'get_plugin_data' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	$header = get_plugin_data( WP_PLUGIN_DIR . '/ai-site-connector/ai-site-connector.php', false, false );
	if ( ! empty( $header['Version'] ) ) {
		$versions[ (string) $header['Version'] ] = '{PLUGIN_VERSION}';
	}
	$theme = wp_get_theme();
	if ( $theme->exists() && '' !== (string) $theme->get( 'Version' ) ) {
		$versions[ (string) $theme->get( 'Version' ) ] = '{THEME_VERSION}';
	}
	foreach ( $versions as $version => $placeholder ) {
		// Whole version tokens only: 6.9 must not match inside 6.9.1 or 16.9.
		$html = preg_replace( '/(?<![0-9.])' . preg_quote( (string) $version, '/' ) . '(?![0-9]|\.[0-9])/', $placeholder, $html );
	}
	// Diagnostics report: PHP limits, extensions and upload sizes describe
	// the machine, not the plugin.
	$machine_keys = 'memory_limit|memory_limit_raw|max_execution_time|max_input_vars|post_max_size|post_max_size_raw|upload_max_filesize|upload_max_filesize_raw|curl_available|mbstring_available|imagick_available|gd_available|max_upload_size|db_version';
	$html = preg_replace( '/(&quot;(?:' . $machine_keys . ')&quot;: )(?:&quot;[^&]*&quot;|[^,\s]+)/', '$1{ENV}', $html );
	// Cron health: how many seconds an event is overdue depends on timing.
	$html = preg_replace( '/(&quot;overdue_seconds&quot;: )\d+/', '$1{SECONDS}', $html );
	return $html;
}

$asc_site  = untrailingslashit( home_url() );
$asc_known = array(
	$asc_site                                        => '{SITE_URL}',
	str_replace( '/', '\\/', $asc_site )            => '{SITE_URL}',
	rawurlencode( $asc_site )                        => '{SITE_URL}',
	' - ' . wp_parse_url( $asc_site, PHP_URL_HOST ) . ' - ' => ' - {SITE_HOST} - ',
	untrailingslashit( ABSPATH )                     => '{ABSPATH}',
	str_replace( '/', '\\/', untrailingslashit( ABSPATH ) ) => '{ABSPATH}',
	'<td>' . PHP_VERSION . '</td>'                   => '<td>{PHP_VERSION}</td>',
	'<td>' . get_bloginfo( 'version' ) . '</td>'     => '<td>{WP_VERSION}</td>',
	'ai_user=' . $asc_ai_id    => 'ai_user={AI_USER_ID}',
	'value="' . $asc_ai_id . '"' => 'value="{AI_USER_ID}"',
	'id=' . $asc_ai_id . ')'     => 'id={AI_USER_ID})',
	'(#' . $asc_ai_id . ')'      => '(#{AI_USER_ID})',
	'user_id=' . $asc_ai_id      => 'user_id={AI_USER_ID}',
	'value="' . $asc_ai_id . ':' => 'value="{AI_USER_ID}:',
	'asc_cred=' . $asc_ai_id . '%3A' => 'asc_cred={AI_USER_ID}%3A',
	'asc-credentials-user-' . $asc_ai_id . '"' => 'asc-credentials-user-{AI_USER_ID}"',
);

$asc_written = 0;
foreach ( $asc_screens as $asc_name => $asc_get ) {
	$asc_flash_key = isset( $asc_get['_flash'] ) ? $asc_get['_flash'] : null;
	unset( $asc_get['_flash'] );
	$asc_disabled = ! empty( $asc_get['_disabled'] );
	unset( $asc_get['_disabled'] );
	$asc_pruning_off = ! empty( $asc_get['_pruning_off'] );
	unset( $asc_get['_pruning_off'] );
	$_GET                   = array_merge( array( 'page' => AI_Site_Connector_Admin_Page::PAGE_SLUG ), $asc_get );
	$_REQUEST               = $_GET;
	$_SERVER['REQUEST_URI'] = '/wp-admin/tools.php?' . http_build_query( $_GET );
	// No flash may leak from a previous screen.
	AI_Site_Connector_Admin_Page::consume_flash_public();
	if ( null !== $asc_flash_key ) {
		list( $asc_msg, $asc_type, $asc_extra ) = $asc_flashes[ $asc_flash_key ];
		AI_Site_Connector_Admin_Page::flash_public( $asc_msg, $asc_type, $asc_extra );
	}
	if ( $asc_disabled ) {
		update_option( AI_Site_Connector_Permissions::DISABLED_OPTION, 1, false );
	}
	if ( $asc_pruning_off ) {
		add_filter( 'ai_site_connector_log_skip_prune', '__return_true' );
		add_filter( 'ai_site_connector_log_retention_days', 'asc_snapshot_pin_retention' );
	}
	ob_start();
	try {
		AI_Site_Connector_Admin_Page::render_page();
	} finally {
		$asc_html = (string) ob_get_clean();
		delete_option( AI_Site_Connector_Permissions::DISABLED_OPTION );
		remove_filter( 'ai_site_connector_log_skip_prune', '__return_true' );
		remove_filter( 'ai_site_connector_log_retention_days', 'asc_snapshot_pin_retention' );
	}
	file_put_contents( $asc_snap_out . '/' . $asc_name . '.html', asc_snapshot_normalise( $asc_html, $asc_known ) );
	++$asc_written;
}
echo 'Rendered ' . $asc_written . " admin screens.\n";
