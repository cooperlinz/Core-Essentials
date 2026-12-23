<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Essentials UI+: extends the Essentials interface across WordPress Core. Lays out WordPress's own screens for quick
 * scanning, sorts the sidebar into labeled sections, swaps menu icons for Lucide, and powers the
 * Dashboard, toolbar and dark mode.
 */
class CE_CoreUI {

	/** The WordPress settings screens that get the Core Essentials look. file => tab label */
	const SCREENS = [
		'options-general.php'    => 'General',
		'options-writing.php'    => 'Writing',
		'options-reading.php'    => 'Reading',
		'options-discussion.php' => 'Discussion',
		'options-media.php'      => 'Media',
		'options-permalink.php'  => 'Permalinks',
	];

	/** Tabs across the top of every settings screen. Privacy has its own layout, so it only gets the tabs. */
	const TABS = self::SCREENS + [ 'options-privacy.php' => 'Privacy' ];

	/** Order inside each sidebar section: lower comes first. Unknown items keep their order after these. */
	const RANK = [
		'edit.php' => 10, 'edit.php?post_type=page' => 20, 'upload.php' => 30, 'ce-forms' => 40, 'edit-comments.php' => 50,
		'woocommerce' => 10, 'edit.php?post_type=product' => 20, 'wc-admin&path=/analytics/overview' => 30,
		'ce-seo' => 10, 'ce-performance' => 20,
		'themes.php' => 10, 'plugins.php' => 20, 'users.php' => 30, 'profile.php' => 30,
		'options-general.php' => 10, 'tools.php' => 20,
	];

	const INTRO = [
		'options-general.php'    => 'Your site\'s name, address, language and clock.',
		'options-writing.php'    => 'Defaults for new posts, posting by email and update services.',
		'options-reading.php'    => 'What your home page shows and how feeds and search engines see the site.',
		'options-discussion.php' => 'Comments, moderation and avatars.',
		'options-media.php'      => 'The image sizes WordPress creates and how uploads are filed.',
		'options-permalink.php'  => 'How the addresses of your posts and archives are built.',
		'options-privacy.php'    => 'Your privacy policy page.',
	];

	/** List screens that get the Core Essentials look: post type => [ switch, intro line ] */
	const LISTS = [
		'post'    => [ 'lists', 'Everything you have written, newest first.' ],
		'page'    => [ 'lists', 'The pages that make up your site.' ],
		'product' => [ 'products', 'Everything you sell, with its price, stock and categories.' ],
	];

	/** Other WordPress list screens: file => [ key, switch, intro line ]. Beta. */
	const CORE_LISTS = [
		'plugins.php' => [ 'plugins', 'plugins', 'What adds features to your site. Switch plugins on and off, update them and remove the ones you no longer need.' ],
		'users.php'   => [ 'users', 'users', 'Everyone who can sign in, and what each of them can do.' ],
	];

	/** Profile and user forms: file => intro line. Beta, under the Users switch. */
	const USER_FORMS = [
		'profile.php'   => 'Your name, how you sign in and how WordPress looks for you.',
		'user-edit.php' => 'Their name, role, contact details and sign-in.',
		'user-new.php'  => 'Give someone an account and choose what they can do.',
	];

	/** Switches for the WordPress Core screens: key => [ label, help, beta ] */
	const CORE_SWITCHES = [
		'settings'       => [ 'Settings', 'Every settings screen becomes a tab, one click away, with each section in its own card.', 0 ],
		'lists'          => [ 'Posts and Pages', 'The Add button, filters and search together above a list you can scan quickly.', 0 ],
		'users'          => [ 'Users and Edit Profile', 'Scan the Users list faster, and switch between All users, Add user and Your profile with tabs.', 0 ],
		'plugins'        => [ 'Plugin Manager', 'A new Plugins screen with what each plugin costs in load time, one-click deactivate and delete, bulk actions, and a copy kept before every update that is put back automatically if the update breaks the site. Switching it off removes those copies.', 0 ],
		'products'       => [ 'Products', 'Price and stock easy to scan, with Add, Export and Import together. Needs WooCommerce.', 0 ],
		'product_editor' => [ 'Product editor', 'Editing a product matches the Essentials look: tidy sections, a clear product data panel and the save button always in reach. Needs WooCommerce.', 1 ],
	];

	/** Beta switches only take effect, and are only shown, once beta features are switched on. */
	static function beta_keys() {
		return array_keys( array_filter( self::CORE_SWITCHES, function ( $x ) {
			return ! empty( $x[2] );
		} ) );
	}

	/** Sidebar sections, in the order they appear. */
	const GROUPS = [
		'content'    => 'Content',
		'store'      => 'Store',
		'grow'       => 'Growth',
		'extensions' => 'Extensions',
		'site'       => 'Site',
		'security'   => 'Security',
		'system'     => 'System',
		'advanced'   => 'Advanced',
	];

	/** Exact menu slugs WordPress and Core Essentials use: slug => [ group, lucide icon ] */
	const CORE = [
		'index.php'               => [ 'top', 'wordpress' ],
		'edit.php'                => [ 'content', 'pen-line' ],
		'ce-database'             => [ 'advanced', 'database' ],
		'upload.php'              => [ 'content', 'images' ],
		'edit.php?post_type=page' => [ 'content', 'files' ],
		'edit-comments.php'       => [ 'content', 'message-square' ],
		'ce-forms'                => [ 'content', 'clipboard-list' ],
		'ce-seo'                  => [ 'grow', 'search' ],
		'ce-performance'          => [ 'grow', 'gauge' ],
		'themes.php'              => [ 'site', 'palette' ],
		'plugins.php'             => [ 'site', 'puzzle' ],
		'users.php'               => [ 'site', 'users' ],
		'profile.php'             => [ 'site', 'user' ],
		'ce-security'             => [ 'security', 'shield-check' ],
		'tools.php'               => [ 'system', 'wrench' ],
		'options-general.php'     => [ 'system', 'settings' ],
	];

	/** Dashicons other plugins commonly use => closest Lucide icon. */
	const DASH = [
		'dashicons-dashboard' => 'layout-dashboard', 'dashicons-admin-post' => 'pen-line', 'dashicons-admin-media' => 'image',
		'dashicons-admin-page' => 'files', 'dashicons-admin-comments' => 'message-square', 'dashicons-admin-appearance' => 'palette',
		'dashicons-admin-plugins' => 'puzzle', 'dashicons-admin-users' => 'users', 'dashicons-groups' => 'users', 'dashicons-admin-tools' => 'wrench',
		'dashicons-admin-settings' => 'settings', 'dashicons-admin-generic' => 'settings', 'dashicons-admin-home' => 'house',
		'dashicons-admin-site' => 'globe', 'dashicons-admin-site-alt' => 'globe', 'dashicons-admin-site-alt2' => 'globe', 'dashicons-admin-site-alt3' => 'globe',
		'dashicons-admin-links' => 'link', 'dashicons-admin-network' => 'lock', 'dashicons-cart' => 'shopping-cart', 'dashicons-store' => 'store',
		'dashicons-products' => 'package', 'dashicons-money' => 'banknote', 'dashicons-money-alt' => 'banknote',
		'dashicons-chart-bar' => 'chart-column', 'dashicons-chart-area' => 'chart-line', 'dashicons-chart-line' => 'chart-line', 'dashicons-chart-pie' => 'chart-column',
		'dashicons-analytics' => 'chart-line', 'dashicons-email' => 'mail', 'dashicons-email-alt' => 'mail', 'dashicons-email-alt2' => 'mail',
		'dashicons-shield' => 'shield', 'dashicons-shield-alt' => 'shield-check', 'dashicons-lock' => 'lock', 'dashicons-unlock' => 'lock',
		'dashicons-calendar' => 'calendar', 'dashicons-calendar-alt' => 'calendar', 'dashicons-format-gallery' => 'images', 'dashicons-images-alt' => 'images',
		'dashicons-images-alt2' => 'images', 'dashicons-format-image' => 'image', 'dashicons-camera' => 'camera', 'dashicons-camera-alt' => 'camera',
		'dashicons-feedback' => 'clipboard-list', 'dashicons-forms' => 'clipboard-list', 'dashicons-clipboard' => 'clipboard', 'dashicons-performance' => 'gauge',
		'dashicons-search' => 'search', 'dashicons-book' => 'book-open', 'dashicons-book-alt' => 'book-open', 'dashicons-portfolio' => 'briefcase',
		'dashicons-testimonial' => 'quote', 'dashicons-format-quote' => 'quote', 'dashicons-video-alt' => 'video', 'dashicons-video-alt2' => 'video',
		'dashicons-video-alt3' => 'video', 'dashicons-format-video' => 'video', 'dashicons-microphone' => 'mic', 'dashicons-format-audio' => 'music',
		'dashicons-playlist-audio' => 'music', 'dashicons-location' => 'map-pin', 'dashicons-location-alt' => 'map-pin', 'dashicons-heart' => 'heart',
		'dashicons-star-filled' => 'star', 'dashicons-star-half' => 'star', 'dashicons-star-empty' => 'star', 'dashicons-megaphone' => 'megaphone',
		'dashicons-database' => 'database', 'dashicons-database-view' => 'database', 'dashicons-backup' => 'archive-restore', 'dashicons-translation' => 'languages',
		'dashicons-share' => 'share-2', 'dashicons-share-alt' => 'share-2', 'dashicons-share-alt2' => 'share-2', 'dashicons-tickets' => 'ticket',
		'dashicons-tickets-alt' => 'ticket', 'dashicons-welcome-learn-more' => 'graduation-cap', 'dashicons-cloud' => 'cloud', 'dashicons-download' => 'download',
		'dashicons-upload' => 'upload', 'dashicons-bell' => 'bell', 'dashicons-layout' => 'layout-template', 'dashicons-editor-code' => 'code',
		'dashicons-id' => 'id-card', 'dashicons-id-alt' => 'id-card', 'dashicons-building' => 'building-2', 'dashicons-hammer' => 'hammer',
		'dashicons-filter' => 'filter', 'dashicons-list-view' => 'list', 'dashicons-menu' => 'menu', 'dashicons-menu-alt' => 'menu', 'dashicons-randomize' => 'shuffle',
		'dashicons-update' => 'refresh-cw', 'dashicons-update-alt' => 'refresh-cw', 'dashicons-art' => 'palette', 'dashicons-sos' => 'life-buoy',
		'dashicons-superhero' => 'zap', 'dashicons-superhero-alt' => 'zap', 'dashicons-rss' => 'rss', 'dashicons-tag' => 'tag', 'dashicons-category' => 'folder',
		'dashicons-media-document' => 'file', 'dashicons-media-default' => 'file', 'dashicons-media-archive' => 'file-archive', 'dashicons-table-col-after' => 'table',
		'dashicons-grid-view' => 'layout-grid', 'dashicons-screenoptions' => 'layout-grid', 'dashicons-excerpt-view' => 'list', 'dashicons-schedule' => 'calendar-check',
		'dashicons-businessman' => 'user', 'dashicons-businessperson' => 'user', 'dashicons-businesswoman' => 'user', 'dashicons-admin-customizer' => 'palette',
		'dashicons-welcome-widgets-menus' => 'layout-template', 'dashicons-editor-table' => 'table', 'dashicons-bank' => 'banknote', 'dashicons-car' => 'truck',
		'dashicons-airplane' => 'globe', 'dashicons-coffee' => 'store', 'dashicons-food' => 'store', 'dashicons-pets' => 'heart',
		'dashicons-privacy' => 'shield', 'dashicons-warning' => 'triangle-alert', 'dashicons-info' => 'info', 'dashicons-info-outline' => 'info',
		'dashicons-editor-help' => 'circle-help', 'dashicons-sticky' => 'pen-line', 'dashicons-edit' => 'pen-line', 'dashicons-edit-page' => 'square-pen',
	];

