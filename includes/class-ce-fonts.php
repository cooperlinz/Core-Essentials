<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Google Fonts for every plugin in the family, without sending visitors to Google.
 *
 * Any family in the Google Fonts catalog can be chosen. The first time one is chosen its files are fetched once, from
 * Google, by the server, and kept in uploads/ce-fonts; pages then load them from this site. Only fonts that something on
 * the site actually uses stay saved: each place that uses a font "claims" it (CE_Fonts::claim), and a font nobody claims
 * is deleted. A font picked in a settings screen but never saved is cleared the next day.
 *
 * Other plugins call this when it exists (class_exists( 'CE_Fonts' )) and keep their own presets otherwise.
 */
final class CE_Fonts {

	const OPT     = 'ce_fonts';
	const CATALOG = 'https://fonts.google.com/metadata/fonts';
	const CSS     = 'https://fonts.googleapis.com/css2';
	const UA      = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36';
	const WEIGHTS = [ 400, 500, 600, 700 ];
	const SUBSETS = [ 'latin', 'latin-ext' ];
	const PREVIEW = DAY_IN_SECONDS; // a font only picked, not saved, is kept this long

	public static function init() {
		add_action( 'wp_ajax_ce_fonts_search', [ __CLASS__, 'ajax_search' ] );
		add_action( 'wp_ajax_ce_fonts_use', [ __CLASS__, 'ajax_use' ] );
		add_action( 'wp_ajax_ce_fonts_clean', [ __CLASS__, 'ajax_clean' ] );
		add_action( 'ce_fonts_prune', [ __CLASS__, 'prune' ] );
		if ( ! wp_next_scheduled( 'ce_fonts_prune' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'ce_fonts_prune' );
		}
	}

	/* --------------------------------------------------------------- storage */

	public static function dir() {
		$u = wp_upload_dir( null, false );
		return trailingslashit( $u['basedir'] ) . 'ce-fonts';
	}

	public static function url() {
		$u = wp_upload_dir( null, false );
		$b = is_ssl() ? set_url_scheme( $u['baseurl'], 'https' ) : $u['baseurl'];
		return trailingslashit( $b ) . 'ce-fonts';
	}

	public static function slug( $family ) {
		return sanitize_title( $family );
	}

	private static function reg() {
		$r = get_option( self::OPT, [] );
		return is_array( $r ) ? $r : [];
	}

	private static function save_reg( $r ) {
		update_option( self::OPT, $r, false );
	}

	/** The fonts kept on this site: slug => [ family, cat, weights, owners, bytes ]. */
	public static function saved() {
		return self::reg();
	}

	/* --------------------------------------------------------------- catalog */

	/** A short list for when Google can't be reached and nothing has been fetched yet. */
	private static function fallback() {
		$f = [ 'Inter' => 'Sans Serif', 'DM Sans' => 'Sans Serif', 'Manrope' => 'Sans Serif', 'Plus Jakarta Sans' => 'Sans Serif', 'Figtree' => 'Sans Serif', 'Outfit' => 'Sans Serif', 'Sora' => 'Sans Serif', 'Space Grotesk' => 'Sans Serif', 'Poppins' => 'Sans Serif', 'Montserrat' => 'Sans Serif', 'Work Sans' => 'Sans Serif', 'Rubik' => 'Sans Serif', 'Nunito' => 'Sans Serif', 'Lato' => 'Sans Serif', 'Open Sans' => 'Sans Serif', 'Roboto' => 'Sans Serif', 'Fraunces' => 'Serif', 'DM Serif Display' => 'Serif', 'Playfair Display' => 'Serif', 'Lora' => 'Serif', 'Libre Baskerville' => 'Serif', 'EB Garamond' => 'Serif', 'Cormorant Garamond' => 'Serif', 'Bebas Neue' => 'Display', 'Caveat' => 'Handwriting', 'JetBrains Mono' => 'Monospace' ];
		$out = [];
		$i   = 0;
		foreach ( $f as $n => $c ) {
			$out[] = [ $n, $c, ++$i, '400,700' ];
		}
		return $out;
	}

