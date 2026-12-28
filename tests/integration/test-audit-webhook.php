<?php
/**
 * Audit webhook delivery contracts (QA-14): queueing, HMAC signature,
 * delivery-time URL guard, redirect refusal, failure audit rows, and the
 * write-only secret field. HTTP is intercepted with pre_http_request, so
 * nothing leaves the test container.
 *
 * @package AI_Site_Connector_Tests
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.Security.NonceVerification

/**
 * Run $fn with webhook settings applied and outbound HTTP captured.
 *
 * $fn receives a stdClass with ->requests (array of array( url, args )) and
 * ->status (response code the fake receiver returns; set before draining).
 *
 * @param array    $settings URL / secret / format / filter overrides.
 * @param callable $fn       Test body.
 */
function asc_it_with_webhook( array $settings, $fn ) {
	$options = array(
		AI_Site_Connector_Audit_Webhook::URL_OPTION    => 'https://webhook.example.org/hook',
		AI_Site_Connector_Audit_Webhook::SECRET_OPTION => 'TEST_FAKE_SECRET',
		AI_Site_Connector_Audit_Webhook::FORMAT_OPTION => 'generic',
		AI_Site_Connector_Audit_Webhook::FILTER_OPTION => array( 'webhook_it_event' ),
	);
	$options = array_merge( $options, $settings );
	$prev    = array();
	foreach ( $options as $name => $value ) {
		$prev[ $name ] = get_option( $name, null );
		update_option( $name, $value, false );
	}
	delete_option( AI_Site_Connector_Audit_Webhook::QUEUE_OPTION );
	wp_clear_scheduled_hook( AI_Site_Connector_Audit_Webhook::DRAIN_HOOK );

	$http           = new stdClass();
	$http->requests = array();
	$http->status   = 200;
	$capture        = static function ( $preempt, $args, $url ) use ( $http ) {
		$http->requests[] = array( $url, $args );
		return array(
			'headers'  => array(),
			'body'     => '',
			'response' => array( 'code' => $http->status, 'message' => '' ),
			'cookies'  => array(),
			'filename' => null,
		);
	};
	$allow          = static function ( $allowed, $host ) {
		return 'webhook.example.org' === $host ? true : $allowed;
	};
	add_filter( 'pre_http_request', $capture, 10, 3 );
	add_filter( 'ai_site_connector_url_guard_allow_host', $allow, 10, 2 );
	try {
		return $fn( $http );
	} finally {
		remove_filter( 'pre_http_request', $capture, 10 );
		remove_filter( 'ai_site_connector_url_guard_allow_host', $allow, 10 );
		foreach ( $prev as $name => $value ) {
			if ( null === $value ) {
				delete_option( $name );
			} else {
				update_option( $name, $value, false );
			}
		}
		delete_option( AI_Site_Connector_Audit_Webhook::QUEUE_OPTION );
		wp_clear_scheduled_hook( AI_Site_Connector_Audit_Webhook::DRAIN_HOOK );
	}
}

/**
 * Record a synthetic audit row through the real logger; returns its id.
 */
function asc_it_webhook_row( $action = 'webhook_it_event' ) {
	$id   = 0;
	$grab = static function ( $row_id ) use ( &$id ) {
		$id = (int) $row_id;
	};
	add_action( 'ai_site_connector_audit_recorded', $grab, 1 );
	AI_Site_Connector_Audit_Log::record( $action, array( 'tool' => 'webhook', 'message' => 'Synthetic webhook IT row.' ) );
	remove_action( 'ai_site_connector_audit_recorded', $grab, 1 );
	asc_assert( $id > 0, 'audit row not recorded' );
	return $id;
}

/**
 * Failure codes of webhook_delivery_failed rows newer than $after_id.
 */
function asc_it_webhook_failures( $after_id ) {
	global $wpdb;
	$table = AI_Site_Connector_Audit_Log::table_name();
	$metas = $wpdb->get_col( $wpdb->prepare( "SELECT meta FROM {$table} WHERE action = 'webhook_delivery_failed' AND id > %d ORDER BY id", $after_id ) );
	return array_map(
		static function ( $meta ) {
			$decoded = json_decode( (string) $meta, true );
			return is_array( $decoded ) && isset( $decoded['code'] ) ? $decoded['code'] : '';
		},
		$metas
	);
}

function asc_it_webhook_drain_events() {
	$count = 0;
	foreach ( (array) _get_cron_array() as $hooks ) {
		if ( isset( $hooks[ AI_Site_Connector_Audit_Webhook::DRAIN_HOOK ] ) ) {
			$count += count( $hooks[ AI_Site_Connector_Audit_Webhook::DRAIN_HOOK ] );
		}
		asc_assert( ! isset( $hooks[ AI_Site_Connector_Audit_Webhook::DELIVERY_HOOK ] ), 'per-row delivery event scheduled' );
	}
	return $count;
}

