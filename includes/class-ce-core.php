<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Core: module registry, admin menu, UI helpers, dashboard.
 */
final class CE {

	/** Modules are shown in these groups, in this order. group => [ label, lucide icon ] */
	const GROUPS = [
		'content'   => [ 'Content & reach', 'pen-line' ],
		'media'     => [ 'Media', 'images' ],
		'speed'     => [ 'Speed & upkeep', 'gauge' ],
		'people'    => [ 'People, privacy & email', 'shield-check' ],
		'interface' => [ 'Interface', 'panels-top-left' ],
		'advanced'  => [ 'Advanced', 'flask-conical' ],
	];

	/** Modules that stay off until someone switches them on. */
	const OFF_BY_DEFAULT = [ 'database' ];

	/** slug => [ label, description, page slug, lucide icon, group ] */
	const MODS = [
		'seo'       => [ 'SEO Optimization', 'Titles, meta, schema, sitemaps, redirects and a live content analyzer.', 'ce-seo', 'search', 'content' ],
		'forms'     => [ 'Form Builder', 'Build forms visually and keep every submission in a searchable database.', 'ce-forms', 'clipboard-list', 'content' ],
		'duplicate' => [ 'Duplicator', 'Copy posts, pages, custom post types and media files in one click.', 'ce-duplicate', 'copy', 'content' ],
		'media'     => [ 'Media Studio', 'A faster media library with a built-in image editor: crop, straighten, light, color, looks and export.', 'ce-media', 'images', 'media' ],
		'perf'      => [ 'Performance', 'Page cache, CSS minification, lazy loading and WebP images.', 'ce-performance', 'gauge', 'speed' ],
		'cleanup'   => [ 'Database Cleanup', 'Clear out clutter, optimize tables and schedule maintenance.', 'ce-cleanup', 'eraser', 'speed' ],
		'perms'     => [ 'User Permissions', 'Module access, custom roles, capability editor and content restrictions.', 'ce-permissions', 'users', 'people' ],
		'cookies'   => [ 'Cookie Consent', 'A consent popup that picks up your site\'s fonts and colors.', 'ce-cookies', 'cookie', 'people' ],
		'smtp'      => [ 'Email Connector', 'Reliable email through SMTP or a provider’s API, with a test tool and a log.', 'ce-smtp', 'mail', 'people' ],
		'noise'     => [ 'Noise Remover', 'Hides sales, upgrade and premium pitches from other plugins, and skips the survey when you deactivate one.', 'ce-noise', 'bell-off', 'interface' ],
		'database'  => [ 'Database Workspace', 'Beta. Browse your tables with instant insights and run SQL safely: read-only unless you unlock changes.', 'ce-database', 'database', 'advanced' ],
		'coreui'    => [ 'Essentials UI+', 'A cleaner WordPress admin: modern navigation, a refined toolbar and layout options.', 'cooper-essentials', 'panels-top-left', 'interface' ],
	];

	const CLASSES = [
		'seo'       => 'CE_SEO',
		'forms'     => 'CE_Forms',
		'perms'     => 'CE_Perms',
		'perf'      => 'CE_Perf',
		'duplicate' => 'CE_Duplicate',
		'smtp'      => 'CE_SMTP',
		'cleanup'   => 'CE_Cleanup',
		'cookies'   => 'CE_Cookies',
		'media'     => 'CE_Media',
		'noise'     => 'CE_Noise',
		'coreui'    => 'CE_CoreUI',
		'database'  => 'CE_DB',
	];

	/** Extra query args for a module's link (Essentials UI+ is a tab of the dashboard). */
	const MODLINK = [ 'coreui' => [ 'tab' => 'coreui' ] ];

	static function mod_url( $slug ) {
		return self::url( self::MODS[ $slug ][2], self::MODLINK[ $slug ] ?? [] );
	}

	/** Modules grouped for display: group => [ slug => MODS row ] */
	static function grouped() {
		$out = array_fill_keys( array_keys( self::GROUPS ), [] );
		foreach ( self::MODS as $slug => $m ) {
			$out[ $m[4] ][ $slug ] = $m;
		}
		return array_filter( $out );
	}

	/** True while WordPress's own media library (or its attachment window) is what the user is looking at. */
	static function in_library() {
		global $pagenow;
		return 'upload.php' === $pagenow || ( wp_doing_ajax() && false !== strpos( (string) wp_get_referer(), 'upload.php' ) );
	}

	/** Capabilities that can be granted to roles from the Permissions screen. */
	const ACCESS = [
		'dashboard' => 'Dashboard',
		'seo'       => 'SEO',
		'forms'     => 'Form Builder',
		'entries'   => 'Form Entries',
		'perf'      => 'Performance',
		'duplicate' => 'Duplicator',
		'smtp'      => 'Email Connector',
		'cleanup'   => 'Database Cleanup',
		'cookies'   => 'Cookie Consent',
	];

	/* ------------------------------------------------------------------ boot */

	/** Settings read on every front-end page, and on every admin screen, but not autoloaded (or not yet saved). */
	const PRIME_FRONT = [ 'ce_noise', 'ce_perms', 'ce_redirects', 'ce_perf', 'ce_seo', 'ce_duplicate', 'ce_media', 'ce_coreui', 'ce_cookies', 'ce_forms_captcha', 'ce_accounts', 'ce_captcha_health' ];
	const PRIME_ADMIN = [ 'ce_vault', 'ce_vault_key', 'ce_smtp', 'ce_pm_rolled', 'ce_captcha_health', 'ce_forms_legacy', 'ce_whats_new' ];

	/**
	 * Fetch those in one query instead of one each. A setting that does not exist is remembered as missing too,
	 * which WordPress otherwise asks the database about every time.
	 */
	static function prime_options() {
		if ( function_exists( 'wp_prime_option_caches' ) ) {
			wp_prime_option_caches( is_admin() ? array_merge( self::PRIME_FRONT, self::PRIME_ADMIN ) : self::PRIME_FRONT );
		}
	}

