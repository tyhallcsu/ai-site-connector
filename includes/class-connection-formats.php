<?php
/**
 * Connection-pack format generators.
 *
 * Turns the generic connection pack array into ready-to-paste snippets for
 * specific AI tools, scripting languages, and no-code automation platforms.
 *
 * Each format returns an associative array:
 *   id       (string)  — slug, used for DOM ids and CSS classes
 *   label    (string)  — UI tab label
 *   language (string)  — informal hint for syntax highlighting (unused today,
 *                        reserved for a future Prism/Highlight.js integration)
 *   hint     (string)  — plain-text instructions shown above the code block
 *   code     (string)  — raw snippet, HTML-escape before rendering
 *
 * No HTML is emitted from here — the admin page is responsible for escaping
 * and layout. Keeping the formatter pure-data makes it reusable from WP-CLI
 * and future export endpoints.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Connection_Formats {

	/**
	 * Build the full ordered list of formats for a given pack.
	 *
	 * @param array $pack Connection pack from AI_Site_Connector_Admin_Page::build_connection_pack().
	 * @return array<int, array{id:string, label:string, language:string, hint:string, code:string}>
	 */
	public static function all( array $pack ) {
		$user        = isset( $pack['username'] ) ? (string) $pack['username'] : '';
		$pass        = isset( $pack['application_password'] ) ? (string) $pack['application_password'] : '';
		$site_url    = isset( $pack['site_url'] ) ? (string) $pack['site_url'] : '';
		$rest_base   = isset( $pack['rest_api_base'] ) ? (string) $pack['rest_api_base'] : '';
		$health_url  = isset( $pack['plugin_health_endpoint'] ) ? (string) $pack['plugin_health_endpoint'] : '';
		$site_host   = isset( $pack['site_host'] ) ? (string) $pack['site_host'] : 'wordpress';
		$server_name = self::sanitize_server_name( $site_host );
		$mcp_url     = self::mcp_endpoint( $pack );

		return array(
			self::claude_desktop_mcp( $server_name, $mcp_url, $user, $pass ),
			self::claude_code_cli( $server_name, $mcp_url, $user, $pass ),
			self::cursor_mcp( $server_name, $mcp_url, $user, $pass ),
			self::n8n_instructions( $site_url, $user, $pass ),
			self::curl_snippet( $rest_base, $user, $pass ),
			self::python_snippet( $rest_base, $user, $pass ),
			self::node_snippet( $rest_base, $user, $pass ),
			self::generic_json( $pack ),
			self::agent_instructions( $rest_base, $user, $health_url ),
		);
	}

	/* ---------------------------------------------------------------------
	 * MCP — Claude Desktop & Cursor share the same JSON shape.
	 *
	 * The snippet drives `npx -y mcp-remote <url> --header Authorization:${AUTH_HEADER}`
	 * with AUTH_HEADER set in the server's "env" block. mcp-remote proxies the
	 * plugin's HTTP MCP endpoint over stdio. Keeping the space of "Basic <b64>"
	 * out of args avoids the Windows quoting bug where Claude Desktop and Cursor
	 * split an argument that contains a space (UX-31). No local install, no
	 * path placeholder. The stdio bridge in the repository's examples/mcp-server/
	 * is still available for air-gapped use; see examples/mcp-server/README.md.
	 * ------------------------------------------------------------------ */

	/**
	 * Shared Windows note for the JSON MCP snippets (UX-31).
	 *
	 * @return string
	 */
	private static function windows_mcp_hint() {
		return __( 'Windows: if the server fails to start with "spawn npx ENOENT", set "command" to "cmd" and put "/c", "npx" at the start of "args". Keep the Authorization value in "env" as shown: an argument that contains a space is split on Windows.', 'ai-site-connector' );
	}

	private static function claude_desktop_mcp( $server_name, $mcp_url, $user, $pass ) {
		$config = self::mcp_config_shape( $server_name, $mcp_url, $user, $pass );
		$code   = wp_json_encode( $config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );

		return array(
			'id'       => 'claude_desktop_mcp',
			'label'    => __( 'Claude Desktop (MCP)', 'ai-site-connector' ),
			'language' => 'json',
			'hint'     => __(
				'Paste into Claude Desktop\'s MCP config and restart the app — no other setup. The snippet uses npm\'s mcp-remote package to proxy this site\'s HTTP MCP endpoint (/wp-json/ai-site-connector/v1/mcp), so there\'s no path to fill in and no npm install step. Requires Node.js 22 LTS or later on the machine running Claude Desktop; mcp-remote does not run on Node 18. Config path: macOS = ~/Library/Application Support/Claude/claude_desktop_config.json, Windows = %APPDATA%\\Claude\\claude_desktop_config.json.',
				'ai-site-connector'
			) . ' ' . self::windows_mcp_hint(),
			'code'     => $code,
		);
	}

	private static function cursor_mcp( $server_name, $mcp_url, $user, $pass ) {
		$config = self::mcp_config_shape( $server_name, $mcp_url, $user, $pass );
		$code   = wp_json_encode( $config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );

		return array(
			'id'       => 'cursor_mcp',
			'label'    => __( 'Cursor / VS Code (MCP)', 'ai-site-connector' ),
			'language' => 'json',
			'hint'     => __(
				'Save to .cursor/mcp.json in your project root, or to ~/.cursor/mcp.json for a global Cursor config (VS Code with Continue or MCP extensions accepts the same shape). The snippet uses npm\'s mcp-remote package to proxy this site\'s HTTP MCP endpoint — no path placeholder, no npm install. Requires Node.js 22 LTS or later; mcp-remote does not run on Node 18.',
				'ai-site-connector'
			) . ' ' . self::windows_mcp_hint(),
			'code'     => $code,
		);
	}

	/**
	 * The plugin's MCP endpoint for a pack. Packs carry `mcp_endpoint` (built
	 * with rest_url(), so plain permalinks and subdirectory installs work);
	 * older packs fall back to the REST root plus the plugin namespace. The REST
	 * root alone is not the MCP route (#119).
	 *
	 * @param array $pack Connection pack.
	 * @return string
	 */
	public static function mcp_endpoint( array $pack ) {
		if ( ! empty( $pack['mcp_endpoint'] ) ) {
			return (string) $pack['mcp_endpoint'];
		}
		$rest_base = isset( $pack['rest_api_base'] ) ? (string) $pack['rest_api_base'] : '';
		return trailingslashit( $rest_base ) . AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp';
	}

	private static function mcp_config_shape( $server_name, $mcp_url, $user, $pass ) {
		return array(
			'mcpServers' => array(
				$server_name => array(
					'command' => 'npx',
					'args'    => array(
						'-y',
						'mcp-remote',
						$mcp_url,
						'--header',
						// mcp-remote expands ${AUTH_HEADER} from env (UX-31).
						'Authorization:${AUTH_HEADER}',
					),
					'env'     => array(
						'AUTH_HEADER' => self::basic_auth( $user, $pass ),
					),
				),
			),
		);
	}

	/**
	 * "Basic <base64(user:pass)>" header value.
	 *
	 * @param string $user Username.
	 * @param string $pass Application Password.
	 * @return string
	 */
	private static function basic_auth( $user, $pass ) {
		return 'Basic ' . base64_encode( $user . ':' . $pass );
	}

	/**
	 * Claude Code CLI: register the HTTP MCP endpoint natively, no npx or
	 * mcp-remote needed (UX-10).
	 *
	 * @param string $server_name MCP server name.
	 * @param string $mcp_url     MCP endpoint URL.
	 * @param string $user        Username.
	 * @param string $pass        Application Password.
	 * @return array
	 */
	private static function claude_code_cli( $server_name, $mcp_url, $user, $pass ) {
		// Double quotes work in bash, zsh, PowerShell and cmd. None of the
		// values can contain a double quote: the name is sanitized, the URL
		// comes from rest_url() and the header is base64.
		$code = 'claude mcp add --transport http --scope user "' . $server_name . '" "' . $mcp_url . '" --header "Authorization: ' . self::basic_auth( $user, $pass ) . '"';

		return array(
			'id'       => 'claude_code_cli',
			'label'    => __( 'Claude Code (CLI)', 'ai-site-connector' ),
			'language' => 'bash',
			'hint'     => __(
				'Run once in a terminal. Claude Code connects to this site\'s HTTP MCP endpoint directly: no Node, npx or mcp-remote. --scope user makes the server available in every project; use --scope project to write it to .mcp.json instead (do not commit that file, it holds the password). Check it with "claude mcp list" or /mcp inside Claude Code. The command is saved in your shell history, so clear that entry if others share the machine.',
				'ai-site-connector'
			),
			'code'     => $code,
		);
	}

	private static function sanitize_server_name( $host ) {
		$name = preg_replace( '/[^A-Za-z0-9._-]+/', '-', (string) $host );
		$name = trim( (string) $name, '-' );
		if ( '' === $name ) {
			$name = 'wordpress';
		}
		return $name;
	}

	/* ---------------------------------------------------------------------
	 * No-code automation tools.
	 * ------------------------------------------------------------------ */

	private static function n8n_instructions( $site_url, $user, $pass ) {
		$lines = array(
			'# n8n — built-in WordPress credential',
			'  Credentials → New → "WordPress API"',
			'    Site URL: ' . $site_url,
			'    Username: ' . $user,
			'    Password: ' . $pass,
			'',
			'# Make.com (Integromat) — WordPress module',
			'  Add a WordPress connection → "Basic Auth"',
			'    URL:      ' . $site_url,
			'    Username: ' . $user,
			'    Password: ' . $pass,
			'',
			'# Zapier — WordPress integration',
			'  Connect Account → Basic Auth credentials',
			'    Website URL: ' . $site_url,
			'    Username:    ' . $user,
			'    Password:    ' . $pass,
			'',
			'Tip: the Application Password is shown with spaces for readability;',
			'WordPress accepts it with or without the spaces.',
		);
		return array(
			'id'       => 'n8n_makecom_zapier',
			'label'    => __( 'n8n / Make.com / Zapier', 'ai-site-connector' ),
			'language' => 'text',
			'hint'     => __(
				'Plain-text instructions for the three most common no-code automation platforms. All three accept WordPress Basic Auth with an Application Password.',
				'ai-site-connector'
			),
			'code'     => implode( "\n", $lines ),
		);
	}

	/* ---------------------------------------------------------------------
	 * Scripting languages.
	 * ------------------------------------------------------------------ */

	/*
	 * Values are quoted per language (UX-30): a login created outside the
	 * wizard can contain ' or " (sanitize_user() without strict mode), and
	 * concatenating it into a literal produced a broken or injectable
	 * snippet.
	 */

	/**
	 * POSIX shell single-quoted word: ' becomes '"'"'.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	public static function shell_quote( $value ) {
		return "'" . str_replace( "'", "'\"'\"'", (string) $value ) . "'";
	}

	/**
	 * A double-quoted string literal valid in both Python and JavaScript:
	 * JSON string syntax, with non-ASCII and line separators escaped.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	public static function code_string( $value ) {
		$out = wp_json_encode( (string) $value, JSON_UNESCAPED_SLASHES );
		return is_string( $out ) ? $out : '""';
	}

	private static function curl_snippet( $rest_base, $user, $pass ) {
		$code  = 'curl -s -u ' . self::shell_quote( $user . ':' . $pass ) . " \\\n";
		$code .= '  ' . self::shell_quote( $rest_base . 'wp/v2/users/me' );
		return array(
			'id'       => 'curl',
			'label'    => __( 'curl', 'ai-site-connector' ),
			'language' => 'bash',
			'hint'     => __( 'Quickest way to verify the credential works. Should return your user record as JSON.', 'ai-site-connector' ),
			'code'     => $code,
		);
	}

	private static function python_snippet( $rest_base, $user, $pass ) {
		$code  = "import requests\n";
		$code .= "\n";
		$code .= "r = requests.get(\n";
		$code .= '    ' . self::code_string( $rest_base . 'wp/v2/users/me' ) . ",\n";
		$code .= '    auth=(' . self::code_string( $user ) . ', ' . self::code_string( $pass ) . "),\n";
		$code .= "    timeout=15,\n";
		$code .= ")\n";
		$code .= "r.raise_for_status()\n";
		$code .= "print(r.json())";
		return array(
			'id'       => 'python',
			'label'    => __( 'Python (requests)', 'ai-site-connector' ),
			'language' => 'python',
			'hint'     => __( 'Standard `requests` library with HTTP Basic Auth. Drop into a script or notebook.', 'ai-site-connector' ),
			'code'     => $code,
		);
	}

	private static function node_snippet( $rest_base, $user, $pass ) {
		$code  = "const auth = 'Basic ' + Buffer.from(" . self::code_string( $user . ':' . $pass ) . ").toString('base64');\n";
		$code .= 'const r = await fetch(' . self::code_string( $rest_base . 'wp/v2/users/me' ) . ", {\n";
		$code .= "  headers: { Authorization: auth },\n";
		$code .= "});\n";
		$code .= "console.log(r.status, await r.json());";
		return array(
			'id'       => 'node',
			'label'    => __( 'Node.js (fetch)', 'ai-site-connector' ),
			'language' => 'javascript',
			'hint'     => __( 'Native fetch (Node 18+ or any modern browser). Use `btoa` in the browser instead of Buffer.', 'ai-site-connector' ),
			'code'     => $code,
		);
	}

	/* ---------------------------------------------------------------------
	 * Generic pack + plain-text agent instructions.
	 * ------------------------------------------------------------------ */

	private static function generic_json( array $pack ) {
		return array(
			'id'       => 'json_pack',
			'label'    => __( 'connection-pack.json', 'ai-site-connector' ),
			'language' => 'json',
			'hint'     => __( 'The full structured pack. Use this when the tool you\'re integrating doesn\'t fit any of the other tabs — it has every field you might need.', 'ai-site-connector' ),
			'code'     => (string) wp_json_encode( $pack, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ),
		);
	}

	private static function agent_instructions( $rest_base, $user, $health_url ) {
		$lines = array(
			'You can authenticate to this WordPress site over the REST API using HTTP Basic Auth.',
			'',
			'REST base:           ' . $rest_base,
			'Username:            ' . $user,
			'Password:            (use the Application Password from the connection pack)',
			'Auth header:         Authorization: Basic base64(username:application_password)',
			'Plugin health:       ' . $health_url,
			'',
			'To change existing content, use the MCP tool wp_update_content (REST: POST ' . $rest_base . AI_SITE_CONNECTOR_REST_NAMESPACE . '/content/update).',
			'It is a dry run by default: review the diff, then repeat with dry_run=false. Keep the returned snapshot_id; wp_rollback_content undoes the change.',
			'Avoid wp_update_post for edits: it writes immediately with no preview or rollback.',
			'',
			'Do not commit this password to git. Revoke it from Tools → AI Site Connector when access is no longer needed.',
		);
		return array(
			'id'       => 'agent_instructions',
			'label'    => __( 'Agent instructions (plain text)', 'ai-site-connector' ),
			'language' => 'text',
			'hint'     => __( 'Drop into a system prompt, task description, or onboarding doc so the AI agent knows how to authenticate.', 'ai-site-connector' ),
			'code'     => implode( "\n", $lines ),
		);
	}
}
