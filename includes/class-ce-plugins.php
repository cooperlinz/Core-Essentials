<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugin Manager (beta, Essentials UI+ › Plugins).
 *
 * - A new Plugins screen: icon-led rows, filters, search, sorting and one-click actions (info, activate or
 *   deactivate, update, roll back, delete; delete also deactivates when needed), with bulk actions to match.
 * - Performance: a tiny must-use timer measures how long each plugin takes to load and how much memory it adds,
 *   on a sample of real page views (visitors and admin separately), plus each plugin's size on disk.
 * - Rollbacks: before WordPress updates a plugin, Core keeps a copy of the version you had (two per plugin).
 *   After the update it loads the site and the admin once; if either now ends in a critical error, the old
 *   version goes straight back. You can also roll back by hand, to a kept copy or to an older version from
 *   WordPress.org.
 *
 * The classic screen stays one click away (?ce_classic=1), and anything this screen doesn't handle (activation
 * errors, Must-Use and Drop-in plugins, network admin) goes to it.
 */
final class CE_Plugins {

	const PERF     = 'ce_plugin_perf';   // { file: { f: [ms, kb, n], a: [ms, kb, n] }, t: last write }
	const KEY      = 'ce_pm_key';        // lets the "Measure now" button ask for a sample
	const TIMER    = 'ce-plugin-timer.php';
	const KEEP     = 2;                  // copies kept per plugin
	const MAX_ZIP  = 60 * MB_IN_BYTES;   // plugins bigger than this are not copied
	const ROLLED   = 'ce_pm_rolled';     // notices about automatic rollbacks
	const MAX_AGE  = 90 * DAY_IN_SECONDS; // older copies go, except each plugin's newest
	const MAX_ALL  = 400 * MB_IN_BYTES;   // all copies together; the oldest go first, each plugin's newest last

	private static $restoring = false;
	private static $backed    = [];   // plugins copied already in this request
	private static $job       = '';   // the browser's id for a long update or rollback

	static function init() {
		add_action( 'load-plugins.php', [ __CLASS__, 'take_over' ], 1 );
		foreach ( [ 'toggle', 'delete', 'update', 'info', 'rollback', 'measure', 'status', 'rows', 'check' ] as $a ) {
			add_action( 'wp_ajax_ce_pm_' . $a, [ __CLASS__, 'ajax_' . $a ] );
		}
		add_action( 'admin_init', [ __CLASS__, 'timer_sync' ] );
		add_action( 'admin_notices', [ __CLASS__, 'rolled_notice' ] );
		// Rollback safety covers every plugin update: this screen, the classic one, Updates and automatic updates.
		add_filter( 'upgrader_pre_install', [ __CLASS__, 'before_update' ], 10, 2 );
		add_action( 'upgrader_process_complete', [ __CLASS__, 'after_update' ], 20, 2 );
		// However a plugin is deleted (this screen, the classic one, WP-CLI), its copies and timings go with it.
		add_action( 'deleted_plugin', [ __CLASS__, 'forget' ], 10, 2 );
	}

	/** deleted_plugin: drop the copies and measurements of a plugin that is gone. */
	static function forget( $file, $deleted = true ) {
		if ( ! $deleted ) {
			return;
		}
		self::drop_backups( $file );
		self::drop_perf( [ $file ] );
		delete_transient( 'ce_pm_sizes' );
	}

	static function drop_perf( $files ) {
		$o = get_option( self::PERF, [] );
		if ( ! is_array( $o ) ) {
			return;
		}
		$n = count( $o );
		foreach ( (array) $files as $f ) {
			unset( $o[ $f ] );
		}
		if ( count( $o ) !== $n ) {
			update_option( self::PERF, $o, false );
		}
	}

	/** WordPress's update information, or an empty one (it can be missing until the next check). */
	static function updates() {
		$u = get_site_transient( 'update_plugins' );
		if ( ! is_object( $u ) ) {
			$u = new stdClass();
		}
		$u->response     = isset( $u->response ) ? (array) $u->response : [];
		$u->no_update    = isset( $u->no_update ) ? (array) $u->no_update : [];
		$u->last_checked = (int) ( $u->last_checked ?? 0 );
		return $u;
	}

	/* ================================================================ screen */

