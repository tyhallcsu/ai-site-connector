<?php
/**
 * MCP completion/complete against real WordPress (R5API-29): suggested
 * post ids respect read and edit rights and the export_manifest
 * permission, and prompt post_type completion lists real post types.
 *
 * @package AI_Site_Connector_Tests
 */

/**
 * completion/complete values for a ref, argument and partial value.
 *
 * @param array  $ref   MCP ref.
 * @param string $name  Argument name.
 * @param string $value Partial value.
 * @return array JSON-RPC response.
 */
function asc_it_complete( array $ref, $name, $value ) {
	return asc_it_mcp(
		'completion/complete',
		array(
			'ref'      => $ref,
			'argument' => array(
				'name'  => $name,
				'value' => $value,
			),
		)
	);
}

asc_it(
	'mcp completions: initialize declares completions and post_type completes to real types (R5API-29)',
	function () {
		$admin = asc_it_user( 'administrator' );
		try {
			asc_it_as_user(
				$admin,
				function () {
					$init = asc_it_mcp( 'initialize', array( 'protocolVersion' => '2025-06-18' ) );
					asc_assert( isset( $init['result']['capabilities']['completions'] ), 'completions capability missing' );

					$res = asc_it_complete( array( 'type' => 'ref/prompt', 'name' => 'fix_broken_links' ), 'post_type', 'p' );
					$values = $res['result']['completion']['values'];
					asc_assert( in_array( 'post', $values, true ) && in_array( 'page', $values, true ), 'post and page missing: ' . wp_json_encode( $values ) );
					asc_assert( ! in_array( 'attachment', $values, true ), 'attachment offered' );

					$bad = asc_it_complete( array( 'type' => 'ref/prompt', 'name' => 'no_such_prompt' ), 'target', '' );
					asc_assert_same( -32602, $bad['error']['code'], 'unknown prompt' );
					$bad = asc_it_complete( array( 'type' => 'ref/resource', 'uri' => 'wp://nope/{id}' ), 'id', '' );
					asc_assert_same( -32602, $bad['error']['code'], 'unknown template' );
				}
			);
		} finally {
			asc_it_delete_user( $admin );
		}
	}
);

asc_it(
	'mcp completions: a title search finds non-ASCII titles in another case (R60API-02)',
	function () {
		$admin = asc_it_user( 'administrator' );
		$id    = 0;
		try {
			$id = asc_it_post( array( 'post_title' => 'ÉCOLER60 МОСКВА', 'post_author' => $admin ) );
			asc_it_as_user(
				$admin,
				function () use ( $id ) {
					foreach ( array( 'écoler60', 'москва' ) as $search ) {
						$res = asc_it_complete( array( 'type' => 'ref/resource', 'uri' => 'wp://post/{id}' ), 'id', $search );
						asc_assert( in_array( (string) $id, $res['result']['completion']['values'], true ), $search . ': ' . wp_json_encode( $res ) );
					}
				}
			);
		} finally {
			if ( $id ) {
				wp_delete_post( $id, true );
			}
			asc_it_delete_user( $admin );
		}
	}
);

