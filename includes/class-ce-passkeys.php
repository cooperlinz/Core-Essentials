<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Passkeys (WebAuthn): sign in with a fingerprint, face or device PIN instead of a password.
 *
 * People add passkeys on their profile (only within 15 minutes of signing in), and the sign-in page offers
 * "Sign in with a passkey" plus autofill where the browser supports it. A passkey proves possession of a private key
 * that never leaves the person's device and only works on this site, so it can't be phished or reused, and it stands
 * in for the emailed code as well.
 *
 * Server side, everything is checked here: single-use challenges that expire, the exact origin and relying party,
 * user presence, the signature over the authenticator data and the client data, and counters that catch cloned keys.
 * Supported keys: ES256 (P-256), EdDSA (Ed25519) and RS256, which covers platform and security-key passkeys.
 */
class CE_Passkeys {

	const META     = '_ce_passkeys';       // the person's passkeys
	const HANDLE   = '_ce_passkey_handle'; // their opaque WebAuthn user id
	const LOOKUP   = '_ce_passkey_cred';   // one row per credential id, as a keyed HMAC, to keep ids unique site-wide
	const HIX      = '_ce_passkey_hix';    // keyed HMAC of the handle, to find the person a passkey belongs to
	const TTL      = 300;
	const FRESH    = 900;                  // adding a passkey needs a sign-in within the last 15 minutes
	const MAX      = 20;

	/** Names for well-known passkey providers, by AAGUID. */
	const PROVIDERS = [
		'fbfc3007-154e-4ecc-8c0b-6e020557d7bd' => 'iCloud Keychain',
		'dd4ec289-e01d-41c9-bb89-70fa845d4bf2' => 'iCloud Keychain',
		'ea9b8d66-4d01-1d21-3ce4-b6b48cb575d4' => 'Google Password Manager',
		'adce0002-35bc-c60a-648b-0b25f1f05503' => 'Chrome on Mac',
		'08987058-cadc-4b81-b6e1-30de50dcbe96' => 'Windows Hello',
		'9ddd1817-af5a-4672-a2b9-3e3dd95000a9' => 'Windows Hello',
		'6028b017-b1d4-4c02-b4b3-afcdafc96bb2' => 'Windows Hello',
		'bada5566-a7aa-401f-bd96-45619a55120d' => '1Password',
		'd548826e-79b4-db40-a3d8-11116f7e8349' => 'Bitwarden',
		'531126d6-e717-415c-9320-3d9aa6981239' => 'Dashlane',
		'53414d53-554e-4700-0000-000000000000' => 'Samsung Pass',
	];

	static function enabled() {
		return ! empty( CE_Guard::o()['passkeys'] );
	}

