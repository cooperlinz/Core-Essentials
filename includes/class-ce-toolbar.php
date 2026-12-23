<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Essentials UI+ toolbar: WordPress's admin bar, adapted (never duplicated) in the admin and on the live site.
 *
 * - Items stay ordinary admin bar nodes, so core, theme and plugin actions keep their links, dropdowns and
 *   capability checks. Order and visibility are per person and applied with CSS, so the first paint is final.
 * - On the front end the bar is compact and icon-led: labels become tooltips and accessible names, your avatar
 *   sits at the far right and opens the same account popup as the admin sidebar, and anything that does not fit
 *   moves into a More menu.
 * - Plugin icons are kept as supplied (SVG, image, Dashicon or CSS icon). Only items with no icon at all get a
 *   fallback, chosen from their name, or a neutral puzzle piece; brand logos are never invented.
 * - Phones keep WordPress's own mobile bar.
 * Everything respects show_admin_bar and the person's "Show Toolbar" preference: if WordPress does not show
 * the bar, none of this loads.
 */
class CE_Toolbar {

	/** The tools Core Essentials knows by name: node id => [ label, lucide icon ]. Other nodes use their own text. */
	const ITEMS = [
		'site-name'       => [ 'Site', 'house' ],
		'new-content'     => [ 'New', 'plus' ],
		'ce-flex-1'       => [ 'Flexible space', '' ],
		'ce-search'       => [ 'Search and commands', 'search' ],
		'ce-flex-2'       => [ 'Flexible space', '' ],
		'updates'         => [ 'Updates', 'refresh-cw' ],
		'comments'        => [ 'Comments', 'message-square' ],
		'ce-entries'      => [ 'Form entries', 'inbox' ],
		'ce-purge'        => [ 'Clear cache', 'zap' ],
		'ce-duplicate'    => [ 'Duplicate', 'copy' ],
		'ce-dark'         => [ 'Appearance', 'sun-moon' ],
		'customize'       => [ 'Customize', 'palette' ],
		'edit'            => [ 'Edit', 'pencil' ],
		'command-palette' => [ 'WordPress commands', 'command' ],
	];

	/** Shown in Customize, off until someone switches it on: WordPress 6.9+'s own palette button (⌘K here covers it). */
	const DEFAULT_HIDDEN = [ 'command-palette' ];

	/** Node ids that are never part of the customisable toolbar. */
	const SKIP = [ 'menu-toggle', 'wp-logo', 'my-account', 'search', 'top-secondary', 'ce-me', 'ce-more' ];

	/** WordPress nodes whose icon comes from WordPress's own CSS, so their title has no icon markup. */
	const CORE_ICONS = [ 'site-name', 'new-content', 'updates', 'comments', 'customize', 'edit', 'view', 'archive', 'my-account', 'menu-toggle', 'search', 'wp-logo', 'command-palette', 'my-sites', 'site-editor', 'dashboard', 'appearance' ];

