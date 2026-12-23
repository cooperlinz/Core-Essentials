<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Security: the screen and settings for signing in (sign-in page, protection, passkeys, two-step sign-in), the
 * site-wide captcha (used by sign-in and Forms, so it stays available with Forms switched off) and encryption. Always on, whatever modules are switched off, so switching off Essentials UI+ can never switch
 * off sign-in protection. Settings live in the ce_security option (moved from ce_coreui in 1.13).
 */
final class CE_Guard {

	const OPT  = 'ce_security';
	const PAGE = 'ce-security';
	const ENC  = 'ce-encryption';
	const CAP  = 'ce-captcha';
	const LOCK = 'ce-lockouts';
	const TABS = [ 'ce-lockouts', 'ce-captcha', 'ce-encryption' ];
	const KEYS = [ 'login_look', 'login_guard', 'login_captcha', 'passkeys', 'tfa', 'tfa_who' ];

	private static $o = null;

	static function defaults() {
		return [ 'login_look' => 1, 'login_guard' => 1, 'login_captcha' => 0, 'passkeys' => 1, 'tfa' => 0, 'tfa_who' => 'admins' ];
	}

	/** Settings. The first read after updating copies them from Essentials UI+, where 1.11 and 1.12 kept them. */
	static function o() {
		if ( null !== self::$o ) {
			return self::$o;
		}
		$s = get_option( self::OPT, null );
		if ( ! is_array( $s ) ) {
			$ui = get_option( 'ce_coreui', [] );
			$ui = is_array( $ui ) ? $ui : [];
			$s  = [];
			foreach ( self::KEYS as $k ) {
				if ( isset( $ui[ $k ] ) ) {
					$s[ $k ] = $ui[ $k ];
				}
			}
			$s = array_merge( self::defaults(), $s );
			update_option( self::OPT, $s );
		}
		self::$o = array_merge( self::defaults(), $s );
		return self::$o;
	}

	static function init() {
		CE_TwoFactor::init();
		CE_Login::init();
		CE_Passkeys::init();
		add_action( 'admin_menu', [ __CLASS__, 'menu' ], 9 );
		add_action( 'admin_post_ce_security_save', [ __CLASS__, 'save' ] );
		add_action( 'admin_post_ce_captcha_save', [ __CLASS__, 'captcha_save' ] );
		add_action( 'admin_init', [ __CLASS__, 'old_captcha_link' ] );
		add_action( 'ce_forms_purge', 'CE_Lockouts::purge' );
		if ( is_admin() ) {
			add_action( 'admin_post_ce_lockouts_save', 'CE_Lockouts::save' );
			add_action( 'admin_post_ce_lockouts_do', 'CE_Lockouts::act' );
			add_action( 'admin_post_ce_lockouts_csv', 'CE_Lockouts::csv' );
		}
	}

	/**
	 * Settings › Security. Captcha and Encryption are tabs of that one screen: their pages are filed under Settings
	 * (so their addresses and permissions work) and then taken out of the menu, with Security kept highlighted.
	 */
	static function menu() {
		add_submenu_page( 'options-general.php', 'Security', 'Security', 'manage_options', self::PAGE, [ __CLASS__, 'page' ] );
		add_submenu_page( 'options-general.php', 'Lockouts', 'Lockouts', 'manage_options', self::LOCK, [ __CLASS__, 'lockouts_page' ] );
		add_submenu_page( 'options-general.php', 'Captcha', 'Captcha', 'manage_options', self::CAP, [ __CLASS__, 'captcha_page' ] );
		add_submenu_page( 'options-general.php', 'Encryption', 'Encryption', 'manage_options', self::ENC, [ __CLASS__, 'encryption_page' ] );
		add_action( 'admin_menu', [ __CLASS__, 'fold_tabs' ], 999 );
		add_filter( 'submenu_file', [ __CLASS__, 'submenu_file' ], 20, 2 );
		add_filter( 'parent_file', [ __CLASS__, 'parent_file' ], 20 );
		add_action( 'current_screen', [ __CLASS__, 'title' ] );
	}

