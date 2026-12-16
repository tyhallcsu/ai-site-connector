<?php
/**
 * WordPress Abilities API (FEAT-26): on WordPress 6.9+ every catalog tool
 * is a registered core ability that runs through the tool's REST route,
 * with the same permissions. Older WordPress registers nothing.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'abilities: every catalog tool is a core ability that runs through its REST route (FEAT-26)',
	function () {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			// WordPress < 6.9: nothing to register, and nothing may break.
			asc_assert( ! function_exists( 'wp_register_ability' ), 'abilities API half present' );
			asc_assert( count( AI_Site_Connector_Abilities::definitions() ) > 0, 'definitions still build' );
			return;
		}
		$catalog = AI_Site_Connector_REST_Controller::tools_catalog();
		foreach ( $catalog as $tool ) {
			$name = AI_Site_Connector_Abilities::ability_name( $tool['name'] );
			asc_assert( null !== wp_get_ability( $name ), 'ability not registered: ' . $name );
		}
		$category = wp_get_ability( 'ai-site-connector/whoami' )->get_category();
		asc_assert_same( 'ai-site-connector', $category, 'category' );
		asc_assert( function_exists( 'wp_get_ability_category' ) ? null !== wp_get_ability_category( 'ai-site-connector' ) : true, 'category registered' );

		$me = wp_get_ability( 'ai-site-connector/whoami' )->execute();
		asc_assert( ! is_wp_error( $me ), 'whoami ability: ' . ( is_wp_error( $me ) ? $me->get_error_message() : 'ok' ) );
		asc_assert_same( get_current_user_id(), (int) $me['user_id'], 'whoami ran as the current user' );

		$post = asc_it_post( array( 'post_title' => 'Ability original' ) );
		$sub  = asc_it_user( 'subscriber' );
		try {
			$before = asc_it_db_fingerprint();
			$dry    = wp_get_ability( 'ai-site-connector/update-content' )->execute(
				array(
					'post_id' => $post,
					'changes' => array( 'title' => 'Ability changed' ),
				)
			);
			asc_assert( ! is_wp_error( $dry ), 'update-content ability: ' . ( is_wp_error( $dry ) ? $dry->get_error_message() : 'ok' ) );
			asc_assert_same( true, $dry['dry_run'], 'dry run by default through the ability' );
			asc_assert_same( $before, asc_it_db_fingerprint(), 'ability dry run mutated the DB' );

			$write = wp_get_ability( 'ai-site-connector/update-content' )->execute(
				array(
					'post_id' => $post,
					'changes' => array( 'title' => 'Ability changed' ),
					'dry_run' => false,
				)
			);
			asc_assert( is_wp_error( $write ) && 'rest_forbidden_tool' === $write->get_error_code(), 'real write still needs write_content: ' . ( is_wp_error( $write ) ? $write->get_error_code() : 'allowed' ) );
			asc_assert_same( 'Ability original', get_post( $post )->post_title, 'refused write left the post alone' );

			$snapshots = wp_get_ability( 'ai-site-connector/list-content-snapshots' )->execute( array( 'id' => $post ) );
			asc_assert( ! is_wp_error( $snapshots ) && array() === $snapshots['snapshots'], 'path argument routed' );

			$denied = asc_it_as_user(
				$sub,
				function () {
					return array(
						wp_get_ability( 'ai-site-connector/site-capability-report' )->check_permissions(),
						wp_get_ability( 'ai-site-connector/whoami' )->check_permissions(),
					);
				}
			);
			asc_assert_same( false, $denied[0], 'subscriber cannot run an admin ability' );
		} finally {
			wp_delete_post( $post, true );
			asc_it_delete_user( $sub );
		}

		$disabled = asc_it_with_filter(
			'ai_site_connector_can_execute_tool',
			'__return_false',
			function () {
				return wp_get_ability( 'ai-site-connector/content-inventory' )->check_permissions();
			}
		);
		asc_assert_same( false, $disabled, 'tool filter denial reaches the ability permission check' );
	}
);

asc_it(
	'abilities: only read-only tools reach the official MCP adapter by default, and executions are audited (R5SEC-07)',
	function () {
		global $wpdb;
		if ( ! function_exists( 'wp_get_ability' ) ) {
			return;
		}
		foreach ( AI_Site_Connector_REST_Controller::tools_catalog() as $tool ) {
			$meta   = wp_get_ability( AI_Site_Connector_Abilities::ability_name( $tool['name'] ) )->get_meta();
			$public = isset( $meta['mcp']['public'] ) ? $meta['mcp']['public'] : null;
			asc_assert_same( ! empty( $tool['read_only'] ), $public, 'mcp.public for ' . $tool['name'] );
		}

		$table = AI_Site_Connector_Audit_Log::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test reads its own table.
		$before = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$table}" );
		$me     = wp_get_ability( 'ai-site-connector/whoami' )->execute();
		asc_assert( ! is_wp_error( $me ), 'whoami ability ran' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test reads its own table.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT action, tool, status FROM {$table} WHERE id > %d AND action LIKE %s ORDER BY id DESC LIMIT 1", $before, 'ability\_%' ), ARRAY_A );
		asc_assert( is_array( $row ), 'ability execution left an audit row' );
		asc_assert_same( 'ability_executed', $row['action'], 'audit action' );
		asc_assert_same( 'whoami', $row['tool'], 'audit tool' );
		asc_assert_same( 'success', $row['status'], 'audit status' );

		// Core refuses before execute_callback runs; the denial is still audited.
		$sub = asc_it_user( 'subscriber' );
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test reads its own table.
			$before = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$table}" );
			// The first test's subscriber check made the same denial; turn
			// the audit log's denial dedupe off so this one is recorded.
			$result = asc_it_with_filter(
				'ai_site_connector_audit_denial_limits',
				function () {
					return array(
						'dedupe_seconds'       => 0,
						'per_actor_per_minute' => 0,
					);
				},
				function () use ( $sub ) {
					return asc_it_as_user(
						$sub,
						function () {
							return wp_get_ability( 'ai-site-connector/site-capability-report' )->execute();
						}
					);
				}
			);
			asc_assert( is_wp_error( $result ), 'subscriber refused' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test reads its own table.
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT action, tool, status, actor_user_id FROM {$table} WHERE id > %d AND action = %s ORDER BY id DESC LIMIT 1", $before, 'ability_denied' ), ARRAY_A );
			asc_assert( is_array( $row ), 'refused ability left an ability_denied row' );
			asc_assert_same( 'site_capability_report', $row['tool'], 'denied tool' );
			asc_assert_same( 'denied', $row['status'], 'denied status' );
			asc_assert_same( (int) $sub, (int) $row['actor_user_id'], 'denied actor' );
		} finally {
			asc_it_delete_user( $sub );
		}
	}
);