asc_it(
	'webhook: a burst of audit rows queues ids behind one drain event (PERF-05)',
	function () {
		asc_it_with_webhook(
			array(),
			function ( $http ) {
				$ids = array( asc_it_webhook_row(), asc_it_webhook_row(), asc_it_webhook_row() );
				asc_it_webhook_row( 'some_unfiltered_event' );
				$queue = AI_Site_Connector_Audit_Webhook::get_queue();
				asc_assert_same( $ids, array_column( $queue, 'id' ), 'queued ids' );
				asc_assert_same( 1, asc_it_webhook_drain_events(), 'drain events' );
				asc_assert_same( array(), $http->requests, 'enqueue made a request' );
				global $wpdb;
				$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", AI_Site_Connector_Audit_Webhook::QUEUE_OPTION ) );
				asc_assert( in_array( $autoload, array( 'no', 'off', 'auto-off' ), true ), 'queue option is autoloaded: ' . var_export( $autoload, true ) );
			}
		);
	}
);

asc_it(
	'webhook: drain signs each body with HMAC-SHA256 and never follows redirects (QA-14, QA-04)',
	function () {
		asc_it_with_webhook(
			array(),
			function ( $http ) {
				$ids = array( asc_it_webhook_row(), asc_it_webhook_row() );
				AI_Site_Connector_Audit_Webhook::drain_queue();
				asc_assert_same( 2, count( $http->requests ), 'requests sent' );
				foreach ( $http->requests as $i => $req ) {
					list( $url, $args ) = $req;
					asc_assert_same( 'https://webhook.example.org/hook', $url, 'receiver url' );
					asc_assert_same( 0, $args['redirection'], 'redirects must be disabled' );
					asc_assert_same( 'sha256=' . hash_hmac( 'sha256', $args['body'], 'TEST_FAKE_SECRET' ), $args['headers']['X-AISC-Signature'], 'signature header' );
					$body = json_decode( $args['body'], true );
					asc_assert_same( $ids[ $i ], $body['row']['id'], 'payload row id' );
					asc_assert_same( 'ai-site-connector', $body['plugin'], 'payload plugin' );
				}
				asc_assert_same( array(), AI_Site_Connector_Audit_Webhook::get_queue(), 'queue drained' );
				asc_assert_same( 0, asc_it_webhook_drain_events(), 'no leftover drain event' );
			}
		);
	}
);

asc_it(
	'webhook: delivery-time URL guard refuses internal hosts and logs a failure row (QA-14)',
	function () {
		asc_it_with_webhook(
			// Stored directly, bypassing the save-time guard (e.g. DNS changed later).
			array( AI_Site_Connector_Audit_Webhook::URL_OPTION => 'http://127.0.0.1/hook' ),
			function ( $http ) {
				$first = asc_it_webhook_row();
				AI_Site_Connector_Audit_Webhook::drain_queue();
				asc_assert_same( array(), $http->requests, 'request sent to an internal host' );
				asc_assert_same( array( 'url_guard_asc_url_internal' ), asc_it_webhook_failures( $first ), 'failure rows' );
				asc_assert_same( array(), AI_Site_Connector_Audit_Webhook::get_queue(), 'queue cleared' );
			}
		);
	}
);

asc_it(
	'webhook: 3xx is a logged failure, 5xx is retried with backoff (QA-14, QA-04, PERF-05)',
	function () {
		asc_it_with_webhook(
			array(),
			function ( $http ) {
				$first        = asc_it_webhook_row();
				$http->status = 302;
				AI_Site_Connector_Audit_Webhook::drain_queue();
				asc_assert_same( array( 'http_302' ), asc_it_webhook_failures( $first ), 'redirect failure row' );
				asc_assert_same( array(), AI_Site_Connector_Audit_Webhook::get_queue(), '3xx not retried' );

				$second       = asc_it_webhook_row();
				$http->status = 503;
				$before       = time();
				AI_Site_Connector_Audit_Webhook::drain_queue();
				$queue = AI_Site_Connector_Audit_Webhook::get_queue();
				asc_assert_same( 1, count( $queue ), 'retry entry kept' );
				asc_assert_same( 1, $queue[0]['attempts'], 'attempts' );
				asc_assert( $queue[0]['next'] >= $before + 60, 'backoff applied' );
				asc_assert_same( array(), asc_it_webhook_failures( $second ), 'no failure row before retries run out' );
				$next = wp_next_scheduled( AI_Site_Connector_Audit_Webhook::DRAIN_HOOK );
				asc_assert( false !== $next && $next >= $before + 60, 'drain rescheduled at backoff time' );
			}
		);
	}
);

