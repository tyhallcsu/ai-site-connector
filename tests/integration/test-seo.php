<?php
/**
 * SEO abstraction (#68): detection, plugin-neutral reads, guarded writes.
 *
 * Plugins are simulated through the `ai_site_connector_seo_plugin` filter
 * plus their real meta keys / table shapes, so no third-party code runs.
 *
 * @package AI_Site_Connector_Tests
 */

function asc_it_as_seo_plugin( $plugin, $fn ) {
	return asc_it_with_filter(
		'ai_site_connector_seo_plugin',
		static function () use ( $plugin ) {
			return $plugin;
		},
		$fn
	);
}

asc_it(
	'seo: clean install detects none and reads native fallbacks',
	function () {
		$post = asc_it_post( array( 'post_title' => 'Native Title', 'post_excerpt' => 'Native excerpt' ) );
		try {
			asc_assert_same( 'none', AI_Site_Connector_SEO::detect_seo_plugin(), 'detected plugin' );
			$meta = AI_Site_Connector_SEO::get_seo_meta( $post );
			asc_assert_same( 'Native Title', $meta['fields']['title'], 'fallback title' );
			asc_assert_same( 'Native excerpt', $meta['fields']['description'], 'fallback description' );
			asc_assert_same( get_permalink( $post ), $meta['fields']['canonical'], 'fallback canonical' );
			asc_assert_same( array(), AI_Site_Connector_SEO::writable_fields( 'none' ), 'none is not writable' );
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'seo: unknown filter value falls back to none',
	function () {
		asc_it_as_seo_plugin(
			'not-a-plugin',
			function () {
				asc_assert_same( 'none', AI_Site_Connector_SEO::detect_seo_plugin(), 'invalid filter value' );
			}
		);
	}
);

asc_it(
	'seo: rank math meta keys read, robots array normalised to noindex flag',
	function () {
		$post = asc_it_post();
		update_post_meta( $post, 'rank_math_title', 'RM title' );
		update_post_meta( $post, 'rank_math_description', 'RM desc' );
		update_post_meta( $post, 'rank_math_robots', array( 'noindex', 'nofollow' ) );
		try {
			asc_it_as_seo_plugin(
				'rankmath',
				function () use ( $post ) {
					$meta = AI_Site_Connector_SEO::get_seo_meta( $post );
					asc_assert_same( 'rankmath', $meta['plugin'], 'plugin' );
					asc_assert_same( 'RM title', $meta['fields']['title'], 'title' );
					asc_assert_same( 'RM desc', $meta['fields']['description'], 'description' );
					asc_assert_same( '1', $meta['fields']['noindex'], 'noindex from robots array' );
					asc_assert( false === strpos( wp_json_encode( $meta ), 'Array' ), 'array meta leaked as "Array"' );
				}
			);
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'seo: yoast meta keys read; noindex=2 (explicit index) is not noindex',
	function () {
		$post = asc_it_post();
		update_post_meta( $post, '_yoast_wpseo_title', 'Y title' );
		update_post_meta( $post, '_yoast_wpseo_metadesc', 'Y desc' );
		update_post_meta( $post, '_yoast_wpseo_meta-robots-noindex', '2' );
		try {
			asc_it_as_seo_plugin(
				'yoast',
				function () use ( $post ) {
					$meta = AI_Site_Connector_SEO::get_seo_meta( $post );
					asc_assert_same( 'Y title', $meta['fields']['title'], 'title' );
					asc_assert_same( 'Y desc', $meta['fields']['description'], 'description' );
					asc_assert_same( '', $meta['fields']['noindex'], 'noindex' );
					asc_assert_same( '_yoast_wpseo_metadesc', $meta['source_meta_keys']['description'], 'source key' );
				}
			);
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

/**
 * Create a disposable AIOSEO 4 style aioseo_posts table (only the columns
 * this plugin touches) and return its name.
 */
function asc_it_aioseo_table() {
	global $wpdb;
	$table = $wpdb->prefix . 'aioseo_posts';
	// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
	$wpdb->query( "CREATE TABLE {$table} (id bigint unsigned NOT NULL AUTO_INCREMENT, post_id bigint unsigned NOT NULL, title text, description text, keyphrases longtext, canonical_url text, og_title text, og_description text, og_image_custom_url text, twitter_use_og tinyint(1) DEFAULT 1, twitter_title text, twitter_description text, twitter_image_custom_url text, robots_noindex tinyint(1) DEFAULT 0, created datetime NOT NULL, updated datetime NOT NULL, PRIMARY KEY (id))" );
	// phpcs:enable
	return $table;
}

function asc_it_drop_aioseo_table() {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}aioseo_posts" );
}

asc_it(
	'seo: aioseo reads from aioseo_posts table, including focus keyphrase and twitter (FEAT-15)',
	function () {
		global $wpdb;
		$table = asc_it_aioseo_table();
		$post  = asc_it_post();
		$wpdb->insert(
			$table,
			array(
				'post_id'        => $post,
				'title'          => 'AIO title',
				'description'    => 'AIO desc',
				'robots_noindex' => 1,
				'keyphrases'     => '{"focus":{"keyphrase":"blue widgets","score":40},"additional":[]}',
				'twitter_title'  => 'AIO tw',
				'created'        => '2026-01-01 00:00:00',
				'updated'        => '2026-01-01 00:00:00',
			)
		);
		try {
			asc_it_as_seo_plugin(
				'aioseo',
				function () use ( $post ) {
					$meta = AI_Site_Connector_SEO::get_seo_meta( $post );
					asc_assert_same( 'AIO title', $meta['fields']['title'], 'title' );
					asc_assert_same( 'AIO desc', $meta['fields']['description'], 'description' );
					asc_assert_same( '1', $meta['fields']['noindex'], 'noindex' );
					asc_assert_same( 'blue widgets', $meta['fields']['focus_keyword'], 'focus keyphrase' );
					asc_assert_same( 'AIO tw', $meta['fields']['twitter_title'], 'twitter title' );
					asc_assert_same( 'aioseo_posts.title', $meta['source_meta_keys']['title'], 'source' );
				}
			);
		} finally {
			asc_it_drop_aioseo_table();
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'seo: content inventory reads AIOSEO rows in one batch, whatever the page size (R57QA-01)',
	function () {
		global $wpdb;
		$table = asc_it_aioseo_table();
		$posts = array();
		try {
			for ( $i = 0; $i < 6; ++$i ) {
				$posts[] = asc_it_post( array( 'post_title' => 'AIO batch ' . $i ) );
			}
			// The last post has no AIOSEO row and falls back to legacy meta.
			foreach ( array_slice( $posts, 0, 5 ) as $i => $id ) {
				$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$table,
					array(
						'post_id'        => $id,
						'title'          => 'AIO batch title ' . $i,
						'robots_noindex' => $i % 2,
						'created'        => '2026-01-01 00:00:00',
						'updated'        => '2026-01-01 00:00:00',
					)
				);
			}
			update_post_meta( $posts[5], '_aioseop_title', 'Legacy title' );
			asc_it_as_seo_plugin(
				'aioseo',
				function () use ( $posts, $table ) {
					foreach ( array( 1, 6 ) as $limit ) {
						$sql   = array();
						$watch = static function ( $query ) use ( &$sql ) {
							if ( false !== strpos( str_replace( '\\', '', $query ), 'aioseo_posts' ) ) {
								$sql[] = $query;
							}
							return $query;
						};
						wp_cache_flush();
						$data = asc_it_with_filter(
							'query',
							$watch,
							static function () use ( $posts, $limit ) {
								return AI_Site_Connector_Content_Inventory::query( array( 'post_type' => get_post_type( $posts[0] ), 'after_id' => $posts[0] - 1, 'limit' => $limit ) );
							}
						);
						asc_assert( ! is_wp_error( $data ), 'inventory query' );
						asc_assert_same( array_slice( $posts, 0, $limit ), array_column( $data['items'], 'id' ), 'inventory rows' );
						asc_assert_same( 2, count( $sql ), 'AIOSEO queries at limit ' . $limit . ': ' . wp_json_encode( $sql ) );
						foreach ( $data['items'] as $item ) {
							$single = AI_Site_Connector_SEO::get_seo_meta( $item['id'] );
							asc_assert_same( $single['fields']['title'], $item['seo']['title'], 'batched title matches a single read' );
							asc_assert_same( '1' === $single['fields']['noindex'], $item['seo']['noindex'], 'batched noindex matches a single read' );
						}
						asc_assert_same( 'AIO batch title 0', $data['items'][0]['seo']['title'], 'title from the AIOSEO table' );
					}
					asc_assert_same( 'Legacy title', $data['items'][5]['seo']['title'], 'post without a row uses legacy meta' );
					asc_assert_same( true, $data['items'][1]['seo']['noindex'], 'noindex from the AIOSEO table' );
				}
			);
		} finally {
			asc_it_drop_aioseo_table();
			foreach ( $posts as $id ) {
				wp_delete_post( $id, true );
			}
		}
	}
);

asc_it(
	'seo: aioseo 4 writes go to the aioseo_posts table, keep other keyphrase data, roll back (FEAT-15)',
	function () {
		global $wpdb;
		$table = asc_it_aioseo_table();
		$post  = asc_it_post();
		$fresh = asc_it_post();
		$wpdb->insert(
			$table,
			array(
				'post_id'    => $post,
				'title'      => 'Old AIO',
				'keyphrases' => '{"focus":{"keyphrase":"old kw","score":40},"additional":[{"keyphrase":"extra"}]}',
				'created'    => '2026-01-01 00:00:00',
				'updated'    => '2026-01-01 00:00:00',
			)
		);
		try {
			asc_it_as_seo_plugin(
				'aioseo',
				function () use ( $post, $fresh, $table, $wpdb ) {
					$writable = AI_Site_Connector_SEO::writable_fields( 'aioseo' );
					asc_assert( in_array( 'title', $writable, true ) && in_array( 'focus_keyword', $writable, true ), 'aioseo writable fields: ' . implode( ',', $writable ) );
					asc_assert( ! in_array( 'og_image', $writable, true ) && ! in_array( 'noindex', $writable, true ), 'aioseo image/noindex must stay read-only' );

					$before  = asc_it_db_fingerprint() . wp_json_encode( $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id", ARRAY_A ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$dry     = AI_Site_Connector_SEO::update_seo_meta( $post, array( 'title' => 'New AIO', 'focus_keyword' => 'new kw' ) );
					asc_assert_same( 'dry_run', $dry['reason'], 'dry run' );
					asc_assert_same( 'aioseo_posts.title', $dry['would_write']['title']['meta_key'], 'storage key' );
					asc_assert_same( 'old kw', $dry['would_write']['focus_keyword']['old'], 'focus old' );
					asc_assert_same( $before, asc_it_db_fingerprint() . wp_json_encode( $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id", ARRAY_A ) ), 'aioseo dry run mutated DB' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

					$res = asc_it_with_permissions(
						array( 'update_seo' => true ),
						function () use ( $post, $fresh ) {
							return array(
								AI_Site_Connector_SEO::update_seo_meta( $post, array( 'title' => 'New AIO', 'focus_keyword' => 'new kw', 'twitter_title' => 'Tw' ), false ),
								AI_Site_Connector_SEO::update_seo_meta( $fresh, array( 'description' => 'Fresh desc' ), false ),
								AI_Site_Connector_SEO::update_seo_meta( $post, array( 'og_image' => 'https://example.org/x.jpg' ), false ),
							);
						}
					);
					asc_assert_same( true, $res[0]['applied'], 'aioseo write applied: ' . wp_json_encode( $res[0] ) );
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE post_id = %d", $post ), ARRAY_A );
					asc_assert_same( 'New AIO', $row['title'], 'title column' );
					$kp = json_decode( $row['keyphrases'], true );
					asc_assert_same( 'new kw', $kp['focus']['keyphrase'], 'focus keyphrase written' );
					asc_assert_same( 40, $kp['focus']['score'], 'other focus data kept' );
					asc_assert_same( 'extra', $kp['additional'][0]['keyphrase'], 'additional keyphrases kept' );
					asc_assert_same( 'Tw', $row['twitter_title'], 'twitter title column' );
					asc_assert_same( '0', (string) $row['twitter_use_og'], 'twitter stops reusing OG' );
					asc_assert_same( 'Old AIO', $res[0]['would_write']['title']['old'], 'diff old' );

					asc_assert_same( true, $res[1]['applied'], 'row created for a post AIOSEO has not seen' );
					asc_assert_same( 'Fresh desc', AI_Site_Connector_SEO::get_seo_meta( $fresh )['fields']['description'], 'fresh row readable' );

					asc_assert_same( 'unsupported_field', $res[2]['skipped']['og_image'], 'aioseo og_image stays read-only' );

					// Content updates share the store: snapshot + rollback restore the column.
					$cu = asc_it_with_permissions(
						array( 'write_content' => true, 'update_seo' => true ),
						function () use ( $post ) {
							return AI_Site_Connector_Content_Update::update( $post, array( 'seo' => array( 'title' => 'Via content update' ) ), array( 'dry_run' => false ) );
						}
					);
					asc_assert( ! is_wp_error( $cu ) && true === $cu['applied'], 'content update via aioseo: ' . wp_json_encode( is_wp_error( $cu ) ? $cu->get_error_message() : $cu ) );
					asc_assert_same( 'Via content update', AI_Site_Connector_SEO::read_value( $post, 'aioseo_posts.title' ), 'content update wrote the column' );
					$rb = asc_it_with_permissions(
						array( 'write_content' => true, 'update_seo' => true ),
						function () use ( $post, $cu ) {
							return AI_Site_Connector_Content_Update::rollback( $post, $cu['snapshot_id'], false );
						}
					);
					asc_assert( ! is_wp_error( $rb ), 'rollback: ' . ( is_wp_error( $rb ) ? $rb->get_error_message() : 'ok' ) );
					asc_assert_same( 'New AIO', AI_Site_Connector_SEO::read_value( $post, 'aioseo_posts.title' ), 'rollback restored the column' );
				}
			);
		} finally {
			asc_it_drop_aioseo_table();
			wp_delete_post( $post, true );
			wp_delete_post( $fresh, true );
		}
	}
);

asc_it(
	'seo: aioseo without its v4 table is read-only (legacy 3.x meta)',
	function () {
		asc_it_drop_aioseo_table();
		$post = asc_it_post();
		try {
			asc_it_as_seo_plugin(
				'aioseo',
				function () use ( $post ) {
					asc_assert_same( array(), AI_Site_Connector_SEO::writable_fields( 'aioseo' ), 'legacy aioseo writable' );
					$before = asc_it_db_fingerprint();
					$res    = asc_it_with_permissions(
						array( 'update_seo' => true ),
						function () use ( $post ) {
							return AI_Site_Connector_SEO::update_seo_meta( $post, array( 'title' => 'new' ), false );
						}
					);
					asc_assert_same( 'unsupported_field', $res['skipped']['title'], 'legacy aioseo skipped reason' );
					asc_assert_same( $before, asc_it_db_fingerprint(), 'legacy aioseo write attempt mutated DB' );
				}
			);
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'seo: focus keyword and twitter fields per plugin; twitter write turns off rank math OG reuse (FEAT-15)',
	function () {
		$post = asc_it_post();
		update_post_meta( $post, 'rank_math_focus_keyword', 'rm kw' );
		update_post_meta( $post, '_yoast_wpseo_focuskw', 'yoast kw' );
		update_post_meta( $post, '_seopress_analysis_target_kw', 'sp kw' );
		update_post_meta( $post, '_yoast_wpseo_twitter-title', 'Y tw' );
		try {
			foreach ( array( 'rankmath' => 'rm kw', 'yoast' => 'yoast kw', 'seopress' => 'sp kw' ) as $plugin => $kw ) {
				asc_it_as_seo_plugin(
					$plugin,
					function () use ( $post, $kw, $plugin ) {
						$meta = AI_Site_Connector_SEO::get_seo_meta( $post );
						asc_assert_same( $kw, $meta['fields']['focus_keyword'], $plugin . ' focus keyword' );
						foreach ( array( 'focus_keyword', 'twitter_title', 'twitter_description', 'twitter_image' ) as $f ) {
							asc_assert( in_array( $f, AI_Site_Connector_SEO::writable_fields( $plugin ), true ), $plugin . ' cannot write ' . $f );
						}
					}
				);
			}
			asc_it_as_seo_plugin(
				'yoast',
				function () use ( $post ) {
					asc_assert_same( 'Y tw', AI_Site_Connector_SEO::get_seo_meta( $post )['fields']['twitter_title'], 'yoast twitter title' );
				}
			);
			asc_it_as_seo_plugin(
				'rankmath',
				function () use ( $post ) {
					$res = asc_it_with_permissions(
						array( 'update_seo' => true ),
						function () use ( $post ) {
							return AI_Site_Connector_SEO::update_seo_meta(
								$post,
								array(
									'focus_keyword'       => 'new kw',
									'twitter_title'       => 'RM tw',
									'twitter_description' => 'RM tw desc',
									'twitter_image'       => 'javascript:alert(1)',
								),
								false
							);
						}
					);
					asc_assert_same( true, $res['applied'], 'applied' );
					asc_assert_same( 'new kw', get_post_meta( $post, 'rank_math_focus_keyword', true ), 'focus keyword written' );
					asc_assert_same( 'RM tw', get_post_meta( $post, 'rank_math_twitter_title', true ), 'twitter title written' );
					asc_assert_same( 'off', get_post_meta( $post, 'rank_math_twitter_use_facebook', true ), 'use-facebook switched off' );
					asc_assert_same( 'rank_math_twitter_use_facebook', $res['would_write']['twitter_use_og']['meta_key'], 'paired key in diff' );
					asc_assert_same( 'invalid_url', $res['skipped']['twitter_image'], 'twitter image URL validated' );
				}
			);
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'seo: dry-run causes zero mutation and reports the diff',
	function () {
		$post = asc_it_post();
		update_post_meta( $post, 'rank_math_title', 'Old' );
		try {
			asc_it_as_seo_plugin(
				'rankmath',
				function () use ( $post ) {
					$before = asc_it_db_fingerprint();
					$res    = AI_Site_Connector_SEO::update_seo_meta( $post, array( 'title' => 'New', 'description' => 'D' ) );
					asc_assert_same( true, $res['dry_run'], 'dry_run default' );
					asc_assert_same( false, $res['applied'], 'applied' );
					asc_assert_same( 'dry_run', $res['reason'], 'reason' );
					asc_assert_same( 'Old', $res['would_write']['title']['old'], 'diff old' );
					asc_assert_same( 'New', $res['would_write']['title']['new'], 'diff new' );
					asc_assert_same( $before, asc_it_db_fingerprint(), 'dry-run mutated DB' );
				}
			);
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'seo: real write blocked by default permission',
	function () {
		$post = asc_it_post();
		try {
			asc_it_as_seo_plugin(
				'yoast',
				function () use ( $post ) {
					$before = asc_it_db_fingerprint();
					$res    = AI_Site_Connector_SEO::update_seo_meta( $post, array( 'title' => 'x' ), false );
					asc_assert_same( false, $res['applied'], 'applied' );
					asc_assert_same( 'permission_denied', $res['reason'], 'reason' );
					asc_assert_same( $before, asc_it_db_fingerprint(), 'blocked write mutated DB' );
				}
			);
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'seo: permitted write updates allowed fields and noindex, skips unknown and invalid URLs',
	function () {
		$post = asc_it_post();
		try {
			asc_it_as_seo_plugin(
				'rankmath',
				function () use ( $post ) {
					$res = asc_it_with_permissions(
						array( 'update_seo' => true ),
						function () use ( $post ) {
							return AI_Site_Connector_SEO::update_seo_meta(
								$post,
								array(
									'title'     => "Quote's <b>title</b>",
									'canonical' => 'javascript:alert(1)',
									'noindex'   => '1',
									'bogus'     => 'x',
								),
								false
							);
						}
					);
					asc_assert_same( true, $res['applied'], 'applied' );
					asc_assert_same( "Quote's title", get_post_meta( $post, 'rank_math_title', true ), 'stored title (sanitised, unslashed)' );
					asc_assert_same( 'invalid_url', $res['skipped']['canonical'], 'canonical skipped' );
					asc_assert( ! isset( $res['skipped']['noindex'] ), 'noindex written (FEAT-16)' );
					asc_assert_same( 'unknown_field', $res['skipped']['bogus'], 'unknown skipped' );
					asc_assert_same( array( 'noindex' ), get_post_meta( $post, 'rank_math_robots', true ), 'robots stored as a Rank Math array' );
				}
			);
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'seo: author cannot dry-run or write another user\'s post',
	function () {
		$author = asc_it_user( 'author' );
		$post   = asc_it_post();
		try {
			asc_it_as_seo_plugin(
				'yoast',
				function () use ( $author, $post ) {
					$res = asc_it_as_user(
						$author,
						function () use ( $post ) {
							return AI_Site_Connector_SEO::update_seo_meta( $post, array( 'title' => 'x' ) );
						}
					);
					asc_assert_same( 'forbidden_post', $res['reason'], 'reason' );
					asc_assert_same( array(), $res['would_write'], 'no diff disclosed' );
				}
			);
		} finally {
			wp_delete_post( $post, true );
			asc_it_delete_user( $author );
		}
	}
);

asc_it(
	'seo: missing post is reported, not fatal',
	function () {
		$res = AI_Site_Connector_SEO::update_seo_meta( 999999999, array( 'title' => 'x' ) );
		asc_assert_same( 'post_not_found', $res['reason'], 'reason' );
		$meta = AI_Site_Connector_SEO::get_seo_meta( 999999999 );
		asc_assert_same( 'post_not_found', $meta['error'], 'read error' );
	}
);

asc_it(
	'seo: template variables and percent signs survive sanitisation',
	function () {
		$post = asc_it_post();
		try {
			asc_it_as_seo_plugin(
				'rankmath',
				function () use ( $post ) {
					$res = asc_it_with_permissions(
						array( 'update_seo' => true ),
						function () use ( $post ) {
							return AI_Site_Connector_SEO::update_seo_meta( $post, array( 'title' => '%title% - %category% | 100%', 'description' => "Line one\nline <em>two</em>" ), false );
						}
					);
					asc_assert_same( true, $res['applied'], 'applied' );
					asc_assert_same( '%title% - %category% | 100%', get_post_meta( $post, 'rank_math_title', true ), 'template vars preserved' );
					asc_assert_same( 'Line one line two', get_post_meta( $post, 'rank_math_description', true ), 'tags and newlines stripped' );
					$again = AI_Site_Connector_SEO::update_seo_meta( $post, array( 'title' => '%title% - %category% | 100%' ) );
					asc_assert_same( 'no_op', $again['reason'], 'unchanged template value is a no-op' );
				}
			);
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'seo: og_image change moves the paired attachment-id meta',
	function () {
		$post = asc_it_post();
		update_post_meta( $post, 'rank_math_facebook_image', 'https://example.test/old.jpg' );
		update_post_meta( $post, 'rank_math_facebook_image_id', '55' );
		try {
			asc_it_as_seo_plugin(
				'rankmath',
				function () use ( $post ) {
					$dry = AI_Site_Connector_SEO::update_seo_meta( $post, array( 'og_image' => 'https://example.test/new.jpg' ) );
					asc_assert_same( '55', $dry['would_write']['og_image_id']['old'], 'paired id in diff' );
					asc_assert_same( '', $dry['would_write']['og_image_id']['new'], 'non-attachment URL clears id' );
					asc_it_with_permissions(
						array( 'update_seo' => true ),
						function () use ( $post ) {
							return AI_Site_Connector_SEO::update_seo_meta( $post, array( 'og_image' => 'https://example.test/new.jpg' ), false );
						}
					);
					asc_assert_same( 'https://example.test/new.jpg', get_post_meta( $post, 'rank_math_facebook_image', true ), 'url written' );
					asc_assert_same( '', (string) get_post_meta( $post, 'rank_math_facebook_image_id', true ), 'stale id removed' );
				}
			);
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'seo: a failing key rolls back earlier writes and reports write_failed',
	function () {
		$post = asc_it_post();
		update_post_meta( $post, '_yoast_wpseo_title', 'Original title' );
		update_post_meta( $post, '_yoast_wpseo_metadesc', 'Original desc' );
		$block = static function ( $check, $object_id, $meta_key ) {
			return '_yoast_wpseo_metadesc' === $meta_key ? false : $check;
		};
		try {
			asc_it_as_seo_plugin(
				'yoast',
				function () use ( $post, $block ) {
					$res = asc_it_with_filter(
						'update_post_metadata',
						$block,
						function () use ( $post ) {
							return asc_it_with_permissions(
								array( 'update_seo' => true ),
								function () use ( $post ) {
									return AI_Site_Connector_SEO::update_seo_meta( $post, array( 'title' => 'New title', 'description' => 'New desc' ), false );
								}
							);
						},
						10,
						3
					);
					asc_assert_same( false, $res['applied'], 'applied' );
					asc_assert_same( 'write_failed', $res['reason'], 'reason' );
					asc_assert_same( array( 'description' ), $res['failed'], 'failed fields' );
					asc_assert_same( array( 'title' ), $res['rolled_back'], 'rolled back' );
					asc_assert_same( 'Original title', get_post_meta( $post, '_yoast_wpseo_title', true ), 'title restored' );
					asc_assert_same( 'Original desc', get_post_meta( $post, '_yoast_wpseo_metadesc', true ), 'desc untouched' );
				}
			);
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'seo: noindex writes use each plugin robots encoding and keep other directives (FEAT-16)',
	function () {
		$post = asc_it_post();
		try {
			$write = static function ( $plugin, $value ) use ( $post ) {
				return asc_it_as_seo_plugin(
					$plugin,
					function () use ( $post, $value ) {
						return asc_it_with_permissions(
							array( 'update_seo' => true ),
							function () use ( $post, $value ) {
								return AI_Site_Connector_SEO::update_seo_meta( $post, array( 'noindex' => $value ), false );
							}
						);
					}
				);
			};

			// Rank Math: serialized directive array, other directives kept.
			update_post_meta( $post, 'rank_math_robots', array( 'index', 'nofollow' ) );
			$res = $write( 'rankmath', true );
			asc_assert_same( true, $res['applied'], 'rankmath applied' );
			asc_assert_same( 'rank_math_robots#noindex', $res['would_write']['noindex']['meta_key'], 'rankmath storage key' );
			asc_assert_same( array( '', '1' ), array( $res['would_write']['noindex']['old'], $res['would_write']['noindex']['new'] ), 'rankmath diff' );
			asc_assert_same( array( 'noindex', 'nofollow' ), get_post_meta( $post, 'rank_math_robots', true ), 'rankmath robots' );
			asc_assert_same( '1', asc_it_as_seo_plugin( 'rankmath', function () use ( $post ) { return AI_Site_Connector_SEO::get_seo_meta( $post )['fields']['noindex']; } ), 'rankmath read back' );
			$res = $write( 'rankmath', false );
			asc_assert_same( array( 'index', 'nofollow' ), get_post_meta( $post, 'rank_math_robots', true ), 'rankmath index again' );
			asc_assert_same( 'no_op', $write( 'rankmath', '0' )['reason'], 'rankmath unchanged is a no-op' );

			// Yoast: '1' noindex, '2' explicit index.
			$res = $write( 'yoast', 'yes' );
			asc_assert_same( true, $res['applied'], 'yoast applied' );
			asc_assert_same( '1', get_post_meta( $post, '_yoast_wpseo_meta-robots-noindex', true ), 'yoast noindex' );
			$write( 'yoast', false );
			asc_assert_same( '2', get_post_meta( $post, '_yoast_wpseo_meta-robots-noindex', true ), 'yoast explicit index' );

			// SEOPress: 'yes' noindex, deleted to index.
			$write( 'seopress', 1 );
			asc_assert_same( 'yes', get_post_meta( $post, '_seopress_robots_index', true ), 'seopress noindex' );
			$write( 'seopress', 'false' );
			asc_assert_same( false, metadata_exists( 'post', $post, '_seopress_robots_index' ), 'seopress index' );

			// An unrecognised value is refused for the whole request.
			$res = $write( 'yoast', 'nofollow' );
			asc_assert_same( 'invalid_value', $res['reason'], 'bad noindex value refused' );
			asc_assert_same( array( 'noindex' => 'invalid_type' ), $res['skipped'], 'bad noindex value named' );

			// None: still not writable.
			asc_assert_same( 'unsupported_field', $write( 'none', true )['skipped']['noindex'], 'none cannot write noindex' );
		} finally {
			wp_delete_post( $post, true );
		}
	}
);

asc_it(
	'seo: content update applies noindex through the encoder and rollback restores it (FEAT-16)',
	function () {
		$post = asc_it_post();
		update_post_meta( $post, 'rank_math_robots', array( 'nofollow' ) );
		try {
			asc_it_as_seo_plugin(
				'rankmath',
				function () use ( $post ) {
					$perms = array(
						'write_content' => true,
						'update_seo'    => true,
					);
					$res   = asc_it_with_permissions(
						$perms,
						function () use ( $post ) {
							return AI_Site_Connector_Content_Update::update( $post, array( 'seo' => array( 'noindex' => true ) ), array( 'dry_run' => false ) );
						}
					);
					asc_assert( ! is_wp_error( $res ) && true === $res['applied'], 'update failed: ' . wp_json_encode( is_wp_error( $res ) ? $res->get_error_code() : $res ) );
					asc_assert_same( array( 'noindex', 'nofollow' ), get_post_meta( $post, 'rank_math_robots', true ), 'robots after content update' );

					$rb = asc_it_with_permissions(
						$perms,
						function () use ( $post, $res ) {
							return AI_Site_Connector_Content_Update::rollback( $post, $res['snapshot_id'], false );
						}
					);
					asc_assert( ! is_wp_error( $rb ) && true === $rb['applied'], 'rollback failed: ' . wp_json_encode( is_wp_error( $rb ) ? $rb->get_error_code() : $rb ) );
					$robots = get_post_meta( $post, 'rank_math_robots', true );
					asc_assert( is_array( $robots ) && ! in_array( 'noindex', $robots, true ) && in_array( 'nofollow', $robots, true ), 'rollback robots: ' . wp_json_encode( $robots ) );
				}
			);
		} finally {
			wp_delete_post( $post, true );
		}
	}
);
