<?php
/**
 * Native Site Health filters and result contracts on supported WordPress (OPS-11).
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'site health: registered filters expose local safe support data and native checks (OPS-11)',
	function () {
		$cron = get_option( 'cron' );
		$calls = 0;
		$http = static function () use ( &$calls ) {
			++$calls;
			return new WP_Error( 'unexpected_http', 'Site Health must use local state.' );
		};
		add_filter( 'pre_http_request', $http );
		try {
			asc_assert( false !== has_filter( 'debug_information', array( 'AI_Site_Connector_Site_Health', 'debug_information' ) ), 'Info hook registered during boot' );
			asc_assert( false !== has_filter( 'site_status_tests', array( 'AI_Site_Connector_Site_Health', 'site_status_tests' ) ), 'tests hook registered during boot' );
			$info = apply_filters( 'debug_information', array( 'test-existing' => array( 'label' => 'Keep me' ) ) );
			asc_assert_same( 'Keep me', $info['test-existing']['label'], 'other Info sections preserved' );
			$fields = $info['ai-site-connector']['fields'];
			asc_assert_same( array( 'version', 'app_passwords', 'read_only', 'mcp', 'cron_disabled', 'cron_events' ), array_keys( $fields ), 'support export has a fixed non-sensitive allowlist' );
			asc_assert_same( AI_SITE_CONNECTOR_VERSION, $fields['version']['value'], 'plugin version exported' );
			$tests = apply_filters( 'site_status_tests', array( 'direct' => array( 'test-existing' => array( 'label' => 'Keep me' ) ), 'async' => array() ) );
			asc_assert_same( 'Keep me', $tests['direct']['test-existing']['label'], 'other checks preserved' );
			foreach ( array( 'ai_site_connector_configuration', 'ai_site_connector_cron' ) as $id ) {
				asc_assert( is_callable( $tests['direct'][ $id ]['test'] ), 'native callback is callable' );
				$result = call_user_func( $tests['direct'][ $id ]['test'] );
				asc_assert_same( array( 'label', 'status', 'badge', 'description', 'actions', 'test' ), array_keys( $result ), 'native Site Health result shape' );
				asc_assert_same( $id, $result['test'], 'native test identifier' );
			}
			$result = asc_it_with_filter( 'wp_is_application_passwords_available', '__return_false', array( 'AI_Site_Connector_Site_Health', 'configuration_test' ) );
			asc_assert_same( 'recommended', $result['status'], 'unavailable authentication is actionable' );
			foreach ( AI_Site_Connector_Diagnostics::cron_health()['events'] as $hook => $event ) {
				wp_clear_scheduled_hook( $hook );
				if ( $event['required'] ) {
					wp_schedule_single_event( time() + 3600, $hook );
				}
			}
			asc_assert_same( 'good', AI_Site_Connector_Site_Health::cron_test()['status'], 'healthy events' );
			wp_clear_scheduled_hook( AI_Site_Connector_App_Password_Meta::CRON_HOOK );
			asc_assert_same( 'recommended', AI_Site_Connector_Site_Health::cron_test()['status'], 'missing sweep warns' );
			wp_schedule_single_event( time() - 900, AI_Site_Connector_App_Password_Meta::CRON_HOOK );
			$result = AI_Site_Connector_Site_Health::cron_test();
			asc_assert_same( 'recommended', $result['status'], 'overdue sweep warns' );
			asc_assert( false !== strpos( $result['description'], AI_Site_Connector_App_Password_Meta::CRON_HOOK ), 'affected hook included for support' );
			asc_assert_same( 0, $calls, 'native support surfaces make no network requests' );
		} finally {
			remove_filter( 'pre_http_request', $http );
			update_option( 'cron', $cron );
		}
	}
);