asc_it(
	'webhook: delivery failures are never forwarded, even when the filter names them (PERF-05)',
	function () {
		asc_it_with_webhook(
			array( AI_Site_Connector_Audit_Webhook::FILTER_OPTION => array( 'webhook_delivery_failed' ) ),
			function () {
				asc_it_webhook_row( 'webhook_delivery_failed' );
				asc_assert_same( array(), AI_Site_Connector_Audit_Webhook::get_queue(), 'failure row queued' );
			}
		);
	}
);

asc_it(
	'webhook: secret field is write-only on the Audit tab (UX-03)',
	function () {
		asc_it_with_webhook(
			array(),
			function () {
				$html = asc_it_render_admin_tab( 'audit' );
				asc_assert( false === strpos( $html, 'TEST_FAKE_SECRET' ), 'stored secret rendered into HTML' );
				asc_assert( 1 === preg_match( '/<input type="password" id="webhook_secret" name="webhook_secret"[^>]*value=""/', $html ), 'secret input is not an empty password field' );
				asc_assert( false !== strpos( $html, 'name="webhook_secret_clear"' ), 'no remove-secret checkbox' );
				// R5SEC-13: the 16-byte fixture secret is flagged weak; Generate secret is offered.
				asc_assert( false !== strpos( $html, 'asc-webhook-weak-secret' ), 'short stored secret shows no warning' );
				asc_assert( false !== strpos( $html, 'data-asc-generate-secret="webhook_secret"' ), 'no Generate secret button' );
				update_option( AI_Site_Connector_Audit_Webhook::SECRET_OPTION, str_repeat( 'x', 32 ), false );
				asc_assert( false === strpos( asc_it_render_admin_tab( 'audit' ), 'asc-webhook-weak-secret' ), '32-byte secret flagged weak' );
				update_option( AI_Site_Connector_Audit_Webhook::SECRET_OPTION, 'TEST_FAKE_SECRET', false );

				// Blank submit keeps, explicit clear removes.
				AI_Site_Connector_Audit_Webhook::apply_posted_secret( '', false );
				asc_assert_same( 'TEST_FAKE_SECRET', get_option( AI_Site_Connector_Audit_Webhook::SECRET_OPTION ), 'blank submit wiped secret' );
				AI_Site_Connector_Audit_Webhook::apply_posted_secret( '', true );
				asc_assert_same( false, get_option( AI_Site_Connector_Audit_Webhook::SECRET_OPTION, false ), 'clear did not remove secret' );
			}
		);
	}
);

/**
 * Stops an admin-post handler at its redirect, before exit().
 */
class ASC_IT_Webhook_Redirect extends Exception {}

/**
 * Admin-post action each webhook handler signs its nonce for (SEC-25, R4-01).
 */
const ASC_IT_WEBHOOK_NONCE_ACTIONS = array(
	'handle_save' => 'ai_site_connector_save_webhook',
	'handle_test' => 'ai_site_connector_test_webhook',
);

/**
 * Run an admin-post handler with $post as the form body; returns the flash.
 *
 * @param callable $handler Handler callable.
 * @param array    $post    Form fields (unslashed values; slashed here like core does).
 * @return array|false Flash transient.
 */
function asc_it_webhook_admin_post( $handler, array $post ) {
	$post[ AI_Site_Connector_Admin_Page::NONCE_FIELD ] = wp_create_nonce( ASC_IT_WEBHOOK_NONCE_ACTIONS[ $handler[1] ] );
	$saved_post    = $_POST;
	$saved_request = $_REQUEST;
	$_POST         = wp_slash( $post );
	$_REQUEST      = $_POST;
	$flash_key     = AI_Site_Connector_Admin_Page::FLASH_OPTION . '_' . get_current_user_id();
	delete_transient( $flash_key );
	$stop = static function () {
		throw new ASC_IT_Webhook_Redirect();
	};
	add_filter( 'wp_redirect', $stop, 1 );
	try {
		call_user_func( $handler );
		asc_assert( false, 'handler did not redirect' );
	} catch ( ASC_IT_Webhook_Redirect $e ) {
		unset( $e );
	} finally {
		remove_filter( 'wp_redirect', $stop, 1 );
		$_POST    = $saved_post;
		$_REQUEST = $saved_request;
	}
	$flash = get_transient( $flash_key );
	delete_transient( $flash_key );
	return $flash;
}

/**
 * Run a webhook admin-post handler with a given nonce; returns 'die' when
 * the nonce check stops it and 'redirect' when the handler ran.
 *
 * @param callable $handler Handler callable.
 * @param string   $nonce   Nonce to submit.
 * @param array    $post    Form fields.
 * @return string
 */