	/** Keyword rules for plugins that use their own image icon: first match wins. regex => icon */
	const WORDS = [
		'woocommerce|wc-admin|\bshop\b|\bstore\b|easy-digital|\bedd\b|surecart' => 'store',
		'product' => 'package',
		'\border|checkout|payment|stripe|paypal|invoice|subscription' => 'credit-card',
		'analytic|insight|\bstats|statistic|monsterinsights|site-kit|matomo|report' => 'chart-line',
		'\bseo\b|yoast|rank-?math|aioseo|seopress|redirect' => 'search',
		'cache|rocket|speed|perf|optimi[sz]|litespeed|autoptimize|smush|imagify|compress' => 'zap',
		'\bforms?\b|wpforms|wpcf7|gravity|ninja|fluentform|formidable|contact' => 'clipboard-list',
		'smtp|mail|newsletter|mailchimp|mailpoet|campaign|email' => 'mail',
		'security|wordfence|firewall|sucuri|ithemes|solid|malware|login|2fa|two-factor' => 'shield-check',
		'backup|updraft|duplicator|migrat|restore|snapshot' => 'archive-restore',
		'elementor|divi|beaver|builder|oxygen|bricks|spectra|template|blocks?\b|kadence|generatepress|astra' => 'layout-template',
		'event|calendar|schedule' => 'calendar',
		'booking|appointment|reservation' => 'calendar-check',
		'slider|gallery|portfolio-gallery|envira|nextgen' => 'images',
		'member|membership|subscriber|community|buddypress|bbpress|forum' => 'id-card',
		'translat|wpml|polylang|weglot|language|multilingual' => 'languages',
		'social|share|instagram|facebook|twitter|feed' => 'share-2',
		'snippet|code|\bcss\b|\bjs\b|header-footer|insert' => 'code',
		'course|lms|learn|lesson|quiz|tutor' => 'graduation-cap',
		'donat|givewp|\bgive\b|charity|fundrais' => 'heart-handshake',
		'portfolio|project|job|career' => 'briefcase',
		'testimonial|review' => 'star',
		'faq|help|docs|knowledge|wiki' => 'book-open',
		'\bmaps?\b|location|store-locator' => 'map-pin',
		'video|youtube|vimeo' => 'video',
		'podcast|audio|music|playlist' => 'mic',
		'cookie|gdpr|consent|privacy|ccpa' => 'cookie',
		'ticket|support|helpdesk|chat|live-chat' => 'life-buoy',
		'notif|alert|push' => 'bell',
		'custom-fields|\bacf\b|fields|meta-box|pods|cpt|post-types' => 'boxes',
		'menu|navigation|mega' => 'menu',
		'popup|optin|lead|convert' => 'megaphone',
		'database|\bdb\b|table|wpdatatables|tablepress' => 'table',
		'import|export|sync|csv' => 'refresh-cw',
		'user|role|capabilit|profile|author' => 'users',
		'media|image|photo|svg' => 'image',
		'download|file' => 'download',
		'activity|\blogs?\b|audit|monitor|uptime|health' => 'activity',
		'jetpack|cloud|cdn|cloudflare' => 'cloud',
		'link|affiliate|pretty' => 'link',
		'\bads\b|adsense|advert|banner' => 'megaphone',
		'theme|appearance|customi[sz]' => 'palette',
		'setting|option|config' => 'settings',
		'tool' => 'wrench',
	];

	/** What the sidebar pass found, for the settings screen: slug => [ title, icon, how, group ] */
	static $found = [];

	static function defaults() {
		return [ 'settings' => 1, 'lists' => 1, 'sidebar' => 'island', 'menu_scroll' => 1, 'menu_keep' => 1, 'menu_groups' => 1, 'menu_icons' => 1, 'third_party' => 1, 'dark' => 'auto', 'bg_source' => 'aic', 'pexels_key' => '', 'unsplash_key' => '', 'unsplash_q' => '', 'unsplash_app' => '', 'account' => 1, 'toolbar' => 1, 'dashboard' => 1, 'users' => 1, 'plugins' => 1, 'store' => 0, 'products' => 1, 'product_editor' => 0, 'beta' => 0, 'weather' => 1, 'weather_ip' => 0, 'weather_loc' => '', 'weather_units' => 'auto' ];
	}

	const SIDEBARS = [ 'classic' => 'Classic', 'attached' => 'Attached', 'island' => 'Island' ];

	/** Admin color schemes of our own: name, three swatches (sidebar, a second tone, accent), icons. Their tokens are in assets/css/schemes.css. */
	const SCHEMES = [
		'ce-muted'      => [ 'Muted', '#1d2327', '#2c3338', '#3858e9', '#9ca2a7' ],
		'ce-frost'      => [ 'Frost', '#e6edf6', '#c3d3ea', '#1f5fd0', '#56657a' ],
		'ce-evergreen'  => [ 'Evergreen', '#12332a', '#1b463a', '#1f7a54', '#9dbbad' ],
		'ce-blackberry' => [ 'Blackberry', '#2a1635', '#3b2249', '#a62f86', '#b69dc0' ],
		'ce-bubblegum'  => [ 'Bubblegum', '#fbdce9', '#f5b3cf', '#c2185b', '#8a4567' ],
	];

	/** Lists them in the profile, beside WordPress's own. */
	static function schemes() {
		$ui = get_option( 'ce_coreui' );
		if ( is_array( $ui ) && isset( $ui['sb_color'] ) ) { // before 3.6, Muted was one switch for the whole site: whoever works here keeps it
			if ( 'neutral' === $ui['sb_color'] ) {
				foreach ( get_users( [ 'capability' => 'edit_posts', 'fields' => 'ID', 'number' => 1000 ] ) as $uid ) {
					update_user_meta( (int) $uid, 'admin_color', 'ce-muted' );
				}
			}
			unset( $ui['sb_color'] );
			update_option( 'ce_coreui', $ui );
		}
		$url = add_query_arg( 'ce', CE_VERSION, CE::asset( 'css/schemes.css' ) ); // WordPress adds its own version as ver
		foreach ( self::SCHEMES as $k => $s ) {
			wp_admin_css_color( $k, $s[0], $url, [ $s[1], $s[2], $s[3] ], [ 'base' => $s[4], 'focus' => in_array( $k, [ 'ce-frost', 'ce-bubblegum' ], true ) ? '#1e1e1e' : '#fff', 'current' => '#fff' ] );
		}
	}

	static $o = null;

	/** Settings as people use them: with beta features off, beta screens are off whatever was saved. */
	/** Switches that only mean something with WooCommerce. */
	const WOO_KEYS = [ 'products', 'product_editor' ];

	static function woo() {
		return class_exists( 'WooCommerce' );
	}

