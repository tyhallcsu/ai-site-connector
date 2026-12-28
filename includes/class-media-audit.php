<?php
/**
 * Media SEO audit (#64) and duplicate media detection (#65).
 *
 * Read-only. Never deletes, moves or edits media. Shared by REST, MCP and
 * WP-CLI.
 *
 * Visibility follows AI_Site_Connector_Export::can_read_attachment(): attached
 * media follows its parent post; unattached media needs upload_files.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Media_Audit {

	const MAX_LIMIT     = 500;
	const DEFAULT_LIMIT = 100;

	/** Issue codes reported by audit(), in a stable order. */
	const ISSUES = array(
		'missing_alt',
		'missing_title',
		'title_is_filename',
		'missing_caption',
		'missing_description',
		'unattached',
		'oversized_dimensions',
		'oversized_file',
		'suspicious_filename',
		'missing_file',
	);

	/** Duplicate scan bounds. */
	const DUP_DEFAULT_SCAN    = 5000;
	const DUP_MAX_SCAN        = 20000;
	const DUP_MAX_FILE_BYTES  = 52428800;   // 50 MB per file hashed.
	const DUP_HASH_BUDGET     = 524288000;  // 500 MB hashed per call.

	/**
	 * Audit attachments for SEO/hygiene problems.
	 *
	 * @param array $args {
	 *   @type int    $limit          1..500, default 100.
	 *   @type int    $offset         >= 0.
	 *   @type int    $after_id       Resume after this attachment ID (keyset; not with offset).
	 *   @type string $mime           'image' (default) | 'all'.
	 *   @type bool   $only_issues    Default true: omit clean attachments from items.
	 *   @type int    $max_dimension  px, default 2560 (WordPress big-image threshold).
	 *   @type int    $max_bytes      default 1048576 (1 MB) for images.
	 *   @type string $issue          Only return items with this issue code (summary still counts all).
	 *   @type bool   $include_context Add alt_context (image URLs, parent post, surrounding text) to
	 *                                 missing_alt items, for writing alt text with a vision model (FEAT-05).
	 * }
	 * @return array|WP_Error
	 */
	public static function audit( $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'limit'         => self::DEFAULT_LIMIT,
				'offset'        => 0,
				'after_id'      => 0,
				'mime'          => 'image',
				'only_issues'   => true,
				'max_dimension' => self::default_max_dimension(),
				'max_bytes'     => 1048576,
				'issue'           => '',
				'include_context' => false,
			)
		);
		$limit  = (int) $args['limit'];
		$offset = (int) $args['offset'];
		if ( $limit < 1 || $limit > self::MAX_LIMIT ) {
			return AI_Site_Connector_Params::invalid( 'limit', sprintf( 'limit must be between 1 and %d.', self::MAX_LIMIT ) );
		}
		if ( $offset < 0 ) {
			return AI_Site_Connector_Params::invalid( 'offset', 'offset must be >= 0.' );
		}
		$after_id = (int) $args['after_id'];
		$keyset   = AI_Site_Connector_Content_Inventory::check_after_id( $after_id, $offset );
		if ( is_wp_error( $keyset ) ) {
			return $keyset;
		}
		if ( ! in_array( $args['mime'], array( 'image', 'all' ), true ) ) {
			return AI_Site_Connector_Params::invalid( 'mime', 'mime must be "image" or "all".' );
		}
		$issue = (string) $args['issue'];
		if ( '' !== $issue && ! in_array( $issue, self::ISSUES, true ) ) {
			return AI_Site_Connector_Params::invalid( 'issue', 'issue must be one of: ' . implode( ', ', self::ISSUES ) . '.' );
		}
		$context   = rest_sanitize_boolean( $args['include_context'] );
		$max_dim   = max( 0, (int) $args['max_dimension'] );
		$max_bytes = max( 0, (int) $args['max_bytes'] );
		$only      = rest_sanitize_boolean( $args['only_issues'] );

		$query = AI_Site_Connector_Content_Inventory::id_query(
			array(
				'post_type'              => 'attachment',
				'post_status'            => 'inherit',
				'post_mime_type'         => 'image' === $args['mime'] ? 'image' : '',
				'posts_per_page'         => $limit,
				'offset'                 => $offset,
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'update_post_term_cache' => false,
			),
			$after_id
		);
		if ( is_wp_error( $query ) ) {
			return $query;
		}

		$items   = array();
		$summary = array_fill_keys( self::ISSUES, 0 );
		$omitted   = 0;
		$clean     = 0;
		$offloaded = 0;
		AI_Site_Connector_Export::prime_attachment_parents( $query->posts );
		foreach ( $query->posts as $att ) {
			if ( ! AI_Site_Connector_Export::can_read_attachment( $att ) ) {
				++$omitted;
				continue;
			}
			$item = self::audit_item( $att, $max_dim, $max_bytes );
			foreach ( $item['issues'] as $code ) {
				++$summary[ $code ];
			}
			if ( 'offloaded' === $item['storage'] ) {
				++$offloaded;
			}
			if ( empty( $item['issues'] ) ) {
				++$clean;
				if ( $only ) {
					continue;
				}
			}
			if ( '' !== $issue && ! in_array( $issue, $item['issues'], true ) ) {
				continue;
			}
			if ( $context && in_array( 'missing_alt', $item['issues'], true ) ) {
				$item['alt_context'] = self::alt_context( $att );
			}
			$items[] = $item;
		}

		$scanned = count( $query->posts );
		// With after_id, found_posts counts only the rows after it.
		$total = (int) $query->found_posts;
		$more  = $after_id > 0 ? $scanned < $total : $offset + $scanned < $total;

		return array(
			'generated_at'      => gmdate( 'c' ),
			'thresholds'        => array(
				'max_dimension' => $max_dim,
				'max_bytes'     => $max_bytes,
			),
			'total'             => $total,
			'scanned'           => $scanned,
			'clean'             => $clean,
			'omitted_forbidden' => $omitted,
			'offloaded'         => $offloaded,
			'issue_filter'      => $issue,
			'limit'             => $limit,
			'offset'            => $offset,
			'next_offset'       => $more && 0 === $after_id ? $offset + $scanned : null,
			'after_id'          => $after_id,
			'next_after_id'     => AI_Site_Connector_Content_Inventory::next_after_id( $query->posts, $more ),
			'summary'           => $summary,
			'items'             => $items,
		);
	}

	/**
	 * WordPress' big-image threshold, or 2560 when a site disables scaling
	 * (those are exactly the sites that keep oversized originals).
	 */
	private static function default_max_dimension() {
		$threshold = (int) apply_filters( 'big_image_size_threshold', 2560, array(), '', 0 );
		return $threshold > 0 ? $threshold : 2560;
	}

	private static function audit_item( WP_Post $att, $max_dim, $max_bytes ) {
		$id       = (int) $att->ID;
		$mime     = (string) $att->post_mime_type;
		$is_image = 0 === strpos( $mime, 'image/' );
		$relative = (string) get_post_meta( $id, '_wp_attached_file', true );
		$filename = '' !== $relative ? wp_basename( $relative ) : wp_basename( (string) wp_get_attachment_url( $id ) );
		$meta     = wp_get_attachment_metadata( $id );
		$meta     = is_array( $meta ) ? $meta : array();
		$width    = isset( $meta['width'] ) ? (int) $meta['width'] : 0;
		$height   = isset( $meta['height'] ) ? (int) $meta['height'] : 0;
		$path     = self::safe_path( $id );
		$exists   = '' !== $path && is_file( $path );
		$size     = isset( $meta['filesize'] ) ? (int) $meta['filesize'] : ( $exists ? (int) filesize( $path ) : 0 );
		// Offloaded media (S3, CDN, stream wrappers) has no local copy by design (OPS-08).
		$storage = $exists ? 'local' : ( self::is_offloaded( $id ) ? 'offloaded' : 'missing' );

		$alt         = trim( (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) );
		$title       = trim( (string) $att->post_title );
		$caption     = trim( (string) $att->post_excerpt );
		$description = trim( (string) $att->post_content );
		// Compare against the name WordPress started from: the stored file may
		// carry -scaled / -N suffixes the default title does not.
		$stems = array_unique(
			array_filter(
				array(
					strtolower( (string) pathinfo( $filename, PATHINFO_FILENAME ) ),
					strtolower( (string) pathinfo( self::variant_key( strtolower( $filename ) ), PATHINFO_FILENAME ) ),
					isset( $meta['original_image'] ) ? strtolower( (string) pathinfo( (string) $meta['original_image'], PATHINFO_FILENAME ) ) : '',
				)
			)
		);

		$issues = array();
		if ( $is_image && '' === $alt ) {
			$issues[] = 'missing_alt';
		}
		if ( '' === $title ) {
			$issues[] = 'missing_title';
		} else {
			foreach ( $stems as $stem ) {
				if ( self::normalize_name( $title ) === self::normalize_name( $stem ) ) {
					$issues[] = 'title_is_filename';
					break;
				}
			}
		}
		if ( '' === $caption ) {
			$issues[] = 'missing_caption';
		}
		if ( '' === $description ) {
			$issues[] = 'missing_description';
		}
		if ( 0 === (int) $att->post_parent ) {
			$issues[] = 'unattached';
		}
		if ( $is_image && $max_dim > 0 && ( $width > $max_dim || $height > $max_dim ) ) {
			$issues[] = 'oversized_dimensions';
		}
		if ( $is_image && $max_bytes > 0 && $size > $max_bytes ) {
			$issues[] = 'oversized_file';
		}
		foreach ( $stems ? $stems : array( '' ) as $stem ) {
			if ( self::is_suspicious_filename( $stem ) ) {
				$issues[] = 'suspicious_filename';
				break;
			}
		}
		if ( 'missing' === $storage ) {
			$issues[] = 'missing_file';
		}

		return array(
			'attachment_id'    => $id,
			'url'              => (string) wp_get_attachment_url( $id ),
			'filename'         => $filename,
			'mime_type'        => $mime,
			'file_size'        => $size,
			'width'            => $width,
			'height'           => $height,
			'uploaded_gmt'     => ( '' === (string) $att->post_date_gmt || '0000-00-00 00:00:00' === $att->post_date_gmt ) ? get_gmt_from_date( $att->post_date ) : (string) $att->post_date_gmt,
			'attached_post_id' => (int) $att->post_parent,
			'has_alt'          => '' !== $alt,
			'has_title'        => '' !== $title,
			'has_caption'      => '' !== $caption,
			'has_description'  => '' !== $description,
			'storage'          => $storage,
			'issues'           => array_values( array_intersect( self::ISSUES, $issues ) ),
		);
	}

	/**
	 * Camera/phone/screenshot defaults, bare hashes, and "image (1)" copies.
	 */
	public static function is_suspicious_filename( $stem ) {
		$stem = strtolower( (string) $stem );
		if ( '' === $stem ) {
			return true;
		}
		$patterns = array(
			'/^(img|dsc|dscn|dscf|dcim|pxl|mvimg|gopr)[-_ ]?\d{3,}([-_ ]\d+)*$/',
			'/^(screenshot|screen[-_ ]shot|screen[-_ ]recording)([-_ ].*)?$/',
			'/^(image|photo|picture|untitled|unnamed|download|file|whatsapp[-_ ]image)([-_ ]?\(?\d*\)?)?$/',
			'/^[0-9a-f]{16,}$/',
			'/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/',
			'/^\d{8,}([-_]\d+)*$/',
		);
		foreach ( $patterns as $re ) {
			if ( preg_match( $re, $stem ) ) {
				return true;
			}
		}
		return false;
	}

	private static function normalize_name( $s ) {
		return trim( preg_replace( '/[^a-z0-9]+/', ' ', strtolower( (string) $s ) ) );
	}

	/**
	 * Whether an attachment's file is stored off this server on purpose
	 * (OPS-08): WP Offload Media, Media Cloud, an uploads directory on a
	 * stream wrapper (S3 Uploads, s3://, gs://), or a file URL on another
	 * host than the uploads URL (CDN offload). Hosts that fetch missing
	 * files on demand without leaving a trace in WordPress (e.g. WP Engine
	 * LargeFS) can declare it with the ai_site_connector_media_is_offloaded
	 * filter.
	 *
	 * Only consulted when the local file is missing.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	public static function is_offloaded( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		$offloaded     = false;
		$meta          = wp_get_attachment_metadata( $attachment_id );
		$legacy_s3     = get_post_meta( $attachment_id, 'amazonS3_info', true );
		if ( ! empty( $legacy_s3 ) ) {
			// WP Offload Media before 2.3.
			$offloaded = true;
		} elseif ( is_array( $meta ) && ( ! empty( $meta['s3'] ) || ! empty( $meta['cloud'] ) ) ) {
			// Media Cloud (ILAB).
			$offloaded = true;
		} else {
			$item_class = 'DeliciousBrains\\WP_Offload_Media\\Items\\Media_Library_Item';
			if ( class_exists( $item_class ) && is_callable( array( $item_class, 'get_by_source_id' ) ) ) {
				// WP Offload Media 2.3+ keeps offload state in its own table.
				$offloaded = (bool) call_user_func( array( $item_class, 'get_by_source_id' ), $attachment_id );
			}
		}
		if ( ! $offloaded ) {
			$uploads = AI_Site_Connector_Params::upload_dir();
			$basedir = isset( $uploads['basedir'] ) ? (string) $uploads['basedir'] : '';
			if ( '' !== $basedir && wp_is_stream( $basedir ) ) {
				$offloaded = true;
			} else {
				$url_host = (string) wp_parse_url( (string) wp_get_attachment_url( $attachment_id ), PHP_URL_HOST );
				$up_host  = (string) wp_parse_url( (string) $uploads['baseurl'], PHP_URL_HOST );
				$offloaded = '' !== $url_host && '' !== $up_host && strtolower( $url_host ) !== strtolower( $up_host );
			}
		}
		/**
		 * Whether an attachment without a local file is offloaded (stored
		 * remotely on purpose) rather than missing.
		 *
		 * @param bool $offloaded     Detected value.
		 * @param int  $attachment_id Attachment ID.
		 */
		return (bool) apply_filters( 'ai_site_connector_media_is_offloaded', $offloaded, $attachment_id );
	}

	/** Characters of page text returned on each side of an image. */
	const CONTEXT_CHARS = 300;

	/**
	 * What a vision model needs to write alt text for one image (FEAT-05):
	 * image URLs, the existing title/caption/description, the parent post
	 * (only when the caller can read it) and the text around the image in
	 * that post (withheld for password-protected parents). Bounded; never fetches anything.
	 *
	 * @param WP_Post $att Attachment.
	 * @return array
	 */
	public static function alt_context( WP_Post $att ) {
		$id      = (int) $att->ID;
		$full    = (string) wp_get_attachment_url( $id );
		$large   = wp_get_attachment_image_src( $id, 'large' );
		$thumb   = wp_get_attachment_image_src( $id, 'medium' );
		$context = array(
			'image_url'       => is_array( $large ) && ! empty( $large[0] ) ? (string) $large[0] : $full,
			'full_url'        => $full,
			'thumbnail_url'   => is_array( $thumb ) && ! empty( $thumb[0] ) ? (string) $thumb[0] : $full,
			'title'           => (string) $att->post_title,
			'caption'         => (string) $att->post_excerpt,
			'description'     => self::plain_text( (string) $att->post_content, self::CONTEXT_CHARS, false ),
			'parent'          => null,
			'text_before'     => '',
			'text_after'      => '',
		);
		$parent_id = (int) $att->post_parent;
		$parent    = $parent_id > 0 ? get_post( $parent_id ) : null;
		if ( ! $parent || ! current_user_can( 'read_post', $parent_id ) ) {
			return $context;
		}
		$context['parent'] = array(
			'id'        => $parent_id,
			'post_type' => (string) $parent->post_type,
			'title'     => (string) get_the_title( $parent ),
			'permalink' => (string) get_permalink( $parent ),
		);
		// read_post is granted on published password-protected posts to any
		// logged-in user, so never echo their text unless the password has
		// been supplied (core's own gate for showing protected content).
		if ( '' !== (string) $parent->post_password && post_password_required( $parent ) ) {
			$context['parent']['password_protected'] = true;
			return $context;
		}
		$content = (string) $parent->post_content;
		$pos     = self::image_position( $content, $id, (string) get_post_meta( $id, '_wp_attached_file', true ) );
		if ( null === $pos ) {
			$context['parent']['excerpt'] = self::plain_text( $content, self::CONTEXT_CHARS, false );
			return $context;
		}
		$context['text_before'] = self::plain_text( substr( $content, 0, $pos[0] ), self::CONTEXT_CHARS, true );
		$context['text_after']  = self::plain_text( substr( $content, $pos[1] ), self::CONTEXT_CHARS, false );
		return $context;
	}

	/**
	 * Byte range of the tag that embeds an attachment in post content:
	 * the block comment or element carrying wp-image-ID / "id":ID, or the
	 * element whose URL contains the stored file path.
	 *
	 * @param string $content  Post content.
	 * @param int    $id       Attachment ID.
	 * @param string $relative Stored file path relative to uploads.
	 * @return int[]|null [ start, end ) or null when not found.
	 */
	public static function image_position( $content, $id, $relative ) {
		$markers = array( 'wp-image-' . $id . '"', 'wp-image-' . $id . ' ', '"id":' . $id . ',', '"id":' . $id . '}' );
		$at      = false;
		foreach ( $markers as $marker ) {
			$found = strpos( $content, $marker );
			if ( false !== $found && ( false === $at || $found < $at ) ) {
				$at = $found;
			}
		}
		// The stored file, or one of its generated sizes (-300x200), edits
		// (-e123) or -scaled/-rotated originals; anchored at both ends so a
		// sibling upload such as image-1.png never matches image.png.
		$stem = '' !== $relative ? (string) preg_replace( '/(?:-(?:scaled|rotated))?\.[a-z0-9]+$/i', '', $relative ) : '';
		if ( '' !== $stem ) {
			$pattern = '~(?<![A-Za-z0-9_.-])' . preg_quote( $stem, '~' ) . '(?:-(?:scaled|rotated))?(?:-e\d+)?(?:-\d+x\d+)?\.[a-z0-9]+(?![A-Za-z0-9_-])~i';
			if ( preg_match( $pattern, $content, $match, PREG_OFFSET_CAPTURE ) ) {
				$found = (int) $match[0][1];
				if ( false === $at || $found < $at ) {
					$at = $found;
				}
			}
		}
		if ( false === $at ) {
			return null;
		}
		$start = strrpos( substr( $content, 0, $at ), '<' );
		$start = false === $start ? $at : $start;
		$end   = strpos( $content, '>', $at );
		$end   = false === $end ? strlen( $content ) : $end + 1;
		// Skip the rest of a block (figure + caption) so text_after is page text.
		if ( 0 === strpos( substr( $content, $start, 4 ), '<!--' ) ) {
			$close = strpos( $content, '<!-- /wp:', $end );
			if ( false !== $close ) {
				$close_end = strpos( $content, '-->', $close );
				$end       = false === $close_end ? $end : $close_end + 3;
			}
		}
		return array( (int) $start, (int) $end );
	}

	/**
	 * Visible text of an HTML fragment, whitespace-collapsed and cut to
	 * $max characters at a word boundary, keeping the end ($tail) or start.
	 *
	 * @param string $html HTML.
	 * @param int    $max  Characters.
	 * @param bool   $tail Keep the end instead of the start.
	 * @return string
	 */
	public static function plain_text( $html, $max, $tail ) {
		$text = wp_strip_all_tags( strip_shortcodes( (string) $html ) );
		$text = trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ) ) );
		$len  = function_exists( 'mb_strlen' ) ? mb_strlen( $text, 'UTF-8' ) : strlen( $text );
		if ( $len <= $max ) {
			return $text;
		}
		if ( function_exists( 'mb_substr' ) ) {
			$cut = $tail ? mb_substr( $text, $len - $max, null, 'UTF-8' ) : mb_substr( $text, 0, $max, 'UTF-8' );
		} else {
			$cut = $tail ? substr( $text, -$max ) : substr( $text, 0, $max );
		}
		if ( $tail ) {
			$space = strpos( $cut, ' ' );
			return '…' . ( false === $space ? $cut : substr( $cut, $space + 1 ) );
		}
		$space = strrpos( $cut, ' ' );
		return ( false === $space ? $cut : substr( $cut, 0, $space ) ) . '…';
	}

	/**
	 * Absolute path of the attachment file, only when it resolves inside the
	 * uploads directory. Guards hashing/stat against tampered meta.
	 */
	private static function safe_path( $attachment_id ) {
		$path = (string) get_attached_file( $attachment_id, true );
		if ( '' === $path ) {
			return '';
		}
		$uploads = AI_Site_Connector_Params::upload_dir();
		$base    = isset( $uploads['basedir'] ) ? realpath( (string) $uploads['basedir'] ) : false;
		$real    = realpath( $path );
		if ( false === $base || false === $real ) {
			// Missing file: report the intended path as absent, never stat
			// outside uploads.
			return false === $base ? '' : ( 0 === strpos( wp_normalize_path( $path ), wp_normalize_path( trailingslashit( $base ) ) ) ? $path : '' );
		}
		return 0 === strpos( wp_normalize_path( $real ), wp_normalize_path( trailingslashit( $base ) ) ) ? $real : '';
	}

	/** Resumable duplicate scans: state option prefix and lifetime. */
	const DUP_STATE_PREFIX = 'ai_site_connector_dupscan_';
	const DUP_STATE_TTL    = DAY_IN_SECONDS;
	const DUP_MAX_LIBRARY  = 200000;
	const DUP_FILES_PER_CALL = 5000;
	const DUP_CHUNK_SIZE     = 250;
	const DUP_META_BATCH     = 1000;
	const DUP_CHUNK_FIELDS   = array( 'names', 'sizes', 'unread', 'queue', 'hashes', 'large' );

	/**
	 * Find duplicate media across the whole library, by filename and by
	 * SHA-256 content hash. Read-only; never deletes anything.
	 *
	 * Resumable and bounded per call (#88): each call stats at most
	 * `max_scan` attachments, or hashes within a 20-second wall-clock and byte budget,
	 * and stores its progress server-side under `scan_id` (owned by the
	 * caller, expires after a day). Repeat the call with the returned
	 * `scan_id` until `complete` is true; only then are `by_filename` and
	 * `by_hash` populated, and they cover every attachment the caller can
	 * see — duplicates are paired across the whole library, not per window.
	 *
	 * Filenames: identical basename (case-insensitive) — `exact` — or a
	 * WordPress re-upload (`-1`, `-scaled`) of an existing original —
	 * `suffix_variant`. Hashes: only files whose byte size collides with
	 * another file anywhere in the library are hashed.
	 *
	 * @param array $args {
	 *   @type string $scan_id        Continue this scan (omit to start one).
	 *   @type int    $max_scan       Attachments stat'ed per call, 1..20000 (default 5000; non-admins ≤ 5000).
	 *   @type int    $max_file_bytes Skip hashing files larger than this (default 50 MB).
	 *   @type int    $after_id       No longer supported (use scan_id); > 0 is rejected.
	 * }
	 * @return array|WP_Error
	 */
	public static function duplicates( $args = array() ) {
		$started  = microtime( true );
		$args     = wp_parse_args(
			$args,
			array(
				'scan_id'        => '',
				'max_scan'       => self::DUP_DEFAULT_SCAN,
				'max_file_bytes' => self::DUP_MAX_FILE_BYTES,
				'after_id'       => 0,
			)
		);
		$is_admin = current_user_can( 'manage_options' );
		$scan_cap = $is_admin ? self::DUP_MAX_SCAN : self::DUP_DEFAULT_SCAN;
		$hash_cap = $is_admin ? self::DUP_HASH_BUDGET : (int) ( self::DUP_HASH_BUDGET / 5 );
		$max_scan = (int) $args['max_scan'];
		$max_file = (int) $args['max_file_bytes'];
		if ( (int) $args['after_id'] > 0 ) {
			return AI_Site_Connector_Params::invalid( 'after_id', 'after_id is no longer supported: duplicate scans are library-wide; continue with scan_id.' );
		}
		if ( $max_scan < 1 || $max_scan > $scan_cap ) {
			return AI_Site_Connector_Params::invalid( 'max_scan', sprintf( 'max_scan must be between 1 and %d.', $scan_cap ) );
		}
		if ( $max_file < 1 || $max_file > self::DUP_MAX_FILE_BYTES ) {
			return AI_Site_Connector_Params::invalid( 'max_file_bytes', sprintf( 'max_file_bytes must be between 1 and %d.', self::DUP_MAX_FILE_BYTES ) );
		}

		$scan_id = (string) $args['scan_id'];
		if ( '' === $scan_id ) {
			self::prune_scans( get_current_user_id() );
			$scan_id = gmdate( 'YmdHis' ) . '-' . wp_generate_password( 8, false, false ) . '-u' . get_current_user_id();
			$state   = array(
				'format'    => 2,
				'chunks'    => array_fill_keys( self::DUP_CHUNK_FIELDS, 0 ),
				'counts'    => array_fill_keys( self::DUP_CHUNK_FIELDS, 0 ),
				'qchunk'    => 0,
				'qoffset'   => 0,
				'user_id'   => get_current_user_id(),
				'created'   => time(),
				'max_file'  => $max_file,
				'phase'     => 'stat',
				'last_id'   => 0,
				'scanned'   => 0,
				'omitted'   => 0,
				'names'     => array(),
				'sizes'     => array(),
				'unread'    => array(),
				'queue'     => array(),
				'qpos'      => 0,
				'hashes'    => array(),
				'large'     => array(),
				'hashed_b'  => 0,
				'calls'     => 0,
			);
		} else {
			$state = self::load_scan( $scan_id );
			if ( is_wp_error( $state ) ) {
				return $state;
			}
			$max_file = (int) $state['max_file'];
		}
		++$state['calls'];
		$state['time_exhausted'] = false;
		$state['call_files']     = 0;

		if ( 'stat' === $state['phase'] ) {
			$more = self::scan_stat_window( $state, $max_scan );
			if ( is_wp_error( $more ) ) {
				self::abandon_scan( $scan_id );
				return $more;
			}
			if ( $more ) {
				$saved = self::save_scan( $scan_id, $state );
				return is_wp_error( $saved ) ? $saved : self::scan_response( $scan_id, $state, false );
			}
			// All sizes known: queue every file whose size collides anywhere.
			$sizes = self::read_scan_chunks( $scan_id, $state, 'sizes' );
			if ( is_wp_error( $sizes ) ) {
				return $sizes;
			}
			$by_size = array();
			foreach ( $sizes as $id => $size ) {
				$by_size[ $size ][] = (int) $id;
			}
			ksort( $by_size );
			foreach ( $by_size as $size => $ids ) {
				if ( count( $ids ) < 2 ) {
					continue;
				}
				foreach ( $ids as $id ) {
					if ( $size > $max_file ) {
						$state['large'][] = (int) $id;
					} else {
						$state['queue'][] = array( (int) $id, (int) $size );
					}
				}
			}
			$state['phase'] = 'hash';
			$state['qpos']  = 0;
			$state['sizes'] = array(); // Size chunks are no longer read after queueing.
			// This call already did a full stat window; hash in the next one.
			$saved = self::save_scan( $scan_id, $state );
			return is_wp_error( $saved ) ? $saved : self::scan_response( $scan_id, $state, false );
		}

		/**
		 * Bytes hashed per duplicate-scan call (filterable for constrained hosts).
		 *
		 * @param int $hash_cap Default 500 MB for administrators, 100 MB otherwise.
		 */
		$hash_cap = max( 1, (int) apply_filters( 'ai_site_connector_duplicate_hash_budget', $hash_cap ) );
		// Keep headroom below the common 30-second PHP request timeout.
		$seconds    = max( 0.001, min( 20.0, (float) apply_filters( 'ai_site_connector_duplicate_time_budget', 20.0 ) ) );
		$deadline   = $started + $seconds;
		$call_bytes = 0;
		$call_files = 0;
		$qlen       = $state['counts']['queue'];
		$queue      = array();
		while ( $state['qpos'] < $qlen ) {
			if ( microtime( true ) >= $deadline ) {
				$state['time_exhausted'] = true;
				break;
			}
			if ( ! $queue ) {
				$queue = get_option( self::chunk_key( $scan_id, 'queue', $state['qchunk'] ), null );
				if ( ! is_array( $queue ) || ! isset( $queue[ $state['qoffset'] ] ) ) {
					return self::scan_storage_error( $scan_id );
				}
				// safe_path() reads _wp_attached_file: one query per chunk,
				// not one per queued file (R51QA-02).
				self::prime_attachment_meta( array_column( array_slice( $queue, $state['qoffset'] ), 0 ) );
			}
			list( $id, $size ) = $queue[ $state['qoffset'] ];
			if ( $call_files > 0 && ( $call_bytes + $size > $hash_cap || $call_files >= self::DUP_FILES_PER_CALL ) ) {
				break; // Budget for this call used; continue next call.
			}
			$path = self::safe_path( $id );
			$h    = ( '' !== $path && is_file( $path ) && is_readable( $path ) ) ? self::hash_file_until( $path, $deadline ) : false;
			if ( null === $h ) {
				// Retry this file next time; never publish a partial digest.
				$state['time_exhausted'] = true;
				break;
			}
			++$state['qpos'];
			++$state['qoffset'];
			if ( $state['qoffset'] >= count( $queue ) ) {
				++$state['qchunk'];
				$state['qoffset'] = 0;
				$queue            = array();
			}
			++$call_files;
			if ( ! is_string( $h ) ) {
				$state['unread'][ $id ] = 'unreadable';
				continue;
			}
			$state['hashes'][ $id ] = array( $h, $size );
			$call_bytes            += $size;
			$state['hashed_b']     += $size;
		}
		$state['call_files'] = $call_files;
		if ( $state['qpos'] < $qlen ) {
			$saved = self::save_scan( $scan_id, $state );
			return is_wp_error( $saved ) ? $saved : self::scan_response( $scan_id, $state, false );
		}

		$response = self::scan_response( $scan_id, $state, true );
		self::abandon_scan( $scan_id );
		return $response;
	}

	/**
	 * Hash a local file cooperatively until a shared request deadline.
	 *
	 * Callers must validate the path first. Check between 1 MB reads so a
	 * slow file does not consume the whole request. A single blocking file
	 * operation cannot be interrupted by PHP; timed-out files retry from the
	 * beginning on the next request because hash contexts are not portable.
	 *
	 * @param string $path Validated local path.
	 * @param float  $deadline Absolute microtime deadline.
	 * @return string|false|null SHA-256, false on read failure, null on timeout.
	 */
	public static function hash_file_until( $path, $deadline ) {
		if ( microtime( true ) >= $deadline ) {
			return null;
		}
		$stream = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $stream ) {
			return false;
		}
		$context = hash_init( 'sha256' );
		try {
			while ( ! feof( $stream ) ) {
				if ( microtime( true ) >= $deadline ) {
					return null;
				}
				$bytes = @fread( $stream, 1048576 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fread
				if ( false === $bytes || ( '' === $bytes && ! feof( $stream ) ) ) {
					return false;
				}
				if ( microtime( true ) >= $deadline ) {
					return null;
				}
				hash_update( $context, $bytes );
			}
			return hash_final( $context );
		} finally {
			fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
	}

	/**
	 * Load attachment postmeta in bounded batches before per-attachment reads
	 * (R51QA-02). Without this, get_attached_file() and is_offloaded() run one
	 * cold-cache postmeta query per attachment: up to DUP_MAX_SCAN per stat
	 * call and DUP_FILES_PER_CALL per hash call. update_meta_cache() skips IDs
	 * that are already cached.
	 *
	 * @param int[] $ids Attachment IDs.
	 */
	private static function prime_attachment_meta( array $ids ) {
		foreach ( array_chunk( array_values( array_unique( $ids ) ), self::DUP_META_BATCH ) as $batch ) {
			update_meta_cache( 'post', $batch );
		}
	}

	/**
	 * Stat the next window of attachments into the scan state.
	 *
	 * @return bool|WP_Error True when more attachments remain.
	 */
	private static function scan_stat_window( array &$state, $max_scan ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_parent, MIN(m.meta_value) AS file
				 FROM {$wpdb->posts} p
				 LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_wp_attached_file'
				 WHERE p.post_type = 'attachment' AND p.post_status = 'inherit' AND p.ID > %d
				 GROUP BY p.ID, p.post_parent
				 ORDER BY p.ID ASC
				 LIMIT %d",
				(int) $state['last_id'],
				$max_scan + 1
			),
			ARRAY_A
		);
		if ( '' !== $wpdb->last_error ) {
			return new WP_Error( 'asc_scan_query_failed', 'Could not read attachments for the duplicate scan; start a new scan.', array( 'status' => 500 ) );
		}
		$more = count( $rows ) > $max_scan;
		if ( $more ) {
			array_pop( $rows );
		}
		if ( $state['scanned'] + count( $rows ) > self::DUP_MAX_LIBRARY ) {
			return AI_Site_Connector_Params::invalid( 'max_scan', sprintf( 'Libraries above %d attachments are not supported by this scan.', self::DUP_MAX_LIBRARY ) );
		}
		$prime = array();
		foreach ( $rows as $row ) {
			$prime[] = (int) $row['ID'];
			if ( (int) $row['post_parent'] > 0 ) {
				$prime[] = (int) $row['post_parent'];
			}
		}
		if ( $prime ) {
			_prime_post_caches( array_values( array_unique( $prime ) ), false, false );
		}
		// safe_path() and is_offloaded() read attachment meta; parents need none.
		self::prime_attachment_meta( array_map( 'intval', array_column( $rows, 'ID' ) ) );
		foreach ( $rows as $row ) {
			$id               = (int) $row['ID'];
			$state['last_id'] = $id;
			++$state['scanned'];
			$att = get_post( $id );
			if ( ! $att || ! AI_Site_Connector_Export::can_read_attachment( $att ) ) {
				++$state['omitted'];
				continue;
			}
			$file = (string) $row['file'];
			if ( '' === $file ) {
				$state['unread'][ $id ] = 'no_file_meta';
				continue;
			}
			$state['names'][ $id ] = strtolower( wp_basename( $file ) );
			$path                  = self::safe_path( $id );
			if ( '' === $path || ! is_file( $path ) ) {
				$state['unread'][ $id ] = self::is_offloaded( $id ) ? 'offloaded' : 'missing_file';
				continue;
			}
			if ( ! is_readable( $path ) ) {
				$state['unread'][ $id ] = 'unreadable';
				continue;
			}
			$size = (int) filesize( $path );
			if ( $size > 0 ) {
				$state['sizes'][ $id ] = $size;
			}
		}
		return $more;
	}

	/**
	 * Build the response. Groups are only reported once the scan is complete.
	 */
	private static function scan_response( $scan_id, array $state, $complete ) {
		$hashed_count  = $state['counts']['hashes'] + count( $state['hashes'] );
		$pending_count = $state['counts']['queue'] + count( $state['queue'] ) - $state['qpos'];
		// Progress responses only load the lists they expose, never the full
		// filename/hash indexes or queue. Completed results are assembled once.
		foreach ( $complete ? array( 'names', 'hashes', 'unread', 'large' ) : array( 'unread', 'large' ) as $field ) {
			$values = self::read_scan_chunks( $scan_id, $state, $field );
			if ( is_wp_error( $values ) ) {
				return $values;
			}
			$state[ $field ] = $values;
		}
		$filename_groups = array();
		$hash_groups     = array();
		if ( $complete ) {
			// Visibility and existence are rechecked now: the scan may have
			// started under broader permissions, and attachments may have been
			// deleted since they were stat'ed.
			$ids = array_unique( array_merge( array_keys( $state['names'] ), array_keys( $state['hashes'] ), array_keys( $state['unread'] ) ) );
			if ( $ids ) {
				_prime_post_caches( array_map( 'intval', $ids ), false, false );
			}
			$atts = array();
			foreach ( $ids as $id ) {
				$atts[ $id ] = get_post( (int) $id );
			}
			// One query for the parents can_read_attachment() reads (R56QA-01).
			AI_Site_Connector_Export::prime_attachment_parents( array_filter( $atts ) );
			foreach ( $ids as $id ) {
				$att = $atts[ $id ];
				if ( ! $att || 'attachment' !== $att->post_type ) {
					unset( $state['names'][ $id ], $state['hashes'][ $id ] );
					$state['unread'][ $id ] = 'deleted';
				} elseif ( ! AI_Site_Connector_Export::can_read_attachment( $att ) ) {
					unset( $state['names'][ $id ], $state['hashes'][ $id ], $state['unread'][ $id ] );
					++$state['omitted'];
				}
			}
			$by_exact   = array();
			$by_variant = array();
			foreach ( $state['names'] as $id => $base ) {
				$by_exact[ $base ][]                        = (int) $id;
				$by_variant[ self::variant_key( $base ) ][] = (int) $id;
			}
			$seen = array();
			foreach ( $by_exact as $name => $ids ) {
				if ( count( $ids ) > 1 ) {
					sort( $ids );
					$filename_groups[]             = array(
						'filename'       => (string) $name,
						'match'          => 'exact',
						'attachment_ids' => $ids,
					);
					$seen[ implode( ',', $ids ) ] = true;
				}
			}
			foreach ( $by_variant as $key => $ids ) {
				sort( $ids );
				// Only a real re-upload pattern: the unsuffixed original must
				// be present, so slide-1/slide-2 series are never flagged.
				if ( count( $ids ) > 1 && isset( $by_exact[ $key ] ) && ! isset( $seen[ implode( ',', $ids ) ] ) ) {
					$filename_groups[] = array(
						'filename'       => (string) $key,
						'match'          => 'suffix_variant',
						'attachment_ids' => $ids,
					);
				}
			}
			usort( $filename_groups, array( __CLASS__, 'cmp_groups' ) );

			$by_hash = array();
			foreach ( $state['hashes'] as $id => $pair ) {
				$by_hash[ $pair[0] ]['size_bytes'] = (int) $pair[1];
				$by_hash[ $pair[0] ]['ids'][]      = (int) $id;
			}
			foreach ( $by_hash as $h => $g ) {
				if ( count( $g['ids'] ) > 1 ) {
					sort( $g['ids'] );
					$hash_groups[] = array(
						'sha256'         => $h,
						'size_bytes'     => $g['size_bytes'],
						'attachment_ids' => $g['ids'],
					);
				}
			}
			usort( $hash_groups, array( __CLASS__, 'cmp_groups' ) );
		}

		$unreadable = array();
		foreach ( $state['unread'] as $id => $reason ) {
			$unreadable[] = array(
				'attachment_id' => (int) $id,
				'reason'        => $reason,
			);
		}
		usort(
			$unreadable,
			static function ( $a, $b ) {
				return $a['attachment_id'] - $b['attachment_id'];
			}
		);
		$large = array_values( array_unique( array_map( 'intval', $state['large'] ) ) );
		sort( $large );

		return array(
			'generated_at'          => gmdate( 'c' ),
			'scan_id'               => $complete ? '' : $scan_id,
			'complete'              => (bool) $complete,
			'phase'                 => $complete ? 'done' : $state['phase'],
			'calls'                 => (int) $state['calls'],
			'scanned'               => (int) $state['scanned'],
			'omitted_forbidden'     => (int) $state['omitted'],
			'truncated'             => ! $complete,
			'next_after_id'         => null,
			'hashed_files'          => $complete ? count( $state['hashes'] ) : $hashed_count,
			'hashed_bytes'          => (int) $state['hashed_b'],
			'hash_budget_exhausted' => ! $complete && 'hash' === $state['phase'],
			'time_budget_exhausted' => ! empty( $state['time_exhausted'] ),
			'files_this_call'       => isset( $state['call_files'] ) ? (int) $state['call_files'] : 0,
			'unhashed_count'        => $pending_count,
			'unhashed'              => array(),
			'skipped_large'         => $large,
			'scope'                 => $complete
				? 'Library-wide: every attachment visible to you was considered; files whose size collides with another file were hashed.'
				: 'Scan in progress: repeat the call with scan_id until complete is true; groups are reported only when complete.',
			'by_filename'           => $filename_groups,
			'by_hash'               => $hash_groups,
			'unreadable'            => $unreadable,
		);
	}

	/**
	 * @return array|WP_Error
	 */
	private static function load_scan( $scan_id ) {
		if ( ! preg_match( '/^[0-9]{14}-[A-Za-z0-9]{8}-u[0-9]+$/', $scan_id ) ) {
			return AI_Site_Connector_Params::invalid( 'scan_id', 'Invalid scan_id.' );
		}
		$state = get_option( self::DUP_STATE_PREFIX . $scan_id, null );
		if ( ! is_array( $state ) ) {
			return new WP_Error( 'asc_scan_not_found', 'Unknown or finished scan_id; start a new scan.', array( 'status' => 404 ) );
		}
		if ( (int) $state['user_id'] !== get_current_user_id() ) {
			// Scan state reflects one user's visibility; never share it.
			return new WP_Error( 'asc_scan_forbidden', 'This scan belongs to another user.', array( 'status' => 403 ) );
		}
		if ( time() - (int) $state['created'] > self::DUP_STATE_TTL ) {
			self::abandon_scan( $scan_id );
			return new WP_Error( 'asc_scan_expired', 'This scan expired; start a new scan.', array( 'status' => 410 ) );
		}
		// In-progress scans from an older plugin version can safely restart.
		if ( 2 !== ( $state['format'] ?? 0 ) ) {
			self::abandon_scan( $scan_id );
			return new WP_Error( 'asc_scan_expired', 'The scan storage format changed; start a new scan.', array( 'status' => 410 ) );
		}
		foreach ( self::DUP_CHUNK_FIELDS as $field ) {
			$state[ $field ] = array();
		}
		return $state;
	}

	/**
	 * @return true|WP_Error
	 */
	private static function save_scan( $scan_id, array &$state ) {
		foreach ( self::DUP_CHUNK_FIELDS as $field ) {
			// Append immutable, bounded rows. Earlier chunks are never read or
			// rewritten when saving another window of the same scan.
			$preserve_keys = ! in_array( $field, array( 'queue', 'large' ), true );
			foreach ( array_chunk( $state[ $field ], self::DUP_CHUNK_SIZE, $preserve_keys ) as $chunk ) {
				$key = self::chunk_key( $scan_id, $field, $state['chunks'][ $field ] );
				if ( ! add_option( $key, $chunk, '', false ) ) {
					return self::scan_storage_error( $scan_id );
				}
				++$state['chunks'][ $field ];
				$state['counts'][ $field ] += count( $chunk );
			}
			$state[ $field ] = array();
		}
		$metadata = $state;
		foreach ( self::DUP_CHUNK_FIELDS as $field ) {
			unset( $metadata[ $field ] );
		}
		$key = self::DUP_STATE_PREFIX . $scan_id;
		// Calls always advances, so a false update means a storage failure.
		$ok = false === get_option( $key, false ) ? add_option( $key, $metadata, '', false ) : update_option( $key, $metadata, false );
		return $ok ? true : self::scan_storage_error( $scan_id );
	}

	private static function chunk_key( $scan_id, $field, $index ) {
		return self::DUP_STATE_PREFIX . $scan_id . '_' . $field . '_' . $index;
	}

	/** Read a result list once, or an exposed progress list, in bounded rows. */
	private static function read_scan_chunks( $scan_id, array $state, $field ) {
		$values = array();
		for ( $i = 0; $i < $state['chunks'][ $field ]; ++$i ) {
			$chunk = get_option( self::chunk_key( $scan_id, $field, $i ), null );
			if ( ! is_array( $chunk ) ) {
				return self::scan_storage_error( $scan_id );
			}
			if ( 'large' === $field ) {
				foreach ( $chunk as $value ) {
					$values[] = $value;
				}
			} else {
				$values += $chunk;
			}
		}
		return 'large' === $field ? array_merge( $values, $state[ $field ] ) : $values + $state[ $field ];
	}

	private static function scan_storage_error( $scan_id ) {
		self::abandon_scan( $scan_id );
		return new WP_Error( 'asc_scan_state_failed', 'Could not store or read the duplicate scan progress; start a new scan.', array( 'status' => 507 ) );
	}

	/**
	 * Drop the state of an unfinished scan (e.g. when a caller gives up).
	 */
	public static function abandon_scan( $scan_id ) {
		if ( ! preg_match( '/^[0-9]{14}-[A-Za-z0-9]{8}-u[0-9]+$/', (string) $scan_id ) ) {
			return;
		}
		global $wpdb;
		$key = self::DUP_STATE_PREFIX . $scan_id;
		// Include orphaned chunks after an interrupted write, not just chunks
		// referenced by the last successfully saved metadata row.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $key . '_' ) . '%' ) );
		foreach ( (array) $names as $name ) {
			delete_option( $name );
		}
		delete_option( $key );
	}

	/**
	 * Remove expired scan states.
	 */
	/**
	 * Remove expired scan states (age read from the option name, without
	 * loading the state) and any earlier scan by the same user: one live scan
	 * per user bounds storage.
	 */
	private static function prune_scans( $user_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::DUP_STATE_PREFIX ) . '%' ) );
		foreach ( (array) $names as $name ) {
			$id      = explode( '_', substr( (string) $name, strlen( self::DUP_STATE_PREFIX ) ) )[0];
			$created = strtotime( substr( $id, 0, 4 ) . '-' . substr( $id, 4, 2 ) . '-' . substr( $id, 6, 2 ) . ' ' . substr( $id, 8, 2 ) . ':' . substr( $id, 10, 2 ) . ':' . substr( $id, 12, 2 ) . ' UTC' );
			if ( ! $created || time() - $created > self::DUP_STATE_TTL || '-u' . (int) $user_id === substr( $id, strrpos( $id, '-u' ) ) ) {
				delete_option( $name );
			}
		}
	}

	/**
	 * Strip WordPress' de-duplication suffixes: photo-1.jpg, photo-scaled.jpg,
	 * photo-1-scaled.jpg → photo.jpg.
	 */
	private static function variant_key( $basename ) {
		$ext  = pathinfo( $basename, PATHINFO_EXTENSION );
		$stem = pathinfo( $basename, PATHINFO_FILENAME );
		$stem = preg_replace( '/-scaled$/', '', $stem );
		$stem = preg_replace( '/-\d+$/', '', $stem );
		return '' === $ext ? $stem : $stem . '.' . $ext;
	}

	private static function cmp_groups( $a, $b ) {
		return $a['attachment_ids'][0] - $b['attachment_ids'][0];
	}

}
