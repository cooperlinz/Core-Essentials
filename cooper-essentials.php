<?php
/**
 * Plugin Name:       Core Essentials
 * Plugin URI:        https://cooperlinzbach.com/plugins
 * Description:       One plugin for the essentials: SEO, advanced form builder with entries database, user permissions, performance tools, duplicator for posts and media, Media Studio with an image editor, Essentials UI+ (the Essentials interface across the WordPress admin), SMTP, database cleanup, a noise remover for plugin ads and an adaptive cookie consent popup.
 * Version:           3.6.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Cooper Linzbach
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       cooper-essentials
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CE_VERSION', '3.6.0' );
define( 'CE_FILE', __FILE__ );
define( 'CE_DIR', plugin_dir_path( __FILE__ ) );
define( 'CE_URL', plugin_dir_url( __FILE__ ) );
define( 'CE_CACHE_DIR', trailingslashit( WP_CONTENT_DIR ) . 'cache/cooper-essentials/' );

require_once CE_DIR . 'includes/class-ce-core.php';
require_once CE_DIR . 'includes/class-ce-security.php';
require_once CE_DIR . 'includes/class-ce-vault.php';
require_once CE_DIR . 'includes/class-ce-access.php';
// Module classes load on demand, so a switched-off module costs nothing on the front end.
spl_autoload_register( function ( $c ) {
	static $m = [ 'CE_Fonts' => 'fonts', 'CE_SEO' => 'seo', 'CE_Forms' => 'forms', 'CE_Perms' => 'perms', 'CE_Perf' => 'perf', 'CE_Duplicate' => 'duplicate', 'CE_SMTP' => 'smtp', 'CE_Cleanup' => 'cleanup', 'CE_Cookies' => 'cookies', 'CE_Media' => 'media', 'CE_CoreUI' => 'coreui', 'CE_Toolbar' => 'toolbar', 'CE_Home' => 'home', 'CE_Files' => 'files', 'CE_Store' => 'store', 'CE_Noise' => 'noise', 'CE_Tour' => 'tour', 'CE_TwoFactor' => 'twofactor', 'CE_Login' => 'login', 'CE_Lockouts' => 'lockouts', 'CE_Passkeys' => 'passkeys', 'CE_CBOR' => 'passkeys', 'CE_Guard' => 'guard', 'CE_Mailer' => 'mailer', 'CE_Shop' => 'shop', 'CE_Plugins' => 'plugins', 'CE_DB' => 'db', 'CE_Privacy' => 'privacy', 'CE_Art' => 'art', 'CE_Elementor' => 'elementor', 'CE_Accounts' => 'accounts', 'CE_UI' => 'ui' ];
	if ( isset( $m[ $c ] ) ) {
		require_once CE_DIR . 'includes/class-ce-' . $m[ $c ] . '.php';
	}
} );

register_activation_hook( __FILE__, [ 'CE_Install', 'activate' ] );
register_deactivation_hook( __FILE__, [ 'CE_Install', 'deactivate' ] );

CE::boot();
