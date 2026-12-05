<?php
/**
 * Confirm configured host security restrictions without blaming plugins
 * merely because they are installed (COMPAT-05).
 *
 * Stand-ins mirror the APIs and option names in the WordPress.org releases:
 * sg-security/core/Options_Service/Options_Service.php,
 * better-wp-security/core/modules/wordpress-tweaks/module.json,
 * all-in-one-wp-security-and-firewall/classes/wp-security-general-init-tasks.php,
 * disable-json-api/classes/disable-rest-api.php.
 *
 * @package AI_Site_Connector_Tests
 */

class AI_Site_Connector_Test_SG_Options {
	public static $enabled = false;

	public static function is_enabled( $key ) {
		return 'rest_user_enumeration' === $key && self::$enabled;
	}
}

class AI_Site_Connector_Test_Solid_Modules {
	public static $active = false;
	public static $rest_api = 'default-access';
	public static $two_factor = false;
	public static $allowed_users = array();

	public static function is_active( $module ) {
		return 'two-factor' === $module ? self::$two_factor : ( 'wordpress-tweaks' === $module && self::$active );
	}

	public static function get_setting( $module, $key ) {
		if ( 'two-factor' === $module && 'application_passwords_group' === $key ) {
			return self::$allowed_users;
		}
		return 'wordpress-tweaks' === $module && 'rest_api' === $key ? self::$rest_api : null;
	}

	public static function get_container() {
		return new self();
	}

	public function get( $service ) {
		asc_assert_same( 'iThemesSecurity\\User_Groups\\Matcher', $service, 'wrong Solid Security matcher service' );
		return new AI_Site_Connector_Test_Solid_Matcher();
	}
}

class AI_Site_Connector_Test_Solid_Target {
	public static function for_user( $user ) {
		return $user;
	}
}

class AI_Site_Connector_Test_Solid_Matcher {
	public function matches( $target, $groups ) {
		return in_array( $target->ID, $groups, true );
	}
}

class AI_Site_Connector_Test_AIOS_Config {
	public $values = array();

	public function get_value( $key ) {
		return isset( $this->values[ $key ] ) ? $this->values[ $key ] : '';
	}
}

class AI_Site_Connector_Test_Disable_REST_API {}

if ( ! class_exists( 'SG_Security\\Options_Service\\Options_Service' ) ) {
	class_alias( 'AI_Site_Connector_Test_SG_Options', 'SG_Security\\Options_Service\\Options_Service' );
}
if ( ! class_exists( 'ITSEC_Modules' ) ) {
	class_alias( 'AI_Site_Connector_Test_Solid_Modules', 'ITSEC_Modules' );
}
if ( ! class_exists( 'iThemesSecurity\\User_Groups\\Match_Target' ) ) {
	class_alias( 'AI_Site_Connector_Test_Solid_Target', 'iThemesSecurity\\User_Groups\\Match_Target' );
}
if ( ! class_exists( 'Disable_REST_API' ) ) {
	class_alias( 'AI_Site_Connector_Test_Disable_REST_API', 'Disable_REST_API' );
}

asc_it(
	'host security: AIOS app-password diagnosis requires an enabled setting and unavailable passwords (COMPAT-05)',
	function () {
		global $aio_wp_security;
		$previous = isset( $aio_wp_security ) ? $aio_wp_security : null;
		$config   = new AI_Site_Connector_Test_AIOS_Config();
		$aio_wp_security = (object) array( 'configs' => $config );
		try {
			$config->values['aiowps_disable_application_password'] = '1';
			asc_assert_same( null, AI_Site_Connector_Plugin::app_passwords_blocker(), 'enabled option alone must not imply app passwords are blocked' );
			asc_it_with_filter(
				'wp_is_application_passwords_available',
				'__return_false',
				static function () use ( $config ) {
					$blocker = AI_Site_Connector_Plugin::app_passwords_blocker();
					asc_assert_same( 'aios', $blocker['source'], 'AIOS blocker not detected' );
					asc_assert( false !== strpos( $blocker['fix'], 'Disable application password' ), 'AIOS fix must name its setting' );
					$error = AI_Site_Connector_Application_Passwords::create_for_user( get_current_user_id(), 'asc-it blocked AIOS' );
					asc_assert( is_wp_error( $error ) && false !== strpos( $error->get_error_message(), 'AIOS' ), 'credential creation must surface AIOS fix' );
					$config->values['aiowps_disable_application_password'] = '';
					asc_assert_same( null, AI_Site_Connector_Plugin::app_passwords_blocker(), 'disabled AIOS option must not be blamed for another blocker' );
				}
			);
			$aio_wp_security = null;
			asc_it_with_filter(
				'wp_is_application_passwords_available',
				'__return_false',
				static function () {
					asc_assert_same( null, AI_Site_Connector_Plugin::app_passwords_blocker(), 'absent AIOS must not be blamed' );
				}
			);
		} finally {
			$aio_wp_security = $previous;
		}
	}
);

