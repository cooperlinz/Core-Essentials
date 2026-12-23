<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Two-step sign-in by email (Settings › Security › Sign-in).
 *
 * After the right password, chosen people are sent a 6-digit code and must type it in before they are signed in.
 * The code goes out through the Email Connector (SMTP or an API), so the setting can only be switched on once SMTP is on, configured and
 * has delivered an email with its current settings. Once on, it stays on: a failed email at sign-in refuses the
 * sign-in instead of skipping the check, so nobody can switch it off by making mail fail.
 *
 * Locked out? Add define( 'CE_2FA_OFF', true ); to wp-config.php, sign in, and fix the email settings.
 */
class CE_TwoFactor {

	const TTL        = 600;   // a code lasts 10 minutes
	const TRIES      = 5;     // wrong codes allowed before starting over
	const RESEND_GAP = 60;    // seconds between new codes
	const SENDS      = 4;     // codes per sign-in
	const ACCOUNT_TRIES = 15; // wrong codes per account per hour, across every sign-in
	const TRUST_DAYS = 30;    // "don't ask again on this device"
	const COOKIE     = 'ce_2fa';

	/* ------------------------------------------------------------ the switch */

	/** The emergency switch in wp-config.php. */
	static function disabled_by_config() {
		return defined( 'CE_2FA_OFF' ) && CE_2FA_OFF;
	}

	/** Mail can go out through SMTP at all: the module is on and has a server. Enough to keep the check running. */
	static function smtp_on() {
		if ( ! CE::enabled( 'smtp' ) || ! class_exists( 'CE_SMTP' ) ) {
			return false;
		}
		$s = CE_SMTP::o();
		return ! empty( $s['enabled'] ) && CE_Mailer::ready( $s );
	}

	/** SMTP on, and the last email sent with today's settings arrived at the mail server. Needed to switch it on. */
	static function smtp_working() {
		return self::smtp_on() && CE_SMTP::working();
	}

	/** In force on this request. */
	static function active() {
		$o = CE_Guard::o();
		return ! empty( $o['tfa'] ) && self::smtp_on() && ! self::disabled_by_config();
	}

	static function init() {
		if ( ! self::active() ) {
			return;
		}
		add_filter( 'authenticate', [ __CLASS__, 'gate' ], 60, 3 );
		add_action( 'login_form_ce_2fa', [ __CLASS__, 'screen' ] );
		add_filter( 'login_message', [ __CLASS__, 'login_message' ] );
		// WooCommerce's own sign-in (My Account and the checkout's "Click here to log in"): the code step stays in the shop.
		add_action( 'template_redirect', [ __CLASS__, 'shop_post' ], 1 );
		add_action( 'woocommerce_before_customer_login_form', [ __CLASS__, 'shop_form_start' ], 1 );
		add_action( 'woocommerce_after_customer_login_form', [ __CLASS__, 'shop_form_end' ], 999 );
	}

	/** Who must enter a code. */
	static function needs( $user ) {
		if ( ! $user instanceof WP_User || ! is_email( $user->user_email ) ) {
			return false;
		}
		switch ( CE_Guard::o()['tfa_who'] ?? 'admins' ) {
			case 'all':
				return true;
			case 'editors':
				return user_can( $user, 'edit_others_posts' ) || user_can( $user, 'manage_options' );
			default:
				return user_can( $user, 'manage_options' );
		}
	}

	/* --------------------------------------------------------------- sign in */

	/** Set while an app sign-in (see app_password()) checks a password: the app asks for the code itself. */
	private static $app = false;

