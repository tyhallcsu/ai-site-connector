<?php
/**
 * R32API-02: catalog input_schema properties that a WP-CLI command takes
 * under another option name, or does not take ('' with the reason).
 * Shared by tests/phpunit/test-cli-catalog-parity-r32api.php and
 * tests/integration/test-surface-parity.php; frozen so a new gap between
 * the REST/MCP arguments and the CLI options is a visible change.
 *
 * A property passes when the command documents the property itself
 * (--name, --name-with-dashes or <name>) or its alias.
 *
 * @package AI_Site_Connector_Tests
 */

return array(
	// Every command: per_page/page are the paging aliases of --limit and
	// --offset; the write commands are dry runs unless --apply.
	'common'   => array(
		'per_page' => 'limit',
		'page'     => 'offset',
		'dry_run'  => 'apply',
	),
	'commands' => array(
		'cache-purge'          => array(
			// One flag per layer on REST; --only/--skip take a layer list.
			'object'       => 'only',
			'rocket'       => 'only',
			'litespeed'    => 'only',
			'w3tc'         => 'only',
			'elementor'    => 'only',
			'cloudflare'   => 'only',
			'siteground'   => 'only',
			'super_cache'  => 'only',
			'breeze'       => 'only',
			'nginx_helper' => 'only',
			'kinsta'       => 'only',
			'wp_engine'    => 'only',
		),
		'media-sideload'       => array(
			'alt_text'          => 'alt',
			'filename_override' => 'filename',
			// Replays a retried HTTP request; a WP-CLI run is not retried by a transport.
			'idempotency_key'   => '',
		),
		'update-media'         => array(
			'items'    => 'items-file',
			'alt_text' => 'alt',
		),
		'batch-update-content' => array( 'items' => 'items-file' ),
		// One flag per field of the REST changes object (--title, --content, ...).
		'update-content'       => array( 'changes' => 'title' ),
		'trash-content'        => array( 'action' => 'restore' ),
		'search-replace'       => array( 'case_sensitive' => 'case-insensitive' ),
		'media-audit'          => array( 'only_issues' => 'all-items' ),
		'broken-links'         => array( 'only_broken' => 'all-links' ),
		// The CLI builds the bundle without a REST request's time budget.
		'export'               => array( 'time_budget' => '' ),
		// Only while ACF / WooCommerce are active.
		'acf-fields'           => array(
			'id'     => 'post_id',
			'format' => 'raw',
		),
		'woocommerce-products' => array( 'offset' => 'page' ),
	),
);