asc_it(
	'host security: Solid user groups prevent credential minting only for the excluded target (COMPAT-05)',
	function () {
		$user_id = asc_it_user( AI_SITE_CONNECTOR_OPERATOR_ROLE );
		$user    = get_userdata( $user_id );
		$filter  = static function ( $available, $target ) {
			return $available && in_array( $target->ID, AI_Site_Connector_Test_Solid_Modules::$allowed_users, true );
		};
		AI_Site_Connector_Test_Solid_Modules::$two_factor = true;
		AI_Site_Connector_Test_Solid_Modules::$allowed_users = array( get_current_user_id() );
		add_filter( 'wp_is_application_passwords_available_for_user', $filter, 10, 2 );
		try {
			$before = WP_Application_Passwords::get_user_application_passwords( $user_id );
			asc_assert_same( null, AI_Site_Connector_Plugin::app_passwords_blocker(), 'per-user denial must not be described as site-wide' );
			asc_assert_same( null, AI_Site_Connector_Plugin::app_passwords_blocker( wp_get_current_user() ), 'allowed administrator must not be blamed' );
			$blocker = AI_Site_Connector_Plugin::app_passwords_blocker( $user );
			asc_assert_same( 'solid_security', $blocker['source'], 'excluded target needs Solid Security diagnosis' );
			asc_assert( false !== strpos( $blocker['fix'], 'User Groups' ), 'fix must name the group setting' );
			$created = AI_Site_Connector_Application_Passwords::create_for_user( $user_id, 'asc-it excluded target' );
			asc_assert( is_wp_error( $created ) && false !== strpos( $created->get_error_message(), 'Solid Security' ), 'excluded target must get a named error before minting' );
			$probe = AI_Site_Connector_Diagnostics::credential_round_trip( $user );
			asc_assert_same( 'app_passwords_unavailable', $probe['code'], 'live check must detect the per-user blocker before minting' );
			asc_assert( false !== strpos( $probe['hint'], 'Solid Security' ), 'live check must name the group setting' );
			asc_assert_same( $before, WP_Application_Passwords::get_user_application_passwords( $user_id ), 'blocked target must not receive a credential' );
			AI_Site_Connector_Test_Solid_Modules::$allowed_users[] = $user_id;
			asc_assert_same( null, AI_Site_Connector_Plugin::app_passwords_blocker( $user ), 'included target must no longer be blocked' );
			$created = AI_Site_Connector_Application_Passwords::create_for_user( $user_id, 'asc-it allowed target' );
			asc_assert( is_array( $created ) && ! empty( $created['uuid'] ), 'included target must be allowed to mint' );
			AI_Site_Connector_Application_Passwords::revoke( $user_id, $created['uuid'] );
			asc_it_with_filter(
				'wp_is_application_passwords_available_for_user',
				'__return_false',
				static function () use ( $user ) {
					asc_assert_same( null, AI_Site_Connector_Plugin::app_passwords_blocker( $user ), 'another per-user filter must not be attributed to Solid when its group matches' );
				}
			);
			AI_Site_Connector_Test_Solid_Modules::$allowed_users = array();
			asc_it_with_filter(
				'wp_is_application_passwords_available',
				'__return_false',
				static function () use ( $user ) {
					asc_assert_same( null, AI_Site_Connector_Plugin::app_passwords_blocker( $user ), 'a global availability failure must not be attributed to a per-user group' );
				}
			);
			AI_Site_Connector_Test_Solid_Modules::$two_factor = false;
			asc_assert_same( null, AI_Site_Connector_Plugin::app_passwords_blocker( $user ), 'inactive Solid module must not be blamed' );
		} finally {
			remove_filter( 'wp_is_application_passwords_available_for_user', $filter, 10 );
			AI_Site_Connector_Test_Solid_Modules::$two_factor = false;
			AI_Site_Connector_Test_Solid_Modules::$allowed_users = array();
			asc_it_delete_user( $user_id );
		}
	}
);

