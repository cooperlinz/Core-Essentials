<?php
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}
// Plugin Manager's must-use timer is code, not data: it always goes.
$ce_timer = ( defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins' ) . '/ce-plugin-timer.php';
if ( file_exists( $ce_timer ) ) {
	@unlink( $ce_timer ); // phpcs:ignore
}
global $wpdb;
if ( ! defined( 'CE_DIR' ) ) {
	define( 'CE_DIR', plugin_dir_path( __FILE__ ) );
}

/** Everything Core keeps for one site. */
function ce_uninstall_site() {
	global $wpdb;
	// Form attachments in private storage go with the entries that own them. Paths are checked before deleting.
	require_once CE_DIR . 'includes/class-ce-core.php';
	require_once CE_DIR . 'includes/class-ce-security.php';
	require_once CE_DIR . 'includes/class-ce-files.php';
	CE_Files::remove_all();
	foreach ( [ 'forms', 'entries', 'mail_log', 'throttle', 'lockouts', 'signins' ] as $t ) {
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}ce_{$t}" ); // phpcs:ignore
	}
	foreach ( [ 'ce_modules', 'ce_db', 'ce_seo', 'ce_perf', 'ce_smtp', 'ce_cleanup', 'ce_cookies', 'ce_perms', 'ce_forms_opt', 'ce_duplicate', 'ce_redirects', 'ce_cookie_stats', 'ce_uninstall', 'ce_coreui', 'ce_media', 'ce_noise', 'ce_smtp_health', 'ce_feature_tour', 'ce_setup', 'ce_whats_new', 'ce_forms_captcha', 'ce_forms_store', 'ce_forms_roots', 'ce_forms_legacy', 'ce_captcha_health', 'ce_vault', 'ce_vault_key', 'ce_security', 'ce_forms_legacy_ix', 'ce_plugin_perf', 'ce_pm_key', 'ce_pm_backups', 'ce_pm_rolled', 'ce_db_log', 'ce_tour_done', 'ce_accounts', 'ce_accounts_log', 'ce_lockouts', 'ce_lockouts_missed' ] as $o ) {
		delete_option( $o );
	}
	$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_ce\\_%' AND meta_key <> '\\_ce\\_original'" ); // phpcs:ignore -- _ce_original points at files still in use
	foreach ( [ 'aic', 'pexels', 'aic_v2', 'pexels_v2' ] as $src ) {
		delete_transient( 'ce_setup_art_' . $src );
	}
	delete_option( 'ce_login_art' );
	delete_option( 'ce_art_pool' );
	delete_option( 'ce_unsplash_status' );
	delete_option( 'ce_unsplash_sent' );
	delete_transient( 'ce_setup_art_unsplash' );
	delete_transient( 'ce_pm_swept' );
	delete_option( 'ce_art_recent' );
	wp_clear_scheduled_hook( 'ce_art_refill' );
	wp_clear_scheduled_hook( 'ce_login_art' );
	$up = wp_upload_dir();
	foreach ( (array) glob( trailingslashit( $up['basedir'] ) . 'ce-login/art-*' ) as $f ) {
		@unlink( $f ); // phpcs:ignore
	}
	@rmdir( trailingslashit( $up['basedir'] ) . 'ce-login' ); // phpcs:ignore
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_ce\\_th\\_%' OR option_name LIKE '\\_transient\\_timeout\\_ce\\_th\\_%' OR option_name LIKE '\\_transient\\_ce\\_pk\\_%' OR option_name LIKE '\\_transient\\_timeout\\_ce\\_pk\\_%'" ); // phpcs:ignore
	// Sign-ins waiting for a code, weather places and personal data requests in progress (all short-lived anyway).
	foreach ( [ 'ce_2fa', 'ce_wx_ip', 'ce_priv_seen', 'ce_priv_mseen' ] as $ce_tp ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_' . $ce_tp . '_' ) . '%', $wpdb->esc_like( '_transient_timeout_' . $ce_tp . '_' ) . '%' ) ); // phpcs:ignore
	}
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'ce\_ctr\_%'" ); // phpcs:ignore -- counters kept in options where the counter table can't be used
	delete_option( 'ce_setup_required' );
	delete_option( 'ce_launch_setup' );
	foreach ( [ 'ce_unread', 'ce_insights', 'ce_wx_place', 'ce_pm_sizes', 'ce_shop_insights' ] as $t ) {
		delete_transient( $t );
	}
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_ce\\_menu\\_css\\_%' OR option_name LIKE '\\_transient\\_timeout\\_ce\\_menu\\_css\\_%'" ); // phpcs:ignore
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_ce\\_pm\\_org\\_%' OR option_name LIKE '\\_transient\\_timeout\\_ce\\_pm\\_org\\_%' OR option_name LIKE '\\_transient\\_ce\\_store\\_info\\_%' OR option_name LIKE '\\_transient\\_timeout\\_ce\\_store\\_info\\_%'" ); // phpcs:ignore
	foreach ( wp_roles()->roles as $slug => $r ) {
		$role = get_role( $slug );
		foreach ( array_keys( $r['capabilities'] ) as $cap ) {
			if ( 0 === strpos( $cap, 'ce_' ) ) {
				$role->remove_cap( $cap );
			}
		}
	}
	// Google fonts saved on this site.
	wp_clear_scheduled_hook( 'ce_fonts_prune' );
	delete_option( 'ce_fonts' );
	delete_option( 'ce_setup_done' );
	$fonts = trailingslashit( $up['basedir'] ) . 'ce-fonts';
	if ( is_dir( $fonts ) ) {
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $fonts, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $f ) {
			$f->isDir() ? @rmdir( $f->getPathname() ) : @unlink( $f->getPathname() ); // phpcs:ignore
		}
		@rmdir( $fonts ); // phpcs:ignore
	}
}

