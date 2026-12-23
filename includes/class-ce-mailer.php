<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Email connectors: send WordPress email through a provider's HTTPS API instead of SMTP.
 *
 * WordPress still builds every message with PHPMailer (headers, Cc/Bcc, Reply-To, HTML and text, attachments,
 * the From filters), so other plugins see no difference. Core only swaps the last step: CE_PHPMailer adds a
 * "ceapi" transport, and phpmailer_init points PHPMailer at it. Success and failure flow through wp_mail_succeeded
 * and wp_mail_failed as usual, so the log, the health check and two-step sign-in work the same for every connector.
 *
 * Keys are sealed at rest (CE_Vault) or taken from CE_MAIL_API_KEY in wp-config.php, sent only over HTTPS with
 * certificate checks on, and scrubbed from every error and test transcript.
 */
final class CE_Mailer {

	/** connector => [ label, short description, icon, sign-up/docs link ] */
	const PROVIDERS = [
		'smtp'     => [ 'SMTP', 'Any mail server: Gmail, Outlook, your host…', 'server', '' ],
		'sendgrid' => [ 'SendGrid', 'Twilio SendGrid Web API v3', 'send', 'https://app.sendgrid.com/settings/api_keys' ],
		'mailgun'  => [ 'Mailgun', 'Mailgun Messages API', 'mail', 'https://app.mailgun.com/settings/api_security' ],
		'postmark' => [ 'Postmark', 'Postmark Email API', 'mail-check', 'https://account.postmarkapp.com/servers' ],
		'brevo'    => [ 'Brevo', 'Brevo (Sendinblue) transactional API', 'mails', 'https://app.brevo.com/settings/keys/api' ],
		'ses'      => [ 'Amazon SES', 'Amazon Simple Email Service API v2', 'cloud', 'https://console.aws.amazon.com/iam/home#/security_credentials' ],
		'resend'   => [ 'Resend', 'Resend Email API', 'mail-plus', 'https://resend.com/api-keys' ],
	];

	const SES_REGIONS = [
		'us-east-1' => 'US East (N. Virginia)', 'us-east-2' => 'US East (Ohio)', 'us-west-1' => 'US West (N. California)', 'us-west-2' => 'US West (Oregon)',
		'ca-central-1' => 'Canada (Central)', 'eu-west-1' => 'Europe (Ireland)', 'eu-west-2' => 'Europe (London)', 'eu-west-3' => 'Europe (Paris)',
		'eu-central-1' => 'Europe (Frankfurt)', 'eu-north-1' => 'Europe (Stockholm)', 'eu-south-1' => 'Europe (Milan)', 'ap-south-1' => 'Asia Pacific (Mumbai)',
		'ap-southeast-1' => 'Asia Pacific (Singapore)', 'ap-southeast-2' => 'Asia Pacific (Sydney)', 'ap-northeast-1' => 'Asia Pacific (Tokyo)',
		'ap-northeast-2' => 'Asia Pacific (Seoul)', 'sa-east-1' => 'South America (São Paulo)', 'me-south-1' => 'Middle East (Bahrain)', 'af-south-1' => 'Africa (Cape Town)',
	];

	/** Lines for "Send a test": the request made and the provider's answer, with secrets removed. */
	public static $debug = null;

	static function api( $o = null ) {
		$o = $o ?: CE_SMTP::o();
		return 'smtp' !== ( $o['mailer'] ?? 'smtp' ) && isset( self::PROVIDERS[ $o['mailer'] ] );
	}

	/** The API key or secret: CE_MAIL_API_KEY from wp-config.php, else the sealed value. '' if it can't be read. */
	static function key( $o = null ) {
		if ( defined( 'CE_MAIL_API_KEY' ) && CE_MAIL_API_KEY ) {
			return (string) CE_MAIL_API_KEY;
		}
		$o = $o ?: CE_SMTP::o();
		return (string) CE_Vault::open( (string) ( $o['api_key'] ?? '' ), 'mail.api_key' );
	}

