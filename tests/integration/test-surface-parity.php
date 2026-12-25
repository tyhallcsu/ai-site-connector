<?php
/**
 * REST / MCP / WP-CLI parity (API-10). The tools catalog is the single
 * source of truth (API-09); this fails when a surface drifts from it:
 * a route without a catalog entry, an MCP tool or CLI command nobody
 * catalogued, or a catalog entry whose route, MCP tool or CLI command does
 * not exist. The deliberate gaps are frozen below, so closing or opening
 * one is a visible change.
 *
 * @package AI_Site_Connector_Tests
 */

/**
 * Plugin REST routes as "METHOD /route" with path variables as <name>.
 *
 * @return string[]
 */
function asc_it_plugin_route_methods() {
	$ns  = '/' . AI_SITE_CONNECTOR_REST_NAMESPACE;
	$out = array();
	foreach ( rest_get_server()->get_routes() as $pattern => $handlers ) {
		if ( 0 !== strpos( $pattern, $ns . '/' ) ) {
			continue;
		}
		$route = preg_replace( '#\(\?P<([^>]+)>[^)]+\)#', '<$1>', substr( $pattern, strlen( $ns ) ) );
		foreach ( $handlers as $handler ) {
			foreach ( array_keys( array_filter( (array) $handler['methods'] ) ) as $method ) {
				$out[] = $method . ' ' . $route;
			}
		}
	}
	$out = array_values( array_unique( $out ) );
	sort( $out );
	return $out;
}

