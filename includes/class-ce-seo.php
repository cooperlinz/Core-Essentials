<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CE_SEO {

	static function defaults() {
		return [
			'sep'              => '-',
			'title_home'       => '%sitename% %sep% %tagline%',
			'desc_home'        => '',
			'title_post'       => '%title% %sep% %sitename%',
			'title_page'       => '%title% %sep% %sitename%',
			'title_archive'    => '%archive% %sep% %sitename%',
			'title_search'     => 'Search: %search% %sep% %sitename%',
			'title_404'        => 'Page not found %sep% %sitename%',
			'noindex_search'   => 1,
			'noindex_author'   => 0,
			'noindex_date'     => 1,
			'noindex_tags'     => 0,
			'og'               => 1,
			'twitter_card'     => 'summary_large_image',
			'twitter_user'     => '',
			'default_image'    => '',
			'schema'           => 1,
			'org_type'         => 'Organization',
			'org_name'         => '',
			'org_logo'         => '',
			'socials'          => '',
			'sitemap'          => 1,
			'sitemap_types'    => [ 'post', 'page' ],
			'core_sitemap_off' => 1,
			'robots_custom'    => '',
			'robots_sitemap'   => 1,
			'verify_google'    => '',
			'verify_bing'      => '',
			'auto_alt'         => 1,
		];
	}

	static function o() {
		return CE::opt( 'seo', self::defaults() );
	}

	static function post_types() {
		return array_keys( get_post_types( [ 'public' => true ] ) );
	}

	/* ------------------------------------------------------------------ init */

	static function init() {
		add_action( 'init', [ __CLASS__, 'rewrite' ] );
		add_filter( 'query_vars', function ( $v ) {
			$v[] = 'ce_sitemap';
			$v[] = 'ce_sm_page';
			return $v;
		} );
		add_action( 'template_redirect', [ __CLASS__, 'redirects' ], 0 );
		add_action( 'template_redirect', [ __CLASS__, 'serve_sitemap' ], 1 );
		add_action( 'template_redirect', [ __CLASS__, 'sitemap_aliases' ], 0 );
		add_action( 'add_meta_boxes', [ __CLASS__, 'metabox' ] );
		add_action( 'save_post', [ __CLASS__, 'save_meta' ], 10, 2 );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'editor_assets' ] );
		add_action( 'admin_post_ce_redirect_del', [ __CLASS__, 'redirect_del' ] );

		if ( is_admin() ) {
			return;
		}
		remove_action( 'wp_head', 'rel_canonical' );
		add_filter( 'pre_get_document_title', [ __CLASS__, 'title' ], 20 );
		add_filter( 'document_title_separator', function () {
			return self::o()['sep'];
		}, 20 );
		add_action( 'wp_head', [ __CLASS__, 'head' ], 1 );
		add_filter( 'wp_robots', [ __CLASS__, 'robots' ], 20 );
		add_filter( 'wp_get_attachment_image_attributes', [ __CLASS__, 'auto_alt' ], 10, 2 );
		add_filter( 'robots_txt', [ __CLASS__, 'robots_txt' ], 20, 2 );
		if ( self::o()['core_sitemap_off'] ) {
			add_filter( 'wp_sitemaps_enabled', '__return_false' );
		}
	}

	/* ------------------------------------------------------------ front head */

	static function vars( $tpl, $extra = [] ) {
		$o   = self::o();
		$map = [
			'%sitename%' => get_bloginfo( 'name' ),
			'%tagline%'  => get_bloginfo( 'description' ),
			'%sep%'      => $o['sep'],
			'%page%'     => get_query_var( 'paged' ) > 1 ? sprintf( 'Page %d', (int) get_query_var( 'paged' ) ) : '',
		] + $extra;
		$out = trim( preg_replace( '/\s+/', ' ', strtr( $tpl, $map ) ) );
		$sep = trim( (string) $o['sep'] );
		if ( '' !== $sep ) {
			// An empty variable (no tagline, page 1) must not leave a separator hanging: "Site -" or "A - - B".
			$q   = preg_quote( $sep, '/' );
			$out = preg_replace( '/\s' . $q . '(?:\s+' . $q . ')+(?=\s|$)/u', ' ' . $sep, ' ' . $out . ' ' );
			$out = trim( preg_replace( '/^\s*' . $q . '\s+|\s+' . $q . '\s*$/u', '', trim( $out ) ) );
		}
		return $out;
	}

	static function title( $t = '' ) {
		$o = self::o();
		if ( is_singular() ) {
			$p      = get_queried_object();
			$custom = get_post_meta( $p->ID, '_ce_seo_title', true );
			$cats   = 'post' === $p->post_type ? get_the_category( $p->ID ) : [];
			$tpl    = $custom ?: ( is_front_page() ? $o['title_home'] : ( $o[ 'title_' . $p->post_type ] ?? $o['title_post'] ) );
			return self::vars( $tpl, [
				'%title%'    => get_the_title( $p ),
				'%author%'   => get_the_author_meta( 'display_name', $p->post_author ),
				'%date%'     => get_the_date( '', $p ),
				'%category%' => $cats ? $cats[0]->name : '',
			] );
		}
		if ( is_front_page() ) {
			return self::vars( $o['title_home'] );
		}
		if ( is_home() ) {
			return self::vars( $o['title_page'], [ '%title%' => get_the_title( get_option( 'page_for_posts' ) ) ] );
		}
		if ( is_search() ) {
			return self::vars( $o['title_search'], [ '%search%' => get_search_query() ] );
		}
		if ( is_404() ) {
			return self::vars( $o['title_404'] );
		}
		if ( is_archive() ) {
			return self::vars( $o['title_archive'], [ '%archive%' => wp_strip_all_tags( get_the_archive_title() ) ] );
		}
		return $t;
	}

	static function trim( $s, $len = 158 ) {
		$s = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( strip_shortcodes( (string) $s ) ) ) );
		return mb_strlen( $s ) > $len ? rtrim( mb_substr( $s, 0, $len - 1 ) ) . '…' : $s;
	}

	static function desc() {
		$o = self::o();
		if ( is_singular() ) {
			$p = get_queried_object();
			$d = get_post_meta( $p->ID, '_ce_seo_desc', true );
			if ( $d ) {
				return $d; // written by an editor for search results, so public on purpose
			}
			if ( is_front_page() && $o['desc_home'] ) {
				return $o['desc_home'];
			}
			if ( ! CE_Access::can_view( $p ) ) {
				return ''; // never derive a description from content this visitor may not read
			}
			return self::trim( $p->post_excerpt ?: $p->post_content );
		}
		if ( is_front_page() || is_home() ) {
			return $o['desc_home'] ?: get_bloginfo( 'description' );
		}
		if ( is_category() || is_tag() || is_tax() ) {
			return self::trim( term_description() );
		}
		if ( is_author() ) {
			return self::trim( get_the_author_meta( 'description', get_queried_object_id() ) );
		}
		return '';
	}

	static function canonical() {
		if ( is_singular() ) {
			$c = get_post_meta( get_queried_object_id(), '_ce_seo_canonical', true );
			return $c ?: get_permalink( get_queried_object_id() );
		}
		if ( is_front_page() ) {
			return home_url( '/' );
		}
		if ( is_category() || is_tag() || is_tax() ) {
			$l = get_term_link( get_queried_object() );
			return is_wp_error( $l ) ? '' : $l;
		}
		return '';
	}

	static function image() {
		$o = self::o();
		if ( is_singular() ) {
			$id = get_queried_object_id();
			if ( $i = get_post_meta( $id, '_ce_seo_og_image', true ) ) { // phpcs:ignore
				return $i;
			}
			if ( has_post_thumbnail( $id ) && CE_Access::can_view( $id ) ) {
				return get_the_post_thumbnail_url( $id, 'large' );
			}
		}
		return $o['default_image'];
	}

	static function head() {
		$o = self::o();
		$d = self::desc();
		$c = self::canonical();
		echo "\n<!-- Core Essentials SEO -->\n";
		if ( $d ) {
			echo '<meta name="description" content="' . esc_attr( $d ) . '">' . "\n";
		}
		if ( $c ) {
			echo '<link rel="canonical" href="' . esc_url( $c ) . '">' . "\n";
		}
		if ( $o['verify_google'] ) {
			echo '<meta name="google-site-verification" content="' . esc_attr( $o['verify_google'] ) . '">' . "\n";
		}
		if ( $o['verify_bing'] ) {
			echo '<meta name="msvalidate.01" content="' . esc_attr( $o['verify_bing'] ) . '">' . "\n";
		}
		if ( $o['og'] ) {
			$t = $d_og = '';
			$img = self::image();
			if ( is_singular() ) {
				$id   = get_queried_object_id();
				$t    = get_post_meta( $id, '_ce_seo_og_title', true ) ?: self::title();
				$d_og = get_post_meta( $id, '_ce_seo_og_desc', true ) ?: $d;
			} else {
				$t    = self::title();
				$d_og = $d;
			}
			$tags = [
				'og:locale'    => get_locale(),
				'og:type'      => is_singular( 'post' ) ? 'article' : 'website',
				'og:title'     => $t,
				'og:description' => $d_og,
				'og:url'       => $c ?: home_url( add_query_arg( [] ) ),
				'og:site_name' => get_bloginfo( 'name' ),
				'og:image'     => $img,
			];
			foreach ( $tags as $k => $v ) {
				if ( $v ) {
					echo '<meta property="' . esc_attr( $k ) . '" content="' . esc_attr( $v ) . '">' . "\n";
				}
			}
			echo '<meta name="twitter:card" content="' . esc_attr( $img ? $o['twitter_card'] : 'summary' ) . '">' . "\n";
			echo '<meta name="twitter:title" content="' . esc_attr( $t ) . '">' . "\n";
			if ( $d_og ) {
				echo '<meta name="twitter:description" content="' . esc_attr( $d_og ) . '">' . "\n";
			}
			if ( $img ) {
				echo '<meta name="twitter:image" content="' . esc_url( $img ) . '">' . "\n";
			}
			if ( $o['twitter_user'] ) {
				echo '<meta name="twitter:site" content="@' . esc_attr( ltrim( $o['twitter_user'], '@' ) ) . '">' . "\n";
			}
		}
		if ( $o['schema'] ) {
			self::schema();
		}
		echo "<!-- /Core Essentials SEO -->\n";
	}

	static function robots( $r ) {
		$o  = self::o();
		$no = false;
		$nf = false;
		if ( is_singular() ) {
			$id = get_queried_object_id();
			$no = (bool) get_post_meta( $id, '_ce_seo_noindex', true );
			$nf = (bool) get_post_meta( $id, '_ce_seo_nofollow', true );
		} elseif ( ( is_search() && $o['noindex_search'] ) || ( is_author() && $o['noindex_author'] ) || ( is_date() && $o['noindex_date'] ) || ( is_tag() && $o['noindex_tags'] ) ) {
			$no = true;
		}
		if ( $no ) {
			$r['noindex'] = true;
			unset( $r['index'] );
		}
		if ( $nf ) {
			$r['nofollow'] = true;
		}
		return $r;
	}

	static function auto_alt( $attr, $att ) {
		if ( self::o()['auto_alt'] && empty( $attr['alt'] ) ) {
			$attr['alt'] = trim( preg_replace( '/[-_]+/', ' ', $att->post_title ) );
		}
		return $attr;
	}

	static function schema() {
		$o     = self::o();
		$name  = $o['org_name'] ?: get_bloginfo( 'name' );
		$graph = [];
		$org   = [ '@type' => $o['org_type'], '@id' => home_url( '/#org' ), 'name' => $name, 'url' => home_url( '/' ) ];
		if ( $o['org_logo'] ) {
			$org['logo'] = [ '@type' => 'ImageObject', 'url' => $o['org_logo'] ];
		}
		$soc = array_values( array_filter( array_map( 'esc_url_raw', preg_split( '/\R/', $o['socials'] ) ) ) );
		if ( $soc ) {
			$org['sameAs'] = $soc;
		}
		$graph[] = $org;
		$graph[] = [
			'@type'           => 'WebSite',
			'@id'             => home_url( '/#website' ),
			'url'             => home_url( '/' ),
			'name'            => get_bloginfo( 'name' ),
			'publisher'       => [ '@id' => home_url( '/#org' ) ],
			'potentialAction' => [ '@type' => 'SearchAction', 'target' => home_url( '/?s={search_term_string}' ), 'query-input' => 'required name=search_term_string' ],
		];
		if ( is_singular() ) {
			$p   = get_queried_object();
			$img = self::image();
			$pg  = [ '@type' => 'WebPage', '@id' => get_permalink( $p ) . '#webpage', 'url' => get_permalink( $p ), 'name' => get_the_title( $p ), 'isPartOf' => [ '@id' => home_url( '/#website' ) ] ];
			$graph[] = $pg;
			if ( 'post' === $p->post_type ) {
				$a = [
					'@type'         => 'Article',
					'headline'      => get_the_title( $p ),
					'datePublished' => get_the_date( 'c', $p ),
					'dateModified'  => get_the_modified_date( 'c', $p ),
					'author'        => [ '@type' => 'Person', 'name' => get_the_author_meta( 'display_name', $p->post_author ) ],
					'publisher'     => [ '@id' => home_url( '/#org' ) ],
					'mainEntityOfPage' => [ '@id' => get_permalink( $p ) . '#webpage' ],
				];
				if ( $img ) {
					$a['image'] = $img;
				}
				$graph[] = $a;
			}
		}
		echo '<script type="application/ld+json">' . wp_json_encode( [ '@context' => 'https://schema.org', '@graph' => $graph ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG ) . "</script>\n";
	}

	/* ------------------------------------------------------ robots + sitemap */

	static function robots_txt( $output, $public ) {
		$o = self::o();
		if ( trim( $o['robots_custom'] ) ) {
			$output = trim( $o['robots_custom'] ) . "\n";
		}
		if ( $o['sitemap'] && $o['robots_sitemap'] && false === stripos( $output, 'sitemap:' ) ) {
			$output .= "\nSitemap: " . self::sitemap_url() . "\n";
		}
		return $output;
	}

	static function rewrite() {
		add_rewrite_rule( '^cooper-sitemap\.xml$', 'index.php?ce_sitemap=index', 'top' );
		add_rewrite_rule( '^cooper-sitemap-(.+)-(\d+)\.xml$', 'index.php?ce_sitemap=$matches[1]&ce_sm_page=$matches[2]', 'top' );
	}

	/**
	 * Where the sitemap is. Pretty addresses need pretty permalinks; with plain permalinks (no rewrite rules)
	 * the same sitemap is served from query arguments, so robots.txt and the SEO screen never point at a 404.
	 */
	static function sitemap_url( $type = 'index', $page = 1 ) {
		if ( get_option( 'permalink_structure' ) ) {
			return home_url( 'index' === $type ? '/cooper-sitemap.xml' : "/cooper-sitemap-{$type}-{$page}.xml" );
		}
		return add_query_arg( 'index' === $type ? [ 'ce_sitemap' => 'index' ] : [ 'ce_sitemap' => $type, 'ce_sm_page' => (int) $page ], home_url( '/' ) );
	}

	/**
	 * /sitemap.xml, /sitemap_index.xml and (with WordPress's own sitemap switched off) /wp-sitemap.xml are where people
	 * and search engines look first. If nothing else answers there, send them to this sitemap.
	 */
	static function sitemap_aliases() {
		// With plain permalinks WordPress shows the home page for any unknown address, and no other plugin can be
		// answering there either; with pretty permalinks, only take over what came back "not found".
		if ( ! self::o()['sitemap'] || defined( 'WPSEO_VERSION' ) || defined( 'RANK_MATH_VERSION' ) || defined( 'AIOSEO_VERSION' ) || defined( 'SEOPRESS_VERSION' ) ) {
			return; // another SEO plugin owns these addresses
		}
		// WordPress's own sitemap still claims these addresses while switched off (and later answers "not found").
		$core_claims = '' !== (string) get_query_var( 'sitemap' ) && self::o()['core_sitemap_off'];
		if ( get_option( 'permalink_structure' ) && ! is_404() && ! $core_claims ) {
			return;
		}
		$path = strtolower( (string) wp_parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH ) ); // phpcs:ignore
		$home = strtolower( untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) ) );
		$path = '/' . ltrim( $home ? preg_replace( '#^' . preg_quote( $home, '#' ) . '#', '', $path ) : $path, '/' );
		$names = [ '/sitemap.xml', '/sitemap_index.xml' ];
		if ( self::o()['core_sitemap_off'] ) {
			$names[] = '/wp-sitemap.xml';
		}
		if ( in_array( untrailingslashit( $path ), $names, true ) ) {
			wp_safe_redirect( self::sitemap_url(), 301, 'Core Essentials' );
			exit;
		}
	}

	static function serve_sitemap() {
		$t = get_query_var( 'ce_sitemap' );
		if ( ! $t || ! self::o()['sitemap'] ) {
			return;
		}
		$o     = self::o();
		$types = array_values( array_filter( (array) $o['sitemap_types'], 'post_type_exists' ) );
		status_header( 200 );
		header( 'Content-Type: application/xml; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex, follow' );
		echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
		if ( 'index' === $t ) {
			echo '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
			foreach ( $types as $pt ) {
				$n = (int) ( wp_count_posts( $pt )->publish ?? 0 );
				for ( $i = 1; $i <= max( 1, (int) ceil( $n / 1000 ) ); $i++ ) {
					echo '<sitemap><loc>' . esc_url( self::sitemap_url( $pt, $i ) ) . '</loc></sitemap>' . "\n";
				}
			}
			echo '</sitemapindex>';
			exit;
		}
		if ( ! in_array( $t, $types, true ) ) {
			echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"/>';
			exit;
		}
		$page = max( 1, (int) get_query_var( 'ce_sm_page' ) );
		$ids  = get_posts( [
			'post_type'        => $t,
			'post_status'      => 'publish',
			'posts_per_page'   => 1000,
			'paged'            => $page,
			'orderby'          => 'modified',
			'order'            => 'DESC',
			'fields'           => 'ids',
			'has_password'     => false,
			'suppress_filters' => false,
			'meta_query'       => [ // phpcs:ignore
				'relation' => 'AND',
				[ 'relation' => 'OR', [ 'key' => '_ce_seo_noindex', 'compare' => 'NOT EXISTS' ], [ 'key' => '_ce_seo_noindex', 'value' => '1', 'compare' => '!=' ] ],
				CE_Access::exclude_meta_query(), // members-only items stay out of the sitemap
			],
		] );
		echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
		if ( 'page' === $t && 1 === $page && 'page' !== get_option( 'show_on_front' ) ) {
			echo '<url><loc>' . esc_url( home_url( '/' ) ) . '</loc></url>' . "\n";
		}
		// One query for all of them, rather than one per address (terms too, for permalinks that use categories).
		_prime_post_caches( $ids, is_object_in_taxonomy( $t, 'category' ), false );
		foreach ( $ids as $id ) {
			echo '<url><loc>' . esc_url( get_permalink( $id ) ) . '</loc><lastmod>' . esc_html( get_post_modified_time( 'c', true, $id ) ) . '</lastmod></url>' . "\n";
		}
		echo '</urlset>';
		exit;
	}

	/* ------------------------------------------------------------- redirects */

	static function redirects() {
		if ( is_admin() ) {
			return;
		}
		$rows = get_option( 'ce_redirects', [] );
		if ( ! $rows || ! is_array( $rows ) ) {
			return;
		}
		$path = '/' . trim( (string) wp_parse_url( $_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH ), '/' ); // phpcs:ignore
		$home = (string) wp_parse_url( home_url(), PHP_URL_PATH );
		if ( $home && 0 === strpos( $path . '/', trailingslashit( $home ) ) ) { // a whole folder name: /shop is not part of /shopping
			$path = '/' . ltrim( substr( $path, strlen( $home ) ), '/' );
		}
		foreach ( $rows as $i => $r ) {
			$from = rtrim( $r['from'], '/' ) ?: '/';
			$hit  = ( '*' === substr( $from, -1 ) ) ? 0 === strpos( $path, rtrim( $from, '*' ) ) : untrailingslashit( $path ) === untrailingslashit( $from );
			if ( ! $hit ) {
				continue;
			}
			// Counted in the counter table, not in the redirect list: the list is autoloaded on every request, and
			// rewriting it on each hit would mean a write per visit (and lost updates under load).
			CE_Throttle::add( self::hit_key( $r['from'] ), 1 );
			if ( 410 === (int) $r['code'] ) {
				status_header( 410 );
				nocache_headers();
				wp_die( 'This page has been removed.', 'Gone', [ 'response' => 410 ] );
			}
			$to = $r['to'];
			if ( 0 === strpos( $to, '/' ) ) {
				$to = home_url( $to );
			}
			wp_redirect( $to, (int) $r['code'], 'Core Essentials' ); // phpcs:ignore
			exit;
		}
	}

	private static function hit_key( $from ) {
		return 'redirhits:' . md5( (string) $from );
	}

	/** Hits counted before 1.15.5 (kept in the list) plus the counter since. */
	static function hits( $r ) {
		return (int) ( $r['hits'] ?? 0 ) + CE_Throttle::get( self::hit_key( $r['from'] ?? '' ) );
	}

	static function redirect_del() {
		check_admin_referer( 'ce_redirect_del' );
		if ( ! current_user_can( 'ce_seo' ) ) {
			wp_die( 'Not allowed', 403 );
		}
		$rows = get_option( 'ce_redirects', [] );
		unset( $rows[ (int) ( $_GET['i'] ?? -1 ) ] ); // phpcs:ignore
		update_option( 'ce_redirects', array_values( $rows ), true ); // autoloaded: it is read on every front-end request
		wp_safe_redirect( CE::url( 'ce-seo', [ 'tab' => 'redirects', 'ce_msg' => 'deleted' ] ) );
		exit;
	}

	/* ------------------------------------------------------------- meta box */

	static function metabox() {
		foreach ( self::post_types() as $pt ) {
			if ( 'attachment' !== $pt ) {
				add_meta_box( 'ce-seo', 'Core SEO', [ __CLASS__, 'metabox_render' ], $pt, 'normal', 'high' );
			}
		}
	}

	static function meta( $id, $k ) {
		return get_post_meta( $id, '_ce_seo_' . $k, true );
	}

	static function metabox_render( $post ) {
		wp_nonce_field( 'ce_seo_meta', 'ce_seo_nonce' );
		$g = function ( $k ) use ( $post ) {
			return self::meta( $post->ID, $k );
		};
		echo '<div class="ce-mb">';
		echo '<div class="ce-mb__score"><div class="ce-score" id="ce-score"><b>–</b></div><div><strong>SEO score</strong><p id="ce-score-label">Add a focus keyword to start the analysis.</p></div></div>';
		echo '<div class="ce-snip"><span class="ce-snip__url" id="ce-snip-url"></span><span class="ce-snip__title" id="ce-snip-title"></span><span class="ce-snip__desc" id="ce-snip-desc"></span></div>';
		echo '<div class="ce-mb__grid">';
		echo '<p><label for="ce_seo_kw">Focus keyword</label><input type="text" id="ce_seo_kw" name="ce_seo[kw]" value="' . esc_attr( $g( 'kw' ) ) . '" placeholder="e.g. handmade leather wallets"></p>';
		echo '<p><label for="ce_seo_title">SEO title <small id="ce-c-title"></small></label><input type="text" id="ce_seo_title" name="ce_seo[title]" value="' . esc_attr( $g( 'title' ) ) . '" placeholder="Leave empty to use the template"></p>';
		echo '<p class="ce-mb__wide"><label for="ce_seo_desc">Meta description <small id="ce-c-desc"></small></label><textarea id="ce_seo_desc" name="ce_seo[desc]" rows="3" placeholder="Leave empty to use the excerpt">' . esc_textarea( $g( 'desc' ) ) . '</textarea></p>';
		echo '</div>';
		echo '<ul class="ce-checklist" id="ce-checklist"></ul>';
		echo '<details class="ce-mb__more"><summary>Advanced and social</summary><div class="ce-mb__grid">';
		echo '<p><label for="ce_seo_canonical">Canonical URL</label><input type="url" id="ce_seo_canonical" name="ce_seo[canonical]" value="' . esc_attr( $g( 'canonical' ) ) . '" placeholder="' . esc_attr( $post->ID ? get_permalink( $post ) : '' ) . '"></p>';
		echo '<p><label>Search engines</label><label class="ce-inline"><input type="checkbox" name="ce_seo[noindex]" value="1"' . checked( (bool) $g( 'noindex' ), true, false ) . '> Hide from search results (noindex)</label><label class="ce-inline"><input type="checkbox" name="ce_seo[nofollow]" value="1"' . checked( (bool) $g( 'nofollow' ), true, false ) . '> Do not follow links (nofollow)</label></p>';
		echo '<p><label for="ce_seo_og_title">Social title</label><input type="text" id="ce_seo_og_title" name="ce_seo[og_title]" value="' . esc_attr( $g( 'og_title' ) ) . '"></p>';
		echo '<p><label for="ce_seo_og_image">Social image URL</label><input type="url" id="ce_seo_og_image" name="ce_seo[og_image]" value="' . esc_attr( $g( 'og_image' ) ) . '"></p>';
		echo '<p class="ce-mb__wide"><label for="ce_seo_og_desc">Social description</label><textarea id="ce_seo_og_desc" name="ce_seo[og_desc]" rows="2">' . esc_textarea( $g( 'og_desc' ) ) . '</textarea></p>';
		echo '</div></details></div>';
	}

	static function save_meta( $id, $post ) {
		if ( ! isset( $_POST['ce_seo_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['ce_seo_nonce'] ) ), 'ce_seo_meta' ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE || ! current_user_can( 'edit_post', $id ) ) {
			return;
		}
		$d = isset( $_POST['ce_seo'] ) ? array_filter( wp_unslash( (array) $_POST['ce_seo'] ), 'is_scalar' ) : []; // phpcs:ignore
		$f = [
			'kw' => 'sanitize_text_field', 'title' => 'sanitize_text_field', 'desc' => 'sanitize_textarea_field',
			'canonical' => 'esc_url_raw', 'og_title' => 'sanitize_text_field', 'og_desc' => 'sanitize_textarea_field', 'og_image' => 'esc_url_raw',
		];
		foreach ( $f as $k => $fn ) {
			$v = isset( $d[ $k ] ) ? $fn( $d[ $k ] ) : '';
			$v ? update_post_meta( $id, '_ce_seo_' . $k, $v ) : delete_post_meta( $id, '_ce_seo_' . $k );
		}
		foreach ( [ 'noindex', 'nofollow' ] as $k ) {
			! empty( $d[ $k ] ) ? update_post_meta( $id, '_ce_seo_' . $k, 1 ) : delete_post_meta( $id, '_ce_seo_' . $k );
		}
	}

	static function editor_assets( $hook ) {
		if ( ! in_array( $hook, [ 'post.php', 'post-new.php' ], true ) ) {
			return;
		}
		$s = get_current_screen();
		if ( ! $s || ! in_array( $s->post_type, self::post_types(), true ) ) {
			return;
		}
		CE::base_assets();
		wp_enqueue_script( 'ce-seo-meta', CE::asset( 'js/metabox.js' ), [ 'jquery' ], CE_VERSION, true );
		$o = self::o();
		wp_localize_script( 'ce-seo-meta', 'CE_SEO_META', [
			'sep'      => $o['sep'],
			'sitename' => get_bloginfo( 'name' ),
			'tagline'  => get_bloginfo( 'description' ),
			'tpl'      => $o['title_' . $s->post_type] ?? $o['title_post'],
			'home'     => home_url( '/' ),
		] );
	}

	/* ------------------------------------------------------------------ page */

	static function tabs() {
		return [
			'general'   => 'Titles and meta',
			'social'    => 'Social',
			'schema'    => 'Schema',
			'sitemap'   => 'Sitemap and robots',
			'redirects' => 'Redirects',
			'audit'     => 'Content audit',
			'advanced'  => 'Advanced',
		];
	}

	static function page() {
		if ( ! CE::guard( 'seo', 'SEO Optimization' ) ) {
			return;
		}
		$tab = CE::tab( 'general', array_keys( self::tabs() ) );
		$o   = self::o();
		CE::head( 'SEO Optimization', 'Control how your site appears in search results and when shared.', self::tabs(), $tab );

		if ( 'audit' === $tab ) {
			self::audit();
			CE::foot();
			return;
		}
		CE::form_start( 'seo', $tab );

		if ( 'general' === $tab ) {
			CE::card_open( 'Title templates', 'Variables: <code>%title%</code> <code>%sitename%</code> <code>%tagline%</code> <code>%sep%</code> <code>%author%</code> <code>%category%</code> <code>%date%</code> <code>%archive%</code> <code>%search%</code> <code>%page%</code>' );
			CE::row( 'Separator', CE::sel( 'sep', $o['sep'], [ '-' => '-  (hyphen)', '|' => '|  (pipe)', '–' => '–  (en dash)', '·' => '·  (dot)', '»' => '»', '~' => '~' ] ) );
			CE::row( 'Home page title', CE::in( 'title_home', $o['title_home'] ) );
			CE::row( 'Home page description', CE::ta( 'desc_home', $o['desc_home'], 3 ), 'Used when the home page has no description of its own. Aim for 120 to 158 characters.' );
			CE::row( 'Posts', CE::in( 'title_post', $o['title_post'] ) );
			CE::row( 'Pages', CE::in( 'title_page', $o['title_page'] ) );
			CE::row( 'Archives', CE::in( 'title_archive', $o['title_archive'] ) );
			CE::row( 'Search results', CE::in( 'title_search', $o['title_search'] ) );
			CE::row( '404 page', CE::in( 'title_404', $o['title_404'] ) );
			CE::card_close();
			CE::card_open( 'Keep thin pages out of search', 'These page types rarely help visitors arriving from search.' );
			CE::row( 'Internal search results', CE::sw( 'noindex_search', $o['noindex_search'], 'Add noindex' ) );
			CE::row( 'Date archives', CE::sw( 'noindex_date', $o['noindex_date'], 'Add noindex' ) );
			CE::row( 'Author archives', CE::sw( 'noindex_author', $o['noindex_author'], 'Add noindex' ), 'Sensible for single-author sites, where the archive duplicates the blog.' );
			CE::row( 'Tag archives', CE::sw( 'noindex_tags', $o['noindex_tags'], 'Add noindex' ) );
			CE::card_close();
		}

		if ( 'social' === $tab ) {
			CE::card_open( 'Open Graph and X (Twitter) cards', 'Controls the preview shown when a link is shared.' );
			CE::row( 'Social tags', CE::sw( 'og', $o['og'], 'Output Open Graph and Twitter tags' ) );
			CE::row( 'Default share image', CE::media( 'default_image', $o['default_image'] ), 'Used when a post has no featured image. 1200 × 630 px works best.' );
			CE::row( 'Card type', CE::sel( 'twitter_card', $o['twitter_card'], [ 'summary_large_image' => 'Large image', 'summary' => 'Small summary' ] ) );
			CE::row( 'X / Twitter username', CE::in( 'twitter_user', $o['twitter_user'], 'text', 'placeholder="@yourbrand"' ) );
			CE::card_close();
		}

		if ( 'schema' === $tab ) {
			CE::card_open( 'Structured data', 'JSON-LD that helps search engines understand your site, your organization and your articles.' );
			CE::row( 'Structured data', CE::sw( 'schema', $o['schema'], 'Output JSON-LD' ) );
			CE::row( 'This site is run by', CE::sel( 'org_type', $o['org_type'], [ 'Organization' => 'An organization', 'LocalBusiness' => 'A local business', 'Person' => 'A person' ] ) );
			CE::row( 'Name', CE::in( 'org_name', $o['org_name'], 'text', 'placeholder="' . esc_attr( get_bloginfo( 'name' ) ) . '"' ) );
			CE::row( 'Logo', CE::media( 'org_logo', $o['org_logo'] ) );
			CE::row( 'Social profiles', CE::ta( 'socials', $o['socials'], 4, 'placeholder="https://facebook.com/yourpage' . "\n" . 'https://linkedin.com/company/you"' ), 'One URL per line.' );
			CE::card_close();
		}

		if ( 'sitemap' === $tab ) {
			CE::card_open( 'XML sitemap', 'Your sitemap lives at <a target="_blank" rel="noopener" href="' . esc_url( CE_SEO::sitemap_url() ) . '">' . esc_html( CE_SEO::sitemap_url() ) . '</a>. Posts set to noindex are left out.' );
			CE::row( 'Sitemap', CE::sw( 'sitemap', $o['sitemap'], 'Generate a sitemap' ) );
			$h = '';
			foreach ( get_post_types( [ 'public' => true ], 'objects' ) as $pt ) {
				if ( 'attachment' === $pt->name ) {
					continue;
				}
				$h .= '<label class="ce-inline"><input type="checkbox" name="ce[sitemap_types][]" value="' . esc_attr( $pt->name ) . '"' . checked( in_array( $pt->name, (array) $o['sitemap_types'], true ), true, false ) . '> ' . esc_html( $pt->labels->name ) . '</label>';
			}
			CE::row( 'Include', $h );
			CE::row( 'WordPress core sitemap', CE::sw( 'core_sitemap_off', $o['core_sitemap_off'], 'Turn off /wp-sitemap.xml to avoid duplicates' ) );
			CE::card_close();
			CE::card_open( 'robots.txt', 'WordPress serves a virtual robots.txt. A physical robots.txt file in your site root overrides this.' );
			CE::row( 'Custom rules', CE::ta( 'robots_custom', $o['robots_custom'], 8, 'class="ce-mono" placeholder="User-agent: *' . "\n" . 'Disallow: /wp-admin/' . "\n" . 'Allow: /wp-admin/admin-ajax.php"' ), 'Leave empty to keep the WordPress default.' );
			CE::row( 'Sitemap line', CE::sw( 'robots_sitemap', $o['robots_sitemap'], 'Add the sitemap URL to robots.txt' ) );
			CE::card_close();
		}

		if ( 'redirects' === $tab ) {
			$rows = get_option( 'ce_redirects', [] );
			CE::card_open( 'Redirect manager', 'Send old URLs to new ones. End a source path with <code>*</code> to match everything beneath it.' );
			echo CE::repeater( 'redirects', is_array( $rows ) ? $rows : [], [ // phpcs:ignore
				'from' => [ 'label' => '/old-path', 'flex' => 2 ],
				'to'   => [ 'label' => '/new-path or https://…', 'flex' => 3 ],
				'code' => [ 'label' => 'Type', 'type' => 'select', 'opts' => [ 301 => '301 Permanent', 302 => '302 Temporary', 307 => '307 Temporary', 410 => '410 Gone' ] ],
			], 'Add redirect' );
			if ( $rows ) {
				echo '<p class="ce-help">Hits so far: ';
				foreach ( $rows as $r ) {
					echo '<code>' . esc_html( $r['from'] ) . '</code> ' . (int) self::hits( $r ) . ' &nbsp; ';
				}
				echo '</p>';
			}
			CE::card_close();
		}

		if ( 'advanced' === $tab ) {
			CE::card_open( 'Site verification' );
			CE::row( 'Google Search Console', CE::in( 'verify_google', $o['verify_google'], 'text', 'placeholder="Verification code"' ) );
			CE::row( 'Bing Webmaster Tools', CE::in( 'verify_bing', $o['verify_bing'], 'text', 'placeholder="Verification code"' ) );
			CE::card_close();
			CE::card_open( 'Images' );
			CE::row( 'Missing alt text', CE::sw( 'auto_alt', $o['auto_alt'], 'Fill empty alt text from the image title' ) );
			CE::card_close();
		}

		CE::form_end();
		CE::foot();
	}

	static function save( $d, $tab ) {
		if ( 'redirects' === $tab ) {
			$old  = [];
			foreach ( (array) get_option( 'ce_redirects', [] ) as $r ) {
				$old[ $r['from'] ] = (int) ( $r['hits'] ?? 0 );
			}
			$rows = [];
			foreach ( (array) ( $d['redirects'] ?? [] ) as $r ) {
				$from = '/' . ltrim( trim( sanitize_text_field( $r['from'] ?? '' ) ), '/' );
				$code = in_array( (int) ( $r['code'] ?? 301 ), [ 301, 302, 307, 410 ], true ) ? (int) $r['code'] : 301;
				$to   = trim( (string) ( $r['to'] ?? '' ) );
				$to   = 0 === strpos( $to, '/' ) ? sanitize_text_field( $to ) : esc_url_raw( $to );
				if ( '/' === $from || ( ! $to && 410 !== $code ) ) {
					continue;
				}
				$rows[] = [ 'from' => $from, 'to' => $to, 'code' => $code, 'hits' => $old[ $from ] ?? 0 ];
			}
			update_option( 'ce_redirects', $rows, true ); // autoloaded: it is read on every front-end request
			return 'saved';
		}
		$o    = self::o();
		$text = [ 'sep', 'title_home', 'title_post', 'title_page', 'title_archive', 'title_search', 'title_404', 'twitter_user', 'org_name', 'verify_google', 'verify_bing' ];
		$area = [ 'desc_home', 'socials', 'robots_custom' ];
		$bool = [ 'noindex_search', 'noindex_author', 'noindex_date', 'noindex_tags', 'og', 'schema', 'sitemap', 'core_sitemap_off', 'robots_sitemap', 'auto_alt' ];
		$url  = [ 'default_image', 'org_logo' ];
		foreach ( $text as $k ) {
			if ( isset( $d[ $k ] ) ) {
				$o[ $k ] = sanitize_text_field( $d[ $k ] );
			}
		}
		foreach ( $area as $k ) {
			if ( isset( $d[ $k ] ) ) {
				$o[ $k ] = sanitize_textarea_field( $d[ $k ] );
			}
		}
		foreach ( $bool as $k ) {
			if ( isset( $d[ $k ] ) ) {
				$o[ $k ] = CE::b( $d[ $k ] );
			}
		}
		foreach ( $url as $k ) {
			if ( isset( $d[ $k ] ) ) {
				$o[ $k ] = esc_url_raw( $d[ $k ] );
			}
		}
		if ( isset( $d['twitter_card'] ) && in_array( $d['twitter_card'], [ 'summary', 'summary_large_image' ], true ) ) {
			$o['twitter_card'] = $d['twitter_card'];
		}
		if ( isset( $d['org_type'] ) && in_array( $d['org_type'], [ 'Organization', 'LocalBusiness', 'Person' ], true ) ) {
			$o['org_type'] = $d['org_type'];
		}
		if ( 'sitemap' === $tab ) {
			$o['sitemap_types'] = array_values( array_filter( array_map( 'sanitize_key', (array) ( $d['sitemap_types'] ?? [] ) ), 'post_type_exists' ) );
		}
		update_option( 'ce_seo', $o );
		self::rewrite();
		flush_rewrite_rules();
		if ( CE::enabled( 'perf' ) ) {
			CE_Perf::purge();
		}
		return 'saved';
	}

	static function audit() {
		$posts = get_posts( [ 'post_type' => [ 'post', 'page' ], 'post_status' => 'publish', 'posts_per_page' => 50, 'orderby' => 'modified', 'order' => 'DESC' ] );
		CE::card_open( 'Content audit', 'Your 50 most recently updated posts and pages. Open an item to improve it with the live analyzer.' );
		echo '<table class="ce-table"><thead><tr><th>Title</th><th>Type</th><th>SEO title</th><th>Description</th><th>Keyword</th><th>Indexing</th></tr></thead><tbody>';
		foreach ( $posts as $p ) {
			$t  = self::meta( $p->ID, 'title' );
			$d  = self::meta( $p->ID, 'desc' );
			$k  = self::meta( $p->ID, 'kw' );
			$no = self::meta( $p->ID, 'noindex' );
			$dl = mb_strlen( $d );
			echo '<tr><td><a href="' . esc_url( get_edit_post_link( $p->ID ) ) . '">' . esc_html( get_the_title( $p ) ) . '</a></td><td>' . esc_html( $p->post_type ) . '</td>';
			echo '<td>' . ( $t ? CE::badge( mb_strlen( $t ) . ' chars', mb_strlen( $t ) <= 60 ? 'ok' : 'warn' ) : CE::badge( 'Template', 'blue' ) ) . '</td>'; // phpcs:ignore
			echo '<td>' . ( $d ? CE::badge( $dl . ' chars', ( $dl >= 70 && $dl <= 160 ) ? 'ok' : 'warn' ) : CE::badge( 'Missing', 'bad' ) ) . '</td>'; // phpcs:ignore
			echo '<td>' . ( $k ? esc_html( $k ) : '<span class="ce-muted">None</span>' ) . '</td>';
			echo '<td>' . ( $no ? CE::badge( 'noindex', 'warn' ) : CE::badge( 'Indexed', 'ok' ) ) . '</td></tr>'; // phpcs:ignore
		}
		echo '</tbody></table>';
		CE::card_close();
	}
}
