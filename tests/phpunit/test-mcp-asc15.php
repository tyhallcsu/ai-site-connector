<?php
/**
 * MCP lane asc15: wp_update_post status future needs a future date
 * (R15API-01) that core would accept (R61API-01), destructiveHint on media tools that overwrite data
 * (R15API-03) and -32600 for a non-string JSON-RPC method (R15API-04).
 * WordPress-backed behaviour is covered in tests/integration/test-mcp-asc15.php.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class MCPAsc15Test extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'content-batch', 'block-edit', 'integrations', 'network', 'extension-tools', 'rest-controller', 'mcp-server' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
		foreach ( array( 'prompts', 'read-tools', 'list-changed' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-' . $file . '.php';
		}
		// Same body as core's rest_parse_date() (without $force_utc).
		WP_Mock::userFunction( 'rest_parse_date' )->andReturnUsing(
			static function ( $date ) {
				$regex = '#^\d{4}-\d{2}-\d{2}[Tt ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}(?::\d{2})?)?$#';
				if ( ! preg_match( $regex, $date ) ) {
					return false;
				}
				return strtotime( $date );
			}
		);
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	/**
	 * @param array $message JSON-RPC message.
	 * @return \WP_REST_Response
	 */
	private function send( array $message ) {
		$req = new \WP_REST_Request( 'POST', '/ai-site-connector/v1/mcp' );
		$req->set_body( json_encode( $message ) );
		return \AI_Site_Connector_MCP_Server::handle( $req );
	}

	/**
	 * @param array $args Arguments.
	 * @param int   $id   Post ID.
	 * @return string Error message ('' when accepted).
	 */
	private function update_error( array $args, $id = 5 ) {
		try {
			\AI_Site_Connector_MCP_Server::update_post_body( $args, $id );
		} catch ( \AI_Site_Connector_MCP_Tool_Error $e ) {
			$this->assertSame( 'asc_invalid_arguments', $e->payload['code'] );
			return $e->payload['message'];
		}
		return '';
	}

	// --- R15API-01: wp_update_post status future ---------------------------

	public function test_update_post_future_with_a_future_date_forwards_the_date(): void {
		$this->assertSame(
			array( 'title' => 'T', 'status' => 'future', 'date_gmt' => '2030-01-31T00:00:00' ),
			\AI_Site_Connector_MCP_Server::update_post_body( array( 'title' => 'T', 'status' => 'future', 'date' => '2030-01-31' ), 5 )
		);
		$this->assertSame(
			array( 'content' => 'C' ),
			\AI_Site_Connector_MCP_Server::update_post_body( array( 'content' => 'C' ), 5 ),
			'no status, no date: body unchanged'
		);
	}

	public function test_update_post_future_with_a_past_or_bad_date_is_refused(): void {
		$this->assertStringContainsString( 'status future needs a date at least 2 minutes in the future', $this->update_error( array( 'status' => 'future', 'date' => '2001-01-01T09:00:00' ) ) );
		$this->assertStringContainsString( 'status future needs a date at least 2 minutes in the future', $this->update_error( array( 'status' => 'future', 'date' => 'not a date' ) ) );
		// wp_insert_post publishes a future post dated under a minute ahead.
		$soon = gmdate( 'Y-m-d\TH:i:s', time() + 30 );
		$this->assertStringContainsString( 'at least 2 minutes', $this->update_error( array( 'status' => 'future', 'date' => $soon ) ), '30 seconds ahead' );
		$later = gmdate( 'Y-m-d\TH:i:s', time() + 600 );
		$this->assertSame( '', $this->update_error( array( 'status' => 'future', 'date' => $later ) ), '10 minutes ahead' );
	}

	public function test_update_post_date_is_sent_as_date_gmt_only(): void {
		// Core's REST route ignores a date equal to the current local date
		// and reads date_gmt only without date; date_gmt alone makes a
		// floating draft date stick (site timezone UTC here).
		$body = \AI_Site_Connector_MCP_Server::update_post_body( array( 'date' => '2030-01-31T09:00:00' ), 5 );
		$this->assertSame( array( 'date_gmt' => '2030-01-31T09:00:00' ), $body );
		$tz = new \DateTimeZone( 'America/Denver' );
		WP_Mock::userFunction( 'wp_timezone' )->andReturn( $tz );
		$body = \AI_Site_Connector_MCP_Server::update_post_body( array( 'date' => '2030-01-31T09:00:00' ), 5 );
		$this->assertSame( '2030-01-31T16:00:00', $body['date_gmt'] );
		$this->assertSame( array( 'date' => 'not a date' ), \AI_Site_Connector_MCP_Server::update_post_body( array( 'date' => 'not a date' ), 5 ), 'unparseable: core rejects date' );
	}

	// --- R61API-01: only dates core accepts count as dates -----------------

	/**
	 * Strings PHP reads as a date but core's REST API does not.
	 *
	 * @return array[]
	 */
	public static function loose_dates(): array {
		return array(
			'year, read by PHP as 20:30 today' => array( '2030' ),
			'year and month'                   => array( '2030-01' ),
			'relative word'                    => array( 'tomorrow' ),
			'relative offset'                  => array( '+1 week' ),
			'timestamp'                        => array( '@1900000000' ),
		);
	}

	/**
	 * @dataProvider loose_dates
	 * @param string $date Date argument.
	 */
	public function test_loose_dates_are_not_dates( string $date ): void {
		// A timezone where it is about noon now, so 20:30 today is ahead.
		$offset = 12 - (int) gmdate( 'G' );
		$tz     = new \DateTimeZone( sprintf( '%s%02d:00', $offset < 0 ? '-' : '+', abs( $offset ) ) );
		WP_Mock::userFunction( 'wp_timezone' )->andReturn( $tz );

		$message = 'status future needs a date at least 2 minutes in the future';
		$this->assertStringContainsString( $message, $this->update_error( array( 'status' => 'future', 'date' => $date ) ) );
		$this->assertSame(
			array( 'date' => $date ),
			\AI_Site_Connector_MCP_Server::update_post_body( array( 'date' => $date ), 5 ),
			'sent unchanged as date, so core rejects it'
		);

		try {
			\AI_Site_Connector_MCP_Server::create_post_body( array( 'title' => 'T', 'status' => 'future', 'date' => $date ), 'post' );
			$this->fail( 'wp_create_post accepted ' . $date );
		} catch ( \AI_Site_Connector_MCP_Tool_Error $e ) {
			$this->assertStringContainsString( $message, $e->payload['message'] );
		}
	}

	public function test_full_date_times_with_an_offset_are_still_dates(): void {
		WP_Mock::userFunction( 'wp_timezone' )->andReturn( new \DateTimeZone( 'America/Denver' ) );
		foreach (
			array(
				'2030-01-31'                => '2030-01-31T07:00:00',
				'2030-01-31 09:00:00'       => '2030-01-31T16:00:00',
				'2030-01-31T09:00:00Z'      => '2030-01-31T09:00:00',
				'2030-01-31T09:00:00+02:00' => '2030-01-31T07:00:00',
			) as $date => $gmt
		) {
			$this->assertSame(
				array( 'status' => 'future', 'date_gmt' => $gmt ),
				\AI_Site_Connector_MCP_Server::update_post_body( array( 'status' => 'future', 'date' => $date ), 5 ),
				$date
			);
		}
	}

	/**
	 * A full ISO 8601 date-time without seconds is unambiguous, worked before
	 * R61API-01 and is accepted by wp_update_content.
	 */
	public function test_update_post_still_accepts_a_date_time_without_seconds(): void {
		WP_Mock::userFunction( 'wp_timezone' )->andReturn( new \DateTimeZone( 'America/Denver' ) );
		foreach ( array( '2030-01-31T09:00', '2030-01-31 09:00' ) as $date ) {
			$this->assertSame(
				array( 'date_gmt' => '2030-01-31T16:00:00' ),
				\AI_Site_Connector_MCP_Server::update_post_body( array( 'date' => $date ), 5 ),
				$date
			);
			$this->assertSame(
				array( 'status' => 'future', 'date_gmt' => '2030-01-31T16:00:00' ),
				\AI_Site_Connector_MCP_Server::update_post_body( array( 'status' => 'future', 'date' => $date ), 5 ),
				$date
			);
		}
	}

	/**
	 * Complete date-times outside core's format that PHP always read, with
	 * the value core must get (site timezone America/Denver, UTC-7).
	 *
	 * @return array[]
	 */
	public static function complete_dates(): array {
		return array(
			'no seconds'             => array( '2030-01-31T09:00', '2030-01-31T09:00:00', '2030-01-31T16:00:00' ),
			'no seconds, UTC'        => array( '2030-01-31T09:00Z', '2030-01-31T09:00:00+00:00', '2030-01-31T09:00:00' ),
			'no seconds, offset'     => array( '2030-01-31T09:00+02:00', '2030-01-31T09:00:00+02:00', '2030-01-31T07:00:00' ),
			'hour only'              => array( '2030-01-31T09', '2030-01-31T09:00:00', '2030-01-31T16:00:00' ),
			'one-digit hour'         => array( '2030-01-31 9:00', '2030-01-31T09:00:00', '2030-01-31T16:00:00' ),
			'offset without a colon' => array( '2030-01-31T09:00:00+0200', '2030-01-31T09:00:00+02:00', '2030-01-31T07:00:00' ),
			'offset after a space'   => array( '2030-01-31 09:00:00 -0500', '2030-01-31T09:00:00-05:00', '2030-01-31T14:00:00' ),
			'lowercase z'            => array( '2030-01-31t09:00:00z', '2030-01-31T09:00:00+00:00', '2030-01-31T09:00:00' ),
			'UTC suffix'             => array( '2030-01-31 09:00:00 UTC', '2030-01-31T09:00:00+00:00', '2030-01-31T09:00:00' ),
			'timezone name'          => array( '2030-01-31T09:00 America/New_York', '2030-01-31T09:00:00-05:00', '2030-01-31T14:00:00' ),
			'basic format'           => array( '20300131T090000Z', '2030-01-31T09:00:00+00:00', '2030-01-31T09:00:00' ),
			'basic date'             => array( '20300131', '2030-01-31T00:00:00', '2030-01-31T07:00:00' ),
			'week date'              => array( '2030-W05-4T09:00', '2030-01-31T09:00:00', '2030-01-31T16:00:00' ),
			'ordinal date'           => array( '2030-031T09:00', '2030-01-31T09:00:00', '2030-01-31T16:00:00' ),
			'slashes, year first'    => array( '2030/1/31 09:00', '2030-01-31T09:00:00', '2030-01-31T16:00:00' ),
		);
	}

	/**
	 * @dataProvider complete_dates
	 * @param string $date Date argument.
	 * @param string $core Value in core's format.
	 * @param string $gmt  Same moment in GMT.
	 */
	public function test_complete_date_times_reach_core_in_its_format( string $date, string $core, string $gmt ): void {
		WP_Mock::userFunction( 'wp_timezone' )->andReturn( new \DateTimeZone( 'America/Denver' ) );
		$server = \AI_Site_Connector_MCP_Server::class;

		$this->assertSame( array( 'date_gmt' => $gmt ), $server::update_post_body( array( 'date' => $date ), 5 ) );
		$this->assertSame( array( 'status' => 'future', 'date_gmt' => $gmt ), $server::update_post_body( array( 'status' => 'future', 'date' => $date ), 5 ) );
		foreach ( array( 'draft', 'future' ) as $status ) {
			$body = $server::create_post_body( array( 'title' => 'T', 'status' => $status, 'date' => $date ), 'post' );
			$this->assertSame( $core, $body['date'], 'wp_create_post ' . $status );
		}
	}

	/**
	 * PHP 7.4 drops the DST hour when a date is built in an abbreviation
	 * timezone (EDT became -05:00), which moved the post by one hour.
	 */
	public function test_daylight_saving_abbreviations_keep_their_offset(): void {
		WP_Mock::userFunction( 'wp_timezone' )->andReturn( new \DateTimeZone( 'America/Denver' ) );
		foreach (
			array(
				'2030-07-31T09:00:00 EDT' => '2030-07-31T13:00:00',
				'2030-07-31 09:00 PDT'    => '2030-07-31T16:00:00',
				'2030-07-31T09:00 CEST'   => '2030-07-31T07:00:00',
			) as $date => $gmt
		) {
			$this->assertSame( array( 'date_gmt' => $gmt ), \AI_Site_Connector_MCP_Server::update_post_body( array( 'date' => $date ), 5 ), $date );
		}
	}

	/** PHP 7.4's DateTimeZone reads "+1day" as +01:00. */
	public function test_relative_offset_without_a_space_is_not_a_timezone(): void {
		WP_Mock::userFunction( 'wp_timezone' )->andReturn( new \DateTimeZone( 'America/Denver' ) );
		foreach ( array( '2030-01-31T09:00 +1day', '2030-01-31T09:00 +1week' ) as $date ) {
			$this->assertArrayNotHasKey( 'date_gmt', \AI_Site_Connector_MCP_Server::update_post_body( array( 'date' => $date ), 5 ), $date );
		}
	}

	/** Every tool that takes a date reads the suffix the same way. */
	public function test_create_and_list_read_timezone_suffixes_like_update(): void {
		WP_Mock::userFunction( 'wp_timezone' )->andReturn( new \DateTimeZone( 'America/Denver' ) );
		$server = \AI_Site_Connector_MCP_Server::class;
		foreach (
			array(
				'2030-07-31T09:00 EDT'              => '2030-07-31T09:00:00-04:00',
				'2030-07-31T09:00 BST'              => '2030-07-31T09:00:00+01:00',
				'2030-07-31T09:00 America/New_York' => '2030-07-31T09:00:00-04:00',
				'2030-07-31T09:00 GMT+2'            => '2030-07-31T09:00:00+02:00',
				'2030-07-31T09:00 +1day'            => '2030-07-31T09:00 +1day',
			) as $date => $core
		) {
			$body = $server::create_post_body( array( 'title' => 'T', 'status' => 'draft', 'date' => $date ), 'post' );
			$this->assertSame( $core, $body['date'], 'wp_create_post ' . $date );
			$query = $server::list_query( array( 'after' => $date, 'before' => $date ) );
			$this->assertSame( $core, $query['after'], 'after ' . $date );
			$this->assertSame( $core, $query['before'], 'before ' . $date );
		}
	}

	/**
	 * Suffixes that are not exactly one timezone, offsets core's format
	 * cannot hold, and a weekday 8 that PHP reads as the offset -08:00.
	 */
	public function test_suffixes_that_are_not_one_timezone_are_refused(): void {
		WP_Mock::userFunction( 'wp_timezone' )->andReturn( new \DateTimeZone( 'America/Denver' ) );
		$dates = array( '2030-W05-8', '2030-W05-8T09:00', '1880-01-31T09:00 America/New_York' );
		foreach ( array( '-1day', '+1d', '+02:00Z', '+02EDT', '+', '-', '+12345', '+02:00:30', '+25:00', 'pm', 'noon', 'monday', 'Europe/Nowhere' ) as $zone ) {
			$dates[] = '2030-01-31T09:00 ' . $zone;
		}
		foreach ( $dates as $date ) {
			$this->assertSame( array( 'date' => $date ), \AI_Site_Connector_MCP_Server::update_post_body( array( 'date' => $date ), 5 ), $date );
		}
	}

	/** PHP 7.4 reads only 2030.031, not 2030-031. */
	public function test_ordinal_dates_cover_the_whole_year(): void {
		WP_Mock::userFunction( 'wp_timezone' )->andReturn( new \DateTimeZone( 'America/Denver' ) );
		foreach (
			array(
				'2030-001'           => '2030-01-01T07:00:00',
				'2032-366T09:00Z'    => '2032-12-31T09:00:00',
				'2030-212 09:00 EDT' => '2030-07-31T13:00:00',
			) as $date => $gmt
		) {
			$this->assertSame( array( 'date_gmt' => $gmt ), \AI_Site_Connector_MCP_Server::update_post_body( array( 'date' => $date ), 5 ), $date );
		}
	}

	// --- R62QA-02: days that are not in the calendar -----------------------

	/**
	 * Dates PHP and core move to another day instead of refusing them.
	 *
	 * @return array[]
	 */
	public static function impossible_days(): array {
		$dates = array(
			'2030-02-31',
			'2030-02-29',
			'2030-04-31',
			'2030-13-01',
			'2030-00-10',
			'2030-01-00',
			'2030/2/31',
			'20300231',
			'2030-02-31T09:00:00',
			'2030-02-31 09:00:00',
			'2030-02-31T09:00',
			'2030-02-31T09:00:00Z',
			'2030-02-31T09:00:00+02:00',
			'2030-02-31T09:00:00+0200',
			'2030-02-31T09:00 EDT',
			'20300231T090000Z',
			'2030-000',
			'2030-366',
			'2030-367',
			'2030-W53-1',
			'2030-W00-1',
			'2030-W05-0',
		);
		return array_combine(
			$dates,
			array_map(
				static function ( $date ) {
					return array( $date );
				},
				$dates
			)
		);
	}

	/**
	 * @dataProvider impossible_days
	 * @param string $date Date argument.
	 */
	public function test_impossible_days_are_refused_by_every_tool( string $date ): void {
		WP_Mock::userFunction( 'wp_timezone' )->andReturn( new \DateTimeZone( 'America/Denver' ) );
		$server = \AI_Site_Connector_MCP_Server::class;
		$calls  = array(
			'update'        => static function () use ( $server, $date ) {
				$server::update_post_body( array( 'date' => $date ), 5 );
			},
			'update future' => static function () use ( $server, $date ) {
				$server::update_post_body( array( 'status' => 'future', 'date' => $date ), 5 );
			},
			'create draft'  => static function () use ( $server, $date ) {
				$server::create_post_body( array( 'title' => 'T', 'date' => $date ), 'post' );
			},
			'create future' => static function () use ( $server, $date ) {
				$server::create_post_body( array( 'title' => 'T', 'status' => 'future', 'date' => $date ), 'post' );
			},
			'list after'    => static function () use ( $server, $date ) {
				$server::list_query( array( 'after' => $date ) );
			},
			'list before'   => static function () use ( $server, $date ) {
				$server::list_query( array( 'before' => $date ) );
			},
		);
		foreach ( $calls as $label => $call ) {
			try {
				$call();
				$this->fail( $label . ' accepted ' . $date );
			} catch ( \AI_Site_Connector_MCP_Tool_Error $e ) {
				$this->assertSame( 'asc_invalid_arguments', $e->payload['code'], $label );
				$this->assertStringContainsString( 'is not a day in the calendar', $e->payload['message'], $label );
			}
		}
	}

	public function test_leap_days_and_week_53_are_still_dates(): void {
		WP_Mock::userFunction( 'wp_timezone' )->andReturn( new \DateTimeZone( 'America/Denver' ) );
		foreach (
			array(
				'2032-02-29'           => '2032-02-29T07:00:00',
				'2032-02-29T09:00:00Z' => '2032-02-29T09:00:00',
				'2032-W53-7T09:00Z'    => '2033-01-02T09:00:00',
				'2030-W01-1T09:00Z'    => '2029-12-31T09:00:00',
			) as $date => $gmt
		) {
			$this->assertSame( array( 'date_gmt' => $gmt ), \AI_Site_Connector_MCP_Server::update_post_body( array( 'date' => $date ), 5 ), $date );
		}
	}

	/**
	 * A complete date followed by something that is not a time or timezone,
	 * or by an impossible time, is still refused.
	 */
	public function test_dates_with_loose_parts_are_not_dates(): void {
		WP_Mock::userFunction( 'wp_timezone' )->andReturn( new \DateTimeZone( 'America/Denver' ) );
		foreach ( array( '2030-01-31 +1 week', '2030-01-31 tomorrow', '2030-01-31T09:00 tomorrow', '2030-01-31T09:00 +1 day', '2030-01-31T25:00', '01/02/2030', '203001' ) as $date ) {
			$this->assertStringContainsString( 'status future needs a date', $this->update_error( array( 'status' => 'future', 'date' => $date ) ), $date );
			$this->assertArrayNotHasKey( 'date_gmt', \AI_Site_Connector_MCP_Server::update_post_body( array( 'date' => $date ), 5 ), $date );
		}
	}

	public function test_update_post_future_without_date_needs_a_fixed_future_post_date(): void {
		$posts = array(
			5 => (object) array( 'ID' => 5, 'post_date_gmt' => '0000-00-00 00:00:00' ),
			6 => (object) array( 'ID' => 6, 'post_date_gmt' => '2001-01-01 09:00:00' ),
			8 => (object) array( 'ID' => 8, 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() + 30 ) ),
			7 => (object) array( 'ID' => 7, 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() + 86400 ) ),
		);
		WP_Mock::userFunction( 'get_post' )->andReturnUsing(
			static function ( $id ) use ( $posts ) {
				return isset( $posts[ $id ] ) ? $posts[ $id ] : null;
			}
		);
		$this->assertStringContainsString( 'status future needs a date at least 2 minutes in the future', $this->update_error( array( 'status' => 'future' ), 5 ), 'floating draft date' );
		$this->assertStringContainsString( 'status future needs a date at least 2 minutes in the future', $this->update_error( array( 'status' => 'future' ), 6 ), 'past date' );
		$this->assertStringContainsString( 'status future needs a date at least 2 minutes in the future', $this->update_error( array( 'status' => 'future' ), 99 ), 'missing post' );
		$this->assertStringContainsString( 'at least 2 minutes', $this->update_error( array( 'status' => 'future' ), 8 ), '30 seconds ahead' );
		$this->assertSame( '', $this->update_error( array( 'status' => 'future' ), 7 ), 'already scheduled for tomorrow' );
	}

	public function test_update_post_schema_offers_a_date_argument(): void {
		$def = \AI_Site_Connector_MCP_Server::tool_definitions()['wp_update_post'];
		$this->assertSame( array( 'type' => 'string' ), $def['input_schema']['properties']['date'] );
		$this->assertStringContainsString( 'future needs a future date', $def['description'] );
	}

	// --- R15API-03: media tools that overwrite data are destructive --------

	public function test_media_tools_that_overwrite_data_are_destructive(): void {
		$defs = \AI_Site_Connector_MCP_Server::tool_definitions();
		foreach ( array( 'wp_upload_media', 'wp_upload_media_inline', 'wp_update_media_metadata' ) as $name ) {
			$this->assertSame( 'medium', $defs[ $name ]['catalog']['risk_level'], $name );
			$this->assertTrue( $defs[ $name ]['destructive'], $name );
		}
		$this->assertFalse( $defs['wp_purge_cache']['destructive'], 'medium risk without the flag stays non-destructive' );
		$this->assertTrue( $defs['wp_update_content']['destructive'], 'high risk is still destructive' );
	}

	// --- R15API-04: method must be a string ---------------------------------

	public function test_non_string_method_is_invalid_request(): void {
		foreach ( array( array( 'x' ), array( 'a' => 1 ), 5, 1.5, true ) as $method ) {
			$data = $this->send( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => $method ) )->get_data();
			$this->assertSame( -32600, $data['error']['code'], var_export( $method, true ) );
			$this->assertSame( 1, $data['id'] );
			$this->assertStringContainsString( 'method must be a string', $data['error']['message'] );
		}
	}
}
