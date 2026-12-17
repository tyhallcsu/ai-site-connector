<?php
/**
 * Admin UX regressions from the asc13 lane (R5UX-20, R5UX-22, R5UX-26).
 * Uses asc_it_render_admin_tab() from test-admin-ui.php.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'admin ux asc13: a completed checklist can be reopened from Overview (R5UX-20)',
	function () {
		$previous = get_option( AI_Site_Connector_Onboarding::OPTION, null );
		try {
			AI_Site_Connector_Onboarding::mark_completed();
			$overview = asc_it_render_admin_tab( 'overview' );
			asc_assert( false === strpos( $overview, 'tab=onboarding' ), 'Get Started tab still shown after completion' );
			asc_assert( 1 === preg_match( '#<a href="([^"]*action=ai_site_connector_reopen_onboarding[^"]*)"[^>]*>Reopen Get Started checklist</a>#', $overview, $m ), 'no reopen link on Overview' );
			$url = html_entity_decode( $m[1] );
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
			asc_assert( isset( $query['_wpnonce'] ), 'reopen link is not nonce-signed' );
			asc_assert( false !== wp_verify_nonce( $query['_wpnonce'], AI_Site_Connector_Onboarding::REOPEN_ACTION ), 'reopen nonce is not for the reopen action' );

			AI_Site_Connector_Onboarding::reopen();
			asc_assert( ! AI_Site_Connector_Onboarding::is_completed(), 'reopen did not clear the completed flag' );
			$onboarding = asc_it_render_admin_tab( 'onboarding' );
			asc_assert( false !== strpos( $onboarding, 'nav-tab nav-tab-active" aria-current="page">Get Started</a>' ), 'Get Started tab is not back' );
			asc_assert( false === strpos( asc_it_render_admin_tab( 'overview' ), 'Reopen Get Started checklist' ), 'reopen link shown while the checklist is open' );
			// Admin hooks only register inside wp-admin (is_admin()); outside it,
			// wire them the way the plugin does and check the exact callback.
			$handler = array( 'AI_Site_Connector_Onboarding', 'handle_reopen' );
			$added   = ! is_admin();
			if ( $added ) {
				AI_Site_Connector_Onboarding::register_hooks();
			}
			try {
				asc_assert( false !== has_action( 'admin_post_' . AI_Site_Connector_Onboarding::REOPEN_ACTION, $handler ), 'reopen handler not registered' );
			} finally {
				if ( $added ) {
					remove_action( 'admin_notices', array( 'AI_Site_Connector_Onboarding', 'maybe_show_welcome' ) );
					remove_action( 'admin_post_ai_site_connector_dismiss_onboarding', array( 'AI_Site_Connector_Onboarding', 'handle_dismiss' ) );
					remove_action( 'admin_post_' . AI_Site_Connector_Onboarding::REOPEN_ACTION, $handler );
				}
			}
		} finally {
			if ( null === $previous ) {
				delete_option( AI_Site_Connector_Onboarding::OPTION );
			} else {
				update_option( AI_Site_Connector_Onboarding::OPTION, $previous, false );
			}
		}
	}
);

asc_it(
	'admin ux asc13: every new-tab link has noreferrer and an "opens in a new tab" cue (R5UX-22)',
	function () {
		$checked = 0;
		foreach ( array( 'docs', 'overview', 'credentials' ) as $tab ) {
			$html = asc_it_render_admin_tab( $tab );
			preg_match_all( '#<a\b[^>]*target="_blank"[^>]*>(.*?)</a>#s', $html, $links, PREG_SET_ORDER );
			foreach ( $links as $link ) {
				++$checked;
				asc_assert( 1 === preg_match( '/\brel="noopener noreferrer"/', $link[0] ), $tab . ': new-tab link without rel="noopener noreferrer": ' . $link[0] );
				asc_assert( false !== strpos( $link[1], '<span class="screen-reader-text"> (opens in a new tab)</span>' ), $tab . ': new-tab link without screen-reader cue: ' . $link[0] );
				asc_assert( false !== strpos( $link[1], 'aria-hidden="true"' ), $tab . ': new-tab link without a decorative icon: ' . $link[0] );
			}
		}
		asc_assert( $checked >= 6, 'expected the Docs and Overview new-tab links, found ' . $checked );
	}
);

asc_it(
	'admin ux asc13: Administrator confirmation row renders visible for no-JS use (R5UX-26)',
	function () {
		$html = asc_it_render_admin_tab( 'wizard' );
		asc_assert( 1 === preg_match( '#<tr id="asc-admin-warn-row"([^>]*)>#', $html, $m ), 'confirmation row missing' );
		asc_assert( false === strpos( $m[1], 'hidden' ), 'confirmation row is server-hidden, unusable without JavaScript' );
		asc_assert( 1 === preg_match( '#<input type="text" id="ai_admin_confirm"([^>]*)>#', $html, $input ), 'confirmation input missing' );
		asc_assert( false === strpos( $input[1], 'required' ), 'confirmation input is required server-side, blocking other roles without JavaScript' );
	}
);
