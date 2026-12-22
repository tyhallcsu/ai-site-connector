<?php
/**
 * R5UX-25: the Permissions tab "Reset to defaults" admin-post action.
 *
 * @package AI_Site_Connector_Tests
 */

/**
 * Run the reset handler with a nonce, replacing wp_die() and the redirect
 * with exceptions so the case can inspect the outcome.
 *
 * @param string $nonce     Nonce to submit.
 * @param bool   $confirmed Send the confirmed=1 flag admin.js adds once its
 *                          dialog is accepted (R20UX-05); false is a no-JS submit.
 * @return array{kind:string, location?:string, message?:mixed}|null
 */
function asc_it_permissions_reset_request( $nonce, $confirmed = true ) {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Preserve the harness request; the handler verifies the supplied test nonce.
	$previous = $_REQUEST;
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Preserve the harness request.
	$previous_post = $_POST;
	$_REQUEST[ AI_Site_Connector_Admin_Page::NONCE_FIELD ] = $nonce;
	if ( $confirmed ) {
		$_POST[ AI_Site_Connector_Admin_Confirm::CONFIRM_FIELD ] = '1';
	} else {
		unset( $_POST[ AI_Site_Connector_Admin_Confirm::CONFIRM_FIELD ] );
	}
	$result = null;
	$die = static function () use ( &$result ) {
		return static function ( $message ) use ( &$result ) {
			$result = array( 'kind' => 'die', 'message' => $message );
			throw new RuntimeException( 'asc_permissions_reset_response' );
		};
	};
	$redirect = static function ( $location, $status = 302 ) use ( &$result ) {
		unset( $status );
		$result = array( 'kind' => 'redirect', 'location' => (string) $location );
		throw new RuntimeException( 'asc_permissions_reset_response' );
	};
	add_filter( 'wp_die_handler', $die );
	add_filter( 'wp_redirect', $redirect, PHP_INT_MIN, 2 );
	try {
		do_action( 'admin_post_ai_site_connector_reset_permissions' );
	} catch ( RuntimeException $error ) {
		if ( 'asc_permissions_reset_response' !== $error->getMessage() ) {
			throw $error;
		}
	} finally {
		remove_filter( 'wp_die_handler', $die );
		remove_filter( 'wp_redirect', $redirect, PHP_INT_MIN );
		$_REQUEST = $previous;
		$_POST    = $previous_post;
	}
	return $result;
}

asc_it(
	'permissions reset: restores defaults, keeps read-only mode and is audit-logged',
	function () {
		$key            = AI_Site_Connector_Permissions::OPTION_KEY;
		$prev_perms     = get_option( $key, null );
		$prev_read_only = get_option( AI_Site_Connector_Permissions::READ_ONLY_OPTION, null );
		$rows           = array();
		$track          = static function ( $row_id, $action ) use ( &$rows ) {
			if ( 'permissions_updated' === $action ) {
				$rows[] = (int) $row_id;
			}
		};
		$admin = asc_it_user( 'administrator' );
		add_action( 'ai_site_connector_audit_recorded', $track, 10, 2 );
		try {
			$all_on = array_fill_keys( array_keys( AI_Site_Connector_Permissions::catalog() ), true );
			update_option( $key, $all_on );
			update_option( AI_Site_Connector_Permissions::READ_ONLY_OPTION, 1 );

			$result = asc_it_as_user( $admin, function () {
				return asc_it_permissions_reset_request( wp_create_nonce( 'ai_site_connector_reset_permissions' ) );
			} );

			asc_assert_same( 'redirect', $result['kind'], 'handler redirects back' );
			asc_assert( false !== strpos( $result['location'], 'tab=permissions' ), 'redirects to the Permissions tab' );
			asc_assert_same( AI_Site_Connector_Permissions::default_switches(), get_option( $key ), 'switches back to defaults' );
			foreach ( AI_Site_Connector_Permissions::get_all() as $tool => $row ) {
				asc_assert_same( $row['default'], $row['enabled'], "{$tool} matches its Default column" );
			}
			asc_assert( AI_Site_Connector_Permissions::is_read_only(), 'read-only mode is not relaxed by a reset' );
			asc_assert_same( 1, count( $rows ), 'one permissions_updated audit row' );
			$row = AI_Site_Connector_Audit_Log::get_row( $rows[0] );
			asc_assert( null !== $row, 'audit row stored' );
			asc_assert( false !== strpos( (string) $row->summary, 'reset to defaults' ), 'audit summary names the reset' );
		} finally {
			remove_action( 'ai_site_connector_audit_recorded', $track, 10 );
			null === $prev_perms ? delete_option( $key ) : update_option( $key, $prev_perms );
			null === $prev_read_only ? delete_option( AI_Site_Connector_Permissions::READ_ONLY_OPTION ) : update_option( AI_Site_Connector_Permissions::READ_ONLY_OPTION, $prev_read_only );
			wp_delete_user( $admin );
		}
	}
);

