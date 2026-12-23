<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Atomic counters for rate limits, quotas and statistics.
 *
 * One row per key in {prefix}ce_throttle. Increments are a single INSERT … ON DUPLICATE KEY UPDATE, so
 * concurrent requests cannot both read "4" and both write "5": the database serialises them on the row.
 * The new value is read back through LAST_INSERT_ID(expr) on the same statement, so there is no
 * read-after-write gap either.
 */
final class CE_Throttle {

	/** Set when the table is missing or the database rejected the atomic statement (e.g. a SQLite drop-in). */
	static $degraded = false;

	static function table() {
		global $wpdb;
		return $wpdb->prefix . 'ce_throttle';
	}

	/** A short, fixed-length key: the readable prefix plus a hash, so raw IP addresses are never stored. */
	static function key( $prefix, ...$parts ) {
		// A keyed HMAC, so the table never holds anything that maps back to an IP address or a username.
		$k = CE_Crypto::key( 'throttle' );
		return substr( preg_replace( '/[^a-z0-9_]/', '', strtolower( $prefix ) ), 0, 16 ) . ':' . substr( hash_hmac( 'sha256', implode( '|', $parts ), null === $k ? wp_salt( 'nonce' ) : $k ), 0, 40 );
	}

	/**
	 * Count one event for $key inside a fixed window of $window seconds and return the count, this one included.
	 */
	static function hit( $key, $window, $n = 1 ) {
		global $wpdb;
		$n     = max( 1, (int) $n );
		$now   = time();
		$reset = $now + max( 1, (int) $window );
		$t     = self::table();
		$sql   = $wpdb->prepare(
			"INSERT INTO $t (tkey, hits, reset_at) VALUES (%s, %d, %d) ON DUPLICATE KEY UPDATE hits = LAST_INSERT_ID(IF(reset_at <= %d, %d, hits + %d)), reset_at = IF(reset_at <= %d, %d, reset_at)", // phpcs:ignore
			$key, $n, $reset, $now, $n, $n, $now, $reset
		);
		$suppress = $wpdb->suppress_errors( true );
		$ok       = $wpdb->query( $sql ); // phpcs:ignore
		$wpdb->suppress_errors( $suppress );
		if ( false === $ok ) {
			return self::fallback_hit( $key, $window, $n );
		}
		// One affected row means the row was inserted: the count is what we inserted. insert_id is NOT reliable on
		// that path (the table has no AUTO_INCREMENT column, so it can report an earlier insert on this connection).
		// Two affected rows means it was updated, and LAST_INSERT_ID(expr) carries the new count.
		return 1 === (int) $wpdb->rows_affected ? $n : (int) $wpdb->insert_id;
	}

	/** Add $n (may be negative) to a counter that never expires, floored at zero. Returns the new value. */
	static function add( $key, $n ) {
		global $wpdb;
		$t   = self::table();
		$n   = (int) $n;
		$sql = $wpdb->prepare(
			"INSERT INTO $t (tkey, hits, reset_at) VALUES (%s, %d, 0) ON DUPLICATE KEY UPDATE hits = LAST_INSERT_ID(GREATEST(0, hits + %d))", // phpcs:ignore
			$key, max( 0, $n ), $n
		);
		$suppress = $wpdb->suppress_errors( true );
		$ok       = $wpdb->query( $sql ); // phpcs:ignore
		$wpdb->suppress_errors( $suppress );
		if ( false === $ok ) {
			self::$degraded = true;
			$v = max( 0, (int) get_option( 'ce_ctr_' . md5( $key ), 0 ) + $n );
			update_option( 'ce_ctr_' . md5( $key ), $v, false );
			return $v;
		}
		return 1 === (int) $wpdb->rows_affected ? max( 0, $n ) : (int) $wpdb->insert_id;
	}

	/** Take $n off a counter, never below zero. Its window stays as it was. */
	static function forgive( $key, $n ) {
		global $wpdb;
		$t        = self::table();
		$suppress = $wpdb->suppress_errors( true );
		$wpdb->query( $wpdb->prepare( "UPDATE $t SET hits = GREATEST(0, hits - %d) WHERE tkey = %s", (int) $n, $key ) ); // phpcs:ignore
		$wpdb->suppress_errors( $suppress );
	}

