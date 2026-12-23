<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Feature tours. When an update changes the first or second number of the version (1.10.x → 1.11.0), administrators
 * get a short, version-specific setup: what is new, what each feature does, and its settings, before they carry on.
 * Updates that only change the last number (1.11.0 → 1.11.1) keep the one-line announcement instead.
 *
 * Each feature version has its own steps (steps_1_11) and saver (save_1_11). A version without them falls back to
 * the announcement, so a tour is only ever shown when one has been written.
 */
class CE_Tour {

	/** "1.11.2" → "1.11" */
	static function line( $v ) {
		return implode( '.', array_slice( explode( '.', (string) $v ), 0, 2 ) );
	}

	static function key( $v ) {
		return str_replace( '.', '_', self::line( $v ) );
	}

	/** True when this version has a tour written for it. */
	static function exists( $v = CE_VERSION ) {
		return method_exists( __CLASS__, 'steps_' . self::key( $v ) ) && method_exists( __CLASS__, 'save_' . self::key( $v ) );
	}

	/** An update from $prev that deserves a tour: the feature line changed and this line has one. */
	static function due( $prev ) {
		return $prev && version_compare( $prev, CE_VERSION, '<' ) && self::line( $prev ) !== self::line( CE_VERSION ) && self::exists();
	}

	static function pending() {
		$v = get_option( 'ce_feature_tour' );
		return $v && self::line( $v ) === self::line( CE_VERSION ) && self::exists();
	}

	static function url() {
		return CE::url( 'ce-setup', [ 'tour' => self::line( CE_VERSION ) ] );
	}

	/* ------------------------------------------------------------------ screen */

	static function screen() {
		$k = self::key( CE_VERSION );
		$sw  = function ( $name, $checked, $attr = '' ) {
			return '<span class="cs-sw"><input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . checked( $checked, true, false ) . ' ' . $attr . '><i></i></span>';
		};
		$opt = function ( $name, $checked, $title, $desc, $icon, $attr = '', $cls = '' ) use ( $sw ) {
			return '<label class="cs-opt ' . esc_attr( $cls ) . '"' . ( false !== strpos( $cls, 'cs-opt--sub' ) ? ' data-if="' . esc_attr( $attr ) . '"' : '' ) . '><span class="cs-opt__ico">' . CE::icon( $icon ) . '</span><span class="cs-opt__txt"><strong>' . esc_html( $title ) . '</strong><em>' . esc_html( $desc ) . '</em></span>' . $sw( $name, $checked ) . '</label>';
		};
		$step = function ( $key, $title, $sub, $cls = '' ) {
			echo '<section class="cs-step ' . esc_attr( $cls ) . '" data-step="' . esc_attr( $key ) . '" aria-label="' . esc_attr( $title ) . '">';
			echo '<h2>' . esc_html( $title ) . '</h2><p class="cs-sub">' . esc_html( $sub ) . '</p>';
		};
		$line = self::line( CE_VERSION );
		wp_register_style( 'ce-tour', CE::asset( 'css/setup.css' ), [], CE_VERSION );
		wp_register_script( 'ce-tour', CE::asset( 'js/setup.js' ), [], CE_VERSION, [ 'strategy' => 'defer', 'in_footer' => true ] );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="color-scheme" content="light dark">
<meta name="robots" content="noindex">
<title><?php echo esc_html( 'What’s new in Core Essentials ' . $line ); ?></title>
<?php wp_print_styles( [ 'ce-tour' ] ); ?>
<style>:root{--ce-accent:<?php echo esc_html( CE::accent() ); ?>}</style>
<script>try{var t=localStorage.getItem('ce-setup-theme');if(t)document.documentElement.dataset.theme=t}catch(e){}</script>
</head>
<body class="cs-tour">
<div class="cs-bg" aria-hidden="true"><div class="cs-mesh"><i></i><i></i><i></i></div><img class="cs-art" alt=""></div>
<a class="cs-credit" target="_blank" rel="noopener" hidden></a>
<div class="cs-corner">
	<button type="button" class="cs-theme" aria-label="Switch between light and dark"><?php echo CE::icon( 'sun' ) . CE::icon( 'moon' ); // phpcs:ignore ?></button>
	<a class="cs-skip" href="<?php echo esc_url( admin_url() ); ?>">Back to WordPress</a>
</div>
<form class="cs-win" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-first="See what’s new" data-last="Start using WordPress" data-finish="Saving…" novalidate>
	<input type="hidden" name="action" value="ce_tour">
	<input type="hidden" name="tour" value="<?php echo esc_attr( $line ); ?>">
	<?php wp_nonce_field( 'ce_tour' ); ?>
	<div class="cs-viewport">
	<?php call_user_func( [ __CLASS__, 'steps_' . $k ], $step, $opt, $sw ); ?>
	</div>
	<footer class="cs-nav">
		<button type="button" class="cs-btn cs-btn--quiet" data-go="back">Back</button>
		<div class="cs-dots" aria-hidden="true"></div>
		<button type="button" class="cs-btn" data-go="next">See what’s new</button>
	</footer>
</form>
<script>window.CE_SETUP=<?php echo wp_json_encode( [ 'ajax' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( 'ce_setup' ) ] ); ?>;</script>
<?php wp_print_scripts( [ 'ce-tour' ] ); ?>
</body>
</html>
		<?php
		exit;
	}

