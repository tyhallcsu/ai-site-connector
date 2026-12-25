<?php
/**
 * R34UX-01: role names in the Setup Wizard, its refusals and the Overview
 * "Authenticated as" row follow the site locale. Core roles go through
 * translate_user_role(); the AI Site Operator name, which add_role()
 * stored in the activation locale, comes from the plugin's text domain.
 * Uses asc_it_render_admin_tab() from test-admin-ui.php.
 *
 * @package AI_Site_Connector_Tests
 */

/**
 * Run $fn with gettext filters that stand in for a German locale.
 *
 * @param callable $fn Test body.
 * @return mixed What $fn returns.
 */
function asc_it_r34ux_german( callable $fn ) {
	$core   = static function ( $translation, $text, $context, $domain ) {
		$map = array(
			'Administrator' => 'Administrator (de)',
			'Editor'        => 'Redakteur',
		);
		if ( 'User role' === $context && 'default' === $domain && isset( $map[ $text ] ) ) {
			return $map[ $text ];
		}
		return $translation;
	};
	$plugin = static function ( $translation, $text, $domain ) {
		if ( 'ai-site-connector' === $domain && 'AI Site Operator' === $text ) {
			return 'KI-Website-Operator';
		}
		return $translation;
	};
	add_filter( 'gettext_with_context', $core, 10, 4 );
	add_filter( 'gettext', $plugin, 10, 3 );
	try {
		return $fn();
	} finally {
		remove_filter( 'gettext_with_context', $core, 10 );
		remove_filter( 'gettext', $plugin, 10 );
	}
}

asc_it(
	'user manager: allowed roles and role labels are translated, operator from the plugin domain (R34UX-01)',
	function () {
		asc_it_r34ux_german(
			static function () {
				$allowed = AI_Site_Connector_User_Manager::allowed_roles();
				asc_assert_same( 'Administrator (de)', $allowed['administrator'], 'administrator label' );
				asc_assert_same( 'Redakteur', $allowed['editor'], 'editor label' );
				asc_assert_same( 'KI-Website-Operator', $allowed[ AI_SITE_CONNECTOR_OPERATOR_ROLE ], 'operator label' );
				asc_assert_same( 'Redakteur', AI_Site_Connector_User_Manager::role_label( 'editor' ), 'role_label editor' );
				asc_assert_same( 'asc_no_such_role', AI_Site_Connector_User_Manager::role_label( 'asc_no_such_role' ), 'unknown slug' );

				$user = (object) array(
					'ID'    => 0,
					'roles' => array( 'editor', AI_SITE_CONNECTOR_OPERATOR_ROLE ),
				);
				asc_assert_same( 'Redakteur, KI-Website-Operator', AI_Site_Connector_Admin_Overview::role_labels( $user ), 'Overview role labels' );
			}
		);
	}
);

asc_it(
	'user manager: the wizard Role dropdown shows translated role names (R34UX-01)',
	function () {
		$html = asc_it_r34ux_german(
			static function () {
				return asc_it_render_admin_tab( 'wizard' );
			}
		);
		asc_assert( 1 === preg_match( '#<option value="editor"[^>]*>Redakteur</option>#', $html ), 'editor option not translated' );
		asc_assert( 1 === preg_match( '#<option value="' . AI_SITE_CONNECTOR_OPERATOR_ROLE . '"[^>]*>KI-Website-Operator</option>#', $html ), 'operator option not translated' );
	}
);
