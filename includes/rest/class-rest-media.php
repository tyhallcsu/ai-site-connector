<?php
/**
 * Media routes: sideload, inline upload, metadata updates, the media audit
 * and duplicate scan.
 *
 * Route group of AI_Site_Connector_REST_Controller (QAL-10). The facade registers
 * this group from register_routes() in the original order and keeps a
 * delegating wrapper for every public method; permission callbacks stay
 * on the facade's shared auth_* helpers.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_REST_Media {

	/**
	 * Register this group's routes (called by AI_Site_Connector_REST_Controller::register_routes()).
	 */
	public static function register_upload_routes() {
		$ns = AI_SITE_CONNECTOR_REST_NAMESPACE;

		register_rest_route(
			$ns,
			'/media/sideload',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'route_media_sideload' ),
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_upload' ),
				'args'                => array(
					'url'                => array( 'type' => 'string', 'required' => true, 'sanitize_callback' => 'esc_url_raw' ),
					'title'              => array( 'type' => 'string' ),
					'alt_text'           => array( 'type' => 'string' ),
					'caption'            => array( 'type' => 'string' ),
					'description'        => array( 'type' => 'string' ),
					'post_id'            => array( 'type' => 'integer', 'default' => 0 ),
					'set_featured_image' => array( 'type' => 'boolean', 'default' => false ),
					'seo_social_image'   => array( 'type' => 'boolean', 'default' => false ),
					'filename_override'  => array( 'type' => 'string' ),
					'idempotency_key'    => array(
						'type'        => 'string',
						'maxLength'   => AI_Site_Connector_Idempotency::MAX_KEY_LENGTH,
						'description' => 'Retry-safe key (e.g. a UUID); also accepted as the Idempotency-Key header. A repeat with the same key and arguments within a day returns the first result.',
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/media/upload',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'route_media_upload_inline' ),
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_upload' ),
				'args'                => array(
					'data'               => array( 'type' => 'string', 'required' => true ),
					'filename'           => array( 'type' => 'string', 'required' => true ),
					'title'              => array( 'type' => 'string' ),
					'alt_text'           => array( 'type' => 'string' ),
					'caption'            => array( 'type' => 'string' ),
					'description'        => array( 'type' => 'string' ),
					'post_id'            => array( 'type' => 'integer', 'minimum' => 0, 'default' => 0 ),
					'set_featured_image' => array( 'type' => 'boolean', 'default' => false ),
					'seo_social_image'   => array( 'type' => 'boolean', 'default' => false ),
					'idempotency_key'    => array(
						'type'        => 'string',
						'maxLength'   => AI_Site_Connector_Idempotency::MAX_KEY_LENGTH,
						'description' => 'Retry-safe key (e.g. a UUID); also accepted as the Idempotency-Key header. A repeat with the same key and arguments within a day returns the first result.',
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/media/metadata',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'route_media_metadata' ),
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_upload' ),
				'args'                => array(
					'items'         => array(
						'type'        => 'array',
						'maxItems'    => AI_Site_Connector_Media::METADATA_MAX_ITEMS,
						// Typed as in the MCP schema so WordPress checks the
						// field types (R44API-01). attachment_id is left
						// untyped: the REST integer type would turn '1e3'
						// into 1000, so Media::update_metadata() checks it
						// strictly and reports it per item.
						'items'       => array(
							'type'       => 'object',
							'required'   => array( 'attachment_id' ),
							'properties' => array(
								'alt_text'    => array( 'type' => 'string' ),
								'title'       => array( 'type' => 'string' ),
								'caption'     => array( 'type' => 'string' ),
								'description' => array( 'type' => 'string' ),
							),
						),
						'description' => 'Attachments to update: [{attachment_id, alt_text?, title?, caption?, description?}].',
					),
					'attachment_id' => array( 'type' => 'integer', 'minimum' => 1 ),
					'alt_text'      => array( 'type' => 'string' ),
					'title'         => array( 'type' => 'string' ),
					'caption'       => array( 'type' => 'string' ),
					'description'   => array( 'type' => 'string' ),
					'dry_run'       => array( 'type' => 'boolean', 'default' => true ),
				),
			)
		);
	}

	/**
	 * Register this group's routes (called by AI_Site_Connector_REST_Controller::register_routes()).
	 */
	public static function register_audit_routes() {
		$ns = AI_SITE_CONNECTOR_REST_NAMESPACE;

		register_rest_route(
			$ns,
			'/media/audit',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_media_audit' ),
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_upload' ),
				'args'                => AI_Site_Connector_REST_Controller::paging_args( AI_Site_Connector_Media_Audit::DEFAULT_LIMIT, AI_Site_Connector_Media_Audit::MAX_LIMIT ) + array(
					'mime'          => array(
						'type'    => 'string',
						'enum'    => array( 'image', 'all' ),
						'default' => 'image',
					),
					'only_issues'   => array(
						'type'    => 'boolean',
						'default' => true,
					),
					'max_dimension' => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => 'Flag images wider or taller than this (px). Default: the big_image_size_threshold (2560). 0 disables.',
					),
					'max_bytes'     => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => 'Flag images larger than this many bytes. Default 1048576. 0 disables.',
					),
					'issue'           => array(
						'type'        => 'string',
						'enum'        => array_merge( array( '' ), AI_Site_Connector_Media_Audit::ISSUES ),
						'default'     => '',
						'description' => 'Only return items with this issue code (summary still counts every issue).',
					),
					'include_context' => array(
						'type'        => 'boolean',
						'default'     => false,
						'description' => 'Add alt_context (image URLs, parent post, text around the image) to missing_alt items, for writing alt text.',
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/media/duplicates',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_media_duplicates' ),
				'permission_callback' => array( 'AI_Site_Connector_REST_Controller', 'auth_upload' ),
				'args'                => array(
					'max_scan'       => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => AI_Site_Connector_Media_Audit::DUP_MAX_SCAN,
						'default' => AI_Site_Connector_Media_Audit::DUP_DEFAULT_SCAN,
					),
					'scan_id'        => array(
						'type'        => 'string',
						'pattern'     => '^([0-9]{14}-[A-Za-z0-9]{8}-u[0-9]+)?$',
						'default'     => '',
						'description' => 'Continue a scan; omit to start one. Repeat until complete is true.',
					),
					'after_id'       => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'default'     => 0,
						'description' => 'No longer supported (scans are library-wide); use scan_id.',
					),
					'max_file_bytes' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => AI_Site_Connector_Media_Audit::DUP_MAX_FILE_BYTES,
						'default' => AI_Site_Connector_Media_Audit::DUP_MAX_FILE_BYTES,
					),
				),
			)
		);
	}

	public static function route_media_sideload( WP_REST_Request $request ) {
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_UPLOAD_MEDIA );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$args = array(
			'url'                => (string) $request->get_param( 'url' ),
			'title'              => (string) $request->get_param( 'title' ),
			'alt_text'           => (string) $request->get_param( 'alt_text' ),
			'caption'            => (string) $request->get_param( 'caption' ),
			'description'        => (string) $request->get_param( 'description' ),
			'post_id'            => (int) $request->get_param( 'post_id' ),
			'set_featured_image' => (bool) $request->get_param( 'set_featured_image' ),
			'seo_social_image'   => (bool) $request->get_param( 'seo_social_image' ),
			'filename_override'  => (string) $request->get_param( 'filename_override' ),
		);
		// Client retries must not download the file twice (FEAT-23).
		$res = self::run_idempotent(
			$request,
			'rest:media_sideload',
			$args,
			function () use ( $args ) {
				return AI_Site_Connector_Media::sideload( $args );
			}
		);
		if ( is_wp_error( $res ) && self::is_idempotency_error( $res ) ) {
			// Nothing was attempted: not a failed upload.
			return $res;
		}
		if ( is_wp_error( $res ) ) {
			AI_Site_Connector_Audit_Log::record(
				'media_upload_failed',
				array(
					'tool'    => AI_Site_Connector_Permissions::TOOL_UPLOAD_MEDIA,
					'status'  => AI_Site_Connector_Audit_Log::STATUS_FAILURE,
					'summary' => 'Media sideload failed: ' . $res->get_error_message(),
					'meta'    => array( 'source_host' => (string) wp_parse_url( $args['url'], PHP_URL_HOST ) ),
				)
			);
			return $res;
		}
		return self::idempotent_response( $res );
	}

	/**
	 * Run an upload once per client idempotency key (FEAT-23, R5API-10).
	 *
	 * The key comes from the Idempotency-Key header or the idempotency_key
	 * parameter; without one $fn simply runs. A base64 "data" argument is
	 * fingerprinted by its SHA-256, so the stored entry never holds the
	 * file and a different file under the same key is still refused.
	 *
	 * @param WP_REST_Request $request   Request.
	 * @param string          $operation Idempotency operation name.
	 * @param array           $args      Upload arguments (fingerprinted).
	 * @param callable        $fn        The upload.
	 * @return mixed|WP_Error
	 */
	public static function run_idempotent( WP_REST_Request $request, $operation, array $args, callable $fn ) {
		$key = (string) $request->get_header( 'idempotency_key' );
		if ( '' === $key && null !== $request->get_param( 'idempotency_key' ) ) {
			$key = (string) $request->get_param( 'idempotency_key' );
		}
		if ( isset( $args['data'] ) ) {
			$args['data'] = 'sha256:' . hash( 'sha256', (string) $args['data'] );
		}
		$replay_args = array(
			'post_id'            => isset( $args['post_id'] ) ? (int) $args['post_id'] : 0,
			'set_featured_image' => ! empty( $args['set_featured_image'] ),
		);
		return AI_Site_Connector_Idempotency::run(
			$operation,
			$key,
			$args,
			$fn,
			function ( array $envelope ) use ( $replay_args ) {
				return self::replay_attachment( $envelope, $replay_args );
			}
		);
	}

	/**
	 * Replay of an upload idempotency key (R5SEC-17): the stored envelope
	 * holds only the attachment id, so the upload result is rebuilt from the
	 * attachment as it is now, after an edit_post check for the current
	 * caller. A caller who lost access gets 403, a deleted attachment 404.
	 * A requested featured image that is not set now is reported in
	 * warnings, as the first run would have.
	 *
	 * @param array $envelope Envelope from AI_Site_Connector_Idempotency.
	 * @param array $args     { post_id, set_featured_image } of the request.
	 * @return array|WP_Error Same shape as AI_Site_Connector_Media::sideload().
	 */
	public static function replay_attachment( array $envelope, array $args = array() ) {
		$id   = isset( $envelope['id'] ) ? (int) $envelope['id'] : 0;
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post || 'attachment' !== $post->post_type ) {
			return AI_Site_Connector_Idempotency::replay_missing();
		}
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return AI_Site_Connector_Idempotency::replay_forbidden();
		}
		$meta     = wp_get_attachment_metadata( $id );
		$file     = get_attached_file( $id );
		$warnings = array();
		$parent   = isset( $args['post_id'] ) ? (int) $args['post_id'] : 0;
		if ( $parent > 0 && ! empty( $args['set_featured_image'] ) && (int) get_post_thumbnail_id( $parent ) !== $id ) {
			$warnings[] = sprintf( 'Attachment %d is not the featured image of post %d.', $id, $parent );
		}
		return array(
			'attachment_id' => $id,
			'url'           => (string) wp_get_attachment_url( $id ),
			'mime_type'     => (string) $post->post_mime_type,
			'filename'      => is_string( $file ) && '' !== $file ? wp_basename( $file ) : '',
			'metadata'      => is_array( $meta ) ? $meta : array(),
			'parent_post'   => (int) $post->post_parent,
			'warnings'      => $warnings,
		);
	}

	/**
	 * Whether an error came from the idempotency guard (nothing was attempted).
	 *
	 * @param WP_Error $error Error.
	 * @return bool
	 */
	private static function is_idempotency_error( WP_Error $error ) {
		return in_array( $error->get_error_code(), array( 'asc_invalid_idempotency_key', 'asc_idempotency_key_reused', 'asc_idempotency_in_progress', 'asc_idempotency_replay_forbidden', 'asc_idempotency_replay_missing' ), true );
	}

	/**
	 * REST response for an upload result, flagged when it was replayed.
	 *
	 * @param mixed $res Upload result.
	 * @return WP_REST_Response
	 */
	private static function idempotent_response( $res ) {
		$response = rest_ensure_response( $res );
		if ( AI_Site_Connector_Idempotency::last_replayed() ) {
			$response->header( 'Idempotent-Replayed', 'true' );
		}
		return $response;
	}

	public static function route_media_upload_inline( WP_REST_Request $request ) {
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_UPLOAD_MEDIA );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$args = array(
			'data'               => (string) $request->get_param( 'data' ),
			'filename'           => (string) $request->get_param( 'filename' ),
			'title'              => (string) $request->get_param( 'title' ),
			'alt_text'           => (string) $request->get_param( 'alt_text' ),
			'caption'            => (string) $request->get_param( 'caption' ),
			'description'        => (string) $request->get_param( 'description' ),
			'post_id'            => (int) $request->get_param( 'post_id' ),
			'set_featured_image' => (bool) $request->get_param( 'set_featured_image' ),
			'seo_social_image'   => (bool) $request->get_param( 'seo_social_image' ),
		);
		// Base64 uploads are the slowest calls and the most often retried (R5API-10).
		$res = self::run_idempotent(
			$request,
			'rest:media_upload_inline',
			$args,
			function () use ( $args ) {
				return AI_Site_Connector_Media::upload_inline( $args );
			}
		);
		if ( is_wp_error( $res ) && self::is_idempotency_error( $res ) ) {
			// Nothing was attempted: not a failed upload.
			return $res;
		}
		if ( is_wp_error( $res ) ) {
			AI_Site_Connector_Audit_Log::record(
				'media_upload_failed',
				array(
					'tool'    => AI_Site_Connector_Permissions::TOOL_UPLOAD_MEDIA,
					'status'  => AI_Site_Connector_Audit_Log::STATUS_FAILURE,
					'summary' => 'Inline media upload failed: ' . $res->get_error_message(),
					'meta'    => array( 'source' => 'inline' ),
				)
			);
			return $res;
		}
		return self::idempotent_response( $res );
	}

	public static function route_media_metadata( WP_REST_Request $request ) {
		// The tool permission for real writes is enforced inside the service,
		// so dry runs stay available to anyone who can upload files.
		$res = AI_Site_Connector_Media::update_metadata(
			array(
				'items'   => self::media_metadata_items( $request->get_params() ),
				'dry_run' => (bool) $request->get_param( 'dry_run' ),
			)
		);
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	}

	/**
	 * The items of a media metadata update: the items list, or one item
	 * built from attachment_id plus top-level fields.
	 *
	 * @param array $params Request parameters.
	 * @return array
	 */
	public static function media_metadata_items( array $params ) {
		if ( ! empty( $params['items'] ) && is_array( $params['items'] ) ) {
			return array_values( $params['items'] );
		}
		if ( empty( $params['attachment_id'] ) ) {
			return array();
		}
		$item = array( 'attachment_id' => (int) $params['attachment_id'] );
		foreach ( AI_Site_Connector_Media::METADATA_FIELDS as $field ) {
			if ( isset( $params[ $field ] ) ) {
				$item[ $field ] = $params[ $field ];
			}
		}
		return array( $item );
	}

	public static function route_media_audit( WP_REST_Request $request ) {
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_EXPORT_MANIFEST );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$args = array(
			'limit'       => (int) $request->get_param( 'limit' ),
			'offset'      => (int) $request->get_param( 'offset' ),
			'after_id'    => (int) $request->get_param( 'after_id' ),
			'mime'        => (string) $request->get_param( 'mime' ),
			'only_issues'     => (bool) $request->get_param( 'only_issues' ),
			'issue'           => (string) $request->get_param( 'issue' ),
			'include_context' => (bool) $request->get_param( 'include_context' ),
		);
		foreach ( array( 'max_dimension', 'max_bytes' ) as $k ) {
			if ( null !== $request->get_param( $k ) ) {
				$args[ $k ] = (int) $request->get_param( $k );
			}
		}
		$res = AI_Site_Connector_Media_Audit::audit( $args );
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	}

	public static function route_media_duplicates( WP_REST_Request $request ) {
		$check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_EXPORT_MANIFEST );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$res = AI_Site_Connector_Media_Audit::duplicates(
			array(
				'scan_id'        => (string) $request->get_param( 'scan_id' ),
				'max_scan'       => (int) $request->get_param( 'max_scan' ),
				'after_id'       => (int) $request->get_param( 'after_id' ),
				'max_file_bytes' => (int) $request->get_param( 'max_file_bytes' ),
			)
		);
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	}
}
