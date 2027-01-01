<?php
/**
 * Older export routes: per-item access and draft dates.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'export: recent-changes lists only posts the caller can edit',
	function () {
		$contrib = asc_it_user( 'contributor' );
		$own     = asc_it_post( array( 'post_author' => $contrib, 'post_status' => 'draft', 'post_title' => 'Own draft' ) );
		$other   = asc_it_post( array( 'post_status' => 'draft', 'post_title' => 'ASC IT other draft' ) );
		try {
			$res = asc_it_as_user( $contrib, function () {
				return asc_it_rest( 'GET', '/export/recent-changes', array( 'limit' => 500 ) );
			} );
			asc_assert_same( 200, $res->get_status(), 'status' );
			$data = $res->get_data();
			$ids  = array_column( $data['items'], 'id' );
			asc_assert( in_array( $own, $ids, true ), 'own draft missing' );
			asc_assert( ! in_array( $other, $ids, true ), 'other draft listed' );
			asc_assert( $data['omitted_forbidden'] >= 1, 'omitted count' );
		} finally {
			wp_delete_post( $own, true );
			wp_delete_post( $other, true );
			asc_it_delete_user( $contrib );
		}
	}
);

asc_it(
	'export: recent-changes since filter keeps never-published drafts',
	function () {
		$draft = asc_it_post( array( 'post_status' => 'draft' ) );
		try {
			$data = asc_it_rest( 'GET', '/export/recent-changes', array( 'since' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ), 'limit' => 500 ) )->get_data();
			$by   = array_column( $data['items'], null, 'id' );
			asc_assert( isset( $by[ $draft ] ), 'draft missing from since filter' );
			asc_assert( '0000-00-00 00:00:00' !== $by[ $draft ]['modified_gmt'], 'zero GMT date returned' );
		} finally {
			wp_delete_post( $draft, true );
		}
	}
);

asc_it(
	'export: media manifest hides attachments of posts the caller cannot read',
	function () {
		$author  = asc_it_user( 'author' );
		$private = asc_it_post( array( 'post_status' => 'private' ) );
		$public  = asc_it_post();
		$hidden  = wp_insert_attachment( array( 'post_title' => 'ASC IT hidden', 'post_mime_type' => 'text/plain', 'post_status' => 'inherit' ), false, $private );
		$shown   = wp_insert_attachment( array( 'post_title' => 'ASC IT shown', 'post_mime_type' => 'text/plain', 'post_status' => 'inherit' ), false, $public );
		try {
			$data = asc_it_as_user( $author, function () {
				return asc_it_rest( 'GET', '/export/media-manifest', array( 'limit' => 5000, 'include_sha256' => false ) )->get_data();
			} );
			$ids = array_column( $data['items'], 'attachment_id' );
			asc_assert( in_array( $shown, $ids, true ), 'public attachment missing' );
			asc_assert( ! in_array( $hidden, $ids, true ), 'attachment of private post listed' );
			asc_assert( $data['omitted_forbidden'] >= 1, 'omitted count' );
		} finally {
			wp_delete_attachment( $hidden, true );
			wp_delete_attachment( $shown, true );
			wp_delete_post( $private, true );
			wp_delete_post( $public, true );
			asc_it_delete_user( $author );
		}
	}
);

asc_it(
	'export: media manifest pagination counts hidden rows and hashes only by opt-in',
	function () {
		$author  = asc_it_user( 'author' );
		$private = asc_it_post( array( 'post_status' => 'private' ) );
		$upload  = wp_upload_bits( 'asc-it-manifest.txt', null, 'ASC manifest hash fixture' );
		asc_assert( empty( $upload['error'] ), 'fixture upload' );
		$ids = array();
		try {
			foreach ( array( $private, 0, 0 ) as $parent ) {
				$ids[] = (int) wp_insert_attachment( array( 'post_title' => 'ASC IT manifest', 'post_mime_type' => 'text/plain', 'post_status' => 'inherit' ), $upload['file'], $parent );
			}
			$all    = get_posts( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'posts_per_page' => -1, 'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'ids' ) );
			$offset = array_search( $ids[0], array_map( 'intval', $all ), true );
			$page = asc_it_as_user( $author, function () use ( $offset ) {
				return asc_it_rest( 'GET', '/export/media-manifest', array( 'limit' => 1, 'offset' => $offset ) )->get_data();
			} );
			asc_assert_same( count( $all ), $page['total'], 'total database rows' );
			asc_assert_same( 0, $page['count'], 'hidden page yields no items' );
			asc_assert_same( 1, $page['omitted_forbidden'], 'hidden item counted' );
			asc_assert_same( $offset + 1, $page['next_offset'], 'cursor advances over hidden row' );
			$page = asc_it_rest( 'GET', '/export/media-manifest', array( 'limit' => 2, 'offset' => $offset + 1 ) )->get_data();
			asc_assert_same( array_slice( $ids, 1 ), array_column( $page['items'], 'attachment_id' ), 'last page items' );
			asc_assert_same( null, $page['next_offset'], 'last page completes' );
			asc_assert_same( '', $page['items'][0]['sha256'], 'REST defaults hashing off' );
			$direct = AI_Site_Connector_Export::media_manifest( array( 'offset' => $offset + 1, 'limit' => 1 ) );
			asc_assert_same( '', $direct['items'][0]['sha256'], 'shared service defaults hashing off' );
			$hashed = asc_it_rest( 'GET', '/export/media-manifest', array( 'limit' => 1, 'offset' => $offset + 1, 'include_sha256' => true ) )->get_data();
			asc_assert_same( hash( 'sha256', 'ASC manifest hash fixture' ), $hashed['items'][0]['sha256'], 'explicit hashing works' );
		} finally {
			foreach ( $ids as $id ) {
				wp_delete_attachment( $id, true );
			}
			wp_delete_file( $upload['file'] );
			wp_delete_post( $private, true );
			asc_it_delete_user( $author );
		}
	}
);

asc_it(
	'export: manifest hash deadline returns a retryable offset without dropping a file',
	function () {
		$upload = wp_upload_bits( 'asc-it-manifest-budget.txt', null, 'ASC manifest time budget' );
		asc_assert( empty( $upload['error'] ), 'fixture upload' );
		$id = (int) wp_insert_attachment( array( 'post_title' => 'ASC IT hash deadline', 'post_mime_type' => 'text/plain', 'post_status' => 'inherit' ), $upload['file'] );
		try {
			$all    = get_posts( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'posts_per_page' => -1, 'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'ids' ) );
			$offset = array_search( $id, array_map( 'intval', $all ), true );
			$budget = static function () {
				// Elapse even the minimum budget before querying/hashing.
				usleep( 5000 );
				return 0.001;
			};
			$limited = asc_it_with_filter( 'ai_site_connector_media_manifest_time_budget', $budget, function () use ( $offset ) {
				return AI_Site_Connector_Export::media_manifest( array( 'limit' => 1, 'offset' => $offset, 'include_sha256' => true ) );
			} );
			asc_assert_same( true, $limited['time_budget_exhausted'], 'elapsed deadline reported' );
			asc_assert_same( array(), $limited['items'], 'no partial digest returned' );
			asc_assert_same( $offset, $limited['next_offset'], 'timed out file retained at cursor' );
			$resumed = AI_Site_Connector_Export::media_manifest( array( 'limit' => 1, 'offset' => $limited['next_offset'], 'include_sha256' => true ) );
			asc_assert_same( $id, $resumed['items'][0]['attachment_id'], 'same file resumed' );
			asc_assert_same( hash( 'sha256', 'ASC manifest time budget' ), $resumed['items'][0]['sha256'], 'complete hash on retry' );
			asc_assert_same( false, $resumed['time_budget_exhausted'], 'normal budget' );
			asc_assert_same( null, $resumed['next_offset'], 'resumed final page completes' );
		} finally {
			wp_delete_attachment( $id, true );
			wp_delete_file( $upload['file'] );
		}
	}
);

asc_it(
	'export: authenticated admin download emits JSON without creating public files',
	function () {
		$uploads = wp_upload_dir();
		$pattern = trailingslashit( $uploads['basedir'] ) . 'ai-site-connector/exports/*';
		$before  = glob( $pattern );
		$code = 'wp_set_current_user( get_user_by( "login", "admin" )->ID ); '
			. '$_POST["export_kind"] = "recent-changes"; '
			. '$_REQUEST[AI_Site_Connector_Admin_Page::NONCE_FIELD] = wp_create_nonce( "ai_site_connector_export_write" ); '
			. 'AI_Site_Connector_Admin_Page::handle_export_write();';
		$result = WP_CLI::runcommand( 'eval ' . escapeshellarg( $code ), array( 'return' => 'all', 'exit_error' => false ) );
		asc_assert_same( 0, $result->return_code, 'admin download succeeds' );
		$data = json_decode( $result->stdout, true );
		asc_assert( is_array( $data ) && isset( $data['items'] ), 'download body is a manifest, not a redirect or HTML' );
		asc_assert_same( $before, glob( $pattern ), 'no public export or Apache config created' );
	}
);

asc_it(
	'export: recent-changes refuses internal post types (SEC2-12)',
	function () {
		$block = asc_it_post( array( 'post_type' => 'wp_block', 'post_title' => 'ASC IT reusable block' ) );
		try {
			foreach ( array( 'wp_block', 'wp_template', 'wp_navigation', 'customize_changeset', 'revision' ) as $type ) {
				$res = asc_it_rest( 'GET', '/export/recent-changes', array( 'post_types' => array( 'post', $type ) ) );
				asc_assert_same( 400, $res->get_status(), $type . ' status' );
				$data = $res->get_data();
				asc_assert_same( 'rest_invalid_param', $data['code'], $type . ' code' );
			}
			$direct = AI_Site_Connector_Export::recent_changes( array( 'post_types' => array( 'wp_block' ) ) );
			asc_assert( is_wp_error( $direct ), 'service accepted wp_block' );

			$ok = asc_it_rest( 'GET', '/export/recent-changes', array( 'post_types' => array( 'post', 'page' ), 'limit' => 500 ) );
			asc_assert_same( 200, $ok->get_status(), 'post,page status' );
			$types = array_unique( array_column( $ok->get_data()['items'], 'type' ) );
			asc_assert( ! in_array( 'wp_block', $types, true ), 'wp_block listed' );
		} finally {
			wp_delete_post( $block, true );
		}
	}
);

asc_it(
	'export: recent-changes refuses a malformed post_types entry instead of listing post and page (R58API-05, R58QA-02)',
	function () {
		foreach ( array( array( '!!!' ), array( 'page', '!!!' ) ) as $types ) {
			$label = implode( ',', $types );
			$rest  = asc_it_rest( 'GET', '/export/recent-changes', array( 'post_types' => $types ) );
			asc_assert_same( 400, $rest->get_status(), "REST {$label}" );
			$body = $rest->get_data();
			asc_assert_same( 'rest_invalid_param', $body['code'], "REST {$label} code" );
			asc_assert_same( 'post_types', $body['data']['param'], "REST {$label} names the parameter" );
			$mcp = asc_it_mcp_call( 'wp_recent_changes', array( 'post_types' => $types ) );
			asc_assert( $mcp['is_error'], "MCP accepted {$label}" );
		}
		asc_assert_same( 200, asc_it_rest( 'GET', '/export/recent-changes', array( 'post_types' => array(), 'limit' => 1 ) )->get_status(), 'empty list keeps the default' );
	}
);

asc_it(
	'export: page export refuses privacy requests and hidden types like an unknown id (R18SEC-01)',
	function () {
		$editor  = asc_it_user( 'editor' );
		$request = asc_it_post(
			array(
				'post_type'    => 'user_request',
				'post_title'   => 'r18sec01-requester@example.invalid',
				'post_name'    => 'export_personal_data',
				'post_status'  => 'request-pending',
				'post_content' => '',
			)
		);
		$page    = asc_it_post( array( 'post_type' => 'page', 'post_title' => 'R18SEC-01 page' ) );
		$missing = $page + 100000;
		try {
			asc_it_with_permissions(
				array( 'export_manifest' => true ),
				function () use ( $editor, $request, $page, $missing ) {
					asc_it_as_user(
						$editor,
						function () use ( $request, $page, $missing ) {
							// Precondition: core maps edit_post on user_request to an editor.
							asc_assert( current_user_can( 'edit_post', $request ), 'editor cannot edit_post the request; test proves nothing' );

							$direct = AI_Site_Connector_Export::page_content( $request );
							asc_assert( is_wp_error( $direct ), 'service exported a user_request' );
							asc_assert_same( 'rest_post_invalid_id', $direct->get_error_code(), 'service code' );

							$hidden  = asc_it_rest( 'GET', '/export/page/' . $request );
							$unknown = asc_it_rest( 'GET', '/export/page/' . $missing );
							asc_assert_same( $unknown->get_status(), $hidden->get_status(), 'REST status differs from an unknown id' );
							asc_assert_same( $unknown->get_data()['code'], $hidden->get_data()['code'], 'REST code differs from an unknown id' );
							asc_assert( false === strpos( wp_json_encode( $hidden->get_data() ), 'r18sec01-requester' ), 'REST leaked the requester' );

							$call = asc_it_mcp_call( 'wp_export_page', array( 'id' => $request ) );
							asc_assert( $call['is_error'], 'MCP wp_export_page exported a user_request' );
							asc_assert( false === strpos( wp_json_encode( $call['data'] ), 'r18sec01-requester' ), 'MCP tool leaked the requester' );

							$read = asc_it_mcp( 'resources/read', array( 'uri' => 'wp://post/' . $request ) );
							asc_assert( isset( $read['error'] ), 'MCP wp://post read a user_request' );
							asc_assert( false === strpos( wp_json_encode( $read ), 'r18sec01-requester' ), 'MCP resource leaked the requester' );

							$ok = asc_it_rest( 'GET', '/export/page/' . $page );
							asc_assert_same( 200, $ok->get_status(), 'page export still works' );
						}
					);
				}
			);
		} finally {
			wp_delete_post( $request, true );
			wp_delete_post( $page, true );
			asc_it_delete_user( $editor );
		}
	}
);

asc_it(
	'export: recent-changes rejects an unparseable since on REST and MCP (R18API-01)',
	function () {
		$res = asc_it_rest( 'GET', '/export/recent-changes', array( 'since' => 'not-a-date-r18' ) );
		asc_assert_same( 400, $res->get_status(), 'REST status' );
		$data = $res->get_data();
		asc_assert_same( 'rest_invalid_param', $data['code'], 'REST code' );
		asc_assert_same( 'since', $data['data']['param'], 'REST param' );

		$direct = AI_Site_Connector_Export::recent_changes( array( 'since' => 'not-a-date-r18' ) );
		asc_assert( is_wp_error( $direct ), 'service (also backs WP-CLI) accepted a bad since' );

		$call = asc_it_mcp_call( 'wp_recent_changes', array( 'since' => 'not-a-date-r18' ) );
		asc_assert( $call['is_error'], 'MCP wp_recent_changes accepted a bad since' );
		asc_assert( false !== strpos( wp_json_encode( $call['data'] ), 'since' ), 'MCP error does not name since' );

		// R61API-02: strtotime() reads a bare year as 20:26 today.
		$year = asc_it_rest( 'GET', '/export/recent-changes', array( 'since' => '2026' ) );
		asc_assert_same( 400, $year->get_status(), 'REST bare year' );
		asc_assert( asc_it_mcp_call( 'wp_recent_changes', array( 'since' => '2026' ) )['is_error'], 'MCP accepted a bare year' );

		$ok = asc_it_rest( 'GET', '/export/recent-changes', array( 'since' => '2026-01-31T00:00:00Z' ) );
		asc_assert_same( 200, $ok->get_status(), 'valid since still works' );
	}
);

asc_it(
	'export: recent-changes pages with has_more and next_cursor, ties broken by ID, on REST and MCP (R21API-01)',
	function () {
		global $wpdb;
		$ids = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$ids[] = asc_it_post( array( 'post_title' => 'R21API-01 tie ' . $i ) );
		}
		$ids[] = asc_it_post( array( 'post_title' => 'R21API-01 newest' ) );
		try {
			// Three posts share one modified time; the fourth is newer.
			foreach ( $ids as $n => $id ) {
				$when = 3 === $n ? '2099-01-02 00:00:00' : '2099-01-01 00:00:00';
				$wpdb->update( $wpdb->posts, array( 'post_modified' => $when, 'post_modified_gmt' => $when ), array( 'ID' => $id ) );
				clean_post_cache( $id );
			}
			$since  = '2098-12-31T00:00:00Z';
			$seen   = array();
			$cursor = '';
			$pages  = 0;
			do {
				$params = array( 'since' => $since, 'limit' => 1 );
				if ( '' !== $cursor ) {
					$params['cursor'] = $cursor;
				}
				$res = asc_it_rest( 'GET', '/export/recent-changes', $params );
				asc_assert_same( 200, $res->get_status(), 'status: ' . wp_json_encode( $res->get_data() ) );
				$data = $res->get_data();
				asc_assert( array_key_exists( 'has_more', $data ) && array_key_exists( 'next_cursor', $data ), 'no has_more/next_cursor' );
				$seen   = array_merge( $seen, array_column( $data['items'], 'id' ) );
				$cursor = (string) $data['next_cursor'];
				++$pages;
			} while ( $data['has_more'] && $pages < 10 );
			$ties = array_slice( $ids, 0, 3 );
			rsort( $ties );
			asc_assert_same( array_merge( array( $ids[3] ), $ties ), $seen, 'every changed post once, newest first, ties by ID DESC' );
			asc_assert_same( 4, $pages, 'pages' );
			asc_assert( null === $data['next_cursor'], 'last page has no cursor' );

			$first = asc_it_mcp_call( 'wp_recent_changes', array( 'since' => $since, 'limit' => 2 ) );
			asc_assert( ! $first['is_error'] && true === $first['data']['has_more'], 'MCP first page: ' . wp_json_encode( $first['data'] ) );
			$next = asc_it_mcp_call( 'wp_recent_changes', array( 'since' => $since, 'limit' => 2, 'cursor' => $first['data']['next_cursor'] ) );
			asc_assert( ! $next['is_error'], 'MCP next page: ' . wp_json_encode( $next['data'] ) );
			asc_assert_same( array_slice( $ties, 1 ), array_column( $next['data']['items'], 'id' ), 'MCP second page' );
			asc_assert( false === $next['data']['has_more'], 'MCP has_more on the last page' );

			$bad = asc_it_rest( 'GET', '/export/recent-changes', array( 'cursor' => 'not a cursor!' ) );
			asc_assert_same( 400, $bad->get_status(), 'invalid cursor status' );
			// R22SEC-06: a hand-made position that is not a row's real one is refused.
			$crafted = asc_it_rest( 'GET', '/export/recent-changes', array( 'cursor' => '20990101000001-' . $ids[0] ) );
			asc_assert_same( 400, $crafted->get_status(), 'crafted plain cursor status' );
			asc_assert( false !== strpos( (string) $first['data']['next_cursor'], '.' ), 'issued cursors are signed: ' . $first['data']['next_cursor'] );
		} finally {
			foreach ( $ids as $id ) {
				wp_delete_post( $id, true );
			}
		}
	}
);
