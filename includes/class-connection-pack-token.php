<?php
/**
 * One-time-token connection-pack delivery.
 *
 * Generating an Application Password produces a flash notice with the
 * plaintext password inside the wp-admin screen. Useful when the admin
 * is also the user of the credential, awkward when they're handing it
 * off to someone else: "copy this JSON and paste it in Slack" leaks the
 * password into chat history.
 *
 * Instead, mint a single-use signed URL the admin can DM:
 *
 *   GET  /wp-json/ai-site-connector/v1/connection-pack/{token}
 *        → a small HTML page with a "Download" button. Never consumes.
 *   POST /wp-json/ai-site-connector/v1/connection-pack/{token}
 *        → consumes the token and returns the pack as a JSON download.
 *
 * Splitting GET from POST matters because Slack, Teams, iMessage and other
 * chat apps fetch DMed URLs to build link previews (SEC-05). If GET released
 * the pack, the preview bot would receive the plaintext password and the
 * real recipient would get a 410.
 *
 * The token validates a 5-minute site-transient holding the user_id, the
 * App Password UUID and the pack sealed with AI_Site_Connector_Secret_Box
 * under a key bound to the token (SEC-11). Only the token's hash is stored,
 * so the stored pack cannot be decrypted from a database or object-cache
 * copy without the URL. On the first successful POST, the transient is
 * deleted and the pack is returned; later requests return 410.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Connection_Pack_Token {

	const TTL_SECONDS    = 300; // 5 minutes
	const TRANSIENT_PRE  = 'ai_site_connector_pack_token_';

	/**
	 * Mint a new token for the given pack. The pack itself is stored in the
	 * transient (not just a reference) because it cannot be re-derived: the
	 * plaintext password exists only at creation time. It is stored sealed
	 * with a key bound to the token, never in plaintext (SEC-11).
	 *
	 * @param int    $user_id
	 * @param string $uuid
	 * @param array  $pack   Full connection pack JSON-able array.
	 * @return string Plain token (caller assembles into the URL), or '' when
	 *                the pack could not be encrypted (nothing is stored).
	 */
	public static function mint( $user_id, $uuid, array $pack ) {
		$token  = wp_generate_password( 48, false, false );
		$sealed = AI_Site_Connector_Secret_Box::seal( $pack, self::seal_context( $token ) );
		if ( '' === $sealed ) {
			return '';
		}
		$key   = self::TRANSIENT_PRE . hash( 'sha256', $token );
		$value = array(
			'user_id'     => (int) $user_id,
			'uuid'        => (string) $uuid,
			'pack_sealed' => $sealed,
			'minted_at'   => time(),
		);
		set_site_transient( $key, $value, self::TTL_SECONDS );

		AI_Site_Connector_Audit_Log::record(
			'pack_download_token_minted',
			array(
				'target_user_id' => (int) $user_id,
				'message'        => sprintf( 'One-time-token download minted for uuid=%s (user id %d).', $uuid, $user_id ),
				'meta'           => array( 'uuid' => $uuid, 'ttl_seconds' => self::TTL_SECONDS ),
			)
		);
		return $token;
	}

	/**
	 * Secret_Box context for one token's pack.
	 *
	 * @param string $token Plain token.
	 * @return string
	 */
	private static function seal_context( $token ) {
		return 'pack-token|' . (string) $token;
	}

	/**
	 * Delete every stored pack token (each holds an encrypted Application
	 * Password; rows from versions before SEC-11 hold it in plaintext).
	 * Used by uninstall.php (SEC-10).
	 *
	 * set_site_transient() stores '_site_transient_*' rows in the options
	 * table on single site and in sitemeta on multisite, so both are swept.
	 * Legacy '_transient_*' rows from older versions are removed too. Tokens
	 * kept in a persistent object cache expire on their own within the TTL.
	 *
	 * @return int Rows deleted.
	 */
	public static function purge_all() {
		global $wpdb;
		$patterns = array(
			$wpdb->esc_like( '_site_transient_' . self::TRANSIENT_PRE ) . '%',
			$wpdb->esc_like( '_site_transient_timeout_' . self::TRANSIENT_PRE ) . '%',
			$wpdb->esc_like( '_transient_' . self::TRANSIENT_PRE ) . '%',
			$wpdb->esc_like( '_transient_timeout_' . self::TRANSIENT_PRE ) . '%',
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Bulk cleanup of our own rows; $patterns holds exactly four values.
		$deleted = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", $patterns ) );
		if ( is_multisite() && ! empty( $wpdb->sitemeta ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk cleanup of our own rows.
			$deleted += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s OR meta_key LIKE %s", $patterns[0], $patterns[1] ) );
		}
		return $deleted;
	}

	/**
	 * Build the download URL for a freshly-minted token.
	 */
	public static function build_url( $token ) {
		return rest_url( AI_SITE_CONNECTOR_REST_NAMESPACE . '/connection-pack/' . rawurlencode( $token ) );
	}

	/**
	 * Response header that marks a landing-page response so the REST server
	 * filter prints it as HTML instead of JSON.
	 */
	const LANDING_HEADER = 'X-AI-Site-Connector-Pack-Landing';

	/**
	 * Whether a token still holds an unclaimed pack. Read-only: never
	 * consumes the token, so it is safe for link-preview GETs.
	 *
	 * @param string $token
	 * @return bool
	 */
	public static function is_pending( $token ) {
		$token = (string) $token;
		if ( '' === $token ) {
			return false;
		}
		$data = get_site_transient( self::TRANSIENT_PRE . hash( 'sha256', $token ) );
		return is_array( $data ) && ! empty( $data['pack_sealed'] );
	}

	/**
	 * HTML for the GET landing page. Contains no secret: the button POSTs
	 * back to the same URL, which is what releases the pack.
	 *
	 * @param string $token
	 * @param bool   $pending Whether the token still holds a pack.
	 * @return string
	 */
	public static function landing_html( $token, $pending ) {
		$title = __( 'AI Site Connector connection pack', 'ai-site-connector' );
		if ( $pending ) {
			$body = '<p>' . esc_html__( 'This one-time link holds a connection pack with an Application Password. It can be downloaded once; after that the link stops working.', 'ai-site-connector' ) . '</p>'
				. '<form method="post" action="' . esc_url( self::build_url( $token ) ) . '">'
				. '<button type="submit">' . esc_html__( 'Download connection pack', 'ai-site-connector' ) . '</button>'
				. '</form>';
		} else {
			$body = '<p>' . esc_html__( 'This download link has expired or already been used. Ask the site administrator for a new one.', 'ai-site-connector' ) . '</p>';
		}
		// get_language_attributes() escapes each value; it adds dir="rtl" on RTL locales (R16UX-08).
		return '<!DOCTYPE html><html ' . get_language_attributes( 'html' ) . '><head><meta charset="utf-8"><meta name="robots" content="noindex,nofollow">'
			. '<meta name="viewport" content="width=device-width, initial-scale=1">'
			. '<title>' . esc_html( $title ) . '</title>'
			. '<style>body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;max-width:32rem;margin:3rem auto;padding:0 1rem;line-height:1.5}button{font-size:1rem;padding:.6rem 1.2rem;cursor:pointer}</style>'
			. '</head><body><h1>' . esc_html( $title ) . '</h1>' . $body . '</body></html>';
	}

	/**
	 * Resolve a token, consume the transient, and return the pack. Returns
	 * WP_Error on missing/expired/already-used.
	 *
	 * @param string $token
	 * @return array|WP_Error The pack array on success.
	 */
	public static function consume( $token ) {
		$token = (string) $token;
		if ( '' === $token ) {
			return new WP_Error( 'pack_token_missing', __( 'No token supplied.', 'ai-site-connector' ), array( 'status' => 400 ) );
		}
		$key  = self::TRANSIENT_PRE . hash( 'sha256', $token );
		$data = get_site_transient( $key );
		if ( ! is_array( $data ) || empty( $data['pack_sealed'] ) ) {
			return new WP_Error( 'pack_token_invalid', __( 'This download link has expired or already been used.', 'ai-site-connector' ), array( 'status' => 410 ) );
		}
		$pack = AI_Site_Connector_Secret_Box::open( $data['pack_sealed'], self::seal_context( $token ) );
		if ( ! is_array( $pack ) ) {
			return new WP_Error( 'pack_token_invalid', __( 'This download link has expired or already been used.', 'ai-site-connector' ), array( 'status' => 410 ) );
		}
		// Single-use claim: only the request whose delete actually removed the
		// stored pack may return it. Two concurrent requests can both read the
		// transient above, but the option/sitemeta DELETE (or the object-cache
		// delete) succeeds for exactly one of them (QA-13).
		if ( ! delete_site_transient( $key ) ) {
			return new WP_Error( 'pack_token_invalid', __( 'This download link has expired or already been used.', 'ai-site-connector' ), array( 'status' => 410 ) );
		}

		AI_Site_Connector_Audit_Log::record(
			'connection_pack_downloaded',
			array(
				'target_user_id' => isset( $data['user_id'] ) ? (int) $data['user_id'] : 0,
				'message'        => sprintf( 'Connection pack downloaded via one-time-token for uuid=%s.', isset( $data['uuid'] ) ? $data['uuid'] : '?' ),
				'meta'           => array( 'uuid' => isset( $data['uuid'] ) ? $data['uuid'] : '' ),
			)
		);
		return $pack;
	}
}
