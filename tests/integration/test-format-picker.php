<?php
/**
 * Format picker markup, translations and text-domain loading
 * (UX-06, UX-07, UX-08, UX-09, UX-11, UX-21, UX-35).
 *
 * @package AI_Site_Connector_Tests
 */

/**
 * Render the connection pack block for a synthetic pack.
 *
 * @return array{0:string,1:array} HTML and the formats it was built from.
 */
function asc_it_render_pack() {
	$build  = new ReflectionMethod( 'AI_Site_Connector_Admin_App_Passwords', 'build_connection_pack' );
	$render = new ReflectionMethod( 'AI_Site_Connector_Admin_Page', 'render_connection_pack' );
	if ( PHP_VERSION_ID < 80100 ) {
		$build->setAccessible( true ); // Needed before PHP 8.1; deprecated no-op later.
		$render->setAccessible( true );
	}
	$pack = $build->invoke(
		null,
		get_current_user_id(),
		array(
			'password' => 'TEST FAKE PASS WORD',
			'uuid'     => 'asc-it-uuid',
			'name'     => 'asc-it',
		)
	);
	ob_start();
	$render->invoke( null, $pack );
	return array( (string) ob_get_clean(), AI_Site_Connector_Connection_Formats::all( $pack ) );
}

asc_it(
	'format picker: every format gets a linked ARIA tab and panel, no per-id CSS (UX-08, UX-09, UX-35)',
	function () {
		list( $html, $formats ) = asc_it_render_pack();
		asc_assert( count( $formats ) >= 9, 'expected at least 9 formats, got ' . count( $formats ) );
		asc_assert( false === strpos( $html, 'type="radio"' ), 'radio-hack markup is still rendered' );
		asc_assert( 1 === preg_match( '#<div class="asc-fmt-tabs" role="tablist" aria-label="[^"]+" hidden>#', $html ), 'tablist must be labelled and hidden until JS runs' );

		$selected = 0;
		$css      = (string) file_get_contents( AI_SITE_CONNECTOR_DIR . 'assets/admin.css' );
		foreach ( $formats as $fmt ) {
			$id = preg_quote( $fmt['id'], '#' );
			asc_assert( 1 === preg_match( '#<button\s+type="button"\s+role="tab"\s+id="([^"]+-tab-' . $id . ')"\s+class="asc-fmt-tab"\s+aria-controls="([^"]+-panel-' . $id . ')"\s+aria-selected="(true|false)"\s+tabindex="(0|-1)"#', $html, $tab ), "no tab for {$fmt['id']}" );
			asc_assert( 1 === preg_match( '#<section\s+id="' . preg_quote( $tab[2], '#' ) . '"\s+class="asc-fmt-panel"\s+role="tabpanel"\s+aria-labelledby="' . preg_quote( $tab[1], '#' ) . '"#', $html ), "panel for {$fmt['id']} is not linked to its tab" );
			asc_assert( ( 'true' === $tab[3] ) === ( '0' === $tab[4] ), "roving tabindex disagrees with aria-selected for {$fmt['id']}" );
			if ( 'true' === $tab[3] ) {
				++$selected;
			}
			asc_assert( false === strpos( $css, $fmt['id'] ), "admin.css names format {$fmt['id']}" );
		}
		asc_assert_same( 1, $selected, 'exactly one tab is selected' );
		asc_assert_same( count( $formats ), substr_count( $html, 'class="asc-fmt-panel-title"' ), 'every panel has a no-JS heading' );
		asc_assert_same( count( $formats ), substr_count( $html, '<span class="asc-copy-status" role="status" aria-live="polite"></span>' ), 'every copy button has a live region (UX-21)' );
		asc_assert( false !== strpos( $html, 'CLAUDE_CONNECTION_GUIDE.md#chatgpt-and-claudeai-web-connectors' ), 'no web-connector note (UX-11)' );
	}
);

