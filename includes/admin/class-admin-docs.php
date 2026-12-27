<?php
/**
 * Docs tab: offline quick starts and release-pinned documentation links.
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

class AI_Site_Connector_Admin_Docs {

	/**
	 * GitHub base for documentation that matches the installed release
	 * (UX-34): the vX.Y.Z tag for a release build, main for anything else
	 * (a development or pre-release copy).
	 *
	 * @param string|null $version Plugin version; defaults to the installed one.
	 * @return string
	 */
	public static function docs_base( $version = null ) {
		$version = null === $version ? AI_SITE_CONNECTOR_VERSION : (string) $version;
		if ( preg_match( '/^\d+\.\d+\.\d+$/', $version ) ) {
			return 'https://github.com/tyhallcsu/ai-site-connector/blob/v' . $version . '/';
		}
		return AI_Site_Connector_Admin_Page::DOCS_BASE;
	}

	/**
	 * Offline quick-start checklists for the Docs tab (UX-34): one per
	 * client, short enough to follow without opening GitHub.
	 *
	 * @return array<string, array{label:string, steps:string[]}>
	 */
	public static function quick_starts() {
		$create = __( 'Setup Wizard: create a dedicated AI user (role: AI Site Operator).', 'ai-site-connector' );
		$pack   = __( 'Credentials: generate an Application Password and check that the pre-flight shows verified.', 'ai-site-connector' );
		// R50UX-02: health is public, so it proves nothing about the credential
		// and never stamps Connection Test. Match Get Started step 5 instead.
		$test   = __( "Ask the agent to call the wp_whoami tool or GET /me/capabilities and confirm it reports the AI user's login. Connection Test then shows the last signed-in request; anonymous calls such as health do not count.", 'ai-site-connector' );
		return array(
			'claude_desktop' => array(
				'label' => __( 'Claude Desktop', 'ai-site-connector' ),
				'steps' => array(
					$create,
					$pack,
					__( 'Copy the "Claude Desktop (MCP)" snippet into claude_desktop_config.json (Settings → Developer → Edit Config).', 'ai-site-connector' ),
					__( 'Install Node.js 22 LTS or later (mcp-remote does not run on Node 18), then fully quit and reopen Claude Desktop.', 'ai-site-connector' ),
					$test,
				),
			),
			'claude_code'    => array(
				'label' => __( 'Claude Code', 'ai-site-connector' ),
				'steps' => array(
					$create,
					$pack,
					__( 'Run the "Claude Code (CLI)" command once in a terminal.', 'ai-site-connector' ),
					__( 'Check the server with "claude mcp list", or /mcp inside Claude Code.', 'ai-site-connector' ),
					$test,
				),
			),
			'cursor'         => array(
				'label' => __( 'Cursor / VS Code', 'ai-site-connector' ),
				'steps' => array(
					$create,
					$pack,
					__( 'Save the "Cursor / VS Code (MCP)" snippet as .cursor/mcp.json (project) or ~/.cursor/mcp.json (global).', 'ai-site-connector' ),
					__( 'Enable the server under Settings → MCP and reload the window.', 'ai-site-connector' ),
					$test,
				),
			),
			'other'          => array(
				'label' => __( 'Codex, scripts and automation tools', 'ai-site-connector' ),
				'steps' => array(
					$create,
					$pack,
					__( 'Use the curl, Python, Node.js or n8n / Make.com / Zapier tab, or give the agent the plain-text instructions tab.', 'ai-site-connector' ),
					__( 'Every request uses HTTP Basic auth: the username plus the Application Password, over HTTPS.', 'ai-site-connector' ),
					$test,
				),
			),
		);
	}

	/**
	 * Documentation links for the Docs tab, URL => label. Every repo path
	 * is a file under docs/ (or README.md) at the installed release tag.
	 * R5UX-15 adds the operator guides for lockouts, timeouts, error codes,
	 * webhooks and recipes.
	 *
	 * @param string|null $base Docs base URL; defaults to {@see docs_base()}.
	 * @return array<string, string>
	 */
	public static function docs_links( $base = null ) {
		$base = null === $base ? self::docs_base() : (string) $base;
		return array(
			$base . 'README.md'                        => __( 'README', 'ai-site-connector' ),
			$base . 'docs/CLAUDE_CONNECTION_GUIDE.md' => __( 'Connection guide: Claude Code, Claude Desktop, Cursor, Codex', 'ai-site-connector' ),
			$base . 'docs/CLAUDE_CONNECTION_GUIDE.md#chatgpt-and-claudeai-web-connectors' => __( 'ChatGPT and claude.ai web connectors (not supported yet)', 'ai-site-connector' ),
			$base . 'docs/SECURITY_MODEL.md'          => __( 'Security model', 'ai-site-connector' ),
			$base . 'docs/FEATURES.md'                => __( 'Features', 'ai-site-connector' ),
			$base . 'docs/COOKBOOK.md'                => __( 'Cookbook: copy-paste recipes for common AI tasks', 'ai-site-connector' ),
			$base . 'docs/ERROR_CODES.md'             => __( 'Error codes', 'ai-site-connector' ),
			$base . 'docs/HOSTING_LIMITS.md'          => __( 'Hosting limits: timeouts, budgets and filters for large sites', 'ai-site-connector' ),
			$base . 'docs/WEBHOOKS.md'                => __( 'Audit webhook receiver guide', 'ai-site-connector' ),
			$base . 'docs/RECOVERY.md'                => __( 'Recovering from a broken update: fatal error, recovery mode, no wp-admin', 'ai-site-connector' ),
			'https://make.wordpress.org/core/2020/11/05/application-passwords-integration-guide/' => __( 'WordPress core: Application Passwords integration guide', 'ai-site-connector' ),
		);
	}

	public static function render_docs() {
		$links = self::docs_links();
		?>
		<div class="asc-card">
			<h2><?php esc_html_e( 'Quick start', 'ai-site-connector' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Pick your AI client. Steps 1 and 2 happen in this plugin (Setup Wizard and Credentials tabs). Steps 3 and 4 happen in the AI client or on your computer. In step 5 you ask the agent, then check the Connection Test tab here.', 'ai-site-connector' ); ?></p>
			<?php foreach ( self::quick_starts() as $key => $guide ) : ?>
				<details class="asc-quick-start" id="<?php echo esc_attr( 'asc-quick-start-' . $key ); ?>">
					<summary><?php echo esc_html( $guide['label'] ); ?></summary>
					<ol>
						<?php foreach ( $guide['steps'] as $step ) : ?>
							<li><?php echo esc_html( $step ); ?></li>
						<?php endforeach; ?>
					</ol>
				</details>
			<?php endforeach; ?>
		</div>
		<div class="asc-card">
			<h2><?php esc_html_e( 'Documentation', 'ai-site-connector' ); ?></h2>
			<p class="description">
				<?php
				/* translators: %s: installed plugin version. */
				echo esc_html( sprintf( __( 'Links open the documentation for the installed version (%s) on GitHub, in English.', 'ai-site-connector' ), AI_SITE_CONNECTOR_VERSION ) );
				?>
			</p>
			<ul>
				<?php foreach ( $links as $href => $label ) : ?>
					<li><a href="<?php echo esc_url( $href ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $label ); ?><?php AI_Site_Connector_Admin_Page::render_new_tab_cue(); ?></a></li>
				<?php endforeach; ?>
			</ul>
		</div>
		<?php
	}
}
