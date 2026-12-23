<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Essentials UI+ Dashboard: replaces WordPress's widget board with one page that answers
 * "what needs me, how is the site doing, and where was I?". Heavy numbers are cached for 15 minutes.
 * The classic dashboard stays one click away (index.php?ce_classic=1).
 */
class CE_Home {

	static function init() {
		add_action( 'load-index.php', [ __CLASS__, 'take_over' ] );
		add_action( 'wp_ajax_ce_quick_draft', [ __CLASS__, 'ajax_draft' ] );
		add_action( 'wp_ajax_ce_weather', [ __CLASS__, 'ajax_weather' ] );
		foreach ( [ 'transition_post_status', 'comment_post', 'wp_set_comment_status', 'deleted_post' ] as $h ) {
			add_action( $h, [ __CLASS__, 'bust' ] );
		}
	}

	static function bust() {
		delete_transient( 'ce_insights' );
	}

	static function take_over() {
		if ( isset( $_GET['ce_classic'] ) || is_network_admin() || ! current_user_can( 'read' ) ) { // phpcs:ignore
			return;
		}
		add_filter( 'admin_body_class', function ( $c ) {
			return $c . ' ce-page ce-home';
		} );
		add_action( 'admin_enqueue_scripts', function () {
			CE::base_assets();
			wp_enqueue_style( 'ce-home', CE::asset( 'css/home.css' ), [ 'ce-admin' ], CE_VERSION );
			wp_enqueue_script( 'ce-home', CE::asset( 'js/home.js' ), [], CE_VERSION, true );
			wp_localize_script( 'ce-home', 'CE_HOME', [
				'ajax'    => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'ce_home' ),
				'weather' => self::weather_on() ? ( self::weather_cached() ?: 1 ) : 0, // a cached forecast, or 1 to ask for one
				'wxIcons'    => self::weather_on() ? CE::icons_for_js( array_values( self::WX_ICONS ) ) : [],
				'wxMap'      => self::WX_ICONS,
				'wxSettings' => current_user_can( 'manage_options' ) && CE::enabled( 'coreui' ) ? CE::url( 'cooper-essentials', [ 'tab' => 'coreui' ] ) : '',
			] );
		} );
		global $title, $parent_file, $submenu_file;
		$title        = __( 'Dashboard' ); // phpcs:ignore
		$parent_file  = 'index.php'; // phpcs:ignore
		$submenu_file = 'index.php'; // phpcs:ignore
		require_once ABSPATH . 'wp-admin/admin-header.php';
		self::render();
		require_once ABSPATH . 'wp-admin/admin-footer.php';
		exit;
	}

	/* ---------------------------------------------------------------- data */

	/** Daily counts for the last 60 days (two 30-day windows), cached. */
	static function insights() {
		$c = get_transient( 'ce_insights' );
		if ( is_array( $c ) && ( $c['v'] ?? 0 ) === 2 ) {
			return $c;
		}
		global $wpdb;
		$now   = current_time( 'timestamp' );
		$from  = gmdate( 'Y-m-d 00:00:00', $now - 59 * DAY_IN_SECONDS );
		$types = array_values( array_diff( get_post_types( [ 'public' => true ] ), [ 'attachment' ] ) );
		$in    = implode( ',', array_map( function ( $t ) use ( $wpdb ) {
			return $wpdb->prepare( '%s', $t );
		}, $types ?: [ 'post' ] ) );
		$days  = function ( $rows ) use ( $now ) {
			$map = [];
			foreach ( (array) $rows as $r ) {
				$map[ $r->d ] = (int) $r->n;
			}
			$out = [];
			for ( $i = 59; $i >= 0; $i-- ) {
				$d     = gmdate( 'Y-m-d', $now - $i * DAY_IN_SECONDS );
				$out[] = $map[ $d ] ?? 0;
			}
			return $out;
		};
		$c = [ 'v' => 2, 'series' => [] ];
		$c['series']['posts'] = $days( $wpdb->get_results( $wpdb->prepare( "SELECT DATE(post_date) d, COUNT(*) n FROM {$wpdb->posts} WHERE post_status='publish' AND post_type IN ($in) AND post_date >= %s GROUP BY d", $from ) ) ); // phpcs:ignore
		$c['series']['comments'] = $days( $wpdb->get_results( $wpdb->prepare( "SELECT DATE(comment_date) d, COUNT(*) n FROM {$wpdb->comments} WHERE comment_approved IN ('0','1') AND comment_type IN ('comment','') AND comment_date >= %s GROUP BY d", $from ) ) ); // phpcs:ignore
		if ( CE::enabled( 'forms' ) ) {
			$c['series']['entries'] = $days( $wpdb->get_results( $wpdb->prepare( 'SELECT DATE(created) d, COUNT(*) n FROM ' . CE::t( 'entries' ) . " WHERE status IN ('unread','read') AND created >= %s GROUP BY d", $from ) ) ); // phpcs:ignore
		}
		if ( CE::enabled( 'smtp' ) ) {
			$c['series']['mail'] = $days( $wpdb->get_results( $wpdb->prepare( 'SELECT DATE(created) d, COUNT(*) n FROM ' . CE::t( 'mail_log' ) . " WHERE status='sent' AND created >= %s GROUP BY d", $from ) ) ); // phpcs:ignore
			$c['mail_failed'] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . CE::t( 'mail_log' ) . " WHERE status<>'sent' AND created >= %s", gmdate( 'Y-m-d H:i:s', $now - 7 * DAY_IN_SECONDS ) ) ); // phpcs:ignore
		}
		$c['db'] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT SUM(data_length + index_length) FROM information_schema.TABLES WHERE table_schema = %s AND table_name LIKE %s', DB_NAME, $wpdb->esc_like( $wpdb->prefix ) . '%' ) ); // phpcs:ignore
		set_transient( 'ce_insights', $c, 15 * MINUTE_IN_SECONDS );
		return $c;
	}

	/** Everything that wants a decision, most urgent first: [ level, icon, text, url, action ]. */
	static function attention( $ins ) {
		global $wpdb;
		$a = [];
		$h = [];
		if ( current_user_can( 'manage_options' ) && ! get_option( 'blog_public' ) ) {
			$a[] = [ 'bad', 'eye-off', 'Search engines are asked not to index this site.', admin_url( 'options-reading.php' ), 'Review' ];
		}
		if ( current_user_can( 'edit_others_posts' ) ) {
			$missed = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status='future' AND post_date_gmt < %s", gmdate( 'Y-m-d H:i:s' ) ) ); // phpcs:ignore
			if ( $missed ) {
				/* translators: %d: a number */
				$a[] = [ 'bad', 'clock', sprintf( _n( '%d scheduled post missed its time.', '%d scheduled posts missed their time.', $missed, 'cooper-essentials' ), $missed ), admin_url( 'edit.php?post_status=future' ), 'Publish' ];
			}
		}
		if ( current_user_can( 'view_site_health_checks' ) ) {
			$h = json_decode( (string) get_transient( 'health-check-site-status-result' ), true );
			if ( ! empty( $h['critical'] ) ) {
				/* translators: %d: a number */
				$a[] = [ 'bad', 'activity', sprintf( _n( 'Site Health found %d critical issue.', 'Site Health found %d critical issues.', $h['critical'], 'cooper-essentials' ), $h['critical'] ), admin_url( 'site-health.php' ), 'Fix' ];
			}
		}
		if ( ! empty( $ins['mail_failed'] ) && current_user_can( 'ce_smtp' ) ) {
			/* translators: %d: a number */
			$a[] = [ 'bad', 'mail', sprintf( _n( '%d email failed to send this week.', '%d emails failed to send this week.', $ins['mail_failed'], 'cooper-essentials' ), $ins['mail_failed'] ), CE::url( 'ce-smtp', [ 'tab' => 'log' ] ), 'See why' ];
		}
		$up = wp_get_update_data();
		if ( ! empty( $up['counts']['wordpress'] ) && current_user_can( 'update_core' ) ) {
			$a[] = [ 'warn', 'refresh-cw', 'A new version of WordPress is ready.', admin_url( 'update-core.php' ), 'Update' ];
		}
		$pl = (int) ( $up['counts']['plugins'] ?? 0 ) + (int) ( $up['counts']['themes'] ?? 0 );
		if ( $pl && ( current_user_can( 'update_plugins' ) || current_user_can( 'update_themes' ) ) ) {
			/* translators: %d: a number */
			$a[] = [ 'warn', 'puzzle', sprintf( _n( '%d plugin or theme update.', '%d plugin and theme updates.', $pl, 'cooper-essentials' ), $pl ), admin_url( 'update-core.php' ), 'Update' ];
		}
		$a = array_merge( $a, CE_Shop::attention() );
		if ( current_user_can( 'moderate_comments' ) ) {
			$m = (int) wp_count_comments()->moderated;
			if ( $m ) {
				/* translators: %d: a number */
				$a[] = [ 'info', 'message-square', sprintf( _n( '%d comment is waiting for you.', '%d comments are waiting for you.', $m, 'cooper-essentials' ), $m ), admin_url( 'edit-comments.php?comment_status=moderated' ), 'Moderate' ];
			}
		}
		if ( current_user_can( 'ce_entries' ) && ( $u = CE::unread() ) ) { // phpcs:ignore
			/* translators: %d: a number */
			$a[] = [ 'info', 'inbox', sprintf( _n( '%d new form entry.', '%d new form entries.', $u, 'cooper-essentials' ), $u ), CE::url( 'ce-entries', [ 'status' => 'unread' ] ), 'Read' ];
		}
		if ( current_user_can( 'edit_others_posts' ) ) {
			$p = (int) wp_count_posts( 'post' )->pending + (int) wp_count_posts( 'page' )->pending;
			if ( $p ) {
				/* translators: %d: a number */
				$a[] = [ 'info', 'square-pen', sprintf( _n( '%d post is waiting for review.', '%d posts are waiting for review.', $p, 'cooper-essentials' ), $p ), admin_url( 'edit.php?post_status=pending' ), 'Review' ];
			}
		}
		if ( current_user_can( 'view_site_health_checks' ) && ! empty( $h['recommended'] ) ) {
			/* translators: %d: a number */
			$a[] = [ 'info', 'activity', sprintf( _n( 'Site Health has %d recommendation.', 'Site Health has %d recommendations.', $h['recommended'], 'cooper-essentials' ), $h['recommended'] ), admin_url( 'site-health.php' ), 'View' ];
		}
		if ( current_user_can( 'manage_options' ) && ! get_option( 'permalink_structure' ) ) {
			$a[] = [ 'info', 'link', 'Your links look like ?p=123. Readable links help visitors and search.', admin_url( 'options-permalink.php' ), 'Change' ];
		}
		return $a;
	}

	/* ------------------------------------------------------------- helpers */

	static function ago( $date ) {
		$t = strtotime( $date );
		return $t ? sprintf( '%s ago', human_time_diff( $t, current_time( 'timestamp' ) ) ) : '';
	}

	/** A 30-day sparkline: one hue, thin bars with a 2px gap, a tooltip on every day. */
	static function spark( $vals, $label, $fmt = null ) {
		$f    = $fmt ?: 'number_format_i18n';
		$vals = array_slice( $vals, -30 );
		$max  = max( 1, max( $vals ) );
		$w    = 4;
		$gap  = 2;
		$h    = 36;
		$svg  = '<svg class="ce-dash__spark" viewBox="0 0 ' . ( 30 * ( $w + $gap ) - $gap ) . ' ' . $h . '" preserveAspectRatio="none" role="img" aria-label="' . esc_attr( $label . ', last 30 days' ) . '">';
		$now  = current_time( 'timestamp' );
		foreach ( $vals as $i => $v ) {
			$bh   = $v ? max( 3, round( $v / $max * ( $h - 2 ) ) ) : 1;
			$day  = date_i18n( 'j M', $now - ( 29 - $i ) * DAY_IN_SECONDS );
			$svg .= '<rect x="' . ( $i * ( $w + $gap ) ) . '" y="' . ( $h - $bh ) . '" width="' . $w . '" height="' . $bh . '" rx="' . ( $v ? 1.5 : 0 ) . '"' . ( $v ? '' : ' class="z"' ) . '><title>' . esc_html( $day . ': ' . call_user_func( $f, $v ) ) . '</title></rect>';
		}
		return $svg . '</svg>';
	}

	/**
	 * $fmt formats the numbers (money, say); $totals overrides the two 30-day figures when they aren't sums,
	 * such as an average.
	 */
	static function tile( $label, $series, $url, $fmt = null, $totals = null ) {
		$cur  = $totals ? $totals[0] : array_sum( array_slice( $series, -30 ) );
		$prev = $totals ? $totals[1] : array_sum( array_slice( $series, 0, 30 ) );
		$f    = $fmt ?: 'number_format_i18n';
		$diff = $cur - $prev;
		if ( ! $prev && ! $cur ) {
			$chip = '<span class="ce-dash__chip">No activity</span>';
		} elseif ( ! $prev ) {
			$chip = '<span class="ce-dash__chip is-up">New this month</span>';
		} else {
			$pct  = round( $diff / $prev * 100 );
			$chip = '<span class="ce-dash__chip ' . ( $pct > 0 ? 'is-up' : ( $pct < 0 ? 'is-down' : '' ) ) . '">' . ( $pct > 0 ? '+' : '' ) . $pct . '%</span>';
		}
		echo '<a class="ce-dash__tile" href="' . esc_url( $url ) . '"><span class="ce-dash__tl">' . esc_html( $label ) . '</span><span class="ce-dash__tn">' . esc_html( call_user_func( $f, $cur ) ) . $chip . '</span><span class="ce-dash__tp">vs ' . esc_html( call_user_func( $f, $prev ) ) . ' the 30 days before</span>' . self::spark( $series, $label, $fmt ) . '</a>'; // phpcs:ignore
	}

	static function list_posts( $posts, $empty, $meta ) {
		if ( ! $posts ) {
			echo '<p class="ce-dash__empty">' . esc_html( $empty ) . '</p>';
			return;
		}
		echo '<ul class="ce-dash__list">';
		foreach ( $posts as $p ) {
			$pt = get_post_type_object( $p->post_type );
			echo '<li><a href="' . esc_url( get_edit_post_link( $p->ID ) ?: get_permalink( $p ) ) . '"><span class="ce-dash__lt">' . esc_html( $p->post_title ?: __( '(no title)', 'cooper-essentials' ) ) . '</span><span class="ce-dash__lm">' . esc_html( ( $pt ? $pt->labels->singular_name . ' · ' : '' ) . $meta( $p ) ) . '</span></a></li>';
		}
		echo '</ul>';
	}

	static function card( $title, $link = '', $label = '' ) {
		echo '<section class="ce-dash__card"><header><h3>' . esc_html( $title ) . '</h3>' . ( $link ? '<a href="' . esc_url( $link ) . '">' . esc_html( $label ) . '</a>' : '' ) . '</header>';
	}

	/* -------------------------------------------------------------- render */

	static function render() {
		global $wpdb;
		$u    = wp_get_current_user();
		$name = $u->first_name ?: $u->display_name;
		$hour = (int) current_time( 'G' ); // the site's clock, only until the browser's clock takes over below
		$ins  = self::insights();
		$att  = self::attention( $ins );

		echo '<div class="wrap ce-wrap ce-dash"><h1 class="screen-reader-text">Dashboard</h1><hr class="wp-header-end">';
		echo '<header class="ce-dash__top"><div><h2 data-ce-hi data-name="' . esc_attr( $name ) . '">' . esc_html( self::greeting( $hour ) . ', ' . $name ) . '</h2><p class="ce-dash__sub"><span data-ce-today>' . esc_html( date_i18n( 'l j F' ) ) . '</span>';
		if ( self::weather_on() ) {
			echo '<span class="ce-dash__dot" aria-hidden="true">·</span><span class="ce-wx is-loading" data-ce-wx aria-live="polite"><span class="ce-wx__btn">' . CE::icon( 'cloud', 'ce-i wx' ) . '<span class="ce-wx__txt">Checking the weather…</span></span></span>'; // phpcs:ignore
		}
		echo '</p>';
		// Greet by the clock of the person reading, not the site's timezone (often UTC, which made it "Good evening" all afternoon). Runs before paint.
		echo '<script>(function(){var h=document.querySelector("[data-ce-hi]"),d=document.querySelector("[data-ce-today]");if(!h)return;var n=new Date(),g=n.getHours();h.textContent=(g<5?"Good evening":g<12?"Good morning":g<18?"Good afternoon":"Good evening")+", "+h.getAttribute("data-name");try{if(d)d.textContent=new Intl.DateTimeFormat(document.documentElement.lang||undefined,{weekday:"long",day:"numeric",month:"long"}).format(n)}catch(e){}})();</script>';
		echo '</div><nav class="ce-dash__quick" aria-label="Create">';
		if ( current_user_can( 'edit_posts' ) ) {
			echo '<a class="ce-btn" href="' . esc_url( admin_url( 'post-new.php' ) ) . '">' . CE::icon( 'pen-line' ) . 'Write</a>'; // phpcs:ignore
		}
		if ( current_user_can( 'edit_pages' ) ) {
			echo '<a class="ce-btn ce-btn--ghost" href="' . esc_url( admin_url( 'post-new.php?post_type=page' ) ) . '">' . CE::icon( 'files' ) . 'Page</a>'; // phpcs:ignore
		}
		if ( current_user_can( 'upload_files' ) ) {
			echo '<a class="ce-btn ce-btn--ghost" href="' . esc_url( admin_url( 'media-new.php' ) ) . '">' . CE::icon( 'upload' ) . 'Upload</a>'; // phpcs:ignore
		}
		if ( CE::enabled( 'forms' ) && current_user_can( 'ce_forms' ) ) {
			echo '<a class="ce-btn ce-btn--ghost" href="' . esc_url( CE::url( 'ce-forms', [ 'action' => 'edit', 'id' => 0 ] ) ) . '">' . CE::icon( 'clipboard-list' ) . 'Form</a>'; // phpcs:ignore
		}
		echo '</nav></header>';

		

		/* needs attention */
		echo '<section class="ce-dash__att' . ( $att ? '' : ' is-clear' ) . '" aria-label="Needs your attention">';
		if ( ! $att ) {
			echo '<div class="ce-dash__clear">' . CE::icon( 'circle-check' ) . '<span><strong>Nothing needs your attention right now.</strong> Updates, comments and entries are all handled.</span></div>'; // phpcs:ignore
		} else {
			echo '<h3>Needs your attention</h3><ul>';
			foreach ( $att as $r ) {
				echo '<li class="is-' . esc_attr( $r[0] ) . '"><span class="ce-dash__ai">' . CE::icon( $r[1] ) . '</span><span class="ce-dash__at">' . esc_html( $r[2] ) . '</span><a href="' . esc_url( $r[3] ) . '">' . esc_html( $r[4] ) . CE::icon( 'arrow-up-right' ) . '</a></li>'; // phpcs:ignore
			}
			echo '</ul>';
		}
		echo '</section>';

		/* last 30 days */
		echo '<h3 class="ce-dash__sec">Last 30 days</h3><div class="ce-dash__tiles">';
		self::tile( 'Published', $ins['series']['posts'], admin_url( 'edit.php?post_status=publish' ) );
		self::tile( 'Comments', $ins['series']['comments'], admin_url( 'edit-comments.php' ) );
		if ( isset( $ins['series']['entries'] ) && current_user_can( 'ce_entries' ) ) {
			self::tile( 'Form entries', $ins['series']['entries'], CE::url( 'ce-entries' ) );
		}
		if ( isset( $ins['series']['mail'] ) && current_user_can( 'ce_smtp' ) ) {
			self::tile( 'Emails sent', $ins['series']['mail'], CE::url( 'ce-smtp', [ 'tab' => 'log' ] ) );
		}
		/**
		 * Extra 30-day tiles from other plugins (Marketing Essentials adds visitors and page views).
		 * Each item: [ label, 60 daily numbers oldest first, link ].
		 */
		foreach ( (array) apply_filters( 'ce_home_tiles', [] ) as $t ) {
			if ( is_array( $t ) && 3 === count( $t ) && is_array( $t[1] ) && count( $t[1] ) >= 30 ) {
				self::tile( (string) $t[0], array_map( 'intval', array_pad( array_values( $t[1] ), -60, 0 ) ), (string) $t[2] );
			}
		}
		echo '</div>';
		/** Full-width sections from other plugins, under the 30-day tiles. Use CE_Home::card() for the house style. */
		do_action( 'ce_home_after_tiles' );
		CE_Shop::section(); // WooCommerce: sales, orders, best sellers

		/* where you were + quick draft */
		echo '<div class="ce-dash__cols"><div class="ce-dash__main">';
		$types = array_values( array_diff( get_post_types( [ 'show_ui' => true, 'public' => true ] ), [ 'attachment' ] ) );
		self::card( 'Pick up where you left off', admin_url( 'edit.php?post_status=draft&author=' . $u->ID ), 'All drafts' );
		echo '<div data-ce-drafts>';
		self::list_posts( get_posts( [ 'post_type' => $types, 'post_status' => 'draft', 'author' => $u->ID, 'posts_per_page' => 5, 'orderby' => 'modified', 'no_found_rows' => true, 'update_post_term_cache' => false, 'update_post_meta_cache' => false ] ), 'No drafts. Start one on the right.', function ( $p ) {
			return 'edited ' . self::ago( $p->post_modified );
		} );
		echo '</div></section>';
		self::card( 'Recently published', admin_url( 'edit.php?post_status=publish' ), 'All posts' );
		self::list_posts( get_posts( [ 'post_type' => $types, 'post_status' => 'publish', 'posts_per_page' => 5, 'no_found_rows' => true, 'update_post_term_cache' => false, 'update_post_meta_cache' => false ] ), 'Nothing published yet.', function ( $p ) {
			/* translators: %d: a number */
			return self::ago( $p->post_date ) . ( $p->comment_count ? ' · ' . sprintf( _n( '%d comment', '%d comments', $p->comment_count, 'cooper-essentials' ), $p->comment_count ) : '' );
		} );
		echo '</section>';
		echo '</div><aside class="ce-dash__side">';
		if ( current_user_can( 'edit_posts' ) ) {
			self::card( 'Quick draft' );
			echo '<form class="ce-dash__qd" data-ce-qd><input type="text" name="title" placeholder="Title" aria-label="Title" required><textarea name="content" rows="4" placeholder="What’s on your mind?" aria-label="Content"></textarea><div><button type="submit" class="ce-btn ce-btn--sm">Save draft</button><span class="ce-muted" role="status" data-ce-qd-msg></span></div></form></section>';
		}
		// Titles of posts that aren't out yet are for people who write here, as on WordPress's own dashboard.
		if ( current_user_can( 'edit_posts' ) ) :
		self::card( 'Coming up', admin_url( 'edit.php?post_status=future' ), 'Scheduled' );
		self::list_posts( get_posts( [ 'post_type' => $types, 'post_status' => 'future', 'posts_per_page' => 5, 'order' => 'ASC', 'no_found_rows' => true, 'update_post_term_cache' => false, 'update_post_meta_cache' => false ] ), 'Nothing scheduled.', function ( $p ) {
			return date_i18n( 'D j M, H:i', strtotime( $p->post_date ) );
		} );
		echo '</section>';
		endif;
		echo '</aside></div>';

		/* conversations */
		echo '<div class="ce-dash__cols ce-dash__cols--even">';
		if ( CE::enabled( 'forms' ) && current_user_can( 'ce_entries' ) ) {
			self::card( 'Latest form entries', CE::url( 'ce-entries' ), 'All entries' );
			$rows   = $wpdb->get_results( 'SELECT id, form_id, data, status, created FROM ' . CE::t( 'entries' ) . " WHERE status IN ('unread','read') ORDER BY id DESC LIMIT 5" ); // phpcs:ignore
			$titles = $rows ? wp_list_pluck( (array) $wpdb->get_results( 'SELECT id, title FROM ' . CE::t( 'forms' ) ), 'title', 'id' ) : []; // phpcs:ignore
			if ( ! $rows ) {
				echo '<p class="ce-dash__empty">No entries yet. They will appear here as they arrive.</p>';
			} else {
				echo '<ul class="ce-dash__list">';
				foreach ( $rows as $r ) {
					$d   = CE_Forms::entry_data( $r->data );
					$pv  = '';
					foreach ( (array) $d as $x ) {
						$v = is_array( $x['value'] ?? '' ) ? implode( ', ', $x['value'] ) : (string) ( $x['value'] ?? '' );
						if ( '' !== trim( $v ) ) {
							$pv = mb_strimwidth( $v, 0, 70, '…' );
							break;
						}
					}
					echo '<li class="' . ( 'unread' === $r->status ? 'is-unread' : '' ) . '"><a href="' . esc_url( CE::url( 'ce-entries', [ 'entry' => $r->id ] ) ) . '"><span class="ce-dash__lt">' . esc_html( $pv ?: '#' . $r->id ) . '</span><span class="ce-dash__lm">' . esc_html( ( $titles[ $r->form_id ] ?? 'Form' ) . ' · ' . self::ago( $r->created ) ) . '</span></a></li>';
				}
				echo '</ul>';
			}
			echo '</section>';
		}
		if ( current_user_can( 'moderate_comments' ) ) {
			self::card( 'Recent comments', admin_url( 'edit-comments.php' ), 'All comments' );
			$cs = get_comments( [ 'number' => 5, 'status' => 'all', 'type' => 'comment', 'update_comment_meta_cache' => false ] );
			if ( ! $cs ) {
				echo '<p class="ce-dash__empty">No comments yet.</p>';
			} else {
				echo '<ul class="ce-dash__list">';
				foreach ( $cs as $c ) {
					echo '<li class="' . ( '0' === $c->comment_approved ? 'is-unread' : '' ) . '"><a href="' . esc_url( admin_url( 'comment.php?action=editcomment&c=' . $c->comment_ID ) ) . '"><span class="ce-dash__lt">' . esc_html( mb_strimwidth( wp_strip_all_tags( $c->comment_content ), 0, 80, '…' ) ) . '</span><span class="ce-dash__lm">' . esc_html( $c->comment_author . ' on ' . get_the_title( $c->comment_post_ID ) . ' · ' . self::ago( $c->comment_date ) . ( '0' === $c->comment_approved ? ' · waiting' : '' ) ) . '</span></a></li>';
				}
				echo '</ul>';
			}
			echo '</section>';
		}
		echo '</div>';

		/* at a glance */
		$posts = wp_count_posts( 'post' );
		$pages = wp_count_posts( 'page' );
		$theme = wp_get_theme();
		$users = function_exists( 'get_user_count' ) ? get_user_count() : count_users( 'memory' )['total_users'];
		$pc    = CE::enabled( 'perf' ) && ! empty( CE_Perf::o()['cache'] );
		$kv    = [
			[ 'Posts', number_format_i18n( $posts->publish ), admin_url( 'edit.php' ) ],
			[ 'Pages', number_format_i18n( $pages->publish ), admin_url( 'edit.php?post_type=page' ) ],
			[ 'Comments', number_format_i18n( wp_count_comments()->approved ), admin_url( 'edit-comments.php' ) ],
			[ 'People', number_format_i18n( $users ), admin_url( 'users.php' ) ],
			[ 'Theme', $theme->get( 'Name' ), admin_url( 'themes.php' ) ],
			[ 'WordPress', get_bloginfo( 'version' ), admin_url( 'update-core.php' ) ],
			[ 'PHP', PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, admin_url( 'site-health.php?tab=debug' ) ],
			[ 'Database', $ins['db'] ? size_format( $ins['db'], 1 ) : '—', CE::enabled( 'cleanup' ) ? CE::url( 'ce-cleanup' ) : '' ],
			[ 'Page cache', $pc ? 'On' : 'Off', CE::enabled( 'perf' ) ? CE::url( 'ce-performance' ) : '' ],
		];
		if ( ! current_user_can( 'manage_options' ) ) {
			$kv = array_slice( $kv, 0, current_user_can( 'edit_posts' ) ? 5 : 3 ); // versions, the database and the cache are the administrator's business
		}
		echo '<h3 class="ce-dash__sec">At a glance</h3><dl class="ce-dash__kv">';
		foreach ( $kv as $k ) {
			$v = esc_html( $k[1] );
			echo '<div><dt>' . esc_html( $k[0] ) . '</dt><dd>' . ( $k[2] && current_user_can( 'manage_options' ) ? '<a href="' . esc_url( $k[2] ) . '">' . $v . '</a>' : $v ) . '</dd></div>'; // phpcs:ignore
		}
		echo '</dl>';
		echo '<p class="ce-dash__foot"><a href="' . esc_url( admin_url( 'index.php?ce_classic=1' ) ) . '">Open the classic dashboard</a> · Numbers refresh every 15 minutes.</p>';
		echo '</div>';
	}

	static function greeting( $hour ) {
		return $hour < 5 ? 'Good evening' : ( $hour < 12 ? 'Good morning' : ( $hour < 18 ? 'Good afternoon' : 'Good evening' ) );
	}

	/* ------------------------------------------------------------- weather */

	/** Kind of weather => Lucide icon (night versions end in -night). The same line icons as the sidebar. */
	const WX_ICONS = [
		'clear' => 'sun', 'clear-night' => 'moon', 'partly' => 'cloud-sun', 'partly-night' => 'cloud-moon', 'cloud' => 'cloud',
		'fog' => 'cloud-fog', 'drizzle' => 'cloud-drizzle', 'rain' => 'cloud-rain', 'snow' => 'cloud-snow', 'storm' => 'cloud-lightning',
	];

	static function weather_on() {
		return ! empty( CE_CoreUI::o()['weather'] );
	}

	/** °F for US English (or when chosen), °C everywhere else. */
	static function units() {
		$u = CE_CoreUI::o()['weather_units'] ?? 'auto';
		if ( 'c' === $u || 'f' === $u ) {
			return $u;
		}
		return in_array( get_user_locale(), [ 'en_US', 'es_US' ], true ) ? 'f' : 'c';
	}

	/**
	 * Where the weather is for, with no browser position: the town this person's internet connection points to,
	 * else the site's fallback place. [ lat, lon, town, source ] or null. With $lookup false, only cached answers.
	 */
	static function place( $lookup = true ) {
		$p = self::ip_place( $lookup );
		if ( $p ) {
			return $p;
		}
		$q = trim( (string) ( CE_CoreUI::o()['weather_loc'] ?? '' ) );
		$p = '' === $q ? null : self::geocode( $q, $lookup );
		return $p ? array_slice( $p, 0, 3 ) + [ 3 => 'site' ] : null;
	}

	/** The visitor's address, if it is a public one (local and private networks cannot be located). */
	static function visitor_ip() {
		$ip = class_exists( 'CE_Net' ) ? (string) CE_Net::client_ip() : (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ); // phpcs:ignore
		return filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ? $ip : '';
	}

	/** Approximate town from the IP address (ipwho.is, then ipapi.co; no key). Cached for a day per address. */
	static function ip_place( $lookup = true ) {
		if ( empty( CE_CoreUI::o()['weather_ip'] ) ) {
			return null; // opt-in: an IP address is personal data and this sends it to another company
		}
		$ip = self::visitor_ip();
		if ( ! $ip ) {
			return null;
		}
		// Keyed by an HMAC of the address and sealed, so the database doesn't map visitors' IP addresses to towns.
		$key = 'ce_wx_ip_' . substr( CE_Vault::index( $ip, 'wx.ip' ), 0, 40 );
		$c   = CE_Vault::open_json( get_transient( $key ), 'wx.ip', null );
		if ( is_array( $c ) ) {
			return $c['p'];
		}
		if ( ! $lookup ) {
			return null;
		}
		$p    = null;
		$opts = [ 'timeout' => 5, 'user-agent' => 'Core Essentials WordPress plugin (' . home_url() . ')' ];
		$r    = wp_remote_get( 'https://ipwho.is/' . rawurlencode( $ip ) . '?fields=success,latitude,longitude,city', $opts );
		$d    = is_wp_error( $r ) ? null : json_decode( wp_remote_retrieve_body( $r ), true );
		if ( ! empty( $d['success'] ) && isset( $d['latitude'], $d['longitude'] ) ) {
			$p = [ (float) $d['latitude'], (float) $d['longitude'], (string) ( $d['city'] ?? '' ) ];
		} else {
			$r = wp_remote_get( 'https://ipapi.co/' . rawurlencode( $ip ) . '/json/', $opts );
			$d = is_wp_error( $r ) ? null : json_decode( wp_remote_retrieve_body( $r ), true );
			if ( isset( $d['latitude'], $d['longitude'] ) && empty( $d['error'] ) ) {
				$p = [ (float) $d['latitude'], (float) $d['longitude'], (string) ( $d['city'] ?? '' ) ];
			}
		}
		if ( $p ) {
			$p = [ round( $p[0], 2 ), round( $p[1], 2 ), sanitize_text_field( $p[2] ), 'ip' ];
		}
		set_transient( $key, CE_Vault::seal_json( [ 'p' => $p ], 'wx.ip' ), $p ? DAY_IN_SECONDS : HOUR_IN_SECONDS );
		return $p;
	}

	/** The site's fallback place, looked up once with Open-Meteo's geocoder ("Portland, Oregon" picks Oregon's Portland). */
	static function geocode( $q, $lookup = true ) {
		$c = get_transient( 'ce_wx_place' );
		if ( is_array( $c ) && ( $c['q'] ?? '' ) === $q ) {
			return $c['p'];
		}
		if ( ! $lookup ) {
			return null;
		}
		$parts = array_values( array_filter( array_map( 'trim', explode( ',', $q ) ), 'strlen' ) );
		$r     = wp_remote_get( 'https://geocoding-api.open-meteo.com/v1/search?' . http_build_query( [ 'name' => $parts[0] ?? $q, 'count' => 10, 'language' => substr( get_locale(), 0, 2 ), 'format' => 'json' ] ), [ 'timeout' => 6 ] );
		if ( is_wp_error( $r ) || 200 !== wp_remote_retrieve_response_code( $r ) ) {
			return null; // try again on the next visit
		}
		$res  = (array) ( json_decode( wp_remote_retrieve_body( $r ), true )['results'] ?? [] );
		$pick = $res[0] ?? null;
		foreach ( array_slice( $parts, 1 ) as $hint ) { // "Portland, Maine" or "Paris, FR": prefer the result whose region or country matches
			$hint = strtolower( $hint );
			foreach ( $res as $x ) {
				$hay = strtolower( implode( '|', [ $x['admin1'] ?? '', $x['admin2'] ?? '', $x['country'] ?? '', $x['country_code'] ?? '' ] ) );
				if ( false !== strpos( '|' . $hay . '|', $hint ) ) {
					$pick = $x;
					break 2;
				}
			}
		}
		$p = $pick ? [ round( (float) $pick['latitude'], 2 ), round( (float) $pick['longitude'], 2 ), (string) $pick['name'] ] : null;
		set_transient( 'ce_wx_place', [ 'q' => $q, 'p' => $p ], $p ? 30 * DAY_IN_SECONDS : HOUR_IN_SECONDS );
		return $p;
	}

	static function wx_key( $p, $unit ) {
		return 'ce_wx_' . substr( CE_Vault::index( round( $p[0], 2 ) . ',' . round( $p[1], 2 ) . ',' . $unit, 'wx.forecast' ), 0, 40 );
	}

	/** The forecast for the IP or fallback place if everything is already cached, so the Dashboard shows it at once. Never calls out. */
	static function weather_cached() {
		$p = self::place( false );
		if ( ! $p ) {
			return null;
		}
		$w = get_transient( self::wx_key( $p, self::units() ) );
		return is_array( $w ) ? $w + [ 'place' => $p[2], 'src' => $p[3] ] : null;
	}

	/** Current conditions and today's high and low from Open-Meteo (no key), cached for 30 minutes per place. */
	static function forecast( $p, $unit ) {
		$key = self::wx_key( $p, $unit );
		$w   = get_transient( $key );
		if ( is_array( $w ) ) {
			return $w;
		}
		$r = wp_remote_get( 'https://api.open-meteo.com/v1/forecast?' . http_build_query( [
			'latitude'         => round( $p[0], 2 ),
			'longitude'        => round( $p[1], 2 ),
			'current'          => 'temperature_2m,apparent_temperature,weather_code,is_day,wind_speed_10m',
			'daily'            => 'temperature_2m_max,temperature_2m_min,precipitation_probability_max',
			'timezone'         => 'auto',
			'forecast_days'    => 1,
			'temperature_unit' => 'f' === $unit ? 'fahrenheit' : 'celsius',
			'wind_speed_unit'  => 'f' === $unit ? 'mph' : 'kmh',
		] ), [ 'timeout' => 6 ] );
		if ( is_wp_error( $r ) || 200 !== wp_remote_retrieve_response_code( $r ) ) {
			return null;
		}
		$d = json_decode( wp_remote_retrieve_body( $r ), true );
		if ( ! isset( $d['current']['temperature_2m'] ) ) {
			return null;
		}
		$c   = $d['current'];
		$day = (array) ( $d['daily'] ?? [] );
		$w   = [
			'temp'  => (int) round( $c['temperature_2m'] ),
			'feels' => (int) round( $c['apparent_temperature'] ?? $c['temperature_2m'] ),
			'code'  => (int) ( $c['weather_code'] ?? 0 ),
			'day'   => empty( $c['is_day'] ) ? 0 : 1,
			'wind'  => (int) round( $c['wind_speed_10m'] ?? 0 ),
			'hi'    => isset( $day['temperature_2m_max'][0] ) ? (int) round( $day['temperature_2m_max'][0] ) : null,
			'lo'    => isset( $day['temperature_2m_min'][0] ) ? (int) round( $day['temperature_2m_min'][0] ) : null,
			'rain'  => isset( $day['precipitation_probability_max'][0] ) ? (int) $day['precipitation_probability_max'][0] : null,
			'unit'  => $unit,
			'speed' => 'f' === $unit ? 'mph' : 'km/h',
		];
		set_transient( $key, $w, 30 * MINUTE_IN_SECONDS );
		return $w;
	}

	/** The town for a device position, from OpenStreetMap, cached for 30 days per ~1 km square. Empty if not found. */
	static function town( $lat, $lon ) {
		$key = 'ce_wx_town_' . substr( CE_Vault::index( $lat . ',' . $lon, 'wx.town' ), 0, 40 );
		$t   = get_transient( $key );
		if ( false !== $t ) {
			return (string) CE_Vault::open( $t, 'wx.town' );
		}
		$r = wp_remote_get( 'https://nominatim.openstreetmap.org/reverse?' . http_build_query( [ 'format' => 'jsonv2', 'lat' => $lat, 'lon' => $lon, 'zoom' => 10, 'accept-language' => str_replace( '_', '-', get_user_locale() ) ] ), [ 'timeout' => 6, 'user-agent' => 'Core Essentials WordPress plugin (' . home_url() . ')' ] );
		if ( is_wp_error( $r ) || 200 !== wp_remote_retrieve_response_code( $r ) ) {
			return '';
		}
		$a = (array) ( json_decode( wp_remote_retrieve_body( $r ), true )['address'] ?? [] );
		$t = '';
		foreach ( [ 'city', 'town', 'village', 'municipality', 'suburb', 'county', 'state' ] as $k ) {
			if ( ! empty( $a[ $k ] ) ) {
				$t = sanitize_text_field( $a[ $k ] );
				break;
			}
		}
		set_transient( $key, CE_Vault::seal( $t, 'wx.town' ), 30 * DAY_IN_SECONDS );
		return $t;
	}

	/**
	 * The Dashboard's weather. With lat/lon (the browser's own position, sent each visit and never stored) it is
	 * for exactly there; otherwise for where the visitor's internet connection is, or the site's fallback place.
	 */
	static function ajax_weather() {
		check_ajax_referer( 'ce_home', 'nonce' );
		if ( ! current_user_can( 'read' ) || ! self::weather_on() ) {
			wp_send_json_error( [ 'message' => 'Not allowed.' ], 403 );
		}
		$p = null;
		if ( isset( $_POST['lat'], $_POST['lon'] ) ) { // phpcs:ignore
			$lat = round( (float) $_POST['lat'], 2 ); // phpcs:ignore -- about 1 km: enough for weather, not an address
			$lon = round( (float) $_POST['lon'], 2 ); // phpcs:ignore
			if ( $lat >= -90 && $lat <= 90 && $lon >= -180 && $lon <= 180 ) {
				$p = [ $lat, $lon, self::town( $lat, $lon ), 'device' ];
			}
		}
		$p = $p ?: self::place();
		if ( ! $p ) {
			wp_send_json_success( [ 'need' => 'location' ] );
		}
		$w = self::forecast( $p, self::units() );
		if ( ! $w ) {
			wp_send_json_error( [ 'message' => 'The weather service did not answer.' ] );
		}
		wp_send_json_success( $w + [ 'place' => $p[2], 'src' => $p[3] ] );
	}

	/* ---------------------------------------------------------------- ajax */

	static function ajax_draft() {
		check_ajax_referer( 'ce_home', 'nonce' );
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( [ 'message' => 'Not allowed.' ], 403 );
		}
		$title = sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) ); // phpcs:ignore
		$body  = wp_kses_post( wp_unslash( $_POST['content'] ?? '' ) ); // phpcs:ignore
		if ( '' === $title && '' === trim( $body ) ) {
			wp_send_json_error( [ 'message' => 'Add a title or some text.' ] );
		}
		$id = wp_insert_post( [ 'post_title' => $title, 'post_content' => $body ? wpautop( $body ) : '', 'post_status' => 'draft', 'post_type' => 'post' ], true );
		if ( is_wp_error( $id ) ) {
			wp_send_json_error( [ 'message' => $id->get_error_message() ] );
		}
		wp_send_json_success( [ 'title' => $title ?: __( '(no title)', 'cooper-essentials' ), 'url' => get_edit_post_link( $id, 'raw' ) ] );
	}
}
