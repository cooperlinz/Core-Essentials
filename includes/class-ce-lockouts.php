<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lockouts: limits wrong passwords, and shows who has been trying (Settings › Security › Lockouts).
 *
 * Every password sign-in passes through here: wp-login.php, WooCommerce, XML-RPC, and any form that uses WordPress's
 * own sign-in. A try is counted before the password is looked at and taken off again when it was right, so guesses
 * sent at the same moment cannot slip past the limit. A locked address is refused before WordPress spends time
 * checking a password.
 *
 * Addresses and usernames are encrypted at rest; rows are found by a keyed fingerprint. IPv6 addresses are counted by
 * their /64 network, because one connection normally has all of it to pick from.
 */
final class CE_Lockouts {

	const OPT  = 'ce_lockouts';
	const PAGE = 'ce-lockouts';
	const KEEP = 20000; // most log lines kept, whatever the number of days

	/** The sign-in being looked at. */
	private static $cur = null;
	/** The error to answer with, when this sign-in is refused. */
	private static $deny = null;
	/** This request's failure has been counted. */
	private static $counted = false;
	/** Password checks taken out while refusing, to put back afterwards. */
	private static $off = [];

	/* =========================================================
	 * Settings
	 * ======================================================= */

	static function defaults() {
		return [
			'tries'      => 5,    // wrong passwords from one address…
			'window'     => 60,   // …within this many minutes…
			'minutes'    => 15,   // …pause it for this long
			'long_after' => 3,    // this many lockouts in a day (0 = never)…
			'long_hours' => 24,   // …pause it for this long
			'user_tries' => 25,   // wrong passwords for one account from anywhere in an hour (0 = off)
			'show_left'  => 1,
			'signups'    => 10,   // new accounts from one address per hour (0 = no limit)
			'allow_ip'   => '',
			'block_ip'   => '',
			'block_user' => '',
			'geo'        => 'off', // off | only | not
			'countries'  => '',
			'email'      => 1,
			'email_to'   => '',
			'email_after' => 3,
			'log'        => 1,
			'log_days'   => 30,
		];
	}

	static function o( $k = null ) {
		$o = get_option( self::OPT, [] );
		$o = array_merge( self::defaults(), is_array( $o ) ? $o : [] );
		return null === $k ? $o : ( $o[ $k ] ?? null );
	}

	/** Protection is switched on, and not switched off in wp-config.php to get back in. */
	static function on() {
		return ! empty( CE_Guard::o()['login_guard'] ) && ! self::off_by_config();
	}

	static function off_by_config() {
		return defined( 'CE_LOCKOUTS_OFF' ) && CE_LOCKOUTS_OFF;
	}

	private static function lines( $v ) {
		return array_values( array_unique( array_filter( array_map( 'trim', preg_split( '/[\r\n,]+/', (string) $v ) ), 'strlen' ) ) );
	}

	static function t( $n ) {
		return CE::t( $n );
	}

	/* =========================================================
	 * Addresses
	 * ======================================================= */

	static function ip() {
		return CE_Net::client_ip() ?: '0.0.0.0';
	}

	/** What is counted: the address, or the /64 network of an IPv6 address. */
	static function bucket( $ip ) {
		$b = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $b || 4 === strlen( $b ) ) {
			return $ip;
		}
		if ( 0 === strpos( $b, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
			return inet_ntop( substr( $b, 12 ) ); // an IPv4 address written as IPv6
		}
		return inet_ntop( substr( $b, 0, 8 ) . str_repeat( "\0", 8 ) ) . '/64';
	}

	/** Is $ip covered by a line of a list: an address, a CIDR range, a-b, or 10.1.2.*? */
	static function in_rule( $ip, $rule ) {
		$rule = trim( (string) $rule );
		if ( preg_match( '/^(\d{1,3}\.){1,3}\*$/', $rule ) ) {
			return 0 === strpos( $ip, substr( $rule, 0, -1 ) );
		}
		if ( false !== strpos( $rule, '-' ) ) {
			list( $a, $b ) = array_map( 'trim', explode( '-', $rule, 2 ) );
			$a = @inet_pton( $a ); // phpcs:ignore
			$b = @inet_pton( $b ); // phpcs:ignore
			$x = @inet_pton( $ip ); // phpcs:ignore
			return false !== $a && false !== $b && false !== $x && strlen( $a ) === strlen( $x ) && strlen( $b ) === strlen( $x ) && strcmp( $x, $a ) >= 0 && strcmp( $x, $b ) <= 0;
		}
		return CE_Net::in_cidr( $ip, $rule );
	}

	static function in_rules( $ip, $list ) {
		foreach ( self::lines( $list ) as $r ) {
			if ( self::in_rule( $ip, $r ) ) {
				return true;
			}
		}
		return false;
	}

	static function valid_rule( $r ) {
		if ( preg_match( '/^(\d{1,3}\.){1,3}\*$/', $r ) ) {
			foreach ( explode( '.', substr( $r, 0, -2 ) ) as $n ) {
				if ( (int) $n > 255 ) {
					return false;
				}
			}
			return true;
		}
		if ( false !== strpos( $r, '-' ) ) {
			list( $a, $b ) = array_map( 'trim', explode( '-', $r, 2 ) );
			$a = filter_var( $a, FILTER_VALIDATE_IP ) ? inet_pton( $a ) : '';
			$b = filter_var( $b, FILTER_VALIDATE_IP ) ? inet_pton( $b ) : '';
			return '' !== $a && '' !== $b && strlen( $a ) === strlen( $b ) && strcmp( $a, $b ) <= 0;
		}
		if ( false !== strpos( $r, '/' ) ) {
			list( $n, $bits ) = explode( '/', $r, 2 );
			return filter_var( $n, FILTER_VALIDATE_IP ) && ctype_digit( $bits ) && (int) $bits > 0 && (int) $bits <= ( false !== strpos( $n, ':' ) ? 128 : 32 );
		}
		return (bool) filter_var( $r, FILTER_VALIDATE_IP );
	}

