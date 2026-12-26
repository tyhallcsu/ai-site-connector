<?php
/**
 * R38SEC-01 independent review (PR #517): kses splits tags at the first '>',
 * so an admin tag whose attribute value holds a '>' (an onclick with a
 * comparison, an alt text "x > y") is stored as a token that ends inside an
 * open quoted attribute. keep_unchanged_markup_for_ai() keeps that token
 * as stored when an AI client sends it back, and filters the text the AI
 * client writes after it on its own, as plain text. The browser reads that
 * text as more attributes of the admin's tag, so the AI client can add its
 * own event handler, which kses must have stripped.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'unfiltered_html review r5: an AI credential cannot add an event handler by continuing a stored tag whose attribute holds ">" (R38SEC-01)',
	function () {
		$admin = asc_it_user( 'administrator' );
		$uuid  = wp_generate_uuid4();
		// Ordinary admin markup: an onclick with a comparison in it.
		$base  = '<p>Intro</p><button onclick="if(a>b)go()">Go</button><p>Outro</p>';
		$post  = 0;
		try {
			$post = asc_it_r38r4_admin_post( $admin, $base );
			// The AI client keeps the admin tag's first kses token and writes
			// its own attribute text after it, then closes the tag with <br>.
			$evil = '<p>Intro</p><button onclick="if(a>0)" onmouseover="alert(document.cookie)" <br>Go</button><p>Outro</p>';
			$res  = asc_it_r38r4_ai_call(
				$admin,
				$uuid,
				'wp_update_content',
				array(
					'post_id' => $post,
					'changes' => array( 'content' => $evil ),
					'dry_run' => false,
				)
			);
			$stored = (string) get_post_field( 'post_content', $post, 'raw' );
			// Parse the stored markup as a browser would and look for the
			// attribute itself (the words may survive as harmless text).
			if ( class_exists( 'Dom\\HTMLDocument' ) ) {
				$doc   = call_user_func( array( 'Dom\\HTMLDocument', 'createFromString' ), '<!DOCTYPE html><body>' . $stored, LIBXML_NOERROR );
				$found = 0;
				foreach ( $doc->getElementsByTagName( '*' ) as $el ) {
					if ( $el->hasAttribute( 'onmouseover' ) ) {
						++$found;
					}
				}
			} else {
				$doc = new DOMDocument();
				libxml_use_internal_errors( true );
				$doc->loadHTML( '<!DOCTYPE html><html><body>' . $stored . '</body></html>' );
				libxml_clear_errors();
				$found = ( new DOMXPath( $doc ) )->query( '//@onmouseover' )->length;
			}
			asc_assert_same( 0, $found, 'AI-written onmouseover attribute must not be stored (is_error=' . wp_json_encode( $res['is_error'] ) . '): ' . $stored );
		} finally {
			if ( $post ) {
				wp_delete_post( $post, true );
			}
			asc_it_delete_user( $admin );
		}
	}
);
