<?php
/**
 * Generate docs/FEATURES.md from the code (API-38, DOCS-01): the tool
 * catalog, the core MCP proxies, the WP-CLI command map and the tool
 * permissions. No WordPress install needed.
 *
 *   php bin/generate-features-doc.php           # rewrite docs/FEATURES.md
 *   php bin/generate-features-doc.php --check   # fail when it is stale (CI)
 *
 * @package AI_Site_Connector
 */

// phpcs:disable -- Command-line script, never loaded by WordPress.

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

$root = dirname( __DIR__ );

define( 'ABSPATH', $root . '/' );
define( 'AI_SITE_CONNECTOR_REST_NAMESPACE', 'ai-site-connector/v1' );

// The only WordPress functions the catalogs call.
function __( $text ) {
	return $text;
}

function apply_filters( $hook, $value ) {
	return $value;
}

foreach ( glob( $root . '/includes/class-*.php' ) as $file ) {
	require_once $file;
}

/** One table cell: pipes escaped, one line. */
function cell( $text ) {
	return str_replace( '|', '\\|', trim( preg_replace( '/\s+/', ' ', (string) $text ) ) );
}

function code( $text ) {
	return '' === (string) $text ? '—' : '`' . cell( $text ) . '`';
}

function table( array $head, array $rows ) {
	$out = '| ' . implode( ' | ', $head ) . " |\n|" . str_repeat( ' --- |', count( $head ) ) . "\n";
	foreach ( $rows as $row ) {
		$out .= '| ' . implode( ' | ', $row ) . " |\n";
	}
	return $out;
}

$catalog     = AI_Site_Connector_REST_Controller::tools_catalog();
$commands    = AI_Site_Connector_Plugin::cli_commands();
$permissions = AI_Site_Connector_Permissions::catalog();

// Plugin routes that are not agent tools. The integration suite
// (test-route-documentation.php) fails when a registered route is missing.
$other_routes = array(
	array( 'POST /mcp', 'MCP transport (JSON-RPC 2.0)', '' ),
	array( 'GET /mcp', '405: no SSE stream', '' ),
	array( 'DELETE /mcp', '405: no sessions', '' ),
	array( 'GET /openapi.json', 'OpenAPI 3 document (public)', '' ),
	array( 'GET /tools', 'Every tool with the caller\'s allow state: catalog tools (`surface` `both` or `rest`) and the MCP-only core proxies and read tools (`surface` `mcp`, with the `core_route` they mirror)', '' ),
	array( 'GET /posts', 'Legacy post list; MCP uses `wp_list_posts`', '' ),
	array( 'GET /pages', 'Legacy page list; MCP uses `wp_list_pages`', '' ),
	array( 'POST /credentials/rotate-password', 'Rotate an Application Password (not with App Password auth)', 'rotate-password' ),
	array( 'GET /connection-pack/<token>', 'One-time download landing page', '' ),
	array( 'POST /connection-pack/<token>', 'One-time connection-pack download', '' ),
);

$matrix    = array();
$details   = '';
$used_cli  = array();
foreach ( $catalog as $tool ) {
	$cli = isset( $tool['cli'] ) ? $tool['cli'] : '';
	if ( $cli ) {
		$used_cli[ $cli ] = true;
	}
	$needs = array_filter( array_merge( array( $tool['permission'] ), isset( $tool['extra_permissions'] ) ? $tool['extra_permissions'] : array() ) );
	$mode  = $tool['read_only'] ? 'read' : ( $tool['supports_dry_run'] ? 'write (dry run available)' : 'write' );
	$op    = $tool['method'] . ' ' . $tool['route'];

	$matrix[] = array(
		code( $op ),
		code( isset( $tool['mcp']['name'] ) ? $tool['mcp']['name'] : '' ),
		code( $cli ? 'wp ai-connector ' . $cli : '' ),
		$needs ? implode( ', ', array_map( 'code', $needs ) ) : 'sign-in only',
		$mode,
	);
	$details .= '### ' . $tool['name'] . "\n\n" . cell( $tool['description'] ) . "\n\n";
}

$proxies = array();
foreach ( AI_Site_Connector_MCP_Server::core_tools() as $tool ) {
	$proxies[] = array(
		code( $tool['name'] ),
		cell( $tool['title'] ),
		code( $tool['permission'] ),
		$tool['read_only'] ? 'read' : 'write',
	);
}