	/** Every family as [ name, category, popularity rank, weights ]; fetched from Google at most once a month. */
	public static function catalog() {
		static $c = null;
		if ( null !== $c ) {
			return $c;
		}
		$file = self::dir() . '/catalog.json';
		$age  = is_file( $file ) ? time() - (int) filemtime( $file ) : PHP_INT_MAX;
		if ( $age > 30 * DAY_IN_SECONDS && ! get_transient( 'ce_fonts_catalog_try' ) ) {
			set_transient( 'ce_fonts_catalog_try', 1, HOUR_IN_SECONDS ); // a failed try is not repeated on every request
			self::fetch_catalog();
		}
		$j = is_file( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions
		$c = is_array( $j ) && $j ? $j : self::fallback();
		return $c;
	}

	private static function fetch_catalog() {
		$r = wp_remote_get( self::CATALOG, [ 'timeout' => 25, 'user-agent' => self::UA ] );
		if ( is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) ) {
			return false;
		}
		$b = (string) wp_remote_retrieve_body( $r );
		$b = preg_replace( '/^\)\]\}\'\s*/', '', $b ); // the endpoint's anti-hijack prefix
		$j = json_decode( $b, true );
		if ( empty( $j['familyMetadataList'] ) || ! is_array( $j['familyMetadataList'] ) ) {
			return false;
		}
		$out = [];
		foreach ( $j['familyMetadataList'] as $f ) {
			if ( empty( $f['family'] ) ) {
				continue;
			}
			$w = [];
			foreach ( array_keys( (array) ( $f['fonts'] ?? [] ) ) as $k ) {
				if ( ctype_digit( (string) $k ) ) {
					$w[] = (int) $k;
				}
			}
			sort( $w );
			$out[] = [ (string) $f['family'], (string) ( $f['category'] ?? '' ), (int) ( $f['popularity'] ?? 9999 ), implode( ',', $w ) ];
		}
		if ( ! $out ) {
			return false;
		}
		usort( $out, function ( $a, $b ) {
			return $a[2] <=> $b[2];
		} );
		wp_mkdir_p( self::dir() );
		self::guard_dir();
		file_put_contents( self::dir() . '/catalog.json', wp_json_encode( $out ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return true;
	}

	/** [ name, category, rank, weights ] for a family, or null when Google has no such family. */
	public static function find( $family ) {
		$family = trim( (string) $family );
		foreach ( self::catalog() as $f ) {
			if ( 0 === strcasecmp( $f[0], $family ) ) {
				return $f;
			}
		}
		return null;
	}

	public static function search( $q, $cat = '', $limit = 40 ) {
		$q   = strtolower( trim( (string) $q ) );
		$out = [];
		foreach ( self::catalog() as $f ) {
			if ( $cat && 0 !== strcasecmp( $cat, $f[1] ) ) {
				continue;
			}
			$n = strtolower( $f[0] );
			if ( '' === $q ) {
				$rank = $f[2];
			} elseif ( 0 === strpos( $n, $q ) ) {
				$rank = $f[2] - 100000;
			} elseif ( false !== strpos( $n, $q ) ) {
				$rank = $f[2];
			} else {
				continue;
			}
			$out[] = [ $rank, $f ];
			if ( '' === $q && count( $out ) >= $limit * 3 ) {
				break;
			}
		}
		usort( $out, function ( $a, $b ) {
			return $a[0] <=> $b[0];
		} );
		return array_map( function ( $x ) {
			return [ 'family' => $x[1][0], 'cat' => $x[1][1] ];
		}, array_slice( $out, 0, $limit ) );
	}

	/* ------------------------------------------------------------- download */

	private static function guard_dir() {
		$d = self::dir();
		if ( ! is_file( $d . '/index.php' ) ) {
			file_put_contents( $d . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
	}

	private static function fallback_stack( $cat ) {
		$m = [ 'Serif' => 'Georgia,"Times New Roman",serif', 'Monospace' => 'ui-monospace,Menlo,Consolas,monospace', 'Handwriting' => 'cursive', 'Display' => 'system-ui,sans-serif' ];
		return $m[ $cat ] ?? 'system-ui,-apple-system,"Segoe UI",Roboto,Helvetica,Arial,sans-serif';
	}

	/** The CSS font stack for a family: its name, then something close. */
	public static function stack( $family ) {
		$f = self::find( $family );
		return '"' . str_replace( [ '"', '\\' ], '', (string) $family ) . '",' . self::fallback_stack( $f ? $f[1] : '' );
	}

	/** Fetch a family's files once (latin and latin-ext) and write its stylesheet. True, or a WP_Error. */
	public static function ensure( $family ) {
		$f = self::find( $family );
		if ( ! $f ) {
			return new WP_Error( 'ce_font_unknown', __( 'That is not a Google font.', 'cooper-essentials' ) );
		}
		$family = $f[0];
		$slug   = self::slug( $family );
		$reg    = self::reg();
		if ( isset( $reg[ $slug ] ) && is_file( self::dir() . '/' . $slug . '.css' ) ) {
			return true;
		}
		$have = array_filter( array_map( 'intval', explode( ',', $f[3] ) ) );
		$want = array_values( array_intersect( self::WEIGHTS, $have ) );
		if ( ! $want ) {
			$want = $have ? [ min( $have ) ] : [ 400 ];
		}
		$r = wp_remote_get( self::CSS . '?family=' . rawurlencode( $family ) . ':wght@' . implode( ';', $want ) . '&display=swap', [ 'timeout' => 20, 'user-agent' => self::UA ] );
		if ( is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) ) {
			return new WP_Error( 'ce_font_fetch', __( 'Google Fonts could not be reached. Try again in a moment.', 'cooper-essentials' ) );
		}
		$css = (string) wp_remote_retrieve_body( $r );
		if ( ! preg_match_all( '/\/\*\s*([a-z0-9-]+)\s*\*\/\s*@font-face\s*\{([^}]+)\}/i', $css, $blocks, PREG_SET_ORDER ) ) {
			return new WP_Error( 'ce_font_parse', __( 'Google Fonts sent something unexpected.', 'cooper-essentials' ) );
		}
		wp_mkdir_p( self::dir() );
		self::guard_dir();
		$files = [];
		$out   = '';
		$bytes = 0;
		foreach ( $blocks as $b ) {
			if ( ! in_array( strtolower( $b[1] ), self::SUBSETS, true ) ) {
				continue;
			}
			if ( ! preg_match( '#url\((https://fonts\.gstatic\.com/[^)\s]+\.woff2)\)#', $b[2], $u ) || ! preg_match( '/font-weight:\s*(\d+)/', $b[2], $w ) ) {
				continue;
			}
			$name = $slug . '-' . substr( md5( $u[1] ), 0, 10 ) . '.woff2';
			if ( ! isset( $files[ $name ] ) ) {
				$d = wp_remote_get( $u[1], [ 'timeout' => 25, 'user-agent' => self::UA ] );
				$c = is_wp_error( $d ) ? '' : (string) wp_remote_retrieve_body( $d );
				if ( 200 !== (int) wp_remote_retrieve_response_code( $d ) || 'wOF2' !== substr( $c, 0, 4 ) || strlen( $c ) > 3 * MB_IN_BYTES ) {
					self::forget_files( array_keys( $files ) );
					return new WP_Error( 'ce_font_file', __( 'A font file could not be downloaded.', 'cooper-essentials' ) );
				}
				file_put_contents( self::dir() . '/' . $name, $c ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				$files[ $name ] = strlen( $c );
				$bytes         += strlen( $c );
			}
			$range = preg_match( '/unicode-range:\s*([^;]+);/', $b[2], $ur ) ? ';unicode-range:' . trim( $ur[1] ) : '';
			$out  .= '@font-face{font-family:"' . $family . '";font-style:normal;font-weight:' . (int) $w[1] . ';font-display:swap;src:url(' . $name . ') format("woff2")' . $range . "}\n";
		}
		if ( '' === $out ) {
			return new WP_Error( 'ce_font_parse', __( 'Google Fonts sent something unexpected.', 'cooper-essentials' ) );
		}
		file_put_contents( self::dir() . '/' . $slug . '.css', $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$reg[ $slug ] = [ 'family' => $family, 'cat' => $f[1], 'weights' => $want, 'files' => array_keys( $files ), 'bytes' => $bytes, 'owners' => [ '_preview' => time() ], 'added' => time() ];
		self::save_reg( $reg );
		return true;
	}

	private static function forget_files( $names ) {
		foreach ( (array) $names as $n ) {
			$p = self::dir() . '/' . basename( $n );
			if ( is_file( $p ) ) {
				wp_delete_file( $p );
			}
		}
	}

	private static function remove( $slug ) {
		$reg = self::reg();
		if ( ! isset( $reg[ $slug ] ) ) {
			return;
		}
		self::forget_files( (array) ( $reg[ $slug ]['files'] ?? [] ) );
		self::forget_files( [ $slug . '.css' ] );
		unset( $reg[ $slug ] );
		self::save_reg( $reg );
	}

	/* ---------------------------------------------------------------- claims */

	/**
	 * Say which fonts a place on the site uses. $owner is a short name of that place ("cookies", "me:brand", "cwe:returns");
	 * pass every family it uses now (an empty list when it uses none). Missing files are fetched; fonts nobody uses are removed.
	 */
	public static function claim( $owner, $families ) {
		$owner = sanitize_key( str_replace( ':', '_', (string) $owner ) );
		$want  = [];
		foreach ( (array) $families as $fam ) {
			$fam = trim( (string) $fam );
			$f   = '' === $fam ? null : self::find( $fam );
			if ( $f ) {
				$want[ self::slug( $f[0] ) ] = $f[0];
			}
		}
		foreach ( $want as $slug => $fam ) {
			if ( ! isset( self::reg()[ $slug ] ) ) {
				self::ensure( $fam );
			}
		}
		$reg = self::reg();
		foreach ( $reg as $slug => &$r ) {
			if ( isset( $want[ $slug ] ) ) {
				$r['owners'][ $owner ] = time();
				unset( $r['owners']['_preview'] );
			} else {
				unset( $r['owners'][ $owner ] );
			}
		}
		unset( $r );
		self::save_reg( $reg );
		self::prune();
	}

	/** Remove fonts no place claims (a picked-but-unsaved font gets a day's grace). */
	public static function prune() {
		$reg = self::reg();
		foreach ( $reg as $slug => $r ) {
			$o = (array) ( $r['owners'] ?? [] );
			if ( isset( $o['_preview'] ) && time() - (int) $o['_preview'] > self::PREVIEW ) {
				unset( $o['_preview'] );
			}
			if ( ! $o ) {
				self::remove( $slug );
			}
		}
	}

	/* ----------------------------------------------------------------- output */

	public static function css_url( $family ) {
		$f = self::find( $family );
		if ( ! $f ) {
			return '';
		}
		$slug = self::slug( $f[0] );
		$file = self::dir() . '/' . $slug . '.css';
		return is_file( $file ) ? self::url() . '/' . $slug . '.css?ver=' . (int) filemtime( $file ) : '';
	}

	/** <link> tags for these families, from this site. Families whose files are missing are fetched on the spot. */
	public static function links( $families ) {
		$h = '';
		foreach ( array_unique( array_filter( array_map( 'trim', (array) $families ) ) ) as $fam ) {
			$u = self::css_url( $fam );
			if ( ! $u && self::find( $fam ) && true === self::ensure( $fam ) ) {
				$u = self::css_url( $fam );
			}
			if ( $u ) {
				$h .= '<link rel="stylesheet" href="' . esc_url( $u ) . '">'; // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- printed in pages that do not run wp_head
			}
		}
		return $h;
	}

	public static function enqueue( $families ) {
		foreach ( array_unique( array_filter( array_map( 'trim', (array) $families ) ) ) as $fam ) {
			$u = self::css_url( $fam );
			if ( $u ) {
				wp_enqueue_style( 'ce-font-' . self::slug( $fam ), $u, [], null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters
			}
		}
	}

	/* ------------------------------------------------------------------- ajax */

	private static function guard() {
		check_ajax_referer( 'ce_fonts', 'nonce' );
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( [ 'message' => __( 'You are not allowed to do that.', 'cooper-essentials' ) ], 403 );
		}
	}

	public static function ajax_search() {
		self::guard();
		$q = sanitize_text_field( wp_unslash( $_POST['q'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$c = sanitize_text_field( wp_unslash( $_POST['cat'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		wp_send_json_success( [ 'fonts' => self::search( $q, $c, 40 ) ] );
	}

	/** Fetch a chosen font now, so the screen can show it. It is kept only if the form is then saved. */
	public static function ajax_use() {
		self::guard();
		$fam = sanitize_text_field( wp_unslash( $_POST['family'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$ok  = self::ensure( $fam );
		if ( is_wp_error( $ok ) ) {
			wp_send_json_error( [ 'message' => $ok->get_error_message() ] );
		}
		$f = self::find( $fam );
		wp_send_json_success( [ 'family' => $f[0], 'css' => self::css_url( $f[0] ), 'stack' => self::stack( $f[0] ) ] );
	}

	public static function ajax_clean() {
		check_ajax_referer( 'ce_fonts', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [], 403 );
		}
		foreach ( self::reg() as $slug => $r ) {
			$o = (array) ( $r['owners'] ?? [] );
			unset( $o['_preview'] );
			if ( ! $o ) {
				self::remove( $slug );
			}
		}
		wp_send_json_success();
	}

	/** Names shown for each place that claims a font. */
	private static function owner_label( $k ) {
		$map = [ 'me' => 'Marketing emails, pages and pop-ups', 'cwe_returns' => 'Returns page', 'cookies' => 'Cookie banner' ];
		return $map[ $k ] ?? ucfirst( str_replace( [ '_', '-' ], ' ', (string) $k ) );
	}

	/** The "Fonts on this site" card for the Performance screen: what is saved, who uses it, and a clean-up button. */
	public static function card() {
		$reg  = self::reg();
		$tot  = 0;
		$free = 0;
		$rows = '';
		foreach ( $reg as $r ) {
			$o = (array) ( $r['owners'] ?? [] );
			unset( $o['_preview'] );
			$tot += (int) ( $r['bytes'] ?? 0 );
			$names = array_map( [ __CLASS__, 'owner_label' ], array_keys( $o ) );
			if ( ! $o ) {
				++$free;
			}
			$rows .= '<tr><td><strong>' . esc_html( $r['family'] ?? '' ) . '</strong></td><td>' . ( $names ? esc_html( implode( ', ', $names ) ) : '<span class="ce-muted">Not used</span>' ) . '</td><td style="text-align:right">' . esc_html( size_format( (int) ( $r['bytes'] ?? 0 ) ) ) . '</td></tr>';
		}
		CE::card_open( 'Fonts on this site', 'Google fonts are saved on your own site, and only the ones something uses. Visitors never contact Google.', '', 'type' );
		if ( ! $reg ) {
			echo '<p class="ce-help" style="margin:0">No Google fonts are saved. Pick one in a plugin’s font setting and it appears here.</p>';
		} else {
			echo '<table class="widefat striped" style="margin:0 0 12px"><thead><tr><th>Font</th><th>Used by</th><th style="text-align:right">Size</th></tr></thead><tbody>' . $rows . '</tbody></table>'; // phpcs:ignore WordPress.Security.EscapeOutput
			echo '<p style="margin:0;display:flex;gap:12px;align-items:center;flex-wrap:wrap"><button type="button" class="ce-btn ce-btn--dark" id="ce-fonts-clean"' . ( $free ? '' : ' disabled' ) . '>Remove unused fonts</button><span class="ce-muted">' . esc_html( count( $reg ) . ( 1 === count( $reg ) ? ' font' : ' fonts' ) . ' · ' . size_format( $tot ) ) . ( $free ? esc_html( ' · ' . $free . ' not used' ) : '' ) . '</span></p>';
			$cfg = wp_json_encode( [ 'url' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( 'ce_fonts' ) ] );
			echo '<script>(function(){var b=document.getElementById("ce-fonts-clean"),c=' . $cfg . ';if(!b){return;}b.addEventListener("click",function(){b.disabled=true;b.textContent="Removing…";var d=new FormData();d.append("action","ce_fonts_clean");d.append("nonce",c.nonce);fetch(c.url,{method:"POST",body:d,credentials:"same-origin"}).then(function(r){return r.json();}).then(function(){location.reload();}).catch(function(){b.textContent="Try again";b.disabled=false;});});})();</script>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		CE::card_close();
	}

	/* ------------------------------------------------------------------ admin */

	public static function admin_assets() {
		if ( wp_script_is( 'ce-fonts', 'enqueued' ) ) {
			return;
		}
		wp_enqueue_style( 'ce-fonts', CE::asset( 'css/fonts.css' ), [], CE_VERSION );
		wp_enqueue_script( 'ce-fonts', CE::asset( 'js/fonts.js' ), [], CE_VERSION, true );
		$css = [];
		foreach ( self::reg() as $r ) {
			$css[ $r['family'] ] = self::css_url( $r['family'] );
		}
		wp_add_inline_script( 'ce-fonts', 'window.CE_FONTS=' . wp_json_encode( [ 'ajax' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( 'ce_fonts' ), 'css' => $css ] ) . ';', 'before' );
	}

	/**
	 * A font field: shows the current font, opens a searchable list of every Google font.
	 *   $value    what is stored: a preset key, or the family name (with $args['prefix'] in front)
	 *   $presets  key => label, listed first (system fonts and so on)
	 */
	public static function picker( $name, $value, $args = [] ) {
		self::admin_assets();
		$a   = array_merge( [ 'presets' => [], 'prefix' => 'gf:', 'id' => '', 'none' => '' ], $args );
		$val = (string) $value;
		$fam = '';
		if ( '' !== $a['prefix'] && 0 === strpos( $val, $a['prefix'] ) ) {
			$fam = substr( $val, strlen( $a['prefix'] ) );
		} elseif ( '' === $a['prefix'] && '' !== $val && ! isset( $a['presets'][ $val ] ) ) {
			$fam = $val;
		}
		$label = $fam ?: ( $a['presets'][ $val ] ?? ( $a['none'] ?: __( 'Choose a font', 'cooper-essentials' ) ) );
		$css   = $fam ? self::css_url( $fam ) : '';
		$h     = '<span class="ce-fp" data-prefix="' . esc_attr( $a['prefix'] ) . '" data-presets="' . esc_attr( wp_json_encode( (object) $a['presets'] ) ) . '"' . ( $css ? ' data-css="' . esc_url( $css ) . '"' : '' ) . '>';
		$h    .= '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $val ) . '"' . ( $a['id'] ? ' id="' . esc_attr( $a['id'] ) . '"' : '' ) . '>';
		$h    .= '<button type="button" class="ce-fp__btn" aria-haspopup="listbox" aria-expanded="false"><span class="ce-fp__name"' . ( $fam ? ' style="font-family:' . esc_attr( self::stack( $fam ) ) . '"' : '' ) . '>' . esc_html( $label ) . '</span><svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><path d="m6 9 6 6 6-6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></button>';
		return $h . '</span>';
	}

	/** The family named by a stored value, or ''. */
	public static function family_of( $val, $prefix = 'gf:' ) {
		$val = (string) $val;
		if ( '' !== $prefix ) {
			return 0 === strpos( $val, $prefix ) ? substr( $val, strlen( $prefix ) ) : '';
		}
		return $val;
	}
}