	/** Everything this connector needs is filled in. */
	static function ready( $o ) {
		switch ( $o['mailer'] ?? 'smtp' ) {
			case 'smtp':
				return '' !== trim( (string) $o['host'] );
			case 'mailgun':
				return self::has_key( $o ) && '' !== trim( (string) $o['api_domain'] );
			case 'ses':
				return self::has_key( $o ) && '' !== trim( (string) $o['api_id'] ) && isset( self::SES_REGIONS[ $o['api_region'] ] );
			default:
				return self::has_key( $o );
		}
	}

	static function has_key( $o ) {
		return ( defined( 'CE_MAIL_API_KEY' ) && CE_MAIL_API_KEY ) || '' !== (string) ( $o['api_key'] ?? '' );
	}

	/* ------------------------------------------------------------- transport */

	/**
	 * Before WordPress builds the message: make sure its PHPMailer is ours, so the "ceapi" transport exists.
	 * Runs on pre_wp_mail, which WordPress fires before it creates or reuses the global PHPMailer.
	 */
	static function install( $return ) {
		if ( null !== $return || ! self::api() || ! CE_SMTP::o()['enabled'] ) {
			return $return;
		}
		global $phpmailer;
		if ( ! class_exists( 'CE_PHPMailer', false ) ) {
			require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
			require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
			require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
			if ( file_exists( ABSPATH . WPINC . '/class-wp-phpmailer.php' ) ) {
				require_once ABSPATH . WPINC . '/class-wp-phpmailer.php';
			}
			require_once CE_DIR . 'includes/class-ce-mailtransport.php';
		}
		if ( ! ( $phpmailer instanceof CE_PHPMailer ) ) {
			$phpmailer = new CE_PHPMailer( true ); // phpcs:ignore
			$phpmailer::$validator = static function ( $email ) {
				return (bool) is_email( $email );
			};
		}
		return $return;
	}

	/** phpmailer_init: point PHPMailer at the API transport. */
	static function configure( $m ) {
		if ( $m instanceof CE_PHPMailer ) {
			$m->Mailer = 'ceapi';
		} else {
			// Another plugin replaced WordPress's mailer after us. Refuse rather than fall back to PHP mail() unnoticed.
			$m->Mailer = 'ceapi_missing';
		}
	}

	/** Called by CE_PHPMailer::ceapiSend(). Throws PHPMailer\PHPMailer\Exception on failure. */
	static function send( $m, $header, $body ) {
		$o   = CE_SMTP::o();
		$key = self::key( $o );
		if ( '' === $key ) {
			self::fail( 'No API key is saved for ' . self::PROVIDERS[ $o['mailer'] ][0] . ', or it can no longer be decrypted. Enter it again in Settings › Email Connector.' );
		}
		$msg = self::message( $m );
		switch ( $o['mailer'] ) {
			case 'sendgrid':
				$r = self::sendgrid( $msg, $key, $o );
				break;
			case 'mailgun':
				$r = self::mailgun( $msg, $key, $o );
				break;
			case 'postmark':
				$r = self::postmark( $msg, $key, $o );
				break;
			case 'brevo':
				$r = self::brevo( $msg, $key );
				break;
			case 'ses':
				$r = self::ses( $msg, $key, $o, $m->getSentMIMEMessage() );
				break;
			case 'resend':
				$r = self::resend( $msg, $key );
				break;
			default:
				self::fail( 'Unknown email connector.' );
		}
		return self::check( $r, $o['mailer'], $key );
	}