	/** The folded pages are out of the menu, so WordPress can't find their browser-tab title on its own. */
	static function title() {
		global $title;
		$page = sanitize_key( $_GET['page'] ?? '' ); // phpcs:ignore
		if ( in_array( $page, self::TABS, true ) && empty( $title ) ) {
			$title = [ self::CAP => __( 'Captcha', 'cooper-essentials' ), self::ENC => __( 'Encryption', 'cooper-essentials' ) ][ $page ] ?? __( 'Lockouts', 'cooper-essentials' ); // phpcs:ignore
		}
	}

	static function parent_file( $file ) {
		$page = sanitize_key( $_GET['page'] ?? '' ); // phpcs:ignore
		return in_array( $page, self::TABS, true ) ? 'options-general.php' : $file;
	}

	static function fold_tabs() {
		foreach ( self::TABS as $p ) {
			remove_submenu_page( 'options-general.php', $p );
		}
	}

	static function submenu_file( $file, $parent ) {
		$page = sanitize_key( $_GET['page'] ?? '' ); // phpcs:ignore
		return in_array( $page, self::TABS, true ) ? self::PAGE : $file;
	}

	static function url( $which = 'signin', $args = [] ) {
		return CE::url( [ 'lockouts' => self::LOCK, 'encryption' => self::ENC, 'captcha' => self::CAP ][ $which ] ?? self::PAGE, $args );
	}

	private static function head( $current ) {
		$page = [ 'signin' => self::PAGE, 'lockouts' => self::LOCK, 'captcha' => self::CAP, 'encryption' => self::ENC ][ $current ];
		$tabs = [];
		foreach ( [ 'signin' => 'Sign-in', 'lockouts' => 'Lockouts', 'captcha' => 'Captcha', 'encryption' => 'Encryption' ] as $k => $l ) {
			$tabs[ $k ] = [ $l, self::url( $k ) ];
		}
		CE::head( 'Security', 'How people sign in, and how the data Core Essentials keeps is protected.', $tabs, $current, [ 'page' => $page ] );
		echo CE_UI::security_panel(); // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped.
	}

	private static function seg( $name, $val, $opts ) {
		$h = '<div class="ce-seg" role="radiogroup">';
		foreach ( $opts as $k => $l ) {
			$h .= '<label><input type="radio" name="ce[' . esc_attr( $name ) . ']" value="' . esc_attr( $k ) . '"' . checked( $val, $k, false ) . '><span>' . esc_html( $l ) . '</span></label>';
		}
		return $h . '</div>';
	}

	/** A switch that can't be used yet: shown off and locked, and the saved value is kept. */
	private static function locked( $html ) {
		$html = preg_replace( '/<input type="hidden"[^>]*>/', '', $html );
		return str_replace( [ 'type="checkbox"', 'class="ce-switch-wrap"' ], [ 'type="checkbox" disabled aria-disabled="true"', 'class="ce-switch-wrap is-off"' ], $html );
	}

	/* --------------------------------------------------------------- sign-in */