	static function get( $key ) {
		global $wpdb;
		$t        = self::table();
		$suppress = $wpdb->suppress_errors( true );
		$row      = $wpdb->get_row( $wpdb->prepare( "SELECT hits, reset_at FROM $t WHERE tkey = %s", $key ) ); // phpcs:ignore
		$wpdb->suppress_errors( $suppress );
		if ( ! $row ) {
			// No row: either nothing counted yet, or the atomic statement is unavailable and the count lives where
			// fallback_hit() (windowed) or add() (never expires) put it.
			$t = get_transient( 'ce_th_' . md5( $key ) );
			return false !== $t ? (int) $t : (int) get_option( 'ce_ctr_' . md5( $key ), 0 );
		}
		return ( (int) $row->reset_at > 0 && (int) $row->reset_at <= time() ) ? 0 : (int) $row->hits;
	}

	/** Expired windows are removed daily (ce_forms_purge), so the table only holds live counters. */
	static function purge() {
		global $wpdb;
		$t        = self::table();
		$suppress = $wpdb->suppress_errors( true );
		$wpdb->query( $wpdb->prepare( "DELETE FROM $t WHERE reset_at > 0 AND reset_at <= %d", time() ) ); // phpcs:ignore
		$wpdb->suppress_errors( $suppress );
	}

	/** Not atomic: only used if the atomic statement is unavailable. Flagged in Forms › Entry settings. */
	static function fallback_hit( $key, $window, $add = 1 ) {
		self::$degraded = true;
		$tk = 'ce_th_' . md5( $key );
		$n  = (int) get_transient( $tk ) + $add;
		set_transient( $tk, $n, max( 1, (int) $window ) );
		return $n;
	}
}

/**
 * Authenticated encryption for secrets stored in the database (the SMTP password).
 *
 * Format: "ce2:s:" + base64( nonce(24) . secretbox ) with libsodium (WordPress bundles sodium_compat), or
 *         "ce2:g:" + base64( iv(12) . tag(16) . ciphertext ) with AES-256-GCM.
 * The context string is bound as associated data / key derivation input, so a value cannot be moved to another field.
 * Legacy "enc:" (AES-CBC, unauthenticated) and "b64:" values are only ever read, to migrate them.
 */
final class CE_Crypto {

	const PREFIX = 'ce2:';

	/** Why encryption is unavailable, or '' when it is available. */
	static function unavailable_reason() {
		if ( null === self::key( 'probe' ) ) {
			return 'WordPress has no unique AUTH_KEY and SECURE_AUTH_KEY in wp-config.php, and CE_ENCRYPTION_KEY is not defined, so there is no secret to encrypt with.';
		}
		if ( ! self::sodium() && ! self::gcm() ) {
			return 'Neither libsodium nor OpenSSL AES-256-GCM is available on this server.';
		}
		return '';
	}

	static function available() {
		return '' === self::unavailable_reason();
	}

	static function sodium() {
		return function_exists( 'sodium_crypto_secretbox' ) && function_exists( 'sodium_crypto_secretbox_open' ) && defined( 'SODIUM_CRYPTO_SECRETBOX_NONCEBYTES' );
	}

	static function gcm() {
		return function_exists( 'openssl_encrypt' ) && in_array( 'aes-256-gcm', array_map( 'strtolower', (array) openssl_get_cipher_methods() ), true );
	}

	/** True after decrypt() needed an older key: the caller should seal the value again with the current one. */
	public static $stale = false;

