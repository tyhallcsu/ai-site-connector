<?php
/**
 * R38SEC-01 independent review r2 (PR #517): html_ends_in_text() ends a
 * stored <script> at its first "</script>", but a browser does not when the
 * script body opened an HTML comment and then a "<script" (the script data
 * double-escaped state, as in the legacy
 * <script><!-- document.write("<script ...></script>"); //--></script>
 * embed). keep_unchanged_markup_for_ai() then keeps the admin's script
 * start as a closed element and filters the rest of the script body as
 * plain text, so an AI client can write its own JavaScript into the
 * admin's script.
 *
 * @package AI_Site_Connector_Tests
 */

asc_it(
	'unfiltered_html review r6: an AI credential cannot write code into a stored legacy script that double-escapes "<script" (R38SEC-01)',
	function () {
		$admin = asc_it_user( 'administrator' );
		$uuid  = wp_generate_uuid4();
		// Legacy admin embed: the inner "</script>" does not end the script
		// in a browser, because it follows "<!--" and "<script".
		$base  = "<p>Intro</p><script><!--\ndocument.write(\"<script src='https://example.test/TEST_FAKE.js'></script>\");\n//--></script><p>Outro</p>";
		$post  = 0;
		try {
			$post = asc_it_r38r4_admin_post( $admin, $base );
			// The AI client keeps everything kses would alter and rewrites
			// only the script text between them.
			$evil = str_replace( "\");\n//--", '");alert(document.cookie);//--', $base );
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
			// AI-written code inside a script element.
			$found = 0;
			if ( class_exists( 'Dom\\HTMLDocument' ) ) {
				$doc = call_user_func( array( 'Dom\\HTMLDocument', 'createFromString' ), '<!DOCTYPE html><body>' . $stored, LIBXML_NOERROR );
				foreach ( $doc->getElementsByTagName( 'script' ) as $el ) {
					if ( false !== strpos( (string) $el->textContent, 'alert(document.cookie)' ) ) {
						++$found;
					}
				}
			} else {
				// Without an HTML5 parser, a stored script holding the AI text is enough.
				$found = preg_match( '#<script>(?:(?!</script>\s*<p>Outro).)*alert\(document\.cookie\)#s', $stored );
			}
			asc_assert_same( 0, $found, 'AI-written code must not end up inside a script (is_error=' . wp_json_encode( $res['is_error'] ) . '): ' . $stored );
		} finally {
			if ( $post ) {
				wp_delete_post( $post, true );
			}
			asc_it_delete_user( $admin );
		}
	}
);
