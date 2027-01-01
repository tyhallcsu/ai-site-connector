<?php
/**
 * Overview tab: site facts, connectivity checks and the updates card.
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

class AI_Site_Connector_Admin_Overview {

	/**
	 * R33UX-02: the signed-in user's roles as translated display names,
	 * comma-separated, for the Overview "Authenticated as" row and the
	 * Connection tab "Signed in as" line. A slug core no longer defines
	 * stays as the slug; an empty role list reads "Super Admin" for a
	 * network super admin and "No role on this site" otherwise.
	 *
	 * @param WP_User|object $user User with ID and roles.
	 * @return string Plain text (escape on output).
	 */
	public static function role_labels( $user ) {
		$roles  = isset( $user->roles ) ? array_values( array_filter( (array) $user->roles, 'is_string' ) ) : array();
		$labels = array();
		foreach ( $roles as $slug ) {
			// R34UX-01: one helper, so the operator role is translated too.
			$labels[] = AI_Site_Connector_User_Manager::role_label( $slug );
		}
		if ( $labels ) {
			return implode( ', ', $labels );
		}
		if ( is_multisite() && isset( $user->ID ) && is_super_admin( (int) $user->ID ) ) {
			return __( 'Super Admin', 'ai-site-connector' );
		}
		return __( 'No role on this site', 'ai-site-connector' );
	}

	public static function render_overview() {
		$user = wp_get_current_user();
		?>
		<div class="asc-grid">
			<div class="asc-card">
				<h2><?php esc_html_e( 'Site', 'ai-site-connector' ); ?></h2>
				<table class="asc-kv">
					<tr><th><?php esc_html_e( 'Site URL', 'ai-site-connector' ); ?></th><td><code><?php echo esc_html( home_url() ); ?></code></td></tr>
					<tr><th><?php esc_html_e( 'REST API base', 'ai-site-connector' ); ?></th><td><code><?php echo esc_html( rest_url() ); ?></code></td></tr>
					<tr><th><?php esc_html_e( 'WordPress version', 'ai-site-connector' ); ?></th><td><?php echo esc_html( get_bloginfo( 'version' ) ); ?></td></tr>
					<tr><th><?php esc_html_e( 'PHP version', 'ai-site-connector' ); ?></th><td><?php echo esc_html( PHP_VERSION ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Active theme', 'ai-site-connector' ); ?></th><td><?php $t = wp_get_theme(); echo esc_html( $t ? $t->get( 'Name' ) : '' ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Multisite?', 'ai-site-connector' ); ?></th><td><?php echo is_multisite() ? esc_html__( 'Yes', 'ai-site-connector' ) : esc_html__( 'No', 'ai-site-connector' ); ?></td></tr>
				</table>
			<?php AI_Site_Connector_Onboarding::render_reopen_link(); // R5UX-20: the way back to Get Started. ?></div>

			<div class="asc-card">
				<h2><?php esc_html_e( 'Connectivity checks', 'ai-site-connector' ); ?></h2>
				<table class="asc-kv">
					<tr><th><?php esc_html_e( 'HTTPS', 'ai-site-connector' ); ?></th><td><?php echo wp_kses_post( AI_Site_Connector_Admin_Page::status_badge( AI_Site_Connector_Plugin::is_https(), __( 'Enabled', 'ai-site-connector' ), AI_Site_Connector_Admin_App_Passwords::plain_http_label( AI_Site_Connector_Plugin::require_https() ) ) ); ?></td></tr>
					<tr><th><?php esc_html_e( 'REST API reachable', 'ai-site-connector' ); ?></th><td><?php echo wp_kses_post( AI_Site_Connector_Admin_Page::status_badge( AI_Site_Connector_Plugin::rest_reachable(), __( 'OK', 'ai-site-connector' ), __( 'Not reachable', 'ai-site-connector' ) ) ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Application Passwords', 'ai-site-connector' ); ?></th><td><?php echo wp_kses_post( AI_Site_Connector_Admin_Page::status_badge( AI_Site_Connector_Plugin::app_passwords_available(), __( 'Available', 'ai-site-connector' ), __( 'Disabled or unavailable', 'ai-site-connector' ) ) ); ?></td></tr>
<?php if ( AI_Site_Connector_Permissions::is_disabled() ) : // R18UX-01. ?>
					<tr class="asc-kill-switch-row"><th><?php esc_html_e( 'Connector', 'ai-site-connector' ); ?></th><td><?php echo wp_kses_post( AI_Site_Connector_Admin_Page::status_badge( false, '', __( 'Disabled with WP-CLI — AI requests get 503', 'ai-site-connector' ) ) ); ?></td></tr>
<?php endif; ?>
					<tr><th><?php esc_html_e( 'Authenticated as', 'ai-site-connector' ); ?></th><td><?php echo esc_html( $user->user_login ); ?> (<?php echo esc_html( self::role_labels( $user ) ); ?>)</td></tr>
				</table>
				<?php AI_Site_Connector_Admin_Page::render_app_passwords_blocker( '' ); ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php AI_Site_Connector_Admin_Page::nonce_field( 'ai_site_connector_test_rest' ); ?>
					<input type="hidden" name="action" value="ai_site_connector_test_rest" />
					<p><button type="submit" class="button button-secondary"><?php esc_html_e( 'Test REST API', 'ai-site-connector' ); ?></button></p>
				</form>
			</div>

			<div class="asc-card">
				<h2><?php esc_html_e( 'Recommended next steps', 'ai-site-connector' ); ?></h2>
				<ol>
					<?php foreach ( self::next_steps() as $step ) : ?>
						<li><?php echo wp_kses_post( self::next_step_html( $step ) ); ?></li>
					<?php endforeach; ?>
				</ol>
			</div>

			<?php self::render_updates_card(); ?>
		</div>
		<?php
	}

	/**
	 * Recommended next steps (R15UX-07): each names the tab that holds its
	 * control and links to it. 'text' holds one %s for the linked 'label'.
	 *
	 * @return array<int, array{tab:string, label:string, text:string}>
	 */
	public static function next_steps() {
		$credentials = __( 'Credentials', 'ai-site-connector' );
		return array(
			array(
				'tab'   => 'wizard',
				'label' => __( 'Setup Wizard', 'ai-site-connector' ),
				/* translators: %s: link to the Setup Wizard tab. */
				'text'  => __( 'Use the %s to create a dedicated AI user (recommended role: AI Site Operator).', 'ai-site-connector' ),
			),
			array(
				'tab'   => 'credentials',
				'label' => $credentials,
				/* translators: %s: link to the Credentials tab. */
				'text'  => __( 'Open the %s tab and generate an Application Password.', 'ai-site-connector' ),
			),
			array(
				'tab'   => 'credentials',
				'label' => $credentials,
				/* translators: %s: link to the Credentials tab. */
				'text'  => __( 'Copy the connection pack from the %s tab into a password manager and hand it to your AI tool.', 'ai-site-connector' ),
			),
			array(
				'tab'   => 'credentials',
				'label' => $credentials,
				/* translators: %s: link to the Credentials tab. */
				'text'  => __( 'Revoke the password on the %s tab when access is no longer needed.', 'ai-site-connector' ),
			),
		);
	}

	/**
	 * One next step as HTML: the escaped sentence with its tab name linked.
	 *
	 * @param array{tab:string, label:string, text:string} $step A {@see next_steps()} row.
	 * @return string
	 */
	public static function next_step_html( array $step ) {
		$link = sprintf( '<a href="%1$s">%2$s</a>', esc_url( AI_Site_Connector_Admin_Page::tab_url( $step['tab'] ) ), esc_html( $step['label'] ) );
		return sprintf( esc_html( $step['text'] ), $link );
	}

	/**
	 * Why the current admin lacks update_plugins (R46UX-01): file changes are
	 * disabled site-wide (DISALLOW_FILE_MODS or a file_mod_allowed filter
	 * turns update_plugins into do_not_allow for every user), the site is
	 * part of a multisite network
	 * (only super admins update plugins), or the account's role lacks it.
	 *
	 * @return string 'file_mods', 'network' or 'capability'.
	 */
	public static function update_block_cause() {
		if ( function_exists( 'wp_is_file_mod_allowed' ) && ! wp_is_file_mod_allowed( 'capability_update_core' ) ) {
			return 'file_mods';
		}
		if ( is_multisite() ) {
			return 'network';
		}
		return 'capability';
	}

	/**
	 * The Updates card line shown when the admin cannot update plugins,
	 * naming the cause rather than implying they are not an admin (R46UX-01).
	 *
	 * @return string
	 */
	public static function no_update_message() {
		switch ( self::update_block_cause() ) {
			case 'file_mods':
				return __( 'File changes are disabled on this site (by DISALLOW_FILE_MODS or a file_mod_allowed filter), so plugins are updated by your deployment process, not from WordPress.', 'ai-site-connector' );
			case 'network':
				return __( 'On a multisite network only a network (super) administrator can update plugins.', 'ai-site-connector' );
		}
		return __( 'Your account does not have the update_plugins capability; ask an administrator who has it to update plugins.', 'ai-site-connector' );
	}

	/**
	 * What to do about a withdrawn installed release, naming only the
	 * controls the Updates card actually shows (R26UX-03).
	 *
	 * @param bool $disabled    AI_SITE_CONNECTOR_UPDATE_DISABLE is set.
	 * @param bool $can_update  The admin has update_plugins.
	 * @param bool $has_update  A newer release is offered (Update now is shown).
	 * @param bool $has_backups Rollback backups are listed.
	 * @return string
	 */
	public static function withdrawn_advice( $disabled, $can_update, $has_update, $has_backups ) {
		if ( $disabled ) {
			return __( 'Self-update is disabled by AI_SITE_CONNECTOR_UPDATE_DISABLE, so install a newer release or a known-good one by hand; docs/RECOVERY.md explains how.', 'ai-site-connector' );
		}
		if ( ! $can_update ) {
			switch ( self::update_block_cause() ) {
				case 'file_mods':
					return __( 'File changes are disabled on this site (by DISALLOW_FILE_MODS or a file_mod_allowed filter), so update this plugin or roll it back through your deployment process.', 'ai-site-connector' );
				case 'network':
					return __( 'Ask a network (super) administrator to update this plugin or roll it back.', 'ai-site-connector' );
			}
			return __( 'Ask an administrator with the update_plugins capability to update this plugin or roll it back.', 'ai-site-connector' );
		}
		if ( $has_update && $has_backups ) {
			return __( 'Use Update now below, or roll back to a backup below.', 'ai-site-connector' );
		}
		if ( $has_update ) {
			return __( 'Use Update now below to install the newer release.', 'ai-site-connector' );
		}
		if ( $has_backups ) {
			return __( 'Roll back to a backup below.', 'ai-site-connector' );
		}
		return __( 'No newer release or backup is available yet. Check for updates below later, or install a known-good release by hand; docs/RECOVERY.md explains how.', 'ai-site-connector' );
	}

	private static function render_updates_card() {
		// The WordPress.org build ships without the GitHub updater (and a host may
		// remove the file): updates then come through Dashboard → Updates.
		if ( ! class_exists( 'AI_Site_Connector_Updater' ) ) {
			?>
			<div class="asc-card">
				<h2><?php esc_html_e( 'Updates', 'ai-site-connector' ); ?></h2>
				<table class="asc-kv">
					<tr>
						<th><?php esc_html_e( 'Installed version', 'ai-site-connector' ); ?></th>
						<td><code><?php echo esc_html( AI_SITE_CONNECTOR_VERSION ); ?></code></td>
					</tr>
				</table>
				<p class="description"><?php esc_html_e( 'This copy does not include the GitHub self-updater. WordPress offers updates under Dashboard → Updates.', 'ai-site-connector' ); ?></p>
			</div>
			<?php
			return;
		}
		// First visit with an empty cache: queue a background check rather
		// than calling GitHub while the page renders (UX-23).
		$queued      = AI_Site_Connector_Updater::schedule_background_check();
		$remote      = AI_Site_Connector_Updater::cached_release();
		$error       = AI_Site_Connector_Updater::cached_error();
		$disabled    = AI_Site_Connector_Updater::is_disabled();
		$prerelease  = AI_Site_Connector_Updater::include_prerelease();
		$can_update  = current_user_can( 'update_plugins' );
		$available   = AI_Site_Connector_Updater::update_available();
		$rollout     = AI_Site_Connector_Updater::rollout_policy();
		$withdrawn   = AI_Site_Connector_Updater::installed_withdrawn();
		// Rollback backups, listed below only when the admin may update.
		$backups = ! $disabled && $can_update && class_exists( 'AI_Site_Connector_Backup_Manager' ) ? AI_Site_Connector_Backup_Manager::available_backups() : array();
		?>
		<div class="asc-card">
			<h2><?php esc_html_e( 'Updates', 'ai-site-connector' ); ?></h2>
			<table class="asc-kv">
				<tr>
					<th><?php esc_html_e( 'Installed version', 'ai-site-connector' ); ?></th>
					<td><code><?php echo esc_html( AI_SITE_CONNECTOR_VERSION ); ?></code></td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Status', 'ai-site-connector' ); ?></th>
					<td>
						<?php
						if ( $disabled ) {
							echo '<span class="asc-badge asc-warn">' . esc_html__( 'Disabled by constant', 'ai-site-connector' ) . '</span>';
						} elseif ( $available && $remote ) {
							echo '<span class="asc-badge asc-warn">' . sprintf(
								/* translators: %s: new version. */
								esc_html__( 'Update available: %s', 'ai-site-connector' ),
								esc_html( $remote['version'] )
							) . '</span>';
						} elseif ( $remote ) {
							echo '<span class="asc-badge asc-ok">' . esc_html__( 'Up to date', 'ai-site-connector' ) . '</span>';
						} elseif ( $error ) {
							// R19UX-03: say why, name the constant to fix and when
							// the cached result expires; a rollout setting that
							// holds back every release is not a failure.
							$about = AI_Site_Connector_Updater::describe_error( $error );
							echo $about['neutral']
								? '<span class="asc-badge asc-na">' . esc_html__( 'No release to offer', 'ai-site-connector' ) . '</span>'
								: '<span class="asc-badge asc-bad">' . esc_html__( 'Check failed', 'ai-site-connector' ) . '</span>';
							echo '<br /><span class="description">' . esc_html( trim( $about['message'] . ' ' . $about['retry'] ) )
								. ' <code>' . esc_html( $about['code'] ) . '</code></span>';
						} elseif ( $queued ) {
							// R24UX-03: name the button only when it is shown below.
							echo '<span class="asc-badge">' . ( $can_update
								? esc_html__( 'Checking in the background — reload in a minute, or use Check for updates now', 'ai-site-connector' )
								: esc_html__( 'Checking in the background — reload in a minute', 'ai-site-connector' )
							) . '</span>';
						} else {
							echo '<span class="asc-badge">' . esc_html__( 'Not checked yet', 'ai-site-connector' ) . '</span>';
						}
						?>
					</td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Source', 'ai-site-connector' ); ?></th>
					<td>
						<a href="<?php echo esc_url( 'https://github.com/tyhallcsu/ai-site-connector/releases' ); ?>" target="_blank" rel="noopener noreferrer">github.com/tyhallcsu/ai-site-connector<?php AI_Site_Connector_Admin_Page::render_new_tab_cue(); ?></a>
						<?php if ( $prerelease ) : ?>
							<br /><span class="asc-badge asc-warn"><?php esc_html_e( 'Pre-release channel', 'ai-site-connector' ); ?></span>
						<?php endif; ?>
					</td>
				</tr>
				<?php if ( null !== $withdrawn ) : ?>
				<tr>
					<th><?php esc_html_e( 'Installed release', 'ai-site-connector' ); ?></th>
					<td>
						<span class="asc-badge asc-bad"><?php esc_html_e( 'Withdrawn by the maintainer', 'ai-site-connector' ); ?></span>
						<?php if ( '' !== $withdrawn ) : ?>
							<br /><?php echo esc_html( $withdrawn ); ?>
						<?php endif; ?>
						<br /><span class="description"><?php echo esc_html( self::withdrawn_advice( $disabled, $can_update, (bool) $available, ! empty( $backups ) ) ); ?></span>
					</td>
				</tr>
				<?php endif; ?>
				<?php if ( '' !== $rollout['pin'] || $rollout['min_age_hours'] > 0 ) : ?>
				<tr>
					<th><?php esc_html_e( 'Rollout', 'ai-site-connector' ); ?></th>
					<td>
						<?php
						if ( '' !== $rollout['pin'] ) {
							/* translators: %s: pinned version line, e.g. 0.15. */
							echo esc_html( sprintf( __( 'Pinned to %s (AI_SITE_CONNECTOR_UPDATE_PIN)', 'ai-site-connector' ), $rollout['pin'] ) ) . '<br />';
						}
						if ( $rollout['min_age_hours'] > 0 ) {
							/* translators: %d: hours. */
							echo esc_html( sprintf( _n( 'Releases are offered once they are %d hour old (AI_SITE_CONNECTOR_UPDATE_MIN_AGE_HOURS)', 'Releases are offered once they are %d hours old (AI_SITE_CONNECTOR_UPDATE_MIN_AGE_HOURS)', (int) $rollout['min_age_hours'], 'ai-site-connector' ), $rollout['min_age_hours'] ) );
						}
						?>
					</td>
				</tr>
				<?php endif; ?>
				<?php if ( $remote && ! empty( $remote['published_at'] ) ) : ?>
				<tr>
					<th><?php esc_html_e( 'Latest release', 'ai-site-connector' ); ?></th>
					<td>
						<?php
						$published = strtotime( $remote['published_at'] );
						if ( $published ) {
							echo esc_html( AI_Site_Connector_Admin_Page::format_local_time( $published, true ) );
						}
						?>
						<?php if ( ! empty( $remote['html_url'] ) ) : ?>
							 — <a href="<?php echo esc_url( $remote['html_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'release notes', 'ai-site-connector' ); ?><?php AI_Site_Connector_Admin_Page::render_new_tab_cue(); ?></a>
						<?php endif; ?>
					</td>
				</tr>
				<?php endif; ?>
			</table>

			<?php if ( ! $disabled && $can_update ) : ?>
				<div class="asc-updates-actions">
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php AI_Site_Connector_Admin_Page::nonce_field( 'ai_site_connector_check_updates', '_wpnonce' ); ?>
						<input type="hidden" name="action" value="ai_site_connector_check_updates" />
						<button type="submit" class="button button-secondary"><?php esc_html_e( 'Check for updates now', 'ai-site-connector' ); ?></button>
					</form>
					<?php if ( $available ) : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-asc-submit-once="<?php esc_attr_e( 'Updating…', 'ai-site-connector' ); ?>">
							<?php AI_Site_Connector_Admin_Page::nonce_field( 'ai_site_connector_run_update', '_wpnonce' ); ?>
							<input type="hidden" name="action" value="ai_site_connector_run_update" />
							<button type="submit" class="button button-primary"><?php
								/* translators: %s: new version. */
								echo esc_html( sprintf( __( 'Update now to %s', 'ai-site-connector' ), $remote['version'] ) );
							?></button><span class="asc-copy-status" role="status" aria-live="polite"></span>
						</form>
					<?php endif; ?>
				</div>
				<?php /* $backups is computed above (R26UX-03). */ ?>
				<?php if ( ! empty( $backups ) ) : ?>
					<details class="asc-rollback">
						<summary><?php
							printf(
								/* translators: %d: number of backups. */
								esc_html( _n( '%d backup available for rollback', '%d backups available for rollback', count( $backups ), 'ai-site-connector' ) ),
								(int) count( $backups )
							);
						?></summary>
						<p class="description"><?php esc_html_e( 'A snapshot of the previous plugin folder is kept after each update. Click below to swap a backup back in. The plugin is deactivated and reactivated automatically.', 'ai-site-connector' ); ?></p>
						<?php foreach ( $backups as $bk ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="asc-rollback-row" data-asc-confirm="<?php
								/* translators: %s: version. */
								echo esc_attr( sprintf( __( 'Rollback to v%s now? The plugin will be deactivated and reactivated.', 'ai-site-connector' ), $bk['version'] ) );
							?>" data-asc-submit-once="<?php esc_attr_e( 'Rolling back…', 'ai-site-connector' ); ?>">
								<?php AI_Site_Connector_Admin_Page::nonce_field( 'ai_site_connector_rollback', '_wpnonce' ); ?>
								<input type="hidden" name="action" value="ai_site_connector_rollback" />
								<input type="hidden" name="to_version" value="<?php echo esc_attr( $bk['version'] ); ?>" />
								<button type="submit" class="button button-secondary"><?php
									/* translators: 1: version, 2: relative time. */
									echo esc_html( sprintf( __( 'Rollback to v%1$s (saved %2$s ago)', 'ai-site-connector' ),
										$bk['version'],
										human_time_diff( $bk['modified'], time() )
									) );
								?></button><span class="asc-copy-status" role="status" aria-live="polite"></span>
							</form>
						<?php endforeach; ?>
					</details>
				<?php endif; ?>
			<?php elseif ( $disabled ) : ?>
				<p class="description"><?php
					printf(
						/* translators: %s: constant name. */
						esc_html__( 'Self-update is disabled by the %s constant in wp-config.php.', 'ai-site-connector' ),
						'<code>AI_SITE_CONNECTOR_UPDATE_DISABLE</code>'
					);
				?></p>
			<?php else : ?>
				<p class="description"><?php echo esc_html( self::no_update_message() ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}
}