	/** The opening card every tour shares: version, headline and the list of what is new. $items = [ icon, title, line ] */
	static function hello( $title, $lede, $items ) {
		echo '<section class="cs-step cs-hello cs-tour-hello is-on" data-step="hello" aria-label="What’s new">';
		echo '<div class="cs-hello__logo">' . CE::logo( 56 ) . '</div>'; // phpcs:ignore
		echo '<span class="cs-ver">Core Essentials ' . esc_html( self::line( CE_VERSION ) ) . '</span>';
		echo '<h1 class="cs-tour-title">' . esc_html( $title ) . '</h1>';
		echo '<p class="cs-lede">' . esc_html( $lede ) . '</p>';
		echo '<ul class="cs-news">';
		foreach ( $items as $i => $it ) {
			echo '<li style="--i:' . (int) $i . '"><span class="cs-news__ico">' . ( 0 === strpos( $it[0], '<svg' ) ? $it[0] : CE::icon( $it[0] ) ) . '</span><span><strong>' . esc_html( $it[1] ) . '</strong><em>' . esc_html( $it[2] ) . '</em></span></li>'; // phpcs:ignore
		}
		echo '</ul></section>';
	}

	/* -------------------------------------------------------------------- 1.11 */

	static function steps_1_11( $step, $opt, $sw ) {
		$n     = CE_Noise::o();
		$noise = CE::enabled( 'noise' );
		$ui    = CE_CoreUI::raw();
		$uion  = CE::enabled( 'coreui' );
		$woo   = class_exists( 'WooCommerce' );

		self::hello( 'A quieter, faster admin', 'Here’s what’s new. It takes a minute, and you can change any of it later.', array_filter( [
			[ 'bell-off', 'Noise Remover', 'Sales pitches and deactivation surveys from other plugins, gone.' ],
			$uion ? [ 'users', 'Users' . ( $woo ? ' and Products' : '' ) . ', out of beta', 'The Essentials look on more of WordPress, on by default.' ] : null,
			[ 'panels-top-left', 'Smoother tabs', 'Tabs slide between sections again, even when the page reloads.' ],
		] ) );

		$step( 'noise', 'Meet Noise Remover', 'Noise Remover hides upgrade prompts, sales banners and deactivation surveys from other plugins. Warnings and errors are always shown.' );
		?>
		<div class="cs-noise" aria-hidden="true">
			<div class="cs-noise__n is-promo"><b></b><span>🎉 Black Friday: 60% off Pro</span><i>Upgrade now</i></div>
			<div class="cs-noise__n is-review"><b></b><span>Enjoying this plugin? Rate us ★★★★★</span></div>
			<div class="cs-noise__n is-keep"><b></b><span>Your database needs an update</span><i>Update</i></div>
			<div class="cs-noise__chip"><?php echo CE::icon( 'eye-off' ); // phpcs:ignore ?>2 promotions hidden <em>Show</em></div>
		</div>
		<div class="cs-list">
		<?php
		echo $opt( 'mods[noise]', $noise, 'Use Noise Remover', 'You can switch it off any time in Plugins › Noise Remover.', 'bell-off', '', '' ); // phpcs:ignore
		echo $opt( 'noise[notices]', $noise && $n['notices'], 'Hide sales and upgrade notices', 'A chip shows how many were hidden, and brings them back.', 'megaphone', 'mods[noise]', 'cs-opt--sub' ); // phpcs:ignore
		echo $opt( 'noise[reviews]', $noise && $n['reviews'], 'Hide review requests', '“Rate us five stars” banners.', 'star', 'mods[noise]', 'cs-opt--sub' ); // phpcs:ignore
		echo $opt( 'noise[menus]', $noise && $n['menus'], 'Remove upgrade links', '“Upgrade” and “Go Pro” in the sidebar and on the Plugins screen.', 'link', 'mods[noise]', 'cs-opt--sub' ); // phpcs:ignore
		echo $opt( 'noise[surveys]', $noise && $n['surveys'], 'Skip deactivation surveys', 'Deactivate goes straight through.', 'circle-x', 'mods[noise]', 'cs-opt--sub' ); // phpcs:ignore
		?>
		</div>
		</section>
		<?php
		if ( $uion ) {
			$step( 'screens', 'Users' . ( $woo ? ' and Products' : '' ) . ', out of beta', 'These screens now use the Essentials layout. Columns, fields and plugin additions work as before.' );
			echo '<div class="cs-list">';
			echo $opt( 'coreui[users]', true, 'Users and Edit Profile', 'Scan the Users list faster, and switch between All users, Add user and Your profile with tabs.', 'users' ); // phpcs:ignore
			if ( $woo ) {
				echo $opt( 'coreui[products]', true, 'Products', 'Price and stock easy to scan, with Add, Export and Import together.', 'package' ); // phpcs:ignore
			}
			echo '</div>';
			if ( ! $woo ) {
				echo '<p class="cs-hint">The Products screen joins them when WooCommerce is active.</p>';
			}
			echo '</section>';

			?>
			<?php
		}
		?>
		<section class="cs-step cs-done" data-step="done" aria-label="Finished">
			<div class="cs-check"><svg viewBox="0 0 52 52" aria-hidden="true"><circle cx="26" cy="26" r="24"/><path d="m15 27 7.5 7.5L38 19"/></svg></div>
			<h2>You&rsquo;re up to date</h2>
			<p class="cs-sub">Core Essentials <?php echo esc_html( CE_VERSION ); ?> is ready. Here&rsquo;s where to find what&rsquo;s new.</p>
			<ul class="cs-where">
				<li data-if="mods[noise]"><?php echo CE::icon( 'bell-off' ); // phpcs:ignore ?><strong>Noise Remover</strong><span>Plugins › Noise Remover</span></li>
				<?php if ( $uion ) : ?>
				<li><?php echo CE::icon( 'users' ); // phpcs:ignore ?><strong>Core screens</strong><span>Settings › Core Essentials › Essentials UI+</span></li>
				<?php endif; ?>
			</ul>
			<p class="cs-foot">Also in this update: tabs slide smoothly again, and pages now credit CL Essentials.</p>
		</section>
		<?php
	}

