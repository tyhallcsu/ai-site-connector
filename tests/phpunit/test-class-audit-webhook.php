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
	private $options = array();

	/** @var array Each wp_remote_request call: array( url, args ). */
	private $posts = array();

	/** @var int Status code the fake receiver answers with. */
	private $status = 200;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-url-guard.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-audit-webhook.php';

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
		WP_Mock::tearDown();
	}

	public function option( $name, $fallback ) {
		return array_key_exists( $name, $this->options ) ? $this->options[ $name ] : $fallback;
	}

	public function fake_post( $url, $args ) {
		$this->posts[] = array( $url, $args );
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
		$this->assertSame( array( 'source' => 'option', 'has_secret' => true, 'editable' => true ), $state );
		$this->assertStringNotContainsString( 'TEST_FAKE_SECRET', var_export( $state, true ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_constant_secret_is_locked_and_never_copied_to_db(): void {
		define( 'AI_SITE_CONNECTOR_WEBHOOK_SECRET', 'TEST_FAKE_CONSTANT' );

		$state = \AI_Site_Connector_Audit_Webhook::secret_field_state();
		$this->assertSame( array( 'source' => 'constant', 'has_secret' => true, 'editable' => false ), $state );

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
		$this->options['ai_site_connector_webhook_event_filter'] = array();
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
		foreach ( array( 'TEST_FAKE_%41%zz', 'TEST<FAKE>key', 'TEST  FAKE  KEY', ' TEST_FAKE ', 'TEST_FAKE\\slash"quote\'' ) as $secret ) {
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

	// --- SEC2-07: the test button always delivers -------------------------

	public function test_test_event_bypasses_the_event_filter(): void {
		// No filter option stored: the default "critical events" list applies.
		$this->assertNotContains( 'webhook_test_event', \AI_Site_Connector_Audit_Webhook::default_filter_list() );
		\AI_Site_Connector_Audit_Webhook::maybe_enqueue( 7, 'webhook_test_event' );
		$this->options['ai_site_connector_webhook_event_filter'] = array( 'update_failed' );
		\AI_Site_Connector_Audit_Webhook::maybe_enqueue( 8, 'webhook_test_event' );
		$this->assertSame( array( 7, 8 ), array_column( $this->queue(), 'id' ) );
		$this->assertCount( 1, $this->cron( 'ai_site_connector_webhook_drain' ) );
	}
}