function asc_it_webhook_nonce_outcome( $handler, $nonce, array $post = array() ) {
	$post[ AI_Site_Connector_Admin_Page::NONCE_FIELD ] = $nonce;
	$saved_post    = $_POST;
	$saved_request = $_REQUEST;
	$_POST         = wp_slash( $post );
	$_REQUEST      = $_POST;
	$outcome       = 'none';
	$die = static function () use ( &$outcome ) {
		return static function () use ( &$outcome ) {
			$outcome = 'die';
			throw new ASC_IT_Webhook_Redirect();
		};
	};
	$stop = static function () use ( &$outcome ) {
		$outcome = 'redirect';
		throw new ASC_IT_Webhook_Redirect();
	};
	add_filter( 'wp_die_handler', $die );
	add_filter( 'wp_redirect', $stop, 1 );
	try {
		call_user_func( $handler );
	} catch ( ASC_IT_Webhook_Redirect $e ) {
		unset( $e );
	} finally {
		remove_filter( 'wp_die_handler', $die );
		remove_filter( 'wp_redirect', $stop, 1 );
		$_POST    = $saved_post;
		$_REQUEST = $saved_request;
		delete_transient( AI_Site_Connector_Admin_Page::FLASH_OPTION . '_' . get_current_user_id() );
	}
	return $outcome;
}

asc_it(
	'webhook: each form accepts only its own nonce, never the shared one (R4-01)',
	function () {
		asc_it_with_webhook(
			array(),
			function () {
				$save   = array( 'AI_Site_Connector_Audit_Webhook', 'handle_save' );
				$test   = array( 'AI_Site_Connector_Audit_Webhook', 'handle_test' );
				$form   = array(
					'webhook_url'    => 'https://webhook.example.org/other',
					'webhook_format' => 'generic',
				);
				$before = get_option( AI_Site_Connector_Audit_Webhook::URL_OPTION );
				$shared = wp_create_nonce( AI_Site_Connector_Admin_Page::NONCE_ACTION );
				foreach ( array( $shared, wp_create_nonce( 'ai_site_connector_test_webhook' ), 'TEST_FAKE_INVALID_NONCE' ) as $nonce ) {
					asc_assert_same( 'die', asc_it_webhook_nonce_outcome( $save, $nonce, $form ), 'save accepted a foreign nonce' );
				}
				asc_assert_same( $before, get_option( AI_Site_Connector_Audit_Webhook::URL_OPTION ), 'rejected save changed the URL' );

				$queued = count( AI_Site_Connector_Audit_Webhook::get_queue() );
				foreach ( array( $shared, wp_create_nonce( 'ai_site_connector_save_webhook' ) ) as $nonce ) {
					asc_assert_same( 'die', asc_it_webhook_nonce_outcome( $test, $nonce ), 'test accepted a foreign nonce' );
				}
				asc_assert_same( $queued, count( AI_Site_Connector_Audit_Webhook::get_queue() ), 'rejected test queued an event' );

				asc_assert_same( 'redirect', asc_it_webhook_nonce_outcome( $save, wp_create_nonce( 'ai_site_connector_save_webhook' ), $form ), 'save rejected its own nonce' );
				asc_assert_same( 'https://webhook.example.org/other', get_option( AI_Site_Connector_Audit_Webhook::URL_OPTION ), 'own-nonce save not stored' );
				asc_assert_same( 'redirect', asc_it_webhook_nonce_outcome( $test, wp_create_nonce( 'ai_site_connector_test_webhook' ) ), 'test rejected its own nonce' );
			}
		);
	}
);

