<?php
/**
 * Media write tools and audit context: metadata update (FEAT-04), alt-text
 * context (FEAT-05), inline base64 upload (FEAT-24), offloaded media
 * (OPS-08) and the full-library disk export (QAL-04).
 *
 * Uses asc_it_attachment() / asc_it_cleanup_attachments() from
 * test-media-audit.php (every test file is loaded before any case runs).
 *
 * @package AI_Site_Connector_Tests
 */

/** A valid 1x1 PNG, base64-encoded. */
const ASC_IT_PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

asc_it(
	'media metadata (FEAT-04): dry run by default, writes only with upload_media, per-item edit checks',
	function () {
		$post   = asc_it_post();
		$ids    = array();
		$ids[]  = $a = asc_it_attachment( 'meta-a.jpg', 'meta-a', array( 'parent' => $post, 'alt' => '' ) );
		$ids[]  = $b = asc_it_attachment( 'meta-b.jpg', 'meta-b', array( 'parent' => $post, 'title' => 'Old title' ) );
		$author = asc_it_user( 'author' );
		try {
			$items = array(
				array( 'attachment_id' => $a, 'alt_text' => 'A red bicycle leaning on a brick wall' ),
				array( 'attachment_id' => $b, 'title' => 'New title', 'alt_text' => 'Alt text' ),
				array( 'attachment_id' => 987654321, 'alt_text' => 'nothing' ),
			);

			// Dry run (default): diff, no writes.
			$dry = asc_it_rest( 'POST', '/media/metadata', array( 'items' => $items ) );
			asc_assert_same( 200, $dry->get_status(), 'dry run status: ' . wp_json_encode( $dry->get_data() ) );
			$data = $dry->get_data();
			asc_assert( true === $data['dry_run'] && false === $data['applied'] && 'dry_run' === $data['reason'], 'dry run flags' );
			asc_assert_same( 'would_update', $data['items'][0]['status'], 'item a planned' );
			asc_assert_same( '', $data['items'][0]['diff']['alt_text']['before'], 'item a before' );
			asc_assert_same( 'would_update', $data['items'][1]['status'], 'item b planned' );
			asc_assert( ! isset( $data['items'][1]['diff']['alt_text'] ), 'unchanged alt reported as a change' );
			asc_assert_same( 'error', $data['items'][2]['status'], 'missing attachment not an item error' );
			asc_assert_same( 404, $data['items'][2]['error']['status'], 'missing attachment status' );
			asc_assert_same( '', (string) get_post_meta( $a, '_wp_attachment_image_alt', true ), 'dry run wrote alt text' );
			asc_assert_same( 'Old title', get_post_field( 'post_title', $b ), 'dry run wrote a title' );

			// Real write with upload_media off: refused, nothing written.
			$off = asc_it_with_permissions(
				array( 'upload_media' => false ),
				function () use ( $items ) {
					return asc_it_rest( 'POST', '/media/metadata', array( 'items' => $items, 'dry_run' => false ) );
				}
			);
			asc_assert_same( 403, $off->get_status(), 'write without upload_media' );
			asc_assert_same( '', (string) get_post_meta( $a, '_wp_attachment_image_alt', true ), 'refused write changed alt text' );

			// Real write: valid items applied, invalid ones reported.
			$on = asc_it_with_permissions(
				array( 'upload_media' => true ),
				function () use ( $items ) {
					return asc_it_rest( 'POST', '/media/metadata', array( 'items' => $items, 'dry_run' => false ) );
				}
			);
			asc_assert_same( 200, $on->get_status(), 'write status: ' . wp_json_encode( $on->get_data() ) );
			$data = $on->get_data();
			asc_assert( true === $data['applied'] && 'partial' === $data['reason'], 'partial write flags' );
			asc_assert_same( 2, $data['summary']['updated'], 'updated count' );
			asc_assert_same( 'A red bicycle leaning on a brick wall', get_post_meta( $a, '_wp_attachment_image_alt', true ), 'alt text written' );
			asc_assert_same( 'New title', get_post_field( 'post_title', $b ), 'title written' );

			// Read-only mode blocks real writes.
			update_option( AI_Site_Connector_Permissions::READ_ONLY_OPTION, true );
			try {
				$ro = asc_it_with_permissions(
					array( 'upload_media' => true ),
					function () use ( $a ) {
						return asc_it_rest( 'POST', '/media/metadata', array( 'attachment_id' => $a, 'alt_text' => 'Changed in read-only', 'dry_run' => false ) );
					}
				);
			} finally {
				delete_option( AI_Site_Connector_Permissions::READ_ONLY_OPTION );
			}
			asc_assert_same( 403, $ro->get_status(), 'write in read-only mode' );
			asc_assert_same( 'A red bicycle leaning on a brick wall', get_post_meta( $a, '_wp_attachment_image_alt', true ), 'read-only write changed alt' );

			// An author cannot edit someone else's attachment.
			$denied = asc_it_as_user(
				$author,
				function () use ( $a ) {
					return asc_it_with_permissions(
						array( 'upload_media' => true ),
						function () use ( $a ) {
							return asc_it_rest( 'POST', '/media/metadata', array( 'attachment_id' => $a, 'alt_text' => 'Hijacked', 'dry_run' => false ) );
						}
					);
				}
			);
			$data = $denied->get_data();
			asc_assert( isset( $data['items'][0]['status'] ) && 'error' === $data['items'][0]['status'], 'author edit not refused: ' . wp_json_encode( $data ) );
			asc_assert_same( 'rest_cannot_edit', $data['items'][0]['error']['code'], 'author refusal code' );
			asc_assert_same( 'A red bicycle leaning on a brick wall', get_post_meta( $a, '_wp_attachment_image_alt', true ), 'author changed alt text' );

			// MCP: single-attachment form, dry run by default.
			$mcp = asc_it_mcp_call( 'wp_update_media_metadata', array( 'attachment_id' => $b, 'caption' => 'A new caption' ) );
			asc_assert( ! $mcp['is_error'], 'MCP dry run failed: ' . wp_json_encode( $mcp['data'] ) );
			asc_assert_same( 'would_update', $mcp['data']['items'][0]['status'], 'MCP dry run item' );
			asc_assert( 'A new caption' !== get_post_field( 'post_excerpt', $b ), 'MCP dry run wrote' );

			$empty = asc_it_rest( 'POST', '/media/metadata', array() );
			asc_assert_same( 400, $empty->get_status(), 'no items' );
		} finally {
			asc_it_cleanup_attachments( $ids );
			wp_delete_post( $post, true );
			asc_it_delete_user( $author );
		}
	}
);

