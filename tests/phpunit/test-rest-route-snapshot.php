<?php
/**
 * QAL-10: the REST controller split must not change the registered surface.
 *
 * Records every register_rest_route() call made by
 * AI_Site_Connector_REST_Controller::register_routes() and compares it with
 * a committed snapshot: registration order, route paths, methods, args
 * schemas, permission callbacks and the route handler method names. Handlers
 * may live in a route-group class (includes/rest/), but every one must stay
 * callable through the public facade too.
 *
 * Regenerate the snapshot only for an intended surface change:
 *   ASC_UPDATE_ROUTE_SNAPSHOT=1 composer test -- --filter RestRouteSnapshotTest
 *
 * @package AI_Site_Connector_Tests
 */

namespace AISiteConnector\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

class RestRouteSnapshotTest extends TestCase {

	const SNAPSHOT = __DIR__ . '/fixtures/rest-routes-snapshot.json';

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'idempotency', 'permissions', 'content-inventory', 'media-audit', 'media', 'link-scanner', 'export-bundle', 'diagnostics', 'taxonomies', 'content-trash', 'content-search-replace', 'redirects', 'content-batch', 'block-edit', 'integrations', 'network', 'extension-tools', 'rest-controller' ) as $file ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-' . $file . '.php';
		}
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	/**
	 * Replace values that cannot be compared as JSON with a stable label.
	 *
	 * @param mixed $value Value from a route definition.
	 * @return mixed
	 */
	private static function normalize( $value ) {
		if ( $value instanceof \Closure ) {
			return 'Closure';
		}
		if ( is_object( $value ) ) {
			return array( '__object' => get_class( $value ), 'value' => self::normalize( get_object_vars( $value ) ) );
		}
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $k => $v ) {
				$out[ $k ] = self::normalize( $v );
			}
			return $out;
		}
		return $value;
	}

	/**
	 * Normalize one endpoint definition. The handler class may be the
	 * facade or a route-group class, so only its method name is kept; the
	 * permission callback is kept whole (the access preview maps it).
	 *
	 * @param array $endpoint Endpoint passed to register_rest_route().
	 * @return array
	 */
	private function endpoint( array $endpoint ) {
		if ( isset( $endpoint['callback'] ) ) {
			$this->assertTrue( is_callable( $endpoint['callback'] ), 'route callback is callable' );
			if ( is_array( $endpoint['callback'] ) && 0 !== strpos( (string) $endpoint['callback'][0], 'AI_Site_Connector_REST_' ) ) {
				// Sibling services (extension tools) own their handlers.
				$endpoint['callback'] = implode( '::', $endpoint['callback'] );
			} elseif ( is_array( $endpoint['callback'] ) ) {
				$method = (string) $endpoint['callback'][1];
				$this->assertTrue(
					method_exists( 'AI_Site_Connector_REST_Controller', $method ),
					'facade keeps the public handler ' . $method
				);
				$endpoint['callback'] = 'handler:' . $method;
			}
		}
		if ( isset( $endpoint['permission_callback'] ) && is_array( $endpoint['permission_callback'] ) ) {
			$endpoint['permission_callback'] = implode( '::', $endpoint['permission_callback'] );
		}
		return self::normalize( $endpoint );
	}

	/**
	 * @return array[] One entry per register_rest_route() call, in order.
	 */
	private function capture() {
		$calls = array();
		WP_Mock::userFunction(
			'register_rest_route',
			array(
				'return' => function ( $ns, $route, $args = array(), $override = false ) use ( &$calls ) {
					$calls[] = array( $ns, $route, $args, $override );
					return true;
				},
			)
		);
		\AI_Site_Connector_REST_Controller::register_routes();
		$out = array();
		foreach ( $calls as $call ) {
			list( $ns, $route, $args, $override ) = $call;
			if ( isset( $args['callback'] ) || isset( $args['methods'] ) ) {
				$args = $this->endpoint( $args );
			} else {
				foreach ( $args as $k => $endpoint ) {
					$args[ $k ] = is_array( $endpoint ) && is_int( $k ) ? $this->endpoint( $endpoint ) : self::normalize( $endpoint );
				}
			}
			$out[] = array(
				'namespace' => $ns,
				'route'     => $route,
				'args'      => $args,
				'override'  => $override,
			);
		}
		return $out;
	}

	public function test_registered_routes_match_the_snapshot(): void {
		$routes = $this->capture();
		$this->assertGreaterThan( 40, count( $routes ), 'route inventory unexpectedly small' );
		$json = json_encode( $routes, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
		if ( getenv( 'ASC_UPDATE_ROUTE_SNAPSHOT' ) ) {
			file_put_contents( self::SNAPSHOT, $json );
		}
		$this->assertFileExists( self::SNAPSHOT );
		$this->assertSame( (string) file_get_contents( self::SNAPSHOT ), $json );
	}

	public function test_permission_callbacks_stay_on_the_facade(): void {
		foreach ( $this->capture() as $route ) {
			$endpoints = isset( $route['args']['permission_callback'] ) ? array( $route['args'] ) : array_filter( $route['args'], 'is_int', ARRAY_FILTER_USE_KEY );
			foreach ( $endpoints as $endpoint ) {
				$cb = $endpoint['permission_callback'];
				$this->assertTrue(
					'__return_true' === $cb || 0 === strpos( $cb, 'AI_Site_Connector_REST_Controller::auth_' ),
					$route['route'] . ' permission callback ' . $cb
				);
			}
		}
	}
}
