<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The sign-in page (wp-login.php): the setup assistant's look, and the protection around it.
 *
 * Look: a frosted card over the setup screen's artwork, light or dark. WordPress's own markup and hooks are kept,
 * so captcha plugins, social sign-in buttons and anything else hooked into the form keep working.
 *
 * Protection, in the order WordPress checks a sign-in (after the password itself, at 20):
 *   48  one message for every wrong username or password, so nobody can test which accounts exist
 *   50  lockouts: an address after too many failures, an account after many failures from anywhere (CE_Lockouts,
 *       which also runs first and last)
 *   51  a hidden field only robots fill in
 *   55  the captcha set up in Settings › Security › Captcha, when switched on for sign-in
 *   60  the emailed code (CE_TwoFactor)
 * Lost password answers the same way whether or not the account exists, and is rate limited.
 */
class CE_Login {

	const IP_WINDOW     = 900;
	const RESET_IP      = 5;     // password reset requests per address per 15 minutes
	const RESET_USER    = 3;     // reset emails per account per hour

	static function o() {
		return CE_Guard::o();
	}

	static function init() {
		$o = self::o();
		add_action( 'login_init', [ __CLASS__, 'headers' ], PHP_INT_MAX ); // after WordPress's own frame and referrer headers
		add_action( 'login_enqueue_scripts', [ __CLASS__, 'base_assets' ], 5 ); // needed with or without the custom look
		if ( ! empty( $o['login_look'] ) ) {
			add_action( 'login_enqueue_scripts', [ __CLASS__, 'assets' ] );
			add_action( 'login_head', [ __CLASS__, 'head' ], 1 );
			add_action( 'login_header', [ __CLASS__, 'backdrop' ] );
			add_action( 'login_footer', [ __CLASS__, 'footer' ] );
			add_filter( 'login_headerurl', function () {
				return home_url( '/' );
			} );
			add_filter( 'login_headertext', function () {
				return get_bloginfo( 'name' );
			} );
			add_filter( 'login_body_class', function ( $c ) {
				$c[] = 'ce-login';
				return $c;
			} );
			add_action( 'ce_login_art', [ __CLASS__, 'fetch_art' ] );
		}
		if ( ! empty( $o['login_guard'] ) ) {
			add_filter( 'authenticate', [ __CLASS__, 'generic' ], 48, 1 );
			// Loaded only when someone signs in: see CE_Lockouts.
			add_filter( 'authenticate', 'CE_Lockouts::begin', 1, 3 );
			add_filter( 'authenticate', 'CE_Lockouts::verdict', 50 );
			add_filter( 'authenticate', 'CE_Lockouts::settle', PHP_INT_MAX );
			add_filter( 'login_message', 'CE_Lockouts::login_notice' );
			add_action( 'after_password_reset', 'CE_Lockouts::password_reset' );
			add_filter( 'registration_errors', 'CE_Lockouts::signup', 4 );
			add_filter( 'woocommerce_registration_errors', 'CE_Lockouts::signup', 4 );
			add_action( 'user_register', 'CE_Lockouts::signed_up' );
			add_filter( 'authenticate', [ __CLASS__, 'honeypot' ], 51, 1 );
			add_action( 'wp_login_failed', 'CE_Lockouts::failed' );
			add_action( 'wp_login', 'CE_Lockouts::signed_in', 10, 2 );
			add_action( 'login_form', [ __CLASS__, 'honeypot_field' ] );
			add_action( 'lostpassword_post', [ __CLASS__, 'lost_password' ], 50, 2 );
			add_filter( 'lostpassword_errors', [ __CLASS__, 'lost_password_errors' ], 50, 2 );
		}
		if ( ! empty( $o['login_captcha'] ) && self::captcha() ) {
			add_action( 'login_form', [ __CLASS__, 'captcha_field' ] );
			add_action( 'lostpassword_form', [ __CLASS__, 'captcha_field' ] );
			add_action( 'register_form', [ __CLASS__, 'captcha_field' ] );
			add_filter( 'authenticate', [ __CLASS__, 'captcha_check' ], 55, 1 );
			add_action( 'lostpassword_post', [ __CLASS__, 'captcha_lost' ], 5, 1 );
			add_action( 'register_post', [ __CLASS__, 'captcha_register' ], 5, 3 );
			// WooCommerce's own forms: sign in (My Account and checkout), create an account, lost password.
			add_action( 'woocommerce_login_form', [ __CLASS__, 'captcha_field' ] );
			add_action( 'woocommerce_register_form', [ __CLASS__, 'captcha_field' ] );
			add_action( 'woocommerce_lostpassword_form', [ __CLASS__, 'captcha_field' ] );
			add_filter( 'woocommerce_registration_errors', [ __CLASS__, 'captcha_shop_register' ], 5, 3 );
			add_action( 'wp_enqueue_scripts', [ __CLASS__, 'shop_assets' ] );
		}
	}

