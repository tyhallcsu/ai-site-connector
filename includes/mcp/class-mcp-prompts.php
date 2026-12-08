<?php
/**
 * MCP prompts (FEAT-12): reusable workflow templates a client such as
 * Claude Desktop can offer as one-click actions. Each prompt spells out the
 * plugin's safe write flow (read, dry run, human review, apply, roll back)
 * for a common job, so the agent follows it without being told.
 *
 * Prompts only produce text: they never call a tool or read site data, so
 * listing and getting them needs no tool permission beyond reaching the MCP
 * endpoint. The tools they name keep their own permission checks.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_MCP_Prompts {

	/** Longest argument value echoed into a prompt. */
	const MAX_ARGUMENT_LENGTH = 2000;

	/** The safe-write paragraph every template ends with ({safe_flow}). */
	const SAFE_FLOW = 'Never write without a dry run first. Every change goes through wp_update_content with dry_run=true (the default); show me the diff and wait for my explicit approval before repeating the same call with dry_run=false. Keep the snapshot_id each applied change returns and tell me how to undo it with wp_rollback_content. If a tool is marked UNAVAILABLE or DRY RUNS ONLY, say so and stop instead of retrying.';

	/**
	 * Prompt definitions: name => {title, description, arguments[], template}.
	 * Templates use {argument} placeholders; optional arguments that were not
	 * given are replaced by the `fallback` text of their definition.
	 *
	 * @return array<string, array>
	 */
	public static function definitions() {
		return array(
			'seo_audit'         => array(
				'title'       => 'SEO audit',
				'description' => 'Audit one page or post for on-page SEO (title, meta description, headings, images, internal links) and propose fixes as dry runs.',
				'arguments'   => array(
					array(
						'name'        => 'target',
						'description' => 'URL, path or post ID of the page to audit.',
						'required'    => true,
					),
					array(
						'name'        => 'focus_keyword',
						'description' => 'Optional keyword the page should rank for.',
						'required'    => false,
						'fallback'    => 'none given: infer the most likely one from the content and say which you chose',
					),
				),
				'template'    => "Run an on-page SEO audit of {target} on this WordPress site.\n\nFocus keyword: {focus_keyword}.\n\n1. Find the post: if {target} is a URL or path, call wp_resolve_url; if it is a number, use it as the post ID.\n2. Read it with wp_get_post (content.raw keeps block markup) and wp_export_page (SEO meta keys), and call wp_site_report once to learn which SEO plugin is active.\n3. Check: SEO title (50-60 characters) and meta description (120-160 characters), one H1 and a logical H2/H3 outline (use wp_get_blocks to see the heading blocks), image alt text (wp_media_audit with issue=missing_alt and include_context=true), internal links (wp_broken_links), slug readability and keyword placement.\n4. Report findings as a table: issue, evidence, proposed fix, priority.\n5. For each fix I approve, preview it with wp_update_content (seo, title, content or excerpt changes) as a dry run.\n\n{safe_flow}",
			),
			'fix_broken_links'  => array(
				'title'       => 'Fix broken links',
				'description' => 'Find broken internal links, propose the correct targets and repair them one post at a time with dry-run diffs and rollback.',
				'arguments'   => array(
					array(
						'name'        => 'post_type',
						'description' => 'Optional post type to scan (default: posts and pages).',
						'required'    => false,
						'fallback'    => 'all public post types (scan post and page first)',
					),
				),
				'template'    => "Find and fix broken internal links on this WordPress site.\n\nScope: {post_type}.\n\n1. Call wp_broken_links (only_broken=true), paging with next_after_id until has_more is false. It resolves links offline, so external links are not checked.\n2. For each broken link, find the intended target: try wp_resolve_url on similar paths, wp_list_posts with search or slug, and wp_redirects to see whether a redirect already exists.\n3. Present one table: post, broken URL, proposed replacement, confidence. Mark low-confidence guesses and do not fix them without my answer.\n4. For approved fixes, read each post with wp_get_post and preview a wp_update_content change of content.raw with only the link replaced (dry run, text_diff=true). Where many posts share the same broken URL, preview wp_search_replace_content instead and use its plan_token.\n5. Where a moved page should keep its old URL working, suggest wp_create_redirect (dry run first) rather than editing every link.\n\n{safe_flow}",
			),
			'safe_content_edit' => array(
				'title'       => 'Safe content edit',
				'description' => 'Make one requested edit to a post or page through the dry-run, review, apply and rollback flow.',
				'arguments'   => array(
					array(
						'name'        => 'target',
						'description' => 'URL, path or post ID of the post or page to edit.',
						'required'    => true,
					),
					array(
						'name'        => 'change',
						'description' => 'The edit to make, in plain language.',
						'required'    => true,
					),
				),
				'template'    => "Edit {target} on this WordPress site: {change}\n\n1. Find the post (wp_resolve_url for a URL or path; a number is the post ID) and read it with wp_get_post. Edit content.raw, never content.rendered, so block markup and shortcodes survive; wp_get_blocks shows the block structure, and wp_list_revisions shows recent changes by others.\n2. Change only what the request needs. Keep the existing blocks, classes and attributes.\n3. Preview with wp_update_content (dry_run=true, text_diff=true, expected_modified_gmt from step 1) and show me the diff.\n4. Only after I approve, repeat the identical call with dry_run=false. Report the snapshot_id, edit_link and preview_link.\n5. If anything looks wrong afterwards, roll back with wp_rollback_content using that snapshot_id.\n\n{safe_flow}",
			),
		);
	}

	/**
	 * prompts/list entries.
	 *
	 * @return array[]
	 */
	public static function list_prompts() {
		$out = array();
		foreach ( self::definitions() as $name => $def ) {
			$args = array();
			foreach ( $def['arguments'] as $arg ) {
				$args[] = array(
					'name'        => $arg['name'],
					'description' => $arg['description'],
					'required'    => (bool) $arg['required'],
				);
			}
			$out[] = array(
				'name'        => $name,
				'title'       => $def['title'],
				'description' => $def['description'],
				'arguments'   => $args,
			);
		}
		return $out;
	}

	/**
	 * prompts/get result for a prompt name and its arguments.
	 *
	 * @param mixed $name      Prompt name.
	 * @param mixed $arguments Client arguments (object of strings).
	 * @return array|WP_Error Result, or WP_Error 'unknown_prompt' / 'invalid_arguments'.
	 */
	public static function get_prompt( $name, $arguments ) {
		$defs = self::definitions();
		if ( ! is_string( $name ) || ! isset( $defs[ $name ] ) ) {
			return new WP_Error( 'unknown_prompt', 'Unknown prompt: ' . sanitize_text_field( is_string( $name ) ? $name : '' ) );
		}
		$def       = $defs[ $name ];
		$arguments = is_array( $arguments ) ? $arguments : array();
		$values    = array();
		$errors    = array();
		foreach ( $def['arguments'] as $arg ) {
			$key   = $arg['name'];
			$value = isset( $arguments[ $key ] ) && is_scalar( $arguments[ $key ] ) ? self::clean( (string) $arguments[ $key ] ) : '';
			if ( '' === $value ) {
				if ( $arg['required'] ) {
					$errors[] = $key . ' is required';
					continue;
				}
				$value = isset( $arg['fallback'] ) ? $arg['fallback'] : '';
			}
			$values[ $key ] = $value;
		}
		if ( $errors ) {
			return new WP_Error( 'invalid_arguments', 'Invalid prompt arguments: ' . implode( '; ', $errors ), array( 'errors' => $errors ) );
		}
		$text = $def['template'];
		// safe_flow is part of every template, not a client argument.
		$replace = array( '{safe_flow}' => self::SAFE_FLOW );
		foreach ( $values as $key => $value ) {
			$replace[ '{' . $key . '}' ] = $value;
		}
		// strtr() replaces in one pass, so a value containing "{change}" is not expanded again.
		$text = strtr( $text, $replace );
		return array(
			'description' => $def['description'],
			'messages'    => array(
				array(
					'role'    => 'user',
					'content' => array(
						'type' => 'text',
						'text' => $text,
					),
				),
			),
		);
	}

	/**
	 * An argument value as echoed into the prompt: control characters
	 * removed, whitespace trimmed, length capped.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	private static function clean( $value ) {
		$value = trim( (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/', '', $value ) );
		if ( strlen( $value ) > self::MAX_ARGUMENT_LENGTH ) {
			$value = function_exists( 'mb_strcut' ) ? mb_strcut( $value, 0, self::MAX_ARGUMENT_LENGTH, 'UTF-8' ) : substr( $value, 0, self::MAX_ARGUMENT_LENGTH );
		}
		return $value;
	}
}