	/** The message WordPress built, in a neutral shape the providers below translate. */
	private static function message( $m ) {
		$list = function ( $a ) {
			$out = [];
			foreach ( (array) $a as $x ) {
				$out[] = [ 'email' => (string) $x[0], 'name' => (string) ( $x[1] ?? '' ) ];
			}
			return $out;
		};
		$html = 'text/html' === $m->ContentType;
		$att  = [];
		foreach ( $m->getAttachments() as $a ) {
			// [0] path or data, [1] filename, [2] name, [3] encoding, [4] type, [5] is string, [6] disposition, [7] cid
			$data = $a[5] ? $a[0] : @file_get_contents( $a[0] ); // phpcs:ignore
			if ( false === $data ) {
				self::fail( 'An attachment could not be read: ' . basename( (string) $a[1] ) );
			}
			$att[] = [ 'name' => (string) ( $a[2] ?: $a[1] ), 'type' => (string) ( $a[4] ?: 'application/octet-stream' ), 'data' => base64_encode( $data ), 'inline' => 'inline' === $a[6], 'cid' => (string) $a[7] ]; // phpcs:ignore
		}
		$headers = [];
		foreach ( $m->getCustomHeaders() as $h ) {
			$n = trim( (string) $h[0] );
			if ( '' !== $n && ! in_array( strtolower( $n ), [ 'from', 'to', 'cc', 'bcc', 'reply-to', 'subject', 'content-type', 'mime-version', 'content-transfer-encoding' ], true ) ) {
				$headers[ $n ] = (string) $h[1];
			}
		}
		$reply = $list( $m->getReplyToAddresses() );
		return [
			'from'    => [ 'email' => (string) $m->From, 'name' => (string) $m->FromName ],
			'to'      => $list( $m->getToAddresses() ),
			'cc'      => $list( $m->getCcAddresses() ),
			'bcc'     => $list( $m->getBccAddresses() ),
			'reply'   => $reply ? $reply[0] : null,
			'subject' => (string) $m->Subject,
			'html'    => $html ? (string) $m->Body : '',
			'text'    => $html ? (string) $m->AltBody : (string) $m->Body,
			'att'     => $att,
			'headers' => $headers,
		];
	}

	private static function fmt( $a ) {
		return '' !== $a['name'] ? '"' . str_replace( [ '"', '\\' ], '', $a['name'] ) . '" <' . $a['email'] . '>' : $a['email'];
	}

	private static function emails( $l ) {
		return array_map( function ( $a ) {
			return self::fmt( $a );
		}, $l );
	}

	private static function post( $url, $headers, $body, $label ) {
		$args = [ 'timeout' => 20, 'redirection' => 0, 'sslverify' => true, 'headers' => $headers, 'body' => $body, 'user-agent' => 'Core Essentials/' . CE_VERSION . '; ' . home_url() ];
		if ( null !== self::$debug ) {
			self::$debug[] = 'POST ' . $url . ' (' . $label . ')';
		}
		return wp_remote_post( $url, $args );
	}

	private static function json( $url, $headers, $data, $label ) {
		return self::post( $url, $headers + [ 'Content-Type' => 'application/json', 'Accept' => 'application/json' ], wp_json_encode( $data ), $label );
	}

	/* ------------------------------------------------------------- providers */

	private static function sendgrid( $msg, $key, $o ) {
		$p = [ 'to' => array_map( [ __CLASS__, 'sg_addr' ], $msg['to'] ) ];
		foreach ( [ 'cc', 'bcc' ] as $k ) {
			if ( $msg[ $k ] ) {
				$p[ $k ] = array_map( [ __CLASS__, 'sg_addr' ], $msg[ $k ] );
			}
		}
		$d = [ 'personalizations' => [ $p ], 'from' => self::sg_addr( $msg['from'] ), 'subject' => $msg['subject'], 'content' => [] ];
		if ( '' !== $msg['text'] ) {
			$d['content'][] = [ 'type' => 'text/plain', 'value' => $msg['text'] ];
		}
		if ( '' !== $msg['html'] ) {
			$d['content'][] = [ 'type' => 'text/html', 'value' => $msg['html'] ];
		}
		if ( ! $d['content'] ) {
			$d['content'][] = [ 'type' => 'text/plain', 'value' => ' ' ];
		}
		if ( $msg['reply'] ) {
			$d['reply_to'] = self::sg_addr( $msg['reply'] );
		}
		if ( $msg['headers'] ) {
			$d['headers'] = $msg['headers'];
		}
		foreach ( $msg['att'] as $a ) {
			$d['attachments'][] = array_filter( [ 'content' => $a['data'], 'filename' => $a['name'], 'type' => $a['type'], 'disposition' => $a['inline'] ? 'inline' : 'attachment', 'content_id' => $a['inline'] ? $a['cid'] : '' ] );
		}
		$host = 'eu' === $o['api_region'] ? 'https://api.eu.sendgrid.com' : 'https://api.sendgrid.com';
		return self::json( $host . '/v3/mail/send', [ 'Authorization' => 'Bearer ' . $key ], $d, 'SendGrid' );
	}

