<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CE_Forms {

	const TYPES = [ 'text', 'email', 'textarea', 'number', 'tel', 'url', 'date', 'select', 'radio', 'checkbox', 'consent', 'file', 'hidden', 'heading', 'paragraph' ];

	static function init() {
		add_shortcode( 'cooper_form', [ __CLASS__, 'shortcode' ] );
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'register_assets' ], 5 );
		CE_Elementor::init(); // a Core Form widget for Elementor; does nothing without Elementor
		add_action( 'wp_ajax_ce_form_submit', [ __CLASS__, 'submit' ] );
		add_action( 'wp_ajax_nopriv_ce_form_submit', [ __CLASS__, 'submit' ] );
		add_action( 'wp_ajax_ce_form_save', [ __CLASS__, 'ajax_save' ] );
		add_action( 'admin_post_ce_form_action', [ __CLASS__, 'form_action' ] );
		add_action( 'admin_post_ce_entries_bulk', [ __CLASS__, 'entries_bulk' ] );
		add_action( 'admin_post_ce_entries_export', [ __CLASS__, 'export' ] );
		// Attachments: every download is checked against the visitor's login and entry permissions.
		add_action( 'admin_post_ce_entry_file', [ __CLASS__, 'download' ] );
		add_action( 'admin_post_nopriv_ce_entry_file', [ __CLASS__, 'download' ] );
		add_action( 'admin_post_ce_entry_legacy', [ __CLASS__, 'download_legacy' ] );
		add_action( 'admin_post_nopriv_ce_entry_legacy', [ __CLASS__, 'download_legacy' ] );
		add_action( 'admin_post_ce_forms_migrate', [ __CLASS__, 'migrate' ] );
		add_action( 'admin_notices', [ __CLASS__, 'admin_notices' ] );
		add_action( 'ce_admin_assets', [ __CLASS__, 'assets' ] );
		add_action( 'ce_forms_purge', [ __CLASS__, 'purge_old' ] );
		add_action( 'ce_forms_purge', [ 'CE_Throttle', 'purge' ] );
	}

	/* ----------------------------------------------------------------- data */

	static function opts() {
		return CE::opt( 'forms_opt', [
			'store_ip' => 0, 'retention' => 0, 'blocked' => '', 'rate' => 5,
			'rate_ip_hour' => 30, 'rate_form_hour' => 0,
			'file_types' => CE_Files::DEFAULT_TYPES, 'max_file_mb' => 5, 'max_request_mb' => 10, 'quota_mb' => 500, 'upload_ip_mb' => 50,
			'auto_per_address' => 3, 'auto_per_hour' => 50,
			'proxies' => '', 'ip_header' => '',
		] );
	}

	/** Shown to visitors when a form cannot take submissions because of how it is set up. */
	const UNAVAILABLE = 'This form can’t accept messages right now. Please try again later, or contact us another way.';

	/* -------------------------------------------------------------- captcha */

	/** provider => [ name, verify URL, token field, where to get keys ] */
	const CAPTCHA = [
		'turnstile'  => [ 'Cloudflare Turnstile', 'https://challenges.cloudflare.com/turnstile/v0/siteverify', 'cf-turnstile-response', 'https://dash.cloudflare.com/?to=/:account/turnstile' ], // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- the captcha provider's verification address; no file is loaded from it
		'recaptcha2' => [ 'reCAPTCHA v2', 'https://www.google.com/recaptcha/api/siteverify', 'g-recaptcha-response', 'https://www.google.com/recaptcha/admin/create' ],
		'recaptcha3' => [ 'reCAPTCHA v3', 'https://www.google.com/recaptcha/api/siteverify', 'g-recaptcha-response', 'https://www.google.com/recaptcha/admin/create' ],
		'hcaptcha'   => [ 'hCaptcha', 'https://api.hcaptcha.com/siteverify', 'h-captcha-response', 'https://dashboard.hcaptcha.com/sites' ],
	];

	static function captcha_opts() {
		$d = [ 'provider' => 'none', 'scope' => 'all', 'exclude' => [], 'skip_logged_in' => 1, 'theme' => 'auto', 'size' => 'normal', 'appearance' => 'always', 'v3_score' => 0.5, 'v3_low' => 'block', 'fail' => 'block' ]; // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- a list of pages to skip, not a query
		foreach ( array_keys( self::CAPTCHA ) as $p ) {
			$d[ $p . '_site' ]   = '';
			$d[ $p . '_secret' ] = '';
		}
		return CE::opt( 'forms_captcha', $d );
	}

	/** Secret keys can also live in wp-config.php, e.g. define( 'CE_TURNSTILE_SECRET', '…' ). */
	static function captcha_secret( $p, $g ) {
		$c = 'CE_' . strtoupper( $p ) . '_SECRET';
		if ( defined( $c ) && constant( $c ) ) {
			return trim( (string) constant( $c ) );
		}
		return trim( (string) CE_Vault::open( (string) ( $g[ $p . '_secret' ] ?? '' ), 'captcha.' . $p . '_secret' ) ); // sealed at rest
	}

	static function captcha_ready( $p, $g = null ) {
		$g = $g ?: self::captcha_opts();
		return isset( self::CAPTCHA[ $p ] ) && '' !== trim( (string) $g[ $p . '_site' ] ) && '' !== self::captcha_secret( $p, $g );
	}

	/** Providers with both keys filled in: slug => name */
	static function captcha_configured() {
		$g   = self::captcha_opts();
		$out = [];
		foreach ( self::CAPTCHA as $p => $c ) {
			if ( self::captcha_ready( $p, $g ) ) {
				$out[ $p ] = $c[0];
			}
		}
		return $out;
	}

	/**
	 * The captcha a form should use right now, or null. Site-wide rules first, then the form's own settings.
	 * When a captcha is required but cannot work (no provider, missing keys, keys the provider rejected), the
	 * result carries 'misconfigured' => reason, and the form refuses submissions instead of going unprotected.
	 */
	static function captcha_for( $form ) {
		$g    = self::captcha_opts();
		$s    = $form->config['settings'];
		$mode = $s['captcha'] ?? 'default';
		if ( 'off' === $mode ) {
			return null;
		}
		$on = 'on' === $mode || ( 'all' === $g['scope'] && ! in_array( (int) $form->id, array_map( 'intval', (array) $g['exclude'] ), true ) );
		if ( ! $on || ( $g['skip_logged_in'] && is_user_logged_in() ) ) {
			return null;
		}
		$p = ! empty( $s['captcha_provider'] ) ? $s['captcha_provider'] : $g['provider'];
		if ( ! isset( self::CAPTCHA[ $p ] ) ) {
			// "Off" site-wide only switches the captcha off for forms that follow the site-wide setting.
			return 'on' === $mode ? [ 'p' => '', 'misconfigured' => 'This form is set to always use a captcha, but no captcha provider is chosen.' ] : null;
		}
		if ( ! self::captcha_ready( $p, $g ) ) {
			return [ 'p' => $p, 'misconfigured' => self::CAPTCHA[ $p ][0] . ' is required for this form, but its site key or secret key is missing.' ];
		}
		$health = self::captcha_health( $p );
		if ( $health ) {
			return [ 'p' => $p, 'misconfigured' => self::CAPTCHA[ $p ][0] . ' rejected the keys (' . $health . '). Check the site key and secret key.' ];
		}
		$score = ( isset( $s['captcha_score'] ) && '' !== $s['captcha_score'] ) ? (float) $s['captcha_score'] : (float) $g['v3_score'];
		return [
			'p' => $p, 'site' => trim( $g[ $p . '_site' ] ), 'secret' => self::captcha_secret( $p, $g ), 'theme' => $g['theme'], 'size' => $g['size'],
			'appearance' => $g['appearance'], 'score' => max( 0.1, min( 0.9, $score ) ), 'low' => $g['v3_low'], 'fail' => $g['fail'],
		];
	}

	/** A configuration error the provider reported for these keys, or ''. Cleared by a successful check or by saving keys. */
	static function captcha_health( $p ) {
		$h = get_option( 'ce_captcha_health', [] );
		return is_array( $h ) && ! empty( $h[ $p ]['code'] ) ? (string) $h[ $p ]['code'] : '';
	}

	static function set_captcha_health( $p, $code ) {
		$h = get_option( 'ce_captcha_health', [] );
		$h = is_array( $h ) ? $h : [];
		if ( $code ) {
			$h[ $p ] = [ 'code' => sanitize_key( $code ), 'time' => time() ];
		} elseif ( isset( $h[ $p ] ) ) {
			unset( $h[ $p ] );
		} else {
			return;
		}
		update_option( 'ce_captcha_health', $h, false );
	}

	/** Hosts a solved challenge may come from. */
	static function captcha_hosts() {
		$hosts = array_filter( [ wp_parse_url( home_url(), PHP_URL_HOST ), wp_parse_url( site_url(), PHP_URL_HOST ) ] );
		return array_values( array_unique( array_map( 'strtolower', (array) apply_filters( 'ce_captcha_hostnames', $hosts ) ) ) );
	}

	/**
	 * Judge a provider's siteverify reply. Pure, so it can be tested without the network.
	 * @return array [ ok, spam, message, config_error ]
	 */
	static function captcha_judge( $cap, $j ) {
		$no     = function ( $msg, $cfg = '' ) {
			return [ 'ok' => false, 'spam' => false, 'message' => $msg, 'config_error' => $cfg ];
		};
		$codes  = array_map( 'strval', (array) ( $j['error-codes'] ?? [] ) );
		$config = array_values( array_intersect( $codes, [ 'missing-input-secret', 'invalid-input-secret', 'invalid-keys', 'sitekey-secret-mismatch', 'invalid-sitekey', 'missing-sitekey' ] ) );
		if ( $config ) {
			return $no( self::UNAVAILABLE, $config[0] );
		}
		if ( ! is_array( $j ) || true !== ( $j['success'] ?? null ) ) {
			return $no( 'The anti-spam check failed or expired. Please try again.' );
		}
		if ( ! empty( $j['hostname'] ) && ! in_array( strtolower( (string) $j['hostname'] ), self::captcha_hosts(), true ) ) {
			return $no( 'The anti-spam check was completed for a different website. Please reload the page and try again.' );
		}
		$want = (string) ( $cap['action'] ?? 'ce_form' ); // a token solved for one form can't be spent on another
		if ( 'turnstile' === $cap['p'] && isset( $j['action'] ) && $want !== $j['action'] ) {
			return $no( 'The anti-spam check failed or expired. Please try again.' );
		}
		if ( 'recaptcha3' === $cap['p'] ) {
			$score = (float) ( $j['score'] ?? 0 );
			if ( $want !== ( $j['action'] ?? '' ) ) {
				return $no( 'The anti-spam check failed or expired. Please try again.' );
			}
			if ( $score < $cap['score'] ) {
				return 'spam' === $cap['low']
					? [ 'ok' => true, 'spam' => true, 'message' => '', 'config_error' => '' ]
					: $no( 'We could not confirm you are human. Please try again, or contact us another way.' );
			}
		}
		return [ 'ok' => true, 'spam' => false, 'message' => '', 'config_error' => '' ];
	}

	/** @return array [ ok => bool, spam => bool, message => string ] */
	static function captcha_verify( $cap ) {
		$token = sanitize_text_field( wp_unslash( $_POST[ self::CAPTCHA[ $cap['p'] ][2] ] ?? '' ) ); // phpcs:ignore
		if ( '' === $token || strlen( $token ) > 4096 ) {
			return [ 'ok' => false, 'spam' => false, 'message' => 'Please complete the anti-spam check.' ];
		}
		$body = [ 'secret' => $cap['secret'], 'response' => $token, 'remoteip' => self::ip() ];
		if ( 'hcaptcha' === $cap['p'] ) {
			$body['sitekey'] = $cap['site'];
		}
		$r = wp_remote_post( self::CAPTCHA[ $cap['p'] ][1], [ 'timeout' => 8, 'body' => $body ] );
		if ( is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) ) {
			// The service is down: the owner chose whether to ask for a retry or to accept and file as spam.
			return 'spam' === $cap['fail']
				? [ 'ok' => true, 'spam' => true, 'message' => '' ]
				: [ 'ok' => false, 'spam' => false, 'message' => 'We could not run the anti-spam check just now. Please try again in a moment.' ];
		}
		$v = self::captcha_judge( $cap, json_decode( wp_remote_retrieve_body( $r ), true ) );
		if ( $v['config_error'] ) {
			self::set_captcha_health( $cap['p'], $v['config_error'] ); // shown to administrators; the form stops taking submissions
		} elseif ( $v['ok'] ) {
			self::set_captcha_health( $cap['p'], '' );
		}
		return $v;
	}

	static function blank() {
		return [
			'fields'   => [],
			'settings' => [ 'submit' => 'Send message', 'success' => 'Thanks, your message has been sent.', 'redirect' => '', 'store' => 1, 'honeypot' => 1, 'captcha' => 'default', 'captcha_provider' => '', 'captcha_score' => '', 'theme' => 'inherit', 'label_pos' => 'top', 'after' => 'reset' ],
			'notify'   => [ 'enabled' => 1, 'to' => get_option( 'admin_email' ), 'subject' => 'New submission: {form_title}', 'reply_to' => '', 'message' => '{all_fields}', 'sender' => 'default', 'from_name' => '', 'from_email' => '', 'reply_email' => '', 'auto' => 0, 'auto_field' => '', 'auto_subject' => 'We received your message', 'auto_message' => 'Thanks for getting in touch. We will reply as soon as we can.' ],
		];
	}

	static function get( $id ) {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . CE::t( 'forms' ) . ' WHERE id=%d', $id ) ); // phpcs:ignore
		if ( ! $r ) {
			return null;
		}
		$c = json_decode( $r->config, true );
		$b = self::blank();
		$r->config = [
			'fields'   => is_array( $c['fields'] ?? null ) ? $c['fields'] : [],
			'settings' => array_merge( $b['settings'], (array) ( $c['settings'] ?? [] ) ),
			'notify'   => array_merge( $b['notify'], (array) ( $c['notify'] ?? [] ) ),
		];
		return $r;
	}

	static function sanitize_config( $in ) {
		$b   = self::blank();
		$out = [ 'fields' => [], 'settings' => $b['settings'], 'notify' => $b['notify'] ];
		$used = [];
		foreach ( (array) ( $in['fields'] ?? [] ) as $f ) {
			$type = $f['type'] ?? '';
			if ( ! in_array( $type, self::TYPES, true ) ) {
				continue;
			}
			$name = sanitize_key( $f['name'] ?? '' ) ?: 'field';
			$base = $name;
			$i    = 2;
			while ( isset( $used[ $name ] ) ) {
				$name = $base . '_' . $i++;
			}
			$used[ $name ] = 1;
			$cond = (array) ( $f['cond'] ?? [] );
			$out['fields'][] = [
				'id'          => sanitize_key( $f['id'] ?? uniqid( 'f' ) ),
				'type'        => $type,
				'label'       => sanitize_text_field( $f['label'] ?? '' ),
				'name'        => $name,
				'placeholder' => sanitize_text_field( $f['placeholder'] ?? '' ),
				'help'        => sanitize_text_field( $f['help'] ?? '' ),
				'default'     => sanitize_text_field( $f['default'] ?? '' ),
				'required'    => ! empty( $f['required'] ),
				'width'       => in_array( $f['width'] ?? '', [ 'full', 'half', 'third' ], true ) ? $f['width'] : 'full',
				'options'     => sanitize_textarea_field( $f['options'] ?? '' ),
				'content'     => wp_kses_post( $f['content'] ?? '' ),
				'links'       => 'consent' === $type ? self::clean_links( $f['links'] ?? [] ) : [],
				'cond'        => [
					'field' => sanitize_key( $cond['field'] ?? '' ),
					'op'    => in_array( $cond['op'] ?? '', [ 'is', 'is_not', 'filled' ], true ) ? $cond['op'] : 'is',
					'val'   => sanitize_text_field( $cond['val'] ?? '' ),
				],
			];
		}
		$s = (array) ( $in['settings'] ?? [] );
		$out['settings'] = [
			'submit'    => sanitize_text_field( $s['submit'] ?? $b['settings']['submit'] ),
			'success'   => sanitize_textarea_field( $s['success'] ?? $b['settings']['success'] ),
			'redirect'  => esc_url_raw( $s['redirect'] ?? '' ),
			'store'     => CE::b( $s['store'] ?? 1 ),
			'honeypot'  => CE::b( $s['honeypot'] ?? 1 ),
			'captcha'   => in_array( $s['captcha'] ?? '', [ 'default', 'on', 'off' ], true ) ? $s['captcha'] : 'default',
			'captcha_provider' => isset( self::CAPTCHA[ $s['captcha_provider'] ?? '' ] ) ? $s['captcha_provider'] : '',
			'captcha_score'    => ( isset( $s['captcha_score'] ) && '' !== $s['captcha_score'] ) ? (string) max( 0.1, min( 0.9, round( (float) $s['captcha_score'], 1 ) ) ) : '',
			'theme'     => in_array( $s['theme'] ?? '', [ 'inherit', 'light', 'dark', 'blue', 'glass' ], true ) ? $s['theme'] : 'inherit',
			'label_pos' => in_array( $s['label_pos'] ?? '', [ 'top', 'inside' ], true ) ? $s['label_pos'] : 'top',
			'after'     => 'hide' === ( $s['after'] ?? '' ) ? 'hide' : 'reset', // hide: only the success message stays
		];
		$n = (array) ( $in['notify'] ?? [] );
		$out['notify'] = [
			'enabled'       => CE::b( $n['enabled'] ?? 0 ),
			'to'            => sanitize_text_field( $n['to'] ?? '' ),
			'subject'       => sanitize_text_field( $n['subject'] ?? '' ),
			'reply_to'      => sanitize_key( $n['reply_to'] ?? '' ),
			'message'       => wp_kses_post( $n['message'] ?? '{all_fields}' ),
			'sender'        => in_array( $n['sender'] ?? '', [ 'noreply', 'custom' ], true ) ? $n['sender'] : 'default',
			'from_name'     => sanitize_text_field( $n['from_name'] ?? '' ),
			'from_email'    => sanitize_email( $n['from_email'] ?? '' ),
			'reply_email'   => sanitize_email( $n['reply_email'] ?? '' ),
			'auto'          => CE::b( $n['auto'] ?? 0 ),
			'auto_field'    => sanitize_key( $n['auto_field'] ?? '' ),
			'auto_subject'  => sanitize_text_field( $n['auto_subject'] ?? '' ),
			'auto_message'  => wp_kses_post( $n['auto_message'] ?? '' ),
		];
		return $out;
	}

	static function ajax_save() {
		CE::ajax_check( 'forms' );
		global $wpdb;
		$id      = (int) ( $_POST['id'] ?? 0 ); // phpcs:ignore
		$payload = json_decode( is_string( $_POST['payload'] ?? null ) ? wp_unslash( $_POST['payload'] ) : '', true ); // phpcs:ignore
		if ( ! is_array( $payload ) ) {
			wp_send_json_error( [ 'message' => 'Could not read the form.' ] );
		}
		$title  = sanitize_text_field( $payload['title'] ?? '' ) ?: 'Untitled form';
		$config = wp_json_encode( self::sanitize_config( $payload ) );
		$now    = current_time( 'mysql' );
		if ( $id && self::get( $id ) ) {
			$wpdb->update( CE::t( 'forms' ), [ 'title' => $title, 'config' => $config, 'updated' => $now ], [ 'id' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table
		} else {
			$wpdb->insert( CE::t( 'forms' ), [ 'title' => $title, 'config' => $config, 'status' => 'active', 'created' => $now, 'updated' => $now ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table
			$id = (int) $wpdb->insert_id;
		}
		if ( CE::enabled( 'perf' ) ) {
			CE_Perf::purge();
		}
		wp_send_json_success( [ 'id' => $id, 'url' => CE::url( 'ce-forms', [ 'action' => 'edit', 'id' => $id ] ) ] );
	}

	static function form_action() {
		check_admin_referer( 'ce_form_action' );
		if ( ! current_user_can( 'ce_forms' ) ) {
			wp_die( 'Not allowed', 403 );
		}
		global $wpdb;
		$id = (int) ( $_GET['id'] ?? 0 ); // phpcs:ignore
		$do = sanitize_key( $_GET['do'] ?? '' ); // phpcs:ignore
		$f  = self::get( $id );
		$msg = 'saved';
		if ( $f ) {
			if ( 'delete' === $do ) {
				// Deleting a form deletes its entries and their files, so it needs the right to manage entries too.
				$has = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . CE::t( 'entries' ) . ' WHERE form_id=%d', $id ) ); // phpcs:ignore
				if ( $has && ! current_user_can( 'ce_entries' ) ) {
					wp_safe_redirect( CE::url( 'ce-forms', [ 'ce_err' => 'This form has entries. Only people who can manage form entries can delete it' ] ) );
					exit;
				}
				CE_Files::delete_for_rows( $wpdb->get_results( $wpdb->prepare( 'SELECT id, files FROM ' . CE::t( 'entries' ) . ' WHERE form_id=%d AND files IS NOT NULL', $id ) ) ); // phpcs:ignore
				$wpdb->delete( CE::t( 'forms' ), [ 'id' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table
				$wpdb->delete( CE::t( 'entries' ), [ 'form_id' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table
				CE::bust_entries();
				$msg = 'deleted';
			} elseif ( 'duplicate' === $do ) {
				$now = current_time( 'mysql' );
				$wpdb->insert( CE::t( 'forms' ), [ 'title' => $f->title . ' (copy)', 'config' => wp_json_encode( $f->config ), 'status' => 'active', 'created' => $now, 'updated' => $now ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table
				$msg = 'created';
			} elseif ( 'toggle' === $do ) {
				$wpdb->update( CE::t( 'forms' ), [ 'status' => 'active' === $f->status ? 'paused' : 'active' ], [ 'id' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table
				$msg = 'updated';
			}
		}
		wp_safe_redirect( CE::url( 'ce-forms', [ 'ce_msg' => $msg ] ) );
		exit;
	}

	/* ------------------------------------------------------------ front end */

	/** Registered early so page builders that draw forms after the page has loaded (Elementor's editor) can use them. */
	static function register_assets() {
		if ( wp_script_is( 'ce-forms', 'registered' ) ) {
			return;
		}
		CE::register_style( 'ce-front', 'front.css' );
		wp_register_script( 'ce-forms', CE::asset( 'js/forms.js' ), [], CE_VERSION, [ 'in_footer' => true, 'strategy' => 'defer' ] );
		wp_localize_script( 'ce-forms', 'CE_FORMS', [ 'ajax' => admin_url( 'admin-ajax.php' ) ] );
	}

	/**
	 * [cooper_form id="3"]. theme and submit are optional overrides for one placement (the Elementor widget uses them):
	 * theme is one of inherit, light, dark, blue, glass; submit is the button's text.
	 */
	static function shortcode( $atts ) {
		$a = shortcode_atts( [ 'id' => 0, 'theme' => '', 'submit' => '' ], $atts );
		$f = self::get( (int) $a['id'] );
		if ( ! $f || 'active' !== $f->status ) {
			return current_user_can( 'ce_forms' ) ? '<p><em>Core form #' . (int) $a['id'] . ' was not found or is paused.</em></p>' : '';
		}
		self::register_assets();
		wp_enqueue_style( 'ce-front' );
		wp_enqueue_script( 'ce-forms' );
		$c   = $f->config;
		$s   = $c['settings'];
		if ( in_array( $a['theme'], [ 'inherit', 'light', 'dark', 'blue', 'glass' ], true ) ) {
			$s['theme'] = $a['theme'];
		}
		if ( '' !== trim( (string) $a['submit'] ) ) {
			$s['submit'] = sanitize_text_field( $a['submit'] );
		}
		$cap = self::captcha_for( $f );
		$bad = $cap && ! empty( $cap['misconfigured'] );
		$cd  = ( $cap && ! $bad ) ? ' data-captcha="' . esc_attr( wp_json_encode( [ 'p' => $cap['p'], 'k' => $cap['site'], 'theme' => $cap['theme'], 'size' => $cap['size'], 'ap' => $cap['appearance'] ] ) ) . '"' : '';
		$out = '';
		if ( $bad && current_user_can( 'ce_forms' ) ) {
			$out .= '<div class="ce-f__admin" role="note" style="border:1px solid #d63638;background:#fcf0f1;color:#1e1e1e;padding:10px 14px;margin:0 0 12px;border-radius:6px;font-size:14px"><strong>Only you can see this:</strong> ' . esc_html( $cap['misconfigured'] ) . ' Visitors cannot send this form until it is fixed. <a href="' . esc_url( CE_Guard::url( 'captcha' ) ) . '">Captcha settings</a></div>';
		}
		$out .= '<form class="ce-f ce-f--' . esc_attr( $s['theme'] ) . ' ce-f--lbl-' . esc_attr( $s['label_pos'] ) . '" data-id="' . (int) $f->id . '"' . ( 'hide' === ( $s['after'] ?? '' ) ? ' data-after="hide"' : '' ) . ' method="post" enctype="multipart/form-data" novalidate' . $cd . '>';
		$out .= '<input type="hidden" name="action" value="ce_form_submit"><input type="hidden" name="form_id" value="' . (int) $f->id . '"><input type="hidden" name="page_url" value="">';
		$out .= '<input type="hidden" name="ce_elapsed" value="0">';
		if ( $s['honeypot'] ) {
			$out .= '<div class="ce-f__hp" aria-hidden="true"><label>Leave this empty<input type="text" name="ce_hp" tabindex="-1" autocomplete="off"></label></div>';
		}
		$out .= '<div class="ce-f__grid">';
		foreach ( $c['fields'] as $fd ) {
			$out .= self::render_field( $fd, $s );
		}
		$out .= '</div>';
		if ( $cap && ! $bad ) {
			$out .= 'recaptcha3' === $cap['p'] ? '<input type="hidden" name="g-recaptcha-response" value="">' : '<div class="ce-f__cap"></div>';
		}
		if ( $bad ) {
			$out .= '<div class="ce-f__msg is-bad" role="status" aria-live="polite">' . esc_html( self::UNAVAILABLE ) . '</div>';
			return $out . '<button type="submit" class="ce-f__btn" disabled aria-disabled="true">' . esc_html( $s['submit'] ) . '</button></form>';
		}
		$out .= '<div class="ce-f__msg" role="status" aria-live="polite"></div>';
		// On block themes a form that follows the site takes the theme's own button, not a color of ours.
		$tb   = 'inherit' === $s['theme'] && function_exists( 'wp_theme_has_theme_json' ) && wp_theme_has_theme_json() ? ' wp-element-button' : '';
		$out .= '<button type="submit" class="ce-f__btn' . $tb . '">' . esc_html( $s['submit'] ) . '</button></form>';
		return $out;
	}

	static function render_field( $f, $s ) {
		$id   = 'cef_' . $f['id'];
		$n    = 'f[' . $f['name'] . ']';
		$req  = ! empty( $f['required'] ) ? ' required aria-required="true"' : '';
		$ph_t = (string) $f['placeholder'];
		if ( '' === $ph_t && 'inside' === ( $s['label_pos'] ?? 'top' ) && in_array( $f['type'], [ 'text', 'email', 'textarea', 'number', 'tel', 'url' ], true ) ) {
			$ph_t = $f['label'] . ( ! empty( $f['required'] ) ? ' *' : '' ); // labels inside fields: the label shows as the placeholder
		}
		$ph   = '' !== $ph_t ? ' placeholder="' . esc_attr( $ph_t ) . '"' : '';
		$cond = ( ! empty( $f['cond']['field'] ) ) ? ' data-cond="' . esc_attr( wp_json_encode( $f['cond'] ) ) . '"' : '';
		$w    = 'ce-f__w-' . $f['width'];
		$opts = array_values( array_filter( array_map( 'trim', preg_split( '/\R/', (string) $f['options'] ) ), 'strlen' ) );
		$h    = '<div class="ce-f__field ' . $w . '" data-field="' . esc_attr( $f['id'] ) . '" data-name="' . esc_attr( $f['name'] ) . '" data-type="' . esc_attr( $f['type'] ) . '"' . $cond . '>';
		switch ( $f['type'] ) {
			case 'heading':
				return $h . '<h3 class="ce-f__heading">' . esc_html( wp_strip_all_tags( $f['content'] ) ) . '</h3></div>';
			case 'paragraph':
				return $h . '<div class="ce-f__text">' . wp_kses_post( $f['content'] ) . '</div></div>';
			case 'hidden':
				return '<input type="hidden" name="' . esc_attr( $n ) . '" value="' . esc_attr( $f['default'] ) . '" data-name="' . esc_attr( $f['name'] ) . '">';
		}
		if ( 'consent' !== $f['type'] ) {
			$h .= '<label class="ce-f__label" for="' . esc_attr( $id ) . '">' . esc_html( $f['label'] ) . ( $f['required'] ? ' <span class="ce-f__req" aria-hidden="true">*</span>' : '' ) . '</label>';
		}
		switch ( $f['type'] ) {
			case 'textarea':
				$h .= '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( $n ) . '" rows="5"' . $ph . $req . '>' . esc_textarea( $f['default'] ) . '</textarea>';
				break;
			case 'select':
				$h .= '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $n ) . '"' . $req . '><option value="">' . esc_html( $f['placeholder'] ?: 'Choose…' ) . '</option>';
				foreach ( $opts as $o ) {
					$h .= '<option value="' . esc_attr( $o ) . '"' . selected( $f['default'], $o, false ) . '>' . esc_html( $o ) . '</option>';
				}
				$h .= '</select>';
				break;
			case 'radio':
			case 'checkbox':
				$h .= '<div class="ce-f__opts" role="group" aria-label="' . esc_attr( $f['label'] ) . '">';
				foreach ( $opts as $i => $o ) {
					$h .= '<label class="ce-f__opt"><input type="' . $f['type'] . '" name="' . esc_attr( $n ) . ( 'checkbox' === $f['type'] ? '[]' : '' ) . '" value="' . esc_attr( $o ) . '"' . ( 'radio' === $f['type'] ? $req : '' ) . '> <span>' . esc_html( $o ) . '</span></label>';
				}
				$h .= '</div>';
				break;
			case 'consent':
				$h .= '<label class="ce-f__opt"><input type="checkbox" name="' . esc_attr( $n ) . '" value="Yes"' . $req . '> <span>' . self::consent_html( $f ) . ( $f['required'] ? ' <span class="ce-f__req">*</span>' : '' ) . '</span></label>';
				break;
			case 'file':
				$h .= '<input type="file" id="' . esc_attr( $id ) . '" name="' . esc_attr( $n ) . '" accept="' . esc_attr( CE_Files::accept_attr() ) . '"' . $req . '>';
				break;
			default:
				$type = in_array( $f['type'], [ 'email', 'number', 'tel', 'url', 'date' ], true ) ? $f['type'] : 'text';
				$h   .= '<input type="' . $type . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $n ) . '" value="' . esc_attr( $f['default'] ) . '"' . $ph . $req . '>';
		}
		if ( $f['help'] ) {
			$h .= '<small class="ce-f__help" id="' . esc_attr( $id ) . '-h">' . esc_html( $f['help'] ) . '</small>';
		}
		// The hint and any error are read out with the field.
		$h = str_replace( ' id="' . esc_attr( $id ) . '"', ' id="' . esc_attr( $id ) . '" aria-describedby="' . ( $f['help'] ? esc_attr( $id ) . '-h ' : '' ) . esc_attr( $id ) . '-e"', $h );
		return $h . '<span class="ce-f__err" id="' . esc_attr( $id ) . '-e" role="alert"></span></div>';
	}

	/** The visitor's address. Forwarded headers count only from proxies listed in Forms › Entry settings. */
	/**
	 * A web address someone typed. wp_http_validate_url() is the wrong test here: it is for requests the server makes,
	 * so it looks the host up in DNS and rejects ports and private addresses, turning away valid answers (and slowly).
	 */
	static function is_web_address( $v ) {
		$v = trim( (string) $v );
		if ( '' === $v || strlen( $v ) > 2000 || ! preg_match( '#^https?://#i', $v ) ) {
			return false;
		}
		$p = wp_parse_url( $v );
		return ! empty( $p['host'] ) && false !== filter_var( preg_replace( '/[^\x20-\x7e]/', 'x', $v ), FILTER_VALIDATE_URL );
	}

	static function ip() {
		return CE_Net::client_ip();
	}

	static function visible( $f, $vals ) {
		$c = $f['cond'] ?? [];
		if ( empty( $c['field'] ) ) {
			return true;
		}
		$src = null;
		foreach ( $vals['__fields'] as $x ) {
			if ( $x['id'] === $c['field'] ) {
				$src = $x['name'];
			}
		}
		$v = null === $src ? '' : ( $vals[ $src ] ?? '' );
		if ( 'filled' === $c['op'] ) {
			return is_array( $v ) ? ! empty( $v ) : '' !== (string) $v;
		}
		$m = is_array( $v ) ? in_array( $c['val'], $v, true ) : (string) $v === (string) $c['val'];
		return 'is' === $c['op'] ? $m : ! $m;
	}

	/**
	 * Public submission handler. Order matters:
	 *  1. atomic rate limits (cheap, before anything else);
	 *  2. honeypot and timing (supplementary: both are controlled by the browser);
	 *  3. captcha, refusing outright when it is required but not set up;
	 *  4. every field validated and every upload checked in place, before any file is kept;
	 *  5. only then are files moved into private storage and the entry written; a failure removes what was written.
	 */
	static function submit() {
		global $wpdb;
		$id = (int) ( $_POST['form_id'] ?? 0 ); // phpcs:ignore
		$f  = self::get( $id );
		if ( ! $f || 'active' !== $f->status ) {
			wp_send_json_error( [ 'message' => 'This form is not available.' ] );
		}
		nocache_headers();
		$c   = $f->config;
		$opt = self::opts();
		$ok  = [ 'message' => $c['settings']['success'], 'redirect' => $c['settings']['redirect'] ];
		$ip  = self::ip();

		$limit = self::over_limit( $id, $ip, $opt );
		if ( $limit ) {
			wp_send_json_error( [ 'message' => $limit ], 429 );
		}

		if ( ! empty( $_POST['ce_hp'] ) || (int) ( $_POST['ce_elapsed'] ?? 9999 ) < 1200 ) { // phpcs:ignore
			wp_send_json_success( $ok ); // silent drop for bots
		}

		$cap_spam = false;
		$cap      = self::captcha_for( $f );
		if ( $cap && ! empty( $cap['misconfigured'] ) ) {
			wp_send_json_error( [ 'message' => self::UNAVAILABLE, 'captcha' => 1 ], 503 );
		}
		if ( $cap ) {
			$v = self::captcha_verify( $cap );
			if ( ! $v['ok'] ) {
				wp_send_json_error( [ 'message' => $v['message'], 'captcha' => 1 ] );
			}
			$cap_spam = $v['spam'];
		}

		$raw  = isset( $_POST['f'] ) && is_array( $_POST['f'] ) ? wp_unslash( $_POST['f'] ) : []; // phpcs:ignore
		$vals = [ '__fields' => $c['fields'] ];
		foreach ( $c['fields'] as $fd ) {
			if ( in_array( $fd['type'], [ 'heading', 'paragraph', 'file' ], true ) ) {
				continue;
			}
			$v = $raw[ $fd['name'] ] ?? '';
			if ( is_array( $v ) && 'checkbox' !== $fd['type'] ) {
				$v = ''; // only a group of checkboxes sends a list; anything else did not come from the form
			}
			if ( is_array( $v ) ) {
				$v = array_values( array_map( 'sanitize_text_field', array_filter( $v, 'is_scalar' ) ) );
			} elseif ( 'textarea' === $fd['type'] ) {
				$v = sanitize_textarea_field( $v );
			} elseif ( 'email' === $fd['type'] ) {
				$v = sanitize_email( $v );
			} elseif ( 'url' === $fd['type'] ) {
				$v = esc_url_raw( $v );
			} else {
				$v = sanitize_text_field( $v );
			}
			$vals[ $fd['name'] ] = $v;
		}

		$errors  = [];
		$data    = [];
		$uploads = []; // field name => validated upload, still in PHP's temporary folder
		$fs      = CE_Files::settings();
		$total   = 0;
		foreach ( $c['fields'] as $fd ) {
			$t = $fd['type'];
			if ( in_array( $t, [ 'heading', 'paragraph' ], true ) || ! self::visible( $fd, $vals ) ) {
				continue;
			}
			$nm   = $fd['name'];
			$v    = $vals[ $nm ] ?? '';
			$opts = array_values( array_filter( array_map( 'trim', preg_split( '/\R/', (string) $fd['options'] ) ), 'strlen' ) );
			if ( 'file' === $t ) {
				$v  = '';
				$in = self::file_input( $nm );
				if ( $in ) {
					$u = CE_Files::validate( $in, $fs );
					if ( is_wp_error( $u ) ) {
						$errors[ $fd['id'] ] = $u->get_error_message();
						continue;
					}
					$uploads[ $nm ] = $u + [ 'field' => $fd['id'] ];
					$total         += $u['size'];
					$v              = $u['name'];
				}
			}
			$empty = ( '' === $v || [] === $v );
			if ( ! empty( $fd['required'] ) && $empty ) {
				$errors[ $fd['id'] ] = 'This field is required.';
				continue;
			}
			if ( $empty ) {
				$data[] = [ 'name' => $nm, 'label' => $fd['label'] ?: $nm, 'type' => $t, 'value' => '' ];
				continue;
			}
			if ( 'email' === $t && ! is_email( $v ) ) {
				$errors[ $fd['id'] ] = 'Enter a valid email address.';
			} elseif ( 'url' === $t && ! self::is_web_address( $v ) ) {
				$errors[ $fd['id'] ] = 'Enter a valid web address.';
			} elseif ( 'number' === $t && ! is_numeric( $v ) ) {
				$errors[ $fd['id'] ] = 'Enter a number.';
			} elseif ( in_array( $t, [ 'select', 'radio' ], true ) && ! in_array( $v, $opts, true ) ) {
				$errors[ $fd['id'] ] = 'Choose one of the options.';
			} elseif ( 'checkbox' === $t && array_diff( (array) $v, $opts ) ) {
				$errors[ $fd['id'] ] = 'Choose from the options provided.';
			}
			$row = [ 'name' => $nm, 'label' => $fd['label'] ?: $nm, 'type' => $t, 'value' => $v ];
			if ( 'file' === $t ) {
				$row['file'] = $v; // the original name, for display; value becomes the protected link once stored
			}
			$data[] = $row;
		}
		if ( $errors ) {
			// Nothing has been kept yet: PHP removes its temporary uploads when the request ends.
			wp_send_json_error( [ 'message' => 'Please check the highlighted fields.', 'fields' => $errors ] );
		}

		$scans = [];
		if ( $uploads ) {
			if ( $total > $fs['max_request'] ) {
				wp_send_json_error( [ 'message' => 'Your files add up to more than ' . size_format( $fs['max_request'] ) . '. Please send fewer or smaller files.' ] );
			}
			if ( $fs['quota'] && CE_Files::usage() + $total > $fs['quota'] ) {
				wp_send_json_error( [ 'message' => 'This form can’t accept files right now. Please try again later, or contact us another way.' ] );
			}
			if ( $fs['ip_hour'] && CE_Throttle::hit( CE_Throttle::key( 'upbytes', $ip ), HOUR_IN_SECONDS, $total ) > $fs['ip_hour'] ) {
				wp_send_json_error( [ 'message' => 'You have uploaded a lot in the last hour. Please try again later.' ], 429 );
			}
			foreach ( $uploads as $nm => $u ) {
				$scans[ $nm ] = CE_Files::scan( $u['tmp'], $u );
				if ( 'infected' === $scans[ $nm ]['status'] ) {
					$errors[ $u['field'] ] = 'This file was refused by the security scan.';
				}
			}
			if ( $errors ) {
				wp_send_json_error( [ 'message' => 'Please check the highlighted fields.', 'fields' => $errors ] );
			}
		}

		$status  = $cap_spam ? 'spam' : 'unread';
		$blocked = array_filter( array_map( 'trim', preg_split( '/\R/', strtolower( (string) $opt['blocked'] ) ) ) );
		if ( $blocked ) {
			$hay = strtolower( wp_json_encode( $data ) );
			foreach ( $blocked as $w ) {
				if ( false !== strpos( $hay, $w ) ) {
					$status = 'spam';
					break;
				}
			}
		}
		$store   = $c['settings']['store'] || 'spam' === $status;
		$records = [];
		$attach  = [];
		$tmpdir  = '';
		if ( $uploads && $store ) {
			foreach ( $uploads as $nm => $u ) {
				$rec = CE_Files::store( $u, $scans[ $nm ] ?? null );
				if ( is_wp_error( $rec ) ) {
					foreach ( $records as $r ) {
						CE_Files::delete( $r );
					}
					wp_send_json_error( [ 'message' => 'Your file could not be saved. Please try again later.' ] );
				}
				$records[ $nm ] = $rec;
			}
		} elseif ( $uploads && 'spam' !== $status && ! empty( $c['notify']['enabled'] ) && $c['notify']['to'] ) {
			// This form keeps no entries: files travel with the notification email and are then deleted.
			$tmpdir = trailingslashit( get_temp_dir() ) . 'ce-mail-' . bin2hex( random_bytes( 8 ) ) . '/';
			if ( wp_mkdir_p( $tmpdir ) ) {
				foreach ( $uploads as $nm => $u ) {
					$dest = $tmpdir . bin2hex( random_bytes( 2 ) ) . '-' . $u['name'];
					if ( @move_uploaded_file( $u['tmp'], $dest ) || ( ! is_uploaded_file( $u['tmp'] ) && @rename( $u['tmp'], $dest ) ) ) { // phpcs:ignore
						$attach[ $nm ] = $dest;
					}
				}
			}
		}
		foreach ( $data as $i => $r ) {
			if ( 'file' === $r['type'] && '' !== $r['value'] && ! isset( $records[ $r['name'] ] ) ) {
				$data[ $i ]['value'] = $r['file'] . ( isset( $attach[ $r['name'] ] ) ? ' (attached to the notification email)' : ' (not kept: this form does not save entries)' );
			}
		}

		$eid = 0;
		if ( $store ) {
			$cols = self::seal_cols( [
				'form_id'    => $id,
				'data'       => wp_json_encode( $data ),
				'files'      => $records ? wp_json_encode( $records ) : null,
				'status'     => $status,
				'user_id'    => get_current_user_id(),
				'ip'         => $opt['store_ip'] ? $ip : '',
				'user_agent' => mb_substr( sanitize_text_field( $_SERVER['HTTP_USER_AGENT'] ?? '' ), 0, 250 ), // phpcs:ignore
				'page_url'   => esc_url_raw( $_POST['page_url'] ?? '' ), // phpcs:ignore
				'created'    => current_time( 'mysql' ),
			] );
			$ins  = $wpdb->insert( CE::t( 'entries' ), $cols ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table
			if ( false === $ins ) {
				// A table that has not been widened for encrypted values yet: keep the answers, drop the visitor details.
				$ins = $wpdb->insert( CE::t( 'entries' ), array_merge( $cols, [ 'ip' => '', 'user_agent' => '' ] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table
			}
			if ( false === $ins ) {
				foreach ( $records as $r ) {
					CE_Files::delete( $r );
				}
				wp_send_json_error( [ 'message' => 'Your message could not be saved. Please try again later.' ] );
			}
			$eid = (int) $wpdb->insert_id;
			if ( $records ) {
				foreach ( $data as $i => $r ) {
					if ( isset( $records[ $r['name'] ] ) ) {
						$data[ $i ]['value'] = self::file_url( $eid, $r['name'] );
					}
				}
				$wpdb->update( CE::t( 'entries' ), self::seal_cols( [ 'data' => wp_json_encode( $data ) ] ), [ 'id' => $eid ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table
			}
			CE::bust_entries();
		}
		if ( 'spam' !== $status ) {
			/**
			 * Fires after a valid, non-spam form submission. Other plugins (such as Marketing Essentials) listen to this.
			 * File fields carry a link to the permission-checked download, not a public file URL.
			 *
			 * @param object $f      The form row (with ->config decoded).
			 * @param array  $data   List of [ name, label, type, value ] for each field.
			 * @param int    $eid    Entry id, or 0 if the form does not store entries.
			 * @param string $status Entry status.
			 */
			do_action( 'ce_form_submitted', $f, $data, $eid, $status );
			self::notify( $f, $data, $eid, array_values( $attach ), $ip );
		}
		if ( $tmpdir ) {
			foreach ( $attach as $p ) {
				@unlink( $p ); // phpcs:ignore
			}
			@rmdir( $tmpdir ); // phpcs:ignore
		}
		wp_send_json_success( $ok );
	}

	/** One file input from $_FILES['f'], or null when nothing was chosen. */
	static function file_input( $name ) {
		if ( empty( $_FILES['f'] ) || ! is_array( $_FILES['f']['name'] ?? null ) || ! isset( $_FILES['f']['name'][ $name ] ) ) { // phpcs:ignore
			return null;
		}
		$g = function ( $k ) use ( $name ) {
			return $_FILES['f'][ $k ][ $name ] ?? null; // phpcs:ignore
		};
		if ( is_array( $g( 'name' ) ) || UPLOAD_ERR_NO_FILE === (int) $g( 'error' ) || '' === (string) $g( 'name' ) ) {
			return null;
		}
		return [ 'name' => (string) $g( 'name' ), 'tmp_name' => (string) $g( 'tmp_name' ), 'size' => (int) $g( 'size' ), 'error' => (int) $g( 'error' ) ];
	}

	/**
	 * Rate limits, counted atomically: per visitor per form (the "Rate limit" setting), per visitor across all
	 * forms per hour, and optionally per form across everyone per hour.
	 * @return string An error for the visitor, or '' to continue.
	 */
	static function over_limit( $form_id, $ip, $opt ) {
		$msg = 'Too many submissions. Please try again in a few minutes.';
		if ( CE_Throttle::hit( CE_Throttle::key( 'form', $ip, $form_id ), 10 * MINUTE_IN_SECONDS ) > max( 1, (int) $opt['rate'] ) ) {
			return $msg;
		}
		if ( (int) $opt['rate_ip_hour'] > 0 && CE_Throttle::hit( CE_Throttle::key( 'ip', $ip ), HOUR_IN_SECONDS ) > (int) $opt['rate_ip_hour'] ) {
			return $msg;
		}
		if ( (int) $opt['rate_form_hour'] > 0 && CE_Throttle::hit( CE_Throttle::key( 'formall', $form_id ), HOUR_IN_SECONDS ) > (int) $opt['rate_form_hour'] ) {
			return 'This form is receiving a lot of messages right now. Please try again later.';
		}
		return '';
	}

	/** The permission-checked address of a stored attachment. */
	static function file_url( $eid, $field ) {
		return add_query_arg( [ 'action' => 'ce_entry_file', 'entry' => (int) $eid, 'field' => rawurlencode( $field ) ], admin_url( 'admin-post.php' ) );
	}

	/* ------------------------------------------------------ encrypted columns */

	/** Entry columns that are encrypted at rest. Status, form, dates and the star stay readable for counting and sorting. */
	const SEALED = [ 'data', 'ip', 'user_agent', 'page_url', 'files' ];

	/** Seal the given entry columns for writing. Null stays null (an entry with no files). */
	static function seal_cols( $cols ) {
		foreach ( self::SEALED as $c ) {
			if ( isset( $cols[ $c ] ) && null !== $cols[ $c ] ) {
				$cols[ $c ] = CE_Vault::seal( (string) $cols[ $c ], 'entry.' . $c );
			}
		}
		return $cols;
	}

	/**
	 * An entry row with its columns decrypted, ready to read as before 1.13 (data and files are JSON strings).
	 * A column that can't be opened becomes empty and the row gets ->unreadable = true.
	 */
	static function row( $r ) {
		if ( ! is_object( $r ) || ! empty( $r->ce_open ) ) {
			return $r;
		}
		$r = clone $r;
		foreach ( self::SEALED as $c ) {
			if ( isset( $r->$c ) ) {
				$p = CE_Vault::open( $r->$c, 'entry.' . $c );
				if ( null === $p ) {
					$r->unreadable = true;
					$p             = 'data' === $c ? '[]' : '';
				}
				$r->$c = $p;
			}
		}
		$r->ce_open = 1;
		return $r;
	}

	static function rows( $rows ) {
		return array_map( [ __CLASS__, 'row' ], (array) $rows );
	}

	/**
	 * The answers of an entry as an array of fields, from a row or from the stored data column. For other plugins
	 * that read the entries table directly, such as Marketing Essentials.
	 */
	static function entry_data( $row_or_data ) {
		$json = is_object( $row_or_data ) ? self::row( $row_or_data )->data : CE_Vault::open( (string) $row_or_data, 'entry.data' );
		$d    = json_decode( (string) $json, true );
		return is_array( $d ) ? $d : [];
	}

	/** Where an old public file now lives: keyed HMAC of its old name => entry id, so encrypted entries can be found. */
	static function remember_legacy( $eid, $files ) {
		$map = get_option( 'ce_forms_legacy_ix', [] );
		$map = is_array( $map ) ? $map : [];
		$add = false;
		foreach ( (array) $files as $rec ) {
			if ( is_array( $rec ) && ! empty( $rec['legacy'] ) ) {
				$map[ CE_Vault::index( $rec['legacy'], 'legacy' ) ] = (int) $eid;
				$add = true;
			}
		}
		if ( $add ) {
			update_option( 'ce_forms_legacy_ix', $map, false );
		}
	}

	/**
	 * CE_Vault's background job: seal one entry with the current key, and encrypt its files. Entries that still point
	 * at public files from before 1.9 wait until they are moved (Forms › Settings), which then seals them.
	 */
	static function reseal_row( $r ) {
		global $wpdb;
		if ( ( null === $r->files || '' === $r->files ) && ! CE_Vault::sealed( $r->data ) && false !== strpos( (string) $r->data, 'cooper-forms' ) ) {
			return false;
		}
		$d = self::row( $r );
		if ( ! empty( $d->unreadable ) ) {
			return false; // sealed with a key that is gone: leave it for CE_ENCRYPTION_KEY_OLD
		}
		$files = null;
		if ( null !== $r->files && '' !== (string) $r->files ) {
			$files = json_decode( (string) $d->files, true );
			$files = is_array( $files ) ? $files : [];
			foreach ( $files as $k => $rec ) {
				if ( ! is_array( $rec ) || ! empty( $rec['k'] ) ) {
					continue;
				}
				$real = CE_Files::contained( $rec['path'] ?? '' );
				if ( ! $real ) {
					continue;
				}
				$dest = preg_replace( '/\.upload$/', '', $real ) . '.sealed';
				$e    = CE_Vault::seal_file( $real, $dest );
				if ( ! is_wp_error( $e ) ) {
					$files[ $k ] = array_merge( $rec, $e, [ 'path' => $dest, 'plain' => $real ] );
				}
			}
			self::remember_legacy( $r->id, $files );
		}
		$set = self::seal_cols( [
			'data'       => $d->data,
			'ip'         => $d->ip,
			'user_agent' => $d->user_agent,
			'page_url'   => $d->page_url,
			'files'      => null === $files ? null : wp_json_encode( (object) array_map( function ( $x ) {
				unset( $x['plain'] );
				return $x;
			}, $files ) ),
		] );
		if ( null === $set['files'] ) {
			unset( $set['files'] );
		}
		if ( false === $wpdb->update( CE::t( 'entries' ), $set, [ 'id' => $r->id ] ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table
			foreach ( (array) $files as $x ) { // the entry still points at the plain files: drop the encrypted copies
				if ( ! empty( $x['plain'] ) ) {
					@unlink( $x['path'] ); // phpcs:ignore
				}
			}
			return false;
		}
		foreach ( (array) $files as $x ) { // the entry now points at the encrypted copies: the plain files can go
			if ( ! empty( $x['plain'] ) && CE_Files::contained( $x['plain'] ) ) {
				@unlink( $x['plain'] ); // phpcs:ignore
			}
		}
		return true;
	}

	/** Object-level check for one entry. Filterable, e.g. to limit a role to certain forms. */
	static function can_access_entry( $row ) {
		return (bool) apply_filters( 'ce_user_can_access_entry', current_user_can( 'ce_entries' ), self::row( $row ), wp_get_current_user() );
	}

	/** @deprecated 1.9.0 Form uploads no longer go to the public uploads folder. Kept so old callers do not fatal. */
	static function upload_dir( $d ) {
		return $d;
	}

	static function all_fields_html( $data ) {
		$h = '<table cellpadding="8" cellspacing="0" style="border-collapse:collapse;width:100%;font-family:Arial,sans-serif;font-size:14px">';
		foreach ( $data as $r ) {
			$v = is_array( $r['value'] ) ? implode( ', ', $r['value'] ) : $r['value'];
			if ( 'file' === ( $r['type'] ?? '' ) && $v && self::is_web_address( $v ) ) {
				// A link to the protected download: it asks for a login with permission to read entries.
				$v = '<a href="' . esc_url( $v ) . '">' . esc_html( $r['file'] ?? basename( (string) wp_parse_url( $v, PHP_URL_PATH ) ) ) . '</a>';
			} else {
				$v = nl2br( esc_html( $v ) );
			}
			$h .= '<tr><td style="border-bottom:1px solid #e3e8f2;width:32%;color:#555"><strong>' . esc_html( $r['label'] ) . '</strong></td><td style="border-bottom:1px solid #e3e8f2">' . $v . '</td></tr>'; // phpcs:ignore
		}
		return $h . '</table>';
	}

	/** How a tag is matched: {Order number}, {order_number} and {ORDER-NUMBER} are all "order_number". */
	static function tag_key( $s ) {
		return trim( preg_replace( '/[^a-z0-9]+/', '_', strtolower( remove_accents( (string) $s ) ) ), '_' );
	}

	/**
	 * Fill in {tags}: a field by its name or its label, in any case, plus {form_title}, {site_name}, {entry_id},
	 * {date} and {all_fields}. $plain is for subject lines: values go in as typed rather than HTML-escaped.
	 * Anything in braces that matches nothing is left as written.
	 */
	static function merge( $str, $f, $data, $eid, $plain = false ) {
		$esc   = $plain ? function ( $v ) { return trim( preg_replace( '/\s+/', ' ', (string) $v ) ); } : 'esc_html'; // a subject line: one line, as typed
		$fixed = [
			'form_title' => $esc( $f->title ),
			'site_name'  => $esc( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
			'entry_id'   => (string) $eid,
			'date'       => $esc( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ),
		];
		if ( ! $plain ) {
			$fixed['all_fields'] = self::all_fields_html( $data );
		}
		$vals = [];
		foreach ( $data as $r ) {
			$v = is_array( $r['value'] ) ? implode( ', ', $r['value'] ) : (string) $r['value'];
			$vals[ self::tag_key( $r['name'] ) ] = $v; // the field's name wins over another field's label
		}
		foreach ( $data as $r ) {
			$k = self::tag_key( $r['label'] ?? '' );
			if ( '' !== $k && ! isset( $vals[ $k ] ) ) {
				$vals[ $k ] = is_array( $r['value'] ) ? implode( ', ', $r['value'] ) : (string) $r['value'];
			}
		}
		return preg_replace_callback( '/\{([^{}\r\n]{1,80})\}/', function ( $m ) use ( $fixed, $vals, $esc ) {
			$k = self::tag_key( $m[1] );
			if ( isset( $fixed[ $k ] ) ) {
				return $fixed[ $k ];
			}
			return isset( $vals[ $k ] ) ? $esc( $vals[ $k ] ) : $m[0];
		}, (string) $str );
	}

	static function field_value( $data, $name ) {
		foreach ( $data as $r ) {
			if ( $r['name'] === $name ) {
				return is_array( $r['value'] ) ? implode( ', ', $r['value'] ) : $r['value'];
			}
		}
		return '';
	}

	/** The site's no-reply address: noreply@ the site's domain, without www. */
	static function noreply() {
		$host = preg_replace( '/^www\./i', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		return 'noreply@' . ( $host ?: 'localhost' );
	}

	/** Who a form's emails come from: [ email, name, reply-to for confirmations ], or null for the site's usual sender. */
	static function sender( $n ) {
		$name = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		if ( 'noreply' === ( $n['sender'] ?? '' ) && is_email( self::noreply() ) ) { // a bare host like localhost can't make an address
			return [ self::noreply(), $name, '' ];
		}
		if ( 'custom' === ( $n['sender'] ?? '' ) && is_email( $n['from_email'] ?? '' ) ) {
			return [ $n['from_email'], ( $n['from_name'] ?? '' ) ?: $name, is_email( $n['reply_email'] ?? '' ) ? $n['reply_email'] : '' ];
		}
		return null;
	}

	/**
	 * wp_mail with this form's sender. The From is set only for this one message, last (so it also wins over the
	 * Email Connector's "always send from"), and removed straight after, so no other email on the site is touched.
	 */
	static function mail( $to, $subject, $body, $h, $attach, $from ) {
		if ( ! $from ) {
			return wp_mail( $to, $subject, $body, $h, $attach );
		}
		$fe = function () use ( $from ) { return $from[0]; };
		$fn = function () use ( $from ) { return $from[1]; };
		$pm = function ( $m ) use ( $from ) {
			try {
				$m->setFrom( $from[0], $from[1], false );
			} catch ( Exception $e ) { // phpcs:ignore
			}
		};
		add_filter( 'wp_mail_from', $fe, PHP_INT_MAX );
		add_filter( 'wp_mail_from_name', $fn, PHP_INT_MAX );
		add_action( 'phpmailer_init', $pm, PHP_INT_MAX );
		try {
			return wp_mail( $to, $subject, $body, $h, $attach );
		} finally {
			remove_filter( 'wp_mail_from', $fe, PHP_INT_MAX );
			remove_filter( 'wp_mail_from_name', $fn, PHP_INT_MAX );
			remove_action( 'phpmailer_init', $pm, PHP_INT_MAX );
		}
	}

	static function notify( $f, $data, $eid, $attach = [], $ip = '' ) {
		$n    = $f->config['notify'];
		$hdr  = [ 'Content-Type: text/html; charset=UTF-8' ];
		$from = self::sender( $n );
		if ( $n['enabled'] && $n['to'] ) {
			$to = array_filter( array_map( 'trim', explode( ',', $n['to'] ) ), 'is_email' );
			$rt = $n['reply_to'] ? self::field_value( $data, $n['reply_to'] ) : '';
			$h  = $hdr;
			if ( is_email( $rt ) ) {
				$h[] = 'Reply-To: ' . $rt;
			}
			$subject = self::merge( $n['subject'], $f, $data, $eid, true );
			if ( $to ) {
				self::mail( $to, $subject, '<div style="font-family:Arial,sans-serif">' . wpautop( self::merge( $n['message'], $f, $data, $eid ) ) . '</div>', $h, (array) $attach, $from );
			}
		}
		if ( $n['auto'] && $n['auto_field'] ) {
			$em = self::field_value( $data, $n['auto_field'] );
			if ( is_email( $em ) && self::autoreply_allowed( $em, $f->id ) ) {
				$h = $hdr;
				if ( $from && $from[2] ) {
					$h[] = 'Reply-To: ' . $from[2];
				}
				self::mail( $em, self::merge( $n['auto_subject'], $f, $data, $eid, true ), '<div style="font-family:Arial,sans-serif">' . wpautop( self::merge( $n['auto_message'], $f, $data, $eid ) ) . '</div>', $h, [], $from );
			}
		}
	}

	/**
	 * Confirmation emails go to an address the visitor typed, so they are capped: per address per day, and across
	 * the site per hour. Anything over the cap is silently not sent (the entry and the owner's email are unaffected).
	 */
	static function autoreply_allowed( $email, $form_id ) {
		$o   = self::opts();
		$per = (int) $o['auto_per_address'];
		$all = (int) $o['auto_per_hour'];
		if ( $per > 0 && CE_Throttle::hit( CE_Throttle::key( 'automail', strtolower( trim( $email ) ) ), DAY_IN_SECONDS ) > $per ) {
			return false;
		}
		if ( $all > 0 && CE_Throttle::hit( 'automail:site', HOUR_IN_SECONDS ) > $all ) {
			return false;
		}
		return (bool) apply_filters( 'ce_forms_send_autoreply', true, $email, $form_id );
	}

	/** Daily: entries older than the retention setting go, and so do their attached files. */
	static function purge_old() {
		global $wpdb;
		$days = (int) self::opts()['retention'];
		if ( $days <= 0 ) {
			return;
		}
		$t      = CE::t( 'entries' );
		$cutoff = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - $days * DAY_IN_SECONDS ); // phpcs:ignore
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, files FROM $t WHERE created < %s ORDER BY id ASC LIMIT 200", $cutoff ) ); // phpcs:ignore
			if ( $rows ) {
				CE_Files::delete_for_rows( $rows );
				$wpdb->query( "DELETE FROM $t WHERE id IN (" . implode( ',', array_map( 'intval', wp_list_pluck( $rows, 'id' ) ) ) . ')' ); // phpcs:ignore
			}
		} while ( count( $rows ) === 200 );
		CE::bust_entries();
	}

	/* ------------------------------------------------------------ downloads */

	/** admin-post.php?action=ce_entry_file&entry=…&field=… — every request is checked, nothing is cached. */
	static function download() {
		if ( ! is_user_logged_in() ) {
			auth_redirect(); // back here after logging in
			exit;
		}
		global $wpdb;
		$eid   = (int) ( $_GET['entry'] ?? 0 ); // phpcs:ignore
		$field = sanitize_key( rawurldecode( (string) wp_unslash( $_GET['field'] ?? '' ) ) ); // phpcs:ignore
		$row   = $eid ? self::row( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . CE::t( 'entries' ) . ' WHERE id=%d', $eid ) ) ) : null; // phpcs:ignore
		if ( ! $row || ! self::can_access_entry( $row ) ) {
			wp_die( 'You are not allowed to open this file.', 'Not allowed', [ 'response' => 403 ] );
		}
		$files = json_decode( (string) $row->files, true );
		if ( ! is_array( $files ) || empty( $files[ $field ] ) ) {
			wp_die( 'This file is no longer available.', 'Not found', [ 'response' => 404 ] );
		}
		CE_Files::serve( $files[ $field ] );
	}

	/** Old public links (uploads/cooper-forms/name.pdf), redirected here after migration, with the same checks. */
	static function download_legacy() {
		if ( ! is_user_logged_in() ) {
			auth_redirect();
			exit;
		}
		global $wpdb;
		$name = wp_basename( (string) wp_unslash( $_GET['f'] ?? '' ) ); // phpcs:ignore
		$row  = null;
		if ( '' !== $name ) {
			$map = get_option( 'ce_forms_legacy_ix', [] );
			foreach ( CE_Vault::indexes( $name, 'legacy' ) as $ix ) {
				if ( ! empty( $map[ $ix ] ) ) {
					$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . CE::t( 'entries' ) . ' WHERE id=%d', $map[ $ix ] ) ); // phpcs:ignore
					break;
				}
			}
			if ( ! $row ) { // moved by 1.9–1.12 and not encrypted yet
				$needle = '"legacy":' . wp_json_encode( $name );
				$row    = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . CE::t( 'entries' ) . ' WHERE files LIKE %s ORDER BY id DESC LIMIT 1', '%' . $wpdb->esc_like( $needle ) . '%' ) ); // phpcs:ignore
			}
			$row = $row ? self::row( $row ) : null;
		}
		if ( ! $row || ! self::can_access_entry( $row ) ) {
			wp_die( 'You are not allowed to open this file, or it no longer exists.', 'Not allowed', [ 'response' => 403 ] );
		}
		foreach ( (array) json_decode( (string) $row->files, true ) as $rec ) {
			if ( is_array( $rec ) && ( $rec['legacy'] ?? '' ) === $name ) {
				CE_Files::serve( $rec );
			}
		}
		wp_die( 'This file is no longer available.', 'Not found', [ 'response' => 404 ] );
	}

	/* ------------------------------------------------------------ migration */

	/** Entries from before 1.9 whose files still point at the public folder. */
	static function legacy_pending() {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . CE::t( 'entries' ) . " WHERE (files IS NULL OR files = '') AND data LIKE %s", '%' . $wpdb->esc_like( 'cooper-forms' ) . '%' ) ); // phpcs:ignore
	}

	/**
	 * Move files from uploads/cooper-forms into private storage, rewrite the entries to the protected link, then lock
	 * the old folder. Runs in batches for up to 20 seconds per click. Also deletes unreferenced leftovers on request.
	 */
	static function migrate() {
		check_admin_referer( 'ce_forms_migrate' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed', 403 );
		}
		global $wpdb;
		$t    = CE::t( 'entries' );
		$back = CE::url( 'ce-forms', [ 'tab' => 'settings' ] );
		if ( 'orphans' === ( $_POST['do'] ?? $_GET['do'] ?? '' ) ) { // phpcs:ignore
			if ( self::legacy_pending() ) {
				wp_safe_redirect( add_query_arg( 'ce_err', 'Move the remaining entries first', $back ) );
				exit;
			}
			$n = 0;
			foreach ( CE_Files::legacy_files() as $path ) {
				$n += @unlink( $path ) ? 1 : 0; // phpcs:ignore -- paths come from scanning our own legacy folder
			}
			CE_Files::protect_legacy();
			wp_safe_redirect( add_query_arg( 'ce_msg', 'Deleted ' . $n . ' unreferenced files', $back ) );
			exit;
		}
		$root = CE_Files::root();
		if ( is_wp_error( $root ) ) {
			wp_safe_redirect( add_query_arg( 'ce_err', $root->get_error_message(), $back ) );
			exit;
		}
		@set_time_limit( 60 ); // phpcs:ignore
		$legacy = CE_Files::legacy_dir();
		$lpath  = (string) wp_parse_url( $legacy['url'], PHP_URL_PATH );
		$start  = time();
		$moved  = 0;
		$miss   = 0;
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, data FROM $t WHERE (files IS NULL OR files = '') AND data LIKE %s ORDER BY id ASC LIMIT 25", '%' . $wpdb->esc_like( 'cooper-forms' ) . '%' ) ); // phpcs:ignore
			foreach ( $rows as $r ) {
				$data = self::entry_data( $r->data );
				$recs = [];
				foreach ( $data as $i => $x ) {
					$v  = is_string( $x['value'] ?? null ) ? $x['value'] : '';
					$vp = (string) wp_parse_url( $v, PHP_URL_PATH );
					if ( 'file' !== ( $x['type'] ?? '' ) || '' === $v || '' === $lpath || 0 !== strpos( $vp, $lpath ) ) {
						continue;
					}
					$rel = rawurldecode( substr( $vp, strlen( $lpath ) ) );
					$rec = CE_Files::adopt_legacy( $legacy['dir'] . $rel, wp_basename( $rel ) );
					if ( is_wp_error( $rec ) ) {
						$miss++;
						continue;
					}
					$recs[ $x['name'] ]   = $rec;
					$data[ $i ]['file']  = $rec['name'];
					$data[ $i ]['value'] = self::file_url( $r->id, $x['name'] );
					$moved++;
				}
				// '[]' marks the entry as handled even when its file was already gone.
				$wpdb->update( $t, self::seal_cols( [ 'data' => wp_json_encode( $data ), 'files' => wp_json_encode( (object) $recs ) ] ), [ 'id' => $r->id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table
				self::remember_legacy( $r->id, $recs );
			}
		} while ( $rows && time() - $start < 20 );
		$left = self::legacy_pending();
		if ( ! $left ) {
			CE_Files::protect_legacy();
			update_option( 'ce_forms_legacy', 'done', false );
		}
		$msg = 'Moved ' . $moved . ' files' . ( $miss ? ', ' . $miss . ' were already missing' : '' ) . ( $left ? '. ' . $left . ' entries left: run it again' : '' );
		wp_safe_redirect( add_query_arg( 'ce_msg', $msg, $back ) );
		exit;
	}

	/* -------------------------------------------------------------- notices */

	/** Configuration problems that silently weaken protection, shown to the people who can fix them. */
	static function admin_notices() {
		if ( ! current_user_can( 'ce_forms' ) ) {
			return;
		}
		$sc = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $sc && method_exists( $sc, 'is_block_editor' ) && $sc->is_block_editor() ) {
			return;
		}
		$g    = self::captcha_opts();
		$link = '<a href="' . esc_url( CE_Guard::url( 'captcha' ) ) . '">Captcha settings</a>';
		if ( isset( self::CAPTCHA[ $g['provider'] ] ) && ! self::captcha_ready( $g['provider'], $g ) ) {
			echo '<div class="notice notice-error"><p><strong>Core Essentials:</strong> ' . esc_html( self::CAPTCHA[ $g['provider'] ][0] ) . ' is switched on but its keys are missing, so forms that need it are refusing submissions. ' . $link . '</p></div>'; // phpcs:ignore
		}
		foreach ( self::CAPTCHA as $p => $c ) {
			$h = self::captcha_health( $p );
			if ( $h ) {
				echo '<div class="notice notice-error"><p><strong>Core Essentials:</strong> ' . esc_html( $c[0] ) . ' rejected its keys (' . esc_html( $h ) . '). Forms that use it are refusing submissions until the keys are fixed. ' . $link . '</p></div>'; // phpcs:ignore
			}
		}
		$page = CE::page_slug();
		if ( ! current_user_can( 'manage_options' ) || ! in_array( $page, [ 'ce-forms', 'ce-entries', 'cooper-essentials' ], true ) ) {
			return;
		}
		$legacy = 'done' !== get_option( 'ce_forms_legacy' ) && ( self::legacy_pending() || CE_Files::legacy_files() );
		if ( ! $legacy && 'done' !== get_option( 'ce_forms_legacy' ) ) {
			update_option( 'ce_forms_legacy', 'done', false ); // nothing from before 1.9: never scan again (new uploads are private)
		}
		if ( $legacy ) {
			echo '<div class="notice notice-warning"><p><strong>Form attachments from before version 1.9 are still public.</strong> Anyone with a link can open them in <code>' . esc_html( (string) wp_parse_url( CE_Files::legacy_dir()['url'], PHP_URL_PATH ) ) . '</code>. <a href="' . esc_url( CE::url( 'ce-forms', [ 'tab' => 'settings' ] ) . '#ce-legacy' ) . '">Move them to private storage</a></p></div>';
		}
	}

	/* --------------------------------------------------------------- admin */

	static function assets() {
		$p = CE::page_slug();
		if ( 'ce-forms' === $p && isset( $_GET['action'] ) && 'edit' === $_GET['action'] ) { // phpcs:ignore
			self::register_assets();
			wp_enqueue_style( 'ce-front' ); // the canvas draws the form with its real styles
			wp_enqueue_style( 'ce-builder', CE::asset( 'css/builder.css' ), [ 'ce-front' ], CE_VERSION );
			wp_enqueue_script( 'ce-builder', CE::asset( 'js/builder.js' ), [ 'jquery', 'ce-admin' ], CE_VERSION, true );
			wp_localize_script( 'ce-builder', 'CE_ICONS', CE::icons_for_js( [ 'type', 'mail', 'pilcrow', 'hash', 'phone', 'link', 'calendar', 'square-chevron-down', 'circle-dot', 'square-check', 'shield-check', 'paperclip', 'eye-off', 'heading', 'align-left', 'arrow-up', 'arrow-down', 'arrow-left', 'copy', 'x', 'trash-2', 'grip-vertical', 'undo-2', 'redo-2', 'monitor', 'tablet', 'smartphone', 'eye', 'pen-line', 'save', 'search', 'palette', 'shield', 'send', 'sliders-horizontal', 'layers', 'circle-check', 'sparkles', 'plus' ] ) );
			add_filter( 'admin_body_class', function ( $c ) {
				return $c . ' cb-open';
			} );
		}
	}

	static function page() {
		if ( ! CE::guard( 'forms', 'Form Builder' ) ) {
			return;
		}
		$action = sanitize_key( $_GET['action'] ?? '' ); // phpcs:ignore
		if ( 'edit' === $action ) {
			self::builder( (int) ( $_GET['id'] ?? 0 ) ); // phpcs:ignore
			return;
		}
		$tab = CE::tab( 'forms', [ 'forms', 'settings' ] );
		CE::head( 'Form Builder', 'Build forms, embed them with a shortcode and collect every submission. The captcha is set up in Settings › Security › Captcha.', [ 'forms' => 'My forms', 'settings' => 'Entry settings' ], $tab );
		if ( 'settings' === $tab ) {
			self::settings_page();
			CE::foot();
			return;
		}
		global $wpdb;
		$forms = $wpdb->get_results( 'SELECT f.*, 0 AS total, 0 AS unread FROM ' . CE::t( 'forms' ) . ' f ORDER BY f.id DESC' ); // phpcs:ignore
		$count = [];
		foreach ( (array) $wpdb->get_results( 'SELECT form_id, status, COUNT(*) n FROM ' . CE::t( 'entries' ) . " WHERE status IN ('unread','read') GROUP BY form_id, status" ) as $r ) { // phpcs:ignore
			$count[ $r->form_id ][ $r->status ] = (int) $r->n;
		}
		foreach ( $forms as $f ) {
			$f->unread = $count[ $f->id ]['unread'] ?? 0;
			$f->total  = $f->unread + ( $count[ $f->id ]['read'] ?? 0 );
		}
		echo '<div class="ce-toolbar"><a class="ce-btn" href="' . esc_url( CE::url( 'ce-forms', [ 'action' => 'edit', 'id' => 0 ] ) ) . '">Create a form</a></div>';
		CE::card_open( '', '', 'ce-card--list' );
		if ( ! $forms ) {
			echo '<div class="ce-empty"><h3>No forms yet</h3><p>Create your first form, then paste its shortcode into any page or post.</p></div>';
		} else {
			echo '<div class="ce-scroll" role="region" aria-label="Forms" tabindex="0"><table class="ce-table ce-forms-table"><thead><tr><th>Form</th><th>Shortcode</th><th>Entries</th><th>Status</th><th>Updated</th><th><span class="screen-reader-text">Actions</span></th></tr></thead><tbody>';
			foreach ( $forms as $f ) {
				$sc  = '[cooper_form id="' . (int) $f->id . '"]';
				$act = function ( $do ) use ( $f ) {
					return esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=ce_form_action&do=' . $do . '&id=' . (int) $f->id ), 'ce_form_action' ) );
				};
				echo '<tr><td><a class="ce-strong" href="' . esc_url( CE::url( 'ce-forms', [ 'action' => 'edit', 'id' => $f->id ] ) ) . '">' . esc_html( $f->title ) . '</a></td>';
				echo '<td><button type="button" class="ce-code-btn" data-copy="' . esc_attr( $sc ) . '" title="Copy shortcode">' . esc_html( $sc ) . '</button></td>';
				echo '<td><a href="' . esc_url( CE::url( 'ce-entries', [ 'form' => $f->id ] ) ) . '">' . (int) $f->total . '</a>' . ( $f->unread ? ' ' . CE::badge( $f->unread . ' new', 'blue' ) : '' ) . '</td>'; // phpcs:ignore
				echo '<td>' . CE::badge( 'active' === $f->status ? 'Active' : 'Paused', 'active' === $f->status ? 'ok' : 'warn' ) . '</td>'; // phpcs:ignore
				echo '<td>' . esc_html( mysql2date( get_option( 'date_format' ), $f->updated ) ) . '</td>';
				echo '<td><div class="ce-row-actions"><a href="' . esc_url( CE::url( 'ce-forms', [ 'action' => 'edit', 'id' => $f->id ] ) ) . '">Edit</a><a href="' . $act( 'duplicate' ) . '">Duplicate</a><a href="' . $act( 'toggle' ) . '">' . ( 'active' === $f->status ? 'Pause' : 'Resume' ) . '</a><a class="ce-danger" data-confirm="Delete this form and all of its entries?" href="' . $act( 'delete' ) . '">Delete</a></div></td></tr>'; // phpcs:ignore
			}
			echo '</tbody></table></div>';
		}
		CE::card_close();
		CE::foot();
	}

	static function settings_page() {
		$o  = self::opts();
		$fs = CE_Files::settings();
		CE::form_start( 'forms', 'settings' );
		CE::card_open( 'Submission database', 'Applies to every form.' );
		CE::row( 'Store IP address', CE::sw( 'store_ip', $o['store_ip'], 'Save the visitor IP with each entry' ), 'Leave off unless you need it. IP addresses are personal data under GDPR.' );
		CE::row( 'Delete old entries', CE::in( 'retention', $o['retention'], 'number', 'min="0" style="width:110px"' ) . ' <span class="ce-muted">days (0 keeps entries forever)</span>', 'Attached files are deleted with their entries. Entries in Spam and Trash count too.' );
		CE::row( 'Spam keywords', CE::ta( 'blocked', $o['blocked'], 4, 'placeholder="one word or phrase per line"' ), 'Entries containing these are saved as spam and no email is sent.' );
		CE::card_close();

		CE::card_open( 'Limits', 'Counted on the server for each visitor’s IP address, safely under heavy traffic. Honeypot and timing checks still run, but they only stop simple bots: browsers control both.' );
		CE::row( 'Per form', CE::in( 'rate', $o['rate'], 'number', 'min="1" max="100" style="width:110px"' ) . ' <span class="ce-muted">submissions per visitor, per form, every 10 minutes</span>' );
		CE::row( 'Across all forms', CE::in( 'rate_ip_hour', $o['rate_ip_hour'], 'number', 'min="0" max="1000" style="width:110px"' ) . ' <span class="ce-muted">submissions per visitor per hour (0 = no limit)</span>' );
		CE::row( 'Whole site, per form', CE::in( 'rate_form_hour', $o['rate_form_hour'], 'number', 'min="0" max="100000" style="width:110px"' ) . ' <span class="ce-muted">submissions per form per hour from everyone (0 = no limit)</span>', 'A ceiling for floods from many addresses. Set it well above your busiest hour.' );
		CE::row( 'Confirmation emails', CE::in( 'auto_per_address', $o['auto_per_address'], 'number', 'aria-label="Confirmations per address per day" min="0" max="100" style="width:90px"' ) . ' <span class="ce-muted">per address per day,</span> ' . CE::in( 'auto_per_hour', $o['auto_per_hour'], 'number', 'aria-label="Confirmations per hour, site-wide" min="0" max="10000" style="width:90px"' ) . ' <span class="ce-muted">per hour site-wide (0 = no limit)</span>', 'Limits automatic confirmations so forms can’t be used to send spam. Your notification emails are not affected.' );
		CE::card_close();

		$types = '';
		foreach ( CE_Files::TYPES as $k => $t ) {
			$types .= '<label class="ce-inline"><input type="checkbox" name="ce[file_types][]" value="' . esc_attr( $k ) . '"' . checked( in_array( $k, $fs['types'], true ), true, false ) . '> ' . esc_html( $t[0] ) . '</label>';
		}
		CE::card_open( 'File uploads', 'For File fields. Files are kept in private storage and can only be downloaded by people who can read form entries, after logging in.' );
		CE::row( 'Allowed types', $types, 'The file’s contents are checked, not only its name. Only switch on ZIP if you need it: archives hide what is inside them.' . ( extension_loaded( 'fileinfo' ) ? '' : ' <strong>The PHP fileinfo extension is missing, so documents are checked by extension only (images are still checked).</strong>' ) );
		CE::row( 'Largest file', CE::in( 'max_file_mb', $o['max_file_mb'], 'number', 'aria-label="Largest file in MB" min="1" max="100" style="width:90px"' ) . ' <span class="ce-muted">MB per file,</span> ' . CE::in( 'max_request_mb', $o['max_request_mb'], 'number', 'aria-label="Largest submission in MB" min="1" max="200" style="width:90px"' ) . ' <span class="ce-muted">MB per submission</span>', 'Your server allows up to ' . esc_html( size_format( wp_max_upload_size() ) ) . ' per upload.' );
		CE::row( 'Per visitor', CE::in( 'upload_ip_mb', $o['upload_ip_mb'], 'number', 'min="0" max="10000" style="width:90px"' ) . ' <span class="ce-muted">MB per hour (0 = no limit)</span>' );
		CE::row( 'Storage quota', CE::in( 'quota_mb', $o['quota_mb'], 'number', 'min="0" max="1000000" style="width:110px"' ) . ' <span class="ce-muted">MB in total (0 = no limit) · ' . esc_html( size_format( CE_Files::usage() ) ?: '0 B' ) . ' used</span>', 'When it is full, forms keep working but refuse new files.' );
		$root = CE_Files::root();
		if ( is_wp_error( $root ) ) {
			$where = '<span class="ce-badge ce-badge--bad">Problem</span> ' . esc_html( $root->get_error_message() );
		} else {
			$label = [ 'constant' => 'Set by CE_FORMS_UPLOAD_DIR', 'outside' => 'Outside the web root', 'uploads' => 'Inside wp-content/uploads, behind deny rules' ][ $root['mode'] ] ?? '';
			$where = '<code>' . esc_html( $root['dir'] ) . '</code><br><span class="ce-muted">' . esc_html( $label ) . '</span>';
			if ( 'uploads' === $root['mode'] ) {
				$path   = (string) wp_parse_url( trailingslashit( wp_upload_dir( null, false )['baseurl'] ) . basename( untrailingslashit( $root['dir'] ) ) . '/', PHP_URL_PATH );
				$where .= '<p class="ce-help">Apache and IIS read the deny files in that folder. <strong>Nginx does not</strong>: add this to your server block, or define <code>CE_FORMS_UPLOAD_DIR</code> in wp-config.php as a folder outside the web root.</p><pre class="ce-console">location ^~ ' . esc_html( $path ) . ' { deny all; return 404; }</pre>';
			}
		}
		CE::row( 'Stored in', $where );
		CE::row( 'Virus scanning', CE_Files::scanner_configured() ? CE::badge( 'Scanner connected', 'ok' ) : '<span class="ce-muted">Not set up. Files are type-checked but not scanned for malware. A scanner can be connected with the <code>ce_forms_scan_file</code> filter.</span>' );
		CE::card_close();

		CE::card_open( 'Visitor IP addresses', 'Limits are counted per IP address. Behind a proxy, load balancer or CDN, every visitor arrives from the proxy’s address, so tell Core Essentials which proxies to trust. Forwarded headers from anyone else are ignored, because visitors can send them themselves.' );
		CE::row( 'Address header', CE::sel( 'ip_header', $o['ip_header'], CE_Net::HEADERS ), defined( 'CE_IP_HEADER' ) ? 'Overridden by CE_IP_HEADER in wp-config.php.' : '' );
		CE::row( 'Trusted proxies', CE::ta( 'proxies', $o['proxies'], 3, 'class="ce-mono" placeholder="10.0.0.0/8' . "\n" . '2400:cb00::/32"' ), 'IP addresses or ranges (CIDR), one per line. Only requests arriving from these use the header above. You can also define <code>CE_TRUSTED_PROXIES</code>. This request came from <code>' . esc_html( (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) ) . '</code> and counts as <code>' . esc_html( self::ip() ) . '</code>.' ); // phpcs:ignore
		if ( CE_Throttle::$degraded ) {
			echo '<p class="ce-notice ce-notice--warn">The database refused the atomic counter, so limits fall back to a slower method that can let a few extra requests through under heavy load.</p>';
		}
		CE::card_close();
		CE::form_end();

		if ( current_user_can( 'manage_options' ) ) {
			$pending = self::legacy_pending();
			$left    = CE_Files::legacy_files();
			if ( $pending || $left ) {
				echo '<div id="ce-legacy">';
				CE::card_open( 'Attachments from older versions', 'Before 1.9, files sent with forms were saved in a public folder under their original names. Moving them makes the old links ask for a login (Apache; Nginx needs a rule, below). Copies already in inboxes, backups or a CDN are not affected.' );
				echo '<p>' . (int) $pending . ' entries still link to public files. ' . count( $left ) . ' files are in the old folder.</p>';
				if ( $pending ) {
					echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="ce_forms_migrate">';
					wp_nonce_field( 'ce_forms_migrate' );
					echo '<button class="ce-btn">Move to private storage</button></form>';
				} elseif ( $left ) {
					echo '<p class="ce-help">These files are not referenced by any entry (for example from forms that do not save entries).</p><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="ce_forms_migrate"><input type="hidden" name="do" value="orphans">';
					wp_nonce_field( 'ce_forms_migrate' );
					echo '<button class="ce-btn ce-btn--danger" data-confirm="Delete these files permanently?">Delete unreferenced files</button></form>';
				}
				$lp = (string) wp_parse_url( CE_Files::legacy_dir()['url'], PHP_URL_PATH );
				echo '<p class="ce-help">Nginx equivalent of the redirect written for Apache:</p><pre class="ce-console">location ^~ ' . esc_html( $lp ) . ' { rewrite ^' . esc_html( $lp ) . '(.+)$ ' . esc_html( (string) wp_parse_url( admin_url( 'admin-post.php' ), PHP_URL_PATH ) ) . '?action=ce_entry_legacy&amp;f=$1 redirect; }</pre>';
				CE::card_close();
				echo '</div>';
			}
		}
	}

	static function captcha_page() {
		global $wpdb;
		$g     = self::captcha_opts();
		$seg   = function ( $name, $val, $opts ) {
			$h = '<div class="ce-seg" role="radiogroup">';
			foreach ( $opts as $k => $l ) {
				$h .= '<label><input type="radio" name="ce[' . esc_attr( $name ) . ']" value="' . esc_attr( $k ) . '"' . checked( (string) $val, (string) $k, false ) . '><span>' . esc_html( $l ) . '</span></label>';
			}
			return $h . '</div>';
		};
		$cards = [
			'none'       => [ 'Off', 'Honeypot, timing and rate limits only.', 'shield' ],
			'turnstile'  => [ 'Cloudflare Turnstile', 'Usually invisible. Free, private, no puzzles.', 'cloud' ],
			'recaptcha2' => [ 'reCAPTCHA v2', 'The "I\'m not a robot" checkbox.', 'square-check' ],
			'recaptcha3' => [ 'reCAPTCHA v3', 'Invisible. Scores each visitor from 0 to 1.', 'gauge' ],
			'hcaptcha'   => [ 'hCaptcha', 'A privacy-focused checkbox challenge.', 'shield-check' ],
		];
		$forms_on = CE::enabled( 'forms' );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="ce-form-admin"><input type="hidden" name="action" value="ce_captcha_save">';
		wp_nonce_field( 'ce_captcha_save' );
		CE::card_open( 'Provider', 'One captcha for the whole site: the sign-in page and your forms. ' . ( $forms_on ? 'Individual forms can turn this off or use another provider. A form whose captcha isn’t fully set up won’t accept submissions.' : 'Forms is switched off, so for now it is only used on sign-in.' ) );
		echo '<div class="ce-choices">';
		foreach ( $cards as $k => $c ) {
			$ready = 'none' === $k || self::captcha_ready( $k, $g );
			echo '<label class="ce-choice"><input type="radio" name="ce[provider]" value="' . esc_attr( $k ) . '"' . checked( $g['provider'], $k, false ) . '><span class="ce-choice__ico">' . CE::icon( $c[2] ) . '</span><strong>' . esc_html( $c[0] ) . '</strong><em>' . esc_html( $c[1] ) . '</em>' . ( $ready ? '' : '<span class="ce-badge ce-badge--grey">Needs keys</span>' ) . '</label>'; // phpcs:ignore
		}
		echo '</div>';
		CE::card_close();

		foreach ( self::CAPTCHA as $p => $c ) {
			echo '<div data-when="provider=' . esc_attr( $p ) . '">';
			CE::card_open( 'Keys', 'Your ' . esc_html( $c[0] ) . ' keys. Create a site for this domain at <a href="' . esc_url( $c[3] ) . '" target="_blank" rel="noopener">' . esc_html( wp_parse_url( $c[3], PHP_URL_HOST ) ) . '</a> and paste both keys here.' . ( 'recaptcha3' === $p ? ' v3 keys only work with v3, and v2 keys only with v2.' : '' ), '', 'key-round' );
			CE::row( 'Site key', CE::in( $p . '_site', $g[ $p . '_site' ], 'text', 'autocomplete="off" spellcheck="false" class="ce-mono"' ) );
			$const = 'CE_' . strtoupper( $p ) . '_SECRET';
			$saved = '' !== (string) $g[ $p . '_secret' ];
			CE::row( 'Secret key', defined( $const ) ? '<span class="ce-muted">Set in wp-config.php as <code>' . esc_html( $const ) . '</code></span>' : CE::in( $p . '_secret', '', 'password', 'autocomplete="new-password" placeholder="' . ( $saved ? '••••••••  (saved, leave blank to keep)' : '' ) . '"' ) . ( $saved ? '<br>' . CE::sw( $p . '_secret_clear', 0, 'Remove the saved secret key' ) : '' ), 'Only ever sent from your server to the provider, and never shown again once saved. You can also define <code>' . esc_html( $const ) . '</code> in wp-config.php.' );
			CE::card_close();
			echo '</div>';
		}

		echo '<div data-when="provider=turnstile|recaptcha2|recaptcha3|hcaptcha">';
		CE::card_open( 'Settings', 'Where the captcha is used, and what happens when it can’t run.', '', 'sliders-horizontal' );
		$login = ! empty( CE_Guard::o()['login_captcha'] );
		CE::row( 'Sign-in', '<span class="ce-badge ' . ( $login ? 'ce-badge--green' : 'ce-badge--grey' ) . '">' . ( $login ? 'On' : 'Off' ) . '</span>', 'Sign-in, lost password and registration. Switch it on or off in <a href="' . esc_url( CE_Guard::url() ) . '">Settings › Security › Sign-in</a>.' );
		if ( $forms_on ) {
			CE::row( 'Forms', $seg( 'scope', $g['scope'], [ 'all' => 'Every form', 'chosen' => 'Only forms I switch on' ] ), 'With "Only forms I switch on", open a form’s Settings and set Captcha to Always on.' );
			$forms = $wpdb->get_results( 'SELECT id, title FROM ' . CE::t( 'forms' ) . ' ORDER BY title' ); // phpcs:ignore
			if ( $forms ) {
				$h = '';
				foreach ( $forms as $fm ) {
					$h .= '<label class="ce-inline"><input type="checkbox" name="ce[exclude][]" value="' . (int) $fm->id . '"' . checked( in_array( (int) $fm->id, array_map( 'intval', (array) $g['exclude'] ), true ), true, false ) . '> ' . esc_html( $fm->title ) . '</label>';
				}
				echo '<div data-when="scope=all">';
				CE::row( 'Except', $h, 'These forms have no captcha at all. A form set to “Always on” in its own Settings still uses one.' );
				echo '</div>';
			}
			CE::row( 'Logged-in people', CE::sw( 'skip_logged_in', $g['skip_logged_in'], 'Skip the captcha for anyone who is logged in' ), 'Applies to every logged-in account, including subscribers who registered themselves. Switch off if anyone can register on this site.' );
			CE::row( 'If the service is down', $seg( 'fail', $g['fail'], [ 'block' => 'Ask them to try again', 'spam' => 'Accept and file as spam' ] ), 'Filed entries wait in Entries › Spam so nothing is lost.' );
		} else {
			CE::row( 'Forms', '<span class="ce-badge ce-badge--grey">Forms is off</span>', 'Switch on Form Builder on the <a href="' . esc_url( CE::url( 'cooper-essentials' ) ) . '">Core Essentials dashboard</a> to protect forms too. Your captcha settings are kept either way.' );
		}
		CE::card_close();
		echo '</div>';

		echo '<div data-when="provider=turnstile|recaptcha2|hcaptcha">';
		CE::card_open( 'Design', 'How the captcha looks on your forms and sign-in page.', '', 'palette' );
		CE::row( 'Theme', $seg( 'theme', $g['theme'], [ 'auto' => 'Match the visitor', 'light' => 'Light', 'dark' => 'Dark' ] ) );
		CE::row( 'Size', $seg( 'size', $g['size'], [ 'normal' => 'Normal', 'compact' => 'Compact' ] ) );
		echo '<div data-when="provider=turnstile">';
		CE::row( 'Turnstile widget', $seg( 'appearance', $g['appearance'], [ 'always' => 'Always visible', 'interaction-only' => 'Only when a check is needed' ] ) );
		echo '</div>';
		CE::card_close();
		echo '</div>';

		echo '<div data-when="provider=recaptcha3">';
		CE::card_open( 'reCAPTCHA v3 rules', 'v3 never shows a puzzle. Google scores each submission from 0.0 (likely a bot) to 1.0 (likely a person).' );
		CE::row( 'Lowest score allowed', CE::in( 'v3_score', $g['v3_score'], 'number', 'min="0.1" max="0.9" step="0.1" style="width:110px"' ), '0.5 suits most sites. Raise it if spam gets through; lower it if real people are turned away. Each form can override this.' );
		if ( $forms_on ) {
			CE::row( 'Below that score on a form', $seg( 'v3_low', $g['v3_low'], [ 'block' => 'Refuse with a message', 'spam' => 'Accept and file as spam' ] ) );
		}
		CE::card_close();
		echo '</div>';
		CE::form_end();
	}

	/** Consent links: up to five [ text, page ] or [ text, url ]. Pages must be published; addresses must be http(s). */
	static function clean_links( $links ) {
		$out = [];
		foreach ( array_slice( (array) $links, 0, 5 ) as $l ) {
			$l    = (array) $l;
			$text = trim( sanitize_text_field( $l['text'] ?? '' ) );
			$page = (int) ( $l['page'] ?? 0 );
			$url  = esc_url_raw( trim( (string) ( $l['url'] ?? '' ) ), [ 'http', 'https' ] );
			if ( '' === $text ) {
				continue;
			}
			if ( $page && 'publish' !== get_post_status( $page ) ) {
				$page = 0;
			}
			$out[] = [ 'text' => mb_substr( $text, 0, 80 ), 'page' => $page, 'url' => $page ? '' : $url ];
		}
		return $out;
	}

	/** The consent text with its policy links: each link's words become a link the first time they appear. */
	static function consent_html( $f ) {
		$html = esc_html( $f['label'] );
		$put  = []; // links go in at the end, so one link's words are never looked for inside another link
		foreach ( (array) ( $f['links'] ?? [] ) as $l ) {
			$href = ! empty( $l['page'] ) ? get_permalink( (int) $l['page'] ) : ( $l['url'] ?? '' );
			if ( ! $href || '' === ( $l['text'] ?? '' ) ) {
				continue;
			}
			$words = esc_html( $l['text'] );
			$pos   = stripos( $html, $words );
			$a     = '<a href="' . esc_url( $href ) . '" target="_blank" rel="noopener">';
			if ( false === $pos ) {
				$put[ "\x01" . count( $put ) . "\x02" ] = ' (' . $a . $words . '</a>)'; // the words aren't in the text: add the link after it
				$html .= "\x01" . ( count( $put ) - 1 ) . "\x02";
				continue;
			}
			$key         = "\x01" . count( $put ) . "\x02";
			$put[ $key ] = $a . substr( $html, $pos, strlen( $words ) ) . '</a>';
			$html        = substr( $html, 0, $pos ) . $key . substr( $html, $pos + strlen( $words ) );
		}
		return strtr( $html, $put );
	}

	/** Published pages for the consent link picker, the privacy policy page first. */
	static function link_pages() {
		$priv  = (int) get_option( 'wp_page_for_privacy_policy' );
		$pages = get_pages( [ 'post_status' => 'publish', 'sort_column' => 'post_title', 'number' => 300 ] );
		$out   = [];
		foreach ( $pages as $p ) {
			$out[] = [ 'id' => (int) $p->ID, 'title' => ( $p->post_title ?: '#' . $p->ID ) . ( $p->ID === $priv ? ' (privacy policy)' : '' ), 'url' => get_permalink( $p ) ];
		}
		usort( $out, function ( $a, $b ) use ( $priv ) {
			return ( $b['id'] === $priv ) <=> ( $a['id'] === $priv );
		} );
		return $out;
	}

	static function builder( $id ) {
		$f = $id ? self::get( $id ) : null;
		echo '<div class="wrap ce-wrap cb-wrap"><h1 class="screen-reader-text">' . esc_html( $f ? 'Edit form' : 'New form' ) . '</h1><hr class="wp-header-end">';
		$data = [
			'id'    => $f ? (int) $f->id : 0,
			'title' => $f ? $f->title : '',
			'form'  => $f ? $f->config : self::blank(),
			'list'  => CE::url( 'ce-forms' ),
			'captcha' => [
				'provider'   => self::captcha_opts()['provider'],
				'scope'      => self::captcha_opts()['scope'],
				'score'      => (float) self::captcha_opts()['v3_score'],
				'names'      => array_map( function ( $c ) { return $c[0]; }, self::CAPTCHA ),
				'configured' => self::captcha_configured(),
				'url'        => CE_Guard::url( 'captcha' ),
			],
			'pages'     => self::link_pages(),
			'mail'      => [ 'from' => apply_filters( 'wp_mail_from', get_option( 'admin_email' ) ), 'name' => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), 'noreply' => is_email( self::noreply() ) ? self::noreply() : '' ],
			'privacy'   => (int) get_option( 'wp_page_for_privacy_policy' ) && 'publish' === get_post_status( (int) get_option( 'wp_page_for_privacy_policy' ) ) ? (int) get_option( 'wp_page_for_privacy_policy' ) : 0,
			'elementor' => defined( 'ELEMENTOR_VERSION' ),
			'css'       => CE::asset( 'css/front.css' ),
			'entries'   => $f ? CE::url( 'ce-entries', [ 'form' => (int) $f->id ] ) : '',
		];
		echo '<script type="application/json" id="ce-builder-data">' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP ) . '</script>';
		echo '<div id="ce-builder" class="cb"><p class="cb-boot">Loading the form designer…</p></div></div>';
	}

	static function save( $d, $tab ) {
		if ( 'captcha' === $tab ) {
			$o = self::captcha_opts();
			$o['provider']       = ( 'none' === ( $d['provider'] ?? '' ) || isset( self::CAPTCHA[ $d['provider'] ?? '' ] ) ) ? $d['provider'] : 'none';
			// The form-only settings are not on the page while Forms is off: keep what was saved.
			if ( isset( $d['scope'] ) ) {
				$o['scope']   = 'chosen' === $d['scope'] ? 'chosen' : 'all';
				$o['exclude'] = array_values( array_filter( array_map( 'intval', (array) ( $d['exclude'] ?? [] ) ) ) ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- a list of pages to skip, not a query
			}
			if ( isset( $d['skip_logged_in'] ) ) {
				$o['skip_logged_in'] = CE::b( $d['skip_logged_in'] );
			}
			$o['theme']          = in_array( $d['theme'] ?? '', [ 'auto', 'light', 'dark' ], true ) ? $d['theme'] : 'auto';
			$o['size']           = 'compact' === ( $d['size'] ?? '' ) ? 'compact' : 'normal';
			$o['appearance']     = 'interaction-only' === ( $d['appearance'] ?? '' ) ? 'interaction-only' : 'always';
			$o['v3_score']       = max( 0.1, min( 0.9, round( (float) ( $d['v3_score'] ?? 0.5 ), 1 ) ) );
			if ( isset( $d['v3_low'] ) ) {
				$o['v3_low'] = 'spam' === $d['v3_low'] ? 'spam' : 'block';
			}
			if ( isset( $d['fail'] ) ) {
				$o['fail'] = 'spam' === $d['fail'] ? 'spam' : 'block';
			}
			foreach ( array_keys( self::CAPTCHA ) as $p ) {
				if ( isset( $d[ $p . '_site' ] ) ) {
					$o[ $p . '_site' ] = sanitize_text_field( $d[ $p . '_site' ] );
				}
				// Secrets are never printed back into the page: an empty field keeps the saved one.
				if ( ! empty( $d[ $p . '_secret_clear' ] ) ) {
					$o[ $p . '_secret' ] = '';
				} elseif ( isset( $d[ $p . '_secret' ] ) && '' !== trim( $d[ $p . '_secret' ] ) ) {
					$o[ $p . '_secret' ] = CE_Vault::seal( sanitize_text_field( $d[ $p . '_secret' ] ), 'captcha.' . $p . '_secret' );
				}
			}
			delete_option( 'ce_captcha_health' ); // new keys get a fresh chance
			if ( CE::enabled( 'perf' ) ) {
				CE_Perf::purge(); // cached pages carry the old widget settings
			}
			if ( 'none' !== $o['provider'] && ! self::captcha_ready( $o['provider'], $o ) ) {
				update_option( 'ce_forms_captcha', $o );
				return 'err:Saved, but ' . self::CAPTCHA[ $o['provider'] ][0] . ' needs both keys before it turns on';
			}
			update_option( 'ce_forms_captcha', $o );
			return 'saved';
		}
		if ( 'settings' !== $tab ) {
			return 'saved';
		}
		$o     = self::opts();
		$int   = function ( $k, $min, $max ) use ( $d, $o ) {
			return max( $min, min( $max, (int) ( $d[ $k ] ?? $o[ $k ] ) ) );
		};
		$proxies = [];
		foreach ( preg_split( '/[\s,]+/', (string) ( $d['proxies'] ?? '' ) ) as $p ) {
			$p = trim( $p );
			$ip = explode( '/', $p )[0];
			if ( '' !== $p && filter_var( $ip, FILTER_VALIDATE_IP ) ) {
				$proxies[] = $p;
			}
		}
		update_option( 'ce_forms_opt', [
			'store_ip'         => CE::b( $d['store_ip'] ?? 0 ),
			'retention'        => max( 0, (int) ( $d['retention'] ?? 0 ) ),
			'blocked'          => sanitize_textarea_field( $d['blocked'] ?? '' ),
			'rate'             => $int( 'rate', 1, 100 ),
			'rate_ip_hour'     => $int( 'rate_ip_hour', 0, 1000 ),
			'rate_form_hour'   => $int( 'rate_form_hour', 0, 100000 ),
			'file_types'       => array_values( array_intersect( array_map( 'sanitize_key', (array) ( $d['file_types'] ?? [] ) ), array_keys( CE_Files::TYPES ) ) ),
			'max_file_mb'      => $int( 'max_file_mb', 1, 100 ),
			'max_request_mb'   => $int( 'max_request_mb', 1, 200 ),
			'quota_mb'         => $int( 'quota_mb', 0, 1000000 ),
			'upload_ip_mb'     => $int( 'upload_ip_mb', 0, 10000 ),
			'auto_per_address' => $int( 'auto_per_address', 0, 100 ),
			'auto_per_hour'    => $int( 'auto_per_hour', 0, 10000 ),
			'proxies'          => implode( "\n", $proxies ),
			'ip_header'        => isset( CE_Net::HEADERS[ $d['ip_header'] ?? '' ] ) ? $d['ip_header'] : '',
		] );
		return 'saved';
	}

	/* ------------------------------------------------------------- entries */

	static function entries_page() {
		if ( ! CE::guard( 'forms', 'Form Entries' ) ) {
			return;
		}
		global $wpdb;
		$et = CE::t( 'entries' );
		$eid = (int) ( $_GET['entry'] ?? 0 ); // phpcs:ignore
		if ( $eid ) {
			self::entry_detail( $eid );
			return;
		}
		$form   = (int) ( $_GET['form'] ?? 0 ); // phpcs:ignore
		$status = sanitize_key( $_GET['status'] ?? '' ); // phpcs:ignore
		$q      = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) ); // phpcs:ignore
		$paged  = max( 1, (int) ( $_GET['paged'] ?? 1 ) ); // phpcs:ignore
		$per    = 20;

		CE::head( 'Form Entries', 'Every submission, stored in your own database.' );
		$where = [ '1=1' ];
		$args  = [];
		if ( $form ) {
			$where[] = 'form_id=%d';
			$args[]  = $form;
		}
		if ( 'starred' === $status ) {
			$where[] = "starred=1 AND status IN ('unread','read')";
		} elseif ( in_array( $status, [ 'unread', 'spam', 'trash' ], true ) ) {
			$where[] = 'status=%s';
			$args[]  = $status;
		} else {
			$where[] = "status IN ('unread','read')";
		}
		$w       = implode( ' AND ', $where );
		$capped  = false;
		if ( $q ) {
			// Answers are encrypted, so the database can't search them: decrypt and match here, newest first.
			list( $ids, $capped ) = self::search_ids( $et, $w, $args, $q );
			$total = count( $ids );
			$page  = array_slice( $ids, ( $paged - 1 ) * $per, $per );
			$rows  = $page ? $wpdb->get_results( "SELECT * FROM $et WHERE id IN (" . implode( ',', array_map( 'intval', $page ) ) . ') ORDER BY id DESC' ) : []; // phpcs:ignore
		} else {
			$total = (int) ( $args ? $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $et WHERE $w", $args ) ) : $wpdb->get_var( "SELECT COUNT(*) FROM $et WHERE $w" ) ); // phpcs:ignore
			$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $et WHERE $w ORDER BY id DESC LIMIT %d OFFSET %d", array_merge( $args, [ $per, ( $paged - 1 ) * $per ] ) ) ); // phpcs:ignore
		}
		$rows = self::rows( $rows );
		$forms = $wpdb->get_results( 'SELECT id,title FROM ' . CE::t( 'forms' ) . ' ORDER BY title' ); // phpcs:ignore
		$titles = [];
		foreach ( $forms as $f ) {
			$titles[ $f->id ] = $f->title;
		}
		$cnt = $wpdb->get_results( "SELECT status, COUNT(*) n FROM $et" . ( $form ? $wpdb->prepare( ' WHERE form_id=%d', $form ) : '' ) . ' GROUP BY status', OBJECT_K ); // phpcs:ignore
		$n   = function ( $s ) use ( $cnt ) {
			return isset( $cnt[ $s ] ) ? (int) $cnt[ $s ]->n : 0;
		};
		$base = [ 'form' => $form ?: null ];

		echo '<ul class="ce-subnav">';
		foreach ( [ '' => [ 'All', $n( 'unread' ) + $n( 'read' ) ], 'unread' => [ 'Unread', $n( 'unread' ) ], 'starred' => [ 'Starred', null ], 'spam' => [ 'Spam', $n( 'spam' ) ], 'trash' => [ 'Trash', $n( 'trash' ) ] ] as $k => $l ) {
			echo '<li><a class="' . ( $status === $k ? 'is-active' : '' ) . '" href="' . esc_url( CE::url( 'ce-entries', array_merge( $base, [ 'status' => $k ?: null ] ) ) ) . '">' . esc_html( $l[0] ) . ( null !== $l[1] ? ' <span>' . (int) $l[1] . '</span>' : '' ) . '</a></li>'; // phpcs:ignore
		}
		echo '</ul>';

		echo '<form method="get" class="ce-filter"><input type="hidden" name="page" value="ce-entries"><input type="hidden" name="status" value="' . esc_attr( $status ) . '">';
		echo '<select name="form" aria-label="Form"><option value="0">All forms</option>';
		foreach ( $forms as $f ) {
			echo '<option value="' . (int) $f->id . '"' . selected( $form, (int) $f->id, false ) . '>' . esc_html( $f->title ) . '</option>';
		}
		echo '</select><input type="search" name="s" value="' . esc_attr( $q ) . '" placeholder="Search entries" aria-label="Search entries"><button class="ce-btn ce-btn--dark ce-btn--sm">Filter</button>';
		if ( current_user_can( 'ce_entries' ) ) {
			echo '<a class="ce-btn ce-btn--ghost ce-btn--sm" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=ce_entries_export&form=' . $form ), 'ce_entries' ) ) . '">Export CSV</a>';
		}
		echo '</form>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="ce_entries_bulk">';
		wp_nonce_field( 'ce_entries' );
		CE::card_open();
		echo $capped ? '<p class="ce-help">Searched the newest ' . esc_html( number_format_i18n( (int) apply_filters( 'ce_entries_search_limit', self::SEARCH_LIMIT ) ) ) . ' entries. Pick a form to search further back.</p>' : ''; // phpcs:ignore
		if ( ! $rows ) {
			echo '<div class="ce-empty"><h3>No entries here</h3><p>Submissions will appear as soon as someone fills in one of your forms.</p></div>';
		} else {
			echo '<div class="ce-bulk"><select name="do" aria-label="Bulk action"><option value="">Bulk actions</option><option value="read">Mark as read</option><option value="unread">Mark as unread</option><option value="star">Star</option><option value="spam">Mark as spam</option><option value="trash">Move to trash</option><option value="restore">Restore</option><option value="delete">Delete permanently</option></select><button class="ce-btn ce-btn--dark ce-btn--sm">Apply</button></div>';
			echo '<div class="ce-scroll" role="region" aria-label="Form entries" tabindex="0"><table class="ce-table ce-entries-table"><thead><tr><th class="ce-check"><input type="checkbox" class="ce-all" aria-label="Select all entries"></th><th><span class="screen-reader-text">Starred</span></th><th>Entry</th><th>Form</th><th>Preview</th><th>Received</th></tr></thead><tbody>';
			foreach ( $rows as $r ) {
				$d  = json_decode( $r->data, true ) ?: [];
				$pv = [];
				foreach ( array_slice( $d, 0, 3 ) as $x ) {
					$pv[] = '<span class="ce-muted">' . esc_html( $x['label'] ) . ':</span> ' . esc_html( mb_strimwidth( is_array( $x['value'] ) ? implode( ', ', $x['value'] ) : $x['value'], 0, 40, '…' ) );
				}
				echo '<tr class="' . ( 'unread' === $r->status ? 'is-unread' : '' ) . '"><td class="ce-check"><input type="checkbox" name="ids[]" value="' . (int) $r->id . '" aria-label="Select entry #' . (int) $r->id . '"></td><td class="ce-star">' . ( $r->starred ? '★' : '☆' ) . '</td>';
				echo '<td><a class="ce-strong" href="' . esc_url( CE::url( 'ce-entries', [ 'entry' => $r->id ] ) ) . '">#' . (int) $r->id . '</a></td><td>' . esc_html( $titles[ $r->form_id ] ?? 'Deleted form' ) . '</td><td>' . implode( ' &nbsp; ', $pv ) . '</td>'; // phpcs:ignore
				echo '<td>' . esc_html( mysql2date( 'M j, Y g:i a', $r->created ) ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
		}
		CE::card_close();
		echo '</form>';
		$pages = (int) ceil( $total / $per );
		if ( $pages > 1 ) {
			echo '<div class="ce-pager">' . paginate_links( [ 'base' => add_query_arg( 'paged', '%#%' ), 'format' => '', 'current' => $paged, 'total' => $pages ] ) . '</div>'; // phpcs:ignore
		}
		CE::foot();
	}

	/** Search limit: entries decrypted per search. Filter ce_entries_search_limit to change it. */
	const SEARCH_LIMIT = 5000;

	/** Ids of entries whose answers contain $q (any case), newest first. [ ids, true if the limit was reached ] */
	private static function search_ids( $et, $w, $args, $q ) {
		global $wpdb;
		$limit = (int) apply_filters( 'ce_entries_search_limit', self::SEARCH_LIMIT );
		$found = [];
		$seen  = 0;
		$after = PHP_INT_MAX;
		$needle = mb_strtolower( $q );
		do {
			$batch = $wpdb->get_results( $wpdb->prepare( "SELECT id, data FROM $et WHERE $w AND id < %d ORDER BY id DESC LIMIT 250", array_merge( $args, [ $after ] ) ) ); // phpcs:ignore
			foreach ( $batch as $r ) {
				$after = (int) $r->id;
				$seen++;
				$hay = '';
				foreach ( self::entry_data( $r->data ) as $x ) {
					$v    = $x['value'] ?? '';
					$hay .= ' ' . ( $x['label'] ?? '' ) . ' ' . ( is_array( $v ) ? implode( ' ', $v ) : (string) $v );
				}
				if ( false !== mb_strpos( mb_strtolower( $hay ), $needle ) ) {
					$found[] = (int) $r->id;
				}
			}
		} while ( count( $batch ) === 250 && $seen < $limit );
		return [ $found, $seen >= $limit && count( $batch ) === 250 ];
	}

	static function entry_detail( $eid ) {
		global $wpdb;
		$r = self::row( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . CE::t( 'entries' ) . ' WHERE id=%d', $eid ) ) ); // phpcs:ignore
		CE::head( 'Entry #' . $eid, 'Submitted ' . ( $r ? mysql2date( 'F j, Y \a\t g:i a', $r->created ) : '' ) );
		if ( ! $r || ! self::can_access_entry( $r ) ) {
			echo '<div class="ce-card ce-empty"><h3>Entry not found</h3></div>';
			CE::foot();
			return;
		}
		if ( ! empty( $r->unreadable ) ) {
			echo '<div class="ce-notice ce-notice--warn">Part of this entry was encrypted with a key that is no longer in wp-config.php, so it can’t be shown. <a href="' . esc_url( CE_Guard::url( 'encryption' ) ) . '">Settings › Security › Encryption</a></div>';
		}
		$files = json_decode( (string) ( $r->files ?? '' ), true );
		$files = is_array( $files ) ? $files : [];
		if ( 'unread' === $r->status ) {
			$wpdb->update( CE::t( 'entries' ), [ 'status' => 'read' ], [ 'id' => $eid ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table
			CE::bust_entries();
		}
		$f = self::get( $r->form_id );
		$a = function ( $do ) use ( $eid ) {
			return esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=ce_entries_bulk&do=' . $do . '&ids=' . $eid . '&back=detail' ), 'ce_entries' ) );
		};
		echo '<div class="ce-toolbar"><a class="ce-btn ce-btn--ghost" href="' . esc_url( CE::url( 'ce-entries' ) ) . '">All entries</a> <a class="ce-btn ce-btn--ghost" href="' . $a( $r->starred ? 'unstar' : 'star' ) . '">' . ( $r->starred ? 'Remove star' : 'Star' ) . '</a> <a class="ce-btn ce-btn--ghost" href="' . $a( 'unread' ) . '">Mark unread</a> <a class="ce-btn ce-btn--ghost" href="' . $a( 'spam' ) . '">Spam</a> <a class="ce-btn ce-btn--ghost" href="' . $a( 'trash' ) . '">Trash</a> <a class="ce-btn ce-btn--danger" data-confirm="Delete this entry permanently?" href="' . $a( 'delete' ) . '">Delete</a></div>'; // phpcs:ignore
		CE::card_open( $f ? $f->title : 'Deleted form' );
		echo '<dl class="ce-dl">';
		foreach ( (array) json_decode( $r->data, true ) as $x ) {
			$v = $x['value'] ?? '';
			$v = is_array( $v ) ? implode( ', ', array_filter( $v, 'is_scalar' ) ) : (string) $v;
			echo '<dt>' . esc_html( $x['label'] ?? '' ) . '</dt><dd>';
			if ( 'file' === ( $x['type'] ?? '' ) && $v ) {
				$rec = $files[ $x['name'] ] ?? null;
				if ( $rec ) {
					$scan = [ 'clean' => 'scanned, clean', 'none' => 'not scanned' ][ $rec['scan'] ?? 'none' ] ?? 'not scanned';
					echo '<a href="' . esc_url( self::file_url( $eid, $x['name'] ) ) . '">' . esc_html( $rec['name'] ) . '</a> <span class="ce-muted">' . esc_html( size_format( (int) $rec['size'] ) . ' · ' . $scan ) . '</span>';
				} elseif ( self::is_web_address( $v ) ) {
					// A link from before 1.9 that has not been moved into private storage yet.
					echo '<a href="' . esc_url( $v ) . '" rel="noopener noreferrer">' . esc_html( basename( (string) wp_parse_url( $v, PHP_URL_PATH ) ) ) . '</a> <span class="ce-muted">(public link from an older version)</span>';
				} else {
					echo esc_html( $v );
				}
			} elseif ( 'email' === $x['type'] && $v ) {
				echo '<a href="mailto:' . esc_attr( $v ) . '">' . esc_html( $v ) . '</a>';
			} else {
				echo '' === $v ? '<span class="ce-muted">Not provided</span>' : nl2br( esc_html( $v ) ); // phpcs:ignore
			}
			echo '</dd>';
		}
		echo '</dl>';
		CE::card_close();
		CE::card_open( 'Details' );
		echo '<dl class="ce-dl"><dt>Status</dt><dd>' . esc_html( ucfirst( 'unread' === $r->status ? 'read' : $r->status ) ) . '</dd><dt>Page</dt><dd>' . ( $r->page_url ? '<a href="' . esc_url( $r->page_url ) . '" target="_blank" rel="noopener">' . esc_html( $r->page_url ) . '</a>' : '–' ) . '</dd><dt>IP address</dt><dd>' . esc_html( $r->ip ?: 'Not stored' ) . '</dd><dt>Browser</dt><dd>' . esc_html( $r->user_agent ?: '–' ) . '</dd></dl>'; // phpcs:ignore
		CE::card_close();
		CE::foot();
	}

	static function entries_bulk() {
		check_admin_referer( 'ce_entries' );
		if ( ! current_user_can( 'ce_entries' ) ) {
			wp_die( 'Not allowed', 403 );
		}
		global $wpdb;
		$t   = CE::t( 'entries' );
		$ids = isset( $_REQUEST['ids'] ) ? array_filter( array_map( 'intval', (array) ( is_array( $_REQUEST['ids'] ) ? $_REQUEST['ids'] : explode( ',', $_REQUEST['ids'] ) ) ) ) : []; // phpcs:ignore
		if ( $ids ) {
			// Object-level check: drop entries this person may not touch (see the ce_user_can_access_entry filter).
			$rows = $wpdb->get_results( "SELECT * FROM $t WHERE id IN (" . implode( ',', $ids ) . ')' ); // phpcs:ignore
			$ids  = array_values( array_map( 'intval', wp_list_pluck( array_filter( (array) $rows, [ __CLASS__, 'can_access_entry' ] ), 'id' ) ) );
		}
		$do  = sanitize_key( $_REQUEST['do'] ?? '' ); // phpcs:ignore
		if ( $ids && $do ) {
			$in = implode( ',', $ids );
			switch ( $do ) {
				case 'read':
				case 'unread':
				case 'spam':
				case 'trash':
					$wpdb->query( $wpdb->prepare( "UPDATE $t SET status=%s WHERE id IN ($in)", $do ) ); // phpcs:ignore
					break;
				case 'restore':
					$wpdb->query( "UPDATE $t SET status='read' WHERE id IN ($in)" ); // phpcs:ignore
					break;
				case 'star':
					$wpdb->query( "UPDATE $t SET starred=1 WHERE id IN ($in)" ); // phpcs:ignore
					break;
				case 'unstar':
					$wpdb->query( "UPDATE $t SET starred=0 WHERE id IN ($in)" ); // phpcs:ignore
					break;
				case 'delete':
					CE_Files::delete_for_rows( $wpdb->get_results( "SELECT id, files FROM $t WHERE id IN ($in)" ) ); // phpcs:ignore
					$wpdb->query( "DELETE FROM $t WHERE id IN ($in)" ); // phpcs:ignore
					break;
			}
			CE::bust_entries();
		}
		$back = ( isset( $_REQUEST['back'] ) && 'detail' === $_REQUEST['back'] && 'delete' !== $do && $ids ) ? CE::url( 'ce-entries', [ 'entry' => $ids[0], 'ce_msg' => 'updated' ] ) : CE::url( 'ce-entries', [ 'ce_msg' => 'updated' ] ); // phpcs:ignore
		wp_safe_redirect( $back );
		exit;
	}

	static function export() {
		check_admin_referer( 'ce_entries' );
		if ( ! current_user_can( 'ce_entries' ) ) {
			wp_die( 'Not allowed', 403 );
		}
		global $wpdb;
		$form = (int) ( $_GET['form'] ?? 0 ); // phpcs:ignore
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore
		}
		// 200 entries at a time, twice: once to learn the columns, once to write the rows. All of them never have to fit in memory.
		$each = function ( $fn ) use ( $wpdb, $form ) {
			$last = 0;
			do {
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . CE::t( 'entries' ) . " WHERE status IN ('unread','read') AND id > %d" . ( $form ? $wpdb->prepare( ' AND form_id=%d', $form ) : '' ) . ' ORDER BY id ASC LIMIT 200', $last ) ); // phpcs:ignore
				foreach ( $rows as $raw ) {
					$last = (int) $raw->id;
					$r    = self::row( $raw );
					if ( self::can_access_entry( $r ) ) {
						$fn( $r );
					}
				}
			} while ( count( $rows ) === 200 );
		};
		$cols = [];
		$each( function ( $r ) use ( &$cols ) {
			foreach ( (array) json_decode( $r->data, true ) as $x ) {
				$cols[ $x['name'] ?? $x['label'] ?? '' ] = $x['label'] ?? '';
			}
		} );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="cooper-entries-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$o = fopen( 'php://output', 'w' );
		fwrite( $o, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- streams the CSV to the browser
		fputcsv( $o, array_merge( [ 'ID', 'Form', 'Date' ], array_values( $cols ) ), ',', '"', '' );
		$each( function ( $r ) use ( $o, $cols ) {
			$map = [];
			foreach ( (array) json_decode( $r->data, true ) as $x ) {
				$v = $x['value'] ?? '';
				$v = is_array( $v ) ? implode( ', ', array_filter( $v, 'is_scalar' ) ) : (string) $v;
				$map[ $x['name'] ?? $x['label'] ?? '' ] = preg_match( '/^[=+\-@\t\r]/', $v ) ? "'" . $v : $v; // neutralise spreadsheet formulas
			}
			$line = [ $r->id, $r->form_id, $r->created ];
			foreach ( array_keys( $cols ) as $k ) {
				$line[] = $map[ $k ] ?? '';
			}
			fputcsv( $o, $line, ',', '"', '' );
		} );
		fclose( $o ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streams the CSV to the browser
		exit;
	}
}
