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
		// R23UX-01: the admin purge obeys the Purge cache switch, read-only
		// mode and the kill switch, so say so and disable the button.
		$gate = AI_Site_Connector_Permissions::gate_reason( AI_Site_Connector_Permissions::TOOL_PURGE_CACHE );
		?>
		<div class="asc-card">
			<h2><?php esc_html_e( 'Cache purge', 'ai-site-connector' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Clears the WordPress object cache and every supported cache plugin that is active. On a site with a persistent object cache (such as Redis or Memcached), only the runtime object cache is cleared, so other sites sharing that cache are not flushed.', 'ai-site-connector' ); ?></p>
<?php if ( AI_Site_Connector_Cache::cloudflare_configured() ) : ?>
			<p class="description asc-cache-cloudflare"><?php esc_html_e( 'Cloudflare is configured and is purged too.', 'ai-site-connector' ); ?></p>
<?php else : ?>
			<p class="description asc-cache-cloudflare"><?php echo esc_html( self::cloudflare_setup_message() ); ?></p>
<?php endif; ?>
			<p class="description asc-cache-switches">
				<?php esc_html_e( 'This button follows the AI tool switches: it works only while the Purge cache tool is on, read-only mode is off and the connector is not disabled with WP-CLI.', 'ai-site-connector' ); ?>
				<a href="<?php echo esc_url( AI_Site_Connector_Admin_Page::tab_url( 'permissions' ) ); ?>"><?php esc_html_e( 'Open Permissions', 'ai-site-connector' ); ?></a>
			</p>
<?php if ( 'allowed' !== $gate ) : ?>
			<div class="notice notice-warning inline asc-cache-blocked" id="asc-cache-blocked"><p><?php echo esc_html( self::purge_blocked_message( $gate ) ); ?></p></div>
<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php AI_Site_Connector_Admin_Page::nonce_field( 'ai_site_connector_purge_cache' ); ?>
				<input type="hidden" name="action" value="ai_site_connector_purge_cache" />
				<p><button type="submit" class="button button-secondary"<?php disabled( 'allowed' !== $gate ); ?><?php echo 'allowed' !== $gate ? ' aria-describedby="asc-cache-blocked"' : ''; ?>><?php esc_html_e( 'Purge all caches now', 'ai-site-connector' ); ?></button></p>
			</form>
		</div>

		<div class="asc-card">
			<h2 id="asc-site-report-heading"><?php esc_html_e( 'Site capability report', 'ai-site-connector' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Same payload returned by GET /diagnostics/site-report. No passwords or API keys are included, but it does contain the site admin email, your username and roles, and server file paths. Review or remove those before pasting it into a public support thread.', 'ai-site-connector' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="asc-inline-form">
				<?php AI_Site_Connector_Admin_Page::nonce_field( 'ai_site_connector_export_diagnostics' ); ?>
				<input type="hidden" name="action" value="ai_site_connector_export_diagnostics" />
				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Download diagnostic report (JSON)', 'ai-site-connector' ); ?></button></p>
			</form>
			<details>
				<summary><?php esc_html_e( 'Preview JSON', 'ai-site-connector' ); ?></summary>
				<pre class="asc-codeblock" data-copy tabindex="0" role="group" aria-labelledby="asc-site-report-heading"><?php echo esc_html( (string) wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ); ?></pre>
				<button type="button" class="button" data-asc-copy="prev" data-asc-js-only hidden><?php esc_html_e( 'Copy JSON', 'ai-site-connector' ); ?></button><?php AI_Site_Connector_Admin_Page::render_copy_status(); ?>
			</details>
		</div>
		<?php
	}

	/**
	 * Why the Diagnostics tab's Purge all caches now button is off
	 * (R23UX-01), in admin terms rather than the AI-facing gate message.
	 *
	 * @param string $reason AI_Site_Connector_Permissions::gate_reason() code.
	 * @return string
	 */
	public static function purge_blocked_message( $reason ) {
		switch ( $reason ) {
			case 'connector_disabled':
				return __( 'Purge all caches now is off because AI Site Connector is disabled with WP-CLI. Run wp ai-connector enable --user=<administrator> to turn it back on.', 'ai-site-connector' );
			case 'read_only_mode':
				return __( 'Purge all caches now is off because global read-only mode is on. Turn it off on the Permissions tab to purge from here.', 'ai-site-connector' );
			case 'whitelist_off':
				return __( 'Purge all caches now is off because the Purge cache tool is turned off on the Permissions tab.', 'ai-site-connector' );
		}
		return AI_Site_Connector_Permissions::gate_message( $reason );
	}

	/**
	 * How to turn on Cloudflare purging (R23UX-03): no admin screen sets
	 * it, only the two wp-config.php constants.
	 *
	 * @return string
	 */
	public static function cloudflare_setup_message() {
		return sprintf(
			/* translators: 1: AI_SITE_CONNECTOR_CLOUDFLARE_TOKEN, 2: AI_SITE_CONNECTOR_CLOUDFLARE_ZONE_ID (PHP constant names, do not translate). */
			__( 'Cloudflare is not configured. To purge it too, define %1$s and %2$s in wp-config.php.', 'ai-site-connector' ),
			'AI_SITE_CONNECTOR_CLOUDFLARE_TOKEN',
			'AI_SITE_CONNECTOR_CLOUDFLARE_ZONE_ID'
		);
	}

	public static function handle_export_diagnostics() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_export_diagnostics', AI_Site_Connector_Admin_Page::NONCE_FIELD );

		// generate() already applies ai_site_connector_diagnostic_report (R5UX-01).
		$report = AI_Site_Connector_Diagnostics::generate();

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
