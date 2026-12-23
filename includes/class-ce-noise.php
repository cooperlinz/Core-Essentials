<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Noise Remover: keeps other plugins' advertising out of the admin.
 *
 * - Notices that sell (sales, discounts, "upgrade to Pro", trials) and, optionally, review requests are tucked away.
 *   A small "hidden" chip on the screen brings them back with one click, so nothing useful is ever lost.
 * - "Upgrade" and "Go Pro" links in the sidebar and on the Plugins screen are removed.
 * - Deactivating a plugin skips its "why are you leaving?" survey and deactivates right away.
 *
 * Nothing is deleted or blocked on the server: notices are only hidden in the browser, and every plugin keeps working.
 */
class CE_Noise {

	static function defaults() {
		return [ 'notices' => 1, 'reviews' => 1, 'menus' => 1, 'surveys' => 1, 'woo' => 1, 'chip' => 1, 'keep' => '' ];
	}

	static function o() {
		return CE::opt( 'noise', self::defaults() );
	}

	/** Menu and action-link titles that only sell. */
	const UPSELL_TITLE = '/^\s*(?:[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}★⭐🔥]\s*)*(?:upgrade(?:\s+(?:to\s+)?(?:pro|premium|now|plan))?|go\s+pro|get\s+pro|get\s+premium|go\s+premium|buy\s+(?:pro|premium|now)|try\s+(?:pro|premium)|pro\s+features|premium\s+features|pricing|unlock\s+(?:pro|premium|all\s+features)|get\s+(?:the\s+)?(?:pro|premium)\s+version|upgrade\s+for\s+more|black\s+friday.*|.*\b\d{1,2}\s?%\s*off\b.*)\s*(?:[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}★⭐🔥]\s*)*$/iu';

	/** Menu slugs and links that point at a checkout. */
	const UPSELL_URL = '#(?:[-_](?:pricing|upgrade|go-?pro|get-?pro|premium-?upgrade)(?:$|[&\#])|[?&]page=[^&]*(?:pricing|upgrade|go-?pro)\b|/(?:pricing|checkout|upgrade|go-pro|get-pro|buy|black-friday)(?:/|$|\?)|utm_(?:source|medium|campaign)=)#i';

	/** WooCommerce.com addresses that only feed suggestions, promotions and the marketplace. Licenses and updates are left alone. */
	const WOO_FEEDS = '#^https?://(?:www\.)?(?:woocommerce|woo)\.com/wp-json/(?:wccom-extensions/|wccom/(?:marketplace-suggestions|inbox-notifications|marketing-tab|marketing-knowledgebase|obw-free-extensions|payment-gateway-suggestions|shipping-partner-suggestions|promotions)/)#i';

	static function init() {
		$o = self::o();
		if ( $o['woo'] ) {
			add_action( 'plugins_loaded', [ __CLASS__, 'woo' ], 20 );
		}
		if ( $o['notices'] || $o['reviews'] || $o['surveys'] ) {
			add_action( 'admin_enqueue_scripts', [ __CLASS__, 'assets' ], 1 );
			add_action( 'all_admin_notices', [ __CLASS__, 'sweep' ], PHP_INT_MAX );
		}
		if ( $o['menus'] ) {
			add_action( 'admin_menu', [ __CLASS__, 'menus' ], PHP_INT_MAX - 20 );
			add_filter( 'plugin_action_links', [ __CLASS__, 'links' ], PHP_INT_MAX );
			add_filter( 'network_admin_plugin_action_links', [ __CLASS__, 'links' ], PHP_INT_MAX );
			add_filter( 'plugin_row_meta', [ __CLASS__, 'links' ], PHP_INT_MAX );
			add_action( 'load-plugins.php', [ __CLASS__, 'per_plugin' ] );
		}
	}

