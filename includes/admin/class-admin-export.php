<?php
/**
 * Export tab: write a site export bundle to disk.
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

class AI_Site_Connector_Admin_Export {

	/** Export tab — authenticated JSON downloads. */
	public static function render_export() {
		?>
		<div class="asc-card">
			<h2><?php esc_html_e( 'Repo-sync exports', 'ai-site-connector' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Download a JSON snapshot directly to your computer. The same data is available via authenticated REST routes under /export/*.', 'ai-site-connector' ); ?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php AI_Site_Connector_Admin_Page::nonce_field( 'ai_site_connector_export_write' ); ?>
				<input type="hidden" name="action" value="ai_site_connector_export_write" />
				<p>
					<label>
						<input type="radio" name="export_kind" value="media-manifest" checked />
						<?php esc_html_e( 'Media manifest (attachments + alt/caption/sha256)', 'ai-site-connector' ); ?>
					</label><br>
					<label>
						<input type="radio" name="export_kind" value="recent-changes" />
						<?php esc_html_e( 'Recent changes (posts + pages, last 50)', 'ai-site-connector' ); ?>
					</label><br>
					<label>
						<input type="radio" name="export_kind" value="site-manifest" />
						<?php esc_html_e( 'Site manifest (counts + recent + detected plugins)', 'ai-site-connector' ); ?>
					</label>
				</p>
				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Download export', 'ai-site-connector' ); ?></button></p>
			</form>
		</div>

		<div class="asc-card">
			<h2><?php esc_html_e( 'REST routes for AI agents', 'ai-site-connector' ); ?></h2>
			<?php $base = trailingslashit( rest_url() ) . AI_SITE_CONNECTOR_REST_NAMESPACE; ?>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Method', 'ai-site-connector' ); ?></th><th><?php esc_html_e( 'URL', 'ai-site-connector' ); ?></th></tr></thead>
				<tbody>
					<tr><td><code>GET</code></td><td><code><?php echo esc_html( $base . '/export/media-manifest' ); ?></code></td></tr>
					<tr><td><code>GET</code></td><td><code><?php echo esc_html( $base . '/export/recent-changes' ); ?></code></td></tr>
					<tr><td><code>GET</code></td><td><code><?php echo esc_html( $base . '/export/page/{id}' ); ?></code></td></tr>
					<tr><td><code>GET</code></td><td><code><?php echo esc_html( $base . '/export/site-manifest' ); ?></code></td></tr>
				</tbody>
			</table>
		</div>
		<?php
	}

	public static function handle_export_write() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_export_write', AI_Site_Connector_Admin_Page::NONCE_FIELD );

		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_EXPORT_MANIFEST );
		if ( is_wp_error( $check ) ) {
			AI_Site_Connector_Admin_Page::flash_public( $check->get_error_message(), 'error' );
			AI_Site_Connector_Admin_Page::redirect_back_public( 'export' );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$kind = isset( $_POST['export_kind'] ) ? sanitize_key( wp_unslash( $_POST['export_kind'] ) ) : '';
		switch ( $kind ) {
			case 'media-manifest':
				// Every page, not just the first 1000 attachments (QAL-04).
				$data = AI_Site_Connector_Export::media_manifest_all();
				break;
			case 'recent-changes':
				$data = AI_Site_Connector_Export::recent_changes();
				break;
			case 'site-manifest':
				$data = AI_Site_Connector_Export::site_manifest();
				break;
			default:
				AI_Site_Connector_Admin_Page::flash_public( __( 'Unknown export kind.', 'ai-site-connector' ), 'error' );
				AI_Site_Connector_Admin_Page::redirect_back_public( 'export' );
				return;
		}

		// prepare_download() passes a generation WP_Error straight through.
		$res = AI_Site_Connector_Export::prepare_download( $kind, $data );
		if ( is_wp_error( $res ) ) {
			AI_Site_Connector_Admin_Page::flash_public( $res->get_error_message(), 'error' );
			AI_Site_Connector_Admin_Page::redirect_back_public( 'export' );
			return;
		}
		// A media manifest that stopped at the item or time limit (QAL-04): the
		// JSON body carries complete / truncated_reason / next_after_id, and a
		// response header repeats the resume hint, since a download cannot flash.
		$partial = is_array( $data ) && isset( $data['complete'] ) && ! $data['complete'];
		AI_Site_Connector_Audit_Log::record(
			'export_downloaded',
			array(
				'tool'   => AI_Site_Connector_Permissions::TOOL_EXPORT_MANIFEST,
				'status' => AI_Site_Connector_Audit_Log::STATUS_SUCCESS,
				'meta'   => array(
					'kind'     => $kind,
					'bytes'    => $res['bytes'],
					'complete' => ! $partial,
				),
			)
		);
		nocache_headers();
		header( 'Cache-Control: private, no-store, max-age=0' );
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $res['filename'] . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		if ( $partial ) {
			header( 'X-ASC-Export-Partial: ' . str_replace( array( "\r", "\n" ), ' ', self::partial_export_message( $data, (int) $res['bytes'] ) ) );
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON attachment, encoded by the shared export service.
		echo $res['body'];
		exit;
	}

	/**
	 * Flash text for a media manifest that stopped before the end of the
	 * library (QAL-04).
	 *
	 * @param array $data  media_manifest_all() result.
	 * @param int   $bytes Bytes written.
	 * @return string
	 */
	public static function partial_export_message( array $data, $bytes ) {
		return sprintf(
			/* translators: 1: items exported, 2: total attachments, 3: bytes exported, 4: attachment ID to resume after. */
			__( 'Partial export: %1$d of %2$d media items (%3$d bytes) before the time or size limit. Fetch the rest with GET /export/media-manifest?after_id=%4$d.', 'ai-site-connector' ),
			(int) $data['count'],
			(int) $data['total'],
			(int) $bytes,
			(int) $data['next_after_id']
		);
	}
}