asc_it(
	'permissions reset: capability and nonce failures change nothing',
	function () {
		$key        = AI_Site_Connector_Permissions::OPTION_KEY;
		$prev_perms = get_option( $key, null );
		$editor     = asc_it_user( 'editor' );
		$admin      = asc_it_user( 'administrator' );
		try {
			$all_on = array_fill_keys( array_keys( AI_Site_Connector_Permissions::catalog() ), true );
			update_option( $key, $all_on );

			$denied = asc_it_as_user( $editor, function () {
				return asc_it_permissions_reset_request( wp_create_nonce( 'ai_site_connector_reset_permissions' ) );
			} );
			asc_assert_same( 'die', $denied['kind'], 'editor is refused' );
			asc_assert_same( $all_on, get_option( $key ), 'editor cannot reset' );

			// The Save form's nonce must not authorize a reset (SEC-25).
			$wrong = asc_it_as_user( $admin, function () {
				return asc_it_permissions_reset_request( wp_create_nonce( 'ai_site_connector_save_permissions' ) );
			} );
			asc_assert_same( 'die', $wrong['kind'], 'wrong nonce is refused' );
			asc_assert_same( $all_on, get_option( $key ), 'wrong nonce cannot reset' );
		} finally {
			null === $prev_perms ? delete_option( $key ) : update_option( $key, $prev_perms );
			wp_delete_user( $editor );
			wp_delete_user( $admin );
		}
	}
);

asc_it(
	'permissions reset: without the JS confirm flag it shows a confirmation page and changes nothing (R20UX-05)',
	function () {
		$key        = AI_Site_Connector_Permissions::OPTION_KEY;
		$prev_perms = get_option( $key, null );
		$admin      = asc_it_user( 'administrator' );
		try {
			$all_on = array_fill_keys( array_keys( AI_Site_Connector_Permissions::catalog() ), true );
			update_option( $key, $all_on );

			$result = asc_it_as_user( $admin, function () {
				return asc_it_permissions_reset_request( wp_create_nonce( 'ai_site_connector_reset_permissions' ), false );
			} );
			asc_assert_same( 'die', $result['kind'], 'no-JS submit stops at the confirmation page' );
			$page = (string) $result['message'];
			asc_assert( false !== strpos( $page, 'name="action" value="ai_site_connector_reset_permissions"' ), 'page re-posts the reset action' );
			asc_assert( false !== strpos( $page, 'name="' . AI_Site_Connector_Admin_Confirm::CONFIRM_FIELD . '" value="1"' ), 'page carries the confirmed flag' );
			asc_assert( 1 === preg_match( '/name="' . AI_Site_Connector_Admin_Page::NONCE_FIELD . '" value="([^"]+)"/', $page, $m ), 'page carries a nonce' );
			// A nonce is tied to the user who saw the page, so check it as that admin.
			$nonce_ok = asc_it_as_user( $admin, function () use ( $m ) {
				return false !== wp_verify_nonce( $m[1], 'ai_site_connector_reset_permissions' );
			} );
			asc_assert( true === $nonce_ok, 'page nonce is valid for the reset' );
			asc_assert_same( $all_on, get_option( $key ), 'nothing reset before confirmation' );
		} finally {
			null === $prev_perms ? delete_option( $key ) : update_option( $key, $prev_perms );
			wp_delete_user( $admin );
		}
	}
);

asc_it(
	'permissions reset: the tab renders the bulk bar hidden and a confirmed reset form',
	function () {
		$html = asc_it_render_admin_tab( 'permissions' );
		asc_assert( false !== strpos( $html, '<p class="asc-perm-bulk" data-asc-perm-bulk-bar hidden>' ), 'bulk bar hidden without JS' );
		asc_assert( false !== strpos( $html, 'name="action" value="ai_site_connector_reset_permissions"' ), 'reset form present' );
		asc_assert( 1 === preg_match( '/<form [^>]*class="asc-perm-reset" data-asc-confirm="[^"]+"/', $html ), 'reset form asks to confirm' );
	}
);