	/** After the password checks out: stop here and ask for a code instead of signing in. */
	static function gate( $user, $username = '', $password = '' ) {
		if ( ! $user instanceof WP_User || ! self::needs( $user ) || self::$app ) {
			return $user;
		}
		// XML-RPC can't ask for a code, so it can't sign in people who need one.
		if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
			return new WP_Error( 'ce_2fa_xmlrpc', 'Two-step sign-in is on for this account, so it can’t sign in through XML-RPC.' );
		}
		// Application passwords are separate keys the person made themselves (REST API, XML-RPC apps); WP-CLI has no password step.
		if ( did_action( 'application_password_did_authenticate' ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return $user;
		}
		if ( self::trusted( $user ) ) {
			return $user;
		}
		if ( self::shop_login() ) {
			return self::shop_gate( $user );
		}
		if ( 'wp-login.php' !== ( $GLOBALS['pagenow'] ?? '' ) || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || empty( $_POST['log'] ) ) { // phpcs:ignore
			return self::elsewhere( $user );
		}
		if ( self::too_many_wrong( $user ) ) {
			return new WP_Error( 'ce_2fa_many', '<strong>Too many wrong sign-in codes for this account.</strong> Try again in an hour.' );
		}
		$redirect = isset( $_REQUEST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ) : ''; // phpcs:ignore
		$token    = wp_generate_password( 43, false, false );
		$p        = [
			'uid'      => $user->ID,
			'tries'    => 0,
			'sends'    => 0,
			'sent'     => 0,
			'code'     => '',
			'exp'      => 0,
			'remember' => ! empty( $_POST['rememberme'] ), // phpcs:ignore
			'redirect' => $redirect,
		];
		if ( ! self::send( $user, $token, $p ) ) {
			return new WP_Error( 'ce_2fa_mail', '<strong>We couldn’t email your sign-in code.</strong> Try again in a minute. If it keeps happening, ask the site’s administrator to check the email settings.' );
		}
		self::set_cookie( self::COOKIE, $token, time() + self::TTL );
		wp_safe_redirect( add_query_arg( 'action', 'ce_2fa', wp_login_url() ) );
		exit;
	}

	/**
	 * A right password from any other sign-in form (WooCommerce's My Account, a theme or page-builder login widget, an
	 * AJAX login): those forms can't ask for a code, so the password alone must never sign in. The code is emailed as
	 * usual and the form shows an error that links to the code screen, where signing in finishes.
	 */
	private static function elsewhere( $user ) {
		if ( self::too_many_wrong( $user ) ) {
			return new WP_Error( 'ce_2fa_many', '<strong>Too many wrong sign-in codes for this account.</strong> Try again in an hour.' );
		}
		$enter = add_query_arg( 'action', 'ce_2fa', wp_login_url() );
		$token = wp_generate_password( 43, false, false );
		$p     = [ 'uid' => $user->ID, 'tries' => 0, 'sends' => 0, 'sent' => 0, 'code' => '', 'exp' => 0, 'remember' => false, 'redirect' => '' ];
		if ( headers_sent() || ! self::send( $user, $token, $p ) ) {
			return new WP_Error( 'ce_2fa_elsewhere', sprintf( '<strong>This account uses two-step sign-in.</strong> <a href="%s">Sign in here</a> to get a code by email.', esc_url( wp_login_url() ) ) );
		}
		self::set_cookie( self::COOKIE, $token, time() + self::TTL );
		return new WP_Error( 'ce_2fa_elsewhere', sprintf( '<strong>Check your email.</strong> This account uses two-step sign-in: we sent a 6-digit code to %s. <a href="%s">Enter the code</a> to finish signing in.', esc_html( self::mask( $user->user_email ) ), esc_url( $enter ) ) );
	}

	/* ---------------------------------------------------- apps (REST, mobile) */

	/**
	 * Sign-in for an app that has its own screens (a store's mobile app): check the password and, when this account
	 * needs a code, email one and hand back a ticket instead of signing in. The app then calls app_verify() with the
	 * ticket and the code. Same codes, limits and lockouts as the sign-in screen; the ticket plays the cookie's part.
	 *
	 * Returns WP_Error, or [ 'user' => WP_User ] when no code is needed, or [ 'ticket' => string, 'to' => masked email ].
	 */
	static function app_password( $username, $password ) {
		self::$app = true;
		$user      = wp_authenticate( $username, $password );
		self::$app = false;
		if ( is_wp_error( $user ) ) {
			return $user;
		}
		if ( ! self::active() || ! self::needs( $user ) ) {
			return [ 'user' => $user ];
		}
		if ( self::too_many_wrong( $user ) ) {
			return new WP_Error( 'ce_2fa_many', 'Too many wrong sign-in codes for this account. Try again in an hour.' );
		}
		$token = wp_generate_password( 43, false, false );
		$p     = [ 'uid' => $user->ID, 'tries' => 0, 'sends' => 0, 'sent' => 0, 'code' => '', 'exp' => 0, 'remember' => false, 'redirect' => '', 'app' => 1 ];
		if ( ! self::send( $user, $token, $p ) ) {
			return new WP_Error( 'ce_2fa_mail', 'We couldn’t email your sign-in code. Try again in a minute.' );
		}
		return [ 'ticket' => $token, 'to' => self::mask( $user->user_email ) ];
	}

