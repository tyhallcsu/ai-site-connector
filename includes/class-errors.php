<?php
/**
 * Stable error aliases shared by HTTP REST and MCP adapters.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Errors {
	/** Legacy wire code => canonical code. Keep wire codes for compatibility. */
	const ALIASES = array(
		'ai_site_connector_checksum_invalid' => 'ai_site_connector_checksum_invalid',
		'ai_site_connector_checksum_mismatch' => 'ai_site_connector_checksum_mismatch',
		'ai_site_connector_checksum_missing' => 'ai_site_connector_checksum_missing',
		'ai_site_connector_checksum_unavailable' => 'ai_site_connector_checksum_unavailable',
		'ai_site_connector_disabled' => 'ai_site_connector_disabled',
		'ai_site_connector_rename_failed' => 'ai_site_connector_rename_failed',
		'app_passwords_unavailable' => 'ai_site_connector_app_passwords_unavailable',
		'asc_conflict' => 'ai_site_connector_conflict',
		'asc_download_bad_redirect' => 'ai_site_connector_download_bad_redirect',
		'asc_download_http_error' => 'ai_site_connector_download_http_error',
		'asc_download_tmp' => 'ai_site_connector_download_tmp',
		'asc_download_too_large' => 'ai_site_connector_download_too_large',
		'asc_download_too_many_redirects' => 'ai_site_connector_download_too_many_redirects',
		'asc_explorer_invalid_body' => 'ai_site_connector_explorer_invalid_body',
		'asc_explorer_invalid_method' => 'ai_site_connector_explorer_invalid_method',
		'asc_explorer_invalid_param' => 'ai_site_connector_explorer_invalid_param',
		'asc_explorer_invalid_route' => 'ai_site_connector_explorer_invalid_route',
		'asc_explorer_missing_param' => 'ai_site_connector_explorer_missing_param',
		'asc_explorer_not_allowed' => 'ai_site_connector_explorer_not_allowed',
		'asc_explorer_query_too_long' => 'ai_site_connector_explorer_query_too_long',
		'asc_explorer_route_template' => 'ai_site_connector_explorer_route_template',
		'asc_explorer_unconfirmed_write' => 'ai_site_connector_explorer_unconfirmed_write',
		'asc_forbidden_post' => 'ai_site_connector_forbidden_post',
		'asc_forbidden_taxonomy' => 'ai_site_connector_forbidden_taxonomy',
		'asc_forbidden_transition' => 'ai_site_connector_forbidden_transition',
		'asc_invalid_featured_image' => 'ai_site_connector_invalid_featured_image',
		'asc_invalid_arguments' => 'ai_site_connector_invalid_param',
		'asc_invalid_param' => 'ai_site_connector_invalid_param',
		'asc_invalid_seo' => 'ai_site_connector_invalid_seo',
		'asc_invalid_slug' => 'ai_site_connector_invalid_slug',
		'asc_invalid_status' => 'ai_site_connector_invalid_status',
		'asc_invalid_taxonomy' => 'ai_site_connector_invalid_taxonomy',
		'asc_invalid_term' => 'ai_site_connector_invalid_term',
		'asc_invalid_terms' => 'ai_site_connector_invalid_terms',
		'asc_invalid_value' => 'ai_site_connector_invalid_value',
		'asc_keyset_unavailable' => 'ai_site_connector_keyset_unavailable',
		'asc_no_changes' => 'ai_site_connector_no_changes',
		'asc_post_not_found' => 'ai_site_connector_post_not_found',
		'asc_preview_operation' => 'ai_site_connector_preview_operation',
		'asc_preview_user' => 'ai_site_connector_preview_user',
		'asc_restore_would_change' => 'ai_site_connector_restore_would_change',
		'asc_scan_expired' => 'ai_site_connector_scan_expired',
		'asc_scan_forbidden' => 'ai_site_connector_scan_forbidden',
		'asc_scan_not_found' => 'ai_site_connector_scan_not_found',
		'asc_scan_query_failed' => 'ai_site_connector_scan_query_failed',
		'asc_scan_state_failed' => 'ai_site_connector_scan_state_failed',
		'asc_slug_conflict' => 'ai_site_connector_slug_conflict',
		'asc_snapshot_busy' => 'ai_site_connector_snapshot_busy',
		'asc_snapshot_failed' => 'ai_site_connector_snapshot_failed',
		'asc_snapshot_in_progress' => 'ai_site_connector_snapshot_in_progress',
		'asc_snapshot_not_found' => 'ai_site_connector_snapshot_not_found',
		'asc_snapshot_not_rollbackable' => 'ai_site_connector_snapshot_not_rollbackable',
		'asc_snapshot_quota' => 'ai_site_connector_snapshot_quota',
		'asc_too_large' => 'ai_site_connector_too_large',
		'asc_too_many_posts' => 'ai_site_connector_too_many_posts',
		'asc_unknown_field' => 'ai_site_connector_unknown_field',
		'asc_unknown_section' => 'ai_site_connector_unknown_section',
		'asc_unsupported_post_type' => 'ai_site_connector_unsupported_post_type',
		'asc_unsupported_status' => 'ai_site_connector_unsupported_status',
		'asc_unsupported_transition' => 'ai_site_connector_unsupported_transition',
		'asc_untouched_field_would_change' => 'ai_site_connector_untouched_field_would_change',
		'asc_url_bad_scheme' => 'ai_site_connector_url_bad_scheme',
		'asc_url_internal' => 'ai_site_connector_url_internal',
		'asc_url_invalid' => 'ai_site_connector_url_invalid',
		'asc_url_unresolvable' => 'ai_site_connector_url_unresolvable',
		'asc_acf_inactive' => 'ai_site_connector_acf_inactive',
		'asc_audit_bad_time' => 'ai_site_connector_audit_bad_time',
		'asc_audit_unknown_actor' => 'ai_site_connector_audit_unknown_actor',
		'asc_base64_unavailable' => 'ai_site_connector_base64_unavailable',
		'asc_batch_items' => 'ai_site_connector_batch_items',
		'asc_block_mismatch' => 'ai_site_connector_block_mismatch',
		'asc_block_not_found' => 'ai_site_connector_block_not_found',
		'asc_block_structure' => 'ai_site_connector_block_structure',
		'asc_forbidden_meta' => 'ai_site_connector_forbidden_meta',
		'asc_idempotency_in_progress' => 'ai_site_connector_idempotency_in_progress',
		'asc_idempotency_key_reused' => 'ai_site_connector_idempotency_key_reused',
		'asc_idempotency_replay_forbidden' => 'ai_site_connector_idempotency_replay_forbidden',
		'asc_idempotency_replay_missing' => 'ai_site_connector_idempotency_replay_missing',
		'asc_invalid_action' => 'ai_site_connector_invalid_action',
		'asc_invalid_block' => 'ai_site_connector_invalid_block',
		'asc_invalid_block_action' => 'ai_site_connector_invalid_block_action',
		'asc_invalid_block_path' => 'ai_site_connector_invalid_block_path',
		'asc_invalid_date' => 'ai_site_connector_invalid_date',
		'asc_invalid_fields' => 'ai_site_connector_invalid_fields',
		'asc_invalid_idempotency_key' => 'ai_site_connector_invalid_idempotency_key',
		'asc_invalid_meta' => 'ai_site_connector_invalid_meta',
		'asc_invalid_post_types' => 'ai_site_connector_invalid_post_types',
		'asc_invalid_replace' => 'ai_site_connector_invalid_replace',
		'asc_invalid_search' => 'ai_site_connector_invalid_search',
		'asc_invalid_statuses' => 'ai_site_connector_invalid_statuses',
		'asc_mcp_method_not_allowed' => 'ai_site_connector_mcp_method_not_allowed',
		'asc_mcp_origin_forbidden' => 'ai_site_connector_mcp_origin_forbidden',
		'asc_menu_not_found' => 'ai_site_connector_menu_not_found',
		'asc_meta_not_allowed' => 'ai_site_connector_meta_not_allowed',
		'asc_not_block_content' => 'ai_site_connector_not_block_content',
		'asc_plan_changed' => 'ai_site_connector_plan_changed',
		'asc_plan_expired' => 'ai_site_connector_plan_expired',
		'asc_plan_token_required' => 'ai_site_connector_plan_token_required',
		'asc_protected_page' => 'ai_site_connector_protected_page',
		'asc_redirect_exists' => 'ai_site_connector_redirect_exists',
		'asc_redirect_invalid_code' => 'ai_site_connector_redirect_invalid_code',
		'asc_redirect_invalid_source' => 'ai_site_connector_redirect_invalid_source',
		'asc_redirect_invalid_target' => 'ai_site_connector_redirect_invalid_target',
		'asc_redirect_loop' => 'ai_site_connector_redirect_loop',
		'asc_redirect_no_plugin' => 'ai_site_connector_redirect_no_plugin',
		'asc_redirect_not_found' => 'ai_site_connector_redirect_not_found',
		'asc_redirect_protected_source' => 'ai_site_connector_redirect_protected_source',
		'asc_redirect_unsupported_plugin' => 'ai_site_connector_redirect_unsupported_plugin',
		'asc_redirect_write_failed' => 'ai_site_connector_redirect_write_failed',
		'asc_restore_schedule' => 'ai_site_connector_restore_schedule',
		'asc_schedule_date' => 'ai_site_connector_schedule_date',
		'asc_site_not_found' => 'ai_site_connector_site_not_found',
		'asc_snapshot_discard_failed' => 'ai_site_connector_snapshot_discard_failed',
		'asc_snapshot_not_stuck' => 'ai_site_connector_snapshot_not_stuck',
		'asc_snapshot_usage_failed' => 'ai_site_connector_snapshot_usage_failed',
		'asc_trash_disabled' => 'ai_site_connector_trash_disabled',
		'asc_unknown_scope_preset' => 'ai_site_connector_unknown_scope_preset',
		'asc_unknown_tool' => 'ai_site_connector_unknown_tool',
		'asc_upload_too_large' => 'ai_site_connector_upload_too_large',
		'asc_url_pin_unavailable' => 'ai_site_connector_url_pin_unavailable',
		'asc_url_port_not_allowed' => 'ai_site_connector_url_port_not_allowed',
		'asc_webhook_secret_invalid' => 'ai_site_connector_webhook_secret_invalid',
		'asc_woocommerce_inactive' => 'ai_site_connector_woocommerce_inactive',
		'backup_failed' => 'ai_site_connector_backup_failed',
		'backup_incomplete' => 'ai_site_connector_backup_incomplete',
		'backup_manifest_invalid' => 'ai_site_connector_backup_manifest_invalid',
		'backup_missing' => 'ai_site_connector_backup_missing',
		'backup_version_mismatch' => 'ai_site_connector_backup_version_mismatch',
		'email_exists' => 'ai_site_connector_email_exists',
		'http_error' => 'ai_site_connector_http_error',
		'https_required' => 'ai_site_connector_https_required',
		'invalid_asset_url' => 'ai_site_connector_invalid_asset_url',
		'invalid_email' => 'ai_site_connector_invalid_email',
		'invalid_expires' => 'ai_site_connector_invalid_expires',
		'invalid_input' => 'ai_site_connector_invalid_input',
		'invalid_ip_allowlist' => 'ai_site_connector_invalid_ip_allowlist',
		'invalid_site_allowlist' => 'ai_site_connector_invalid_site_allowlist',
		'invalid_name' => 'ai_site_connector_invalid_name',
		'invalid_release' => 'ai_site_connector_invalid_release',
		'invalid_role' => 'ai_site_connector_invalid_role',
		'invalid_user' => 'ai_site_connector_invalid_user',
		'invalid_username' => 'ai_site_connector_invalid_username',
		'json_decode' => 'ai_site_connector_json_decode',
		'mkdir_failed' => 'ai_site_connector_mkdir_failed',
		'no_release' => 'ai_site_connector_no_release',
		'no_release_checksum' => 'ai_site_connector_no_release_checksum',
		'no_release_zip' => 'ai_site_connector_no_release_zip',
		'no_valid_release' => 'ai_site_connector_no_valid_release',
		'pack_token_invalid' => 'ai_site_connector_pack_token_invalid',
		'pack_token_missing' => 'ai_site_connector_pack_token_missing',
		'password_not_found' => 'ai_site_connector_password_not_found',
		'rate_limited' => 'ai_site_connector_rate_limited',
		'readme_unavailable' => 'ai_site_connector_readme_unavailable',
		'rest_application_password_expired' => 'ai_site_connector_application_password_expired',
		'rest_cannot_edit' => 'ai_site_connector_cannot_edit',
		'rest_download_failed' => 'ai_site_connector_download_failed',
		'rest_export_failed' => 'ai_site_connector_export_failed',
		'rest_forbidden' => 'ai_site_connector_forbidden',
		'rest_forbidden_app_password_auth' => 'ai_site_connector_forbidden_app_password_auth',
		'rest_forbidden_ip' => 'ai_site_connector_forbidden_ip',
		'rest_forbidden_read_only' => 'ai_site_connector_forbidden_read_only',
		'rest_forbidden_scope' => 'ai_site_connector_forbidden_scope',
		'rest_forbidden_site' => 'ai_site_connector_forbidden_site',
		'rest_forbidden_target_user' => 'ai_site_connector_forbidden_target_user',
		'rest_forbidden_tool' => 'ai_site_connector_forbidden_tool',
		'rest_invalid_json' => 'ai_site_connector_invalid_json',
		'rest_invalid_param' => 'ai_site_connector_invalid_param',
		'rest_missing_callback_param' => 'ai_site_connector_missing_callback_param',
		'rest_no_route' => 'ai_site_connector_no_route',
		'rest_not_logged_in' => 'ai_site_connector_not_logged_in',
		'rest_post_invalid_id' => 'ai_site_connector_post_not_found',
		'rest_upload_rejected' => 'ai_site_connector_upload_rejected',
		'rollback_failed' => 'ai_site_connector_rollback_failed',
		'rollback_invalid_target' => 'ai_site_connector_rollback_invalid_target',
		'rotate_failed' => 'ai_site_connector_rotate_failed',
		'username_exists' => 'ai_site_connector_username_exists',
	);

	public static function register_hooks(): void {
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'annotate_response' ), 10, 3 );
	}

	/**
	 * Canonical vocabulary; unknown third-party codes retain their identity.
	 *
	 * @param string $code Legacy or canonical error code.
	 * @return string
	 */
	public static function canonical_code( $code ): string {
		if ( preg_match( '/^http_[0-9]{3}$/', $code ) ) {
			return 'ai_site_connector_' . $code;
		}
		return isset( self::ALIASES[ $code ] ) ? self::ALIASES[ $code ] : $code;
	}

	/**
	 * Preserve legacy code, status and validation detail, adding one alias.
	 *
	 * @param array<string, mixed> $data Serialized REST error.
	 * @return array<string, mixed>
	 */
	public static function annotate_data( array $data ): array {
		if ( ! isset( $data['code'] ) || ! is_string( $data['code'] ) ) {
			return $data;
		}
		// Do not replace nonstandard third-party error data.
		if ( isset( $data['data'] ) && ! is_array( $data['data'] ) ) {
			return $data;
		}
		$data['data']['canonical_code'] = self::canonical_code( $data['code'] );
		if ( isset( $data['additional_errors'] ) && is_array( $data['additional_errors'] ) ) {
			foreach ( $data['additional_errors'] as $key => $error ) {
				if ( is_array( $error ) ) {
					$data['additional_errors'][ $key ] = self::annotate_data( $error );
				}
			}
		}
		return $data;
	}

	/**
	 * Include pre-dispatch and schema-validation errors in HTTP responses.
	 *
	 * @param WP_HTTP_Response $response REST response.
	 * @param WP_REST_Server   $server REST server (unused).
	 * @param WP_REST_Request  $request Request.
	 * @return WP_HTTP_Response
	 */
	public static function annotate_response( $response, $server, $request ) {
		unset( $server );
		$prefix = '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/';
		if ( 0 !== stripos( $request->get_route(), $prefix ) || $response->get_status() < 400 ) {
			return $response;
		}
		$data = $response->get_data();
		if ( is_array( $data ) ) {
			$response->set_data( self::annotate_data( $data ) );
		}
		return $response;
	}
}