	static function sg_addr( $a ) {
		return '' !== $a['name'] ? [ 'email' => $a['email'], 'name' => $a['name'] ] : [ 'email' => $a['email'] ];
	}

	private static function mailgun( $msg, $key, $o ) {
		$f = [ [ 'from', self::fmt( $msg['from'] ) ], [ 'subject', $msg['subject'] ] ];
		foreach ( [ 'to', 'cc', 'bcc' ] as $k ) {
			if ( $msg[ $k ] ) {
				$f[] = [ $k, implode( ', ', self::emails( $msg[ $k ] ) ) ];
			}
		}
		if ( '' !== $msg['text'] ) {
			$f[] = [ 'text', $msg['text'] ];
		}
		if ( '' !== $msg['html'] ) {
			$f[] = [ 'html', $msg['html'] ];
		}
		if ( $msg['reply'] ) {
			$f[] = [ 'h:Reply-To', self::fmt( $msg['reply'] ) ];
		}
		foreach ( $msg['headers'] as $n => $v ) {
			$f[] = [ 'h:' . $n, $v ];
		}
		$b    = 'ce' . wp_generate_password( 24, false );
		$body = '';
		foreach ( $f as $x ) {
			$body .= "--$b\r\nContent-Disposition: form-data; name=\"" . $x[0] . "\"\r\n\r\n" . $x[1] . "\r\n";
		}
		foreach ( $msg['att'] as $a ) {
			$body .= "--$b\r\nContent-Disposition: form-data; name=\"" . ( $a['inline'] ? 'inline' : 'attachment' ) . '"; filename="' . str_replace( [ '"', "\r", "\n" ], '', $a['inline'] && $a['cid'] ? $a['cid'] : $a['name'] ) . "\"\r\nContent-Type: " . $a['type'] . "\r\n\r\n" . base64_decode( $a['data'] ) . "\r\n"; // phpcs:ignore
		}
		$body .= "--$b--\r\n";
		$host  = 'eu' === $o['api_region'] ? 'https://api.eu.mailgun.net' : 'https://api.mailgun.net';
		return self::post( $host . '/v3/' . rawurlencode( trim( $o['api_domain'] ) ) . '/messages', [ 'Authorization' => 'Basic ' . base64_encode( 'api:' . $key ), 'Content-Type' => 'multipart/form-data; boundary=' . $b ], $body, 'Mailgun' ); // phpcs:ignore
	}

	private static function postmark( $msg, $key, $o ) {
		$d = [ 'From' => self::fmt( $msg['from'] ), 'To' => implode( ', ', self::emails( $msg['to'] ) ), 'Subject' => $msg['subject'], 'MessageStream' => $o['api_stream'] ?: 'outbound' ];
		foreach ( [ 'cc' => 'Cc', 'bcc' => 'Bcc' ] as $k => $n ) {
			if ( $msg[ $k ] ) {
				$d[ $n ] = implode( ', ', self::emails( $msg[ $k ] ) );
			}
		}
		if ( '' !== $msg['html'] ) {
			$d['HtmlBody'] = $msg['html'];
		}
		if ( '' !== $msg['text'] || '' === $msg['html'] ) {
			$d['TextBody'] = $msg['text'];
		}
		if ( $msg['reply'] ) {
			$d['ReplyTo'] = self::fmt( $msg['reply'] );
		}
		foreach ( $msg['headers'] as $n => $v ) {
			$d['Headers'][] = [ 'Name' => $n, 'Value' => $v ];
		}
		foreach ( $msg['att'] as $a ) {
			$d['Attachments'][] = array_filter( [ 'Name' => $a['name'], 'Content' => $a['data'], 'ContentType' => $a['type'], 'ContentID' => $a['inline'] && $a['cid'] ? 'cid:' . $a['cid'] : '' ] );
		}
		return self::json( 'https://api.postmarkapp.com/email', [ 'X-Postmark-Server-Token' => $key ], $d, 'Postmark' );
	}