	static function init() {
		add_action( 'admin_bar_menu', [ __CLASS__, 'nodes' ], 999 );
		add_action( 'admin_bar_menu', [ __CLASS__, 'icons' ], PHP_INT_MAX - 5 );
		add_action( 'admin_head', [ __CLASS__, 'head' ] );
		add_action( 'admin_head', [ __CLASS__, 'remember_menu' ], 999 );
		add_action( 'wp_head', [ __CLASS__, 'head' ], 99 );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'assets' ] );
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'assets' ] );
		add_action( 'wp_footer', [ __CLASS__, 'front_account' ], 5 ); // before footer scripts (20), which wire it to the avatar
		add_action( 'admin_footer', [ __CLASS__, 'front_account' ] );
		add_action( 'wp_ajax_ce_tb_save', [ __CLASS__, 'ajax_save' ] );
	}

	/** True when this request shows the toolbar: WordPress decides (show_admin_bar, user preference, theme support). */
	static function showing() {
		return is_user_logged_in() && function_exists( 'is_admin_bar_showing' ) && is_admin_bar_showing();
	}

	static function prefs() {
		$p = get_user_meta( get_current_user_id(), 'ce_toolbar', true );
		$p = is_array( $p ) ? $p : [];
		return [
			'order'  => array_values( array_filter( (array) ( $p['order'] ?? [] ), 'is_string' ) ),
			'hidden' => array_values( array_filter( (array) ( $p['hidden'] ?? [] ), 'is_string' ) ),
		];
	}

	static function svg( $name ) {
		return self::derect( CE::icon( $name, 'ce-tb-i' ) );
	}

	/**
	 * WordPress's toolbar stylesheet resets every element inside #wpadminbar to width/height:auto, and in SVG 2
	 * those CSS properties override a <rect>'s own size, so rectangles in icons collapse to nothing.
	 * Icons used in the toolbar therefore draw rectangles as the equivalent path.
	 */
	static function derect( $svg ) {
		return preg_replace_callback( '/<rect\b([^>]*?)\/?>(?:<\/rect>)?/', function ( $m ) {
			$a = [];
			preg_match_all( '/([a-z]+)="([^"]*)"/', $m[1], $pairs, PREG_SET_ORDER );
			foreach ( $pairs as $p ) {
				$a[ $p[1] ] = (float) $p[2];
			}
			$x  = $a['x'] ?? 0;
			$y  = $a['y'] ?? 0;
			$w  = $a['width'] ?? 0;
			$h  = $a['height'] ?? 0;
			$rx = min( $a['rx'] ?? ( $a['ry'] ?? 0 ), $w / 2 );
			$ry = min( $a['ry'] ?? $rx, $h / 2 );
			if ( $rx <= 0 || $ry <= 0 ) {
				return '<path d="M' . $x . ' ' . $y . 'h' . $w . 'v' . $h . 'h' . -$w . 'z"/>';
			}
			$d = 'M' . ( $x + $rx ) . ' ' . $y . 'h' . ( $w - 2 * $rx ) . 'a' . $rx . ' ' . $ry . ' 0 0 1 ' . $rx . ' ' . $ry . 'v' . ( $h - 2 * $ry )
				. 'a' . $rx . ' ' . $ry . ' 0 0 1 ' . -$rx . ' ' . $ry . 'h' . -( $w - 2 * $rx ) . 'a' . $rx . ' ' . $ry . ' 0 0 1 ' . -$rx . ' ' . -$ry
				. 'v' . -( $h - 2 * $ry ) . 'a' . $rx . ' ' . $ry . ' 0 0 1 ' . $rx . ' ' . -$ry . 'z';
			return '<path d="' . $d . '"/>';
		}, $svg );
	}

	static function nodes( $bar ) {
		if ( ! is_user_logged_in() ) {
			return;
		}
		$front = ! is_admin();
		$bar->remove_node( 'wp-logo' );
		$bar->add_node( [ 'id' => 'ce-flex-1', 'title' => '<span class="screen-reader-text">Space</span>', 'meta' => [ 'class' => 'ce-tb-flex' ] ] );
		$bar->add_node( [
			'id'    => 'ce-search',
			'title' => '<span class="ce-tb-q">' . self::svg( 'search' ) . '<span class="ce-tb-q__t">Search or jump to…</span><kbd aria-hidden="true">&#8984;K</kbd></span>',
			'href'  => '#',
			'meta'  => [ 'title' => 'Search or jump to… Also runs commands (⌘K)' ],
		] );
		$bar->add_node( [ 'id' => 'ce-flex-2', 'title' => '<span class="screen-reader-text">Space</span>', 'meta' => [ 'class' => 'ce-tb-flex' ] ] );
		if ( CE::enabled( 'forms' ) && current_user_can( 'ce_entries' ) ) {
			$n = CE::unread();
			$bar->add_node( [
				'id'    => 'ce-entries',
				'title' => self::svg( 'inbox' ) . '<span class="ab-label">Entries</span>' . ( $n ? '<span class="ce-tb-n">' . $n . '</span>' : '' ),
				'href'  => CE::url( 'ce-entries', $n ? [ 'status' => 'unread' ] : [] ),
				/* translators: %d: a number */
				'meta'  => [ 'title' => $n ? sprintf( _n( '%d unread form entry', '%d unread form entries', $n, 'cooper-essentials' ), $n ) : 'Form entries' ],
			] );
			if ( current_user_can( 'ce_forms' ) && $bar->get_node( 'new-content' ) ) {
				$bar->add_node( [ 'parent' => 'new-content', 'id' => 'ce-new-form', 'title' => 'Form', 'href' => CE::url( 'ce-forms', [ 'action' => 'edit', 'id' => 0 ] ) ] );
			}
		}
		$dup = $bar->get_node( 'ce-duplicate' );
		if ( $dup && false === strpos( (string) $dup->title, '<svg' ) ) {
			$dup->title = self::svg( 'copy' ) . '<span class="ab-label">' . $dup->title . '</span>';
			$bar->add_node( (array) $dup );
		}
		$purge = $bar->get_node( 'ce-purge' );
		if ( $purge ) {
			$purge->title = self::svg( 'zap' ) . '<span class="ab-label">Clear cache</span>';
			$purge->meta  = [ 'title' => 'Clear the page cache' ];
			$bar->add_node( (array) $purge );
		}
		if ( ! $front ) {
			$bar->add_node( [
				'id'    => 'ce-dark',
				'title' => self::svg( 'sun' ) . self::svg( 'moon' ) . self::svg( 'sun-moon' ) . '<span class="ab-label">Appearance</span>',
				'href'  => '#',
				'meta'  => [ 'title' => 'Light, dark or match your system', 'class' => 'ce-tb-dark is-' . CE_CoreUI::dark_mode() ],
			] );
		}
		// The avatar, far right. The admin keeps your account in the sidebar unless that is switched off.
		if ( $front || ! CE_CoreUI::o()['account'] ) {
			$u = wp_get_current_user();
			$bar->add_node( [
				'parent' => 'top-secondary',
				'id'     => 'ce-me',
				'title'  => '<img src="' . esc_url( get_avatar_url( $u->ID, [ 'size' => 48 ] ) ) . '" alt="" width="22" height="22"><span class="ab-label">' . esc_html( $u->display_name ?: $u->user_login ) . '</span>',
				'href'   => admin_url( 'profile.php' ),
				'meta'   => [ 'title' => 'Your account', 'class' => 'ce-tb-me' ],
			] );
		}
	}

	/**
	 * Front end: every top-level item needs something to show once labels become tooltips.
	 * Items that bring their own icon (an <img>, <svg>, Dashicon or .ab-icon, or a WordPress node styled by CSS)
	 * are left exactly as they are. Only items with no icon at all get one, matched from their id and label
	 * (cache, SEO, forms, analytics…), or a neutral puzzle piece when nothing matches confidently.
	 */
	static function icons( $bar ) {
		if ( is_admin() || ! is_user_logged_in() ) {
			return;
		}
		foreach ( (array) $bar->get_nodes() as $node ) {
			if ( ! in_array( $node->parent, [ false, '', 'top-secondary' ], true ) || 0 === strpos( $node->id, 'ce-' ) || in_array( $node->id, self::CORE_ICONS, true ) || ! empty( $node->group ) ) {
				continue;
			}
			$title = (string) $node->title;
			if ( preg_match( '/<img|<svg|ab-icon|dashicons|<i\b|<picture/i', $title ) ) {
				continue; // its own icon, logo or Dashicon: keep its identity
			}
			$label = trim( wp_strip_all_tags( $title ) );
			if ( '' === $label ) {
				continue; // nothing to describe it with: leave it untouched rather than guess
			}
			$icon = 'puzzle';
			$hay  = strtolower( $node->id . ' ' . $label );
			foreach ( CE_CoreUI::WORDS as $re => $i ) {
				if ( preg_match( '/' . $re . '/', $hay ) ) {
					$icon = $i;
					break;
				}
			}
			$node->title = '<span class="ab-icon ce-tb-fb" aria-hidden="true">' . self::svg( $icon ) . '</span><span class="ab-label">' . $title . '</span>';
			$meta        = (array) $node->meta;
			if ( empty( $meta['title'] ) ) {
				$meta['title'] = $label;
			}
			$node->meta = $meta;
			$bar->add_node( (array) $node );
		}
	}

	/** Icons for WordPress's own nodes, the scheme accent, and this person's order. Printed in the head. */
	static function head() {
		if ( ! self::showing() ) {
			return;
		}
		$p = self::prefs();
		if ( ! $p['order'] && ! $p['hidden'] ) {
			$p['hidden'] = self::DEFAULT_HIDDEN;
		}
		$order = $p['order'] ?: array_keys( self::ITEMS );
		$css   = ( is_admin() ? '' : ':root{--ce-accent:' . esc_attr( CE::accent() ) . '}' ) . '#wpadminbar{';
		foreach ( [ 'house', 'plus', 'refresh-cw', 'message-square', 'palette', 'pencil', 'eye', 'command' ] as $i ) {
			$css .= '--tbi-' . $i . ':' . CE_CoreUI::mask( $i ) . ';';
		}
		$css .= '}@media (min-width:783px){';
		foreach ( array_values( $order ) as $i => $id ) {
			$css .= '#wpadminbar #wp-admin-bar-' . preg_replace( '/[^A-Za-z0-9_-]/', '', $id ) . '{order:' . ( $i + 1 ) . '}';
		}
		foreach ( $p['hidden'] as $id ) {
			$css .= '#wpadminbar #wp-admin-bar-' . preg_replace( '/[^A-Za-z0-9_-]/', '', $id ) . '{display:none}';
		}
		echo '<style id="ce-tb-order">' . $css . '}</style>' . "\n"; // phpcs:ignore
	}

	/**
	 * Remember this person's admin menu (labels and addresses only) so the command palette can jump
	 * anywhere from the live site too. Written only when the menu actually changes.
	 */
	static function remember_menu() {
		global $menu, $submenu;
		$clean = function ( $s ) {
			return trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( preg_replace( '#<span.*?</span>#s', '', (string) $s ) ) ) );
		};
		$url   = function ( $slug, $parent ) {
			if ( get_plugin_page_hook( $slug, $parent ) ) {
				return admin_url( add_query_arg( 'page', $slug, false !== strpos( $parent, '.php' ) ? $parent : 'admin.php' ) );
			}
			return admin_url( $slug );
		};
		$out = [];
		foreach ( (array) $menu as $m ) {
			if ( empty( $m[0] ) || empty( $m[2] ) || false !== strpos( (string) ( $m[4] ?? '' ), 'wp-menu-separator' ) ) {
				continue;
			}
			$name = $clean( $m[0] );
			$subs = $submenu[ $m[2] ] ?? [];
			if ( '' === $name ) {
				continue;
			}
			$first = $subs ? reset( $subs ) : null;
			$out[] = [ $name, $first ? $url( $first[2], $m[2] ) : $url( $m[2], 'admin.php' ) ];
			foreach ( $subs as $s ) {
				$t = $clean( $s[0] );
				if ( '' !== $t && $t !== $name && 'ce-setup' !== $s[2] ) {
					$out[] = [ $name . ' › ' . $t, $url( $s[2], $m[2] ) ];
				}
			}
		}
		$hash = md5( wp_json_encode( $out ) );
		$uid  = get_current_user_id();
		if ( $out && get_user_meta( $uid, 'ce_menu_hash', true ) !== $hash ) {
			update_user_meta( $uid, 'ce_menu_index', array_slice( $out, 0, 300 ) );
			update_user_meta( $uid, 'ce_menu_hash', $hash );
		}
	}

	static function assets() {
		if ( ! self::showing() ) {
			return;
		}
		$admin = is_admin();
		wp_enqueue_style( 'ce-toolbar', CE::asset( 'css/toolbar.css' ), [ 'admin-bar' ], CE_VERSION );
		wp_enqueue_script( 'ce-toolbar', CE::asset( 'js/toolbar.js' ), [], CE_VERSION, true );
		if ( ! $admin ) {
			wp_enqueue_style( 'ce-account', CE::asset( 'css/account.css' ), [], CE_VERSION );
			wp_enqueue_script( 'ce-account', CE::asset( 'js/account.js' ), [], CE_VERSION, true );
		}
		$p    = self::prefs();
		$acts = [];
		$add  = function ( $id, $label, $icon, $url = '', $keys = '' ) use ( &$acts ) {
			$acts[] = [ 'id' => $id, 'label' => $label, 'icon' => $icon, 'url' => $url, 'keys' => $keys ];
		};
		if ( ! $admin && current_user_can( 'read' ) ) {
			$add( 'dashboard', 'Go to the Dashboard', 'layout-dashboard', admin_url(), 'admin wp-admin back' );
		}
		if ( ! $admin && is_singular() && ( $q = get_queried_object() ) && current_user_can( 'edit_post', $q->ID ) ) { // phpcs:ignore
			$add( 'edit-this', 'Edit this ' . strtolower( get_post_type_object( $q->post_type )->labels->singular_name ), 'pencil', get_edit_post_link( $q->ID, 'raw' ), 'edit current page' );
		}
		if ( current_user_can( 'edit_posts' ) ) {
			$add( 'new-post', 'Write a new post', 'pen-line', admin_url( 'post-new.php' ), 'new post write' );
		}
		if ( current_user_can( 'edit_pages' ) ) {
			$add( 'new-page', 'Add a page', 'files', admin_url( 'post-new.php?post_type=page' ), 'new page' );
		}
		if ( current_user_can( 'upload_files' ) ) {
			$add( 'upload', 'Upload media', 'upload', admin_url( 'media-new.php' ), 'add image file' );
		}
		if ( CE::enabled( 'forms' ) && current_user_can( 'ce_forms' ) ) {
			$add( 'new-form', 'Create a form', 'clipboard-list', CE::url( 'ce-forms', [ 'action' => 'edit', 'id' => 0 ] ), 'new form contact' );
		}
		if ( CE::enabled( 'forms' ) && current_user_can( 'ce_entries' ) ) {
			$add( 'entries', 'Read form entries', 'inbox', CE::url( 'ce-entries' ), 'submissions messages' );
		}
		if ( CE::enabled( 'perf' ) && current_user_can( 'ce_perf' ) ) {
			$add( 'purge', 'Clear the page cache', 'zap', '', 'purge flush cache' );
		}
		if ( current_user_can( 'moderate_comments' ) ) {
			$add( 'moderate', 'Moderate comments', 'message-square', admin_url( 'edit-comments.php?comment_status=moderated' ), 'pending approve spam' );
		}
		if ( current_user_can( 'update_core' ) || current_user_can( 'update_plugins' ) ) {
			$add( 'updates', 'Check for updates', 'refresh-cw', admin_url( 'update-core.php' ), 'upgrade plugins themes' );
		}
		if ( current_user_can( 'view_site_health_checks' ) ) {
			$add( 'health', 'Site Health', 'activity', admin_url( 'site-health.php' ), 'status checks' );
		}
		if ( $admin ) {
			$add( 'theme', 'Switch light or dark', 'sun-moon', '', 'dark mode appearance theme' );
		}
		$add( 'toolbar', 'Customize toolbar', 'panels-top-left', '', 'reorder toolbar' );
		if ( $admin ) {
			$add( 'visit', 'Visit site', 'external-link', home_url( '/' ), 'view front open' );
		}
		$add( 'profile', 'Edit your profile', 'user', admin_url( 'profile.php' ), 'account password' );
		$add( 'logout', 'Log out', 'log-out', wp_logout_url( $admin ? '' : home_url( '/' ) ), 'sign out' );

		/**
		 * Other plugins can add results to the palette: each source is [ 'url' => REST URL taking ?q=,
		 * 'icon' => icon name ]. The URL answers { groups: [ { label, items: [ { title, meta, url } ] } ] }.
		 */
		$sources = [];
		foreach ( (array) apply_filters( 'ce_toolbar_sources', [] ) as $src ) {
			if ( is_array( $src ) && ! empty( $src['url'] ) ) {
				$sources[] = [ 'url' => esc_url_raw( $src['url'] ), 'icon' => sanitize_key( $src['icon'] ?? 'file-text' ) ];
			}
		}

		$menu = [];
		if ( ! $admin ) {
			$m    = get_user_meta( get_current_user_id(), 'ce_menu_index', true );
			$menu = is_array( $m ) ? $m : [];
		}
		wp_localize_script( 'ce-toolbar', 'CE_TB', [
			'admin'     => $admin,
			'ajax'      => admin_url( 'admin-ajax.php' ),
			'nonce'     => wp_create_nonce( 'ce_tb' ),
			'purge'     => wp_create_nonce( 'ce_admin' ),
			'rest'      => esc_url_raw( rest_url( 'wp/v2/search' ) ),
			'restNonce' => wp_create_nonce( 'wp_rest' ),
			'edit'      => admin_url( 'post.php?action=edit&post=' ),
			'darkCss'   => CE::asset( 'css/dark.css' ) . '?ver=' . CE_VERSION,
			'mode'      => CE_CoreUI::dark_mode(),
			'items'     => array_map( function ( $i ) {
				return [ 'label' => $i[0], 'icon' => $i[1] ];
			}, self::ITEMS ),
			'defaults'  => array_keys( self::ITEMS ),
			'skip'      => self::SKIP,
			'hidden'    => ( $p['order'] || $p['hidden'] ) ? $p['hidden'] : self::DEFAULT_HIDDEN,
			'actions'   => $acts,
			'menu'      => $menu,
			'sources'   => $sources,
			'icons'     => array_map( [ __CLASS__, 'derect' ], CE::icons_for_js( array_merge( array_column( $acts, 'icon' ), array_column( $sources, 'icon' ), [ 'search', 'corner-down-left', 'file-text', 'arrow-up-right', 'clock', 'eye', 'eye-off', 'rotate-ccw', 'check', 'grip-horizontal', 'layout-dashboard', 'house', 'refresh-cw', 'message-square', 'inbox', 'zap', 'sun-moon', 'plus', 'command', 'files', 'pen-line', 'palette', 'pencil', 'puzzle', 'menu', 'copy' ] ) ) ),
		] );
	}

	/** The account popup for the toolbar avatar: on the front end, and in the admin when the sidebar account is off. */
	static function front_account() {
		if ( ! self::showing() || ( is_admin() && CE_CoreUI::o()['account'] ) ) {
			return;
		}
		echo CE_CoreUI::account_menu( 'ce-me-bar-menu' ); // phpcs:ignore -- escaped inside
	}

	static function ajax_save() {
		check_ajax_referer( 'ce_tb', 'nonce' );
		$clean = function ( $list ) {
			$list = is_array( $list ) ? $list : [];
			return array_values( array_unique( array_filter( array_map( function ( $id ) {
				return substr( preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $id ), 0, 80 );
			}, $list ) ) ) );
		};
		if ( ! empty( $_POST['reset'] ) ) { // phpcs:ignore
			delete_user_meta( get_current_user_id(), 'ce_toolbar' );
			wp_send_json_success();
		}
		$order  = $clean( json_decode( is_string( $_POST['order'] ?? null ) ? wp_unslash( $_POST['order'] ) : '[]', true ) ); // phpcs:ignore
		$hidden = $clean( json_decode( is_string( $_POST['hidden'] ?? null ) ? wp_unslash( $_POST['hidden'] ) : '[]', true ) ); // phpcs:ignore
		update_user_meta( get_current_user_id(), 'ce_toolbar', [ 'order' => array_slice( $order, 0, 60 ), 'hidden' => array_slice( $hidden, 0, 60 ) ] );
		wp_send_json_success();
	}
}
