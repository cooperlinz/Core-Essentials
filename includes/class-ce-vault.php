<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Encryption at rest for everything Core Essentials keeps that a person would not want read from a database dump:
 * passkeys, sign-in codes in flight, API keys and secrets, form entries (answers, IP address, browser, page),
 * uploaded files and the email log.
 *
 * Built on CE_Crypto (libsodium secretbox, or AES-256-GCM), with a separate key for every kind of data derived from
 * CE_ENCRYPTION_KEY or the WordPress salts in wp-config.php. Values that must be looked up (a passkey's id) are
 * stored as keyed HMACs, never as plain or unkeyed hashes.
 *
 * Reading is forgiving: plain values from older versions pass through untouched, and a background job seals them.
 * The same job runs again whenever the key changes (CE_ENCRYPTION_KEY added, or rotated with CE_ENCRYPTION_KEY_OLD),
 * so nothing is ever left on an old key. A canary value tells a lost key apart from damaged data.
 */
final class CE_Vault {

	const OPT     = 'ce_vault';
	const VERSION = 1;       // bump to run the sealing job again on every site
	const CANARY  = 'ce-vault-ok';
	const STEPS   = [ 'secrets', 'passkeys', 'entries', 'mail' ];

	/** Values that could not be opened during this request (a lost key, or tampering). */
	public static $failed = 0;

	static function init() {
		add_action( 'ce_vault_migrate', [ __CLASS__, 'cron' ] );
		add_action( 'admin_init', [ __CLASS__, 'maybe_install_key' ], 0 );
		add_action( 'admin_init', [ __CLASS__, 'maybe_run' ], 20 );
		add_action( 'admin_notices', [ __CLASS__, 'notices' ] );
		add_action( 'admin_post_ce_vault_reset', [ __CLASS__, 'reset' ] );
		add_action( 'admin_post_ce_vault_run', [ __CLASS__, 'run_now' ] );
	}

	static function on() {
		return CE_Crypto::available();
	}

	/* ------------------------------------------------------------- values */

	/** Encrypt a string. Falls back to the plain value only when this server cannot encrypt at all (see notices()). */
	static function seal( $plain, $ctx ) {
		$plain = (string) $plain;
		if ( '' === $plain ) {
			return '';
		}
		$c = CE_Crypto::encrypt( $plain, 'vault.' . $ctx );
		return is_wp_error( $c ) ? $plain : $c;
	}

	/** Decrypt a value from seal(). Plain values from older versions come back as they are. Null if it cannot be opened. */
	static function open( $v, $ctx ) {
		if ( ! is_string( $v ) || '' === $v || ! CE_Crypto::is_current( $v ) ) {
			return is_scalar( $v ) || null === $v ? (string) $v : $v;
		}
		$p = CE_Crypto::decrypt( $v, 'vault.' . $ctx );
		if ( null === $p ) {
			self::$failed++;
		}
		return $p;
	}

	static function sealed( $v ) {
		return CE_Crypto::is_current( $v );
	}

	static function seal_json( $data, $ctx ) {
		return self::seal( wp_json_encode( $data ), $ctx );
	}

	/** Arrays stored by older versions (WordPress serialised them) come back unchanged. */
	static function open_json( $v, $ctx, $default = [] ) {
		if ( is_array( $v ) ) {
			return $v;
		}
		$p = self::open( $v, $ctx );
		if ( ! is_string( $p ) || '' === $p ) {
			return $default;
		}
		$d = json_decode( $p, true );
		return is_array( $d ) ? $d : $default;
	}

	/**
	 * A keyed fingerprint for looking a value up without storing it: HMAC-SHA256 with a key of its own.
	 * $n picks an older key (see CE_Crypto::secrets()) so lookups keep working while the key is being changed.
	 */
	static function index( $v, $ctx, $n = 0 ) {
		$k = CE_Crypto::key( 'index.' . $ctx, $n );
		if ( null === $k ) {
			$k = wp_salt( 'auth' ) . '|ce-index|' . $ctx; // no secret in wp-config.php: still keyed, with the salt in the database
		}
		return hash_hmac( 'sha256', (string) $v, $k );
	}

	/** index() under every key that can still be read, newest first. */
	static function indexes( $v, $ctx ) {
		$n   = max( 1, count( CE_Crypto::secrets() ) );
		$out = [];
		for ( $i = 0; $i < $n; $i++ ) {
			$out[] = self::index( $v, $ctx, $i );
		}
		return array_values( array_unique( $out ) );
	}

	/* -------------------------------------------------------------- files */

	/**
	 * Encrypt a file in place with a fresh random key. Returns the key (base64) to keep in the entry record, which is
	 * itself sealed, so rotating the site key never means rewriting files. Streams in 64 KB chunks with libsodium.
	 * Writes to $dest (default: in place). The source is left alone when $dest differs, so a file already referenced
	 * by an entry is never lost if the request dies half way.
	 * @return array|WP_Error [ 'k' => key, 'enc' => 'x'|'g' ]
	 */
	static function seal_file( $path, $dest = null ) {
		if ( ! self::on() ) {
			return new WP_Error( 'off', CE_Crypto::unavailable_reason() );
		}
		$dest = $dest ?: $path;
		$tmp  = $dest . '.ce-tmp';
		if ( function_exists( 'sodium_crypto_secretstream_xchacha20poly1305_init_push' ) ) {
			$key = sodium_crypto_secretstream_xchacha20poly1305_keygen();
			$in  = @fopen( $path, 'rb' ); // phpcs:ignore
			$out = @fopen( $tmp, 'wb' ); // phpcs:ignore
			if ( ! $in || ! $out ) {
				return new WP_Error( 'io', 'The file could not be encrypted.' );
			}
			list( $state, $header ) = sodium_crypto_secretstream_xchacha20poly1305_init_push( $key );
			fwrite( $out, 'CE2F' . $header ); // phpcs:ignore
			$size = filesize( $path );
			$done = 0;
			do {
				$chunk = (string) fread( $in, 65536 ); // phpcs:ignore
				$done += strlen( $chunk );
				$tag   = $done >= $size ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
				fwrite( $out, sodium_crypto_secretstream_xchacha20poly1305_push( $state, $chunk, '', $tag ) ); // phpcs:ignore
			} while ( $done < $size );
			fclose( $in ); // phpcs:ignore
			fclose( $out ); // phpcs:ignore
			$mode = 'x';
		} else {
			$key = random_bytes( 32 );
			$iv  = random_bytes( 12 );
			$tag = '';
			$ct  = openssl_encrypt( (string) file_get_contents( $path ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, 'CE2F', 16 ); // phpcs:ignore
			if ( false === $ct || false === @file_put_contents( $tmp, 'CE2F' . $iv . $tag . $ct ) ) { // phpcs:ignore
				return new WP_Error( 'io', 'The file could not be encrypted.' );
			}
			$mode = 'g';
		}
		@chmod( $tmp, 0640 ); // phpcs:ignore
		if ( ! @rename( $tmp, $dest ) ) { // phpcs:ignore
			@unlink( $tmp ); // phpcs:ignore
			return new WP_Error( 'io', 'The file could not be encrypted.' );
		}
		return [ 'k' => base64_encode( $key ), 'enc' => $mode ]; // phpcs:ignore
	}

	/**
	 * Write a file from seal_file() to the output, checking every chunk. False if it cannot be authenticated, in which
	 * case nothing has been sent yet for GCM files, and streaming stops at the first bad chunk for libsodium ones.
	 */
	static function stream_file( $path, $rec ) {
		$key = base64_decode( (string) ( $rec['k'] ?? '' ), true ); // phpcs:ignore
		$in  = @fopen( $path, 'rb' ); // phpcs:ignore
		if ( false === $key || ! $in || 'CE2F' !== fread( $in, 4 ) ) { // phpcs:ignore
			return false;
		}
		if ( 'x' === ( $rec['enc'] ?? '' ) ) {
			if ( ! function_exists( 'sodium_crypto_secretstream_xchacha20poly1305_init_pull' ) ) {
				return false;
			}
			$header = fread( $in, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES ); // phpcs:ignore
			try {
				$state = sodium_crypto_secretstream_xchacha20poly1305_init_pull( $header, $key );
			} catch ( Exception $e ) { // phpcs:ignore
				return false;
			}
			$step = 65536 + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;
			while ( ! feof( $in ) ) {
				$c = (string) fread( $in, $step ); // phpcs:ignore
				if ( '' === $c ) {
					break;
				}
				$r = sodium_crypto_secretstream_xchacha20poly1305_pull( $state, $c );
				if ( false === $r ) {
					fclose( $in ); // phpcs:ignore
					return false;
				}
				echo $r[0]; // phpcs:ignore
				flush();
				if ( SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL === $r[1] ) {
					break;
				}
			}
			fclose( $in ); // phpcs:ignore
			return true;
		}
		$raw = (string) stream_get_contents( $in );
		fclose( $in ); // phpcs:ignore
		if ( strlen( $raw ) < 28 ) {
			return false;
		}
		$p = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ), 'CE2F' );
		if ( false === $p ) {
			return false;
		}
		echo $p; // phpcs:ignore
		return true;
	}

	/* -------------------------------------------------------------- state */

	/** Which keys can be read right now. Changes when the key changes or an old key is added, and either one re-runs the job. */
	static function keyset() {
		$fps = [];
		foreach ( array_keys( CE_Crypto::secrets() ) as $n ) {
			$fps[] = substr( bin2hex( (string) CE_Crypto::key( 'fingerprint', $n ) ), 0, 16 );
		}
		return implode( '+', $fps );
	}

	static function state() {
		$s = get_option( self::OPT, [] );
		return array_merge( [ 'v' => 0, 'fp' => '', 'canary' => '', 'step' => '', 'cur' => 0, 'done' => 0, 'counts' => [], 'at' => 0 ], is_array( $s ) ? $s : [] );
	}

	/**
	 * off:     this server cannot encrypt (no salts or no libsodium/OpenSSL)
	 * lost:    data sealed earlier cannot be opened with any key in wp-config.php
	 * sealing: older values are being encrypted, or moved to a new key
	 * ok:      everything is sealed with the current key
	 */
	static function status() {
		if ( ! self::on() ) {
			return 'off';
		}
		$s = self::state();
		if ( $s['canary'] ) {
			CE_Crypto::$stale = false;
			$ok = self::CANARY === CE_Crypto::decrypt( $s['canary'], 'vault.canary' );
			if ( ! $ok ) {
				return 'lost';
			}
			if ( CE_Crypto::$stale ) {
				CE_Crypto::$stale = false;
				return 'sealing';
			}
		}
		return ( $s['done'] && ! $s['step'] && (int) $s['v'] === self::VERSION && $s['fp'] === self::keyset() ) ? 'ok' : 'sealing';
	}

	/** Admin screens move the job along in small slices too, so it finishes on sites where WP-Cron never runs. */
	static function maybe_run() {
		if ( wp_doing_ajax() || 'sealing' !== self::status() ) {
			return;
		}
		if ( ! wp_next_scheduled( 'ce_vault_migrate' ) ) {
			wp_schedule_single_event( time() + 30, 'ce_vault_migrate' );
		}
		if ( current_user_can( 'manage_options' ) ) {
			self::run( 2 );
		}
	}

	static function cron() {
		self::run( 20 );
		if ( 'sealing' === self::status() ) {
			wp_schedule_single_event( time() + 60, 'ce_vault_migrate' );
		}
	}

	/**
	 * Seal everything older than the current key and format, a batch at a time, for up to $budget seconds.
	 * Idempotent: values are opened (plain ones pass through) and sealed again with the current key.
	 */
	static function run( $budget = 10 ) {
		$st = self::status();
		if ( 'sealing' !== $st ) {
			return $st;
		}
		if ( get_transient( 'ce_vault_lock' ) ) {
			return 'busy';
		}
		set_transient( 'ce_vault_lock', 1, 60 );
		$s  = self::state();
		$fp = self::keyset();
		if ( ! $s['step'] || ( $s['tfp'] ?? '' ) !== $fp ) { // start, or start again because the key changed part way
			$s = array_merge( $s, [ 'step' => self::STEPS[0], 'cur' => 0, 'done' => 0, 'counts' => [], 'tfp' => $fp ] );
		}
		if ( ! $s['canary'] ) {
			$s['canary'] = CE_Crypto::encrypt( self::CANARY, 'vault.canary' );
		}
		$end = microtime( true ) + $budget;
		@set_time_limit( max( 30, $budget + 10 ) ); // phpcs:ignore
		while ( $s['step'] && microtime( true ) < $end ) {
			$fn   = 'step_' . $s['step'];
			$next = self::$fn( (int) $s['cur'], $s['counts'] );
			if ( false === $next ) { // this step is finished
				$i           = array_search( $s['step'], self::STEPS, true );
				$s['step']   = self::STEPS[ $i + 1 ] ?? '';
				$s['cur']    = 0;
			} else {
				$s['cur'] = $next;
			}
			$s['at'] = time();
			update_option( self::OPT, $s, false );
		}
		if ( ! $s['step'] ) {
			$s['done']   = 1;
			$s['v']      = self::VERSION;
			$s['fp']     = $fp;
			$s['canary'] = CE_Crypto::encrypt( self::CANARY, 'vault.canary' ); // on the current key now
			update_option( self::OPT, $s, false );
		}
		delete_transient( 'ce_vault_lock' );
		return $s['step'] ? 'sealing' : 'ok';
	}

	/* -------------------------------------------------------------- steps */

	/** API keys and secrets in options. */
	private static function step_secrets( $cur, &$counts ) {
		$g = get_option( 'ce_forms_captcha' );
		if ( is_array( $g ) ) {
			foreach ( $g as $k => $v ) {
				if ( '_secret' === substr( $k, -7 ) && is_string( $v ) && '' !== $v ) {
					$p = self::open( $v, 'captcha.' . $k );
					if ( null !== $p ) {
						$g[ $k ] = self::seal( $p, 'captcha.' . $k );
						$counts['secrets'] = ( $counts['secrets'] ?? 0 ) + 1;
					}
				}
			}
			update_option( 'ce_forms_captcha', $g );
		}
		$ui = get_option( 'ce_coreui' );
		if ( is_array( $ui ) ) {
			foreach ( [ 'pexels_key' => 'coreui.pexels', 'unsplash_key' => 'coreui.unsplash' ] as $f => $ctx ) {
				if ( empty( $ui[ $f ] ) ) {
					continue;
				}
				$p = self::open( $ui[ $f ], $ctx );
				if ( null !== $p ) {
					$ui[ $f ] = self::seal( $p, $ctx );
					update_option( 'ce_coreui', $ui );
					$counts['secrets'] = ( $counts['secrets'] ?? 0 ) + 1;
				}
			}
		}
		$sm = get_option( 'ce_smtp' );
		if ( is_array( $sm ) ) {
			$ch = false;
			if ( ! empty( $sm['pass'] ) && CE_Crypto::is_current( $sm['pass'] ) ) { // CE_SMTP's own context, kept for compatibility
				CE_Crypto::$stale = false;
				$p                = CE_Crypto::decrypt( $sm['pass'], 'ce_smtp.pass' );
				if ( null !== $p && CE_Crypto::$stale ) {
					$e = CE_Crypto::encrypt( $p, 'ce_smtp.pass' );
					if ( ! is_wp_error( $e ) ) {
						$sm['pass'] = $e;
						$ch         = true;
					}
				}
				CE_Crypto::$stale = false;
			}
			if ( ! empty( $sm['api_key'] ) ) {
				$p = self::open( $sm['api_key'], 'mail.api_key' );
				if ( null !== $p ) {
					$sm['api_key'] = self::seal( $p, 'mail.api_key' );
					$ch            = true;
				}
			}
			if ( ! empty( $sm['user'] ) ) {
				$p = self::open( $sm['user'], 'smtp.user' );
				if ( null !== $p ) {
					$sm['user'] = self::seal( $p, 'smtp.user' );
					$ch         = true;
				}
			}
			if ( $ch ) {
				update_option( 'ce_smtp', $sm, false );
				$counts['secrets'] = ( $counts['secrets'] ?? 0 ) + 1;
			}
		}
		return false;
	}

	/** Every person with passkeys: the list, their WebAuthn handle and the credential lookups. */
	private static function step_passkeys( $cur, &$counts ) {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT user_id FROM $wpdb->usermeta WHERE meta_key IN ('_ce_passkeys','_ce_passkey_handle') AND user_id > %d ORDER BY user_id ASC LIMIT 50", $cur ) ); // phpcs:ignore
		if ( ! $ids ) {
			return false;
		}
		foreach ( $ids as $uid ) {
			CE_Passkeys::reseal( (int) $uid );
			$counts['people'] = ( $counts['people'] ?? 0 ) + 1;
		}
		return (int) end( $ids );
	}

	/** Form entries: answers, IP address, browser, page and the file records, and the files themselves. */
	private static function step_entries( $cur, &$counts ) {
		global $wpdb;
		$t = CE::t( 'entries' );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) !== $t ) { // phpcs:ignore
			return false;
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, data, ip, user_agent, page_url, files FROM $t WHERE id > %d ORDER BY id ASC LIMIT 50", $cur ) ); // phpcs:ignore
		if ( ! $rows ) {
			return false;
		}
		foreach ( $rows as $r ) {
			if ( CE_Forms::reseal_row( $r ) ) {
				$counts['entries'] = ( $counts['entries'] ?? 0 ) + 1;
			}
		}
		return (int) end( $rows )->id;
	}

	/** The email log: recipients, subjects and errors. */
	private static function step_mail( $cur, &$counts ) {
		global $wpdb;
		$t = CE::t( 'mail_log' );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) !== $t ) { // phpcs:ignore
			return false;
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, to_email, subject, error FROM $t WHERE id > %d ORDER BY id ASC LIMIT 200", $cur ) ); // phpcs:ignore
		if ( ! $rows ) {
			return false;
		}
		foreach ( $rows as $r ) {
			$set = [];
			foreach ( [ 'to_email', 'subject', 'error' ] as $c ) {
				$p = self::open( $r->$c, 'mail.' . $c );
				if ( null !== $p ) {
					$set[ $c ] = self::seal( 'subject' === $c ? CE_SMTP::redact( $p ) : $p, 'mail.' . $c ); // older logs kept sign-in codes
				}
			}
			if ( $set ) {
				$wpdb->update( $t, $set, [ 'id' => $r->id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table
				$counts['mail'] = ( $counts['mail'] ?? 0 ) + 1;
			}
		}
		return (int) end( $rows )->id;
	}

	/* ---------------------------------------------------------------- UI */

	static function key_snippet() {
		return "define( 'CE_ENCRYPTION_KEY', '" . bin2hex( random_bytes( 32 ) ) . "' );";
	}

	/* ------------------------------------------------- Core's own key in wp-config.php */

	const KEY_OPT = 'ce_vault_key'; // when and how Core created its key; never the key itself

	/** The wp-config.php WordPress loads, found the way WordPress finds it. */
	static function config_file() {
		if ( file_exists( ABSPATH . 'wp-config.php' ) ) {
			return ABSPATH . 'wp-config.php';
		}
		$up = dirname( ABSPATH ) . '/wp-config.php';
		return ( file_exists( $up ) && ! file_exists( dirname( ABSPATH ) . '/wp-settings.php' ) ) ? $up : '';
	}

	/**
	 * The most secure place for the key is wp-config.php, outside the database, and the most robust is a key of its
	 * own, which security tools that change the salts leave alone. So Core writes one there itself, once, when an
	 * administrator is in the admin. The file is only changed if the result parses as PHP, and it is read back after
	 * writing (and restored if it does not match). Nothing is changed when file changes are disallowed.
	 * @return true|WP_Error
	 */
	static function install_key() {
		if ( defined( 'CE_ENCRYPTION_KEY' ) ) {
			return new WP_Error( 'exists', 'CE_ENCRYPTION_KEY is already set.' );
		}
		if ( ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS ) || ( defined( 'CE_NO_CONFIG_EDIT' ) && CE_NO_CONFIG_EDIT ) ) {
			return new WP_Error( 'disallowed', 'File changes are switched off on this site (DISALLOW_FILE_MODS), so Core didn’t edit wp-config.php.' );
		}
		$f = self::config_file();
		if ( ! $f || ! is_readable( $f ) ) {
			return new WP_Error( 'missing', 'wp-config.php couldn’t be found.' );
		}
		if ( ! is_writable( $f ) ) { // phpcs:ignore
			return new WP_Error( 'readonly', 'wp-config.php is read-only for WordPress, so Core couldn’t add its key.' );
		}
		$old = (string) file_get_contents( $f ); // phpcs:ignore
		if ( false !== strpos( $old, 'CE_ENCRYPTION_KEY' ) ) {
			return new WP_Error( 'exists', 'wp-config.php already mentions CE_ENCRYPTION_KEY, so Core left it alone.' );
		}
		$eol  = false !== strpos( $old, "\r\n" ) ? "\r\n" : "\n";
		$line = '/** Core Essentials: the key that encrypts passkeys, form entries, files and secrets. Keep a copy somewhere safe. */' . $eol
			. "define( 'CE_ENCRYPTION_KEY', '" . bin2hex( random_bytes( 32 ) ) . "' );" . $eol . $eol;
		$at = -1;
		if ( preg_match( '/^[^\S\r\n]*\/\*[^\r\n]*That.s all, stop editing/im', $old, $m, PREG_OFFSET_CAPTURE ) ) {
			$at = $m[0][1];
		} elseif ( preg_match( '/^[^\S\r\n]*(require|include)(_once)?[^\r\n]*wp-settings\.php/im', $old, $m, PREG_OFFSET_CAPTURE ) ) {
			$at = $m[0][1];
		}
		if ( $at < 0 ) {
			return new WP_Error( 'layout', 'wp-config.php has an unusual layout, so Core didn’t guess where to add its key.' );
		}
		$new = substr( $old, 0, $at ) . $line . substr( $old, $at );
		try {
			token_get_all( $new, TOKEN_PARSE ); // a parse error here means we never write
		} catch ( \ParseError $e ) {
			return new WP_Error( 'parse', 'Core’s change to wp-config.php didn’t check out, so it wasn’t made.' );
		}
		if ( function_exists( 'disk_free_space' ) && @disk_free_space( dirname( $f ) ) < strlen( $new ) * 4 ) { // phpcs:ignore
			return new WP_Error( 'space', 'There isn’t enough disk space to change wp-config.php safely.' );
		}
		if ( false === @file_put_contents( $f, $new, LOCK_EX ) || (string) @file_get_contents( $f ) !== $new ) { // phpcs:ignore
			@file_put_contents( $f, $old, LOCK_EX ); // phpcs:ignore -- put it back exactly as it was
			return new WP_Error( 'write', 'wp-config.php couldn’t be written, so it was left as it was.' );
		}
		if ( function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( $f, true ); // phpcs:ignore
		}
		return true;
	}

	/** Admin visits: give Core its own key once. A failure is retried a day later (the file may have become writable). */
	static function maybe_install_key() {
		if ( defined( 'CE_ENCRYPTION_KEY' ) || wp_doing_ajax() || ! current_user_can( 'manage_options' ) || ! CE_Crypto::sodium() && ! CE_Crypto::gcm() ) {
			return;
		}
		$k = get_option( self::KEY_OPT, [] );
		$k = is_array( $k ) ? $k : [];
		if ( ! empty( $k['at'] ) || ( ! empty( $k['tried'] ) && time() - (int) $k['tried'] < DAY_IN_SECONDS ) ) {
			return;
		}
		$r = self::install_key();
		update_option( self::KEY_OPT, is_wp_error( $r )
			? [ 'tried' => time(), 'why' => $r->get_error_message(), 'code' => $r->get_error_code() ]
			: [ 'at' => time(), 'by' => get_current_user_id(), 'file' => self::config_file() ], false );
	}

	static function key_info() {
		$k = get_option( self::KEY_OPT, [] );
		return is_array( $k ) ? $k : [];
	}

	/** Show the key once the administrator has typed their password again. Rate limited. */
	private static function reveal_form( &$shown ) {
		$shown = '';
		$err   = '';
		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && isset( $_POST['ce_vault_reveal'] ) ) { // phpcs:ignore
			check_admin_referer( 'ce_vault_reveal' );
			$u = wp_get_current_user();
			if ( CE_Throttle::hit( CE_Throttle::key( 'vault_reveal', $u->ID ), 900 ) > 5 ) {
				$err = 'Too many tries. Wait 15 minutes and try again.';
			} elseif ( ! wp_check_password( (string) wp_unslash( $_POST['ce_pass'] ?? '' ), $u->user_pass, $u->ID ) ) { // phpcs:ignore
				$err = 'That password isn’t right.';
			} else {
				$shown = (string) CE_ENCRYPTION_KEY;
				$k     = self::key_info();
				$k['saved'] = time();
				update_option( self::KEY_OPT, $k, false );
			}
		}
		if ( $shown ) {
			echo '<div class="ce-notice ce-notice--warn"><p><strong>Your encryption key.</strong> Save it in a password manager now, then close this page. It isn’t shown again without your password.</p>';
			echo '<pre class="ce-console" tabindex="0">' . esc_html( $shown ) . '</pre><p><button type="button" class="ce-code-btn" data-copy="' . esc_attr( $shown ) . '">Copy key</button></p></div>';
			return;
		}
		echo '<form method="post" class="ce-vault__reveal" autocomplete="off">';
		wp_nonce_field( 'ce_vault_reveal' );
		echo '<input type="hidden" name="ce_vault_reveal" value="1"><label class="screen-reader-text" for="ce-pass">Your password</label>';
		echo '<input type="password" id="ce-pass" name="ce_pass" class="ce-input" placeholder="Your password" autocomplete="current-password" required> <button type="submit" class="ce-btn ce-btn--ghost ce-btn--sm">Show key</button>';
		echo $err ? '<p class="ce-help ce-bad" role="alert">' . esc_html( $err ) . '</p>' : '';
		echo '</form>';
	}

	/** Settings › Security › Encryption. */
	static function card() {
		$st    = self::status();
		$s     = self::state();
		$src   = CE_Crypto::source();
		$k     = self::key_info();
		$badge = [ 'ok' => [ 'Encrypted', 'ok' ], 'sealing' => [ 'Encrypting…', 'blue' ], 'lost' => [ 'Key changed', 'bad' ], 'off' => [ 'Not available', 'warn' ] ][ $st ];
		echo '<div class="ce-vault" id="ce-vault">';
		CE::card_open( 'Encryption at rest', 'Passkeys, sign-in codes, API keys, form entries, uploaded files and the email log are encrypted in the database and on disk, each kind with its own key. A copy of the database or a backup gives nothing away without the key in wp-config.php.' );
		echo '<p class="ce-vault__state">' . CE::badge( $badge[0], $badge[1] ) . ' '; // phpcs:ignore
		if ( 'ok' === $st ) {
			echo esc_html( 'libsodium' === self::engine() ? 'XSalsa20-Poly1305 and XChaCha20-Poly1305 (libsodium).' : 'AES-256-GCM (OpenSSL).' );
		} elseif ( 'sealing' === $st ) {
			echo 'Older data is being encrypted in the background' . ( $s['step'] ? ' (now: ' . esc_html( $s['step'] ) . ')' : '' ) . '. ';
			echo '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=ce_vault_run' ), 'ce_vault_run' ) ) . '">Finish now</a>';
		} elseif ( 'lost' === $st ) {
			echo 'Data encrypted earlier can’t be opened with the keys in wp-config.php.';
		} else {
			echo esc_html( CE_Crypto::unavailable_reason() ) . ' Data is stored without encryption.';
		}
		echo '</p>';
		if ( 'off' !== $st ) {
			echo '<dl class="ce-dl"><dt>Key</dt><dd>' . ( 'constant' === $src ? '<code>CE_ENCRYPTION_KEY</code> in wp-config.php' . ( ! empty( $k['at'] ) ? ', created by Core ' . esc_html( human_time_diff( (int) $k['at'] ) ) . ' ago' : '' ) : 'The WordPress salts in wp-config.php (<code>AUTH_KEY</code>, <code>SECURE_AUTH_KEY</code>)' ) . '</dd>';
			echo '<dt>Fingerprint</dt><dd><code>' . esc_html( CE_Crypto::fingerprint() ) . '</code></dd></dl>';
		}
		CE::card_close();

		if ( 'constant' === $src ) {
			CE::card_open( 'Back up your key', 'Without this key, encrypted data can’t be read, even from your own backups. Keep a copy in a password manager, away from the site and its backups.' );
			if ( empty( $k['saved'] ) ) {
				echo '<p class="ce-notice ce-notice--warn">You haven’t saved a copy yet.</p>';
			}
			$shown = '';
			self::reveal_form( $shown );
			echo '<p class="ce-help">Moving the site? Copy the <code>CE_ENCRYPTION_KEY</code> line in wp-config.php along with the database. Changing the key? Keep the old one as <code>CE_ENCRYPTION_KEY_OLD</code> until this page says everything is encrypted again.</p>';
			CE::card_close();
		} elseif ( 'lost' !== $st ) {
			CE::card_open( 'Give Core its own key', 'Right now the key comes from the WordPress salts. Some security tools change the salts to sign everyone out, and that would make passkeys, entries and files unreadable.' );
			if ( ! empty( $k['at'] ) ) {
				echo '<p class="ce-notice ce-notice--ok">Core added its own key to wp-config.php. Reload this page to use it.</p>';
			} else {
				if ( ! empty( $k['why'] ) ) {
					echo '<p class="ce-notice ce-notice--warn"><strong>The key couldn’t be added automatically.</strong> ' . esc_html( $k['why'] ) . '</p>';
				}
				echo '<p>Add this line to wp-config.php, above “That’s all, stop editing”:</p>';
				$snip = self::key_snippet();
				echo '<pre class="ce-console" tabindex="0">' . esc_html( $snip ) . '</pre><p><button type="button" class="ce-code-btn" data-copy="' . esc_attr( $snip ) . '">Copy line</button></p>';
				echo '<p class="ce-help">This key is not stored anywhere else. Keep a copy in a password manager.</p>';
			}
			CE::card_close();
		}
		if ( 'lost' === $st ) {
			CE::card_open( 'Get your data back' );
			self::lost_help();
			CE::card_close();
		}
		echo '</div>';
	}

	static function engine() {
		return CE_Crypto::sodium() ? 'libsodium' : 'openssl';
	}

	private static function lost_help() {
		$what = 'constant' === CE_Crypto::source() ? 'the old <code>CE_ENCRYPTION_KEY</code>' : 'the old salts';
		echo '<div class="ce-notice ce-notice--bad ce-vault__lost"><p><strong>The key that encrypted this data has been replaced.</strong> To get it back, put ' . $what . ' back in wp-config.php, or keep the new key and add the old one as:</p>'; // phpcs:ignore
		echo '<pre class="ce-console" tabindex="0">define( \'CE_ENCRYPTION_KEY_OLD\', \'…\' );</pre>';
		echo '<p class="ce-help">The old key is the old <code>CE_ENCRYPTION_KEY</code>, or the old <code>AUTH_KEY</code> and <code>SECURE_AUTH_KEY</code> joined together with nothing between them. Core then moves everything to the current key.</p>';
		echo '<p class="ce-help">If the old key is gone for good, you can start over. Passkeys will need to be added again, and entries and files saved before the change will stay unreadable.</p>';
		echo '<p><a class="ce-btn ce-btn--ghost ce-btn--sm" data-confirm="Start over with the current key? Data encrypted with the old key stays unreadable." href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=ce_vault_reset' ), 'ce_vault_reset' ) ) . '">Start over with the current key</a></p></div>';
	}

	static function notices() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$st = self::status();
		if ( 'lost' === $st ) {
			echo '<div class="notice notice-error"><p><strong>Core Essentials:</strong> the encryption key in wp-config.php has changed, so passkeys, form entries and files saved earlier can’t be read. <a href="' . esc_url( CE_Guard::url( 'encryption' ) ) . '">How to fix this</a></p></div>'; // phpcs:ignore
		} elseif ( 'constant' === CE_Crypto::source() && ! empty( self::key_info()['at'] ) && empty( self::key_info()['saved'] ) && CE_Guard::ENC !== CE::page_slug() && self::nag_here() ) {
			echo '<div class="notice notice-warning"><p><strong>Core Essentials</strong> created its own encryption key in wp-config.php. <a href="' . esc_url( CE_Guard::url( 'encryption' ) ) . '">Save a copy</a> somewhere safe: without it, encrypted data can’t be read from a backup.</p></div>';
		} elseif ( 'off' === $st && in_array( CE::page_slug(), [ 'cooper-essentials', CE_Guard::ENC ], true ) ) {
			echo '<div class="notice notice-warning"><p><strong>Core Essentials:</strong> ' . esc_html( CE_Crypto::unavailable_reason() ) . ' Passkeys, entries and secrets are stored without encryption until this is fixed.</p></div>';
		}
	}

	/** The "save a copy of your key" reminder shows on the Dashboard, Plugins and Core Essentials' own screens, not on every screen of the admin. */
	private static function nag_here() {
		$s = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $s && in_array( $s->id, [ 'dashboard', 'plugins' ], true ) ) {
			return true;
		}
		$page = CE::page_slug();
		return '' !== $page && ( 0 === strpos( $page, 'ce-' ) || 'cooper-essentials' === $page );
	}

	static function reset() {
		check_admin_referer( 'ce_vault_reset' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed', 403 );
		}
		$s           = self::state();
		$s['canary'] = CE_Crypto::encrypt( self::CANARY, 'vault.canary' );
		$s['fp']     = self::keyset();
		$s['done']   = 1;
		$s['v']      = self::VERSION;
		$s['step']   = '';
		update_option( self::OPT, $s, false );
		wp_safe_redirect( CE_Guard::url( 'encryption', [ 'ce_msg' => 'Encryption restarted with the current key' ] ) );
		exit;
	}

	static function run_now() {
		check_admin_referer( 'ce_vault_run' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed', 403 );
		}
		$r = self::run( 20 );
		wp_safe_redirect( CE_Guard::url( 'encryption', [ 'ce_msg' => 'ok' === $r ? 'Everything is encrypted' : 'Still encrypting: it carries on in the background' ] ) );
		exit;
	}
}