asc_it(
	'mcp completions: suggested post ids never leak drafts or private posts the caller cannot edit (R5API-29)',
	function () {
		$admin       = asc_it_user( 'administrator' );
		$contributor = asc_it_user( 'contributor' );
		$ids         = array();
		try {
			$ids['published']     = asc_it_post( array( 'post_title' => 'ASC IT r5api29 published', 'post_author' => $admin ) );
			$ids['other_draft']   = asc_it_post( array( 'post_title' => 'ASC IT r5api29 other draft', 'post_status' => 'draft', 'post_author' => $admin ) );
			$ids['other_private'] = asc_it_post( array( 'post_title' => 'ASC IT r5api29 other private', 'post_status' => 'private', 'post_author' => $admin ) );
			$ids['own_draft']     = asc_it_post( array( 'post_title' => 'ASC IT r5api29 own draft', 'post_status' => 'draft', 'post_author' => $contributor ) );

			asc_it_as_user(
				$contributor,
				function () use ( $ids ) {
					foreach ( array( 'id prefix' => null, 'title search' => 'ASC IT r5api29' ) as $label => $search ) {
						$prompt = array();
						$templ  = array();
						foreach ( $ids as $key => $id ) {
							$value = null === $search ? (string) $id : $search;
							$p     = asc_it_complete( array( 'type' => 'ref/prompt', 'name' => 'seo_audit' ), 'target', $value );
							$t     = asc_it_complete( array( 'type' => 'ref/resource', 'uri' => 'wp://post/{id}' ), 'id', $value );
							asc_assert( isset( $p['result']['completion'], $t['result']['completion'] ), $label . ' completion failed: ' . wp_json_encode( array( $p, $t ) ) );
							$prompt[ $key ] = in_array( (string) $id, $p['result']['completion']['values'], true );
							$templ[ $key ]  = in_array( (string) $id, $t['result']['completion']['values'], true );
							asc_assert( count( $p['result']['completion']['values'] ) <= 100, 'over 100 values' );
						}
						// Prompt targets: readable published posts and posts the caller can edit.
						asc_assert( $prompt['published'], $label . ': published post missing from prompt target' );
						asc_assert( $prompt['own_draft'], $label . ': own draft missing from prompt target' );
						asc_assert( ! $prompt['other_draft'], $label . ': another author\'s draft leaked' );
						asc_assert( ! $prompt['other_private'], $label . ': another author\'s private post leaked' );
						// wp://post/{id}: only what resources/read would return (edit_post).
						asc_assert( $templ['own_draft'], $label . ': own draft missing from wp://post/{id}' );
						asc_assert( ! $templ['published'], $label . ': uneditable post offered for wp://post/{id}' );
						asc_assert( ! $templ['other_draft'] && ! $templ['other_private'], $label . ': unreadable post offered for wp://post/{id}' );
					}
				}
			);

			asc_it_as_user(
				$admin,
				function () use ( $ids ) {
					$t = asc_it_complete( array( 'type' => 'ref/resource', 'uri' => 'wp://post/{id}' ), 'id', (string) $ids['other_private'] );
					asc_assert( in_array( (string) $ids['other_private'], $t['result']['completion']['values'], true ), 'admin cannot complete own private post' );
					asc_it_with_permissions(
						array( 'export_manifest' => false ),
						function () use ( $ids ) {
							$t = asc_it_complete( array( 'type' => 'ref/resource', 'uri' => 'wp://post/{id}' ), 'id', (string) $ids['published'] );
							asc_assert_same( array(), $t['result']['completion']['values'], 'template completion without export_manifest' );
						}
					);
				}
			);
		} finally {
			foreach ( $ids as $id ) {
				wp_delete_post( $id, true );
			}
			asc_it_delete_user( $contributor );
			asc_it_delete_user( $admin );
		}
	}
);

asc_it(
	'mcp completions: read_content and Application Password route scopes limit suggested ids (R5API-29)',
	function () {
		$admin = asc_it_user( 'administrator' );
		$ids   = array();
		try {
			asc_it_as_user(
				$admin,
				function () use ( &$ids ) {
					$ids['post'] = asc_it_post( array( 'post_title' => 'ASC IT r5api29 scoped post' ) );
					$ids['page'] = asc_it_post(
						array(
							'post_title' => 'ASC IT r5api29 scoped page',
							'post_type'  => 'page',
						)
					);
					$target = array(
						'type' => 'ref/prompt',
						'name' => 'safe_content_edit',
					);
					$templ  = array(
						'type' => 'ref/resource',
						'uri'  => 'wp://post/{id}',
					);

					asc_it_with_permissions(
						array( 'read_content' => false ),
						function () use ( $ids, $target ) {
							$res = asc_it_complete( $target, 'target', (string) $ids['post'] );
							asc_assert_same( array(), $res['result']['completion']['values'], 'prompt target completion without read_content' );
						}
					);

					asc_it_with_scoped_password(
						array(
							array(
								'method' => 'POST',
								'route'  => '/' . AI_SITE_CONNECTOR_REST_NAMESPACE . '/mcp',
							),
							array(
								'method' => 'GET',
								'route'  => '/wp/v2/pages/*',
							),
						),
						function () use ( $ids, $target, $templ ) {
							$page = asc_it_complete( $target, 'target', (string) $ids['page'] );
							asc_assert( in_array( (string) $ids['page'], $page['result']['completion']['values'], true ), 'in-scope page missing: ' . wp_json_encode( $page ) );
							$post = asc_it_complete( $target, 'target', (string) $ids['post'] );
							asc_assert( ! in_array( (string) $ids['post'], $post['result']['completion']['values'], true ), 'out-of-scope post suggested' );
							$res = asc_it_complete( $templ, 'id', (string) $ids['page'] );
							asc_assert_same( array(), $res['result']['completion']['values'], 'wp://post/{id} completion without the export route in scope' );
						}
					);
				}
			);
		} finally {
			foreach ( $ids as $id ) {
				wp_delete_post( $id, true );
			}
			asc_it_delete_user( $admin );
		}
	}
);