	/** The code for an app ticket. Returns WP_User when right, else WP_Error (codes: expired, wrong, locked). */
	static function app_verify( $ticket, $code ) {
		$ticket = preg_replace( '/[^A-Za-z0-9]/', '', (string) $ticket );
		$p      = '' !== $ticket ? self::pending( $ticket ) : false;
		$user   = $p && ! empty( $p['app'] ) ? get_userdata( (int) $p['uid'] ) : false;
		if ( ! $user ) {
			return new WP_Error( 'ce_2fa_expired', 'This sign-in expired. Sign in again to get a new code.' );
		}
		$code       = preg_replace( '/\D/', '', (string) $code );
		// Counted in one step before the code is looked at, so guesses sent at the same moment are all counted.
		$p['tries'] = max( (int) $p['tries'] + 1, (int) CE_Throttle::hit( CE_Throttle::key( 'tfa_try', $ticket, (string) $p['code'] ), self::TTL ) );
		$right      = $p['tries'] <= self::TRIES && 6 === strlen( $code ) && hash_equals( (string) $p['code'], self::hash_code( $code, $ticket ) );
		if ( ! $right ) {
			CE_Throttle::hit( self::fail_key( $user ), HOUR_IN_SECONDS );
		}
		if ( self::too_many_wrong( $user ) && ! ( $right && time() <= (int) $p['exp'] ) ) {
			delete_transient( self::key( $ticket ) );
			return new WP_Error( 'ce_2fa_locked', 'Too many wrong codes. Sign in again in an hour.' );
		}
		if ( time() > (int) $p['exp'] ) {
			self::put( $ticket, $p, self::TTL );
			return new WP_Error( 'ce_2fa_old', 'That code has expired. Ask for a new one.' );
		}
		if ( $right ) {
			delete_transient( self::key( $ticket ) );
			do_action( 'wp_login', $user->user_login, $user ); // phpcs:ignore
			return $user;
		}
		if ( $p['tries'] >= self::TRIES ) {
			delete_transient( self::key( $ticket ) );
			return new WP_Error( 'ce_2fa_locked', 'Too many wrong codes. Sign in again to get a new one.' );
		}
		$left = self::TRIES - $p['tries'];
		self::put( $ticket, $p, max( 60, (int) $p['exp'] - time() ) );
		return new WP_Error( 'ce_2fa_wrong', sprintf( 'That code isn’t right. %d %s left.', $left, 1 === $left ? 'try' : 'tries' ), [ 'left' => $left ] );
	}

	/** A new code for an app ticket, with the same gaps and limits as the sign-in screen. Returns true or WP_Error. */
	static function app_resend( $ticket ) {
		$ticket = preg_replace( '/[^A-Za-z0-9]/', '', (string) $ticket );
		$p      = '' !== $ticket ? self::pending( $ticket ) : false;
		$user   = $p && ! empty( $p['app'] ) ? get_userdata( (int) $p['uid'] ) : false;
		if ( ! $user ) {
			return new WP_Error( 'ce_2fa_expired', 'This sign-in expired. Sign in again to get a new code.' );
		}
		if ( (int) $p['sends'] >= self::SENDS ) {
			return new WP_Error( 'ce_2fa_many', 'That’s the most codes we can send for one sign-in. Use the latest one, or start again.' );
		}
		if ( time() - (int) $p['sent'] < self::RESEND_GAP ) {
			return new WP_Error( 'ce_2fa_wait', sprintf( 'Wait %d seconds before asking for a new code.', self::RESEND_GAP - ( time() - (int) $p['sent'] ) ), [ 'wait' => self::RESEND_GAP - ( time() - (int) $p['sent'] ) ] );
		}
		return self::send( $user, $ticket, $p ) ? true : new WP_Error( 'ce_2fa_mail', 'We couldn’t send a new code just now. Try again in a minute.' );
	}