asc_it(
	'format picker: Claude Code CLI tab registers the MCP route over HTTP (UX-10)',
	function () {
		list( $html, $formats ) = asc_it_render_pack();
		$by_id = array_column( $formats, null, 'id' );
		asc_assert( isset( $by_id['claude_code_cli'] ), 'no claude_code_cli format' );
		$code = $by_id['claude_code_cli']['code'];
		asc_assert( 0 === strpos( $code, 'claude mcp add --transport http ' ), 'unexpected command: ' . $code );
		asc_assert( false !== strpos( $code, '"' . rest_url( AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp' ) . '"' ), 'command does not target the MCP route' );
		asc_assert( false !== strpos( $html, esc_html( $code ) ), 'command not rendered' );
	}
);

asc_it(
	'i18n: audit statuses, webhook formats, Docs links and JS strings go through the text domain (UX-07)',
	function () {
		$tag = function ( $translation, $text, $domain ) {
			return 'ai-site-connector' === $domain ? '[xx]' . $translation : $translation;
		};
		asc_it_with_filter(
			'gettext',
			$tag,
			function () {
				$audit = asc_it_render_admin_tab( 'audit' );
				foreach ( array( 'Success', 'Failure', 'Denied', 'Info' ) as $label ) {
					asc_assert( false !== strpos( $audit, '>[xx]' . $label . '</option>' ), "audit status {$label} untranslated" );
				}
				foreach ( array( 'Auto-detect', 'Generic JSON', 'Slack', 'Discord', 'Datadog' ) as $label ) {
					asc_assert( false !== strpos( $audit, '>[xx]' . $label . '</option>' ), "webhook format {$label} untranslated" );
				}
				$docs = asc_it_render_admin_tab( 'docs' );
				asc_assert( false !== strpos( $docs, 'rel="noopener noreferrer">[xx]README<span class="screen-reader-text"> [xx](opens in a new tab)</span>' ), 'Docs link labels untranslated' );
				asc_assert( false !== strpos( $docs, 'rel="noopener noreferrer">[xx]Security model<span class="screen-reader-text"> [xx](opens in a new tab)</span>' ), 'Docs link labels untranslated' );
				foreach ( AI_Site_Connector_Admin_Page::script_strings() as $key => $value ) {
					asc_assert( 0 === strpos( $value, '[xx]' ), "JS string {$key} untranslated" );
				}
			},
			10,
			3
		);
	}
);

asc_it(
	'i18n: the text domain loads from the plugin languages folder on init (UX-06)',
	function () {
		asc_assert( false !== has_action( 'init', array( 'AI_Site_Connector_Plugin', 'load_textdomain' ) ), 'load_textdomain is not hooked to init' );
		$data = get_file_data( AI_SITE_CONNECTOR_FILE, array( 'domain_path' => 'Domain Path' ) );
		asc_assert_same( '/languages', $data['domain_path'], 'Domain Path header' );
		if ( is_file( AI_SITE_CONNECTOR_DIR . 'README.md' ) || is_file( AI_SITE_CONNECTOR_DIR . 'docs/FEATURES.md' ) ) {
			// A repo checkout: the .pot template must exist.
			asc_assert( is_file( AI_SITE_CONNECTOR_DIR . 'languages/ai-site-connector.pot' ), 'languages/ai-site-connector.pot missing' );
		} else {
			echo "  SKIP i18n: languages/ai-site-connector.pot is not shipped (installed release ZIP); the .pot file is not checked\n";
		}

		$expected = realpath( AI_SITE_CONNECTOR_DIR . 'languages' );
		$seen     = array();
		$capture  = function ( $override, $domain, $mofile ) use ( &$seen ) {
			if ( 'ai-site-connector' === $domain ) {
				$seen[] = realpath( dirname( $mofile ) );
			}
			return $override;
		};
		asc_it_with_filter(
			'override_load_textdomain',
			$capture,
			function () {
				AI_Site_Connector_Plugin::load_textdomain();
			},
			10,
			3
		);
		if ( in_array( $expected, $seen, true ) ) {
			return;
		}
		// WordPress 6.7+ records the folder for just-in-time loading instead.
		global $wp_textdomain_registry;
		asc_assert( is_object( $wp_textdomain_registry ) && property_exists( $wp_textdomain_registry, 'custom_paths' ), 'languages folder was neither loaded nor registered: ' . wp_json_encode( $seen ) );
		$prop = new ReflectionProperty( $wp_textdomain_registry, 'custom_paths' );
		if ( PHP_VERSION_ID < 80100 ) {
			$prop->setAccessible( true );
		}
		$paths = (array) $prop->getValue( $wp_textdomain_registry );
		asc_assert( isset( $paths['ai-site-connector'] ) && realpath( $paths['ai-site-connector'] ) === $expected, 'registered path: ' . wp_json_encode( $paths ) );
	}
);