	/**
	 * Real secrets from wp-config.php, never ones WordPress generated and stored in the database next to the ciphertext.
	 * The first is the one new values are sealed with. The rest are only tried when reading, so a key can be changed
	 * without losing data: the WordPress salts while CE_ENCRYPTION_KEY is being introduced, and CE_ENCRYPTION_KEY_OLD
	 * while rotating it. Core seals everything again with the first key in the background.
	 */
	static function secrets() {
		static $memo = null;
		if ( null !== $memo ) {
			return $memo;
		}
		$out = [];
		if ( defined( 'CE_ENCRYPTION_KEY' ) && strlen( (string) CE_ENCRYPTION_KEY ) >= 32 ) {
			$out[] = (string) CE_ENCRYPTION_KEY;
		}
		$a   = defined( 'AUTH_KEY' ) ? (string) AUTH_KEY : '';
		$b   = defined( 'SECURE_AUTH_KEY' ) ? (string) SECURE_AUTH_KEY : '';
		$bad = 'put your unique phrase here';
		if ( strlen( $a ) >= 32 && strlen( $b ) >= 32 && $bad !== $a && $bad !== $b ) {
			$out[] = $a . $b;
		}
		if ( defined( 'CE_ENCRYPTION_KEY_OLD' ) && strlen( (string) CE_ENCRYPTION_KEY_OLD ) >= 32 ) {
			$out[] = (string) CE_ENCRYPTION_KEY_OLD;
		}
		$memo = array_values( array_unique( $out ) );
		return $memo;
	}

	/** Which secret seals new values: "constant" (CE_ENCRYPTION_KEY), "salts" (AUTH_KEY + SECURE_AUTH_KEY) or "" (none). */
	static function source() {
		if ( defined( 'CE_ENCRYPTION_KEY' ) && strlen( (string) CE_ENCRYPTION_KEY ) >= 32 ) {
			return 'constant';
		}
		return self::secrets() ? 'salts' : '';
	}

	static function key( $context, $n = 0 ) {
		$all = self::secrets();
		if ( ! isset( $all[ $n ] ) ) {
			return null;
		}
		return hash_hmac( 'sha256', 'ce-crypto-v2|' . $context, $all[ $n ], true );
	}

	/** A short public fingerprint of the current key, so a changed key can be noticed without revealing it. */
	static function fingerprint() {
		$k = self::key( 'fingerprint' );
		return $k ? substr( bin2hex( $k ), 0, 16 ) : '';
	}

	static function is_current( $s ) {
		return is_string( $s ) && 0 === strpos( $s, self::PREFIX );
	}

	static function is_legacy( $s ) {
		return is_string( $s ) && ( 0 === strpos( $s, 'enc:' ) || 0 === strpos( $s, 'b64:' ) );
	}