asc_it(
	'media metadata (R44API-01): a non-whole attachment_id or a non-string field is an error, not a retarget or a cleared alt text',
	function () {
		$a = asc_it_attachment( 'meta-strict.jpg', 'meta-strict', array( 'alt' => 'Keep me' ) );
		try {
			$check = function ( $items ) {
				return asc_it_with_permissions(
					array( 'upload_media' => true ),
					function () use ( $items ) {
						return asc_it_rest( 'POST', '/media/metadata', array( 'items' => $items, 'dry_run' => false ) );
					}
				);
			};

			// is_numeric() turned '<id>e0' and '<id>.9' into <id>.
			foreach ( array( $a . 'e0', $a . '.9', $a + 0.9 ) as $id ) {
				$res  = $check( array( array( 'attachment_id' => $id, 'alt_text' => 'Retargeted' ) ) );
				$data = $res->get_data();
				asc_assert_same( 200, $res->get_status(), 'id ' . var_export( $id, true ) . ': ' . wp_json_encode( $data ) );
				asc_assert_same( 'error', $data['items'][0]['status'], 'id ' . var_export( $id, true ) . ' not an item error' );
				asc_assert_same( 0, $data['items'][0]['attachment_id'], 'id ' . var_export( $id, true ) . ' parsed' );
				asc_assert_same( 'Keep me', get_post_meta( $a, '_wp_attachment_image_alt', true ), 'id ' . var_export( $id, true ) . ' wrote alt text' );
			}

			// REST now types the item fields: alt_text false is refused.
			foreach ( array( false, 0, null ) as $value ) {
				$res = $check( array( array( 'attachment_id' => $a, 'alt_text' => $value ) ) );
				asc_assert_same( 400, $res->get_status(), 'REST alt_text ' . var_export( $value, true ) . ': ' . wp_json_encode( $res->get_data() ) );
				asc_assert_same( 'Keep me', get_post_meta( $a, '_wp_attachment_image_alt', true ), 'REST alt_text ' . var_export( $value, true ) . ' changed alt text' );
			}
			$res = $check( array( array( 'alt_text' => 'No id' ) ) );
			asc_assert_same( 400, $res->get_status(), 'REST item without attachment_id' );

			// The service (WP-CLI --items-file passes decoded JSON as is)
			// reports a non-string field per item.
			$res = asc_it_with_permissions(
				array( 'upload_media' => true ),
				function () use ( $a ) {
					return AI_Site_Connector_Media::update_metadata(
						array(
							'items'   => array( array( 'attachment_id' => $a, 'alt_text' => false ) ),
							'dry_run' => false,
						)
					);
				}
			);
			asc_assert( is_array( $res ), 'service call failed: ' . wp_json_encode( $res ) );
			asc_assert_same( 'error', $res['items'][0]['status'], 'service alt_text false not an item error' );
			asc_assert_same( 'alt_text must be a string.', $res['items'][0]['error']['message'], 'service error message' );
			asc_assert_same( 'Keep me', get_post_meta( $a, '_wp_attachment_image_alt', true ), 'service alt_text false cleared alt text' );

			// A digit string and a whole float still work.
			$res = $check( array( array( 'attachment_id' => (string) $a, 'alt_text' => 'Digit string' ) ) );
			asc_assert_same( 'updated', $res->get_data()['items'][0]['status'], 'digit-string id: ' . wp_json_encode( $res->get_data() ) );
			$res = $check( array( array( 'attachment_id' => (float) $a, 'alt_text' => 'Whole float' ) ) );
			asc_assert_same( 'updated', $res->get_data()['items'][0]['status'], 'whole-float id: ' . wp_json_encode( $res->get_data() ) );
			asc_assert_same( 'Whole float', get_post_meta( $a, '_wp_attachment_image_alt', true ), 'whole-float id write' );
		} finally {
			asc_it_cleanup_attachments( array( $a ) );
		}
	}
);

