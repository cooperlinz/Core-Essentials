<?php
/**
 * Users › Spam accounts: find accounts made by spam bots and delete them in bulk, quietly, and stop
 * the same email domains signing up again.
 *
 * Safe by design:
 * - Administrators, staff (anyone who can write posts, moderate, manage the shop or manage users), super
 *   admins and the person doing the clean-up are never listed and can never be deleted here.
 * - Accounts that wrote posts or pages, or placed WooCommerce orders, are always skipped, whatever is checked.
 * - Nobody is emailed: every email WordPress or a plugin would send while the accounts are deleted is dropped.
 *
 * Always available to people who can delete users, whatever modules are switched on.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CE_Accounts {

	const SLUG     = 'ce-accounts';
	const OPT      = 'ce_accounts';
	const LOG      = 'ce_accounts_log';
	const PER_PAGE = 100;
	const MAX_IDS  = 50000;
	const BATCH    = 50;

	/** Words that turn up again and again in spam sign-ups. Matched against the username, email, name and website. */
	const WORDS = [ 'btc', 'bitcoin', 'crypto', 'usdt', 'binance', 'airdrop', 'blockchain', 'casino', 'forex', 'viagra', 'blogspot', 'telegra.ph', 'http://', 'https://', 'www.' ];

	/** Big free email providers: real people use these, so they are never offered as something to block. */
	const COMMON = [ 'gmail.com', 'googlemail.com', 'outlook.com', 'hotmail.com', 'live.com', 'msn.com', 'yahoo.com', 'icloud.com', 'me.com', 'mac.com', 'aol.com', 'proton.me', 'protonmail.com', 'gmx.com', 'gmx.de', 'web.de', 'mail.com', 'yandex.ru', 'qq.com', 'hotmail.co.uk', 'yahoo.co.uk', 'btinternet.com', 'comcast.net', 'att.net', 'verizon.net' ];

	/** Capabilities that make an account staff. Staff are never listed or deleted here. */
	const STAFF_CAPS = [ 'edit_posts', 'moderate_comments', 'manage_options', 'list_users', 'manage_woocommerce', 'edit_shop_orders', 'manage_network' ];

	static function init() {
		add_action( 'admin_menu', [ __CLASS__, 'menu' ] );
		add_action( 'wp_ajax_ce_acc_ids', [ __CLASS__, 'ajax_ids' ] );
		add_action( 'wp_ajax_ce_acc_delete', [ __CLASS__, 'ajax_delete' ] );
		add_action( 'admin_post_ce_acc_block', [ __CLASS__, 'save_block' ] );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'assets' ] );
		// Blocked email domains: WordPress's own sign-up page, and WooCommerce's (My Account and checkout).
		add_filter( 'registration_errors', [ __CLASS__, 'check_signup' ], 20, 3 );
		add_filter( 'woocommerce_registration_errors', [ __CLASS__, 'check_signup' ], 20, 3 );
	}

	static function can() {
		return current_user_can( 'list_users' ) && current_user_can( 'delete_users' );
	}

	static function menu() {
		add_submenu_page( 'users.php', 'Spam accounts', 'Spam accounts', 'delete_users', self::SLUG, [ __CLASS__, 'page' ] );
	}

	static function assets() {
		if ( self::SLUG !== CE::page_slug() ) {
			return;
		}
		wp_enqueue_style( 'ce-accounts', CE::asset( 'css/accounts.css' ), [ 'ce-admin' ], CE_VERSION );
		wp_enqueue_script( 'ce-accounts', CE::asset( 'js/accounts.js' ), [], CE_VERSION, true );
		wp_localize_script( 'ce-accounts', 'CE_ACC', [
			'ajax'  => admin_url( 'admin-ajax.php' ),
			'nonce' => wp_create_nonce( 'ce_accounts' ),
			'batch' => (int) self::BATCH,
		] );
	}

	/* ------------------------------------------------------------- settings */

	static function o() {
		$o = get_option( self::OPT, [] );
		$o = is_array( $o ) ? $o : [];
		return array_merge( [ 'block' => [] ], $o );
	}

	/** Lower-case, trimmed domain, or '' if it isn't one. Accepts "@example.com" and "user@example.com". */
	static function clean_domain( $d ) {
		$d = strtolower( trim( (string) $d ) );
		$d = preg_replace( '/^.*@/', '', $d );
		$d = trim( preg_replace( '#^https?://#', '', $d ), " ./\t" );
		return preg_match( '/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+$/', $d ) ? $d : '';
	}

	static function domain_of( $email ) {
		$at = strrpos( (string) $email, '@' );
		return false === $at ? '' : strtolower( substr( $email, $at + 1 ) );
	}

	static function blocked( $email ) {
		$d = self::domain_of( $email );
		if ( '' === $d ) {
			return false;
		}
		foreach ( self::o()['block'] as $b ) {
			if ( $d === $b || substr( $d, -strlen( $b ) - 1 ) === '.' . $b ) {
				return true;
			}
		}
		return false;
	}

	static function check_signup( $errors, $login = '', $email = '' ) {
		if ( is_wp_error( $errors ) && $email && self::blocked( $email ) ) {
			$errors->add( 'ce_blocked_domain', '<strong>Sign-ups from this email address aren’t accepted.</strong> Please use a different email address.' );
		}
		return $errors;
	}

	static function add_blocks( $domains ) {
		$o   = self::o();
		$all = array_values( array_unique( array_filter( array_map( [ __CLASS__, 'clean_domain' ], array_merge( $o['block'], (array) $domains ) ) ) ) );
		$all = array_values( array_diff( $all, self::COMMON ) );
		sort( $all );
		$o['block'] = $all;
		update_option( self::OPT, $o, false );
		return $all;
	}

	static function save_block() {
		check_admin_referer( 'ce_acc_block' );
		if ( ! self::can() ) {
			wp_die( 'You do not have permission to do that.', 403 );
		}
		$raw  = preg_split( '/[\s,;]+/', (string) wp_unslash( $_POST['block'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- each line is checked by clean_domain
		$keep = array_values( array_unique( array_filter( array_map( [ __CLASS__, 'clean_domain' ], $raw ) ) ) );
		$common = array_intersect( $keep, self::COMMON );
		$o          = self::o();
		$o['block'] = [];
		update_option( self::OPT, $o, false );
		self::add_blocks( $keep );
		$args = [ 'tab' => 'block', 'ce_msg' => 'saved' ];
		if ( $common ) {
			$args['ce_err'] = 'Not blocked, because real people use them: ' . implode( ', ', $common );
		}
		wp_safe_redirect( CE::url( self::SLUG, $args ) );
		exit;
	}

	/* ---------------------------------------------------------------- query */

	/** The filter from a request, with defaults. */
	static function filter( $src ) {
		$src = is_array( $src ) ? wp_unslash( $src ) : [];
		$f   = [
			'q'      => sanitize_text_field( (string) ( $src['q'] ?? '' ) ),
			'domain' => self::clean_domain( $src['domain'] ?? '' ),
			'role'   => sanitize_key( (string) ( $src['role'] ?? 'basic' ) ),
			'from'   => preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) ( $src['from'] ?? '' ) ) ? $src['from'] : '',
			'to'     => preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) ( $src['to'] ?? '' ) ) ? $src['to'] : '',
			'quiet'  => isset( $src['f'] ) ? ( empty( $src['quiet'] ) ? 0 : 1 ) : 1, // on unless a submitted filter turned it off
			'spam'   => empty( $src['spam'] ) ? 0 : 1,
		];
		if ( 'basic' !== $f['role'] && 'none' !== $f['role'] && 'any' !== $f['role'] && ! isset( self::roles()[ $f['role'] ] ) ) {
			$f['role'] = 'basic';
		}
		return $f;
	}

	/** Roles whose people are staff, so never listed or deleted here. */
	static function staff_roles() {
		$out = [];
		foreach ( wp_roles()->roles as $slug => $r ) {
			foreach ( self::STAFF_CAPS as $c ) {
				if ( ! empty( $r['capabilities'][ $c ] ) ) {
					$out[] = $slug;
					break;
				}
			}
		}
		return array_values( array_unique( array_merge( $out, [ 'administrator' ] ) ) );
	}

	/** Roles that can be filtered on: everything that isn't staff. */
	static function roles() {
		$out = [];
		foreach ( wp_roles()->roles as $slug => $r ) {
			if ( ! in_array( $slug, self::staff_roles(), true ) ) {
				$out[ $slug ] = translate_user_role( $r['name'] );
			}
		}
		return $out;
	}

	private static function like( $s ) {
		global $wpdb;
		return '%' . $wpdb->esc_like( $s ) . '%';
	}

	private static function table_exists( $t ) {
		global $wpdb;
		static $seen = [];
		if ( ! isset( $seen[ $t ] ) ) {
			$seen[ $t ] = $t === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return $seen[ $t ];
	}

	/** "FROM … WHERE …" for a filter. Every value goes through prepare(). */
	static function sql( $f ) {
		global $wpdb;
		$cap = $wpdb->get_blog_prefix() . 'capabilities';
		$w   = [];
		$w[] = $wpdb->prepare( 'u.ID <> %d', get_current_user_id() );
		foreach ( self::staff_roles() as $r ) {
			$w[] = $wpdb->prepare( '(cm.meta_value IS NULL OR cm.meta_value NOT LIKE %s)', '%' . $wpdb->esc_like( '"' . $r . '"' ) . '%' );
		}
		if ( is_multisite() ) {
			$w[] = 'cm.meta_value IS NOT NULL'; // members of this site only
			$supers = array_filter( array_map( function ( $l ) {
				$u = get_user_by( 'login', $l );
				return $u ? (int) $u->ID : 0;
			}, (array) get_super_admins() ) );
			if ( $supers ) {
				$w[] = 'u.ID NOT IN (' . implode( ',', array_map( 'intval', $supers ) ) . ')';
			}
		}
		$norole = "(cm.meta_value IS NULL OR cm.meta_value = '' OR cm.meta_value = 'a:0:{}')";
		if ( 'basic' === $f['role'] ) {
			$w[] = '(' . $norole . $wpdb->prepare( ' OR cm.meta_value LIKE %s OR cm.meta_value LIKE %s)', '%"subscriber"%', '%"customer"%' );
		} elseif ( 'none' === $f['role'] ) {
			$w[] = $norole;
		} elseif ( 'any' !== $f['role'] ) {
			$w[] = $wpdb->prepare( 'cm.meta_value LIKE %s', '%' . $wpdb->esc_like( '"' . $f['role'] . '"' ) . '%' );
		}
		$fields = [ 'u.user_login', 'u.user_email', 'u.display_name', 'u.user_url', 'u.user_nicename' ];
		$any    = function ( $terms ) use ( $fields, $wpdb ) {
			$or = [];
			foreach ( $terms as $t ) {
				foreach ( $fields as $fl ) {
					$or[] = $wpdb->prepare( "$fl LIKE %s", self::like( $t ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- $fl is from the fixed list above
				}
			}
			return $or ? '(' . implode( ' OR ', $or ) . ')' : '';
		};
		$terms = array_values( array_filter( array_map( 'trim', explode( ',', $f['q'] ) ), 'strlen' ) );
		if ( $terms ) {
			$w[] = $any( array_slice( $terms, 0, 20 ) );
		}
		if ( $f['spam'] ) {
			$w[] = $any( self::WORDS );
		}
		if ( $f['domain'] ) {
			$w[] = $wpdb->prepare( '(u.user_email LIKE %s OR u.user_email LIKE %s)', '%@' . $wpdb->esc_like( $f['domain'] ), '%@%.' . $wpdb->esc_like( $f['domain'] ) );
		}
		if ( $f['from'] ) {
			$w[] = $wpdb->prepare( 'u.user_registered >= %s', $f['from'] . ' 00:00:00' );
		}
		if ( $f['to'] ) {
			$w[] = $wpdb->prepare( 'u.user_registered <= %s', $f['to'] . ' 23:59:59' );
		}
		if ( $f['quiet'] ) {
			$w[] = "NOT EXISTS (SELECT 1 FROM {$wpdb->comments} c WHERE c.user_id = u.ID AND c.comment_approved = '1')";
		}
		// Accounts with posts or orders are never listed: they can't be deleted here.
		$w[] = "NOT EXISTS (SELECT 1 FROM {$wpdb->posts} p WHERE p.post_author = u.ID AND p.post_type NOT IN ('revision','shop_order','shop_order_refund','shop_subscription') AND p.post_status NOT IN ('auto-draft','trash'))";
		foreach ( self::order_sql() as $o ) {
			$w[] = 'NOT EXISTS (' . $o . ')';
		}
		return "FROM {$wpdb->users} u LEFT JOIN {$wpdb->usermeta} cm ON cm.user_id = u.ID AND cm.meta_key = '" . esc_sql( $cap ) . "' WHERE " . implode( ' AND ', array_filter( $w ) );
	}

	/** Subqueries that find a WooCommerce order for u.ID, in whichever order storage is in use (both, to be safe). */
	private static function order_sql() {
		global $wpdb;
		$out = [];
		if ( self::table_exists( $wpdb->prefix . 'wc_orders' ) ) {
			$out[] = "SELECT 1 FROM {$wpdb->prefix}wc_orders o WHERE o.customer_id = u.ID";
		}
		if ( class_exists( 'WooCommerce' ) || self::table_exists( $wpdb->prefix . 'wc_orders' ) ) {
			$out[] = "SELECT 1 FROM {$wpdb->postmeta} om WHERE om.meta_key = '_customer_user' AND om.meta_value = CAST(u.ID AS CHAR)";
		}
		return $out;
	}

	static function count( $f ) {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(DISTINCT u.ID) ' . self::sql( $f ) ); // phpcs:ignore WordPress.DB,PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	static function rows( $f, $page ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT DISTINCT u.ID, u.user_login, u.user_email, u.display_name, u.user_url, u.user_registered, cm.meta_value AS caps ' . self::sql( $f ) . ' ORDER BY u.user_registered DESC, u.ID DESC LIMIT %d OFFSET %d', self::PER_PAGE, max( 0, ( $page - 1 ) * self::PER_PAGE ) ) ); // phpcs:ignore WordPress.DB,PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	static function ids( $f ) {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT u.ID ' . self::sql( $f ) . ' ORDER BY u.ID LIMIT %d', self::MAX_IDS ) ) ); // phpcs:ignore WordPress.DB,PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	/** The most common email domains among accounts that aren't staff. */
	static function domains( $limit = 12 ) {
		global $wpdb;
		$f      = self::filter( [] );
		$f['quiet'] = 0;
		$f['role']  = 'any';
		$emails = $wpdb->get_col( 'SELECT u.user_email ' . self::sql( $f ) . ' LIMIT 200000' ); // phpcs:ignore WordPress.DB,PluginCheck.Security.DirectDB.UnescapedDBParameter
		$n      = [];
		foreach ( $emails as $e ) {
			$d = self::domain_of( $e );
			if ( '' !== $d ) {
				$n[ $d ] = ( $n[ $d ] ?? 0 ) + 1;
			}
		}
		arsort( $n );
		return array_slice( $n, 0, $limit, true );
	}

	/** Why this account would look suspicious, for the table. */
	static function signals( $r, $shared ) {
		$s    = [];
		$hay  = strtolower( $r->user_login . ' ' . $r->user_email . ' ' . $r->display_name . ' ' . $r->user_url );
		foreach ( [ 'btc', 'bitcoin', 'crypto', 'usdt', 'binance', 'airdrop', 'blockchain', 'casino', 'forex', 'viagra' ] as $w ) {
			if ( false !== strpos( $hay, $w ) ) {
				$s[] = 'Spam words';
				break;
			}
		}
		if ( preg_match( '#https?://|www\.|\.[a-z]{2,}/#i', $r->display_name ) ) {
			$s[] = 'Link in name';
		}
		if ( '' !== trim( (string) $r->user_url ) ) {
			$s[] = 'Has a website';
		}
		$d = self::domain_of( $r->user_email );
		if ( $d && ! in_array( $d, self::COMMON, true ) && ( $shared[ $d ] ?? 0 ) >= 10 ) {
			$s[] = 'Shared domain';
		}
		if ( self::blocked( $r->user_email ) ) {
			$s   = array_diff( $s, [ 'Shared domain' ] );
			$s[] = 'Blocked domain';
		}
		if ( count( $s ) > 2 ) {
			$s = array_diff( $s, [ 'Has a website' ] ); // the weakest sign; skip it when there are stronger ones
		}
		return array_values( $s );
	}

	/* --------------------------------------------------------------- delete */

	/** '' when this account may be deleted here, else why not. */
	static function why_not( $id ) {
		global $wpdb;
		$id = (int) $id;
		$u  = get_userdata( $id );
		if ( ! $u ) {
			return 'gone';
		}
		if ( get_current_user_id() === $id ) {
			return 'you';
		}
		if ( is_super_admin( $id ) ) {
			return 'staff';
		}
		foreach ( self::STAFF_CAPS as $c ) {
			if ( user_can( $u, $c ) ) {
				return 'staff';
			}
		}
		if ( $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->posts} WHERE post_author = %d AND post_type NOT IN ('revision','shop_order','shop_order_refund','shop_subscription') AND post_status NOT IN ('auto-draft','trash') LIMIT 1", $id ) ) ) { // phpcs:ignore WordPress.DB
			return 'content';
		}
		foreach ( self::order_sql() as $o ) {
			if ( $wpdb->get_var( 'SELECT 1 FROM (SELECT ' . $id . ' AS ID) u WHERE EXISTS (' . $o . ')' ) ) { // phpcs:ignore WordPress.DB,PluginCheck.Security.DirectDB.UnescapedDBParameter -- $id is an int
				return 'orders';
			}
		}
		if ( class_exists( 'CWE_Credit' ) && method_exists( 'CWE_Credit', 'balance' ) && CWE_Credit::balance( $id ) > 0 ) {
			return 'orders'; // store credit is money the store owes them
		}
		/** Return a word to keep an account that something else on the site still needs. */
		$keep = apply_filters( 'ce_accounts_keep', '', $u );
		if ( is_string( $keep ) && '' !== $keep ) {
			return 'orders';
		}
		if ( function_exists( 'wc_get_orders' ) && wc_get_orders( [ 'customer_id' => $id, 'limit' => 1, 'return' => 'ids', 'status' => array_keys( wc_get_order_statuses() ) ] ) ) {
			return 'orders';
		}
		return '';
	}

	private static function check_ajax() {
		check_ajax_referer( 'ce_accounts', 'nonce' );
		if ( ! self::can() ) {
			wp_send_json_error( [ 'message' => 'You do not have permission to delete accounts.' ], 403 );
		}
	}

	/** Every account matching the filter (up to MAX_IDS), for "select all". */
	static function ajax_ids() {
		self::check_ajax();
		$f = self::filter( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification -- checked above
		wp_send_json_success( [ 'ids' => self::ids( $f ) ] );
	}

	/** Deletes one batch of accounts. Re-checks every one; nobody is emailed. */
	static function ajax_delete() {
		self::check_ajax();
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$ids = array_values( array_unique( array_filter( array_map( 'intval', (array) ( $_POST['ids'] ?? [] ) ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( count( $ids ) > self::BATCH * 2 ) {
			wp_send_json_error( [ 'message' => 'Too many accounts in one go.' ], 400 ); // the page sends small batches; never drop any silently
		}
		$cmt = ! empty( $_POST['comments'] ); // phpcs:ignore WordPress.Security.NonceVerification
		$run = preg_replace( '/[^a-z0-9]/', '', strtolower( sanitize_text_field( wp_unslash( (string) ( $_POST['run'] ?? '' ) ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$lbl = sanitize_text_field( wp_unslash( (string) ( $_POST['label'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification

		if ( ! empty( $_POST['block'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			self::add_blocks( [ wp_unslash( (string) $_POST['block'] ) ] ); // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput -- cleaned by clean_domain
		}

		// No emails while accounts are deleted, from WordPress or any plugin listening for deletions.
		self::mute( true );
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 120 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- a long export on a big site
		}
		$done    = 0;
		$skipped = [];
		$cdel    = 0;
		foreach ( $ids as $id ) {
			$why = self::why_not( $id );
			if ( '' !== $why ) {
				if ( 'gone' !== $why ) {
					$skipped[ $why ] = ( $skipped[ $why ] ?? 0 ) + 1;
				}
				continue;
			}
			if ( $cmt ) {
				foreach ( get_comments( [ 'user_id' => $id, 'status' => 'any', 'fields' => 'ids', 'number' => 500 ] ) as $c ) {
					if ( wp_delete_comment( $c, true ) ) {
						$cdel++;
					}
				}
			}
			if ( wp_delete_user( $id ) ) {
				$done++;
			} else {
				$skipped['error'] = ( $skipped['error'] ?? 0 ) + 1;
			}
		}
		self::mute( false );

		if ( $run ) {
			self::log( $run, $done, array_sum( $skipped ), $cdel, $lbl );
		}
		wp_send_json_success( [ 'deleted' => $done, 'skipped' => $skipped, 'comments' => $cdel ] );
	}

	/**
	 * Stops every email while accounts are deleted, from WordPress or any plugin:
	 * - pre_wp_mail answers "not sent" before anything else, and other plugins' pre_wp_mail callbacks are set
	 *   aside meanwhile, since some send from there whatever the answer;
	 * - the message loses its recipients (To, Cc and Bcc), for mailers that skip pre_wp_mail;
	 * - PHPMailer is left with no one to send to, for anything that still gets that far.
	 */
	static function mute( $on ) {
		global $wp_filter;
		static $kept = null;
		if ( $on ) {
			$kept = $wp_filter['pre_wp_mail'] ?? null;
			unset( $wp_filter['pre_wp_mail'] );
			add_filter( 'pre_wp_mail', '__return_false', PHP_INT_MIN );
			add_filter( 'wp_mail', [ __CLASS__, 'no_recipients' ], PHP_INT_MAX );
			add_action( 'phpmailer_init', [ __CLASS__, 'nobody' ], PHP_INT_MAX );
		} else {
			unset( $wp_filter['pre_wp_mail'] );
			if ( $kept ) {
				$wp_filter['pre_wp_mail'] = $kept; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			}
			$kept = null;
			remove_filter( 'wp_mail', [ __CLASS__, 'no_recipients' ], PHP_INT_MAX );
			remove_action( 'phpmailer_init', [ __CLASS__, 'nobody' ], PHP_INT_MAX );
		}
	}

	static function no_recipients( $atts ) {
		$atts['to']      = [];
		$atts['headers'] = array_values( array_filter( (array) ( is_string( $atts['headers'] ?? '' ) ? explode( "\n", (string) $atts['headers'] ) : $atts['headers'] ), function ( $h ) {
			return ! preg_match( '/^\s*(cc|bcc)\s*:/i', (string) $h );
		} ) );
		return $atts;
	}

	static function nobody( $m ) {
		$m->clearAllRecipients();
		$m->clearReplyTos();
	}

	static function log( $run, $deleted, $skipped, $comments, $label ) {
		$log = get_option( self::LOG, [] );
		$log = is_array( $log ) ? $log : [];
		if ( ! isset( $log[ $run ] ) ) {
			$log[ $run ] = [ 'time' => time(), 'by' => get_current_user_id(), 'deleted' => 0, 'skipped' => 0, 'comments' => 0, 'label' => $label ];
		}
		$log[ $run ]['deleted']  += $deleted;
		$log[ $run ]['skipped']  += $skipped;
		$log[ $run ]['comments'] += $comments;
		uasort( $log, function ( $a, $b ) {
			return $b['time'] <=> $a['time'];
		} );
		update_option( self::LOG, array_slice( $log, 0, 25, true ), false );
	}

	/* ----------------------------------------------------------------- page */

	static function label( $f ) {
		$bits = [];
		if ( $f['domain'] ) {
			$bits[] = '@' . $f['domain'];
		}
		if ( $f['q'] ) {
			$bits[] = '“' . $f['q'] . '”';
		}
		if ( $f['spam'] ) {
			$bits[] = 'looks like spam';
		}
		if ( $f['from'] || $f['to'] ) {
			$bits[] = 'registered ' . ( $f['from'] ?: '…' ) . ' to ' . ( $f['to'] ?: 'now' );
		}
		return $bits ? implode( ', ', $bits ) : 'all matching accounts';
	}

	static function page() {
		if ( ! self::can() ) {
			wp_die( 'You do not have permission to manage accounts.', 403 );
		}
		$tab = CE::tab( 'find', [ 'find', 'block', 'history' ] );
		CE::head( 'Spam accounts', 'Find and delete spam accounts in bulk, and block their email domains.', [ 'find' => 'Find and delete', 'block' => 'Block sign-ups', 'history' => 'History' ], $tab );
		if ( 'block' === $tab ) {
			self::block_tab();
		} elseif ( 'history' === $tab ) {
			self::history_tab();
		} else {
			self::find_tab();
		}
		CE::foot();
	}

	private static function find_tab() {
		$f     = self::filter( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification -- a read-only search
		$page  = max( 1, absint( $_GET['paged'] ?? 1 ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$total = self::count( $f );
		$rows  = self::rows( $f, $page );
		$doms  = self::domains();
		$roles = self::roles();
		$base  = [ 'page' => self::SLUG ];

		// Stats.
		$all  = count_users();
		$f30  = self::filter( [] );
		$f30['from'] = gmdate( 'Y-m-d', time() - 30 * DAY_IN_SECONDS );
		$f30['quiet'] = 0;
		$f30['role']  = 'any';
		$fsp  = self::filter( [ 'spam' => 1 ] );
		echo '<div class="ce-grid ce-grid--3 ce-acc__stats">';
		echo '<div class="ce-stat ce-stat--static"><span class="ce-stat__n">' . esc_html( number_format_i18n( $all['total_users'] ) ) . '</span><span class="ce-stat__l">Accounts on this site</span></div>';
		echo '<a class="ce-stat" href="' . esc_url( CE::url( self::SLUG, [ 'f' => 1, 'spam' => 1, 'quiet' => 1, 'role' => 'basic' ] ) ) . '"><span class="ce-stat__n">' . esc_html( number_format_i18n( self::count( $fsp ) ) ) . '</span><span class="ce-stat__l">Look like spam</span></a>';
		echo '<a class="ce-stat" href="' . esc_url( CE::url( self::SLUG, [ 'f' => 1, 'from' => $f30['from'], 'role' => 'any' ] ) ) . '"><span class="ce-stat__n">' . esc_html( number_format_i18n( self::count( $f30 ) ) ) . '</span><span class="ce-stat__l">Signed up in the last 30 days</span></a>';
		echo '</div>';

		echo '<div class="ce-grid ce-grid--2 ce-grid--wide-left ce-acc__top">';
		// Filter.
		CE::card_open( 'Find accounts', 'Searches usernames, emails, names and websites. Separate terms with commas.' );
		echo '<form method="get" class="ce-acc__filter" action="' . esc_url( admin_url( 'users.php' ) ) . '"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><input type="hidden" name="f" value="1">';
		echo '<label class="ce-acc__f ce-acc__f--wide"><span>Contains</span><input type="search" name="q" value="' . esc_attr( $f['q'] ) . '" placeholder="e.g. btc, blogspot"></label>';
		echo '<label class="ce-acc__f"><span>Email domain</span><input type="text" name="domain" value="' . esc_attr( $f['domain'] ) . '" placeholder="e.g. blogspot.com"></label>';
		echo '<label class="ce-acc__f"><span>Role</span><select name="role"><option value="basic"' . selected( $f['role'], 'basic', false ) . '>Subscribers, customers and no role</option>';
		foreach ( $roles as $slug => $name ) {
			echo '<option value="' . esc_attr( $slug ) . '"' . selected( $f['role'], $slug, false ) . '>' . esc_html( $name ) . '</option>';
		}
		echo '<option value="none"' . selected( $f['role'], 'none', false ) . '>No role</option><option value="any"' . selected( $f['role'], 'any', false ) . '>Any role except staff</option></select></label>';
		echo '<label class="ce-acc__f"><span>Signed up from</span><input type="date" name="from" value="' . esc_attr( $f['from'] ) . '"></label>';
		echo '<label class="ce-acc__f"><span>to</span><input type="date" name="to" value="' . esc_attr( $f['to'] ) . '"></label>';
		echo '<div class="ce-acc__f ce-acc__f--wide ce-acc__ticks">';
		echo '<label><input type="checkbox" name="spam" value="1"' . checked( $f['spam'], 1, false ) . '> Looks like spam <em>(crypto and casino words, links in the name, blog-host addresses)</em></label>';
		echo '<label><input type="checkbox" name="quiet" value="1"' . checked( $f['quiet'], 1, false ) . '> Only accounts without approved comments</label>';
		echo '</div>';
		echo '<div class="ce-acc__f ce-acc__f--wide ce-acc__go"><button class="ce-btn">' . CE::icon( 'search' ) . 'Find accounts</button> <a class="ce-btn ce-btn--ghost" href="' . esc_url( CE::url( self::SLUG ) ) . '">Clear</a></div>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '</form>';
		CE::card_close();

		// Domains.
		CE::card_open( 'Most common email domains', 'Select a domain to see its accounts.' );
		if ( $doms ) {
			echo '<ul class="ce-acc__doms">';
			$max = max( $doms );
			foreach ( $doms as $d => $n ) {
				$common = in_array( $d, self::COMMON, true );
				echo '<li><a href="' . esc_url( CE::url( self::SLUG, [ 'f' => 1, 'domain' => $d, 'role' => 'basic', 'quiet' => 1 ] ) ) . '"' . ( $d === $f['domain'] ? ' class="is-on"' : '' ) . '><span class="ce-acc__dn">' . esc_html( $d ) . ( $common ? ' <em>email provider</em>' : '' ) . ( self::blocked( '@' . $d ) ? ' <em class="ce-acc__bk">blocked</em>' : '' ) . '</span><span class="ce-acc__dc">' . esc_html( number_format_i18n( $n ) ) . '</span><i style="width:' . esc_attr( max( 2, round( 100 * $n / $max ) ) ) . '%"></i></a></li>';
			}
			echo '</ul>';
		} else {
			echo '<p class="ce-help">No accounts to show yet.</p>';
		}
		CE::card_close();
		echo '</div>';

		// Results.
		$is_filtered = $f['q'] || $f['domain'] || $f['spam'] || $f['from'] || $f['to'] || 'basic' !== $f['role'];
		$data = [
			'q' => $f['q'], 'domain' => $f['domain'], 'role' => $f['role'], 'from' => $f['from'], 'to' => $f['to'],
			'quiet' => $f['quiet'], 'spam' => $f['spam'], 'f' => 1, 'total' => $total, 'label' => self::label( $f ),
			'block' => ( $f['domain'] && ! in_array( $f['domain'], self::COMMON, true ) && ! self::blocked( '@' . $f['domain'] ) ) ? $f['domain'] : '',
		];
		echo '<section class="ce-card ce-acc" data-acc="' . esc_attr( wp_json_encode( $data ) ) . '">';
		/* translators: %s: a number */
		echo '<div class="ce-card__head ce-acc__head"><div><h3>' . esc_html( sprintf( _n( '%s account', '%s accounts', $total, 'cooper-essentials' ), number_format_i18n( $total ) ) ) . '</h3><p>' . esc_html( $is_filtered ? 'Matching ' . self::label( $f ) . '.' : 'Subscribers, customers and accounts with no role, newest first.' ) . ' Staff and accounts with posts or orders are excluded.</p></div>';
		echo '<button type="button" class="ce-btn ce-btn--danger" data-acc-delete disabled>' . CE::icon( 'trash-2' ) . '<span>Delete selected</span></button></div>'; // phpcs:ignore WordPress.Security.EscapeOutput
		if ( ! $rows ) {
			echo '<div class="ce-empty"><h3>No accounts match</h3><p>Try fewer words, another domain, or a different role.</p></div></section>';
			return;
		}
		echo '<div class="ce-acc__all" data-acc-allbar hidden><span data-acc-alltext></span> <button type="button" class="ce-link" data-acc-all>Select all ' . esc_html( number_format_i18n( $total ) ) . ' matching accounts</button></div>';
		$ids    = wp_list_pluck( $rows, 'ID' );
		$counts = self::comment_counts( $ids );
		echo '<div class="ce-scroll"><table class="ce-table ce-acc__t"><thead><tr><th class="ce-acc__cb"><input type="checkbox" data-acc-page aria-label="Select every account on this page"></th><th>Account</th><th>Email</th><th>Website</th><th>Signed up</th><th>Role</th><th>Comments</th><th>Why it stands out</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$caps  = maybe_unserialize( $r->caps );
			$rname = [];
			foreach ( is_array( $caps ) ? array_keys( array_filter( $caps ) ) : [] as $slug ) {
				$rname[] = isset( wp_roles()->roles[ $slug ] ) ? translate_user_role( wp_roles()->roles[ $slug ]['name'] ) : $slug;
			}
			$sig = self::signals( $r, $doms );
			$url = (string) $r->user_url;
			echo '<tr><td class="ce-acc__cb"><input type="checkbox" value="' . (int) $r->ID . '" data-acc-row aria-label="' . esc_attr( 'Select ' . $r->user_login ) . '"></td>';
			echo '<td><a class="ce-strong" href="' . esc_url( get_edit_user_link( $r->ID ) ) . '">' . esc_html( $r->user_login ) . '</a>' . ( $r->display_name !== $r->user_login ? '<div class="ce-acc__sub">' . esc_html( wp_html_excerpt( $r->display_name, 60, '…' ) ) . '</div>' : '' ) . '</td>';
			echo '<td class="ce-acc__mail">' . esc_html( $r->user_email ) . '</td>';
			echo '<td class="ce-acc__url">' . ( $url ? '<span title="' . esc_attr( $url ) . '">' . esc_html( wp_html_excerpt( preg_replace( '#^https?://(www\.)?#', '', $url ), 34, '…' ) ) . '</span>' : '<span class="ce-acc__none">—</span>' ) . '</td>';
			echo '<td class="ce-acc__nowrap">' . esc_html( mysql2date( get_option( 'date_format' ), get_date_from_gmt( $r->user_registered ) ) ) . '</td>';
			echo '<td>' . esc_html( $rname ? implode( ', ', $rname ) : 'No role' ) . '</td>';
			echo '<td>' . esc_html( number_format_i18n( $counts[ $r->ID ] ?? 0 ) ) . '</td>';
			echo '<td>';
			foreach ( $sig as $s ) {
				echo '<span class="ce-acc__chip' . ( 'Has a website' === $s ? '' : ' is-hot' ) . '">' . esc_html( $s ) . '</span>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
		$pages = (int) ceil( $total / self::PER_PAGE );
		if ( $pages > 1 ) {
			$args = array_filter( [ 'f' => 1, 'q' => $f['q'], 'domain' => $f['domain'], 'role' => $f['role'], 'from' => $f['from'], 'to' => $f['to'], 'quiet' => $f['quiet'], 'spam' => $f['spam'] ] );
			echo '<nav class="ce-acc__pages" aria-label="Pages">';
			if ( $page > 1 ) {
				echo '<a class="ce-btn ce-btn--ghost" href="' . esc_url( CE::url( self::SLUG, $args + [ 'paged' => $page - 1 ] ) ) . '">Previous</a>';
			}
			echo '<span>Page ' . (int) $page . ' of ' . (int) $pages . '</span>';
			if ( $page < $pages ) {
				echo '<a class="ce-btn ce-btn--ghost" href="' . esc_url( CE::url( self::SLUG, $args + [ 'paged' => $page + 1 ] ) ) . '">Next</a>';
			}
			echo '</nav>';
		}
		echo '</section>';

		// Confirmation and progress.
		echo '<dialog class="ce-acc__dlg" data-acc-dlg aria-labelledby="ce-acc-dt"><form method="dialog">';
		echo '<div class="ce-acc__dlgi">' . CE::icon( 'trash-2' ) . '</div><h3 id="ce-acc-dt" data-acc-dt></h3>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<p class="ce-acc__dlgp">This can’t be undone. <strong>No emails are sent.</strong></p>';
		echo '<div class="ce-acc__opts"><label><input type="checkbox" data-acc-cmts checked> Also delete their comments</label>';
		echo '<label data-acc-blockrow hidden><input type="checkbox" data-acc-block checked> Stop new sign-ups from <strong data-acc-bd></strong></label></div>';
		echo '<div class="ce-acc__prog" data-acc-prog hidden><div class="ce-acc__bar"><i data-acc-bar></i></div><p data-acc-pt role="status" aria-live="polite"></p></div>';
		echo '<div class="ce-acc__dlga" data-acc-acts><button value="cancel" class="ce-btn ce-btn--ghost">Cancel</button><button type="button" class="ce-btn ce-btn--danger" data-acc-ok></button></div>';
		echo '</form></dialog>';
	}

	private static function comment_counts( $ids ) {
		global $wpdb;
		$ids = array_map( 'intval', $ids );
		if ( ! $ids ) {
			return [];
		}
		$out = [];
		foreach ( $wpdb->get_results( "SELECT user_id, COUNT(*) n FROM {$wpdb->comments} WHERE user_id IN (" . implode( ',', $ids ) . ') GROUP BY user_id' ) as $r ) { // phpcs:ignore WordPress.DB
			$out[ (int) $r->user_id ] = (int) $r->n;
		}
		return $out;
	}

	private static function block_tab() {
		$o = self::o();
		CE::card_open( 'Block sign-ups by email domain', 'New accounts can’t be created with these domains or their subdomains. Existing accounts aren’t affected. One domain per line.' );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="ce_acc_block">';
		wp_nonce_field( 'ce_acc_block' );
		echo '<textarea name="block" rows="10" class="ce-acc__ta" placeholder="blogspot.com" spellcheck="false">' . esc_textarea( implode( "\n", $o['block'] ) ) . '</textarea>';
		echo '<p class="ce-help">Big email providers such as gmail.com and outlook.com can’t be blocked here, because real customers use them.</p>';
		echo '<div class="ce-savebar"><button class="ce-btn">Save blocked domains</button></div></form>';
		CE::card_close();
	}

	private static function history_tab() {
		$log = get_option( self::LOG, [] );
		CE::card_open( 'Recent clean-ups', 'The last 25 times accounts were deleted here.' );
		if ( ! $log ) {
			echo '<p class="ce-help">Nothing deleted yet.</p>';
		} else {
			echo '<div class="ce-scroll"><table class="ce-table"><thead><tr><th>When</th><th>By</th><th>Which accounts</th><th class="ce-right">Deleted</th><th class="ce-right">Skipped</th><th class="ce-right">Comments deleted</th></tr></thead><tbody>';
			foreach ( $log as $l ) {
				$by = get_userdata( (int) $l['by'] );
				echo '<tr><td class="ce-acc__nowrap">' . esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $l['time'] ) ) . '</td><td>' . esc_html( $by ? $by->display_name : '—' ) . '</td><td>' . esc_html( $l['label'] ?: '—' ) . '</td><td class="ce-right">' . esc_html( number_format_i18n( $l['deleted'] ) ) . '</td><td class="ce-right">' . esc_html( number_format_i18n( $l['skipped'] ) ) . '</td><td class="ce-right">' . esc_html( number_format_i18n( $l['comments'] ) ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
		}
		CE::card_close();
	}
}