	/** @return string|WP_Error */
	static function encrypt( $plain, $context ) {
		$plain = (string) $plain;
		if ( '' === $plain ) {
			return '';
		}
		$why = self::unavailable_reason();
		if ( $why ) {
			return new WP_Error( 'ce_crypto_unavailable', $why );
		}
		$key = self::key( $context );
		if ( self::sodium() ) {
			$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			return self::PREFIX . 's:' . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, $key ) ); // phpcs:ignore
		}
		$iv  = random_bytes( 12 );
		$tag = '';
		$ct  = openssl_encrypt( $plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $context, 16 );
		if ( false === $ct ) {
			return new WP_Error( 'ce_crypto_failed', 'Encryption failed.' );
		}
		return self::PREFIX . 'g:' . base64_encode( $iv . $tag . $ct ); // phpcs:ignore
	}

	/** @return string|null The plaintext, or null if the value cannot be authenticated or decrypted. */
	static function decrypt( $s, $context ) {
		$s = (string) $s;
		if ( '' === $s ) {
			return '';
		}
		if ( self::is_legacy( $s ) ) {
			return self::decrypt_legacy( $s );
		}
		if ( ! self::is_current( $s ) ) {
			return null;
		}
		$kind = substr( $s, strlen( self::PREFIX ), 2 );
		$raw  = base64_decode( substr( $s, strlen( self::PREFIX ) + 2 ), true ); // phpcs:ignore
		if ( false === $raw ) {
			return null;
		}
		foreach ( array_keys( self::secrets() ) as $n ) {
			$p = self::open_raw( $kind, $raw, self::key( $context, $n ), $context );
			if ( null !== $p ) {
				if ( $n > 0 ) {
					self::$stale = true;
				}
				return $p;
			}
		}
		return null;
	}

	private static function open_raw( $kind, $raw, $key, $context ) {
		if ( 's:' === $kind && self::sodium() ) {
			$n = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
			if ( strlen( $raw ) <= $n ) {
				return null;
			}
			try {
				$p = sodium_crypto_secretbox_open( substr( $raw, $n ), substr( $raw, 0, $n ), $key );
			} catch ( Exception $e ) { // phpcs:ignore
				return null;
			}
			return false === $p ? null : $p;
		}
		if ( 'g:' === $kind && self::gcm() ) {
			if ( strlen( $raw ) <= 28 ) {
				return null;
			}
			$p = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ), $context );
			return false === $p ? null : $p;
		}
		return null;
	}

	/** Read-only support for values written by 1.8.2 and earlier. */
	static function decrypt_legacy( $s ) {
		if ( 0 === strpos( $s, 'b64:' ) ) {
			$p = base64_decode( substr( $s, 4 ), true ); // phpcs:ignore
			return false === $p ? null : $p;
		}
		if ( 0 === strpos( $s, 'enc:' ) && function_exists( 'openssl_decrypt' ) ) {
			$key = hash( 'sha256', ( defined( 'AUTH_KEY' ) ? AUTH_KEY : '' ) . ( defined( 'SECURE_AUTH_KEY' ) ? SECURE_AUTH_KEY : '' ) . 'ce-smtp', true );
			$raw = base64_decode( substr( $s, 4 ), true ); // phpcs:ignore
			if ( false === $raw || strlen( $raw ) <= 16 ) {
				return null;
			}
			$p = openssl_decrypt( substr( $raw, 16 ), 'aes-256-cbc', $key, OPENSSL_RAW_DATA, substr( $raw, 0, 16 ) );
			return false === $p ? null : $p;
		}
		return null;
	}
}

/**
 * The visitor's IP address. Forwarded headers are believed only when the request came from a proxy the owner listed.
 */
final class CE_Net {

	const HEADERS = [
		''                 => 'Automatic: the connection address, or Cloudflare’s header behind Cloudflare',
		'x-forwarded-for'  => 'X-Forwarded-For (most load balancers and reverse proxies)',
		'cf-connecting-ip' => 'CF-Connecting-IP (Cloudflare)',
		'x-real-ip'        => 'X-Real-IP (Nginx proxy_set_header)',
		'true-client-ip'   => 'True-Client-IP (Akamai, Cloudflare Enterprise)',
	];

	static function settings() {
		$o       = get_option( 'ce_forms_opt', [] );
		$o       = is_array( $o ) ? $o : [];
		$proxies = preg_split( '/[\s,]+/', (string) ( $o['proxies'] ?? '' ) );
		if ( defined( 'CE_TRUSTED_PROXIES' ) ) {
			$proxies = array_merge( $proxies, preg_split( '/[\s,]+/', (string) CE_TRUSTED_PROXIES ) );
		}
		$header = (string) ( $o['ip_header'] ?? '' );
		if ( defined( 'CE_IP_HEADER' ) ) {
			$header = strtolower( (string) CE_IP_HEADER );
		}
		return [
			'proxies' => array_values( array_filter( array_map( 'trim', (array) apply_filters( 'ce_trusted_proxies', $proxies ) ) ) ),
			'header'  => isset( self::HEADERS[ $header ] ) ? $header : '',
		];
	}

	/** Cloudflare's published addresses. A request from one of these was sent on by Cloudflare. */
	const CLOUDFLARE = [ '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22', '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32' ];

	/** The request really came through Cloudflare, so the headers it adds can be believed. */
	static function via_cloudflare( $server = null ) {
		$server = null === $server ? $_SERVER : $server; // phpcs:ignore
		if ( empty( $server['HTTP_CF_CONNECTING_IP'] ) ) {
			return false;
		}
		$remote = self::valid( $server['REMOTE_ADDR'] ?? '' );
		$s      = self::settings();
		return $remote && ( self::in_list( $remote, self::CLOUDFLARE ) || ( 'cf-connecting-ip' === $s['header'] && self::in_list( $remote, $s['proxies'] ) ) );
	}

