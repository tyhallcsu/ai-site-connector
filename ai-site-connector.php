<?php
/**
 * Plugin Name:       AI Site Connector
 * Plugin URI:        https://github.com/tyhallcsu/ai-site-connector
 * Description:       Connect Claude / Codex / AI coding agents to a self-hosted WordPress site over the REST API using Application Passwords. No WordPress.com or Jetpack required.
 * Version:           0.48.0
 * Requires at least: 5.6
 * Requires PHP:      7.4
 * Author:            sharmanhall
 * Author URI:        https://github.com/tyhallcsu
 * License:           MIT
 * License URI:       https://opensource.org/licenses/MIT
 * Text Domain:       ai-site-connector
 * Domain Path:       /languages
 * Update URI:        https://github.com/tyhallcsu/ai-site-connector
 *
 * Optional wp-config.php constants:
 *   AI_SITE_CONNECTOR_UPDATE_PRERELEASE (bool)
 *     When true, the self-updater considers GitHub pre-release tags
 *     (e.g. v0.2.0-beta.1). Default: false (stable releases only).
 *   AI_SITE_CONNECTOR_UPDATE_PIN (string)
 *     Only offer updates inside this version line: "0.15" offers 0.15.x,
 *     "0.15.2" offers exactly 0.15.2. Default: unset (any newer release).
 *   AI_SITE_CONNECTOR_UPDATE_MIN_AGE_HOURS (int)
 *     Soak window: offer a release only once it has been published this
 *     many hours. Default: 0.
 *   AI_SITE_CONNECTOR_UPDATE_HEALTH_CHECK (bool)
 *     When false, the in-plugin "Update now" button skips the post-update
 *     loopback health check and automatic rollback. Default: true.
 *   AI_SITE_CONNECTOR_UPDATE_DISABLE (bool)
 *     Kill switch — when true, the self-updater registers no hooks and makes
 *     no network calls. Useful for managed hosts that handle updates
 *     out-of-band. Default: false.
 *   AI_SITE_CONNECTOR_MCP_DISABLE (bool)
 *     When true, the MCP HTTP transport route at
 *     /wp-json/ai-site-connector/v1/mcp is not registered. Default: false.
 *   AI_SITE_CONNECTOR_DISCOVERY_DISABLE (bool)
 *     When true, /.well-known/ai-site-connector.json is not served. Default: false.
 *   AI_SITE_CONNECTOR_OAUTH_AUTHORIZATION_SERVERS (string)
 *     Comma-separated OAuth issuer URL(s) whose Bearer tokens this site
 *     accepts for MCP (validated by an OAuth server plugin, not by this
 *     one). Publishes RFC 9728 metadata; see docs/DISCOVERY.md.
 *   AI_SITE_CONNECTOR_WEBHOOK_SECRET (string)
 *     Audit-log webhook HMAC secret. When defined and non-empty, takes
 *     precedence over the wp_option, keeping the secret out of the database.
 *   AI_SITE_CONNECTOR_CLOUDFLARE_TOKEN (string)
 *     Cloudflare API token used by /cache/purge. Same constant-first
 *     preference as the webhook secret.
 *   AI_SITE_CONNECTOR_CLOUDFLARE_ZONE_ID (string)
 *     Cloudflare zone ID paired with the token above.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'AI_SITE_CONNECTOR_VERSION', '0.48.0' );
define( 'AI_SITE_CONNECTOR_FILE', __FILE__ );
define( 'AI_SITE_CONNECTOR_DIR', plugin_dir_path( __FILE__ ) );
define( 'AI_SITE_CONNECTOR_URL', plugin_dir_url( __FILE__ ) );
define( 'AI_SITE_CONNECTOR_BASENAME', plugin_basename( __FILE__ ) );
define( 'AI_SITE_CONNECTOR_REST_NAMESPACE', 'ai-site-connector/v1' );
define( 'AI_SITE_CONNECTOR_OPERATOR_ROLE', 'ai_site_operator' );

require_once AI_SITE_CONNECTOR_DIR . 'includes/class-plugin.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-url-guard.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-roles.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-user-manager.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-application-passwords.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-app-password-meta.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-app-password-resolver.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-secret-box.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-connection-pack-token.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-usage-tracker.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-audit-webhook.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-errors.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-request-id.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-openapi.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-discovery.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-audit-log.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-audit-digest.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-permissions.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-rate-limiter.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-diagnostics.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-redirects.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-site-health.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-seo-abstraction.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-params.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-paging.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-content-inventory.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-media-audit.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-link-scanner.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-export-bundle.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-content-update.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-content-trash.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-content-search-replace.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-taxonomies.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-url-resolver.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-cache.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-idempotency.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-media.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-export.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-content-batch.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-block-edit.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-integrations.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-network.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-extension-tools.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/rest/class-rest-cache.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/rest/class-rest-connection.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/rest/class-rest-media.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/rest/class-rest-export.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/rest/class-rest-content.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/rest/class-rest-diagnostics.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/rest/class-rest-read.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-rest-controller.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-connection-formats.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/admin/class-admin-api.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/admin/class-admin-app-passwords.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/admin/class-admin-audit.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/admin/class-admin-confirm.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/admin/class-admin-connection.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/admin/class-admin-diagnostics.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/admin/class-admin-docs.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/admin/class-admin-export.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/admin/class-admin-form-state.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/admin/class-admin-overview.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/admin/class-admin-permissions.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/admin/class-admin-wizard.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-admin-page.php';
// The GitHub self-updater and its backup/rollback manager ship only in the
// GitHub release ZIP; the WordPress.org build (bin/build-release-zip.sh
// --wporg) leaves both files out and WordPress.org delivers updates.
if ( file_exists( AI_SITE_CONNECTOR_DIR . 'includes/class-updater.php' ) ) {
	require_once AI_SITE_CONNECTOR_DIR . 'includes/class-updater.php';
}
if ( file_exists( AI_SITE_CONNECTOR_DIR . 'includes/class-backup-manager.php' ) ) {
	require_once AI_SITE_CONNECTOR_DIR . 'includes/class-backup-manager.php';
}
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-api-explorer.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-onboarding.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-mcp-server.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/mcp/class-mcp-prompts.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/mcp/class-mcp-completions.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/mcp/class-mcp-read-tools.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/mcp/class-mcp-list-changed.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-abilities.php';
require_once AI_SITE_CONNECTOR_DIR . 'includes/class-access-preview.php';

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once AI_SITE_CONNECTOR_DIR . 'includes/cli/trait-cli-tool-commands.php';
	require_once AI_SITE_CONNECTOR_DIR . 'includes/class-wp-cli.php';
}

register_activation_hook( __FILE__, array( 'AI_Site_Connector_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'AI_Site_Connector_Plugin', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'AI_Site_Connector_Plugin', 'instance' ) );