asc_it(
	'webhook: saving the form stores the secret byte-for-byte and refuses control characters (SEC2-06)',
	function () {
		asc_it_with_webhook(
			array(),
			function () {
				$form   = array(
					'webhook_url'    => 'https://webhook.example.org/hook',
					'webhook_format' => 'generic',
					'webhook_events' => array( 'webhook_it_event' ),
				);
				$secret = 'TEST_FAKE_%41b<c>d  e\\f"g\'h' . str_repeat( 'x', 32 );
				$flash  = asc_it_webhook_admin_post( array( 'AI_Site_Connector_Audit_Webhook', 'handle_save' ), $form + array( 'webhook_secret' => $secret ) );
				asc_assert_same( 'success', $flash['type'], 'save flash' );
				asc_assert_same( $secret, get_option( AI_Site_Connector_Audit_Webhook::SECRET_OPTION ), 'stored secret was altered' );

				$flash = asc_it_webhook_admin_post( array( 'AI_Site_Connector_Audit_Webhook', 'handle_save' ), $form + array( 'webhook_secret' => "TEST_FAKE\nline" ) );
				asc_assert_same( 'error', $flash['type'], 'control characters accepted' );
				asc_assert_same( $secret, get_option( AI_Site_Connector_Audit_Webhook::SECRET_OPTION ), 'rejected save changed the secret' );

				// R5SEC-13: a secret shorter than 32 bytes is refused and the old one kept.
				$flash = asc_it_webhook_admin_post( array( 'AI_Site_Connector_Audit_Webhook', 'handle_save' ), $form + array( 'webhook_secret' => 'TEST_FAKE_SHORT' ) );
				asc_assert_same( 'error', $flash['type'], 'short secret accepted' );
				asc_assert_same( $secret, get_option( AI_Site_Connector_Audit_Webhook::SECRET_OPTION ), 'rejected short secret changed the stored one' );

				// R16UX-01: the refused save keeps the rest of the form, never the secret.
				asc_assert( 0 === strpos( $flash['msg'], 'Webhook settings not saved:' ), 'flash names the whole form' );
				$kept = AI_Site_Connector_Audit_Webhook::take_form_input();
				asc_assert( is_array( $kept ), 'refused input not kept' );
				asc_assert_same( 'https://webhook.example.org/hook', $kept['url'], 'kept url' );
				asc_assert_same( array( 'webhook_it_event' ), $kept['events'], 'kept events' );
				asc_assert( $kept['secret_dropped'], 'dropped secret not flagged' );
				asc_assert( false === strpos( serialize( $kept ), 'TEST_FAKE_SHORT' ), 'secret kept in form state' );
			}
		);
	}
);

asc_it(
	'webhook: a refused save lands on the webhook card and marks the refused field (R31UX-02)',
	function () {
		asc_it_with_webhook(
			array(),
			function () {
				$location = '';
				$capture  = static function ( $to ) use ( &$location ) {
					$location = (string) $to;
					return $to;
				};
				add_filter( 'wp_redirect', $capture, 0 );
				$form = array(
					'webhook_format' => 'generic',
					'webhook_events' => array( 'webhook_it_event' ),
				);
				try {
					$flash = asc_it_webhook_admin_post( array( 'AI_Site_Connector_Audit_Webhook', 'handle_save' ), $form + array( 'webhook_url' => 'https://127.0.0.1/hook' ) );
				} finally {
					remove_filter( 'wp_redirect', $capture, 0 );
				}
				asc_assert_same( 'error', $flash['type'], 'internal URL accepted' );
				asc_assert( '#' . AI_Site_Connector_Audit_Webhook::CARD_ID === substr( $location, -strlen( '#' . AI_Site_Connector_Audit_Webhook::CARD_ID ) ), 'refused save did not land on the webhook card: ' . $location );

				$html = asc_it_render_admin_tab( 'audit' );
				asc_assert( false !== strpos( $html, 'id="' . AI_Site_Connector_Audit_Webhook::CARD_ID . '"' ), 'webhook card has no anchor id' );
				asc_assert( 1 === preg_match( '/<input type="url" id="webhook_url"[^>]* aria-invalid="true" aria-describedby="webhook_url_error"/', $html ), 'refused URL input not marked invalid' );
				asc_assert( 1 === preg_match( '/id="webhook_url_error"><strong class="asc-field-error">Webhook settings not saved: the URL was rejected:/', $html ), 'no inline URL error' );
				asc_assert( false === strpos( $html, 'id="webhook_secret_dropped"' ), 'secret flagged although none was typed' );
				asc_assert( false === strpos( asc_it_render_admin_tab( 'audit' ), 'aria-invalid="true" aria-describedby="webhook_url_error"' ), 'inline error shown twice' );

				asc_it_webhook_admin_post( array( 'AI_Site_Connector_Audit_Webhook', 'handle_save' ), $form + array( 'webhook_url' => 'https://webhook.example.org/hook', 'webhook_secret' => 'TEST_FAKE_SHORT' ) );
				$html = asc_it_render_admin_tab( 'audit' );
				asc_assert( 1 === preg_match( '/<input type="password" id="webhook_secret" name="webhook_secret"[^>]* aria-describedby="webhook_secret_dropped webhook_secret_desc webhook_secret_rule" aria-invalid="true"/', $html ), 'refused secret input not tied to its notice' );
				asc_assert( 1 === preg_match( '/id="webhook_secret_dropped"><p><strong class="asc-field-error">Webhook settings not saved: the secret must be at least/', $html ), 'no inline secret error' );
				asc_assert( false === strpos( $html, 'aria-describedby="webhook_url_error"' ), 'URL marked invalid on a secret refusal' );
			}
		);
	}
);

