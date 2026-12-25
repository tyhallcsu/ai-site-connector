<?php
/**
 * R25SEC-03: a request made with an Application Password whose site
 * allowlist (blog_ids) is set lists, and can look up, only those sites,
 * for members and super admins alike, and the list reports the allowlist.
 *
 * R5SEC-21: a plain member never gets endpoints for sites the network has
 * flagged deleted, spam or archived. The list drops them and the single-site
 * route answers 404 exactly as for an unknown blog_id. Super admins (and
 * manage_sites holders) still see them, with their status flags.
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class NetworkSitesDisabledTest extends TestCase {

	/** @var bool Whether the caller is a super admin. */
	private $super = false;

	/** @var \WP_Site[] Keyed by blog_id. */
	private $sites = array();

	/** @var int[]|null Site allowlist of the signed-in password; null = none. */
	private $blog_ids = null;

	/** @var array get_blogs_of_user() $all arguments seen. */
	private $all_args = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/class-network.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-meta.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-app-password-resolver.php';
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		$this->blog_ids = null;
		$this->super    = false;
		$this->all_args = array();
		$this->sites    = array(
			1 => $this->site( 1, array() ),
			2 => $this->site( 2, array( 'deleted' => '1' ) ),
			3 => $this->site( 3, array( 'spam' => '1' ) ),
			4 => $this->site( 4, array( 'archived' => '1' ) ),
			5 => $this->site( 5, array() ),
		);

		$GLOBALS['wpdb'] = new class() {
			public function get_blog_prefix( $id ) {
				return 1 === (int) $id ? 'wp_' : 'wp_' . (int) $id . '_';
			}
		};

		$self = $this;
		WP_Mock::userFunction( 'is_multisite', array( 'return' => true ) );
		WP_Mock::userFunction(
			'is_super_admin',
			array(
				'return' => static function () use ( $self ) {
					return $self->is_super();
				},
			)
		);
		WP_Mock::userFunction(
			'current_user_can',
			array(
				'return' => static function () use ( $self ) {
					return $self->is_super();
				},
			)
		);
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => 9 ) );
		WP_Mock::userFunction( 'get_current_blog_id', array( 'return' => 1 ) );
		// Returns every membership whatever $all says, as a plugin filtering
		// get_blogs_of_user could: the class must still drop disabled sites.
		WP_Mock::userFunction(
			'get_blogs_of_user',
			array(
				'return' => static function ( $user_id, $all = false ) use ( $self ) {
					$self->record_all( $all );
					return $self->blogs();
				},
			)
		);
		WP_Mock::userFunction(
			'get_sites',
			array(
				'return' => static function ( $args ) use ( $self ) {
					return $self->query( $args );
				},
			)
		);
		WP_Mock::userFunction(
			'get_site',
			array(
				'return' => static function ( $id ) use ( $self ) {
					return $self->find( (int) $id );
				},
			)
		);
		WP_Mock::userFunction( 'is_user_member_of_blog', array( 'return' => true ) );
		WP_Mock::userFunction(
			'get_user_meta',
			array(
				'return' => static function ( $user_id, $key ) use ( $self ) {
					return \AI_Site_Connector_App_Password_Meta::META_KEY === $key ? $self->password_extras() : array( 'editor' => true );
				},
			)
		);
		WP_Mock::userFunction( 'switch_to_blog', array( 'return' => true ) );
		WP_Mock::userFunction( 'restore_current_blog', array( 'return' => true ) );
		WP_Mock::userFunction( 'get_option', array( 'return' => 'A site' ) );
		WP_Mock::userFunction(
			'get_home_url',
			array(
				'return' => static function ( $id, $path = '' ) {
					return 'https://example.test/s' . (int) $id . $path;
				},
			)
		);
		WP_Mock::userFunction(
			'get_rest_url',
			array(
				'return' => static function ( $id = null, $path = '' ) {
					return 'https://example.test/s' . (int) $id . '/wp-json/' . $path;
				},
			)
		);
		WP_Mock::userFunction( 'get_site_option', array( 'return' => array( 'ai-site-connector/ai-site-connector.php' => 1 ) ) );
	}

	protected function tearDown(): void {
		\AI_Site_Connector_App_Password_Resolver::reset_cache();
		unset( $GLOBALS['wpdb'] );
		WP_Mock::tearDown();
	}

	/** Stored per-password extras of user 9. */
	public function password_extras(): array {
		return null === $this->blog_ids ? array() : array( 'TEST_FAKE_UUID' => array( 'blog_ids' => $this->blog_ids ) );
	}

	/**
	 * Sign in with an Application Password limited to $blog_ids.
	 *
	 * @param int[] $blog_ids Site allowlist.
	 */
	private function password_for_sites( array $blog_ids ): void {
		$this->blog_ids = $blog_ids;
		\AI_Site_Connector_App_Password_Resolver::capture_uuid( null, array( 'uuid' => 'TEST_FAKE_UUID' ) );
	}

	public function is_super(): bool {
		return $this->super;
	}

	public function record_all( $all ): void {
		$this->all_args[] = $all;
	}

	public function find( int $id ) {
		return isset( $this->sites[ $id ] ) ? $this->sites[ $id ] : null;
	}

	/** get_blogs_of_user() shape: stdClass rows keyed by blog_id. */
	public function blogs(): array {
		$out = array();
		foreach ( $this->sites as $id => $site ) {
			$out[ $id ] = (object) array(
				'userblog_id' => $id,
				'blogname'    => 'Site ' . $id,
				'domain'      => 'example.test',
				'path'        => '/s' . $id . '/',
				'site_id'     => 1,
				'siteurl'     => 'https://example.test/s' . $id,
				'archived'    => $site->archived,
				'mature'      => '0',
				'spam'        => $site->spam,
				'deleted'     => $site->deleted,
			);
		}
		return $out;
	}

	public function query( array $args ) {
		$rows = array_values( $this->sites );
		if ( isset( $args['site__in'] ) ) {
			$in   = array_map( 'intval', $args['site__in'] );
			$rows = array_values(
				array_filter(
					$rows,
					static function ( $s ) use ( $in ) {
						return in_array( (int) $s->blog_id, $in, true );
					}
				)
			);
		}
		return ! empty( $args['count'] ) ? count( $rows ) : $rows;
	}

	private function site( int $id, array $flags ) {
		$site          = new \WP_Site();
		$site->blog_id = (string) $id;
		foreach ( $flags as $k => $v ) {
			$site->$k = $v;
		}
		return $site;
	}

	public function test_member_list_drops_deleted_spam_and_archived_sites(): void {
		$out = \AI_Site_Connector_Network::sites( array() );

		$this->assertSame( 'member', $out['scope'] );
		$this->assertSame( array( 1, 5 ), array_column( $out['items'], 'blog_id' ) );
		$this->assertSame( 2, $out['total'], 'total counts only live sites' );
		$this->assertNull( $out['next_offset'] );
		$this->assertSame( array( false ), $this->all_args, 'asks core for active memberships only' );
		foreach ( $out['items'] as $row ) {
			$this->assertStringNotContainsString( '/s2/', $row['mcp_url'] );
		}
	}

	public function test_member_search_cannot_surface_a_disabled_site(): void {
		$out = \AI_Site_Connector_Network::sites( array( 'search' => '/s3/' ) );

		$this->assertSame( 0, $out['total'] );
		$this->assertSame( array(), $out['items'] );
	}

	public function test_member_single_site_route_answers_not_found_for_disabled_sites(): void {
		foreach ( array( 2, 3, 4 ) as $id ) {
			$res = \AI_Site_Connector_Network::site( $id );
			$this->assertInstanceOf( \WP_Error::class, $res, 'blog ' . $id );
			$this->assertSame( 'asc_site_not_found', $res->code, 'blog ' . $id );
			$this->assertSame( 404, $res->data['status'], 'blog ' . $id );
		}
		$unknown = \AI_Site_Connector_Network::site( 99 );
		$this->assertSame( $unknown->code, \AI_Site_Connector_Network::site( 2 )->code, 'same answer as unknown' );
		$this->assertSame( $unknown->message, \AI_Site_Connector_Network::site( 2 )->message );

		$live = \AI_Site_Connector_Network::site( 5 );
		$this->assertIsArray( $live );
		$this->assertSame( 5, $live['blog_id'] );
	}

	public function test_super_admin_still_sees_disabled_sites_with_flags(): void {
		$this->super = true;

		$out = \AI_Site_Connector_Network::sites( array() );
		$this->assertSame( 'network', $out['scope'] );
		$this->assertSame( array( 1, 2, 3, 4, 5 ), array_column( $out['items'], 'blog_id' ) );

		$deleted = \AI_Site_Connector_Network::site( 2 );
		$this->assertIsArray( $deleted );
		$this->assertTrue( $deleted['status']['deleted'] );
	}

	public function test_is_live(): void {
		$this->assertTrue( \AI_Site_Connector_Network::is_live( $this->sites[1] ) );
		$this->assertFalse( \AI_Site_Connector_Network::is_live( $this->sites[2] ) );
		$this->assertFalse( \AI_Site_Connector_Network::is_live( $this->sites[3] ) );
		$this->assertFalse( \AI_Site_Connector_Network::is_live( $this->sites[4] ) );
		$this->assertFalse( \AI_Site_Connector_Network::is_live( null ) );
	}

	public function test_member_list_keeps_to_the_password_site_allowlist(): void {
		$this->password_for_sites( array( 5 ) );

		$out = \AI_Site_Connector_Network::sites( array() );
		$this->assertSame( array( 5 ), array_column( $out['items'], 'blog_id' ) );
		$this->assertSame( 1, $out['total'] );
		$this->assertSame( array( 5 ), $out['site_allowlist'] );
		foreach ( $out['items'] as $row ) {
			$this->assertStringNotContainsString( '/s1/', $row['mcp_url'] );
		}

		$search = \AI_Site_Connector_Network::sites( array( 'search' => '/s1/' ) );
		$this->assertSame( 0, $search['total'], 'search cannot surface a site off the list' );
	}

	public function test_super_admin_list_keeps_to_the_password_site_allowlist(): void {
		$this->super = true;
		$this->password_for_sites( array( 4, 1 ) );

		$out = \AI_Site_Connector_Network::sites( array() );
		$this->assertSame( 'network', $out['scope'] );
		$this->assertSame( array( 1, 4 ), array_column( $out['items'], 'blog_id' ) );
		$this->assertSame( 2, $out['total'] );
		$this->assertSame( array( 1, 4 ), $out['site_allowlist'] );
	}

	public function test_single_site_route_answers_not_found_off_the_allowlist(): void {
		$unknown = \AI_Site_Connector_Network::site( 99 );
		foreach ( array( false, true ) as $super ) {
			$this->super = $super;
			$this->password_for_sites( array( 1 ) );

			$off = \AI_Site_Connector_Network::site( 5 );
			$this->assertInstanceOf( \WP_Error::class, $off, $super ? 'super admin' : 'member' );
			$this->assertSame( 404, $off->data['status'] );
			$this->assertSame( $unknown->code, $off->code, 'same answer as unknown' );
			$this->assertSame( $unknown->message, $off->message );

			$on = \AI_Site_Connector_Network::site( 1 );
			$this->assertIsArray( $on );
			$this->assertSame( 1, $on['blog_id'] );
		}
	}

	public function test_password_without_allowlist_and_cookie_requests_see_every_reachable_site(): void {
		$cookie = \AI_Site_Connector_Network::sites( array() );
		$this->assertNull( $cookie['site_allowlist'] );
		$this->assertSame( array( 1, 5 ), array_column( $cookie['items'], 'blog_id' ) );

		$this->password_for_sites( array() );
		$open = \AI_Site_Connector_Network::sites( array() );
		$this->assertNull( $open['site_allowlist'] );
		$this->assertSame( array( 1, 5 ), array_column( $open['items'], 'blog_id' ) );
		$this->assertIsArray( \AI_Site_Connector_Network::site( 5 ) );
	}
}