	/**
	 * WooCommerce marketplace: the Extensions store, "suggested extensions" panels, the WooPayments promotion,
	 * the "WooCommerce Marketplace" tab in Add Plugins, connect-your-store nags, and the calls to WooCommerce.com
	 * that fetch all of it. Uses WooCommerce's own switches where it has them, so nothing breaks.
	 */
	static function woo() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		add_filter( 'pre_option_woocommerce_show_marketplace_suggestions', function () {
			return 'no';
		} );
		add_filter( 'woocommerce_allow_marketplace_suggestions', '__return_false', 99 );
		add_filter( 'woocommerce_marketplace_menu_items', '__return_empty_array', 99 );
		add_filter( 'woocommerce_helper_suppress_admin_notices', '__return_true', 99 );
		add_filter( 'woocommerce_show_addons_page', '__return_false', 99 );
		add_filter( 'install_plugins_tabs', function ( $tabs ) {
			unset( $tabs['woo'] );
			return $tabs;
		}, 99 );
		add_action( 'install_plugins_pre_woo', function () {
			wp_safe_redirect( admin_url( 'plugin-install.php' ) );
			exit;
		}, 1 );
		add_action( 'admin_menu', function () {
			remove_submenu_page( 'woocommerce', 'wc-addons' );
			remove_submenu_page( 'woocommerce', 'wc-admin&path=/extensions' );
			remove_menu_page( 'wc-admin&path=/wc-pay-welcome-page' );
		}, PHP_INT_MAX );
		add_action( 'init', function () {
			remove_all_actions( 'woocommerce_update_marketplace_suggestions' );
		}, 20 );
		add_filter( 'pre_http_request', [ __CLASS__, 'woo_block' ], 10, 3 );
	}

	/** Answer WooCommerce's marketplace and suggestion fetches locally, without a call to WooCommerce.com. */
	static function woo_block( $pre, $args, $url ) {
		if ( false === $pre && is_string( $url ) && preg_match( self::WOO_FEEDS, $url ) ) {
			return new WP_Error( 'ce_noise_blocked', 'Blocked by Core Essentials Noise Remover (WooCommerce marketplace).' );
		}
		return $pre;
	}

	/** In the head, so notices are sorted the moment they are printed and never flash on screen. */
	static function assets() {
		$o = self::o();
		wp_enqueue_script( 'ce-noise', CE::asset( 'js/noise.js' ), [], CE_VERSION, false );
		$keep = array_values( array_filter( array_map( 'trim', preg_split( '/[\r\n,]+/', (string) $o['keep'] ) ) ) );
		wp_add_inline_script( 'ce-noise', 'window.CE_NOISE=' . wp_json_encode( [
			'notices' => (int) $o['notices'],
			'reviews' => (int) $o['reviews'],
			'surveys' => (int) $o['surveys'],
			'chip'    => (int) $o['chip'],
			'keep'    => $keep,
			'eye'     => CE::icon( 'eye-off' ),
		] ) . ';', 'before' );
	}

	/** Right after the last notice is printed: sort them before the browser paints. */
	static function sweep() {
		echo '<script>window.CENoise&&CENoise.scan();</script>';
	}

	static function is_upsell( $title, $url = '' ) {
		$t = trim( wp_strip_all_tags( html_entity_decode( (string) $title, ENT_QUOTES, 'UTF-8' ) ) );
		if ( '' !== $t && preg_match( self::UPSELL_TITLE, $t ) ) {
			return true;
		}
		// A link whose address is a checkout only counts when its words sell too, so "Settings" never goes.
		return '' !== $url && preg_match( self::UPSELL_URL, (string) $url ) && preg_match( '/\b(?:pro|premium|upgrade|pricing|buy|deal|sale|off|offer|unlock)\b/i', $t );
	}

	/** Sidebar: drop sub-menu items such as "Upgrade", "Go Pro" and "Pricing". Top-level items are left alone. */
	static function menus() {
		global $submenu;
		foreach ( (array) $submenu as $parent => $items ) {
			foreach ( (array) $items as $k => $it ) {
				$slug = (string) ( $it[2] ?? '' );
				if ( self::is_upsell( $it[0] ?? '', $slug ) || ( preg_match( self::UPSELL_URL, $slug ) && preg_match( '#^https?://#i', $slug ) ) ) {
					unset( $submenu[ $parent ][ $k ] ); // phpcs:ignore
				}
			}
		}
	}

	/** WordPress applies each plugin's own link filter after the general one, so listen there too. */
	static function per_plugin() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		foreach ( array_keys( get_plugins() ) as $file ) {
			add_filter( 'plugin_action_links_' . $file, [ __CLASS__, 'links' ], PHP_INT_MAX );
			add_filter( 'network_admin_plugin_action_links_' . $file, [ __CLASS__, 'links' ], PHP_INT_MAX );
		}
	}

	/** Plugins screen: drop "Go Pro" style action links and row links. */
	static function links( $links ) {
		if ( ! is_array( $links ) ) {
			return $links;
		}
		foreach ( $links as $k => $html ) {
			$href = preg_match( '/href=(["\'])(.*?)\1/i', (string) $html, $m ) ? $m[2] : '';
			if ( self::is_upsell( $html, $href ) ) {
				unset( $links[ $k ] );
			}
		}
		return $links;
	}

	/* ----------------------------------------------------------------- screen */

	static function page() {
		if ( ! CE::guard( 'noise', 'Noise Remover' ) ) {
			return;
		}
		$o = self::o();
		CE::head( 'Noise Remover', 'Keep sales pitches, upgrade nags and deactivation surveys out of your admin. Plugins keep working exactly as before.' );
		CE::form_start( 'noise' );
		CE::card_open( 'Notices', 'Hidden notices are only tucked away. A small chip at the top of the screen shows how many, and brings them back with one click.' );
		CE::row( 'Sales and upgrades', CE::sw( 'notices', $o['notices'], 'Hide notices that advertise sales, discounts, Pro and premium plans' ), 'Black Friday banners, “50% off”, “Upgrade to Pro”, free-trial offers. Errors and warnings that need your attention are always shown.' );
		CE::row( 'Review requests', CE::sw( 'reviews', $o['reviews'], 'Hide “Enjoying this plugin? Rate us 5 stars” requests' ) );
		CE::row( 'Hidden-notices chip', CE::sw( 'chip', $o['chip'], 'Show a small chip with the number hidden, to see them again' ), 'Off hides them completely.' );
		CE::row( 'Always show', CE::ta( 'keep', $o['keep'], 3, 'placeholder="e.g. WooCommerce, license"' ), 'Notices that mention any of these words or plugin names are never hidden. One per line.' );
		CE::card_close();
		CE::card_open( 'Menus and plugins' );
		CE::row( 'Upgrade links', CE::sw( 'menus', $o['menus'], 'Remove “Upgrade”, “Go Pro” and “Pricing” links from the sidebar and Plugins screen' ), 'Only links that sell are removed. Every plugin’s own settings stay.' );
		CE::row( 'WooCommerce marketplace', CE::sw( 'woo', $o['woo'], 'Remove the WooCommerce extension store, suggestions and promotions' ), 'Hides WooCommerce’s extension marketplace and promotions. Updates for purchased extensions continue to work.' . ( class_exists( 'WooCommerce' ) ? '' : ' <em>WooCommerce isn’t active.</em>' ) );
		CE::row( 'Deactivation surveys', CE::sw( 'surveys', $o['surveys'], 'Skip “Why are you deactivating?” surveys' ), 'Deactivate goes straight through, for one plugin or several at once.' );
		CE::card_close();
		CE::card_open( 'Recently hidden', 'The last notices tucked away while you used this browser.', 'ce-noise-log' );
		echo '<div class="ce-noise-log__list" data-ce-noise-log><p class="ce-muted">Nothing hidden yet.</p></div>';
		CE::card_close();
		CE::form_end();
		CE::foot();
	}

	static function save( $d, $tab ) {
		$o = self::o();
		foreach ( [ 'notices', 'reviews', 'menus', 'surveys', 'woo', 'chip' ] as $k ) {
			$o[ $k ] = CE::b( $d[ $k ] ?? 0 );
		}
		$o['keep'] = implode( "\n", array_slice( array_filter( array_map( 'sanitize_text_field', preg_split( '/[\r\n]+/', (string) ( $d['keep'] ?? '' ) ) ) ), 0, 50 ) );
		update_option( 'ce_noise', $o );
		return 'saved';
	}
}
