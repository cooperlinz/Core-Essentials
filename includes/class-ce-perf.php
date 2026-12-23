<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CE_Perf {

	static $cacheable = false;

	static function defaults() {
		return [
			'cache' => 0, 'cache_ttl' => 12, 'cache_exclude' => '',
			'minify_html' => 0, 'minify_css' => 0, 'defer_js' => 0, 'defer_exclude' => "jquery\njquery-core\njquery-migrate",
			'async_css' => 0, 'critical_css' => '', 'remove_query' => 0,
			'disable_emoji' => 0, 'disable_embeds' => 0, 'disable_dashicons' => 0, 'remove_jqmigrate' => 0,
			'heartbeat' => 'default', 'browser_cache' => 0, 'gzip' => 0,
			'lazy' => 1, 'webp' => 0, 'webp_serve' => 0, 'webp_quality' => 80, 'jpeg_quality' => 82, 'max_dim' => 0,
			'preconnect' => '', 'preload' => '',
		];
	}

	static function o() {
		return CE::opt( 'perf', self::defaults() );
	}

	/* ------------------------------------------------------------------ init */

	static function init() {
		$o = self::o();
		add_action( 'admin_post_ce_purge', [ __CLASS__, 'purge_action' ] );
		add_action( 'wp_ajax_ce_purge', [ __CLASS__, 'ajax_purge' ] );
		add_action( 'wp_ajax_ce_webp_bulk', [ __CLASS__, 'ajax_webp_bulk' ] );
		add_action( 'wp_ajax_ce_webp_delete', [ __CLASS__, 'ajax_webp_delete' ] );
		add_action( 'admin_bar_menu', [ __CLASS__, 'bar' ], 100 );

		foreach ( [ 'save_post', 'deleted_post', 'comment_post', 'transition_comment_status', 'switch_theme', 'customize_save_after', 'wp_update_nav_menu', 'activated_plugin', 'deactivated_plugin', 'upgrader_process_complete' ] as $h ) {
			add_action( $h, [ __CLASS__, 'purge' ] );
		}
		add_filter( 'big_image_size_threshold', function ( $t ) {
			$m = (int) self::o()['max_dim'];
			return $m > 0 ? $m : $t;
		} );
		add_filter( 'jpeg_quality', function () {
			return (int) self::o()['jpeg_quality'];
		}, 99 );
		add_filter( 'wp_editor_set_quality', function ( $q, $mime ) {
			return 'image/jpeg' === $mime ? (int) self::o()['jpeg_quality'] : $q;
		}, 99, 2 );
		if ( $o['webp'] ) {
			add_filter( 'wp_generate_attachment_metadata', [ __CLASS__, 'on_upload' ], 20, 2 );
			add_action( 'delete_attachment', [ __CLASS__, 'on_delete_attachment' ] );
		}
		if ( 'default' !== $o['heartbeat'] ) {
			add_filter( 'heartbeat_settings', function ( $s ) {
				$s['interval'] = 120;
				return $s;
			} );
			if ( 'disable' === $o['heartbeat'] ) {
				add_action( 'init', function () {
					global $pagenow;
					if ( ! in_array( $pagenow, [ 'post.php', 'post-new.php' ], true ) ) {
						wp_deregister_script( 'heartbeat' );
					}
				}, 1 );
			}
		}
		if ( is_admin() ) {
			return;
		}
		add_action( 'template_redirect', [ __CLASS__, 'start_buffer' ], 0 );
		add_action( 'wp_head', [ __CLASS__, 'head' ], 1 );
		if ( $o['minify_css'] ) {
			add_filter( 'style_loader_src', [ __CLASS__, 'min_css_src' ], 20, 2 );
		}
		if ( $o['defer_js'] ) {
			add_filter( 'script_loader_tag', [ __CLASS__, 'defer' ], 20, 2 );
		}
		if ( $o['async_css'] && trim( $o['critical_css'] ) ) {
			add_filter( 'style_loader_tag', [ __CLASS__, 'async_css' ], 20, 2 );
		}
		if ( $o['remove_query'] ) {
			add_filter( 'script_loader_src', [ __CLASS__, 'strip_ver' ], 30 );
			add_filter( 'style_loader_src', [ __CLASS__, 'strip_ver' ], 30 );
		}
		if ( $o['disable_emoji'] ) {
			remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
			remove_action( 'wp_print_styles', 'print_emoji_styles' );
			remove_filter( 'the_content_feed', 'wp_staticize_emoji' );
			remove_filter( 'comment_text_rss', 'wp_staticize_emoji' );
			remove_filter( 'wp_mail', 'wp_staticize_emoji_for_email' );
		}
		if ( $o['disable_embeds'] ) {
			remove_action( 'wp_head', 'wp_oembed_add_discovery_links' );
			remove_action( 'wp_head', 'wp_oembed_add_host_js' );
			add_action( 'wp_enqueue_scripts', function () {
				wp_dequeue_script( 'wp-embed' );
			}, 100 );
		}
		if ( $o['disable_dashicons'] ) {
			add_action( 'wp_enqueue_scripts', function () {
				if ( ! is_user_logged_in() ) {
					wp_dequeue_style( 'dashicons' );
				}
			}, 100 );
		}
		if ( $o['remove_jqmigrate'] ) {
			add_action( 'wp_default_scripts', function ( $s ) {
				if ( ! empty( $s->registered['jquery'] ) ) {
					$s->registered['jquery']->deps = array_diff( $s->registered['jquery']->deps, [ 'jquery-migrate' ] );
				}
			} );
		}
	}

	/* ------------------------------------------------------------ page cache */

	/** Cookies that mean the visitor sees something personal (logged in, a cart, a password-protected post, a comment draft). */
	static function bypass_cookie( $cookies = null ) {
		$cookies = null === $cookies ? $_COOKIE : $cookies; // phpcs:ignore
		$re      = (string) apply_filters( 'ce_cache_bypass_cookie_pattern', '/^(wordpress_logged_in_|wordpress_sec_|wp-postpass_|comment_author_|wp_woocommerce_session_|woocommerce_items_in_cart|woocommerce_cart_hash|edd_items_in_cart|wp-resetpass-)/' );
		foreach ( array_keys( (array) $cookies ) as $k ) {
			if ( preg_match( $re, (string) $k ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a finished response may be stored for everyone, judged from the headers it is about to send.
	 * Anything private, uncacheable, or that sets a cookie is personal to this visitor.
	 */
	static function response_cacheable( $headers ) {
		foreach ( (array) $headers as $h ) {
			$h = strtolower( (string) $h );
			if ( 0 === strpos( $h, 'set-cookie:' ) ) {
				return false;
			}
			if ( 0 === strpos( $h, 'cache-control:' ) && preg_match( '/\b(private|no-store|no-cache)\b/', $h ) ) {
				return false;
			}
			if ( 0 === strpos( $h, 'pragma:' ) && false !== strpos( $h, 'no-cache' ) ) {
				return false;
			}
			if ( 0 === strpos( $h, 'content-security-policy' ) && false !== strpos( $h, "'nonce-" ) ) {
				return false; // a one-time number for this response only: a stored copy would hand it to everyone
			}
			if ( 0 === strpos( $h, 'vary:' ) && preg_match( '/\b(cookie|authorization|\*)\b/', $h ) ) {
				return false;
			}
		}
		return true;
	}

	static function excluded( $path ) {
		foreach ( preg_split( '/\R/', (string) self::o()['cache_exclude'] ) as $p ) {
			$p = trim( $p );
			if ( $p && fnmatch( $p, $path ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Cached pages are stored under a keyed hash of scheme, host and path, so the files cannot be found or fetched
	 * by guessing a URL, and nothing in a request can steer a write outside the cache folder.
	 */
	static function file_for_request() {
		$host = strtolower( preg_replace( '/[^a-z0-9.\-:]/i', '', $_SERVER['HTTP_HOST'] ?? 'host' ) ); // phpcs:ignore
		$path = (string) wp_parse_url( $_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH ); // phpcs:ignore
		$h    = hash_hmac( 'sha256', ( is_ssl() ? 'https' : 'http' ) . '|' . $host . '|' . $path, wp_salt( 'nonce' ) . 'ce-page-cache' );
		return CE_CACHE_DIR . 'pages/' . substr( $h, 0, 2 ) . '/' . $h . '.html';
	}

	static function request_ok() {
		if ( 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! empty( $_SERVER['QUERY_STRING'] ) || self::bypass_cookie() ) { // phpcs:ignore
			return false;
		}
		if ( ! empty( $_SERVER['HTTP_AUTHORIZATION'] ) || ! empty( $_SERVER['PHP_AUTH_USER'] ) || ! empty( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) { // phpcs:ignore
			return false; // HTTP authentication: the response may be for this user only
		}
		if ( defined( 'DOING_AJAX' ) || defined( 'DOING_CRON' ) || defined( 'REST_REQUEST' ) || defined( 'WP_CLI' ) || defined( 'DONOTCACHEPAGE' ) ) {
			return false;
		}
		$uri = $_SERVER['REQUEST_URI'] ?? ''; // phpcs:ignore
		if ( preg_match( '#/(wp-admin|wp-login|wp-json|xmlrpc|wp-cron|wp-signup|wp-activate)#', $uri ) ) {
			return false;
		}
		return ! self::excluded( (string) wp_parse_url( $uri, PHP_URL_PATH ) );
	}

	static function serve_cache() {
		if ( is_admin() || ! CE::enabled( 'perf' ) ) {
			return;
		}
		$o = get_option( 'ce_perf' );
		if ( empty( $o['cache'] ) || ! self::request_ok() ) {
			return;
		}
		$f   = self::file_for_request();
		$ttl = max( 1, (int) ( $o['cache_ttl'] ?? 12 ) ) * HOUR_IN_SECONDS;
		if ( is_readable( $f ) && ( time() - filemtime( $f ) ) < $ttl ) {
			$h    = fopen( $f, 'rb' ); // phpcs:ignore
			$head = $h ? (string) fgets( $h ) : '';
			if ( 0 !== strpos( $head, self::HEAD ) ) {
				$h && fclose( $h ); // phpcs:ignore
				return; // written by an older version: make it again
			}
			header( 'Content-Type: text/html; charset=UTF-8' );
			$seen = [];
			foreach ( (array) json_decode( substr( $head, strlen( self::HEAD ) ), true ) as $line ) {
				$n = strtolower( (string) strtok( (string) $line, ':' ) );
				header( (string) $line, ! isset( $seen[ $n ] ) ); // replaces one sent already; a page can send several of the same
				$seen[ $n ] = 1;
			}
			header( 'X-Core-Cache: HIT' );
			fpassthru( $h ); // phpcs:ignore
			exit;
		}
	}

	/** First line of a stored page, followed by its headers as JSON. */
	const HEAD = 'CE-PAGE-1 ';

	/**
	 * The headers a stored page keeps. A cached page is sent before other plugins run, so without this the security
	 * headers they add (a content policy, HTTPS only, no framing, noindex) would be missing from every cached visit.
	 */
	static function keep_headers( $headers ) {
		$names = [ 'content-security-policy', 'content-security-policy-report-only', 'strict-transport-security', 'x-frame-options', 'x-content-type-options', 'x-xss-protection', 'referrer-policy', 'permissions-policy', 'feature-policy', 'cross-origin-opener-policy', 'cross-origin-embedder-policy', 'cross-origin-resource-policy', 'x-permitted-cross-domain-policies', 'reporting-endpoints', 'report-to', 'nel', 'x-robots-tag', 'link', 'content-language', 'x-pingback' ];
		/** Lowercase names of the response headers that cached pages keep. */
		$names = (array) apply_filters( 'ce_cache_keep_headers', $names );
		return array_values( array_filter( (array) $headers, function ( $h ) use ( $names ) {
			return in_array( strtolower( trim( (string) strtok( (string) $h, ':' ) ) ), $names, true );
		} ) );
	}

	static function can_cache() {
		$o = self::o();
		if ( ! $o['cache'] || ! self::request_ok() ) {
			return false;
		}
		if ( is_404() || is_search() || is_feed() || is_preview() || is_user_logged_in() || is_robots() || is_trackback() ) {
			return false;
		}
		// Shop pages are personal even for guests.
		foreach ( [ 'is_cart', 'is_checkout', 'is_account_page', 'edd_is_checkout' ] as $fn ) {
			if ( function_exists( $fn ) && $fn() ) {
				return false;
			}
		}
		if ( is_singular() && ( post_password_required() || CE_Access::is_restricted( get_queried_object_id() ) ) ) {
			return false;
		}
		return (bool) apply_filters( 'ce_cache_can_cache', true );
	}

	static function start_buffer() {
		if ( is_admin() || wp_doing_ajax() || is_feed() || is_robots() || is_trackback() || is_preview() || ( function_exists( 'is_customize_preview' ) && is_customize_preview() ) ) {
			return;
		}
		$o = self::o();
		if ( ! ( $o['cache'] || $o['minify_html'] || $o['lazy'] || $o['webp_serve'] ) ) {
			return;
		}
		self::$cacheable = self::can_cache();
		ob_start( [ __CLASS__, 'buffer' ] );
	}

	static function buffer( $html ) {
		if ( strlen( $html ) < 255 || false === stripos( $html, '</html>' ) || false === stripos( $html, '<html' ) ) {
			return $html;
		}
		$o = self::o();
		if ( $o['lazy'] ) {
			$html = self::lazy( $html );
		}
		if ( $o['webp_serve'] ) {
			$html = self::webp_urls( $html );
		}
		if ( $o['minify_html'] ) {
			$html = self::minify_html( $html );
		}
		if ( self::$cacheable && self::still_cacheable() ) {
			self::write_cache( $html . "\n<!-- Cached by Core Essentials " . gmdate( 'Y-m-d H:i' ) . ' UTC -->' );
		}
		return $html;
	}

	/**
	 * The final check, after the page has been built: things decided during rendering (a login, a cookie, a
	 * no-cache header, DONOTCACHEPAGE, a restricted item anywhere on the page) still stop it being cached.
	 */
	static function still_cacheable() {
		if ( 200 !== http_response_code() || defined( 'DONOTCACHEPAGE' ) || is_user_logged_in() ) {
			return false;
		}
		if ( CE_Access::$touched ) {
			return false;
		}
		return self::response_cacheable( headers_list() );
	}

	static function ensure_dir() {
		if ( ! is_dir( CE_CACHE_DIR ) ) {
			wp_mkdir_p( CE_CACHE_DIR );
			@file_put_contents( CE_CACHE_DIR . 'index.php', "<?php // Silence is golden.\n" ); // phpcs:ignore
			@file_put_contents( CE_CACHE_DIR . '.htaccess', "Options -Indexes\n<FilesMatch \"\\.(php)$\">\nRequire all denied\n</FilesMatch>\n" ); // phpcs:ignore
		}
		// Cached pages are only ever served by PHP (serve_cache), never directly. min/ stays public: it holds CSS.
		$pages = CE_CACHE_DIR . 'pages/';
		if ( ! is_dir( $pages ) ) {
			wp_mkdir_p( $pages );
		}
		if ( ! file_exists( $pages . '.htaccess' ) ) {
			@file_put_contents( $pages . '.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n" ); // phpcs:ignore
			@file_put_contents( $pages . 'index.php', "<?php\nhttp_response_code( 404 );\n" ); // phpcs:ignore
		}
	}

	static function write_cache( $html ) {
		self::ensure_dir();
		$f = self::file_for_request();
		if ( wp_mkdir_p( dirname( $f ) ) ) {
			self::put( $f, self::HEAD . wp_json_encode( self::keep_headers( headers_list() ) ) . "\n" . $html );
		}
	}

	/** Write a file somebody may be reading: complete under another name first, then swapped in, so nobody gets half of it. */
	private static function put( $file, $data ) {
		$tmp = $file . '.' . bin2hex( random_bytes( 6 ) ) . '.tmp';
		if ( strlen( $data ) !== @file_put_contents( $tmp, $data ) || ! @rename( $tmp, $file ) ) { // phpcs:ignore
			@unlink( $tmp ); // phpcs:ignore -- the disk is full, or the folder isn't ours to write in
		}
	}

	/** Empty the page cache. Keeps the folder's protection files unless $all (used on upgrade and deactivation). */
	static function purge( $all = false ) {
		$dir = CE_CACHE_DIR . 'pages';
		$n   = 0;
		if ( is_dir( $dir ) ) {
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
			foreach ( $it as $f ) {
				if ( $f->isDir() ) {
					@rmdir( $f->getPathname() ); // phpcs:ignore
				} elseif ( $all || ! in_array( $f->getFilename(), [ '.htaccess', 'index.php' ], true ) || dirname( $f->getPathname() ) !== $dir ) {
					@unlink( $f->getPathname() ); // phpcs:ignore
					$n++;
				}
			}
		}
		return $n;
	}

	static function stats() {
		$files = 0;
		$size  = 0;
		foreach ( [ 'pages', 'min' ] as $sub ) {
			$dir = CE_CACHE_DIR . $sub;
			if ( ! is_dir( $dir ) ) {
				continue;
			}
			foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) ) as $f ) {
				if ( $f->isFile() && ! in_array( $f->getFilename(), [ '.htaccess', 'index.php' ], true ) ) {
					$size += $f->getSize();
					if ( 'pages' === $sub ) {
						$files++;
					}
				}
			}
		}
		return [ 'files' => $files, 'size' => $size ];
	}

	static function purge_action() {
		check_admin_referer( 'ce_purge' );
		if ( ! current_user_can( 'ce_perf' ) ) {
			wp_die( 'Not allowed', 403 );
		}
		self::purge();
		wp_safe_redirect( add_query_arg( 'ce_msg', 'purged', wp_get_referer() ?: CE::url( 'ce-performance' ) ) );
		exit;
	}

	static function ajax_purge() {
		CE::ajax_check( 'perf' );
		$n = self::purge();
		wp_send_json_success( [ 'removed' => $n ] );
	}

	static function bar( $bar ) {
		if ( ! current_user_can( 'ce_perf' ) || ! self::o()['cache'] ) {
			return;
		}
		$bar->add_node( [ 'id' => 'ce-purge', 'title' => 'Clear cache', 'href' => wp_nonce_url( admin_url( 'admin-post.php?action=ce_purge' ), 'ce_purge' ) ] );
	}

	/* -------------------------------------------------------- HTML + assets */

	static function minify_html( $html ) {
		$parts = preg_split( '#(<pre\b.*?</pre>|<textarea\b.*?</textarea>|<script\b.*?</script>|<style\b.*?</style>)#is', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( ! is_array( $parts ) ) {
			return $html;
		}
		foreach ( $parts as $i => $p ) {
			if ( 0 === $i % 2 ) {
				$p = preg_replace( '/<!--(?!\[if|<!\[endif).*?-->/s', '', $p );
				$p = preg_replace( '/\s{2,}/', ' ', $p );
			}
			$parts[ $i ] = $p;
		}
		return implode( '', $parts );
	}

	static function lazy( $html ) {
		$i = 0;
		$html = preg_replace_callback( '/<img\b[^>]*>/i', function ( $m ) use ( &$i ) {
			$tag = $m[0];
			$i++;
			if ( 1 === $i || preg_match( '/\sloading=/i', $tag ) ) {
				return $tag;
			}
			$tag = preg_replace( '/<img\b/i', '<img loading="lazy"', $tag, 1 );
			if ( ! preg_match( '/\sdecoding=/i', $tag ) ) {
				$tag = preg_replace( '/<img\b/i', '<img decoding="async"', $tag, 1 );
			}
			return $tag;
		}, $html );
		return preg_replace( '/<iframe\b(?![^>]*\sloading=)/i', '<iframe loading="lazy"', $html );
	}

	static function head() {
		$o = self::o();
		foreach ( array_filter( array_map( 'trim', preg_split( '/\R/', (string) $o['preconnect'] ) ) ) as $u ) {
			echo '<link rel="preconnect" href="' . esc_url( $u ) . '" crossorigin>' . "\n";
		}
		foreach ( array_filter( array_map( 'trim', preg_split( '/\R/', (string) $o['preload'] ) ) ) as $u ) {
			$as = preg_match( '/\.(woff2?|ttf|otf)(\?|$)/i', $u ) ? 'font' : ( preg_match( '/\.css(\?|$)/i', $u ) ? 'style' : 'image' );
			echo '<link rel="preload" href="' . esc_url( $u ) . '" as="' . $as . '"' . ( 'font' === $as ? ' type="font/woff2" crossorigin' : '' ) . '>' . "\n"; // phpcs:ignore
		}
		if ( trim( $o['critical_css'] ) ) {
			echo '<style id="ce-critical">' . wp_strip_all_tags( $o['critical_css'] ) . "</style>\n"; // phpcs:ignore
		}
	}

	static function strip_ver( $src ) {
		return $src ? remove_query_arg( 'ver', $src ) : $src;
	}

	static function defer( $tag, $handle ) {
		$ex = array_filter( array_map( 'trim', preg_split( '/\R/', (string) self::o()['defer_exclude'] ) ) );
		if ( in_array( $handle, $ex, true ) || false === strpos( $tag, ' src=' ) || preg_match( '/\s(defer|async)\b|type=["\']module/i', $tag ) ) {
			return $tag;
		}
		return str_replace( ' src=', ' defer src=', $tag );
	}

	static function async_css( $tag, $handle ) {
		if ( false === strpos( $tag, "rel='stylesheet'" ) || false !== strpos( $tag, 'media=\'print\'' ) ) {
			return $tag;
		}
		$noscript = '<noscript>' . $tag . '</noscript>';
		$tag      = preg_replace( "/media='[^']*'/", "media='print' onload=\"this.media='all'\"", $tag );
		return $tag . $noscript;
	}

	static function url_to_path( $url ) {
		$url = strtok( $url, '?' );
		$map = [ content_url() => WP_CONTENT_DIR, includes_url() => ABSPATH . WPINC . '/', site_url( '/' ) => ABSPATH ];
		foreach ( $map as $u => $p ) {
			if ( 0 === strpos( $url, trailingslashit( $u ) ) || 0 === strpos( $url, $u ) ) {
				$rel = ltrim( substr( $url, strlen( $u ) ), '/' );
				return trailingslashit( $p ) . $rel;
			}
		}
		return '';
	}

	static function abs_url( $base, $rel ) {
		$parts = explode( '/', rtrim( $base, '/' ) . '/' . $rel );
		$out   = [];
		foreach ( $parts as $p ) {
			if ( '..' === $p ) {
				array_pop( $out );
			} elseif ( '.' !== $p ) {
				$out[] = $p;
			}
		}
		return implode( '/', $out );
	}

	static function min_css_src( $src, $handle ) {
		if ( ! $src || is_admin() || false !== strpos( $src, '.min.css' ) || ! preg_match( '/\.css(\?|$)/', $src ) ) {
			return $src;
		}
		if ( 0 === strpos( $src, '//' ) ) {
			$src = set_url_scheme( $src );
		}
		$path = self::url_to_path( $src );
		if ( ! $path || ! is_readable( $path ) ) {
			return $src;
		}
		$name = md5( $path . filemtime( $path ) ) . '.css';
		$out  = CE_CACHE_DIR . 'min/' . $name;
		if ( ! is_readable( $out ) ) {
			$css = file_get_contents( $path ); // phpcs:ignore
			if ( false === $css || false !== stripos( $css, '@import' ) ) {
				return $src;
			}
			self::ensure_dir();
			wp_mkdir_p( dirname( $out ) );
			$base = dirname( strtok( $src, '?' ) );
			self::put( $out, self::minify_css( $css, $base ) );
			if ( ! is_readable( $out ) ) {
				return $src;
			}
		}
		return content_url( 'cache/cooper-essentials/min/' . $name );
	}

	static function minify_css( $css, $base ) {
		$css = preg_replace( '#/\*.*?\*/#s', '', $css );
		$css = preg_replace_callback( '#url\(\s*([\'"]?)(?!data:|https?:|//|/|\#)([^\'")]+)\1\s*\)#i', function ( $m ) use ( $base ) {
			return 'url("' . self::abs_url( $base, $m[2] ) . '")';
		}, $css );
		$css = preg_replace( '/\s+/', ' ', $css );
		$css = preg_replace( '/\s*([{};,>])\s*/', '$1', $css );
		return trim( str_replace( ';}', '}', $css ) );
	}

	/* ---------------------------------------------------------------- images */

	static function webp_supported() {
		return function_exists( 'wp_image_editor_supports' ) && wp_image_editor_supports( [ 'mime_type' => 'image/webp' ] );
	}

	static function make_webp( $path ) {
		if ( ! preg_match( '/\.(jpe?g|png)$/i', $path ) || ! is_readable( $path ) ) {
			return 0;
		}
		$dest = $path . '.webp';
		if ( is_readable( $dest ) ) {
			return max( 0, filesize( $path ) - filesize( $dest ) );
		}
		$ed = wp_get_image_editor( $path );
		if ( is_wp_error( $ed ) ) {
			return 0;
		}
		$ed->set_quality( (int) self::o()['webp_quality'] );
		$res = $ed->save( $dest, 'image/webp' );
		if ( is_wp_error( $res ) || empty( $res['path'] ) ) {
			return 0;
		}
		if ( $res['path'] !== $dest && is_readable( $res['path'] ) ) {
			@rename( $res['path'], $dest ); // phpcs:ignore
		}
		if ( ! is_readable( $dest ) ) {
			return 0;
		}
		if ( filesize( $dest ) >= filesize( $path ) ) {
			@unlink( $dest ); // phpcs:ignore
			return 0;
		}
		return filesize( $path ) - filesize( $dest );
	}

	static function webp_attachment( $id, $meta = null ) {
		$file = get_attached_file( $id );
		if ( ! $file ) {
			return 0;
		}
		$meta  = $meta ?: wp_get_attachment_metadata( $id );
		$saved = self::make_webp( $file );
		$dir   = dirname( $file );
		foreach ( (array) ( $meta['sizes'] ?? [] ) as $s ) {
			$saved += self::make_webp( $dir . '/' . $s['file'] );
		}
		update_post_meta( $id, '_ce_webp', $saved );
		return $saved;
	}

	static function on_upload( $meta, $id ) {
		if ( wp_attachment_is_image( $id ) ) {
			self::webp_attachment( $id, $meta );
		}
		return $meta;
	}

	static function on_delete_attachment( $id ) {
		$file = get_attached_file( $id );
		if ( ! $file ) {
			return;
		}
		$meta = wp_get_attachment_metadata( $id );
		$list = [ $file ];
		foreach ( (array) ( $meta['sizes'] ?? [] ) as $s ) {
			$list[] = dirname( $file ) . '/' . $s['file'];
		}
		foreach ( $list as $f ) {
			@unlink( $f . '.webp' ); // phpcs:ignore
		}
	}

	static function webp_urls( $html ) {
		$up   = wp_get_upload_dir();
		$base = $up['baseurl'];
		static $seen = [];
		$re = '#' . preg_quote( $base, '#' ) . '/[^\s"\'<>()?,]+?\.(?:jpe?g|png)(?=[\s"\'<>)?,])#i';
		return preg_replace_callback( $re, function ( $m ) use ( $base, $up, &$seen ) {
			$url = $m[0];
			if ( ! isset( $seen[ $url ] ) ) {
				$seen[ $url ] = is_readable( $up['basedir'] . substr( $url, strlen( $base ) ) . '.webp' );
			}
			return $seen[ $url ] ? $url . '.webp' : $url;
		}, $html );
	}

	static function ajax_webp_bulk() {
		CE::ajax_check( 'perf' );
		if ( ! self::webp_supported() ) {
			wp_send_json_error( [ 'message' => 'This server cannot create WebP images (GD or Imagick with WebP is needed).' ] );
		}
		$offset = max( 0, (int) ( $_POST['offset'] ?? 0 ) ); // phpcs:ignore
		$q = new WP_Query( [ 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => [ 'image/jpeg', 'image/png' ], 'posts_per_page' => 5, 'offset' => $offset, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC', 'no_found_rows' => false ] );
		@set_time_limit( 120 ); // phpcs:ignore
		foreach ( $q->posts as $id ) {
			self::webp_attachment( $id );
		}
		$done = $offset + count( $q->posts );
		wp_send_json_success( [ 'done' => $done, 'total' => (int) $q->found_posts, 'finished' => $done >= (int) $q->found_posts || ! $q->posts ] );
	}

	static function ajax_webp_delete() {
		CE::ajax_check( 'perf' );
		global $wpdb;
		$up = wp_get_upload_dir();
		$n  = 0;
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $up['basedir'], FilesystemIterator::SKIP_DOTS ) ) as $f ) {
			if ( $f->isFile() && preg_match( '/\.(jpe?g|png)\.webp$/i', $f->getFilename() ) ) {
				@unlink( $f->getPathname() ); // phpcs:ignore
				$n++;
			}
		}
		$wpdb->delete( $wpdb->postmeta, [ 'meta_key' => '_ce_webp' ] ); // phpcs:ignore
		wp_send_json_success( [ 'removed' => $n ] );
	}

	static function image_stats() {
		global $wpdb;
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='attachment' AND post_mime_type IN ('image/jpeg','image/png')" ); // phpcs:ignore
		$conv  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key='_ce_webp'" ); // phpcs:ignore
		$saved = (int) $wpdb->get_var( "SELECT SUM(meta_value+0) FROM {$wpdb->postmeta} WHERE meta_key='_ce_webp'" ); // phpcs:ignore
		return [ 'total' => $total, 'converted' => $conv, 'saved' => $saved ];
	}

	/* -------------------------------------------------------------- .htaccess */

	static function write_htaccess() {
		global $is_apache;
		if ( ! $is_apache ) {
			return false;
		}
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		$file = get_home_path() . '.htaccess';
		$o    = self::o();
		$r    = [];
		if ( $o['gzip'] ) {
			$r = array_merge( $r, [ '<IfModule mod_deflate.c>', 'AddOutputFilterByType DEFLATE text/html text/plain text/css text/xml application/xml application/javascript application/json image/svg+xml font/ttf font/otf', '</IfModule>' ] );
		}
		if ( $o['browser_cache'] ) {
			$r = array_merge( $r, [
				'<IfModule mod_expires.c>', 'ExpiresActive On',
				'ExpiresByType image/jpeg "access plus 1 year"', 'ExpiresByType image/png "access plus 1 year"', 'ExpiresByType image/webp "access plus 1 year"', 'ExpiresByType image/gif "access plus 1 year"', 'ExpiresByType image/svg+xml "access plus 1 year"',
				'ExpiresByType font/woff2 "access plus 1 year"', 'ExpiresByType text/css "access plus 1 month"', 'ExpiresByType application/javascript "access plus 1 month"',
				'</IfModule>',
			] );
		}
		if ( ( file_exists( $file ) && wp_is_writable( $file ) ) || ( ! file_exists( $file ) && wp_is_writable( dirname( $file ) ) ) ) {
			return insert_with_markers( $file, 'Cooper Essentials', $r );
		}
		return false;
	}

	static function deactivate() {
		self::purge();
		global $is_apache;
		if ( $is_apache ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
			$file = get_home_path() . '.htaccess';
			if ( file_exists( $file ) && wp_is_writable( $file ) ) {
				insert_with_markers( $file, 'Cooper Essentials', [] );
			}
		}
	}

	/* ------------------------------------------------------------------ page */

	static function page() {
		if ( ! CE::guard( 'perf', 'Performance' ) ) {
			return;
		}
		$tab = CE::tab( 'cache', [ 'cache', 'assets', 'images', 'advanced' ] );
		$o   = self::o();
		CE::head( 'Performance', 'Make pages load faster for visitors and search engines.', [ 'cache' => 'Page cache', 'assets' => 'CSS and JavaScript', 'images' => 'Images', 'advanced' => 'Advanced' ], $tab );

		if ( 'cache' === $tab ) {
			$s    = self::stats();
			$keys = [ 'cache', 'minify_html', 'minify_css', 'defer_js', 'lazy', 'webp_serve', 'browser_cache', 'gzip' ];
			$on   = count( array_filter( array_map( function ( $k ) use ( $o ) {
				return $o[ $k ];
			}, $keys ) ) );
			echo '<div class="ce-grid ce-grid--3"><div class="ce-stat ce-stat--static"><span class="ce-stat__n">' . (int) round( $on / count( $keys ) * 100 ) . '%</span><span class="ce-stat__l">of recommended optimizations on</span></div>';
			echo '<div class="ce-stat ce-stat--static"><span class="ce-stat__n">' . (int) $s['files'] . '</span><span class="ce-stat__l">pages cached · ' . esc_html( CE::bytes( $s['size'] ) ) . '</span></div>';
			echo '<div class="ce-stat ce-stat--static"><button type="button" class="ce-btn ce-btn--dark" id="ce-purge">Clear cache now</button><span class="ce-stat__l">Pages rebuild on the next visit</span></div></div>';
			CE::form_start( 'perf', 'cache' );
			CE::card_open( 'Page cache', 'Saves each page as a static file for visitors who are not logged in, so WordPress does not rebuild it on every request.' );
			CE::row( 'Page cache', CE::sw( 'cache', $o['cache'], 'Serve cached pages' ) );
			CE::row( 'Keep pages for', CE::in( 'cache_ttl', $o['cache_ttl'], 'number', 'min="1" max="720" style="width:100px"' ) . ' <span class="ce-muted">hours</span>', 'The cache is also cleared automatically when you publish, update a post, change the theme or receive a comment.' );
			echo '<p class="ce-help" style="margin:0 0 12px">Never cached: logged-in visitors, carts, checkouts and accounts, password-protected and members-only pages, and any page that sets a cookie or says <code>Cache-Control: private</code>, <code>no-store</code> or <code>no-cache</code>. Cached copies can only be read through WordPress; on Nginx also add <code>location ^~ /wp-content/cache/cooper-essentials/pages/ { deny all; }</code>.</p>';
			CE::row( 'Never cache these URLs', CE::ta( 'cache_exclude', $o['cache_exclude'], 4, 'class="ce-mono" placeholder="/cart/*' . "\n" . '/checkout/*"' ), 'One path per line. <code>*</code> is a wildcard. Pages with query strings and logged-in visitors are never cached.' );
			CE::row( 'Minify HTML', CE::sw( 'minify_html', $o['minify_html'], 'Remove comments and extra whitespace' ) );
			CE::card_close();
			CE::form_end();
		}

		if ( 'assets' === $tab ) {
			CE::form_start( 'perf', 'assets' );
			CE::card_open( 'Stylesheets', 'Test your site after changing these.' );
			CE::row( 'Minify CSS', CE::sw( 'minify_css', $o['minify_css'], 'Create minified copies of local stylesheets' ), 'Files that use <code>@import</code> are skipped.' );
			CE::row( 'Critical CSS', CE::ta( 'critical_css', $o['critical_css'], 6, 'class="ce-mono" placeholder="/* above-the-fold styles */"' ), 'Inlined in the head so the page can paint immediately.' );
			CE::row( 'Load CSS without blocking', CE::sw( 'async_css', $o['async_css'], 'Load stylesheets asynchronously' ), 'Only takes effect when critical CSS is filled in above.' );
			CE::card_close();
			CE::card_open( 'JavaScript' );
			CE::row( 'Defer scripts', CE::sw( 'defer_js', $o['defer_js'], 'Add defer to front-end scripts' ), 'Scripts run after the page is parsed. If something breaks, add its handle below.' );
			CE::row( 'Never defer these handles', CE::ta( 'defer_exclude', $o['defer_exclude'], 4, 'class="ce-mono"' ), 'One script handle per line.' );
			CE::row( 'Remove version query strings', CE::sw( 'remove_query', $o['remove_query'], 'Strip ?ver= from CSS and JS URLs' ) );
			CE::card_close();
			CE::card_open( 'Bonus Scripts', 'Extras WordPress loads on every page. Remove the ones your site doesn’t use.', '', 'puzzle' );
			CE::row( 'Emoji scripts', CE::sw( 'disable_emoji', $o['disable_emoji'], 'Remove the emoji detection script and styles' ) );
			CE::row( 'Embeds', CE::sw( 'disable_embeds', $o['disable_embeds'], 'Remove the wp-embed script' ) );
			CE::row( 'Dashicons', CE::sw( 'disable_dashicons', $o['disable_dashicons'], 'Skip Dashicons for logged-out visitors' ) );
			CE::row( 'jQuery Migrate', CE::sw( 'remove_jqmigrate', $o['remove_jqmigrate'], 'Remove the legacy compatibility script' ) );
			CE::card_close();
			CE::form_end();
			CE_Fonts::card();
		}

		if ( 'images' === $tab ) {
			$i = self::image_stats();
			CE::form_start( 'perf', 'images' );
			CE::card_open( 'Loading', 'The first image on a page is left alone so your main visual appears quickly.', '', 'timer' );
			CE::row( 'Lazy loading', CE::sw( 'lazy', $o['lazy'], 'Load images and iframes as they scroll into view' ) );
			CE::card_close();
			CE::card_open( 'Compression', 'Applies to images uploaded from now on.', '', 'file-archive' );
			CE::row( 'JPEG quality', CE::in( 'jpeg_quality', $o['jpeg_quality'], 'number', 'min="40" max="100" style="width:100px"' ), '82 is visually lossless for most photos.' );
			CE::row( 'Largest image size', CE::in( 'max_dim', $o['max_dim'], 'number', 'min="0" step="100" style="width:120px"' ) . ' <span class="ce-muted">px on the long edge (0 keeps the WordPress default of 2560)</span>' );
			CE::card_close();
			CE::card_open( 'WebP', 'WebP files are typically 25 to 35% smaller than JPEG or PNG. Originals are never touched.' );
			if ( ! self::webp_supported() ) {
				echo '<p class="ce-notice ce-notice--warn">This server cannot create WebP images. Ask your host to enable WebP in GD or Imagick.</p>';
			}
			CE::row( 'Create WebP on upload', CE::sw( 'webp', $o['webp'], 'Make a WebP copy of every new image and size' ) );
			CE::row( 'Serve WebP', CE::sw( 'webp_serve', $o['webp_serve'], 'Swap image URLs for WebP copies on the front end' ), 'Used only when a WebP copy exists. All current browsers support WebP.' );
			CE::row( 'WebP quality', CE::in( 'webp_quality', $o['webp_quality'], 'number', 'min="40" max="100" style="width:100px"' ) );
			CE::card_close();
			CE::form_end();
			CE::card_open( 'Convert existing images', 'Creates WebP copies for your whole media library, a few images at a time.' );
			echo '<div class="ce-grid ce-grid--3"><div class="ce-kv"><b>' . (int) $i['converted'] . ' / ' . (int) $i['total'] . '</b><span>images converted</span></div><div class="ce-kv"><b>' . esc_html( CE::bytes( $i['saved'] ) ) . '</b><span>saved so far</span></div><div class="ce-kv"><button type="button" class="ce-btn" id="ce-webp-start">Convert media library</button> <button type="button" class="ce-btn ce-btn--ghost ce-btn--sm" id="ce-webp-del" data-confirm="Remove every WebP copy? Originals stay untouched.">Remove copies</button></div></div>';
			echo '<div class="ce-progress" id="ce-webp-bar" hidden><i></i></div><p class="ce-help" id="ce-webp-msg"></p>';
			CE::card_close();
		}

		if ( 'advanced' === $tab ) {
			CE::form_start( 'perf', 'advanced' );
			CE::card_open( 'Server rules', 'Written to your .htaccess file (Apache and LiteSpeed). Nginx users need to add equivalent rules to their server config.' );
			global $is_apache;
			if ( ! $is_apache ) {
				echo '<p class="ce-notice ce-notice--warn">Your server does not look like Apache, so these rules cannot be written automatically.</p>';
			}
			CE::row( 'Browser caching', CE::sw( 'browser_cache', $o['browser_cache'], 'Tell browsers to keep images, fonts, CSS and JS' ) );
			CE::row( 'GZIP compression', CE::sw( 'gzip', $o['gzip'], 'Compress text files before sending' ) );
			CE::card_close();
			CE::card_open( 'Connections and preloading' );
			CE::row( 'Preconnect to', CE::ta( 'preconnect', $o['preconnect'], 3, 'class="ce-mono" placeholder="https://fonts.gstatic.com"' ), 'Third-party origins used by your pages, one per line.' );
			CE::row( 'Preload files', CE::ta( 'preload', $o['preload'], 3, 'class="ce-mono" placeholder="https://example.com/fonts/brand.woff2"' ), 'Fonts, stylesheets or hero images needed right away, one URL per line.' );
			CE::card_close();
			CE::card_open( 'WordPress background requests' );
			CE::row( 'Heartbeat', CE::sel( 'heartbeat', $o['heartbeat'], [ 'default' => 'WordPress default (every 15–60 s)', 'slow' => 'Slow down (every 2 minutes)', 'disable' => 'Disable outside the post editor' ] ), 'Heartbeat powers autosave and post locking. Slowing it reduces server load.' );
			CE::card_close();
			CE::form_end();
		}
		CE::foot();
	}

	static function save( $d, $tab ) {
		$o    = self::o();
		$bool = [ 'cache', 'minify_html', 'minify_css', 'defer_js', 'async_css', 'remove_query', 'disable_emoji', 'disable_embeds', 'disable_dashicons', 'remove_jqmigrate', 'browser_cache', 'gzip', 'lazy', 'webp', 'webp_serve' ];
		$int  = [ 'cache_ttl' => [ 1, 720 ], 'webp_quality' => [ 40, 100 ], 'jpeg_quality' => [ 40, 100 ], 'max_dim' => [ 0, 10000 ] ];
		$area = [ 'cache_exclude', 'defer_exclude', 'preconnect', 'preload' ];
		foreach ( $bool as $k ) {
			if ( isset( $d[ $k ] ) ) {
				$o[ $k ] = CE::b( $d[ $k ] );
			}
		}
		foreach ( $int as $k => $r ) {
			if ( isset( $d[ $k ] ) ) {
				$o[ $k ] = max( $r[0], min( $r[1], (int) $d[ $k ] ) );
			}
		}
		foreach ( $area as $k ) {
			if ( isset( $d[ $k ] ) ) {
				$o[ $k ] = sanitize_textarea_field( $d[ $k ] );
			}
		}
		if ( isset( $d['critical_css'] ) ) {
			$o['critical_css'] = wp_strip_all_tags( $d['critical_css'] );
		}
		if ( isset( $d['heartbeat'] ) && in_array( $d['heartbeat'], [ 'default', 'slow', 'disable' ], true ) ) {
			$o['heartbeat'] = $d['heartbeat'];
		}
		update_option( 'ce_perf', $o );
		self::purge();
		if ( 'advanced' === $tab ) {
			if ( ! self::write_htaccess() && ( $o['gzip'] || $o['browser_cache'] ) ) {
				return 'err:Settings saved, but .htaccess could not be written. Check file permissions or add the rules manually';
			}
		}
		return 'saved';
	}
}