	static function init() {
		if ( ! self::enabled() ) {
			return;
		}
		foreach ( [ 'ce_pk_auth_opts' => 'auth_options', 'ce_pk_auth' => 'auth_verify' ] as $a => $m ) {
			add_action( 'wp_ajax_nopriv_' . $a, [ __CLASS__, $m ] );
			add_action( 'wp_ajax_' . $a, [ __CLASS__, $m ] );
		}
		foreach ( [ 'ce_pk_reg_opts' => 'reg_options', 'ce_pk_reg' => 'reg_verify', 'ce_pk_del' => 'delete', 'ce_pk_rename' => 'rename' ] as $a => $m ) {
			add_action( 'wp_ajax_' . $a, [ __CLASS__, $m ] );
		}
		add_action( 'login_enqueue_scripts', [ __CLASS__, 'login_assets' ] );
		add_action( 'show_user_profile', [ __CLASS__, 'profile' ], 5 );
		add_action( 'edit_user_profile', [ __CLASS__, 'profile' ], 5 );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'admin_assets' ] );
	}

	/* --------------------------------------------------------------- basics */

	static function rp_id() {
		return (string) apply_filters( 'ce_passkey_rp_id', strtolower( (string) wp_parse_url( site_url(), PHP_URL_HOST ) ) );
	}

	/** Where sign-in happens, exactly as the browser reports it: scheme, host and any port. */
	static function origins() {
		$o = [];
		foreach ( [ site_url(), admin_url(), home_url() ] as $u ) {
			$p = wp_parse_url( $u );
			if ( ! empty( $p['scheme'] ) && ! empty( $p['host'] ) ) {
				$o[] = strtolower( $p['scheme'] . '://' . $p['host'] . ( ! empty( $p['port'] ) ? ':' . $p['port'] : '' ) );
			}
		}
		return array_values( array_unique( (array) apply_filters( 'ce_passkey_origins', $o ) ) );
	}

	static function b64u( $bin ) {
		return rtrim( strtr( base64_encode( $bin ), '+/', '-_' ), '=' ); // phpcs:ignore
	}

	static function unb64u( $s ) {
		$s = strtr( (string) $s, '-_', '+/' );
		$d = base64_decode( $s . str_repeat( '=', ( 4 - strlen( $s ) % 4 ) % 4 ), true ); // phpcs:ignore
		return false === $d ? '' : $d;
	}

	/**
	 * The person's passkeys. Stored as one sealed blob bound to their user id, so public keys can neither be read nor
	 * swapped or copied onto another account from the database.
	 */
	static function list_for( $uid ) {
		return CE_Vault::open_json( get_user_meta( $uid, self::META, true ), 'pk.list.' . (int) $uid );
	}

	private static function save_list( $uid, $list ) {
		update_user_meta( $uid, self::META, CE_Vault::seal_json( array_values( $list ), 'pk.list.' . (int) $uid ) );
	}

	static function handle( $uid, $create = false ) {
		$raw = get_user_meta( $uid, self::HANDLE, true );
		$h   = (string) CE_Vault::open( $raw, 'pk.handle.' . (int) $uid );
		if ( '' === $h && $create ) {
			$h = self::b64u( random_bytes( 32 ) );
			self::save_handle( $uid, $h );
		}
		return $h;
	}

	private static function save_handle( $uid, $h ) {
		update_user_meta( $uid, self::HANDLE, CE_Vault::seal( $h, 'pk.handle.' . (int) $uid ) );
		update_user_meta( $uid, self::HIX, CE_Vault::index( $h, 'pk.handle' ) );
	}

	/** Lookup values for a credential id: keyed HMACs under every readable key, and the plain hash 1.12.0 stored. */
	private static function cred_ix( $id ) {
		return array_merge( CE_Vault::indexes( $id, 'pk.cred' ), [ hash( 'sha256', $id ) ] );
	}

	private static function user_by_cred( $id ) {
		$u = get_users( [ 'meta_query' => [ [ 'key' => self::LOOKUP, 'value' => self::cred_ix( $id ), 'compare' => 'IN' ] ], 'number' => 1, 'fields' => 'ID' ] ); // phpcs:ignore
		return $u ? (int) $u[0] : 0;
	}

	private static function user_by_handle( $h ) {
		$u = get_users( [ 'meta_query' => [ [ 'key' => self::HIX, 'value' => CE_Vault::indexes( $h, 'pk.handle' ), 'compare' => 'IN' ] ], 'number' => 1, 'fields' => 'ID' ] ); // phpcs:ignore
		if ( ! $u ) { // not sealed yet (1.12.0)
			$u = get_users( [ 'meta_key' => self::HANDLE, 'meta_value' => $h, 'number' => 1, 'fields' => 'ID' ] ); // phpcs:ignore
		}
		return $u ? (int) $u[0] : 0;
	}

	/** Seal one person's passkeys with the current key (CE_Vault's background job). Leaves data it can't open alone. */
	static function reseal( $uid ) {
		$raw = get_user_meta( $uid, self::META, true );
		if ( CE_Vault::sealed( $raw ) && null === CE_Vault::open( $raw, 'pk.list.' . (int) $uid ) ) {
			return false;
		}
		$hraw = get_user_meta( $uid, self::HANDLE, true );
		if ( CE_Vault::sealed( $hraw ) && null === CE_Vault::open( $hraw, 'pk.handle.' . (int) $uid ) ) {
			return false;
		}
		$list = self::list_for( $uid );
		if ( '' !== $raw ) {
			self::save_list( $uid, $list );
		}
		delete_user_meta( $uid, self::LOOKUP );
		foreach ( $list as $p ) {
			add_user_meta( $uid, self::LOOKUP, CE_Vault::index( (string) $p['id'], 'pk.cred' ) );
		}
		$h = self::handle( $uid );
		if ( '' !== $h ) {
			self::save_handle( $uid, $h );
		}
		return true;
	}

	private static function challenge( $kind, $uid = 0 ) {
		$c   = random_bytes( 32 );
		$ref = self::b64u( random_bytes( 18 ) );
		set_transient( 'ce_pk_' . hash( 'sha256', $ref ), CE_Vault::seal_json( [ 'c' => self::b64u( $c ), 'kind' => $kind, 'uid' => (int) $uid ], 'pk.challenge.' . $ref ), self::TTL );
		return [ $c, $ref ];
	}

	/** Each challenge works once. */
	private static function take( $ref, $kind ) {
		$k = 'ce_pk_' . hash( 'sha256', (string) $ref );
		$v = CE_Vault::open_json( get_transient( $k ), 'pk.challenge.' . $ref, null );
		delete_transient( $k );
		return ( is_array( $v ) && $kind === ( $v['kind'] ?? '' ) ) ? $v : null;
	}

	private static function fail( $msg, $code = 400 ) {
		wp_send_json_error( [ 'message' => $msg ], $code );
	}

	private static function client_data( $raw, $type, $challenge ) {
		$cd = json_decode( $raw, true );
		if ( ! is_array( $cd ) || ( $cd['type'] ?? '' ) !== $type ) {
			return 'The passkey response was not the kind expected.';
		}
		if ( ! hash_equals( (string) $challenge, (string) ( $cd['challenge'] ?? '' ) ) ) {
			return 'That passkey request expired. Try again.';
		}
		// Web origins compare case-insensitively; an Android app's origin (android:apk-key-hash:<base64url>) is exact.
		$origin = (string) ( $cd['origin'] ?? '' );
		if ( preg_match( '#^https?://#i', $origin ) ) {
			$origin = strtolower( $origin );
		}
		if ( ! in_array( $origin, self::origins(), true ) ) {
			return 'That passkey request came from a different website.';
		}
		if ( ! empty( $cd['crossOrigin'] ) ) {
			return 'Passkeys can’t be used from inside another website.';
		}
		return '';
	}

	/** rpIdHash, flags, counter; plus the attested credential when $attested. */
	private static function auth_data( $ad, $attested = false ) {
		if ( strlen( $ad ) < 37 || ! hash_equals( hash( 'sha256', self::rp_id(), true ), substr( $ad, 0, 32 ) ) ) {
			return null;
		}
		$flags = ord( $ad[32] );
		$out   = [ 'up' => (bool) ( $flags & 0x01 ), 'uv' => (bool) ( $flags & 0x04 ), 'be' => (bool) ( $flags & 0x08 ), 'bs' => (bool) ( $flags & 0x10 ), 'count' => unpack( 'N', substr( $ad, 33, 4 ) )[1] ];
		if ( $attested ) {
			if ( ! ( $flags & 0x40 ) || strlen( $ad ) < 55 ) {
				return null;
			}
			$len          = unpack( 'n', substr( $ad, 53, 2 ) )[1];
			$out['aaguid'] = vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( substr( $ad, 37, 16 ) ), 4 ) );
			$out['id']    = substr( $ad, 55, $len );
			$off          = 55 + $len;
			$out['key']   = CE_CBOR::decode( $ad, $off );
			if ( strlen( $out['id'] ) !== $len || ! is_array( $out['key'] ) ) {
				return null;
			}
		}
		return $out;
	}

	/* ---------------------------------------------------------- sign in */

	/** Options for navigator.credentials.get(): [ ref, publicKey ], or WP_Error when asked too often. */
	static function auth_request() {
		if ( CE_Throttle::hit( CE_Throttle::key( 'pk_opts', class_exists( 'CE_Net' ) ? CE_Net::client_ip() : '' ), 900 ) > 60 ) {
			return new WP_Error( 'ce_pk_many', 'Too many passkey requests. Try again in a few minutes.', [ 'status' => 429 ] );
		}
		list( $c, $ref ) = self::challenge( 'auth' );
		return [
			'ref'       => $ref,
			'publicKey' => [ 'challenge' => self::b64u( $c ), 'rpId' => self::rp_id(), 'timeout' => 120000, 'userVerification' => 'required', 'allowCredentials' => [] ],
		];
	}

	static function auth_options() {
		$r = self::auth_request();
		if ( is_wp_error( $r ) ) {
			self::fail( $r->get_error_message(), 429 );
		}
		wp_send_json_success( $r );
	}

	/**
	 * Check a passkey sign-in. $in: ref, id, clientDataJSON, authenticatorData, signature, userHandle (base64url).
	 * Returns the WP_User, or WP_Error. Signs nobody in: the caller does (a cookie here, a token in an app).
	 */
	static function assertion( array $in ) {
		$ip  = class_exists( 'CE_Net' ) ? CE_Net::client_ip() : '';
		$key = CE_Throttle::key( 'pk_fail', $ip );
		if ( CE_Throttle::get( $key ) >= 20 ) {
			return new WP_Error( 'ce_pk_many', 'Too many failed passkey sign-ins from your connection. Try again later.', [ 'status' => 429 ] );
		}
		$bad = function ( $msg ) use ( $key ) {
			CE_Throttle::hit( $key, 900 );
			return new WP_Error( 'ce_pk_bad', $msg, [ 'status' => 400 ] );
		};
		$v  = function ( $k ) use ( $in ) {
			return isset( $in[ $k ] ) && is_scalar( $in[ $k ] ) ? (string) $in[ $k ] : '';
		};
		$ch = self::take( $v( 'ref' ), 'auth' );
		if ( ! $ch ) {
			return $bad( 'That passkey request expired. Try again.' );
		}
		$cdj = self::unb64u( $v( 'clientDataJSON' ) );
		$ad  = self::unb64u( $v( 'authenticatorData' ) );
		$sig = self::unb64u( $v( 'signature' ) );
		$id  = $v( 'id' );
		if ( '' === $cdj || '' === $ad || '' === $sig || '' === $id ) {
			return $bad( 'The passkey response was incomplete.' );
		}
		$err = self::client_data( $cdj, 'webauthn.get', $ch['c'] );
		if ( $err ) {
			return $bad( $err );
		}
		// Who: by the user handle the passkey carries, else by the credential id.
		$uid    = 0;
		$handle = $v( 'userHandle' );
		if ( '' !== $handle ) {
			$uid = self::user_by_handle( self::b64u( self::unb64u( $handle ) ) );
		}
		if ( ! $uid ) {
			$uid = self::user_by_cred( self::b64u( self::unb64u( $id ) ) );
		}
		$list = $uid ? self::list_for( $uid ) : [];
		$i    = null;
		foreach ( $list as $n => $p ) {
			if ( hash_equals( (string) $p['id'], self::b64u( self::unb64u( $id ) ) ) ) {
				$i = $n;
				break;
			}
		}
		if ( null === $i ) {
			return $bad( 'This passkey isn’t registered on this site. Sign in with your password, then add it on your profile.' );
		}
		$pk = $list[ $i ];
		$a  = self::auth_data( $ad );
		if ( ! $a || ! $a['up'] ) {
			return $bad( 'The passkey didn’t confirm you were there. Try again.' );
		}
		// A passkey replaces the password, so the device must have checked it's you (fingerprint, face or PIN):
		// someone holding a lost security key can't sign in with it.
		if ( ! $a['uv'] ) {
			return $bad( 'Your device didn’t check it was you (fingerprint, face or PIN). Set a PIN on your security key, or use another passkey.' );
		}
		if ( ! self::verify_sig( $pk, $ad . hash( 'sha256', $cdj, true ), $sig ) ) {
			return $bad( 'That passkey couldn’t be verified.' );
		}
		// A counter that goes backwards means a copied key. Synced passkeys always report 0.
		if ( $a['count'] > 0 || (int) $pk['count'] > 0 ) {
			if ( $a['count'] <= (int) $pk['count'] ) {
				return $bad( 'This passkey looks like a copy and was refused. Remove it from your profile and add it again.' );
			}
		}
		$user = get_userdata( $uid );
		if ( ! $user || ( is_multisite() && is_user_spammy( $user ) ) ) {
			return $bad( 'This account can’t sign in.' );
		}
		// WordPress asks this on every password sign-in: it is how other plugins hold back accounts that are suspended,
		// waiting for approval or not confirmed yet. A passkey must not be a way around them.
		$may = apply_filters( 'wp_authenticate_user', $user, '' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own hook
		if ( is_wp_error( $may ) ) {
			return $bad( wp_strip_all_tags( $may->get_error_message() ) ?: 'This account can’t sign in.' );
		}
		$list[ $i ]['count'] = $a['count'];
		$list[ $i ]['used']  = time();
		self::save_list( $uid, $list );
		do_action( 'wp_login', $user->user_login, $user ); // phpcs:ignore
		return $user;
	}

	static function auth_verify() {
		$in = [];
		foreach ( [ 'ref', 'id', 'clientDataJSON', 'authenticatorData', 'signature', 'userHandle' ] as $k ) {
			$in[ $k ] = isset( $_POST[ $k ] ) && is_scalar( $_POST[ $k ] ) ? (string) wp_unslash( $_POST[ $k ] ) : ''; // phpcs:ignore
		}
		$user = self::assertion( $in );
		if ( is_wp_error( $user ) ) {
			self::fail( $user->get_error_message(), (int) ( $user->get_error_data()['status'] ?? 400 ) );
		}
		$remember = ! empty( $_POST['remember'] ); // phpcs:ignore
		wp_set_auth_cookie( $user->ID, $remember, is_ssl() );
		wp_set_current_user( $user->ID );
		$req = isset( $_POST['redirect_to'] ) ? (string) wp_unslash( $_POST['redirect_to'] ) : ''; // phpcs:ignore
		$to  = apply_filters( 'login_redirect', $req ? $req : admin_url(), $req, $user ); // phpcs:ignore
		wp_send_json_success( [ 'redirect' => wp_validate_redirect( $to, admin_url() ) ] );
	}

	private static function verify_sig( $pk, $data, $sig ) {
		if ( -8 === (int) $pk['alg'] ) {
			return function_exists( 'sodium_crypto_sign_verify_detached' ) && 64 === strlen( $sig ) && sodium_crypto_sign_verify_detached( $sig, $data, self::unb64u( $pk['key'] ) );
		}
		$pem = (string) $pk['key'];
		return 1 === openssl_verify( $data, $sig, $pem, OPENSSL_ALGO_SHA256 );
	}

	/* --------------------------------------------------------- add a passkey */

	private static function check_owner() {
		check_ajax_referer( 'ce_pk', 'nonce' );
		if ( ! is_user_logged_in() ) {
			self::fail( 'Sign in first.', 403 );
		}
	}

	/** Adding a passkey needs a recent sign-in, so an unattended session can't add one. */
	private static function fresh() {
		$t = wp_get_session_token();
		$s = $t ? WP_Session_Tokens::get_instance( get_current_user_id() )->get( $t ) : null;
		return is_array( $s ) && ! empty( $s['login'] ) && (int) $s['login'] > time() - self::FRESH;
	}

	/**
	 * Options for navigator.credentials.create() for $uid: [ ref, publicKey ], or WP_Error. The caller checks the person
	 * signed in recently (fresh() for a browser; a just-issued token for an app).
	 */
	static function reg_request( $uid ) {
		$u = get_userdata( (int) $uid );
		if ( ! $u ) {
			return new WP_Error( 'ce_pk_user', 'Sign in first.', [ 'status' => 403 ] );
		}
		if ( count( self::list_for( $uid ) ) >= self::MAX ) {
			return new WP_Error( 'ce_pk_max', 'You have the most passkeys one account can have. Remove one first.', [ 'status' => 400 ] );
		}
		list( $c, $ref ) = self::challenge( 'reg', $uid );
		return [
			'ref'       => $ref,
			'publicKey' => [
				'challenge'              => self::b64u( $c ),
				'rp'                     => [ 'name' => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ?: self::rp_id(), 'id' => self::rp_id() ],
				'user'                   => [ 'id' => self::handle( $uid, true ), 'name' => $u->user_login, 'displayName' => $u->display_name ?: $u->user_login ],
				'pubKeyCredParams'       => [ [ 'type' => 'public-key', 'alg' => -7 ], [ 'type' => 'public-key', 'alg' => -8 ], [ 'type' => 'public-key', 'alg' => -257 ] ],
				'timeout'                => 120000,
				'attestation'            => 'none',
				'authenticatorSelection' => [ 'residentKey' => 'required', 'requireResidentKey' => true, 'userVerification' => 'required' ],
				'excludeCredentials'     => array_map( function ( $p ) {
					return [ 'type' => 'public-key', 'id' => $p['id'] ];
				}, self::list_for( $uid ) ),
			],
		];
	}

	static function reg_options() {
		self::check_owner();
		if ( ! self::fresh() ) {
			wp_send_json_error( [ 'message' => 'For your security, sign in again before adding a passkey.', 'reauth' => wp_login_url( admin_url( 'profile.php#ce-passkeys' ), true ) ], 403 );
		}
		$r = self::reg_request( get_current_user_id() );
		if ( is_wp_error( $r ) ) {
			self::fail( $r->get_error_message() );
		}
		wp_send_json_success( $r );
	}

	/** Save a new passkey for $uid. $in: ref, id, clientDataJSON, attestationObject, name. Returns the saved name or WP_Error. */
	static function register_key( $uid, array $in ) {
		$uid = (int) $uid;
		$v   = function ( $k ) use ( $in ) {
			return isset( $in[ $k ] ) && is_scalar( $in[ $k ] ) ? (string) $in[ $k ] : '';
		};
		$no  = function ( $msg ) {
			return new WP_Error( 'ce_pk_reg', $msg, [ 'status' => 400 ] );
		};
		$ch  = self::take( $v( 'ref' ), 'reg' );
		if ( ! $ch || (int) $ch['uid'] !== $uid ) {
			return $no( 'That request expired. Try again.' );
		}
		$cdj = self::unb64u( $v( 'clientDataJSON' ) );
		$err = self::client_data( $cdj, 'webauthn.create', $ch['c'] );
		if ( $err ) {
			return $no( $err );
		}
		$off = 0;
		$att = CE_CBOR::decode( self::unb64u( $v( 'attestationObject' ) ), $off );
		if ( ! is_array( $att ) || ! isset( $att['authData'] ) || ! is_string( $att['authData'] ) ) {
			return $no( 'The passkey response couldn’t be read.' );
		}
		$a = self::auth_data( $att['authData'], true );
		if ( ! $a || ! $a['up'] ) {
			return $no( 'The passkey response couldn’t be checked.' );
		}
		if ( ! $a['uv'] ) {
			return $no( 'Your device didn’t check it was you (fingerprint, face or PIN), so this passkey couldn’t sign you in. Set a PIN on your security key and try again.' );
		}
		if ( ! hash_equals( $a['id'], self::unb64u( $v( 'id' ) ) ) ) {
			return $no( 'The passkey response didn’t match.' );
		}
		$key = self::cose( $a['key'] );
		if ( ! $key ) {
			return $no( 'This kind of passkey isn’t supported yet.' );
		}
		$id = self::b64u( $a['id'] );
		if ( self::user_by_cred( $id ) ) {
			return $no( 'This passkey is already added to an account here.' );
		}
		$name   = sanitize_text_field( $v( 'name' ) );
		$name   = $name ?: ( self::PROVIDERS[ $a['aaguid'] ] ?? 'Passkey' );
		$list   = self::list_for( $uid );
		$list[] = [
			'id'      => $id,
			'key'     => $key['key'],
			'alg'     => $key['alg'],
			'count'   => $a['count'],
			'name'    => mb_substr( $name, 0, 60 ),
			'aaguid'  => $a['aaguid'],
			'synced'  => $a['be'],
			'created' => time(),
			'used'    => 0,
		];
		self::save_list( $uid, $list );
		add_user_meta( $uid, self::LOOKUP, CE_Vault::index( $id, 'pk.cred' ) );
		return mb_substr( $name, 0, 60 );
	}

	static function reg_verify() {
		self::check_owner();
		$in = [];
		foreach ( [ 'ref', 'id', 'clientDataJSON', 'attestationObject', 'name' ] as $k ) {
			$in[ $k ] = isset( $_POST[ $k ] ) && is_scalar( $_POST[ $k ] ) ? (string) wp_unslash( $_POST[ $k ] ) : ''; // phpcs:ignore
		}
		$r = self::register_key( get_current_user_id(), $in );
		if ( is_wp_error( $r ) ) {
			self::fail( $r->get_error_message() );
		}
		wp_send_json_success( [ 'message' => 'Passkey added. Next time, choose “Sign in with a passkey”.' ] );
	}

	/** The person's passkeys, without keys: id, name, created, used, synced. */
	static function summary( $uid ) {
		return array_map( function ( $p ) {
			return [ 'id' => $p['id'], 'name' => $p['name'], 'created' => (int) $p['created'], 'used' => (int) $p['used'], 'synced' => ! empty( $p['synced'] ) ];
		}, self::list_for( (int) $uid ) );
	}

	/** Remove one of $uid's passkeys by id. */
	static function remove_key( $uid, $id ) {
		$before = self::list_for( (int) $uid );
		$list   = array_values( array_filter( $before, function ( $p ) use ( $id ) {
			return ! hash_equals( (string) $p['id'], (string) $id );
		} ) );
		if ( count( $list ) === count( $before ) ) {
			return false;
		}
		self::save_list( (int) $uid, $list );
		foreach ( self::cred_ix( (string) $id ) as $ix ) {
			delete_user_meta( (int) $uid, self::LOOKUP, $ix );
		}
		return true;
	}

	/** COSE public key → what openssl (PEM) or sodium (raw Ed25519) can verify with. */
	static function cose( $k ) {
		$kty = $k[1] ?? null;
		$alg = $k[3] ?? null;
		if ( 2 === $kty && -7 === $alg && 1 === ( $k[-1] ?? null ) && 32 === strlen( (string) ( $k[-2] ?? '' ) ) && 32 === strlen( (string) ( $k[-3] ?? '' ) ) ) {
			$der = hex2bin( '3059301306072a8648ce3d020106082a8648ce3d030107034200' ) . "\x04" . $k[-2] . $k[-3];
			return openssl_pkey_get_public( self::pem( $der ) ) ? [ 'alg' => -7, 'key' => self::pem( $der ) ] : null;
		}
		if ( 1 === $kty && -8 === $alg && 6 === ( $k[-1] ?? null ) && 32 === strlen( (string) ( $k[-2] ?? '' ) ) ) {
			return [ 'alg' => -8, 'key' => self::b64u( $k[-2] ) ];
		}
		if ( 3 === $kty && -257 === $alg && strlen( (string) ( $k[-1] ?? '' ) ) >= 256 && '' !== (string) ( $k[-2] ?? '' ) ) {
			$int = function ( $b ) {
				$b = ltrim( $b, "\x00" );
				$b = ( ord( $b[0] ) & 0x80 ) ? "\x00" . $b : $b;
				return "\x02" . self::der_len( strlen( $b ) ) . $b;
			};
			$seq = function ( $b ) {
				return "\x30" . self::der_len( strlen( $b ) ) . $b;
			};
			$rsa = $seq( $int( $k[-1] ) . $int( $k[-2] ) );
			$der = $seq( $seq( hex2bin( '06092a864886f70d0101010500' ) ) . "\x03" . self::der_len( strlen( $rsa ) + 1 ) . "\x00" . $rsa );
			return openssl_pkey_get_public( self::pem( $der ) ) ? [ 'alg' => -257, 'key' => self::pem( $der ) ] : null;
		}
		return null;
	}

	private static function der_len( $n ) {
		if ( $n < 128 ) {
			return chr( $n );
		}
		$b = ltrim( pack( 'N', $n ), "\x00" );
		return chr( 0x80 | strlen( $b ) ) . $b;
	}

	private static function pem( $der ) {
		return "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( $der ), 64, "\n" ) . "-----END PUBLIC KEY-----\n"; // phpcs:ignore
	}

	/* ------------------------------------------------------- manage passkeys */

	private static function target() {
		$uid = isset( $_POST['user'] ) ? absint( $_POST['user'] ) : get_current_user_id(); // phpcs:ignore
		if ( ! current_user_can( 'edit_user', $uid ) ) {
			self::fail( 'You can’t change this account’s passkeys.', 403 );
		}
		return $uid;
	}

	static function delete() {
		self::check_owner();
		$uid  = self::target();
		$id   = sanitize_text_field( wp_unslash( $_POST['id'] ?? '' ) ); // phpcs:ignore
		$list = array_values( array_filter( self::list_for( $uid ), function ( $p ) use ( $id ) {
			return ! hash_equals( (string) $p['id'], $id );
		} ) );
		self::save_list( $uid, $list );
		foreach ( self::cred_ix( $id ) as $ix ) {
			delete_user_meta( $uid, self::LOOKUP, $ix );
		}
		wp_send_json_success( [ 'message' => 'Passkey removed.' ] );
	}

	static function rename() {
		self::check_owner();
		$uid  = self::target();
		$id   = sanitize_text_field( wp_unslash( $_POST['id'] ?? '' ) ); // phpcs:ignore
		$name = mb_substr( sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ), 0, 60 ); // phpcs:ignore
		$list = self::list_for( $uid );
		foreach ( $list as &$p ) {
			if ( hash_equals( (string) $p['id'], $id ) && '' !== $name ) {
				$p['name'] = $name;
			}
		}
		unset( $p );
		self::save_list( $uid, $list );
		wp_send_json_success( [ 'message' => 'Renamed.' ] );
	}

	/* -------------------------------------------------------------- screens */

	static function login_assets() {
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( $_REQUEST['action'] ) : 'login'; // phpcs:ignore
		if ( ! in_array( $action, [ 'login', '' ], true ) ) {
			return;
		}
		wp_enqueue_script( 'ce-passkey-login', CE::asset( 'js/passkey-login.js' ), [], CE_VERSION, true );
		wp_add_inline_script( 'ce-passkey-login', 'window.CE_PK=' . wp_json_encode( [
			'ajax' => admin_url( 'admin-ajax.php' ),
			'icon' => CE::icon( 'fingerprint' ),
		] ) . ';', 'before' );
	}

	static function admin_assets( $hook ) {
		if ( ! in_array( $hook, [ 'profile.php', 'user-edit.php' ], true ) ) {
			return;
		}
		wp_enqueue_script( 'ce-passkeys', CE::asset( 'js/passkeys.js' ), [], CE_VERSION, true );
		wp_add_inline_script( 'ce-passkeys', 'window.CE_PKA=' . wp_json_encode( [ 'ajax' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( 'ce_pk' ) ] ) . ';', 'before' );
	}

	static function profile( $user ) {
		if ( ! current_user_can( 'edit_user', $user->ID ) ) {
			return;
		}
		$own  = get_current_user_id() === (int) $user->ID;
		$list = self::list_for( $user->ID );
		$date = function ( $t ) {
			return $t ? esc_html( wp_date( get_option( 'date_format' ), (int) $t ) ) : '—';
		};
		echo '<div id="ce-passkeys" class="ce-pk" data-user="' . (int) $user->ID . '">';
		echo '<h2>Passkeys</h2>';
		echo '<p class="description" style="max-width:640px">' . ( $own
			? 'Sign in with your fingerprint, face or device PIN instead of a password. Passkeys only work on this site and also replace the emailed sign-in code.'
			: 'Passkeys this person added. You can remove one if a device was lost or stolen.' ) . '</p>';
		echo '<table class="widefat striped ce-pk-table" style="max-width:820px;margin-top:12px"><thead><tr><th>Name</th><th>Added</th><th>Last used</th><th><span class="screen-reader-text">Actions</span></th></tr></thead><tbody>';
		if ( ! $list ) {
			echo '<tr class="ce-pk-none"><td colspan="4">' . ( $own ? 'No passkeys yet.' : 'No passkeys.' ) . '</td></tr>';
		}
		foreach ( $list as $p ) {
			echo '<tr data-id="' . esc_attr( $p['id'] ) . '"><td><strong class="ce-pk-name">' . esc_html( $p['name'] ) . '</strong>' . ( ! empty( $p['synced'] ) ? ' <span class="description">· synced</span>' : '' ) . '</td><td>' . $date( $p['created'] ) . '</td><td>' . $date( $p['used'] ) . '</td><td style="text-align:right;white-space:nowrap">'; // phpcs:ignore
			if ( $own ) {
				echo '<button type="button" class="button-link ce-pk-rename">Rename</button> &nbsp; ';
			}
			echo '<button type="button" class="button-link button-link-delete ce-pk-del">Remove</button></td></tr>';
		}
		echo '</tbody></table>';
		if ( $own ) {
			echo '<p style="margin-top:14px"><button type="button" class="button button-secondary ce-pk-add" hidden>' . CE::icon( 'fingerprint' ) . ' Add a passkey</button> <span class="ce-pk-status description" role="status" aria-live="polite"></span></p>'; // phpcs:ignore
			echo '<p class="description ce-pk-unsupported" hidden>This browser can’t create passkeys here. Passkeys need a secure (https) address and an up-to-date browser.</p>';
		}
		echo '</div>';
	}
}