/** What Core keeps with people's accounts: on a network they are shared by every site. */
function ce_uninstall_users() {
	delete_metadata( 'user', 0, 'ce_seen_news', '', true );
	foreach ( [ 'ce_toolbar', 'ce_dark', 'ce_wx_loc', 'ce_db_history', 'ce_db_unlock' ] as $k ) {
		delete_metadata( 'user', 0, $k, '', true );
	}
	// Sign-in: passkeys, the copied artwork and lockout counters (the throttle table is dropped above).
	foreach ( [ '_ce_passkeys', '_ce_passkey_handle', '_ce_passkey_cred', '_ce_passkey_hix' ] as $k ) {
		delete_metadata( 'user', 0, $k, '', true );
	}
	// Our admin colors go with the plugin: back to WordPress's default.
	global $wpdb;
	$wpdb->query( "UPDATE {$wpdb->usermeta} SET meta_value='modern' WHERE meta_key='admin_color' AND meta_value IN ('ce-muted','ce-frost','ce-evergreen','ce-blackberry','ce-bubblegum')" ); // phpcs:ignore
	delete_metadata( 'user', 0, 'ce_menu_index', '', true );
	delete_metadata( 'user', 0, 'ce_menu_hash', '', true );
}

// Forms, entries and settings stay unless the owner asked for removal (on a network, site by site).
if ( is_multisite() ) {
	$ce_all = true;
	foreach ( get_sites( [ 'fields' => 'ids', 'number' => 0 ] ) as $ce_site ) {
		switch_to_blog( $ce_site );
		if ( get_option( 'ce_uninstall' ) ) {
			ce_uninstall_site();
		} elseif ( get_option( 'ce_modules' ) ) {
			$ce_all = false;
		}
		restore_current_blog();
	}
} else {
	$ce_all = (bool) get_option( 'ce_uninstall' );
	if ( $ce_all ) {
		ce_uninstall_site();
	}
}
if ( ! $ce_all ) {
	return;
}
ce_uninstall_users();
$dir = WP_CONTENT_DIR . '/cache/cooper-essentials';
if ( is_dir( $dir ) ) {
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $it as $f ) {
		$f->isDir() ? @rmdir( $f->getPathname() ) : @unlink( $f->getPathname() ); // phpcs:ignore
	}
	@rmdir( $dir ); // phpcs:ignore
}
