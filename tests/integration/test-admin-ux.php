<?php
/**
 * Admin UX regressions from the 2026-12 admin review (UX-xx items).
 * Uses asc_it_render_admin_tab() from test-admin-ui.php.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'admin ux: explorer preselects GET and gives templated routes path inputs (UX-04, UX-05)',
	function () {
		$html = asc_it_render_admin_tab( 'api' );
		preg_match_all( '/<select class="asc-try-method"[^>]*>\s*<option value="([A-Z]+)"/', $html, $first );
		asc_assert( count( $first[1] ) > 0, 'no method pickers rendered' );
		foreach ( $first[1] as $method ) {
			// A write method may only be first when the route has no GET.
			asc_assert( in_array( $method, AI_Site_Connector_API_Explorer::METHODS, true ), 'unknown method ' . $method );
		}
		asc_assert( false !== strpos( $html, 'data-route="/ai-site-connector/v1/health"' ), 'health route missing' );
		asc_assert( 1 === preg_match( '#data-route="/ai-site-connector/v1/health".*?<select class="asc-try-method"[^>]*>\s*<option value="GET"#s', $html ), 'GET is not preselected for /health' );
		asc_assert( 1 === preg_match( '#data-route="/ai-site-connector/v1/export/page/\(\?P&lt;id&gt;[^"]*".*?class="small-text asc-try-param" data-param="id"#s', $html ), 'no id input for /export/page/(?P<id>)' );
		asc_assert( false !== strpos( $html, 'id="asc-try-body"' ), 'no JSON body textarea' );
	}
);