asc_it(
	'webhook: unticking every event forwards nothing and says so (R57UX-01)',
	function () {
		asc_it_with_webhook(
			array(),
			function () {
				asc_assert( false === strpos( asc_it_render_admin_tab( 'audit' ), 'asc-webhook-no-events' ), 'warning shown although an event is selected' );
				$flash = asc_it_webhook_admin_post(
					array( 'AI_Site_Connector_Audit_Webhook', 'handle_save' ),
					array(
						'webhook_url'    => 'https://webhook.example.org/hook',
						'webhook_format' => 'generic',
					)
				);
				asc_assert_same( 'success', $flash['type'], 'save flash' );
				asc_assert( false !== strpos( $flash['msg'], 'No events are selected' ), 'flash does not say nothing is forwarded: ' . $flash['msg'] );
				asc_assert_same( array(), get_option( AI_Site_Connector_Audit_Webhook::FILTER_OPTION ), 'stored filter' );

				asc_it_webhook_row();
				asc_it_webhook_row( 'update_failed' );
				asc_it_webhook_row( 'content_published' );
				asc_assert_same( array(), AI_Site_Connector_Audit_Webhook::get_queue(), 'an empty selection forwarded events' );
				asc_assert( false !== strpos( asc_it_render_admin_tab( 'audit' ), 'asc-webhook-no-events' ), 'no warning on the card' );

				$test = asc_it_webhook_row( 'webhook_test_event' );
				asc_assert_same( array( $test ), array_column( AI_Site_Connector_Audit_Webhook::get_queue(), 'id' ), 'test event not queued' );
			}
		);
	}
);

asc_it(
	'webhook: a mistyped URL scheme is refused and the stored URL kept (R57UX-02)',
	function () {
		asc_it_with_webhook(
			array(),
			function () {
				$save = array( 'AI_Site_Connector_Audit_Webhook', 'handle_save' );
				$form = array(
					'webhook_format' => 'generic',
					'webhook_events' => array( 'webhook_it_event' ),
				);

				$flash = asc_it_webhook_admin_post( $save, $form + array( 'webhook_url' => 'htps://webhook.example.org/new' ) );
				asc_assert_same( 'error', $flash['type'], 'mistyped scheme reported as saved' );
				asc_assert_same( 'https://webhook.example.org/hook', get_option( AI_Site_Connector_Audit_Webhook::URL_OPTION ), 'stored URL changed' );
				$html = asc_it_render_admin_tab( 'audit' );
				asc_assert( 1 === preg_match( '#<input type="url" id="webhook_url"[^>]* value="htps://webhook\.example\.org/new"[^>]* aria-invalid="true"#', $html ), 'typed URL not shown again as invalid' );

				// A blank field still turns the webhook off.
				$flash = asc_it_webhook_admin_post( $save, $form + array( 'webhook_url' => '  ' ) );
				asc_assert_same( 'success', $flash['type'], 'blank URL refused' );
				asc_assert_same( '', get_option( AI_Site_Connector_Audit_Webhook::URL_OPTION ), 'blank URL not saved' );
			}
		);
	}
);

asc_it(
	'webhook: "Send test webhook" is queued with the default event filter (SEC2-07)',
	function () {
		asc_it_with_webhook(
			array(),
			function ( $http ) {
				delete_option( AI_Site_Connector_Audit_Webhook::FILTER_OPTION ); // Default filter.
				asc_it_webhook_admin_post( array( 'AI_Site_Connector_Audit_Webhook', 'handle_test' ), array() );
				asc_assert_same( 1, count( AI_Site_Connector_Audit_Webhook::get_queue() ), 'test event not queued' );
				AI_Site_Connector_Audit_Webhook::drain_queue();
				asc_assert_same( 1, count( $http->requests ), 'test event not delivered' );
				$body = json_decode( $http->requests[0][1]['body'], true );
				asc_assert_same( 'webhook_test_event', $body['row']['action'], 'delivered action' );
			}
		);
	}
);

asc_it(
	'webhook: queue and drain use MySQL named locks; a drain running elsewhere is not duplicated (SEC2-08)',
	function () {
		asc_it_with_webhook(
			array(),
			function ( $http ) {
				global $wpdb;
				$queue_lock = AI_Site_Connector_Audit_Webhook::lock_name( 'queue' );
				$drain_lock = AI_Site_Connector_Audit_Webhook::lock_name( 'drain' );
				asc_assert( strlen( $queue_lock ) <= 64 && strlen( $drain_lock ) <= 64, 'lock names exceed 64 chars' );

				asc_it_webhook_row();
				asc_assert_same( '1', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK(%s)', $queue_lock ) ), 'queue lock left held after enqueue' );

				// A second connection plays a drain already running in another process.
				$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
				asc_assert_same( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $drain_lock ) ), 'could not take drain lock on second connection' );
				try {
					AI_Site_Connector_Audit_Webhook::drain_queue();
					asc_assert_same( array(), $http->requests, 'concurrent drain sent rows' );
					asc_assert_same( 1, count( AI_Site_Connector_Audit_Webhook::get_queue() ), 'concurrent drain touched the queue' );
				} finally {
					$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $drain_lock ) );
					$other->close();
				}

				AI_Site_Connector_Audit_Webhook::drain_queue();
				asc_assert_same( 1, count( $http->requests ), 'drain after release did not send' );
				asc_assert_same( '1', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK(%s)', $drain_lock ) ), 'drain lock left held' );
			}
		);
	}
);

