<?php
/**
 * SEO plugin abstraction layer.
 *
 * One internal surface for reading SEO metadata regardless of which SEO
 * plugin is active (Rank Math, Yoast, AIOSEO, SEOPress, or native fallback).
 *
 * Support matrix (what is actually implemented, not merely detected):
 *
 *   plugin    | read                                  | write (guarded)
 *   ----------+---------------------------------------+---------------------------------------
 *   rankmath  | all fields (post meta)                | every field
 *   yoast     | all fields (post meta)                | every field
 *   seopress  | all fields (post meta)                | every field
 *   aioseo    | aioseo_posts table, legacy meta       | AIOSEO 4 table: title, description,
 *             |                                       | canonical, og_title, og_description,
 *             |                                       | twitter_title, twitter_description,
 *             |                                       | focus_keyword (images: read only)
 *   none      | native fallbacks (title/excerpt/link) | none
 *
 * Writing a Twitter field also turns off the plugin's "use the Facebook /
 * Open Graph data for Twitter" switch where it has one (Rank Math, AIOSEO),
 * otherwise the plugin would keep rendering the OG values. That paired key
 * is listed in `would_write` as `twitter_use_og`, like `og_image_id` and
 * `twitter_image_id`.
 *
 * `noindex` is written through a per-plugin robots encoder (FEAT-16) under a
 * virtual storage key `<meta key>#noindex` whose value is '1' (noindex),
 * '' (explicit index) or 'default' (no directive stored, so the post-type
 * default applies; read-only for callers, used to restore snapshots):
 *   - Rank Math: toggles 'noindex' / 'index' inside the `rank_math_robots`
 *     array and keeps every other directive (nofollow, noarchive, ...).
 *   - Yoast: `_yoast_wpseo_meta-robots-noindex` '1' (noindex) or '2'
 *     (explicit index).
 *   - SEOPress: `_seopress_robots_index` 'yes', or deleted to index.
 * Clearing noindex writes an explicit index directive where the plugin has
 * one, so a post-type default of noindex does not silently re-apply.
 * AIOSEO stays read-only: its per-post robots columns only apply once
 * `robots_default` is turned off, which would also switch every other robots
 * directive of the post from the site defaults to the stored values.
 *
 * Writes default to dry-run. A real write requires `$dry_run = false`, the
 * `update_seo` tool permission (default OFF), and `edit_post` on the target.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_SEO {

	/**
	 * Canonical, plugin-neutral field keys returned by `get_seo_meta()` and
	 * accepted by `update_seo_meta()`.
	 */
	const FIELDS = array(
		'title',
		'description',
		'canonical',
		'og_title',
		'og_description',
		'og_image',
		'noindex',
		'focus_keyword',
		'twitter_title',
		'twitter_description',
		'twitter_image',
	);

	/** Fields that hold URLs and are validated with esc_url_raw() on write. */
	const URL_FIELDS = array( 'canonical', 'og_image', 'twitter_image' );

	/** Prefix of storage keys that address an aioseo_posts column, not post meta. */
	const AIOSEO_KEY_PREFIX = 'aioseo_posts.';

	/** Storage key of the AIOSEO focus keyphrase (inside the keyphrases JSON column). */
	const AIOSEO_FOCUS_KEY = 'aioseo_posts.keyphrases#focus';

	/** Suffix of the virtual storage key that addresses a plugin's noindex flag. */
	const NOINDEX_SUFFIX = '#noindex';

	/**
	 * Value of a virtual `#noindex` key when the post stores no index or
	 * noindex directive at all, so the post-type default applies. Kept apart
	 * from '' (explicit index) so a snapshot restores the original state.
	 */
	const NOINDEX_DEFAULT = 'default';

	/** Plugin => robots meta key that has a noindex encoder. */
	const NOINDEX_META = array(
		'rankmath' => 'rank_math_robots',
		'yoast'    => '_yoast_wpseo_meta-robots-noindex',
		'seopress' => '_seopress_robots_index',
	);

	/** AIOSEO 4 columns this abstraction may write (all nullable text/tinyint). */
	const AIOSEO_WRITABLE = array(
		'title'               => 'title',
		'description'         => 'description',
		'canonical'           => 'canonical_url',
		'og_title'            => 'og_title',
		'og_description'      => 'og_description',
		'twitter_title'       => 'twitter_title',
		'twitter_description' => 'twitter_description',
		'focus_keyword'       => 'keyphrases#focus',
	);

	public static function register_hooks() {
		// Pure service class — no hooks to register. Method here for symmetry
		// with other modules so class-plugin.php can call it without
		// special-casing.
	}

	/**
	 * Detect the active SEO plugin.
	 *
	 * @return string One of 'rankmath' | 'yoast' | 'aioseo' | 'seopress' | 'none'.
	 */
	public static function detect_seo_plugin() {
		$detected = 'none';
		if ( defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath' ) ) {
			$detected = 'rankmath';
		} elseif ( defined( 'WPSEO_VERSION' ) || class_exists( 'WPSEO_Options' ) ) {
			$detected = 'yoast';
		} elseif ( defined( 'AIOSEO_VERSION' ) || function_exists( 'aioseo' ) ) {
			$detected = 'aioseo';
		} elseif ( defined( 'SEOPRESS_VERSION' ) ) {
			$detected = 'seopress';
		}

		/**
		 * Override SEO plugin detection — e.g. to pick the authoritative
		 * plugin when several are active. Unknown values fall back to 'none'.
		 *
		 * @param string $detected One of rankmath|yoast|aioseo|seopress|none.
		 */
		$filtered = (string) apply_filters( 'ai_site_connector_seo_plugin', $detected );
		return in_array( $filtered, array( 'rankmath', 'yoast', 'aioseo', 'seopress', 'none' ), true ) ? $filtered : 'none';
	}

	/**
	 * Fields this abstraction can write for a plugin.
	 *
	 * @param string $plugin Plugin slug from detect_seo_plugin().
	 * @return string[]
	 */
	public static function writable_fields( $plugin ) {
		return array_keys( array_filter( self::write_map( $plugin ) ) );
	}

	/**
	 * Read SEO metadata for a post in plugin-neutral form. Callers are
	 * responsible for authorising access to the post.
	 *
	 * @param int        $post_id     Post / page / CPT ID.
	 * @param array|null $aioseo_rows Rows from aioseo_rows() when reading a page of
	 *                                posts that includes $post_id; null reads the row now.
	 * @return array {
	 *   @type string $plugin           Detected plugin name (see detect_seo_plugin()).
	 *   @type int    $post_id          Echoed back.
	 *   @type array  $fields           Canonical field => string value. Missing fields are ''.
	 *                                  `noindex` is '1' when the post is set to noindex, else ''.
	 *   @type array  $source_meta_keys Canonical field => where the value came from.
	 * }
	 */
	public static function get_seo_meta( $post_id, $aioseo_rows = null ) {
		$post_id = (int) $post_id;
		$post    = get_post( $post_id );

		$plugin = self::detect_seo_plugin();
		$fields = array_fill_keys( self::FIELDS, '' );
		$source = array_fill_keys( self::FIELDS, '' );

		if ( ! $post ) {
			return array(
				'plugin'           => $plugin,
				'post_id'          => $post_id,
				'fields'           => $fields,
				'source_meta_keys' => $source,
				'error'            => 'post_not_found',
			);
		}

		if ( 'aioseo' === $plugin ) {
			if ( is_array( $aioseo_rows ) ) {
				$row = isset( $aioseo_rows[ $post_id ] ) ? $aioseo_rows[ $post_id ] : null;
			} else {
				$row = self::aioseo_row( $post_id );
			}
			if ( null !== $row ) {
				$columns = array(
					'title'          => 'title',
					'description'    => 'description',
					'canonical'      => 'canonical_url',
					'og_title'       => 'og_title',
					'og_description' => 'og_description',
					'og_image'            => 'og_image_custom_url',
					'noindex'             => 'robots_noindex',
					'twitter_title'       => 'twitter_title',
					'twitter_description' => 'twitter_description',
					'twitter_image'       => 'twitter_image_custom_url',
				);
				foreach ( $columns as $field => $column ) {
					if ( array_key_exists( $column, $row ) ) {
						$fields[ $field ] = self::scalar( $row[ $column ] );
						$source[ $field ] = self::AIOSEO_KEY_PREFIX . $column;
					}
				}
				if ( array_key_exists( 'keyphrases', $row ) ) {
					$fields['focus_keyword'] = self::aioseo_focus( $row['keyphrases'] );
					$source['focus_keyword'] = self::AIOSEO_FOCUS_KEY;
				}
				$fields['noindex'] = self::truthy_flag( $fields['noindex'] ) ? '1' : '';
			}
		}

		$map = self::read_map( $plugin );
		foreach ( self::FIELDS as $field ) {
			if ( '' !== $fields[ $field ] || empty( $map[ $field ] ) ) {
				continue;
			}
			$raw              = get_post_meta( $post_id, $map[ $field ], true );
			$fields[ $field ] = 'noindex' === $field ? self::normalize_noindex( $plugin, $raw ) : self::scalar( $raw );
			$source[ $field ] = $map[ $field ];
		}

		if ( 'none' === $plugin ) {
			// Native fallback — what WordPress itself would render.
			$fields['title']       = (string) get_the_title( $post_id );
			$fields['description'] = (string) $post->post_excerpt;
			$fields['canonical']   = (string) get_permalink( $post_id );
			$source['title']       = 'post_title';
			$source['description'] = 'post_excerpt';
			$source['canonical']   = 'permalink';
		}

		return array(
			'plugin'           => $plugin,
			'post_id'          => $post_id,
			'fields'           => $fields,
			'source_meta_keys' => $source,
		);
	}

	/**
	 * Write SEO metadata (guarded). Defaults to dry-run.
	 *
	 * Behaviour:
	 *  - `$dry_run = true` (default): never mutates. Returns the diff that
	 *    *would* be written.
	 *  - `$dry_run = false`: writes only when the `update_seo` permission is
	 *    enabled AND the current user can `edit_post` the target.
	 *  - Fields the active plugin cannot safely store, unknown fields, and
	 *    invalid URLs are reported in `skipped` and never written.
	 *
	 * @param int   $post_id Target post ID.
	 * @param array $data    Canonical field => new value map.
	 * @param bool  $dry_run Default true. Set false to actually write (still gated).
	 * @return array {
	 *   @type bool   $applied     true only when a real mutation happened.
	 *   @type bool   $dry_run     Echoed back.
	 *   @type bool   $blocked     true when a gate refused.
	 *   @type string $reason      'dry_run' | 'permission_denied' | 'forbidden_post' |
	 *                             'post_not_found' | 'no_op' | 'write_failed' | 'ok'.
	 *   @type array  $would_write field => { meta_key, old, new } for every key that changes
	 *                             (an og_image / twitter_image change also lists the paired
	 *                             `og_image_id` / `twitter_image_id`).
	 *   On 'write_failed' also: failed[], rolled_back[], rollback_failed[] (field names).
	 *   @type array  $skipped     field => reason ('unknown_field' | 'unsupported_field' | 'invalid_url' | 'invalid_type').
	 *   @type string $plugin      Detected SEO plugin.
	 * }
	 */
	public static function update_seo_meta( $post_id, array $data, $dry_run = true ) {
		$post_id  = (int) $post_id;
		$plugin   = self::detect_seo_plugin();
		$response = array(
			'applied'     => false,
			'dry_run'     => (bool) $dry_run,
			'blocked'     => false,
			'reason'      => '',
			'would_write' => array(),
			'skipped'     => array(),
			'plugin'      => $plugin,
		);

		$post = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $post ) {
			$response['reason']  = 'post_not_found';
			$response['blocked'] = true;
			return $response;
		}

		// Object-level gate applies to dry runs too: a dry run discloses the
		// current values, so it must not reveal posts the caller cannot edit.
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			$response['reason']  = 'forbidden_post';
			$response['blocked'] = true;
			return $response;
		}

		// Refuse the whole request when a value has the wrong type. Coercing an
		// array, object, null or (outside noindex) a boolean to '' would turn a
		// malformed value into a deletion of existing metadata (#117). An
		// explicit '' still clears a field on purpose.
		$invalid = array();
		foreach ( $data as $field => $new_value ) {
			$field = (string) $field;
			if ( ! in_array( $field, self::FIELDS, true ) ) {
				continue;
			}
			if ( ! is_scalar( $new_value ) || ( is_bool( $new_value ) && 'noindex' !== $field ) ) {
				$invalid[ $field ] = 'invalid_type';
			} elseif ( 'noindex' === $field && null === self::noindex_flag( $new_value ) ) {
				// Never guess at an unrecognised robots value.
				$invalid[ $field ] = 'invalid_type';
			}
		}
		if ( $invalid ) {
			$response['skipped'] = $invalid;
			$response['blocked'] = true;
			$response['reason']  = 'invalid_value';
			return $response;
		}

		$map = self::write_map( $plugin );
		foreach ( $data as $field => $new_value ) {
			$field = (string) $field;
			if ( ! in_array( $field, self::FIELDS, true ) ) {
				$response['skipped'][ $field ] = 'unknown_field';
				continue;
			}
			if ( empty( $map[ $field ] ) ) {
				$response['skipped'][ $field ] = 'unsupported_field';
				continue;
			}
			$new = 'noindex' === $field ? (string) self::noindex_flag( $new_value ) : self::sanitize_value( $field, $new_value );
			if ( null === $new ) {
				$response['skipped'][ $field ] = 'invalid_url';
				continue;
			}
			$meta_key = $map[ $field ];
			$old      = self::read_value( $post_id, $meta_key );
			if ( $old !== $new ) {
				$response['would_write'][ $field ] = array(
					'meta_key' => $meta_key,
					'old'      => $old,
					'new'      => $new,
				);
				// Twitter values only render once the plugin stops copying
				// the Open Graph ones; turn that switch off with the write.
				$use_og = self::twitter_use_og_key( $plugin );
				if ( '' !== $new && '' !== $use_og['key'] && 0 === strpos( $field, 'twitter_' ) && ! isset( $response['would_write']['twitter_use_og'] ) ) {
					$old_flag = self::read_value( $post_id, $use_og['key'] );
					if ( $old_flag !== $use_og['off'] ) {
						$response['would_write']['twitter_use_og'] = array(
							'meta_key' => $use_og['key'],
							'old'      => $old_flag,
							'new'      => $use_og['off'],
						);
					}
				}
				// The plugins render the attachment ID in preference to the
				// URL, so a URL change must move the paired ID with it.
				$id_key = self::image_id_key( $plugin, $field );
				if ( '' !== $id_key ) {
					$old_id = self::read_value( $post_id, $id_key );
					$new_id = '' === $new ? '' : (string) (int) attachment_url_to_postid( $new );
					$new_id = '0' === $new_id ? '' : $new_id;
					if ( $old_id !== $new_id ) {
						$response['would_write'][ $field . '_id' ] = array(
							'meta_key' => $id_key,
							'old'      => $old_id,
							'new'      => $new_id,
						);
					}
				}
			}
		}

		if ( empty( $response['would_write'] ) ) {
			$response['reason'] = 'no_op';
			return $response;
		}

		if ( $dry_run ) {
			$response['reason'] = 'dry_run';
			return $response;
		}

		// `can()` honours read-only mode, the tool's WP capability, the
		// per-tool whitelist (update_seo defaults OFF) and the override filter.
		if ( ! class_exists( 'AI_Site_Connector_Permissions' )
			|| ! AI_Site_Connector_Permissions::can( AI_Site_Connector_Permissions::TOOL_UPDATE_SEO, array( 'post_id' => $post_id ) ) ) {
			$response['blocked'] = true;
			$response['reason']  = 'permission_denied';
			return $response;
		}

		// Apply, verify each key by reading it back, and roll every applied
		// key back to its old value if any write fails, so a partially
		// applied update is never reported (or left) as success.
		$written = array();
		$failed  = array();
		foreach ( $response['would_write'] as $field => $row ) {
			if ( self::write_value( $post_id, $row['meta_key'], $row['new'] ) ) {
				$written[ $field ] = $row;
			} else {
				$failed[] = $field;
				break;
			}
		}
		if ( ! empty( $failed ) ) {
			$rollback_failed = array();
			foreach ( $written as $field => $row ) {
				if ( ! self::write_value( $post_id, $row['meta_key'], $row['old'] ) ) {
					$rollback_failed[] = $field;
				}
			}
			$response['blocked']         = true;
			$response['reason']          = 'write_failed';
			$response['failed']          = $failed;
			$response['rolled_back']     = array_values( array_diff( array_keys( $written ), $rollback_failed ) );
			$response['rollback_failed'] = $rollback_failed;
			return $response;
		}

		$response['applied'] = true;
		$response['reason']  = 'ok';
		return $response;
	}

	/**
	 * Current value of one storage key as a string: a post-meta key, an
	 * `aioseo_posts.<column>` column, or the AIOSEO focus keyphrase. Shared
	 * with content updates so snapshots and rollback use the same store.
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $meta_key Storage key from `would_write`.
	 * @return string
	 */
	public static function read_value( $post_id, $meta_key ) {
		$meta_key = (string) $meta_key;
		if ( 0 === strpos( $meta_key, self::AIOSEO_KEY_PREFIX ) ) {
			$row = self::aioseo_row( (int) $post_id );
			if ( null === $row ) {
				return '';
			}
			if ( self::AIOSEO_FOCUS_KEY === $meta_key ) {
				return isset( $row['keyphrases'] ) ? self::aioseo_focus( $row['keyphrases'] ) : '';
			}
			$column = substr( $meta_key, strlen( self::AIOSEO_KEY_PREFIX ) );
			return isset( $row[ $column ] ) ? self::scalar( $row[ $column ] ) : '';
		}
		$noindex_plugin = self::noindex_plugin( $meta_key );
		if ( '' !== $noindex_plugin ) {
			wp_cache_delete( (int) $post_id, 'post_meta' );
			return self::noindex_state( $noindex_plugin, get_post_meta( (int) $post_id, self::NOINDEX_META[ $noindex_plugin ], true ) );
		}
		wp_cache_delete( (int) $post_id, 'post_meta' );
		return self::scalar( get_post_meta( (int) $post_id, $meta_key, true ) );
	}

	/**
	 * Set ('' clears) one storage key and confirm it reads back as intended.
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $meta_key Storage key (see read_value()).
	 * @param string $value    New value.
	 * @return bool
	 */
	public static function write_value( $post_id, $meta_key, $value ) {
		$post_id  = (int) $post_id;
		$meta_key = (string) $meta_key;
		$value    = (string) $value;
		if ( 0 === strpos( $meta_key, self::AIOSEO_KEY_PREFIX ) ) {
			if ( ! self::aioseo_write( $post_id, $meta_key, $value ) ) {
				return false;
			}
		} elseif ( '' !== self::noindex_plugin( $meta_key ) ) {
			if ( ! in_array( $value, array( '1', '', self::NOINDEX_DEFAULT ), true ) ) {
				return false;
			}
			self::noindex_write( self::noindex_plugin( $meta_key ), $post_id, $value );
		} elseif ( '' === $value ) {
			delete_post_meta( $post_id, $meta_key );
		} else {
			// wp_slash: update_post_meta() unslashes its input.
			update_post_meta( $post_id, $meta_key, wp_slash( $value ) );
		}
		return self::read_value( $post_id, $meta_key ) === $value;
	}

	/**
	 * Write one AIOSEO 4 column (or the focus keyphrase), inserting the
	 * post's row when AIOSEO has not created it yet.
	 */
	private static function aioseo_write( $post_id, $meta_key, $value ) {
		global $wpdb;
		$allowed = array();
		foreach ( self::AIOSEO_WRITABLE as $column ) {
			$allowed[] = self::AIOSEO_KEY_PREFIX . $column;
		}
		$allowed[] = self::AIOSEO_KEY_PREFIX . self::aioseo_twitter_flag_column();
		if ( ! in_array( $meta_key, $allowed, true ) || ! self::aioseo_table_exists() ) {
			return false;
		}
		$row = self::aioseo_row( $post_id );
		if ( self::AIOSEO_FOCUS_KEY === $meta_key ) {
			$column  = 'keyphrases';
			$current = null !== $row && isset( $row['keyphrases'] ) ? json_decode( (string) $row['keyphrases'], true ) : null;
			$current = is_array( $current ) ? $current : array( 'focus' => array(), 'additional' => array() );
			if ( ! isset( $current['focus'] ) || ! is_array( $current['focus'] ) ) {
				$current['focus'] = array();
			}
			$current['focus']['keyphrase'] = $value;
			$stored                        = wp_json_encode( $current );
		} else {
			$column = substr( $meta_key, strlen( self::AIOSEO_KEY_PREFIX ) );
			$stored = '' === $value ? null : $value;
		}
		if ( null !== $row && ! array_key_exists( $column, $row ) ) {
			return false; // Older AIOSEO schema without this column.
		}
		$table = $wpdb->prefix . 'aioseo_posts';
		$now   = current_time( 'mysql', true );
		if ( null === $row ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- AIOSEO's own table; no WP API exists.
			$ok = $wpdb->insert(
				$table,
				array(
					'post_id' => $post_id,
					$column   => $stored,
					'created' => $now,
					'updated' => $now,
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- AIOSEO's own table; no WP API exists.
			$ok = $wpdb->update(
				$table,
				array(
					$column   => $stored,
					'updated' => $now,
				),
				array( 'post_id' => $post_id )
			);
		}
		return false !== $ok;
	}

	/**
	 * Plugin whose noindex encoder owns a virtual `<meta key>#noindex`
	 * storage key, or '' for any other key.
	 */
	private static function noindex_plugin( $meta_key ) {
		$meta_key = (string) $meta_key;
		foreach ( self::NOINDEX_META as $plugin => $robots_key ) {
			if ( $robots_key . self::NOINDEX_SUFFIX === $meta_key ) {
				return $plugin;
			}
		}
		return '';
	}

	/**
	 * Encode a noindex flag in the plugin's own robots format, keeping any
	 * other robots directive stored with it.
	 *
	 * @param string $plugin  Key of NOINDEX_META.
	 * @param int    $post_id Post ID.
	 * @param string $state   '1' to noindex, '' to index explicitly, or
	 *                        NOINDEX_DEFAULT to drop the directive so the
	 *                        post-type default applies again.
	 */
	private static function noindex_write( $plugin, $post_id, $state ) {
		$meta_key = self::NOINDEX_META[ $plugin ];
		$noindex  = '1' === $state;
		$default  = self::NOINDEX_DEFAULT === $state;
		switch ( $plugin ) {
			case 'rankmath':
				$raw    = get_post_meta( $post_id, $meta_key, true );
				$robots = is_array( $raw ) ? $raw : array();
				$robots = array_values(
					array_filter(
						$robots,
						static function ( $directive ) {
							return is_string( $directive ) && '' !== $directive && ! in_array( $directive, array( 'index', 'noindex' ), true );
						}
					)
				);
				if ( ! $default ) {
					array_unshift( $robots, $noindex ? 'noindex' : 'index' );
				}
				if ( ! empty( $robots ) ) {
					update_post_meta( $post_id, $meta_key, $robots );
				} else {
					delete_post_meta( $post_id, $meta_key );
				}
				break;
			case 'yoast':
				if ( $default ) {
					delete_post_meta( $post_id, $meta_key );
				} else {
					update_post_meta( $post_id, $meta_key, $noindex ? '1' : '2' );
				}
				break;
			case 'seopress':
				if ( $noindex ) {
					update_post_meta( $post_id, $meta_key, 'yes' );
				} else {
					delete_post_meta( $post_id, $meta_key );
				}
				break;
		}
	}

	/**
	 * Requested noindex value as '1' / '', or null when unrecognised.
	 *
	 * @param mixed $value Request value (bool, int or string).
	 * @return string|null
	 */
	private static function noindex_flag( $value ) {
		if ( is_bool( $value ) ) {
			return $value ? '1' : '';
		}
		if ( ! is_scalar( $value ) ) {
			return null;
		}
		$value = strtolower( trim( (string) $value ) );
		if ( in_array( $value, array( '1', 'true', 'yes', 'on', 'noindex' ), true ) ) {
			return '1';
		}
		if ( in_array( $value, array( '0', '', 'false', 'no', 'off', 'index' ), true ) ) {
			return '';
		}
		return null;
	}

	/** AIOSEO column that makes Twitter reuse the Open Graph values. */
	private static function aioseo_twitter_flag_column() {
		return 'twitter_use_og';
	}

	/**
	 * Key (and its "off" value) of the plugin switch that copies Open Graph
	 * values into the Twitter card, or an empty key when there is none.
	 *
	 * @return array{key:string, off:string}
	 */
	private static function twitter_use_og_key( $plugin ) {
		switch ( $plugin ) {
			case 'rankmath':
				return array(
					'key' => 'rank_math_twitter_use_facebook',
					'off' => 'off',
				);
			case 'aioseo':
				return array(
					'key' => self::AIOSEO_KEY_PREFIX . self::aioseo_twitter_flag_column(),
					'off' => '0',
				);
			default:
				return array(
					'key' => '',
					'off' => '',
				);
		}
	}

	/** Focus keyphrase from AIOSEO's keyphrases JSON column. */
	private static function aioseo_focus( $json ) {
		$data = is_string( $json ) ? json_decode( $json, true ) : null;
		return is_array( $data ) && isset( $data['focus']['keyphrase'] ) ? self::scalar( $data['focus']['keyphrase'] ) : '';
	}

	/**
	 * Post-meta key holding the attachment ID paired with an image field
	 * (`og_image` or `twitter_image`), if the plugin stores one.
	 *
	 * @param string $plugin Detected SEO plugin.
	 * @param string $field  Canonical field name.
	 * @return string Meta key, or '' when the field has no paired ID.
	 */
	private static function image_id_key( $plugin, $field ) {
		$keys = array(
			'rankmath' => array(
				'og_image'      => 'rank_math_facebook_image_id',
				'twitter_image' => 'rank_math_twitter_image_id',
			),
			'yoast'    => array(
				'og_image'      => '_yoast_wpseo_opengraph-image-id',
				'twitter_image' => '_yoast_wpseo_twitter-image-id',
			),
		);
		return isset( $keys[ $plugin ][ $field ] ) ? $keys[ $plugin ][ $field ] : '';
	}

	/**
	 * Canonical field → post-meta key used for reads.
	 */
	private static function read_map( $plugin ) {
		switch ( $plugin ) {
			case 'rankmath':
				return array(
					'title'          => 'rank_math_title',
					'description'    => 'rank_math_description',
					'canonical'      => 'rank_math_canonical_url',
					'og_title'       => 'rank_math_facebook_title',
					'og_description' => 'rank_math_facebook_description',
					'og_image'            => 'rank_math_facebook_image',
					'noindex'             => 'rank_math_robots',
					'focus_keyword'       => 'rank_math_focus_keyword',
					'twitter_title'       => 'rank_math_twitter_title',
					'twitter_description' => 'rank_math_twitter_description',
					'twitter_image'       => 'rank_math_twitter_image',
				);
			case 'yoast':
				return array(
					'title'          => '_yoast_wpseo_title',
					'description'    => '_yoast_wpseo_metadesc',
					'canonical'      => '_yoast_wpseo_canonical',
					'og_title'       => '_yoast_wpseo_opengraph-title',
					'og_description' => '_yoast_wpseo_opengraph-description',
					'og_image'            => '_yoast_wpseo_opengraph-image',
					'noindex'             => '_yoast_wpseo_meta-robots-noindex',
					'focus_keyword'       => '_yoast_wpseo_focuskw',
					'twitter_title'       => '_yoast_wpseo_twitter-title',
					'twitter_description' => '_yoast_wpseo_twitter-description',
					'twitter_image'       => '_yoast_wpseo_twitter-image',
				);
			case 'aioseo':
				// Legacy (AIOSEO 3.x) post meta — only consulted when the
				// aioseo_posts table has no value for the field.
				return array(
					'title'       => '_aioseop_title',
					'description' => '_aioseop_description',
					'canonical'   => '_aioseop_custom_link',
					'noindex'     => '_aioseop_noindex',
				);
			case 'seopress':
				return array(
					'title'          => '_seopress_titles_title',
					'description'    => '_seopress_titles_desc',
					'canonical'      => '_seopress_robots_canonical',
					'og_title'       => '_seopress_social_fb_title',
					'og_description' => '_seopress_social_fb_desc',
					'og_image'            => '_seopress_social_fb_img',
					'noindex'             => '_seopress_robots_index',
					'focus_keyword'       => '_seopress_analysis_target_kw',
					'twitter_title'       => '_seopress_social_twitter_title',
					'twitter_description' => '_seopress_social_twitter_desc',
					'twitter_image'       => '_seopress_social_twitter_img',
				);
			default:
				return array();
		}
	}

	/**
	 * Canonical field → post-meta key used for writes. Only plain-string
	 * meta values the plugin reads back verbatim are listed.
	 */
	private static function write_map( $plugin ) {
		$map = self::read_map( $plugin );
		if ( 'aioseo' === $plugin ) {
			// AIOSEO 4 reads from its custom table, so writes go there; legacy
			// (3.x) meta writes would be silently ignored. Image columns stay
			// read-only: AIOSEO renders them only with a paired image-source
			// setting this layer does not manage.
			if ( ! self::aioseo_table_exists() ) {
				return array();
			}
			$out = array();
			foreach ( self::AIOSEO_WRITABLE as $field => $column ) {
				$out[ $field ] = self::AIOSEO_KEY_PREFIX . $column;
			}
			return $out;
		}
		unset( $map['noindex'] );
		if ( isset( self::NOINDEX_META[ $plugin ] ) ) {
			$map['noindex'] = self::NOINDEX_META[ $plugin ] . self::NOINDEX_SUFFIX;
		}
		return $map;
	}

	/**
	 * Lossless state of a virtual `#noindex` key: '1' (noindex), ''
	 * (explicit index) or NOINDEX_DEFAULT (no directive stored). SEOPress has
	 * no explicit index value, so its absent meta reads as ''.
	 *
	 * @param string $plugin Key of NOINDEX_META.
	 * @param mixed  $raw    Stored robots meta.
	 * @return string
	 */
	private static function noindex_state( $plugin, $raw ) {
		switch ( $plugin ) {
			case 'rankmath':
				if ( is_array( $raw ) && in_array( 'noindex', $raw, true ) ) {
					return '1';
				}
				return is_array( $raw ) && in_array( 'index', $raw, true ) ? '' : self::NOINDEX_DEFAULT;
			case 'yoast':
				$raw = self::scalar( $raw );
				if ( '1' === $raw ) {
					return '1';
				}
				return '2' === $raw ? '' : self::NOINDEX_DEFAULT;
			default:
				return self::normalize_noindex( $plugin, $raw );
		}
	}

	/**
	 * Normalise each plugin's robots encoding to '1' (noindex) or ''.
	 */
	private static function normalize_noindex( $plugin, $raw ) {
		switch ( $plugin ) {
			case 'rankmath':
				// Serialized array of directives, e.g. array( 'noindex', 'nofollow' ).
				return is_array( $raw ) && in_array( 'noindex', $raw, true ) ? '1' : '';
			case 'yoast':
				// '1' = noindex, '2' = explicitly index, '' = default.
				return '1' === self::scalar( $raw ) ? '1' : '';
			case 'seopress':
				return 'yes' === self::scalar( $raw ) ? '1' : '';
			default:
				return self::truthy_flag( self::scalar( $raw ) ) ? '1' : '';
		}
	}

	private static function truthy_flag( $value ) {
		return in_array( strtolower( (string) $value ), array( '1', 'on', 'yes', 'true' ), true );
	}

	/**
	 * Coerce a stored meta value to a string without leaking "Array".
	 */
	private static function scalar( $value ) {
		if ( is_scalar( $value ) ) {
			return (string) $value;
		}
		return '';
	}

	/**
	 * @return string|null Sanitised value, or null when a URL field is invalid.
	 */
	private static function sanitize_value( $field, $value ) {
		$value = is_scalar( $value ) ? trim( (string) $value ) : '';
		if ( in_array( $field, self::URL_FIELDS, true ) ) {
			if ( '' === $value ) {
				return '';
			}
			$url = esc_url_raw( $value, array( 'http', 'https' ) );
			return '' === $url ? null : $url;
		}
		// Not sanitize_text_field(): it strips %XX octets, which mangles SEO
		// template variables such as %category% or %%sitename%%.
		$value = wp_check_invalid_utf8( $value );
		$value = wp_strip_all_tags( $value, true );
		return trim( preg_replace( '/\s+/u', ' ', $value ) );
	}

	/**
	 * Fetch the AIOSEO 4 rows of several posts with one table check and one
	 * query, for get_seo_meta() (R57QA-01). The caller holds the rows, so
	 * nothing is cached here and read_value() always reads the table.
	 *
	 * @param int[] $post_ids Post IDs.
	 * @return array<int,array> Post ID => row. Posts without a row are absent.
	 */
	public static function aioseo_rows( array $post_ids ) {
		global $wpdb;
		$post_ids = array_values( array_unique( array_filter( array_map( 'intval', $post_ids ) ) ) );
		if ( empty( $post_ids ) || ! self::aioseo_table_exists() ) {
			return array();
		}
		$table = esc_sql( $wpdb->prefix . 'aioseo_posts' );
		$in    = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$found = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE post_id IN ({$in})", $post_ids ), ARRAY_A );
		$rows  = array();
		foreach ( (array) $found as $row ) {
			$id = (int) $row['post_id'];
			// Like aioseo_row(), the first row wins if a post has several.
			if ( ! isset( $rows[ $id ] ) ) {
				$rows[ $id ] = $row;
			}
		}
		return $rows;
	}

	/**
	 * Fetch the AIOSEO 4 per-post row, or null when the table/row is absent.
	 */
	private static function aioseo_row( $post_id ) {
		global $wpdb;
		if ( ! self::aioseo_table_exists() ) {
			return null;
		}
		$table = esc_sql( $wpdb->prefix . 'aioseo_posts' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE post_id = %d LIMIT 1", $post_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Whether the AIOSEO 4 per-post table exists on this site.
	 */
	private static function aioseo_table_exists() {
		global $wpdb;
		$table = $wpdb->prefix . 'aioseo_posts';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.DirectQuery
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return (string) $exists === (string) $table;
	}
}
