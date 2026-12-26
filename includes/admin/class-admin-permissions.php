<?php
/**
 * Permissions tab: the per-tool permission switches.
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

class AI_Site_Connector_Admin_Permissions {

	/**
	 * Category column content (R37UX-03): the translated category name, with
	 * 'destructive' shown as a warning badge so it stands out from the rest.
	 * The slug itself stays in the cell's data-asc-category attribute.
	 *
	 * @param string $slug Category slug from AI_Site_Connector_Permissions::catalog().
	 * @return string Escaped HTML.
	 */
	public static function category_cell( $slug ) {
		$label = esc_html( AI_Site_Connector_Permissions::category_label( $slug ) );
		if ( 'destructive' === $slug ) {
			return '<span class="asc-badge asc-bad">' . $label . '</span>';
		}
		return $label;
	}

	/**
	 * Permissions tab — checkbox grid for the tool whitelist and read-only toggle.
	 */
	public static function render_permissions() {
		$perms     = AI_Site_Connector_Permissions::get_all();
		$read_only = AI_Site_Connector_Permissions::is_read_only();
		?>
		<div class="asc-card">
			<h2><?php esc_html_e( 'Tool whitelist', 'ai-site-connector' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Each tool consults this list BEFORE executing. WP capability checks still apply on top — turning a tool on here cannot grant more than the user\'s WordPress capabilities allow; turning it off always denies it.', 'ai-site-connector' ); ?>
			</p>
			<p class="asc-kill-switch-state">
				<strong><?php esc_html_e( 'Connector switch:', 'ai-site-connector' ); ?></strong>
				<?php echo wp_kses_post( AI_Site_Connector_Admin_Page::status_badge( ! AI_Site_Connector_Permissions::is_disabled(), __( 'Enabled', 'ai-site-connector' ), __( 'Disabled — every tool is denied', 'ai-site-connector' ) ) ); ?>
				<?php
				printf(
					/* translators: 1: disable command, 2: enable command, each in a code element. */
					esc_html__( 'This is the disable switch named below. It is changed with WP-CLI only: %1$s turns the connector off and %2$s turns it back on, and both are audited.', 'ai-site-connector' ),
					'<code>' . esc_html( 'wp ai-connector disable --user=<administrator>' ) . '</code>',
					'<code>' . esc_html( 'wp ai-connector enable --user=<administrator>' ) . '</code>'
				);
				?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php AI_Site_Connector_Admin_Page::nonce_field( 'ai_site_connector_save_permissions' ); ?>
				<input type="hidden" name="action" value="ai_site_connector_save_permissions" />
				<p>
					<label>
						<input type="checkbox" name="ai_site_connector_read_only_mode" value="1" <?php checked( $read_only ); ?> />
						<strong><?php esc_html_e( 'Global read-only mode', 'ai-site-connector' ); ?></strong> —
						<?php esc_html_e( 'when on, every non-read tool is denied regardless of the per-tool settings below.', 'ai-site-connector' ); ?>
					</label>
				</p>
				<p>
					<label>
						<input type="checkbox" name="ai_site_connector_switches_cover_core" value="1" <?php checked( AI_Site_Connector_Permissions::switches_cover_core() ); ?> />
						<strong><?php esc_html_e( 'Apply the disable switch and read-only mode to AI credentials everywhere', 'ai-site-connector' ); ?></strong> —
						<?php esc_html_e( 'Application Passwords minted by this plugin, and those of AI Site Operator users, are also refused on WordPress core REST routes (such as POST /wp/v2/posts) and XML-RPC while the connector is disabled. In read-only mode they can only read there, and XML-RPC sign-in is refused. When an OAuth authorization server is configured, signed-in OAuth Bearer AI clients are held to the same rules on core REST routes. Untick this and those clients can keep writing through /wp/v2/* while the connector is disabled or read-only.', 'ai-site-connector' ); ?>
					</label>
				</p>
				<p class="asc-perm-bulk" data-asc-perm-bulk-bar hidden>
					<button type="button" class="button" data-asc-perm-bulk="on" data-asc-perm-bulk-done="<?php esc_attr_e( 'Every tool switch is now on. Save permissions to apply.', 'ai-site-connector' ); ?>"><?php esc_html_e( 'Enable all', 'ai-site-connector' ); ?></button>
					<button type="button" class="button" data-asc-perm-bulk="off" data-asc-perm-bulk-done="<?php esc_attr_e( 'Every tool switch is now off. Save permissions to apply.', 'ai-site-connector' ); ?>"><?php esc_html_e( 'Disable all', 'ai-site-connector' ); ?></button>
					<span class="asc-perm-bulk-status" role="status" aria-live="polite"></span>
				</p>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Enabled', 'ai-site-connector' ); ?></th>
							<th><?php esc_html_e( 'Tool', 'ai-site-connector' ); ?></th>
							<th><?php esc_html_e( 'Category', 'ai-site-connector' ); ?></th>
							<th><?php esc_html_e( 'WP capability required', 'ai-site-connector' ); ?></th>
							<th><?php esc_html_e( 'Default', 'ai-site-connector' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $perms as $key => $row ) : ?>
							<tr>
								<td><input type="checkbox" id="asc-perm-<?php echo esc_attr( $key ); ?>" name="ai_site_connector_perms[<?php echo esc_attr( $key ); ?>]" value="1" aria-describedby="asc-perm-desc-<?php echo esc_attr( $key ); ?>" <?php checked( $row['enabled'] ); ?> <?php disabled( ! empty( $row['reserved'] ) ); ?> /></td>
								<td>
									<label for="asc-perm-<?php echo esc_attr( $key ); ?>"><strong><?php echo esc_html( $row['label'] ); ?></strong></label> <code><?php echo esc_html( $key ); ?></code>
									<?php if ( ! empty( $row['reserved'] ) ) : ?>
										<span class="asc-badge asc-na asc-perm-reserved"><?php esc_html_e( 'Reserved, not used yet', 'ai-site-connector' ); ?></span>
									<?php endif; ?>
									<br>
									<span class="description" id="asc-perm-desc-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $row['description'] ); ?></span>
								</td>
								<td data-asc-category="<?php echo esc_attr( $row['category'] ); ?>"><?php echo wp_kses_post( self::category_cell( $row['category'] ) ); ?></td>
								<td><code><?php echo esc_html( $row['wp_cap'] ); ?></code></td>
								<td><?php echo $row['default'] ? esc_html__( 'on', 'ai-site-connector' ) : esc_html__( 'off', 'ai-site-connector' ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Save permissions', 'ai-site-connector' ); ?></button></p>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="asc-perm-reset" data-asc-confirm="<?php esc_attr_e( 'Reset every tool switch to the Default column? Unsaved changes above are discarded. Read-only mode and the core-routes switch are not changed.', 'ai-site-connector' ); ?>">
				<?php AI_Site_Connector_Admin_Page::nonce_field( 'ai_site_connector_reset_permissions' ); ?>
				<input type="hidden" name="action" value="ai_site_connector_reset_permissions" />
				<p>
					<button type="submit" class="button"><?php esc_html_e( 'Reset to defaults', 'ai-site-connector' ); ?></button>
					<span class="description"><?php esc_html_e( 'Sets every tool switch back to the Default column and saves. Read-only mode and the core-routes switch are not changed.', 'ai-site-connector' ); ?></span>
				</p>
			</form>
		</div>
		<?php
	}
}