asc_it(
	'webhook: deliveries carry timestamp, nonce and a V2 signature over them (SEC-27)',
	function () {
		asc_it_with_webhook(
			array(),
			function ( $http ) {
				asc_it_webhook_row();
				asc_it_webhook_row();
				AI_Site_Connector_Audit_Webhook::drain_queue();
				asc_assert_same( 2, count( $http->requests ), 'requests sent' );
				$nonces = array();
				foreach ( $http->requests as $req ) {
					$h = $req[1]['headers'];
					asc_assert( abs( time() - (int) $h['X-AISC-Timestamp'] ) < 60, 'timestamp not current' );
					asc_assert( AI_Site_Connector_Audit_Webhook::verify_signature( $req[1]['body'], $h['X-AISC-Timestamp'], $h['X-AISC-Nonce'], $h['X-AISC-Signature-V2'], 'TEST_FAKE_SECRET' ), 'V2 signature does not verify' );
					asc_assert_same( AI_Site_Connector_Audit_Webhook::RESPONSE_MAX_BYTES, $req[1]['limit_response_size'], 'response size cap (SEC2-13)' );
					$nonces[] = $h['X-AISC-Nonce'];
				}
				asc_assert( $nonces[0] !== $nonces[1], 'nonce reused across deliveries' );
			}
		);
	}
);

asc_it(
	'webhook: Audit tab event checkboxes sit in labelled fieldsets and offer content events (UX-33, FEAT-22)',
	function () {
		asc_it_with_webhook(
			array(),
			function () {
				$html = asc_it_render_admin_tab( 'audit' );
				asc_assert( 2 <= preg_match_all( '/<fieldset[^>]*>\s*<legend/', $html ), 'webhook event fieldsets lack a legend' );
				asc_assert( false !== strpos( $html, 'value="content_published"' ), 'content_published checkbox missing' );
				asc_assert( false !== strpos( $html, 'value="content_rolled_back"' ), 'content_rolled_back checkbox missing' );
				asc_assert( false !== strpos( $html, '>Auto-detect</option>' ), 'format select shows raw slugs' );
			}
		);
	}
);

asc_it(
	'webhook: a post published by an AI credential is audited and forwarded with post details (FEAT-22)',
	function () {
		asc_it_with_webhook(
			array( AI_Site_Connector_Audit_Webhook::FILTER_OPTION => array( 'content_published' ) ),
			function ( $http ) {
				$admin = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
				$prev  = get_current_user_id();
				wp_set_current_user( (int) $admin[0] );
				$post_id = 0;
				try {
					// Human publish: no row.
					$human = wp_insert_post( array( 'post_title' => 'FEAT-22 human', 'post_status' => 'publish', 'post_type' => 'post' ) );
					asc_assert_same( array(), AI_Site_Connector_Audit_Webhook::get_queue(), 'human publish queued' );
					wp_delete_post( $human, true );

					AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'TEST_FAKE_UUID', 'app_id' => AI_Site_Connector_Permissions::PLUGIN_APP_ID ) );
					$post_id = wp_insert_post( array( 'post_title' => 'FEAT-22 draft', 'post_status' => 'draft', 'post_type' => 'post' ) );
					asc_assert_same( array(), AI_Site_Connector_Audit_Webhook::get_queue(), 'draft queued' );
					wp_update_post( array( 'ID' => $post_id, 'post_status' => 'publish' ) );
					wp_update_post( array( 'ID' => $post_id, 'post_title' => 'FEAT-22 edited' ) ); // publish -> publish: no second row.
					asc_assert_same( 1, count( AI_Site_Connector_Audit_Webhook::get_queue() ), 'publish not queued once' );
					AI_Site_Connector_Audit_Webhook::drain_queue();
					$body = json_decode( $http->requests[0][1]['body'], true );
					asc_assert_same( 'content_published', $body['row']['action'], 'action' );
					asc_assert_same( 'post', $body['row']['target_type'], 'target_type' );
					asc_assert_same( $post_id, $body['post']['id'], 'post id' );
					asc_assert_same( get_permalink( $post_id ), $body['post']['url'], 'post url' );
				} finally {
					AI_Site_Connector_App_Password_Resolver::reset_cache();
					if ( $post_id ) {
						wp_delete_post( $post_id, true );
					}
					wp_set_current_user( $prev );
				}
			}
		);
	}
);

