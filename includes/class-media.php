<?php
/**
 * Safe media upload tool with SEO metadata.
 *
 * Accepts a remote URL, downloads it, validates the mime type, sanitises
 * the filename, inserts an attachment, sets title/alt/caption/description,
 * optionally attaches to a post and sets as featured image, and (with
 * separate permission) writes Rank Math / Yoast social-image meta on the
 * parent post.
 *
 * Two upload paths, both ending in wp_handle_sideload() on a real file on
 * disk so WordPress mime-checks the bytes:
 *   - sideload(): download a public URL (SSRF-guarded).
 *   - upload_inline(): base64 bytes sent in the request (FEAT-24), for
 *     images an AI client generated that have no public URL. Decoded with
 *     sodium_base642bin() (core polyfills it), never the PHP base64 decoder.
 *
 * update_metadata() (FEAT-04) edits alt text, title, caption and
 * description of existing attachments; dry-run by default.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Media {

	public static function register_hooks() {
		// REST routes added by class-rest-controller.php — nothing to hook
		// directly here; keeping the method present for boot symmetry.
	}

	/**
	 * Sideload a URL into the media library with metadata.
	 *
	 * @param array $args {
	 *   @type string $url                Remote URL to fetch. Required.
	 *   @type string $title              Attachment title.
	 *   @type string $alt_text           alt= text.
	 *   @type string $caption            Caption (post_excerpt).
	 *   @type string $description        Long description (post_content).
	 *   @type int    $post_id            Parent post to attach to (post_parent).
	 *   @type bool   $set_featured_image Set as featured image of the parent post.
	 *   @type bool   $seo_social_image   Set as Rank Math / Yoast social image of parent post.
	 *   @type string $filename_override  Optional explicit filename (still sanitised). Without an
	 *                                     extension, the one matching the content is added.
	 * }
	 * @return array|WP_Error  { attachment_id, url, mime_type, metadata, warnings[] } on success.
	 */
	public static function sideload( $args ) {
		$args = wp_parse_args(
			$args,
			array(
				'url'                => '',
				'title'              => '',
				'alt_text'           => '',
				'caption'            => '',
				'description'        => '',
				'post_id'            => 0,
				'set_featured_image' => false,
				'seo_social_image'   => false,
				'filename_override'  => '',
			)
		);

		$url = esc_url_raw( (string) $args['url'] );
		if ( '' === $url ) {
			return new WP_Error( 'rest_invalid_param', __( 'A "url" parameter is required.', 'ai-site-connector' ), array( 'status' => 400 ) );
		}

		$parent = self::check_parent( (int) $args['post_id'] );
		if ( is_wp_error( $parent ) ) {
			return $parent;
		}

		// SSRF guard — verifies scheme + that the host doesn't resolve to a
		// private, loopback, link-local, or reserved IP. See class-url-guard.php.
		$guard = AI_Site_Connector_Url_Guard::check_outbound_safe( $url, 'media_sideload' );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';

		// Never download_url(): it lets the HTTP library follow redirects
		// that only core's wp_http_validate_url() checks. The guarded
		// download re-checks every hop, pins the approved IP and caps size.
		$tmp = AI_Site_Connector_Url_Guard::download( $url, 'media_sideload', self::max_download_bytes(), 30 );
		if ( is_wp_error( $tmp ) ) {
			$data = $tmp->get_error_data();
			if ( 0 === strpos( (string) $tmp->get_error_code(), 'asc_url_' ) || 'asc_download_too_large' === $tmp->get_error_code() ) {
				return $tmp;
			}
			return new WP_Error( 'rest_download_failed', $tmp->get_error_message(), array( 'status' => is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 502 ) );
		}

		// Pick the filename: explicit override → URL path tail → fallback.
		$filename = '';
		if ( '' !== (string) $args['filename_override'] ) {
			$filename = (string) $args['filename_override'];
		} else {
			$path     = (string) wp_parse_url( $url, PHP_URL_PATH );
			$filename = basename( $path );
		}
		if ( '' === pathinfo( $filename, PATHINFO_EXTENSION ) ) {
			// R63API-04: wp_handle_sideload() reads the type from the
			// extension, so a name without one is always refused.
			$filename = self::name_from_content( $tmp, $filename );
			if ( is_wp_error( $filename ) ) {
				wp_delete_file( $tmp );
				return $filename;
			}
		}

		return self::insert_file(
			$tmp,
			$filename,
			$args,
			array(
				'source'      => 'url',
				'source_host' => (string) wp_parse_url( $url, PHP_URL_HOST ),
			)
		);
	}

	/**
	 * Complete a file name that has no extension with the allowed extension
	 * for the file's real type (R63API-04). An unusable or overlong name
	 * becomes "media-" plus random characters.
	 *
	 * @param string $file Downloaded file.
	 * @param string $name Name without an extension; may be empty.
	 * @return string|WP_Error
	 */
	private static function name_from_content( $file, $name ) {
		$ext = self::extension_for_mime( self::detect_mime( $file ) );
		if ( '' === $ext ) {
			return new WP_Error(
				'rest_upload_rejected',
				__( 'The file name has no extension and no allowed file type was recognised from the content. Pass "filename_override" (WP-CLI: --filename) with an extension, e.g. hero.jpg.', 'ai-site-connector' ),
				array( 'status' => 415 )
			);
		}
		$full = sanitize_file_name( trim( $name, '. ' ) . '.' . $ext );
		if ( strlen( $name ) > 150 || '' === pathinfo( $full, PATHINFO_EXTENSION ) ) {
			// Too long, or nothing but the extension survived.
			$full = 'media-' . wp_generate_password( 8, false, false ) . '.' . $ext;
		}
		return $full;
	}

	/**
	 * MIME type read from the file's bytes, never from its name.
	 *
	 * @param string $file File path.
	 * @return string Empty when unknown.
	 */
	private static function detect_mime( $file ) {
		$mime = wp_get_image_mime( $file );
		if ( ! $mime && function_exists( 'finfo_open' ) ) {
			$finfo = finfo_open( FILEINFO_MIME_TYPE );
			$mime  = $finfo ? finfo_file( $finfo, $file ) : '';
		}
		return is_string( $mime ) ? strtolower( $mime ) : '';
	}

	/**
	 * First extension the current user may upload for a MIME type.
	 *
	 * @param string $mime Detected type.
	 * @return string Empty when none matches.
	 */
	private static function extension_for_mime( $mime ) {
		// Core maps application/octet-stream (any unknown binary) to psd. A
		// web page or script is stored only when the caller names it so.
		$never = array( '', 'application/octet-stream', 'text/html', 'application/xhtml+xml', 'text/javascript', 'application/javascript', 'application/x-javascript' );
		if ( in_array( $mime, $never, true ) ) {
			return '';
		}
		foreach ( get_allowed_mime_types() as $extensions => $type ) {
			if ( $type === $mime ) {
				return explode( '|', (string) $extensions )[0];
			}
		}
		return '';
	}

	/**
	 * Upload a file sent inline as base64 (FEAT-24). Same metadata, parent
	 * post checks, mime validation and audit row as sideload().
	 *
	 * @param array $args {
	 *   @type string $data               Base64 bytes; a data: URI prefix is allowed. Required.
	 *   @type string $filename           File name with extension, e.g. hero.png. Required.
	 *   @type string $title              Attachment title.
	 *   @type string $alt_text           alt= text.
	 *   @type string $caption            Caption.
	 *   @type string $description        Description.
	 *   @type int    $post_id            Parent post.
	 *   @type bool   $set_featured_image Set as featured image of the parent post.
	 *   @type bool   $seo_social_image   Set as SEO social image of the parent post.
	 * }
	 * @return array|WP_Error Same shape as sideload().
	 */
	public static function upload_inline( $args ) {
		$args = wp_parse_args(
			$args,
			array(
				'data'               => '',
				'filename'           => '',
				'title'              => '',
				'alt_text'           => '',
				'caption'            => '',
				'description'        => '',
				'post_id'            => 0,
				'set_featured_image' => false,
				'seo_social_image'   => false,
			)
		);

		$filename = sanitize_file_name( wp_basename( (string) $args['filename'] ) );
		if ( '' === $filename || false === strpos( $filename, '.' ) ) {
			return new WP_Error( 'rest_invalid_param', __( 'A "filename" with an extension (e.g. hero.png) is required.', 'ai-site-connector' ), array( 'status' => 400 ) );
		}
		$parent = self::check_parent( (int) $args['post_id'] );
		if ( is_wp_error( $parent ) ) {
			return $parent;
		}

		$bytes = self::decode_base64( (string) $args['data'], self::max_download_bytes() );
		if ( is_wp_error( $bytes ) ) {
			return $bytes;
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';

		$tmp = wp_tempnam( $filename );
		if ( ! $tmp || strlen( $bytes ) !== file_put_contents( $tmp, $bytes ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- temp file handed to wp_handle_sideload().
			if ( $tmp ) {
				wp_delete_file( $tmp );
			}
			return new WP_Error( 'rest_upload_failed', __( 'Could not write the uploaded file to a temporary location.', 'ai-site-connector' ), array( 'status' => 500 ) );
		}

		return self::insert_file(
			$tmp,
			$filename,
			$args,
			array(
				'source'      => 'inline',
				'source_host' => '',
			)
		);
	}

	/**
	 * Decode base64 upload data without the PHP base64 decoder (forbidden by the
	 * plugin's security grep). Accepts standard or URL-safe alphabets, with
	 * or without padding, an optional data: URI prefix and whitespace.
	 *
	 * @param string $data      Encoded data.
	 * @param int    $max_bytes Largest decoded size accepted.
	 * @return string|WP_Error Decoded bytes.
	 */
	public static function decode_base64( $data, $max_bytes ) {
		$data = (string) $data;
		if ( 1 === preg_match( '#^data:[a-z0-9.+/-]*(;[a-z0-9=.+-]+)*;base64,#i', $data, $m ) ) {
			$data = substr( $data, strlen( $m[0] ) );
		}
		$data = (string) preg_replace( '/\s+/', '', $data );
		if ( '' === $data ) {
			return new WP_Error( 'rest_invalid_param', __( 'A "data" parameter with base64 file content is required.', 'ai-site-connector' ), array( 'status' => 400 ) );
		}
		// Refuse before decoding: 4 encoded characters carry 3 bytes.
		if ( strlen( $data ) > (int) ( ceil( $max_bytes / 3 ) * 4 ) ) {
			return new WP_Error(
				'asc_upload_too_large',
				/* translators: %d: maximum size in bytes */
				sprintf( __( 'The file is larger than the %d-byte upload limit.', 'ai-site-connector' ), (int) $max_bytes ),
				array( 'status' => 413, 'max_bytes' => (int) $max_bytes )
			);
		}
		if ( ! function_exists( 'sodium_base642bin' ) ) {
			return new WP_Error( 'asc_base64_unavailable', __( 'This server cannot decode base64 uploads (sodium is unavailable). Upload from a URL instead.', 'ai-site-connector' ), array( 'status' => 501 ) );
		}
		// sodium variants: 1 original, 3 original unpadded, 5 URL-safe, 7 URL-safe unpadded.
		$variant = ( false !== strpbrk( $data, '-_' ) ? 5 : 1 ) + ( '=' === substr( $data, -1 ) ? 0 : 2 );
		try {
			$bytes = sodium_base642bin( $data, $variant, '' );
		} catch ( Throwable $e ) {
			$bytes = false;
		}
		if ( ! is_string( $bytes ) || '' === $bytes ) {
			return new WP_Error( 'rest_invalid_param', __( '"data" is not valid base64.', 'ai-site-connector' ), array( 'status' => 400 ) );
		}
		if ( strlen( $bytes ) > $max_bytes ) {
			return new WP_Error(
				'asc_upload_too_large',
				/* translators: %d: maximum size in bytes */
				sprintf( __( 'The file is larger than the %d-byte upload limit.', 'ai-site-connector' ), (int) $max_bytes ),
				array( 'status' => 413, 'max_bytes' => (int) $max_bytes )
			);
		}
		return $bytes;
	}

	/**
	 * Attaching to a parent post, setting its featured image or writing its
	 * SEO social-image meta all modify that post — the caller must be
	 * allowed to edit it, not merely to upload files.
	 *
	 * @param int $post_id Parent post ID, 0 for none.
	 * @return true|WP_Error
	 */
	private static function check_parent( $post_id ) {
		if ( $post_id < 0 ) {
			return new WP_Error( 'rest_invalid_param', __( 'Invalid "post_id".', 'ai-site-connector' ), array( 'status' => 400 ) );
		}
		if ( $post_id > 0 && ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error(
				'rest_cannot_edit',
				__( 'You are not allowed to attach media to this post.', 'ai-site-connector' ),
				array( 'status' => rest_authorization_required_code(), 'post_id' => $post_id )
			);
		}
		return true;
	}

	/**
	 * Move a temp file into uploads, create the attachment, apply metadata
	 * and parent-post options, and write the audit row.
	 *
	 * @param string $tmp      Temp file (consumed).
	 * @param string $filename Requested file name.
	 * @param array  $args     Parsed sideload()/upload_inline() args.
	 * @param array  $source   { source: url|inline, source_host }.
	 * @return array|WP_Error
	 */
	private static function insert_file( $tmp, $filename, array $args, array $source ) {
		$filename   = sanitize_file_name( $filename );
		$file_array = array(
			'name'     => $filename,
			'tmp_name' => $tmp,
		);

		$sideloaded = wp_handle_sideload(
			$file_array,
			array(
				'test_form' => false,
			)
		);

		if ( isset( $sideloaded['error'] ) ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'rest_upload_rejected', (string) $sideloaded['error'], array( 'status' => 415 ) );
		}

		$attachment = array(
			'post_mime_type' => isset( $sideloaded['type'] ) ? (string) $sideloaded['type'] : 'application/octet-stream',
			'post_title'     => '' !== (string) $args['title'] ? sanitize_text_field( (string) $args['title'] ) : pathinfo( $filename, PATHINFO_FILENAME ),
			'post_content'   => wp_kses_post( (string) $args['description'] ),
			'post_excerpt'   => sanitize_text_field( (string) $args['caption'] ),
			'post_status'    => 'inherit',
			'post_parent'    => (int) $args['post_id'],
		);

		// R63API-05: core unslashes both the post fields and the meta value.
		$attachment_id = wp_insert_attachment( wp_slash( $attachment ), (string) $sideloaded['file'], (int) $args['post_id'], true );
		if ( is_wp_error( $attachment_id ) ) {
			wp_delete_file( (string) $sideloaded['file'] );
			return $attachment_id;
		}

		$meta = wp_generate_attachment_metadata( $attachment_id, (string) $sideloaded['file'] );
		wp_update_attachment_metadata( $attachment_id, $meta );

		if ( '' !== (string) $args['alt_text'] ) {
			update_post_meta( $attachment_id, '_wp_attachment_image_alt', wp_slash( sanitize_text_field( (string) $args['alt_text'] ) ) );
		}

		$warnings = array();

		$featured = array(
			'set'      => false,
			'previous' => null,
		);
		if ( (int) $args['post_id'] > 0 && ! empty( $args['set_featured_image'] ) ) {
			$featured = self::apply_featured_image( (int) $args['post_id'], (int) $attachment_id );
			$warnings = array_merge( $warnings, $featured['warnings'] );
		}

		if ( (int) $args['post_id'] > 0 && ! empty( $args['seo_social_image'] ) ) {
			$seo_check = AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_UPDATE_SEO );
			if ( is_wp_error( $seo_check ) ) {
				$warnings[] = 'SEO social image not set: ' . $seo_check->get_error_message();
			} else {
				$seo_warn = self::apply_seo_social_image( (int) $args['post_id'], (int) $attachment_id );
				$warnings = array_merge( $warnings, $seo_warn );
			}
		}

		$result = array(
			'attachment_id' => (int) $attachment_id,
			'url'           => (string) wp_get_attachment_url( $attachment_id ),
			'mime_type'     => (string) $attachment['post_mime_type'],
			'filename'      => $filename,
			'metadata'      => is_array( $meta ) ? $meta : array(),
			'parent_post'   => (int) $args['post_id'],
			'warnings'      => $warnings,
		);

		AI_Site_Connector_Audit_Log::record(
			'media_uploaded',
			array(
				'tool'        => AI_Site_Connector_Permissions::TOOL_UPLOAD_MEDIA,
				'status'      => AI_Site_Connector_Audit_Log::STATUS_SUCCESS,
				'target_type' => 'attachment',
				'target_id'   => (int) $attachment_id,
				'summary'     => sprintf(
					'Uploaded %s (%s) → attachment %d',
					$filename,
					(string) $attachment['post_mime_type'],
					(int) $attachment_id
				),
				'meta'        => array(
					'parent_post'        => (int) $args['post_id'],
					'set_featured_image' => (bool) $args['set_featured_image'],
					'featured_image_set' => (bool) $featured['set'],
					'previous_thumbnail' => $featured['previous'],
					'seo_social_image'   => (bool) $args['seo_social_image'],
					'mime_type'          => (string) $attachment['post_mime_type'],
					'warning_count'      => count( $warnings ),
					'source'             => (string) $source['source'],
					'source_host'        => (string) $source['source_host'],
				),
			)
		);

		return $result;
	}

	/**
	 * Set the uploaded attachment as the parent post's featured image.
	 *
	 * Changing a featured image through wp_update_content needs the
	 * write_content tool permission, so the media path needs it too
	 * (R18SEC-03). Like seo_social_image, a missing permission is a warning
	 * and the upload itself still succeeds. The previous thumbnail ID is
	 * returned so the caller can write it to the audit row, where it can be
	 * read back to restore the old image (0 means the post had none).
	 *
	 * @param int $post_id       Parent post ID (> 0, edit_post already checked).
	 * @param int $attachment_id New attachment ID.
	 * @return array{set: bool, previous: int|null, warnings: string[]}
	 */
	private static function apply_featured_image( $post_id, $attachment_id ) {
		$out   = array(
			'set'      => false,
			'previous' => null,
			'warnings' => array(),
		);
		$check = AI_Site_Connector_Permissions::require_permission(
			AI_Site_Connector_Permissions::TOOL_WRITE_CONTENT,
			array( 'post_id' => (int) $post_id )
		);
		if ( is_wp_error( $check ) ) {
			$out['warnings'][] = 'Featured image not set: ' . $check->get_error_message();
			return $out;
		}

		$out['previous'] = (int) get_post_thumbnail_id( (int) $post_id );
		if ( ! set_post_thumbnail( (int) $post_id, (int) $attachment_id ) ) {
			$out['warnings'][] = sprintf( 'Failed to set attachment %d as featured image of post %d.', (int) $attachment_id, (int) $post_id );
			return $out;
		}
		$out['set'] = true;
		return $out;
	}

	/** Most attachments one update_metadata() call accepts. */
	const METADATA_MAX_ITEMS = 100;

	/** Editable attachment fields: argument => storage. */
	const METADATA_FIELDS = array( 'alt_text', 'title', 'caption', 'description' );

	/**
	 * Update alt text, title, caption and/or description of existing
	 * attachments (FEAT-04). DRY-RUN BY DEFAULT: returns the before/after
	 * diff per attachment without writing.
	 *
	 * Each item is checked on its own: the attachment must exist and the
	 * caller must be able to edit it (edit_post). Invalid items are reported
	 * and skipped; valid items are still applied. Dry runs need the
	 * read_content tool permission; real runs need upload_media before any
	 * item is compared (and are refused in read-only mode).
	 *
	 * @param array $args {
	 *   @type array $items   [{ attachment_id, alt_text?, title?, caption?, description? }], 1..100.
	 *   @type bool  $dry_run Default true.
	 * }
	 * @return array|WP_Error { dry_run, applied, reason, summary, items[] }.
	 */
	public static function update_metadata( $args ) {
		$args    = wp_parse_args(
			$args,
			array(
				'items'   => array(),
				'dry_run' => true,
			)
		);
		$dry_run = rest_sanitize_boolean( $args['dry_run'] );
		$items   = $args['items'];
		if ( ! is_array( $items ) || empty( $items ) ) {
			return new WP_Error( 'rest_invalid_param', __( 'Pass "items" (or "attachment_id" plus at least one field).', 'ai-site-connector' ), array( 'status' => 400 ) );
		}
		if ( count( $items ) > self::METADATA_MAX_ITEMS ) {
			return new WP_Error(
				'rest_invalid_param',
				/* translators: %d: maximum number of items */
				sprintf( __( 'At most %d items per call.', 'ai-site-connector' ), self::METADATA_MAX_ITEMS ),
				array( 'status' => 400 )
			);
		}

		// R23SEC-02: a dry run returns each attachment's current alt text,
		// title, caption and description, so it needs read_content
		// (R22SEC-04). R23QA-02: a real run checks upload_media before any
		// item is compared, so a no_op never confirms a guessed value to a
		// caller who holds neither switch.
		$gate = $dry_run
			? AI_Site_Connector_Content_Update::read_gate()
			: AI_Site_Connector_Permissions::require_permission( AI_Site_Connector_Permissions::TOOL_UPLOAD_MEDIA );
		if ( is_wp_error( $gate ) ) {
			return $gate;
		}

		$planned = array();
		$seen    = array();
		foreach ( array_values( $items ) as $index => $item ) {
			$row = self::plan_metadata_item( $item, $seen );
			if ( isset( $row['attachment_id'] ) && $row['attachment_id'] > 0 ) {
				$seen[ $row['attachment_id'] ] = true;
			}
			$row['index'] = $index;
			$planned[]    = $row;
		}

		$would = 0;
		foreach ( $planned as $row ) {
			if ( 'would_update' === $row['status'] ) {
				++$would;
			}
		}

		$out     = array();
		$summary = array(
			'updated'      => 0,
			'would_update' => 0,
			'no_op'        => 0,
			'error'        => 0,
		);
		$written = array();
		foreach ( $planned as $row ) {
			if ( ! $dry_run && 'would_update' === $row['status'] ) {
				$applied = self::apply_metadata_item( $row );
				if ( is_wp_error( $applied ) ) {
					$row['status'] = 'error';
					$row['error']  = array(
						'code'    => $applied->get_error_code(),
						'message' => $applied->get_error_message(),
					);
				} else {
					$row['status'] = 'updated';
					$written[]     = $row['attachment_id'];
				}
			}
			++$summary[ $row['status'] ];
			unset( $row['plan'] );
			$out[] = $row;
		}

		if ( ! empty( $written ) || ( ! $dry_run && $summary['error'] > 0 ) ) {
			AI_Site_Connector_Audit_Log::record(
				empty( $written ) ? 'media_metadata_update_failed' : 'media_metadata_updated',
				array(
					'tool'        => AI_Site_Connector_Permissions::TOOL_UPLOAD_MEDIA,
					'status'      => $summary['error'] > 0 ? AI_Site_Connector_Audit_Log::STATUS_FAILURE : AI_Site_Connector_Audit_Log::STATUS_SUCCESS,
					'target_type' => 'attachment',
					'target_id'   => 1 === count( $written ) ? (int) $written[0] : 0,
					'summary'     => sprintf( 'Media metadata updated on %d attachment(s); %d error(s).', count( $written ), $summary['error'] ),
					'meta'        => array(
						'attachment_ids' => array_slice( $written, 0, self::METADATA_MAX_ITEMS ),
						'error_count'    => $summary['error'],
					),
				)
			);
		}

		if ( $dry_run ) {
			$reason = $would > 0 ? 'dry_run' : ( $summary['error'] > 0 ? 'invalid' : 'no_op' );
		} elseif ( $summary['updated'] > 0 ) {
			$reason = $summary['error'] > 0 ? 'partial' : 'ok';
		} else {
			$reason = $summary['error'] > 0 ? 'invalid' : 'no_op';
		}

		return array(
			'dry_run' => $dry_run,
			'applied' => $summary['updated'] > 0,
			'reason'  => $reason,
			'summary' => $summary,
			'items'   => $out,
		);
	}

	/**
	 * Validate one update_metadata() item and compute its diff.
	 *
	 * @param mixed $item Raw item.
	 * @param array $seen Attachment IDs already in this call.
	 * @return array { attachment_id, status: would_update|no_op|error, diff, error?, plan }.
	 */
	private static function plan_metadata_item( $item, array $seen ) {
		// R44API-01: is_numeric() let '1e3' target attachment 1000 and
		// '12.9' attachment 12; parse as batch post_ids are (R43QA-01).
		$id  = is_array( $item ) && isset( $item['attachment_id'] ) ? AI_Site_Connector_Content_Batch::post_id( $item['attachment_id'] ) : 0;
		$row = array(
			'attachment_id' => $id,
			'status'        => 'error',
			'diff'          => new stdClass(),
		);
		if ( ! is_array( $item ) || $id <= 0 ) {
			return $row + array( 'error' => self::item_error( 'rest_invalid_param', 'attachment_id must be a positive integer.' ) );
		}
		if ( isset( $seen[ $id ] ) ) {
			return $row + array( 'error' => self::item_error( 'rest_invalid_param', 'Duplicate attachment_id in this call.' ) );
		}
		$unknown = array_diff( array_keys( $item ), array_merge( array( 'attachment_id' ), self::METADATA_FIELDS ) );
		if ( ! empty( $unknown ) ) {
			return $row + array( 'error' => self::item_error( 'rest_invalid_param', 'Unknown field(s): ' . implode( ',', array_map( 'sanitize_key', $unknown ) ) . '.' ) );
		}
		$fields = array_intersect_key( $item, array_flip( self::METADATA_FIELDS ) );
		if ( empty( $fields ) ) {
			return $row + array( 'error' => self::item_error( 'rest_invalid_param', 'Give at least one of alt_text, title, caption, description.' ) );
		}
		foreach ( $fields as $key => $value ) {
			// R44API-01: only strings; alt_text false became '' and
			// cleared the alt text. null stays an error too.
			if ( ! is_string( $value ) ) {
				return $row + array( 'error' => self::item_error( 'rest_invalid_param', $key . ' must be a string.' ) );
			}
		}
		$att = get_post( $id );
		if ( ! $att || 'attachment' !== $att->post_type ) {
			return $row + array( 'error' => self::item_error( 'rest_not_found', 'Attachment not found.', 404 ) );
		}
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return $row + array( 'error' => self::item_error( 'rest_cannot_edit', 'You are not allowed to edit this attachment.', rest_authorization_required_code() ) );
		}

		$before = array(
			'alt_text'    => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
			'title'       => (string) $att->post_title,
			'caption'     => (string) $att->post_excerpt,
			'description' => (string) $att->post_content,
		);
		$diff   = array();
		foreach ( $fields as $key => $value ) {
			$after = 'description' === $key ? wp_kses_post( (string) $value ) : sanitize_text_field( (string) $value );
			if ( $after !== $before[ $key ] ) {
				$diff[ $key ] = array(
					'before' => $before[ $key ],
					'after'  => $after,
				);
			}
		}
		$row['diff']   = empty( $diff ) ? new stdClass() : $diff;
		$row['status'] = empty( $diff ) ? 'no_op' : 'would_update';
		$row['plan']   = $diff;
		return $row;
	}

	/**
	 * Write one planned item. Post fields go through wp_update_post() so
	 * core hooks and caches run; alt text is post meta.
	 *
	 * @param array $row Planned row (status would_update).
	 * @return true|WP_Error
	 */
	private static function apply_metadata_item( array $row ) {
		$id      = (int) $row['attachment_id'];
		$columns = array(
			'title'       => 'post_title',
			'caption'     => 'post_excerpt',
			'description' => 'post_content',
		);
		$update  = array();
		foreach ( $columns as $field => $column ) {
			if ( isset( $row['plan'][ $field ] ) ) {
				$update[ $column ] = $row['plan'][ $field ]['after'];
			}
		}
		if ( ! empty( $update ) ) {
			$update['ID'] = $id;
			$res          = wp_update_post( wp_slash( $update ), true );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
		}
		if ( isset( $row['plan']['alt_text'] ) ) {
			$alt = (string) $row['plan']['alt_text']['after'];
			if ( '' === $alt ) {
				delete_post_meta( $id, '_wp_attachment_image_alt' );
			} else {
				update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( $alt ) );
			}
		}
		clean_post_cache( $id );
		return true;
	}

	/**
	 * @param string $code    Error code.
	 * @param string $message Message.
	 * @param int    $status  HTTP-like status.
	 * @return array
	 */
	private static function item_error( $code, $message, $status = 400 ) {
		return array(
			'code'    => $code,
			'message' => $message,
			'status'  => (int) $status,
		);
	}

	/**
	 * Largest remote file sideload() will download, in bytes. Defaults to
	 * the site's upload limit.
	 *
	 * @return int
	 */
	public static function max_download_bytes() {
		$default = function_exists( 'wp_max_upload_size' ) ? (int) wp_max_upload_size() : 0;
		if ( $default <= 0 ) {
			$default = 64 * 1024 * 1024;
		}
		/**
		 * Filter the maximum size of a remote file accepted by media sideload.
		 *
		 * @param int $bytes Default: wp_max_upload_size().
		 */
		return max( 1, (int) apply_filters( 'ai_site_connector_sideload_max_bytes', $default ) );
	}

	/**
	 * Apply social-image / featured-image meta on a parent post for whichever
	 * SEO plugins are active. Yoast and Rank Math both expose stable meta
	 * keys for this; AIOSEO uses its own table and is skipped.
	 *
	 * @return string[] Warnings (empty array on full success).
	 */
	private static function apply_seo_social_image( $post_id, $attachment_id ) {
		$warnings = array();
		$attached = wp_get_attachment_image_src( $attachment_id, 'full' );
		$url      = is_array( $attached ) && isset( $attached[0] ) ? (string) $attached[0] : '';
		$wrote    = 0;

		// Yoast SEO — both Free and Premium read this pair.
		if ( defined( 'WPSEO_VERSION' ) || class_exists( 'WPSEO_Options' ) ) {
			update_post_meta( $post_id, '_yoast_wpseo_opengraph-image', $url );
			update_post_meta( $post_id, '_yoast_wpseo_opengraph-image-id', (int) $attachment_id );
			update_post_meta( $post_id, '_yoast_wpseo_twitter-image', $url );
			update_post_meta( $post_id, '_yoast_wpseo_twitter-image-id', (int) $attachment_id );
			$wrote++;
		}

		// Rank Math.
		if ( class_exists( 'RankMath' ) || defined( 'RANK_MATH_VERSION' ) ) {
			update_post_meta( $post_id, 'rank_math_facebook_image', $url );
			update_post_meta( $post_id, 'rank_math_facebook_image_id', (int) $attachment_id );
			update_post_meta( $post_id, 'rank_math_twitter_image', $url );
			update_post_meta( $post_id, 'rank_math_twitter_image_id', (int) $attachment_id );
			$wrote++;
		}

		// AIOSEO stores in its own table (aioseo_posts). We do not write
		// directly there — it'd be fragile across versions. Surface as warning.
		if ( defined( 'AIOSEO_VERSION' ) || class_exists( '\AIOSEO\Plugin\AIOSEO' ) ) {
			$warnings[] = 'AIOSEO detected but social-image fields not auto-applied (AIOSEO uses a custom table; set the image manually in its post sidebar).';
		}

		if ( 0 === $wrote && empty( $warnings ) ) {
			$warnings[] = 'No supported SEO plugin detected — social image meta was not written.';
		}

		return $warnings;
	}
}
