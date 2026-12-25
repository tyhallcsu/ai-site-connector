<?php
/**
 * Setup Wizard tab: create a dedicated AI user.
 *
 * Tab renderer of AI_Site_Connector_Admin_Page (QAL-11). The facade keeps
 * a delegating wrapper for every public method; shared helpers (nonce
 * fields, flash notices, tab URLs) stay on the facade.
 *
 * @package AI_Site_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AI_Site_Connector_Admin_Wizard {

	/** Form_State key of the Create AI user form. */
	const FORM_KEY = 'wizard';

	public static function handle_create_user() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ai-site-connector' ) );
		}
		check_admin_referer( 'ai_site_connector_create_user', AI_Site_Connector_Admin_Page::NONCE_FIELD );
		// R18SEC-02: manage_options is not enough on multisite, where a
		// site admin may be barred from adding network user accounts.
		if ( ! current_user_can( 'create_users' ) ) {
			wp_die( esc_html__( 'You are not allowed to create user accounts on this site.', 'ai-site-connector' ) );
		}

		$username = isset( $_POST['ai_username'] ) ? sanitize_user( wp_unslash( $_POST['ai_username'] ), true ) : '';
		$email    = isset( $_POST['ai_email'] ) ? sanitize_email( wp_unslash( $_POST['ai_email'] ) ) : '';
		$role     = isset( $_POST['ai_role'] ) ? sanitize_key( wp_unslash( $_POST['ai_role'] ) ) : AI_SITE_CONNECTOR_OPERATOR_ROLE;
		$display  = isset( $_POST['ai_display'] ) ? sanitize_text_field( wp_unslash( $_POST['ai_display'] ) ) : __( 'AI Agent', 'ai-site-connector' );
		$confirm  = isset( $_POST['ai_admin_confirm'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['ai_admin_confirm'] ) ) ) : '';
		// R5UX-11: the form gets these back if the submission is refused.
		// The raw email is kept (sanitize_email() empties an invalid one) so
		// the admin can fix a typo. A username that sanitize_user() empties,
		// such as "!!!", is kept as typed too (R19UX-04): it used to put the
		// suggestion back in its place. Any other username is kept
		// sanitized, as create_user() checked it, so a taken "taken!" is
		// still shown as the taken "taken". The Administrator confirmation
		// phrase is never kept and has to be typed again.
		$input = array(
			'username' => '' !== $username || ! isset( $_POST['ai_username'] ) ? $username : sanitize_text_field( wp_unslash( $_POST['ai_username'] ) ),
			'email'    => isset( $_POST['ai_email'] ) ? sanitize_text_field( wp_unslash( $_POST['ai_email'] ) ) : '',
			'role'     => $role,
			'display'  => $display,
		);

		// R24SEC-01: a role the caller may not give is refused by
		// create_user() below, so the phrase is only asked of callers who
		// may give Administrator.
		if ( 'administrator' === $role
			&& AI_Site_Connector_Admin_Page::ADMIN_CONFIRM_PHRASE !== $confirm
			&& isset( AI_Site_Connector_User_Manager::assignable_roles()['administrator'] ) ) {
			AI_Site_Connector_Admin_Page::flash_public(
				sprintf(
					/* translators: %s: required confirmation phrase */
					__( 'Administrator role refused. Type the exact phrase "%s" in the confirmation field to proceed.', 'ai-site-connector' ),
					AI_Site_Connector_Admin_Page::ADMIN_CONFIRM_PHRASE
				),
				'error'
			);
			AI_Site_Connector_Audit_Log::record(
				'ai_user_admin_refused',
				array(
					'message' => sprintf( 'Refused to create AI user with Administrator role for username "%s" — typed confirmation missing or wrong.', $username ),
				)
			);
			AI_Site_Connector_Admin_Form_State::remember( self::FORM_KEY, $input );
			AI_Site_Connector_Admin_Page::redirect_back_public( 'wizard' );
		}

		// R37UX-01: wp_insert_user() does not check these lengths, and the
		// users table refuses a longer value, so refuse it here, tied to
		// its field.
		$too_long = self::length_error( $email, $display );
		if ( '' !== $too_long ) {
			$input['error'] = $too_long;
			AI_Site_Connector_Admin_Form_State::remember( self::FORM_KEY, $input );
			AI_Site_Connector_Admin_Page::flash_public( 'user_email_too_long' === $too_long ? self::email_error( $too_long ) : self::display_error( $too_long ), 'error' );
			AI_Site_Connector_Admin_Page::redirect_back_public( 'wizard' );
		}

		$result = AI_Site_Connector_User_Manager::create_user(
			array(
				'username' => $username,
				'email'    => $email,
				'role'     => $role,
				'display'  => $display,
			)
		);
		if ( is_wp_error( $result ) ) {
			// R18UX-06: the error code lets the form tie the message to its field.
			$input['error'] = sanitize_key( (string) $result->get_error_code() );
			AI_Site_Connector_Admin_Form_State::remember( self::FORM_KEY, $input );
			AI_Site_Connector_Admin_Page::flash_public( $result->get_error_message(), 'error' );
			AI_Site_Connector_Admin_Page::redirect_back_public( 'wizard' );
		}
		$message = sprintf(
			/* translators: 1: AI username, 2: WordPress user ID. */
			__( 'AI user "%1$s" (id=%2$d) created. Next, generate an Application Password for it below.', 'ai-site-connector' ),
			$username,
			$result
		);
		AI_Site_Connector_Admin_Page::flash_public( $message, 'success' );
		// Land on Credentials with the new user already chosen (UX-16).
		AI_Site_Connector_Admin_Page::redirect_back_public( 'credentials', array( 'ai_user' => (int) $result ) );
	}

	/**
	 * Take the input a refused Create AI user submission left behind,
	 * shaped for the form (R5UX-11).
	 *
	 * The error key holds the create_user() error code ('' when the
	 * refusal came from the handler itself), so the form can mark the
	 * field it belongs to (R18UX-06).
	 *
	 * @return array{username: string, email: string, role: string, display: string, error: string}|null Null when there is none.
	 */
	public static function take_wizard_input() {
		$state = AI_Site_Connector_Admin_Form_State::take( self::FORM_KEY );
		if ( ! $state ) {
			return null;
		}
		$out = array();
		foreach ( array( 'username', 'email', 'role', 'display', 'error' ) as $field ) {
			$out[ $field ] = isset( $state[ $field ] ) && is_scalar( $state[ $field ] ) ? (string) $state[ $field ] : '';
		}
		return $out;
	}

	/**
	 * Help text under the Username field (R15UX-03).
	 *
	 * "The suggested name is not taken yet" is only true of the fresh
	 * suggestion. A username kept from a refused submission may be the one
	 * WordPress just refused as taken, so that case says so and marks the
	 * field invalid instead.
	 *
	 * @param string $username  Value the field is filled with.
	 * @param string $suggested Fresh free suggestion.
	 * @return array{invalid: bool, text: string}
	 */
	public static function username_help( $username, $suggested ) {
		$rules = __( 'Use up to 60 letters, numbers, dots, dashes, underscores or @.', 'ai-site-connector' );
		if ( (string) $username === (string) $suggested ) {
			return array(
				'invalid' => false,
				'text'    => __( 'Must be unique on this site. The suggested name is not taken yet. Use up to 60 letters, numbers, dots, dashes, underscores or @.', 'ai-site-connector' ),
			);
		}
		if ( username_exists( $username ) ) {
			return array(
				'invalid' => true,
				'text'    => sprintf(
					/* translators: 1: username that is already taken, 2: a free alternative, 3: allowed characters sentence. */
					__( 'The username "%1$s" is already taken. Choose another one, for example "%2$s". %3$s', 'ai-site-connector' ),
					$username,
					$suggested,
					$rules
				),
			);
		}
		return array(
			'invalid' => false,
			'text'    => __( 'Must be unique on this site.', 'ai-site-connector' ) . ' ' . $rules,
		);
	}

	/**
	 * Error text for the Email field after a refused submission (R18UX-06).
	 *
	 * The Username field gets its error inline through username_help(); an
	 * email refusal used to be only a flash at the top of the page. The
	 * text matches the create_user() message for the same code.
	 *
	 * @param string $error_code Error code kept from create_user().
	 * @return string Error text, or '' when the error is not about the email.
	 */
	public static function email_error( $error_code ) {
		switch ( (string) $error_code ) {
			case 'invalid_email':
				return __( 'A valid email address is required.', 'ai-site-connector' );
			case 'email_exists':
				return __( 'A user with that email address already exists.', 'ai-site-connector' );
			case 'user_email_too_long':
				return __( 'The email address is too long. Use 100 characters or fewer.', 'ai-site-connector' );
		}
		return '';
	}

	/**
	 * Error text for the Display name field after a refused submission
	 * (R37UX-01).
	 *
	 * @param string $error_code Error code kept from the refusal.
	 * @return string Error text, or '' when the error is not about the display name.
	 */
	public static function display_error( $error_code ) {
		if ( 'display_name_too_long' === (string) $error_code ) {
			return __( 'The display name is too long. Use 250 characters or fewer.', 'ai-site-connector' );
		}
		return '';
	}

	/**
	 * Error code for an email or display name longer than its users table
	 * column (R37UX-01): user_email is VARCHAR(100) and display_name is
	 * VARCHAR(250). wp_insert_user() checks neither, so the insert fails.
	 *
	 * @param string $email   Sanitized email.
	 * @param string $display Sanitized display name.
	 * @return string 'user_email_too_long', 'display_name_too_long' or ''.
	 */
	public static function length_error( $email, $display ) {
		if ( mb_strlen( (string) $email ) > 100 ) {
			return 'user_email_too_long';
		}
		if ( mb_strlen( (string) $display ) > 250 ) {
			return 'display_name_too_long';
		}
		return '';
	}

	/**
	 * Error text for the Username field after a refused submission
	 * (R19UX-04). A taken name is already explained by username_help().
	 * wp_insert_user() refuses a login over 60 characters with
	 * 'user_login_too_long', which is tied to the field too (R36UX-01).
	 *
	 * @param string $error_code Error code kept from create_user().
	 * @return string Error text, or '' when the error is not about the username.
	 */
	public static function username_error( $error_code ) {
		switch ( (string) $error_code ) {
			case 'invalid_username':
				return __( 'A valid username is required.', 'ai-site-connector' );
			case 'user_login_too_long':
				return __( 'The username is too long. Use 60 characters or fewer.', 'ai-site-connector' );
		}
		return '';
	}

	/**
	 * Error text for the Administrator confirmation field (R19UX-04): the
	 * handler refuses a missing or wrong phrase itself, so the kept input
	 * has no create_user() error code and the Administrator role.
	 *
	 * @param array|null $kept take_wizard_input() result.
	 * @return string Error text, or '' when the confirmation was not refused.
	 */
	public static function admin_confirm_error( $kept ) {
		if ( ! is_array( $kept ) || '' !== $kept['error'] || 'administrator' !== $kept['role'] ) {
			return '';
		}
		return sprintf(
			/* translators: %s: required confirmation phrase */
			__( 'Administrator role refused: the confirmation phrase was missing or wrong. Type "%s" exactly.', 'ai-site-connector' ),
			AI_Site_Connector_Admin_Page::ADMIN_CONFIRM_PHRASE
		);
	}

	/**
	 * The role the wizard preselects: the least-privileged one offered (R25UX-01).
	 *
	 * Falls through AI Site Operator, Editor, then Administrator, so a site
	 * whose editable_roles filter leaves out the operator role does not
	 * default to Administrator just because core lists it first.
	 *
	 * @param array<string, string> $roles Offered roles, slug => label.
	 * @return string Role slug, or '' when none is offered.
	 */
	public static function default_role( $roles ) {
		foreach ( array( AI_SITE_CONNECTOR_OPERATOR_ROLE, 'editor', 'administrator' ) as $slug ) {
			if ( isset( $roles[ $slug ] ) ) {
				return $slug;
			}
		}
		return (string) key( $roles );
	}

	public static function render_wizard() {
		if ( ! current_user_can( 'create_users' ) ) {
			// R18SEC-02: a multisite site admin may not add network users.
			?>
		<div class="asc-card">
			<h2><?php esc_html_e( 'Create a dedicated AI user', 'ai-site-connector' ); ?></h2>
			<div class="notice notice-warning inline"><p><?php esc_html_e( 'Your account cannot create user accounts on this site. On a multisite network, ask a network administrator to create the AI user, or to let site administrators add new users in Network Settings. You can then generate an Application Password for that user on the Credentials tab.', 'ai-site-connector' ); ?></p></div>
		</div>
			<?php
			return;
		}
		// R24SEC-01: only roles the current user may give (promote_users
		// and get_editable_roles()), as on core's Add New User screen.
		$roles = AI_Site_Connector_User_Manager::assignable_roles();
		// R26UX-01: a multisite site admin is offered the operator role only.
		$operator_only = AI_Site_Connector_User_Manager::limited_to_operator_role();
		if ( ! $roles ) {
			?>
		<div class="asc-card">
			<h2><?php esc_html_e( 'Create a dedicated AI user', 'ai-site-connector' ); ?></h2>
<?php if ( $operator_only ) : ?>
			<div class="notice notice-warning inline"><p><?php esc_html_e( 'On this multisite network the Credentials tab can only manage Application Passwords of AI Site Operator users for site administrators, and your account cannot give new users that role (it may be missing on this site). Ask a network administrator to create the AI user.', 'ai-site-connector' ); ?></p></div>
<?php else : ?>
			<div class="notice notice-warning inline"><p><?php esc_html_e( 'Your account cannot give new users any of the roles an AI user needs (AI Site Operator, Editor or Administrator). Ask an administrator who can change user roles to create the AI user. You can then generate an Application Password for that user on the Credentials tab.', 'ai-site-connector' ); ?></p></div>
<?php endif; ?>
		</div>
			<?php
			return;
		}
		$suggested     = AI_Site_Connector_User_Manager::suggest_username( 'ai-agent' );
		$email_example = AI_Site_Connector_User_Manager::suggest_email( $suggested, (string) get_option( 'admin_email', '' ) );
		// Input of a refused submission, refilled below (R5UX-11).
		$kept          = self::take_wizard_input();
		$username_err  = self::username_error( $kept ? $kept['error'] : '' );
		// A refused username stays as typed, even when it was emptied (R19UX-04).
		$username      = $kept && ( '' !== $kept['username'] || '' !== $username_err ) ? $kept['username'] : $suggested;
		$display       = $kept ? $kept['display'] : __( 'AI Agent', 'ai-site-connector' );
		$username_help = self::username_help( $username, $suggested );
		if ( '' !== $username_err ) {
			$username_help = array(
				'invalid' => true,
				'text'    => $username_err . ' ' . $username_help['text'],
			);
		}
		$confirm_error = self::admin_confirm_error( $kept );
		$email_error   = self::email_error( $kept ? $kept['error'] : '' );
		$display_error = self::display_error( $kept ? $kept['error'] : '' );
		$role_default  = self::default_role( $roles );
		$has_operator  = isset( $roles[ AI_SITE_CONNECTOR_OPERATOR_ROLE ] );
		$role_selected = $kept && isset( $roles[ $kept['role'] ] ) ? $kept['role'] : $role_default;
		// The Administrator confirmation row is rendered visible so it works
		// without JavaScript; assets/admin.js hides it unless Administrator
		// is selected (R5UX-26).
		?>
		<div class="asc-card">
			<h2><?php esc_html_e( 'Create a dedicated AI user', 'ai-site-connector' ); ?></h2>
<?php if ( $has_operator ) : ?>
			<p><?php esc_html_e( 'Application Passwords inherit the user\'s permissions. We recommend "AI Site Operator" for least privilege. Avoid Administrator unless absolutely required.', 'ai-site-connector' ); ?></p>
<?php else : ?>
			<p><?php esc_html_e( 'Application Passwords inherit the user\'s permissions. Pick the lowest role that covers the work, and avoid Administrator unless absolutely required.', 'ai-site-connector' ); ?></p>
<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php AI_Site_Connector_Admin_Page::nonce_field( 'ai_site_connector_create_user' ); ?>
				<input type="hidden" name="action" value="ai_site_connector_create_user" />
				<table class="form-table">
					<tr><th><label for="ai_username"><?php esc_html_e( 'Username', 'ai-site-connector' ); ?></label></th>
						<td>
							<input type="text" id="ai_username" name="ai_username" value="<?php echo esc_attr( $username ); ?>" class="regular-text" maxlength="60" required autocomplete="off" aria-describedby="ai_username_help"<?php echo $username_help['invalid'] ? ' aria-invalid="true"' : ''; ?> />
							<p class="description" id="ai_username_help"><?php echo esc_html( $username_help['text'] ); ?></p>
						</td></tr>
					<tr><th><label for="ai_email"><?php esc_html_e( 'Email', 'ai-site-connector' ); ?></label></th>
						<td>
							<input type="email" id="ai_email" name="ai_email" value="<?php echo esc_attr( $kept ? $kept['email'] : '' ); ?>" class="regular-text" maxlength="100" required aria-describedby="ai_email_help" placeholder="<?php echo esc_attr( '' !== $email_example ? $email_example : $suggested . '@' . wp_parse_url( home_url(), PHP_URL_HOST ) ); ?>"<?php echo '' !== $email_error ? ' aria-invalid="true"' : ''; ?> />
							<p class="description" id="ai_email_help">
								<?php
								if ( '' !== $email_error ) {
									echo esc_html( $email_error ) . ' ';
								}
								esc_html_e( 'Required: WordPress gives every user a unique email. It receives the expiry reminders for this user\'s Application Passwords and any password-reset email, so use an inbox you read.', 'ai-site-connector' );
								?>
								<?php if ( '' !== $email_example ) : ?>
									<?php
									/* translators: %s: example email address. */
									echo esc_html( sprintf( __( 'A tagged copy of your own address, such as %s, usually works.', 'ai-site-connector' ), $email_example ) );
									?>
								<?php endif; ?>
							</p>
						</td></tr>
					<tr><th><label for="ai_display"><?php esc_html_e( 'Display name', 'ai-site-connector' ); ?></label></th>
						<td><input type="text" id="ai_display" name="ai_display" value="<?php echo esc_attr( $display ); ?>" class="regular-text" maxlength="250"<?php echo '' !== $display_error ? ' aria-invalid="true" aria-describedby="ai_display_help"' : ''; ?> /><?php if ( '' !== $display_error ) : ?><p class="description" id="ai_display_help"><?php echo esc_html( $display_error ); ?></p><?php endif; ?></td></tr>
					<tr><th><label for="ai_role"><?php esc_html_e( 'Role', 'ai-site-connector' ); ?></label></th>
						<td>
							<select id="ai_role" name="ai_role" data-asc-role aria-describedby="ai_role_help">
								<?php foreach ( $roles as $slug => $label ) : ?>
									<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $slug, $role_selected ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
<?php if ( $operator_only ) : ?>
							<p class="description" id="ai_role_help"><?php esc_html_e( 'Only AI Site Operator is offered: on this multisite network the Credentials tab can only manage Application Passwords of AI Site Operator users for site administrators. For an Editor or Administrator AI user, ask a network administrator.', 'ai-site-connector' ); ?></p>
<?php elseif ( $has_operator ) : ?>
							<p class="description" id="ai_role_help"><?php esc_html_e( 'AI Site Operator is the recommended least-privilege option.', 'ai-site-connector' ); ?></p>
<?php else : ?>
							<p class="description" id="ai_role_help"><?php esc_html_e( 'AI Site Operator, the recommended least-privilege role, is not offered: it is missing on this site or your account may not give it to new users. The lowest role you may give is selected by default.', 'ai-site-connector' ); ?></p>
<?php endif; ?>
						</td></tr>
<?php if ( isset( $roles['administrator'] ) ) : // Flush left so the rendered HTML (admin snapshot) is unchanged. ?>
					<tr id="asc-admin-warn-row" class="asc-admin-warn-row">
						<th><label for="ai_admin_confirm" class="asc-danger-label"><?php esc_html_e( 'Confirm Administrator', 'ai-site-connector' ); ?></label></th>
						<td>
							<div class="notice notice-error inline asc-admin-warn-notice"><p id="ai_admin_confirm_danger"><strong><?php esc_html_e( 'DANGER:', 'ai-site-connector' ); ?></strong> <?php esc_html_e( 'Administrator gives the AI agent full control of this site, including user creation, plugin install, theme switching, and file editing. The Application Password inherits ALL of those abilities.', 'ai-site-connector' ); ?></p></div>
							<p id="ai_admin_confirm_phrase"><?php
								/* translators: %s: required confirmation phrase */
								echo esc_html( sprintf( __( 'To proceed, type the exact phrase below into this field: %s', 'ai-site-connector' ), AI_Site_Connector_Admin_Page::ADMIN_CONFIRM_PHRASE ) );
							?></p>
							<input type="text" id="ai_admin_confirm" name="ai_admin_confirm" value="" class="regular-text" autocomplete="off" placeholder="<?php echo esc_attr( AI_Site_Connector_Admin_Page::ADMIN_CONFIRM_PHRASE ); ?>" aria-describedby="ai_admin_confirm_danger ai_admin_confirm_phrase ai_admin_confirm_help"<?php echo '' !== $confirm_error ? ' aria-invalid="true"' : ''; ?> />
							<p class="description" id="ai_admin_confirm_help"><?php
								// Inline open/close tags keep the rendered paragraph on one line (admin HTML snapshot).
								if ( '' !== $confirm_error ) {
									echo esc_html( $confirm_error ) . ' ';
								}
								esc_html_e( 'Only needed when the role is Administrator; leave it empty for any other role.', 'ai-site-connector' );
							?></p>
						</td></tr>
<?php endif; ?>
				</table>
				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Create AI user', 'ai-site-connector' ); ?></button></p>
			</form>
		</div>
		<?php
	}
}