	/**
	 * The visitor's country as two letters, or ''. From Cloudflare when the request really came through it, else from
	 * WooCommerce's MaxMind database when that is set up. Nothing is ever sent to another service to find out.
	 */
	static function country( $ip ) {
		static $seen = [];
		if ( isset( $seen[ $ip ] ) ) {
			return $seen[ $ip ];
		}
		$c = '';
		if ( CE_Net::via_cloudflare() && ! empty( $_SERVER['HTTP_CF_IPCOUNTRY'] ) ) {
			$c = strtoupper( substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_IPCOUNTRY'] ) ), 0, 2 ) );
		} elseif ( has_filter( 'woocommerce_get_geolocation' ) ) {
			$g = apply_filters( 'woocommerce_get_geolocation', [ 'country' => '', 'state' => '', 'city' => '', 'postcode' => '' ], $ip ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WooCommerce's own filter
			$c = strtoupper( (string) ( $g['country'] ?? '' ) );
		}
		$c = (string) apply_filters( 'ce_visitor_country', $c, $ip );
		return $seen[ $ip ] = preg_match( '/^[A-Z]{2}$/', $c ) && 'XX' !== $c ? $c : '';
	}

	/** Why this address may not sign in or sign up at all: 'blocked', 'country' or ''. */
	static function refused( $ip, $o = null ) {
		$o = $o ? $o : self::o();
		if ( self::in_rules( $ip, $o['allow_ip'] ) ) {
			return '';
		}
		if ( self::in_rules( $ip, $o['block_ip'] ) ) {
			return 'blocked';
		}
		if ( 'off' !== $o['geo'] && '' !== $o['countries'] ) {
			$c = self::country( $ip );
			if ( '' !== $c && in_array( $c, self::lines( $o['countries'] ), true ) !== ( 'only' === $o['geo'] ) ) {
				return 'country'; // an unknown country is let through: a missing answer must not lock the owner out
			}
		}
		return '';
	}

	/* =========================================================
	 * A sign-in, start to finish
	 * ======================================================= */

	private static function name_key( $name ) {
		$name = trim( (string) $name );
		$u    = get_user_by( 'login', $name );
		if ( ! $u && is_email( $name ) ) {
			$u = get_user_by( 'email', $name );
		}
		// A name nobody has is counted the same way, so the answers never show which accounts exist.
		return [ $u ? (int) $u->ID : 0, $u ? 'u' . $u->ID : 'n:' . strtolower( $name ) ];
	}

	private static function keys( $ip, $who ) {
		$b = self::bucket( $ip );
		return [
			'ip'   => CE_Throttle::key( 'login_ip', $b ),
			'user' => CE_Throttle::key( 'login_user', $who ),
			'own'  => CE_Throttle::key( 'login_own', $b, $who ),
		];
	}

	private static function source() {
		if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
			return 'xmlrpc';
		}
		if ( isset( $_POST['woocommerce-login-nonce'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return 'shop';
		}
		if ( 'wp-login.php' === ( $GLOBALS['pagenow'] ?? '' ) ) {
			return 'login';
		}
		return defined( 'REST_REQUEST' ) && REST_REQUEST ? 'rest' : 'other';
	}

	/** authenticate, first: refuse, or count the try. */
	static function begin( $user, $username = '', $password = '' ) {
		self::$cur     = null;
		self::$deny    = null;
		self::$counted = false;
		if ( $user instanceof WP_User || '' === trim( (string) $username ) || '' === (string) $password || self::off_by_config() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return $user;
		}
		$o  = self::o();
		$ip = self::ip();
		list( $uid, $who ) = self::name_key( $username );
		$k  = self::keys( $ip, $who );
		self::$cur = [ 'ip' => $ip, 'name' => (string) $username, 'uid' => $uid, 'who' => $who, 'k' => $k, 'o' => $o, 'n' => 0, 'un' => 0, 'safe' => self::in_rules( $ip, $o['allow_ip'] ) ];
		if ( self::$cur['safe'] ) {
			return $user;
		}
		$why = self::refused( $ip, $o );
		if ( $why ) {
			self::bump_day( 'blocked' );
			return self::refuse( $user, self::message( $why ) );
		}
		$lock = self::active( $k['ip'] );
		if ( ! $lock && ! $uid && in_array( strtolower( trim( (string) $username ) ), array_map( 'strtolower', self::lines( $o['block_user'] ) ), true ) ) {
			self::write( 'locked', self::$cur );
			$lock = self::lock( 'ip', self::$cur );
			return self::refuse( $user, self::message( 'locked', $lock ) );
		}
		if ( ! $lock && $o['user_tries'] ) {
			$lock = self::active( $k['user'] );
		}
		if ( $lock ) {
			self::stopped( $lock );
			return self::refuse( $user, self::message( 'user' === $lock->kind ? 'account' : 'locked', $lock ) );
		}
		self::$cur['n']  = CE_Throttle::hit( $k['ip'], $o['window'] * MINUTE_IN_SECONDS );
		self::$cur['un'] = CE_Throttle::hit( $k['user'], HOUR_IN_SECONDS );
		CE_Throttle::hit( $k['own'], $o['window'] * MINUTE_IN_SECONDS );
		$lock = self::active( $k['ip'] ); // made since the look above, by a try sent at the same moment
		if ( $lock ) {
			self::stopped( $lock );
			return self::refuse( $user, self::message( 'locked', $lock ) );
		}
		if ( self::$cur['n'] > $o['tries'] ) {
			// Sent at the same moment as the try that reached the limit.
			return self::refuse( $user, self::message( 'locked', self::lock( 'ip', self::$cur ) ) );
		}
		if ( $o['user_tries'] && self::$cur['un'] > $o['user_tries'] ) {
			return self::refuse( $user, self::message( 'account', self::lock( 'user', self::$cur ) ) );
		}
		return $user;
	}

	/** Answer with $msg, and leave the password unchecked: it makes no difference, and checking it costs time. */
	private static function refuse( $user, $msg ) {
		self::$deny = new WP_Error( 'ce_locked', $msg );
		foreach ( [ 'wp_authenticate_username_password', 'wp_authenticate_email_password' ] as $f ) {
			$p = has_filter( 'authenticate', $f );
			if ( false !== $p ) {
				remove_filter( 'authenticate', $f, $p );
				self::$off[ $f ] = $p;
			}
		}
		return $user;
	}

	/** authenticate, after the password: the refusal stands even when the password was right. */
	static function verdict( $user ) {
		return self::$deny ? self::$deny : $user;
	}

	/** authenticate, last: take the try off again, or let it count. */
	static function settle( $user ) {
		foreach ( self::$off as $f => $p ) {
			add_filter( 'authenticate', $f, $p, 3 );
		}
		self::$off = [];
		$c = self::$cur;
		if ( ! $c ) {
			return $user;
		}
		self::$cur     = null;
		self::$counted = true;
		if ( self::$deny ) {
			self::$deny = null;
			return $user;
		}
		if ( $user instanceof WP_User ) {
			self::forgive( $c['k'] );
			return $user;
		}
		$codes = is_wp_error( $user ) ? $user->get_error_codes() : [ 'none' ];
		if ( ! array_filter( $codes, function ( $x ) {
			return 0 !== strpos( (string) $x, 'ce_2fa' );
		} ) ) {
			self::forgive( $c['k'], 1 ); // the password was right, and a code is needed next
			return $user;
		}
		self::write( 'failed', $c );
		self::bump_day( 'failed' );
		if ( $c['safe'] ) {
			return $user;
		}
		$o = $c['o'];
		if ( $c['n'] >= $o['tries'] ) {
			return new WP_Error( 'ce_locked', self::message( 'locked', self::lock( 'ip', $c ) ) );
		}
		if ( $o['user_tries'] && $c['un'] >= $o['user_tries'] ) {
			return new WP_Error( 'ce_locked', self::message( 'account', self::lock( 'user', $c ) ) );
		}
		$left = $o['tries'] - $c['n'];
		if ( $o['show_left'] && $left <= 3 && in_array( 'ce_bad_login', $codes, true ) ) {
			return new WP_Error( 'ce_bad_login', $user->get_error_message( 'ce_bad_login' ) . ' ' . sprintf( _n( '%d try left before a pause.', '%d tries left before a pause.', $left, 'cooper-essentials' ), $left ) ); // phpcs:ignore WordPress.WP.I18n.MissingTranslatorsComment
		}
		return $user;
	}

	/** A sign-in form that checks passwords by itself still tells WordPress about failures. */
	static function failed( $username ) {
		if ( self::$counted ) {
			self::$counted = false;
			return;
		}
		if ( '' === trim( (string) $username ) || self::off_by_config() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		$o  = self::o();
		$ip = self::ip();
		list( $uid, $who ) = self::name_key( $username );
		$c  = [ 'ip' => $ip, 'name' => (string) $username, 'uid' => $uid, 'who' => $who, 'k' => self::keys( $ip, $who ), 'o' => $o ];
		self::write( 'failed', $c );
		self::bump_day( 'failed' );
		if ( self::in_rules( $ip, $o['allow_ip'] ) ) {
			return;
		}
		$n = CE_Throttle::hit( $c['k']['ip'], $o['window'] * MINUTE_IN_SECONDS );
		CE_Throttle::hit( $c['k']['own'], $o['window'] * MINUTE_IN_SECONDS );
		$un = CE_Throttle::hit( $c['k']['user'], HOUR_IN_SECONDS );
		if ( $n >= $o['tries'] ) {
			self::lock( 'ip', $c );
		} elseif ( $o['user_tries'] && $un >= $o['user_tries'] ) {
			self::lock( 'user', $c );
		}
	}

	/**
	 * Signing in forgives the wrong tries made for that same account from the same address, so a typo does not count
	 * against someone later. Tries for other accounts still count: having one account must not buy more guesses.
	 */
	private static function forgive( $k, $max = PHP_INT_MAX ) {
		$n = min( $max, CE_Throttle::get( $k['own'] ) );
		if ( $n > 0 ) {
			foreach ( $k as $key ) {
				CE_Throttle::forgive( $key, $n );
			}
		}
	}

	/** wp_login: someone is in, by password, passkey or code. */
	static function signed_in( $login, $user = null ) {
		$user = $user instanceof WP_User ? $user : get_user_by( 'login', $login );
		if ( ! $user || self::off_by_config() ) {
			return;
		}
		$ip  = self::ip();
		$who = 'u' . $user->ID;
		$k   = self::keys( $ip, $who );
		self::forgive( $k );
		self::write( 'ok', [ 'ip' => $ip, 'name' => $user->user_login, 'uid' => (int) $user->ID, 'who' => $who, 'k' => $k, 'o' => self::o() ] );
	}

	/**
	 * Choosing a new password needs the account's inbox, so it lifts a pause on that account. The pause on the connection
	 * only goes when the wrong passwords behind it were for this same account: resetting an account of your own must not
	 * buy more guesses at someone else's.
	 */
	static function password_reset( $user ) {
		if ( ! $user instanceof WP_User || is_user_logged_in() ) {
			return; // an administrator changing someone's password
		}
		$k = self::keys( self::ip(), 'u' . $user->ID );
		self::release( $k['user'] );
		CE_Throttle::forgive( $k['user'], PHP_INT_MAX );
		if ( CE_Throttle::get( $k['own'] ) >= (int) self::o( 'tries' ) ) {
			self::release( $k['ip'] );
		}
		self::forgive( $k );
	}

	private static function message( $why, $lock = null ) {
		$pk = ! empty( CE_Guard::o()['passkeys'] ) && 0 === strpos( home_url(), 'https://' ) ? ', or sign in with a passkey' : '';
		if ( 'blocked' === $why || 'country' === $why ) {
			return '<strong>Sign-in is not available from your ' . ( 'country' === $why ? 'location' : 'connection' ) . '.</strong> Contact the site’s owner if you think this is a mistake.';
		}
		$wait = self::wait( $lock );
		if ( 'account' === $why ) {
			return '<strong>This account is paused after many failed sign-ins.</strong> Try again in ' . esc_html( $wait ) . $pk . '.';
		}
		return '<strong>Too many failed sign-ins from your connection.</strong> Try again in ' . esc_html( $wait ) . $pk . '. You can also reset your password.';
	}

	private static function wait( $lock ) {
		$s = max( 60, ( $lock ? (int) $lock->until_at : 0 ) - time() );
		if ( $s < 90 * MINUTE_IN_SECONDS ) {
			$m = (int) ceil( $s / 60 );
			return sprintf( _n( '%d minute', '%d minutes', $m, 'cooper-essentials' ), $m ); // phpcs:ignore WordPress.WP.I18n.MissingTranslatorsComment
		}
		$h = (int) ceil( $s / HOUR_IN_SECONDS );
		return sprintf( _n( '%d hour', '%d hours', $h, 'cooper-essentials' ), $h ); // phpcs:ignore WordPress.WP.I18n.MissingTranslatorsComment
	}

	/** On the sign-in page: say so before someone types a password that will be refused. */
	static function login_notice( $m ) {
		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) || self::off_by_config() || ! in_array( $_REQUEST['action'] ?? 'login', [ 'login', '' ], true ) ) { // phpcs:ignore
			return $m;
		}
		$ip = self::ip();
		if ( self::in_rules( $ip, self::o( 'allow_ip' ) ) ) {
			return $m;
		}
		$lock = self::active( self::keys( $ip, '' )['ip'] );
		return $lock ? $m . '<div id="login_error" class="notice notice-error"><p>' . wp_kses_post( self::message( 'locked', $lock ) ) . '</p></div>' : $m;
	}

	/* =========================================================
	 * New accounts
	 * ======================================================= */

	static function signup( $errors ) {
		if ( ! is_wp_error( $errors ) || self::off_by_config() || is_user_logged_in() ) {
			return $errors;
		}
		$o  = self::o();
		$ip = self::ip();
		if ( self::in_rules( $ip, $o['allow_ip'] ) ) {
			return $errors;
		}
		$why = self::refused( $ip, $o );
		if ( $why ) {
			$errors->add( 'ce_signup', '<strong>New accounts are not available from your ' . ( 'country' === $why ? 'location' : 'connection' ) . '.</strong>' );
		} elseif ( $o['signups'] && CE_Throttle::get( self::signup_key( $ip ) ) >= $o['signups'] ) {
			$errors->add( 'ce_signup', '<strong>Too many new accounts from your connection.</strong> Try again in an hour.' );
		}
		return $errors;
	}

	static function signed_up() {
		if ( ! is_user_logged_in() && ! ( defined( 'WP_CLI' ) && WP_CLI ) && ! wp_doing_cron() ) {
			CE_Throttle::hit( self::signup_key( self::ip() ), HOUR_IN_SECONDS );
		}
	}

	private static function signup_key( $ip ) {
		return CE_Throttle::key( 'signup_ip', self::bucket( $ip ) );
	}

	/* =========================================================
	 * Locks
	 * ======================================================= */

	static function active( $key ) {
		global $wpdb;
		$t = self::t( 'lockouts' );
		$s = $wpdb->suppress_errors( true );
		$r = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE tkey = %s AND until_at > %d AND ended = 0 ORDER BY id DESC LIMIT 1", $key, time() ) ); // phpcs:ignore
		$wpdb->suppress_errors( $s );
		return $r;
	}

	/** Pause an address or an account, unless it already is. Returns the lock. */
	private static function lock( $kind, $c ) {
		global $wpdb;
		$key = $c['k'][ $kind ];
		$t   = self::t( 'lockouts' );
		$o   = $c['o'];
		$now = time();
		$secs = $o['minutes'] * MINUTE_IN_SECONDS;
		$n    = 1;
		if ( 'user' === $kind ) {
			$secs = HOUR_IN_SECONDS;
		} else {
			$n = 1 + (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE tkey = %s AND created_at > %d AND ended = 0", $key, $now - DAY_IN_SECONDS ) ); // phpcs:ignore
			if ( $o['long_after'] && $n >= $o['long_after'] ) {
				$secs = max( $secs, $o['long_hours'] * HOUR_IN_SECONDS );
			}
		}
		$what = 'user' === $kind ? $c['name'] : self::bucket( $c['ip'] );
		// One statement, so tries that reach the limit together make one lock.
		$made = $wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"INSERT INTO {$t} (kind, tkey, target, name, country, source, nth, created_at, until_at) SELECT %s, %s, %s, %s, %s, %s, %d, %d, %d FROM (SELECT 1) one WHERE NOT EXISTS (SELECT 1 FROM {$t} x WHERE x.tkey = %s AND x.until_at > %d AND x.ended = 0)", // phpcs:ignore
			$kind, $key, CE_Vault::seal( $what, 'lock.target' ), CE_Vault::seal( mb_substr( $c['name'], 0, 100 ), 'lock.name' ), self::country( $c['ip'] ), self::source(), $n, $now, $now + $secs, $key, $now
		) );
		$lock = self::active( $key );
		if ( $made ) {
			CE_Throttle::forgive( $key, PHP_INT_MAX ); // when the pause ends, counting starts over
			self::bump_day( 'locks' );
			self::alert( $lock, $c, $n );
		}
		if ( ! $lock ) {
			$lock = (object) [ 'kind' => $kind, 'until_at' => $now + $secs ];
		}
		return $lock;
	}

	/** Count a try that a lock stopped. */
	private static function stopped( $lock ) {
		global $wpdb;
		$t = self::t( 'lockouts' );
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET stopped = stopped + 1 WHERE id = %d", $lock->id ) ); // phpcs:ignore
		self::bump_day( 'blocked' );
	}

	/** End the pauses on a key. */
	private static function release( $key ) {
		global $wpdb;
		$t = self::t( 'lockouts' );
		return $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET ended = 1 WHERE tkey = %s AND ended = 0", $key ) ); // phpcs:ignore
	}

	/* ---------- Daily totals ---------- */

	private static function day_key( $what, $day ) {
		return CE_Throttle::key( 'day_' . $what, $day );
	}

	private static function bump_day( $what ) {
		CE_Throttle::hit( self::day_key( $what, wp_date( 'Y-m-d' ) ), 40 * DAY_IN_SECONDS );
	}

	static function day( $what, $day = '' ) {
		return CE_Throttle::get( self::day_key( $what, $day ? $day : wp_date( 'Y-m-d' ) ) );
	}

	/* ---------- Email ---------- */

	private static function alert( $lock, $c, $n ) {
		$o = $c['o'];
		if ( ! $lock || empty( $o['email'] ) || ( 'ip' === $lock->kind && $n < max( 1, $o['email_after'] ) ) ) {
			return;
		}
		// At most one an hour, whatever happens: an attack must not fill an inbox. The next one says how many were left out.
		$sent = CE_Throttle::hit( CE_Throttle::key( 'lock_mail', 'all' ), HOUR_IN_SECONDS );
		if ( $sent > 1 ) {
			update_option( 'ce_lockouts_missed', (int) get_option( 'ce_lockouts_missed', 0 ) + 1, false );
			return;
		}
		$missed = (int) get_option( 'ce_lockouts_missed', 0 );
		if ( $missed ) {
			delete_option( 'ce_lockouts_missed' );
		}
		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$user = 'user' === $lock->kind;
		$b    = [
			$user ? 'An account on ' . $site . ' was paused after many wrong passwords.' : 'An address was locked out of ' . $site . ( $n > 1 ? ' for the ' . self::nth( $n ) . ' time in a day.' : '.' ),
			'',
			( $user ? 'Account tried: ' : 'Address: ' ) . ( $user ? $c['name'] : self::bucket( $c['ip'] ) ) . ( $lock->country && ! $user ? ' (' . $lock->country . ')' : '' ),
		];
		if ( ! $user ) {
			$b[] = 'Last name tried: ' . $c['name'];
		}
		$b[] = 'Paused until: ' . wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $lock->until_at );
		if ( $missed ) {
			$b[] = '';
			$b[] = sprintf( 1 === $missed ? '%d more lockout happened since the last email.' : '%d more lockouts happened since the last email.', $missed );
		}
		$b[] = '';
		$b[] = 'Nothing needs doing: wrong passwords are being refused. See who is trying, unlock or block them:';
		$b[] = admin_url( 'options-general.php?page=' . self::PAGE );
		$to  = array_filter( array_map( 'trim', explode( ',', (string) $o['email_to'] ) ), 'is_email' );
		wp_mail( $to ? $to : get_option( 'admin_email' ), sprintf( '[%s] %s', $site, $user ? 'An account was paused' : 'Someone was locked out' ), implode( "\n", $b ) );
	}

