<?php
/**
 * Wrapper around WP core Application Passwords.
 *
 * Stores only metadata (uuid, name, created, last_used) — never the plaintext.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Application_Passwords {

	/**
	 * Object-level check for interactive callers (admin screens, REST):
	 * may the current user manage Application Passwords for $user_id?
	 *
	 * manage_options alone is not enough. On multisite a site admin has
	 * manage_options but not edit_user on a super admin, and must not be
	 * able to mint, rotate, or revoke that account's passwords (SEC-01).
	 * WP-CLI and the expiry sweep run without an interactive user and
	 * keep calling the service methods directly.
	 *
	 * @param int $user_id Target WP user ID.
	 * @return true|WP_Error WP_Error with status 403 when refused.
	 */
	public static function authorize_target( $user_id ) {
		$user_id = (int) $user_id;
		if ( self::may_manage_target( $user_id ) ) {
			return true;
		}
		AI_Site_Connector_Audit_Log::record(
			'application_password_target_denied',
			array(
				'status'         => 'denied',
				'target_user_id' => $user_id,
				'message'        => sprintf( 'Refused to manage Application Passwords for user id %d: the current user cannot edit that user.', $user_id ),
			)
		);
		return new WP_Error(
			'rest_forbidden_target_user',
			__( 'You are not allowed to manage Application Passwords for this user.', 'ai-site-connector' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Side-effect-free form of authorize_target(): no audit entry, no error.
	 * For read paths such as notices that only decide what to show.
	 *
	 * @param int $user_id Target WP user ID.
	 * @return bool
	 */
	public static function may_manage_target( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id > 0 && current_user_can( 'edit_user', $user_id ) ) {
			return true;
		}
		return $user_id > 0 && self::site_admin_may_manage_operator( $user_id );
	}

	/**
	 * Site allowlist a password the current user mints or rotates for
	 * $user_id must carry (R23SEC-01), or null when none is required.
	 *
	 * A site admin who manages the operator user only through the multisite
	 * carve-out (no edit_user) is trusted for this site alone, but the
	 * password is network-wide: once the operator user joins another site
	 * it would work there too, and that site admin could then no longer
	 * revoke it. So such a password is always locked to the current site.
	 *
	 * @param int $user_id Target WP user ID.
	 * @return int[]|null Blog IDs, or null when the caller has edit_user.
	 */
	public static function required_site_lock( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || current_user_can( 'edit_user', $user_id ) ) {
			return null;
		}
		if ( ! self::site_admin_may_manage_operator( $user_id ) ) {
			return null;
		}
		return array( (int) get_current_blog_id() );
	}

	/**
	 * Apply required_site_lock() to a requested site allowlist.
	 *
	 * @param int   $user_id   Target WP user ID.
	 * @param int[] $requested Blog IDs the admin asked for; empty means every site.
	 * @return int[]|WP_Error The allowlist to store (unchanged without a lock),
	 *                        or a 400 error when it names any other site.
	 */
	public static function locked_site_allowlist( $user_id, array $requested ) {
		$lock = self::required_site_lock( $user_id );
		if ( null === $lock ) {
			return $requested;
		}
		$requested = array_values( array_unique( array_map( 'intval', $requested ) ) );
		if ( ! empty( $requested ) && $lock !== $requested ) {
			return self::error(
				'invalid_site_allowlist',
				sprintf(
					/* translators: %d: ID of the current site. */
					__( 'You manage this user only on this site, so its Application Passwords can only be limited to this site (blog ID %d). Leave Sites blank or enter that ID. No Application Password was created.', 'ai-site-connector' ),
					$lock[0]
				)
			);
		}
		return $lock;
	}

	/**
	 * Confirm a freshly minted password carries its required site lock
	 * (R23SEC-01, R24QA-02). Kept for callers that only need the lock;
	 * ensure_extras_saved() also checks scopes, IPs and expiry (R25QA-01).
	 *
	 * @param int        $user_id   Owner of the new password.
	 * @param string     $uuid      UUID of the new password.
	 * @param int[]|null $site_lock required_site_lock() for the caller; null skips the check.
	 * @return true|WP_Error True when no lock is needed or it was saved.
	 */
	public static function ensure_site_lock_saved( $user_id, $uuid, $site_lock ) {
		return self::ensure_extras_saved( $user_id, $uuid, array(), $site_lock );
	}

	/**
	 * Extras keys that limit what a password can do: an empty value means
	 * "no limit", so losing one on a failed write widens the password.
	 */
	const RESTRICTING_EXTRAS = array( 'scopes', 'ip_allowlist', 'blog_ids', 'expires_at' );

	/**
	 * Restricting extras a mint path asked for, without empty (unlimited) ones.
	 *
	 * @param array $extras Extras passed to set_extras().
	 * @return array
	 */
	public static function requested_limits( array $extras ) {
		$out = array();
		foreach ( self::RESTRICTING_EXTRAS as $key ) {
			if ( isset( $extras[ $key ] ) && ! empty( $extras[ $key ] ) ) {
				$out[ $key ] = $extras[ $key ];
			}
		}
		return $out;
	}

	/**
	 * Confirm a freshly minted password carries every limit it was minted
	 * with (R24QA-02, R25QA-01): scopes, IP allowlist, site allowlist,
	 * expiry, and the carve-out site lock. When the extras write failed the
	 * password would have the user's full REST power, so it is revoked and
	 * an error returned instead of the plaintext.
	 *
	 * Expiry and the site lock must match exactly. Scopes, IP and site
	 * allowlists are normalised on save, so they must be stored and non-empty
	 * (an empty list means no limit).
	 *
	 * @param int        $user_id   Owner of the new password.
	 * @param string     $uuid      UUID of the new password.
	 * @param array      $requested Extras the caller asked to save (other keys ignored).
	 * @param int[]|null $site_lock required_site_lock() for the caller; null when none.
	 * @return true|WP_Error True when nothing was asked for or all of it was saved.
	 */
	public static function ensure_extras_saved( $user_id, $uuid, array $requested, $site_lock = null ) {
		$requested = self::requested_limits( $requested );
		if ( null === $site_lock && empty( $requested ) ) {
			return true;
		}
		$user_id = (int) $user_id;
		$uuid    = (string) $uuid;
		$stored  = class_exists( 'AI_Site_Connector_App_Password_Meta' ) ? AI_Site_Connector_App_Password_Meta::get_extras( $user_id, $uuid ) : array();
		$lost    = self::lost_limits( $stored, $requested );
		if ( null !== $site_lock ) {
			$saved = isset( $stored['blog_ids'] ) ? array_values( array_map( 'intval', (array) $stored['blog_ids'] ) ) : array();
			$want  = array_values( array_map( 'intval', (array) $site_lock ) );
			sort( $saved );
			sort( $want );
			if ( $saved !== $want || empty( $want ) ) {
				$lost[] = 'site_lock';
			}
		}
		if ( empty( $lost ) ) {
			return true;
		}
		// A lost site lock keeps its R24QA-02 code and wording.
		$lock_lost = in_array( 'site_lock', $lost, true );
		$what      = implode( ', ', $lost );
		$revoked   = WP_Application_Passwords::delete_application_password( $user_id, $uuid );
		if ( true !== $revoked ) {
			// Keep whatever extras did save: they still restrict the password.
			AI_Site_Connector_Audit_Log::record(
				$lock_lost ? 'application_password_site_lock_failed' : 'application_password_limits_failed',
				array(
					'target_user_id' => $user_id,
					'status'         => AI_Site_Connector_Audit_Log::STATUS_FAILURE,
					'message'        => $lock_lost
						? sprintf( 'Application Password %s (user id %d) could not be limited to this site, and revoking it failed too. Revoke it by hand.', $uuid, $user_id )
						: sprintf( 'Application Password %1$s (user id %2$d) was minted without its limits (%3$s), and revoking it failed too. Revoke it by hand.', $uuid, $user_id, $what ),
				)
			);
			return $lock_lost
				? self::error( 'site_lock_failed', __( 'The new Application Password could not be limited to this site, and revoking it failed. Revoke it from the Credentials tab now; it is not shown here.', 'ai-site-connector' ) )
				: self::error( 'limits_save_failed', __( 'The limits of the new Application Password (scopes, IP allowlist, sites or expiry) could not be saved, and revoking it failed. Revoke it from the Credentials tab now; it is not shown here.', 'ai-site-connector' ) );
		}
		if ( class_exists( 'AI_Site_Connector_App_Password_Meta' ) ) {
			AI_Site_Connector_App_Password_Meta::delete_extras( $user_id, $uuid );
		}
		AI_Site_Connector_Audit_Log::record(
			$lock_lost ? 'application_password_site_lock_failed' : 'application_password_limits_failed',
			array(
				'target_user_id' => $user_id,
				'status'         => AI_Site_Connector_Audit_Log::STATUS_FAILURE,
				'message'        => $lock_lost
					? sprintf( 'Application Password %s (user id %d) could not be limited to this site, so it was revoked.', $uuid, $user_id )
					: sprintf( 'Application Password %1$s (user id %2$d) was minted without its limits (%3$s), so it was revoked.', $uuid, $user_id, $what ),
			)
		);
		return $lock_lost
			? self::error( 'site_lock_failed', __( 'The new Application Password could not be limited to this site, so it was revoked. Nothing was changed; try again.', 'ai-site-connector' ) )
			: self::error( 'limits_save_failed', __( 'The limits of the new Application Password (scopes, IP allowlist, sites or expiry) could not be saved, so it was revoked. Nothing was changed; try again.', 'ai-site-connector' ) );
	}

	/**
	 * Requested limits missing from, or different in, the stored extras.
	 *
	 * @param array $stored    get_extras() of the new password.
	 * @param array $requested requested_limits() output.
	 * @return string[] Keys that did not save.
	 */
	private static function lost_limits( array $stored, array $requested ) {
		$lost = array();
		foreach ( $requested as $key => $want ) {
			$have = isset( $stored[ $key ] ) ? $stored[ $key ] : null;
			if ( 'expires_at' === $key ) {
				if ( (int) $have !== (int) $want ) {
					$lost[] = $key;
				}
				continue;
			}
			if ( ! is_array( $have ) || empty( $have ) ) {
				$lost[] = $key;
			}
		}
		return $lost;
	}

	/**
	 * Multisite carve-out: may a site administrator manage the AI operator
	 * user's Application Passwords on their own site?
	 *
	 * Core denies edit_user on any other user to everyone but super admins on
	 * multisite, which would lock site admins out of the plugin's own operator
	 * account. Application Passwords are network-wide per user, so the carve-out
	 * only applies when the target can do nothing beyond this site's operator
	 * role: not a super admin, a member of this site only, and holding exactly
	 * the AI operator role here. Anyone else still needs edit_user.
	 *
	 * @param int $user_id Target WP user ID.
	 * @return bool
	 */
	private static function site_admin_may_manage_operator( $user_id ) {
		if ( ! function_exists( 'is_multisite' ) || ! is_multisite() ) {
			return false;
		}
		if ( ! current_user_can( 'manage_options' ) || is_super_admin( $user_id ) ) {
			return false;
		}
		$blog_id = get_current_blog_id();
		$blogs   = array_map( 'intval', array_keys( (array) get_blogs_of_user( $user_id, true ) ) );
		if ( array( $blog_id ) !== $blogs ) {
			return false;
		}
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return false;
		}
		// The stored grants on this site must be exactly the operator role:
		// no other role and no per-user capability on top. Read the raw
		// meta-backed caps, not ->roles, which drops roles not yet registered
		// on this site.
		$granted = array_keys( array_filter( (array) $user->caps ) );
		return array( AI_SITE_CONNECTOR_OPERATOR_ROLE ) === $granted;
	}

	/**
	 * Generate an Application Password for a user.
	 *
	 * @param int    $user_id Target WP user ID.
	 * @param string $app_name Human-readable app name.
	 * @return array|WP_Error { uuid, app_id, name, password (plaintext - display once) } on success.
	 */
	public static function create_for_user( $user_id, $app_name ) {
		if ( ! AI_Site_Connector_Plugin::app_passwords_available() ) {
			return self::unavailable_error();
		}
		if ( ! AI_Site_Connector_Plugin::require_https() ) {
			return self::error( 'https_required', __( 'Refusing to create an Application Password over plain HTTP. Enable HTTPS or define AI_SITE_CONNECTOR_ALLOW_HTTP for local dev only.', 'ai-site-connector' ) );
		}
		$user = get_userdata( (int) $user_id );
		if ( ! $user ) {
			return self::error( 'invalid_user', __( 'User not found.', 'ai-site-connector' ) );
		}
		if ( function_exists( 'wp_is_application_passwords_available_for_user' ) && ! wp_is_application_passwords_available_for_user( $user ) ) {
			return self::unavailable_error( $user );
		}
		$app_name = sanitize_text_field( $app_name );
		if ( empty( $app_name ) ) {
			return self::error( 'invalid_name', __( 'Application Password name is required.', 'ai-site-connector' ) );
		}

		$created = WP_Application_Passwords::create_new_application_password(
			$user_id,
			array(
				'name'   => $app_name,
				'app_id' => 'ai-site-connector',
			)
		);

		if ( is_wp_error( $created ) ) {
			return $created;
		}

		list( $plaintext, $item ) = $created;

		AI_Site_Connector_Audit_Log::record(
			'application_password_created',
			array(
				'target_user_id' => (int) $user_id,
				'message'        => sprintf( 'Application Password "%s" generated for user "%s" (uuid=%s).', $app_name, $user->user_login, isset( $item['uuid'] ) ? $item['uuid'] : '' ),
			)
		);

		return array(
			'uuid'     => isset( $item['uuid'] ) ? $item['uuid'] : '',
			'app_id'   => isset( $item['app_id'] ) ? $item['app_id'] : '',
			'name'     => isset( $item['name'] ) ? $item['name'] : $app_name,
			'created'  => isset( $item['created'] ) ? $item['created'] : time(),
			'password' => $plaintext,
			'username' => $user->user_login,
		);
	}

	public static function list_for_user( $user_id ) {
		if ( ! AI_Site_Connector_Plugin::app_passwords_available() ) {
			return array();
		}
		$items = WP_Application_Passwords::get_user_application_passwords( (int) $user_id );
		if ( ! is_array( $items ) ) {
			return array();
		}
		return $items;
	}

	public static function revoke( $user_id, $uuid ) {
		if ( ! AI_Site_Connector_Plugin::app_passwords_available() ) {
			return self::unavailable_error();
		}
		$result = WP_Application_Passwords::delete_application_password( (int) $user_id, sanitize_text_field( $uuid ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		AI_Site_Connector_Audit_Log::record(
			'application_password_revoked',
			array(
				'target_user_id' => (int) $user_id,
				'message'        => sprintf( 'Application Password (uuid=%s) revoked for user id %d.', $uuid, $user_id ),
			)
		);
		/**
		 * Fired after a password is successfully revoked. Used by
		 * AI_Site_Connector_App_Password_Meta to clean up its sidecar metadata
		 * for this UUID, but other listeners can hook this too.
		 *
		 * @param int    $user_id
		 * @param string $uuid
		 */
		do_action( 'ai_site_connector_application_password_revoked', (int) $user_id, sanitize_text_field( $uuid ) );
		return true;
	}

	/**
	 * Atomic rotation: mint a new password preserving any sidecar metadata
	 * (scopes / IP allowlist / expiry), then delete the old one. If the
	 * delete fails, the just-minted password is rolled back so the operator
	 * isn't left with two valid passwords.
	 *
	 * @param int         $user_id
	 * @param string      $uuid     UUID of the password to rotate.
	 * @param string|null $new_name Optional new name; defaults to rotated_name() of the old name.
	 * @return array|WP_Error Same shape as create_for_user() on success.
	 */
	public static function rotate( $user_id, $uuid, $new_name = null ) {
		if ( ! AI_Site_Connector_Plugin::app_passwords_available() ) {
			return self::unavailable_error();
		}
		$user_id = (int) $user_id;
		$uuid    = sanitize_text_field( $uuid );
		if ( ! $user_id || '' === $uuid ) {
			return self::error( 'invalid_input', __( 'Both user ID and UUID are required.', 'ai-site-connector' ) );
		}

		// Find the existing password's record so we can copy its name + app_id.
		$existing = null;
		$items    = WP_Application_Passwords::get_user_application_passwords( $user_id );
		if ( is_array( $items ) ) {
			foreach ( $items as $item ) {
				if ( isset( $item['uuid'] ) && $item['uuid'] === $uuid ) {
					$existing = $item;
					break;
				}
			}
		}
		if ( null === $existing ) {
			return self::error( 'password_not_found', __( 'The Application Password to rotate does not exist.', 'ai-site-connector' ) );
		}

		// R19UX-01: rotation copies the extras, expiry included, so an
		// expired password would come back already expired: refused by every
		// request and revoked by the next sweep. Generate refuses a past
		// expiry for the same reason; send the admin there instead.
		if ( class_exists( 'AI_Site_Connector_App_Password_Meta' ) && AI_Site_Connector_App_Password_Meta::is_expired( $user_id, $uuid ) ) {
			return new WP_Error(
				'password_expired',
				__( 'This Application Password has expired, and rotating it would give the new password the same past expiry, so it would never work. Generate a new Application Password with a future expiry instead, then revoke the expired one.', 'ai-site-connector' ),
				array( 'status' => 409 )
			);
		}

		$resolved_name = $new_name ? sanitize_text_field( $new_name )
			: self::unique_rotated_name( $items, $uuid, isset( $existing['name'] ) ? (string) $existing['name'] : 'AI', (string) wp_date( 'Y-m-d' ) );

		// 1. Capture existing extras before we change anything.
		$had_extras = class_exists( 'AI_Site_Connector_App_Password_Meta' );
		$old_extras = $had_extras ? AI_Site_Connector_App_Password_Meta::get_extras( $user_id, $uuid ) : array();

		// R23SEC-01: a site admin managing the operator user through the
		// multisite carve-out gets a password locked to this site, whatever
		// the old one allowed (passwords minted before the lock may allow
		// every site).
		$site_lock = self::required_site_lock( $user_id );
		if ( null !== $site_lock ) {
			if ( ! $had_extras ) {
				return self::error( 'app_passwords_unavailable', __( 'This Application Password cannot be limited to this site, so it was not rotated.', 'ai-site-connector' ) );
			}
			$old_extras['blog_ids'] = $site_lock;
		}

		// 2. Mint the new password. WordPress 5.7 to 6.7 refuse a name the user
		// already has, and a second rotation on the same day resolves to the
		// old password's own name, so mint under a placeholder and rename
		// once the old password is gone.
		$mint_name = self::rotation_mint_name( $items, $uuid, $resolved_name );
		$minted    = self::create_for_user( $user_id, $mint_name );
		if ( is_wp_error( $minted ) ) {
			return $minted;
		}
		$new_uuid = isset( $minted['uuid'] ) ? (string) $minted['uuid'] : '';
		if ( '' === $new_uuid ) {
			return new WP_Error( 'rotate_failed', __( 'New password was created but its UUID could not be read.', 'ai-site-connector' ) );
		}

		// 3. Copy extras to the new UUID before deleting the old one.
		if ( $had_extras && ! empty( $old_extras ) ) {
			AI_Site_Connector_App_Password_Meta::set_extras( $user_id, $new_uuid, $old_extras );
		}
		// R24QA-02, R25QA-01: never hand back a password that lost its site
		// lock, scopes, IP allowlist or expiry. The old password is
		// untouched, so the caller still has a working one.
		$locked = self::ensure_extras_saved( $user_id, $new_uuid, $old_extras, $site_lock );
		if ( is_wp_error( $locked ) ) {
			return $locked;
		}

		// 4. Delete the old password.
		$deleted = WP_Application_Passwords::delete_application_password( $user_id, $uuid );
		if ( is_wp_error( $deleted ) ) {
			// Roll back: delete the just-minted password so we don't end up with two.
			WP_Application_Passwords::delete_application_password( $user_id, $new_uuid );
			if ( $had_extras ) {
				AI_Site_Connector_App_Password_Meta::delete_extras( $user_id, $new_uuid );
			}
			AI_Site_Connector_Audit_Log::record(
				'application_password_rotation_failed',
				array(
					'target_user_id' => $user_id,
					'message'        => sprintf( 'Rotation failed for uuid=%s — new password rolled back.', $uuid ),
				)
			);
			return $deleted;
		}

		// 4b. Give the new password its final name now that the old one is gone.
		if ( $mint_name !== $resolved_name ) {
			$renamed = WP_Application_Passwords::update_application_password( $user_id, $new_uuid, array( 'name' => $resolved_name ) );
			if ( true === $renamed ) {
				$minted['name'] = $resolved_name;
			}
		}

		// 5. Fire the same revoke signal so meta cleanup + listeners run for the old UUID.
		do_action( 'ai_site_connector_application_password_revoked', $user_id, $uuid );

		AI_Site_Connector_Audit_Log::record(
			'application_password_rotated',
			array(
				'target_user_id' => $user_id,
				'message'        => sprintf( 'Application Password rotated: old=%s → new=%s for user id %d.', $uuid, $new_uuid, $user_id ),
			)
		);
		return $minted;
	}

	/**
	 * Name to mint a rotated password under. When the target name matches
	 * the password being rotated (case-insensitively, as core compares),
	 * a placeholder derived from its UUID is used so core's duplicate-name
	 * check on WordPress 5.7 to 6.7 does not refuse the mint.
	 *
	 * @param array|mixed $items Current Application Passwords of the user.
	 * @param string      $uuid  UUID of the password being rotated.
	 * @param string      $name  Final name for the new password.
	 * @return string
	 */
	public static function rotation_mint_name( $items, $uuid, $name ) {
		if ( ! is_array( $items ) ) {
			return $name;
		}
		foreach ( $items as $item ) {
			if ( isset( $item['uuid'], $item['name'] ) && $item['uuid'] === $uuid
				&& strtolower( (string) $item['name'] ) === strtolower( (string) $name ) ) {
				return $name . ' #' . substr( md5( (string) $uuid ), 0, 8 );
			}
		}
		return $name;
	}

	/**
	 * rotated_name() for the password being rotated, made unique among the
	 * user's other passwords. Two passwords that differ only by an older
	 * "(rotated DATE)" suffix resolve to the same name, which WordPress 5.7
	 * to 6.7 refuse as a duplicate, so a counter is added before the suffix.
	 *
	 * @param array|mixed $items Current Application Passwords of the user.
	 * @param string      $uuid  UUID of the password being rotated.
	 * @param string      $name  Current name of the password being rotated.
	 * @param string      $date  Rotation date, already in the site timezone.
	 * @return string
	 */
	public static function unique_rotated_name( $items, $uuid, $name, $date ) {
		$candidate = self::rotated_name( $name, $date );
		$taken     = array();
		if ( is_array( $items ) ) {
			foreach ( $items as $item ) {
				if ( isset( $item['name'] ) && ( ! isset( $item['uuid'] ) || $item['uuid'] !== $uuid ) ) {
					$taken[ strtolower( (string) $item['name'] ) ] = true;
				}
			}
		}
		if ( ! isset( $taken[ strtolower( $candidate ) ] ) ) {
			return $candidate;
		}
		/* translators: %s: date the Application Password was rotated, e.g. 2026-12-17. */
		$base = self::rotated_base( $name, __( '(rotated %s)', 'ai-site-connector' ) );
		for ( $n = 2; $n < 1000; $n++ ) {
			$try = self::rotated_name( $base . ' (' . $n . ')', $date );
			if ( ! isset( $taken[ strtolower( $try ) ] ) ) {
				return $try;
			}
		}
		return $candidate;
	}

	/**
	 * Default name for a new Application Password. With a user, the name is
	 * made unique among that user's passwords with a " (2)", " (3)" ...
	 * counter (R20UX-02): WordPress 5.7 to 6.7 refuse a duplicate name, and
	 * on later versions identical names make the Rotate and Revoke prompts
	 * impossible to tell apart.
	 *
	 * @param int $user_id Optional target user; 0 for the plain suggestion.
	 * @return string
	 */
	public static function suggested_name( $user_id = 0 ) {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$host = $host ? $host : 'site';
		$name = sprintf( 'Claude AI Connector - %s - %s', $host, gmdate( 'Y-m-d' ) );
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || ! AI_Site_Connector_Plugin::app_passwords_available() ) {
			return $name;
		}
		return self::unique_name( WP_Application_Passwords::get_user_application_passwords( $user_id ), $name );
	}

	/**
	 * Name to mint for a Generate submission (R20UX-02). A submitted
	 * default suggestion, with or without a " (N)" counter (the form
	 * suggests one for the preselected user, and the admin may then pick
	 * another user), is replaced by a free one when $user_id already has
	 * it. Any other name is returned unchanged.
	 *
	 * @param int    $user_id   Target user, already authorized.
	 * @param string $submitted Submitted name, sanitized.
	 * @return string
	 */
	public static function default_name_for( $user_id, $submitted ) {
		$submitted = (string) $submitted;
		$base      = self::suggested_name();
		if ( $base !== $submitted && 1 !== preg_match( '/^' . preg_quote( $base, '/' ) . ' \(\d+\)$/', $submitted ) ) {
			return $submitted;
		}
		if ( (int) $user_id <= 0 || ! AI_Site_Connector_Plugin::app_passwords_available() ) {
			return $submitted;
		}
		$items = WP_Application_Passwords::get_user_application_passwords( (int) $user_id );
		if ( self::unique_name( $items, $submitted ) === $submitted ) {
			return $submitted;
		}
		return self::unique_name( $items, $base );
	}

	/**
	 * $name, or $name with the lowest " (N)" counter (N >= 2) that no
	 * password in $items uses. Names compare case-insensitively, as core's
	 * duplicate check does.
	 *
	 * @param array|mixed $items Current Application Passwords of the user.
	 * @param string      $name  Wanted name.
	 * @return string
	 */
	public static function unique_name( $items, $name ) {
		$taken = array();
		if ( is_array( $items ) ) {
			foreach ( $items as $item ) {
				if ( is_array( $item ) && isset( $item['name'] ) ) {
					$taken[ strtolower( (string) $item['name'] ) ] = true;
				}
			}
		}
		if ( ! isset( $taken[ strtolower( $name ) ] ) ) {
			return $name;
		}
		for ( $n = 2; $n < 1000; $n++ ) {
			$try = $name . ' (' . $n . ')';
			if ( ! isset( $taken[ strtolower( $try ) ] ) ) {
				return $try;
			}
		}
		return $name;
	}

	/**
	 * Name for a rotated password: the old name with one "(rotated DATE)"
	 * suffix. Earlier suffixes, in English or the site language, are
	 * stripped first so the name does not grow on every rotation (R16UX-04).
	 *
	 * @param string $name Current name of the password being rotated.
	 * @param string $date Rotation date, already in the site timezone.
	 * @return string
	 */
	public static function rotated_name( $name, $date ) {
		/* translators: %s: date the Application Password was rotated, e.g. 2026-12-17. */
		$suffix = __( '(rotated %s)', 'ai-site-connector' );
		return self::rotated_base( $name, $suffix ) . ' ' . sprintf( $suffix, $date );
	}

	/**
	 * Name with every trailing generated "(rotated DATE)" suffix removed.
	 *
	 * @param string $name   Name of a password.
	 * @param string $suffix Translated "(rotated %s)" format.
	 * @return string
	 */
	private static function rotated_base( $name, $suffix ) {
		$patterns = array();
		foreach ( array_unique( array( '(rotated %s)', str_replace( '%1$s', '%s', $suffix ) ) ) as $format ) {
			if ( false === strpos( $format, '%s' ) ) {
				continue;
			}
			// Only the generated Y-m-d date, so labels such as "(rotated manually)" stay.
			$parts      = explode( '%s', $format, 2 );
			$patterns[] = preg_quote( $parts[0], '/' ) . '\\d{4}-\\d{2}-\\d{2}' . preg_quote( $parts[1], '/' );
		}
		$base = trim( (string) $name );
		if ( $patterns ) {
			$base = trim( (string) preg_replace( '/(?:\\s*(?:' . implode( '|', $patterns ) . '))+$/u', '', $base ) );
		}
		if ( '' === $base ) {
			$base = 'AI';
		}
		return $base;
	}

	/**
	 * Application Passwords are unavailable: name the confirmed cause and
	 * its fix when known (#133), otherwise the generic message.
	 *
	 * @param WP_User|null $user Optional target for per-user restrictions.
	 * @return WP_Error
	 */
	private static function unavailable_error( $user = null ) {
		$blocker = AI_Site_Connector_Plugin::app_passwords_blocker( $user );
		if ( $blocker ) {
			return self::error( 'app_passwords_unavailable', $blocker['message'] . ' ' . $blocker['fix'], array( 'blocked_by' => $blocker['source'] ) );
		}
		return self::error( 'app_passwords_unavailable', $user ? __( 'Application Passwords are not available for this user.', 'ai-site-connector' ) : __( 'Application Passwords are not available on this site.', 'ai-site-connector' ) );
	}

	/**
	 * HTTP status of each refusal this class returns (R20QA-01). Without
	 * one, REST answers a client error such as an unknown UUID with 500.
	 */
	const ERROR_STATUS = array(
		'invalid_input'             => 400,
		'invalid_name'              => 400,
		'invalid_site_allowlist'    => 400,
		'https_required'            => 403,
		'app_passwords_unavailable' => 403,
		'invalid_user'              => 404,
		'password_not_found'        => 404,
		'site_lock_failed'          => 500,
		'limits_save_failed'        => 500,
	);

	/**
	 * WP_Error with its ERROR_STATUS status in the data.
	 *
	 * @param string $code    Error code, a key of ERROR_STATUS.
	 * @param string $message Error message.
	 * @param array  $data    Extra error data.
	 * @return WP_Error
	 */
	private static function error( $code, $message, array $data = array() ) {
		if ( isset( self::ERROR_STATUS[ $code ] ) ) {
			$data['status'] = self::ERROR_STATUS[ $code ];
		}
		return new WP_Error( $code, $message, $data );
	}
}
