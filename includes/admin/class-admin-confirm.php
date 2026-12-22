<?php
/**
 * Server-side confirmation step for destructive admin-post forms (R20UX-05).
 *
 * Revoke, Reset to defaults, Prune now and Rollback ask "are you sure?"
 * through the data-asc-confirm submit listener in assets/admin.js. With
 * scripts blocked (CSP, an extension, a failed asset load) the form used
 * to submit straight away. The listener now adds CONFIRM_FIELD=1 when the
 * browser dialog is accepted; a request without it gets an interstitial
 * page that re-posts the same fields with the flag set, so the JS dialog
 * is a shortcut rather than the only safeguard.
 *
 * Call {@see self::require_confirmation()} after the capability and nonce
 * checks: only an authorised, valid request reaches the interstitial.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Admin_Confirm {

	/** POST field set to 1 once the action is confirmed (JS dialog or interstitial). */
	const CONFIRM_FIELD = 'ai_site_connector_confirmed';

	/**
	 * Whether the current request carries the confirmation flag.
	 *
	 * @return bool
	 */
	public static function is_confirmed() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- callers verify the nonce first.
		return isset( $_POST[ self::CONFIRM_FIELD ] ) && '1' === sanitize_text_field( wp_unslash( (string) $_POST[ self::CONFIRM_FIELD ] ) );
	}

	/**
	 * Return when the request is confirmed; otherwise end it with the
	 * interstitial confirmation page.
	 *
	 * @param array{title: string, question: string, button: string, cancel_url: string, nonce_action: string, nonce_name?: string, fields: array<string, string|int>} $args
	 *        Page text, where Cancel goes, the nonce to re-issue and the
	 *        hidden fields (including 'action') to post again.
	 */
	public static function require_confirmation( array $args ) {
		if ( self::is_confirmed() ) {
			return;
		}
		wp_die(
			self::interstitial_html( $args ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts in interstitial_html().
			esc_html( $args['title'] ),
			array(
				'response'  => 200,
				'back_link' => false,
			)
		);
	}

	/**
	 * Markup of the interstitial: heading, question, a form that re-posts
	 * the fields with a fresh nonce and the confirmation flag, and Cancel.
	 *
	 * @param array{title: string, question: string, button: string, cancel_url: string, nonce_action: string, nonce_name?: string, fields: array<string, string|int>} $args See require_confirmation().
	 * @return string
	 */
	public static function interstitial_html( array $args ) {
		$nonce_name = isset( $args['nonce_name'] ) ? (string) $args['nonce_name'] : AI_Site_Connector_Admin_Page::NONCE_FIELD;

		$hidden = sprintf(
			'<input type="hidden" name="%1$s" value="%2$s" />',
			esc_attr( $nonce_name ),
			esc_attr( wp_create_nonce( (string) $args['nonce_action'] ) )
		);
		foreach ( (array) $args['fields'] as $name => $value ) {
			$hidden .= sprintf( '<input type="hidden" name="%1$s" value="%2$s" />', esc_attr( (string) $name ), esc_attr( (string) $value ) );
		}
		$hidden .= sprintf( '<input type="hidden" name="%s" value="1" />', esc_attr( self::CONFIRM_FIELD ) );

		return sprintf(
			'<h1>%1$s</h1><p>%2$s</p><form method="post" action="%3$s">%4$s<p><button type="submit" class="button button-primary">%5$s</button> <a class="button" href="%6$s">%7$s</a></p></form>',
			esc_html( $args['title'] ),
			esc_html( $args['question'] ),
			esc_url( admin_url( 'admin-post.php' ) ),
			$hidden,
			esc_html( $args['button'] ),
			esc_url( $args['cancel_url'] ),
			esc_html__( 'Cancel', 'ai-site-connector' )
		);
	}
}
