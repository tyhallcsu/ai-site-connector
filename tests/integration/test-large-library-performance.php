<?php
/**
 * Large-library SQL budgets (TEST-01, PERF-01/02/11).
 *
 * Runs in the disposable runtime-smoke site, including WP 5.6 / PHP 7.4.
 * Query counts, rather than wall-clock thresholds, keep shared CI repeatable.
 *
 * @package AI_Site_Connector_Tests
 */

class AI_Site_Connector_Performance_Fixture {

	const POST_TYPE = 'ai_site_connector_pf';
	const COUNT = 10000;

	public $posts = array();
	public $attachments = array();
	private $marker;
	private $files = array();

	public function __construct() {
		$this->marker = 'ai-site-connector-perf-' . wp_generate_uuid4();
	}

	/** Bulk SQL avoids timing 20,000 insert hooks instead of the read paths. */
	public function seed() {
		global $wpdb;
		register_post_type( self::POST_TYPE, array( 'public' => true, 'show_ui' => true ) );
		foreach ( array( self::POST_TYPE, 'attachment' ) as $type ) {
			for ( $start = 0; $start < self::COUNT; $start += 250 ) {
				$rows = array();
				for ( $i = $start; $i < $start + 250; ++$i ) {
					$slug = $this->marker . '-' . $type . '-' . $i;
					$rows[] = $wpdb->prepare(
						"(%d, %s, %s, %s, %s, %s, %s, '2000-01-01 00:00:00', '2000-01-01 00:00:00', '2000-01-01 00:00:00', '2000-01-01 00:00:00', 'Fixture body.', 'Fixture caption.', '', '', '')",
						get_current_user_id(),
						'Synthetic performance fixture ' . $i,
						$slug,
						$type,
						'attachment' === $type ? 'inherit' : 'publish',
						'attachment' === $type ? 'image/jpeg' : '',
						'https://example.org/' . $slug
					);
				}
				$inserted = $wpdb->query( "INSERT INTO {$wpdb->posts} (post_author, post_title, post_name, post_type, post_status, post_mime_type, guid, post_date, post_date_gmt, post_modified, post_modified_gmt, post_content, post_excerpt, to_ping, pinged, post_content_filtered) VALUES " . implode( ',', $rows ) );
				asc_assert_same( 250, $inserted, 'seed post batch' );
			}
		}
		$this->posts       = $this->ids( self::POST_TYPE );
		$this->attachments = $this->ids( 'attachment' );
		asc_assert_same( self::COUNT, count( $this->posts ), '10k post fixture' );
		asc_assert_same( self::COUNT, count( $this->attachments ), '10k attachment fixture' );

		// R56QA-01: attach every even attachment to its own fixture post, so a
		// page carries hundreds of distinct parents the permission check reads.
		for ( $start = 0; $start < self::COUNT; $start += 250 ) {
			$cases = array();
			$ids   = array();
			for ( $i = $start; $i < $start + 250; $i += 2 ) {
				$cases[] = $wpdb->prepare( 'WHEN %d THEN %d', $this->attachments[ $i ], $this->posts[ $i ] );
				$ids[]   = (int) $this->attachments[ $i ];
			}
			$list = implode( ',', $ids ); // Integers from ids().
			asc_assert_same( 125, $wpdb->query( "UPDATE {$wpdb->posts} SET post_parent = CASE ID " . implode( ' ', $cases ) . " END WHERE ID IN ({$list})" ), 'seed attachment parents' );
		}

		for ( $start = 0; $start < self::COUNT; $start += 250 ) {
			$rows = array();
			for ( $i = $start; $i < $start + 250; ++$i ) {
				$id   = $this->attachments[ $i ];
				$file = $this->marker . '/image-' . $id . '.jpg';
				$meta = array( 'file' => $file, 'width' => 640, 'height' => 480, 'filesize' => 1024, 'sizes' => array() );
				$rows[] = $wpdb->prepare( '(%d, %s, %s)', $this->posts[ $i ], '_thumbnail_id', (string) $id );
				$rows[] = $wpdb->prepare( '(%d, %s, %s)', $id, '_wp_attached_file', $file );
				$rows[] = $wpdb->prepare( '(%d, %s, %s)', $id, '_wp_attachment_metadata', maybe_serialize( $meta ) );
				$rows[] = $wpdb->prepare( '(%d, %s, %s)', $id, '_wp_attachment_image_alt', 'Synthetic image' );
			}
			asc_assert_same( 1000, $wpdb->query( "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES " . implode( ',', $rows ) ), 'seed metadata batch' );
		}
		// No real files are needed: inventory reads URLs; media audit reports missing_file.
		wp_cache_flush();
	}