	static function save_1_11( $in ) {
		$on = ! empty( $in( 'mods' )['noise'] );
		CE::set_modules( [ 'noise' => $on ? 1 : 0 ] );
		if ( $on ) {
			$v = $in( 'noise' );
			$o = CE_Noise::o();
			foreach ( [ 'notices', 'reviews', 'menus', 'surveys' ] as $k ) {
				$o[ $k ] = empty( $v[ $k ] ) ? 0 : 1;
			}
			update_option( 'ce_noise', $o );
		}
		if ( CE::enabled( 'coreui' ) ) {
			$ui = CE_CoreUI::raw();
			$v  = $in( 'coreui' );
			$ui['users'] = empty( $v['users'] ) ? 0 : 1;
			if ( class_exists( 'WooCommerce' ) ) {
				$ui['products'] = empty( $v['products'] ) ? 0 : 1;
			}
			unset( $ui['island'] );
			update_option( 'ce_coreui', $ui );
		}
	}

	/* -------------------------------------------------------------------- 1.12 */

	static function steps_1_12( $step, $opt, $sw ) {
		$ui    = CE_Guard::o();
		$uion  = true; // sign-in security no longer depends on Essentials UI+
		$cap   = CE_Login::captcha();
		$mail  = CE_TwoFactor::smtp_working();
		self::hello( 'A safer way in', 'This update is about signing in: a new page, passkeys and protection against password guessing. It takes a minute.', [
			[ 'lock', 'A new sign-in page', 'The setup assistant’s look, light or dark, with nothing loaded from other servers.' ],
			[ 'fingerprint', 'Passkeys', 'Sign in with a fingerprint, face or device PIN. Nothing to phish.' ],
			[ 'shield-check', 'Protection built in', 'Lockouts, no account guessing, and your captcha on sign-in.' ],
			[ 'mail', 'Two-step sign-in', 'A code by email after the password, once SMTP is sending.' ],
		] );
		if ( ! $uion ) {
			$step( 'signin', 'Turn on Essentials UI+ to use these', 'The new sign-in page, passkeys and sign-in protection are part of Essentials UI+, which is switched off on this site. Switch it on from the Core Essentials dashboard, then find them under Sign-in security.' );
			echo '</section>';
		} else {
			$step( 'signin', 'A sign-in page to match', 'A redesigned sign-in page in light or dark, with a background image served from your own site. Captcha and social sign-in plugins continue to work.' );
			echo '<div class="cs-loginart" aria-hidden="true"><div class="cs-loginart__card"><span class="cs-loginart__ico">' . esc_html( mb_strtoupper( mb_substr( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ?: 'W', 0, 1 ) ) ) . '</span><b>' . esc_html( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ) . '</b><i></i><i></i><em>Log In</em><span class="cs-loginart__pk">' . CE::icon( 'fingerprint' ) . 'Sign in with a passkey</span></div></div>'; // phpcs:ignore
			echo '<div class="cs-list">';
			echo $opt( 'tour[login_look]', ! empty( $ui['login_look'] ), 'Use the new sign-in page', 'Switch back to WordPress’s own page any time.', 'lock' ); // phpcs:ignore
			echo '</div></section>';

			$step( 'protect', 'Protection against guessing', 'Most attacks on WordPress are robots trying passwords. These stop them without getting in your way.' );
			echo '<div class="cs-list">';
			echo $opt( 'tour[login_guard]', ! empty( $ui['login_guard'] ), 'Lock out repeated failures', sprintf( '%d wrong tries from one connection, and password sign-in pauses. Passkeys still work.', CE_Lockouts::o( 'tries' ) ), 'shield-check' ); // phpcs:ignore
			echo $cap
				? $opt( 'tour[login_captcha]', ! empty( $ui['login_captcha'] ), 'Captcha on sign-in', 'Uses ' . CE_Forms::CAPTCHA[ $cap['p'] ][0] . ' from Settings › Security › Captcha, on sign-in, lost password and registration.', 'puzzle' ) // phpcs:ignore
				: '<p class="cs-hint">Set up a captcha in Settings › Security › Captcha to use it on sign-in as well.</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup
			echo $mail
				? $opt( 'tour[tfa]', ! empty( $ui['tfa'] ), 'Two-step sign-in for administrators', 'A 6-digit code by email after the password. You can include editors or everyone later.', 'mail' ) // phpcs:ignore
				: '<p class="cs-hint">Two-step sign-in by email unlocks once the Email Connector has sent an email.</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup
			echo '</div></section>';

			$step( 'passkeys', 'Passkeys', 'Sign in with your fingerprint, face or device PIN. Passkeys only work on this site and cannot be phished.' );
			echo '<div class="cs-pkart" aria-hidden="true"><span>' . CE::icon( 'fingerprint' ) . '</span></div>'; // phpcs:ignore
			echo '<div class="cs-list">';
			echo $opt( 'tour[passkeys]', ! empty( $ui['passkeys'] ), 'Let people sign in with a passkey', 'Each person adds theirs on their profile. You can add yours right after this.', 'fingerprint' ); // phpcs:ignore
			echo '</div></section>';
		}
		?>
		<section class="cs-step cs-done" data-step="done" aria-label="Finished">
			<div class="cs-check"><svg viewBox="0 0 52 52" aria-hidden="true"><circle cx="26" cy="26" r="24"/><path d="m15 27 7.5 7.5L38 19"/></svg></div>
			<h2>You&rsquo;re up to date</h2>
			<p class="cs-sub">Core Essentials <?php echo esc_html( CE_VERSION ); ?> is ready. Here&rsquo;s where to find what&rsquo;s new.</p>
			<ul class="cs-where">
				<li><?php echo CE::icon( 'shield-check' ); // phpcs:ignore ?><strong>Sign-in security</strong><span>Settings › Security › Sign-in</span></li>
				<li data-if="tour[passkeys]"><?php echo CE::icon( 'fingerprint' ); // phpcs:ignore ?><strong>Your passkeys</strong><span>Users › Profile › Passkeys</span></li>
			</ul>
		</section>
		<?php
	}