	static function o() {
		if ( null !== self::$o ) {
			return self::$o;
		}
		$o = self::raw();
		if ( empty( $o['beta'] ) ) {
			foreach ( self::beta_keys() as $k ) {
				$o[ $k ] = 0;
			}
		}
		if ( ! self::woo() ) {
			foreach ( self::WOO_KEYS as $k ) {
				$o[ $k ] = 0;
			}
		}
		return self::$o = $o;
	}

	/** Settings as saved (the settings screen shows these). */
	static function raw() {
		$o = CE::opt( 'coreui', self::defaults() );
		if ( isset( $o['island'] ) && ! isset( get_option( 'ce_coreui', [] )['sidebar'] ) ) { // 1.6.0 had an on/off switch
			$o['sidebar'] = $o['island'] ? 'island' : 'classic';
		}
		$o['sidebar'] = isset( self::SIDEBARS[ $o['sidebar'] ] ) ? $o['sidebar'] : 'island';
		return $o;
	}

	/** True when any WordPress Core screen is switched on. */
	static function any_core() {
		$o = self::o();
		foreach ( array_keys( self::CORE_SWITCHES ) as $k ) {
			if ( ! empty( $o[ $k ] ) ) {
				return true;
			}
		}
		return false;
	}

	static function init() {
		$o = self::o();
		add_action( 'admin_init', [ __CLASS__, 'schemes' ], 2 );
		if ( self::any_core() ) {
			add_filter( 'admin_body_class', [ __CLASS__, 'body_class' ] );
			add_action( 'admin_enqueue_scripts', [ __CLASS__, 'settings_assets' ] );
		}
		if ( $o['settings'] ) {
			add_filter( 'submenu_file', [ __CLASS__, 'submenu_file' ], 10, 2 );
		}
		add_filter( 'admin_body_class', function ( $c ) {
			$o = self::o();
			$c .= ( 'classic' !== $o['sidebar'] ? ' ce-dyn ce-' . $o['sidebar'] . ' ce-menuscroll' : ( $o['menu_scroll'] ? ' ce-menuscroll' : '' ) );
			$c .= $o['account'] ? ' ce-me-on' : '';
			$c .= $o['menu_keep'] ? ' ce-menukeep' : '';
			return $c;
		} );
		if ( $o['menu_keep'] ) {
			add_action( 'adminmenu', [ __CLASS__, 'menu_keep' ], 99 );
		}
		if ( $o['account'] ) {
			add_action( 'adminmenu', [ __CLASS__, 'account' ] );
		}
		if ( $o['toolbar'] ) {
			CE_Toolbar::init();
		}
		if ( $o['dashboard'] ) {
			CE_Home::init();
		}
		if ( $o['product_editor'] ) {
			CE_Store::init( $o );
		}
		if ( $o['plugins'] ) {
			CE_Plugins::init();
		} elseif ( get_option( 'ce_pm_backups' ) || get_option( 'ce_plugin_perf' ) || file_exists( ( defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins' ) . '/ce-plugin-timer.php' ) ) {
			add_action( 'admin_init', function () {
				if ( current_user_can( 'activate_plugins' ) ) {
					CE_Plugins::purge();
				}
			} );
		}
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'sidebar_assets' ] );
		add_action( 'admin_head', [ __CLASS__, 'critical_css' ], 1 );
		add_action( 'admin_print_footer_scripts', [ __CLASS__, 'boot_release' ], 99 );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'preview_assets' ] );
		add_action( 'admin_head', [ __CLASS__, 'dark_head' ], 0 );
		add_action( 'admin_enqueue_scripts', function () {
			if ( 'off' !== self::dark_mode() ) {
				self::dark_assets();
			}
		}, 1 );
		add_action( 'wp_ajax_ce_dark_pref', [ __CLASS__, 'ajax_dark_pref' ] );
		add_filter( 'tiny_mce_before_init', [ __CLASS__, 'tinymce_dark' ] );
		add_action( 'admin_menu', [ __CLASS__, 'clear_names' ], 9998 );
		if ( $o['menu_groups'] || $o['menu_icons'] ) {
			add_filter( 'custom_menu_order', '__return_true', 999 );
			add_filter( 'menu_order', [ __CLASS__, 'menu_order' ], 9999 );
			add_action( 'admin_menu', [ __CLASS__, 'separators' ], 9999 );
			add_action( 'admin_head', [ __CLASS__, 'menu_css' ] );
		}
	}

	static function preview_screen() {
		return 'cooper-essentials' === CE::page_slug() && current_user_can( 'manage_options' );
	}

	/** Sidebar styles and behavior: small, and gated by body classes, so they load on every admin screen. */
	static function sidebar_assets() {
		wp_enqueue_style( 'ce-island', CE::asset( 'css/island.css' ), [], CE_VERSION );
		wp_enqueue_script( 'ce-island', CE::asset( 'js/island.js' ), [], CE_VERSION, true );
		self::account_assets();
	}

	/** The account popup: wherever an account trigger can appear (sidebar footer, toolbar avatar). */
	static function account_assets() {
		$o = self::o();
		if ( $o['account'] || $o['toolbar'] ) {
			wp_enqueue_style( 'ce-account', CE::asset( 'css/account.css' ), [], CE_VERSION );
			wp_enqueue_script( 'ce-account', CE::asset( 'js/account.js' ), [], CE_VERSION, true );
		}
	}

	/**
	 * The collapsed rail, described in <head> so the very first frame is right whatever order
	 * stylesheets arrive in, and with transitions held until the page has painted (html.ce-sb-boot).
	 * Every value here matches island.css exactly, so nothing changes when that file applies.
	 */
	static function critical_css() {
		if ( 'classic' === self::o()['sidebar'] ) {
			return;
		}
		echo "<script>document.documentElement.classList.add('ce-sb-boot')</script>\n";
		echo '<style id="ce-sb-critical">@media (min-width:783px){'
			. 'body.ce-dyn #adminmenuback,body.ce-dyn #collapse-menu{display:none}'
			. 'body.ce-dyn #adminmenuwrap{position:fixed!important;width:56px;overflow-x:hidden}'
			. 'body.ce-dyn.ce-dyn-open #adminmenuwrap{width:232px}'
			. 'body.ce-island #adminmenuwrap{top:40px!important;bottom:8px!important;left:8px!important;border-radius:12px}'
			. 'body.ce-attached #adminmenuwrap{top:32px!important;bottom:0!important;left:0!important}'
			. 'body.ce-island #wpcontent,body.ce-island #wpfooter{margin-left:76px}'
			. 'body.ce-attached #wpcontent,body.ce-attached #wpfooter{margin-left:56px}'
			. 'body.ce-dyn #adminmenu,body.ce-dyn #adminmenu li.menu-top{width:auto;min-width:0;float:none}'
			. 'body.ce-dyn #adminmenu>li.menu-top>a{position:relative;overflow:hidden;white-space:nowrap}'
			. 'body.ce-dyn #adminmenu .wp-menu-image{position:absolute;float:none;left:10px;top:0;width:36px;height:34px;margin:0}'
			. 'body.ce-dyn #adminmenu .wp-menu-name{white-space:nowrap;overflow:hidden}'
			. 'body.ce-dyn:not(.ce-dyn-open) #adminmenu .wp-menu-name{opacity:0}'
			. 'body.ce-dyn #adminmenu li.menu-top>.wp-submenu{position:fixed!important;visibility:hidden}'
			. 'html.ce-sb-boot body.ce-dyn #adminmenuwrap,html.ce-sb-boot body.ce-dyn #adminmenu *{transition:none!important}'
			. "}</style>\n";
	}

	/** Safety net: release the boot state even if island.js never runs (blocked or failed). */
	static function boot_release() {
		if ( 'classic' !== self::o()['sidebar'] ) {
			echo "<script>setTimeout(function(){document.documentElement.classList.remove('ce-sb-boot')},400)</script>\n";
		}
	}

	/**
	 * The account popup's menu, shared by the sidebar footer and the toolbar avatar (admin and front end).
	 * $id is the element id the trigger points at with aria-controls.
	 */
	static function account_menu( $id ) {
		$u = wp_get_current_user();
		if ( ! $u->exists() ) {
			return '';
		}
		$av    = get_avatar_url( $u->ID, [ 'size' => 72 ] );
		$mode  = self::dark_mode();
		$label = [ 'off' => 'Light', 'auto' => 'Auto', 'on' => 'Dark' ];
		$item  = function ( $icon, $text, $attr, $em = '' ) {
			return '<a role="menuitem" ' . $attr . '>' . CE::icon( $icon, '' ) . '<span>' . esc_html( $text ) . '</span>' . ( $em ? '<em>' . $em . '</em>' : '' ) . '</a>';
		};
		$h  = '<div class="ce-me__menu" id="' . esc_attr( $id ) . '" role="menu" aria-label="Your account" hidden>';
		$h .= '<div class="ce-me__head"><img src="' . esc_url( $av ) . '" alt=""><span><b>' . esc_html( $u->display_name ?: $u->user_login ) . '</b><small>' . esc_html( $u->user_email ) . '</small></span></div>';
		if ( ! is_admin() && current_user_can( 'read' ) ) {
			$h .= $item( 'layout-dashboard', 'Dashboard', 'href="' . esc_url( admin_url() ) . '"' );
		}
		$h .= $item( 'user', 'Edit profile', 'href="' . esc_url( admin_url( 'profile.php' ) ) . '"' );
		if ( is_admin() ) {
			$h .= $item( 'external-link', 'Visit site', 'href="' . esc_url( home_url( '/' ) ) . '" target="_blank" rel="noopener"' );
		}
		$h .= $item( 'sun-moon', 'Appearance', 'href="#" data-ce-action="theme"', '<span data-ce-theme-label>' . esc_html( $label[ $mode ] ) . '</span>' );
		if ( self::o()['toolbar'] ) {
			$h .= $item( 'panels-top-left', 'Customize toolbar', 'href="#" data-ce-action="toolbar"' );
			$h .= $item( 'command', 'Search and commands', 'href="#" data-ce-action="palette"', '<span data-ce-keys>Ctrl K</span>' );
		}
		$h .= '<hr>' . $item( 'log-out', 'Log out', 'href="' . esc_url( wp_logout_url( is_admin() ? '' : home_url( add_query_arg( [] ) ) ) ) . '"' );
		return $h . '</div>';
	}

	/** Your account at the foot of the sidebar. Runs inside #adminmenu (island.js moves it to the sidebar's foot). */
	/**
	 * Put the sidebar back where it was on the last screen. Printed at the foot of the menu list, so it runs as soon as
	 * the menu exists and before it is painted: no jump. The position is kept per browser tab (sessionStorage) and anchored
	 * to the item that was clicked, so an open submenu on either screen does not throw it off. island.js saves it.
	 */
	static function menu_keep() {
		echo "<script>(function(){try{var b=document.body,m=document.getElementById('adminmenu');"
			. "if(!m||!b.classList.contains('ce-menuscroll')||!matchMedia('(min-width:783px)').matches)return;"
			. "var s=JSON.parse(sessionStorage.getItem('ce-menu')||'null'),c=m.querySelector('li.menu-top.current,li.menu-top.wp-has-current-submenu');"
			. "function top(e){return e.getBoundingClientRect().top-m.getBoundingClientRect().top}"
			. "if(s&&s.p===location.host){m.scrollTop=s.y;var a=s.id&&document.getElementById(s.id);if(a&&m.contains(a))m.scrollTop+=top(a)-s.off}"
			. "if(c){var t=top(c);if(t<0||t+Math.min(c.offsetHeight,80)>m.clientHeight)m.scrollTop+=t-m.clientHeight/3}"
			. "}catch(e){}})()</script>";
	}

	static function account() {
		$u = wp_get_current_user();
		if ( ! $u->exists() ) {
			return;
		}
		$roles = wp_roles()->role_names;
		$role  = $u->roles ? translate_user_role( $roles[ reset( $u->roles ) ] ?? ucfirst( reset( $u->roles ) ) ) : '';
		$av    = get_avatar_url( $u->ID, [ 'size' => 72 ] );
		echo '<div class="ce-me" id="ce-me">' . self::account_menu( 'ce-me-menu' ); // phpcs:ignore
		echo '<button type="button" class="ce-me__btn" data-ce-me-trigger="up" aria-controls="ce-me-menu" aria-haspopup="menu" aria-expanded="false" aria-label="' . esc_attr( 'Account: ' . ( $u->display_name ?: $u->user_login ) ) . '"><img src="' . esc_url( $av ) . '" alt=""><span class="ce-me__txt"><b>' . esc_html( $u->display_name ?: $u->user_login ) . '</b><small>' . esc_html( $role ) . '</small></span>' . CE::icon( 'chevrons-up-down', 'ce-me__chev' ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- icon markup from this plugin
		echo '</div>';
	}

	/** Load on both dashboard tabs so their existing navigation can initialize or reset the preview. */
	static function preview_assets() {
		if ( ! self::preview_screen() ) {
			return;
		}
		self::dark_assets();
		wp_enqueue_style( 'ce-preview', CE::asset( 'css/preview.css' ), [ 'ce-admin' ], CE_VERSION );
		wp_enqueue_script( 'ce-preview', CE::asset( 'js/preview.js' ), [ 'ce-admin', 'ce-island' ], CE_VERSION, true );
		$o = self::o();
		wp_localize_script( 'ce-preview', 'CE_UI_PREVIEW', array_intersect_key( $o, array_flip( [ 'sidebar', 'menu_scroll', 'dark' ] ) ) );
	}

	/* ------------------------------------------------------------ settings screens */

	static function screen() {
		global $pagenow;
		return ( self::o()['settings'] && isset( self::TABS[ $pagenow ] ) && empty( $_GET['page'] ) ) ? $pagenow : ''; // phpcs:ignore
	}

	/**
	 * A redesigned list screen, when its switch is on: returns the post type (post, page, product)
	 * or the screen key (plugins, users), or ''.
	 */
	static function list_screen() {
		global $pagenow, $typenow;
		if ( ! empty( $_GET['page'] ) || is_network_admin() ) { // phpcs:ignore
			return '';
		}
		$o = self::o();
		if ( 'edit.php' === $pagenow && isset( self::LISTS[ $typenow ] ) ) {
			return ! empty( $o[ self::LISTS[ $typenow ][0] ] ) ? $typenow : '';
		}
		if ( isset( self::CORE_LISTS[ $pagenow ] ) ) {
			$l = self::CORE_LISTS[ $pagenow ];
			return ! empty( $o[ $l[1] ] ) ? $l[0] : '';
		}
		return '';
	}

	static function list_intro( $key ) {
		if ( isset( self::LISTS[ $key ] ) ) {
			return self::LISTS[ $key ][1];
		}
		foreach ( self::CORE_LISTS as $l ) {
			if ( $l[0] === $key ) {
				return $l[2];
			}
		}
		return '';
	}

	/** Profile, Edit User or Add User, when the Users switch is on: returns the file or ''. */
	static function user_screen() {
		global $pagenow;
		return ( ! empty( self::o()['users'] ) && isset( self::USER_FORMS[ $pagenow ] ) && empty( $_GET['page'] ) && ! is_network_admin() ) ? $pagenow : ''; // phpcs:ignore
	}

	/** Tabs across the user screens, for people who can see the Users list. */
	static function user_tabs( $s ) {
		if ( ! current_user_can( 'list_users' ) ) {
			return [];
		}
		$on   = 'user-edit.php' === $s ? 'users.php' : $s;
		$tabs = [ [ 'url' => admin_url( 'users.php' ), 'label' => 'All users', 'on' => 'users.php' === $on ] ];
		if ( current_user_can( 'create_users' ) || current_user_can( 'promote_users' ) ) {
			$tabs[] = [ 'url' => admin_url( 'user-new.php' ), 'label' => 'Add user', 'on' => 'user-new.php' === $on ];
		}
		$tabs[] = [ 'url' => admin_url( 'profile.php' ), 'label' => 'Your profile', 'on' => 'profile.php' === $on ];
		return $tabs;
	}

	/**
	 * The first item of a sub-menu repeats its parent, so WordPress gives it a bare name ("General", "Installed
	 * Plugins"). Shown in a flyout beside other items, it needs to say what it is.
	 */
	static function clear_names() {
		global $submenu;
		$names = [
			'plugins.php'         => [ 'plugins.php', 'All Plugins' ],
			'options-general.php' => [ 'options-general.php', 'General Settings' ],
			'upload.php'          => [ 'upload.php', 'Media Library' ],
		];
		foreach ( $names as $parent => $n ) {
			foreach ( (array) ( $submenu[ $parent ] ?? [] ) as $k => $it ) {
				if ( ( $it[2] ?? '' ) === $n[0] ) {
					// Only the words change: a count badge after them (Installed Plugins 2) stays.
					$submenu[ $parent ][ $k ][0] = preg_match( '/^[^<]*(<.*)$/s', (string) $it[0], $m ) ? $n[1] . ' ' . $m[1] : $n[1]; // phpcs:ignore
				}
			}
		}
	}

	/** With tabs on every settings screen, the Settings menu only needs General (plus Core Essentials and other plugins). */
	static function trim_settings_menu() {
		global $submenu;
		if ( ! self::o()['settings'] || empty( $submenu['options-general.php'] ) ) {
			return;
		}
		foreach ( $submenu['options-general.php'] as $k => $it ) {
			if ( isset( self::TABS[ $it[2] ] ) && 'options-general.php' !== $it[2] ) {
				$submenu['options-general.php'][ $k ][4] = trim( ( $it[4] ?? '' ) . ' ce-hide' ); // phpcs:ignore
			}
		}
	}

	/** Keep "General" highlighted while on any settings tab. */
	static function submenu_file( $file, $parent ) {
		return ( 'options-general.php' === $parent && self::screen() ) ? 'options-general.php' : $file;
	}

	/** Dark mode for this person: their own choice from the toolbar or account menu, otherwise the site default. */
	static function dark_mode() {
		$u = get_user_meta( get_current_user_id(), 'ce_dark', true );
		return in_array( $u, [ 'off', 'auto', 'on' ], true ) ? $u : self::o()['dark'];
	}

	static function ajax_dark_pref() {
		check_ajax_referer( 'ce_tb', 'nonce' );
		$v = sanitize_key( $_POST['mode'] ?? '' ); // phpcs:ignore
		if ( ! in_array( $v, [ 'off', 'auto', 'on' ], true ) ) {
			wp_send_json_error();
		}
		update_user_meta( get_current_user_id(), 'ce_dark', $v );
		wp_send_json_success( [ 'mode' => $v ] );
	}

	/** The classic editor's writing area lives in its own frame; darken it with the rest of the screen, and follow switches. */
	static function tinymce_dark( $init ) {
		if ( ! is_admin() || ! empty( $init['init_instance_callback'] ) ) {
			return $init;
		}
		$init['init_instance_callback'] = 'function(ed){var f=function(){var b=ed.getBody&&ed.getBody();if(!b)return;var d=document.documentElement.classList.contains("ce-dark");b.style.background=d?"#1f1f22":"";b.style.color=d?"#e8e8ea":"";var s=ed.getDoc().getElementById("ce-mce-dark");if(d&&!s){s=ed.getDoc().createElement("style");s.id="ce-mce-dark";s.textContent="a{color:#9db4ff}code,pre{background:#2c2d32;color:#e8e8ea}";ed.getDoc().head.appendChild(s)}else if(!d&&s){s.remove()}};f();document.addEventListener("ce:dark",function(){setTimeout(f,0)});}';
		return $init;
	}

	static function dark_ok() {
		$sc = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return ! ( $sc && method_exists( $sc, 'is_block_editor' ) && $sc->is_block_editor() ); // the block editor has its own look
	}

	static function dark_assets() {
		if ( self::dark_ok() && ! wp_style_is( 'ce-dark' ) ) {
			wp_enqueue_style( 'ce-dark', CE::asset( 'css/dark.css' ), [], CE_VERSION );
		}
	}

	/**
	 * Runs before the page paints, so there is no white flash. Also the one place dark mode is switched from anywhere
	 * (toolbar, account menu, previews): CECoreUI.dark.set( mode, save ) loads the stylesheet on demand, so a screen
	 * opened in light mode turns fully dark the moment someone switches, without a reload.
	 */
	static function dark_head() {
		if ( ! self::dark_ok() ) {
			return;
		}
		$cfg = [
			'mode'  => self::dark_mode(),
			'css'   => CE::asset( 'css/dark.css' ) . '?ver=' . CE_VERSION,
			'ajax'  => admin_url( 'admin-ajax.php' ),
			'nonce' => wp_create_nonce( 'ce_tb' ),
		];
		echo '<script id="ce-dark-boot">(function(c){var d=document.documentElement,q=window.matchMedia&&matchMedia("(prefers-color-scheme: dark)"),L={off:"Light",auto:"Auto",on:"Dark"},M=["off","auto","on"];'
			. 'function css(){if(c.mode!=="off"&&!document.getElementById("ce-dark-css")&&!document.querySelector("link[href*=\"/css/dark\"]")){var l=document.createElement("link");l.rel="stylesheet";l.id="ce-dark-css";l.href=c.css;(document.head||d).appendChild(l)}}'
			. 'function paint(){d.classList.toggle("ce-dark",c.mode==="on"||(c.mode==="auto"&&!!(q&&q.matches)))}'
			. 'function set(m,save){if(M.indexOf(m)<0)return;c.mode=m;css();paint();[].forEach.call(document.querySelectorAll("[data-ce-theme-label]"),function(s){s.textContent=L[m]});'
			. 'if(save){var f=new FormData();f.append("action","ce_dark_pref");f.append("nonce",c.nonce);f.append("mode",m);fetch(c.ajax,{method:"POST",body:f,credentials:"same-origin"})}'
			. 'document.dispatchEvent(new CustomEvent("ce:dark",{detail:m}))}'
			. 'window.CECoreUI=window.CECoreUI||{};window.CECoreUI.dark={get mode(){return c.mode},set:set,cycle:function(){set(M[(M.indexOf(c.mode)+1)%3],true);return c.mode},user:c.mode};'
			. 'window.CECoreUI.setDarkMode=function(m){c.mode=m;css();paint()};'
			. 'paint();if(q&&q.addEventListener)q.addEventListener("change",paint);'
			. 'document.addEventListener("ce:action",function(e){if(e.detail==="theme"&&!window.CE_TB)window.CECoreUI.dark.cycle()});'
			. '})(' . wp_json_encode( $cfg ) . ');</script>' . "\n"; // phpcs:ignore
	}

	static function body_class( $c ) {
		$list = self::list_screen();
		if ( $list ) {
			return $c . ' ce-coreui ce-coreui-list ce-coreui--' . $list;
		}
		if ( self::user_screen() ) {
			return $c . ' ce-coreui ce-coreui-user';
		}
		return self::screen() ? $c . ' ce-coreui' : $c;
	}

	static function settings_assets() {
		$s    = self::screen();
		$list = self::list_screen();
		$user = self::user_screen();
		if ( ! $s && ! $list && ! $user ) {
			return;
		}
		CE::base_assets();
		wp_enqueue_style( 'ce-coreui', CE::asset( 'css/coreui.css' ), [ 'ce-admin' ], CE_VERSION );
		wp_enqueue_script( 'ce-admin', CE::asset( 'js/admin.js' ), [ 'jquery' ], CE_VERSION, true );
		wp_localize_script( 'ce-admin', 'CE_ADMIN', [ 'ajax' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( 'ce_admin' ), 'page' => '' ] );
		wp_enqueue_script( 'ce-coreui', CE::asset( 'js/coreui.js' ), [], CE_VERSION, true );
		if ( $list ) {
			wp_localize_script( 'ce-coreui', 'CE_UI', [ 'mode' => 'list', 'list' => $list, 'intro' => self::list_intro( $list ), 'credit' => CE::credit() ] );
			return;
		}
		if ( $user ) {
			wp_localize_script( 'ce-coreui', 'CE_UI', [ 'mode' => 'user', 'tabs' => self::user_tabs( $user ), 'intro' => self::USER_FORMS[ $user ], 'credit' => CE::credit() ] );
			return;
		}
		$tabs = [];
		foreach ( self::TABS as $file => $label ) {
			$tabs[] = [ 'url' => admin_url( $file ), 'label' => $label, 'on' => $file === $s ];
		}
		wp_localize_script( 'ce-coreui', 'CE_UI', [
			'tabs'  => $tabs,
			'intro' => self::INTRO[ $s ],
			'logo'  => CE::logo( 26 ),
			'ver'   => 'Essentials UI+',
			'only'  => ! isset( self::SCREENS[ $s ] ),
			'credit' => CE::credit(),
		] );
	}

	/* ------------------------------------------------------------------ sidebar */

	/** Add one labeled separator per section. Unused ones are removed again in menu_order(). */
	static function separators() {
		global $menu;
		if ( ! self::o()['menu_groups'] ) {
			return;
		}
		foreach ( array_keys( self::GROUPS ) as $g ) {
			$menu[] = [ '', 'read', 'ce-sep-' . $g, '', 'wp-menu-separator ce-sep ce-sep--' . $g ]; // phpcs:ignore
		}
	}

	static function group_of( $slug, $title ) {
		if ( isset( self::CORE[ $slug ] ) ) {
			return self::CORE[ $slug ][0];
		}
		$hay = strtolower( $slug . ' ' . $title );
		if ( preg_match( '/woocommerce|wc-admin|post_type=(product|shop_|download)|\bshop\b|\bstore\b|easy-digital|surecart|checkout/', $hay ) ) {
			return 'store';
		}
		if ( 0 === strpos( $slug, 'edit.php' ) ) {
			return 'content';
		}
		// Other security plugins join Core's Security section.
		if ( preg_match( '/wordfence|sucuri|ithemes-security|better-wp-security|solid-?security|itsec|all-in-one-wp-security|aiowps|wp-defender|defender|malcare|shield-?security|icwp-wpsf|two-factor|2fa|wp-2fa|limit-login|loginizer|wps-hide-login|hide-my-wp|ninjafirewall|jetpack-protect|\bfirewall\b|\bsecurity\b/', $hay ) ) {
			return 'security';
		}
		if ( preg_match( '/\bseo\b|yoast|rank-?math|aioseo|analytic|insight|site-kit|cache|rocket|litespeed|marketing|newsletter|mailchimp|mailpoet|popup|optin/', $hay ) ) {
			return 'grow';
		}
		return 'extensions';
	}

	static function icon_for( $item ) {
		$slug = $item[2];
		if ( isset( self::CORE[ $slug ] ) ) {
			return [ self::CORE[ $slug ][1], 'Built in' ];
		}
		if ( ! self::o()['third_party'] ) {
			return [ '', '' ];
		}
		$ico     = isset( $item[6] ) ? (string) $item[6] : '';
		$generic = in_array( $ico, [ 'dashicons-admin-generic', 'dashicons-admin-settings', 'dashicons-admin-plugins', 'dashicons-admin-tools', 'dashicons-admin-post', 'dashicons-admin-page', 'dashicons-admin-site' ], true );
		if ( ! $generic && 0 === strpos( $ico, 'dashicons-' ) && isset( self::DASH[ $ico ] ) ) {
			return [ self::DASH[ $ico ], 'Matched its Dashicon' ];
		}
		$hay = strtolower( $slug . ' ' . wp_strip_all_tags( preg_replace( '#<span.*?</span>#s', '', $item[0] ) ) );
		if ( preg_match( '/post_type=([a-z0-9_-]+)/', $slug, $m ) && ( $pt = get_post_type_object( $m[1] ) ) && ! empty( $pt->menu_icon ) && isset( self::DASH[ $pt->menu_icon ] ) ) { // phpcs:ignore
			return [ self::DASH[ $pt->menu_icon ], 'Matched its Dashicon' ];
		}
		foreach ( self::WORDS as $re => $icon ) {
			if ( preg_match( '/' . $re . '/', $hay ) ) {
				return [ $icon, 'Matched its name' ];
			}
		}
		if ( $generic && isset( self::DASH[ $ico ] ) ) {
			return [ self::DASH[ $ico ], 'Matched its Dashicon' ];
		}
		return [ '', '' ];
	}

	/** Runs once per admin request after every plugin has registered its menu, so it sees everything. */
	static function menu_order( $order ) {
		global $menu;
		$o      = self::o();
		$groups = array_fill_keys( array_merge( [ 'top' ], array_keys( self::GROUPS ) ), [] );
		foreach ( $menu as $k => $item ) {
			if ( empty( $item[2] ) || false !== strpos( (string) ( $item[4] ?? '' ), 'wp-menu-separator' ) ) {
				continue;
			}
			$title = trim( wp_strip_all_tags( preg_replace( '#<span.*?</span>#s', '', (string) $item[0] ) ) );
			$g     = self::group_of( $item[2], $title );
			$icon  = [ '', '' ];
			if ( $o['menu_icons'] ) {
				$icon = self::icon_for( $item );
				if ( $icon[0] ) {
					$menu[ $k ][4] = trim( ( $item[4] ?? '' ) . ' ce-lu ce-lu--' . $icon[0] ); // phpcs:ignore
				}
			}
			self::$found[ $item[2] ] = [ $title, $icon[0], $icon[1], $g ];
		}
		if ( ! $o['menu_groups'] ) {
			return $order;
		}
		foreach ( $order as $i => $slug ) {
			if ( isset( self::$found[ $slug ] ) ) {
				$groups[ self::$found[ $slug ][3] ][] = [ self::RANK[ $slug ] ?? 100, $i, $slug ];
			}
		}
		foreach ( $groups as $g => $list ) {
			usort( $list, function ( $a, $b ) {
				return $a[0] <=> $b[0] ?: $a[1] <=> $b[1];
			} );
			$groups[ $g ] = array_column( $list, 2 );
		}
		$out  = $groups['top'];
		$keep = [];
		foreach ( array_keys( self::GROUPS ) as $g ) {
			if ( $groups[ $g ] ) {
				$keep[] = 'ce-sep-' . $g;
				$out    = array_merge( $out, [ 'ce-sep-' . $g ], $groups[ $g ] );
			}
		}
		foreach ( $menu as $k => $item ) {
			if ( false !== strpos( (string) ( $item[4] ?? '' ), 'wp-menu-separator' ) && ! in_array( $item[2], $keep, true ) ) {
				unset( $menu[ $k ] ); // phpcs:ignore
			}
		}
		return $out;
	}

	static function mask( $name ) {
		static $map = null;
		if ( null === $map ) {
			$map = include CE_DIR . 'includes/icons.php';
		}
		if ( ! isset( $map[ $name ] ) ) {
			return '';
		}
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="#000" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">' . $map[ $name ] . '</svg>';
		return 'url("data:image/svg+xml,' . rawurlencode( $svg ) . '")';
	}

	static function menu_css() {
		$o    = self::o();
		$used = $o['menu_icons'] ? array_values( array_unique( array_filter( wp_list_pluck( self::$found, 1 ) ) ) ) : [];
		sort( $used );
		// The same icons and switches give the same CSS: build it once, not on every admin request.
		$key = 'ce_menu_css_' . md5( CE_VERSION . '|' . (int) $o['menu_icons'] . (int) $o['menu_groups'] . '|' . implode( ',', $used ) );
		$css = get_transient( $key );
		if ( false !== $css ) {
			echo '<style id="ce-coreui-menu">' . $css . '</style>'; // phpcs:ignore
			return;
		}
		$css = '';
		if ( $o['menu_icons'] ) {
			foreach ( $used as $name ) {
				$m = self::mask( $name );
				if ( $m ) {
					$css .= '#adminmenu li.ce-lu--' . $name . '{--ce-lu:' . $m . '}';
				}
			}
			// WordPress 7 centers menu icons with flexbox (and adds its own svg): sit the icon in the middle of the row, like the text.
			$css .= '#adminmenu li.ce-lu>a .wp-menu-image{background-image:none!important;display:flex!important;align-items:center;justify-content:center}#adminmenu li.ce-lu>a .wp-menu-image img,#adminmenu li.ce-lu>a .wp-menu-image svg{display:none!important}'
				. '#adminmenu li.ce-lu>a .wp-menu-image:before{content:""!important;display:block;flex:none;width:20px;height:20px;margin:0!important;padding:0!important;font-size:0;background-color:currentColor;-webkit-mask:var(--ce-lu) center/18px 18px no-repeat;mask:var(--ce-lu) center/18px 18px no-repeat}'
				. '#adminmenu li.ce-lu>a .wp-menu-image.svg:before{color:inherit}'
				// The WordPress mark is a solid disc: at the line icons' size it looks small and heavy beside them.
				. '#adminmenu li.ce-lu--wordpress>a .wp-menu-image:before{-webkit-mask-size:20px 20px;mask-size:20px 20px}';
		}
		if ( $o['menu_groups'] ) {
			foreach ( self::GROUPS as $g => $label ) {
				$css .= '#adminmenu li.ce-sep--' . $g . ':before{content:"' . esc_attr( strtoupper( $label ) ) . '"}';
			}
			$css .= '#adminmenu li.ce-sep{height:auto;margin:16px 0 4px;padding:0 12px;cursor:default;pointer-events:none}'
				. '#adminmenu li.ce-sep .separator{display:none}'
				. '#adminmenu li.ce-sep:before{display:block;font:600 10.5px/1.4 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;letter-spacing:.08em;color:var(--sb-lab,rgba(240,246,252,.55));white-space:nowrap;overflow:hidden;text-overflow:ellipsis}'
				. '.folded #adminmenu li.ce-sep{margin:10px 8px;padding:0;height:1px;background:var(--sb-rule,rgba(240,246,252,.14))}.folded #adminmenu li.ce-sep:before{display:none}'
				. '@media (max-width:960px){.auto-fold #adminmenu li.ce-sep{margin:10px 8px;padding:0;height:1px;background:var(--sb-rule,rgba(240,246,252,.14))}.auto-fold #adminmenu li.ce-sep:before{display:none}}'
				. '@media (max-width:782px){.auto-fold #adminmenu li.ce-sep{height:auto;margin:16px 0 4px;padding:0 12px;background:none}.auto-fold #adminmenu li.ce-sep:before{display:block}}';
		}
		set_transient( $key, $css, WEEK_IN_SECONDS );
		echo '<style id="ce-coreui-menu">' . $css . '</style>'; // phpcs:ignore
	}

	/* -------------------------------------------------------------- setup art */

	/** A random abstract artwork for the setup screen. Pool cached for 12 hours. */
	static function art() {
		$o   = self::o();
		$src = self::bg_source( $o );
		if ( 'none' === $src ) {
			return apply_filters( 'ce_setup_art', null );
		}
		if ( 'aic' === $src ) { // three museums, see CE_Art
			/** Filter the setup background: return [ url, fallback, title, artist, link, source ] or null for the gradient. */
			return apply_filters( 'ce_setup_art', CE_Art::pick() );
		}
		if ( 'unsplash' === $src ) {
			$key  = trim( (string) CE_Vault::open( $o['unsplash_key'], 'coreui.unsplash' ) );
			$pool = get_transient( 'ce_setup_art_unsplash' );
			if ( false === $pool ) {
				$got  = CE_Art::unsplash( $key, $o['unsplash_q'], $o['unsplash_app'] );
				$pool = is_wp_error( $got ) ? [] : $got;
				update_option( 'ce_unsplash_status', is_wp_error( $got ) ? [ 'ok' => 0, 'msg' => $got->get_error_message(), 'time' => time() ] : [ 'ok' => 1, 'n' => count( $got ), 'time' => time() ], false );
				// Unsplash allows 50 searches an hour on a new key: one every 3 hours is plenty.
				set_transient( 'ce_setup_art_unsplash', $pool, $pool ? 3 * HOUR_IN_SECONDS : 30 * MINUTE_IN_SECONDS );
			}
			$a = $pool ? $pool[ array_rand( $pool ) ] : null;
			if ( $a ) {
				CE_Art::track( $a, $key );
				unset( $a['download'] ); // the browser does not need it
			}
			/** Filter the setup background: return [ url, fallback, title, artist, link, source ] or null for the gradient. */
			return apply_filters( 'ce_setup_art', $a );
		}
		$key  = 'ce_setup_art_pexels_v2';
		$pool = get_transient( $key );
		if ( false === $pool ) {
			$pool = self::pexels( trim( (string) CE_Vault::open( $o['pexels_key'], 'coreui.pexels' ) ) );
			set_transient( $key, $pool, $pool ? 3 * HOUR_IN_SECONDS : 20 * MINUTE_IN_SECONDS );
		}
		/** Filter the setup background: return [ url, fallback, title, artist, link, source ] or null for the gradient. */
		return apply_filters( 'ce_setup_art', $pool ? $pool[ array_rand( $pool ) ] : null );
	}

	/** The background source in use: a source that needs a key falls back to the museums until it has one. */
	static function bg_source( $o = null ) {
		$o   = $o ?: self::o();
		$src = in_array( $o['bg_source'] ?? '', [ 'aic', 'pexels', 'unsplash', 'none' ], true ) ? $o['bg_source'] : 'aic';
		if ( ( 'pexels' === $src && ! trim( (string) $o['pexels_key'] ) ) || ( 'unsplash' === $src && ! trim( (string) ( $o['unsplash_key'] ?? '' ) ) ) ) {
			$src = 'aic';
		}
		return $src;
	}

	static function pexels( $key ) {
		$r = wp_remote_get( 'https://api.pexels.com/v1/search?' . http_build_query( [ 'query' => [ 'abstract art', 'abstract painting', 'fluid art', 'abstract texture', 'color gradient', 'landscape', 'mountains', 'ocean', 'forest', 'aerial nature', 'minimal architecture', 'clouds' ][ wp_rand( 0, 11 ) ], 'orientation' => 'landscape', 'size' => 'large', 'per_page' => 60, 'page' => wp_rand( 1, 10 ) ] ), [ 'timeout' => 8, 'headers' => [ 'Authorization' => $key ] ] );
		if ( is_wp_error( $r ) || 200 !== wp_remote_retrieve_response_code( $r ) ) {
			return [];
		}
		$data = json_decode( wp_remote_retrieve_body( $r ), true );
		$out  = [];
		foreach ( (array) ( $data['photos'] ?? [] ) as $p ) {
			if ( empty( $p['src']['original'] ) ) {
				continue;
			}
			$out[] = [
				'url'      => $p['src']['original'] . '?auto=compress&cs=tinysrgb&w=2400',
				'fallback' => $p['src']['large2x'] ?? '',
				'title'    => (string) ( $p['alt'] ?? '' ),
				'artist'   => (string) ( $p['photographer'] ?? '' ),
				'link'     => (string) ( $p['url'] ?? 'https://www.pexels.com' ),
				'source'   => 'Pexels',
			];
		}
		return $out;
	}

	/* -------------------------------------------------------------------- page */

	/** The Essentials UI+ tab of the Core Essentials dashboard. */
	static function body() {
		$o    = self::raw();
		$seg  = function ( $name, $val, $opts ) {
			$h = '<div class="ce-seg" role="radiogroup">';
			foreach ( $opts as $k => $l ) {
				$h .= '<label><input type="radio" name="ce[' . esc_attr( $name ) . ']" value="' . esc_attr( $k ) . '"' . checked( $val, $k, false ) . '><span>' . esc_html( $l ) . '</span></label>';
			}
			return $h . '</div>';
		};
		CE::form_start( 'coreui', '', 'ce-coreui-form' );
		CE::card_open( 'Live preview', 'Appearance updates here as you choose. Sidebar style and dark mode also update this screen. Select Save changes to keep your preferences.', 'ce-ui-preview' );
		echo '<div class="ce-preview-views" role="group" aria-label="Preview screen"><button type="button" data-ce-preview-view="settings" aria-pressed="true">Settings</button><button type="button" data-ce-preview-view="lists" aria-pressed="false">Posts &amp; Pages</button></div>';
		CE::setup_mock();
		echo '<p class="ce-help" role="status" data-ce-preview-status></p>';
		CE::card_close();
		CE::card_open( 'Appearance' );
		CE::row( 'Dark mode', $seg( 'dark', $o['dark'], [ 'off' => 'Off', 'auto' => 'Match system', 'on' => 'Always' ] ), 'The default for everyone. Each person can change it from the toolbar or their account menu.' );
		CE::card_close();
		CE::card_open( 'WordPress Core', 'The Essentials layout on WordPress’s own screens. Forms, bulk actions and plugin additions work as before.' );
		foreach ( self::CORE_SWITCHES as $k => $sw ) {
			if ( $sw[2] ) {
				continue;
			}
			CE::row( $sw[0], self::switch_for( $k, $o, 'Use the Essentials interface on ' . ( 'settings' === $k ? 'WordPress settings screens' : $sw[0] ) ), self::woo_note( $k, $sw[1] ) );
		}
		CE::card_close();

		CE::card_open( 'Beta features', 'New screens we are still polishing. They are off until you switch them on, and you can switch any of them off again here.' );
		CE::row( 'Beta settings', CE::sw( 'beta', ! empty( $o['beta'] ), 'Show beta features and their settings' ), 'Switching this off hides the settings below and turns every beta feature off. Your choices are kept for next time.', CE::badge( 'Beta', 'amber' ) );
		echo '<div data-when="beta=1">';
		foreach ( self::CORE_SWITCHES as $k => $sw ) {
			if ( ! $sw[2] ) {
				continue;
			}
			$label = in_array( $k, [ 'store', 'product_editor' ], true ) ? 'Use the ' . $sw[0] : 'Use the Essentials interface on ' . $sw[0];
			CE::row( $sw[0], self::switch_for( $k, $o, $label ), self::woo_note( $k, $sw[1] ), CE::badge( 'Beta', 'amber' ) );
		}
		echo '<div class="ce-notice ce-notice--warn" style="margin:6px 0 0"><strong>These are in beta.</strong> Plugins that add their own columns, notices, fields or product tabs should keep working, but some may look out of place. If a screen looks wrong, switch it off here.</div></div>';
		CE::card_close();

		CE::card_open( 'Dashboard and toolbar', 'Start every visit with what needs your attention, and keep the tools you use most one click away in the bar across the top.' );
		CE::row( 'Dashboard', CE::sw( 'dashboard', $o['dashboard'], 'Replace the widget board with a dashboard of what needs your attention, 30-day trends, drafts and quick draft' ), 'The classic dashboard stays available from a link at the bottom.' );
		echo '<div data-when="dashboard=1">';
		CE::row( 'Weather', CE::sw( 'weather', $o['weather'], 'Show the weather beside the date on the Dashboard' ), 'Forecasts from Open-Meteo, fetched by your server and kept for 30 minutes. No key needed. Select the weather on the Dashboard to use your device’s exact location.' );
		echo '<div data-when="weather=1">';
		CE::row( 'Location', CE::in( 'weather_loc', $o['weather_loc'], 'text', 'placeholder="For example: Portland, Oregon" autocomplete="off"' ), 'The weather follows each person’s device location when their browser already allows it. Otherwise it shows this place.' );
		CE::row( 'Locate by internet address', CE::sw( 'weather_ip', $o['weather_ip'], 'Find each person’s town from their internet address' ), 'Sends the IP address of whoever opens the Dashboard to ipwho.is (or ipapi.co) to look up their town, kept for a day. Off by default: an IP address is personal data, so only switch this on if your team agrees.' );
		CE::row( 'Temperature', $seg( 'weather_units', $o['weather_units'], [ 'auto' => 'Automatic', 'c' => '°C', 'f' => '°F' ] ), 'Automatic uses °F for US English and °C everywhere else.' );
		echo '</div></div>';
		CE::row( 'Toolbar', CE::sw( 'toolbar', $o['toolbar'], 'Toolbar with ⌘K search and commands, appearance and cache buttons' ), 'The menu bar at the top of every screen. Each person can rearrange its items from their account menu.' );
		CE::row( 'Account in the sidebar', CE::sw( 'account', $o['account'], 'Move your profile, appearance and log out to the foot of the sidebar' ) );
		CE::card_close();

		CE::card_open( 'Sidebar', 'Sorts the admin menu into labeled sections with consistent line icons. Items that can’t be matched keep their own icon.' );
		CE::row( 'Sidebar style', $seg( 'sidebar', $o['sidebar'], self::SIDEBARS ), 'Its color is up to each person: <a href="' . esc_url( admin_url( 'profile.php#color-picker' ) ) . '">pick yours in your profile</a>.' );
		echo '<div data-when="sidebar=classic">';
		CE::row( 'Scroll on its own', CE::sw( 'menu_scroll', $o['menu_scroll'], 'Keep the classic sidebar in view and scroll it without scrolling the page' ) );
		echo '</div>';
		CE::row( 'Remember scroll position', CE::sw( 'menu_keep', $o['menu_keep'], 'Keep the sidebar where it was when you open another screen' ), 'Works when the sidebar scrolls on its own: the Island and Attached styles, or Classic with Scroll on its own.' );
		CE::row( 'Sections', CE::sw( 'menu_groups', $o['menu_groups'], 'Group the sidebar into Content, Store, Growth, Extensions, Site, Security and System' ) );
		CE::row( 'Lucide icons', CE::sw( 'menu_icons', $o['menu_icons'], 'Use Lucide icons for WordPress menu items' ) );
		CE::row( 'Other plugins', CE::sw( 'third_party', $o['third_party'], 'Find a matching Lucide icon for other plugins too' ) );
		CE::card_close();

		CE::card_open( 'Background art', 'The image shown behind the setup assistant and sign-in page. It changes on each visit.' );
		CE::row( 'Source', CE::sel( 'bg_source', $o['bg_source'], [ 'aic' => 'Museum paintings from Chicago, The Met and Cleveland (free, no key)', 'unsplash' => 'Unsplash photos (needs a free Access Key)', 'pexels' => 'Pexels (abstract photography, needs a free API key)', 'none' => 'No image, gradient only' ] ) );
		echo '<div data-when="bg_source=unsplash">';
		CE::row( 'Unsplash Access Key', CE::in( 'unsplash_key', '', 'password', 'autocomplete="off" placeholder="' . ( $o['unsplash_key'] ? '••••••••  (saved, leave blank to keep)' : 'Access Key from your Unsplash application' ) . '"' ), 'Create a free application at <a href="https://unsplash.com/oauth/applications" target="_blank" rel="noopener">unsplash.com/oauth/applications</a> and paste its Access Key (not the Secret key). Searches run on your server, so visitors never see the key.' );
		CE::row( 'Search for', CE::in( 'unsplash_q', $o['unsplash_q'], 'text', 'placeholder="For example: mountains, coast, forest" autocomplete="off"' ), 'Words separated by commas; each refresh picks one. Leave blank for a mix of landscapes, sea, sky and soft abstract textures. Only wide photos are used.' );
		CE::row( 'Application name', CE::in( 'unsplash_app', $o['unsplash_app'], 'text', 'placeholder="' . esc_attr( CE_Art::unsplash_app() ) . '" autocomplete="off"' ), 'The name of your application on Unsplash. It is added to the links back to Unsplash, as their guidelines ask.' );
		if ( 'unsplash' === $o['bg_source'] && $o['unsplash_key'] ) {
			$st = get_option( 'ce_unsplash_status' );
			if ( is_array( $st ) && ! empty( $st['time'] ) ) {
				$when = human_time_diff( (int) $st['time'] ) . ' ago';
				echo ! empty( $st['ok'] )
					? '<div class="ce-notice" style="margin:6px 0 0"><strong>Connected.</strong> ' . esc_html( sprintf( '%d photos fetched %s.', (int) $st['n'], $when ) ) . '</div>'
					: '<div class="ce-notice ce-notice--warn" style="margin:6px 0 0"><strong>Unsplash isn’t working yet.</strong> ' . esc_html( $st['msg'] ) . ' The museum paintings are shown until it works.</div>';
			}
		}
		echo '<p class="ce-help">Unsplash asks for its photos to be shown from its own servers, so with Unsplash each visitor’s browser loads the background from images.unsplash.com. Every photo is credited to its photographer with links to Unsplash, as Unsplash requires.</p>';
		echo '</div>';
		echo '<div data-when="bg_source=pexels">';
		CE::row( 'Pexels API key', CE::in( 'pexels_key', '', 'password', 'autocomplete="off" placeholder="' . ( $o['pexels_key'] ? '••••••••  (saved, leave blank to keep)' : 'Only needed for Pexels' ) . '"' ), 'Get one free at <a href="https://www.pexels.com/api/" target="_blank" rel="noopener">pexels.com/api</a>. Requests are made from your server, so the key is never shown to visitors.' );
		echo '</div>';
		CE::card_close();
		CE::form_end();

		if ( self::$found ) {
			$groups = [ 'top' => 'Top' ] + self::GROUPS;
			CE::card_open( 'Your sidebar now', 'Every menu item for your account, the section it was sorted into and the icon it was given.' );
			echo '<div class="ce-scroll" role="region" aria-label="Menu icons" tabindex="0"><table class="ce-table ce-lu-table"><thead><tr><th>Menu item</th><th>Section</th><th>Icon</th><th>How it was chosen</th></tr></thead><tbody>';
			foreach ( self::$found as $slug => $f ) {
				echo '<tr><td class="ce-strong">' . esc_html( $f[0] ?: $slug ) . '</td><td>' . esc_html( $o['menu_groups'] ? $groups[ $f[3] ] : '—' ) . '</td><td>' . ( $f[1] ? CE::icon( $f[1] ) . ' <code>' . esc_html( $f[1] ) . '</code>' : '<span class="ce-muted">Keeps its own</span>' ) . '</td><td class="ce-muted">' . esc_html( $f[2] ?: '—' ) . '</td></tr>'; // phpcs:ignore
			}
			echo '</tbody></table></div>';
			CE::card_close();
		}
	}

	/** A WooCommerce switch without WooCommerce: shown off and locked, and the saved choice is kept for when it returns. */
	static function switch_for( $k, $o, $label ) {
		if ( in_array( $k, self::WOO_KEYS, true ) && ! self::woo() ) {
			$h = CE::sw( $k, false, $label );
			$h = preg_replace( '/<input type="hidden"[^>]*>/', '', $h );
			return str_replace( [ 'type="checkbox"', 'class="ce-switch-wrap"' ], [ 'type="checkbox" disabled aria-disabled="true"', 'class="ce-switch-wrap is-off"' ], $h );
		}
		return CE::sw( $k, ! empty( $o[ $k ] ), $label );
	}

	static function woo_note( $k, $desc ) {
		$desc = trim( str_replace( 'Needs WooCommerce.', '', $desc ) );
		if ( ! in_array( $k, self::WOO_KEYS, true ) ) {
			return $desc;
		}
		return $desc . ( self::woo() ? ' Needs WooCommerce.' : ' <strong>Off: WooCommerce isn’t active.</strong> Activate WooCommerce to use it.' );
	}

	static function save( $d, $tab ) {
		$o    = self::raw();
		$beta = CE::b( $d['beta'] ?? 0 );
		$plain = array_diff( array_keys( self::CORE_SWITCHES ), self::beta_keys() );
		$keep  = self::woo() ? [] : self::WOO_KEYS; // locked while WooCommerce is off: keep the saved choice
		foreach ( array_merge( [ 'menu_scroll', 'menu_keep', 'menu_groups', 'menu_icons', 'third_party', 'dashboard', 'weather', 'weather_ip', 'toolbar', 'account' ], $plain ) as $k ) {
			if ( ! in_array( $k, $keep, true ) ) {
				$o[ $k ] = CE::b( $d[ $k ] ?? 0 );
			}
		}
		if ( $beta ) { // hidden beta switches keep their saved values while beta is off
			foreach ( array_diff( self::beta_keys(), $keep ) as $k ) {
				$o[ $k ] = CE::b( $d[ $k ] ?? 0 );
			}
		}
		$o['beta'] = $beta;
		$loc = mb_substr( sanitize_text_field( (string) ( $d['weather_loc'] ?? '' ) ), 0, 120 );
		if ( $loc !== (string) $o['weather_loc'] ) {
			delete_transient( 'ce_wx_place' ); // a new place: look it up again
		}
		$o['weather_loc']   = $loc;
		$o['weather_units'] = in_array( $d['weather_units'] ?? '', [ 'auto', 'c', 'f' ], true ) ? $d['weather_units'] : 'auto';
		$o['sidebar'] = isset( self::SIDEBARS[ $d['sidebar'] ?? '' ] ) ? $d['sidebar'] : 'island';
		unset( $o['island'] );
		$o['dark']       = in_array( $d['dark'] ?? '', [ 'off', 'auto', 'on' ], true ) ? $d['dark'] : 'off';
		$was             = self::bg_source( $o );
		$was_key         = (string) ( $o['unsplash_key'] ?? '' );
		$was_q           = (string) ( $o['unsplash_q'] ?? '' );
		$o['bg_source']  = in_array( $d['bg_source'] ?? '', [ 'aic', 'pexels', 'unsplash', 'none' ], true ) ? $d['bg_source'] : 'aic';
		if ( isset( $d['unsplash_key'] ) && '' !== trim( $d['unsplash_key'] ) ) {
			$o['unsplash_key'] = CE_Vault::seal( preg_replace( '/[^A-Za-z0-9_\-]/', '', $d['unsplash_key'] ), 'coreui.unsplash' );
		}
		$o['unsplash_q']   = sanitize_text_field( (string) ( $d['unsplash_q'] ?? $o['unsplash_q'] ?? '' ) );
		$o['unsplash_app'] = sanitize_text_field( (string) ( $d['unsplash_app'] ?? $o['unsplash_app'] ?? '' ) );
		if ( isset( $d['pexels_key'] ) && '' !== trim( $d['pexels_key'] ) ) {
			$o['pexels_key'] = CE_Vault::seal( sanitize_text_field( $d['pexels_key'] ), 'coreui.pexels' ); // a blank field keeps the saved key, which is never printed
		}
		foreach ( [ 'aic', 'pexels', 'aic_v2', 'pexels_v2', 'unsplash' ] as $t ) {
			delete_transient( 'ce_setup_art_' . $t );
		}
		if ( self::bg_source( $o ) !== $was || (string) ( $o['unsplash_key'] ?? '' ) !== $was_key || $o['unsplash_q'] !== $was_q ) {
			delete_option( 'ce_unsplash_status' );
			do_action( 'ce_art_source_changed' ); // the sign-in page drops the backgrounds it saved from the old source
		}
		update_option( 'ce_coreui', $o );
		self::$o = null;
		if ( 'unsplash' === self::bg_source( $o ) && ! get_option( 'ce_unsplash_status' ) ) {
			self::art(); // try the key now, so the settings screen can say whether it works
		}
		return 'saved';
	}
}