	private static function brevo( $msg, $key ) {
		$addr = function ( $a ) {
			return '' !== $a['name'] ? [ 'email' => $a['email'], 'name' => $a['name'] ] : [ 'email' => $a['email'] ];
		};
		$d = [ 'sender' => $addr( $msg['from'] ), 'to' => array_map( $addr, $msg['to'] ), 'subject' => $msg['subject'] ];
		foreach ( [ 'cc', 'bcc' ] as $k ) {
			if ( $msg[ $k ] ) {
				$d[ $k ] = array_map( $addr, $msg[ $k ] );
			}
		}
		if ( '' !== $msg['html'] ) {
			$d['htmlContent'] = $msg['html'];
		}
		if ( '' !== $msg['text'] || '' === $msg['html'] ) {
			$d['textContent'] = '' !== $msg['text'] ? $msg['text'] : ' ';
		}
		if ( $msg['reply'] ) {
			$d['replyTo'] = $addr( $msg['reply'] );
		}
		if ( $msg['headers'] ) {
			$d['headers'] = $msg['headers'];
		}
		foreach ( $msg['att'] as $a ) {
			$d['attachment'][] = [ 'content' => $a['data'], 'name' => $a['name'] ];
		}
		return self::json( 'https://api.brevo.com/v3/smtp/email', [ 'api-key' => $key ], $d, 'Brevo' );
	}

	private static function resend( $msg, $key ) {
		$d = [ 'from' => self::fmt( $msg['from'] ), 'to' => self::emails( $msg['to'] ), 'subject' => $msg['subject'] ];
		foreach ( [ 'cc', 'bcc' ] as $k ) {
			if ( $msg[ $k ] ) {
				$d[ $k ] = self::emails( $msg[ $k ] );
			}
		}
		if ( '' !== $msg['html'] ) {
			$d['html'] = $msg['html'];
		}
		if ( '' !== $msg['text'] || '' === $msg['html'] ) {
			$d['text'] = $msg['text'];
		}
		if ( $msg['reply'] ) {
			$d['reply_to'] = self::fmt( $msg['reply'] );
		}
		if ( $msg['headers'] ) {
			$d['headers'] = $msg['headers'];
		}
		foreach ( $msg['att'] as $a ) {
			$d['attachments'][] = array_filter( [ 'filename' => $a['name'], 'content' => $a['data'], 'content_type' => $a['type'], 'content_id' => $a['inline'] ? $a['cid'] : '' ] );
		}
		return self::json( 'https://api.resend.com/emails', [ 'Authorization' => 'Bearer ' . $key ], $d, 'Resend' );
	}

	/** Amazon SES v2 SendEmail with the raw MIME message PHPMailer built, signed with AWS Signature Version 4. */
	private static function ses( $msg, $secret, $o, $mime ) {
		$region = $o['api_region'];
		$host   = 'email.' . $region . '.amazonaws.com'; // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- the Amazon SES address mail is sent to; no file is loaded from it
		$dest   = [ 'ToAddresses' => self::emails( $msg['to'] ) ];
		if ( $msg['cc'] ) {
			$dest['CcAddresses'] = self::emails( $msg['cc'] );
		}
		if ( $msg['bcc'] ) {
			$dest['BccAddresses'] = self::emails( $msg['bcc'] );
		}
		$payload = wp_json_encode( [ 'FromEmailAddress' => self::fmt( $msg['from'] ), 'Destination' => $dest, 'Content' => [ 'Raw' => [ 'Data' => base64_encode( $mime ) ] ] ] ); // phpcs:ignore
		$path    = '/v2/email/outbound-emails';
		$amz     = gmdate( 'Ymd\THis\Z' );
		$hash    = hash( 'sha256', $payload );
		$auth    = self::sigv4( $host, $region, $path, $hash, trim( $o['api_id'] ), $secret, $amz );
		return self::post( 'https://' . $host . $path, [ 'Content-Type' => 'application/json', 'X-Amz-Date' => $amz, 'X-Amz-Content-Sha256' => $hash, 'Authorization' => $auth ], $payload, 'Amazon SES' );
	}