	static function boot() {
		self::prime_options();
		add_filter( 'user_has_cap', [ __CLASS__, 'admin_caps' ] );
		CE_Vault::init();
		CE_Guard::init(); // always on: switching modules off never switches sign-in protection off
		if ( self::plain_front() ) {
			// A visitor's page: only the sign-up domain block list matters, and it loads when someone signs up.
			add_filter( 'registration_errors', 'CE_Accounts::check_signup', 20, 3 );
			add_filter( 'woocommerce_registration_errors', 'CE_Accounts::check_signup', 20, 3 );
		} else {
			CE_Accounts::init(); // Users › Spam accounts, and the sign-up domain block list: always on
		}
		add_action( 'plugins_loaded', function () {
			if ( class_exists( 'WooCommerce' ) ) {
				CE_Shop::init(); // keeps the dashboard's store numbers fresh
			}
		}, 20 );
		add_action( 'plugins_loaded', [ __CLASS__, 'upgrade' ], 1 );
		if ( self::enabled( 'perf' ) ) {
			add_action( 'plugins_loaded', [ 'CE_Perf', 'serve_cache' ], 0 );
		}
		add_action( 'plugins_loaded', [ __CLASS__, 'load_modules' ], 5 );
		add_action( 'admin_menu', [ __CLASS__, 'menu' ] );
		add_action( 'admin_menu', [ __CLASS__, 'organize' ], PHP_INT_MAX - 10 );
		add_filter( 'admin_body_class', function ( $c ) {
			$s = self::page_slug();
			return ( 'cooper-essentials' === $s || 0 === strpos( $s, 'ce-' ) ) ? $c . ' ce-page' : $c;
		} );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'assets' ] );
		add_action( 'admin_head', [ __CLASS__, 'admin_head' ] );
		add_action( 'admin_init', [ __CLASS__, 'legacy_redirect' ], 0 );
		// WordPress refuses a page under a parent it no longer has before admin_init; this fires just before that refusal.
		add_action( 'admin_page_access_denied', [ __CLASS__, 'legacy_redirect' ], 0 );
		add_action( 'wp_admin_page_not_found', [ __CLASS__, 'legacy_redirect' ], 0 ); // WordPress 7.2+
		add_action( 'admin_init', [ __CLASS__, 'maybe_setup_redirect' ] );
		add_action( 'admin_init', [ __CLASS__, 'require_setup' ], 5 );
		add_action( 'admin_init', [ __CLASS__, 'setup_screen' ], 1 );
		add_action( 'wp_ajax_ce_setup_bg', [ __CLASS__, 'ajax_setup_bg' ] );
		add_action( 'admin_notices', [ __CLASS__, 'announce' ] );
		add_action( 'wp_ajax_ce_dismiss_news', [ __CLASS__, 'dismiss_news' ] );
		add_action( 'admin_post_ce_setup', [ __CLASS__, 'handle_setup' ] );
		add_action( 'admin_post_ce_tour', [ 'CE_Tour', 'handle' ] );
		add_action( 'admin_post_ce_save', [ __CLASS__, 'handle_save' ] );
		add_action( 'wp_ajax_ce_toggle_module', [ __CLASS__, 'ajax_toggle' ] );
		add_filter( 'plugin_action_links_' . plugin_basename( CE_FILE ), function ( $l ) {
			array_unshift( $l, '<a href="' . esc_url( self::url( 'cooper-essentials' ) ) . '">Open dashboard</a>' );
			return $l;
		} );
	}

	/** Modules that only do things in the admin, AJAX or cron: nothing to load for a visitor's page view. */
	const ADMIN_ONLY = [ 'noise', 'coreui', 'database', 'cleanup', 'media', 'duplicate' ];

	/**
	 * A plain page view on the site: not the admin, AJAX, cron, the REST API or WP-CLI. Parts that only work in
	 * those places aren't loaded for it, which keeps the store's pages light.
	 */
	static function plain_front() {
		static $v = null;
		if ( null === $v ) {
			$uri    = (string) ( $_SERVER['REQUEST_URI'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$prefix = '/' . trim( function_exists( 'rest_get_url_prefix' ) ? rest_get_url_prefix() : 'wp-json', '/' ) . '/';
			$v      = ! is_admin() && ! wp_doing_ajax() && ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) && 'cli' !== PHP_SAPI && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST )
				&& false === strpos( $uri, $prefix ) && false === strpos( $uri, 'rest_route=' ) && false === strpos( $uri, 'wc-ajax=' );
		}
		return $v;
	}

	/** Someone is signed in (by their cookie: it's too early to ask WordPress who). */
	static function maybe_signed_in() {
		return defined( 'LOGGED_IN_COOKIE' ) && ! empty( $_COOKIE[ LOGGED_IN_COOKIE ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	}

	static function load_modules() {
		// Content restrictions are enforced whether or not the Permissions module is on (see CE_Access).
		CE_Access::init();
		CE_Fonts::init(); // Google Fonts kept on this site, for every plugin in the family
		CE_Perms::content_hooks();
		if ( is_admin() ) {
			CE_Privacy::init(); // personal data export and erase, whether or not Forms and SMTP are on
		}
		add_action( 'ce_art_source_changed', [ 'CE_Login', 'reset_art' ] );
		add_action( 'ce_art_refill', [ 'CE_Art', 'refill' ], 10, 0 ); // background paintings: fills the pool in the background
		$light = self::plain_front();
		foreach ( self::CLASSES as $slug => $cls ) {
			if ( ! self::enabled( $slug ) ) {
				continue;
			}
			// Duplicate adds a link to the toolbar on the site for people who are signed in.
			if ( $light && in_array( $slug, self::ADMIN_ONLY, true ) && ! ( 'duplicate' === $slug && self::maybe_signed_in() ) ) {
				continue;
			}
			$cls::init();
		}
	}

	/** Installs updated from a version older than this must go through setup once. */
	const SETUP_BEFORE = '1.4';

	/**
	 * Runs on every load (before modules start) and from activation, so an update is noticed however it arrived:
	 * the updater, an uploaded zip, or deactivate and reactivate.
	 */
	static function upgrade() {
		$prev = get_option( 'ce_db' ); // read, and decided on, before it is overwritten below
		if ( $prev !== CE_VERSION ) {
			// Sites from before version tracking have settings but no ce_db: treat them as older than 1.4.
			$legacy = false === $prev && false !== get_option( 'ce_modules' );
			if ( $legacy || ( $prev && version_compare( $prev, self::SETUP_BEFORE, '<' ) ) ) {
				// Nothing the previous version did not have is switched on by the update; setup offers it instead.
				CE_Install::keep_previous_features( $prev ? (string) $prev : '1.0.0' );
				update_option( 'ce_setup_required', $prev ? (string) $prev : 'unknown', true );
				update_option( 'ce_setup', 'pending', false );
				update_option( 'ce_launch_setup', 1, true ); // open setup on the next admin screen
			} elseif ( false === get_option( 'ce_setup' ) ) {
				update_option( 'ce_setup', 'done', false ); // existing site: no first-run screen
			}
			if ( $prev && version_compare( $prev, CE_VERSION, '<' ) ) {
				if ( ! get_option( 'ce_setup_required' ) && CE_Tour::due( $prev ) ) {
					// A feature update (the first or second number changed): a short tour of what is new, before carrying on.
					update_option( 'ce_feature_tour', CE_VERSION, true );
					update_option( 'ce_launch_tour', 1, true );
					delete_option( 'ce_whats_new' );
				} else {
					update_option( 'ce_whats_new', CE_VERSION, false ); // a fix-up release: announce it once, everywhere in the admin
				}
			}
			CE_Install::tables();
			CE_Install::schedule();
			if ( $prev && version_compare( $prev, '1.9.0', '<' ) ) {
				CE_Install::security_upgrade();
			}
			if ( $prev && version_compare( $prev, '2.5.0', '<' ) ) { // the Plugin Store is discontinued
				$ui = get_option( 'ce_coreui', [] );
				if ( is_array( $ui ) && isset( $ui['store'] ) ) {
					unset( $ui['store'] );
					update_option( 'ce_coreui', $ui );
				}
			}
			update_option( 'ce_db', CE_VERSION );
		}
	}

	static function admin_caps( $caps ) {
		if ( ! empty( $caps['manage_options'] ) ) {
			foreach ( array_keys( self::ACCESS ) as $k ) {
				$caps[ 'ce_' . $k ] = true;
			}
		}
		return $caps;
	}

	/** Module switches, read once per request. A module with no stored switch counts as on. */
	static $mods = null;

	static function enabled( $slug ) {
		if ( null === self::$mods ) {
			$m          = get_option( 'ce_modules', [] );
			self::$mods = is_array( $m ) ? $m : [];
		}
		return isset( self::$mods[ $slug ] ) ? ! empty( self::$mods[ $slug ] ) : ! in_array( $slug, self::OFF_BY_DEFAULT, true );
	}

	/** Unread form entries. Cached, because the sidebar badge asks on every admin screen. */
	static function unread() {
		if ( ! self::enabled( 'forms' ) ) {
			return 0;
		}
		$n = get_transient( 'ce_unread' );
		if ( false === $n ) {
			global $wpdb;
			$n = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::t( 'entries' ) . " WHERE status='unread'" ); // phpcs:ignore
			set_transient( 'ce_unread', $n, 10 * MINUTE_IN_SECONDS );
		}
		return (int) $n;
	}

	/** Forget cached entry counts and dashboard insights after entries change. */
	static function bust_entries() {
		delete_transient( 'ce_unread' );
		delete_transient( 'ce_insights' );
	}

	static function opt( $name, $defaults = [] ) {
		$o = get_option( 'ce_' . $name, [] );
		return array_merge( $defaults, is_array( $o ) ? $o : [] );
	}

	static function b( $v ) {
		return ( ! empty( $v ) && '0' !== $v ) ? 1 : 0;
	}

	static function can_module( $slug ) {
		if ( 'database' === $slug ) {
			return current_user_can( 'manage_options' ) && ( ! is_multisite() || is_super_admin() );
		}
		return in_array( $slug, [ 'perms', 'coreui', 'media', 'noise' ], true ) ? current_user_can( 'manage_options' ) : current_user_can( 'ce_' . $slug );
	}

	static function t( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'ce_' . $name;
	}

	/* ------------------------------------------------------------------ menu */

	/**
	 * Where each screen lives in the WordPress menu. Anything not listed is a top-level screen under admin.php.
	 * Settings: the plugin, Cookie Consent, Email Connector and Media Studio's options. Users: Permissions.
	 * Performance (a top-level screen of its own): Database Cleanup sits under it, so it is admin.php too.
	 */
	const HOME = [
		'cooper-essentials' => 'options-general.php',
		'ce-setup'          => 'options-general.php',
		'ce-cookies'        => 'options-general.php',
		'ce-smtp'           => 'options-general.php',
		'ce-media-settings' => 'options-general.php',
		'ce-permissions'    => 'users.php',
		'ce-duplicate'      => 'tools.php',
		'ce-media'          => 'upload.php',
		'ce-seo'            => 'options-general.php',
		'ce-performance'    => 'options-general.php',
		'ce-security'       => 'options-general.php',
		'ce-lockouts'       => 'options-general.php',
		'ce-captcha'        => 'options-general.php',
		'ce-encryption'     => 'options-general.php',
	];

	/** The file a screen is reached through. Database Cleanup sits under Database, or Tools while that is off. */
	static function home( $page ) {
		if ( 'ce-cleanup' === $page ) {
			return self::db_menu() ? 'admin.php' : 'tools.php';
		}
		return self::HOME[ $page ] ?? 'admin.php';
	}

	/**
	 * Old addresses from earlier versions (tools.php?page=ce-smtp, upload.php?page=ce-media&tab=settings, …)
	 * lead to the screen's new home, keeping every other query argument. Runs before WordPress decides the
	 * page does not exist under the old parent, so bookmarks and saved links keep working.
	 */
	static function legacy_redirect() {
		global $pagenow;
		$page = self::page_slug();
		if ( ! $page || wp_doing_ajax() || 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) { // phpcs:ignore
			return;
		}
		$args = wp_unslash( $_GET ); // phpcs:ignore
		unset( $args['page'] );
		if ( 'ce-forms' === $page && 'captcha' === ( $args['tab'] ?? '' ) ) { // moved to Security in 1.16.2
			wp_safe_redirect( CE_Guard::url( 'captcha' ) );
			exit;
		}
		if ( 'ce-media' === $page && 'settings' === ( $args['tab'] ?? '' ) ) {
			unset( $args['tab'] );
			wp_safe_redirect( self::url( 'ce-media-settings', $args ) );
			exit;
		}
		$known = array_merge( array_keys( self::HOME ), [ 'ce-cleanup' ] );
		if ( in_array( $page, $known, true ) && $pagenow !== self::home( $page ) ) {
			wp_safe_redirect( self::url( $page, $args ) );
			exit;
		}
	}

	/** Whether this person gets the Database menu (the workspace, with Cleanup beside it). */
	static function db_menu() {
		return self::enabled( 'database' ) && self::can_module( 'database' );
	}

	/**
	 * Only Forms and Database get their own place in the sidebar. SEO, Performance and Security live under
	 * Settings; Database Cleanup lives under Database (or Tools while Database is off).
	 */
	static function menu() {
		if ( self::enabled( 'seo' ) ) {
			add_submenu_page( 'options-general.php', 'SEO', 'SEO', 'ce_seo', 'ce-seo', [ 'CE_SEO', 'page' ] );
		}
		if ( self::enabled( 'forms' ) ) {
			$badge = '';
			if ( current_user_can( 'ce_entries' ) ) {
				$n     = self::unread();
				$badge = $n ? ' <span class="awaiting-mod">' . $n . '</span>' : '';
			}
			add_menu_page( 'Forms', 'Forms' . $badge, 'ce_forms', 'ce-forms', [ 'CE_Forms', 'page' ], 'dashicons-feedback', 27 );
			add_submenu_page( 'ce-forms', 'Forms', 'All forms', 'ce_forms', 'ce-forms', [ 'CE_Forms', 'page' ] );
			add_submenu_page( 'ce-forms', 'Form entries', 'Entries' . $badge, 'ce_entries', 'ce-entries', [ 'CE_Forms', 'entries_page' ] );
		}
		if ( self::enabled( 'perf' ) ) {
			add_submenu_page( 'options-general.php', 'Performance', 'Performance', 'ce_perf', 'ce-performance', [ 'CE_Perf', 'page' ] );
		}
		// Database › Workspace and Cleanup. The menu is registered before Cleanup so the page is filed under it.
		if ( self::db_menu() ) {
			add_menu_page( 'Database', 'Database', 'manage_options', 'ce-database', [ 'CE_DB', 'page' ], 'dashicons-database', 81 );
			if ( self::enabled( 'cleanup' ) ) {
				add_submenu_page( 'ce-database', 'Database', 'Workspace', 'manage_options', 'ce-database', [ 'CE_DB', 'page' ] );
			}
		}
		if ( self::enabled( 'cleanup' ) ) {
			add_submenu_page( self::db_menu() ? 'ce-database' : 'tools.php', 'Database Cleanup', self::db_menu() ? 'Cleanup' : 'Database Cleanup', 'ce_cleanup', 'ce-cleanup', [ 'CE_Cleanup', 'page' ] );
		}
		if ( self::enabled( 'media' ) ) {
			add_submenu_page( 'upload.php', 'Media Studio', 'Studio', 'upload_files', 'ce-media', [ 'CE_Media', 'page' ] );
		}
		if ( self::enabled( 'noise' ) ) {
			add_submenu_page( 'plugins.php', 'Noise Remover', 'Noise Remover', 'manage_options', 'ce-noise', [ 'CE_Noise', 'page' ] );
		}
		// Users › Permissions
		if ( self::enabled( 'perms' ) ) {
			add_submenu_page( 'users.php', 'Permissions', 'Permissions', 'manage_options', 'ce-permissions', [ 'CE_Perms', 'page' ] );
		}
		// Tools
		if ( self::enabled( 'duplicate' ) ) {
			add_submenu_page( 'tools.php', 'Duplicator', 'Duplicator', 'ce_duplicate', 'ce-duplicate', [ 'CE_Duplicate', 'page' ] );
		}
		// Settings
		add_submenu_page( 'options-general.php', 'Core Essentials', 'Core Essentials', 'ce_dashboard', 'cooper-essentials', [ __CLASS__, 'dashboard' ] );
		if ( self::enabled( 'cookies' ) ) {
			add_submenu_page( 'options-general.php', 'Cookie Consent', 'Cookie Consent', 'ce_cookies', 'ce-cookies', [ 'CE_Cookies', 'page' ] );
		}
		if ( self::enabled( 'smtp' ) ) {
			add_submenu_page( 'options-general.php', 'Email Connector', 'Email Connector', 'ce_smtp', 'ce-smtp', [ 'CE_SMTP', 'page' ] );
		}
		if ( self::enabled( 'media' ) ) {
			add_submenu_page( 'options-general.php', 'Media Studio settings', 'Media Studio', 'manage_options', 'ce-media-settings', [ 'CE_Media', 'settings_page' ] );
		}
		add_submenu_page( 'options-general.php', 'Core Essentials setup', 'Core Essentials setup', 'manage_options', 'ce-setup', [ __CLASS__, 'setup_page' ] );
	}

	/**
	 * Sub-menus in the order people reach for them. Items we do not know keep their relative order,
	 * between the everyday tools and the rarely used ones.
	 */
	const SUBRANK = [
		'tools.php'           => [ 'site-health.php' => 10, 'ce-duplicate' => 50, 'ce-cleanup' => 55, '*' => 65, 'import.php' => 70, 'export.php' => 80, 'tools.php' => 90, 'export-personal-data.php' => 100, 'erase-personal-data.php' => 110, 'theme-editor.php' => 120, 'plugin-editor.php' => 130 ],
		'options-general.php' => [ 'options-general.php' => 10, 'cooper-essentials' => 20, 'ce-security' => 21, 'ce-seo' => 22, 'ce-performance' => 23, 'ce-cookies' => 24, 'ce-smtp' => 25, 'ce-media-settings' => 26, 'options-reading.php' => 30, 'options-permalink.php' => 40, 'options-discussion.php' => 50, 'options-media.php' => 60, 'options-writing.php' => 70, 'options-privacy.php' => 80, '*' => 90 ],
		'upload.php'          => [ 'upload.php' => 10, 'media-new.php' => 20, '*' => 30 ],
		'users.php'           => [ 'users.php' => 10, 'profile.php' => 20, 'user-new.php' => 30, 'ce-permissions' => 35, '*' => 40 ],
		'ce-database'         => [ 'ce-database' => 10, 'ce-cleanup' => 20, '*' => 30 ],
	];

	static function organize() {
		global $submenu;
		foreach ( self::SUBRANK as $parent => $rank ) {
			if ( empty( $submenu[ $parent ] ) || ! is_array( $submenu[ $parent ] ) ) {
				continue;
			}
			$items = array_values( $submenu[ $parent ] );
			$keyed = [];
			foreach ( $items as $i => $it ) {
				$keyed[] = [ $rank[ $it[2] ] ?? $rank['*'], $i, $it ];
			}
			usort( $keyed, function ( $a, $b ) {
				return $a[0] <=> $b[0] ?: $a[1] <=> $b[1];
			} );
			$submenu[ $parent ] = array_column( $keyed, 2 ); // phpcs:ignore
		}
		if ( self::enabled( 'coreui' ) ) {
			CE_CoreUI::trim_settings_menu();
		}
	}

	/** Hide the setup screen from the menu (it is reached from the dashboard and on first activation). */
	static function admin_head() {
		echo '<style>:root{--ce-accent:' . esc_attr( self::accent() ) . '}#adminmenu a[href$="page=ce-setup"],#adminmenu li.ce-hide{display:none}</style>';
	}

	static function assets( $hook ) {
		// Match on the page slug, not the hook name: WordPress builds sub-page hooks from the menu title,
		// so renaming the menu would otherwise stop the admin CSS and JS loading on every sub-page.
		$slug = self::page_slug();
		if ( 'cooper-essentials' !== $slug && 0 !== strpos( $slug, 'ce-' ) ) {
			return;
		}
		self::base_assets();
		wp_enqueue_script( 'ce-admin', CE::asset( 'js/admin.js' ), [ 'jquery' ], CE_VERSION, true );
		wp_localize_script( 'ce-admin', 'CE_ADMIN', [
			'ajax'  => admin_url( 'admin-ajax.php' ),
			'nonce' => wp_create_nonce( 'ce_admin' ),
			'page'  => isset( $_GET['page'] ) ? sanitize_key( $_GET['page'] ) : '', // phpcs:ignore
		] );
		do_action( 'ce_admin_assets', $hook );
	}

	static function base_assets() {
		wp_enqueue_style( 'ce-admin', CE::asset( 'css/admin.css' ), [], CE_VERSION );
	}

	/** Minified copy of an asset unless SCRIPT_DEBUG is on. */
	static function asset( $path ) {
		if ( ! ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ) ) {
			$path = preg_replace( '/\.(css|js)$/', '.min.$1', $path );
		}
		return CE_URL . 'assets/' . $path;
	}

	/**
	 * Registers one of our small visitor stylesheets and tells WordPress where the file is, so it can print it in the
	 * page instead of asking the browser to fetch it before anything shows (WordPress does this for its own blocks).
	 */
	static function register_style( $handle, $file ) {
		if ( ! wp_style_is( $handle, 'registered' ) ) {
			$url = self::asset( 'css/' . $file );
			wp_register_style( $handle, $url, [], CE_VERSION );
			wp_style_add_data( $handle, 'path', CE_DIR . 'assets/css/' . basename( $url ) );
		}
	}

	/** A few lines of CSS for something that is rarely on a page, printed only when it is. */
	static function inline_css( $handle, $css ) {
		if ( ! wp_style_is( $handle, 'registered' ) ) {
			wp_register_style( $handle, false, [], CE_VERSION ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters
			wp_add_inline_style( $handle, $css );
		}
		wp_enqueue_style( $handle );
	}

	static function page_slug() {
		return isset( $_GET['page'] ) ? sanitize_key( $_GET['page'] ) : ''; // phpcs:ignore
	}

	static function tab( $default, $allowed ) {
		$t = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : $default; // phpcs:ignore
		return in_array( $t, $allowed, true ) ? $t : $default;
	}

	static function url( $page, $args = [] ) {
		return add_query_arg( $args, admin_url( self::home( $page ) . '?page=' . $page ) );
	}

	/* ------------------------------------------------------------- save flow */

	static function handle_save() {
		$m = sanitize_key( $_POST['ce_module'] ?? '' ); // phpcs:ignore
		check_admin_referer( 'ce_save_' . $m );
		if ( ! isset( self::CLASSES[ $m ] ) || ! self::can_module( $m ) ) {
			wp_die( 'You are not allowed to do that.', 403 );
		}
		$cls  = self::CLASSES[ $m ];
		$data = ( isset( $_POST['ce'] ) && is_array( $_POST['ce'] ) ) ? wp_unslash( $_POST['ce'] ) : []; // phpcs:ignore
		$tab  = sanitize_key( $_POST['ce_tab'] ?? '' ); // phpcs:ignore
		$res  = $cls::save( $data, $tab );
		$back = wp_get_referer() ?: self::url( self::MODS[ $m ][2] );
		$back = remove_query_arg( [ 'ce_msg', 'ce_err' ], $back );
		$key  = ( is_string( $res ) && 0 === strpos( $res, 'err:' ) ) ? 'ce_err' : 'ce_msg';
		wp_safe_redirect( add_query_arg( $key, is_string( $res ) ? preg_replace( '/^err:/', '', $res ) : 'saved', $back ) );
		exit;
	}

	static function ajax_check( $cap_slug ) {
		check_ajax_referer( 'ce_admin', 'nonce' );
		if ( ! ( 'perms' === $cap_slug ? current_user_can( 'manage_options' ) : current_user_can( 'ce_' . $cap_slug ) ) ) {
			wp_send_json_error( [ 'message' => 'Not allowed.' ], 403 );
		}
	}

	/** Save module switches and run the one-off side effects (rewrite rules, cache purge). */
	static function set_modules( $changes ) {
		$mods = get_option( 'ce_modules', [] );
		$mods = is_array( $mods ) ? $mods : [];
		foreach ( $changes as $m => $on ) {
			if ( isset( self::MODS[ $m ] ) ) {
				$was        = isset( $mods[ $m ] ) ? ! empty( $mods[ $m ] ) : ! in_array( $m, self::OFF_BY_DEFAULT, true );
				$mods[ $m ] = $on ? 1 : 0;
				if ( 'seo' === $m && $on && ! $was ) {
					$flush = true;
				}
				if ( 'perf' === $m && ! $on && $was ) {
					CE_Perf::purge();
				}
			}
		}
		update_option( 'ce_modules', $mods );
		if ( ! empty( $flush ) ) {
			CE_SEO::rewrite();
			flush_rewrite_rules();
		}
	}

	static function ajax_toggle() {
		self::ajax_check( 'perms' );
		$m  = sanitize_key( $_POST['module'] ?? '' ); // phpcs:ignore
		$on = ! empty( $_POST['on'] ) ? 1 : 0; // phpcs:ignore
		if ( 'uninstall_data' === $m ) {
			update_option( 'ce_uninstall', $on );
			wp_send_json_success();
		}
		if ( ! isset( self::MODS[ $m ] ) ) {
			wp_send_json_error();
		}
		self::set_modules( [ $m => $on ] );
		wp_send_json_success( [ 'label' => self::MODS[ $m ][0], 'on' => $on ] );
	}

	/* ----------------------------------------------------------------- setup */

	const WHERE = [
		'seo'       => 'Sidebar › SEO',
		'forms'     => 'Sidebar › Forms',
		'perf'      => 'Sidebar › Performance',
		'smtp'      => 'Settings › Email Connector',
		'perms'     => 'Users › Permissions',
		'cleanup'   => 'Database › Cleanup',
		'duplicate' => 'Tools › Duplicator, plus Duplicate on posts and media',
		'cookies'   => 'Settings › Cookie Consent',
		'media'     => 'Media › Library, settings in Settings › Media Studio',
		'noise'     => 'Plugins › Noise Remover',
		'coreui'    => 'Settings › Core Essentials › Essentials UI+',
		'database'  => 'Sidebar › Advanced › Database',
	];

	/**
	 * Opens setup on the first full admin screen an administrator sees after activation, or after an update
	 * from before 1.4. Never during AJAX, REST, cron, form posts, the updater's iframes, bulk activation or
	 * network admin, so an update or activation always completes first. Happens once.
	 */
	static function maybe_setup_redirect() {
		global $pagenow;
		$fresh  = (bool) get_transient( 'ce_do_setup' );
		$update = (bool) get_option( 'ce_launch_setup' );
		$tour   = ! $fresh && ! $update && get_option( 'ce_launch_tour' );
		if ( ( ! $fresh && ! $update && ! $tour ) || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || defined( 'IFRAME_REQUEST' ) || is_network_admin()
			|| isset( $_GET['activate-multi'] ) || 'admin-post.php' === $pagenow || 'update.php' === $pagenow || 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) || ! current_user_can( 'manage_options' ) ) { // phpcs:ignore
			return;
		}
		delete_transient( 'ce_do_setup' );
		delete_option( 'ce_launch_setup' );
		delete_option( 'ce_launch_tour' );
		if ( 'ce-setup' === self::page_slug() ) {
			return;
		}
		if ( $tour ) {
			if ( CE_Tour::pending() ) {
				wp_safe_redirect( CE_Tour::url() );
				exit;
			}
			return;
		}
		wp_safe_redirect( self::url( 'ce-setup', $update ? [ 'ce_required' => 1 ] : [] ) );
		exit;
	}

	/**
	 * After an update from before 1.4, administrators finish setup before using Core Essentials' own screens.
	 * Only the plugin's screens redirect: the rest of WordPress, AJAX, REST, cron and form submissions are untouched,
	 * and the setup screen itself never redirects, so there is no loop.
	 */
	static function require_setup() {
		global $pagenow;
		if ( ! ( get_option( 'ce_setup_required' ) || get_option( 'ce_feature_tour' ) ) || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || 'admin-post.php' === $pagenow || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$page = self::page_slug();
		if ( ! $page || 'ce-setup' === $page || ( 'cooper-essentials' !== $page && 0 !== strpos( $page, 'ce-' ) ) ) {
			return;
		}
		if ( ! get_option( 'ce_setup_required' ) ) {
			if ( CE_Tour::pending() ) {
				wp_safe_redirect( CE_Tour::url() );
				exit;
			}
			return;
		}
		wp_safe_redirect( self::url( 'ce-setup', [ 'ce_required' => 1 ] ) );
		exit;
	}

	/** Reached only if the full-screen assistant could not take over (it normally exits in setup_screen()). */
	static function setup_page() {
		echo '<div class="wrap"><p><a href="' . esc_url( self::url( 'ce-setup' ) ) . '">Open the setup assistant</a></p></div>';
	}

	/** What changed, in a sentence, for the update announcement. */
	const NEWS = 'Security and reliability fixes throughout. Your settings have not changed.';

	/** The line on the card that offers a feature tour. */
	const TOUR_NEWS = 'Take a minute to set up what’s new.';

	/** One-time announcement after an update, on every admin screen, until it is dismissed or the setup is run. */
	static function announce() {
		if ( get_option( 'ce_setup_required' ) && current_user_can( 'manage_options' ) ) {
			$sc = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( ! ( $sc && method_exists( $sc, 'is_block_editor' ) && $sc->is_block_editor() ) ) {
				echo '<div class="notice notice-warning"><p><strong>Core Essentials needs a quick setup.</strong> This site was updated from a version before ' . esc_html( self::SETUP_BEFORE ) . '. Your settings and data are kept; setup takes a minute and confirms how you want each tool. <a class="button button-primary" style="margin-left:8px" href="' . esc_url( self::url( 'ce-setup' ) ) . '">Finish setup</a></p></div>';
			}
			return;
		}
		if ( CE_Tour::pending() && current_user_can( 'manage_options' ) ) {
			$sc = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( ! ( $sc && method_exists( $sc, 'is_block_editor' ) && $sc->is_block_editor() ) ) {
				self::news_card( 'Core Essentials ' . CE_Tour::line( CE_VERSION ) . ' has new features', self::TOUR_NEWS, CE_Tour::url(), 'See what’s new', false );
			}
			return;
		}
		$v = get_option( 'ce_whats_new' );
		if ( ! $v || ! current_user_can( 'manage_options' ) || get_user_meta( get_current_user_id(), 'ce_seen_news', true ) === $v ) {
			return;
		}
		$sc = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $sc && method_exists( $sc, 'is_block_editor' ) && $sc->is_block_editor() ) {
			return;
		}
		self::news_card( 'Core Essentials ' . $v . ' is here', self::NEWS, self::enabled( 'coreui' ) ? self::url( 'cooper-essentials', [ 'tab' => 'coreui' ] ) : self::url( 'ce-setup' ), self::enabled( 'coreui' ) ? 'Open Essentials UI+' : 'Open setup', true );
		update_user_meta( get_current_user_id(), 'ce_seen_news', $v ); // shown once: it does not follow you to the next page
	}

	/** The announcement card: a line about the update and one button. */
	static function news_card( $title, $text, $url, $btn, $dismiss = true ) {
		$nonce = wp_create_nonce( 'ce_news' );
		?>
<div class="notice ce-news<?php echo $dismiss ? ' is-dismissible' : ''; ?>" data-nonce="<?php echo esc_attr( $nonce ); ?>">
	<span class="ce-news__ico"><?php echo self::icon( 'sparkles' ); // phpcs:ignore ?></span>
	<div class="ce-news__txt"><strong><?php echo esc_html( $title ); ?></strong><span><?php echo esc_html( $text ); ?></span></div>
	<a class="ce-news__btn" href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $btn ); ?></a>
