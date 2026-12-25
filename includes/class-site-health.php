<?php
/**
 * Native WordPress Site Health support without telemetry or credential data.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Site_Health {
	public static function register_hooks() {
		add_filter( 'debug_information', array( __CLASS__, 'debug_information' ) );
		add_filter( 'site_status_tests', array( __CLASS__, 'site_status_tests' ) );
	}

	/** Only local, non-sensitive settings belong in the copyable support report. */
	public static function debug_information( $info ) {
		$cron = AI_Site_Connector_Diagnostics::cron_health();
		$events = array();
		foreach ( $cron['events'] as $hook => $event ) {
			$events[ $hook ] = $event['status'] . ( $event['next_run'] ? ' (' . gmdate( 'Y-m-d H:i:s', $event['next_run'] ) . ' UTC)' : '' );
		}
		$info['ai-site-connector'] = array(
			'label' => __( 'AI Site Connector', 'ai-site-connector' ),
			'description' => __( 'Local connector settings and scheduled events. No credentials or telemetry are included.', 'ai-site-connector' ),
			'fields' => array(
				'version' => array( 'label' => __( 'Version', 'ai-site-connector' ), 'value' => AI_SITE_CONNECTOR_VERSION ),
				'app_passwords' => array( 'label' => __( 'Application Passwords available', 'ai-site-connector' ), 'value' => AI_Site_Connector_Plugin::app_passwords_available() ? __( 'Yes', 'ai-site-connector' ) : __( 'No', 'ai-site-connector' ) ),
				'read_only' => array( 'label' => __( 'Read-only mode', 'ai-site-connector' ), 'value' => AI_Site_Connector_Permissions::is_read_only() ? __( 'Enabled', 'ai-site-connector' ) : __( 'Disabled', 'ai-site-connector' ) ),
				'mcp' => array( 'label' => __( 'MCP transport', 'ai-site-connector' ), 'value' => defined( 'AI_SITE_CONNECTOR_MCP_DISABLE' ) && AI_SITE_CONNECTOR_MCP_DISABLE ? __( 'Disabled', 'ai-site-connector' ) : __( 'Enabled', 'ai-site-connector' ) ),
				'cron_disabled' => array( 'label' => __( 'Page-load WP-Cron disabled', 'ai-site-connector' ), 'value' => $cron['disabled'] ? __( 'Yes', 'ai-site-connector' ) : __( 'No', 'ai-site-connector' ) ),
				'cron_events' => array( 'label' => __( 'Plugin scheduled events (UTC)', 'ai-site-connector' ), 'value' => $events ),
			),
		);
		return $info;
	}

	/** Both checks use local state only, so they can run synchronously. */
	public static function site_status_tests( $tests ) {
		$tests['direct']['ai_site_connector_configuration'] = array(
			'label' => __( 'AI Site Connector authentication', 'ai-site-connector' ),
			'test' => array( __CLASS__, 'configuration_test' ),
		);
		$tests['direct']['ai_site_connector_cron'] = array(
			'label' => __( 'AI Site Connector scheduled events', 'ai-site-connector' ),
			'test' => array( __CLASS__, 'cron_test' ),
		);
		$tests['direct']['ai_site_connector_snapshots'] = array(
			'label' => __( 'AI Site Connector rollback snapshots', 'ai-site-connector' ),
			'test' => array( __CLASS__, 'snapshot_test' ),
		);
		return $tests;
	}

	public static function configuration_test() {
		$healthy = AI_Site_Connector_Plugin::is_https() && AI_Site_Connector_Plugin::app_passwords_available();
		return self::result(
			'ai_site_connector_configuration',
			$healthy,
			$healthy ? __( 'AI Site Connector authentication is available', 'ai-site-connector' ) : __( 'AI Site Connector authentication needs attention', 'ai-site-connector' ),
			$healthy ? __( 'HTTPS and WordPress Application Passwords are available.', 'ai-site-connector' ) : __( 'Enable HTTPS and WordPress Application Passwords to allow secure connector authentication. Review security plugin restrictions if Application Passwords are unavailable.', 'ai-site-connector' )
		);
	}

	public static function cron_test() {
		$cron = AI_Site_Connector_Diagnostics::cron_health();
		$issues = array_merge( $cron['overdue_events'], $cron['missing_events'] );
		$description = empty( $issues )
			? __( 'Required plugin events are scheduled and none are more than five minutes overdue.', 'ai-site-connector' )
			: __( 'Some plugin events are missing or more than five minutes overdue. Check the site scheduler so audit pruning, credential expiry and queued webhooks can run.', 'ai-site-connector' );
		if ( ! empty( $issues ) ) {
			$description .= ' ' . implode( ', ', $issues ) . '.';
		}
		if ( $cron['disabled'] ) {
			$description .= ' ' . __( 'Page-load WP-Cron is disabled; a system scheduler must run WordPress cron.', 'ai-site-connector' );
		}
		return self::result(
			'ai_site_connector_cron',
			empty( $issues ),
			empty( $issues ) ? __( 'AI Site Connector scheduled events are healthy', 'ai-site-connector' ) : __( 'AI Site Connector scheduled events need attention', 'ai-site-connector' ),
			$description
		);
	}

	/**
	 * Rollback snapshot quota (SEC2-19): warn at 80% of the site-wide limit
	 * or when stuck recovery records exist, since a full quota blocks every
	 * content update.
	 */
	public static function snapshot_test() {
		$usage = AI_Site_Connector_Content_Update::snapshot_usage();
		$state = self::snapshot_state( is_wp_error( $usage ) ? null : $usage );
		return self::result( 'ai_site_connector_snapshots', $state['healthy'], $state['label'], $state['description'] );
	}

	/**
	 * Verdict for {@see snapshot_test()}.
	 *
	 * @param array|null $usage AI_Site_Connector_Content_Update::snapshot_usage(), or null when it failed.
	 * @return array{healthy:bool, label:string, description:string}
	 */
	public static function snapshot_state( $usage ) {
		if ( ! is_array( $usage ) ) {
			return array(
				'healthy'     => false,
				'label'       => __( 'AI Site Connector rollback snapshots could not be checked', 'ai-site-connector' ),
				'description' => __( 'The snapshot store could not be read. Content updates may fail until the database error is fixed.', 'ai-site-connector' ),
			);
		}
		$stuck   = count( $usage['stuck'] );
		$full    = $usage['percent'] >= AI_Site_Connector_Content_Update::QUOTA_WARN_PERCENT;
		$summary = sprintf(
			/* translators: 1: snapshots stored, 2: site limit. Plural form follows the number stored. */
			_n( '%1$d of %2$d rollback snapshot slots is in use.', '%1$d of %2$d rollback snapshot slots are in use.', (int) $usage['total'], 'ai-site-connector' ),
			$usage['total'],
			$usage['limit']
		);
		if ( $stuck > 0 ) {
			$summary .= ' ' . sprintf(
				/* translators: %d: stuck recovery snapshots. */
				_n( '%d is a stuck recovery record from an interrupted update or failed rollback.', '%d are stuck recovery records from interrupted updates or failed rollbacks.', $stuck, 'ai-site-connector' ),
				$stuck
			);
		}
		if ( ! $full && 0 === $stuck ) {
			return array(
				'healthy'     => true,
				'label'       => __( 'AI Site Connector rollback snapshots have room', 'ai-site-connector' ),
				'description' => $summary,
			);
		}
		return array(
			'healthy'     => false,
			'label'       => $full
				? __( 'AI Site Connector rollback snapshots are nearly full', 'ai-site-connector' )
				: __( 'AI Site Connector has stuck rollback snapshots', 'ai-site-connector' ),
			'description' => $summary . ' ' . __( 'When every slot is used, all content updates fail. Completed snapshots expire after 30 days; stuck ones never do. Roll the affected posts back, or review and discard stuck records with: wp ai-connector stuck-snapshots --user=admin', 'ai-site-connector' ),
		);
	}

	private static function result( $test, $healthy, $label, $description ) {
		return array(
			'label' => $label,
			'status' => $healthy ? 'good' : 'recommended',
			'badge' => array( 'label' => __( 'AI Site Connector', 'ai-site-connector' ), 'color' => 'blue' ),
			'description' => '<p>' . esc_html( $description ) . '</p>',
			'actions' => '<p><a href="' . esc_url( AI_Site_Connector_Admin_Page::tab_url( 'diagnostics' ) ) . '">' . esc_html__( 'Open connector diagnostics', 'ai-site-connector' ) . '</a></p>',
			'test' => $test,
		);
	}
}