	/** AWS Signature Version 4 for a JSON POST to SES. Returns the Authorization header. */
	static function sigv4( $host, $region, $path, $hash, $id, $secret, $amz ) {
		$day   = substr( $amz, 0, 8 );
		$canon = "POST\n$path\n\ncontent-type:application/json\nhost:$host\nx-amz-content-sha256:$hash\nx-amz-date:$amz\n\ncontent-type;host;x-amz-content-sha256;x-amz-date\n$hash";
		$scope = "$day/$region/ses/aws4_request";
		$sts   = "AWS4-HMAC-SHA256\n$amz\n$scope\n" . hash( 'sha256', $canon );
		$k     = hash_hmac( 'sha256', 'aws4_request', hash_hmac( 'sha256', 'ses', hash_hmac( 'sha256', $region, hash_hmac( 'sha256', $day, 'AWS4' . $secret, true ), true ), true ), true );
		return 'AWS4-HMAC-SHA256 Credential=' . $id . '/' . $scope . ', SignedHeaders=content-type;host;x-amz-content-sha256;x-amz-date, Signature=' . hash_hmac( 'sha256', $sts, $k );
	}

	/* --------------------------------------------------------------- results */

	private static function check( $r, $who, $key ) {
		$label = self::PROVIDERS[ $who ][0];
		if ( is_wp_error( $r ) ) {
			self::fail( $label . ' could not be reached: ' . $r->get_error_message() . ' Your host may block outgoing HTTPS requests.', $key );
		}
		$code = (int) wp_remote_retrieve_response_code( $r );
		$body = (string) wp_remote_retrieve_body( $r );
		if ( null !== self::$debug ) {
			self::$debug[] = '→ ' . $code . ' ' . wp_remote_retrieve_response_message( $r );
			self::$debug[] = mb_substr( CE_SMTP::scrub( $body, null, null, $key ), 0, 800 );
		}
		$j = json_decode( $body, true );
		if ( $code >= 200 && $code < 300 && ! ( 'postmark' === $who && ! empty( $j['ErrorCode'] ) ) ) {
			return true;
		}
		$why = '';
		if ( is_array( $j ) ) {
			if ( isset( $j['errors'][0]['message'] ) ) {
				$why = $j['errors'][0]['message'];
			} elseif ( isset( $j['message'] ) ) {
				$why = is_string( $j['message'] ) ? $j['message'] : wp_json_encode( $j['message'] );
			} elseif ( isset( $j['Message'] ) ) {
				$why = $j['Message'];
			}
		}
		$why = $why ?: trim( wp_strip_all_tags( $body ) ) ?: wp_remote_retrieve_response_message( $r );
		$tip = in_array( $code, [ 401, 403 ], true ) ? ' Check the API key' . ( 'ses' === $who ? ', access key ID and region' : '' ) . ', and that the From address belongs to a sender or domain verified with ' . $label . '.' : '';
		$why = rtrim( mb_substr( $why, 0, 300 ), '. ' ) . '.';
		self::fail( $label . ' refused the email (' . $code . '): ' . $why . $tip, $key );
	}

	private static function fail( $text, $key = '' ) {
		throw new PHPMailer\PHPMailer\Exception( CE_SMTP::scrub( $text, null, null, $key ) ); // phpcs:ignore
	}
}