	static function take_over() {
		if ( is_network_admin() || ! current_user_can( 'activate_plugins' ) || isset( $_GET['ce_classic'] ) || isset( $_REQUEST['action'] ) || isset( $_REQUEST['action2'] ) || isset( $_GET['error'] ) ) { // phpcs:ignore
			return;
		}
		$status = sanitize_key( $_GET['plugin_status'] ?? '' ); // phpcs:ignore
		if ( in_array( $status, [ 'mustuse', 'dropins' ], true ) ) {
			return;
		}
		add_filter( 'admin_body_class', function ( $c ) {
			return $c . ' ce-page ce-pm-page';
		} );
		add_action( 'admin_enqueue_scripts', function () {
			CE::base_assets();
			wp_enqueue_style( 'ce-plugins', CE::asset( 'css/plugins.css' ), [ 'ce-admin' ], CE_VERSION );
			wp_enqueue_script( 'ce-plugins', CE::asset( 'js/plugins.js' ), [], CE_VERSION, true );
			wp_localize_script( 'ce-plugins', 'CE_PM', [
				'ajax'    => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'ce_pm' ),
				'self'    => plugin_basename( CE_FILE ),
				'measure' => [ add_query_arg( 'ce_pm_measure', self::key(), home_url( '/' ) ), add_query_arg( 'ce_pm_measure', self::key(), admin_url( 'index.php' ) ) ],
				'icons'   => CE::icons_for_js( [ 'power', 'trash-2', 'info', 'circle-arrow-up', 'history', 'check', 'x', 'loader-circle', 'circle-alert', 'sliders-horizontal', 'external-link', 'star', 'download', 'triangle-alert' ] ),
				'canDelete' => current_user_can( 'delete_plugins' ),
				'canUpdate' => current_user_can( 'update_plugins' ),
				// WordPress checks for updates when its Plugins screen loads; this screen asks in the background instead.
				'stale'     => current_user_can( 'update_plugins' ) && time() - self::updates()->last_checked > HOUR_IN_SECONDS,
			] );
		} );
		global $title, $parent_file, $submenu_file;
		$title        = __( 'Plugins' ); // phpcs:ignore
		$parent_file  = 'plugins.php'; // phpcs:ignore
		$submenu_file = 'plugins.php'; // phpcs:ignore
		require_once ABSPATH . 'wp-admin/admin-header.php';
		self::render();
		require_once ABSPATH . 'wp-admin/admin-footer.php';
		exit;
	}

	/** Everything the screen shows about each plugin. */
	static function rows() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all     = get_plugins();
		$upd     = self::updates();
		$perf    = get_option( self::PERF, [] );
		$sizes   = self::sizes( array_keys( $all ) );
		$auto    = (array) get_site_option( 'auto_update_plugins', [] );
		$rows    = [];
		foreach ( $all as $file => $d ) {
			$wporg = $upd->response[ $file ] ?? ( $upd->no_update[ $file ] ?? null );
			$new   = isset( $upd->response[ $file ] ) ? (string) $upd->response[ $file ]->new_version : '';
			$icons = $wporg && ! empty( $wporg->icons ) ? (array) $wporg->icons : [];
			$p     = $perf[ $file ] ?? [];
			$links = [];
			if ( is_plugin_active( $file ) ) {
				foreach ( (array) apply_filters( 'plugin_action_links_' . $file, [], $file, $d, 'all' ) as $l ) {
					if ( preg_match( '/href=["\']([^"\']+)["\'][^>]*>(.*?)<\/a>/i', (string) $l, $m ) && ! preg_match( '/deactivate|delete|upgrade|pro\b|premium|go pro|buy/i', wp_strip_all_tags( $m[2] ) ) ) {
						$links[] = [ 'url' => html_entity_decode( $m[1] ), 'label' => wp_strip_all_tags( $m[2] ) ];
					}
				}
			}
			$rows[] = [
				'file'    => $file,
				'slug'    => $wporg->slug ?? dirname( $file ),
				'name'    => wp_strip_all_tags( $d['Name'] ),
				'version' => (string) $d['Version'],
				'author'  => wp_strip_all_tags( $d['AuthorName'] ?: $d['Author'] ),
				'desc'    => wp_strip_all_tags( $d['Description'] ),
				'active'  => is_plugin_active( $file ),
				'network' => is_plugin_active_for_network( $file ),
				'new'     => $new,
				'auto'    => in_array( $file, $auto, true ),
				'icon'    => $icons['svg'] ?? ( $icons['2x'] ?? ( $icons['1x'] ?? '' ) ),
				'wporg'   => (bool) $wporg,
				'front'   => self::total( $p, 'f' ),
				'admin'   => self::total( $p, 'a' ),
				'parts'   => [ 'f' => $p['f'] ?? null, 'a' => $p['a'] ?? null, 'hf' => $p['hf'] ?? null, 'ha' => $p['ha'] ?? null ],
				'size'    => $sizes[ $file ] ?? 0,
				'backups' => count( self::backups( $file ) ),
				'links'   => array_slice( $links, 0, 2 ),
				'self'    => plugin_basename( CE_FILE ) === $file,
			];
		}
		return $rows;
	}

	/**
	 * A plugin's cost on one side ('f' pages visitors see, 'a' admin): loading its files (sampled from real visits)
	 * plus the work its hooks do while the page is built (taken from "Measure now"). [ ms, bytes, samples ] or null.
	 */
	static function total( $p, $side ) {
		$load = $p[ $side ] ?? null;
		$hook = $p[ 'h' . $side ] ?? null;
		if ( ! $load && ! $hook ) {
			return null;
		}
		return [ (float) ( $load[0] ?? 0 ) + (float) ( $hook[0] ?? 0 ), (int) ( $load[1] ?? 0 ), (int) ( $load[2] ?? 0 ) ];
	}

	/** The numbers across the top of the screen. */
	private static function summary( $rows ) {
		$act = count( array_filter( $rows, function ( $r ) {
			return $r['active'];
		} ) );
		return [
			'act'      => $act,
			'all'      => count( $rows ),
			'upd'      => count( array_filter( $rows, function ( $r ) {
				return '' !== $r['new'];
			} ) ),
			'front'    => array_sum( array_map( function ( $r ) {
				return $r['active'] && $r['front'] ? $r['front'][0] : 0;
			}, $rows ) ),
			'measured' => (bool) array_filter( $rows, function ( $r ) {
				return $r['front'] || $r['admin'];
			} ),
			'max_ms'   => max( 1, max( array_map( function ( $r ) {
				return max( $r['front'][0] ?? 0, $r['admin'][0] ?? 0 );
			}, $rows ) ?: [ 1 ] ) ),
			'copies'   => (int) array_sum( array_column( $rows, 'backups' ) ),
			'stored'   => self::stored(),
			'checked'  => self::updates()->last_checked,
		];
	}

	private static function stats_html( $s ) {
		$h  = '<div><span>Active</span><strong>' . esc_html( $s['act'] ) . '<small> of ' . esc_html( $s['all'] ) . '</small></strong></div>';
		$h .= '<div class="' . ( $s['upd'] ? 'is-warn' : '' ) . '"><span>Updates</span><strong>' . esc_html( $s['upd'] ) . '</strong>' . ( $s['upd'] && current_user_can( 'update_plugins' ) ? '<button type="button" class="ce-pm__statbtn" data-pm-update-all>Update all</button>' : '' ) . '<small class="ce-pm__statnote">' . ( $s['checked'] ? 'Checked ' . esc_html( human_time_diff( $s['checked'] ) ) . ' ago · ' : '' ) . ( current_user_can( 'update_plugins' ) ? '<button type="button" class="ce-pm__link" data-pm-check>Check now</button>' : '' ) . '</small></div>';
		$h .= '<div><span>Load time on your site</span><strong>' . ( $s['measured'] ? esc_html( self::ms( $s['front'] ) ) : '—' ) . '</strong><button type="button" class="ce-pm__statbtn" data-pm-measure>' . ( $s['measured'] ? 'Measure again' : 'Measure now' ) . '</button></div>';
		$h .= '<div><span>Rollback copies</span><strong>' . esc_html( $s['copies'] ) . ( $s['stored'] ? '<small> · ' . esc_html( self::size( $s['stored'] ) ) . '</small>' : '' ) . '</strong><small class="ce-pm__statnote">Kept before every update, up to ' . (int) self::KEEP . ' per plugin</small></div>';
		return $h;
	}

	static function render() {
		self::sweep();
		$rows    = self::rows();
		$sum     = self::summary( $rows );
		$act     = $sum['act'];
		$upd     = $sum['upd'];
		$max_ms  = $sum['max_ms'];
		echo '<div class="wrap ce-wrap ce-pm"><h1 class="screen-reader-text">Plugins</h1><hr class="wp-header-end">';
		echo '<header class="ce-pm__head"><div><span class="ce-pm__eyebrow">Plugin Manager</span><h2>Plugins</h2><p>What adds features to your site. Switch them on and off, update them safely and see what each one costs.</p></div><div class="ce-pm__headact">';
		if ( current_user_can( 'install_plugins' ) ) {
			echo '<a class="ce-btn" href="' . esc_url( admin_url( 'plugin-install.php' ) ) . '">' . CE::icon( 'plus' ) . 'Add plugins</a>'; // phpcs:ignore
			echo '<a class="ce-btn ce-btn--ghost" href="' . esc_url( admin_url( 'plugin-install.php?tab=upload' ) ) . '">' . CE::icon( 'upload' ) . 'Upload</a>'; // phpcs:ignore
		}
		echo '</div></header>';

		echo '<section class="ce-pm__stats" aria-label="Summary" data-pm-stats>' . self::stats_html( $sum ) . '</section>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped.

		echo '<div class="ce-pm__bar" role="toolbar" aria-label="Filter and sort">';
		echo '<div class="ce-seg ce-pm__tabs" role="radiogroup" aria-label="Show">';
		foreach ( [ 'all' => [ 'All', count( $rows ) ], 'active' => [ 'Active', $act ], 'inactive' => [ 'Inactive', count( $rows ) - $act ], 'updates' => [ 'Updates', $upd ] ] as $k => $v ) {
			echo '<label><input type="radio" name="pm-show" value="' . esc_attr( $k ) . '"' . checked( 'all', $k, false ) . '><span>' . esc_html( $v[0] ) . ' <em>' . (int) $v[1] . '</em></span></label>';
		}
		echo '</div>';
		echo '<label class="ce-pm__search">' . CE::icon( 'search' ) . '<span class="screen-reader-text">Search plugins</span><input type="search" placeholder="Search plugins" data-pm-q autocomplete="off"></label>'; // phpcs:ignore
		echo '<label class="ce-pm__sort"><span>Sort</span><select data-pm-sort><option value="name">Name</option><option value="front">Load time</option><option value="mem">Memory</option><option value="size">Size</option><option value="status">Active first</option></select></label>';
		echo '</div>';

		echo '<div class="ce-pm__bulk" data-pm-bulk hidden role="region" aria-label="Bulk actions"><label class="ce-pm__all"><input type="checkbox" data-pm-all> <span data-pm-count>0 selected</span></label><div class="ce-pm__bulkact">';
		echo '<button type="button" class="ce-btn ce-btn--sm ce-btn--ghost" data-pm-bulk-act="activate">' . CE::icon( 'power' ) . 'Activate</button>'; // phpcs:ignore
		echo '<button type="button" class="ce-btn ce-btn--sm ce-btn--ghost" data-pm-bulk-act="deactivate">' . CE::icon( 'power' ) . 'Deactivate</button>'; // phpcs:ignore
		if ( current_user_can( 'update_plugins' ) ) {
			echo '<button type="button" class="ce-btn ce-btn--sm ce-btn--ghost" data-pm-bulk-act="update">' . CE::icon( 'circle-arrow-up' ) . 'Update</button>'; // phpcs:ignore
		}
		if ( current_user_can( 'delete_plugins' ) ) {
			echo '<button type="button" class="ce-btn ce-btn--sm ce-btn--danger" data-pm-bulk-act="delete">' . CE::icon( 'trash-2' ) . 'Deactivate and delete</button>'; // phpcs:ignore
		}
		echo '</div></div>';

		echo '<ul class="ce-pm__list" data-pm-list>';
		foreach ( $rows as $r ) {
			self::row( $r, $max_ms );
		}
		echo '</ul><p class="ce-pm__empty" data-pm-empty hidden>No plugins match.</p>';
		echo '<p class="ce-pm__foot">Load time is what a plugin costs while a page is built: loading its files, sampled from real page views, plus the work its hooks do, measured when you select Measure now. Memory is what it adds. <a href="' . esc_url( admin_url( 'plugins.php?ce_classic=1' ) ) . '">Open the classic Plugins screen</a> · <a href="' . esc_url( admin_url( 'plugins.php?plugin_status=mustuse&ce_classic=1' ) ) . '">Must-Use</a></p>';

		// Confirm and info sheets, shared by every row (inside the wrap so they get its colors and buttons)
		echo '<dialog class="ce-pm__dlg" data-pm-confirm aria-labelledby="ce-pm-ct"><form method="dialog"><div class="ce-pm__dlgi" data-pm-ci>' . CE::icon( 'trash-2' ) . '</div><h3 id="ce-pm-ct" data-pm-ct></h3><p data-pm-cb></p><div class="ce-pm__dlga"><button value="cancel" class="ce-btn ce-btn--ghost">Cancel</button><button value="ok" class="ce-btn ce-btn--danger" data-pm-cok>Delete</button></div></form></dialog>'; // phpcs:ignore
		echo '<dialog class="ce-pm__sheet" data-pm-sheet aria-labelledby="ce-pm-st"><div class="ce-pm__sheetin"><button type="button" class="ce-pm__x" data-pm-close aria-label="Close">' . CE::icon( 'x' ) . '</button><div data-pm-sheet-body></div></div></dialog>'; // phpcs:ignore
		echo '</div>';
	}

	private static function row( $r, $max_ms ) {
		$fms = $r['front'][0] ?? null;
		$ams = $r['admin'][0] ?? null;
		$mem = max( $r['front'][1] ?? 0, $r['admin'][1] ?? 0 );
		$cls = 'ce-pm__row' . ( $r['active'] ? ' is-active' : '' ) . ( $r['new'] ? ' has-update' : '' );
		printf(
			'<li class="%s" data-file="%s" data-slug="%s" data-name="%s" data-active="%d" data-update="%d" data-front="%s" data-mem="%d" data-size="%d" data-q="%s">',
			esc_attr( $cls ), esc_attr( $r['file'] ), esc_attr( $r['slug'] ), esc_attr( $r['name'] ), $r['active'] ? 1 : 0, $r['new'] ? 1 : 0, esc_attr( null === $fms ? -1 : round( $fms, 2 ) ), (int) $mem, (int) $r['size'], esc_attr( strtolower( $r['name'] . ' ' . $r['author'] . ' ' . $r['desc'] ) )
		);
		echo '<label class="ce-pm__cb"><input type="checkbox" data-pm-pick aria-label="' . esc_attr( 'Select ' . $r['name'] ) . '"></label>';
		echo '<span class="ce-pm__icon" aria-hidden="true">' . ( $r['icon'] ? '<img src="' . esc_url( $r['icon'] ) . '" alt="" loading="lazy" decoding="async">' : '<span style="--h:' . (int) ( crc32( $r['slug'] ) % 360 ) . '">' . esc_html( mb_strtoupper( mb_substr( $r['name'], 0, 1 ) ) ) . '</span>' ) . '</span>';
		echo '<div class="ce-pm__main"><div class="ce-pm__name"><strong>' . esc_html( $r['name'] ) . '</strong><span class="ce-pm__ver">' . esc_html( $r['version'] ) . '</span>';
		echo '<span class="ce-pm__state" data-pm-state>' . ( $r['active'] ? 'Active' : 'Inactive' ) . '</span>';
		if ( $r['new'] ) {
			echo '<span class="ce-pm__upd" data-pm-upd>' . CE::icon( 'circle-arrow-up' ) . esc_html( $r['new'] ) . ' available</span>'; // phpcs:ignore
		}
		if ( $r['auto'] ) {
			echo '<span class="ce-pm__tag">Auto-updates</span>';
		}
		echo '</div><p class="ce-pm__desc">' . esc_html( wp_html_excerpt( $r['desc'], 160, '…' ) ) . '</p><p class="ce-pm__by">' . esc_html( $r['author'] ) . '</p></div>';

		echo '<div class="ce-pm__perf" data-pm-perf>' . self::perf_html( $r, $max_ms ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped.

		echo '<div class="ce-pm__acts">';
		foreach ( $r['links'] as $l ) {
			echo '<a class="ce-pm__ib" href="' . esc_url( $l['url'] ) . '" aria-label="' . esc_attr( $l['label'] . ': ' . $r['name'] ) . '" data-tip="' . esc_attr( $l['label'] ) . '">' . CE::icon( 'sliders-horizontal' ) . '</a>'; // phpcs:ignore
			break;
		}
		echo '<button type="button" class="ce-pm__ib" data-pm="info" aria-label="' . esc_attr( 'About ' . $r['name'] ) . '" data-tip="Info">' . CE::icon( 'info' ) . '</button>'; // phpcs:ignore
		if ( $r['new'] && current_user_can( 'update_plugins' ) ) {
			echo '<button type="button" class="ce-pm__ib is-blue" data-pm="update" aria-label="' . esc_attr( 'Update ' . $r['name'] . ' to ' . $r['new'] ) . '" data-tip="Update">' . CE::icon( 'circle-arrow-up' ) . '</button>'; // phpcs:ignore
		}
		if ( $r['backups'] && current_user_can( 'update_plugins' ) ) {
			echo '<button type="button" class="ce-pm__ib" data-pm="rollback" aria-label="' . esc_attr( 'Roll back ' . $r['name'] ) . '" data-tip="Roll back">' . CE::icon( 'history' ) . '</button>'; // phpcs:ignore
		}
		if ( ! $r['network'] ) {
			echo '<button type="button" class="ce-pm__ib ce-pm__pw' . ( $r['active'] ? ' is-on' : '' ) . '" data-pm="toggle" aria-pressed="' . ( $r['active'] ? 'true' : 'false' ) . '" aria-label="' . esc_attr( ( $r['active'] ? 'Deactivate ' : 'Activate ' ) . $r['name'] ) . '" data-tip="' . ( $r['active'] ? 'Deactivate' : 'Activate' ) . '">' . CE::icon( 'power' ) . '</button>'; // phpcs:ignore
		}
		if ( current_user_can( 'delete_plugins' ) && ! $r['network'] ) {
			echo '<button type="button" class="ce-pm__ib is-red" data-pm="delete" aria-label="' . esc_attr( ( $r['active'] ? 'Deactivate and delete ' : 'Delete ' ) . $r['name'] ) . '" data-tip="' . ( $r['active'] ? 'Deactivate and delete' : 'Delete' ) . '">' . CE::icon( 'trash-2' ) . '</button>'; // phpcs:ignore
		}
		echo '</div></li>';
	}

	private static function perf_html( $r, $max_ms ) {
		$fms = $r['front'][0] ?? null;
		$ams = $r['admin'][0] ?? null;
		$mem = max( $r['front'][1] ?? 0, $r['admin'][1] ?? 0 );
		$h   = '';
		if ( null === $fms && null === $ams ) {
			$h .= '<span class="ce-pm__nm">' . ( $r['active'] ? 'Not measured yet' : 'Off' ) . '</span>';
		} else {
			$top = max( $fms ?? 0, $ams ?? 0 );
			$w   = round( $top / $max_ms * 100, 1 );
			$lv  = $top >= 50 ? 'is-slow' : ( $top >= 15 ? 'is-mid' : '' );
			$pt  = $r['parts'];
			$say = function ( $load, $hook ) {
				if ( ! $load && ! $hook ) {
					return 'not measured';
				}
				return self::ms( ( $load[0] ?? 0 ) + ( $hook[0] ?? 0 ) ) . ( $hook ? ' (loading ' . self::ms( $load[0] ?? 0 ) . ', hooks ' . self::ms( $hook[0] ) . ')' : ' (loading only: select Measure now to include hooks)' );
			};
			$h .= '<span class="ce-pm__ms ' . esc_attr( $lv ) . '" title="' . esc_attr( 'Pages visitors see: ' . $say( $pt['f'], $pt['hf'] ) . ' · Admin: ' . $say( $pt['a'], $pt['ha'] ) ) . '">' . CE::icon( 'timer' ) . esc_html( self::ms( $fms ?? $ams ) ) . '</span>';
			$h .= '<span class="ce-pm__meter" aria-hidden="true"><i class="' . esc_attr( $lv ) . '" style="width:' . esc_attr( max( 2, $w ) ) . '%"></i></span>';
			$h .= '<span class="ce-pm__kb">' . CE::icon( 'memory-stick' ) . esc_html( size_format( $mem, $mem >= MB_IN_BYTES ? 1 : 0 ) ?: '0 B' ) . '</span>';
		}
		return $h . '<span class="ce-pm__kb">' . CE::icon( 'hard-drive' ) . esc_html( self::size( $r['size'] ) ) . '</span>';
	}

	/** HTML to readable text: blocks and line breaks become spaces, so "traffic.</p><h3>Features" doesn't run together. */
	static function text( $html ) {
		$html = preg_replace( '#<(br|/p|/li|/h[1-6]|/div|/dt|/dd|/tr|/blockquote)\b[^>]*>#i', '$0 ', (string) $html );
		return trim( preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) ) );
	}

	static function size( $b ) {
		return $b ? size_format( $b, $b >= KB_IN_BYTES ? 1 : 0 ) : '—';
	}

	static function ms( $v ) {
		return $v < 10 ? number_format_i18n( $v, 1 ) . ' ms' : number_format_i18n( $v ) . ' ms';
	}

	/** Size of each plugin's folder, cached for 12 hours and after every update. */
	static function sizes( $files ) {
		$c = get_transient( 'ce_pm_sizes' );
		$c = is_array( $c ) ? $c : [];
		$changed = false;
		$t0 = microtime( true );
		foreach ( $files as $f ) {
			if ( isset( $c[ $f ] ) ) {
				continue;
			}
			if ( microtime( true ) - $t0 > 2 ) { // the rest next time
				break;
			}
			$dir = WP_PLUGIN_DIR . '/' . dirname( $f );
			$c[ $f ] = '.' === dirname( $f ) ? (int) @filesize( WP_PLUGIN_DIR . '/' . $f ) : self::dir_size( $dir ); // phpcs:ignore
			$changed = true;
		}
		if ( $changed ) {
			set_transient( 'ce_pm_sizes', $c, 12 * HOUR_IN_SECONDS );
		}
		return $c;
	}

	private static function dir_size( $dir ) {
		$n = 0;
		try {
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $f ) {
				$n += $f->isFile() ? $f->getSize() : 0;
			}
		} catch ( Exception $e ) { // phpcs:ignore
		}
		return $n;
	}

	/* ================================================================== ajax */

	private static function check( $cap ) {
		check_ajax_referer( 'ce_pm', 'nonce' );
		if ( ! current_user_can( $cap ) ) {
			wp_send_json_error( [ 'message' => 'You are not allowed to do that.' ], 403 );
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
	}

	private static function files() {
		$in  = isset( $_POST['files'] ) ? (array) wp_unslash( $_POST['files'] ) : [ wp_unslash( $_POST['file'] ?? '' ) ]; // phpcs:ignore
		$all = get_plugins();
		return array_values( array_filter( array_map( 'strval', $in ), function ( $f ) use ( $all ) {
			return isset( $all[ $f ] ) && 0 === validate_file( $f );
		} ) );
	}

	static function ajax_toggle() {
		self::check( 'activate_plugins' );
		$files = self::files();
		$on    = ! empty( $_POST['on'] ); // phpcs:ignore
		if ( ! $files ) {
			wp_send_json_error( [ 'message' => 'That plugin is no longer installed.' ] );
		}
		$out = [];
		if ( $on ) {
			foreach ( $files as $f ) {
				if ( is_plugin_active( $f ) ) {
					$out[ $f ] = [ 'active' => true ];
					continue;
				}
				// activate_plugin() loads the plugin in a sandbox first: if it fails, it stays off.
				$r         = activate_plugin( $f, '', false, false );
				$out[ $f ] = is_wp_error( $r ) ? [ 'active' => false, 'message' => wp_strip_all_tags( $r->get_error_message() ) ] : [ 'active' => true ];
			}
		} else {
			deactivate_plugins( $files, false, false );
			foreach ( $files as $f ) {
				$out[ $f ] = [ 'active' => is_plugin_active( $f ) ];
			}
		}
		wp_send_json_success( [ 'plugins' => $out ] );
	}

	/** Delete one or more plugins, deactivating any that are on first. */
	static function ajax_delete() {
		self::check( 'delete_plugins' );
		$files = self::files();
		if ( ! $files ) {
			wp_send_json_error( [ 'message' => 'Nothing to delete.' ] );
		}
		$active = array_filter( $files, 'is_plugin_active' );
		if ( array_filter( $files, 'is_plugin_active_for_network' ) ) {
			wp_send_json_error( [ 'message' => 'Network-activated plugins are managed in the Network Admin.' ] );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( 'direct' !== get_filesystem_method() ) {
			wp_send_json_error( [ 'message' => 'Deleting needs your server’s file access details. Use the classic Plugins screen, which asks for them.', 'classic' => admin_url( 'plugins.php?ce_classic=1' ) ] );
		}
		if ( $active ) {
			deactivate_plugins( $active, false, false );
		}
		$r = delete_plugins( $files );
		if ( is_wp_error( $r ) || ! $r ) {
			wp_send_json_error( [ 'message' => is_wp_error( $r ) ? $r->get_error_message() : 'The plugin could not be deleted.' ] );
		}
		delete_transient( 'ce_pm_sizes' ); // copies and timings went with each plugin (deleted_plugin)
		wp_send_json_success( [ 'deleted' => $files, 'deactivated' => array_values( $active ) ] );
	}

	/** Update one plugin. The rollback hooks keep a copy first and check the site afterwards. */
	/**
	 * Updates and rollbacks can outlast a host's gateway timeout (often 30 to 60 seconds for a big plugin).
	 * When the gateway gives up, the browser gets a 502/503/504, but PHP must still finish: otherwise WordPress
	 * never removes its .maintenance file and the whole site answers 503 for ten minutes. So the work carries on
	 * without the browser, and the result is kept for a few minutes for the browser to collect (ajax_status).
	 */
	private static function long_job() {
		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 600 ); // phpcs:ignore
		}
		self::$job = substr( preg_replace( '/[^a-z0-9]/', '', strtolower( (string) wp_unslash( $_POST['job'] ?? '' ) ) ), 0, 24 ); // phpcs:ignore
		if ( self::$job ) {
			set_transient( self::job_key(), [ 'state' => 'running' ], 15 * MINUTE_IN_SECONDS );
		}
	}

	private static function job_key() {
		return 'ce_pm_job_' . get_current_user_id() . '_' . self::$job;
	}

	/** Send the answer, and keep it for the browser in case the gateway already gave up waiting. */
	private static function reply( $ok, $data ) {
		if ( self::$job ) {
			set_transient( self::job_key(), $ok ? [ 'state' => 'done', 'data' => $data ] : [ 'state' => 'failed', 'data' => $data ], 15 * MINUTE_IN_SECONDS );
		}
		$ok ? wp_send_json_success( $data ) : wp_send_json_error( $data );
	}

	/** Where a long update or rollback has got to: running, done or failed. */
	static function ajax_status() {
		self::check( 'update_plugins' );
		self::$job = substr( preg_replace( '/[^a-z0-9]/', '', strtolower( (string) wp_unslash( $_POST['job'] ?? '' ) ) ), 0, 24 ); // phpcs:ignore
		$st = self::$job ? get_transient( self::job_key() ) : false;
		wp_send_json_success( is_array( $st ) ? $st : [ 'state' => 'unknown' ] );
	}

	static function ajax_update() {
		self::check( 'update_plugins' );
		self::long_job();
		$files = self::files();
		if ( ! $files ) {
			self::reply( false, [ 'message' => 'That plugin is no longer installed.' ] );
		}
		$f = $files[0];
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( 'direct' !== get_filesystem_method() ) {
			self::reply( false, [ 'message' => 'Updating needs your server’s file access details. Use Dashboard › Updates.', 'classic' => admin_url( 'update-core.php' ) ] );
		}
		wp_update_plugins();
		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = new Plugin_Upgrader( $skin );
		$was      = get_plugins()[ $f ]['Version'] ?? '';
		// Copy the current version now, before WordPress switches maintenance mode on: zipping a big plugin
		// inside that window kept the whole site (and this screen) answering 503 for longer.
		self::backup( $f );
		self::$backed[ $f ] = true;
		$r        = $upgrader->bulk_upgrade( [ $f ] );
		$res      = is_array( $r ) ? ( $r[ $f ] ?? null ) : null;
		if ( is_wp_error( $skin->result ) || $skin->get_errors()->has_errors() || ! $res || is_wp_error( $res ) ) {
			$msg = is_wp_error( $res ) ? $res->get_error_message() : $skin->get_error_messages();
			self::reply( false, [ 'message' => wp_strip_all_tags( $msg ?: 'The update did not finish.' ) ] );
		}
		wp_clean_plugins_cache();
		wp_update_plugins(); // the upgrader threw away WordPress's update list: fetch it again so other updates still show
		$now    = get_plugins()[ $f ]['Version'] ?? '';
		$rolled = self::last_rollback( $f );
		self::reply( true, [ 'from' => $was, 'version' => $now, 'rolled_back' => $rolled, 'backups' => count( self::backups( $f ) ) ] );
	}

	/** Fresh numbers and rows, so the screen never needs a reload. */
	static function ajax_rows() {
		self::check( 'activate_plugins' );
		wp_send_json_success( self::payload() );
	}

	/** Ask WordPress.org for updates now, then send the fresh screen. */
	static function ajax_check() {
		self::check( 'update_plugins' );
		$u = get_site_transient( 'update_plugins' );
		if ( is_object( $u ) ) {
			$u->last_checked = 0; // wp_update_plugins() skips a check made in the last hour
			set_site_transient( 'update_plugins', $u );
		}
		wp_clean_plugins_cache( false );
		wp_update_plugins();
		wp_send_json_success( self::payload() );
	}

	private static function payload() {
		wp_clean_plugins_cache( false );
		$rows = self::rows();
		$sum  = self::summary( $rows );
		$out  = [];
		foreach ( $rows as $r ) {
			ob_start();
			self::row( $r, $sum['max_ms'] );
			$out[ $r['file'] ] = ob_get_clean();
		}
		return [ 'stats' => self::stats_html( $sum ), 'rows' => $out, 'measured' => $sum['measured'] ];
	}

	static function ajax_info() {
		self::check( 'activate_plugins' );
		$files = self::files();
		if ( ! $files ) {
			wp_send_json_error( [ 'message' => 'That plugin is no longer installed.' ] );
		}
		$f    = $files[0];
		$d    = get_plugins()[ $f ];
		$upd  = self::updates();
		$slug = $upd->response[ $f ]->slug ?? ( $upd->no_update[ $f ]->slug ?? '' );
		$org  = null;
		if ( $slug ) {
			require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
			$key = 'ce_pm_org_' . md5( $slug );
			$org = get_transient( $key );
			if ( false === $org ) {
				$api = plugins_api( 'plugin_information', [ 'slug' => $slug, 'fields' => [ 'sections' => true, 'versions' => true, 'icons' => true, 'banners' => true, 'active_installs' => true, 'reviews' => false, 'contributors' => false ] ] );
				$org = is_wp_error( $api ) ? [] : [
					'rating'   => (int) ( $api->rating ?? 0 ),
					'ratings'  => (int) ( $api->num_ratings ?? 0 ),
					'installs' => (int) ( $api->active_installs ?? 0 ),
					'updated'  => (string) ( $api->last_updated ?? '' ),
					'tested'   => (string) ( $api->tested ?? '' ),
					'php'      => (string) ( $api->requires_php ?? '' ),
					'wp'       => (string) ( $api->requires ?? '' ),
					'about'    => wp_html_excerpt( self::text( $api->sections['description'] ?? '' ), 600, '…' ),
					'banner'   => (string) ( $api->banners['high'] ?? ( $api->banners['low'] ?? '' ) ),
					'versions' => array_slice( array_reverse( array_keys( array_filter( (array) ( $api->versions ?? [] ), function ( $u, $v ) {
						return 'trunk' !== $v && preg_match( '/^[0-9][0-9a-z.\-]*$/i', $v );
					}, ARRAY_FILTER_USE_BOTH ) ) ), 0, 12 ),
				];
				if ( $org && ! empty( $org['versions'] ) ) {
					usort( $org['versions'], 'version_compare' );
					$org['versions'] = array_slice( array_reverse( $org['versions'] ), 0, 12 );
				}
				set_transient( $key, $org, 6 * HOUR_IN_SECONDS );
			}
		}
		$perf = (array) ( get_option( self::PERF, [] )[ $f ] ?? [] );
		wp_send_json_success( [
			'file'     => $f,
			'name'     => wp_strip_all_tags( $d['Name'] ),
			'version'  => $d['Version'],
			'author'   => wp_strip_all_tags( $d['AuthorName'] ?: $d['Author'] ),
			'uri'      => esc_url_raw( $d['PluginURI'] ),
			'desc'     => wp_strip_all_tags( $d['Description'] ),
			'active'   => is_plugin_active( $f ),
			'new'      => isset( $upd->response[ $f ] ) ? (string) $upd->response[ $f ]->new_version : '',
			'front'    => self::total( $perf, 'f' ),
			'admin'    => self::total( $perf, 'a' ),
			'size'     => self::size( self::sizes( [ $f ] )[ $f ] ?? 0 ),
			'path'     => 'wp-content/plugins/' . $f,
			'slug'     => $slug,
			'org'      => $org,
			'backups'  => array_map( function ( $b ) {
				return [ 'id' => $b['id'], 'version' => $b['version'], 'when' => human_time_diff( $b['time'] ) . ' ago', 'size' => self::size( $b['size'] ) ];
			}, self::backups( $f ) ),
			'requires' => [ 'wp' => (string) ( $d['RequiresWP'] ?? '' ), 'php' => (string) ( $d['RequiresPHP'] ?? '' ) ],
		] );
	}

	/** Put back a kept copy (id) or an older version from WordPress.org (version). */
	static function ajax_rollback() {
		self::check( 'update_plugins' );
		self::long_job();
		$files = self::files();
		if ( ! $files ) {
			self::reply( false, [ 'message' => 'That plugin is no longer installed.' ] );
		}
		$f  = $files[0];
		$id = sanitize_file_name( wp_unslash( $_POST['id'] ?? '' ) ); // phpcs:ignore
		$v  = preg_replace( '/[^0-9a-z.\-]/i', '', (string) wp_unslash( $_POST['version'] ?? '' ) ); // phpcs:ignore
		$was = get_plugins()[ $f ]['Version'] ?? '';
		if ( $id ) {
			$r = self::restore( $f, $id );
		} elseif ( $v ) {
			$upd  = self::updates();
			$slug = $upd->response[ $f ]->slug ?? ( $upd->no_update[ $f ]->slug ?? '' );
			if ( ! $slug ) {
				self::reply( false, [ 'message' => 'Older versions are only available for plugins from WordPress.org.' ] );
			}
			$r = self::install_version( $f, 'https://downloads.wordpress.org/plugin/' . rawurlencode( $slug ) . '.' . rawurlencode( $v ) . '.zip' );
		} else {
			self::reply( false, [ 'message' => 'Pick a version to go back to.' ] );
		}
		if ( is_wp_error( $r ) ) {
			self::reply( false, [ 'message' => $r->get_error_message() ] );
		}
		wp_clean_plugins_cache();
		wp_update_plugins(); // so the version just left shows as an update again
		delete_transient( 'ce_pm_sizes' );
		self::reply( true, [ 'from' => $was, 'version' => get_plugins()[ $f ]['Version'] ?? '', 'backups' => count( self::backups( $f ) ) ] );
	}

	/** Ask for a performance sample of the site and the admin now (the browser fetches both urls). */
	static function ajax_measure() {
		self::check( 'activate_plugins' );
		self::timer_sync( true );
		wp_send_json_success( [ 'urls' => [ add_query_arg( 'ce_pm_measure', self::key(), home_url( '/' ) ), add_query_arg( 'ce_pm_measure', self::key(), admin_url( 'index.php' ) ) ] ] );
	}

	/* ============================================================ performance */

	static function key() {
		$k = get_option( self::KEY );
		if ( ! $k ) {
			$k = wp_generate_password( 20, false );
			update_option( self::KEY, $k, false );
		}
		return $k;
	}

	/** The must-use timer exists exactly while Plugin Manager is on. */
	static function timer_sync( $force = false ) {
		if ( ! $force && ( wp_doing_ajax() || ! current_user_can( 'activate_plugins' ) ) ) {
			return;
		}
		$dir  = defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins';
		$path = $dir . '/' . self::TIMER;
		$want = self::timer_source();
		if ( file_exists( $path ) && md5_file( $path ) === md5( $want ) ) {
			return;
		}
		if ( ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) || ! wp_is_writable( $dir ) ) {
			return;
		}
		@file_put_contents( $path, $want, LOCK_EX ); // phpcs:ignore
	}

	static function timer_remove() {
		$path = ( defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins' ) . '/' . self::TIMER;
		if ( file_exists( $path ) ) {
			@unlink( $path ); // phpcs:ignore
		}
	}

	/**
	 * The must-use timer. On one ordinary page view in ten it times how long each plugin's files take to load
	 * (cheap: two hooks). When the Plugins screen asks ("Measure now", with a secret key) it also times every
	 * hook callback and charges it to the plugin it belongs to, counting only its own time (a callback that
	 * fires another plugin's hooks isn't charged for them). That second part costs a little, so it only runs
	 * on the six requests a measurement makes.
	 */
	static function timer_source() {
		return <<<'PHP'
<?php
/**
 * Plugin Name: Core Essentials plugin timer
 * Description: Measures how long each plugin takes, on a sample of page views and when you select Measure now, for Core Essentials' Plugin Manager. Removed automatically when Plugin Manager is switched off.
 * Version: 3
 */
if ( ! defined( 'ABSPATH' ) || ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'DOING_CRON' ) && DOING_CRON ) || ( defined( 'WP_INSTALLING' ) && WP_INSTALLING ) || ( defined( 'DOING_AJAX' ) && DOING_AJAX ) ) {
	return;
}
$ce_pt_ask = isset( $_GET['ce_pm_measure'] ) ? (string) $_GET['ce_pm_measure'] : '';
if ( '' === $ce_pt_ask && 1 !== mt_rand( 1, 10 ) ) {
	return;
}
$GLOBALS['ce_pt'] = array( 't' => microtime( true ), 'm' => memory_get_usage(), 'p' => array(), 'h' => array(), 'n' => array(), 'ask' => $ce_pt_ask );
// WordPress registers its own post types between the must-use plugins and the first plugin: don't charge that to the first plugin.
add_action( 'registered_post_type', function () {
	if ( ! isset( $GLOBALS['_wp_plugin_file'] ) && empty( $GLOBALS['ce_pt']['p'] ) ) {
		$GLOBALS['ce_pt']['t'] = microtime( true );
		$GLOBALS['ce_pt']['m'] = memory_get_usage();
	}
}, 99999 );
$ce_pt_mark = function ( $file ) {
	global $ce_pt;
	$t = microtime( true );
	$m = memory_get_usage();
	$ce_pt['p'][ plugin_basename( $file ) ] = array( ( $t - $ce_pt['t'] ) * 1000, max( 0, $m - $ce_pt['m'] ) );
	$ce_pt['t'] = $t;
	$ce_pt['m'] = $m;
};
add_action( 'plugin_loaded', $ce_pt_mark, -99999 );
add_action( 'network_plugin_loaded', $ce_pt_mark, -99999 );
if ( '' !== $ce_pt_ask ) {
	add_action( 'plugins_loaded', function () {
		global $ce_pt;
		if ( ! hash_equals( (string) get_option( 'ce_pm_key' ), $ce_pt['ask'] ) ) {
			return;
		}
		$own  = array(); // plugin folder => plugin file
		foreach ( array_keys( $ce_pt['p'] ) as $f ) {
			$own[ strtok( $f, '/' ) ] = $f;
		}
		$GLOBALS['ce_pt_who'] = array();
		$GLOBALS['ce_pt_stk'] = array();
		// What the wrapper itself costs per call, so it can be taken off each plugin's hook time.
		$noop = function () {
			return null;
		};
		$wrap = function () use ( $noop ) {
			$GLOBALS['ce_pt_stk'][] = 0.0;
			$t = microtime( true );
			try {
				return call_user_func_array( $noop, func_get_args() );
			} finally {
				$d = ( microtime( true ) - $t ) * 1000;
				array_pop( $GLOBALS['ce_pt_stk'] );
			}
		};
		$t0 = microtime( true );
		for ( $i = 0; $i < 300; $i++ ) {
			call_user_func_array( $wrap, array( 1 ) );
		}
		$t1 = microtime( true );
		for ( $i = 0; $i < 300; $i++ ) {
			call_user_func_array( $noop, array( 1 ) );
		}
		$ce_pt['oh'] = max( 0, ( ( $t1 - $t0 ) - ( microtime( true ) - $t1 ) ) * 1000 / 300 );
		$who = function ( $cb ) use ( $own ) {
			try {
				if ( is_string( $cb ) && strpos( $cb, '::' ) ) {
					$cb = explode( '::', $cb, 2 );
				}
				$r = is_array( $cb ) ? new ReflectionMethod( $cb[0], $cb[1] ) : ( is_object( $cb ) && ! $cb instanceof Closure ? new ReflectionMethod( $cb, '__invoke' ) : new ReflectionFunction( $cb ) );
				$file = wp_normalize_path( (string) $r->getFileName() );
			} catch ( Throwable $e ) {
				return '';
			}
			$rel = plugin_basename( $file ); // follows symlinked plugin folders, like WordPress does
			if ( '' === $file || ltrim( $file, '/' ) === $rel ) {
				return '';
			}
			$top = strtok( $rel, '/' );
			return isset( $own[ $top ] ) ? $own[ $top ] : '';
		};
		// Wrap each callback the first time its hook fires. The array key stays, so remove_action() still works.
		add_action( 'all', function ( $tag ) use ( $who ) {
			global $wp_filter;
			if ( empty( $wp_filter[ $tag ] ) ) {
				return;
			}
			foreach ( $wp_filter[ $tag ]->callbacks as $prio => $cbs ) {
				foreach ( $cbs as $key => $c ) {
					if ( isset( $c['ce_pt'] ) ) {
						continue;
					}
					$k = is_string( $key ) ? $key : (string) $key;
					if ( ! isset( $GLOBALS['ce_pt_who'][ $k ] ) ) {
						$GLOBALS['ce_pt_who'][ $k ] = $who( $c['function'] );
					}
					$p = $GLOBALS['ce_pt_who'][ $k ];
					if ( '' === $p ) {
						$wp_filter[ $tag ]->callbacks[ $prio ][ $key ]['ce_pt'] = 1;
						continue;
					}
					$fn = $c['function'];
					$wp_filter[ $tag ]->callbacks[ $prio ][ $key ]['ce_pt']    = 1;
					$wp_filter[ $tag ]->callbacks[ $prio ][ $key ]['function'] = function () use ( $fn, $p ) {
						global $ce_pt;
						$GLOBALS['ce_pt_stk'][] = 0.0;
						$t = microtime( true );
						try {
							return call_user_func_array( $fn, func_get_args() );
						} finally {
							$d     = ( microtime( true ) - $t ) * 1000;
							$inner = array_pop( $GLOBALS['ce_pt_stk'] );
							$ce_pt['h'][ $p ] = ( isset( $ce_pt['h'][ $p ] ) ? $ce_pt['h'][ $p ] : 0 ) + max( 0, $d - $inner );
							$ce_pt['n'][ $p ] = ( isset( $ce_pt['n'][ $p ] ) ? $ce_pt['n'][ $p ] : 0 ) + 1;
							if ( $GLOBALS['ce_pt_stk'] ) {
								$GLOBALS['ce_pt_stk'][ count( $GLOBALS['ce_pt_stk'] ) - 1 ] += $d;
							}
						}
					};
				}
			}
		} );
	}, -99999 );
}
add_action( 'shutdown', function () {
	global $ce_pt;
	if ( empty( $ce_pt['p'] ) || ! function_exists( 'get_option' ) ) {
		return;
	}
	if ( '' !== $ce_pt['ask'] && ! hash_equals( (string) get_option( 'ce_pm_key' ), $ce_pt['ask'] ) ) {
		return;
	}
	$o = get_option( 'ce_plugin_perf', array() );
	$o = is_array( $o ) ? $o : array();
	if ( '' === $ce_pt['ask'] && isset( $o['t'] ) && time() - (int) $o['t'] < 60 ) {
		return; // at most one write a minute from ordinary traffic
	}
	$side = is_admin() ? 'a' : 'f';
	foreach ( $ce_pt['p'] as $file => $v ) {
		$old = isset( $o[ $file ][ $side ] ) ? $o[ $file ][ $side ] : null;
		$o[ $file ][ $side ] = $old ? array( round( $old[0] * 0.7 + $v[0] * 0.3, 3 ), (int) ( $old[1] * 0.7 + $v[1] * 0.3 ), min( 999, $old[2] + 1 ) ) : array( round( $v[0], 3 ), (int) $v[1], 1 );
		if ( '' !== $ce_pt['ask'] ) {
			$h   = isset( $ce_pt['h'][ $file ] ) ? max( 0, $ce_pt['h'][ $file ] - ( isset( $ce_pt['n'][ $file ] ) ? $ce_pt['n'][ $file ] : 0 ) * ( isset( $ce_pt['oh'] ) ? $ce_pt['oh'] : 0 ) ) : 0;
			$old = isset( $o[ $file ][ 'h' . $side ] ) ? $o[ $file ][ 'h' . $side ] : null;
			$o[ $file ][ 'h' . $side ] = array( round( $old ? $old[0] * 0.5 + $h * 0.5 : $h, 3 ) );
		}
	}
	$o['t'] = time();
	update_option( 'ce_plugin_perf', $o, false );
}, 0 );
PHP;
	}

	/* ============================================================== rollbacks */

	static function backup_dir() {
		$root = CE_Files::root();
		if ( is_wp_error( $root ) ) {
			return $root;
		}
		$dir = $root['dir'] . 'plugin-rollback/';
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'dir', 'The rollback folder could not be created.' );
		}
		CE_Files::protect( $dir );
		return $dir;
	}

	/** Kept copies for a plugin, newest first: [ id, version, time, size, path ]. */
	static function backups( $file ) {
		$list = get_option( 'ce_pm_backups', [] );
		$out  = [];
		foreach ( (array) ( $list[ $file ] ?? [] ) as $b ) {
			if ( ! empty( $b['path'] ) && file_exists( $b['path'] ) ) {
				$out[] = $b;
			}
		}
		usort( $out, function ( $a, $b ) {
			return $b['time'] <=> $a['time'];
		} );
		return $out;
	}

	private static function save_backups( $file, $list ) {
		$all = get_option( 'ce_pm_backups', [] );
		$all = is_array( $all ) ? $all : [];
		if ( $list ) {
			$all[ $file ] = array_values( $list );
		} else {
			unset( $all[ $file ] );
		}
		update_option( 'ce_pm_backups', $all, false );
	}

	static function drop_backups( $file ) {
		foreach ( self::backups( $file ) as $b ) {
			@unlink( $b['path'] ); // phpcs:ignore
		}
		self::save_backups( $file, [] );
	}

	/** Disk used by all kept copies (from the list, no folder scan). */
	static function stored() {
		$n = 0;
		foreach ( (array) get_option( 'ce_pm_backups', [] ) as $list ) {
			foreach ( (array) $list as $b ) {
				$n += (int) ( $b['size'] ?? 0 );
			}
		}
		return $n;
	}

	/**
	 * Tidy the rollback folder, at most once a day (or when forced after an update):
	 * forget plugins that are gone (deleted by FTP, say), drop copies older than MAX_AGE and keep the whole
	 * folder under MAX_ALL — never a plugin's newest copy, which is the one a bad update needs — and remove
	 * zips nothing points at (an update that died half way). Timings of uninstalled plugins go too.
	 */
	static function sweep( $force = false ) {
		if ( ! $force && get_transient( 'ce_pm_swept' ) ) {
			return;
		}
		set_transient( 'ce_pm_swept', 1, DAY_IN_SECONDS );
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$installed = get_plugins();
		$all       = get_option( 'ce_pm_backups', [] );
		$all       = is_array( $all ) ? $all : [];
		$keep      = [];
		$extra     = []; // copies that may go if the folder is too big: [ time, file, index ]
		foreach ( $all as $file => $list ) {
			$list = array_values( array_filter( (array) $list, function ( $b ) {
				return ! empty( $b['path'] ) && file_exists( $b['path'] );
			} ) );
			usort( $list, function ( $a, $b ) {
				return $b['time'] <=> $a['time'];
			} );
			foreach ( $list as $i => $b ) {
				$gone = ! isset( $installed[ $file ] );
				$old  = $i > 0 && time() - (int) $b['time'] > self::MAX_AGE;
				if ( $gone || $old || $i >= self::KEEP ) {
					@unlink( $b['path'] ); // phpcs:ignore
					continue;
				}
				$keep[ $file ][] = $b;
				if ( $i > 0 ) {
					$extra[] = [ (int) $b['time'], $file, $b['id'] ];
				}
			}
		}
		$total = 0;
		foreach ( $keep as $list ) {
			foreach ( $list as $b ) {
				$total += (int) $b['size'];
			}
		}
		usort( $extra, function ( $a, $b ) {
			return $a[0] <=> $b[0]; // oldest first
		} );
		foreach ( $extra as $x ) {
			if ( $total <= self::MAX_ALL ) {
				break;
			}
			foreach ( $keep[ $x[1] ] as $i => $b ) {
				if ( $b['id'] === $x[2] ) {
					@unlink( $b['path'] ); // phpcs:ignore
					$total -= (int) $b['size'];
					unset( $keep[ $x[1] ][ $i ] );
				}
			}
			$keep[ $x[1] ] = array_values( $keep[ $x[1] ] );
		}
		if ( $keep !== $all ) {
			update_option( 'ce_pm_backups', $keep, false );
		}
		// Zips nobody points at, left by an update that was cut off. Skip fresh ones: a copy may be being written.
		$dir = self::backup_dir();
		if ( ! is_wp_error( $dir ) ) {
			$known = [];
			foreach ( $keep as $list ) {
				foreach ( $list as $b ) {
					$known[ basename( $b['path'] ) ] = true;
				}
			}
			foreach ( (array) glob( $dir . '*.zip' ) as $z ) {
				if ( ! isset( $known[ basename( $z ) ] ) && time() - (int) @filemtime( $z ) > HOUR_IN_SECONDS ) { // phpcs:ignore
					@unlink( $z ); // phpcs:ignore
				}
			}
		}
		$perf = get_option( self::PERF, [] );
		if ( is_array( $perf ) ) {
			self::drop_perf( array_diff( array_keys( $perf ), array_merge( array_keys( $installed ), [ 't' ] ) ) );
		}
	}

	/** Plugin Manager switched off: its copies and timings have no screen any more, so they go. */
	static function purge() {
		foreach ( array_keys( (array) get_option( 'ce_pm_backups', [] ) ) as $f ) {
			self::drop_backups( $f );
		}
		delete_option( 'ce_pm_backups' );
		delete_option( self::PERF );
		delete_transient( 'ce_pm_sizes' );
		delete_transient( 'ce_pm_swept' );
		self::timer_remove();
	}

	/** upgrader_pre_install: zip the version about to be replaced. Never blocks the update. */
	static function before_update( $ret, $extra ) {
		if ( self::$restoring || empty( $extra['plugin'] ) || is_wp_error( $ret ) ) {
			return $ret;
		}
		if ( empty( self::$backed[ (string) $extra['plugin'] ] ) ) { // this screen copies it earlier, outside maintenance mode
			self::backup( (string) $extra['plugin'] );
		}
		return $ret;
	}

	/** Keep a zip of a plugin's current version, so a bad update can be undone. */
	static function backup( $file ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return;
		}
		$all  = get_plugins();
		if ( ! isset( $all[ $file ] ) ) {
			return;
		}
		$src = '.' === dirname( $file ) ? WP_PLUGIN_DIR . '/' . $file : WP_PLUGIN_DIR . '/' . dirname( $file );
		if ( ! file_exists( $src ) || ( is_dir( $src ) && self::dir_size( $src ) > self::MAX_ZIP ) ) {
			return;
		}
		$dir = self::backup_dir();
		if ( is_wp_error( $dir ) ) {
			return;
		}
		$ver = preg_replace( '/[^0-9a-z.\-]/i', '', (string) $all[ $file ]['Version'] ) ?: 'unknown';
		$id  = sanitize_file_name( str_replace( '/', '_', dirname( $file ) ) . '-' . $ver . '-' . time() . '-' . wp_generate_password( 6, false ) ) . '.zip';
		$zip = new ZipArchive();
		if ( true !== $zip->open( $dir . $id, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			return;
		}
		if ( is_dir( $src ) ) {
			$base = dirname( $src );
			$it   = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $src, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST );
			foreach ( $it as $f ) {
				$rel = ltrim( str_replace( '\\', '/', substr( $f->getPathname(), strlen( $base ) ) ), '/' );
				if ( $f->isDir() ) {
					$zip->addEmptyDir( $rel );
				} elseif ( $zip->addFile( $f->getPathname(), $rel ) && method_exists( $zip, 'setCompressionName' ) ) {
					$zip->setCompressionName( $rel, ZipArchive::CM_DEFLATE, 1 ); // fastest level: a big plugin zips in a fraction of the time
				}
			}
		} else {
			$zip->addFile( $src, basename( $src ) );
		}
		if ( ! $zip->close() || ! @filesize( $dir . $id ) ) { // phpcs:ignore -- a disk that filled up mid-copy
			@unlink( $dir . $id ); // phpcs:ignore
			return;
		}
		$list = array_values( array_filter( self::backups( $file ), function ( $b ) use ( $ver, $dir, $id ) {
			if ( $b['version'] !== $ver ) {
				return true;
			}
			@unlink( $b['path'] ); // phpcs:ignore -- one copy per version is enough
			return false;
		} ) );
		array_unshift( $list, [ 'id' => $id, 'version' => $ver, 'time' => time(), 'size' => (int) @filesize( $dir . $id ), 'path' => $dir . $id ] ); // phpcs:ignore
		foreach ( array_slice( $list, self::KEEP ) as $old ) {
			@unlink( $old['path'] ); // phpcs:ignore
		}
		self::save_backups( $file, array_slice( $list, 0, self::KEEP ) );
	}

	/** upgrader_process_complete: load the site once per updated plugin; a critical error puts the old version back. */
	static function after_update( $upgrader, $extra ) {
		if ( self::$restoring || 'plugin' !== ( $extra['type'] ?? '' ) || 'update' !== ( $extra['action'] ?? '' ) ) {
			return;
		}
		delete_transient( 'ce_pm_sizes' );
		self::sweep( true );
		$files = ! empty( $extra['plugins'] ) ? (array) $extra['plugins'] : ( ! empty( $extra['plugin'] ) ? [ $extra['plugin'] ] : [] );
		$files = array_filter( $files, 'is_plugin_active' );
		if ( ! $files || ! apply_filters( 'ce_pm_check_after_update', true ) ) {
			return;
		}
		$err = self::health();
		if ( ! $err ) {
			return;
		}
		// Something now breaks the site. Put back every plugin this run updated that has a copy.
		foreach ( $files as $f ) {
			$b = self::backups( $f );
			if ( ! $b ) {
				continue;
			}
			$new = get_plugins()[ $f ]['Version'] ?? '';
			if ( ! is_wp_error( self::restore( $f, $b[0]['id'] ) ) ) {
				// The check's own crash was recorded against the plugin; the version that crashed is gone.
				if ( function_exists( 'wp_paused_plugins' ) ) {
					wp_paused_plugins()->delete( strtok( $f, '/' ) );
				}
				$log   = get_option( self::ROLLED, [] );
				$log   = is_array( $log ) ? $log : [];
				$log[] = [ 'file' => $f, 'name' => get_plugins()[ $f ]['Name'] ?? $f, 'bad' => $new, 'back' => $b[0]['version'], 'why' => $err, 'time' => time() ];
				update_option( self::ROLLED, array_slice( $log, -10 ), false );
			}
		}
	}

	/**
	 * Load the home page and the admin the way WordPress's plugin editor does, and return the critical error
	 * either one ends in ('' when both load). A loopback that can't connect is not treated as an error.
	 */
	static function health() {
		$key   = md5( wp_generate_password( 20, false ) );
		$nonce = wp_generate_password( 16, false );
		set_transient( 'scrape_key_' . $key, $nonce, 60 );
		$args = [ 'timeout' => 20, 'headers' => [ 'Cache-Control' => 'no-cache' ], 'sslverify' => apply_filters( 'https_local_ssl_verify', false ), 'cookies' => wp_unslash( $_COOKIE ) ]; // phpcs:ignore
		$q    = [ 'wp_scrape_key' => $key, 'wp_scrape_nonce' => $nonce ];
		$out  = '';
		foreach ( [ admin_url(), home_url( '/' ) ] as $url ) {
			$r = wp_remote_get( add_query_arg( $q, $url ), $args );
			if ( is_wp_error( $r ) ) {
				continue;
			}
			$body = wp_remote_retrieve_body( $r );
			$a    = strpos( $body, "###### wp_scraping_result_start:$key ######" );
			$b    = strpos( $body, "###### wp_scraping_result_end:$key ######" );
			if ( false === $a || false === $b ) {
				if ( (int) wp_remote_retrieve_response_code( $r ) >= 500 ) {
					$out = 'The site returned an error (' . (int) wp_remote_retrieve_response_code( $r ) . ').';
					break;
				}
				continue;
			}
			$res = json_decode( trim( substr( $body, $a + strlen( "###### wp_scraping_result_start:$key ######" ), $b - $a - strlen( "###### wp_scraping_result_start:$key ######" ) ) ), true );
			if ( is_array( $res ) && isset( $res['message'] ) && ! isset( $res['code'] ) ) {
				$out = trim( preg_replace( '/\s*Stack trace:.*$/s', '', wp_strip_all_tags( $res['message'] ) ) ) . ( isset( $res['file'] ) ? ' (' . $res['file'] . ':' . (int) ( $res['line'] ?? 0 ) . ')' : '' );
				break;
			}
		}
		delete_transient( 'scrape_key_' . $key );
		return mb_substr( $out, 0, 400 );
	}

	/** Replace a plugin's files with a kept copy. */
	static function restore( $file, $id ) {
		$b = null;
		foreach ( self::backups( $file ) as $x ) {
			if ( $x['id'] === $id ) {
				$b = $x;
			}
		}
		if ( ! $b ) {
			return new WP_Error( 'missing', 'That copy is no longer kept.' );
		}
		return self::install_version( $file, $b['path'] );
	}

	/** Install a package (a kept zip or a WordPress.org download) over a plugin, keeping it active. */
	private static function install_version( $file, $package ) {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( 'direct' !== get_filesystem_method() ) {
			return new WP_Error( 'fs', 'Rolling back needs direct file access on this server.' );
		}
		$active = is_plugin_active( $file );
		$was    = get_plugins()[ $file ]['Version'] ?? '';
		$keep   = ! self::$restoring && ! preg_match( '#^https?://#', $package ); // installing a kept copy: don't keep the bad one
		self::$restoring = $keep;
		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = new Plugin_Upgrader( $skin );
		$upgrader->init();
		$upgrader->upgrade_strings();
		add_filter( 'upgrader_package_options', $opts = function ( $o ) use ( $file, $package ) {
			$o['package']           = $package;
			$o['clear_destination'] = true;
			$o['abort_if_destination_exists'] = false;
			$o['hook_extra']        = [ 'plugin' => $file, 'type' => 'plugin', 'action' => 'update', 'temp_backup' => [ 'slug' => dirname( $file ), 'src' => WP_PLUGIN_DIR, 'dir' => 'plugins' ] ];
			return $o;
		} );
		$r = $upgrader->run( [ 'package' => $package, 'destination' => WP_PLUGIN_DIR, 'clear_destination' => true, 'clear_working' => true, 'hook_extra' => [ 'plugin' => $file, 'type' => 'plugin', 'action' => 'update' ] ] );
		remove_filter( 'upgrader_package_options', $opts );
		self::$restoring = false;
		if ( is_wp_error( $r ) || ! $r ) {
			return is_wp_error( $r ) ? $r : new WP_Error( 'failed', wp_strip_all_tags( $skin->get_error_messages() ?: 'The older version could not be installed.' ) );
		}
		wp_clean_plugins_cache();
		if ( $active && ! is_plugin_active( $file ) ) {
			activate_plugin( $file, '', false, true );
		}
		return true;
	}

	private static function last_rollback( $file ) {
		foreach ( array_reverse( (array) get_option( self::ROLLED, [] ) ) as $r ) {
			if ( ( $r['file'] ?? '' ) === $file && time() - (int) $r['time'] < 120 ) {
				return $r;
			}
		}
		return null;
	}

	static function rolled_notice() {
		$log = get_option( self::ROLLED, [] );
		if ( ! $log || ! current_user_can( 'update_plugins' ) ) {
			return;
		}
		if ( isset( $_GET['ce_pm_ack'] ) && wp_verify_nonce( sanitize_key( $_GET['ce_pm_ack'] ), 'ce_pm_ack' ) ) { // phpcs:ignore
			delete_option( self::ROLLED );
			return;
		}
		$r = end( $log );
		echo '<div class="notice notice-warning"><p><strong>Core Essentials rolled back ' . esc_html( $r['name'] ) . '.</strong> Version ' . esc_html( $r['bad'] ) . ' caused a critical error (' . esc_html( $r['why'] ) . '), so ' . esc_html( $r['back'] ) . ' was put back and your site kept working. <a href="' . esc_url( add_query_arg( 'ce_pm_ack', wp_create_nonce( 'ce_pm_ack' ) ) ) . '">Dismiss</a></p></div>';
	}
}