	/**
	 * Write identical real files for the first $count attachments so the
	 * duplicate scan stats, queues and hashes them (R51QA-02).
	 *
	 * @return int[] Attachment IDs with a real file.
	 */
	public function write_files( $count, $bytes ) {
		$uploads = wp_upload_dir();
		$dir     = trailingslashit( $uploads['basedir'] ) . $this->marker;
		asc_assert( wp_mkdir_p( $dir ), 'fixture uploads directory' );
		$ids = array_slice( $this->attachments, 0, $count );
		foreach ( $ids as $id ) {
			$path = $dir . '/image-' . $id . '.jpg';
			asc_assert_same( strlen( $bytes ), file_put_contents( $path, $bytes ), 'fixture file' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$this->files[] = $path;
		}
		return $ids;
	}

	/** Parent post ID the fixture gave attachment $i (R56QA-01). */
	public function parent_of( $i ) {
		return 0 === $i % 2 ? $this->posts[ $i ] : 0;
	}

	private function ids( $type ) {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_name LIKE %s ORDER BY ID", $type, $wpdb->esc_like( $this->marker . '-' ) . '%' ) ) );
	}

	/** Also finds partial seed batches if setup failed before IDs were saved. */
	public function cleanup() {
		global $wpdb;
		foreach ( $this->files as $path ) {
			wp_delete_file( $path );
		}
		if ( $this->files ) {
			rmdir( dirname( $this->files[0] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			$this->files = array();
		}
		foreach ( array_chunk( array_merge( $this->ids( self::POST_TYPE ), $this->ids( 'attachment' ) ), 250 ) as $ids ) {
			$list = implode( ',', $ids ); // IDs were cast to integers by ids().
			asc_assert( false !== $wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE post_id IN ({$list})" ), 'cleanup fixture metadata' );
			asc_assert( false !== $wpdb->query( "DELETE FROM {$wpdb->posts} WHERE ID IN ({$list})" ), 'cleanup fixture posts' );
		}
		unregister_post_type( self::POST_TYPE );
		wp_cache_flush();
		asc_assert_same( array(), $this->ids( self::POST_TYPE ), 'post fixtures removed' );
		asc_assert_same( array(), $this->ids( 'attachment' ), 'attachment fixtures removed' );
	}
}

/**
 * Count only SQL executed by a cold-cache request, never setup/cleanup.
 * No SAVEQUERIES: retaining every SQL string would distort the memory cost.
 */
function ai_site_connector_performance_measure( $callback ) {
	global $wpdb;
	wp_cache_flush(); // WP 5.6 compatible; also clears newer WP_Query result caches.
	$counts = array( 'queries' => 0, 'meta_reads' => 0, 'writes' => 0, 'schema' => 0 );
	$watch = static function ( $sql ) use ( &$counts, $wpdb ) {
		if ( preg_match( '/^\s*SELECT\b/i', $sql ) && false !== strpos( $sql, $wpdb->postmeta ) ) {
			++$counts['meta_reads'];
		}
		if ( preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', $sql ) ) {
			++$counts['writes'];
		}
		if ( preg_match( '/^\s*(SHOW|DESCRIBE|CREATE|ALTER|DROP)\b/i', $sql ) ) {
			++$counts['schema'];
		}
		return $sql;
	};
	$before = $wpdb->num_queries;
	add_filter( 'query', $watch );
	try {
		// plugins_loaded has already run in wp eval-file; model its per-request
		// audit schema check explicitly so PERF-01 cannot hide in bootstrap.
		AI_Site_Connector_Audit_Log::maybe_upgrade();
		$result = $callback();
	} finally {
		remove_filter( 'query', $watch );
	}
	$counts['queries'] = $wpdb->num_queries - $before;
	return array( $result, $counts );
}

/** Shared budgets allow bounded core-version differences, but no per-row SQL. */
function ai_site_connector_performance_assert_budget( $counts, $label, $writes = 0 ) {
	asc_assert( $counts['queries'] <= 25, $label . ' total query budget: ' . wp_json_encode( $counts ) );
	asc_assert( $counts['meta_reads'] <= 3, $label . ' metadata N+1: ' . wp_json_encode( $counts ) );
	asc_assert_same( $writes, $counts['writes'], $label . ' unexpected database writes' );
	asc_assert_same( 0, $counts['schema'], $label . ' frontend schema probe' );
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI test diagnostics.
	fwrite( STDOUT, '    ' . $label . ': ' . wp_json_encode( $counts ) . "\n" );
}

asc_it(
	'large library: 10k posts and 10k attachments have bounded cold-cache SQL (TEST-01)',
	function () {
		$fixture = new AI_Site_Connector_Performance_Fixture();
		$key     = AI_Site_Connector_REST_Controller::LAST_REQUEST_OPTION;
		$prior   = get_option( $key, null );
		$screen  = isset( $GLOBALS['current_screen'] ) ? $GLOBALS['current_screen'] : null;
		$GLOBALS['current_screen'] = new class() {
			public function in_admin() { return false; }
		};
		// Only Application Password requests are stamped (R20UX-01).
		$GLOBALS['wp_rest_application_password_status'] = wp_get_current_user();
		try {
			$fixture->seed();
			asc_assert_same( AI_Site_Connector_Audit_Log::DB_VERSION, get_option( AI_Site_Connector_Audit_Log::DB_VERSION_OPTION ), 'current schema precondition' );
			rest_get_server(); // Route registration is not part of a paginated read.
			asc_it_with_permissions(
				array( AI_Site_Connector_Permissions::TOOL_EXPORT_MANIFEST => true ),
				function () use ( $fixture, $key ) {
					$small = array();
					// R56QA-01: the manifest checks every attachment's parent too.
					foreach ( array( 'inventory', 'media', 'manifest' ) as $tool ) {
						// First page at two sizes, a deep page, and the final full page.
						foreach ( array( array( 0, 10 ), array( 0, 500 ), array( 9000, 500 ), array( 9500, 500 ) ) as $page ) {
							list( $start, $limit ) = $page;
							$ids   = 'inventory' === $tool ? $fixture->posts : $fixture->attachments;
							$after = 0 === $start ? $ids[0] - 1 : $ids[ $start - 1 ];
							$args  = array( 'limit' => $limit, 'after_id' => $after );
							$route = '/media/audit';
							if ( 'inventory' === $tool ) {
								$route = '/export/content-inventory';
								$args += array( 'post_type' => AI_Site_Connector_Performance_Fixture::POST_TYPE, 'include_terms' => false, 'include_seo' => false );
							} elseif ( 'manifest' === $tool ) {
								$route = '/export/media-manifest';
							} else {
								$args['only_issues'] = false;
							}
							// A different, fresh value catches missing throttling even when
							// several requests complete in the same wall-clock second.
							$fresh = gmdate( 'c', time() - 5 );
							update_option( $key, $fresh, false );
							list( $response, $counts ) = ai_site_connector_performance_measure( static function () use ( $route, $args ) {
								return asc_it_rest( 'GET', $route, $args );
							} );
							$label = $tool . ' start=' . $start . ' limit=' . $limit;
							asc_assert_same( 200, $response->get_status(), $label . ' status' );
							$data = $response->get_data();
							asc_assert_same( 10000 - $start, $data['total'], $label . ' remaining total' );
							asc_assert_same( array_slice( $ids, $start, $limit ), array_column( $data['items'], 'inventory' === $tool ? 'id' : 'attachment_id' ), $label . ' exact IDs' );
							asc_assert_same( 9500 === $start ? null : $ids[ $start + $limit - 1 ], $data['next_after_id'], $label . ' cursor' );
							asc_assert_same( $fresh, get_option( $key ), $label . ' fresh timestamp unchanged' );
							ai_site_connector_performance_assert_budget( $counts, $label );
							if ( 10 === $limit ) {
								$small[ $tool ] = $counts['queries'];
							} else {
								asc_assert( $counts['queries'] <= $small[ $tool ] + 5, $label . ' query count grew with page size/depth' );
							}
							foreach ( $data['items'] as $i => $item ) {
								$image = $fixture->attachments[ $start + $i ];
								if ( 'inventory' === $tool ) {
									asc_assert_same( $image, $item['featured_image']['id'], $label . ' unique thumbnail' );
									asc_assert( false !== strpos( $item['featured_image']['url'], '/image-' . $image . '.jpg' ), $label . ' thumbnail URL' );
								} elseif ( 'manifest' === $tool ) {
									asc_assert_same( $fixture->parent_of( $start + $i ), $item['attached_to'], $label . ' attachment parent' );
									asc_assert_same( 'Synthetic image', $item['alt'], $label . ' attachment alt' );
								} else {
									asc_assert_same( 640, $item['width'], $label . ' attachment metadata' );
									asc_assert_same( true, $item['has_alt'], $label . ' attachment alt' );
								}
							}
						}
					}

					// Expiry permits one success-stamp write, then the request burst
					// must be read-only again. These routes do not create audit rows.
					$stale = gmdate( 'c', time() - 120 );
					update_option( $key, $stale, false );
					$read = static function () {
						return asc_it_rest( 'GET', '/export/content-inventory', array( 'post_type' => AI_Site_Connector_Performance_Fixture::POST_TYPE, 'limit' => 10, 'include_terms' => false, 'include_seo' => false ) );
					};
					for ( $i = 0; $i < 4; ++$i ) {
						list( $response, $counts ) = ai_site_connector_performance_measure( $read );
						asc_assert_same( 200, $response->get_status(), 'request burst status' );
						ai_site_connector_performance_assert_budget( $counts, 'timestamp burst request=' . $i, 0 === $i ? 1 : 0 );
						asc_assert( get_option( $key ) !== $stale, 'stale success stamp refreshed' );
					}

					// R51QA-02: wp_media_duplicates (and the export bundle) stat up
					// to DUP_MAX_SCAN attachments and hash up to DUP_FILES_PER_CALL
					// files per call. Attachment meta must load in batches, never
					// one cold-cache postmeta query per attachment or file. The
					// service is called directly so rate-limiter bookkeeping does
					// not blur the count; scan state writes are bounded chunks.
					$media   = AI_Site_Connector_Media_Audit::class;
					$copies  = $fixture->write_files( 300, 'TEST_FAKE_DUPLICATE_BYTES' );
					$scan_id = '';
					try {
						list( $stat, $counts ) = ai_site_connector_performance_measure( static function () use ( $media ) {
							return $media::duplicates( array( 'max_scan' => $media::DUP_MAX_SCAN ) );
						} );
						asc_assert( is_array( $stat ), 'duplicates stat call: ' . wp_json_encode( $stat ) );
						$scan_id = $stat['scan_id'];
						asc_assert_same( 'hash', $stat['phase'], 'one stat call covers the library' );
						asc_assert( $stat['scanned'] >= 10000, 'stat call scanned the fixture' );
						$batches = (int) ceil( $stat['scanned'] / $media::DUP_META_BATCH );
						asc_assert( $counts['meta_reads'] <= 2 + $batches, 'duplicates stat metadata N+1: ' . wp_json_encode( $counts ) );
						asc_assert( $counts['queries'] <= 50 + 4 * (int) ceil( $stat['scanned'] / $media::DUP_CHUNK_SIZE ), 'duplicates stat query budget: ' . wp_json_encode( $counts ) );
						asc_assert_same( 0, $counts['schema'], 'duplicates stat schema probe' );
						// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI test diagnostics.
						fwrite( STDOUT, '    duplicates stat: ' . wp_json_encode( $counts ) . "\n" );

						list( $hash, $counts ) = ai_site_connector_performance_measure( static function () use ( $media, $scan_id ) {
							return $media::duplicates( array( 'scan_id' => $scan_id ) );
						} );
						asc_assert( is_array( $hash ), 'duplicates hash call: ' . wp_json_encode( $hash ) );
						asc_assert( $hash['hashed_files'] >= count( $copies ), 'hash call hashed the fixture files: ' . wp_json_encode( $hash['hashed_files'] ) );
						$chunks = (int) ceil( $hash['hashed_files'] / $media::DUP_CHUNK_SIZE );
						asc_assert( $counts['meta_reads'] <= 2 + $chunks, 'duplicates hash metadata N+1: ' . wp_json_encode( $counts ) );
						// The completing call also reads and deletes every state chunk.
						asc_assert( $counts['queries'] <= 50 + 6 * (int) ceil( $stat['scanned'] / $media::DUP_CHUNK_SIZE ), 'duplicates hash query budget: ' . wp_json_encode( $counts ) );
						// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI test diagnostics.
						fwrite( STDOUT, '    duplicates hash: ' . wp_json_encode( $counts ) . "\n" );

						$done = $hash;
						for ( $i = 0; $i < 10 && ! $done['complete']; ++$i ) {
							$done = $media::duplicates( array( 'scan_id' => $done['scan_id'] ) );
							asc_assert( is_array( $done ), 'duplicates resume call' );
						}
						asc_assert_same( true, $done['complete'], 'duplicate scan completes' );
						$group = array();
						foreach ( $done['by_hash'] as $g ) {
							if ( hash( 'sha256', 'TEST_FAKE_DUPLICATE_BYTES' ) === $g['sha256'] ) {
								$group = $g['attachment_ids'];
							}
						}
						asc_assert_same( $copies, $group, 'fixture copies grouped by content hash' );
					} finally {
						// A failed assertion must not leave scan rows for the next run.
						AI_Site_Connector_Media_Audit::abandon_scan( $scan_id );
					}
				}
			);
		} finally {
			unset( $GLOBALS['wp_rest_application_password_status'] );
			$GLOBALS['current_screen'] = $screen;
			if ( null === $prior ) {
				delete_option( $key );
			} else {
				update_option( $key, $prior, false );
			}
			$fixture->cleanup();
		}
	}
);