	static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed', 403 );
		}
		$o = self::o();
		self::head( 'signin' );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="ce-form-admin">';
		echo '<input type="hidden" name="action" value="ce_security_save">';
		wp_nonce_field( 'ce_security_save' );

		CE::card_open( 'Sign-in page', 'What people see on wp-login.php.' );
		CE::row( 'Sign-in design', CE::sw( 'login_look', ! empty( $o['login_look'] ), 'Use the Essentials sign-in page' ), 'The setup assistant’s look, light or dark. Nothing loads from other servers, and other plugins’ fields keep working inside it.' );
		CE::card_close();

		CE::card_open( 'Protection', 'Stops password guessing and robots, and never reveals which accounts exist.' );
		CE::row( 'Lockouts', CE::sw( 'login_guard', ! empty( $o['login_guard'] ), 'Stop password guessing and hide which accounts exist' ), sprintf( 'Pauses password sign-in after %d wrong passwords from one connection. <a href="%s">See who is trying and change the rules</a>. Wrong usernames and wrong passwords get the same answer, Lost password answers the same either way, and the page can’t be framed by other sites.', CE_Lockouts::o( 'tries' ), esc_url( self::url( 'lockouts' ) ) ) );
		$cap     = CE_Login::captcha();
		$cap_url = self::url( 'captcha' );
		$cap_sw  = CE::sw( 'login_captcha', ! empty( $o['login_captcha'] ) && $cap, 'Ask for the captcha when signing in, resetting a password and registering' );
		CE::row( 'Captcha', $cap ? $cap_sw : self::locked( $cap_sw ), $cap
			? 'Uses ' . esc_html( CE_Forms::CAPTCHA[ $cap['p'] ][0] ) . ', set up in <a href="' . esc_url( $cap_url ) . '">Settings › Security › Captcha</a>. Skipped if its keys stop working, so nobody is locked out.'
			: '<strong>Needs a captcha set up in <a href="' . esc_url( $cap_url ) . '">Settings › Security › Captcha</a>.</strong>' );
		CE::card_close();

		CE::card_open( 'Passkeys', 'Sign in with a fingerprint, face or device PIN instead of a password.' );
		CE::row( 'Passkeys', CE::sw( 'passkeys', ! empty( $o['passkeys'] ), 'Let people sign in with a passkey' ), 'Each person adds theirs on <a href="' . esc_url( admin_url( 'profile.php#ce-passkeys' ) ) . '">their profile</a>. A passkey also stands in for the emailed code. Needs https.' );
		CE::card_close();

		$working = CE_TwoFactor::smtp_working();
		$on      = ! empty( $o['tfa'] );
		CE::card_open( 'Two-step sign-in', 'After the right password, a 6-digit code sent by email finishes signing in.' );
		if ( CE_TwoFactor::disabled_by_config() ) {
			echo '<div class="ce-notice ce-notice--warn"><p><strong>Two-step sign-in is switched off in wp-config.php</strong> (<code>CE_2FA_OFF</code>). Remove that line to turn it back on.</p></div>';
		}
		$smtp_url = CE::enabled( 'smtp' ) ? CE::url( 'ce-smtp' ) : CE::url( 'cooper-essentials' );
		$h        = CE::enabled( 'smtp' ) ? CE_SMTP::health() : [ 'ok' => 0, 'fail' => 0 ];
		if ( $working ) {
			$status = 'Codes are sent through ' . esc_html( CE_Mailer::PROVIDERS[ CE_SMTP::o()['mailer'] ][0] ) . ', which last delivered an email ' . esc_html( human_time_diff( $h['ok'] ) ) . ' ago.';
		} elseif ( $on && CE_TwoFactor::smtp_on() ) {
			$status = '<strong>The last email failed to send.</strong> Two-step sign-in stays on, but codes may not arrive. <a href="' . esc_url( $smtp_url ) . '">Check the Email Connector</a> and send a test email.';
		} else {
			$status = '<strong>Needs the Email Connector, set up and sending.</strong> ' . ( CE::enabled( 'smtp' ) ? 'Open <a href="' . esc_url( $smtp_url ) . '">Email Connector</a>, switch it on and send a test email: this unlocks as soon as one gets through.' : 'Switch on the Email Connector module on the <a href="' . esc_url( $smtp_url ) . '">Core Essentials dashboard</a>, set it up and send a test email.' );
		}
		$sw = CE::sw( 'tfa', $on && ( $working || CE_TwoFactor::smtp_on() ), 'Ask for a code from email when signing in' );
		CE::row( 'Two-step sign-in', ( $working || ( $on && CE_TwoFactor::smtp_on() ) ) ? $sw : self::locked( $sw ), $status );
		echo '<div data-when="tfa=1">';
		CE::row( 'Who needs a code', self::seg( 'tfa_who', $o['tfa_who'], [ 'admins' => 'Administrators', 'editors' => 'Administrators and editors', 'all' => 'Everyone' ] ), 'People can check “Don’t ask again on this device” for ' . (int) CE_TwoFactor::TRUST_DAYS . ' days; changing their password forgets every device. Locked out? Add <code>define( \'CE_2FA_OFF\', true );</code> to wp-config.php.' );
		echo '</div>';
		CE::card_close();

		CE::form_end();
		CE::foot();
	}

	static function save() {
		check_admin_referer( 'ce_security_save' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed', 403 );
		}
		$d = ( isset( $_POST['ce'] ) && is_array( $_POST['ce'] ) ) ? wp_unslash( $_POST['ce'] ) : []; // phpcs:ignore
		$o = self::o();
		foreach ( [ 'login_look', 'login_guard', 'passkeys' ] as $k ) {
			$o[ $k ] = CE::b( $d[ $k ] ?? 0 );
		}
		// A locked switch sends nothing, so the saved value stays.
		if ( isset( $d['login_captcha'] ) ) {
			$o['login_captcha'] = ( CE::b( $d['login_captcha'] ) && CE_Login::captcha() ) ? 1 : 0;
		}
		// Switching two-step sign-in on needs email that is proven to work; switching it off is always allowed.
		if ( isset( $d['tfa'] ) ) {
			$allowed  = CE_TwoFactor::smtp_working() || ( ! empty( $o['tfa'] ) && CE_TwoFactor::smtp_on() );
			$o['tfa'] = ( CE::b( $d['tfa'] ) && $allowed ) ? 1 : 0;
		}
		$o['tfa_who'] = in_array( $d['tfa_who'] ?? '', [ 'admins', 'editors', 'all' ], true ) ? $d['tfa_who'] : $o['tfa_who'];
		update_option( self::OPT, array_intersect_key( $o, self::defaults() ) );
		self::$o = null;
		wp_safe_redirect( self::url( 'signin', [ 'ce_msg' => 'saved' ] ) );
		exit;
	}

	/** For the tour: change some settings. */
	static function set( $changes ) {
		$o = array_merge( self::o(), array_intersect_key( $changes, self::defaults() ) );
		update_option( self::OPT, $o );
		self::$o = null;
	}

	/* --------------------------------------------------------------- captcha */

	static function lockouts_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed', 403 );
		}
		self::head( 'lockouts' );
		CE_Lockouts::screen();
		CE::foot();
	}

	/** One captcha for the whole site: the sign-in page and, when Forms is on, every form. */
	static function captcha_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed', 403 );
		}
		self::head( 'captcha' );
		CE_Forms::captcha_page();
		CE::foot();
	}

	static function captcha_save() {
		check_admin_referer( 'ce_captcha_save' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed', 403 );
		}
		$d   = ( isset( $_POST['ce'] ) && is_array( $_POST['ce'] ) ) ? wp_unslash( $_POST['ce'] ) : []; // phpcs:ignore
		$res = CE_Forms::save( $d, 'captcha' );
		$err = is_string( $res ) && 0 === strpos( $res, 'err:' );
		wp_safe_redirect( self::url( 'captcha', [ $err ? 'ce_err' : 'ce_msg' => $err ? substr( $res, 4 ) : 'saved' ] ) );
		exit;
	}

	/** Captcha used to be a tab of Forms (before 1.16.2): old links and bookmarks land here. */
	static function old_captcha_link() {
		if ( 'ce-forms' === ( $_GET['page'] ?? '' ) && 'captcha' === ( $_GET['tab'] ?? '' ) && current_user_can( 'manage_options' ) ) { // phpcs:ignore
			wp_safe_redirect( self::url( 'captcha' ) );
			exit;
		}
	}

	/* ------------------------------------------------------------ encryption */

	static function encryption_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed', 403 );
		}
		self::head( 'encryption' );
		CE_Vault::card();
		CE::foot();
	}
}