/**
 * Queries one cold-cache completion/complete runs, and its result.
 *
 * @param array  $ref   MCP ref.
 * @param string $name  Argument name.
 * @param string $value Partial value.
 * @return array { 0: JSON-RPC response, 1: query count }
 */
function asc_it_complete_counted( array $ref, $name, $value ) {
	global $wpdb;
	wp_cache_flush();
	$before = $wpdb->num_queries;
	$res    = asc_it_complete( $ref, $name, $value );
	return array( $res, $wpdb->num_queries - $before );
}

asc_it(
	'mcp completions: a 300-candidate completion loads posts in one query, not one per candidate (R14QA-01)',
	function () {
		$admin = asc_it_user( 'administrator' );
		$ids   = array();
		try {
			wp_defer_term_counting( true );
			for ( $i = 0; $i < 300; $i++ ) {
				$ids[] = asc_it_post( array( 'post_title' => 'ASC IT r14qa01 bulk ' . $i, 'post_author' => $admin ) );
			}
			$ids[] = asc_it_post( array( 'post_title' => 'ASC IT r14qa01solo', 'post_author' => $admin ) );
			wp_defer_term_counting( false );

			asc_it_as_user(
				$admin,
				function () use ( $ids ) {
					$templ  = array( 'type' => 'ref/resource', 'uri' => 'wp://post/{id}' );
					$target = array( 'type' => 'ref/prompt', 'name' => 'seo_audit' );

					// Warm-up so one-off per-request work (options, rate limit
					// rows) is not counted against either measurement.
					asc_it_complete( $templ, 'id', 'r14qa01solo' );

					list( $one, $one_q ) = asc_it_complete_counted( $templ, 'id', 'r14qa01solo' );
					asc_assert_same( array( (string) end( $ids ) ), $one['result']['completion']['values'], 'single-candidate completion' );

					list( $many, $many_q ) = asc_it_complete_counted( $templ, 'id', 'r14qa01' );
					asc_assert_same( 100, count( $many['result']['completion']['values'] ), '300-candidate completion values: ' . wp_json_encode( $many ) );
					asc_assert( true === $many['result']['completion']['hasMore'], '300-candidate completion hasMore' );
					asc_assert( ! array_diff( $many['result']['completion']['values'], array_map( 'strval', $ids ) ), 'unexpected ids suggested' );

					list( $recent, $recent_q ) = asc_it_complete_counted( $target, 'target', '' );
					asc_assert_same( 100, count( $recent['result']['completion']['values'] ), 'empty-value completion values' );

					$counts = array(
						'one'    => $one_q,
						'many'   => $many_q,
						'recent' => $recent_q,
					);
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI test diagnostics.
					fwrite( STDOUT, '    completion queries: ' . wp_json_encode( $counts ) . "\n" );
					// Before R14QA-01 each uncached candidate cost its own
					// get_post() SELECT: about 300 extra queries here.
					asc_assert( $many_q <= 40 && $recent_q <= 40, 'completion query budget: ' . wp_json_encode( $counts ) );
					asc_assert( $many_q - $one_q <= 10, 'per-candidate queries: ' . wp_json_encode( $counts ) );
				}
			);
		} finally {
			wp_defer_term_counting( false );
			foreach ( $ids as $id ) {
				wp_delete_post( $id, true );
			}
			asc_it_delete_user( $admin );
		}
	}
);
