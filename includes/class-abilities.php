<?php
/**
 * WordPress Abilities API integration (FEAT-26).
 *
 * On WordPress 6.9+ every tools-catalog entry is also registered as a core
 * ability named `ai-site-connector/<tool-name>` (underscores become
 * dashes, e.g. `ai-site-connector/content-inventory`), in the
 * `ai-site-connector` category. That makes the tools available to the
 * official WordPress MCP adapter and other Abilities API clients
 * (`wp_get_ability()->execute()`, REST /wp-abilities/v1) without a second
 * implementation.
 *
 * An ability executes by dispatching the tool's own REST route in-process
 * (rest_do_request), exactly like the plugin's MCP server, so capability
 * checks, tool permissions, read-only mode, per-password restrictions,
 * argument validation and dry-run defaults are those of REST. The
 * permission callback reports the same verdict as GET /tools.
 *
 * Only read-only tools are published to the official MCP adapter
 * (meta.mcp.public) by default; write tools opt in through the
 * `ai_site_connector_ability_mcp_public` filter (R5SEC-07). Every
 * execution is recorded in the audit log.
 *
 * On older WordPress nothing is registered and nothing changes. Turn the
 * integration off with the `ai_site_connector_register_abilities` filter.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Abilities {

	/** Ability namespace and category slug. */
	const NAMESPACE_SLUG = 'ai-site-connector';

	public static function register_hooks() {
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ) );
	}

	/**
	 * Whether abilities should be registered on this site.
	 *
	 * @return bool
	 */
	public static function enabled() {
		/**
		 * Register the connector's tools as WordPress abilities (WP 6.9+).
		 *
		 * @param bool $enabled Default true.
		 */
		return (bool) apply_filters( 'ai_site_connector_register_abilities', true );
	}

	/**
	 * @return void
	 */
	public static function register_category() {
		if ( ! self::enabled() || ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		wp_register_ability_category(
			self::NAMESPACE_SLUG,
			array(
				'label'       => __( 'AI Site Connector', 'ai-site-connector' ),
				'description' => __( 'Site inventory, diagnostics, exports and guarded content, SEO, media and redirect updates from AI Site Connector.', 'ai-site-connector' ),
			)
		);
	}

	/**
	 * @return void
	 */
	public static function register_abilities() {
		if ( ! self::enabled() || ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		foreach ( self::definitions() as $name => $args ) {
			wp_register_ability( $name, $args );
		}
	}

	/**
	 * Ability name for a catalog tool name.
	 *
	 * @param string $tool Catalog name, e.g. content_inventory.
	 * @return string e.g. ai-site-connector/content-inventory.
	 */
	public static function ability_name( $tool ) {
		return self::NAMESPACE_SLUG . '/' . trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $tool ) ), '-' );
	}

	/**
	 * Registration arguments for every catalog tool, keyed by ability name.
	 * Pure apart from the catalog, so it is unit-testable without WordPress.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions() {
		$out = array();
		foreach ( AI_Site_Connector_REST_Controller::tools_catalog() as $tool ) {
			$name   = self::ability_name( $tool['name'] );
			$schema = is_array( $tool['input_schema'] ) ? $tool['input_schema'] : array();
			if ( empty( $schema ) ) {
				$schema = array( 'type' => 'object' );
			}
			// The catalog writes "no properties" as a stdClass so MCP emits
			// {} (API-13), but core's rest_validate_object_value_from_schema()
			// indexes $args['properties'][ $key ] and a stray input key would
			// throw a fatal Error. Pass core an array; drop it when empty so the
			// REST schema never shows [] (additionalProperties still refuses).
			if ( isset( $schema['properties'] ) && is_object( $schema['properties'] ) ) {
				$schema['properties'] = get_object_vars( $schema['properties'] );
			}
			if ( array_key_exists( 'properties', $schema ) && array() === $schema['properties'] ) {
				unset( $schema['properties'] );
			}
			// Callers may omit the input entirely (WP_Ability::normalize_input()).
			if ( ! array_key_exists( 'default', $schema ) ) {
				$schema['default'] = array();
			}
			$read_only = ! empty( $tool['read_only'] );
			$tool_name = (string) $tool['name'];
			$args      = array(
				'label'               => isset( $tool['mcp']['title'] ) ? (string) $tool['mcp']['title'] : ucfirst( str_replace( '_', ' ', $tool_name ) ),
				'description'         => (string) $tool['description'],
				'category'            => self::NAMESPACE_SLUG,
				'input_schema'        => $schema,
				// No output_schema: core would reject a valid response that
				// a loose catalog schema does not describe exactly.
				'execute_callback'    => static function ( $input = array() ) use ( $tool_name ) {
					return AI_Site_Connector_Abilities::execute( $tool_name, $input );
				},
				'permission_callback' => static function () use ( $tool_name ) {
					return AI_Site_Connector_Abilities::permitted( $tool_name );
				},
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => $read_only,
						'destructive' => in_array( $tool['risk_level'], array( 'high', 'destructive' ), true ),
						'idempotent'  => $read_only,
					),
					// Picked up by the official WordPress MCP adapter. Read-only
					// tools only by default (R5SEC-07): see mcp_public().
					'mcp'          => array( 'public' => self::mcp_public( $tool ) ),
				),
			);
			/**
			 * Filter one ability's registration arguments; return null to skip it.
			 *
			 * @param array|null $args Arguments for wp_register_ability().
			 * @param array      $tool Tools catalog entry.
			 */
			$args = apply_filters( 'ai_site_connector_ability_args', $args, $tool );
			if ( is_array( $args ) ) {
				$out[ $name ] = $args;
			}
		}
		return $out;
	}

	/**
	 * Whether the official WordPress MCP adapter may publish a tool
	 * (meta.mcp.public). Read-only tools only by default (R5SEC-07): the
	 * adapter's transport has its own endpoint, so this plugin's MCP Origin
	 * check and MCP tool-call auditing do not apply there. Every ability is
	 * still registered and runs through its REST route with the same
	 * permissions; only the adapter publication is opt-in.
	 *
	 * @param array $tool Tools catalog entry.
	 * @return bool
	 */
	public static function mcp_public( $tool ) {
		$public = ! empty( $tool['read_only'] );
		/**
		 * Publish a tool to the official WordPress MCP adapter.
		 *
		 * Default true for read-only tools and false for every tool that can
		 * write (including dry-run-first tools). Return true to opt a write
		 * tool in, e.g. add_filter( 'ai_site_connector_ability_mcp_public', '__return_true' )
		 * for all of them.
		 *
		 * @param bool  $public Default: whether the tool is read-only.
		 * @param array $tool   Tools catalog entry.
		 */
		return (bool) apply_filters( 'ai_site_connector_ability_mcp_public', $public, $tool );
	}

	/**
	 * Catalog entry by tool name.
	 *
	 * @return array|null
	 */
	private static function tool( $tool_name ) {
		foreach ( AI_Site_Connector_REST_Controller::tools_catalog() as $tool ) {
			if ( $tool['name'] === $tool_name ) {
				return $tool;
			}
		}
		return null;
	}

	/**
	 * Permission callback: the GET /tools verdict for the current user. A
	 * dry-run tool whose write permission is off stays permitted (its dry
	 * runs work; a real write is refused by the route).
	 *
	 * @param string $tool_name Catalog name.
	 * @return bool
	 */
	public static function permitted( $tool_name ) {
		$tool = self::tool( $tool_name );
		if ( null === $tool || ! is_user_logged_in() ) {
			return false;
		}
		$access = AI_Site_Connector_REST_Controller::tool_access( $tool );
		if ( empty( $access['allowed'] ) ) {
			// Core refuses before execute_callback runs, so the denial is
			// audited here. Denied rows are deduplicated and rate-limited
			// per actor by the audit log.
			self::audit( $tool_name, array(), 403, new WP_Error( 'ability_invalid_permissions', '' ), isset( $access['reason'] ) ? (string) $access['reason'] : '' );
		}
		return (bool) $access['allowed'];
	}

	/**
	 * Run a tool through its REST route in-process.
	 *
	 * @param string $tool_name Catalog name.
	 * @param mixed  $input     Validated ability input (object).
	 * @return mixed|WP_Error Route response data.
	 */
	public static function execute( $tool_name, $input ) {
		$tool = self::tool( $tool_name );
		if ( null === $tool ) {
			return new WP_Error( 'ai_site_connector_unknown_tool', 'Unknown tool.', array( 'status' => 404 ) );
		}
		$params = is_array( $input ) ? $input : ( is_object( $input ) ? get_object_vars( $input ) : array() );
		$route  = (string) $tool['route'];
		if ( preg_match_all( '/<([a-z_]+)>/', $route, $vars ) ) {
			foreach ( $vars[1] as $var ) {
				$value = isset( $params[ $var ] ) ? (int) $params[ $var ] : 0;
				if ( $value <= 0 ) {
					return new WP_Error( 'ai_site_connector_invalid_input', sprintf( '%s must be a positive integer.', $var ), array( 'status' => 400 ) );
				}
				$route = str_replace( '<' . $var . '>', (string) $value, $route );
				unset( $params[ $var ] );
			}
		}
		$method  = strtoupper( (string) $tool['method'] );
		$request = new WP_REST_Request( $method, '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . $route );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_body_params( $params );
		}
		// Abilities exist only on WordPress 6.9+, where rest_do_request()
		// always returns a response (errors included).
		$response = rest_do_request( $request );
		self::audit( $tool_name, array_keys( $params ), (int) $response->get_status(), $response->is_error() ? $response->as_error() : null );
		if ( $response->is_error() ) {
			return $response->as_error();
		}
		return $response->get_data();
	}

	/**
	 * Audit one ability execution (R5SEC-07): ability_executed,
	 * ability_denied (401/403, or a refused permission check) or
	 * ability_error. Neither argument values nor route error messages
	 * (which can echo them) are stored: argument names, code and status.
	 *
	 * @param string        $tool_name Catalog name.
	 * @param array         $arg_names Input argument names.
	 * @param int           $status    HTTP status of the route response.
	 * @param WP_Error|null $error     Route error, if any.
	 * @param string        $reason    Tool-access refusal reason, if any.
	 * @return void
	 */
	private static function audit( $tool_name, array $arg_names, $status, $error, $reason = '' ) {
		if ( ! class_exists( 'AI_Site_Connector_Audit_Log' ) ) {
			return;
		}
		$meta = array(
			'source'    => 'abilities_api',
			'ability'   => self::ability_name( $tool_name ),
			'http'      => (int) $status,
			'arg_names' => array_values( array_map( 'strval', $arg_names ) ),
		);
		if ( null === $error ) {
			AI_Site_Connector_Audit_Log::record(
				'ability_executed',
				array(
					/* translators: %s: tool name. */
					'message' => sprintf( __( 'Ability %s executed.', 'ai-site-connector' ), $tool_name ),
					'tool'    => $tool_name,
					'status'  => AI_Site_Connector_Audit_Log::STATUS_SUCCESS,
					'meta'    => $meta,
				)
			);
			return;
		}
		$denied       = in_array( (int) $status, array( 401, 403 ), true );
		$code         = (string) $error->get_error_code();
		$meta['code'] = $code;
		if ( '' !== $reason ) {
			$meta['reason'] = $reason;
		}
		AI_Site_Connector_Audit_Log::record(
			$denied ? 'ability_denied' : 'ability_error',
			array(
				'message' => sprintf(
					/* translators: 1: tool name, 2: error code, 3: HTTP status. */
					__( 'Ability %1$s returned an error: %2$s (%3$d).', 'ai-site-connector' ),
					$tool_name,
					$code,
					(int) $status
				),
				// No error message: route messages can echo argument values.
				'tool'    => $tool_name,
				'status'  => $denied ? AI_Site_Connector_Audit_Log::STATUS_DENIED : AI_Site_Connector_Audit_Log::STATUS_FAILURE,
				'meta'    => $meta,
			)
		);
	}
}