	/** Wrong codes across every sign-in for one account: starting again can't be used to keep guessing. */
	private static function fail_key( $user ) {
		return CE_Throttle::key( 'tfa_fail', (string) $user->ID );
	}

	private static function too_many_wrong( $user ) {
		return CE_Throttle::get( self::fail_key( $user ) ) >= self::ACCOUNT_TRIES;
	}

	private static function key( $token ) {
		return 'ce_2fa_' . hash( 'sha256', $token );
	}

	/**
	 * The sign-in in progress is sealed with a key that includes the browser's token, which only lives in its cookie:
	 * even someone holding the database and wp-config.php can't read whose sign-in it is or replay it.
	 */
	private static function put( $token, $p, $ttl ) {
		set_transient( self::key( $token ), CE_Vault::seal_json( $p, 'tfa.' . $token ), $ttl );
	}

	private static function pending( $token ) {
		$p = CE_Vault::open_json( get_transient( self::key( $token ) ), 'tfa.' . $token, null );
		return is_array( $p ) && ! empty( $p['uid'] ) ? $p : false;
	}

	private static function hash_code( $code, $token ) {
		return hash_hmac( 'sha256', (string) $code, wp_salt( 'auth' ) . $token );
	}

	/** Make a new code, email it, and save the pending sign-in. */
	private static function send( $user, $token, &$p ) {
		$code = str_pad( (string) random_int( 0, 999999 ), 6, '0', STR_PAD_LEFT );
		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$body = sprintf(
			"Your sign-in code for %s is:\n\n%s\n\nIt works once and expires in %d minutes.\n\nIf you didn't just try to sign in, someone knows your password: sign in and change it now.\n\n%s",
			$site,
			$code,
			(int) ( self::TTL / 60 ),
			home_url( '/' )
		);
		$ok = wp_mail( $user->user_email, sprintf( '%s is your sign-in code for %s', $code, $site ), $body );
		if ( ! $ok ) {
			return false;
		}
		$p['code']  = self::hash_code( $code, $token );
		$p['exp']   = time() + self::TTL;
		$p['sent']  = time();
		$p['sends'] = (int) $p['sends'] + 1;
		self::put( $token, $p, self::TTL );
		return true;
	}

