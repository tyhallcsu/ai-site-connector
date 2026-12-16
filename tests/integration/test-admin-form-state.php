<?php
/**
 * R5UX-11: after a validation error the Setup Wizard and Generate
 * Application Password forms render the admin's input again, once.
 * Uses asc_it_render_admin_tab() from test-admin-ui.php.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'admin form state: Generate form refills scopes, IPs, expiry, name and user after a refusal (R5UX-11)',
	function () {
		$user = asc_it_user( 'editor' );
		AI_Site_Connector_Admin_Form_State::remember(
			'generate',
			array(
				'user_id'        => $user,
				'app_name'       => 'Kept <name>',
				'expires_at'     => '2099-01-02T03:04',
				'ip_allowlist'   => "192.0.2.0/24\nnot-a-cidr",
				'site_allowlist' => '',
				'scopes'         => array( 'GET:/wp/v2/posts' ),
			)
		);
		try {
			$html  = asc_it_render_admin_tab( 'credentials' );
			$again = asc_it_render_admin_tab( 'credentials' );
		} finally {
			asc_it_delete_user( $user );
		}
		asc_assert( false !== strpos( $html, 'name="ai_app_name" value="Kept &lt;name&gt;"' ), 'app name not refilled (or not escaped)' );
		asc_assert( false !== strpos( $html, 'name="ai_expires_at" value="2099-01-02T03:04"' ), 'expiry not refilled' );
		asc_assert( 1 === preg_match( "#<textarea id=\"ai_ip_allowlist\"[^>]*>192\\.0\\.2\\.0/24\nnot-a-cidr</textarea>#", $html ), 'IP allowlist not refilled' );
		asc_assert( 1 === preg_match( '#value="GET:/wp/v2/posts"\s+checked=\'checked\'#', $html ), 'scope checkbox not re-checked' );
		asc_assert( 1 === substr_count( $html, "name=\"ai_scopes[]\" value=\"GET:/wp/v2/pages\" />" ), 'unchosen scope must stay unchecked' );
		asc_assert( 1 === preg_match( '#<select id="ai_user_id".*?<option value="' . $user . '"\s+selected#s', $html ), 'user not reselected' );
		asc_assert( false === strpos( $again, 'not-a-cidr' ), 'kept input must show only once' );
		asc_assert( 0 === preg_match( '#value="GET:/wp/v2/posts"\s+checked#', $again ), 'scope still checked on the second render' );
	}
);

asc_it(
	'admin form state: wizard refills username, email, display and role but never the confirmation phrase (R5UX-11)',
	function () {
		AI_Site_Connector_Admin_Form_State::remember(
			'wizard',
			array(
				'username' => 'ai-kept-user',
				'email'    => 'kept@example.test',
				'role'     => 'editor',
				'display'  => 'Kept Agent',
			)
		);
		$html  = asc_it_render_admin_tab( 'wizard' );
		$again = asc_it_render_admin_tab( 'wizard' );
		asc_assert( false !== strpos( $html, 'name="ai_username" value="ai-kept-user"' ), 'username not refilled' );
		asc_assert( false !== strpos( $html, 'name="ai_email" value="kept@example.test"' ), 'email not refilled' );
		asc_assert( false !== strpos( $html, 'name="ai_display" value="Kept Agent"' ), 'display name not refilled' );
		if ( isset( AI_Site_Connector_User_Manager::allowed_roles()['editor'] ) ) {
			asc_assert( 1 === preg_match( '#<option value="editor"\s+selected#', $html ), 'role not reselected' );
		}
		asc_assert( false !== strpos( $html, 'name="ai_admin_confirm" value=""' ), 'confirmation phrase must always start empty' );
		asc_assert( false === strpos( $again, 'kept@example.test' ), 'kept input must show only once' );
	}
);