$others = array();
foreach ( $other_routes as $row ) {
	if ( $row[2] ) {
		$used_cli[ $row[2] ] = true;
	}
	$others[] = array( code( $row[0] ), $row[1], code( $row[2] ? 'wp ai-connector ' . $row[2] : '' ) );
}

// Tools listed only while their plugin is active (API-26); the docs build has neither.
$integration_cli = array(
	'acf-fields'           => 'ACF fields of a post (`wp_acf_fields`, `GET /integrations/acf/<id>`), only while Advanced Custom Fields is active',
	'woocommerce-products' => 'WooCommerce products (`wp_woocommerce_products`, `GET /integrations/woocommerce/products`), only while WooCommerce is active',
);
$integrations = array();
foreach ( $integration_cli as $command => $text ) {
	$used_cli[ $command ] = true;
	$integrations[]       = '- `wp ai-connector ' . $command . '`: ' . $text . '.';
}

$read_tools = array();
foreach ( AI_Site_Connector_Plugin::read_tool_cli_commands() as $tool => $command ) {
	$used_cli[ $command ] = true;
	$read_tools[]         = array( code( $tool ), code( 'wp ai-connector ' . $command ), code( 'read_content' ), 'read' );
}

$operator = array();
foreach ( array_keys( $commands ) as $command ) {
	if ( ! isset( $used_cli[ $command ] ) ) {
		$operator[] = '- `wp ai-connector ' . $command . '`';
	}
}

$gates = array();
foreach ( $permissions as $key => $meta ) {
	$gates[] = array(
		code( $key ),
		$meta['default'] ? 'on' : 'off',
		code( $meta['wp_cap'] ),
		cell( $meta['category'] . ( empty( $meta['reserved'] ) ? '' : ' (reserved)' ) ),
		cell( $meta['description'] ),
	);
}

$doc = <<<'MD'
# Features

<!-- Generated by bin/generate-features-doc.php. Do not edit by hand: change the code or the script, then regenerate. -->

What each surface of AI Site Connector offers: REST (under `/wp-json/ai-site-connector/v1/`), MCP (`POST /mcp`) and WP-CLI (`wp ai-connector`). The live, per-credential view is `GET /tools`; route arguments are in `GET /openapi.json`.

A call needs the WordPress capability of its route **and**, where listed, the tool permission (Tools → AI Site Connector → Permissions). Read-only mode refuses every write. See [`SECURITY_MODEL.md`](SECURITY_MODEL.md) for what these gates do not cover and [`CLAUDE_CONNECTION_GUIDE.md`](CLAUDE_CONNECTION_GUIDE.md) for authentication.

## REST, MCP and WP-CLI parity

“—” means the surface does not offer that operation.


MD;
$doc .= table( array( 'REST', 'MCP tool', 'WP-CLI', 'Tool permission', 'Access' ), $matrix );
$doc .= "\nIntegration tools (same columns: `read_content`, read):\n\n" . implode( "\n", $integrations ) . "\n";
$doc .= "\n## MCP tools over WordPress core routes\n\nThese call `/wp/v2` routes, so they have no plugin REST route.\n\n";
$doc .= table( array( 'MCP tool', 'Title', 'Tool permission', 'Access' ), $proxies );
$doc .= "\n## MCP read tools\n\nThese run in-process (no plugin REST route) and check the WordPress capability of the core route they mirror.\n\n";
$doc .= table( array( 'MCP tool', 'WP-CLI', 'Tool permission', 'Access' ), $read_tools );
$doc .= "\n## Other plugin routes\n\n";
$doc .= table( array( 'REST', 'Purpose', 'WP-CLI' ), $others );
$doc .= "\n## Operator-only WP-CLI commands\n\n" . implode( "\n", $operator ) . "\n";
$doc .= "\n## Tool permissions\n\n";
$doc .= table( array( 'Key', 'Default', 'WordPress capability', 'Category', 'What it allows' ), $gates );
$doc .= "\n## Tool reference\n\n" . rtrim( $details ) . "\n";

$target = $root . '/docs/FEATURES.md';
if ( in_array( '--check', $argv, true ) ) {
	if ( ! is_file( $target ) || file_get_contents( $target ) !== $doc ) {
		fwrite( STDERR, "docs/FEATURES.md is stale. Run: php bin/generate-features-doc.php\n" );
		exit( 1 );
	}
	echo "docs/FEATURES.md is up to date.\n";
	exit( 0 );
}
file_put_contents( $target, $doc );
echo 'Wrote docs/FEATURES.md (' . count( $matrix ) . " tools).\n";
