<?php
/**
 * Unit tests for AI_Site_Connector_Audit_Webhook delivery.
 *
 * Network is never touched: wp_remote_request (reached through the URL guard) is replaced by a WP_Mock user
 * function that records its arguments and returns a canned response. The
 * webhook URL is a public IP literal so the URL guard resolves it without DNS.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AuditWebhookTest extends TestCase {

	const URL = 'https://93.184.216.34/hook';

	/** @var array Options returned by the get_option mock. */
	public $options = array();

	/** @var array Each wp_remote_request call: array( url, args ). */
	private $posts = array();

	/** @var int Status code the fake receiver answers with. */
	private $status = 200;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-url-guard.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-audit-webhook.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-resolver.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-permissions.php';

		\AI_Site_Connector_Audit_Log::$recorded = array();
		\AI_Site_Connector_Audit_Log::$rows     = array(
			7 => $this->row( 7 ),
			8 => $this->row( 8 ),
			9 => $this->row( 9 ),
		);

		$this->options = array(
			'ai_site_connector_webhook_url'    => self::URL,
			'ai_site_connector_webhook_format' => 'generic',
			'ai_site_connector_webhook_secret' => 'TEST_FAKE_SECRET',
		);
		$this->posts   = array();
		$this->status  = 200;

		$self = $this;
		WP_Mock::userFunction(
			'get_option',
			array(
				'return' => function ( $name, $fallback = false ) use ( $self ) {
					return $self->option( $name, $fallback );
				},
			)
		);
		WP_Mock::userFunction(
			'wp_remote_request',
			array(
				'return' => function ( $url, $args ) use ( $self ) {
					return $self->fake_post( $url, $args );
				},
			)
		);
		WP_Mock::userFunction(
			'wp_remote_retrieve_response_code',
			array(
				'return' => function ( $response ) {
					return $response['response']['code'];
				},
			)
		);
		$this->mock_option_writes();
		WP_Mock::userFunction( 'wp_cache_delete', array( 'return' => true ) );
		$GLOBALS['__asc_cron'] = array();
		WP_Mock::userFunction( 'get_bloginfo', array( 'return' => 'Example Site' ) );
		WP_Mock::userFunction(
			'wp_specialchars_decode',
			array(
				'return' => function ( $s ) {
					return $s;
				},
			)
		);
		WP_Mock::userFunction(
			'wp_json_encode',
			array(
				'return' => function ( $data ) {
					return json_encode( $data );
				},
			)
		);
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		WP_Mock::tearDown();
	}

	/** @var string[] Ordered lock / queue read / queue write events. */
	public $events = array();

	public function option( $name, $fallback ) {
		if ( 'ai_site_connector_webhook_queue' === $name ) {
			$this->events[] = 'read';
		}
		return array_key_exists( $name, $this->options ) ? $this->options[ $name ] : $fallback;
	}

	/** @var callable|null Called inside each fake HTTP request. */
	public $on_send = null;

	public function fake_post( $url, $args ) {
		if ( null !== \AI_Site_Connector_Url_Guard::current_pin() ) {
			// What core's cURL transport does right before curl_exec().
			\AI_Site_Connector_Url_Guard::pin_curl_handle( curl_init(), $args, $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init
		}
		$this->posts[] = array( $url, $args );
		if ( $this->on_send ) {
			call_user_func( $this->on_send );
		}
		if ( 0 === $this->status ) {
			return new \WP_Error( 'http_request_failed', 'TEST_FAKE timeout' );
		}
		return array( 'response' => array( 'code' => $this->status ) );
	}

	private function row( $id ) {
		return (object) array(
			'id'            => $id,
			'created_at'    => '2026-01-01 00:00:00',
			'action'        => 'update_failed',
			'tool'          => 'updater',
			'status'        => 'failure',
			'actor_user_id' => 1,
			'message'       => 'Synthetic test row.',
			'summary'       => '',
		);
	}

	private function failure_codes() {
		$codes = array();
		foreach ( \AI_Site_Connector_Audit_Log::$recorded as $rec ) {
			if ( 'webhook_delivery_failed' === $rec[0] ) {
				$codes[] = $rec[1]['meta']['code'];
			}
		}
		return $codes;
	}

	public function test_delivery_never_follows_redirects(): void {
		\AI_Site_Connector_Audit_Webhook::deliver( 7 );
		$this->assertCount( 1, $this->posts );
		$this->assertSame( self::URL, $this->posts[0][0] );
		$this->assertArrayHasKey( 'redirection', $this->posts[0][1] );
		$this->assertSame( 0, $this->posts[0][1]['redirection'] );
	}

	public function test_redirect_response_is_logged_as_failure(): void {
		$this->status = 302;
		\AI_Site_Connector_Audit_Webhook::deliver( 7 );
		$this->assertSame( array( 'http_302' ), $this->failure_codes() );
	}

	public function test_2xx_is_success_without_audit_row(): void {
		$this->status = 204;
		\AI_Site_Connector_Audit_Webhook::deliver( 7 );
		$this->assertSame( array(), $this->failure_codes() );
	}

	public function test_signature_is_hmac_sha256_of_exact_body(): void {
		\AI_Site_Connector_Audit_Webhook::deliver( 7 );
		$args = $this->posts[0][1];
		$this->assertSame( 'sha256=' . hash_hmac( 'sha256', $args['body'], 'TEST_FAKE_SECRET' ), $args['headers']['X-AISC-Signature'] );
	}

	public function test_internal_url_is_refused_before_any_request(): void {
		$this->options['ai_site_connector_webhook_url'] = 'http://169.254.169.254/latest/meta-data/';
		\AI_Site_Connector_Audit_Webhook::deliver( 7 );
		$this->assertSame( array(), $this->posts );
		$this->assertSame( array( 'url_guard_asc_url_internal' ), $this->failure_codes() );
	}

	private function mock_option_writes() {
		$self = $this;
		WP_Mock::userFunction(
			'update_option',
			array(
				'return' => function ( $name, $value ) use ( $self ) {
					$self->set_option( $name, $value );
					return true;
				},
			)
		);
		WP_Mock::userFunction(
			'delete_option',
			array(
				'return' => function ( $name ) use ( $self ) {
					$self->set_option( $name, null );
					return true;
				},
			)
		);
	}

	public function set_option( $name, $value ) {
		if ( 'ai_site_connector_webhook_queue' === $name ) {
			$this->events[] = 'write';
		}
		if ( null === $value ) {
			unset( $this->options[ $name ] );
		} else {
			$this->options[ $name ] = $value;
		}
	}

	public function test_blank_secret_field_keeps_stored_secret(): void {
		$this->assertSame( 'kept', \AI_Site_Connector_Audit_Webhook::apply_posted_secret( '', false ) );
		$this->assertSame( 'TEST_FAKE_SECRET', $this->options['ai_site_connector_webhook_secret'] );
	}

	public function test_new_secret_replaces_and_clear_removes(): void {
		$this->assertSame( 'updated', \AI_Site_Connector_Audit_Webhook::apply_posted_secret( 'TEST_FAKE_NEW', false ) );
		$this->assertSame( 'TEST_FAKE_NEW', $this->options['ai_site_connector_webhook_secret'] );
		$this->assertSame( 'cleared', \AI_Site_Connector_Audit_Webhook::apply_posted_secret( 'ignored', true ) );
		$this->assertArrayNotHasKey( 'ai_site_connector_webhook_secret', $this->options );
	}

	public function test_field_state_never_exposes_the_secret(): void {
		$state = \AI_Site_Connector_Audit_Webhook::secret_field_state();
		$this->assertSame( array( 'source' => 'option', 'has_secret' => true, 'editable' => true, 'weak' => true ), $state );
		$this->assertStringNotContainsString( 'TEST_FAKE_SECRET', var_export( $state, true ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_constant_secret_is_locked_and_never_copied_to_db(): void {
		define( 'AI_SITE_CONNECTOR_WEBHOOK_SECRET', 'TEST_FAKE_CONSTANT' );

		$state = \AI_Site_Connector_Audit_Webhook::secret_field_state();
		$this->assertSame( array( 'source' => 'constant', 'has_secret' => true, 'editable' => false, 'weak' => true ), $state );

		// Saving the form must never persist the posted (or constant) value.
		$this->assertSame( 'constant', \AI_Site_Connector_Audit_Webhook::apply_posted_secret( 'TEST_FAKE_CONSTANT', false ) );
		$this->assertSame( 'TEST_FAKE_SECRET', $this->options['ai_site_connector_webhook_secret'] );

		// A stored copy identical to the constant (leaked by older versions) is purged.
		$this->options['ai_site_connector_webhook_secret'] = 'TEST_FAKE_CONSTANT';
		\AI_Site_Connector_Audit_Webhook::apply_posted_secret( '', false );
		$this->assertArrayNotHasKey( 'ai_site_connector_webhook_secret', $this->options );

		// Delivery still signs with the constant.
		\AI_Site_Connector_Audit_Webhook::deliver( 7 );
		$args = $this->posts[0][1];
		$this->assertSame( 'sha256=' . hash_hmac( 'sha256', $args['body'], 'TEST_FAKE_CONSTANT' ), $args['headers']['X-AISC-Signature'] );
	}

	// --- PERF-05: batched queue -------------------------------------------

	private function queue() {
		return isset( $this->options['ai_site_connector_webhook_queue'] ) ? $this->options['ai_site_connector_webhook_queue'] : array();
	}

	private function cron( $hook ) {
		return isset( $GLOBALS['__asc_cron'][ $hook ] ) ? $GLOBALS['__asc_cron'][ $hook ] : array();
	}

	private function enqueue_three() {
		foreach ( array( 7, 8, 9 ) as $id ) {
			\AI_Site_Connector_Audit_Webhook::maybe_enqueue( $id, 'update_failed' );
		}
	}

	public function test_burst_of_rows_queues_ids_and_schedules_one_event(): void {
		$this->enqueue_three();
		\AI_Site_Connector_Audit_Webhook::maybe_enqueue( 8, 'update_failed' ); // duplicate ignored
		$this->assertSame( array( 7, 8, 9 ), array_column( $this->queue(), 'id' ) );
		$this->assertCount( 1, $this->cron( 'ai_site_connector_webhook_drain' ) );
		$this->assertSame( array(), $this->cron( 'ai_site_connector_webhook_deliver' ), 'no per-row events' );
		$this->assertSame( array(), $this->posts, 'enqueue never does network I/O' );
	}

	public function test_filtered_and_self_failure_events_are_not_queued(): void {
		\AI_Site_Connector_Audit_Webhook::maybe_enqueue( 7, 'webhook_delivery_failed' );
		\AI_Site_Connector_Audit_Webhook::maybe_enqueue( 8, 'post_viewed' );
		$this->options['ai_site_connector_webhook_event_filter'] = array( 'webhook_delivery_failed' );
		\AI_Site_Connector_Audit_Webhook::maybe_enqueue( 9, 'webhook_delivery_failed' );
		$this->assertSame( array(), $this->queue() );
		$this->assertSame( array(), $this->cron( 'ai_site_connector_webhook_drain' ) );
	}

	public function test_drain_delivers_batch_and_clears_queue(): void {
		$this->enqueue_three();
		$GLOBALS['__asc_cron'] = array();
		\AI_Site_Connector_Audit_Webhook::drain_queue();
		$this->assertCount( 3, $this->posts );
		foreach ( $this->posts as $post ) {
			$this->assertSame( 0, $post[1]['redirection'] );
		}
		$this->assertArrayNotHasKey( 'ai_site_connector_webhook_queue', $this->options );
		$this->assertSame( array(), $this->cron( 'ai_site_connector_webhook_drain' ) );
		$this->assertSame( array(), $this->failure_codes() );
	}

	public function test_transient_failure_backs_off_and_defers_rest_of_batch(): void {
		$this->enqueue_three();
		$GLOBALS['__asc_cron'] = array();
		$this->status          = 503;
		$before                = time();
		\AI_Site_Connector_Audit_Webhook::drain_queue();

		$this->assertCount( 1, $this->posts, 'a dead receiver costs one request per run' );
		$queue = $this->queue();
		$this->assertSame( array( 7, 8, 9 ), array_column( $queue, 'id' ) );
		$this->assertSame( 1, $queue[0]['attempts'] );
		$this->assertSame( 0, $queue[1]['attempts'], 'deferred rows keep their attempt count' );
		$this->assertGreaterThanOrEqual( $before + 60, $queue[0]['next'] );
		$this->assertSame( array(), $this->failure_codes(), 'no failure row until retries are exhausted' );
		$this->assertCount( 1, $this->cron( 'ai_site_connector_webhook_drain' ) );
		$this->assertGreaterThanOrEqual( $before + 60, $this->cron( 'ai_site_connector_webhook_drain' )[0][0] );
	}

	public function test_gives_up_after_max_attempts_with_failure_row(): void {
		$this->options['ai_site_connector_webhook_queue'] = array(
			array( 'id' => 7, 'attempts' => \AI_Site_Connector_Audit_Webhook::MAX_ATTEMPTS - 1, 'next' => 0 ),
		);
		$this->status = 0; // WP_Error.
		\AI_Site_Connector_Audit_Webhook::drain_queue();
		$this->assertSame( array( 'wp_error' ), $this->failure_codes() );
		$this->assertArrayNotHasKey( 'ai_site_connector_webhook_queue', $this->options );
	}

	public function test_permanent_failure_is_logged_once_and_dropped(): void {
		\AI_Site_Connector_Audit_Webhook::maybe_enqueue( 7, 'update_failed' );
		$this->status = 404;
		\AI_Site_Connector_Audit_Webhook::drain_queue();
		$this->assertSame( array( 'http_404' ), $this->failure_codes() );
		$this->assertArrayNotHasKey( 'ai_site_connector_webhook_queue', $this->options );
	}

	public function test_drain_refuses_internal_url_without_request(): void {
		$this->enqueue_three();
		$this->options['ai_site_connector_webhook_url'] = 'http://127.0.0.1/hook';
		\AI_Site_Connector_Audit_Webhook::drain_queue();
		$this->assertSame( array(), $this->posts );
		$this->assertSame( array( 'url_guard_asc_url_internal' ), $this->failure_codes() );
		$this->assertArrayNotHasKey( 'ai_site_connector_webhook_queue', $this->options );
	}

	public function test_not_yet_due_rows_are_left_alone(): void {
		$future = time() + 600;
		$this->options['ai_site_connector_webhook_queue'] = array(
			array( 'id' => 7, 'attempts' => 1, 'next' => $future ),
		);
		\AI_Site_Connector_Audit_Webhook::drain_queue();
		$this->assertSame( array(), $this->posts );
		$this->assertSame( 1, $this->queue()[0]['attempts'] );
		$this->assertSame( $future, $this->cron( 'ai_site_connector_webhook_drain' )[0][0] );
	}

	public function test_retry_delay_is_exponential_and_capped(): void {
		$this->assertSame( 60, \AI_Site_Connector_Audit_Webhook::retry_delay( 1 ) );
		$this->assertSame( 120, \AI_Site_Connector_Audit_Webhook::retry_delay( 2 ) );
		$this->assertSame( 240, \AI_Site_Connector_Audit_Webhook::retry_delay( 3 ) );
		$this->assertSame( 3600, \AI_Site_Connector_Audit_Webhook::retry_delay( 20 ) );
	}

	// --- SEC2-05: chat payloads carry audit text inert --------------------

	private function hostile_row() {
		$row          = $this->row( 7 );
		$row->action  = 'route_scope_denied';
		$row->message = 'Scope denied: route=/x <!channel> <https://evil.example.org|re-login> [re-login](https://evil.example.org) @everyone & more';
		return $row;
	}

	public function test_slack_payload_escapes_control_sequences(): void {
		$this->options['ai_site_connector_webhook_format'] = 'slack';
		\AI_Site_Connector_Audit_Log::$rows[7]            = $this->hostile_row();
		\AI_Site_Connector_Audit_Webhook::deliver( 7 );
		$body = json_decode( $this->posts[0][1]['body'], true );
		$all  = $body['text'] . $body['attachments'][0]['fallback'] . implode( '', array_column( $body['attachments'][0]['fields'], 'value' ) );
		$this->assertStringNotContainsString( '<', $all );
		$this->assertStringNotContainsString( '>', $all );
		$this->assertStringContainsString( '&lt;!channel&gt;', $body['text'] );
		$this->assertStringContainsString( '&lt;https://evil.example.org|re-login&gt;', $body['attachments'][0]['fields'][4]['value'] );
		$this->assertStringContainsString( '&amp; more', $body['text'] );
	}

	public function test_discord_payload_disables_mentions_and_masked_links(): void {
		$this->options['ai_site_connector_webhook_format'] = 'discord';
		\AI_Site_Connector_Audit_Log::$rows[7]            = $this->hostile_row();
		\AI_Site_Connector_Audit_Webhook::deliver( 7 );
		$body = json_decode( $this->posts[0][1]['body'], true );
		$this->assertSame( array( 'parse' => array() ), $body['allowed_mentions'] );
		$this->assertStringNotContainsString( '[re-login](', $body['content'] );
		$this->assertStringContainsString( '\\[re-login\\]\\(https\\://evil.example.org\\)', $body['content'] );
		$this->assertStringContainsString( '\\@everyone', $body['content'] );
	}

	public function test_generic_payload_keeps_raw_text(): void {
		\AI_Site_Connector_Audit_Log::$rows[7] = $this->hostile_row();
		\AI_Site_Connector_Audit_Webhook::deliver( 7 );
		$body = json_decode( $this->posts[0][1]['body'], true );
		$this->assertSame( $this->hostile_row()->message, $body['row']['message'], 'generic JSON is data, not chat markup' );
	}

	// --- SEC2-06: secret stored verbatim ----------------------------------

	public function test_posted_secret_is_kept_byte_for_byte(): void {
		$pad = str_repeat( 'x', 32 ); // R5SEC-13 minimum length.
		foreach ( array( 'TEST_FAKE_%41%zz', 'TEST<FAKE>key', 'TEST  FAKE  KEY', ' TEST_FAKE ', 'TEST_FAKE\\slash"quote\'' ) as $short ) {
			$secret = $short . $pad;
			$this->assertSame( $secret, \AI_Site_Connector_Audit_Webhook::normalize_posted_secret( $secret ) );
			\AI_Site_Connector_Audit_Webhook::apply_posted_secret( \AI_Site_Connector_Audit_Webhook::normalize_posted_secret( $secret ), false );
			$this->assertSame( $secret, $this->options['ai_site_connector_webhook_secret'] );
		}
	}

	public function test_posted_secret_with_control_characters_is_rejected(): void {
		foreach ( array( "TEST_FAKE\n", "TEST\tFAKE", "TEST\x00FAKE", "TEST\x7FFAKE" ) as $secret ) {
			$this->assertInstanceOf( \WP_Error::class, \AI_Site_Connector_Audit_Webhook::normalize_posted_secret( $secret ) );
		}
		$this->assertInstanceOf( \WP_Error::class, \AI_Site_Connector_Audit_Webhook::normalize_posted_secret( str_repeat( 'a', 1025 ) ) );
		$this->assertSame( '', \AI_Site_Connector_Audit_Webhook::normalize_posted_secret( array( 'x' ) ) );
	}

	// --- R5SEC-13: minimum secret length ----------------------------------

	public function test_posted_secret_shorter_than_minimum_is_rejected(): void {
		$min = \AI_Site_Connector_Audit_Webhook::SECRET_MIN_LENGTH;
		$this->assertSame( 32, $min );
		foreach ( array( 'x', 'TEST_FAKE_SECRET', str_repeat( 'x', $min - 1 ) ) as $short ) {
			$error = \AI_Site_Connector_Audit_Webhook::normalize_posted_secret( $short );
			$this->assertInstanceOf( \WP_Error::class, $error, strlen( $short ) . '-byte secret accepted' );
			$this->assertSame( 'asc_webhook_secret_invalid', $error->get_error_code() );
		}
		$ok = str_repeat( 'x', $min );
		$this->assertSame( $ok, \AI_Site_Connector_Audit_Webhook::normalize_posted_secret( $ok ) );
		// Length is counted in bytes: 11 three-byte characters = 33 bytes.
		$multibyte = str_repeat( "\u{2603}", 11 );
		$this->assertSame( $multibyte, \AI_Site_Connector_Audit_Webhook::normalize_posted_secret( $multibyte ) );
	}

	public function test_blank_posted_secret_still_means_keep(): void {
		$this->assertSame( '', \AI_Site_Connector_Audit_Webhook::normalize_posted_secret( '' ) );
		$this->assertSame( 'kept', \AI_Site_Connector_Audit_Webhook::apply_posted_secret( '', false ) );
		$this->assertSame( 'TEST_FAKE_SECRET', $this->options['ai_site_connector_webhook_secret'] );
	}

	public function test_existing_short_secret_still_signs_and_is_flagged_weak(): void {
		// The fixture secret is 16 bytes: grandfathered, so deliveries keep their signature.
		\AI_Site_Connector_Audit_Webhook::deliver( 7 );
		$this->assertArrayHasKey( 'X-AISC-Signature-V2', $this->posts[0][1]['headers'] );
		$this->assertTrue( \AI_Site_Connector_Audit_Webhook::secret_field_state()['weak'] );

		$this->options['ai_site_connector_webhook_secret'] = str_repeat( 'x', 32 );
		$this->assertFalse( \AI_Site_Connector_Audit_Webhook::secret_field_state()['weak'] );

		unset( $this->options['ai_site_connector_webhook_secret'] );
		$this->assertFalse( \AI_Site_Connector_Audit_Webhook::secret_field_state()['weak'], 'no secret is not a weak secret' );
	}

	public function test_audit_card_offers_generate_button_and_weak_warning(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-admin-audit.php' );
		$this->assertStringContainsString( 'data-asc-generate-secret="webhook_secret"', $src );
		$this->assertStringContainsString( "if ( \$secret['weak'] )", $src );
		// HTML minlength counts UTF-16 units, not bytes: the server check is the only limit.
		$this->assertStringNotContainsString( 'minlength', $src );
		$js = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/admin.js' );
		$this->assertStringContainsString( '[data-asc-generate-secret]', $js );
		$this->assertStringContainsString( 'crypto.getRandomValues', $js );
		$this->assertStringContainsString( 'randomSecret(64)', $js );
		$this->assertStringNotContainsString( 'Math.random', $js, 'secrets must come from Web Crypto' );
	}

	// --- SEC2-07: the test button always delivers -------------------------

	// --- R57UX-01: unticking every event forwards nothing -----------------

	public function test_empty_saved_filter_forwards_only_the_test_event(): void {
		$this->options['ai_site_connector_webhook_event_filter'] = array();
		foreach ( array( 'update_failed', 'content_published', 'mcp_tool_called' ) as $i => $action ) {
			\AI_Site_Connector_Audit_Webhook::maybe_enqueue( 10 + $i, $action );
		}
		$this->assertSame( array(), $this->queue(), 'an empty selection must not mean all events' );
		\AI_Site_Connector_Audit_Webhook::maybe_enqueue( 20, 'webhook_test_event' );
		$this->assertSame( array( 20 ), array_column( $this->queue(), 'id' ) );
	}

	public function test_test_event_bypasses_the_event_filter(): void {
		// No filter option stored: the default "critical events" list applies.
		$this->assertNotContains( 'webhook_test_event', \AI_Site_Connector_Audit_Webhook::default_filter_list() );
		\AI_Site_Connector_Audit_Webhook::maybe_enqueue( 7, 'webhook_test_event' );
		$this->options['ai_site_connector_webhook_event_filter'] = array( 'update_failed' );
		\AI_Site_Connector_Audit_Webhook::maybe_enqueue( 8, 'webhook_test_event' );
		$this->assertSame( array( 7, 8 ), array_column( $this->queue(), 'id' ) );
		$this->assertCount( 1, $this->cron( 'ai_site_connector_webhook_drain' ) );
	}

	// --- R15-01: credential-management refusals are forwarded by default ---

	public function test_credential_change_refusals_are_forwarded_by_default(): void {
		$defaults = \AI_Site_Connector_Audit_Webhook::default_filter_list();
		$this->assertContains( 'application_password_management_refused', $defaults );
		$this->assertContains( 'application_password_rotation_refused', $defaults );
		// No filter option stored: both rows reach the queue.
		\AI_Site_Connector_Audit_Webhook::maybe_enqueue( 11, 'application_password_management_refused' );
		\AI_Site_Connector_Audit_Webhook::maybe_enqueue( 12, 'application_password_rotation_refused' );
		$this->assertSame( array( 11, 12 ), array_column( $this->queue(), 'id' ) );
	}

	// --- SEC2-08: queue writes are serialized -----------------------------

	/**
	 * Install a fake $wpdb whose GET_LOCK answers come from $answers
	 * (keyed 'queue' / 'drain'); every lock call is logged in $this->events.
	 */
	private function fake_locks( array $answers = array() ) {
		$self            = $this;
		$GLOBALS['wpdb'] = new class( $self, $answers ) {
			public $prefix = 'wp_';
			private $test;
			private $answers;
			public function __construct( $test, $answers ) {
				$this->test    = $test;
				$this->answers = $answers;
			}
			public function prepare( $query, ...$args ) {
				return array( $query, $args );
			}
			public function get_var( $prepared ) {
				list( $query, $args ) = $prepared;
				$which                = false !== strpos( $args[0], '_queue_' ) ? 'queue' : 'drain';
				if ( 0 === strpos( $query, 'SELECT GET_LOCK' ) ) {
					$this->test->events[] = 'lock:' . $which;
					return isset( $this->answers[ $which ] ) ? $this->answers[ $which ] : '1';
				}
				$this->test->events[] = 'unlock:' . $which;
				return '1';
			}
		};
	}

	public function test_enqueue_reads_and_writes_the_queue_under_the_lock(): void {
		$this->fake_locks();
		\AI_Site_Connector_Audit_Webhook::maybe_enqueue( 7, 'update_failed' );
		$this->assertSame( array( 'lock:queue', 'read', 'write', 'unlock:queue' ), $this->events );
	}

	public function test_drain_merges_under_the_lock_but_sends_without_it(): void {
		$this->options['ai_site_connector_webhook_queue'] = array( array( 'id' => 7, 'attempts' => 0, 'next' => 0 ) );
		$this->fake_locks();
		$self          = $this;
		$in_send       = array();
		$this->on_send = function () use ( $self, &$in_send ) {
			$in_send = $self->events;
			// Another request queues row 9 while the HTTP call is in flight.
			$self->options['ai_site_connector_webhook_queue'][] = array( 'id' => 9, 'attempts' => 0, 'next' => 0 );
		};
		\AI_Site_Connector_Audit_Webhook::drain_queue();
		$this->assertSame( array( 'lock:drain', 'read' ), $in_send, 'queue lock must not be held across HTTP' );
		$tail = array_slice( $this->events, 2 );
		$this->assertSame( array( 'lock:queue', 'read', 'write', 'unlock:queue' ), array_slice( $tail, 0, 4 ) );
		$this->assertSame( 'unlock:drain', end( $this->events ) );
		$this->assertSame( array( 9 ), array_column( $this->queue(), 'id' ), 'row queued during send survived' );
	}

	public function test_concurrent_drain_backs_off_without_sending(): void {
		$this->enqueue_three();
		$this->fake_locks( array( 'drain' => '0' ) );
		$this->events = array();
		\AI_Site_Connector_Audit_Webhook::drain_queue();
		$this->assertSame( array(), $this->posts );
		$this->assertSame( array( 'lock:drain' ), $this->events );
		$this->assertSame( array( 7, 8, 9 ), array_column( $this->queue(), 'id' ) );
	}
	// --- SEC-27: replay-resistant signature -------------------------------

	public function test_delivery_signs_timestamp_nonce_and_body(): void {
		$before = time();
		\AI_Site_Connector_Audit_Webhook::deliver( 7 );
		$h = $this->posts[0][1]['headers'];
		$this->assertGreaterThanOrEqual( $before, (int) $h['X-AISC-Timestamp'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $h['X-AISC-Nonce'] );
		$expected = 'sha256=' . hash_hmac( 'sha256', $h['X-AISC-Timestamp'] . '.' . $h['X-AISC-Nonce'] . '.' . $this->posts[0][1]['body'], 'TEST_FAKE_SECRET' );
		$this->assertSame( $expected, $h['X-AISC-Signature-V2'] );
		// Legacy body-only header still present for existing receivers.
		$this->assertSame( 'sha256=' . hash_hmac( 'sha256', $this->posts[0][1]['body'], 'TEST_FAKE_SECRET' ), $h['X-AISC-Signature'] );
	}

	public function test_each_delivery_gets_a_fresh_nonce(): void {
		$this->enqueue_three();
		\AI_Site_Connector_Audit_Webhook::drain_queue();
		$nonces = array_map(
			function ( $post ) {
				return $post[1]['headers']['X-AISC-Nonce'];
			},
			$this->posts
		);
		$this->assertCount( 3, array_unique( $nonces ) );
	}

	public function test_no_signature_headers_without_secret(): void {
		unset( $this->options['ai_site_connector_webhook_secret'] );
		\AI_Site_Connector_Audit_Webhook::deliver( 7 );
		$h = $this->posts[0][1]['headers'];
		$this->assertArrayNotHasKey( 'X-AISC-Signature', $h );
		$this->assertArrayNotHasKey( 'X-AISC-Signature-V2', $h );
	}

	// --- R5SEC-12: v2-only signature ------------------------------------

	public function test_both_signatures_are_sent_by_default(): void {
		\AI_Site_Connector_Audit_Webhook::deliver( 7 );
		$h = $this->posts[0][1]['headers'];
		$this->assertArrayHasKey( 'X-AISC-Signature', $h );
		$this->assertArrayHasKey( 'X-AISC-Signature-V2', $h );
		$this->assertFalse( \AI_Site_Connector_Audit_Webhook::v2_only() );
	}

	public function test_v2_only_option_drops_the_replayable_v1_header(): void {
		$this->options['ai_site_connector_webhook_v2_only'] = '1';
		\AI_Site_Connector_Audit_Webhook::deliver( 7 );
		$args = $this->posts[0][1];
		$h    = $args['headers'];
		$this->assertArrayNotHasKey( 'X-AISC-Signature', $h );
		$this->assertSame(
			'sha256=' . hash_hmac( 'sha256', $h['X-AISC-Timestamp'] . '.' . $h['X-AISC-Nonce'] . '.' . $args['body'], 'TEST_FAKE_SECRET' ),
			$h['X-AISC-Signature-V2']
		);
	}

	public function test_signature_headers_can_omit_v1(): void {
		$h = \AI_Site_Connector_Audit_Webhook::signature_headers( '{}', 'TEST_FAKE_SECRET', 1000000, 'TEST_FAKE_NONCE', false );
		$this->assertSame( array( 'X-AISC-Timestamp', 'X-AISC-Nonce', 'X-AISC-Signature-V2' ), array_keys( $h ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_v2_only_constant_overrides_the_option(): void {
		define( 'AI_SITE_CONNECTOR_WEBHOOK_V2_ONLY', true );
		$this->options['ai_site_connector_webhook_v2_only'] = '0';
		$this->assertTrue( \AI_Site_Connector_Audit_Webhook::v2_only() );
		$this->assertTrue( \AI_Site_Connector_Audit_Webhook::v2_only_locked() );
		\AI_Site_Connector_Audit_Webhook::deliver( 7 );
		$this->assertArrayNotHasKey( 'X-AISC-Signature', $this->posts[0][1]['headers'] );
		$this->assertArrayHasKey( 'X-AISC-Signature-V2', $this->posts[0][1]['headers'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_v2_only_constant_false_keeps_v1_even_with_option_on(): void {
		define( 'AI_SITE_CONNECTOR_WEBHOOK_V2_ONLY', false );
		$this->options['ai_site_connector_webhook_v2_only'] = '1';
		$this->assertFalse( \AI_Site_Connector_Audit_Webhook::v2_only() );
		\AI_Site_Connector_Audit_Webhook::deliver( 7 );
		$this->assertArrayHasKey( 'X-AISC-Signature', $this->posts[0][1]['headers'] );
	}

	public function test_verify_signature_rejects_replay_tamper_and_stale(): void {
		$body = '{"row":{"id":7}}';
		$h    = \AI_Site_Connector_Audit_Webhook::signature_headers( $body, 'TEST_FAKE_SECRET', 1000000, 'TEST_FAKE_NONCE' );
		$ok   = function ( $b, $ts, $n, $sig, $now ) {
			return \AI_Site_Connector_Audit_Webhook::verify_signature( $b, $ts, $n, $sig, 'TEST_FAKE_SECRET', 300, $now );
		};
		$this->assertTrue( $ok( $body, $h['X-AISC-Timestamp'], $h['X-AISC-Nonce'], $h['X-AISC-Signature-V2'], 1000100 ) );
		$this->assertFalse( $ok( $body, $h['X-AISC-Timestamp'], $h['X-AISC-Nonce'], $h['X-AISC-Signature-V2'], 1000301 ), 'stale capture replayed later' );
		$this->assertFalse( $ok( $body, '1000200', $h['X-AISC-Nonce'], $h['X-AISC-Signature-V2'], 1000200 ), 'timestamp swapped' );
		$this->assertFalse( $ok( $body, $h['X-AISC-Timestamp'], 'TEST_OTHER_NONCE', $h['X-AISC-Signature-V2'], 1000100 ), 'nonce swapped' );
		$this->assertFalse( $ok( $body . ' ', $h['X-AISC-Timestamp'], $h['X-AISC-Nonce'], $h['X-AISC-Signature-V2'], 1000100 ), 'body tampered' );
		$this->assertFalse( $ok( $body, $h['X-AISC-Timestamp'], $h['X-AISC-Nonce'], $h['X-AISC-Signature'], 1000100 ), 'v1 signature accepted as v2' );
	}

	// --- SEC2-13: response cap, one DNS lookup per batch ------------------

	public function test_delivery_caps_response_size(): void {
		\AI_Site_Connector_Audit_Webhook::deliver( 7 );
		$this->assertSame( \AI_Site_Connector_Audit_Webhook::RESPONSE_MAX_BYTES, $this->posts[0][1]['limit_response_size'] );
		$this->assertLessThanOrEqual( 1048576, \AI_Site_Connector_Audit_Webhook::RESPONSE_MAX_BYTES );
	}

	public function test_drain_resolves_the_receiver_once_per_batch(): void {
		$this->options['ai_site_connector_webhook_url'] = 'https://hooks.example.org/hook';
		$lookups = 0;
		// Count real resolutions: every inspect() of a hostname ends here.
		$handle = \Patchwork\redefine(
			'AI_Site_Connector_Url_Guard::resolve_all',
			function () use ( &$lookups ) {
				++$lookups;
				return array( '93.184.216.34' );
			}
		);
		$this->enqueue_three();
		\AI_Site_Connector_Audit_Webhook::drain_queue();
		$this->assertSame( array(), $this->failure_codes() );
		$this->assertCount( 3, $this->posts );
		$this->assertArrayNotHasKey( 'ai_site_connector_webhook_queue', $this->options );
		$this->assertSame( 1, $lookups, 'one DNS lookup for a batch of three' );
		\Patchwork\restore( $handle );
	}

	// --- SEC2-26: chat / Datadog payload shapes ----------------------------

	private function body_for( $format ) {
		$this->options['ai_site_connector_webhook_format'] = $format;
		\AI_Site_Connector_Audit_Log::$rows[7]            = $this->hostile_row();
		\AI_Site_Connector_Audit_Webhook::deliver( 7 );
		return json_decode( end( $this->posts )[1]['body'], true );
	}

	public function test_slack_payload_shape(): void {
		$body = $this->body_for( 'slack' );
		$this->assertSame( array( 'text', 'attachments' ), array_keys( $body ) );
		$this->assertStringStartsWith( '[Example Site] route_scope_denied — failure: ', $body['text'] );
		$this->assertSame( $body['text'], $body['attachments'][0]['fallback'] );
		$this->assertSame( array( 'Action', 'Status', 'Tool', 'Site', 'Message' ), array_column( $body['attachments'][0]['fields'], 'title' ) );
		$this->assertSame( 'https://example.com', $body['attachments'][0]['fields'][3]['value'] );
	}

	public function test_slack_auto_detected_from_host(): void {
		$this->options['ai_site_connector_webhook_url'] = 'https://hooks.slack.com/services/TEST_FAKE';
		WP_Mock::userFunction(
			'apply_filters',
			array(
				'return' => function ( $tag, $value ) {
					return 'ai_site_connector_url_guard_allow_host' === $tag ? true : $value;
				},
			)
		);
		$body = $this->body_for( 'auto' );
		$this->assertArrayHasKey( 'attachments', $body );
	}

	public function test_discord_payload_shape_and_escaping(): void {
		$body = $this->body_for( 'discord' );
		$this->assertSame( array( 'content', 'allowed_mentions' ), array_keys( $body ) );
		$this->assertStringContainsString( '\\<!channel\\>', $body['content'] );
		$this->assertStringContainsString( 'route\\_scope\\_denied', $body['content'] );
		$this->assertSame( 'a\\*b\\_c\\~d\\`e\\|f\\#g', \AI_Site_Connector_Audit_Webhook::discord_escape( 'a*b_c~d`e|f#g' ) );
	}

	public function test_datadog_payload_shape(): void {
		$body = $this->body_for( 'datadog' );
		$this->assertSame( 'ai-site-connector', $body['ddsource'] );
		$this->assertSame( 'ai-site-connector', $body['service'] );
		$this->assertSame( 'env:wordpress,action:route_scope_denied,status:failure', $body['ddtags'] );
		$this->assertSame( 'example.com', $body['hostname'] );
		$this->assertSame( $this->hostile_row()->message, $body['message'], 'Datadog logs keep raw text' );
		$this->assertSame( 7, $body['meta']['row']['id'] );
		$this->assertSame( 'ai-site-connector', $body['meta']['plugin'] );
	}

	public function test_slack_escape_only_touches_control_characters(): void {
		$this->assertSame( 'a &amp;lt; b &lt;!here&gt; *bold* _x_', \AI_Site_Connector_Audit_Webhook::slack_escape( 'a &lt; b <!here> *bold* _x_' ) );
	}

	// --- FEAT-22: content-change events -----------------------------------

	private function post( $id, $status = 'publish', $type = 'post' ) {
		return (object) array(
			'ID'          => $id,
			'post_type'   => $type,
			'post_status' => $status,
			'post_title'  => 'TEST <b>Title</b>',
		);
	}

	private function as_ai( $is_ai ) {
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		if ( $is_ai ) {
			\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'TEST_FAKE_UUID', 'app_id' => 'ai-site-connector' ) );
		}
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => 1 ) );
		WP_Mock::userFunction( 'get_userdata', array( 'return' => false ) );
		WP_Mock::userFunction( 'wp_strip_all_tags', array( 'return' => function ( $s ) { return strip_tags( $s ); } ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags
	}

	private function published_rows() {
		return array_values(
			array_filter(
				\AI_Site_Connector_Audit_Log::$recorded,
				function ( $rec ) {
					return 'content_published' === $rec[0];
				}
			)
		);
	}

	public function test_ai_publish_is_audited_with_post_target(): void {
		$this->as_ai( true );
		\AI_Site_Connector_Audit_Webhook::on_transition_post_status( 'publish', 'draft', $this->post( 42 ) );
		$rows = $this->published_rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'post', $rows[0][1]['target_type'] );
		$this->assertSame( 42, $rows[0][1]['target_id'] );
		$this->assertSame( 'TEST Title', $rows[0][1]['summary'] );
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
	}

	public function test_non_ai_and_non_publish_transitions_are_ignored(): void {
		$this->as_ai( false );
		\AI_Site_Connector_Audit_Webhook::on_transition_post_status( 'publish', 'draft', $this->post( 42 ) );
		$this->as_ai( true );
		\AI_Site_Connector_Audit_Webhook::on_transition_post_status( 'publish', 'publish', $this->post( 42 ) );
		\AI_Site_Connector_Audit_Webhook::on_transition_post_status( 'draft', 'auto-draft', $this->post( 42 ) );
		\AI_Site_Connector_Audit_Webhook::on_transition_post_status( 'publish', 'draft', $this->post( 43, 'publish', 'revision' ) );
		$this->assertSame( array(), $this->published_rows() );
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
	}

	// --- R20SEC-03: AI-scheduled and private publications ---------------

	/**
	 * Post meta kept in $meta, so a test can follow the scheduled tag.
	 *
	 * @param array $meta Post id => value.
	 */
	private function mock_post_meta( array &$meta ): void {
		WP_Mock::userFunction( 'update_post_meta' )->andReturnUsing(
			static function ( $id, $key, $value ) use ( &$meta ) {
				\PHPUnit\Framework\Assert::assertSame( \AI_Site_Connector_Audit_Webhook::AI_SCHEDULED_META, $key );
				$meta[ $id ] = $value;
				return true;
			}
		);
		WP_Mock::userFunction( 'get_post_meta' )->andReturnUsing(
			static function ( $id, $key ) use ( &$meta ) {
				return \AI_Site_Connector_Audit_Webhook::AI_SCHEDULED_META === $key && isset( $meta[ $id ] ) ? $meta[ $id ] : '';
			}
		);
		WP_Mock::userFunction( 'delete_post_meta' )->andReturnUsing(
			static function ( $id, $key ) use ( &$meta ) {
				unset( $meta[ $id ] );
				return true;
			}
		);
	}

	public function test_ai_scheduled_post_is_audited_when_scheduled_and_when_cron_publishes_it(): void {
		$meta = array();
		$this->mock_post_meta( $meta );
		$post                = $this->post( 42, 'future' );
		$post->post_date_gmt = '2030-01-02 03:04:05';

		$this->as_ai( true );
		\AI_Site_Connector_Audit_Webhook::on_transition_post_status( 'future', 'draft', $post );
		$rows = $this->published_rows();
		$this->assertCount( 1, $rows, 'scheduling is audited' );
		$this->assertSame( 42, $rows[0][1]['target_id'] );
		$this->assertSame( 'future', $rows[0][1]['meta']['post_status'] );
		$this->assertSame( '2030-01-02 03:04:05', $rows[0][1]['meta']['scheduled_for'] );
		$this->assertSame( array( 42 => 1 ), $meta, 'the post is tagged' );

		// WP-Cron publishes it: no Application Password on that request.
		$this->as_ai( false );
		\AI_Site_Connector_Audit_Webhook::on_transition_post_status( 'publish', 'future', $this->post( 42 ) );
		$rows = $this->published_rows();
		$this->assertCount( 2, $rows, 'going live is audited' );
		$this->assertSame( 42, $rows[1][1]['target_id'] );
		$this->assertSame( 'publish', $rows[1][1]['meta']['post_status'] );
		$this->assertTrue( $rows[1][1]['meta']['scheduled_by_ai'] );
		$this->assertSame( array(), $meta, 'the tag is dropped once the post is live' );
	}

	public function test_scheduled_posts_not_from_ai_or_unscheduled_are_not_attributed(): void {
		$meta = array();
		$this->mock_post_meta( $meta );
		// A post a person scheduled.
		$this->as_ai( false );
		\AI_Site_Connector_Audit_Webhook::on_transition_post_status( 'future', 'draft', $this->post( 50, 'future' ) );
		\AI_Site_Connector_Audit_Webhook::on_transition_post_status( 'publish', 'future', $this->post( 50 ) );
		// An AI-scheduled post moved back to draft, then published by a person.
		$this->as_ai( true );
		\AI_Site_Connector_Audit_Webhook::on_transition_post_status( 'future', 'draft', $this->post( 51, 'future' ) );
		$this->as_ai( false );
		\AI_Site_Connector_Audit_Webhook::on_transition_post_status( 'draft', 'future', $this->post( 51, 'draft' ) );
		\AI_Site_Connector_Audit_Webhook::on_transition_post_status( 'future', 'draft', $this->post( 51, 'future' ) );
		\AI_Site_Connector_Audit_Webhook::on_transition_post_status( 'publish', 'future', $this->post( 51 ) );
		$this->assertSame( array( 51 ), array_column( array_column( $this->published_rows(), 1 ), 'target_id' ), 'only the AI scheduling row' );
		$this->assertSame( array(), $meta );
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
	}

	public function test_ai_edit_of_a_post_a_person_scheduled_is_tagged_once(): void {
		$meta = array();
		$this->mock_post_meta( $meta );
		// A person schedules the post and edits it: nothing recorded.
		$this->as_ai( false );
		\AI_Site_Connector_Audit_Webhook::on_transition_post_status( 'future', 'draft', $this->post( 70, 'future' ) );
		\AI_Site_Connector_Audit_Webhook::on_transition_post_status( 'future', 'future', $this->post( 70, 'future' ) );
		$this->assertSame( array(), $this->published_rows() );
		// An AI credential edits it twice while it is still scheduled.
		$this->as_ai( true );
		\AI_Site_Connector_Audit_Webhook::on_transition_post_status( 'future', 'future', $this->post( 70, 'future' ) );
		\AI_Site_Connector_Audit_Webhook::on_transition_post_status( 'future', 'future', $this->post( 70, 'future' ) );
		$this->assertCount( 1, $this->published_rows(), 'one row per scheduling, not per edit' );
		$this->assertSame( array( 70 => 1 ), $meta );
		// WP-Cron publishes it.
		$this->as_ai( false );
		\AI_Site_Connector_Audit_Webhook::on_transition_post_status( 'publish', 'future', $this->post( 70 ) );
		$rows = $this->published_rows();
		$this->assertCount( 2, $rows );
		$this->assertTrue( $rows[1][1]['meta']['scheduled_by_ai'] );
		$this->assertSame( array(), $meta );
	}

	public function test_ai_private_publish_is_audited_but_hiding_a_public_post_is_not(): void {
		$this->as_ai( true );
		\AI_Site_Connector_Audit_Webhook::on_transition_post_status( 'private', 'draft', $this->post( 60, 'private' ) );
		\AI_Site_Connector_Audit_Webhook::on_transition_post_status( 'private', 'publish', $this->post( 61, 'private' ) );
		\AI_Site_Connector_Audit_Webhook::on_transition_post_status( 'private', 'private', $this->post( 62, 'private' ) );
		$rows = $this->published_rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 60, $rows[0][1]['target_id'] );
		$this->assertSame( 'private', $rows[0][1]['meta']['post_status'] );
		$this->assertStringContainsString( 'privately', $rows[0][1]['message'] );
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
	}

	/**
	 * R22SEC-02 / R22QA-02: an OAuth Bearer AI client (Bearer header, no
	 * Application Password, an OAuth issuer configured) that publishes or
	 * schedules a post gets the same content_published rows and scheduled
	 * tag as an AI credential's Application Password.
	 */
	public function test_bearer_ai_publish_and_schedule_are_audited(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-discovery.php';
		$meta = array();
		$this->mock_post_meta( $meta );
		$this->as_ai( false );
		WP_Mock::passthruFunction( 'wp_unslash' );
		WP_Mock::onFilter( 'ai_site_connector_oauth_authorization_servers' )->with( array() )->reply( array( 'https://auth.example.test' ) );
		unset( $GLOBALS['wp_rest_auth_cookie'] );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer TEST_FAKE_TOKEN';
		try {
			\AI_Site_Connector_Audit_Webhook::on_transition_post_status( 'publish', 'draft', $this->post( 70 ) );
			\AI_Site_Connector_Audit_Webhook::on_transition_post_status( 'future', 'draft', $this->post( 71, 'future' ) );
		} finally {
			unset( $_SERVER['HTTP_AUTHORIZATION'] );
		}
		$rows = $this->published_rows();
		$this->assertCount( 2, $rows );
		$this->assertSame( 70, $rows[0][1]['target_id'] );
		$this->assertSame( 71, $rows[1][1]['target_id'] );
		$this->assertSame( 'future', $rows[1][1]['meta']['post_status'] );
		$this->assertSame( array( 71 => 1 ), $meta, 'the Bearer-scheduled post is tagged' );
	}

	public function test_bearer_header_without_an_oauth_issuer_is_not_audited(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-discovery.php';
		$this->as_ai( false );
		WP_Mock::passthruFunction( 'wp_unslash' );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer TEST_FAKE_TOKEN';
		try {
			\AI_Site_Connector_Audit_Webhook::on_transition_post_status( 'publish', 'draft', $this->post( 72 ) );
		} finally {
			unset( $_SERVER['HTTP_AUTHORIZATION'] );
		}
		$this->assertSame( array(), $this->published_rows() );
	}

	public function test_content_events_are_opt_in(): void {
		$this->assertSame( array(), array_intersect( \AI_Site_Connector_Audit_Webhook::content_event_list(), \AI_Site_Connector_Audit_Webhook::default_filter_list() ) );
		\AI_Site_Connector_Audit_Webhook::maybe_enqueue( 7, 'content_published' );
		$this->assertSame( array(), $this->queue(), 'not forwarded under the default filter' );
		$this->options['ai_site_connector_webhook_event_filter'] = array( 'content_published' );
		\AI_Site_Connector_Audit_Webhook::maybe_enqueue( 7, 'content_published' );
		$this->assertSame( array( 7 ), array_column( $this->queue(), 'id' ) );
	}

	public function test_content_row_payload_carries_post_details(): void {
		$row                                = $this->row( 7 );
		$row->action                        = 'content_rolled_back';
		$row->target_type                   = 'post';
		$row->target_id                     = 42;
		\AI_Site_Connector_Audit_Log::$rows[7] = $row;
		WP_Mock::userFunction( 'get_post', array( 'return' => $this->post( 42 ) ) );
		WP_Mock::userFunction( 'get_permalink', array( 'return' => 'https://example.com/?p=42' ) );
		\AI_Site_Connector_Audit_Webhook::deliver( 7 );
		$body = json_decode( $this->posts[0][1]['body'], true );
		$this->assertSame( 'post', $body['row']['target_type'] );
		$this->assertSame( 42, $body['row']['target_id'] );
		$this->assertSame(
			array( 'id' => 42, 'type' => 'post', 'status' => 'publish', 'title' => 'TEST <b>Title</b>', 'url' => 'https://example.com/?p=42' ),
			$body['post']
		);

		$this->options['ai_site_connector_webhook_format'] = 'slack';
		\AI_Site_Connector_Audit_Webhook::deliver( 7 );
		$slack = json_decode( $this->posts[1][1]['body'], true );
		$this->assertSame( array( 'title' => 'Post', 'value' => 'https://example.com/?p=42' ), end( $slack['attachments'][0]['fields'] ) );
	}

	public function test_audit_rows_without_post_target_have_no_post_block(): void {
		\AI_Site_Connector_Audit_Webhook::deliver( 7 );
		$body = json_decode( $this->posts[0][1]['body'], true );
		$this->assertArrayNotHasKey( 'post', $body );
		$this->assertSame( '', $body['row']['target_type'] );
	}

	public function test_non_content_rows_never_resolve_their_target_post(): void {
		// R5SEC-10: a refused MCP call may name a private post the caller
		// cannot read; its title and permalink must not reach the receiver.
		foreach ( array( 'mcp_tool_denied', 'mcp_tool_error', 'mcp_tool_called' ) as $i => $action ) {
			$row              = $this->row( 7 );
			$row->action      = $action;
			$row->target_type = 'post';
			$row->target_id   = 42;
			\AI_Site_Connector_Audit_Log::$rows[7] = $row;
			\AI_Site_Connector_Audit_Webhook::deliver( 7 );
			$body = json_decode( $this->posts[ $i ][1]['body'], true );
			$this->assertArrayNotHasKey( 'post', $body, $action );
		}
		$this->assertCount( 3, $this->posts );
	}

	// R5UX-09: delivery health for the admin webhook card.

	public function test_health_is_empty_before_any_delivery(): void {
		$this->enqueue_three();
		$this->assertSame(
			array(
				'queue_depth'          => 3,
				'last_success'         => 0,
				'last_failure'         => 0,
				'last_failure_message' => '',
				'last_outcome'         => '',
			),
			\AI_Site_Connector_Audit_Webhook::delivery_health()
		);
	}

	public function test_successful_drain_records_last_success(): void {
		$this->enqueue_three();
		$before = time();
		\AI_Site_Connector_Audit_Webhook::drain_queue();
		$health = \AI_Site_Connector_Audit_Webhook::delivery_health();
		$this->assertSame( 0, $health['queue_depth'] );
		$this->assertGreaterThanOrEqual( $before, $health['last_success'] );
		$this->assertSame( 0, $health['last_failure'] );
	}

	public function test_transient_failure_shows_on_the_card_before_retries_run_out(): void {
		$this->enqueue_three();
		$this->status = 503;
		$before       = time();
		\AI_Site_Connector_Audit_Webhook::drain_queue();
		$health = \AI_Site_Connector_Audit_Webhook::delivery_health();
		$this->assertSame( array(), $this->failure_codes(), 'still no audit row' );
		$this->assertSame( 3, $health['queue_depth'] );
		$this->assertSame( 0, $health['last_success'] );
		$this->assertGreaterThanOrEqual( $before, $health['last_failure'] );
		$this->assertSame( 'Delivery to 93.184.216.34 failed (http_503).', $health['last_failure_message'] );
	}

	public function test_permanent_failure_records_failure_message(): void {
		\AI_Site_Connector_Audit_Webhook::maybe_enqueue( 7, 'update_failed' );
		$this->status = 301;
		\AI_Site_Connector_Audit_Webhook::drain_queue();
		$health = \AI_Site_Connector_Audit_Webhook::delivery_health();
		$this->assertSame( 'Delivery to 93.184.216.34 failed (http_301). redirect not followed', $health['last_failure_message'] );
		$this->assertGreaterThan( 0, $health['last_failure'] );
	}

	public function test_success_after_failure_keeps_failure_details(): void {
		$this->options['ai_site_connector_webhook_health'] = array(
			'receiver'     => md5( self::URL ),
			'last_failure' => time(),
			'last_outcome' => 'failure',
			'failure_host' => 'example',
			'failure_code' => 'http_500',
		);
		\AI_Site_Connector_Audit_Webhook::maybe_enqueue( 7, 'update_failed' );
		\AI_Site_Connector_Audit_Webhook::drain_queue();
		$health = \AI_Site_Connector_Audit_Webhook::delivery_health();
		$this->assertSame( 'Delivery to example failed (http_500).', $health['last_failure_message'] );
		$this->assertGreaterThanOrEqual( $health['last_failure'], $health['last_success'] );
		$this->assertSame( 'success', $health['last_outcome'], 'a success in the same second as a failure still wins' );
	}

	public function test_failure_message_is_capped(): void {
		$this->options['ai_site_connector_webhook_url'] = 'http://127.0.0.1/hook';
		\AI_Site_Connector_Audit_Webhook::deliver( 7 );
		$health = \AI_Site_Connector_Audit_Webhook::delivery_health();
		$this->assertStringStartsWith( 'Delivery to 127.0.0.1 failed (url_guard_', $health['last_failure_message'] );
		$this->assertSame( 'failure', $health['last_outcome'] );
		$this->assertLessThanOrEqual( \AI_Site_Connector_Audit_Webhook::HEALTH_MESSAGE_MAX, strlen( $this->options['ai_site_connector_webhook_health']['failure_detail'] ) );
	}

	public function test_utf8_cut_never_splits_a_character(): void {
		$cut = \AI_Site_Connector_Audit_Webhook::utf8_cut( str_repeat( "\u{754C}", 100 ), 200 );
		$this->assertSame( 1, preg_match( '//u', $cut ) );
		$this->assertSame( 198, strlen( $cut ) );
		$this->assertSame( 'short', \AI_Site_Connector_Audit_Webhook::utf8_cut( 'short', 200 ) );
	}

	public function test_health_from_another_receiver_is_ignored(): void {
		$this->options['ai_site_connector_webhook_health'] = array(
			'receiver'     => md5( 'https://old.example/hook' ),
			'last_success' => time(),
			'last_outcome' => 'success',
		);
		$health = \AI_Site_Connector_Audit_Webhook::delivery_health();
		$this->assertSame( 0, $health['last_success'] );
		$this->assertSame( '', $health['last_outcome'] );
	}

	public function test_stale_drain_result_does_not_mark_new_receiver_healthy(): void {
		\AI_Site_Connector_Audit_Webhook::maybe_enqueue( 7, 'update_failed' );
		$self          = $this;
		$this->on_send = static function () use ( $self ) {
			// An admin saves a new receiver URL while the old one is answering.
			$self->options['ai_site_connector_webhook_url'] = 'https://93.184.216.35/new';
		};
		\AI_Site_Connector_Audit_Webhook::drain_queue();
		$health = \AI_Site_Connector_Audit_Webhook::delivery_health();
		$this->assertSame( 0, $health['last_success'] );
		$this->assertSame( '', $health['last_outcome'] );
	}

	public function test_corrupt_health_option_reads_as_empty(): void {
		$this->options['ai_site_connector_webhook_health'] = 'garbage';
		$health = \AI_Site_Connector_Audit_Webhook::delivery_health();
		$this->assertSame( 0, $health['last_success'] );
		$this->assertSame( '', $health['last_failure_message'] );
	}

	// --- R5SEC-14: overflow evicts routine rows before alerts ----------------

	/**
	 * A full queue: $alerts alert entries (ids 1..) followed by routine
	 * entries up to QUEUE_MAX.
	 */
	private function fill_queue( $alerts ) {
		$queue = array();
		for ( $id = 1; $id <= \AI_Site_Connector_Audit_Webhook::QUEUE_MAX; $id++ ) {
			$queue[] = array( 'id' => $id, 'attempts' => 0, 'next' => 0, 'p' => $id <= $alerts ? 1 : 0 );
		}
		$this->options['ai_site_connector_webhook_queue']        = $queue;
		$this->options['ai_site_connector_webhook_event_filter'] = array( 'content_published', 'content_updated', 'mcp_tool_called', 'application_password_revoked', 'route_scope_denied', 'webhook_queue_overflow' );
	}

	private function overflow_rows() {
		return array_values(
			array_filter(
				\AI_Site_Connector_Audit_Log::$recorded,
				function ( $rec ) {
					return 'webhook_queue_overflow' === $rec[0];
				}
			)
		);
	}

	public function test_overflow_evicts_oldest_routine_row_not_the_older_alert(): void {
		$this->fill_queue( 1 );
		\AI_Site_Connector_Audit_Webhook::maybe_enqueue( 9001, 'content_published' );
		$ids = array_column( $this->queue(), 'id' );
		$this->assertCount( \AI_Site_Connector_Audit_Webhook::QUEUE_MAX, $ids );
		$this->assertSame( 1, $ids[0], 'the oldest row is an alert and must survive' );
		$this->assertNotContains( 2, $ids, 'the oldest routine row is evicted instead' );
		$this->assertSame( 9001, end( $ids ) );
	}

	public function test_full_queue_of_alerts_drops_new_routine_row(): void {
		$this->fill_queue( \AI_Site_Connector_Audit_Webhook::QUEUE_MAX );
		\AI_Site_Connector_Audit_Webhook::maybe_enqueue( 9001, 'mcp_tool_called' );
		$ids = array_column( $this->queue(), 'id' );
		$this->assertSame( range( 1, \AI_Site_Connector_Audit_Webhook::QUEUE_MAX ), $ids );
		$this->assertSame( 0, $this->overflow_rows()[0][1]['meta']['dropped_alerts'] );
	}

	public function test_full_queue_of_alerts_evicts_oldest_alert_for_a_new_alert(): void {
		$this->fill_queue( \AI_Site_Connector_Audit_Webhook::QUEUE_MAX );
		\AI_Site_Connector_Audit_Webhook::maybe_enqueue( 9001, 'application_password_revoked' );
		$ids = array_column( $this->queue(), 'id' );
		$this->assertNotContains( 1, $ids );
		$this->assertSame( 9001, end( $ids ) );
		$this->assertSame( 1, $this->overflow_rows()[0][1]['meta']['dropped_alerts'] );
	}

	public function test_legacy_entries_without_priority_count_as_alerts(): void {
		$this->fill_queue( 0 );
		unset( $this->options['ai_site_connector_webhook_queue'][0]['p'] );
		\AI_Site_Connector_Audit_Webhook::maybe_enqueue( 9001, 'content_updated' );
		$ids = array_column( $this->queue(), 'id' );
		$this->assertSame( 1, $ids[0] );
		$this->assertNotContains( 2, $ids );
	}

	public function test_retry_keeps_the_entry_priority(): void {
		$this->options['ai_site_connector_webhook_queue'] = array( array( 'id' => 7, 'attempts' => 0, 'next' => 0, 'p' => 0 ) );
		$this->status = 503;
		\AI_Site_Connector_Audit_Webhook::drain_queue();
		$this->assertSame( 0, $this->queue()[0]['p'] );
	}

	public function test_overflow_records_one_rate_limited_audit_row(): void {
		$this->fill_queue( 0 );
		\AI_Site_Connector_Audit_Webhook::maybe_enqueue( 9001, 'content_updated' );
		\AI_Site_Connector_Audit_Webhook::maybe_enqueue( 9002, 'route_scope_denied' );
		$rows = $this->overflow_rows();
		$this->assertCount( 1, $rows, 'one overflow row per interval, not one per push' );
		$this->assertSame( 'failure', $rows[0][1]['status'] );
		$this->assertSame( array( 'queue_max' => \AI_Site_Connector_Audit_Webhook::QUEUE_MAX, 'dropped' => 1, 'dropped_alerts' => 0 ), $rows[0][1]['meta'] );
		$state = $this->options['ai_site_connector_webhook_overflow'];
		$this->assertSame( 1, $state['rows'], 'drops inside the interval are counted for the next row' );

		// Interval elapsed: the next overflow reports the carried-over drops too.
		$this->options['ai_site_connector_webhook_overflow']['last'] = time() - \AI_Site_Connector_Audit_Webhook::OVERFLOW_LOG_INTERVAL - 1;
		\AI_Site_Connector_Audit_Webhook::maybe_enqueue( 9003, 'content_updated' );
		$rows = $this->overflow_rows();
		$this->assertCount( 2, $rows );
		$this->assertSame( 2, $rows[1][1]['meta']['dropped'] );
		$this->assertSame( 0, $this->options['ai_site_connector_webhook_overflow']['rows'] );
	}

	public function test_overflow_notice_reentry_never_displaces_an_alert(): void {
		$this->fill_queue( \AI_Site_Connector_Audit_Webhook::QUEUE_MAX );
		// Simulate the real audit log: recording a row fires the enqueue hook.
		\AI_Site_Connector_Audit_Log::$on_record = function ( $action ) {
			static $next = 9500;
			\AI_Site_Connector_Audit_Webhook::maybe_enqueue( ++$next, $action );
		};
		try {
			\AI_Site_Connector_Audit_Webhook::maybe_enqueue( 9001, 'route_scope_denied' );
		} finally {
			\AI_Site_Connector_Audit_Log::$on_record = null;
		}
		$ids = array_column( $this->queue(), 'id' );
		$this->assertCount( \AI_Site_Connector_Audit_Webhook::QUEUE_MAX, $ids );
		$this->assertSame( 2, $ids[0], 'only one alert (for the new alert) was evicted' );
		$this->assertSame( 9001, end( $ids ) );
		$this->assertNotContains( 9501, $ids, 'the overflow notice was dropped, not an alert' );
		$this->assertCount( 1, $this->overflow_rows() );
		$this->assertSame( 1, $this->options['ai_site_connector_webhook_overflow']['rows'], 'the notice drop is counted for next time' );
	}

	public function test_alert_classification(): void {
		foreach ( array( 'route_scope_denied', 'application_password_revoked', 'update_failed', 'mcp_tool_denied', 'rate_limited', 'connection_pack_generated' ) as $action ) {
			$this->assertTrue( \AI_Site_Connector_Audit_Webhook::is_alert_action( $action ), $action );
		}
		foreach ( array( 'mcp_tool_called', 'content_published', 'cache_purged', 'webhook_test_event', 'webhook_queue_overflow' ) as $action ) {
			$this->assertFalse( \AI_Site_Connector_Audit_Webhook::is_alert_action( $action ), $action );
		}
	}
}