	static function save_1_12( $in ) {
		$v  = $in( 'tour' );
		$ui = [];
		foreach ( [ 'login_look', 'login_guard', 'passkeys' ] as $k ) {
			$ui[ $k ] = empty( $v[ $k ] ) ? 0 : 1;
		}
		if ( CE_Login::captcha() ) {
			$ui['login_captcha'] = empty( $v['login_captcha'] ) ? 0 : 1;
		}
		if ( CE_TwoFactor::smtp_working() ) {
			$ui['tfa'] = empty( $v['tfa'] ) ? 0 : 1;
		}
		CE_Guard::set( $ui );
	}

	/* -------------------------------------------------------------------- 1.14 (and 1.13) */

	static function steps_1_14( $step, $opt, $sw ) {
		$st  = CE_Vault::status();
		$src = CE_Crypto::source();
		self::hello( 'Security, in one place', 'Security now has its own section in the sidebar, and data Core Essentials stores is encrypted. No setup is required.', [
			[ 'fingerprint', 'Passkeys', 'Sealed, and tied to their account so they can’t be copied to another.' ],
			[ 'inbox', 'Form entries and files', 'Answers, IP addresses, browsers and uploaded files.' ],
			[ 'key-round', 'Keys and secrets', 'Captcha secrets, the SMTP login and API keys.' ],
			[ 'mail', 'Sign-in codes and the email log', 'Codes in flight, recipients, subjects and errors.' ],
		] );

		$step( 'vault', 'What is encrypted', 'Each kind of data has its own key, derived from a secret in wp-config.php that never goes in the database. Older data is encrypted in the background, a batch at a time.' );
		echo '<div class="cs-vaultart" aria-hidden="true">';
		foreach ( [ 'fingerprint', 'inbox', 'file-lock', 'key-round', 'mail' ] as $i => $ic ) {
			echo '<span style="--i:' . (int) $i . '">' . CE::icon( $ic ) . '</span>'; // phpcs:ignore
		}
		echo '<b>' . CE::icon( 'lock' ) . '</b></div>'; // phpcs:ignore
		$state = [
			'ok'      => 'Everything is encrypted.',
			'sealing' => 'Encrypting existing data. This continues in the background if you close this window.',
			'lost'    => 'Data encrypted earlier can’t be read with the keys in wp-config.php. The Core Essentials dashboard explains how to fix it.',
			'off'     => CE_Crypto::unavailable_reason() . ' Until then, data is stored as before.',
		][ $st ];
		echo '<p class="cs-hint cs-vault-state cs-vault-state--' . esc_attr( $st ) . '">' . esc_html( $state ) . '</p>';
		echo '<p class="cs-hint">WordPress’s own passwords were already hashed by WordPress, and sign-in codes were already stored as one-way hashes. Those stay as they are: a hash can’t be read back at all, which is stronger than encryption.</p>';
		echo '</section>';

		$made = ! empty( CE_Vault::key_info()['at'] );
		if ( 'constant' === $src || $made ) {
			$step( 'key', 'Core has its own key', $made ? 'Core added a key of its own to wp-config.php, outside the database, so security tools that change the WordPress salts can’t lock this data away.' : 'Core uses CE_ENCRYPTION_KEY from wp-config.php, outside the database.' );
			echo '<div class="cs-pkart" aria-hidden="true"><span>' . CE::icon( 'key-round' ) . '</span></div>'; // phpcs:ignore
			echo '<p class="cs-hint"><strong>Save a copy of the key.</strong> Without it, encrypted data can’t be read, even from your own backups. Settings › Security › Encryption shows it once you type your password.</p></section>';
		} elseif ( 'lost' !== $st ) {
			$why  = (string) ( CE_Vault::key_info()['why'] ?? '' );
			$snip = CE_Vault::key_snippet();
			$step( 'key', 'One line for wp-config.php', 'The key comes from the WordPress salts for now. Some security tools change the salts to sign everyone out, and that would lock this data away. ' . ( $why ? $why . ' ' : '' ) . 'Give Core a key of its own:' );
			echo '<div class="cs-snippet"><code>' . esc_html( $snip ) . '</code><button type="button" class="cs-btn cs-btn--quiet cs-copy" data-copy="' . esc_attr( $snip ) . '">Copy</button></div>';
			echo '<p class="cs-hint">Paste it above “That’s all, stop editing” in wp-config.php. It is not stored anywhere else, so keep a copy in a password manager.</p>';
			echo '</section>';
		}

		$step( 'section', 'Security has its own place', 'Sign-in settings moved out of Essentials UI+ into Security in the sidebar, next to Encryption. They now work whether or not Essentials UI+ is switched on.' );
		echo '<div class="cs-list">';
		echo '<p class="cs-hint">' . CE::icon( 'shield-check' ) . ' <strong>Settings › Security › Sign-in</strong>: the sign-in page, lockouts, captcha, passkeys and two-step sign-in.</p>'; // phpcs:ignore
		echo '<p class="cs-hint">' . CE::icon( 'lock' ) . ' <strong>Settings › Security › Encryption</strong>: status, the key and its backup.</p>'; // phpcs:ignore
		echo '</div></section>';
		?>
		<section class="cs-step cs-done" data-step="done" aria-label="Finished">
			<div class="cs-check"><svg viewBox="0 0 52 52" aria-hidden="true"><circle cx="26" cy="26" r="24"/><path d="m15 27 7.5 7.5L38 19"/></svg></div>
			<h2>You&rsquo;re up to date</h2>
			<p class="cs-sub">Core Essentials <?php echo esc_html( CE_VERSION ); ?> is ready.</p>
			<ul class="cs-where">
				<li><?php echo CE::icon( 'shield-check' ); // phpcs:ignore ?><strong>Sign-in settings</strong><span>Settings › Security › Sign-in</span></li>
				<li><?php echo CE::icon( 'lock' ); // phpcs:ignore ?><strong>Encryption and your key</strong><span>Settings › Security › Encryption</span></li>
			</ul>
		</section>
		<?php
	}