asc_it(
	'host security: report exact enabled REST restrictions without blocking authenticated access (COMPAT-05)',
	function () {
		global $aio_wp_security;
		$previous = isset( $aio_wp_security ) ? $aio_wp_security : null;
		$old_dra  = get_option( 'disable_rest_api_options', null );
		$config   = new AI_Site_Connector_Test_AIOS_Config();
		$aio_wp_security = (object) array( 'configs' => $config );
		try {
			delete_option( 'disable_rest_api_options' );
			asc_assert_same( array(), AI_Site_Connector_Plugin::rest_api_restrictions(), 'loaded plugins with no restrictions must not be reported' );
			AI_Site_Connector_Test_SG_Options::$enabled = true;
			AI_Site_Connector_Test_Solid_Modules::$active = true;
			AI_Site_Connector_Test_Solid_Modules::$rest_api = 'restrict-access';
			$config->values['aiowps_disallow_unauthorized_rest_requests'] = '1';
			update_option( 'disable_rest_api_options', array( 'default_allow' => true, 'roles' => array( 'none' => array( 'default_allow' => false ) ) ) );
			$restrictions = AI_Site_Connector_Plugin::rest_api_restrictions();
			asc_assert_same( array( 'siteground_security', 'solid_security', 'aios', 'disable_rest_api' ), array_column( $restrictions, 'source' ), 'configured plugins not all detected' );
			foreach ( $restrictions as $restriction ) {
				asc_assert( ! empty( $restriction['message'] ) && ! empty( $restriction['fix'] ) && ! empty( $restriction['settings_url'] ), 'restriction missing remediation' );
			}
			asc_assert( false !== strpos( $restrictions[0]['message'], '/wp/v2/users/me are exempt' ), 'SiteGround restriction scope is incorrect' );
			asc_assert_same( null, AI_Site_Connector_Plugin::app_passwords_blocker(), 'REST restrictions must not imply application passwords are disabled' );
			asc_it_with_filter(
				'pre_http_request',
				static function () {
					return array( 'response' => array( 'code' => 200 ), 'body' => '{}' );
				},
				static function () use ( $restrictions ) {
					$result = AI_Site_Connector_Diagnostics::auth_probe( 'test_user', 'TEST_FAKE_KEY' );
					asc_assert_same( 'pass', $result['status'], 'an accepted authenticated request must pass despite restrictive settings' );
					$report = AI_Site_Connector_Diagnostics::generate();
					asc_assert_same( $restrictions, $report['rest_mcp']['security_restrictions'], 'shared diagnostics must expose enabled restrictions' );
				}
			);
			AI_Site_Connector_Test_SG_Options::$enabled = false;
			AI_Site_Connector_Test_Solid_Modules::$active = false;
			$config->values = array();
			asc_it_with_filter(
				'dra_allow_rest_api',
				'__return_true',
				static function () {
					asc_assert_same( array(), AI_Site_Connector_Plugin::rest_api_restrictions(), 'disabled modules and the DRA override must not be reported' );
				}
			);
			update_option( 'disable_rest_api_options', array( 'default_allow' => true, 'roles' => array() ) );
			asc_assert_same( array(), AI_Site_Connector_Plugin::rest_api_restrictions(), 'unrestricted settings must not be reported' );
		} finally {
			$aio_wp_security = $previous;
			AI_Site_Connector_Test_SG_Options::$enabled = false;
			AI_Site_Connector_Test_Solid_Modules::$active = false;
			AI_Site_Connector_Test_Solid_Modules::$rest_api = 'default-access';
			if ( null === $old_dra ) {
				delete_option( 'disable_rest_api_options' );
			} else {
				update_option( 'disable_rest_api_options', $old_dra );
			}
		}
	}
);

asc_it(
	'host security: failed auth probes name only a matching enabled REST blocker (COMPAT-05)',
	function () {
		$old_dra = get_option( 'disable_rest_api_options', null );
		try {
			AI_Site_Connector_Test_Solid_Modules::$active = true;
			AI_Site_Connector_Test_Solid_Modules::$rest_api = 'restrict-access';
			update_option( 'disable_rest_api_options', array( 'default_allow' => false ) );
			$cases = array(
				array( 'itsec_rest_api_access_restricted', 'Solid Security' ),
				array( 'rest_cannot_access', 'Disable REST API' ),
				array( 'rest_forbidden', null ),
				array( array( 'invalid' ), null ),
			);
			foreach ( $cases as $case ) {
				asc_it_with_filter(
					'pre_http_request',
					static function () use ( $case ) {
						return array( 'response' => array( 'code' => 403 ), 'body' => wp_json_encode( array( 'code' => $case[0] ) ) );
					},
					static function () use ( $case ) {
						$result = AI_Site_Connector_Diagnostics::auth_probe( 'test_user', 'TEST_FAKE_KEY' );
						asc_assert_same( 'fail', $result['status'], 'blocked probe must fail' );
						if ( null !== $case[1] ) {
							asc_assert( false !== strpos( $result['hint'], $case[1] ), 'matching REST blocker should be named' );
						} else {
							asc_assert( false === strpos( $result['hint'], 'Solid Security' ) && false === strpos( $result['hint'], 'Disable REST API' ), 'unknown response must not be attributed to a plugin' );
						}
					}
				);
			}
			AI_Site_Connector_Test_Solid_Modules::$rest_api = 'default-access';
			asc_it_with_filter(
				'pre_http_request',
				static function () {
					return array( 'response' => array( 'code' => 403 ), 'body' => '{"code":"itsec_rest_api_access_restricted"}' );
				},
				static function () {
					$result = AI_Site_Connector_Diagnostics::auth_probe( 'test_user', 'TEST_FAKE_KEY' );
					asc_assert( false === strpos( $result['hint'], 'Solid Security' ), 'disabled option must not be blamed even for matching error codes' );
				}
			);
		} finally {
			AI_Site_Connector_Test_Solid_Modules::$active = false;
			AI_Site_Connector_Test_Solid_Modules::$rest_api = 'default-access';
			if ( null === $old_dra ) {
				delete_option( 'disable_rest_api_options' );
			} else {
				update_option( 'disable_rest_api_options', $old_dra );
			}
		}
	}
);
