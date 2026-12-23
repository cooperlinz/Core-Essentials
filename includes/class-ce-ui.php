<?php
/**
 * Screen chrome shared by every Core Essentials screen: the masthead (icon, title, live status),
 * tab and section icons, status chips and the instrument panel used by the diagnostic tools.
 * Everything here is markup only; the styles are the generated "suite primitives" in admin.css.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CE_UI {

	/** Page slug => [ icon, kind ]. Kind: settings, dash, tool (diagnostics), workspace, list. */
	const PAGES = [
		'cooper-essentials' => [ 'layout-dashboard', 'dash' ],
		'ce-security'       => [ 'shield-check', 'tool' ],
		'ce-lockouts'       => [ 'shield-check', 'tool' ],
		'ce-captcha'        => [ 'shield-check', 'tool' ],
		'ce-encryption'     => [ 'shield-check', 'tool' ],
		'ce-database'       => [ 'database', 'tool' ],
		'ce-cleanup'        => [ 'eraser', 'tool' ],
		'ce-accounts'       => [ 'shield-ban', 'tool' ],
		'ce-media'          => [ 'images', 'workspace' ],
		'ce-media-settings' => [ 'images', 'settings' ],
		'ce-seo'            => [ 'search', 'settings' ],
		'ce-performance'    => [ 'gauge', 'settings' ],
		'ce-cookies'        => [ 'cookie', 'settings' ],
		'ce-smtp'           => [ 'mail', 'settings' ],
		'ce-duplicate'      => [ 'copy', 'settings' ],
		'ce-noise'          => [ 'bell-off', 'settings' ],
		'ce-permissions'    => [ 'users', 'settings' ],
		'ce-forms'          => [ 'clipboard-list', 'list' ],
		'ce-entries'        => [ 'inbox', 'list' ],
	];

	/** Tab key => icon. */
	const TABS = [
		'overview' => 'layout-dashboard', 'coreui' => 'panels-top-left', 'signin' => 'key-round', 'captcha' => 'shield-ban', 'encryption' => 'lock',
		'general' => 'heading', 'social' => 'share-2', 'schema' => 'braces', 'sitemap' => 'map', 'redirects' => 'arrow-left-right', 'audit' => 'activity', 'advanced' => 'sliders-horizontal',
		'cache' => 'zap', 'assets' => 'code', 'images' => 'image', 'design' => 'palette', 'content' => 'type', 'scripts' => 'braces', 'consent' => 'square-check', 'list' => 'list', 'stats' => 'chart-column',
		'settings' => 'settings', 'test' => 'send', 'log' => 'history', 'clean' => 'eraser', 'tables' => 'table', 'schedule' => 'calendar-days',
		'access' => 'key-round', 'roles' => 'users', 'login' => 'log-out', 'restrict' => 'lock', 'find' => 'search', 'block' => 'shield-ban', 'history' => 'history', 'forms' => 'clipboard-list',
		'library' => 'images', 'editor' => 'crop',
	];

	/** Section title words => icon, first match wins. */
	const WORDS = [
		'passkey' => 'fingerprint', 'two-step' => 'key-round', 'captcha' => 'shield-ban', 'lockout|protection' => 'shield-check', 'sign-in|login' => 'log-out',
		'encrypt' => 'lock', 'key' => 'key-round', 'backup|data back' => 'archive-restore',
		'cache' => 'zap', 'css|javascript|script|minif' => 'code', 'webp|image|lazy|picture' => 'image', 'font' => 'type',
		'cookie|consent' => 'cookie', 'schema' => 'braces', 'sitemap|robots' => 'map', 'redirect' => 'arrow-left-right', 'social|open graph|share' => 'share-2', 'title|meta' => 'heading', 'audit|analys' => 'activity',
		'connector|provider|smtp|server|sending|deliver' => 'server', 'email|mail|sender' => 'mail', 'test' => 'send', 'log' => 'history',
		'look|design|color|color|style|brand|appearance' => 'palette', 'content|text|wording|label' => 'type', 'popup|banner|layout' => 'panels-top-left',
		'schedule|when|automatic' => 'calendar-days', 'table' => 'table', 'notice|nag|noise' => 'bell-off', 'role|permission|who can|access' => 'users', 'restrict' => 'lock',
		'library|media|studio' => 'images', 'editor|crop' => 'crop', 'duplicat|copy' => 'copy', 'post type' => 'files', 'form' => 'clipboard-list', 'entr|submission' => 'inbox',
		'setup|assistant' => 'wand-sparkles', 'advanced' => 'sliders-horizontal', 'general' => 'settings', 'store|checkout|shop|woo' => 'shopping-cart', 'module' => 'puzzle', 'action' => 'zap', 'check' => 'circle-check', 'account|user' => 'users-round', 'remov|clean' => 'eraser',
	];

	static function kind( $page ) {
		return self::PAGES[ $page ][1] ?? 'settings';
	}

	static function guess( $title ) {
		$t = strtolower( (string) $title );
		foreach ( self::WORDS as $re => $icon ) {
			if ( preg_match( '/' . str_replace( '/', '\/', $re ) . '/', $t ) ) {
				return $icon;
			}
		}
		return '';
	}

	/** A status chip. $tone: ok, warn, bad, info or ''. */
	static function chip( $tone, $label, $url = '', $value = '' ) {
		$in = '<i></i>' . esc_html( $label ) . ( '' !== $value ? ' <b>' . esc_html( $value ) . '</b>' : '' );
		return $url ? '<li><a class="ce-chip ce-chip--' . esc_attr( $tone ) . '" href="' . esc_url( $url ) . '">' . $in . '</a></li>' : '<li><span class="ce-chip ce-chip--' . esc_attr( $tone ) . '">' . $in . '</span></li>';
	}

	/** Live state for a screen's masthead: a few cheap option reads, never a scan. */
	static function status( $page ) {
		$c = [];
		switch ( $page ) {
			case 'ce-performance':
				$o   = CE_Perf::o();
				$c[] = ! empty( $o['cache'] ) ? self::chip( 'ok', 'Page cache on' ) : self::chip( 'warn', 'Page cache off' );
				$st  = CE_Perf::stats();
				if ( ! empty( $o['cache'] ) && $st['files'] ) {
					$c[] = self::chip( '', 'Cached', '', (string) $st['files'] . ' pages' );
				}
				break;
			case 'ce-seo':
				$o   = CE_SEO::o();
				$c[] = ! empty( $o['sitemap'] ) ? self::chip( 'ok', 'Sitemap live', CE_SEO::sitemap_url() ) : self::chip( 'warn', 'No sitemap' );
				$c[] = '0' === (string) get_option( 'blog_public' ) ? self::chip( 'bad', 'Hidden from search engines', admin_url( 'options-reading.php' ) ) : self::chip( 'ok', 'Visible to search engines' );
				break;
			case 'ce-cookies':
				$o   = CE_Cookies::o();
				$c[] = ! empty( $o['enabled'] ) ? self::chip( 'ok', 'Popup showing' ) : self::chip( '', 'Popup hidden' );
				break;
			case 'ce-smtp':
				$o   = CE_SMTP::o();
				$h   = CE_SMTP::health();
				if ( ! empty( $o['enabled'] ) && CE_Mailer::ready( $o ) ) {
					$c[] = self::chip( $h['fail'] > $h['ok'] ? 'bad' : 'ok', 'Sending through', '', CE_Mailer::PROVIDERS[ $o['mailer'] ][0] );
					if ( $h['ok'] ) {
						$c[] = self::chip( '', 'Last delivered', '', human_time_diff( $h['ok'] ) . ' ago' );
					}
				} else {
					$c[] = self::chip( 'warn', 'Not connected' );
				}
				break;
			case 'ce-noise':
				$c[] = self::chip( 'ok', 'Filtering notices' );
				break;
			case 'ce-security':
			case 'ce-lockouts':
			case 'ce-captcha':
			case 'ce-encryption':
				$p   = self::posture();
				$c[] = self::chip( $p['tone'], 'Protections on', '', $p['on'] . ' of ' . $p['total'] );
				break;
			case 'ce-database':
				$c[] = self::chip( 'info', 'Read-only unless unlocked' );
				break;
		}
		return $c;
	}

	/** The masthead. $opts: icon, kind, status (chip html list), actions (html). */
	static function mast( $page, $title, $sub = '', $opts = [] ) {
		$cfg    = self::PAGES[ $page ] ?? [ self::guess( $title ) ?: 'settings', 'settings' ];
		$icon   = $opts['icon'] ?? $cfg[0];
		$kind   = $opts['kind'] ?? $cfg[1];
		$chips  = $opts['status'] ?? self::status( $page );
		$out    = '<header class="ce-top ce-mast ce-mast--' . esc_attr( $kind ) . '"><span class="ce-mast__ico">' . CE::icon( $icon ) . '</span>';
		$out   .= '<div class="ce-mast__t ce-top__title"><h2>' . esc_html( $title ) . '</h2>' . ( $sub ? '<p>' . esc_html( $sub ) . '</p>' : '' ) . '</div>';
		if ( $chips || ! empty( $opts['actions'] ) ) {
			$out .= '<div class="ce-mast__side">' . ( $chips ? '<ul class="ce-chips" aria-label="Status">' . implode( '', $chips ) . '</ul>' : '' ) . ( $opts['actions'] ?? '' ) . '</div>';
		}
		return $out . '</header>';
	}

	/** Tabs: key => label, or key => [ label, url, count ]. */
	static function tabs( $tabs, $current, $url ) {
		$out = '<nav class="ce-tabs" aria-label="Sections">';
		foreach ( $tabs as $k => $t ) {
			$label = is_array( $t ) ? $t[0] : $t;
			$href  = is_array( $t ) && ! empty( $t[1] ) ? $t[1] : $url( $k );
			$n     = is_array( $t ) && isset( $t[2] ) && '' !== (string) $t[2] ? '<span class="ce-tabs__n">' . esc_html( $t[2] ) . '</span>' : '';
			$on    = $k === $current;
			$out  .= '<a class="' . ( $on ? 'is-active' : '' ) . '" href="' . esc_url( $href ) . '"' . ( $on ? ' aria-current="page"' : '' ) . '>' . CE::icon( self::TABS[ $k ] ?? ( self::guess( $label ) ?: 'circle-dot' ) ) . esc_html( $label ) . $n . '</a>';
		}
		return $out . '</nav>';
	}

	/* ------------------------------------------------------------ diagnostics */

	/** Security posture: which protections are on. */
	static function posture() {
		$o     = CE_Guard::o();
		$cap   = CE_Login::captcha();
		$https = 0 === strpos( home_url(), 'https://' );
		$vault = CE_Vault::status();
		$items = [
			'guard'   => [ 'Lockouts', ! empty( $o['login_guard'] ) ],
			'captcha' => [ 'Captcha', ! empty( $o['login_captcha'] ) && $cap ],
			'passkey' => [ 'Passkeys', ! empty( $o['passkeys'] ) ],
			'tfa'     => [ 'Two-step sign-in', ! empty( $o['tfa'] ) ],
			'vault'   => [ 'Encryption', in_array( $vault, [ 'ok', 'sealing' ], true ) ],
			'https'   => [ 'HTTPS', $https ],
		];
		$on   = count( array_filter( array_column( $items, 1 ) ) );
		$tot  = count( $items );
		$tone = $on >= $tot - 1 ? 'ok' : ( $on >= 3 ? 'warn' : 'bad' );
		return [ 'items' => $items, 'on' => $on, 'total' => $tot, 'tone' => $tone, 'cap' => $cap, 'https' => $https, 'vault' => $vault, 'o' => $o ];
	}

	/**
	 * Instrument panel. $v = [ pct 0–100, big, small, say (html), tone ], $reads = list of [ key, value, sub, tone, url ],
	 * $extra = html under the verdict.
	 */
	static function inst( $v, $reads, $extra = '', $label = 'Status' ) {
		$tone = [ 'ok' => 'var(--i-ok)', 'warn' => 'var(--i-warn)', 'bad' => 'var(--i-bad)' ][ $v['tone'] ?? 'ok' ] ?? 'var(--i-ok)';
		$r    = 31;
		$len  = 2 * M_PI * $r;
		$off  = $len * ( 1 - max( 0, min( 100, (float) ( $v['pct'] ?? 0 ) ) ) / 100 );
		$out  = '<section class="ce-inst" style="--tone:' . $tone . '" aria-label="' . esc_attr( $label ) . '"><div class="ce-inst__verdict">';
		$out .= '<div class="ce-inst__ring">';
		if ( isset( $v['pct'] ) ) {
			$out .= '<svg viewBox="0 0 76 76" aria-hidden="true"><circle cx="38" cy="38" r="' . $r . '"/><circle cx="38" cy="38" r="' . $r . '" stroke-dasharray="' . round( $len, 2 ) . '" stroke-dashoffset="' . round( $off, 2 ) . '"/></svg>';
		}
		$out .= '<div class="ce-inst__big">' . esc_html( $v['big'] ) . ( ! empty( $v['small'] ) ? '<small>' . esc_html( $v['small'] ) . '</small>' : '' ) . '</div></div>';
		$out .= ! empty( $v['say'] ) ? '<p class="ce-inst__say">' . wp_kses_post( $v['say'] ) . '</p>' : '';
		$out .= $extra . '</div><div class="ce-inst__grid">';
		foreach ( $reads as $rd ) {
			$tag  = ! empty( $rd[4] ) ? 'a href="' . esc_url( $rd[4] ) . '"' : 'div';
			$cls  = implode( ' ', array_map( function ( $t ) {
				return 'ce-read--' . sanitize_html_class( $t );
			}, array_filter( explode( ' ', (string) ( $rd[3] ?? '' ) ) ) ) );
			$out .= '<' . $tag . ' class="ce-read ' . esc_attr( $cls ) . '"><span class="ce-read__k"><i></i>' . esc_html( $rd[0] ) . '</span><span class="ce-read__v" title="' . esc_attr( wp_strip_all_tags( $rd[1] ) ) . '">' . esc_html( $rd[1] ) . '</span>' . ( ! empty( $rd[2] ) ? '<span class="ce-read__s">' . esc_html( $rd[2] ) . '</span>' : '' ) . '</' . ( ! empty( $rd[4] ) ? 'a' : 'div' ) . '>';
		}
		return $out . '</div></section>';
	}

	/** Security: the posture panel above every Security tab. */
	static function security_panel() {
		$p    = self::posture();
		$o    = $p['o'];
		$miss = array_keys( array_filter( $p['items'], function ( $i ) {
			return ! $i[1];
		} ) );
		$word = 'ok' === $p['tone'] ? 'Strong' : ( 'warn' === $p['tone'] ? 'Fair' : 'Weak' );
		$say  = $miss ? 'Not yet on: <b>' . esc_html( implode( ', ', array_map( function ( $k ) use ( $p ) {
			return $p['items'][ $k ][0];
		}, $miss ) ) ) . '</b>.' : 'Every protection Core offers is on.';
		$cap  = $p['cap'];
		$who  = [ 'admins' => 'administrators', 'editors' => 'admins and editors', 'all' => 'everyone' ][ $o['tfa_who'] ?? 'admins' ] ?? 'administrators';
		$eng  = 'libsodium' === CE_Vault::engine() ? 'XChaCha20-Poly1305' : 'AES-256-GCM';
		$reads = [
			[ 'Lockouts', ! empty( $o['login_guard'] ) ? 'On' : 'Off', ! empty( $o['login_guard'] ) ? CE_Lockouts::o( 'tries' ) . ' tries per connection' : 'Password guessing is not slowed', ! empty( $o['login_guard'] ) ? 'ok' : 'bad', CE_Guard::url( 'lockouts' ) ],
			[ 'Captcha', $cap ? CE_Forms::CAPTCHA[ $cap['p'] ][0] : 'Not set up', $cap ? ( ! empty( $o['login_captcha'] ) ? 'On the sign-in page' : 'Set up, not on sign-in' ) : 'Robots can try to sign in', $cap && ! empty( $o['login_captcha'] ) ? 'ok' : 'warn', CE_Guard::url( 'captcha' ) ],
			[ 'Passkeys', ! empty( $o['passkeys'] ) ? 'Allowed' : 'Off', $p['https'] ? 'Fingerprint, face or PIN' : 'Needs HTTPS', ! empty( $o['passkeys'] ) ? 'ok' : 'warn', CE_Guard::url( 'signin' ) ],
			[ 'Two-step sign-in', ! empty( $o['tfa'] ) ? 'On' : 'Off', ! empty( $o['tfa'] ) ? 'Codes for ' . $who : 'Needs the Email Connector', ! empty( $o['tfa'] ) ? 'ok' : 'warn', CE_Guard::url( 'signin' ) ],
			[ 'Encryption', in_array( $p['vault'], [ 'ok', 'sealing' ], true ) ? $eng : ( 'lost' === $p['vault'] ? 'Key changed' : 'Unavailable' ), 'ok' === $p['vault'] ? 'Fingerprint ' . CE_Crypto::fingerprint() : ( 'sealing' === $p['vault'] ? 'Encrypting older data' : 'Data stored as plain text' ), ( 'ok' === $p['vault'] ? 'ok' : ( 'sealing' === $p['vault'] ? 'warn' : 'bad' ) ) . ' mono', CE_Guard::url( 'encryption' ) ],
			[ 'Connection', $p['https'] ? 'HTTPS' : 'HTTP', $p['https'] ? 'Sign-ins travel encrypted' : 'Passwords cross the network readable', $p['https'] ? 'ok' : 'bad', '' ],
		];
		return self::inst( [ 'pct' => round( 100 * $p['on'] / $p['total'] ), 'big' => $word, 'small' => $p['on'] . ' of ' . $p['total'] . ' protections on', 'say' => $say, 'tone' => $p['tone'] ], $reads, '', 'Security posture' );
	}
}