	/** wp-login.php?action=ce_2fa */
	static function screen() {
		nocache_headers();
		$token = isset( $_COOKIE[ self::COOKIE ] ) ? preg_replace( '/[^A-Za-z0-9]/', '', (string) wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : ''; // phpcs:ignore
		$p     = $token ? self::pending( $token ) : false;
		$user  = $p && empty( $p['app'] ) ? get_userdata( (int) $p['uid'] ) : false; // App tickets finish in the app.
		if ( ! $p || ! $user ) {
			self::restart( 'expired' );
		}
		$errors = new WP_Error();
		$note   = '';

		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) { // phpcs:ignore
			list( $errors, $note ) = self::handle( $user, $token, $p, 'login' );
		}

		$msg = '<p class="message">We emailed a 6-digit code to <strong>' . esc_html( self::mask( $user->user_email ) ) . '</strong>. Enter it to finish signing in.' . ( $note ? '<br><br>' . esc_html( $note ) : '' ) . '</p>';
		login_header( 'Check your email', $msg, $errors );
		$action = add_query_arg( 'action', 'ce_2fa', wp_login_url() );
		?>
		<form name="ce2faform" id="ce2faform" action="<?php echo esc_url( $action ); ?>" method="post" autocomplete="off">
			<?php wp_nonce_field( 'ce_2fa_' . hash( 'sha256', $token ), '_ce2fa', false ); ?>
			<p>
				<label for="ce_code">Sign-in code</label>
				<input type="text" name="ce_code" id="ce_code" class="input" inputmode="numeric" pattern="[0-9 ]*" maxlength="7" autocomplete="one-time-code" spellcheck="false" autofocus style="font-size:24px;letter-spacing:.3em;text-align:center">
			</p>
			<p class="forgetmenot"><input name="ce_trust" type="checkbox" id="ce_trust" value="1"> <label for="ce_trust"><?php echo esc_html( sprintf( 'Don’t ask again on this device for %d days', self::TRUST_DAYS ) ); ?></label></p>
			<p class="submit">
				<input type="submit" name="wp-submit" id="wp-submit" class="button button-primary button-large" value="Sign in">
			</p>
		</form>
		<form method="post" action="<?php echo esc_url( $action ); ?>" style="margin-top:12px;padding:0;background:none;box-shadow:none;border:0">
			<?php wp_nonce_field( 'ce_2fa_' . hash( 'sha256', $token ), '_ce2fa', false ); ?>
			<p style="text-align:center"><button type="submit" name="ce_resend" value="1" class="button-link">Didn’t get it? Send a new code</button></p>
		</form>
		<p id="nav"><a href="<?php echo esc_url( wp_login_url() ); ?>">Back to sign in</a></p>
		<?php
		login_footer( 'ce_code' );
		exit;
	}