asc_it(
	'surface parity: REST routes, GET /tools, MCP tools/list and WP-CLI commands agree with the tools catalog (API-10)',
	function () {
		$catalog = AI_Site_Connector_REST_Controller::tools_catalog();
		$names   = array_column( $catalog, 'name' );
		asc_assert_same( array_values( array_unique( $names ) ), $names, 'catalog names are unique' );

		// Plugin routes that are deliberately not tools: transport, spec,
		// the catalog itself, credential plumbing and the legacy list routes
		// MCP replaces with the core /wp/v2 proxies.
		$infrastructure = array(
			'DELETE /mcp',
			'GET /connection-pack/<token>',
			'GET /mcp',
			'GET /openapi.json',
			'GET /pages',
			'GET /posts',
			'GET /tools',
			'POST /connection-pack/<token>',
			'POST /credentials/rotate-password',
			'POST /mcp',
		);
		// Catalog tools with no MCP tool (none since FEAT-13).
		$rest_only = array();
		// Catalog tools with no WP-CLI command (R5API-11 closed the rest;
		// wp core / wp plugin / wp theme / wp media cover these for operators).
		$no_cli = array( 'list_plugins', 'list_themes', 'site_info', 'upload_media_inline', 'whoami' );
		sort( $no_cli );
		// WP-CLI commands for operators that are not agent tools.
		$operator_cli = array(
			'access-preview', 'create-user', 'disable', 'enable', 'generate-password',
			'refresh-mcp-preset', 'revoke-password', 'rotate-password', 'self-test', 'status', 'stuck-snapshots',
		);

		// 1. Every plugin route is a catalog tool or listed infrastructure.
		$routes   = asc_it_plugin_route_methods();
		$tool_ops = array();
		foreach ( $catalog as $tool ) {
			$tool_ops[] = $tool['method'] . ' ' . $tool['route'];
		}
		foreach ( $tool_ops as $op ) {
			asc_assert( in_array( $op, $routes, true ), "catalog route {$op} is not registered" );
		}
		$uncatalogued = array_values( array_diff( $routes, $tool_ops ) );
		sort( $uncatalogued );
		asc_assert_same( $infrastructure, $uncatalogued, 'plugin routes missing from the tools catalog' );

		// 2. GET /tools lists the catalog, with each tool's MCP name, then the
		// MCP-only tools (core proxies and in-process read tools, R5API-25).
		$rest     = asc_it_rest( 'GET', '/tools' )->get_data();
		$mcp_only = array_merge( array_column( AI_Site_Connector_MCP_Server::core_tools(), 'name' ), array_column( AI_Site_Connector_MCP_Read_Tools::definitions(), 'name' ) );
		asc_assert_same( array_merge( $names, $mcp_only ), array_column( $rest['tools'], 'name' ), 'GET /tools names' );
		foreach ( $rest['tools'] as $tool ) {
			$expected_surface = in_array( $tool['name'], $mcp_only, true ) ? 'mcp' : ( isset( $tool['mcp_tool'] ) ? 'both' : 'rest' );
			asc_assert_same( $expected_surface, $tool['surface'], "GET /tools {$tool['name']} surface" );
			if ( 'mcp' === $tool['surface'] ) {
				asc_assert( 0 === strpos( $tool['core_route'], '/wp/v2/' ), "GET /tools {$tool['name']} core_route" );
			}
		}

		// 3. MCP tools/list is the catalog's MCP tools plus the core proxies
		// and the in-process read tools (includes/mcp/class-mcp-read-tools.php).
		$list = asc_it_mcp( 'tools/list' );
		$mcp  = array();
		foreach ( $list['result']['tools'] as $descriptor ) {
			$mcp[ $descriptor['name'] ] = $descriptor;
		}
		$expected = array_merge( array_column( AI_Site_Connector_MCP_Server::core_tools(), 'name' ), array_column( AI_Site_Connector_MCP_Read_Tools::definitions(), 'name' ) );
		$missing  = array();
		foreach ( $catalog as $tool ) {
			if ( empty( $tool['mcp']['name'] ) ) {
				$missing[] = $tool['name'];
				continue;
			}
			$expected[] = $tool['mcp']['name'];
			$schema     = isset( $tool['mcp']['input_schema'] ) ? $tool['mcp']['input_schema'] : $tool['input_schema'];
			asc_assert( isset( $mcp[ $tool['mcp']['name'] ] ), "MCP tool {$tool['mcp']['name']} ({$tool['name']}) is not listed" );
			asc_assert_same( wp_json_encode( $schema ), wp_json_encode( $mcp[ $tool['mcp']['name'] ]['inputSchema'] ), "{$tool['mcp']['name']}: inputSchema differs from the catalog" );
			asc_assert_same( $tool['read_only'], $mcp[ $tool['mcp']['name'] ]['annotations']['readOnlyHint'], "{$tool['mcp']['name']}: readOnlyHint" );
		}
		$listed = array_keys( $mcp );
		sort( $listed );
		sort( $expected );
		asc_assert_same( $expected, $listed, 'MCP tools/list' );
		sort( $missing );
		asc_assert_same( $rest_only, $missing, 'catalog tools without an MCP tool' );
		foreach ( $rest['tools'] as $tool ) {
			if ( isset( $tool['mcp_tool'] ) ) {
				asc_assert( isset( $mcp[ $tool['mcp_tool'] ] ), "GET /tools names unknown MCP tool {$tool['mcp_tool']}" );
			}
		}

		// 4. WP-CLI: catalog commands exist; the rest are operator commands.
		$cli     = AI_Site_Connector_Plugin::cli_commands();
		$backed  = array();
		$without = array();
		foreach ( $catalog as $tool ) {
			if ( empty( $tool['cli'] ) ) {
				$without[] = $tool['name'];
				continue;
			}
			asc_assert( isset( $cli[ $tool['cli'] ] ), "{$tool['name']}: WP-CLI command {$tool['cli']} is not registered" );
			$backed[] = $tool['cli'];
		}
		sort( $without );
		asc_assert_same( $no_cli, $without, 'catalog tools without a WP-CLI command' );
		// ACF / WooCommerce tools exist only while those plugins are active
		// (API-26); their commands stay registered and report the tool unavailable.
		foreach ( array( 'acf_fields' => 'acf-fields', 'woocommerce_products' => 'woocommerce-products' ) as $optional => $command ) {
			asc_assert( isset( $cli[ $command ] ), "WP-CLI command {$command} is not registered" );
			if ( ! in_array( $optional, $names, true ) ) {
				$backed[] = $command;
			}
		}
		// MCP read tools without a catalog entry have their own commands (R5API-11).
		$read_cli = AI_Site_Connector_Plugin::read_tool_cli_commands();
		asc_assert_same( array_column( AI_Site_Connector_MCP_Read_Tools::definitions(), 'name' ), array_keys( $read_cli ), 'every MCP read tool has a WP-CLI command' );
		foreach ( $read_cli as $tool => $command ) {
			asc_assert( isset( $cli[ $command ] ), "{$tool}: WP-CLI command {$command} is not registered" );
			$backed[] = $command;
		}
		// R19API-01: every MCP read tool argument (paging included) is a
		// documented option of its WP-CLI command, so CLI callers can ask
		// for what MCP callers can (list-block-parts --page, --limit/--offset).
		if ( class_exists( 'AI_Site_Connector_CLI' ) ) {
			foreach ( AI_Site_Connector_MCP_Read_Tools::definitions() as $def ) {
				$command = $read_cli[ $def['name'] ];
				$doc     = (string) ( new ReflectionMethod( 'AI_Site_Connector_CLI', $cli[ $command ] ) )->getDocComment();
				foreach ( array_keys( $def['input_schema']['properties'] ) as $field ) {
					$flag = str_replace( '_', '-', $field );
					asc_assert(
						false !== strpos( $doc, "[--{$flag}]" ) || false !== strpos( $doc, "[--{$flag}=" ) || false !== strpos( $doc, "<{$field}>" ),
						"wp ai-connector {$command}: no option for the {$def['name']} argument {$field}"
					);
				}
			}
			// R32API-02: the same for every catalog tool with a WP-CLI
			// command: each REST/MCP argument is a documented option, or a
			// frozen alias (tests/phpunit/fixtures/cli-option-aliases.php).
			$aliases = require dirname( __DIR__ ) . '/phpunit/fixtures/cli-option-aliases.php';
			foreach ( $catalog as $tool ) {
				if ( empty( $tool['cli'] ) || ! isset( $cli[ $tool['cli'] ] ) ) {
					continue;
				}
				$command = $tool['cli'];
				$doc     = (string) ( new ReflectionMethod( 'AI_Site_Connector_CLI', $cli[ $command ] ) )->getDocComment();
				$fields  = array_keys( isset( $tool['input_schema']['properties'] ) ? (array) $tool['input_schema']['properties'] : array() );
				if ( isset( $tool['mcp']['input_schema']['properties'] ) ) {
					$fields = array_unique( array_merge( $fields, array_keys( (array) $tool['mcp']['input_schema']['properties'] ) ) );
				}
				$map = ( isset( $aliases['commands'][ $command ] ) ? $aliases['commands'][ $command ] : array() ) + $aliases['common'];
				foreach ( $fields as $field ) {
					if ( isset( $map[ $field ] ) && '' === $map[ $field ] ) {
						continue;
					}
					$found = false;
					foreach ( array_filter( array( $field, isset( $map[ $field ] ) ? $map[ $field ] : '' ) ) as $name ) {
						foreach ( array_unique( array( $name, str_replace( '_', '-', $name ) ) ) as $flag ) {
							$found = $found || false !== strpos( $doc, "[--{$flag}]" ) || false !== strpos( $doc, "[--{$flag}=" ) || false !== strpos( $doc, "* --{$flag}=" ) || false !== strpos( $doc, "<{$flag}>" );
						}
					}
					asc_assert( $found, "wp ai-connector {$command}: no option for the {$tool['name']} argument {$field}" );
				}
			}
		}
		$other = array_values( array_diff( array_keys( $cli ), $backed ) );
		sort( $other );
		asc_assert_same( $operator_cli, $other, 'WP-CLI commands that are neither tools nor operator commands' );
		if ( class_exists( 'AI_Site_Connector_CLI' ) ) {
			foreach ( $cli as $command => $method ) {
				asc_assert( method_exists( 'AI_Site_Connector_CLI', $method ), "wp ai-connector {$command}: no method {$method}" );
			}
		}
	}
);