asc_it(
	'webhook: AI-scheduled posts are audited when scheduled and when WP-Cron publishes them, AI private publishes too (R20SEC-03)',
	function () {
		asc_it_with_webhook(
			array( AI_Site_Connector_Audit_Webhook::FILTER_OPTION => array( 'content_published' ) ),
			function () {
				$admin   = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
				$prev    = get_current_user_id();
				$created = array();
				wp_set_current_user( (int) $admin[0] );
				try {
					AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'TEST_FAKE_UUID', 'app_id' => AI_Site_Connector_Permissions::PLUGIN_APP_ID ) );
					$future    = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );
					$created[] = wp_insert_post(
						array(
							'post_title'    => 'R20SEC-03 scheduled',
							'post_status'   => 'future',
							'post_type'     => 'post',
							'post_date'     => get_date_from_gmt( $future ),
							'post_date_gmt' => $future,
						)
					);
					$scheduled = $created[0];
					asc_assert_same( 'future', get_post_status( $scheduled ), 'post not scheduled' );
					asc_assert_same( 1, count( AI_Site_Connector_Audit_Webhook::get_queue() ), 'scheduling not queued' );
					asc_assert( '' !== (string) get_post_meta( $scheduled, AI_Site_Connector_Audit_Webhook::AI_SCHEDULED_META, true ), 'scheduled post not tagged' );

					$created[] = wp_insert_post( array( 'post_title' => 'R20SEC-03 private', 'post_status' => 'private', 'post_type' => 'post' ) );
					asc_assert_same( 2, count( AI_Site_Connector_Audit_Webhook::get_queue() ), 'private publish not queued' );

					// WP-Cron publishes the scheduled post: no AI credential on that request.
					AI_Site_Connector_App_Password_Resolver::reset_cache();
					wp_publish_post( $scheduled );
					asc_assert_same( 'publish', get_post_status( $scheduled ), 'post not published' );
					asc_assert_same( 3, count( AI_Site_Connector_Audit_Webhook::get_queue() ), 'scheduled publication not queued' );
					asc_assert_same( '', (string) get_post_meta( $scheduled, AI_Site_Connector_Audit_Webhook::AI_SCHEDULED_META, true ), 'tag not dropped' );

					global $wpdb;
					$table = AI_Site_Connector_Audit_Log::table_name();
					$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT target_id, meta FROM {$table} WHERE action = %s AND target_id IN (%d, %d) ORDER BY id ASC", 'content_published', $created[0], $created[1] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					asc_assert_same( array( $scheduled, $created[1], $scheduled ), array_map( 'intval', array_column( $rows, 'target_id' ) ), 'content_published rows' );
					$meta = array_map(
						function ( $row ) {
							return json_decode( (string) $row['meta'], true );
						},
						$rows
					);
					asc_assert_same( array( 'future', 'private', 'publish' ), array_column( $meta, 'post_status' ), 'statuses in meta' );
					asc_assert( ! empty( $meta[2]['scheduled_by_ai'] ), 'go-live row not attributed to the AI schedule' );
				} finally {
					AI_Site_Connector_App_Password_Resolver::reset_cache();
					foreach ( $created as $id ) {
						wp_delete_post( $id, true );
					}
					wp_set_current_user( $prev );
				}
			}
		);
	}
);

asc_it(
	'webhook: the v2-only setting saves from the form and drops the v1 signature header (R5SEC-12)',
	function () {
		asc_it_with_webhook(
			array( AI_Site_Connector_Audit_Webhook::V2_ONLY_OPTION => '0' ),
			function ( $http ) {
				$save = array( 'AI_Site_Connector_Audit_Webhook', 'handle_save' );
				$form = array(
					'webhook_url'    => 'https://webhook.example.org/hook',
					'webhook_format' => 'generic',
					'webhook_events' => array( 'webhook_it_event' ),
				);
				asc_it_webhook_admin_post( $save, $form + array( 'webhook_v2_only' => '1' ) );
				asc_assert_same( '1', get_option( AI_Site_Connector_Audit_Webhook::V2_ONLY_OPTION ), 'v2-only not stored' );

				asc_it_webhook_row();
				AI_Site_Connector_Audit_Webhook::drain_queue();
				asc_assert_same( 1, count( $http->requests ), 'row not delivered' );
				$headers = $http->requests[0][1]['headers'];
				asc_assert( ! isset( $headers['X-AISC-Signature'] ), 'v1 signature still sent' );
				asc_assert( isset( $headers['X-AISC-Signature-V2'] ), 'v2 signature missing' );

				asc_it_webhook_admin_post( $save, $form );
				asc_assert_same( '0', get_option( AI_Site_Connector_Audit_Webhook::V2_ONLY_OPTION ), 'unticking v2-only not stored' );
			}
		);
	}
);