	/**
	 * A code (or a request for a new one) posted from the sign-in screen or the shop's code form.
	 * Signs in and redirects on the right code; otherwise returns [ WP_Error, note ].
	 */
	private static function handle( $user, $token, &$p, $where ) {
		$errors = new WP_Error();
		$note   = '';
		if ( ! isset( $_POST['_ce2fa'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_ce2fa'] ) ), 'ce_2fa_' . hash( 'sha256', $token ) ) ) {
			$errors->add( 'ce_2fa_nonce', 'That form expired. Enter the code again.' );
		} elseif ( isset( $_POST['ce_resend'] ) ) {
			if ( (int) $p['sends'] >= self::SENDS ) {
				$errors->add( 'ce_2fa_many', 'That’s the most codes we can send for one sign-in. Use the latest one, or start again.' );
			} elseif ( time() - (int) $p['sent'] < self::RESEND_GAP ) {
				$errors->add( 'ce_2fa_wait', sprintf( 'Wait %d seconds before asking for a new code.', self::RESEND_GAP - ( time() - (int) $p['sent'] ) ) );
			} elseif ( self::send( $user, $token, $p ) ) {
				self::set_cookie( self::COOKIE, $token, time() + self::TTL );
				$note = 'We sent a new code. Earlier codes no longer work.';
			} else {
				$errors->add( 'ce_2fa_mail', 'We couldn’t send a new code just now. Try again in a minute.' );
			}
		} else {
			$code = preg_replace( '/\D/', '', (string) wp_unslash( $_POST['ce_code'] ?? '' ) ); // phpcs:ignore
			// Counted in one step before the code is looked at, so guesses sent at the same moment are all counted.
			$p['tries'] = max( (int) $p['tries'] + 1, (int) CE_Throttle::hit( CE_Throttle::key( 'tfa_try', $token, (string) $p['code'] ), self::TTL ) );
			$right      = $p['tries'] <= self::TRIES && 6 === strlen( $code ) && hash_equals( (string) $p['code'], self::hash_code( $code, $token ) );
			if ( ! $right ) {
				CE_Throttle::hit( self::fail_key( $user ), HOUR_IN_SECONDS );
			}
			if ( self::too_many_wrong( $user ) && ! ( $right && time() <= (int) $p['exp'] ) ) {
				delete_transient( self::key( $token ) );
				self::restart( 'locked', $where );
			}
			if ( time() > (int) $p['exp'] ) {
				$errors->add( 'ce_2fa_old', 'That code has expired. Ask for a new one below.' );
				self::put( $token, $p, self::TTL );
			} elseif ( $right ) {
				self::finish( $user, $token, $p, $where );
			} elseif ( $p['tries'] >= self::TRIES ) {
				delete_transient( self::key( $token ) );
				self::restart( 'locked', $where );
			} else {
				$left = self::TRIES - $p['tries'];
				$errors->add( 'ce_2fa_wrong', sprintf( 'That code isn’t right. %d %s left.', $left, 1 === $left ? 'try' : 'tries' ) );
				self::put( $token, $p, max( 60, (int) $p['exp'] - time() ) );
			}
		}
		return [ $errors, $note ];
	}

	/** The right code: sign in exactly as WordPress would have. */
	private static function finish( $user, $token, $p, $where = 'login' ) {
		delete_transient( self::key( $token ) );
		self::set_cookie( self::COOKIE, '', time() - YEAR_IN_SECONDS );
		if ( ! empty( $_POST['ce_trust'] ) ) { // phpcs:ignore
			$exp = time() + self::TRUST_DAYS * DAY_IN_SECONDS;
			self::set_cookie( self::trust_name(), $user->ID . '|' . $exp . '|' . self::trust_sig( $user, $exp ), $exp );
		}
		wp_set_auth_cookie( $user->ID, ! empty( $p['remember'] ), is_ssl() );
		wp_set_current_user( $user->ID );
		do_action( 'wp_login', $user->user_login, $user ); // phpcs:ignore
		if ( 'shop' === $where ) {
			$to = $p['redirect'] ?: self::account_url();
			$to = apply_filters( 'woocommerce_login_redirect', remove_query_arg( [ 'ce-2fa', 'ce-2fa-err' ], $to ), $user ); // phpcs:ignore -- WooCommerce's own filter, as its sign-in would
			wp_safe_redirect( $to ?: self::account_url() );
			exit;
		}
		$to = $p['redirect'] ?: admin_url();
		$to = apply_filters( 'login_redirect', $to, $p['redirect'], $user ); // phpcs:ignore
		if ( ! $to || admin_url() === $to ) {
			$to = user_can( $user, 'read' ) ? admin_url() : home_url( '/' );
		}
		wp_safe_redirect( $to );
		exit;
	}

	private static function restart( $why, $where = 'login' ) {
		self::set_cookie( self::COOKIE, '', time() - YEAR_IN_SECONDS );
		wp_safe_redirect( 'shop' === $where ? add_query_arg( 'ce-2fa-err', $why, self::account_url() ) : add_query_arg( 'ce_2fa', $why, wp_login_url() ) );
		exit;
	}

	static function login_message( $m ) {
		$why = sanitize_key( $_GET['ce_2fa'] ?? '' ); // phpcs:ignore
		$t   = [
			'expired' => 'Your sign-in code expired. Sign in again to get a new one.',
			'locked'  => 'Too many wrong codes. Sign in again to get a new code.',
		];
		return isset( $t[ $why ] ) ? $m . '<div id="login_error" class="notice notice-error"><p>' . esc_html( $t[ $why ] ) . '</p></div>' : $m;
	}

	/* ------------------------------------------------------------ the shop */

	/** WooCommerce's sign-in form is being posted (My Account, or the login form at checkout). */
	private static function shop_login() {
		return function_exists( 'wc_get_page_permalink' ) && 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && isset( $_POST['woocommerce-login-nonce'], $_POST['username'] ) && ! wp_doing_ajax(); // phpcs:ignore
	}

	private static function account_url() {
		$u = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'myaccount' ) : '';
		return $u ?: home_url( '/' );
	}

	/** The right password on WooCommerce's form: email a code and show the code step on My Account. */
	private static function shop_gate( $user ) {
		if ( self::too_many_wrong( $user ) ) {
			return new WP_Error( 'ce_2fa_many', '<strong>Too many wrong sign-in codes for this account.</strong> Try again in an hour.' );
		}
		// Where WooCommerce would have gone after signing in: its redirect field, or the page the form was on.
		$redirect = '';
		foreach ( [ $_POST['redirect'] ?? '', wp_get_raw_referer() ] as $r ) { // phpcs:ignore
			$r = wp_validate_redirect( esc_url_raw( wp_unslash( (string) $r ) ), '' );
			if ( $r ) {
				$redirect = remove_query_arg( [ 'ce-2fa', 'ce-2fa-err' ], $r );
				break;
			}
		}
		$token = wp_generate_password( 43, false, false );
		$p     = [ 'uid' => $user->ID, 'tries' => 0, 'sends' => 0, 'sent' => 0, 'code' => '', 'exp' => 0, 'remember' => ! empty( $_POST['rememberme'] ), 'redirect' => $redirect, 'shop' => 1 ]; // phpcs:ignore
		if ( headers_sent() || ! self::send( $user, $token, $p ) ) {
			return new WP_Error( 'ce_2fa_mail', '<strong>We couldn’t email your sign-in code.</strong> Try again in a minute. If it keeps happening, contact us.' );
		}
		self::set_cookie( self::COOKIE, $token, time() + self::TTL );
		wp_safe_redirect( add_query_arg( 'ce-2fa', '1', self::account_url() ) );
		exit;
	}

	/** The sign-in waiting for a code on this browser, from the shop's form. */
	private static function shop_pending() {
		$token = isset( $_COOKIE[ self::COOKIE ] ) ? preg_replace( '/[^A-Za-z0-9]/', '', (string) wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : ''; // phpcs:ignore
		$p     = $token ? self::pending( $token ) : false;
		$user  = $p && empty( $p['app'] ) ? get_userdata( (int) $p['uid'] ) : false;
		return $user ? [ $token, $p, $user ] : null;
	}

	private static $shop = null; // [ WP_Error, note ] after a post from the shop's code form

	static function shop_post() {
		if ( is_user_logged_in() || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! isset( $_POST['ce_2fa_shop'] ) ) { // phpcs:ignore
			return;
		}
		nocache_headers();
		$w = self::shop_pending();
		if ( ! $w ) {
			self::restart( 'expired', 'shop' );
		}
		list( $token, $p, $user ) = $w;
		self::$shop = self::handle( $user, $token, $p, 'shop' );
	}

	private static $buffering = false;

	/** On My Account, while a code is awaited, the code form takes the sign-in form's place. */
	static function shop_form_start() {
		$err = sanitize_key( $_GET['ce-2fa-err'] ?? '' ); // phpcs:ignore
		if ( $err && function_exists( 'wc_print_notice' ) ) {
			$t = [ 'expired' => 'Your sign-in code expired. Sign in again to get a new one.', 'locked' => 'Too many wrong codes. Sign in again to get a new code.' ];
			if ( isset( $t[ $err ] ) ) {
				wc_print_notice( $t[ $err ], 'error' );
			}
		}
		if ( is_user_logged_in() || ( empty( $_GET['ce-2fa'] ) && null === self::$shop ) ) { // phpcs:ignore
			return;
		}
		$w = self::shop_pending();
		if ( ! $w ) {
			return;
		}
		list( $token, $p, $user ) = $w;
		list( $errors, $note ) = self::$shop ?: [ new WP_Error(), '' ];
		foreach ( $errors->get_error_messages() as $m ) {
			wc_print_notice( esc_html( $m ), 'error' );
		}
		if ( $note ) {
			wc_print_notice( esc_html( $note ), 'notice' );
		}
		$nonce = wp_nonce_field( 'ce_2fa_' . hash( 'sha256', $token ), '_ce2fa', false, false );
		$here  = add_query_arg( 'ce-2fa', '1', self::account_url() );
		?>
		<div class="ce-2fa-shop">
			<h2>Check your email</h2>
			<p>We emailed a 6-digit code to <strong><?php echo esc_html( self::mask( $user->user_email ) ); ?></strong>. Enter it to finish signing in.</p>
			<form class="woocommerce-form woocommerce-form-login login" method="post" action="<?php echo esc_url( $here ); ?>" autocomplete="off">
				<?php echo $nonce; // phpcs:ignore WordPress.Security.EscapeOutput ?>
				<input type="hidden" name="ce_2fa_shop" value="1">
				<p class="woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide">
					<label for="ce_code">Sign-in code&nbsp;<span class="required" aria-hidden="true">*</span></label>
					<input type="text" class="woocommerce-Input woocommerce-Input--text input-text" name="ce_code" id="ce_code" inputmode="numeric" pattern="[0-9 ]*" maxlength="7" autocomplete="one-time-code" spellcheck="false" required autofocus style="font-size:1.5em;letter-spacing:.3em;text-align:center">
				</p>
				<p class="form-row">
					<label class="woocommerce-form__label woocommerce-form__label-for-checkbox"><input class="woocommerce-form__input woocommerce-form__input-checkbox" name="ce_trust" type="checkbox" value="1"> <span><?php echo esc_html( sprintf( 'Don’t ask again on this device for %d days', self::TRUST_DAYS ) ); ?></span></label>
				</p>
				<p class="form-row">
					<button type="submit" class="woocommerce-button button woocommerce-form-login__submit<?php echo function_exists( 'wc_wp_theme_get_element_class_name' ) && wc_wp_theme_get_element_class_name( 'button' ) ? ' ' . esc_attr( wc_wp_theme_get_element_class_name( 'button' ) ) : ''; ?>" value="1">Sign in</button>
				</p>
			</form>
			<form method="post" action="<?php echo esc_url( $here ); ?>">
				<?php echo $nonce; // phpcs:ignore WordPress.Security.EscapeOutput ?>
				<input type="hidden" name="ce_2fa_shop" value="1">
				<p><button type="submit" name="ce_resend" value="1" class="ce-2fa-shop__resend" style="background:none;border:0;padding:0;color:inherit;text-decoration:underline;cursor:pointer;font:inherit">Didn’t get it? Send a new code</button></p>
			</form>
			<p><a href="<?php echo esc_url( add_query_arg( 'ce-2fa-err', 'restart', self::account_url() ) ); ?>">Sign in with a different account</a></p>
		</div>
		<?php
		self::$buffering = true;
		ob_start(); // the usual sign-in and register forms, dropped below
	}

	static function shop_form_end() {
		if ( self::$buffering ) {
			ob_end_clean();
			self::$buffering = false;
		}
	}

	/* ------------------------------------------------------- trusted devices */

	private static function trust_name() {
		return 'ce_2fa_trust_' . COOKIEHASH;
	}

	/** Signed with the site's secret and the password: changing the password forgets every device. */
	private static function trust_sig( $user, $exp ) {
		return hash_hmac( 'sha256', $user->ID . '|' . $exp . '|' . substr( (string) $user->user_pass, -12 ), wp_salt( 'auth' ) );
	}

	static function trusted( $user ) {
		$c = (string) ( $_COOKIE[ self::trust_name() ] ?? '' ); // phpcs:ignore
		$a = explode( '|', $c );
		if ( 3 !== count( $a ) || (int) $a[0] !== (int) $user->ID || (int) $a[1] < time() ) {
			return false;
		}
		return hash_equals( self::trust_sig( $user, (int) $a[1] ), $a[2] );
	}

	/* --------------------------------------------------------------- helpers */

	private static function set_cookie( $name, $value, $exp ) {
		if ( headers_sent() ) {
			return;
		}
		setcookie( $name, $value, [
			'expires'  => $exp,
			'path'     => COOKIEPATH ?: '/',
			'domain'   => COOKIE_DOMAIN ?: '',
			'secure'   => is_ssl(),
			'httponly' => true,
			'samesite' => 'Lax',
		] );
		if ( SITECOOKIEPATH !== COOKIEPATH ) {
			setcookie( $name, $value, [ 'expires' => $exp, 'path' => SITECOOKIEPATH ?: '/', 'domain' => COOKIE_DOMAIN ?: '', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ] );
		}
		$_COOKIE[ $name ] = $value;
	}

	/** a•••••@example.com */
	static function mask( $email ) {
		list( $name, $domain ) = array_pad( explode( '@', (string) $email, 2 ), 2, '' );
		return mb_substr( $name, 0, 1 ) . str_repeat( '•', max( 3, min( 8, mb_strlen( $name ) - 1 ) ) ) . '@' . $domain;
	}
}