</div>
<style>
.ce-news{position:relative;display:flex!important;align-items:center;gap:14px;margin:14px 20px 14px 0!important;padding:12px 46px 12px 14px!important;border:0!important;border-radius:10px;background:#fff!important;box-shadow:0 0 0 1px #e2e4e7!important;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif}
.ce-news__ico{flex:none;width:34px;height:34px;border-radius:8px;background:color-mix(in srgb,var(--ce-accent,#3858e9) 10%,#fff);color:var(--ce-accent,#3858e9);display:flex;align-items:center;justify-content:center}
.ce-news__ico svg{width:18px;height:18px;stroke:currentColor;fill:none;stroke-width:2;stroke-linecap:round;stroke-linejoin:round}
.ce-news__txt{flex:1;display:flex;flex-direction:column;gap:1px;font-size:13px;color:#50575e;line-height:1.45}
.ce-news__txt strong{font-size:13.5px;color:#1e1e1e}
.ce-news__btn{flex:none;background:var(--ce-accent,#3858e9);color:#fff!important;text-decoration:none!important;border-radius:8px;padding:7px 14px;font-weight:600;font-size:13px}
.ce-news__btn:hover{filter:brightness(1.1)}
.ce-news .notice-dismiss{top:50%;transform:translateY(-50%)}
html.ce-dark .ce-news{background:#232428!important;box-shadow:0 0 0 1px rgba(255,255,255,.09)!important}
html.ce-dark .ce-news__ico{background:rgba(255,255,255,.08)}
html.ce-dark .ce-news__txt{color:#c3c4c7}html.ce-dark .ce-news__txt strong{color:#f0f0f1}
@media(max-width:782px){.ce-news{flex-wrap:wrap;margin-right:10px!important}.ce-news__ico{display:none}.ce-news__txt span{display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}.ce-news__btn{margin-left:0;padding:6px 12px}}
</style>
<script>
document.addEventListener('click',function(e){var n=e.target.closest&&e.target.closest('.ce-news');if(!n||!e.target.closest('.notice-dismiss'))return;var f=new FormData();f.append('action','ce_dismiss_news');f.append('nonce',n.getAttribute('data-nonce'));fetch(<?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>,{method:'POST',body:f,credentials:'same-origin'});});
</script>
		<?php
	}

	static function dismiss_news() {
		check_ajax_referer( 'ce_news', 'nonce' );
		update_user_meta( get_current_user_id(), 'ce_seen_news', (string) get_option( 'ce_whats_new' ) );
		wp_send_json_success();
	}

	static function ajax_setup_bg() {
		check_ajax_referer( 'ce_setup', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}
		$a = CE_CoreUI::art();
		$a ? wp_send_json_success( $a ) : wp_send_json_error();
	}

	/** The setup assistant: a full-screen page of its own, outside the WordPress admin chrome. */
	static function setup_screen() {
		global $pagenow;
		if ( 'options-general.php' !== $pagenow || 'ce-setup' !== self::page_slug() || ! current_user_can( 'manage_options' ) || wp_doing_ajax() ) {
			return;
		}
		if ( isset( $_GET['tour'] ) && ! get_option( 'ce_setup_required' ) && CE_Tour::exists() ) { // phpcs:ignore
			CE_Tour::screen();
		}
		$on   = function ( $slug ) {
			$m = get_option( 'ce_modules', [] );
			return ! is_array( $m ) || ! isset( $m[ $slug ] ) || ! empty( $m[ $slug ] );
		};
		$ui   = CE_CoreUI::o();
		$md   = CE_Media::o();
		$dup  = CE_Duplicate::o();
		$ck   = CE_Cookies::o();
		$pf   = CE_Perf::o();
		$seo  = CE_SEO::o();
		$cl   = CE_Cleanup::o();
		$sw   = function ( $name, $checked, $attr = '' ) {
			return '<span class="cs-sw"><input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . checked( $checked, true, false ) . ' ' . $attr . '><i></i></span>';
		};
		$opt  = function ( $name, $checked, $title, $desc, $icon, $attr = '' ) use ( $sw ) {
			return '<label class="cs-opt"><span class="cs-opt__ico">' . self::icon( $icon ) . '</span><span class="cs-opt__txt"><strong>' . esc_html( $title ) . '</strong><em>' . esc_html( $desc ) . '</em></span>' . $sw( $name, $checked, $attr ) . '</label>';
		};
		$seg  = function ( $name, $val, $choices, $cls = '' ) {
			$h = '<div class="cs-seg ' . esc_attr( $cls ) . '" role="radiogroup">';
			foreach ( $choices as $k => $l ) {
				$h .= '<label><input type="radio" name="' . esc_attr( $name ) . '" value="' . esc_attr( $k ) . '"' . checked( (string) $val, (string) $k, false ) . '><span>' . $l . '</span></label>';
			}
			return $h . '</div>';
		};
		$step = function ( $key, $needs, $title, $sub, $cls = '' ) {
			echo '<section class="cs-step ' . esc_attr( $cls ) . '" data-step="' . esc_attr( $key ) . '"' . ( $needs ? ' data-needs="' . esc_attr( $needs ) . '"' : '' ) . ' aria-label="' . esc_attr( $title ) . '">';
			echo '<h2>' . esc_html( $title ) . '</h2><p class="cs-sub">' . esc_html( $sub ) . '</p>';
		};
		$back = self::url( 'cooper-essentials' );
		$ckside = ( 'box-right' === $ck['layout'] || ( 0 !== strpos( $ck['layout'], 'box' ) && 'right' === $ck['reopen_pos'] ) ) ? 'right' : 'left';
		wp_register_style( 'ce-setup-page', self::asset( 'css/setup.css' ), [], CE_VERSION );
		wp_register_style( 'ce-setup-preview', self::asset( 'css/preview.css' ), [], CE_VERSION );
		wp_register_script( 'ce-setup-page', self::asset( 'js/setup.js' ), [], CE_VERSION, [ 'strategy' => 'defer', 'in_footer' => true ] );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="color-scheme" content="light dark">
<meta name="robots" content="noindex">
<title>Set up Core Essentials</title>

<?php wp_print_styles( [ 'dashicons', 'ce-setup-page', 'ce-setup-preview' ] ); ?>
<script>try{var t=localStorage.getItem('ce-setup-theme');if(t)document.documentElement.dataset.theme=t}catch(e){}</script>
</head>
<body>
<div class="cs-bg" aria-hidden="true"><div class="cs-mesh"><i></i><i></i><i></i></div><img class="cs-art" alt=""></div>
<a class="cs-credit" target="_blank" rel="noopener" hidden></a>
<div class="cs-corner">
	<button type="button" class="cs-theme" aria-label="Switch between light and dark"><?php echo self::icon( 'sun' ) . self::icon( 'moon' ); // phpcs:ignore ?></button>
	<?php if ( get_option( 'ce_setup_required' ) ) : ?>
		<a class="cs-skip" href="<?php echo esc_url( admin_url() ); ?>">Back to WordPress</a>
	<?php else : ?>
		<a class="cs-skip" href="<?php echo esc_url( $back ); ?>">Set up later</a>
	<?php endif; ?>
</div>

<form class="cs-win" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" novalidate>
	<input type="hidden" name="action" value="ce_setup">
	<?php wp_nonce_field( 'ce_setup' ); ?>
	<div class="cs-viewport">

	<section class="cs-step cs-hello is-on" data-step="hello" aria-label="Welcome">
		<div class="cs-hello__logo"><?php echo self::logo( 64 ); // phpcs:ignore ?></div>
		<h1 class="cs-greet" aria-live="off"><span>Hello</span></h1>
		<p class="cs-lede">Let&rsquo;s set up Core Essentials on <?php echo esc_html( get_bloginfo( 'name' ) ?: wp_parse_url( home_url(), PHP_URL_HOST ) ); ?>. Choose what you want, set it once, and it stays out of your way.</p>
	</section>

	<?php $step( 'tools', '', 'Choose your tools', 'Switch on what you’ll use. Anything left off stays out of your menus. The next few screens only ask about the tools you pick.', 'cs-step--scroll' ); ?>
		<div class="cs-scroll"><div class="cs-groups">
		<?php
		foreach ( self::grouped() as $g => $mods ) {
			echo '<fieldset class="cs-group"><legend>' . esc_html( self::GROUPS[ $g ][0] ) . '</legend>';
			foreach ( $mods as $slug => $m ) {
				echo $opt( 'mods[' . $slug . ']', $on( $slug ), $m[0], $m[1], $m[3], 'data-mod="' . esc_attr( $slug ) . '"' ); // phpcs:ignore
			}
			echo '</fieldset>';
		}
		?>
		</div></div>
	</section>

	<?php $step( 'coreui', 'coreui', 'Essentials UI+', 'Extends the Essentials interface across WordPress Core: modern navigation, easier screens and options to make the admin yours. Watch the preview change as you choose.' ); ?>
		<div class="cs-split">
			<div class="cs-split__copy">
				<div class="cs-field"><span class="cs-field__l">Sidebar</span>
				<?php echo $seg( 'coreui[sidebar]', $ui['sidebar'], [ 'classic' => self::icon( 'panel-left' ) . 'Classic', 'attached' => self::icon( 'panel-left-close' ) . 'Attached', 'island' => self::icon( 'panel-left-dashed' ) . 'Island' ], 'cs-seg--icons' ); // phpcs:ignore ?>
				<p class="cs-hint">Attached and Island give the page more room and open the full menu when you point at them. Point at the preview to try it.</p>
				</div>
				<div class="cs-field"><span class="cs-field__l">Dark mode</span>
				<?php echo $seg( 'coreui[dark]', $ui['dark'], [ 'off' => self::icon( 'sun' ) . 'Light', 'auto' => self::icon( 'sun-moon' ) . 'Auto', 'on' => self::icon( 'moon' ) . 'Dark' ], 'cs-seg--icons' ); // phpcs:ignore ?>
				</div>
				<div class="cs-list">
				<?php
				echo $opt( 'coreui[settings]', ! empty( $ui['settings'] ), 'Faster settings', 'Every settings screen one tab away, each section easy to scan.', 'settings' ); // phpcs:ignore
				echo $opt( 'coreui[lists]', ! empty( $ui['lists'] ), 'Faster Posts and Pages', 'Filters one click away, the Add button always in reach.', 'files' ); // phpcs:ignore
				echo $opt( 'coreui[users]', ! empty( $ui['users'] ), 'Faster Users', 'The Users list, Add user and your profile as tabs.', 'users' ); // phpcs:ignore
				if ( class_exists( 'WooCommerce' ) ) {
					echo $opt( 'coreui[products]', ! empty( $ui['products'] ), 'Faster Products', 'Price and stock easy to scan, with Add, Export and Import together.', 'package' ); // phpcs:ignore
				}
				echo '<label class="cs-opt cs-opt--sub" data-if="coreui[sidebar]=classic"><span class="cs-opt__ico">' . self::icon( 'mouse' ) . '</span><span class="cs-opt__txt"><strong>Scroll the sidebar on its own</strong><em>Without moving the page. Attached and Island always do.</em></span>' . $sw( 'coreui[menu_scroll]', ! empty( $ui['menu_scroll'] ) ) . '</label>'; // phpcs:ignore
				echo $opt( 'coreui[menu_groups]', ! empty( $ui['menu_groups'] ), 'Sort the sidebar', 'Sections, with what you use most at the top.', 'list' ); // phpcs:ignore
				echo $opt( 'coreui[menu_icons]', ! empty( $ui['menu_icons'] ), 'Lucide icons', 'One consistent icon set, so you find menus by sight.', 'sparkles' ); // phpcs:ignore
				echo $opt( 'coreui[third_party]', ! empty( $ui['third_party'] ), 'Match other plugins too', 'Their menus get a matching icon, so nothing stands out.', 'puzzle' ); // phpcs:ignore
				echo $opt( 'coreui[toolbar]', ! empty( $ui['toolbar'] ), 'Toolbar', '⌘K search and commands from any screen, plus the tools you pick.', 'panels-top-left' ); // phpcs:ignore
				?>
				</div>
			</div>
			<?php self::setup_mock(); ?>
		</div>
	</section>

	<?php $step( 'media', 'media', 'Your media, upgraded', 'Media Studio is a faster library with a real image editor: crop and straighten, fix light and color, try a look, then save as a new image or replace the old one.' ); ?>
		<div class="cs-film" aria-hidden="true"><span style="--f:none"></span><span style="--f:saturate(1.6) contrast(1.1)"></span><span style="--f:sepia(.35) saturate(1.2) brightness(1.05)"></span><span style="--f:grayscale(1) contrast(1.25)"></span><span style="--f:hue-rotate(-14deg) saturate(.9) brightness(1.08)"></span></div>
		<div class="cs-list">
		<?php
		echo $opt( 'media[replace]', ! empty( $md['replace'] ), 'Open Studio from Media › Library', 'The classic library stays one click away.', 'layout-grid' ); // phpcs:ignore
		echo $opt( 'media[editor]', ! empty( $md['editor'] ), 'Image editor', 'Crop, rotate, adjust, looks, resize and export.', 'wand-sparkles' ); // phpcs:ignore
		echo $opt( 'dup_media', $on( 'duplicate' ) && ! empty( $dup['media'] ), 'Duplicate images and files', 'One click copies a file with its alt text and details.', 'copy' ); // phpcs:ignore
		?>
		</div>
	</section>

	<?php $step( 'cookies', 'cookies', 'Cookie consent', 'Pick a look once. The popup asks every visitor and remembers their answer, so you never have to think about it again.' ); ?>
		<div class="cs-split cs-split--wide">
			<div class="cs-split__copy">
				<div class="cs-field"><span class="cs-field__l">Look</span>
				<?php echo $seg( 'cookies[mode]', in_array( $ck['mode'], [ 'adaptive', 'light', 'dark' ], true ) ? $ck['mode'] : 'adaptive', [ 'adaptive' => 'Match my site', 'light' => 'Light', 'dark' => 'Dark' ] ); // phpcs:ignore ?>
				<p class="cs-hint">Match my site borrows your theme&rsquo;s fonts and colors.</p></div>
				<div class="cs-list">
				<?php
				echo $opt( 'cookies[corner]', 0 === strpos( $ck['layout'], 'box' ), 'Sit in a corner', 'A small box. Off shows a slim bar along the bottom.', 'square-dashed' ); // phpcs:ignore
				?>
				<?php echo $opt( 'cookies[reopen]', ! empty( $ck['reopen'] ), 'Cookie button in the corner', 'A small cookie icon so visitors can change their mind later.', 'cookie' ); // phpcs:ignore ?>
				<div class="cs-opt cs-opt--sub" data-if="cookies[corner]|cookies[reopen]"><span class="cs-opt__ico"><?php echo self::icon( 'arrow-left-right' ); // phpcs:ignore ?></span><span class="cs-opt__txt"><strong>Which corner</strong></span><?php echo $seg( 'cookies[side]', $ckside, [ 'left' => 'Left', 'right' => 'Right' ], 'cs-seg--sm' ); // phpcs:ignore ?></div>
				<?php echo $opt( 'cookies[reject]', ! empty( $ck['show_reject'] ), 'Offer “Reject all”', 'Recommended, and expected under GDPR.', 'circle-x' ); // phpcs:ignore ?>
				</div>
			</div>
			<div class="cs-site" aria-hidden="true">
				<div class="cs-site__bar"><i></i><i></i><i></i><span><?php echo esc_html( wp_parse_url( home_url(), PHP_URL_HOST ) ); ?></span></div>
				<div class="cs-site__page"><span class="cs-cbtn"><?php echo self::icon( 'cookie' ); // phpcs:ignore ?></span><b></b><u></u><u></u><u class="s"></u><em></em><u></u><u class="s"></u>
					<div class="cs-pop"><strong>We value your privacy</strong><p>We use cookies to keep the site working and understand how it is used.</p><div><span class="a">Accept all</span><span class="r">Reject all</span><span class="g">Preferences</span></div></div>
				</div>
			</div>
		</div>
	</section>

	<?php $step( 'email', 'smtp', 'How should your site send email?', 'Pick your email connector. SMTP works with any mail server; the others send through the provider’s API over HTTPS, which also works on hosts that block mail ports.', 'cs-step--scroll' ); ?>
		<div class="cs-scroll"><?php CE_SMTP::setup_fields( 'email' ); ?></div>
	</section>

	<?php $step( 'seo', 'seo', 'Search and sharing', 'The basics search engines and social networks look for. Titles and descriptions take care of themselves.' ); ?>
		<div class="cs-list">
		<?php
		echo $opt( 'seo[sitemap]', ! empty( $seo['sitemap'] ), 'XML sitemap', 'Helps search engines find every page.', 'map' ); // phpcs:ignore
		echo $opt( 'seo[og]', ! empty( $seo['og'] ), 'Sharing cards', 'A title, image and summary when a link is shared.', 'share-2' ); // phpcs:ignore
		echo $opt( 'seo[schema]', ! empty( $seo['schema'] ), 'Structured data', 'Tells search engines what each page is about.', 'braces' ); // phpcs:ignore
		echo $opt( 'seo[noindex_search]', ! empty( $seo['noindex_search'] ), 'Keep search results pages out of Google', 'They are thin and duplicate your real pages.', 'eye-off' ); // phpcs:ignore
		?>
		</div>
	</section>

	<?php $step( 'speed', 'perf', 'Speed', 'Safe settings that make every page faster. Advanced options stay in Performance for later.' ); ?>
		<div class="cs-list">
		<?php
		echo $opt( 'perf[cache]', ! empty( $pf['cache'] ), 'Page cache', 'Serves ready-made pages to visitors who are not logged in.', 'zap' ); // phpcs:ignore
		echo $opt( 'perf[lazy]', ! empty( $pf['lazy'] ), 'Lazy-load images', 'Images below the fold load as visitors scroll.', 'image' ); // phpcs:ignore
		echo $opt( 'perf[webp]', ! empty( $pf['webp'] ) && ! empty( $pf['webp_serve'] ), 'WebP images', 'Smaller copies of new uploads, served to browsers that support them.', 'images' ); // phpcs:ignore
		echo $opt( 'perf[disable_emoji]', ! empty( $pf['disable_emoji'] ), 'Skip the emoji script', 'Every modern browser shows emoji on its own.', 'smile' ); // phpcs:ignore
		?>
		</div>
	</section>

	<?php $step( 'cleanup', 'cleanup', 'Keep the database tidy', 'Clears out auto-drafts, expired temporary data and spam on a schedule. Nothing you wrote is touched.' ); ?>
		<div class="cs-field cs-field--big"><span class="cs-field__l">Tidy up</span>
		<?php echo $seg( 'cleanup[schedule]', in_array( $cl['schedule'], [ 'off', 'weekly', 'ce_monthly' ], true ) ? $cl['schedule'] : 'weekly', [ 'off' => 'Never', 'weekly' => 'Every week', 'ce_monthly' => 'Every month' ] ); // phpcs:ignore ?>
		</div>
	</section>

	<section class="cs-step cs-done cs-step--scroll" data-step="done" aria-label="Finished">
		<div class="cs-check"><svg viewBox="0 0 52 52" aria-hidden="true"><circle cx="26" cy="26" r="24"/><path d="m15 27 7.5 7.5L38 19"/></svg></div>
		<h2>You&rsquo;re all set</h2>
		<p class="cs-sub">Here&rsquo;s where to find what you switched on.</p>
		<div class="cs-scroll"><ul class="cs-where">
		<?php
		foreach ( self::MODS as $slug => $m ) {
			echo '<li data-where="' . esc_attr( $slug ) . '">' . self::icon( $m[3] ) . '<strong>' . esc_html( $m[0] ) . '</strong><span>' . esc_html( self::WHERE[ $slug ] ) . '</span></li>'; // phpcs:ignore
		}
		?>
		</ul></div>
		<p class="cs-foot">Everything lives in Settings › Core Essentials.</p>
	</section>

	</div>
	<footer class="cs-nav">
		<button type="button" class="cs-btn cs-btn--quiet" data-go="back">Back</button>
		<div class="cs-dots" aria-hidden="true"></div>
		<button type="button" class="cs-btn" data-go="next">Get started</button>
	</footer>
</form>
<script>window.CE_SETUP=<?php echo wp_json_encode( [ 'ajax' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( 'ce_setup' ) ] ); ?>;</script>
<?php wp_print_scripts( [ 'ce-setup-page' ] ); ?>
</body>
</html>
		<?php
		exit;
	}

	/** The live sidebar + settings preview on the Essentials UI+ step. */
	static function setup_mock() {
		// key => [ label, dashicon, lucide, group, classic order, organized order ]
		$items = [
			'dash'     => [ 'Dashboard', 'dashboard', 'wordpress', '', 1, 1 ],
			'posts'    => [ 'Posts', 'admin-post', 'pen-line', 'content', 2, 3 ],
			'media'    => [ 'Media', 'admin-media', 'images', 'content', 3, 5 ],
			'pages'    => [ 'Pages', 'admin-page', 'files', 'content', 4, 4 ],
			'comments' => [ 'Comments', 'admin-comments', 'message-square', 'content', 5, 6 ],
			'seo'      => [ 'SEO', 'search', 'search', 'grow', 6, 10 ],
			'shop'     => [ 'Shop', 'cart', 'store', 'store', 7, 8 ],
			'theme'    => [ 'Appearance', 'admin-appearance', 'palette', 'site', 8, 12 ],
			'plugins'  => [ 'Plugins', 'admin-plugins', 'puzzle', 'site', 9, 13 ],
			'users'    => [ 'Users', 'admin-users', 'users', 'site', 10, 14 ],
			'tools'    => [ 'Tools', 'admin-tools', 'wrench', 'system', 11, 17 ],
			'settings' => [ 'Settings', 'admin-settings', 'settings', 'system', 12, 16 ],
		];
		$heads = [ 'content' => [ 'Content', 2 ], 'store' => [ 'Store', 7 ], 'grow' => [ 'Growth', 9 ], 'site' => [ 'Site', 11 ], 'system' => [ 'System', 15 ] ];
		echo '<div class="cs-mock" aria-hidden="true"><div class="cs-mock__side">';
		foreach ( $heads as $g => $h ) {
			echo '<span class="cs-mock__h" data-o="' . (int) $h[1] . '">' . esc_html( $h[0] ) . '</span>';
		}
		foreach ( $items as $k => $it ) {
			echo '<span class="cs-mock__i' . ( 'settings' === $k ? ' is-cur' : '' ) . ( 'shop' === $k ? ' is-tp' : '' ) . '" data-c="' . (int) $it[4] . '" data-o="' . (int) $it[5] . '"><span class="dashicons dashicons-' . esc_attr( $it[1] ) . '"></span>' . self::icon( $it[2] ) . '<em>' . esc_html( $it[0] ) . '</em></span>'; // phpcs:ignore
		}
		echo '</div><div class="cs-mock__main">';
		echo '<div class="cs-mock__classic"><b>General Settings</b><div class="r"><i></i><u></u></div><div class="r"><i></i><u></u></div><div class="r"><i></i><u class="s"></u></div><div class="r"><i></i><u></u></div><span class="btn">Save Changes</span></div>';
		echo '<div class="cs-mock__new"><b>General</b><div class="t"><span class="on">General</span><span>Writing</span><span>Reading</span></div><div class="c"><div class="r"><i></i><u></u></div><div class="r"><i></i><u></u></div><div class="r"><i></i><u class="s"></u></div></div><span class="btn">Save changes</span></div>';
		echo '<div class="cs-mock__list"><b>Posts and Pages</b><div class="t"><span class="on">All (3)</span><span>Published</span></div><div class="c"><span>Welcome to your site</span><span>About us</span><span>Latest news</span></div><span class="btn">Add new</span></div>';
		echo '</div></div>';
	}

	static function handle_setup() {
		check_admin_referer( 'ce_setup' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You are not allowed to do that.', 403 );
		}
		$in   = function ( $key ) {
			return ( isset( $_POST[ $key ] ) && is_array( $_POST[ $key ] ) ) ? wp_unslash( $_POST[ $key ] ) : []; // phpcs:ignore
		};
		$pick = $in( 'mods' );
		$ch   = [];
		foreach ( array_keys( self::MODS ) as $slug ) {
			$ch[ $slug ] = empty( $pick[ $slug ] ) ? 0 : 1;
		}
		$dup_media = ! empty( $_POST['dup_media'] ) && $ch['media']; // phpcs:ignore
		if ( $dup_media ) {
			$ch['duplicate'] = 1; // copying media needs the Duplicator
		}
		self::set_modules( $ch );

		if ( $ch['coreui'] ) {
			$o = CE_CoreUI::raw(); // raw: beta choices hidden while beta is off are kept
			$v = $in( 'coreui' );
			foreach ( [ 'settings', 'lists', 'users', 'menu_scroll', 'menu_groups', 'menu_icons', 'third_party', 'toolbar' ] as $k ) {
				$o[ $k ] = empty( $v[ $k ] ) ? 0 : 1;
			}
			if ( class_exists( 'WooCommerce' ) ) {
				$o['products'] = empty( $v['products'] ) ? 0 : 1;
			}
			$o['sidebar'] = isset( CE_CoreUI::SIDEBARS[ $v['sidebar'] ?? '' ] ) ? $v['sidebar'] : 'island';
			unset( $o['island'] );
			$o['dark'] = in_array( $v['dark'] ?? '', [ 'off', 'auto', 'on' ], true ) ? $v['dark'] : 'off';
			update_option( 'ce_coreui', $o );
		}
		if ( $ch['media'] ) {
			$o = CE_Media::o();
			$v = $in( 'media' );
			foreach ( [ 'replace', 'editor' ] as $k ) {
				$o[ $k ] = empty( $v[ $k ] ) ? 0 : 1;
			}
			update_option( 'ce_media', $o );
		}
		$o          = CE_Duplicate::o();
		$o['media'] = $dup_media ? 1 : 0;
		update_option( 'ce_duplicate', $o );
		if ( $ch['cookies'] ) {
			$o = CE_Cookies::o();
			$v = $in( 'cookies' );
			$o['enabled']     = 1;
			$o['mode']        = in_array( $v['mode'] ?? '', [ 'adaptive', 'light', 'dark' ], true ) ? $v['mode'] : 'adaptive';
			$o['layout']      = empty( $v['corner'] ) ? 'banner-bottom' : ( 'right' === ( $v['side'] ?? '' ) ? 'box-right' : 'box-left' );
			$o['show_reject'] = empty( $v['reject'] ) ? 0 : 1;
			$o['reopen']      = empty( $v['reopen'] ) ? 0 : 1;
			$o['reopen_pos']  = 'right' === ( $v['side'] ?? '' ) ? 'right' : 'left';
			update_option( 'ce_cookies', $o );
		}
		if ( $ch['smtp'] ) {
			CE_SMTP::setup_save( $in( 'email' ) );
		}
		if ( $ch['seo'] ) {
			$o = CE_SEO::o();
			$v = $in( 'seo' );
			foreach ( [ 'sitemap', 'og', 'schema', 'noindex_search' ] as $k ) {
				$o[ $k ] = empty( $v[ $k ] ) ? 0 : 1;
			}
			update_option( 'ce_seo', $o );
			CE_SEO::rewrite();
			flush_rewrite_rules();
		}
		if ( $ch['perf'] ) {
			$o = CE_Perf::o();
			$v = $in( 'perf' );
			foreach ( [ 'cache', 'lazy', 'disable_emoji' ] as $k ) {
				$o[ $k ] = empty( $v[ $k ] ) ? 0 : 1;
			}
			$o['webp']       = ( ! empty( $v['webp'] ) && CE_Perf::webp_supported() ) ? 1 : 0;
			$o['webp_serve'] = $o['webp'];
			if ( ! $o['cache'] ) {
				CE_Perf::purge();
			}
			update_option( 'ce_perf', $o );
		}
		if ( $ch['cleanup'] ) {
			$v = $in( 'cleanup' );
			$o = CE_Cleanup::o();
			CE_Cleanup::save( [ 'schedule' => in_array( $v['schedule'] ?? '', [ 'off', 'weekly', 'ce_monthly' ], true ) ? $v['schedule'] : 'off', 'items' => $o['items'], 'rev_days' => $o['rev_days'] ], 'schedule' );
		}
		update_option( 'ce_setup', 'done', false );
		delete_option( 'ce_setup_required' );
		delete_option( 'ce_whats_new' );
		delete_option( 'ce_feature_tour' ); // a full setup covers what a tour would
		wp_safe_redirect( self::url( 'cooper-essentials', [ 'ce_msg' => 'setup_saved' ] ) );
		exit;
	}

	/* ------------------------------------------------------------- UI helpers */

	/** Inline Lucide icon (https://lucide.dev). Paths live in includes/icons.php. */
	static function icon( $name, $class = 'ce-i' ) {
		static $map = null;
		if ( null === $map ) {
			$map = include CE_DIR . 'includes/icons.php';
		}
		return isset( $map[ $name ] ) ? '<svg class="' . esc_attr( $class ) . '" viewBox="0 0 24 24" aria-hidden="true">' . $map[ $name ] . '</svg>' : '';
	}

	static function icons_for_js( $names ) {
		$map = include CE_DIR . 'includes/icons.php';
		return array_intersect_key( $map, array_flip( $names ) );
	}

	/** The highlight color of the user's admin color scheme, so Core Essentials matches the rest of WordPress. */
	const ACCENTS = [ 'fresh' => '#3858e9', 'modern' => '#3858e9', 'light' => '#04a4cc', 'blue' => '#096484', 'coffee' => '#9c7a5b', 'ectoplasm' => '#7a8a2c', 'midnight' => '#e14d43', 'ocean' => '#627c83', 'sunrise' => '#dd823b' ];

	static function accent() {
		$scheme = (string) get_user_option( 'admin_color' );
		if ( isset( self::ACCENTS[ $scheme ] ) ) {
			return self::ACCENTS[ $scheme ];
		}
		if ( 0 === strpos( $scheme, 'ce-' ) && self::enabled( 'coreui' ) && isset( CE_CoreUI::SCHEMES[ $scheme ] ) ) {
			return CE_CoreUI::SCHEMES[ $scheme ][3];
		}
		global $_wp_admin_css_colors;
		$c = $_wp_admin_css_colors[ $scheme ]->colors ?? [];
		return (string) apply_filters( 'ce_accent', ( isset( $c[2] ) && preg_match( '/^#[0-9a-f]{3,6}$/i', $c[2] ) ) ? $c[2] : '#3858e9', $scheme );
	}

	static function logo( $size = 36 ) {
		return '<svg class="ce-logo" width="' . (int) $size . '" height="' . (int) $size . '" viewBox="0 0 40 40" aria-hidden="true"><rect width="40" height="40" rx="10" fill="#3858e9"/><path d="M26.5 14.2a8.2 8.2 0 1 0 0 11.6" fill="none" stroke="#fff" stroke-width="3.6" stroke-linecap="round"/><circle cx="28" cy="20" r="2.3" fill="#fff"/></svg>';
	}

	/**
	 * Screen header: icon, title and live status (CE_UI::mast), then the tabs with their icons.
	 * $tabs: key => label, or key => [ label, url, count ]. $opts: icon, kind, status, actions (see CE_UI::mast).
	 */
	/** Set by a classic (plain) header: section cards on that screen keep their classic heads too. */
	public static $plain = false;

	static function head( $title, $sub = '', $tabs = [], $current = '', $opts = [] ) {
		$page = $opts['page'] ?? self::page_slug();
		if ( ! empty( $opts['plain'] ) ) { // the classic header, unchanged (Essentials UI+ keeps its own look)
			self::$plain = true;
			echo '<div class="wrap ce-wrap"><h1 class="screen-reader-text">' . esc_html( $title ) . '</h1><hr class="wp-header-end">';
			echo '<header class="ce-top"><div class="ce-top__title"><h2>' . esc_html( $title ) . '</h2>' . ( $sub ? '<p>' . esc_html( $sub ) . '</p>' : '' ) . '</div></header>';
			if ( $tabs ) {
				echo '<nav class="ce-tabs" aria-label="Sections">';
				foreach ( $tabs as $k => $l ) {
					printf( '<a class="%s" href="%s">%s</a>', $k === $current ? 'is-active' : '', esc_url( self::url( $page, [ 'tab' => $k ] ) ), esc_html( is_array( $l ) ? $l[0] : $l ) );
				}
				echo '</nav>';
			}
			self::notices();
			echo '<div class="ce-body">';
			return;
		}
		$kind = $opts['kind'] ?? CE_UI::kind( $page );
		echo '<div class="wrap ce-wrap ce-wrap--' . esc_attr( $kind ) . '" data-kind="' . esc_attr( $kind ) . '"><h1 class="screen-reader-text">' . esc_html( $title ) . '</h1><hr class="wp-header-end">';
		echo CE_UI::mast( $page, $title, $sub, $opts ); // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped.
		if ( $tabs ) {
			echo CE_UI::tabs( $tabs, $current, function ( $k ) use ( $page ) { // phpcs:ignore WordPress.Security.EscapeOutput
				return self::url( $page, [ 'tab' => $k ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a URL built by this plugin
			} );
		}
		self::notices();
		echo '<div class="ce-body">';
	}

	static function foot() {
		echo '</div>' . self::credit() . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built escaped
	}

	static function credit() {
		return '<footer class="ce-foot">Core Essentials v' . esc_html( CE_VERSION ) . ' &copy; ' . esc_html( gmdate( 'Y' ) ) . ' CL Essentials</footer>';
	}

	static function notices() {
		$msgs = [
			'saved'   => 'Settings saved.',
			'deleted' => 'Deleted.',
			'created' => 'Created.',
			'updated' => 'Updated.',
			'purged'  => 'Cache cleared.',
			'cleared' => 'Cleared.',
			'copied'  => 'Duplicated.',
			'tour_saved'  => 'You’re up to date. Everything new is set the way you chose.',
			'setup_saved' => 'Setup is complete. You can open this dashboard at any time from Settings › Core Essentials.',
		];
		if ( ! empty( $_GET['ce_msg'] ) ) { // phpcs:ignore
			$k = sanitize_key( $_GET['ce_msg'] ); // phpcs:ignore
			$t = $msgs[ $k ] ?? ucfirst( str_replace( '_', ' ', sanitize_text_field( wp_unslash( $_GET['ce_msg'] ) ) ) ); // phpcs:ignore
			echo '<div class="ce-notice ce-notice--ok" role="status">' . esc_html( $t ) . '</div>';
		}
		if ( ! empty( $_GET['ce_err'] ) ) { // phpcs:ignore
			echo '<div class="ce-notice ce-notice--bad" role="alert">' . esc_html( ucfirst( str_replace( '_', ' ', sanitize_text_field( wp_unslash( $_GET['ce_err'] ) ) ) ) ) . '</div>'; // phpcs:ignore
		}
	}

	static function guard( $slug, $title ) {
		if ( self::enabled( $slug ) ) {
			return true;
		}
		self::head( $title );
		echo '<div class="ce-card ce-empty"><h3>This module is switched off</h3><p>Turn it on to use ' . esc_html( $title ) . '. Your saved settings are kept.</p>';
		if ( current_user_can( 'manage_options' ) ) {
			echo '<button type="button" class="ce-btn ce-mod-enable" data-mod="' . esc_attr( $slug ) . '">Turn on ' . esc_html( $title ) . '</button> ';
		}
		echo '<a class="ce-btn ce-btn--ghost" href="' . esc_url( self::url( 'cooper-essentials' ) ) . '">Back to dashboard</a></div>';
		self::foot();
		return false;
	}

	static function form_start( $module, $tab = '', $class = '' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="ce-form-admin ' . esc_attr( $class ) . '">';
		echo '<input type="hidden" name="action" value="ce_save"><input type="hidden" name="ce_module" value="' . esc_attr( $module ) . '"><input type="hidden" name="ce_tab" value="' . esc_attr( $tab ) . '">';
		wp_nonce_field( 'ce_save_' . $module );
	}

	static function form_end( $label = 'Save changes' ) {
		if ( self::$plain ) {
			echo '<div class="ce-savebar"><button type="submit" class="ce-btn">' . esc_html( $label ) . '</button></div></form>';
			return;
		}
		echo '<div class="ce-savebar is-smart"><div class="ce-savebar__in"><button type="submit" class="ce-btn">' . esc_html( $label ) . '</button><span class="ce-savebar__msg" aria-live="polite"><i></i><span>All changes saved</span></span><button type="button" class="ce-btn ce-btn--ghost ce-savebar__undo">Discard</button></div></div></form>';
	}

	/** A section card. Its icon is picked from the title unless $icon is given ('' for none). */
	static function card_open( $title = '', $desc = '', $class = '', $icon = null ) {
		$icon = self::$plain ? '' : ( null === $icon ? CE_UI::guess( $title ) : $icon );
		echo '<section class="ce-card ' . esc_attr( $class ) . '">';
		if ( $title && $icon ) {
			echo '<div class="ce-card__head ce-card__head--ico"><span class="ce-card__ico">' . self::icon( $icon ) . '</span><h3>' . esc_html( $title ) . '</h3>' . ( $desc ? '<p>' . wp_kses_post( $desc ) . '</p>' : '' ) . '<span class="ce-card__state"></span></div>'; // phpcs:ignore
		} elseif ( $title ) {
			echo '<div class="ce-card__head"><h3>' . esc_html( $title ) . '</h3>' . ( $desc ? '<p>' . wp_kses_post( $desc ) . '</p>' : '' ) . '</div>';
		}
	}

	static function card_close() {
		echo '</section>';
	}

	/** $control is pre-escaped HTML from the helpers below. */
	static function row( $label, $control, $help = '', $badge = '' ) {
		static $n = 0;
		$id   = 'ce-r' . ( ++$n );
		$re   = '/<(input|select|textarea)\b(?![^>]*\btype=["\'](?:hidden|submit|button)["\'])([^>]*)>/i';
		$cnt  = preg_match_all( $re, (string) $control, $m );
		$desc = $help ? ' aria-describedby="' . $id . '-h"' : '';
		$for  = '';
		$grp  = '';
		if ( 1 === $cnt && ! preg_match( '/\bid=["\']/', $m[2][0] ) ) {
			// One field: tie the visible label to it.
			$control = preg_replace( $re, '<$1 id="' . $id . '"' . $desc . '$2>', (string) $control, 1 );
			$for     = ' for="' . $id . '"';
		} elseif ( 1 === $cnt ) {
			$for = preg_match( '/\bid=["\']([^"\']+)/', $m[2][0], $im ) ? ' for="' . esc_attr( $im[1] ) . '"' : '';
		} elseif ( $cnt > 1 ) {
			// Several fields: the label names the group.
			$grp = ' role="group" aria-labelledby="' . $id . '-l"' . $desc;
		}
		echo '<div class="ce-row"><div class="ce-row__label"><label id="' . $id . '-l"' . $for . '>' . esc_html( $label ) . ( $badge ? ' ' . $badge : '' ) . '</label>' . ( $help ? '<p class="ce-help" id="' . $id . '-h">' . wp_kses_post( $help ) . '</p>' : '' ) . '</div><div class="ce-row__ctl"' . $grp . '>' . $control . '</div></div>'; // phpcs:ignore
	}

	static function in( $name, $val, $type = 'text', $attr = '' ) {
		return '<input type="' . esc_attr( $type ) . '" name="ce[' . esc_attr( $name ) . ']" value="' . esc_attr( $val ) . '" ' . $attr . '>';
	}

	static function ta( $name, $val, $rows = 4, $attr = '' ) {
		return '<textarea name="ce[' . esc_attr( $name ) . ']" rows="' . (int) $rows . '" ' . $attr . '>' . esc_textarea( $val ) . '</textarea>';
	}

	static function sel( $name, $val, $opts, $attr = '' ) {
		$h = '<select name="ce[' . esc_attr( $name ) . ']" ' . $attr . '>';
		foreach ( $opts as $k => $l ) {
			$h .= '<option value="' . esc_attr( $k ) . '"' . selected( (string) $val, (string) $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		return $h . '</select>';
	}

	static function sw( $name, $on, $label = '' ) {
		return '<label class="ce-switch-wrap"><span class="ce-switch"><input type="hidden" name="ce[' . esc_attr( $name ) . ']" value="0"><input type="checkbox" name="ce[' . esc_attr( $name ) . ']" value="1"' . checked( ! empty( $on ), true, false ) . '><i></i></span>' . ( $label ? '<span>' . esc_html( $label ) . '</span>' : '' ) . '</label>';
	}

	static function media( $name, $val ) {
		wp_enqueue_media(); // only pages that actually show an image picker load the media library
		return '<div class="ce-media">' . self::in( $name, $val, 'url', 'placeholder="https://"' ) . '<button type="button" class="ce-btn ce-btn--ghost ce-btn--sm ce-media-btn">Choose image</button></div>';
	}

	static function badge( $text, $kind = 'blue' ) {
		return '<span class="ce-badge ce-badge--' . esc_attr( $kind ) . '">' . esc_html( $text ) . '</span>';
	}

	/** Repeatable rows. $cols = key => [ label, type(text|select), opts?, flex? ] */
	static function repeater( $name, $rows, $cols, $add = 'Add row' ) {
		$render = function ( $i, $row ) use ( $name, $cols ) {
			$h = '<div class="ce-rep__row">';
			foreach ( $cols as $k => $c ) {
				$v  = $row[ $k ] ?? '';
				$nm = 'ce[' . $name . '][' . $i . '][' . $k . ']';
				if ( isset( $c['type'] ) && 'select' === $c['type'] ) {
					$h .= '<select name="' . esc_attr( $nm ) . '" title="' . esc_attr( $c['label'] ) . '">';
					foreach ( $c['opts'] as $ov => $ol ) {
						$h .= '<option value="' . esc_attr( $ov ) . '"' . selected( (string) $v, (string) $ov, false ) . '>' . esc_html( $ol ) . '</option>';
					}
					$h .= '</select>';
				} else {
					$h .= '<input type="text" name="' . esc_attr( $nm ) . '" value="' . esc_attr( $v ) . '" placeholder="' . esc_attr( $c['label'] ) . '" aria-label="' . esc_attr( $c['label'] ) . '" style="flex:' . (int) ( $c['flex'] ?? 1 ) . '">';
				}
			}
			return $h . '<button type="button" class="ce-rep__del" aria-label="Remove row">&times;</button></div>';
		};
		$out = '<div class="ce-rep" data-next="' . count( $rows ) . '"><div class="ce-rep__rows">';
		foreach ( array_values( $rows ) as $i => $r ) {
			$out .= $render( $i, $r );
		}
		$out .= '</div><template class="ce-rep__tpl">' . $render( '__i__', [] ) . '</template><button type="button" class="ce-btn ce-btn--ghost ce-btn--sm ce-rep__add">' . esc_html( $add ) . '</button></div>';
		return $out;
	}

	static function bytes( $b ) {
		return size_format( (int) $b, 1 );
	}

	/* ------------------------------------------------------------- dashboard */

	static function dashboard() {
		global $wpdb;
		$tabs = ( self::enabled( 'coreui' ) && current_user_can( 'manage_options' ) ) ? [ 'overview' => 'Overview', 'coreui' => 'Essentials UI+' ] : [];
		$tab  = $tabs ? self::tab( 'overview', array_keys( $tabs ) ) : 'overview';
		if ( 'coreui' === $tab ) {
			self::head( 'Essentials UI+', 'A cleaner WordPress admin: modern navigation, a refined toolbar and layout options.', $tabs, $tab, [ 'plain' => true ] );
			CE_CoreUI::body();
			self::foot();
			return;
		}
		$perf   = CE_Perf::stats();
		$unread = self::enabled( 'forms' ) ? self::unread() : 0;
		$smtp   = CE::opt( 'smtp', [ 'enabled' => 0, 'host' => '' ] );
		$ck     = CE::opt( 'cookies', [ 'enabled' => 1 ] );
		$pc     = CE::opt( 'perf', [ 'cache' => 0 ] );
		$cache  = self::enabled( 'perf' ) && ! empty( $pc['cache'] );
		$mail   = self::enabled( 'smtp' ) && ! empty( $smtp['enabled'] ) && CE_Mailer::ready( CE_SMTP::o() );
		$cookie = self::enabled( 'cookies' ) && ! empty( $ck['enabled'] );
		$sec    = CE_UI::posture();
		$seo    = self::enabled( 'seo' ) && ! empty( CE_SEO::o()['sitemap'] );
		$public = '0' !== (string) get_option( 'blog_public' );
		$key    = CE_Vault::key_info();
		$keyok  = 'constant' !== CE_Crypto::source() || empty( $key['at'] ) || ! empty( $key['saved'] );
		$setup  = 'pending' === get_option( 'ce_setup' ) && current_user_can( 'manage_options' );
		$mods   = count( array_filter( array_keys( self::MODS ), [ __CLASS__, 'enabled' ] ) );

		$chips = [ CE_UI::chip( 'info', 'Modules on', '', $mods . ' of ' . count( self::MODS ) ) ];
		if ( $setup ) {
			array_unshift( $chips, CE_UI::chip( 'warn', 'Setup not finished', self::url( 'ce-setup' ) ) );
		}
		self::head( 'Core Essentials', 'Everything you need to run a fast, findable and well-behaved site.', $tabs, $tab, [ 'status' => $chips ] );

		// At a glance: one tile per area, each with its live state.
		echo '<div class="ce-kpis">';
		self::kpi( 'zap', 'Page cache', $cache ? self::bytes( $perf['size'] ) : 'Off', $cache ? ( $perf['files'] ? $perf['files'] . ' pages ready for visitors' : 'On, filling as pages are visited' ) : 'Pages are built on every visit', $cache ? 'ok' : 'warn', 'ce-performance' );
		self::kpi( 'shield-check', 'Security', $sec['on'] . '<small>/ ' . $sec['total'] . '</small>', 'ok' === $sec['tone'] ? 'Strong protection' : ( 'warn' === $sec['tone'] ? 'Fair: some protections off' : 'Weak: most protections off' ), $sec['tone'], 'ce-security' );
		self::kpi( 'mail', 'Email delivery', $mail ? CE_Mailer::PROVIDERS[ CE_SMTP::o()['mailer'] ][0] : 'Not set up', $mail ? 'Connected' : 'WordPress mail often lands in spam', $mail ? 'ok' : 'warn', 'ce-smtp' );
		self::kpi( 'inbox', 'Form entries', number_format_i18n( $unread ), $unread ? 'Unread' : 'All caught up', $unread ? 'info' : '', 'ce-entries' );
		echo '</div>';

		// What needs doing, worst first; what is already done stays visible, struck through.
		$todo = [
			[ ! $public, 'bad', 'eye-off', 'Search engines are asked to stay away', 'Settings › Reading has “Discourage search engines” checked.', 'Fix', admin_url( 'options-reading.php' ) ],
			[ ! $keyok, 'warn', 'key-round', 'Save a copy of your encryption key', 'Without it, encrypted data can’t be read from a backup.', 'Save it', CE_Guard::url( 'encryption' ) ],
			[ 'ok' !== $sec['tone'], $sec['tone'], 'shield-check', 'Turn on more sign-in protection', $sec['on'] . ' of ' . $sec['total'] . ' protections are on.', 'Review', CE_Guard::url( 'signin' ) ],
			[ ! $mail, 'warn', 'mail', 'Connect a mail service', 'Password resets, form emails and receipts arrive reliably.', 'Connect', self::url( 'ce-smtp' ) ],
			[ ! $cache, 'warn', 'zap', 'Switch on the page cache', 'Visitors get ready-made pages instead of waiting for WordPress.', 'Turn on', self::url( 'ce-performance' ) ],
			[ ! $seo, 'info', 'map', 'Publish a sitemap', 'Helps search engines find every page.', 'Open SEO', self::url( 'ce-seo', [ 'tab' => 'sitemap' ] ) ],
			[ ! $cookie, 'info', 'cookie', 'Ask visitors for cookie consent', 'Needed in the EU, UK and many other places.', 'Set up', self::url( 'ce-cookies' ) ],
		];
		$open = array_values( array_filter( $todo, function ( $t ) {
			return $t[0];
		} ) );
		$rank = [ 'bad' => 0, 'warn' => 1, 'info' => 2 ];
		usort( $open, function ( $a, $b ) use ( $rank ) {
			return ( $rank[ $a[1] ] ?? 3 ) <=> ( $rank[ $b[1] ] ?? 3 );
		} );
		$done  = count( $todo ) - count( $open );
		echo '<div class="ce-hero">';
		echo '<section class="ce-card"><div class="ce-sec-h" style="margin-top:0"><h3>' . ( $open ? 'Needs attention' : 'Everything essential is set up' ) . '</h3><span>' . (int) $done . ' of ' . count( $todo ) . ' essentials done</span></div>';
		echo '<div class="ce-meter" style="margin:0 0 14px"><div class="ce-meter__bar"><span style="width:' . (int) round( 100 * $done / count( $todo ) ) . '%"></span></div><b>' . (int) round( 100 * $done / count( $todo ) ) . '%</b></div>';
		echo '<ul class="ce-att">';
		if ( $setup ) {
			echo '<li class="is-info"><span class="ce-att__ico">' . self::icon( 'wand-sparkles' ) . '</span><span><strong>Finish setup</strong><em>Choose the tools this site needs; everything else stays off.</em></span><a class="ce-btn ce-btn--sm" href="' . esc_url( self::url( 'ce-setup' ) ) . '">Choose tools</a></li>'; // phpcs:ignore
		}
		foreach ( array_slice( $open, 0, 5 ) as $t ) {
			echo '<li class="is-' . esc_attr( $t[1] ) . '"><span class="ce-att__ico">' . self::icon( $t[2] ) . '</span><span><strong>' . esc_html( $t[3] ) . '</strong><em>' . esc_html( $t[4] ) . '</em></span><a class="ce-btn ce-btn--sm ' . ( 'bad' === $t[1] ? '' : 'ce-btn--ghost' ) . '" href="' . esc_url( $t[6] ) . '">' . esc_html( $t[5] ) . '</a></li>'; // phpcs:ignore
		}
		if ( ! $open && ! $setup ) {
			echo '<li class="is-ok"><span class="ce-att__ico">' . self::icon( 'circle-check' ) . '</span><span><strong>Nothing to do</strong><em>Cache, email, security, sitemap and consent are all in place.</em></span></li>'; // phpcs:ignore
		}
		echo '</ul></section>';

		$checks = [
			[ 'WordPress ' . get_bloginfo( 'version' ), true, '', 'wordpress' ],
			[ 'PHP ' . PHP_VERSION, version_compare( PHP_VERSION, '7.4', '>=' ), 'Needs 7.4 or newer', 'code' ],
			[ 'PHP memory ' . size_format( wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) ) ), '-1' === (string) ini_get( 'memory_limit' ) || wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) ) >= 128 * MB_IN_BYTES, '128 MB or more keeps large imports and image edits from failing', 'memory-stick' ],
			[ 'WebP images', CE_Perf::webp_supported(), 'GD or Imagick with WebP is needed for image conversion', 'image' ],
			[ 'Authenticated encryption', CE_Crypto::available(), CE_Crypto::unavailable_reason() . ' Passkeys, entries and secrets are stored without encryption; define CE_SMTP_PASS in wp-config.php for the SMTP password.', 'lock' ],
			[ 'Cache folder writable', wp_is_writable( WP_CONTENT_DIR ), 'wp-content must be writable for the page cache', 'hard-drive' ],
			[ 'WP-Cron running', ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ), 'Scheduled cleanup and entry retention use it', 'clock' ],
		];
		$bad = count( array_filter( $checks, function ( $c ) {
			return ! $c[1];
		} ) );
		echo '<section class="ce-card"><div class="ce-sec-h" style="margin-top:0"><h3>Server</h3><span>' . ( $bad ? (int) $bad . ' to check' : 'All checks pass' ) . '</span></div><ul class="ce-att ce-att--compact">';
		foreach ( $checks as $c ) {
			echo '<li class="is-' . ( $c[1] ? 'ok' : 'warn' ) . '"><span class="ce-att__ico">' . self::icon( $c[1] ? 'circle-check' : 'triangle-alert' ) . '</span><span><strong>' . esc_html( $c[0] ) . '</strong>' . ( $c[1] ? '' : '<em>' . esc_html( $c[2] ) . '</em>' ) . '</span><span class="ce-muted">' . self::icon( $c[3] ) . '</span></li>'; // phpcs:ignore
		}
		echo '</ul></section></div>';

		// Shortcuts.
		$acts = [];
		if ( current_user_can( 'ce_perf' ) && self::enabled( 'perf' ) ) {
			$acts[] = [ 'refresh-cw', 'Clear page cache', wp_nonce_url( admin_url( 'admin-post.php?action=ce_purge' ), 'ce_purge' ), '' ];
		}
		if ( current_user_can( 'ce_forms' ) && self::enabled( 'forms' ) ) {
			$acts[] = [ 'clipboard-list', 'Create a form', self::url( 'ce-forms', [ 'action' => 'edit', 'id' => 0 ] ), '' ];
		}
		if ( current_user_can( 'ce_cleanup' ) && self::enabled( 'cleanup' ) ) {
			$acts[] = [ 'eraser', 'Scan the database', self::url( 'ce-cleanup' ), '' ];
		}
		if ( current_user_can( 'ce_smtp' ) && self::enabled( 'smtp' ) ) {
			$acts[] = [ 'send', 'Send a test email', self::url( 'ce-smtp', [ 'tab' => 'test' ] ), '' ];
		}
		if ( $seo ) {
			$acts[] = [ 'map', 'View sitemap', CE_SEO::sitemap_url(), '_blank' ];
		}
		if ( $acts ) {
			echo '<div class="ce-sec-h"><h3>Shortcuts</h3></div><div class="ce-tiles">';
			foreach ( $acts as $a ) {
				echo '<a class="ce-tile" href="' . esc_url( $a[2] ) . '"' . ( $a[3] ? ' target="_blank" rel="noopener"' : '' ) . '>' . self::icon( $a[0] ) . '<span>' . esc_html( $a[1] ) . '</span></a>'; // phpcs:ignore
			}
			echo '</div>';
		}

		self::card_open( 'Modules', 'Switch off anything you do not need. Settings stay saved while a module is off.' . ( current_user_can( 'manage_options' ) ? ' <a href="' . esc_url( self::url( 'ce-setup' ) ) . '">Run the setup assistant</a>' . ( CE_Tour::exists() ? ' · <a href="' . esc_url( CE_Tour::url() ) . '">What’s new in ' . esc_html( CE_Tour::line( CE_VERSION ) ) . '</a>' : '' ) : '' ) );
		echo '<div class="ce-modcols">';
		foreach ( self::grouped() as $g => $mods ) {
			echo '<section class="ce-modlist"><h4>' . self::icon( self::GROUPS[ $g ][1] ) . esc_html( self::GROUPS[ $g ][0] ) . '</h4><ul>'; // phpcs:ignore
			foreach ( $mods as $slug => $m ) {
				$on = self::enabled( $slug );
				echo '<li class="ce-modrow' . ( $on ? '' : ' is-off' ) . '"><span class="ce-modrow__ico">' . self::icon( $m[3] ) . '</span><span class="ce-modrow__txt"><strong>' . esc_html( $m[0] ) . '</strong><span>' . esc_html( $m[1] ) . '</span>'; // phpcs:ignore
				if ( $on ) {
					echo '<a href="' . esc_url( self::mod_url( $slug ) ) . '">Open</a>';
				}
				echo '</span>';
				if ( current_user_can( 'manage_options' ) ) {
					echo '<label class="ce-switch" title="Turn ' . esc_attr( $m[0] ) . ' on or off"><input type="checkbox" class="ce-mod-toggle" data-mod="' . esc_attr( $slug ) . '"' . checked( $on, true, false ) . '><i></i></label>';
				}
				echo '</li>';
			}
			echo '</ul></section>';
		}
		echo '</div>';
		self::card_close();

		if ( current_user_can( 'manage_options' ) ) {
			self::card_open( 'Data', 'Control what happens when the plugin is deleted.' );
			echo '<label class="ce-switch-wrap"><span class="ce-switch"><input type="checkbox" class="ce-mod-toggle" data-mod="uninstall_data"' . checked( (bool) get_option( 'ce_uninstall' ), true, false ) . '><i></i></span><span>Delete all Core Essentials data (forms, entries, settings, logs) when the plugin is deleted</span></label>';
			self::card_close();
		}
		self::foot();
	}

	/** A dashboard tile: icon, label, value (may hold <small>), a line of context, and its state. */
	static function kpi( $icon, $label, $value, $foot, $tone, $page ) {
		echo '<a class="ce-kpi ce-kpi--' . esc_attr( $tone ) . '" href="' . esc_url( self::url( $page ) ) . '"><span class="ce-kpi__top"><span class="ce-kpi__ico">' . self::icon( $icon ) . '</span>' . esc_html( $label ) . '</span><span class="ce-kpi__v">' . wp_kses( $value, [ 'small' => [] ] ) . '</span><span class="ce-kpi__f">' . esc_html( $foot ) . '</span></a>'; // phpcs:ignore
	}

	static function stat( $value, $label, $page ) {
		echo '<a class="ce-stat" href="' . esc_url( self::url( $page ) ) . '"><span class="ce-stat__n">' . esc_html( $value ) . '</span><span class="ce-stat__l">' . esc_html( $label ) . '</span></a>';
	}
}

/**
 * Installer: tables, defaults.
 */
class CE_Install {

	static function activate() {
		self::tables();
		self::schedule();
		// An existing install being reactivated is an update: let upgrade() read its old version before it is replaced.
		if ( false !== get_option( 'ce_db' ) || false !== get_option( 'ce_modules' ) ) {
			CE::upgrade();
		}
		update_option( 'ce_db', CE_VERSION );
		if ( false === get_option( 'ce_setup' ) ) {
			$fresh = false === get_option( 'ce_modules' );
			update_option( 'ce_setup', $fresh ? 'pending' : 'done', false );
			if ( $fresh ) {
				set_transient( 'ce_do_setup', 1, 60 );
			}
		}
		if ( false === get_option( 'ce_modules' ) ) {
			update_option( 'ce_modules', array_merge( array_fill_keys( array_keys( CE::MODS ), 1 ), array_fill_keys( CE::OFF_BY_DEFAULT, 0 ) ) );
		}
		CE_SEO::rewrite();
		flush_rewrite_rules();
	}

	/** Recurring jobs. Checked on activation and after each update instead of on every page view. */
	static function schedule() {
		foreach ( [ 'ce_forms_purge', 'ce_mail_log_purge' ] as $hook ) {
			if ( ! wp_next_scheduled( $hook ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', $hook );
			}
		}
	}

	/** Version each switch first shipped in, and the value that means "off" for it. */
	const SINCE = [
		'modules'   => [ 'coreui' => '1.3.0', 'media' => '1.3.0' ],
		'coreui'    => [
			'settings'    => [ '1.3.0', 0 ],
			'menu_groups' => [ '1.3.0', 0 ],
			'menu_icons'  => [ '1.3.0', 0 ],
			'third_party' => [ '1.3.0', 0 ],
			'dark'        => [ '1.4.0', 'off' ],
			'lists'       => [ '1.5.2', 0 ],
			'sidebar'     => [ '1.6.0', 'classic' ],
			'menu_scroll' => [ '1.6.0', 0 ],
			'account'     => [ '1.7.0', 0 ],
			'toolbar'     => [ '1.7.0', 0 ],
			'dashboard'   => [ '1.7.0', 0 ],
			'users'       => [ '1.10.0', 0 ],
			'plugins'     => [ '1.10.0', 0 ],
			'products'    => [ '1.10.0', 0 ],
		],
		'duplicate' => [ 'media' => [ '1.3.0', 0 ] ],
	];

	/**
	 * After an update from before 1.4, store "off" for every module and option the previous version did not have,
	 * so the update itself switches nothing new on (a missing switch would otherwise count as on).
	 * Essentials UI+ stays off unless the site had explicitly switched it on. Anything the site already saved is kept.
	 */
	static function keep_previous_features( $prev ) {
		$mods = get_option( 'ce_modules', [] );
		$mods = is_array( $mods ) ? $mods : [];
		foreach ( self::SINCE['modules'] as $m => $since ) {
			if ( ! array_key_exists( $m, $mods ) && version_compare( $prev, $since, '<' ) ) {
				$mods[ $m ] = 0;
			}
		}
		if ( ! array_key_exists( 'coreui', $mods ) ) {
			$mods['coreui'] = 0; // 1.3 ran Essentials UI+ by default; the update does not
		}
		update_option( 'ce_modules', $mods );
		CE::$mods = null;
		foreach ( [ 'coreui', 'duplicate' ] as $opt ) {
			$o = get_option( 'ce_' . $opt, [] );
			$o = is_array( $o ) ? $o : [];
			foreach ( self::SINCE[ $opt ] as $k => $def ) {
				if ( ! array_key_exists( $k, $o ) && version_compare( $prev, $def[0], '<' ) ) {
					$o[ $k ] = $def[1];
				}
			}
			update_option( 'ce_' . $opt, $o );
		}
		if ( class_exists( 'CE_CoreUI', false ) ) {
			CE_CoreUI::$o = null;
		}
	}

	/**
	 * Once, on the update to 1.9.0: re-encrypt a stored SMTP password with authenticated encryption, and empty the
	 * page cache (its file layout changed, and pages cached before restrictions were enforced everywhere must go).
	 */
	static function security_upgrade() {
		CE_SMTP::migrate_password();
		CE_Perf::purge( true );
	}

	static function deactivate() {
		flush_rewrite_rules();
		CE_Perf::deactivate();
		CE_Plugins::timer_remove();
		wp_clear_scheduled_hook( 'ce_cleanup_cron' );
		wp_clear_scheduled_hook( 'ce_forms_purge' );
		wp_clear_scheduled_hook( 'ce_mail_log_purge' );
		wp_clear_scheduled_hook( 'ce_art_refill' );
		wp_clear_scheduled_hook( 'ce_login_art' );
		wp_clear_scheduled_hook( 'ce_fonts_prune' );
	}

	static function tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();
		$p = $wpdb->prefix . 'ce_';
		dbDelta( "CREATE TABLE {$p}forms (
 id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 title varchar(255) NOT NULL DEFAULT '',
 config longtext NOT NULL,
 status varchar(20) NOT NULL DEFAULT 'active',
 created datetime NOT NULL,
 updated datetime NOT NULL,
 PRIMARY KEY  (id)
) $c;" );
		dbDelta( "CREATE TABLE {$p}entries (
 id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 form_id bigint(20) unsigned NOT NULL,
 data longtext NOT NULL,
 status varchar(20) NOT NULL DEFAULT 'unread',
 starred tinyint(1) NOT NULL DEFAULT 0,
 user_id bigint(20) unsigned NOT NULL DEFAULT 0,
 ip varchar(255) NOT NULL DEFAULT '',
 user_agent text NOT NULL,
 page_url text NOT NULL,
 files longtext NULL,
 created datetime NOT NULL,
 PRIMARY KEY  (id),
 KEY form_status (form_id,status),
 KEY status (status)
) $c;" );
		dbDelta( "CREATE TABLE {$p}throttle (
 tkey varchar(64) NOT NULL,
 hits bigint(20) NOT NULL DEFAULT 0,
 reset_at int(10) unsigned NOT NULL DEFAULT 0,
 PRIMARY KEY  (tkey),
 KEY reset_at (reset_at)
) $c;" );
		dbDelta( "CREATE TABLE {$p}mail_log (
 id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 to_email text NOT NULL,
 subject text NOT NULL,
 status varchar(10) NOT NULL DEFAULT 'sent',
 error text NOT NULL,
 created datetime NOT NULL,
 PRIMARY KEY  (id),
 KEY status (status)
) $c;" );
		dbDelta( "CREATE TABLE {$p}lockouts (
 id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 kind varchar(8) NOT NULL DEFAULT 'ip',
 tkey varchar(64) NOT NULL DEFAULT '',
 target text NOT NULL,
 name text NOT NULL,
 country char(2) NOT NULL DEFAULT '',
 source varchar(10) NOT NULL DEFAULT '',
 nth int(10) unsigned NOT NULL DEFAULT 1,
 stopped bigint(20) unsigned NOT NULL DEFAULT 0,
 created_at int(10) unsigned NOT NULL DEFAULT 0,
 until_at int(10) unsigned NOT NULL DEFAULT 0,
 ended tinyint(1) NOT NULL DEFAULT 0,
 PRIMARY KEY  (id),
 KEY tkey (tkey,until_at),
 KEY until_at (until_at)
) $c;" );
		dbDelta( "CREATE TABLE {$p}signins (
 id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 at int(10) unsigned NOT NULL DEFAULT 0,
 result varchar(10) NOT NULL DEFAULT '',
 ip varchar(255) NOT NULL DEFAULT '',
 ikey varchar(64) NOT NULL DEFAULT '',
 name text NOT NULL,
 nkey varchar(64) NOT NULL DEFAULT '',
 user_id bigint(20) unsigned NOT NULL DEFAULT 0,
 source varchar(10) NOT NULL DEFAULT '',
 country char(2) NOT NULL DEFAULT '',
 PRIMARY KEY  (id),
 KEY at (at),
 KEY ikey (ikey),
 KEY nkey (nkey),
 KEY user_id (user_id)
) $c;" );
		// Indexes replaced by the wider ones above.
		foreach ( [ 'entries' => [ 'form_id', 'form_status' ] ] as $tbl => $key ) {
			if ( $wpdb->get_var( $wpdb->prepare( "SHOW INDEX FROM {$p}{$tbl} WHERE Key_name=%s", $key[0] ) ) && $wpdb->get_var( $wpdb->prepare( "SHOW INDEX FROM {$p}{$tbl} WHERE Key_name=%s", $key[1] ) ) ) { // phpcs:ignore
				$wpdb->query( "ALTER TABLE {$p}{$tbl} DROP INDEX {$key[0]}" ); // phpcs:ignore
			}
		}
	}
}