	static function save_1_14( $in ) {
		CE_Vault::run( 5 ); // a head start; the rest runs in the background
	}

	/** Where finishing the 1.14 tour leads. */
	static function after_1_14() {
		return empty( CE_Vault::key_info()['saved'] ) && 'constant' === CE_Crypto::source() ? CE_Guard::url( 'encryption', [ 'ce_msg' => 'tour_saved' ] ) : CE_Guard::url( 'signin', [ 'ce_msg' => 'tour_saved' ] );
	}

	/* -------------------------------------------------------------------- 1.15 */

	static function steps_1_15( $step, $opt, $sw ) {
		$on = CE::enabled( 'smtp' );
		self::hello( 'Email, your way', 'The SMTP Mailer is now the Email Connector. Keep SMTP, or send through SendGrid, Mailgun, Postmark, Brevo, Amazon SES or Resend with an API key.', [
			[ 'send', 'Six email APIs', 'HTTPS instead of mail ports: faster, and it works on hosts that block SMTP.' ],
			[ 'key-round', 'Keys stay secret', 'Encrypted before they are stored, never shown again, hidden from logs.' ],
			[ 'mail-check', 'Everything else the same', 'The test tool, the email log and sign-in codes work with every connector.' ],
		] );
		$step( 'email', 'Which email connector?', $on ? 'Choose how this site sends email. Your current settings are filled in.' : 'The Email Connector is switched off on this site, so WordPress sends with PHP mail(), which often lands in spam.', 'cs-step--scroll' );
		echo '<div class="cs-scroll">';
		if ( ! $on ) {
			echo '<div class="cs-list">' . $opt( 'tour[smtp]', false, 'Use the Email Connector', 'Send through SMTP or a provider’s API.', 'mail' ) . '</div>'; // phpcs:ignore
			echo '<div data-if="tour[smtp]">';
		}
		CE_SMTP::setup_fields( 'email' );
		if ( ! $on ) {
			echo '</div>';
		}
		echo '</div></section>';
		?>
		<section class="cs-step cs-done" data-step="done" aria-label="Finished">
			<div class="cs-check"><svg viewBox="0 0 52 52" aria-hidden="true"><circle cx="26" cy="26" r="24"/><path d="m15 27 7.5 7.5L38 19"/></svg></div>
			<h2>You&rsquo;re up to date</h2>
			<p class="cs-sub">Core Essentials <?php echo esc_html( CE_VERSION ); ?> is ready. Send a test email to check your connector.</p>
			<ul class="cs-where">
				<li><?php echo CE::icon( 'mail' ); // phpcs:ignore ?><strong>Email Connector</strong><span>Settings › Email Connector</span></li>
				<li><?php echo CE::icon( 'shield-check' ); // phpcs:ignore ?><strong>Sign-in and encryption</strong><span>Security</span></li>
			</ul>
		</section>
		<?php
	}