	private static function nth( $n ) {
		$e = in_array( $n % 100, [ 11, 12, 13 ], true ) ? 'th' : ( [ 1 => 'st', 2 => 'nd', 3 => 'rd' ][ $n % 10 ] ?? 'th' );
		return $n . $e;
	}

	/* =========================================================
	 * The log
	 * ======================================================= */

	private static function write( $what, $c ) {
		global $wpdb;
		if ( empty( $c['o']['log'] ) ) {
			return;
		}
		$s = $wpdb->suppress_errors( true );
		$wpdb->insert( self::t( 'signins' ), [ // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			'at'      => time(),
			'result'  => $what,
			'ip'      => CE_Vault::seal( $c['ip'], 'signin.ip' ),
			'ikey'    => $c['k']['ip'],
			'name'    => CE_Vault::seal( mb_substr( $c['name'], 0, 100 ), 'signin.name' ),
			'nkey'    => $c['k']['user'],
			'user_id' => $c['uid'],
			'source'  => self::source(),
			'country' => self::country( $c['ip'] ),
		] );
		$wpdb->suppress_errors( $s );
	}

	/** Daily: old lines go, and the log never grows past KEEP lines. */
	static function purge() {
		global $wpdb;
		$l    = self::t( 'signins' );
		$t    = self::t( 'lockouts' );
		$days = max( 1, (int) self::o( 'log_days' ) );
		$s    = $wpdb->suppress_errors( true );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$l} WHERE at < %d", time() - $days * DAY_IN_SECONDS ) ); // phpcs:ignore
		$edge = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$l} ORDER BY id DESC LIMIT 1 OFFSET %d", self::KEEP ) ); // phpcs:ignore
		if ( $edge ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$l} WHERE id <= %d", $edge ) ); // phpcs:ignore
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE until_at < %d AND created_at < %d", time() - DAY_IN_SECONDS, time() - $days * DAY_IN_SECONDS ) ); // phpcs:ignore
		$wpdb->suppress_errors( $s );
	}

	/** WHERE for the log. A search finds an exact address or name, which is all an encrypted log can be asked. */
	private static function where( $show, $q ) {
		global $wpdb;
		$w = '1=1';
		if ( in_array( $show, [ 'ok', 'failed', 'locked' ], true ) ) {
			$w .= $wpdb->prepare( ' AND result = %s', $show );
		}
		if ( '' !== $q ) {
			if ( filter_var( $q, FILTER_VALIDATE_IP ) || preg_match( '#^[0-9a-f:]+/64$#i', $q ) ) {
				$w .= $wpdb->prepare( ' AND ikey = %s', CE_Throttle::key( 'login_ip', self::bucket( preg_replace( '#/64$#', '', $q ) ) ) );
			} else {
				list( , $who ) = self::name_key( $q );
				$w .= $wpdb->prepare( ' AND nkey = %s', CE_Throttle::key( 'login_user', $who ) );
			}
		}
		return $w;
	}

	const RESULTS = [ 'ok' => [ 'Signed in', 'green' ], 'failed' => [ 'Wrong password', 'amber' ], 'locked' => [ 'Trap name', 'bad' ] ];
	const SOURCES = [ 'login' => 'Sign-in page', 'shop' => 'WooCommerce', 'xmlrpc' => 'XML-RPC', 'rest' => 'REST API', 'other' => 'Another form' ];

	private static function open( $v, $ctx ) {
		$p = CE_Vault::open( (string) $v, $ctx );
		return null === $p ? 'unreadable' : $p;
	}

	/* =========================================================
	 * Screen
	 * ======================================================= */

	static function url( $args = [] ) {
		return CE::url( self::PAGE, $args );
	}

	private static function button( $do, $label, $fields = [], $confirm = '', $class = 'ce-btn ce-btn--ghost ce-btn--sm' ) {
		$h = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="ce-lk-f"><input type="hidden" name="action" value="ce_lockouts_do"><input type="hidden" name="do" value="' . esc_attr( $do ) . '">' . wp_nonce_field( 'ce_lockouts_do', '_wpnonce', true, false );
		foreach ( $fields as $k => $v ) {
			$h .= '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		return $h . '<button type="submit" class="' . esc_attr( $class ) . '"' . ( $confirm ? ' onclick="return confirm(' . esc_attr( wp_json_encode( $confirm ) ) . ')"' : '' ) . '>' . esc_html( $label ) . '</button></form>';
	}

	static function screen() {
		$view = 'rules' === sanitize_key( $_GET['view'] ?? '' ) ? 'rules' : 'activity'; // phpcs:ignore
		if ( ! empty( $_GET['ce_err'] ) ) { // phpcs:ignore
			$view = 'rules';
		}
		if ( self::off_by_config() ) {
			echo '<div class="ce-notice ce-notice--warn"><p><strong>Lockouts are switched off in wp-config.php</strong> (<code>CE_LOCKOUTS_OFF</code>). Remove that line to turn them back on.</p></div>';
		} elseif ( ! self::on() ) {
			echo '<div class="ce-notice ce-notice--warn"><p><strong>Lockouts are off,</strong> so passwords can be guessed without limit. Switch on Lockouts under <a href="' . esc_url( CE_Guard::url( 'signin' ) ) . '">Sign-in</a>.</p></div>';
		}
		$shared = CE_Net::looks_shared();
		if ( $shared ) {
			echo '<div class="ce-notice ce-notice--bad"><p><strong>Every visitor looks like the same address (' . esc_html( $shared ) . ').</strong> This site is behind a proxy, so one person’s wrong passwords would lock out everybody. Tell Core which header holds the real address under Forms › Entry settings › Visitor IP addresses.</p></div>';
		}
		echo '<nav class="ce-lk-v" aria-label="Lockouts">';
		foreach ( [ 'activity' => 'Activity', 'rules' => 'Rules' ] as $k => $l ) {
			echo '<a href="' . esc_url( self::url( 'rules' === $k ? [ 'view' => 'rules' ] : [] ) ) . '"' . ( $view === $k ? ' class="is-on" aria-current="page"' : '' ) . '>' . esc_html( $l ) . '</a>';
		}
		echo '</nav>';
		'rules' === $view ? self::rules() : self::activity();
	}

	private static function activity() {
		global $wpdb;
		$t    = self::t( 'lockouts' );
		$l    = self::t( 'signins' );
		$now  = time();
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE until_at > %d AND ended = 0 ORDER BY id DESC LIMIT 100", $now ) ); // phpcs:ignore
		$num  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE until_at > %d AND ended = 0", $now ) ); // phpcs:ignore

		// Two weeks at a glance.
		$days = [];
		for ( $i = 13; $i >= 0; $i-- ) {
			$ts     = $now - $i * DAY_IN_SECONDS;
			$d      = wp_date( 'Y-m-d', $ts );
			$days[] = [ wp_date( 'M j', $ts ), self::day( 'failed', $d ), self::day( 'blocked', $d ), self::day( 'locks', $d ) ];
		}
		$max  = max( 1, max( array_map( function ( $d ) {
			return $d[1] + $d[2];
		}, $days ) ) );
		$sum  = [ array_sum( array_column( $days, 1 ) ), array_sum( array_column( $days, 2 ) ), array_sum( array_column( $days, 3 ) ) ];
		CE::card_open( 'Last 14 days', '', '', 'chart-column' );
		echo '<div class="ce-lk-top"><dl class="ce-lk-n"><div><dt>Wrong passwords</dt><dd>' . esc_html( number_format_i18n( $sum[0] ) ) . '</dd></div><div><dt>Turned away while locked</dt><dd>' . esc_html( number_format_i18n( $sum[1] ) ) . '</dd></div><div><dt>Lockouts</dt><dd>' . esc_html( number_format_i18n( $sum[2] ) ) . '</dd></div></dl>';
		echo '<div class="ce-lk-c" role="img" aria-label="' . esc_attr( sprintf( 'Wrong passwords and turned away tries for each of the last 14 days. Highest day: %d.', $max > 1 ? $max : $days[13][1] + $days[13][2] ) ) . '">';
		foreach ( $days as $d ) {
			echo '<span title="' . esc_attr( $d[0] . ': ' . $d[1] . ' wrong, ' . $d[2] . ' turned away' ) . '"><i style="height:' . esc_attr( round( 100 * $d[2] / $max, 1 ) ) . '%"></i><i style="height:' . esc_attr( round( 100 * $d[1] / $max, 1 ) ) . '%"></i></span>';
		}
		echo '</div><p class="ce-lk-k" aria-hidden="true"><span>' . esc_html( $days[0][0] ) . '</span><span><i></i>Wrong password <i class="b"></i>Turned away</span><span>Today</span></p></div>';
		CE::card_close();

		CE::card_open( 'Locked out now', $num ? '' : '', '', 'lock' );
		if ( ! $rows ) {
			echo '<p class="ce-lk-e">Nobody is locked out.</p>';
		} else {
			echo '<div class="ce-scroll" tabindex="0" role="region" aria-label="Locked out now"><table class="ce-table ce-lk-t"><thead><tr><th scope="col">Who</th><th scope="col">Last name tried</th><th scope="col">Ends in</th><th scope="col" class="ce-right">Turned away</th><th scope="col"><span class="screen-reader-text">Actions</span></th></tr></thead><tbody>';
			$me = self::bucket( self::ip() );
			foreach ( $rows as $r ) {
				$who = self::open( $r->target, 'lock.target' );
				echo '<tr><td><strong class="ce-mono">' . esc_html( $who ) . '</strong>' . ( $r->country ? ' <span class="ce-muted">' . esc_html( $r->country ) . '</span>' : '' ) . ( $who === $me ? ' ' . CE::badge( 'You', 'blue' ) : '' ) . '<br><span class="ce-muted">' . esc_html( 'user' === $r->kind ? 'Account, from many addresses' : ( $r->nth > 1 ? self::nth( (int) $r->nth ) . ' lockout in a day' : 'First lockout in a day' ) ) . '</span></td>'; // phpcs:ignore WordPress.Security.EscapeOutput -- badge() escapes
				echo '<td>' . esc_html( self::open( $r->name, 'lock.name' ) ) . '<br><span class="ce-muted">' . esc_html( self::SOURCES[ $r->source ] ?? '' ) . '</span></td><td>' . esc_html( human_time_diff( $now, (int) $r->until_at ) ) . '</td><td class="ce-right">' . esc_html( number_format_i18n( $r->stopped ) ) . '</td><td class="ce-right"><div class="ce-lk-a">';
				echo self::button( 'unlock', 'Unlock', [ 'id' => $r->id ] ); // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped
				if ( 'ip' === $r->kind && 'unreadable' !== $who ) {
					echo self::button( 'block', 'Always block', [ 'id' => $r->id ], 'Block ' . $who . ' from signing in for good?' ); // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped
				}
				echo '</div></td></tr>';
			}
			echo '</tbody></table></div>';
			if ( $num > 1 ) {
				echo '<p class="ce-lk-m">' . ( $num > count( $rows ) ? esc_html( sprintf( 'Showing the newest %d of %s.', count( $rows ), number_format_i18n( $num ) ) ) . ' ' : '' ) . self::button( 'unlock_all', 'Unlock all', [], 'Unlock everyone who is locked out now?' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped
			}
		}
		CE::card_close();

		$o    = self::o();
		$show = sanitize_key( $_GET['show'] ?? '' ); // phpcs:ignore
		$q    = trim( sanitize_text_field( wp_unslash( $_GET['q'] ?? '' ) ) ); // phpcs:ignore
		$w    = self::where( $show, $q );
		$n    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$l} WHERE {$w}" ); // phpcs:ignore
		$per  = 25;
		$pg   = min( max( 1, (int) ( $_GET['paged'] ?? 1 ) ), max( 1, (int) ceil( $n / $per ) ) ); // phpcs:ignore
		$log  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$l} WHERE {$w} ORDER BY id DESC LIMIT %d OFFSET %d", $per, ( $pg - 1 ) * $per ) ); // phpcs:ignore
		CE::card_open( 'Sign-in log', $o['log'] ? sprintf( 'Kept for %d days, encrypted.', (int) $o['log_days'] ) : 'The log is off. Switch it on under Rules.', '', 'history' );
		echo '<form method="get" class="ce-filter"><input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '"><select name="show" aria-label="Show"><option value="">Everything</option>';
		foreach ( self::RESULTS as $k => $r ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $show, $k, false ) . '>' . esc_html( $r[0] ) . '</option>';
		}
		echo '</select><input type="search" name="q" value="' . esc_attr( $q ) . '" placeholder="Exact address or username" aria-label="Exact address or username"><button class="ce-btn ce-btn--ghost">Filter</button>';
		if ( $n ) {
			echo '<a class="ce-btn ce-btn--ghost" href="' . esc_url( wp_nonce_url( add_query_arg( [ 'action' => 'ce_lockouts_csv', 'show' => $show, 'q' => rawurlencode( $q ) ], admin_url( 'admin-post.php' ) ), 'ce_lockouts_csv' ) ) . '">Export CSV</a>';
		}
		echo '</form>';
		if ( ! $log ) {
			echo '<p class="ce-lk-e">' . esc_html( '' !== $q || $show ? 'Nothing matches.' : 'Nothing yet. Sign-ins appear here as they happen.' ) . '</p>';
		} else {
			echo '<div class="ce-scroll" tabindex="0" role="region" aria-label="Sign-in log"><table class="ce-table ce-lk-t"><thead><tr><th scope="col">When</th><th scope="col">Result</th><th scope="col">Username</th><th scope="col">Address</th><th scope="col">Where</th></tr></thead><tbody>';
			foreach ( $log as $r ) {
				$res  = self::RESULTS[ $r->result ] ?? [ $r->result, 'grey' ];
				$name = self::open( $r->name, 'signin.name' );
				$link = $r->user_id && get_userdata( $r->user_id ) && current_user_can( 'edit_user', $r->user_id );
				echo '<tr><td title="' . esc_attr( wp_date( 'Y-m-d H:i:s', (int) $r->at ) ) . '">' . esc_html( $now - $r->at < DAY_IN_SECONDS ? human_time_diff( (int) $r->at, $now ) . ' ago' : wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $r->at ) ) . '</td><td>' . CE::badge( $res[0], $res[1] ) . '</td><td>' . ( $link ? '<a href="' . esc_url( get_edit_user_link( $r->user_id ) ) . '">' . esc_html( $name ) . '</a>' : esc_html( $name ) ) . '</td><td class="ce-mono">' . esc_html( self::open( $r->ip, 'signin.ip' ) ) . ( $r->country ? ' <span class="ce-muted">' . esc_html( $r->country ) . '</span>' : '' ) . '</td><td>' . esc_html( self::SOURCES[ $r->source ] ?? $r->source ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- badge() escapes
			}
			echo '</tbody></table></div>';
			$pages = (int) ceil( $n / $per );
			if ( $pages > 1 ) {
				echo '<nav class="ce-pager" aria-label="Pages">' . wp_kses_post( paginate_links( [ 'base' => add_query_arg( 'paged', '%#%' ), 'format' => '', 'current' => $pg, 'total' => $pages, 'prev_text' => 'Previous', 'next_text' => 'Next' ] ) ) . '</nav>';
			}
			echo '<p class="ce-lk-m">' . self::button( 'clear', 'Clear the log', [], 'Delete every line of the sign-in log?' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped
		}
		CE::card_close();
	}

	private static function num( $name, $v, $min, $max, $label ) {
		return CE::in( $name, (int) $v, 'number', 'min="' . (int) $min . '" max="' . (int) $max . '" required style="width:84px" aria-label="' . esc_attr( $label ) . '"' );
	}

	private static function rules() {
		$o  = self::o();
		$ip = self::ip();
		$c  = self::country( $ip );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="ce-form-admin"><input type="hidden" name="action" value="ce_lockouts_save">';
		wp_nonce_field( 'ce_lockouts_save' );
		CE::card_open( 'Limits', 'Passkeys keep working while a connection or an account is paused.', '', 'timer' );
		CE::row( 'Wrong passwords', '<span class="ce-inline">' . self::num( 'tries', $o['tries'], 1, 50, 'Wrong passwords allowed' ) . ' within ' . self::num( 'window', $o['window'], 5, 1440, 'Minutes to count over' ) . ' minutes</span>', 'From one connection. Signing in clears the tries made for your own account.' );
		CE::row( 'Pause sign-in for', '<span class="ce-inline">' . self::num( 'minutes', $o['minutes'], 1, 10080, 'Minutes to pause for' ) . ' minutes</span>' );
		CE::row( 'If it keeps happening', '<span class="ce-inline">After ' . self::num( 'long_after', $o['long_after'], 0, 50, 'Lockouts in a day' ) . ' lockouts in a day, pause for ' . self::num( 'long_hours', $o['long_hours'], 1, 720, 'Hours to pause for' ) . ' hours</span>', '0 lockouts keeps every pause the same length.' );
		CE::row( 'One account, many addresses', '<span class="ce-inline">Pause an account after ' . self::num( 'user_tries', $o['user_tries'], 0, 500, 'Wrong passwords for one account' ) . ' wrong passwords in an hour</span>', 'Stops guesses spread over many connections. 0 switches it off. Set too low, a stranger could keep someone out on purpose.' );
		CE::row( 'Tries left', CE::sw( 'show_left', $o['show_left'], 'Tell people when they are down to their last three tries' ) );
		CE::row( 'New accounts', '<span class="ce-inline">' . self::num( 'signups', $o['signups'], 0, 500, 'New accounts per hour' ) . ' an hour from one connection</span>', 'For WordPress and WooCommerce sign-ups. 0 means no limit.' );
		CE::card_close();

		CE::card_open( 'Always and never', 'One per line: an address, a range such as 203.0.113.0/24 or 203.0.113.1-203.0.113.9, or 203.0.113.*. Your address is <code>' . esc_html( $ip ) . '</code>.', '', 'clipboard-list' );
		CE::row( 'Never lock out', CE::ta( 'allow_ip', $o['allow_ip'], 3, 'class="ce-mono" spellcheck="false" placeholder="' . esc_attr( $ip ) . '"' ), 'Your office or home, if its address does not change. Wrong passwords from here are logged but never limited.' );
		CE::row( 'Always block', CE::ta( 'block_ip', $o['block_ip'], 4, 'class="ce-mono" spellcheck="false" placeholder="203.0.113.7"' ), 'Cannot sign in, reset a password or make an account. They can still visit the site.' );
		CE::row( 'Trap names', CE::ta( 'block_user', $o['block_user'], 3, 'class="ce-mono" spellcheck="false" placeholder="admin' . "\n" . 'test"' ), 'Usernames robots guess. Anyone who tries one is locked out at once. A name that belongs to a real account is ignored.' );
		CE::card_close();

		CE::card_open( 'Countries', $c || $o['countries'] ? '' : 'Needs a way to tell countries apart: Cloudflare in front of the site, or WooCommerce’s MaxMind database. Core never sends addresses to a lookup service.', '', 'globe' );
		CE::row( 'Sign-in allowed from', '<div class="ce-seg" role="radiogroup">' . implode( '', array_map( function ( $k, $l ) use ( $o ) {
			return '<label><input type="radio" name="ce[geo]" value="' . esc_attr( $k ) . '"' . checked( $o['geo'], $k, false ) . '><span>' . esc_html( $l ) . '</span></label>';
		}, [ 'off', 'only', 'not' ], [ 'Everywhere', 'Only these', 'All but these' ] ) ) . '</div>', $c ? 'You are signing in from <strong>' . esc_html( $c ) . '</strong>. Customers count too, so think of travelers before you limit this.' : 'Visitors whose country is unknown can always sign in.' );
		echo '<div data-when="geo=only|not">';
		CE::row( 'Countries', CE::in( 'countries', implode( ', ', self::lines( $o['countries'] ) ), 'text', 'class="ce-mono" placeholder="US, CA, GB" spellcheck="false"' ), 'Two-letter codes, separated by commas.' );
		echo '</div>';
		CE::card_close();

		CE::card_open( 'Email and log', '', '', 'mail' );
		CE::row( 'Email', CE::sw( 'email', $o['email'], 'Email me when someone keeps getting locked out' ), 'At most one email an hour, however many there are.' );
		echo '<div data-when="email=1">';
		CE::row( 'When', '<span class="ce-inline">After one connection is locked out ' . self::num( 'email_after', $o['email_after'], 1, 50, 'Lockouts in a day before an email' ) . ' times in a day</span>' );
		CE::row( 'Send it to', CE::in( 'email_to', $o['email_to'], 'text', 'placeholder="' . esc_attr( get_option( 'admin_email' ) ) . '" autocomplete="off"' ), 'Separate several addresses with commas.' );
		echo '</div>';
		CE::row( 'Log', CE::sw( 'log', $o['log'], 'Keep a log of sign-ins and wrong passwords' ), 'Addresses and usernames are encrypted, and included when someone asks to export or erase their data.' );
		CE::row( 'Keep it for', '<span class="ce-inline">' . self::num( 'log_days', $o['log_days'], 1, 365, 'Days to keep the log' ) . ' days</span>' );
		CE::card_close();
		CE::card_open( 'Locked yourself out?', '', '', 'life-buoy' );
		echo '<p class="ce-help">Use a passkey, reset your password (that lifts the pause), or wait. If none of those work, add <code>define( \'CE_LOCKOUTS_OFF\', true );</code> to wp-config.php, sign in, and remove it again.</p>';
		CE::card_close();
		CE::form_end();
	}

	static function save() {
		check_admin_referer( 'ce_lockouts_save' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed', 403 );
		}
		$d   = ( isset( $_POST['ce'] ) && is_array( $_POST['ce'] ) ) ? wp_unslash( $_POST['ce'] ) : []; // phpcs:ignore
		$o   = self::o();
		$err = [];
		foreach ( [ 'tries' => [ 1, 50 ], 'window' => [ 5, 1440 ], 'minutes' => [ 1, 10080 ], 'long_after' => [ 0, 50 ], 'long_hours' => [ 1, 720 ], 'user_tries' => [ 0, 500 ], 'signups' => [ 0, 500 ], 'email_after' => [ 1, 50 ], 'log_days' => [ 1, 365 ] ] as $k => $r ) {
			if ( isset( $d[ $k ] ) && is_numeric( $d[ $k ] ) ) {
				$o[ $k ] = min( $r[1], max( $r[0], (int) $d[ $k ] ) );
			}
		}
		foreach ( [ 'show_left', 'email', 'log' ] as $k ) {
			$o[ $k ] = CE::b( $d[ $k ] ?? 0 );
		}
		$ip = self::ip();
		foreach ( [ 'allow_ip', 'block_ip' ] as $k ) {
			$keep = [];
			foreach ( self::lines( sanitize_textarea_field( (string) ( $d[ $k ] ?? '' ) ) ) as $r ) {
				$r = strtolower( str_replace( ' ', '', $r ) );
				if ( ! self::valid_rule( $r ) ) {
					$err[] = '“' . $r . '” is not an address or a range, so it was left out.';
				} elseif ( 'block_ip' === $k && self::in_rule( $ip, $r ) ) {
					$err[] = '“' . $r . '” covers your own address, so it was not blocked.';
				} else {
					$keep[] = $r;
				}
			}
			$o[ $k ] = implode( "\n", array_slice( array_unique( $keep ), 0, 2000 ) );
		}
		$names = [];
		foreach ( self::lines( sanitize_textarea_field( (string) ( $d['block_user'] ?? '' ) ) ) as $n ) {
			if ( username_exists( $n ) || email_exists( $n ) ) {
				$err[] = '“' . $n . '” is a real account here, so it cannot be a trap.';
			} else {
				$names[] = $n;
			}
		}
		$o['block_user'] = implode( "\n", array_slice( $names, 0, 500 ) );
		$codes = array_filter( array_map( 'strtoupper', self::lines( str_replace( ' ', ',', sanitize_text_field( (string) ( $d['countries'] ?? '' ) ) ) ) ), function ( $c ) {
			return preg_match( '/^[A-Z]{2}$/', $c );
		} );
		$codes = array_values( array_unique( array_map( function ( $c ) {
			return 'UK' === $c ? 'GB' : $c; // what people write, and what the code is
		}, $codes ) ) );
		$geo   = in_array( $d['geo'] ?? '', [ 'only', 'not' ], true ) ? $d['geo'] : 'off';
		$mine  = self::country( $ip );
		if ( 'off' !== $geo && ! $codes ) {
			$err[] = 'Add at least one country code to limit sign-in by country.';
			$geo   = 'off';
		} elseif ( 'off' !== $geo && $mine && in_array( $mine, $codes, true ) !== ( 'only' === $geo ) ) {
			$err[] = 'That would block your own country (' . $mine . '), so the country rule was left off.';
			$geo   = 'off';
		}
		$o['geo']       = $geo;
		$o['countries'] = implode( ',', $codes );
		$to = [];
		foreach ( array_filter( array_map( 'trim', explode( ',', sanitize_text_field( (string) ( $d['email_to'] ?? '' ) ) ) ) ) as $e ) {
			is_email( $e ) ? $to[] = $e : $err[] = '“' . $e . '” is not an email address.';
		}
		$o['email_to'] = implode( ', ', $to );
		update_option( self::OPT, array_intersect_key( $o, self::defaults() ), true );
		wp_safe_redirect( self::url( array_merge( [ 'view' => 'rules' ], $err ? [ 'ce_err' => rawurlencode( 'Saved. ' . implode( ' ', array_slice( $err, 0, 5 ) ) ) ] : [ 'ce_msg' => 'saved' ] ) ) );
		exit;
	}

	static function act() {
		check_admin_referer( 'ce_lockouts_do' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed', 403 );
		}
		global $wpdb;
		$t   = self::t( 'lockouts' );
		$do  = sanitize_key( $_POST['do'] ?? '' );
		$r   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", (int) ( $_POST['id'] ?? 0 ) ) ); // phpcs:ignore
		$msg = 'updated';
		if ( 'unlock' === $do && $r ) {
			self::release( $r->tkey );
			CE_Throttle::forgive( $r->tkey, PHP_INT_MAX );
			$msg = 'Unlocked.';
		} elseif ( 'unlock_all' === $do ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET ended = 1 WHERE until_at > %d AND ended = 0", time() ) ); // phpcs:ignore
			$msg = 'Everyone is unlocked.';
		} elseif ( 'block' === $do && $r && 'ip' === $r->kind ) {
			$who = self::open( $r->target, 'lock.target' );
			if ( ! self::valid_rule( $who ) || self::in_rule( self::ip(), $who ) ) {
				wp_safe_redirect( self::url( [ 'ce_err' => rawurlencode( 'That address was not blocked: it is your own, or it cannot be read.' ) ] ) );
				exit;
			}
			$o             = self::o();
			$o['block_ip'] = implode( "\n", array_unique( array_merge( self::lines( $o['block_ip'] ), [ $who ] ) ) );
			update_option( self::OPT, array_intersect_key( $o, self::defaults() ), true );
			self::release( $r->tkey );
			$msg = 'Blocked. You can undo this under Rules.';
		} elseif ( 'clear' === $do ) {
			$wpdb->query( 'DELETE FROM ' . self::t( 'signins' ) ); // phpcs:ignore
			$msg = 'cleared';
		}
		wp_safe_redirect( self::url( [ 'ce_msg' => rawurlencode( $msg ) ] ) );
		exit;
	}

	static function csv() {
		check_admin_referer( 'ce_lockouts_csv' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed', 403 );
		}
		global $wpdb;
		$l = self::t( 'signins' );
		$w = self::where( sanitize_key( $_GET['show'] ?? '' ), trim( sanitize_text_field( wp_unslash( $_GET['q'] ?? '' ) ) ) );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="sign-ins-' . wp_date( 'Y-m-d' ) . '.csv"' );
		$f = fopen( 'php://output', 'w' );
		fwrite( $f, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fputcsv( $f, [ 'Time', 'Result', 'Username', 'Address', 'Country', 'Where' ], ',', '"', '' );
		$safe = function ( $v ) {
			return preg_match( '/^[=+\-@\t\r]/', $v ) ? "'" . $v : $v; // no spreadsheet formulas
		};
		$last = PHP_INT_MAX;
		do {
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$l} WHERE {$w} AND id < %d ORDER BY id DESC LIMIT 500", $last ) ); // phpcs:ignore
			foreach ( $rows as $r ) {
				$last = (int) $r->id;
				fputcsv( $f, [ wp_date( 'Y-m-d H:i:s', (int) $r->at ), self::RESULTS[ $r->result ][0] ?? $r->result, $safe( self::open( $r->name, 'signin.name' ) ), self::open( $r->ip, 'signin.ip' ), $r->country, self::SOURCES[ $r->source ] ?? $r->source ], ',', '"', '' );
			}
		} while ( 500 === count( $rows ) );
		fclose( $f ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	/* =========================================================
	 * Personal data requests
	 * ======================================================= */

	private static function person( $email ) {
		global $wpdb;
		list( $uid, $who ) = self::name_key( $email );
		$keys = [ CE_Throttle::key( 'login_user', $who ), CE_Throttle::key( 'login_user', 'n:' . strtolower( trim( $email ) ) ) ];
		return $wpdb->prepare( '( nkey IN (%s, %s) OR ( user_id > 0 AND user_id = %d ) )', $keys[0], $keys[1], $uid );
	}

	static function export_person( $email, $page = 1 ) {
		global $wpdb;
		$l    = self::t( 'signins' );
		$page = max( 1, (int) $page );
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$l} WHERE " . self::person( $email ) . ' ORDER BY id LIMIT 200 OFFSET %d', ( $page - 1 ) * 200 ) ); // phpcs:ignore
		$out  = [];
		foreach ( $rows as $r ) {
			$out[] = [ 'group_id' => 'ce-signins', 'group_label' => 'Sign-ins', 'item_id' => 'ce-signin-' . (int) $r->id, 'data' => [
				[ 'name' => 'Time', 'value' => wp_date( 'Y-m-d H:i:s', (int) $r->at ) ],
				[ 'name' => 'Result', 'value' => self::RESULTS[ $r->result ][0] ?? $r->result ],
				[ 'name' => 'Username', 'value' => self::open( $r->name, 'signin.name' ) ],
				[ 'name' => 'IP address', 'value' => self::open( $r->ip, 'signin.ip' ) ],
			] ];
		}
		return [ 'data' => $out, 'done' => count( $rows ) < 200 ];
	}

	static function erase_person( $email ) {
		global $wpdb;
		$l = self::t( 'signins' );
		$n = $wpdb->query( "DELETE FROM {$l} WHERE " . self::person( $email ) ); // phpcs:ignore
		return [ 'items_removed' => (bool) $n, 'items_retained' => false, 'messages' => [], 'done' => true ];
	}
}