/** A small CBOR reader: enough for WebAuthn attestation objects and COSE keys (RFC 8949, definite lengths). */
final class CE_CBOR {

	/** @return mixed|null the value at $off, advancing $off past it; null when malformed. */
	static function decode( $b, &$off ) {
		try {
			return self::item( (string) $b, $off, 0 );
		} catch ( \Exception $e ) {
			return null;
		}
	}

	private static function need( $b, $off, $n ) {
		if ( $off + $n > strlen( $b ) ) {
			throw new \Exception( 'short' );
		}
	}

	private static function uint( $b, &$off, $info ) {
		if ( $info < 24 ) {
			return $info;
		}
		$n = [ 24 => 1, 25 => 2, 26 => 4, 27 => 8 ][ $info ] ?? 0;
		if ( ! $n ) {
			throw new \Exception( 'length' ); // indefinite lengths are not used by WebAuthn
		}
		self::need( $b, $off, $n );
		$v = 0;
		for ( $i = 0; $i < $n; $i++ ) {
			$v = $v * 256 + ord( $b[ $off + $i ] );
		}
		$off += $n;
		return $v;
	}

	private static function item( $b, &$off, $depth ) {
		if ( $depth > 16 ) {
			throw new \Exception( 'deep' );
		}
		self::need( $b, $off, 1 );
		$ib    = ord( $b[ $off++ ] );
		$major = $ib >> 5;
		$info  = $ib & 0x1f;
		switch ( $major ) {
			case 0:
				return self::uint( $b, $off, $info );
			case 1:
				return -1 - self::uint( $b, $off, $info );
			case 2:
			case 3:
				$n = self::uint( $b, $off, $info );
				self::need( $b, $off, $n );
				$s    = substr( $b, $off, $n );
				$off += $n;
				return $s;
			case 4:
				$n = self::uint( $b, $off, $info );
				if ( $n > 1024 ) {
					throw new \Exception( 'big' );
				}
				$a = [];
				for ( $i = 0; $i < $n; $i++ ) {
					$a[] = self::item( $b, $off, $depth + 1 );
				}
				return $a;
			case 5:
				$n = self::uint( $b, $off, $info );
				if ( $n > 1024 ) {
					throw new \Exception( 'big' );
				}
				$m = [];
				for ( $i = 0; $i < $n; $i++ ) {
					$k = self::item( $b, $off, $depth + 1 );
					if ( ! is_int( $k ) && ! is_string( $k ) ) {
						throw new \Exception( 'key' );
					}
					$m[ $k ] = self::item( $b, $off, $depth + 1 );
				}
				return $m;
			case 6:
				self::uint( $b, $off, $info ); // a tag: read the value it wraps
				return self::item( $b, $off, $depth + 1 );
			case 7:
				if ( 20 === $info ) {
					return false;
				}
				if ( 21 === $info ) {
					return true;
				}
				if ( 22 === $info || 23 === $info ) {
					return null;
				}
				$n = [ 25 => 2, 26 => 4, 27 => 8 ][ $info ] ?? 0;
				self::need( $b, $off, $n );
				$off += $n; // floats are not used in WebAuthn; skip them
				return 0;
		}
		throw new \Exception( 'type' );
	}
}