	static function save_1_15( $in ) {
		if ( ! CE::enabled( 'smtp' ) ) {
			if ( empty( $in( 'tour' )['smtp'] ) ) {
				return;
			}
			CE::set_modules( [ 'smtp' => 1 ] );
		}
		CE_SMTP::setup_save( $in( 'email' ) );
	}

	/** Where finishing the 1.15 tour leads: the test, to prove the connector works. */
	static function after_1_15() {
		return CE::enabled( 'smtp' ) ? CE::url( 'ce-smtp', [ 'tab' => 'test', 'ce_msg' => 'tour_saved' ] ) : CE::url( 'cooper-essentials', [ 'ce_msg' => 'tour_saved' ] );
	}

	/* --------------------------------------------------------------------- 3.2 */

	static function steps_3_2( $step, $opt, $sw ) {
		self::hello( 'Plugin Manager is ready', 'The new Plugins screen is out of beta. It shows what each plugin really costs, and it keeps a copy before every update in case one breaks your site.', [
			[ 'timer', 'Honest load times', 'Measure now counts the work each plugin does while a page is built, not just loading its files.' ],
			[ 'history', 'Tidy rollback copies', 'Up to two per plugin, cleared after 90 days, when a plugin is deleted, and kept under 400 MB.' ],
			[ 'refresh-cw', 'Always current', 'Updates, numbers and copies refresh in place. Check for updates without leaving the page.' ],
		] );
		$step( 'plugins', 'Use Plugin Manager?', 'It replaces the Plugins screen. The classic screen is still one click away.' );
		echo '<div class="cs-list">' . $opt( 'tour[plugins]', true, 'Plugin Manager', 'Load times, safe updates with automatic rollback, bulk actions.', 'plug' ) . '</div>'; // phpcs:ignore
		echo '</section>';
		?>
		<section class="cs-step cs-done" data-step="done" aria-label="Finished">
			<div class="cs-check"><svg viewBox="0 0 52 52" aria-hidden="true"><circle cx="26" cy="26" r="24"/><path d="m15 27 7.5 7.5L38 19"/></svg></div>
			<h2>You&rsquo;re up to date</h2>
			<p class="cs-sub">Core Essentials <?php echo esc_html( CE_VERSION ); ?> is ready. Select Measure now on the Plugins screen to see what each plugin costs.</p>
			<ul class="cs-where">
				<li><?php echo CE::icon( 'plug' ); // phpcs:ignore ?><strong>Plugin Manager</strong><span>Plugins</span></li>
				<li><?php echo CE::icon( 'sliders-horizontal' ); // phpcs:ignore ?><strong>Switch it on or off</strong><span>Essentials UI+ › WordPress screens</span></li>
			</ul>
		</section>
		<?php
	}