	/** The proxy's address when every visitor would appear to share it, else ''. */
	static function looks_shared() {
		$remote = self::valid( $_SERVER['REMOTE_ADDR'] ?? '' ); // phpcs:ignore
		$behind = ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) || ! empty( $_SERVER['HTTP_X_REAL_IP'] ); // phpcs:ignore
		$local  = $remote && ! filter_var( $remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		return $behind && $local && self::client_ip() === $remote ? $remote : '';
	}

	static function client_ip( $server = null ) {
		$server = null === $server ? $_SERVER : $server; // phpcs:ignore
		$remote = self::valid( $server['REMOTE_ADDR'] ?? '' );
		$s      = self::settings();
		if ( $remote && ! $s['header'] && ! empty( $server['HTTP_CF_CONNECTING_IP'] ) && self::in_list( $remote, self::CLOUDFLARE ) ) {
			return self::valid( $server['HTTP_CF_CONNECTING_IP'] ) ?: $remote; // no setting needed: only Cloudflare can send from there
		}
		if ( ! $remote || ! $s['header'] || ! self::in_list( $remote, $s['proxies'] ) ) {
			return $remote;
		}
		$raw = (string) ( $server[ 'HTTP_' . strtoupper( str_replace( '-', '_', $s['header'] ) ) ] ?? '' );
		if ( '' === $raw ) {
			return $remote;
		}
		if ( 'x-forwarded-for' !== $s['header'] ) {
			return self::valid( trim( $raw ) ) ?: $remote;
		}
		// Walk from the right: each hop appends the address it saw. The first one we do not trust is the client.
		$hops = array_reverse( array_map( 'trim', explode( ',', $raw ) ) );
		foreach ( $hops as $h ) {
			$ip = self::valid( $h );
			if ( ! $ip ) {
				return $remote; // a malformed chain: do not guess
			}
			if ( ! self::in_list( $ip, $s['proxies'] ) ) {
				return $ip;
			}
		}
		return $remote;
	}

	static function valid( $ip ) {
		$ip = trim( (string) $ip );
		if ( preg_match( '/^\[([0-9a-f:.]+)\](?::\d+)?$/i', $ip, $m ) ) {
			$ip = $m[1]; // [IPv6] or [IPv6]:port
		} elseif ( preg_match( '/^(\d{1,3}(?:\.\d{1,3}){3}):\d+$/', $ip, $m ) ) {
			$ip = $m[1]; // IPv4:port
		}
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	static function in_list( $ip, $list ) {
		foreach ( $list as $cidr ) {
			if ( self::in_cidr( $ip, $cidr ) ) {
				return true;
			}
		}
		return false;
	}

	static function in_cidr( $ip, $cidr ) {
		$cidr = trim( (string) $cidr );
		if ( '' === $cidr ) {
			return false;
		}
		if ( false === strpos( $cidr, '/' ) ) {
			return inet_pton( $ip ) === @inet_pton( $cidr ); // phpcs:ignore
		}
		list( $net, $bits ) = explode( '/', $cidr, 2 );
		$a = @inet_pton( $ip );  // phpcs:ignore
		$b = @inet_pton( $net ); // phpcs:ignore
		if ( false === $a || false === $b || strlen( $a ) !== strlen( $b ) || ! ctype_digit( $bits ) ) {
			return false;
		}
		$bits = (int) $bits;
		if ( $bits > strlen( $a ) * 8 ) {
			return false;
		}
		$bytes = intdiv( $bits, 8 );
		if ( substr( $a, 0, $bytes ) !== substr( $b, 0, $bytes ) ) {
			return false;
		}
		$rem = $bits % 8;
		if ( 0 === $rem ) {
			return true;
		}
		$mask = chr( ( 0xff << ( 8 - $rem ) ) & 0xff );
		return ( $a[ $bytes ] & $mask ) === ( $b[ $bytes ] & $mask );
	}
}
