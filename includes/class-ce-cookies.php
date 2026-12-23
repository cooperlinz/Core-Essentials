<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CE_Cookies {

	static function defaults() {
		return [
			'enabled' => 1, 'layout' => 'box-left', 'mode' => 'adaptive',
			'bg' => '#ffffff', 'text' => '#111111', 'accent' => '#1f6bff', 'accent_text' => '#ffffff', 'radius' => 12,
			'title' => 'We value your privacy',
			'message' => 'We use cookies to keep the site working, understand how it is used and personalize content. Accept everything, reject what is not essential, or choose for yourself.',
			'accept' => 'Accept all', 'reject' => 'Reject all', 'customize' => 'Preferences', 'save' => 'Save preferences',
			'show_reject' => 1, 'show_customize' => 1, 'policy_page' => 0, 'policy_label' => 'Privacy policy',
			'reopen' => 1, 'reopen_pos' => 'left', 'expire' => 180, 'version' => 1, 'consent_mode' => 1, 'delay' => 0,
			'cats' => [
				'necessary'   => [ 'on' => 1, 'label' => 'Necessary', 'desc' => 'Required for the site to work, such as security and remembering your choice. Always on.' ],
				'preferences' => [ 'on' => 1, 'label' => 'Preferences', 'desc' => 'Remember settings such as language or region.' ],
				'analytics'   => [ 'on' => 1, 'label' => 'Analytics', 'desc' => 'Help us understand how visitors use the site so we can improve it.' ],
				'marketing'   => [ 'on' => 1, 'label' => 'Marketing', 'desc' => 'Used to show relevant ads and measure campaigns.' ],
			],
			'code_preferences' => '', 'code_analytics' => '', 'code_marketing' => '',
			'cookie_list' => [],
		];
	}

	static function o() {
		$o = CE::opt( 'cookies', self::defaults() );
		foreach ( self::defaults()['cats'] as $k => $v ) {
			$o['cats'][ $k ] = array_merge( $v, (array) ( $o['cats'][ $k ] ?? [] ) );
		}
		return $o;
	}

	static function init() {
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'front_assets' ] );
		add_action( 'wp_head', [ __CLASS__, 'consent_defaults' ], 0 );
		add_shortcode( 'cooper_cookie_settings', function ( $a ) {
			$a = shortcode_atts( [ 'label' => 'Cookie settings' ], $a );
			return '<a href="#" data-ce-open-cookies>' . esc_html( $a['label'] ) . '</a>';
		} );
		add_shortcode( 'cooper_cookie_table', [ __CLASS__, 'table' ] );
		add_action( 'wp_ajax_ce_cookie_stat', [ __CLASS__, 'stat' ] );
		add_action( 'wp_ajax_nopriv_ce_cookie_stat', [ __CLASS__, 'stat' ] );
		add_action( 'ce_admin_assets', [ __CLASS__, 'admin_assets' ] );
	}

	static function front_config() {
		$o    = self::o();
		$cats = [];
		foreach ( $o['cats'] as $k => $c ) {
			if ( 'necessary' === $k || ! empty( $c['on'] ) ) {
				$cats[ $k ] = [ 'label' => $c['label'], 'desc' => $c['desc'] ];
			}
		}
		$policy = $o['policy_page'] ? get_permalink( (int) $o['policy_page'] ) : '';
		return [
			'ajax' => admin_url( 'admin-ajax.php' ), 'version' => (string) $o['version'], 'expire' => (int) $o['expire'],
			'layout' => $o['layout'], 'mode' => $o['mode'], 'delay' => (int) $o['delay'],
			'colors' => [ 'bg' => $o['bg'], 'text' => $o['text'], 'accent' => $o['accent'], 'accentText' => $o['accent_text'] ],
			'radius' => (int) $o['radius'],
			'text' => [ 'title' => $o['title'], 'message' => $o['message'], 'accept' => $o['accept'], 'reject' => $o['reject'], 'customize' => $o['customize'], 'save' => $o['save'], 'policyLabel' => $o['policy_label'] ],
			'policy' => $policy ? $policy : '', 'showReject' => (bool) $o['show_reject'], 'showCustomize' => (bool) $o['show_customize'],
			'reopen' => (bool) $o['reopen'], 'reopenPos' => $o['reopen_pos'], 'consentMode' => (bool) $o['consent_mode'],
			'cats' => $cats,
			'code' => [ 'preferences' => $o['code_preferences'], 'analytics' => $o['code_analytics'], 'marketing' => $o['code_marketing'] ],
		];
	}

	static function consent_defaults() {
		$o = self::o();
		if ( ! $o['enabled'] || ! $o['consent_mode'] ) {
			return;
		}
		?>
<script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments)}(function(){var s={},m=document.cookie.match(/(?:^|; )ce_consent=([^;]*)/);try{var o=JSON.parse(decodeURIComponent(m[1]));if(String(o.v)===<?php echo wp_json_encode( (string) $o['version'] ); ?>)s=o.c||{}}catch(e){}var g=function(b){return b?'granted':'denied'};gtag('consent','default',{ad_storage:g(s.marketing),ad_user_data:g(s.marketing),ad_personalization:g(s.marketing),analytics_storage:g(s.analytics),functionality_storage:g(s.preferences),personalization_storage:g(s.preferences),security_storage:'granted',wait_for_update:500})})();</script>
		<?php
	}

	static function front_assets() {
		if ( ! self::o()['enabled'] ) {
			return;
		}
		CE::register_style( 'ce-cookie', 'cookie.css' );
		wp_enqueue_style( 'ce-cookie' );
		wp_enqueue_script( 'ce-cookie', CE::asset( 'js/cookie.js' ), [], CE_VERSION, [ 'in_footer' => true, 'strategy' => 'defer' ] );
		wp_localize_script( 'ce-cookie', 'CE_COOKIE', self::front_config() );
	}

	static function admin_assets() {
		if ( 'ce-cookies' !== CE::page_slug() ) {
			return;
		}
		CE::register_style( 'ce-cookie', 'cookie.css' );
		wp_enqueue_style( 'ce-cookie' );
		wp_enqueue_script( 'ce-cookie', CE::asset( 'js/cookie.js' ), [], CE_VERSION, [ 'in_footer' => true, 'strategy' => 'defer' ] );
		wp_add_inline_script( 'ce-cookie', 'window.CE_COOKIE_ADMIN=true;', 'before' );
		wp_localize_script( 'ce-cookie', 'CE_COOKIE', self::front_config() );
	}

	/**
	 * Anonymous consent totals. Each visitor address counts at most a few times a day, and each count is one
	 * atomic row update instead of rewriting an option, so this public endpoint cannot be used to flood the database.
	 */
	static function stat() {
		$t = sanitize_key( $_POST['type'] ?? '' ); // phpcs:ignore
		if ( ! in_array( $t, [ 'accept', 'reject', 'custom' ], true ) ) {
			wp_send_json_error();
		}
		$per = (int) apply_filters( 'ce_cookie_stat_limit', 3 );
		if ( $per > 0 && CE_Throttle::hit( CE_Throttle::key( 'ckstat', CE_Net::client_ip() ), DAY_IN_SECONDS ) > $per ) {
			wp_send_json_success(); // quietly ignored: nothing the visitor needs to know
		}
		CE_Throttle::add( 'cookiestat:' . $t, 1 );
		wp_send_json_success();
	}

	/** Totals: counts stored by 1.8.x in the option, plus the counters since. */
	static function stats() {
		$s   = get_option( 'ce_cookie_stats', [] );
		$s   = is_array( $s ) ? $s : [];
		$out = [];
		foreach ( [ 'accept', 'reject', 'custom' ] as $k ) {
			$out[ $k ] = (int) ( $s[ $k ] ?? 0 ) + CE_Throttle::get( 'cookiestat:' . $k );
		}
		return $out;
	}

	static function table() {
		$rows = self::o()['cookie_list'];
		if ( ! $rows ) {
			return '';
		}
		CE::inline_css( 'ce-ck-table', '.ce-ck-table-wrap{overflow-x:auto}.ce-ck-table{width:100%;border-collapse:collapse;font-size:.92em}.ce-ck-table th,.ce-ck-table td{padding:8px 10px;border:1px solid rgba(128,128,128,.3);text-align:left;vertical-align:top}' );
		$h = '<div class="ce-ck-table-wrap"><table class="ce-ck-table"><thead><tr><th>Cookie</th><th>Provider</th><th>Purpose</th><th>Duration</th><th>Category</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$h .= '<tr><td>' . esc_html( $r['name'] ) . '</td><td>' . esc_html( $r['provider'] ) . '</td><td>' . esc_html( $r['purpose'] ) . '</td><td>' . esc_html( $r['duration'] ) . '</td><td>' . esc_html( $r['category'] ) . '</td></tr>';
		}
		return $h . '</tbody></table></div>';
	}

	/* ------------------------------------------------------------------ page */

	static function page() {
		if ( ! CE::guard( 'cookies', 'Cookie Consent' ) ) {
			return;
		}
		$tab = CE::tab( 'design', [ 'design', 'content', 'scripts', 'consent', 'list', 'stats' ] );
		$o   = self::o();
		CE::head( 'Cookie Consent', 'Ask visitors for consent in a popup that looks like it belongs on your site.', [ 'design' => 'Design', 'content' => 'Text', 'scripts' => 'Categories and scripts', 'consent' => 'Consent rules', 'list' => 'Cookie list', 'stats' => 'Statistics' ], $tab );

		$layout = [ 'box-left' => 'Box, bottom left', 'box-right' => 'Box, bottom right', 'banner-bottom' => 'Banner along the bottom', 'banner-top' => 'Banner along the top', 'modal' => 'Centered modal' ];
		$split  = in_array( $tab, [ 'design', 'content' ], true );
		if ( $split ) {
			echo '<div class="ce-split"><div class="ce-split__main">';
		}
		CE::form_start( 'cookies', $tab );

		if ( 'design' === $tab ) {
			CE::card_open( 'Show the popup' );
			CE::row( 'Cookie consent', CE::sw( 'enabled', $o['enabled'], 'Show the popup to visitors' ) );
			CE::row( 'Layout', CE::sel( 'layout', $o['layout'], $layout ) );
			CE::row( 'Delay', CE::in( 'delay', $o['delay'], 'number', 'min="0" max="30" style="width:90px"' ) . ' <span class="ce-muted">seconds before it appears</span>' );
			CE::card_close();
			CE::card_open( 'Design', 'Adaptive mode matches your site\'s font, colors and corners, and keeps text readable.' );
			CE::row( 'Color mode', CE::sel( 'mode', $o['mode'], [ 'adaptive' => 'Adapt to my site (recommended)', 'light' => 'Light', 'dark' => 'Dark', 'custom' => 'Custom colors' ] ) );
			echo '<div id="ce-custom-colors">';
			CE::row( 'Background', CE::in( 'bg', $o['bg'], 'color' ) );
			CE::row( 'Text', CE::in( 'text', $o['text'], 'color' ) );
			CE::row( 'Button', CE::in( 'accent', $o['accent'], 'color' ) );
			CE::row( 'Button text', CE::in( 'accent_text', $o['accent_text'], 'color' ) );
			CE::row( 'Corner radius', CE::in( 'radius', $o['radius'], 'number', 'min="0" max="40" style="width:90px"' ) . ' <span class="ce-muted">px</span>' );
			echo '</div>';
			CE::card_close();
			CE::card_open( 'Corner button', 'The small floating cookie button that lets visitors change their choice after they have answered.' );
			CE::row( 'Cookie button', CE::sw( 'reopen', $o['reopen'], 'Show the cookie button in the corner' ), 'Switch off to remove it from your site. Visitors can still reopen their choices from a [cooper_cookie_settings] link, for example in your footer.' );
			echo '<div id="ce-reopen-pos">';
			CE::row( 'Position', CE::sel( 'reopen_pos', $o['reopen_pos'], [ 'left' => 'Bottom left', 'right' => 'Bottom right' ] ) );
			echo '</div>';
			CE::card_close();
		}

		if ( 'content' === $tab ) {
			CE::card_open( 'Wording' );
			CE::row( 'Heading', CE::in( 'title', $o['title'] ) );
			CE::row( 'Message', CE::ta( 'message', $o['message'], 4 ) );
			CE::row( 'Accept button', CE::in( 'accept', $o['accept'] ) );
			CE::row( 'Reject button', '<div class="ce-stack">' . CE::in( 'reject', $o['reject'], 'text', 'aria-label="Reject button text"' ) . CE::sw( 'show_reject', $o['show_reject'], 'Show a reject button' ) . '</div>', 'Showing it on the first layer is required by most EU regulators.' );
			CE::row( 'Preferences button', '<div class="ce-stack">' . CE::in( 'customize', $o['customize'], 'text', 'aria-label="Preferences button text"' ) . CE::sw( 'show_customize', $o['show_customize'], 'Let visitors choose categories' ) . '</div>' );
			CE::row( 'Save button', CE::in( 'save', $o['save'] ) );
			$pages = [ 0 => 'None' ];
			foreach ( get_pages( [ 'post_status' => 'publish' ] ) as $p ) {
				$pages[ $p->ID ] = $p->post_title;
			}
			CE::row( 'Privacy policy page', CE::sel( 'policy_page', $o['policy_page'], $pages ) );
			CE::row( 'Link text', CE::in( 'policy_label', $o['policy_label'] ) );
			CE::card_close();
		}

		if ( 'scripts' === $tab ) {
			CE::card_open( 'Categories', 'Choose which categories visitors can control and describe each one.' );
			foreach ( $o['cats'] as $k => $c ) {
				$ctl = CE::in( 'cats][' . $k . '][label', $c['label'], 'text', 'aria-label="Name visitors see"' ) . CE::ta( 'cats][' . $k . '][desc', $c['desc'], 2, 'aria-label="Description"' );
				if ( 'necessary' !== $k ) {
					$ctl = CE::sw( 'cats][' . $k . '][on', $c['on'], 'Offer this category' ) . $ctl;
				} else {
					$ctl = '<span class="ce-muted">Always on</span>' . $ctl;
				}
				CE::row( ucfirst( $k ), '<div class="ce-stack">' . $ctl . '</div>' );
			}
			CE::card_close();
			$can = current_user_can( 'unfiltered_html' );
			CE::card_open( 'Scripts that wait for consent', 'Paste tracking snippets here. They load only after the visitor allows that category.' . ( $can ? '' : ' <strong>Only users who may post unfiltered HTML can edit these.</strong>' ) );
			foreach ( [ 'preferences' => 'Preferences', 'analytics' => 'Analytics', 'marketing' => 'Marketing' ] as $k => $l ) {
				CE::row( $l . ' scripts', CE::ta( 'code_' . $k, $o[ 'code_' . $k ], 5, 'class="ce-mono"' . ( $can ? '' : ' readonly' ) . ' placeholder="&lt;script src=&quot;…&quot;&gt;&lt;/script&gt;"' ) );
			}
			echo '<p class="ce-help">Scripts already on your pages can be held back too. Change <code>type="text/javascript"</code> to <code>type="text/plain"</code> and add <code>data-ce-category="analytics"</code>. Iframes can use <code>data-src</code> plus the same attribute.</p>';
			CE::card_close();
		}

		if ( 'consent' === $tab ) {
			CE::card_open( 'How consent is remembered' );
			CE::row( 'Remember choice for', CE::in( 'expire', $o['expire'], 'number', 'min="1" max="730" style="width:100px"' ) . ' <span class="ce-muted">days</span>' );
			CE::row( 'Google Consent Mode v2', CE::sw( 'consent_mode', $o['consent_mode'], 'Send consent signals to Google tags' ), 'Sets every signal to denied until the visitor agrees. Required for Google Ads and Analytics in the EEA.' );
			CE::row( 'Ask everyone again', '<button type="submit" class="ce-btn ce-btn--ghost ce-btn--sm" name="ce[reset]" value="1" data-confirm="Every visitor will be asked for consent again. Continue?">Reset all consent</button> <span class="ce-muted">Currently version ' . (int) $o['version'] . '. Use this after you change what you collect.</span>' );
			CE::card_close();
			echo '<p class="ce-help">Place <code>[cooper_cookie_settings]</code> anywhere to add a "Cookie settings" link, for example in your footer or privacy policy.</p>';
		}

		if ( 'list' === $tab ) {
			CE::card_open( 'Cookie declaration', 'Shown wherever you place <code>[cooper_cookie_table]</code>, usually on your cookie policy page.' );
			echo CE::repeater( 'cookie_list', $o['cookie_list'], [ // phpcs:ignore
				'name'     => [ 'label' => 'Cookie name' ],
				'provider' => [ 'label' => 'Provider' ],
				'purpose'  => [ 'label' => 'Purpose', 'flex' => 2 ],
				'duration' => [ 'label' => 'Duration' ],
				'category' => [ 'label' => 'Category', 'type' => 'select', 'opts' => [ 'Necessary' => 'Necessary', 'Preferences' => 'Preferences', 'Analytics' => 'Analytics', 'Marketing' => 'Marketing' ] ],
			], 'Add cookie' );
			CE::card_close();
		}

		if ( 'stats' !== $tab ) {
			CE::form_end();
		} else {
			$s = self::stats();
			$t = max( 1, array_sum( $s ) );
			CE::card_open( 'What visitors chose', 'Anonymous totals since the plugin was set up. No personal data is recorded; each visitor counts at most three times a day.' );
			echo '<div class="ce-grid ce-grid--3">';
			foreach ( [ 'accept' => 'Accepted all', 'custom' => 'Chose categories', 'reject' => 'Rejected all' ] as $k => $l ) {
				$n = (int) ( $s[ $k ] ?? 0 );
				echo '<div class="ce-kv"><b>' . (int) round( $n / $t * 100 ) . '%</b><span>' . esc_html( $l ) . ' · ' . (int) $n . '</span><div class="ce-progress"><i style="width:' . (int) round( $n / $t * 100 ) . '%"></i></div></div>';
			}
			echo '</div>';
			CE::card_close();
		}

		if ( $split ) {
			echo '</div><aside class="ce-split__side"><div class="ce-sticky"><div class="ce-card"><div class="ce-card__head"><h3>Live preview</h3><p>Shown on a sample site. On yours it adopts your own theme.</p></div>';
			echo '<div class="ce-prevbar"><label>Sample site <select id="ce-prev-theme"><option value="light">Light</option><option value="dark">Dark</option><option value="warm">Warm</option><option value="forest">Forest</option></select></label></div>';
			echo '<div class="ce-prevsite ce-prevsite--light" id="ce-prevsite"><div class="ce-prevsite__nav"><b>Brand</b> <a href="#" onclick="return false">Home</a> <a href="#" onclick="return false">Shop</a> <button type="button" class="button" onclick="return false">Sign up</button></div><div class="ce-prevsite__body"><h4>A page on your site</h4><p>The popup picks up your fonts, background, text color and button style automatically.</p><p><a href="#" onclick="return false">A link</a></p></div><div class="ce-prevsite__stage" id="ce-prev-stage"></div></div></div></div></aside></div>';
		}
		CE::foot();
	}

	static function save( $d, $tab ) {
		$o = self::o();
		if ( ! empty( $d['reset'] ) ) {
			$o['version'] = (int) $o['version'] + 1;
			update_option( 'ce_cookies', $o );
			if ( CE::enabled( 'perf' ) ) {
				CE_Perf::purge();
			}
			return 'saved';
		}
		$text = [ 'title', 'accept', 'reject', 'customize', 'save', 'policy_label' ];
		$bool = [ 'enabled', 'show_reject', 'show_customize', 'reopen', 'consent_mode' ];
		foreach ( $text as $k ) {
			if ( isset( $d[ $k ] ) ) {
				$o[ $k ] = sanitize_text_field( $d[ $k ] );
			}
		}
		foreach ( $bool as $k ) {
			if ( isset( $d[ $k ] ) ) {
				$o[ $k ] = CE::b( $d[ $k ] );
			}
		}
		if ( isset( $d['message'] ) ) {
			$o['message'] = sanitize_textarea_field( $d['message'] );
		}
		foreach ( [ 'bg', 'text', 'accent', 'accent_text' ] as $k ) {
			if ( isset( $d[ $k ] ) && sanitize_hex_color( $d[ $k ] ) ) {
				$o[ $k ] = sanitize_hex_color( $d[ $k ] );
			}
		}
		if ( isset( $d['layout'] ) && in_array( $d['layout'], [ 'box-left', 'box-right', 'banner-bottom', 'banner-top', 'modal' ], true ) ) {
			$o['layout'] = $d['layout'];
		}
		if ( isset( $d['mode'] ) && in_array( $d['mode'], [ 'adaptive', 'light', 'dark', 'custom' ], true ) ) {
			$o['mode'] = $d['mode'];
		}
		if ( isset( $d['reopen_pos'] ) ) {
			$o['reopen_pos'] = 'right' === $d['reopen_pos'] ? 'right' : 'left';
		}
		foreach ( [ 'radius' => [ 0, 40 ], 'delay' => [ 0, 30 ], 'expire' => [ 1, 730 ] ] as $k => $r ) {
			if ( isset( $d[ $k ] ) ) {
				$o[ $k ] = max( $r[0], min( $r[1], (int) $d[ $k ] ) );
			}
		}
		if ( isset( $d['policy_page'] ) ) {
			$o['policy_page'] = (int) $d['policy_page'];
		}
		if ( isset( $d['cats'] ) && is_array( $d['cats'] ) ) {
			foreach ( $d['cats'] as $k => $c ) {
				if ( isset( $o['cats'][ $k ] ) ) {
					$o['cats'][ $k ]['label'] = sanitize_text_field( $c['label'] ?? $o['cats'][ $k ]['label'] );
					$o['cats'][ $k ]['desc']  = sanitize_textarea_field( $c['desc'] ?? $o['cats'][ $k ]['desc'] );
					if ( 'necessary' !== $k ) {
						$o['cats'][ $k ]['on'] = CE::b( $c['on'] ?? 0 );
					}
				}
			}
		}
		if ( 'scripts' === $tab && current_user_can( 'unfiltered_html' ) ) {
			foreach ( [ 'preferences', 'analytics', 'marketing' ] as $k ) {
				$o[ 'code_' . $k ] = isset( $d[ 'code_' . $k ] ) ? (string) $d[ 'code_' . $k ] : '';
			}
		}
		if ( 'list' === $tab ) {
			$rows = [];
			foreach ( (array) ( $d['cookie_list'] ?? [] ) as $r ) {
				if ( empty( trim( $r['name'] ?? '' ) ) ) {
					continue;
				}
				$rows[] = [ 'name' => sanitize_text_field( $r['name'] ), 'provider' => sanitize_text_field( $r['provider'] ?? '' ), 'purpose' => sanitize_text_field( $r['purpose'] ?? '' ), 'duration' => sanitize_text_field( $r['duration'] ?? '' ), 'category' => sanitize_text_field( $r['category'] ?? 'Necessary' ) ];
			}
			$o['cookie_list'] = $rows;
		}
		update_option( 'ce_cookies', $o );
		if ( CE::enabled( 'perf' ) ) {
			CE_Perf::purge();
		}
		return 'saved';
	}
}
