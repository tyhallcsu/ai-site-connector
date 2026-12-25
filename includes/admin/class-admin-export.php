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

	/**
	 * Lifetime of the partial-export warning flash, in seconds (R15UX-02).
	 * A download does not reload the page, so the warning must outlive the
	 * usual 60-second flash until the admin's next page load.
	 */
	const PARTIAL_FLASH_TTL = 3600;

	/** Export tab — authenticated JSON downloads. */
	public static function render_export() {
		// R20UX-04: the admin download obeys the Export manifest switch and
		// the kill switch, so say so and disable the button while it is off.
		$gate = AI_Site_Connector_Permissions::gate_reason( AI_Site_Connector_Permissions::TOOL_EXPORT_MANIFEST );
		?>
		<div class="asc-card">
			<h2><?php esc_html_e( 'Repo-sync exports', 'ai-site-connector' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Download a JSON snapshot directly to your computer. The same data is available via authenticated REST routes under /export/*.', 'ai-site-connector' ); ?>
			</p>
			<p class="description">
				<?php esc_html_e( 'A large media manifest can stop at the item or time limit. The download is then partial (complete: false in the JSON), a warning appears on the next page you load here, and you can fetch the rest with GET /export/media-manifest?after_id=<next_after_id>.', 'ai-site-connector' ); ?>
			</p>
			<p class="description asc-export-switches">
				<?php esc_html_e( 'This download follows the AI tool switches: it works only while the Export manifest tool is on and the connector is not disabled with WP-CLI.', 'ai-site-connector' ); ?>
				<a href="<?php echo esc_url( AI_Site_Connector_Admin_Page::tab_url( 'permissions' ) ); ?>"><?php esc_html_e( 'Open Permissions', 'ai-site-connector' ); ?></a>
			</p>
<?php if ( 'allowed' !== $gate ) : ?>
			<div class="notice notice-warning inline asc-export-blocked" id="asc-export-blocked"><p><?php echo esc_html( self::blocked_message( $gate ) ); ?></p></div>
<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php AI_Site_Connector_Admin_Page::nonce_field( 'ai_site_connector_export_write' ); ?>
				<input type="hidden" name="action" value="ai_site_connector_export_write" />
				<fieldset class="asc-export-kind">
					<legend><?php esc_html_e( 'Export type', 'ai-site-connector' ); ?></legend>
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
				</fieldset>
				<p><button type="submit" class="button button-primary"<?php disabled( 'allowed' !== $gate ); ?><?php echo 'allowed' !== $gate ? ' aria-describedby="asc-export-blocked"' : ''; ?>><?php esc_html_e( 'Download export', 'ai-site-connector' ); ?></button></p>
			</form>
		</div>

		<div class="asc-card">
			<h2><?php esc_html_e( 'REST routes for AI agents', 'ai-site-connector' ); ?></h2>
			<?php $base = trailingslashit( rest_url() ) . AI_SITE_CONNECTOR_REST_NAMESPACE; ?>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Method', 'ai-site-connector' ); ?></th><th><?php esc_html_e( 'URL', 'ai-site-connector' ); ?></th><th><?php esc_html_e( 'Who can call it', 'ai-site-connector' ); ?></th></tr></thead>
				<tbody>
<?php foreach ( self::rest_routes() as $route ) : ?>
					<tr><td><code>GET</code></td><td><code><?php echo esc_html( $base . $route['path'] ); ?></code></td><td><?php echo esc_html( self::route_access_label( $route['cap'] ) ); ?></td></tr>
<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Every GET /export/* REST route, in the order the Export tab lists them
	 * (R29UX-02). Mirrors AI_Site_Connector_REST_Export's register_*routes();
	 * a unit test fails if the two drift apart.
	 *
	 * @return array<int, array{path: string, cap: string}> Path under the
	 *         namespace and the capability its permission callback checks.
	 */
	public static function rest_routes() {
		return array(
			array(
				'path' => '/export/media-manifest',
				'cap'  => 'edit_posts',
			),
			array(
				'path' => '/export/recent-changes',
				'cap'  => 'edit_posts',
			),
			array(
				'path' => '/export/content-inventory',
				'cap'  => 'edit_posts',
			),
			array(
				'path' => '/export/page/{id}',
				'cap'  => 'edit_posts',
			),
			array(
				'path' => '/export/site-manifest',
				'cap'  => 'manage_options',
			),
			array(
				'path' => '/export/bundle',
				'cap'  => 'manage_options',
			),
		);
	}

	/**
	 * Who may call an export route, in admin terms (R29UX-02).
	 *
	 * @param string $cap Capability the route's permission callback checks.
	 * @return string
	 */
	public static function route_access_label( $cap ) {
		if ( 'manage_options' === $cap ) {
			return __( 'Administrators', 'ai-site-connector' );
		}
		return __( 'Users who can edit posts', 'ai-site-connector' );
	}

	/**
	 * Why the Export tab's Download export button is off (R20UX-04), in
	 * admin terms rather than the AI-facing gate message.
	 *
	 * @param string $reason AI_Site_Connector_Permissions::gate_reason() code.
	 * @return string
	 */
	public static function blocked_message( $reason ) {
		switch ( $reason ) {
			case 'connector_disabled':
				return __( 'Download export is off because AI Site Connector is disabled with WP-CLI. Run wp ai-connector enable --user=<administrator> to turn it back on.', 'ai-site-connector' );
			case 'whitelist_off':
				return __( 'Download export is off because the Export manifest tool is turned off on the Permissions tab.', 'ai-site-connector' );
		}
		return AI_Site_Connector_Permissions::gate_message( $reason );
	}

	public static function handle_export_write() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_export_write', AI_Site_Connector_Admin_Page::NONCE_FIELD );

		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_EXPORT_MANIFEST );
		if ( is_wp_error( $check ) ) {
			$data    = $check->get_error_data();
			$message = is_array( $data ) && isset( $data['reason'] ) ? self::blocked_message( (string) $data['reason'] ) : '';
			AI_Site_Connector_Admin_Page::flash_public( '' !== $message ? $message : $check->get_error_message(), 'error' );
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
		// JSON body carries complete / truncated_reason / next_after_id. Browsers
		// never show response headers, so a warning flash is stored before the
		// file streams and appears on the next admin page load (R15UX-02).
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
			header( 'X-ASC-Export-Partial: ' . self::note_partial_export( $data, (int) $res['bytes'] ) );
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON attachment, encoded by the shared export service.
		echo $res['body'];
		exit;
	}

	/**
	 * Warn the admin that a media manifest download is partial (R15UX-02).
	 *
	 * Stores a warning flash for an hour, shown on the next load of the
	 * plugin page because the download response itself cannot render a
	 * notice, and returns an ASCII-only value for the X-ASC-Export-Partial header (a
	 * translated message could carry non-ASCII bytes).
	 *
	 * @param array $data  media_manifest_all() result.
	 * @param int   $bytes Bytes written.
	 * @return string Header value.
	 */
	public static function note_partial_export( array $data, $bytes ) {
		// A download does not reload the page, so the usual 60-second flash
		// would expire while the admin stays on it.
		AI_Site_Connector_Admin_Page::flash_public( self::partial_export_message( $data, $bytes ), 'warning', array(), self::PARTIAL_FLASH_TTL );
		return sprintf(
			'count=%d; total=%d; bytes=%d; next_after_id=%d',
			(int) $data['count'],
			(int) $data['total'],
			(int) $bytes,
			(int) $data['next_after_id']
		);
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
			_n(
				'Partial export: %1$d of %2$d media item (%3$d bytes) before the time or size limit. Fetch the rest with GET /export/media-manifest?after_id=%4$d.',
				'Partial export: %1$d of %2$d media items (%3$d bytes) before the time or size limit. Fetch the rest with GET /export/media-manifest?after_id=%4$d.',
				(int) $data['total'],
				'ai-site-connector'
			),
			(int) $data['count'],
			(int) $data['total'],
			(int) $bytes,
			(int) $data['next_after_id']
		);
	}
}
