<?php
/**
 * Submitted form input kept across a validation-error redirect (R5UX-11).
 *
 * The admin-post handlers redirect back to the tab on every error, so the
 * form would render empty again: one bad CIDR or a past expiry meant
 * picking every scope and retyping every IP. A handler that refuses a
 * submission stores the non-secret input it read in a short-lived,
 * per-user transient; the next render of that form takes (reads and
 * deletes) it and refills the fields.
 *
 * Callers sanitize every value before storing it and must never store a
 * password, token or confirmation phrase.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Admin_Form_State {

	/** Transient prefix; the form key and the user id follow. */
	const PREFIX = 'ai_site_connector_form_';

	/** Seconds the input survives: long enough for the redirect. */
	const TTL = 300;

	/**
	 * Store the input of a refused submission for the next render.
	 *
	 * @param string               $form   Form key, e.g. 'generate'.
	 * @param array<string, mixed> $values Sanitized, non-secret values.
	 */
	public static function remember( $form, array $values ) {
		set_transient( self::key( $form ), $values, self::TTL );
	}

	/**
	 * Read and delete the stored input of a form.
	 *
	 * @param string $form Form key.
	 * @return array<string, mixed> Stored values, or an empty array.
	 */
	public static function take( $form ) {
		$key  = self::key( $form );
		$data = get_transient( $key );
		if ( false === $data ) {
			return array();
		}
		delete_transient( $key );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Per-user transient key, so one admin never sees another's input.
	 *
	 * @param string $form Form key.
	 * @return string
	 */
	private static function key( $form ) {
		return self::PREFIX . sanitize_key( (string) $form ) . '_' . get_current_user_id();
	}
}
