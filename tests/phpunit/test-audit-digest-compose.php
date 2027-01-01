<?php
/**
 * R47UX-01/02/03: the digest email body falls back to the summary,
 * translates every visible string and shows times in the site timezone.
 * R48QA-01/R48UX-01: the subject date uses the site timezone too.
 * R48UX-02: the 'older events' notice pluralises on the omitted count.
 * R62QA-01: the count line shows the real window, and a scheduled window
 * starts where the last one ended.
 * R59UX-03: pack download links are Credentials, restored posts are not REST.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class AuditDigestComposeTest extends TestCase {

	/** 2026-01-02 15:00:00 UTC, 08:00 in America/Denver. */
	private const WINDOW_END = 1767366000;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-admin-page.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-audit-digest.php';

		// Every translation call marks its output so untranslated text stands out.
		WP_Mock::userFunction( '__', array( 'return' => static function ( $s ) { return 'T:' . $s; } ) );
		WP_Mock::userFunction( 'esc_html__', array( 'return' => static function ( $s ) { return htmlspecialchars( 'T:' . $s, ENT_QUOTES ); } ) );
		WP_Mock::userFunction( 'get_bloginfo', array( 'return' => 'Demo Site' ) );
		WP_Mock::userFunction( 'wp_specialchars_decode', array( 'return' => static function ( $s ) { return (string) $s; } ) );
		WP_Mock::userFunction( 'wp_strip_all_tags', array( 'return' => static function ( $s ) { return strip_tags( (string) $s ); } ) );
		WP_Mock::userFunction( 'esc_url', array( 'return' => static function ( $s ) { return (string) $s; } ) );
		WP_Mock::userFunction( 'admin_url', array( 'return' => static function ( $p = '' ) { return 'https://example.test/wp-admin/' . $p; } ) );
		WP_Mock::userFunction( 'add_query_arg', array( 'return' => static function ( $args, $url ) { return $url . '?' . http_build_query( $args ); } ) );
		WP_Mock::userFunction( 'number_format_i18n', array( 'return' => static function ( $n ) { return (string) $n; } ) );
		WP_Mock::userFunction( 'wp_timezone_string', array( 'return' => 'America/Denver' ) );
		WP_Mock::userFunction(
			'get_option',
			array(
				'return' => static function ( $name, $default = false ) {
					$opts = array(
						'date_format' => 'Y-m-d',
						'time_format' => 'H:i',
						'admin_email' => 'ops@example.test',
					);
					return $opts[ $name ] ?? $default;
				},
			)
		);
		WP_Mock::userFunction(
			'wp_date',
			array(
				'return' => static function ( $format, $ts = null ) {
					// No timestamp means "now": return a fixed local date that
					// gmdate() can never produce, so a UTC subject date fails.
					if ( null === $ts ) {
						return 'LOCAL-' . $format;
					}
					return ( new \DateTimeImmutable( '@' . (int) $ts ) )->setTimezone( new \DateTimeZone( 'America/Denver' ) )->format( $format );
				},
			)
		);
	}

	protected function tearDown(): void {
		\AI_Site_Connector_Audit_Log::$since_rows = array();
		\AI_Site_Connector_Audit_Log::$recorded   = array();
		WP_Mock::tearDown();
	}

	private function compose( array $events, $is_test = false, $total = null, $window = null ) {
		$m = new \ReflectionMethod( \AI_Site_Connector_Audit_Digest::class, 'compose_email' );
		if ( PHP_VERSION_ID < 80100 ) {
			$m->setAccessible( true );
		}
		return $m->invoke( null, $events, self::WINDOW_END - ( null === $window ? 7 * DAY_IN_SECONDS : $window ), self::WINDOW_END, $is_test, null === $total ? count( $events ) : $total );
	}

	private function row( array $fields ) {
		return array_merge(
			array(
				'created_at' => '2026-01-02 03:04:05',
				'action'     => 'permissions_updated',
				'summary'    => '',
				'message'    => '',
			),
			$fields
		);
	}

	public function test_summary_only_rows_show_their_summary(): void {
		list( $html, $plain ) = $this->compose(
			array(
				$this->row( array( 'action' => 'ai_credential_blocked', 'summary' => 'AI client refused (no scope)' ) ),
				$this->row( array( 'summary' => 'Short', 'message' => 'Longer message' ) ),
				$this->row( array( 'action' => 'digest_sent', 'message' => 'Message only' ) ),
			)
		);
		$this->assertStringContainsString( '<strong>ai_credential_blocked</strong> — AI client refused (no scope)</div>', $html );
		$this->assertStringContainsString( '<strong>permissions_updated</strong> — Short</div>', $html, 'summary wins when both are set, like the Audit tab' );
		$this->assertStringContainsString( '<strong>digest_sent</strong> — Message only</div>', $html );
		$this->assertStringNotContainsString( '— </div>', $html, 'no row may end in an empty dash' );
		$this->assertStringContainsString( 'ai_credential_blocked — AI client refused (no scope)', $plain );
	}

	public function test_times_use_the_site_timezone_and_name_it(): void {
		list( $html, $plain ) = $this->compose( array( $this->row( array( 'summary' => 'x' ) ) ) );
		$this->assertStringContainsString( '<code style="color: #50575e;">2026-01-01 20:04</code>', $html );
		$this->assertStringNotContainsString( '03:04:05', $html );
		$this->assertStringContainsString( 'T:Times are in the site timezone (America/Denver).', $html );
		$this->assertStringContainsString( '[2026-01-01 20:04]', $plain );
	}

	public function test_visible_strings_are_translated(): void {
		$events = array( $this->row( array( 'action' => 'connection_pack_downloaded', 'summary' => 'x' ) ) );
		for ( $i = 0; $i < 21; $i++ ) {
			$events[] = $this->row( array( 'action' => 'update_plugin', 'summary' => 'u' ) );
		}
		$events[] = $this->row( array( 'action' => 'rest_denied', 'summary' => 'r' ) );
		$events[] = $this->row( array( 'action' => 'something_else', 'summary' => 'o' ) );
		list( $html ) = $this->compose( $events, true );

		$this->assertStringContainsString( 'T:Demo Site — AI Site Connector digest</h2>', $html );
		$this->assertStringContainsString( '>T:Test send — content reflects', $html );
		foreach ( array( 'Credentials (1)', 'Updates (21)', 'REST (1)', 'Other (1)' ) as $heading ) {
			$this->assertStringContainsString( '>T:' . $heading . '</h3>', $html );
		}
		// WP_Mock's own _n() cannot be redefined here, so check the call in the source.
		$this->assertStringContainsString( '>… +1 more</p>', $html );
		$this->assertStringContainsString( '_n( \'… +%s more\', \'… +%s more\', $extra, \'ai-site-connector\' )', (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-audit-digest.php' ) );
		$this->assertStringContainsString( '>T:View full log: https://example.test/', $html );

		list( $quiet ) = $this->compose( array(), true );
		$this->assertStringContainsString( '<p>T:No audit events in this window. All quiet.</p>', $quiet );
	}

	/**
	 * R59UX-03: one event per digest, so the only heading is its group.
	 *
	 * @dataProvider action_groups
	 */
	public function test_action_is_listed_under_its_group( string $action, string $group ): void {
		list( $html, $plain ) = $this->compose( array( $this->row( array( 'action' => $action, 'summary' => 'x' ) ) ) );
		$this->assertStringContainsString( '>T:' . $group . ' (1)</h3>', $html );
		$this->assertStringContainsString( '## T:' . $group . " (1)\n", $plain );
	}

	public static function action_groups(): array {
		return array(
			'one-time pack link'    => array( 'pack_download_token_minted', 'Credentials' ),
			'connection pack'       => array( 'connection_pack_downloaded', 'Credentials' ),
			'post restored'         => array( 'content_restored', 'Other' ),
			'post trashed'          => array( 'content_trashed', 'Other' ),
			'rest as a first word'  => array( 'rest_denied', 'REST' ),
			'rest as a middle word' => array( 'wp_rest_denied', 'REST' ),
			'scope denial'          => array( 'route_scope_denied', 'REST' ),
		);
	}

	public function test_test_subject_prefix_is_translatable(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-audit-digest.php' );
		$this->assertStringContainsString( "__( '[TEST] %s', 'ai-site-connector' )", $src );
		$this->assertStringNotContainsString( "'[TEST] ' .", $src );
	}

	public function test_subject_date_uses_the_site_timezone(): void {
		\AI_Site_Connector_Audit_Log::$since_rows = array( $this->row( array( 'summary' => 'x' ) ) );
		$subjects = array();
		WP_Mock::userFunction(
			'wp_mail',
			array(
				'return' => static function ( $to, $subject ) use ( &$subjects ) {
					$subjects[] = $subject;
					return true;
				},
			)
		);

		$m = new \ReflectionMethod( \AI_Site_Connector_Audit_Digest::class, 'send_digest' );
		if ( PHP_VERSION_ID < 80100 ) {
			$m->setAccessible( true );
		}
		$result = $m->invoke( null, self::WINDOW_END - DAY_IN_SECONDS, self::WINDOW_END, false );

		$this->assertTrue( $result['sent'], (string) json_encode( $result ) );
		$this->assertSame( array( 'T:AI Site Connector audit digest — Demo Site (LOCAL-Y-m-d)' ), $subjects, 'subject date must come from wp_date() in the site timezone, not gmdate()' );
		$this->assertStringNotContainsString( gmdate( 'Y-m-d' ), $subjects[0] );
	}

	public function test_omitted_notice_is_singular_for_one_and_plural_otherwise(): void {
		$events = array( $this->row( array( 'summary' => 'x' ) ), $this->row( array( 'summary' => 'y' ) ) );

		list( $html, $plain ) = $this->compose( $events, false, 3 );
		$this->assertStringContainsString( 'Showing the most recent 2 of 3 events; 1 older event is not listed. See the full audit log.', $html );
		$this->assertStringNotContainsString( '1 older events', $html );
		$this->assertStringContainsString( '1 older event is not listed.', $plain );

		list( $html ) = $this->compose( $events, false, 1502 );
		$this->assertStringContainsString( 'Showing the most recent 2 of 1502 events; 1500 older events are not listed.', $html );

		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-audit-digest.php' );
		$this->assertStringContainsString( 'number_format_i18n( $omitted )', $src, 'counts must be localised' );
		$this->assertStringContainsString( '$omitted,' . "\n\t\t\t\t\t'ai-site-connector'", $src, '_n() must be keyed on the omitted count' );
	}

	public function test_count_line_pluralises_events_and_shows_the_real_window(): void {
		$rows = array( $this->row( array( 'summary' => 'a' ) ), $this->row( array( 'summary' => 'b' ) ) );

		// A daily digest that ran five hours late covers 29 hours, not "the last 1 day" (R62QA-01).
		list( $html, $plain ) = $this->compose( $rows, false, null, 29 * HOUR_IN_SECONDS );
		$this->assertStringContainsString( 'T:2 events from 2026-01-01 03:00 to 2026-01-02 08:00.', $html );
		$this->assertStringContainsString( 'T:2 events from 2026-01-01 03:00 to 2026-01-02 08:00.', $plain );

		list( $html ) = $this->compose( array( $rows[0] ), true );
		$this->assertStringContainsString( 'T:1 event from 2025-12-26 08:00 to 2026-01-02 08:00.', $html );
	}

	/**
	 * R62QA-01.
	 *
	 * @dataProvider scheduled_windows
	 */
	public function test_scheduled_window_starts_where_the_last_one_ended( int $window_days, int $last_end, int $retention, int $expected ): void {
		$this->assertSame(
			$expected,
			\AI_Site_Connector_Audit_Digest::scheduled_window_start( self::WINDOW_END, $window_days * DAY_IN_SECONDS, $last_end, $retention )
		);
	}

	public static function scheduled_windows(): array {
		$now = self::WINDOW_END;
		return array(
			'first run'                         => array( 1, 0, 90, $now - DAY_IN_SECONDS ),
			'late run'                          => array( 1, $now - 29 * HOUR_IN_SECONDS, 90, $now - 29 * HOUR_IN_SECONDS ),
			'early run'                         => array( 7, $now - HOUR_IN_SECONDS, 90, $now - HOUR_IN_SECONDS ),
			'bounded by retention'              => array( 1, $now - 60 * DAY_IN_SECONDS, 30, $now - 30 * DAY_IN_SECONDS ),
			'retention shorter than the window' => array( 7, $now - 20 * DAY_IN_SECONDS, 1, $now - 7 * DAY_IN_SECONDS ),
			'end in the future'                 => array( 1, $now + 60, 90, $now - DAY_IN_SECONDS ),
		);
	}
}
