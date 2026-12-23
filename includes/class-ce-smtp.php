<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CE_SMTP {

	static function defaults() {
		return [ 'enabled' => 0, 'host' => '', 'port' => 587, 'enc' => 'tls', 'auth' => 1, 'user' => '', 'pass' => '', 'from_email' => '', 'from_name' => '', 'force_from' => 1, 'return_path' => 1, 'log' => 1, 'log_days' => 30, 'mailer' => 'smtp', 'api_key' => '', 'api_id' => '', 'api_domain' => '', 'api_region' => '', 'api_stream' => '' ];
	}

	/** Settings, with the username opened (it is sealed at rest; the password stays sealed until password()). */
	static function o() {
		$o         = CE::opt( 'smtp', self::defaults() );
		$o['user'] = (string) CE_Vault::open( (string) $o['user'], 'smtp.user' );
		return $o;
	}

	const CTX = 'ce_smtp.pass';

	/** @deprecated 1.9.0 Kept for callers of the old API; storage now uses CE_Crypto. */
	static function key() {
		return hash( 'sha256', ( defined( 'AUTH_KEY' ) ? AUTH_KEY : '' ) . ( defined( 'SECURE_AUTH_KEY' ) ? SECURE_AUTH_KEY : '' ) . 'ce-smtp', true );
	}

	/** @return string|WP_Error Authenticated ciphertext. There is no unencrypted fallback. */
	static function encrypt( $s ) {
		return CE_Crypto::encrypt( (string) $s, self::CTX );
	}

	/** The stored password, or '' if it cannot be authenticated (for example after the wp-config.php keys changed). */
	static function decrypt( $s ) {
		$p = CE_Crypto::decrypt( (string) $s, self::CTX );
		return null === $p ? '' : $p;
	}

	/** Whether a password is stored but cannot be read back. */
	static function password_broken() {
		$s = (string) self::o()['pass'];
		return '' !== $s && ! defined( 'CE_SMTP_PASS' ) && null === CE_Crypto::decrypt( $s, self::CTX );
	}

	/**
	 * Re-encrypt a password stored by 1.8.2 or earlier ("enc:" AES-CBC without authentication, or "b64:" plain
	 * Base64). The plaintext only exists in memory. If authenticated encryption is unavailable the old value is kept
	 * (so mail keeps working) and administrators are told to move the password to CE_SMTP_PASS.
	 * @return string migrated|kept|none|unreadable
	 */
	static function migrate_password() {
		$o = get_option( 'ce_smtp' );
		if ( ! is_array( $o ) || empty( $o['pass'] ) || ! CE_Crypto::is_legacy( $o['pass'] ) ) {
			return 'none';
		}
		$plain = CE_Crypto::decrypt_legacy( $o['pass'] );
		if ( null === $plain || '' === $plain ) {
			return 'unreadable';
		}
		$enc = CE_Crypto::encrypt( $plain, self::CTX );
		unset( $plain );
		if ( is_wp_error( $enc ) ) {
			return 'kept';
		}
		$o['pass'] = $enc;
		update_option( 'ce_smtp', $o, false );
		return 'migrated';
	}

	static function password() {
		return defined( 'CE_SMTP_PASS' ) ? (string) CE_SMTP_PASS : self::decrypt( self::o()['pass'] );
	}

	static function init() {
		add_action( 'phpmailer_init', [ __CLASS__, 'configure' ], 99 );
		add_filter( 'pre_wp_mail', [ 'CE_Mailer', 'install' ], PHP_INT_MAX ); // a connector's API: make sure WordPress uses our PHPMailer
		add_filter( 'wp_mail_from', function ( $e ) {
			$o = self::o();
			return ( $o['enabled'] && $o['force_from'] && is_email( $o['from_email'] ) ) ? $o['from_email'] : $e;
		}, 99 );
		add_filter( 'wp_mail_from_name', function ( $n ) {
			$o = self::o();
			return ( $o['enabled'] && $o['force_from'] && $o['from_name'] ) ? $o['from_name'] : $n;
		}, 99 );
		add_action( 'wp_mail_succeeded', [ __CLASS__, 'log_ok' ] );
		add_action( 'wp_mail_failed', [ __CLASS__, 'log_fail' ] );
		add_action( 'wp_ajax_ce_smtp_test', [ __CLASS__, 'ajax_test' ] );
		add_action( 'admin_post_ce_mail_clear', [ __CLASS__, 'clear_log' ] );
		add_action( 'ce_mail_log_purge', [ __CLASS__, 'purge_log' ] );
		add_action( 'admin_notices', [ __CLASS__, 'notices' ] );
	}

	/** Problems with the stored password, shown to people who manage SMTP. */
	static function notices() {
		if ( ! current_user_can( 'ce_smtp' ) || defined( 'CE_SMTP_PASS' ) ) {
			return;
		}
		$o    = self::o();
		$link = '<a href="' . esc_url( CE::url( 'ce-smtp' ) ) . '">Email Connector</a>';
		if ( CE_Crypto::is_legacy( $o['pass'] ) ) {
			if ( 'migrated' === self::migrate_password() ) {
				return;
			}
			echo '<div class="notice notice-error"><p><strong>Core Essentials:</strong> the SMTP password is stored with old, weak protection and could not be re-encrypted: ' . esc_html( CE_Crypto::unavailable_reason() ) . ' Define <code>CE_SMTP_PASS</code> in wp-config.php, then clear the password in ' . $link . '.</p></div>'; // phpcs:ignore
		} elseif ( self::password_broken() ) {
			echo '<div class="notice notice-error"><p><strong>Core Essentials:</strong> the saved SMTP password can no longer be decrypted (the security keys in wp-config.php may have changed). Enter it again in ' . $link . '.</p></div>'; // phpcs:ignore
		}
	}

	static function configure( $m ) {
		$o = self::o();
		if ( ! $o['enabled'] || ! CE_Mailer::ready( $o ) ) {
			return;
		}
		if ( CE_Mailer::api( $o ) ) {
			CE_Mailer::configure( $m );
			if ( $o['force_from'] && is_email( $o['from_email'] ) ) {
				try {
					$m->setFrom( $o['from_email'], $o['from_name'], false );
				} catch ( Exception $e ) { // phpcs:ignore
				}
			}
			return;
		}
		$m->isSMTP();
		$m->Timeout = 20;
		$m->Host       = $o['host'];
		$m->Port       = (int) $o['port'];
		$m->SMTPSecure = 'none' === $o['enc'] ? '' : $o['enc'];
		$m->SMTPAutoTLS = 'none' !== $o['enc'];
		// Certificate checks stay on: PHPMailer verifies the server by default and nothing here relaxes SMTPOptions.
		$m->SMTPAuth   = (bool) $o['auth'];
		if ( $o['auth'] ) {
			$m->Username = $o['user'];
			$m->Password = self::password();
		}
		if ( $o['force_from'] && is_email( $o['from_email'] ) ) {
			try {
				$m->setFrom( $o['from_email'], $o['from_name'], false );
			} catch ( Exception $e ) { // phpcs:ignore
			}
		}
		if ( $o['return_path'] && is_email( $o['from_email'] ) ) {
			$m->Sender = $o['from_email'];
		}
	}

	/* ------------------------------------------------------------------- log */

	static function log_ok( $d ) {
		self::mark( 'ok' );
		self::log( 'sent', $d['to'] ?? [], $d['subject'] ?? '', '' );
	}

	static function log_fail( $err ) {
		self::mark( 'fail' );
		$d = $err->get_error_data();
		self::log( 'failed', $d['to'] ?? [], $d['subject'] ?? '', $err->get_error_message() );
	}

	/* ------------------------------------------------------------- health
	   The last email that got through and the last that failed, for the settings in use now. Kept whether or not
	   the log is on, so other features (two-step sign-in) can tell that email really works. */

	static function signature( $o = null ) {
		$o = $o ?: self::o();
		if ( CE_Mailer::api( $o ) ) { // a new key, account or region proves itself again (keyed hash: never the key)
			return md5( implode( '|', [ $o['mailer'], $o['api_id'], $o['api_domain'], $o['api_region'], $o['api_stream'], CE_Vault::index( CE_Mailer::key( $o ), 'mail.sig' ), $o['from_email'] ] ) );
		}
		return md5( implode( '|', [ $o['host'], $o['port'], $o['enc'], $o['auth'], $o['user'], $o['from_email'] ] ) );
	}

	static function mark( $what ) {
		$o = self::o();
		if ( empty( $o['enabled'] ) || ! CE_Mailer::ready( $o ) ) {
			return;
		}
		$h = get_option( 'ce_smtp_health', [] );
		$h = ( is_array( $h ) && ( $h['sig'] ?? '' ) === self::signature( $o ) ) ? $h : [ 'sig' => self::signature( $o ), 'ok' => 0, 'fail' => 0 ];
		$h[ $what ] = time();
		update_option( 'ce_smtp_health', $h, false );
	}

	static function health() {
		$h = get_option( 'ce_smtp_health', [] );
		return ( is_array( $h ) && ( $h['sig'] ?? '' ) === self::signature() ) ? $h + [ 'ok' => 0, 'fail' => 0 ] : [ 'ok' => 0, 'fail' => 0 ];
	}

	/** The connector is on and the latest email sent with the current settings was accepted by the server or API. */
	static function working() {
		$o = self::o();
		$h = self::health();
		return ! empty( $o['enabled'] ) && CE_Mailer::ready( $o ) && $h['ok'] > 0 && $h['ok'] >= $h['fail'];
	}

	static function log( $status, $to, $subject, $error ) {
		if ( ! self::o()['log'] ) {
			return;
		}
		global $wpdb;
		$wpdb->insert( CE::t( 'mail_log' ), [ // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table
			'to_email' => CE_Vault::seal( mb_substr( implode( ', ', (array) $to ), 0, 500 ), 'mail.to_email' ),
			'subject'  => CE_Vault::seal( mb_substr( self::redact( (string) $subject ), 0, 250 ), 'mail.subject' ),
			'status'   => $status,
			'error'    => CE_Vault::seal( mb_substr( self::scrub( (string) $error ), 0, 1000 ), 'mail.error' ),
			'created'  => current_time( 'mysql' ),
		] );
	}

	/** One-time codes never go in the log, even encrypted: "123456 is your sign-in code" is logged as "•••••• is …". */
	static function redact( $subject ) {
		return (string) preg_replace( '/\b\d{6}(?= is your sign-in code\b)/u', '••••••', $subject );
	}

	/** Remove the SMTP credentials (plain and as they appear on the wire) from any text before it is shown or stored. */
	static function scrub( $text, $user = null, $pass = null, $key = null ) {
		$user = null === $user ? (string) self::o()['user'] : (string) $user;
		$pass = null === $pass ? (string) self::password() : (string) $pass;
		$key  = null === $key ? CE_Mailer::key() : (string) $key;
		$out  = (string) $text;
		$hide = [];
		if ( strlen( $key ) >= 6 ) {
			$hide[] = $key;
			$hide[] = base64_encode( 'api:' . $key ); // phpcs:ignore -- Mailgun basic auth
		}
		if ( strlen( $pass ) >= 1 ) {
			$hide[] = $pass;
			$hide[] = base64_encode( $pass ); // phpcs:ignore -- AUTH LOGIN
			$hide[] = base64_encode( "\0" . $user . "\0" . $pass ); // phpcs:ignore -- AUTH PLAIN
			$hide[] = base64_encode( $user . "\0" . $pass ); // phpcs:ignore
		}
		usort( $hide, function ( $a, $b ) {
			return strlen( $b ) - strlen( $a );
		} );
		foreach ( $hide as $h ) {
			if ( strlen( $h ) >= 3 ) {
				$out = str_replace( $h, '[hidden]', $out );
			}
		}
		return $out;
	}

	/**
	 * Redact the SMTP conversation shown by the test tool. Everything the client sends between AUTH and the server's
	 * verdict is hidden (usernames, passwords, tokens, challenge replies), whatever the mechanism, and the known
	 * credentials are removed anywhere else as a second line of defense.
	 */
	static function redact_transcript( $lines, $user = null, $pass = null ) {
		$out     = [];
		$in_auth = false;
		foreach ( (array) $lines as $line ) {
			$l = rtrim( (string) $line );
			if ( preg_match( '/CLIENT -> SERVER:\s*(.*)$/i', $l, $m ) ) {
				$cmd = trim( $m[1] );
				if ( preg_match( '/^AUTH\s+(\S+)/i', $cmd, $a ) ) {
					$in_auth = true;
					$l       = preg_replace( '/(CLIENT -> SERVER:\s*AUTH\s+\S+)\s+\S.*$/i', '$1 [hidden]', $l ); // AUTH PLAIN <credentials>
				} elseif ( $in_auth ) {
					$l = preg_replace( '/(CLIENT -> SERVER:).*$/i', '$1 [hidden]', $l );
				}
			} elseif ( preg_match( '/SERVER -> CLIENT:\s*(\d{3})/i', $l, $m ) && $in_auth && '334' !== $m[1] ) {
				$in_auth = false; // 235 accepted, or 4xx/5xx refused
			}
			$out[] = self::scrub( $l, $user, $pass );
		}
		return implode( "\n", $out );
	}

	static function purge_log() {
		global $wpdb;
		$days = max( 1, (int) self::o()['log_days'] );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . CE::t( 'mail_log' ) . ' WHERE created < %s', gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - $days * DAY_IN_SECONDS ) ) ); // phpcs:ignore
	}

	static function clear_log() {
		check_admin_referer( 'ce_mail_clear' );
		if ( ! current_user_can( 'ce_smtp' ) ) {
			wp_die( 'Not allowed', 403 );
		}
		global $wpdb;
		$wpdb->query( 'TRUNCATE TABLE ' . CE::t( 'mail_log' ) ); // phpcs:ignore
		wp_safe_redirect( CE::url( 'ce-smtp', [ 'tab' => 'log', 'ce_msg' => 'cleared' ] ) );
		exit;
	}

	/* ------------------------------------------------------------------ test */

	/** Plain-English reasons a connection might be refused, checked before the real test runs. */
	static function diagnose( $o ) {
		$h = (string) $o['host'];
		$p = (int) $o['port'];
		if ( ! $h ) {
			return 'No host is set.';
		}
		$n = [];
		if ( 'ssl' === $o['enc'] && ! in_array( $p, [ 465, 443, 994, 2465, 8465 ], true ) ) {
			$n[] = 'Encryption is set to SSL/TLS, but port ' . $p . ' normally uses STARTTLS. Try the STARTTLS option, or use port 465.';
		}
		if ( 'tls' === $o['enc'] && in_array( $p, [ 465, 443, 994, 2465, 8465 ], true ) ) {
			$n[] = 'Encryption is set to STARTTLS, but port ' . $p . ' normally uses SSL/TLS. Switch the encryption to SSL/TLS, or use port 587 or 2525.';
		}
		$errno = 0;
		$err   = '';
		$sock  = @fsockopen( $h, $p, $errno, $err, 6 ); // phpcs:ignore
		if ( $sock ) {
			fclose( $sock ); // phpcs:ignore
			$n[] = 'Connected to ' . $h . ':' . $p . '. The server is reachable, so any error below is about encryption or login.';
		} else {
			$n[] = 'This website could not open a connection to ' . $h . ':' . $p . ' (' . ( $err ?: 'timed out' ) . '). Hosting companies often block outgoing mail ports such as 25 and 587. Try another port: 2525 (STARTTLS) works on most hosts, or 465 (SSL/TLS). If none connect, ask your host to allow outgoing SMTP.';
		}
		if ( false !== stripos( $h, 'smtp2go' ) ) {
			$n[] = 'SMTP2GO: use an SMTP user created under Sending > SMTP Users (not your account login), and make sure the From address belongs to a verified sender or domain in SMTP2GO. Ports 2525, 587, 8025, 25 and 80 use STARTTLS; 465 and 443 use SSL/TLS.';
		}
		return 'Diagnosis: ' . implode( "\n- ", $n );
	}

	static function ajax_test() {
		CE::ajax_check( 'smtp' );
		$to = sanitize_email( sanitize_text_field( wp_unslash( $_POST['to'] ?? '' ) ) ); // phpcs:ignore
		if ( ! is_email( $to ) ) {
			wp_send_json_error( [ 'message' => 'Enter a valid email address.' ] );
		}
		$lines = [];
		$cb    = function ( $m ) use ( &$lines ) {
			$m->SMTPDebug   = 2;
			$m->Debugoutput = function ( $str ) use ( &$lines ) {
				foreach ( preg_split( '/\R/', trim( (string) $str ) ) as $l ) {
					$lines[] = $l;
				}
			};
		};
		add_action( 'phpmailer_init', $cb, 100 );
		$o   = self::o();
		$api = $o['enabled'] && CE_Mailer::api( $o );
		if ( $api ) {
			CE_Mailer::$debug = [];
		}
		$ok = wp_mail( $to, 'Core Essentials test email', '<p>Your email connector works. This message was sent from <strong>' . esc_html( get_bloginfo( 'name' ) ) . '</strong>.</p>', [ 'Content-Type: text/html; charset=UTF-8' ] );
		remove_action( 'phpmailer_init', $cb, 100 );
		if ( $api ) {
			$err = '';
			if ( ! $ok ) {
				global $phpmailer;
				$err = $phpmailer instanceof PHPMailer\PHPMailer\PHPMailer ? (string) $phpmailer->ErrorInfo : '';
			}
			$log              = implode( "\n", (array) CE_Mailer::$debug );
			CE_Mailer::$debug = null;
			wp_send_json_success( [ 'ok' => (bool) $ok, 'log' => self::scrub( ( $err ? $err . "\n\n" : '' ) . ( $log ?: 'No request was made.' ) ) ] );
		}
		$log  = self::redact_transcript( $lines );
		$diag = ( $o['enabled'] && ! $ok ) ? self::diagnose( $o ) . "\n\n" : '';
		$warn = ( $o['enabled'] && 'none' === $o['enc'] ) ? "Warning: encryption is set to None, so this conversation, including the login, crossed the network unencrypted.\n\n" : '';
		wp_send_json_success( [ 'ok' => (bool) $ok, 'log' => self::scrub( $warn . $diag . ( $log ?: 'No SMTP conversation was recorded. WordPress may be using PHP mail() because SMTP is switched off.' ) ) ] );
	}

	/* ------------------------------------------------------------------ page */

	static function page() {
		if ( ! CE::guard( 'smtp', 'Email Connector' ) ) {
			return;
		}
		$tab = CE::tab( 'settings', [ 'settings', 'test', 'log' ] );
		$o   = self::o();
		CE::head( 'Email Connector', 'Send WordPress email through SMTP or a provider’s API, so it reaches the inbox.', [ 'settings' => 'Settings', 'test' => 'Send a test', 'log' => 'Email log' ], $tab );

		if ( 'settings' === $tab ) {
			CE::form_start( 'smtp', 'settings' );
			CE::card_open( 'Connector', 'How WordPress sends email. SMTP works with any mail server. A provider’s API sends over HTTPS instead: faster, and it works on hosts that block mail ports.' );
			echo self::picker( 'ce[mailer]', $o['mailer'] ); // phpcs:ignore
			CE::row( 'Send email', CE::sw( 'enabled', $o['enabled'], 'Send all WordPress email through this connector' ), 'Off: WordPress sends with PHP mail(), which often lands in spam.' );
			CE::card_close();

			echo '<div data-when="mailer=' . esc_attr( implode( '|', array_diff( array_keys( CE_Mailer::PROVIDERS ), [ 'smtp' ] ) ) ) . '">';
			self::api_card( $o );
			echo '</div>';

			echo '<div data-when="mailer=smtp">';
			CE::card_open( 'SMTP server', 'Pick a provider to fill in the server details, then add your credentials.' );
			echo '<div class="ce-presets">';
			foreach ( [ 'Gmail' => [ 'smtp.gmail.com', 587, 'tls' ], 'Outlook' => [ 'smtp.office365.com', 587, 'tls' ], 'Brevo' => [ 'smtp-relay.brevo.com', 587, 'tls' ], 'SendGrid' => [ 'smtp.sendgrid.net', 587, 'tls' ], 'Mailgun' => [ 'smtp.mailgun.org', 587, 'tls' ], 'Amazon SES' => [ 'email-smtp.us-east-1.amazonaws.com', 587, 'tls' ], 'SMTP2GO' => [ 'mail.smtp2go.com', 2525, 'tls' ], 'Zoho' => [ 'smtp.zoho.com', 465, 'ssl' ] ] as $n => $p ) { // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- mail server names shown as presets; no file is loaded from them
				echo '<button type="button" class="ce-btn ce-btn--ghost ce-btn--sm ce-preset" data-host="' . esc_attr( $p[0] ) . '" data-port="' . (int) $p[1] . '" data-enc="' . esc_attr( $p[2] ) . '">' . esc_html( $n ) . '</button>';
			}
			echo '</div>';
			CE::row( 'Host', CE::in( 'host', $o['host'], 'text', 'id="ce-smtp-host" placeholder="smtp.example.com"' ) );
			CE::row( 'Port', CE::in( 'port', $o['port'], 'number', 'id="ce-smtp-port" style="width:110px"' ) );
			CE::row( 'Encryption', CE::sel( 'enc', $o['enc'], [ 'tls' => 'STARTTLS (port 587)', 'ssl' => 'SSL / TLS (port 465)', 'none' => 'None (unencrypted, not recommended)' ], 'id="ce-smtp-enc"' ), 'The mail server’s certificate is always verified. With None, your password and every email cross the network in plain text and the server cannot be verified: only use it for a relay on the same machine or private network.' );
			if ( 'none' === $o['enc'] ) {
				echo '<p class="ce-notice ce-notice--bad">Encryption is set to None. ' . ( $o['auth'] ? 'Your SMTP password is sent unencrypted every time WordPress sends an email.' : 'Emails are sent unencrypted.' ) . '</p>';
			}
			CE::card_close();
			CE::card_open( 'Login' );
			CE::row( 'Authentication', CE::sw( 'auth', $o['auth'], 'The server needs a username and password' ) );
			CE::row( 'Username', CE::in( 'user', $o['user'], 'text', 'autocomplete="off"' ) );
			$has = defined( 'CE_SMTP_PASS' ) || $o['pass'];
			$why = CE_Crypto::unavailable_reason();
			if ( defined( 'CE_SMTP_PASS' ) ) {
				$help = 'Using the CE_SMTP_PASS constant from wp-config.php.';
			} elseif ( $why ) {
				$help = '<strong>A password cannot be saved here:</strong> ' . esc_html( $why ) . ' Define <code>CE_SMTP_PASS</code> in wp-config.php instead.';
			} else {
				$help = 'Stored with authenticated encryption, keyed by wp-config.php, and never shown again. For Gmail and Outlook use an app password. To keep it out of the database entirely, define <code>CE_SMTP_PASS</code> in wp-config.php.';
			}
			CE::row( 'Password', CE::in( 'pass', '', 'password', 'autocomplete="new-password" placeholder="' . ( $has ? '••••••••  (saved, leave blank to keep)' : '' ) . '"' . ( defined( 'CE_SMTP_PASS' ) ? ' disabled' : '' ) ) . ( $o['pass'] && ! defined( 'CE_SMTP_PASS' ) ? '<br>' . CE::sw( 'pass_clear', 0, 'Remove the saved password' ) : '' ), $help );
			CE::card_close();
			echo '</div>';
			CE::card_open( 'Sender' );
			CE::row( 'From email', CE::in( 'from_email', $o['from_email'], 'email', 'placeholder="' . esc_attr( get_option( 'admin_email' ) ) . '"' ), 'Use an address on a domain your provider has verified.' );
			CE::row( 'From name', CE::in( 'from_name', $o['from_name'], 'text', 'placeholder="' . esc_attr( get_bloginfo( 'name' ) ) . '"' ) );
			CE::row( 'Force sender', CE::sw( 'force_from', $o['force_from'], 'Override the sender set by other plugins' ) );
			echo '<div data-when="mailer=smtp">';
			CE::row( 'Return path', CE::sw( 'return_path', $o['return_path'], 'Match the bounce address to the From email' ) );
			echo '</div>';
			CE::card_close();
			CE::card_open( 'Logging' );
			CE::row( 'Email log', CE::sw( 'log', $o['log'], 'Record every email WordPress sends' ), 'Logs hold recipients and subjects, never message bodies.' );
			CE::row( 'Keep log for', CE::in( 'log_days', $o['log_days'], 'number', 'min="1" max="365" style="width:100px"' ) . ' <span class="ce-muted">days</span>' );
			CE::card_close();
			CE::form_end();
		}

		if ( 'test' === $tab ) {
			CE::card_open( 'Send a test email', 'Sends a real message with the saved settings and shows the conversation with the server or API, so you can see where a problem is.' );
			echo '<div class="ce-test"><input type="email" id="ce-test-to" value="' . esc_attr( wp_get_current_user()->user_email ) . '" placeholder="you@example.com"><button type="button" class="ce-btn" id="ce-test-send">Send test email</button></div><div id="ce-test-result" hidden></div><pre class="ce-console" id="ce-test-log" hidden></pre>';
			CE::card_close();
		}

		if ( 'log' === $tab ) {
			global $wpdb;
			$st    = in_array( $_GET['status'] ?? '', [ 'sent', 'failed' ], true ) ? $_GET['status'] : ''; // phpcs:ignore
			$paged = max( 1, (int) ( $_GET['paged'] ?? 1 ) ); // phpcs:ignore
			$t     = CE::t( 'mail_log' );
			$w     = $st ? $wpdb->prepare( 'WHERE status=%s', $st ) : '';
			$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $t $w" ); // phpcs:ignore
			$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t $w ORDER BY id DESC LIMIT 25 OFFSET %d", ( $paged - 1 ) * 25 ) ); // phpcs:ignore
			echo '<ul class="ce-subnav"><li><a class="' . ( $st ? '' : 'is-active' ) . '" href="' . esc_url( CE::url( 'ce-smtp', [ 'tab' => 'log' ] ) ) . '">All</a></li><li><a class="' . ( 'sent' === $st ? 'is-active' : '' ) . '" href="' . esc_url( CE::url( 'ce-smtp', [ 'tab' => 'log', 'status' => 'sent' ] ) ) . '">Sent</a></li><li><a class="' . ( 'failed' === $st ? 'is-active' : '' ) . '" href="' . esc_url( CE::url( 'ce-smtp', [ 'tab' => 'log', 'status' => 'failed' ] ) ) . '">Failed</a></li></ul>';
			CE::card_open();
			if ( ! $rows ) {
				echo '<div class="ce-empty"><h3>Nothing logged yet</h3><p>Emails appear here as WordPress sends them.</p></div>';
			} else {
				echo '<table class="ce-table"><thead><tr><th>Date</th><th>To</th><th>Subject</th><th>Result</th></tr></thead><tbody>';
				foreach ( $rows as $r ) {
					foreach ( [ 'to_email', 'subject', 'error' ] as $c ) {
						$r->$c = (string) CE_Vault::open( $r->$c, 'mail.' . $c );
					}
					echo '<tr><td>' . esc_html( mysql2date( 'M j, g:i a', $r->created ) ) . '</td><td>' . esc_html( $r->to_email ) . '</td><td>' . esc_html( $r->subject ) . '</td><td>' . CE::badge( 'sent' === $r->status ? 'Sent' : 'Failed', 'sent' === $r->status ? 'ok' : 'bad' ) . ( $r->error ? '<div class="ce-help">' . esc_html( $r->error ) . '</div>' : '' ) . '</td></tr>'; // phpcs:ignore
				}
				echo '</tbody></table>';
			}
			CE::card_close();
			$pages = (int) ceil( $total / 25 );
			if ( $pages > 1 ) {
				echo '<div class="ce-pager">' . paginate_links( [ 'base' => add_query_arg( 'paged', '%#%' ), 'format' => '', 'current' => $paged, 'total' => $pages ] ) . '</div>'; // phpcs:ignore
			}
			if ( $rows ) {
				echo '<p><a class="ce-btn ce-btn--ghost ce-btn--sm" data-confirm="Clear the whole email log?" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=ce_mail_clear' ), 'ce_mail_clear' ) ) . '">Clear log</a></p>';
			}
		}
		CE::foot();
	}

	/** Connector tiles (radio buttons). Used here and in the setup assistant. */
	static function picker( $name, $val, $cls = 'ce-conn' ) {
		$h = '<div class="' . esc_attr( $cls ) . '" role="radiogroup" aria-label="Email connector">';
		foreach ( CE_Mailer::PROVIDERS as $k => $p ) {
			$h .= '<label class="' . esc_attr( $cls ) . '__opt"><input type="radio" name="' . esc_attr( $name ) . '" value="' . esc_attr( $k ) . '"' . checked( $val, $k, false ) . '><span>' . CE::icon( $p[2] ) . '<strong>' . esc_html( $p[0] ) . '</strong><em>' . esc_html( 'smtp' === $k ? 'Any mail server' : 'API' ) . '</em></span></label>';
		}
		return $h . '</div>';
	}

	/** API settings: one key field, plus the account details a provider needs. */
	static function api_card( $o ) {
		$const = defined( 'CE_MAIL_API_KEY' ) && CE_MAIL_API_KEY;
		$saved = $const || '' !== (string) $o['api_key'];
		CE::card_open( 'API', 'Create a key with permission to send email only, nothing else. It is encrypted before it is stored and never shown again.', 'ce-card--noindex' );
		echo '<div data-when="mailer=ses">';
		CE::row( 'Access key ID', CE::in( 'api_id', $o['api_id'], 'text', 'autocomplete="off" spellcheck="false" placeholder="AKIA…"' ), 'From an IAM user whose only permission is <code>ses:SendEmail</code> and <code>ses:SendRawEmail</code>.' );
		echo '</div>';
		$help = [];
		foreach ( CE_Mailer::PROVIDERS as $k => $p ) {
			if ( 'smtp' !== $k ) {
				$what   = [ 'postmark' => 'server API token', 'ses' => 'secret access key' ][ $k ] ?? 'API key';
				$help[] = '<span data-when="mailer=' . esc_attr( $k ) . '">Paste your ' . esc_html( $p[0] . ' ' . $what ) . '. <a href="' . esc_url( $p[3] ) . '" target="_blank" rel="noopener noreferrer">Create one</a>.</span>';
			}
		}
		$why = CE_Crypto::unavailable_reason();
		if ( $const ) {
			$help[] = 'Using <code>CE_MAIL_API_KEY</code> from wp-config.php.';
		} elseif ( $why ) {
			$help[] = '<strong>A key can’t be saved here:</strong> ' . esc_html( $why ) . ' Define <code>CE_MAIL_API_KEY</code> in wp-config.php instead.';
		} else {
			$help[] = 'To keep it out of the database entirely, define <code>CE_MAIL_API_KEY</code> in wp-config.php.';
		}
		CE::row( 'Key', CE::in( 'api_key', '', 'password', 'autocomplete="new-password" spellcheck="false" placeholder="' . ( $saved ? '••••••••  (saved, leave blank to keep)' : '' ) . '"' . ( $const ? ' disabled' : '' ) ) . ( '' !== (string) $o['api_key'] && ! $const ? '<br>' . CE::sw( 'api_key_clear', 0, 'Remove the saved key' ) : '' ), implode( ' ', $help ) );
		echo '<div data-when="mailer=mailgun">';
		CE::row( 'Sending domain', CE::in( 'api_domain', $o['api_domain'], 'text', 'autocomplete="off" placeholder="mg.example.com"' ), 'The domain as it appears in Mailgun › Sending › Domains.' );
		echo '</div><div data-when="mailer=mailgun|sendgrid">';
		CE::row( 'Region', CE::sel( 'zone', 'eu' === $o['api_region'] ? 'eu' : 'us', [ 'us' => 'US', 'eu' => 'EU' ] ), 'Where your account’s data is kept. EU accounts must use EU.' );
		echo '</div><div data-when="mailer=ses">';
		CE::row( 'Region', CE::sel( 'ses_region', isset( CE_Mailer::SES_REGIONS[ $o['api_region'] ] ) ? $o['api_region'] : 'us-east-1', CE_Mailer::SES_REGIONS ), 'The region where your sending identities are verified.' );
		echo '</div><div data-when="mailer=postmark">';
		CE::row( 'Message stream', CE::in( 'api_stream', $o['api_stream'] ?: 'outbound', 'text', 'autocomplete="off"' ), 'Leave as “outbound” unless you created another transactional stream.' );
		echo '</div>';
		CE::card_close();
	}

	/** Shared by the settings screen and the setup assistant: connector, key and account details. Returns an error or ''. */
	static function apply_connector( &$o, $d ) {
		$o['mailer']     = isset( CE_Mailer::PROVIDERS[ $d['mailer'] ?? '' ] ) ? $d['mailer'] : ( $o['mailer'] ?? 'smtp' );
		$o['api_id']     = preg_replace( '/[^A-Z0-9]/', '', strtoupper( (string) ( $d['api_id'] ?? $o['api_id'] ) ) );
		$o['api_domain'] = strtolower( preg_replace( '#^[a-z]+://|[/\s].*$#i', '', trim( sanitize_text_field( (string) ( $d['api_domain'] ?? $o['api_domain'] ) ) ) ) );
		$o['api_stream'] = sanitize_key( (string) ( $d['api_stream'] ?? $o['api_stream'] ) );
		if ( 'ses' === $o['mailer'] ) {
			$o['api_region'] = isset( CE_Mailer::SES_REGIONS[ $d['ses_region'] ?? '' ] ) ? $d['ses_region'] : 'us-east-1';
		} elseif ( isset( $d['zone'] ) ) {
			$o['api_region'] = 'eu' === $d['zone'] ? 'eu' : 'us';
		}
		if ( ! empty( $d['api_key_clear'] ) ) {
			$o['api_key'] = '';
		} elseif ( isset( $d['api_key'] ) && '' !== trim( (string) $d['api_key'] ) && ! defined( 'CE_MAIL_API_KEY' ) ) {
			if ( ! CE_Vault::on() ) {
				return 'err:Settings saved, but the API key was NOT stored: ' . rtrim( CE_Crypto::unavailable_reason(), '.' ) . '. Define CE_MAIL_API_KEY in wp-config.php instead';
			}
			$o['api_key'] = CE_Vault::seal( trim( (string) $d['api_key'] ), 'mail.api_key' );
		}
		return '';
	}

	/**
	 * The connector question in the setup assistant and the update tour: pick SMTP or a provider, then the few
	 * details it needs. Fields are named $n[...]; setup_save() reads them back.
	 */
	static function setup_fields( $n = 'email' ) {
		$o    = self::o();
		$cur  = $o['mailer'] ?: 'smtp';
		$in   = function ( $k, $v, $type = 'text', $attr = '' ) use ( $n ) {
			return '<input class="cs-in" type="' . esc_attr( $type ) . '" name="' . esc_attr( $n . '[' . $k . ']' ) . '" value="' . esc_attr( $v ) . '" ' . $attr . '>';
		};
		$if   = function ( $list ) use ( $n ) {
			return implode( '|', array_map( function ( $k ) use ( $n ) {
				return $n . '[mailer]=' . $k;
			}, (array) $list ) );
		};
		$apis = array_diff( array_keys( CE_Mailer::PROVIDERS ), [ 'smtp' ] );
		$saved = '' !== (string) $o['api_key'] || ( defined( 'CE_MAIL_API_KEY' ) && CE_MAIL_API_KEY );
		echo self::picker( $n . '[mailer]', $cur, 'cs-conn' ); // phpcs:ignore
		echo '<div class="cs-later"><input type="hidden" name="' . esc_attr( $n ) . '[later]" value="0"><span>Not ready yet? Skip this for now: email keeps going out as it does today.</span><button type="button" class="cs-btn cs-btn--quiet cs-later__btn" data-later="' . esc_attr( $n ) . '[later]">Set up later</button></div>';
		echo '<div class="cs-form">';
		echo '<div data-if="' . esc_attr( $if( 'ses' ) ) . '"><label class="cs-lab">Access key ID' . $in( 'api_id', $o['api_id'], 'text', 'autocomplete="off" spellcheck="false" placeholder="AKIA…"' ) . '</label></div>'; // phpcs:ignore
		foreach ( $apis as $k ) {
			$what = [ 'postmark' => 'server API token', 'ses' => 'secret access key' ][ $k ] ?? 'API key';
			echo '<p class="cs-hint" data-if="' . esc_attr( $if( $k ) ) . '">Paste your ' . esc_html( CE_Mailer::PROVIDERS[ $k ][0] . ' ' . $what ) . '. Give it permission to send email and nothing else. <a href="' . esc_url( CE_Mailer::PROVIDERS[ $k ][3] ) . '" target="_blank" rel="noopener noreferrer">Create one</a>. It is encrypted before it is stored.</p>';
		}
		echo '<div data-if="' . esc_attr( $if( $apis ) ) . '"><label class="cs-lab">Key' . $in( 'api_key', '', 'password', 'autocomplete="new-password" spellcheck="false" placeholder="' . ( $saved ? 'Saved. Leave blank to keep it' : 'Paste it here' ) . '"' ) . '</label></div>'; // phpcs:ignore
		echo '<div class="cs-row2" data-if="' . esc_attr( $if( 'mailgun' ) ) . '"><label class="cs-lab">Sending domain' . $in( 'api_domain', $o['api_domain'], 'text', 'autocomplete="off" placeholder="mg.example.com"' ) . '</label></div>'; // phpcs:ignore
		echo '<div data-if="' . esc_attr( $if( [ 'mailgun', 'sendgrid' ] ) ) . '"><label class="cs-lab">Region<select class="cs-in" name="' . esc_attr( $n ) . '[zone]"><option value="us">US</option><option value="eu"' . selected( $o['api_region'], 'eu', false ) . '>EU</option></select></label></div>';
		echo '<div data-if="' . esc_attr( $if( 'ses' ) ) . '"><label class="cs-lab">Region<select class="cs-in" name="' . esc_attr( $n ) . '[ses_region]">';
		foreach ( CE_Mailer::SES_REGIONS as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $o['api_region'] ?: 'us-east-1', $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select></label></div>';
		echo '<div data-if="' . esc_attr( $if( 'smtp' ) ) . '"><div class="cs-row2"><label class="cs-lab">Server' . $in( 'host', $o['host'], 'text', 'autocomplete="off" placeholder="smtp.example.com"' ) . '</label><label class="cs-lab cs-lab--port">Port' . $in( 'port', $o['port'], 'number', 'min="1" max="65535"' ) . '</label></div>'; // phpcs:ignore
		echo '<div class="cs-row2"><label class="cs-lab">Username' . $in( 'user', $o['user'], 'text', 'autocomplete="off"' ) . '</label><label class="cs-lab">Password' . $in( 'pass', '', 'password', 'autocomplete="new-password" placeholder="' . ( $o['pass'] || defined( 'CE_SMTP_PASS' ) ? 'Saved. Leave blank to keep it' : '' ) . '"' ) . '</label></div>'; // phpcs:ignore
		echo '<p class="cs-hint">STARTTLS on 587 and 2525, SSL/TLS on 465; the certificate is always checked. More options are in Settings › Email Connector.</p></div>';
		echo '<label class="cs-lab">Send from' . $in( 'from_email', $o['from_email'], 'email', 'autocomplete="off" placeholder="' . esc_attr( get_option( 'admin_email' ) ) . '"' ) . '</label>'; // phpcs:ignore
		echo '<p class="cs-hint">Use an address on a domain your provider has verified.</p>';
		echo '</div>';
	}

	/** Save setup_fields(). Switches sending on only when the connector has everything it needs. */
	static function setup_save( $v ) {
		if ( ! empty( $v['later'] ) ) {
			return; // "Set up later": the module stays on, and email keeps going out exactly as it does now
		}
		$o = self::o();
		$d = [
			'mailer'     => $v['mailer'] ?? 'smtp',
			'api_key'    => $v['api_key'] ?? '',
			'api_id'     => $v['api_id'] ?? $o['api_id'],
			'api_domain' => $v['api_domain'] ?? $o['api_domain'],
			'zone'       => $v['zone'] ?? null,
			'ses_region' => $v['ses_region'] ?? '',
			'api_stream' => $o['api_stream'],
		];
		if ( null === $d['zone'] ) {
			unset( $d['zone'] );
		}
		self::apply_connector( $o, $d );
		if ( 'smtp' === $o['mailer'] ) {
			$host = preg_replace( '#:\d+$#', '', preg_replace( '#[/\s].*$#', '', preg_replace( '#^[a-z0-9+]+://#i', '', trim( sanitize_text_field( (string) ( $v['host'] ?? '' ) ) ) ) ) );
			if ( '' !== $host ) {
				$o['host'] = $host;
				$o['port'] = max( 1, min( 65535, (int) ( $v['port'] ?? 587 ) ) );
				$o['enc']  = in_array( $o['port'], [ 465, 443, 994, 2465, 8465 ], true ) ? 'ssl' : 'tls';
			}
			$user = sanitize_text_field( (string) ( $v['user'] ?? '' ) );
			if ( '' !== $user ) {
				$o['user'] = $user;
				$o['auth'] = 1;
			}
			if ( '' !== (string) ( $v['pass'] ?? '' ) && ! defined( 'CE_SMTP_PASS' ) ) {
				$e = self::encrypt( (string) $v['pass'] );
				if ( ! is_wp_error( $e ) ) {
					$o['pass'] = $e;
				}
			}
		}
		$from = sanitize_email( (string) ( $v['from_email'] ?? '' ) );
		if ( is_email( $from ) ) {
			$o['from_email'] = $from;
		}
		$prev = self::o();
		if ( CE_Mailer::ready( $o ) ) {
			$o['enabled'] = 1;
		} elseif ( CE_Mailer::ready( $prev ) ) { // picked another connector but left it unfinished: keep what works
			$o['mailer']  = $prev['mailer'];
			$o['enabled'] = $prev['enabled'];
		} else {
			$o['enabled'] = 0;
		}
		$o['user']    = CE_Vault::seal( (string) $o['user'], 'smtp.user' );
		update_option( 'ce_smtp', $o, false );
	}

	static function save( $d, $tab ) {
		$o = self::o();
		$o['enabled']     = CE::b( $d['enabled'] ?? 0 );
		$api_err          = self::apply_connector( $o, $d );
		$o['host']        = preg_replace( '#:\d+$#', '', preg_replace( '#[/\s].*$#', '', preg_replace( '#^[a-z0-9+]+://#i', '', trim( sanitize_text_field( $d['host'] ?? '' ) ) ) ) ); // drop smtp://, :port, spaces and paths
		$o['port']        = max( 1, min( 65535, (int) ( $d['port'] ?? 587 ) ) );
		$o['enc']         = in_array( $d['enc'] ?? '', [ 'tls', 'ssl', 'none' ], true ) ? $d['enc'] : 'tls';
		$o['auth']        = CE::b( $d['auth'] ?? 0 );
		$o['user']        = sanitize_text_field( $d['user'] ?? '' );
		$plain_user       = $o['user'];
		$o['from_email']  = sanitize_email( $d['from_email'] ?? '' );
		$o['from_name']   = sanitize_text_field( $d['from_name'] ?? '' );
		$o['force_from']  = CE::b( $d['force_from'] ?? 0 );
		$o['return_path'] = CE::b( $d['return_path'] ?? 0 );
		$o['log']         = CE::b( $d['log'] ?? 0 );
		$o['log_days']    = max( 1, min( 365, (int) ( $d['log_days'] ?? 30 ) ) );
		$err = '';
		if ( ! empty( $d['pass_clear'] ) ) {
			$o['pass'] = '';
		} elseif ( isset( $d['pass'] ) && '' !== $d['pass'] && ! defined( 'CE_SMTP_PASS' ) ) {
			$enc = self::encrypt( (string) $d['pass'] );
			if ( is_wp_error( $enc ) ) {
				$err = 'err:Settings saved, but the password was NOT stored: ' . rtrim( $enc->get_error_message(), '.' ) . '. Define CE_SMTP_PASS in wp-config.php instead';
			} else {
				$o['pass'] = $enc;
			}
		}
		$o['user'] = CE_Vault::seal( $plain_user, 'smtp.user' );
		update_option( 'ce_smtp', $o, false );
		$o['user'] = $plain_user;
		if ( $err || $api_err ) {
			return $err ?: $api_err;
		}
		if ( $o['enabled'] && ! CE_Mailer::ready( $o ) ) {
			return 'err:Saved, but ' . CE_Mailer::PROVIDERS[ $o['mailer'] ][0] . ' isn’t fully set up yet, so WordPress keeps sending with PHP mail()';
		}
		return ( $o['enabled'] && 'smtp' === $o['mailer'] && 'none' === $o['enc'] ) ? 'err:Saved. Encryption is set to None, so your password and emails travel unencrypted' : 'saved';
	}
}
