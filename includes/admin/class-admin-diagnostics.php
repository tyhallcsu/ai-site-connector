<?php
/**
 * Diagnostics tab: the diagnostics report, cache purge and report download.
 *
 * Tab renderer of AI_Site_Connector_Admin_Page (QAL-11). The facade keeps
 * a delegating wrapper for every public method; shared helpers (nonce
 * fields, flash notices, tab URLs) stay on the facade.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Admin_Diagnostics {

	/** Diagnostics tab — renders the capability report + a cache purge button. */
	public static function render_diagnostics() {
		$report = AI_Site_Connector_Diagnostics::generate();
		?>
		<div class="asc-card">
			<h2><?php esc_html_e( 'Cache purge', 'ai-site-connector' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Flushes WP object cache plus every supported cache plugin that is active. Cloudflare runs only if both API token and zone are set in plugin options.', 'ai-site-connector' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php AI_Site_Connector_Admin_Page::nonce_field( 'ai_site_connector_purge_cache' ); ?>
				<input type="hidden" name="action" value="ai_site_connector_purge_cache" />
				<p><button type="submit" class="button button-secondary"><?php esc_html_e( 'Purge all caches now', 'ai-site-connector' ); ?></button></p>
			</form>
		</div>

		<div class="asc-card">
			<h2><?php esc_html_e( 'Site capability report', 'ai-site-connector' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Same payload returned by GET /diagnostics/site-report. No secrets are included — safe to paste into a support thread.', 'ai-site-connector' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="asc-inline-form">
				<?php AI_Site_Connector_Admin_Page::nonce_field( 'ai_site_connector_export_diagnostics' ); ?>
				<input type="hidden" name="action" value="ai_site_connector_export_diagnostics" />
				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Download diagnostic report (JSON)', 'ai-site-connector' ); ?></button></p>
			</form>
			<details>
				<summary><?php esc_html_e( 'Preview JSON', 'ai-site-connector' ); ?></summary>
				<pre class="asc-codeblock" data-copy><?php echo esc_html( (string) wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ); ?></pre>
				<button type="button" class="button" data-asc-copy="prev"><?php esc_html_e( 'Copy JSON', 'ai-site-connector' ); ?></button><?php AI_Site_Connector_Admin_Page::render_copy_status(); ?>
			</details>
		</div>
		<?php
	}

	public static function handle_export_diagnostics() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_export_diagnostics', AI_Site_Connector_Admin_Page::NONCE_FIELD );

		$report = AI_Site_Connector_Diagnostics::generate();
		/**
		 * Filter the diagnostic report before download. Used by future
		 * features to redact extra secret keys; the report itself is built
		 * to not include passwords / tokens, but defensive filters can
		 * scrub additional values if needed.
		 *
		 * @param array $report
		 */
		$report = (array) apply_filters( 'ai_site_connector_diagnostic_report', $report );

		AI_Site_Connector_Audit_Log::record(
			'diagnostic_report_exported',
			array( 'message' => sprintf( 'Diagnostic report exported by user id %d.', get_current_user_id() ) )
		);

		$host     = wp_parse_url( home_url(), PHP_URL_HOST );
		$host     = $host ? preg_replace( '/[^A-Za-z0-9.\-]+/', '', $host ) : 'site';
		$filename = 'ai-site-connector-diagnostic-' . $host . '-' . gmdate( 'Ymd-His' ) . '.json';

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=' . $filename );
		echo wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		exit;
	}
}
