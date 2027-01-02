<?php
/**
 * Audit Log tab: the log table and filters, CSV export, retention and
 * uninstall settings, and the webhook and digest settings cards.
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

class AI_Site_Connector_Admin_Audit {

	/**
	 * Turn an audit Since/Until date (Y-m-d from a date picker) into the
	 * UTC bound the audit table is queried with. The admin means a day in
	 * the site timezone, so Since is that day's local midnight and Until
	 * the last second before the next local midnight (UX-22). Any other
	 * value (an explicit 'Y-m-d H:i:s', documented as UTC) passes through.
	 *
	 * @param string            $value      Filter input.
	 * @param bool              $end_of_day True for Until.
	 * @param DateTimeZone|null $tz         Site timezone; defaults to wp_timezone().
	 * @return string
	 */
	public static function audit_filter_bound( $value, $end_of_day, $tz = null ) {
		$value = trim( (string) $value );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			return $value;
		}
		if ( ! $tz instanceof DateTimeZone ) {
			$tz = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
		}
		$dt = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, $tz );
		if ( ! $dt || $dt->format( 'Y-m-d' ) !== $value ) {
			return $value;
		}
		if ( $end_of_day ) {
			// Next local midnight minus one second, so DST days stay whole.
			$dt = $dt->modify( '+1 day' )->modify( '-1 second' );
		}
		return $dt->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * The audit filters with Since/Until converted to UTC query bounds.
	 *
	 * @param array $filters Filters as entered.
	 * @return array
	 */
	private static function audit_query_filters( array $filters ) {
		$filters['since'] = self::audit_filter_bound( $filters['since'], false );
		$filters['until'] = self::audit_filter_bound( $filters['until'], true );
		return $filters;
	}

	public static function handle_save_uninstall_pref() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_save_uninstall_pref', AI_Site_Connector_Admin_Page::NONCE_FIELD );

		$wipe = ! empty( $_POST['ai_wipe_on_uninstall'] );
		update_option( 'ai_site_connector_wipe_on_uninstall', $wipe ? 1 : 0 );

		AI_Site_Connector_Audit_Log::record(
			'uninstall_preference_changed',
			array(
				'message' => $wipe
					? 'Operator opted IN: uninstall will drop the audit log table, remove the operator role, and delete plugin options.'
					: 'Operator opted OUT: uninstall will preserve all plugin data (default).',
			)
		);

		AI_Site_Connector_Admin_Page::flash_public(
			$wipe
				? __( 'Saved: uninstall will wipe plugin data (audit table + role + options). AI user and Application Passwords are still preserved.', 'ai-site-connector' )
				: __( 'Saved: uninstall will preserve all plugin data (default).', 'ai-site-connector' ),
			'success'
		);
		AI_Site_Connector_Admin_Page::redirect_back_public( 'audit' );
	}

	/**
	 * Flash text for a failed prune (R5UX-07): the database error itself,
	 * which prune() also writes to the PHP error log.
	 *
	 * @param string $db_error Database error from the failed prune; '' when unknown.
	 * @return string
	 */
	public static function prune_failure_message( $db_error ) {
		$db_error = trim( (string) $db_error );
		if ( '' === $db_error ) {
			return __( 'Audit log prune failed. The database gave no reason; the PHP error log has an entry.', 'ai-site-connector' );
		}
		return sprintf(
			/* translators: %s: database error message. */
			__( 'Audit log prune failed: %s (also written to the PHP error log).', 'ai-site-connector' ),
			$db_error
		);
	}

	public static function handle_prune_log() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_prune_log', AI_Site_Connector_Admin_Page::NONCE_FIELD );

		// R20UX-05: confirm on the server too, for browsers without admin.js.
		AI_Site_Connector_Admin_Confirm::require_confirmation(
			array(
				'title'        => __( 'Confirm prune', 'ai-site-connector' ),
				'question'     => __( 'Prune audit log entries older than the retention window now? Recent rows are preserved.', 'ai-site-connector' ),
				'button'       => __( 'Prune now', 'ai-site-connector' ),
				'cancel_url'   => AI_Site_Connector_Admin_Page::tab_url( 'audit' ),
				'nonce_action' => 'ai_site_connector_prune_log',
				'fields'       => array( 'action' => 'ai_site_connector_prune_log' ),
			)
		);

		$deleted = AI_Site_Connector_Audit_Log::prune_skipped() ? null : AI_Site_Connector_Audit_Log::prune();
		if ( null === $deleted ) {
			// R49UX-01: prune() returns 0 when the filter turns it off; say why.
			AI_Site_Connector_Admin_Page::flash_public( __( 'Nothing was pruned: pruning is disabled by the ai_site_connector_log_skip_prune filter in code, so the audit log keeps every row.', 'ai-site-connector' ), 'info' );
		} elseif ( false === $deleted ) {
			AI_Site_Connector_Admin_Page::flash_public( self::prune_failure_message( AI_Site_Connector_Audit_Log::last_prune_error() ), 'error' );
		} else {
			AI_Site_Connector_Admin_Page::flash_public(
				sprintf(
					/* translators: %d: number of rows deleted */
					_n( 'Pruned %d audit log row.', 'Pruned %d audit log rows.', (int) $deleted, 'ai-site-connector' ),
					(int) $deleted
				),
				'success'
			);
		}
		AI_Site_Connector_Admin_Page::redirect_back_public( 'audit' );
	}

	/**
	 * Which of the actor's Application Passwords an audit row came from
	 * (SEC-30): its name when it still exists, otherwise the first 8
	 * characters of the UUID (revoked or rotated credentials).
	 *
	 * @param int    $user_id Actor.
	 * @param string $uuid    Recorded app_password_uuid; '' when not an Application Password.
	 * @return string '' when the row has no credential.
	 */
	public static function audit_credential_label( $user_id, $uuid ) {
		$uuid = (string) $uuid;
		if ( '' === $uuid ) {
			return '';
		}
		$name = self::audit_credential_name( $user_id, $uuid );
		return '' !== $name ? $name : substr( $uuid, 0, 8 );
	}

	/**
	 * Was an audit row recorded for an OAuth Bearer AI client (R22SEC-03)?
	 * Such rows have no Application Password UUID and carry meta.auth =
	 * oauth2_bearer.
	 *
	 * @param object $r Audit table row.
	 * @return bool
	 */
	public static function audit_row_is_bearer( $r ) {
		if ( isset( $r->app_password_uuid ) && '' !== (string) $r->app_password_uuid ) {
			return false;
		}
		$meta = isset( $r->meta ) && is_string( $r->meta ) ? json_decode( $r->meta, true ) : null;
		return is_array( $meta ) && isset( $meta['auth'] ) && 'oauth2_bearer' === $meta['auth'];
	}

	/**
	 * Credential label for a row from an OAuth Bearer AI client.
	 *
	 * @return string
	 */
	public static function audit_bearer_label() {
		return __( 'OAuth Bearer token (AI client)', 'ai-site-connector' );
	}

	/**
	 * Name of the Application Password an audit row came from, or '' when
	 * the row has no credential or the credential no longer exists.
	 *
	 * @param int    $user_id Actor.
	 * @param string $uuid    Recorded app_password_uuid.
	 * @return string
	 */
	public static function audit_credential_name( $user_id, $uuid ) {
		$uuid = (string) $uuid;
		if ( '' === $uuid || $user_id <= 0 || ! class_exists( 'WP_Application_Passwords' ) ) {
			return '';
		}
		$item = WP_Application_Passwords::get_user_application_password( (int) $user_id, $uuid );
		return is_array( $item ) && ! empty( $item['name'] ) ? (string) $item['name'] : '';
	}

	/**
	 * Meta keys whose values the Audit tab never prints (R5UX-23). Callers
	 * redact before AI_Site_Connector_Audit_Log::record(); this is a second
	 * line of defence for the details view, matched case-insensitively
	 * against every key at any depth.
	 */
	const AUDIT_SECRET_KEY_PATTERN = '/pass(?:word|wd|phrase)|^pass$|^pwd$|secret|token|authori[sz]ation|cookie|api[_-]?key|private[_-]?key|signature|nonce|session|salt/i';

	/**
	 * Longest pretty-printed meta the details view prints, in bytes.
	 */
	const AUDIT_META_DISPLAY_MAX = 8192;

	/**
	 * Placeholder printed instead of a redacted value.
	 */
	const AUDIT_REDACTED = '[redacted]';

	/**
	 * A decoded meta value with secrets replaced by AUDIT_REDACTED: values
	 * under a key matching AUDIT_SECRET_KEY_PATTERN, and strings that look
	 * like an Authorization header or an Application Password.
	 *
	 * @param mixed $value Decoded meta.
	 * @param int   $depth Recursion depth.
	 * @return mixed
	 */
	public static function audit_redact_meta( $value, $depth = 0 ) {
		if ( is_string( $value ) ) {
			return self::audit_secret_string( $value ) ? self::AUDIT_REDACTED : $value;
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}
		if ( $depth >= 10 ) {
			return self::AUDIT_REDACTED;
		}
		$out = array();
		foreach ( $value as $key => $item ) {
			$out[ $key ] = is_string( $key ) && preg_match( self::AUDIT_SECRET_KEY_PATTERN, $key )
				? self::AUDIT_REDACTED
				: self::audit_redact_meta( $item, $depth + 1 );
		}
		return $out;
	}

	/**
	 * Whether a string value looks like a credential on its own: an
	 * Authorization header value or a WordPress Application Password.
	 *
	 * @param string $value Value.
	 * @return bool
	 */
	private static function audit_secret_string( $value ) {
		$value = trim( $value );
		return (bool) preg_match( '/^(?:Bearer|Basic)\s+\S{8,}/i', $value )
			|| (bool) preg_match( '/^[A-Za-z0-9]{4}(?: [A-Za-z0-9]{4}){5}$/', $value );
	}

	/**
	 * Stored audit meta as redacted, pretty-printed JSON for the details
	 * view (R5UX-23). Meta that is not valid JSON (an old row cut by the
	 * size guard) is withheld rather than printed raw, because it cannot
	 * be redacted key by key.
	 *
	 * @param mixed $meta Raw meta column.
	 * @return string '' when the row has no meta.
	 */
	public static function audit_meta_display( $meta ) {
		if ( null === $meta || '' === $meta ) {
			return '';
		}
		$decoded = json_decode( (string) $meta, true );
		if ( null === $decoded && 'null' !== trim( (string) $meta ) ) {
			return __( '(Stored meta is not valid JSON, so it is not shown.)', 'ai-site-connector' );
		}
		$json = wp_json_encode( self::audit_redact_meta( $decoded ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $json ) ) {
			return __( '(Stored meta could not be displayed.)', 'ai-site-connector' );
		}
		if ( strlen( $json ) > self::AUDIT_META_DISPLAY_MAX ) {
			$cut = substr( $json, 0, self::AUDIT_META_DISPLAY_MAX );
			// Drop a multibyte character split by the cut (at most 3 bytes),
			// so the preview stays valid UTF-8 and esc_html() keeps it.
			for ( $i = 0; $i < 3 && '' !== $cut && ! preg_match( '//u', $cut ); $i++ ) {
				$cut = substr( $cut, 0, -1 );
			}
			$json = $cut . "\n…";
		}
		return $json;
	}

	/**
	 * Actor cell text. A deleted user is named by ID, so their actions do
	 * not look like cron or signed-out activity (R63UX-01).
	 *
	 * @param int $actor_id Stored actor_user_id; 0 for cron, WP-CLI without a user or signed-out.
	 * @return string
	 */
	public static function audit_actor_label( $actor_id ) {
		$actor_id = (int) $actor_id;
		if ( $actor_id <= 0 ) {
			return '—';
		}
		$user = get_userdata( $actor_id );
		if ( $user ) {
			return (string) $user->user_login;
		}
		/* translators: %d: ID of a user account that no longer exists. */
		return sprintf( __( 'Deleted user (ID %d)', 'ai-site-connector' ), $actor_id );
	}

	/**
	 * Label/value pairs for one row's details view (R5UX-23): the columns
	 * the CSV export has beyond the table, plus redacted meta. The raw IP
	 * column (opt-in, SEC-29) is never shown, matching the CSV.
	 *
	 * @param object $r         Audit table row.
	 * @param string $cred_name Application Password name, '' when unknown.
	 * @return array<int, array{label:string, value:string, kind:string}> kind is text, code or pre.
	 */
	public static function audit_row_details( $r, $cred_name ) {
		$field = static function ( $name ) use ( $r ) {
			return isset( $r->$name ) ? (string) $r->$name : '';
		};
		$uuid    = $field( 'app_password_uuid' );
		$actor   = (int) $field( 'actor_user_id' );
		$details = array(
			array(
				'label' => __( 'Event ID', 'ai-site-connector' ),
				'value' => (string) (int) $field( 'id' ),
				'kind'  => 'code',
			),
			array(
				'label' => __( 'Time (UTC)', 'ai-site-connector' ),
				'value' => $field( 'created_at' ),
				'kind'  => 'code',
			),
			array(
				'label' => __( 'Actor', 'ai-site-connector' ),
				/* translators: %d: user ID. */
				'value' => $actor > 0 ? sprintf( __( 'User ID %d', 'ai-site-connector' ), $actor ) : '—',
				'kind'  => 'text',
			),
		);
		if ( '' !== $field( 'summary' ) ) {
			$details[] = array(
				'label' => __( 'Summary', 'ai-site-connector' ),
				'value' => $field( 'summary' ),
				'kind'  => 'text',
			);
		}
		if ( '' !== $field( 'message' ) ) {
			$details[] = array(
				'label' => __( 'Message', 'ai-site-connector' ),
				'value' => $field( 'message' ),
				'kind'  => 'text',
			);
		}
		if ( '' === $uuid ) {
			$credential = self::audit_row_is_bearer( $r ) ? self::audit_bearer_label() : __( 'None (cookie, WP-CLI or cron)', 'ai-site-connector' );
		} else {
			$credential = '' !== $cred_name ? $cred_name : __( 'Revoked or rotated Application Password', 'ai-site-connector' );
		}
		$details[] = array(
			'label' => __( 'Credential', 'ai-site-connector' ),
			'value' => $credential,
			'kind'  => 'text',
		);
		if ( '' !== $uuid ) {
			$details[] = array(
				'label' => __( 'Credential UUID', 'ai-site-connector' ),
				'value' => $uuid,
				'kind'  => 'code',
			);
		}
		$details[] = array(
			'label' => __( 'IP hash', 'ai-site-connector' ),
			'value' => '' !== $field( 'ip_hash' ) ? $field( 'ip_hash' ) : '—',
			'kind'  => 'code',
		);
		$details[] = array(
			'label' => __( 'User agent', 'ai-site-connector' ),
			'value' => '' !== $field( 'user_agent' ) ? $field( 'user_agent' ) : '—',
			'kind'  => 'text',
		);
		$meta = self::audit_meta_display( isset( $r->meta ) ? $r->meta : null );
		if ( '' !== $meta ) {
			$details[] = array(
				'label' => __( 'Meta', 'ai-site-connector' ),
				'value' => $meta,
				'kind'  => 'pre',
			);
		}
		return $details;
	}

	/**
	 * Per-row details disclosure: a native <details> element, so it opens
	 * with the keyboard and needs no script (R5UX-23).
	 *
	 * @param object $r         Audit table row.
	 * @param string $cred_name Application Password name, '' when unknown.
	 */
	private static function render_audit_row_details( $r, $cred_name ) {
		?>
		<details class="asc-audit-details">
			<summary>
				<?php esc_html_e( 'Details', 'ai-site-connector' ); ?>
				<span class="screen-reader-text">
					<?php
					/* translators: %d: audit event id. */
					echo esc_html( sprintf( __( 'for event %d', 'ai-site-connector' ), (int) $r->id ) );
					?>
				</span>
			</summary>
			<dl>
				<?php foreach ( self::audit_row_details( $r, $cred_name ) as $detail ) : ?>
					<dt><?php echo esc_html( $detail['label'] ); ?></dt>
					<?php if ( 'pre' === $detail['kind'] ) : ?>
						<dd><pre tabindex="0" role="group" aria-label="<?php echo esc_attr( $detail['label'] ); ?>"><?php echo esc_html( $detail['value'] ); ?></pre></dd>
					<?php elseif ( 'code' === $detail['kind'] ) : ?>
						<dd><code><?php echo esc_html( $detail['value'] ); ?></code></dd>
					<?php else : ?>
						<dd><?php echo esc_html( $detail['value'] ); ?></dd>
					<?php endif; ?>
				<?php endforeach; ?>
			</dl>
		</details>
		<?php
	}

	private static function render_audit_webhook_card() {
		if ( ! class_exists( 'AI_Site_Connector_Audit_Webhook' ) ) {
			return;
		}
		$url    = AI_Site_Connector_Audit_Webhook::configured_url();
		$secret = AI_Site_Connector_Audit_Webhook::secret_field_state();
		$format = AI_Site_Connector_Audit_Webhook::configured_format();
		$events = AI_Site_Connector_Audit_Webhook::configured_filter();
		$defaults = AI_Site_Connector_Audit_Webhook::default_filter_list();
		$content_events = AI_Site_Connector_Audit_Webhook::content_event_list();
		$health         = AI_Site_Connector_Audit_Webhook::delivery_health();
		$show_health    = '' !== $url || $health['queue_depth'] > 0 || $health['last_success'] > 0 || $health['last_failure'] > 0;
		$v2_only_locked = AI_Site_Connector_Audit_Webhook::v2_only_locked();
		// R16UX-01: a refused save comes back with what the admin submitted.
		$form = self::webhook_form_values(
			array(
				'url'     => $url,
				'format'  => $format,
				'events'  => $events,
				'v2_only' => AI_Site_Connector_Audit_Webhook::v2_only(),
			),
			AI_Site_Connector_Audit_Webhook::take_form_input(),
			$v2_only_locked
		);
		$url_error    = 'url' === $form['error_field'] ? $form['error_message'] : '';
		$secret_error = 'secret' === $form['error_field'] ? $form['error_message'] : '';
		$secret_desc  = $form['secret_dropped'] ? 'webhook_secret_dropped webhook_secret_desc webhook_secret_rule' : 'webhook_secret_desc webhook_secret_rule';
		?>
		<div class="asc-card" id="<?php echo esc_attr( AI_Site_Connector_Audit_Webhook::CARD_ID ); ?>">
			<h2><?php esc_html_e( 'Webhook forwarder', 'ai-site-connector' ); ?></h2>
			<p class="description"><?php esc_html_e( 'POST every selected audit event to an HTTPS endpoint (Slack / Discord / Datadog / generic JSON). Delivery is non-blocking — a broken receiver never delays REST traffic. HMAC-SHA256 signature in the X-AISC-Signature header when a secret is set.', 'ai-site-connector' ); ?></p>
			<p class="description"><?php esc_html_e( 'With a secret, each delivery also carries X-AISC-Timestamp, X-AISC-Nonce and X-AISC-Signature-V2 (HMAC of timestamp.nonce.body). Verify V2 and reject old timestamps or repeated nonces to block replayed payloads.', 'ai-site-connector' ); ?></p>
<?php if ( $show_health ) : ?>
				<h3><?php esc_html_e( 'Delivery health', 'ai-site-connector' ); ?></h3>
				<table class="asc-kv asc-webhook-health">
					<?php foreach ( self::webhook_health_rows( $health, time() ) as $health_row ) : ?>
						<tr><th><?php echo esc_html( $health_row['label'] ); ?></th>
							<td><?php echo esc_html( $health_row['value'] ); ?></td></tr>
					<?php endforeach; ?>
				</table>
<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php AI_Site_Connector_Admin_Page::nonce_field( 'ai_site_connector_save_webhook' ); ?>
				<input type="hidden" name="action" value="ai_site_connector_save_webhook" />
				<table class="asc-kv">
					<tr><th><label for="webhook_url"><?php esc_html_e( 'Webhook URL', 'ai-site-connector' ); ?></label></th>
						<td><input type="url" id="webhook_url" name="webhook_url" class="regular-text" value="<?php echo esc_attr( $form['url'] ); ?>" placeholder="https://hooks.slack.com/services/..."<?php echo '' !== $url_error ? ' aria-invalid="true" aria-describedby="webhook_url_error"' : ''; ?> /><?php if ( '' !== $url_error ) : ?><p class="description" id="webhook_url_error"><strong class="asc-field-error"><?php echo esc_html( $url_error ); ?></strong></p><?php endif; ?></td></tr>
					<tr><th><label for="webhook_secret"><?php esc_html_e( 'Shared secret (optional)', 'ai-site-connector' ); ?></label></th>
						<td>
							<?php if ( ! $secret['editable'] ) : ?>
								<input type="password" id="webhook_secret" class="regular-text" value="" placeholder="<?php esc_attr_e( 'Set in wp-config.php', 'ai-site-connector' ); ?>" disabled="disabled" autocomplete="off" aria-describedby="webhook_secret_locked" />
								<p class="description" id="webhook_secret_locked"><?php esc_html_e( 'Defined by the AI_SITE_CONNECTOR_WEBHOOK_SECRET constant in wp-config.php. Change it there; it is never shown or stored in the database.', 'ai-site-connector' ); ?></p>
							<?php else : ?>
								<?php if ( $form['secret_dropped'] ) : ?>
									<div class="notice notice-error inline asc-webhook-secret-dropped" id="webhook_secret_dropped"><p><?php if ( '' !== $secret_error ) : ?><strong class="asc-field-error"><?php echo esc_html( $secret_error ); ?></strong> <?php endif; ?><?php esc_html_e( 'The secret you entered was not saved. Enter it again, or generate a new one and update your receiver.', 'ai-site-connector' ); ?></p></div>
								<?php endif; ?>
								<input type="password" id="webhook_secret" name="webhook_secret" class="regular-text" value="" autocomplete="new-password" aria-describedby="<?php echo esc_attr( $secret_desc ); ?>"<?php echo '' !== $secret_error ? ' aria-invalid="true"' : ''; ?> placeholder="<?php echo $secret['has_secret'] ? esc_attr__( 'Stored — leave blank to keep', 'ai-site-connector' ) : ''; ?>" />
								<button type="button" class="button" data-asc-generate-secret="webhook_secret" hidden="hidden"><?php esc_html_e( 'Generate secret', 'ai-site-connector' ); ?></button>
								<span class="screen-reader-text" role="status" aria-live="polite"></span>
								<?php if ( $secret['has_secret'] ) : ?>
									<label class="asc-webhook-option"><input type="checkbox" id="webhook_secret_clear" name="webhook_secret_clear" value="1" <?php checked( $form['clear'] ); ?> /> <?php esc_html_e( 'Remove the stored secret', 'ai-site-connector' ); ?></label>
								<?php endif; ?>
								<p class="description" id="webhook_secret_desc"><?php esc_html_e( 'Write-only: the saved value is never displayed. Prefer defining AI_SITE_CONNECTOR_WEBHOOK_SECRET in wp-config.php to keep it out of the database.', 'ai-site-connector' ); ?></p>
								<p class="description" id="webhook_secret_rule">
									<?php
									printf(
										/* translators: %d: minimum length in bytes. */
										esc_html( _n( 'At least %d character. "Generate secret" fills in a random 64-character secret: copy it to your receiver before saving.', 'At least %d characters. "Generate secret" fills in a random 64-character secret: copy it to your receiver before saving.', (int) AI_Site_Connector_Audit_Webhook::SECRET_MIN_LENGTH, 'ai-site-connector' ) ),
										(int) AI_Site_Connector_Audit_Webhook::SECRET_MIN_LENGTH
									);
									?>
								</p>
							<?php endif; ?>
							<?php if ( $secret['weak'] ) : ?>
								<div class="notice notice-warning inline asc-webhook-weak-secret"><p>
									<?php
									printf(
										/* translators: %d: minimum length in bytes. */
										esc_html( _n( 'The current webhook secret is shorter than %d character, so its signatures can be forged by brute force. Deliveries are still signed with it; replace it with a longer secret.', 'The current webhook secret is shorter than %d characters, so its signatures can be forged by brute force. Deliveries are still signed with it; replace it with a longer secret.', (int) AI_Site_Connector_Audit_Webhook::SECRET_MIN_LENGTH, 'ai-site-connector' ) ),
										(int) AI_Site_Connector_Audit_Webhook::SECRET_MIN_LENGTH
									);
									?>
								</p></div>
							<?php endif; ?>
						</td></tr>
					<tr><th><label for="webhook_format"><?php esc_html_e( 'Format', 'ai-site-connector' ); ?></label></th>
						<td>
							<select id="webhook_format" name="webhook_format" aria-describedby="webhook_format_desc">
								<?php foreach ( self::webhook_format_labels() as $f => $f_label ) : ?>
									<option value="<?php echo esc_attr( $f ); ?>" <?php selected( $form['format'], $f ); ?>><?php echo esc_html( $f_label ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description" id="webhook_format_desc"><?php esc_html_e( 'Auto-detect picks the format from the webhook URL host.', 'ai-site-connector' ); ?></p>
						</td></tr>
					<tr><th><?php esc_html_e( 'Signature', 'ai-site-connector' ); ?></th>
						<td>
							<label class="asc-webhook-option"><input type="checkbox" id="webhook_v2_only" name="webhook_v2_only" value="1" aria-describedby="webhook_v2_only_desc" <?php checked( $form['v2_only'] ); ?> <?php disabled( $v2_only_locked ); ?> /> <?php esc_html_e( 'Send only X-AISC-Signature-V2 (stop sending the replayable legacy X-AISC-Signature header)', 'ai-site-connector' ); ?></label>
							<?php if ( $v2_only_locked ) : ?>
								<p class="description" id="webhook_v2_only_desc"><?php esc_html_e( 'Set by the AI_SITE_CONNECTOR_WEBHOOK_V2_ONLY constant in wp-config.php.', 'ai-site-connector' ); ?></p>
							<?php else : ?>
								<p class="description" id="webhook_v2_only_desc"><?php esc_html_e( 'Tick this once your receiver verifies V2. The legacy header is deprecated and will stop being sent by default in a future release.', 'ai-site-connector' ); ?></p>
							<?php endif; ?>
						</td></tr>
					<tr><th><?php esc_html_e( 'Events to forward', 'ai-site-connector' ); ?></th>
						<td>
							<?php if ( '' !== $url && empty( $events ) ) : ?><div class="notice notice-warning inline asc-webhook-no-events"><p><?php esc_html_e( 'The saved settings have no events selected, so only test events are forwarded. Tick the events to send and save.', 'ai-site-connector' ); ?></p></div><?php endif; ?><fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( 'Security events to forward', 'ai-site-connector' ); ?></legend>
								<?php foreach ( $defaults as $evt ) : ?>
									<label class="asc-webhook-option">
										<input type="checkbox" name="webhook_events[]" value="<?php echo esc_attr( $evt ); ?>" <?php checked( in_array( $evt, $form['events'], true ) ); ?> />
										<code><?php echo esc_html( $evt ); ?></code>
									</label>
								<?php endforeach; ?>
							</fieldset>
							<fieldset class="asc-webhook-content-events">
								<legend><?php esc_html_e( 'Content changes made by AI (off by default)', 'ai-site-connector' ); ?></legend>
								<?php foreach ( $content_events as $evt ) : ?>
									<label class="asc-webhook-option">
										<input type="checkbox" name="webhook_events[]" value="<?php echo esc_attr( $evt ); ?>" <?php checked( in_array( $evt, $form['events'], true ) ); ?> />
										<code><?php echo esc_html( $evt ); ?></code>
									</label>
								<?php endforeach; ?>
							</fieldset>
						</td></tr>
				</table>
				<p>
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Save webhook settings', 'ai-site-connector' ); ?></button>
				</p>
			</form>
			<?php if ( '' !== $url ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php AI_Site_Connector_Admin_Page::nonce_field( 'ai_site_connector_test_webhook' ); ?>
					<input type="hidden" name="action" value="ai_site_connector_test_webhook" />
					<p><button type="submit" class="button button-secondary"><?php esc_html_e( 'Send test event', 'ai-site-connector' ); ?></button></p>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Values the webhook form shows: the saved settings, or the input of a
	 * refused save (R16UX-01). The secret is never part of either.
	 *
	 * @param array{url: string, format: string, events: string[], v2_only: bool} $saved  Saved settings.
	 * @param array<string, mixed>|null                                            $kept   AI_Site_Connector_Audit_Webhook::take_form_input().
	 * @param bool                                                                 $locked Whether V2-only is set by a constant.
	 * @return array{url: string, format: string, events: string[], v2_only: bool, clear: bool, secret_dropped: bool, error_field: string, error_message: string}
	 */
	public static function webhook_form_values( array $saved, $kept, $locked ) {
		$values = array(
			'url'            => (string) $saved['url'],
			'format'         => (string) $saved['format'],
			'events'         => array_values( (array) $saved['events'] ),
			'v2_only'        => (bool) $saved['v2_only'],
			'clear'          => false,
			'secret_dropped' => false,
			'error_field'    => '',
			'error_message'  => '',
		);
		if ( ! is_array( $kept ) ) {
			return $values;
		}
		$values['url']            = (string) $kept['url'];
		$values['format']         = (string) $kept['format'];
		$values['events']         = array_values( (array) $kept['events'] );
		$values['clear']          = ! empty( $kept['clear'] );
		$values['secret_dropped'] = ! empty( $kept['secret_dropped'] );
		// R31UX-02: the field a refusal is about, for the inline error.
		$values['error_field']   = isset( $kept['error_field'] ) && in_array( $kept['error_field'], array( 'url', 'secret' ), true ) ? (string) $kept['error_field'] : '';
		$values['error_message'] = '' !== $values['error_field'] && isset( $kept['error_message'] ) ? (string) $kept['error_message'] : '';
		if ( ! $locked ) {
			$values['v2_only'] = ! empty( $kept['v2_only'] );
		}
		return $values;
	}

	/**
	 * Clamp a requested audit log page to the pages that exist (R16UX-06),
	 * so a stale bookmark or a link from before a prune lands on the last
	 * page of rows instead of an empty table.
	 *
	 * @param int $requested  Page from the query string.
	 * @param int $total_rows Rows matching the filter.
	 * @param int $per_page   Rows per page.
	 * @return int Page between 1 and the last page.
	 */
	public static function clamp_audit_page( $requested, $total_rows, $per_page ) {
		$total_pages = (int) ceil( max( 0, (int) $total_rows ) / max( 1, (int) $per_page ) );
		return min( max( 1, (int) $requested ), max( 1, $total_pages ) );
	}

	/**
	 * Label for the audit CSV export button.
	 *
	 * The export streams every matching row; the count says so (R5UX-02).
	 * With no matching rows there is nothing to download, so the caller
	 * shows a note instead of a button (R27UX-01).
	 *
	 * @param int $total_rows Rows matching the filter.
	 * @return string Button label, or '' when no rows match.
	 */
	public static function audit_csv_export_label( $total_rows ) {
		$total_rows = max( 0, (int) $total_rows );
		if ( 0 === $total_rows ) {
			return '';
		}
		/* translators: %s: number of audit rows matching the filter. */
		return sprintf( _n( 'Download %s filtered row as CSV', 'Download all %s filtered rows as CSV', $total_rows, 'ai-site-connector' ), number_format_i18n( $total_rows ) );
	}

	/**
	 * Value and inline error of the digest Recipients field (R33UX-01).
	 * A save that rejected recipients comes back with what was typed and
	 * the error, instead of the saved list.
	 *
	 * @param string                                         $saved Stored recipient list.
	 * @param array{recipients: string, error: string}|null $kept  Input of the refused save, or null.
	 * @return array{value: string, error: string}
	 */
	public static function digest_recipients_field( $saved, $kept ) {
		if ( ! is_array( $kept ) ) {
			return array(
				'value' => (string) $saved,
				'error' => '',
			);
		}
		return array(
			'value' => (string) $kept['recipients'],
			'error' => (string) $kept['error'],
		);
	}

	private static function render_audit_digest_card() {
		$cadence    = AI_Site_Connector_Audit_Digest::cadence();
		$recipients = self::digest_recipients_field(
			(string) get_option( AI_Site_Connector_Audit_Digest::RECIPIENTS_OPTION, '' ),
			AI_Site_Connector_Audit_Digest::take_form_input()
		);
		$next_send  = wp_next_scheduled( AI_Site_Connector_Audit_Digest::CRON_HOOK );
		// R33UX-01: a refused entry adds the inline error to the field's description list.
		$recipients_desc = '' !== $recipients['error'] ? 'digest_recipients_error digest_recipients_desc' : 'digest_recipients_desc';
		?>
		<div class="asc-card" id="<?php echo esc_attr( AI_Site_Connector_Audit_Digest::CARD_ID ); ?>">
			<h2><?php esc_html_e( 'Email digest', 'ai-site-connector' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Optional periodic summary of audit events sent by email. Lighter-weight alternative to a real-time webhook. Empty windows (no events) are skipped automatically.', 'ai-site-connector' ); ?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php AI_Site_Connector_Admin_Page::nonce_field( 'ai_site_connector_save_digest_settings' ); ?>
				<input type="hidden" name="action" value="ai_site_connector_save_digest_settings" />
				<table class="asc-kv">
					<tr>
						<th><label for="digest_cadence"><?php esc_html_e( 'Cadence', 'ai-site-connector' ); ?></label></th>
						<td>
							<select name="digest_cadence" id="digest_cadence">
								<option value="off" <?php selected( $cadence, 'off' ); ?>><?php esc_html_e( 'Off (no email)', 'ai-site-connector' ); ?></option>
								<option value="daily" <?php selected( $cadence, 'daily' ); ?>><?php esc_html_e( 'Daily', 'ai-site-connector' ); ?></option>
								<option value="weekly" <?php selected( $cadence, 'weekly' ); ?>><?php esc_html_e( 'Weekly', 'ai-site-connector' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th><label for="digest_recipients"><?php esc_html_e( 'Recipients', 'ai-site-connector' ); ?></label></th>
						<td>
							<input type="text" name="digest_recipients" id="digest_recipients" class="regular-text" aria-describedby="<?php echo esc_attr( $recipients_desc ); ?>" value="<?php echo esc_attr( $recipients['value'] ); ?>" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>"<?php echo '' !== $recipients['error'] ? ' aria-invalid="true"' : ''; ?> />
							<p class="description" id="digest_recipients_desc"><?php esc_html_e( 'Comma-separated emails. Defaults to the WordPress admin email if blank.', 'ai-site-connector' ); ?></p>
<?php if ( '' !== $recipients['error'] ) : ?>
							<p class="description" id="digest_recipients_error"><strong class="asc-field-error"><?php echo esc_html( $recipients['error'] ); ?></strong></p>
<?php endif; ?>
						</td>
					</tr>
					<?php if ( $next_send ) : ?>
					<tr>
						<th><?php esc_html_e( 'Next send', 'ai-site-connector' ); ?></th>
						<td>
							<?php
							echo esc_html(
								self::next_run_time( (int) $next_send, time() )
							);
							?>
						</td>
					</tr>
					<?php endif; ?>
				</table>
				<p>
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Save digest settings', 'ai-site-connector' ); ?></button>
				</p>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-asc-submit-once="<?php esc_attr_e( 'Sending…', 'ai-site-connector' ); ?>">
				<?php AI_Site_Connector_Admin_Page::nonce_field( 'ai_site_connector_send_test_digest' ); ?>
				<input type="hidden" name="action" value="ai_site_connector_send_test_digest" />
				<p>
					<button type="submit" class="button button-secondary"><?php esc_html_e( 'Send test digest now', 'ai-site-connector' ); ?></button><span class="asc-copy-status" role="status" aria-live="polite"></span>
					<span class="description"><?php esc_html_e( 'Sends a one-off email covering the last 7 days to the configured recipients.', 'ai-site-connector' ); ?></span>
				</p>
			</form>
		</div>
		<?php
	}

	/**
	 * Rows for the webhook card's delivery-health table (R5UX-09).
	 *
	 * @param array{queue_depth:int,last_success:int,last_failure:int,last_failure_message:string,last_outcome?:string} $health
	 *        AI_Site_Connector_Audit_Webhook::delivery_health().
	 * @param int $now Current Unix time.
	 * @return array<int, array{label:string, value:string}>
	 */
	public static function webhook_health_rows( array $health, $now ) {
		$depth   = (int) $health['queue_depth'];
		$success = (int) $health['last_success'];
		$failure = (int) $health['last_failure'];

		$outcome = isset( $health['last_outcome'] ) ? (string) $health['last_outcome'] : '';
		if ( '' === $outcome && ( $failure > 0 || $success > 0 ) ) {
			$outcome = $failure > $success ? 'failure' : 'success';
		}
		if ( 'failure' === $outcome ) {
			$status = __( 'Failing: the last delivery attempt failed', 'ai-site-connector' );
		} elseif ( 'success' === $outcome ) {
			$status = __( 'Healthy: the last delivery succeeded', 'ai-site-connector' );
		} elseif ( $depth > 0 ) {
			$status = __( 'Waiting: events are queued, none delivered yet', 'ai-site-connector' );
		} else {
			$status = __( 'No deliveries yet', 'ai-site-connector' );
		}

		$rows = array(
			array(
				'label' => __( 'Status', 'ai-site-connector' ),
				'value' => $status,
			),
			array(
				'label' => __( 'Queued events', 'ai-site-connector' ),
				'value' => (string) $depth,
			),
			array(
				'label' => __( 'Last success', 'ai-site-connector' ),
				'value' => self::webhook_health_time( $success, $now ),
			),
			array(
				'label' => __( 'Last failure', 'ai-site-connector' ),
				'value' => self::webhook_health_time( $failure, $now ),
			),
		);
		if ( $failure > 0 && '' !== (string) $health['last_failure_message'] ) {
			$rows[] = array(
				'label' => __( 'Last failure message', 'ai-site-connector' ),
				'value' => (string) $health['last_failure_message'],
			);
		}
		return $rows;
	}

	/**
	 * "in 5 mins (date time)" for a scheduled run, or "overdue since date
	 * time" once its time has passed and the cron has not run yet (R14UX-06).
	 *
	 * @param int $timestamp Scheduled Unix time.
	 * @param int $now       Current Unix time.
	 * @return string
	 */
	public static function next_run_time( $timestamp, $now ) {
		$timestamp = (int) $timestamp;
		if ( $timestamp <= (int) $now ) {
			return sprintf(
				/* translators: %s: local date and time the run was due. */
				__( 'overdue since %s; runs on the next WP-Cron request', 'ai-site-connector' ),
				AI_Site_Connector_Admin_Page::format_local_time( $timestamp )
			);
		}
		return sprintf(
			/* translators: 1: human-readable time difference such as "5 mins", 2: local date and time. */
			__( 'in %1$s (%2$s)', 'ai-site-connector' ),
			human_time_diff( (int) $now, $timestamp ),
			AI_Site_Connector_Admin_Page::format_local_time( $timestamp )
		);
	}

	/**
	 * "5 mins ago (date time)" or "Never".
	 *
	 * @param int $timestamp Unix time, 0 for never.
	 * @param int $now       Current Unix time.
	 * @return string
	 */
	private static function webhook_health_time( $timestamp, $now ) {
		if ( $timestamp <= 0 ) {
			return __( 'Never', 'ai-site-connector' );
		}
		return sprintf(
			/* translators: 1: human-readable time difference such as "5 mins", 2: local date and time. */
			__( '%1$s ago (%2$s)', 'ai-site-connector' ),
			human_time_diff( $timestamp, max( $timestamp, (int) $now ) ),
			AI_Site_Connector_Admin_Page::format_local_time( $timestamp )
		);
	}

	/**
	 * Audit-log webhook formats: stored slug => translated label (UX-07).
	 *
	 * @return array<string, string>
	 */
	public static function webhook_format_labels() {
		return array(
			'auto'    => __( 'Auto-detect', 'ai-site-connector' ),
			'generic' => __( 'Generic JSON', 'ai-site-connector' ),
			'slack'   => __( 'Slack', 'ai-site-connector' ),
			'discord' => __( 'Discord', 'ai-site-connector' ),
			'datadog' => __( 'Datadog', 'ai-site-connector' ),
		);
	}

	/**
	 * Audit-log statuses: stored slug => translated label (UX-07).
	 *
	 * @return array<string, string>
	 */
	public static function audit_status_labels() {
		return array(
			'success' => __( 'Success', 'ai-site-connector' ),
			'failure' => __( 'Failure', 'ai-site-connector' ),
			'denied'  => __( 'Denied', 'ai-site-connector' ),
			'info'    => __( 'Info', 'ai-site-connector' ),
		);
	}

	/**
	 * Tool and Action filter dropdown choices: every recorded value, plus
	 * the filter in effect when it is not among them (a bookmark, a shared
	 * link or a pruned log), so the form always shows the filter the table, the
	 * pagination and the CSV export apply, and pressing Filter again keeps
	 * it (R43UX-01). The Action filter uses it too, since that filter
	 * matches the exact action name (R45UX-01).
	 *
	 * @param string[] $tools   Recorded tool slugs or action names.
	 * @param string   $current Sanitized filter value ('' = any).
	 * @return string[]
	 */
	public static function audit_tool_choices( $tools, $current ) {
		$choices = array_values( array_map( 'strval', (array) $tools ) );
		$current = (string) $current;
		if ( '' !== $current && ! in_array( $current, $choices, true ) ) {
			$choices[] = $current;
			sort( $choices, SORT_STRING );
		}
		return $choices;
	}

	/**
	 * Whether the Since and Until query bounds form a reversed range
	 * (Since after Until), which no row can match. Both bounds are the
	 * UTC 'Y-m-d H:i:s' strings audit_query_filters() produces, so a
	 * string compare orders them; anything else is not compared
	 * (R45UX-02).
	 *
	 * @param string $since Since query bound.
	 * @param string $until Until query bound.
	 * @return bool
	 */
	public static function audit_range_reversed( $since, $until ) {
		$pattern = '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/';
		$since   = (string) $since;
		$until   = (string) $until;
		if ( ! preg_match( $pattern, $since ) || ! preg_match( $pattern, $until ) ) {
			return false;
		}
		return strcmp( $since, $until ) > 0;
	}

	public static function render_audit() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters, no state change.
		$filters = array(
			'action' => isset( $_GET['filter_action'] ) ? sanitize_key( wp_unslash( $_GET['filter_action'] ) ) : '',
			'tool'   => isset( $_GET['filter_tool'] ) ? sanitize_key( wp_unslash( $_GET['filter_tool'] ) ) : '',
			'status' => isset( $_GET['filter_status'] ) ? sanitize_key( wp_unslash( $_GET['filter_status'] ) ) : '',
			'since'  => isset( $_GET['filter_since'] ) ? sanitize_text_field( wp_unslash( $_GET['filter_since'] ) ) : '',
			'until'  => isset( $_GET['filter_until'] ) ? sanitize_text_field( wp_unslash( $_GET['filter_until'] ) ) : '',
			'search' => isset( $_GET['filter_search'] ) ? sanitize_text_field( wp_unslash( $_GET['filter_search'] ) ) : '',
		);
		$paged    = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1;
		$per_page = 50;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		// Since/Until are whole days in the site timezone; the form,
		// pagination and CSV export keep the dates as entered (UX-22).
		$query       = self::audit_query_filters( $filters );
		$total_rows  = AI_Site_Connector_Audit_Log::count( $query );
		$total_pages = (int) ceil( $total_rows / $per_page );
		// R16UX-06: a page past the end shows the last page, not "no events".
		$paged           = self::clamp_audit_page( $paged, $total_rows, $per_page );
		$query['offset'] = ( $paged - 1 ) * $per_page;
		$rows            = AI_Site_Connector_Audit_Log::recent( $per_page, $query );
		$retention_days = AI_Site_Connector_Audit_Log::retention_days();
		$next_run       = wp_next_scheduled( AI_Site_Connector_Audit_Log::CRON_HOOK );
		$tools          = AI_Site_Connector_Audit_Log::distinct_tools();
		$actions        = AI_Site_Connector_Audit_Log::distinct_actions();
		$range_reversed = self::audit_range_reversed( $query['since'], $query['until'] );
		$range_attrs    = $range_reversed ? ' aria-invalid="true" aria-describedby="asc-audit-range-error"' : '';
		$status_labels  = self::audit_status_labels();
		$csv_label      = self::audit_csv_export_label( $total_rows );
		?>
		<p class="asc-audit-jump">
			<a href="#asc-audit-settings"><?php esc_html_e( 'Jump to audit settings: email digest, webhook, retention and plugin removal', 'ai-site-connector' ); ?></a>
		</p>
		<div class="asc-card">
			<h2><?php esc_html_e( 'Filter & export', 'ai-site-connector' ); ?></h2>
			<p class="description">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: site timezone, e.g. America/Denver. */
						__( 'Dates and times on this screen use the site timezone (%s). Since and Until cover whole days in that timezone. The CSV export keeps UTC.', 'ai-site-connector' ),
						AI_Site_Connector_Admin_Page::site_timezone_label()
					)
				);
				?>
			</p>
			<form method="get" action="<?php echo esc_url( AI_Site_Connector_Admin_Page::page_base_url() ); ?>" class="asc-filter-form">
				<input type="hidden" name="page" value="<?php echo esc_attr( AI_Site_Connector_Admin_Page::PAGE_SLUG ); ?>" />
				<input type="hidden" name="tab" value="audit" />
				<label>
					<?php esc_html_e( 'Action', 'ai-site-connector' ); ?>
					<select name="filter_action">
						<option value=""><?php esc_html_e( '(any)', 'ai-site-connector' ); ?></option>
						<?php foreach ( self::audit_tool_choices( $actions, $filters['action'] ) as $action_name ) : ?>
							<option value="<?php echo esc_attr( $action_name ); ?>" <?php selected( $filters['action'], $action_name ); ?>><?php echo esc_html( $action_name ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<label>
					<?php esc_html_e( 'Tool', 'ai-site-connector' ); ?>
					<select name="filter_tool">
						<option value=""><?php esc_html_e( '(any)', 'ai-site-connector' ); ?></option>
						<?php foreach ( self::audit_tool_choices( $tools, $filters['tool'] ) as $tool_slug ) : ?>
							<option value="<?php echo esc_attr( $tool_slug ); ?>" <?php selected( $filters['tool'], $tool_slug ); ?>><?php echo esc_html( $tool_slug ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<label>
					<?php esc_html_e( 'Status', 'ai-site-connector' ); ?>
					<select name="filter_status">
						<option value=""><?php esc_html_e( '(any)', 'ai-site-connector' ); ?></option>
						<?php foreach ( self::audit_status_labels() as $s => $s_label ) : ?>
							<option value="<?php echo esc_attr( $s ); ?>" <?php selected( $filters['status'], $s ); ?>><?php echo esc_html( $s_label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<label>
					<?php esc_html_e( 'Since', 'ai-site-connector' ); ?>
					<input type="date" name="filter_since" value="<?php echo esc_attr( substr( $filters['since'], 0, 10 ) ); ?>"<?php echo $range_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attribute literal. ?> />
				</label>
				<label>
					<?php esc_html_e( 'Until', 'ai-site-connector' ); ?>
					<input type="date" name="filter_until" value="<?php echo esc_attr( substr( $filters['until'], 0, 10 ) ); ?>"<?php echo $range_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attribute literal. ?> />
				</label>
<?php if ( $range_reversed ) : ?>
				<p class="description" id="asc-audit-range-error"><strong class="asc-field-error"><?php esc_html_e( 'Since is later than Until, so no event can match. Swap the two dates.', 'ai-site-connector' ); ?></strong></p>
<?php endif; ?>
				<label>
					<?php esc_html_e( 'Search', 'ai-site-connector' ); ?>
					<input type="text" name="filter_search" value="<?php echo esc_attr( $filters['search'] ); ?>" placeholder="<?php esc_attr_e( 'free-text in message / summary / tool / action, or a request ID', 'ai-site-connector' ); ?>" />
				</label>
				<button type="submit" class="button"><?php esc_html_e( 'Filter', 'ai-site-connector' ); ?></button>
				<a class="button" href="<?php echo esc_url( AI_Site_Connector_Admin_Page::tab_url( 'audit' ) ); ?>"><?php esc_html_e( 'Clear', 'ai-site-connector' ); ?></a>
			</form>
			<?php if ( '' === $csv_label ) : ?>
				<p class="description asc-export-csv-empty"><?php esc_html_e( 'Nothing to export for this filter.', 'ai-site-connector' ); ?></p>
			<?php else : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="asc-export-csv-form">
				<?php AI_Site_Connector_Admin_Page::nonce_field( 'ai_site_connector_export_audit_csv' ); ?>
				<input type="hidden" name="action" value="ai_site_connector_export_audit_csv" />
				<input type="hidden" name="filter_action" value="<?php echo esc_attr( $filters['action'] ); ?>" />
				<input type="hidden" name="filter_tool" value="<?php echo esc_attr( $filters['tool'] ); ?>" />
				<input type="hidden" name="filter_status" value="<?php echo esc_attr( $filters['status'] ); ?>" />
				<input type="hidden" name="filter_since" value="<?php echo esc_attr( $filters['since'] ); ?>" />
				<input type="hidden" name="filter_until" value="<?php echo esc_attr( $filters['until'] ); ?>" />
				<input type="hidden" name="filter_search" value="<?php echo esc_attr( $filters['search'] ); ?>" />
				<button type="submit" class="button"><?php echo esc_html( $csv_label ); ?></button>
			</form>
			<?php endif; ?>
		</div>
		<div class="asc-card">
			<h2><?php esc_html_e( 'Recent audit events', 'ai-site-connector' ); ?></h2>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'When', 'ai-site-connector' ); ?></th>
						<th><?php esc_html_e( 'Action', 'ai-site-connector' ); ?></th>
						<th><?php esc_html_e( 'Tool', 'ai-site-connector' ); ?></th>
						<th><?php esc_html_e( 'Status', 'ai-site-connector' ); ?></th>
						<th><?php esc_html_e( 'Actor', 'ai-site-connector' ); ?></th>
						<th><?php esc_html_e( 'Target', 'ai-site-connector' ); ?></th>
						<th><?php esc_html_e( 'Summary / Message', 'ai-site-connector' ); ?></th>
						<th><?php esc_html_e( 'Request ID', 'ai-site-connector' ); ?></th>
						<th><?php esc_html_e( 'Details', 'ai-site-connector' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php if ( empty( $rows ) ) : ?>
					<tr><td colspan="9"><?php echo esc_html( $range_reversed ? __( 'No events match: Since is later than Until.', 'ai-site-connector' ) : __( 'No events match the current filter.', 'ai-site-connector' ) ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $rows as $r ) : ?>
						<?php
						$cred_uuid   = isset( $r->app_password_uuid ) ? (string) $r->app_password_uuid : '';
						$cred_name   = self::audit_credential_name( (int) $r->actor_user_id, $cred_uuid );
						$credential  = '' === $cred_uuid ? ( self::audit_row_is_bearer( $r ) ? self::audit_bearer_label() : '' ) : ( '' !== $cred_name ? $cred_name : substr( $cred_uuid, 0, 8 ) );
						$summary     = '' !== (string) ( isset( $r->summary ) ? $r->summary : '' ) ? $r->summary : $r->message;
						$target_lbl  = '';
						if ( ! empty( $r->target_type ) && ! empty( $r->target_id ) ) {
							$target_lbl = $r->target_type . '#' . $r->target_id;
						} elseif ( ! empty( $r->target_user_id ) ) {
							$tu = get_userdata( (int) $r->target_user_id );
							$target_lbl = $tu ? 'user:' . $tu->user_login : 'user#' . (int) $r->target_user_id;
						}
						?>
						<tr>
							<td><time datetime="<?php echo esc_attr( str_replace( ' ', 'T', (string) $r->created_at ) . 'Z' ); ?>" title="<?php echo esc_attr( $r->created_at . ' UTC' ); ?>"><?php echo esc_html( AI_Site_Connector_Admin_Page::format_local_mysql( $r->created_at ) ); ?></time></td>
							<td><code><?php echo esc_html( $r->action ); ?></code></td>
							<td><?php echo $r->tool ? '<code>' . esc_html( $r->tool ) . '</code>' : '—'; ?></td>
							<td><?php echo $r->status ? '<code>' . esc_html( isset( $status_labels[ $r->status ] ) ? $status_labels[ $r->status ] : $r->status ) . '</code>' : '—'; ?></td>
							<td><?php echo esc_html( self::audit_actor_label( (int) $r->actor_user_id ) ); ?><?php echo $credential ? '<br /><code>' . esc_html( $credential ) . '</code>' : ''; ?></td>
							<td><?php echo $target_lbl ? esc_html( $target_lbl ) : '—'; ?></td>
							<td><?php echo esc_html( $summary ); ?></td>
							<td><?php echo ! empty( $r->request_id ) ? '<code>' . esc_html( $r->request_id ) . '</code>' : '—'; ?></td>
							<td class="asc-audit-details-cell"><?php self::render_audit_row_details( $r, $cred_name ); ?></td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
				</tbody>
			</table>
			<?php if ( $total_pages > 1 || $total_rows > $per_page ) : ?>
				<p class="asc-pagination">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: rows shown on this page, 2: total matching rows, 3: current page, 4: total pages. */
							_n( 'Showing %1$d of %2$d row. Page %3$d of %4$d.', 'Showing %1$d of %2$d rows. Page %3$d of %4$d.', $total_rows, 'ai-site-connector' ),
							count( $rows ),
							$total_rows,
							$paged,
							max( 1, $total_pages )
						)
					);
					?>
					<?php
					$base_args = array_filter(
						array(
							'filter_action'  => $filters['action'],
							'filter_tool'    => $filters['tool'],
							'filter_status'  => $filters['status'],
							'filter_since'   => $filters['since'],
							'filter_until'   => $filters['until'],
							'filter_search'  => $filters['search'],
						),
						static function ( $v ) {
							return '' !== (string) $v;
						}
					);
					if ( $paged > 1 ) :
						$prev_url = AI_Site_Connector_Admin_Page::tab_url( 'audit', array_merge( $base_args, array( 'paged' => $paged - 1 ) ) );
						?>
						<a href="<?php echo esc_url( $prev_url ); ?>" class="button"><?php esc_html_e( '« Previous', 'ai-site-connector' ); ?></a>
					<?php endif; ?>
					<?php if ( $paged < $total_pages ) :
						$next_url = AI_Site_Connector_Admin_Page::tab_url( 'audit', array_merge( $base_args, array( 'paged' => $paged + 1 ) ) );
						?>
						<a href="<?php echo esc_url( $next_url ); ?>" class="button"><?php esc_html_e( 'Next »', 'ai-site-connector' ); ?></a>
					<?php endif; ?>
				</p>
			<?php endif; ?>
		</div>
		<section id="asc-audit-settings" class="asc-audit-settings" aria-labelledby="asc-audit-settings-heading">
			<h2 id="asc-audit-settings-heading"><?php esc_html_e( 'Audit settings', 'ai-site-connector' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Email digest, webhook forwarding, log retention and what happens to the log when the plugin is deleted.', 'ai-site-connector' ); ?></p>
			<?php
			self::render_audit_digest_card();
			self::render_audit_webhook_card();
			self::render_audit_retention_card( $retention_days, $next_run );
			self::render_audit_removal_card();
			?>
		</section>
		<?php
	}

	/**
	 * Retention form state (R18UX-03). The stored option is validated the way
	 * AI_Site_Connector_Audit_Log::retention_days() does before its filter
	 * (0 or less means the default, clamped to 1-3650) and compared with the
	 * effective, already filtered window. The filter is not re-run on the
	 * effective value, so a filter that transforms its input is not applied
	 * twice and a stored 0 does not count as a lock. The input always shows
	 * the effective window.
	 *
	 * R49UX-02: when the two match and a retention filter is hooked, the
	 * filter may still pin the window to a constant that happens to equal
	 * the option. It is probed with the neighbouring values on each side;
	 * when it follows neither, saving a new value would have no effect, so
	 * the form is locked. Each probe result is validated with
	 * AI_Site_Connector_Audit_Log::clamp_retention() (R50QA-01: 0 or less
	 * means the 90-day default). A filter that only caps or floors the window
	 * follows one side and leaves the form editable; Save then warns when
	 * the saved value is not the one in force.
	 *
	 * @param int   $retention_days Effective retention window (filtered).
	 * @param mixed $stored         Raw retention option value.
	 * @return array{locked: bool, value: int}
	 */
	public static function retention_form_state( $retention_days, $stored ) {
		$effective = (int) $retention_days;
		$stored    = is_scalar( $stored ) ? (int) $stored : 0;
		if ( $stored <= 0 ) {
			$stored = AI_Site_Connector_Audit_Log::DEFAULT_RETENTION;
		}
		$stored = max( 1, min( 3650, $stored ) );
		$locked = $stored !== $effective;
		if ( ! $locked && has_filter( 'ai_site_connector_log_retention_days' ) ) {
			$locked = true;
			foreach ( array( $stored - 1, $stored + 1 ) as $probe ) {
				if ( $probe < 1 || $probe > 3650 ) {
					continue;
				}
				/** This filter is documented in includes/class-audit-log.php */
				if ( AI_Site_Connector_Audit_Log::clamp_retention( apply_filters( 'ai_site_connector_log_retention_days', $probe ) ) === $probe ) {
					$locked = false;
					break;
				}
			}
		}
		return array(
			'locked' => $locked,
			'value'  => $effective,
		);
	}

	/**
	 * Retention card: the window, the next prune and the Prune now button.
	 *
	 * @param int      $retention_days Effective retention window.
	 * @param int|bool $next_run       Next scheduled prune, false when none.
	 */
	private static function render_audit_retention_card( $retention_days, $next_run ) {
		// R49UX-01: with pruning off in code, say so instead of promising
		// daily deletes and a next run that will not delete anything.
		$prune_skipped = AI_Site_Connector_Audit_Log::prune_skipped();
		?>
		<div class="asc-card">
			<h2><?php esc_html_e( 'Retention', 'ai-site-connector' ); ?></h2>
			<p<?php echo $prune_skipped ? ' id="audit_prune_skipped"' : ''; ?>>
				<?php
				echo esc_html(
					$prune_skipped
					? __( 'Pruning is disabled by the ai_site_connector_log_skip_prune filter in code: no audit log entries are deleted, automatically or with Prune now, whatever the retention window.', 'ai-site-connector' )
					: sprintf(
						/* translators: %d: retention window in days. */
						_n( 'Audit log entries older than %d day are auto-pruned daily.', 'Audit log entries older than %d days are auto-pruned daily.', (int) $retention_days, 'ai-site-connector' ),
						(int) $retention_days
					) . ' ' . sprintf(
						/* translators: %d: minimum number of rows always preserved. */
						_n( 'The most recent %d row is always kept for debugging.', 'The most recent %d rows are always kept for debugging.', (int) AI_Site_Connector_Audit_Log::MIN_KEEP_ROWS, 'ai-site-connector' ),
						(int) AI_Site_Connector_Audit_Log::MIN_KEEP_ROWS
					)
				);
				?>
			</p>
			<p class="description">
				<?php esc_html_e( 'Override programmatically with the ai_site_connector_log_retention_days filter, or disable pruning with ai_site_connector_log_skip_prune.', 'ai-site-connector' ); ?>
				<?php if ( $next_run && ! $prune_skipped ) : ?>
					<br>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: human-readable time-from-now until next prune */
							__( 'Next scheduled prune: %s.', 'ai-site-connector' ),
							self::next_run_time( (int) $next_run, time() )
						)
					);
					?>
				<?php endif; ?>
			</p>
			<?php $retention_form = self::retention_form_state( (int) $retention_days, get_option( AI_Site_Connector_Audit_Log::RETENTION_OPTION, AI_Site_Connector_Audit_Log::DEFAULT_RETENTION ) ); ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="asc-retention-form">
				<?php AI_Site_Connector_Admin_Page::nonce_field( 'ai_site_connector_save_retention' ); ?>
				<input type="hidden" name="action" value="ai_site_connector_save_retention" />
				<label>
					<?php esc_html_e( 'Retention window (days):', 'ai-site-connector' ); ?>
					<input type="number" id="retention_days" name="retention_days" min="1" max="3650" step="1" required value="<?php echo esc_attr( (string) $retention_form['value'] ); ?>" <?php disabled( $retention_form['locked'] ); ?><?php echo $retention_form['locked'] ? ' aria-describedby="retention_days_locked"' : ''; ?> />
				</label>
				<button type="submit" class="button button-secondary" <?php disabled( $retention_form['locked'] ); ?><?php echo $retention_form['locked'] ? ' aria-describedby="retention_days_locked"' : ''; ?>>
					<?php esc_html_e( 'Save retention', 'ai-site-connector' ); ?>
				</button>
				<?php if ( $retention_form['locked'] ) : ?>
					<span class="description" id="retention_days_locked"><?php esc_html_e( 'Locked by ai_site_connector_log_retention_days filter in code.', 'ai-site-connector' ); ?></span>
				<?php endif; ?>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-asc-confirm="<?php esc_attr_e( 'Prune audit log entries older than the retention window now? Recent rows are preserved.', 'ai-site-connector' ); ?>">
				<?php AI_Site_Connector_Admin_Page::nonce_field( 'ai_site_connector_prune_log' ); ?>
				<input type="hidden" name="action" value="ai_site_connector_prune_log" />
				<p>
					<button type="submit" class="button button-secondary"<?php echo $prune_skipped ? ' disabled="disabled" aria-describedby="audit_prune_skipped"' : ''; ?>>
						<?php esc_html_e( 'Prune now', 'ai-site-connector' ); ?>
					</button>
				</p>
			</form>
		</div>
		<?php
	}

	/**
	 * Plugin removal card: the wipe-on-uninstall preference.
	 */
	private static function render_audit_removal_card() {
		?>
		<div class="asc-card">
			<h2><?php esc_html_e( 'Plugin removal', 'ai-site-connector' ); ?></h2>
			<?php
			$wipe_on_uninstall = (bool) get_option( 'ai_site_connector_wipe_on_uninstall', false );
			$constant_force    = defined( 'AI_SITE_CONNECTOR_WIPE_ON_UNINSTALL' ) && AI_SITE_CONNECTOR_WIPE_ON_UNINSTALL;
			?>
			<p class="description">
				<?php esc_html_e( 'By default, deleting this plugin preserves the audit log table, the AI Site Operator role, the dedicated AI user, and any Application Passwords. Tick the box below if you want a clean wipe of the data this plugin owns when the plugin is deleted.', 'ai-site-connector' ); ?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php AI_Site_Connector_Admin_Page::nonce_field( 'ai_site_connector_save_uninstall_pref' ); ?>
				<input type="hidden" name="action" value="ai_site_connector_save_uninstall_pref" />
				<p>
					<label>
						<input type="checkbox" id="ai_wipe_on_uninstall" name="ai_wipe_on_uninstall" value="1" aria-describedby="ai_wipe_on_uninstall_desc" <?php checked( $wipe_on_uninstall || $constant_force ); ?> <?php disabled( $constant_force ); ?> />
						<?php esc_html_e( 'On uninstall, drop the audit log table, remove the AI Site Operator role, and delete plugin options.', 'ai-site-connector' ); ?>
					</label>
				</p>
				<p class="description" id="ai_wipe_on_uninstall_desc">
					<?php
					printf(
						/* translators: %s: the WP-CLI command, in a code element. */
						esc_html__( 'Even when ticked, the AI user and any Application Passwords are NOT deleted automatically. Remove those separately via the Users screen or %s if you want them gone.', 'ai-site-connector' ),
						'<code>wp user delete</code>'
					);
					?>
					<?php if ( $constant_force ) : ?>
						<br><strong><?php esc_html_e( 'Locked ON by the AI_SITE_CONNECTOR_WIPE_ON_UNINSTALL constant in wp-config.php.', 'ai-site-connector' ); ?></strong>
					<?php endif; ?>
				</p>
				<?php if ( ! $constant_force ) : ?>
					<p><button type="submit" class="button button-secondary"><?php esc_html_e( 'Save uninstall preference', 'ai-site-connector' ); ?></button></p>
				<?php endif; ?>
			</form>
		</div>
		<?php
	}

	public static function handle_save_retention() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_save_retention', AI_Site_Connector_Admin_Page::NONCE_FIELD );

		$old_days = (int) get_option( AI_Site_Connector_Audit_Log::RETENTION_OPTION, AI_Site_Connector_Audit_Log::DEFAULT_RETENTION );
		// R55UX-01: an empty, non-numeric or sub-1 value is refused, not
		// clamped to a 1-day window that would let the daily prune drop the
		// audit trail. The stored window stays unchanged.
		$raw_days = isset( $_POST['retention_days'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['retention_days'] ) ) ) : '';
		if ( ! preg_match( '/^[0-9]+$/', $raw_days ) || (int) $raw_days < 1 ) {
			$kept_days = AI_Site_Connector_Audit_Log::retention_days();
			AI_Site_Connector_Admin_Page::flash_public(
				sprintf(
					/* translators: %d: retention window still in force, in days. */
					_n( 'Audit retention not saved: enter a whole number of days from 1 to 3650. The window stays at %d day.', 'Audit retention not saved: enter a whole number of days from 1 to 3650. The window stays at %d days.', $kept_days, 'ai-site-connector' ),
					$kept_days
				),
				'error'
			);
			AI_Site_Connector_Admin_Page::redirect_back_public( 'audit' );
			return;
		}
		$new_days = max( 1, min( 3650, (int) $raw_days ) );
		update_option( AI_Site_Connector_Audit_Log::RETENTION_OPTION, $new_days );
		// R49UX-02: a retention filter can keep a different window in force.
		$effective_days = AI_Site_Connector_Audit_Log::retention_days();

		AI_Site_Connector_Audit_Log::record(
			'audit_retention_updated',
			array(
				'message' => sprintf( 'Audit retention window updated from %d to %d days.', $old_days, $new_days ),
				'meta'    => array( 'old_days' => $old_days, 'new_days' => $new_days ),
			)
		);

		if ( $effective_days !== $new_days ) {
			AI_Site_Connector_Admin_Page::flash_public(
				sprintf(
					/* translators: 1: retention window in force, in days; 2: value the admin saved, in days. */
					_n( 'Audit retention not applied: the ai_site_connector_log_retention_days filter in code keeps the window at %1$d day, so the saved value of %2$d is ignored.', 'Audit retention not applied: the ai_site_connector_log_retention_days filter in code keeps the window at %1$d days, so the saved value of %2$d is ignored.', $effective_days, 'ai-site-connector' ),
					$effective_days,
					$new_days
				),
				'warning'
			);
		} else {
			AI_Site_Connector_Admin_Page::flash_public(
				sprintf(
					/* translators: %d: new retention days. */
					_n( 'Audit retention saved: %d day.', 'Audit retention saved: %d days.', $new_days, 'ai-site-connector' ),
					$new_days
				),
				'success'
			);
		}
		AI_Site_Connector_Admin_Page::redirect_back_public( 'audit' );
	}

	public static function handle_export_audit_csv() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_export_audit_csv', AI_Site_Connector_Admin_Page::NONCE_FIELD );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$filters = array(
			'action' => isset( $_POST['filter_action'] ) ? sanitize_key( wp_unslash( $_POST['filter_action'] ) ) : '',
			'tool'   => isset( $_POST['filter_tool'] ) ? sanitize_key( wp_unslash( $_POST['filter_tool'] ) ) : '',
			'status' => isset( $_POST['filter_status'] ) ? sanitize_key( wp_unslash( $_POST['filter_status'] ) ) : '',
			'since'  => isset( $_POST['filter_since'] ) ? sanitize_text_field( wp_unslash( $_POST['filter_since'] ) ) : '',
			'until'  => isset( $_POST['filter_until'] ) ? sanitize_text_field( wp_unslash( $_POST['filter_until'] ) ) : '',
			'search' => isset( $_POST['filter_search'] ) ? sanitize_text_field( wp_unslash( $_POST['filter_search'] ) ) : '',
		);
		$filename = 'ai-site-connector-audit-' . gmdate( 'Ymd-His' ) . '.csv';

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=' . $filename );
		// Stream every matching row in batches instead of building the whole
		// file in memory; there is no row cap (R5UX-02).
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Large exports must not stop half-written.
		}
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Response body stream, not a filesystem write.
		if ( false !== $out ) {
			AI_Site_Connector_Audit_Log::stream_csv( self::audit_query_filters( $filters ), $out );
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes php://output above.
		}
		exit;
	}
}