asc_it(
	'media audit (FEAT-05): include_context gives image URLs, parent and surrounding text for missing_alt items; issue filter',
	function () {
		$post = asc_it_post( array( 'post_title' => 'Bike repair guide' ) );
		$ids  = array();
		try {
			$ids[] = $img = asc_it_attachment( 'context-bike.jpg', 'context-bike', array( 'parent' => $post, 'alt' => '' ) );
			$ids[] = $ok  = asc_it_attachment( 'context-ok.jpg', 'context-ok', array( 'parent' => $post ) );
			wp_update_post(
				array(
					'ID'           => $post,
					'post_content' => '<p>First remove the rear wheel.</p><!-- wp:image {"id":' . $img . '} --><figure class="wp-block-image"><img src="https://example.com/context-bike.jpg" class="wp-image-' . $img . '"/><figcaption>Caption here</figcaption></figure><!-- /wp:image --><p>Then patch the inner tube.</p>',
				)
			);

			$plain = AI_Site_Connector_Media_Audit::audit( array( 'limit' => 500, 'mime' => 'all' ) );
			$items = asc_it_audit_by_id( $plain );
			asc_assert( ! isset( $items[ $img ]['alt_context'] ), 'alt_context returned without include_context' );

			$res   = AI_Site_Connector_Media_Audit::audit( array( 'limit' => 500, 'mime' => 'all', 'include_context' => true, 'issue' => 'missing_alt' ) );
			$items = asc_it_audit_by_id( $res );
			asc_assert( isset( $items[ $img ] ), 'missing_alt image not listed' );
			asc_assert( ! isset( $items[ $ok ] ), 'issue filter kept an image with alt text' );
			foreach ( $res['items'] as $item ) {
				asc_assert( in_array( 'missing_alt', $item['issues'], true ), 'issue filter returned another issue' );
			}
			$ctx = $items[ $img ]['alt_context'];
			asc_assert( '' !== $ctx['image_url'] && '' !== $ctx['full_url'], 'image URLs missing' );
			asc_assert_same( $post, $ctx['parent']['id'], 'parent id' );
			asc_assert_same( 'Bike repair guide', $ctx['parent']['title'], 'parent title' );
			asc_assert( false !== strpos( $ctx['text_before'], 'remove the rear wheel' ), 'text before: ' . $ctx['text_before'] );
			asc_assert( false !== strpos( $ctx['text_after'], 'patch the inner tube' ), 'text after: ' . $ctx['text_after'] );
			asc_assert( false === strpos( $ctx['text_after'], 'Caption here' ), 'figure caption leaked into text after' );

			$bad = AI_Site_Connector_Media_Audit::audit( array( 'issue' => 'not_an_issue' ) );
			asc_assert( is_wp_error( $bad ), 'unknown issue accepted' );

			$rest = asc_it_rest( 'GET', '/media/audit', array( 'include_context' => true, 'issue' => 'missing_alt', 'mime' => 'all', 'limit' => 500 ) );
			asc_assert_same( 200, $rest->get_status(), 'REST include_context' );
			$rest_items = asc_it_audit_by_id( $rest->get_data() );
			asc_assert( isset( $rest_items[ $img ]['alt_context']['parent'] ), 'REST alt_context' );
		} finally {
			asc_it_cleanup_attachments( $ids );
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'media audit (OPS-08): offloaded media is storage=offloaded, not missing_file; duplicates report it as offloaded',
	function () {
		$ids = array();
		try {
			$ids[] = $local   = asc_it_attachment( 'offload-local.jpg', 'offload-local' );
			$ids[] = $s3      = asc_it_attachment( 'offload-s3.jpg', 'offload-s3' );
			$ids[] = $cdn     = asc_it_attachment( 'offload-cdn.jpg', 'offload-cdn' );
			$ids[] = $missing = asc_it_attachment( 'offload-missing.jpg', 'offload-missing' );
			$ids[] = $largefs = asc_it_attachment( 'offload-largefs.jpg', 'offload-largefs' );
			foreach ( array( $s3, $cdn, $missing, $largefs ) as $id ) {
				unlink( get_attached_file( $id ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
			// WP Offload Media (legacy meta).
			update_post_meta( $s3, 'amazonS3_info', array( 'bucket' => 'example-bucket', 'key' => 'offload-s3.jpg' ) );

			$cdn_url = function ( $url, $id ) use ( $cdn ) {
				return (int) $id === $cdn ? 'https://cdn.example.org/offload-cdn.jpg' : $url;
			};
			$largefs_filter = function ( $offloaded, $id ) use ( $largefs ) {
				return (int) $id === $largefs ? true : $offloaded;
			};
			add_filter( 'wp_get_attachment_url', $cdn_url, 10, 2 );
			add_filter( 'ai_site_connector_media_is_offloaded', $largefs_filter, 10, 2 );
			try {
				$res = AI_Site_Connector_Media_Audit::audit( array( 'limit' => 500, 'mime' => 'all', 'only_issues' => false ) );
				$dup = asc_it_duplicates();
			} finally {
				remove_filter( 'wp_get_attachment_url', $cdn_url, 10 );
				remove_filter( 'ai_site_connector_media_is_offloaded', $largefs_filter, 10 );
			}
			$items = asc_it_audit_by_id( $res );
			asc_assert_same( 'local', $items[ $local ]['storage'], 'local storage' );
			foreach ( array( 's3' => $s3, 'cdn' => $cdn, 'largefs' => $largefs ) as $label => $id ) {
				asc_assert_same( 'offloaded', $items[ $id ]['storage'], $label . ' storage' );
				asc_assert( ! in_array( 'missing_file', $items[ $id ]['issues'], true ), $label . ' flagged missing_file' );
			}
			asc_assert_same( 'missing', $items[ $missing ]['storage'], 'missing storage' );
			asc_assert( in_array( 'missing_file', $items[ $missing ]['issues'], true ), 'really missing file not flagged' );
			asc_assert( $res['offloaded'] >= 3, 'offloaded count' );

			asc_assert( ! is_wp_error( $dup ), 'duplicate scan failed' );
			$reasons = array_column( $dup['unreadable'], 'reason', 'attachment_id' );
			asc_assert_same( 'offloaded', $reasons[ $s3 ], 'duplicates: offloaded reason' );
			asc_assert_same( 'missing_file', $reasons[ $missing ], 'duplicates: missing reason' );
		} finally {
			asc_it_cleanup_attachments( $ids );
		}
	}
);

asc_it(
	'inline upload (FEAT-24): base64 PNG becomes an attachment; bad data, type mismatch, size and permission are refused',
	function () {
		$created = array();
		try {
			$off = asc_it_with_permissions(
				array( 'upload_media' => false ),
				function () {
					return asc_it_mcp_call( 'wp_upload_media_inline', array( 'data' => ASC_IT_PNG_BASE64, 'filename' => 'dot.png' ) );
				}
			);
			asc_assert( $off['is_error'], 'inline upload ran with upload_media off' );

			asc_it_with_permissions(
				array( 'upload_media' => true ),
				function () use ( &$created ) {
					$ok = asc_it_rest(
						'POST',
						'/media/upload',
						array(
							'data'     => 'data:image/png;base64,' . ASC_IT_PNG_BASE64,
							'filename' => 'generated-dot.png',
							'alt_text' => 'A single grey pixel',
							'title'    => 'Generated dot',
						)
					);
					asc_assert_same( 200, $ok->get_status(), 'inline upload: ' . wp_json_encode( $ok->get_data() ) );
					$data      = $ok->get_data();
					$created[] = (int) $data['attachment_id'];
					asc_assert_same( 'image/png', $data['mime_type'], 'mime type' );
					asc_assert_same( 'A single grey pixel', get_post_meta( $data['attachment_id'], '_wp_attachment_image_alt', true ), 'alt text' );
					asc_assert_same( 'Generated dot', get_post_field( 'post_title', $data['attachment_id'] ), 'title' );
					asc_assert( is_file( get_attached_file( $data['attachment_id'] ) ), 'file not stored' );

					$mcp = asc_it_mcp_call( 'wp_upload_media_inline', array( 'data' => rtrim( strtr( ASC_IT_PNG_BASE64, '+/', '-_' ), '=' ), 'filename' => 'urlsafe-dot.png' ) );
					asc_assert( ! $mcp['is_error'], 'MCP URL-safe unpadded upload: ' . wp_json_encode( $mcp['data'] ) );
					$created[] = (int) $mcp['data']['attachment_id'];

					$bad = asc_it_rest( 'POST', '/media/upload', array( 'data' => '%%% not base64 %%%', 'filename' => 'x.png' ) );
					asc_assert_same( 400, $bad->get_status(), 'invalid base64' );

					$noext = asc_it_rest( 'POST', '/media/upload', array( 'data' => ASC_IT_PNG_BASE64, 'filename' => 'noextension' ) );
					asc_assert_same( 400, $noext->get_status(), 'filename without extension' );

					$php = asc_it_rest( 'POST', '/media/upload', array( 'data' => base64_encode( '<?php echo 1;' ), 'filename' => 'shell.php' ) );
					asc_assert( $php->get_status() >= 400, 'PHP upload accepted' );

					$big = asc_it_with_filter(
						'ai_site_connector_sideload_max_bytes',
						function () {
							return 10;
						},
						function () {
							return asc_it_rest( 'POST', '/media/upload', array( 'data' => ASC_IT_PNG_BASE64, 'filename' => 'big.png' ) );
						}
					);
					asc_assert_same( 413, $big->get_status(), 'oversized upload' );
				}
			);
		} finally {
			foreach ( $created as $id ) {
				if ( $id > 0 ) {
					wp_delete_attachment( $id, true );
				}
			}
		}
	}
);

asc_it(
	'inline upload (R5API-10): an idempotency_key makes a retried base64 upload return the first attachment',
	function () {
		$created = array();
		try {
			asc_it_with_permissions(
				array( 'upload_media' => true ),
				function () use ( &$created ) {
					$key  = 'asc-it-inline-' . wp_generate_password( 12, false );
					$args = array(
						'data'            => ASC_IT_PNG_BASE64,
						'filename'        => 'idem-dot.png',
						'title'           => 'ASC IT inline idem',
						'idempotency_key' => $key,
					);
					$first = asc_it_rest( 'POST', '/media/upload', $args );
					asc_assert_same( 200, $first->get_status(), 'inline upload: ' . wp_json_encode( $first->get_data() ) );
					$created[] = (int) $first->get_data()['attachment_id'];

					$retry = asc_it_rest( 'POST', '/media/upload', $args );
					asc_assert_same( 200, $retry->get_status(), 'retry: ' . wp_json_encode( $retry->get_data() ) );
					$created[] = (int) $retry->get_data()['attachment_id'];
					asc_assert_same( $created[0], $created[1], 'retry created a second attachment' );
					$headers = $retry->get_headers();
					asc_assert_same( 'true', isset( $headers['Idempotent-Replayed'] ) ? $headers['Idempotent-Replayed'] : null, 'replay not flagged' );

					// The header form is the same key.
					$req = new WP_REST_Request( 'POST', '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/media/upload' );
					$req->set_header( 'Idempotency-Key', $key );
					$req->set_body_params( array_diff_key( $args, array( 'idempotency_key' => true ) ) );
					$header = asc_it_response( rest_do_request( $req ) );
					asc_assert_same( 200, $header->get_status(), 'header retry: ' . wp_json_encode( $header->get_data() ) );
					$created[] = (int) $header->get_data()['attachment_id'];
					asc_assert_same( $created[0], $created[2], 'header retry created a second attachment' );

					// Same key, different bytes: refused, nothing uploaded.
					$other = asc_it_rest( 'POST', '/media/upload', array_merge( $args, array( 'data' => base64_encode( 'GIF89a' . str_repeat( "\0", 32 ) ) ) ) );
					asc_assert_same( 422, $other->get_status(), 'key reused with other data' );
					asc_assert_same( 'asc_idempotency_key_reused', $other->get_data()['code'], 'reuse code' );

					// MCP passes the key through to the same route.
					$mcp_key = 'asc-it-mcp-inline-' . wp_generate_password( 12, false );
					$mcp     = array(
						'data'            => ASC_IT_PNG_BASE64,
						'filename'        => 'idem-mcp-dot.png',
						'idempotency_key' => $mcp_key,
					);
					$one = asc_it_mcp_call( 'wp_upload_media_inline', $mcp );
					asc_assert( ! $one['is_error'], 'mcp inline upload failed: ' . wp_json_encode( $one['data'] ) );
					$two = asc_it_mcp_call( 'wp_upload_media_inline', $mcp );
					asc_assert( ! $two['is_error'], 'mcp retry failed: ' . wp_json_encode( $two['data'] ) );
					$created[] = (int) $one['data']['attachment_id'];
					$created[] = (int) $two['data']['attachment_id'];
					asc_assert_same( $created[3], $created[4], 'mcp retry created a second attachment' );
				}
			);
		} finally {
			foreach ( array_unique( $created ) as $id ) {
				if ( $id > 0 ) {
					wp_delete_attachment( $id, true );
				}
			}
		}
	}
);

asc_it(
	'admin export (QAL-04): media_manifest_all walks every page and reports a truncated manifest',
	function () {
		$ids = array();
		try {
			for ( $i = 0; $i < 5; $i++ ) {
				$ids[] = asc_it_attachment( 'manifest-all-' . $i . '.jpg', 'manifest-all-' . $i );
			}
			$all = AI_Site_Connector_Export::media_manifest_all( array( 'page_size' => 2 ) );
			asc_assert( ! is_wp_error( $all ), 'full manifest failed' );
			asc_assert( true === $all['complete'] && '' === $all['truncated_reason'], 'full manifest not complete' );
			asc_assert( $all['pages'] >= 3, 'did not page: ' . $all['pages'] );
			asc_assert_same( $all['total'], $all['count'] + $all['omitted_forbidden'], 'every attachment exported' );
			$exported = array_column( $all['items'], 'attachment_id' );
			foreach ( $ids as $id ) {
				asc_assert( in_array( $id, $exported, true ), 'attachment ' . $id . ' missing from the full manifest' );
			}

			$part = AI_Site_Connector_Export::media_manifest_all( array( 'page_size' => 2, 'max_items' => 3 ) );
			asc_assert( false === $part['complete'] && 'max_items' === $part['truncated_reason'], 'truncation not reported' );
			asc_assert_same( 3, $part['count'], 'truncated count' );
			asc_assert( $part['next_after_id'] > 0, 'no resume point' );
			$msg = AI_Site_Connector_Admin_Page::partial_export_message( $part, 1234 );
			asc_assert( false !== strpos( $msg, 'Partial export' ) && false !== strpos( $msg, 'after_id=' . $part['next_after_id'] ), 'partial export message: ' . $msg );
		} finally {
			asc_it_cleanup_attachments( $ids );
		}
	}
);