	static function save_3_2( $in ) {
		$on = ! empty( $in( 'tour' )['plugins'] );
		if ( $on && ! CE::enabled( 'coreui' ) ) {
			CE::set_modules( [ 'coreui' => 1 ] );
		}
		if ( CE::enabled( 'coreui' ) ) {
			$ui            = CE_CoreUI::raw();
			$ui['plugins'] = $on ? 1 : 0;
			unset( $ui['island'] );
			update_option( 'ce_coreui', $ui );
		}
	}

	/** Where finishing the 3.2 tour leads: the Plugins screen when it was switched on. */
	static function after_3_2() {
		return ! empty( CE_CoreUI::raw()['plugins'] ) && CE::enabled( 'coreui' ) ? admin_url( 'plugins.php' ) : CE::url( 'cooper-essentials', [ 'ce_msg' => 'tour_saved' ] );
	}

	/* ------------------------------------------------------------------- save */

	static function handle() {
		check_admin_referer( 'ce_tour' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You are not allowed to do that.', 403 );
		}
		$in = function ( $key ) {
			return ( isset( $_POST[ $key ] ) && is_array( $_POST[ $key ] ) ) ? wp_unslash( $_POST[ $key ] ) : []; // phpcs:ignore
		};
		if ( self::exists() ) {
			call_user_func( [ __CLASS__, 'save_' . self::key( CE_VERSION ) ], $in );
		}
		delete_option( 'ce_feature_tour' );
		delete_option( 'ce_launch_tour' );
		update_option( 'ce_tour_done', self::line( CE_VERSION ), false );
		$to = ( '1.12' === self::line( CE_VERSION ) && ! empty( CE_Guard::o()['passkeys'] ) )
			? admin_url( 'profile.php?ce_msg=tour_saved#ce-passkeys' )
			: ( method_exists( __CLASS__, 'after_' . self::key( CE_VERSION ) ) ? call_user_func( [ __CLASS__, 'after_' . self::key( CE_VERSION ) ] ) : CE::url( 'cooper-essentials', [ 'ce_msg' => 'tour_saved' ] ) );
		wp_safe_redirect( $to );
		exit;
	}
}