	/** The captcha's script on the shop pages that show WooCommerce's sign-in, account or lost-password forms. */
	static function shop_assets() {
		if ( is_user_logged_in() || ! function_exists( 'is_account_page' ) || ! ( is_account_page() || is_checkout() ) ) {
			return;
		}
		wp_enqueue_script( 'ce-login-captcha', CE::asset( 'js/login-captcha.js' ), [], CE_VERSION, true );
		wp_register_style( 'ce-shop-captcha', false, [], CE_VERSION );
		wp_enqueue_style( 'ce-shop-captcha' );
		wp_add_inline_style( 'ce-shop-captcha', '.ce-l-cap{margin:0 0 1em;min-height:65px}.ce-l-cap-msg{color:#b32d2e;margin:0 0 1em}' );
	}

	/** Accounts made on My Account's register form. Accounts made while checking out aren't asked. */
	static function captcha_shop_register( $errors, $username = '', $email = '' ) {
		if ( is_wp_error( $errors ) && isset( $_POST['woocommerce-register-nonce'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- WooCommerce checks it
			$m = self::captcha_result();
			if ( '' !== $m ) {
				$errors->add( 'ce_captcha', '<strong>' . esc_html( $m ) . '</strong>' );
			}
		}
		return $errors;
	}

	/* -------------------------------------------------------------- headers */

	/** The sign-in page can't be framed by another site, and keeps its addresses to itself. */
	static function headers() {
		if ( headers_sent() ) {
			return;
		}
		header( 'X-Frame-Options: DENY' );
		header( "Content-Security-Policy: frame-ancestors 'none'; base-uri 'self'; object-src 'none'" );
		// The captcha's frame (Cloudflare, Google or hCaptcha) must be told which site it is on, or it fails
		// ("Verification failed"). It then gets the site's address only, never the page or its query, as WordPress does.
		header( 'Referrer-Policy: ' . ( ! empty( self::o()['login_captcha'] ) && self::captcha() ? 'strict-origin-when-cross-origin' : 'same-origin' ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Permissions-Policy: camera=(), microphone=(), geolocation=(), publickey-credentials-get=(self), publickey-credentials-create=(self)' );
		header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
	}

	/* ----------------------------------------------------------------- look */

	/**
	 * The hidden spam-trap field, the passkey button and the captcha are added whether or not the custom look is on,
	 * so their styles and the captcha script load on every sign-in page.
	 */
	static function base_assets() {
		wp_enqueue_style( 'ce-login-base', CE::asset( 'css/login-base.css' ), [ 'login' ], CE_VERSION );
		$o = self::o();
		if ( ! empty( $o['login_captcha'] ) && self::captcha() ) {
			wp_enqueue_script( 'ce-login-captcha', CE::asset( 'js/login-captcha.js' ), [], CE_VERSION, true );
		}
	}

	static function assets() {
		wp_enqueue_style( 'ce-login', CE::asset( 'css/login.css' ), [ 'login', 'ce-login-base' ], CE_VERSION );
		$css = ':root{--ce-accent:' . esc_html( CE::accent() ) . '}';
		if ( get_site_icon_url() ) {
			$css .= '.ce-login h1 a{--ce-icon:url("' . esc_url_raw( get_site_icon_url( 128 ) ) . '")}';
		} else {
			// No site icon: the site's initial on the accent tile.
			$name    = trim( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
			$initial = $name ? mb_strtoupper( mb_substr( $name, 0, 1 ) ) : 'W';
			$css    .= '.ce-login h1 a::before{content:"' . addcslashes( preg_replace( '/[^\p{L}\p{N}]/u', '', $initial ) ?: 'W', '"\\' ) . '"}';
		}
		wp_add_inline_style( 'ce-login', $css );
		wp_enqueue_script( 'ce-login', CE::asset( 'js/login.js' ), [], CE_VERSION, true );
	}

	/** Light or dark before anything paints, the same choice as the setup assistant. */
	static function head() {
		echo '<meta name="color-scheme" content="light dark">';
		echo "<script>try{var t=localStorage.getItem('ce-setup-theme');if(t)document.documentElement.dataset.theme=t}catch(e){}</script>";
	}

	static function backdrop() {
		$art = self::art();
		echo '<div class="cs-bg" aria-hidden="true"><div class="cs-mesh"><i></i><i></i><i></i></div>';
		if ( $art ) {
			echo '<img class="cs-art" alt="" src="' . esc_url( $art['url'] ) . '" decoding="async">';
		}
		echo '</div>';
		echo '<div class="cs-corner"><button type="button" class="cs-theme" aria-label="Switch between light and dark">' . CE::icon( 'sun' ) . CE::icon( 'moon' ) . '</button></div>'; // phpcs:ignore
		if ( $art && ! empty( $art['artist_link'] ) && ! empty( $art['source_link'] ) ) {
			// Unsplash: the photographer and Unsplash, each linked, as Unsplash requires.
			echo '<span class="cs-credit">Photo by <a href="' . esc_url( $art['artist_link'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $art['artist'] ?: 'an Unsplash photographer' ) . '</a> on <a href="' . esc_url( $art['source_link'] ) . '" target="_blank" rel="noopener noreferrer">Unsplash</a></span>';
		} elseif ( $art && ! empty( $art['title'] ) ) {
			$label = $art['title'] . ( ! empty( $art['artist'] ) ? ' · ' . $art['artist'] : '' );
			echo ! empty( $art['link'] )
				? '<a class="cs-credit" href="' . esc_url( $art['link'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $label ) . '</a>'
				: '<span class="cs-credit">' . esc_html( $label ) . '</span>';
		}
	}

	static function footer() {
		echo '<p class="ce-login-foot">Protected by Core Essentials</p>';
	}

	/**
	 * Paintings are copied to this site, so the sign-in page never loads anything from another server
	 * and nobody's address is shared with a third party. Up to SAVED are kept; a new one is added every
	 * couple of hours and each visit shows one of them at random.
	 */
	const SAVED = 12;

	/** The saved paintings, newest first (older versions kept a single one). */
	private static function saved() {
		$a = get_option( 'ce_login_art' );
		if ( ! is_array( $a ) ) {
			return [ 'items' => [], 'time' => 0 ];
		}
		if ( ! empty( $a['url'] ) ) { // before 1.16: one painting
			return [ 'items' => [ $a ], 'time' => (int) ( $a['time'] ?? 0 ) ];
		}
		return [ 'items' => array_values( array_filter( (array) ( $a['items'] ?? [] ), function ( $i ) {
			return is_array( $i ) && ! empty( $i['url'] );
		} ) ), 'time' => (int) ( $a['time'] ?? 0 ) ];
	}

	static function art() {
		if ( 'none' === CE_CoreUI::bg_source() ) {
			return null;
		}
		$s = self::saved();
		if ( count( $s['items'] ) < self::SAVED || $s['time'] < time() - 2 * HOUR_IN_SECONDS ) {
			if ( ! wp_next_scheduled( 'ce_login_art' ) ) {
				wp_schedule_single_event( time(), 'ce_login_art' );
			}
		}
		return $s['items'] ? $s['items'][ wp_rand( 0, count( $s['items'] ) - 1 ) ] : null;
	}

	/** Copy one new painting to the site, scaled for a screen, and drop the oldest beyond SAVED. */
	static function fetch_art() {
		$s    = self::saved();
		$have = wp_list_pluck( $s['items'], 'link' );
		$pick = null;
		for ( $i = 0; $i < 4 && ! $pick; $i++ ) { // skip one that is already saved
			$p    = CE_CoreUI::art();
			$pick = ( is_array( $p ) && ! in_array( (string) ( $p['link'] ?? '' ), $have, true ) ) ? $p : null;
		}
		if ( ! $pick ) {
			return;
		}
		if ( ! empty( $pick['hotlink'] ) ) {
			// Unsplash: its terms ask for its own image address to be used, so nothing is copied.
			$ui = CE_CoreUI::o();
			CE_Art::track( $pick, CE_Vault::open( $ui['unsplash_key'] ?? '', 'coreui.unsplash' ) );
			array_unshift( $s['items'], array_intersect_key( $pick, array_flip( [ 'url', 'title', 'artist', 'artist_link', 'link', 'source', 'source_link', 'id' ] ) ) );
			self::keep( $s['items'] );
			return;
		}
		$bytes = '';
		$info  = false;
		foreach ( [ $pick['url'] ?? '', $pick['fallback'] ?? '' ] as $src ) { // the large image, else the smaller one
			if ( ! $src || ! wp_http_validate_url( $src ) ) {
				continue;
			}
			$r = wp_safe_remote_get( $src, [ 'timeout' => 20, 'limit_response_size' => 12 * MB_IN_BYTES ] );
			if ( is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) ) {
				continue;
			}
			$bytes = wp_remote_retrieve_body( $r );
			$info  = $bytes ? @getimagesizefromstring( $bytes ) : false; // phpcs:ignore
			if ( $info && in_array( $info[2], [ IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP ], true ) ) {
				break;
			}
			$info = false;
		}
		if ( ! $info ) {
			return; // only real images are kept
		}
		$up  = wp_upload_dir();
		$dir = trailingslashit( $up['basedir'] ) . 'ce-login';
		if ( ! wp_mkdir_p( $dir ) ) {
			return;
		}
		$ext  = [ IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp' ][ $info[2] ];
		$name = 'art-' . wp_generate_password( 12, false, false );
		$path = $dir . '/' . $name . '.' . $ext;
		if ( false === file_put_contents( $path, $bytes ) ) { // phpcs:ignore
			return;
		}
		// Scale big museum files down to screen size: smaller downloads for visitors, less disk.
		if ( $info[0] > 2400 && function_exists( 'wp_get_image_editor' ) ) {
			$ed = wp_get_image_editor( $path );
			if ( ! is_wp_error( $ed ) ) {
				$ed->resize( 2400, null, false );
				$ed->set_quality( 82 );
				$done = $ed->save( $dir . '/' . $name . '-s.jpg', 'image/jpeg' );
				if ( ! is_wp_error( $done ) && ! empty( $done['path'] ) ) {
					@unlink( $path ); // phpcs:ignore
					$path = $done['path'];
				}
			}
		}
		array_unshift( $s['items'], [
			'url'    => trailingslashit( $up['baseurl'] ) . 'ce-login/' . basename( $path ),
			'file'   => basename( $path ),
			'title'  => (string) ( $pick['title'] ?? '' ),
			'artist' => (string) ( $pick['artist'] ?? '' ),
			'link'   => (string) ( $pick['link'] ?? '' ),
		] );
		self::keep( $s['items'] );
	}

	/** Keep the newest SAVED backgrounds and delete copied files that are no longer used. */
	private static function keep( $items ) {
		$up   = wp_upload_dir();
		$dir  = trailingslashit( $up['basedir'] ) . 'ce-login';
		$keep = array_slice( $items, 0, self::SAVED );
		$used = array_map( function ( $i ) {
			return $i['file'] ?? basename( (string) wp_parse_url( $i['url'], PHP_URL_PATH ) );
		}, $keep );
		foreach ( (array) glob( $dir . '/art-*' ) ?: [] as $f ) {
			if ( ! in_array( basename( $f ), $used, true ) ) {
				@unlink( $f ); // phpcs:ignore
			}
		}
		update_option( 'ce_login_art', [ 'items' => $keep, 'time' => time() ], false );
	}

	/** The background source changed: forget the saved ones so the new source shows from the next visit. */
	static function reset_art() {
		delete_option( 'ce_login_art' );
		wp_clear_scheduled_hook( 'ce_login_art' );
		if ( 'none' !== CE_CoreUI::bg_source() ) {
			wp_schedule_single_event( time(), 'ce_login_art' );
		}
	}

	/* ----------------------------------------------------------- protection */

	private static function ip() {
		return class_exists( 'CE_Net' ) ? ( CE_Net::client_ip() ?: '0.0.0.0' ) : ( $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0' ); // phpcs:ignore
	}

	private static function interactive() {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) { // phpcs:ignore
			return false;
		}
		return ( 'wp-login.php' === ( $GLOBALS['pagenow'] ?? '' ) && isset( $_POST['log'] ) ) // phpcs:ignore
			|| ( isset( $_POST['woocommerce-login-nonce'], $_POST['username'] ) && ! wp_doing_ajax() ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce's sign-in form
	}

	/** Wrong username, wrong email or wrong password all read the same. */
	static function generic( $user ) {
		if ( is_wp_error( $user ) && array_intersect( $user->get_error_codes(), [ 'invalid_username', 'invalid_email', 'incorrect_password' ] ) ) {
			return new WP_Error( 'ce_bad_login', '<strong>That didn’t work.</strong> Check your username or email and password and try again.' );
		}
		return $user;
	}

	static function honeypot_field() {
		echo '<p class="ce-hp" aria-hidden="true" style="position:absolute;left:-10000px;width:1px;height:1px;overflow:hidden"><label>Leave this empty <input type="text" name="ce_website" value="" tabindex="-1" autocomplete="off"></label></p>';
	}

	static function honeypot( $user ) {
		if ( self::interactive() && ! empty( $_POST['ce_website'] ) ) { // phpcs:ignore
			return new WP_Error( 'ce_bad_login', '<strong>That didn’t work.</strong> Check your username or email and password and try again.' );
		}
		return $user;
	}

	/**
	 * Lost password: unknown accounts get the same "check your email" answer as real ones, and requests are
	 * rate limited per address and per account so nobody can flood an inbox.
	 */
	static function lost_password( $errors, $user ) {
		if ( 'wp-login.php' !== ( $GLOBALS['pagenow'] ?? '' ) ) {
			return; // an administrator sending a reset link from the Users screen
		}
		if ( $errors->has_errors() && ! array_diff( $errors->get_error_codes(), [ 'invalid_email', 'invalidcombo' ] ) ) {
			$errors->remove( 'invalid_email' );
		}
		if ( $errors->has_errors() ) {
			return; // empty field, captcha: say so
		}
		$too_many = CE_Lockouts::refused( self::ip() ) || CE_Throttle::hit( CE_Throttle::key( 'reset_ip', CE_Lockouts::bucket( self::ip() ) ), self::IP_WINDOW ) > self::RESET_IP;
		if ( $user instanceof WP_User && ! $too_many ) {
			$too_many = CE_Throttle::hit( CE_Throttle::key( 'reset_user', (string) $user->ID ), HOUR_IN_SECONDS ) > self::RESET_USER;
		}
		if ( ! $user instanceof WP_User || $too_many ) {
			self::pretend_sent();
		}
	}

	static function lost_password_errors( $errors, $user ) {
		if ( 'wp-login.php' === ( $GLOBALS['pagenow'] ?? '' ) && $errors->has_errors() && ! array_diff( $errors->get_error_codes(), [ 'invalid_email', 'invalidcombo' ] ) ) {
			self::pretend_sent();
		}
		return $errors;
	}

	private static function pretend_sent() {
		$to = ! empty( $_REQUEST['redirect_to'] ) ? wp_unslash( $_REQUEST['redirect_to'] ) : 'wp-login.php?checkemail=confirm'; // phpcs:ignore
		wp_safe_redirect( wp_validate_redirect( $to, 'wp-login.php?checkemail=confirm' ) );
		exit;
	}

	/* -------------------------------------------------------------- captcha */

	/** The captcha set up in Settings › Security › Captcha, when it is ready for sign-in, or null. */
	static function captcha() {
		if ( ! class_exists( 'CE_Forms' ) ) {
			return null;
		}
		$g = CE_Forms::captcha_opts();
		$p = $g['provider'] ?? 'none';
		if ( ! CE_Forms::captcha_ready( $p, $g ) || CE_Forms::captcha_health( $p ) ) {
			return null; // missing or rejected keys: a broken captcha must never lock everyone out
		}
		return [
			'p'      => $p,
			'site'   => (string) $g[ $p . '_site' ],
			'secret' => CE_Forms::captcha_secret( $p, $g ),
			'score'  => (float) $g['v3_score'],
			'low'    => 'block',
			'fail'   => $g['fail'],
			'theme'  => $g['theme'],
			'size'   => 'invisible' === $g['size'] ? 'normal' : $g['size'],
			'ap'     => $g['appearance'],
			'action' => 'ce_login',
		];
	}

	static function captcha_field() {
		$c = self::captcha();
		if ( ! $c ) {
			return;
		}
		$attr = wp_json_encode( [ 'p' => $c['p'], 'k' => $c['site'], 'theme' => $c['theme'], 'size' => $c['size'], 'ap' => $c['ap'] ] );
		echo '<div class="ce-l-cap" data-captcha="' . esc_attr( $attr ) . '">' . ( 'recaptcha3' === $c['p'] ? '<input type="hidden" name="g-recaptcha-response" value="">' : '' ) . '</div>';
	}

	/** @return string '' when the check passed, else the message to show. */
	static function captcha_result() {
		$c = self::captcha();
		if ( ! $c ) {
			return '';
		}
		$v = CE_Forms::captcha_verify( $c );
		return $v['ok'] ? '' : ( $v['message'] ?: 'Please complete the anti-spam check.' );
	}

	static function captcha_check( $user ) {
		if ( ! self::interactive() || ( is_wp_error( $user ) && 'ce_bad_login' !== $user->get_error_code() ) || null === $user ) {
			return $user;
		}
		// Asked for right and wrong passwords alike: a different answer would tell a robot that skips the captcha when
		// it has found the right password.
		$m = self::captcha_result();
		return '' === $m ? $user : new WP_Error( 'ce_captcha', '<strong>' . esc_html( $m ) . '</strong>' );
	}

	static function captcha_lost( $errors ) {
		// Only the lost-password forms people fill in: not an administrator's "Send password reset" from Users.
		$form = ( 'wp-login.php' === ( $GLOBALS['pagenow'] ?? '' ) && 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && isset( $_POST['user_login'] ) ) // phpcs:ignore
			|| isset( $_POST['woocommerce-lost-password-nonce'] ); // phpcs:ignore
		if ( ! $form ) {
			return;
		}
		$m = self::captcha_result();
		if ( '' !== $m ) {
			$errors->add( 'ce_captcha', '<strong>' . esc_html( $m ) . '</strong>' );
		}
	}

	static function captcha_register( $login, $email, $errors ) {
		$m = self::captcha_result();
		if ( '' !== $m ) {
			$errors->add( 'ce_captcha', '<strong>' . esc_html( $m ) . '</strong>' );
		}
	}
}
