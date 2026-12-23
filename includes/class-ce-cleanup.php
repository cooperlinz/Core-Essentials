<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CE_Cleanup {

	static function o() {
		return CE::opt( 'cleanup', [ 'schedule' => 'off', 'items' => [ 'auto_drafts', 'expired_transients', 'spam_comments' ], 'rev_days' => 0 ] );
	}

	static function init() {
		add_action( 'wp_ajax_ce_cleanup_run', [ __CLASS__, 'ajax_run' ] );
		add_action( 'wp_ajax_ce_optimize', [ __CLASS__, 'ajax_optimize' ] );
		add_action( 'ce_cleanup_cron', [ __CLASS__, 'cron' ] );
		add_filter( 'cron_schedules', function ( $s ) {
			$s['ce_monthly'] = [ 'interval' => 30 * DAY_IN_SECONDS, 'display' => 'Once a month' ];
			return $s;
		} );
	}

	/** key => [ label, description, risk ] */
	static function items() {
		return [
			'revisions'           => [ 'Post revisions', 'Older saved versions of posts and pages.', 'low' ],
			'auto_drafts'         => [ 'Auto-drafts', 'Empty drafts WordPress creates when you open the editor.', 'safe' ],
			'trashed_posts'       => [ 'Trashed posts', 'Posts and pages sitting in the trash.', 'low' ],
			'spam_comments'       => [ 'Spam comments', 'Comments marked as spam.', 'safe' ],
			'trashed_comments'    => [ 'Trashed comments', 'Comments in the trash.', 'safe' ],
			'pingbacks'           => [ 'Pingbacks and trackbacks', 'Automatic link notifications from other sites.', 'safe' ],
			'orphan_postmeta'     => [ 'Orphaned post meta', 'Custom fields whose post no longer exists.', 'safe' ],
			'orphan_commentmeta'  => [ 'Orphaned comment meta', 'Comment data whose comment no longer exists.', 'safe' ],
			'orphan_relationships' => [ 'Orphaned term links', 'Category and tag links to posts that no longer exist.', 'safe' ],
			'expired_transients'  => [ 'Expired transients', 'Temporary cached values that have timed out.', 'safe' ],
			'all_transients'      => [ 'All transients', 'Every cached value, including ones still valid. They rebuild on demand.', 'caution' ],
			'oembeds'             => [ 'oEmbed caches', 'Stored embed previews for videos and tweets.', 'safe' ],
		];
	}

	static function where( $key, $days = 0 ) {
		global $wpdb;
		switch ( $key ) {
			case 'revisions':
				return [ "FROM {$wpdb->posts} WHERE post_type='revision'" . ( $days > 0 ? $wpdb->prepare( ' AND post_modified < %s', gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - $days * DAY_IN_SECONDS ) ) : '' ), 'ID' ];
			case 'auto_drafts':
				// Not the ones from the last day: "Add New" makes one, and someone may be writing in it now.
				return [ "FROM {$wpdb->posts} WHERE post_status='auto-draft'" . $wpdb->prepare( ' AND post_date < %s', gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - DAY_IN_SECONDS ) ), 'ID' ]; // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
			case 'trashed_posts':
				return [ "FROM {$wpdb->posts} WHERE post_status='trash'", 'ID' ];
			case 'spam_comments':
				return [ "FROM {$wpdb->comments} WHERE comment_approved='spam'", 'comment_ID' ];
			case 'trashed_comments':
				return [ "FROM {$wpdb->comments} WHERE comment_approved IN ('trash','post-trashed')", 'comment_ID' ];
			case 'pingbacks':
				return [ "FROM {$wpdb->comments} WHERE comment_type IN ('pingback','trackback')", 'comment_ID' ];
		}
		return null;
	}

	static function count( $key, $days = 0 ) {
		global $wpdb;
		if ( $w = self::where( $key, $days ) ) { // phpcs:ignore
			return (int) $wpdb->get_var( "SELECT COUNT(*) {$w[0]}" ); // phpcs:ignore
		}
		$now = time();
		switch ( $key ) {
			case 'orphan_postmeta':
				return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} pm LEFT JOIN {$wpdb->posts} p ON p.ID=pm.post_id WHERE p.ID IS NULL" ); // phpcs:ignore
			case 'orphan_commentmeta':
				return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->commentmeta} cm LEFT JOIN {$wpdb->comments} c ON c.comment_ID=cm.comment_id WHERE c.comment_ID IS NULL" ); // phpcs:ignore
			case 'orphan_relationships':
				return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->term_relationships} tr INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id=tr.term_taxonomy_id LEFT JOIN {$wpdb->posts} p ON p.ID=tr.object_id WHERE p.ID IS NULL AND tt.taxonomy NOT IN ('link_category')" ); // phpcs:ignore
			case 'expired_transients':
				return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE (option_name LIKE %s OR option_name LIKE %s) AND option_value < %d", $wpdb->esc_like( '_transient_timeout_' ) . '%', $wpdb->esc_like( '_site_transient_timeout_' ) . '%', $now ) ); // phpcs:ignore
			case 'all_transients':
				return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_' ) . '%', $wpdb->esc_like( '_site_transient_' ) . '%' ) ); // phpcs:ignore
			case 'oembeds':
				return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( '_oembed_' ) . '%' ) ); // phpcs:ignore
		}
		return 0;
	}

	static function run( $key, $days = 0 ) {
		global $wpdb;
		$before = self::count( $key, $days );
		if ( ! $before ) {
			return 0;
		}
		@set_time_limit( 300 ); // phpcs:ignore
		if ( $w = self::where( $key, $days ) ) { // phpcs:ignore
			// A site can have a hundred thousand revisions. Work in slices and stop before the server does; "left" says how many remain.
			$until = microtime( true ) + 40;
			$n     = 0;
			$last  = 0;
			do {
				$ids = $wpdb->get_col( $wpdb->prepare( "SELECT {$w[1]} {$w[0]} AND {$w[1]} > %d ORDER BY {$w[1]} LIMIT 500", $last ) ); // phpcs:ignore
				foreach ( $ids as $id ) {
					$last = (int) $id;
					if ( in_array( $key, [ 'revisions', 'auto_drafts', 'trashed_posts' ], true ) ) {
						$n += wp_delete_post( $last, true ) ? 1 : 0;
					} else {
						$n += wp_delete_comment( $last, true ) ? 1 : 0;
					}
					if ( microtime( true ) > $until ) {
						return $n;
					}
				}
			} while ( count( $ids ) === 500 );
			return $n;
		}
		switch ( $key ) {
			case 'orphan_postmeta':
				$wpdb->query( "DELETE pm FROM {$wpdb->postmeta} pm LEFT JOIN {$wpdb->posts} p ON p.ID=pm.post_id WHERE p.ID IS NULL" ); // phpcs:ignore
				break;
			case 'orphan_commentmeta':
				$wpdb->query( "DELETE cm FROM {$wpdb->commentmeta} cm LEFT JOIN {$wpdb->comments} c ON c.comment_ID=cm.comment_id WHERE c.comment_ID IS NULL" ); // phpcs:ignore
				break;
			case 'orphan_relationships':
				$wpdb->query( "DELETE tr FROM {$wpdb->term_relationships} tr INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id=tr.term_taxonomy_id LEFT JOIN {$wpdb->posts} p ON p.ID=tr.object_id WHERE p.ID IS NULL AND tt.taxonomy NOT IN ('link_category')" ); // phpcs:ignore
				break;
			case 'expired_transients':
				foreach ( [ '_transient_', '_site_transient_' ] as $pre ) {
					$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value < %d", $wpdb->esc_like( $pre . 'timeout_' ) . '%', time() ) ); // phpcs:ignore
					foreach ( $names as $n ) {
						delete_option( $n );
						delete_option( $pre . substr( $n, strlen( $pre . 'timeout_' ) ) );
					}
				}
				break;
			case 'all_transients':
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_' ) . '%', $wpdb->esc_like( '_site_transient_' ) . '%' ) ); // phpcs:ignore
				break;
			case 'oembeds':
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( '_oembed_' ) . '%' ) ); // phpcs:ignore
				break;
		}
		return $before;
	}

	static function ajax_run() {
		CE::ajax_check( 'cleanup' );
		$items = array_intersect( array_map( 'sanitize_key', (array) ( $_POST['items'] ?? [] ) ), array_keys( self::items() ) ); // phpcs:ignore
		$days  = max( 0, (int) ( $_POST['rev_days'] ?? 0 ) ); // phpcs:ignore
		$out   = [];
		foreach ( $items as $k ) {
			$out[ $k ] = [ 'removed' => self::run( $k, $days ), 'left' => self::count( $k, $days ) ];
		}
		wp_send_json_success( [ 'results' => $out ] );
	}

	static function tables() {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) ); // phpcs:ignore
	}

	static function ajax_optimize() {
		CE::ajax_check( 'cleanup' );
		global $wpdb;
		$n = 0;
		foreach ( self::tables() as $t ) {
			$wpdb->query( 'OPTIMIZE TABLE `' . esc_sql( $t->Name ) . '`' ); // phpcs:ignore
			$n++;
		}
		wp_send_json_success( [ 'tables' => $n ] );
	}

	static function cron() {
		$o = self::o();
		foreach ( (array) $o['items'] as $k ) {
			if ( isset( self::items()[ $k ] ) ) {
				self::run( $k, (int) $o['rev_days'] );
			}
		}
	}

	/* ------------------------------------------------------------------ page */

	static function page() {
		if ( ! CE::guard( 'cleanup', 'Database Cleanup' ) ) {
			return;
		}
		$tab = CE::tab( 'clean', [ 'clean', 'tables', 'schedule' ] );
		$o   = self::o();
		$counts = [];
		$by     = [ 'safe' => 0, 'low' => 0, 'caution' => 0 ];
		foreach ( self::items() as $k => $i ) {
			$counts[ $k ]  = self::count( $k, (int) $o['rev_days'] );
			$by[ $i[2] ]  += $counts[ $k ];
		}
		$found = $by['safe'] + $by['low'];
		CE::head( 'Database Cleanup', 'Find and remove data WordPress no longer needs.', [ 'clean' => [ 'Clean up', '', $found ? number_format_i18n( $found ) : '' ], 'tables' => 'Tables', 'schedule' => 'Schedule' ], $tab, [
			'status' => [ $found ? CE_UI::chip( 'warn', 'To clean', '', number_format_i18n( $found ) . ' items' ) : CE_UI::chip( 'ok', 'Nothing to clean' ) ],
		] );
		echo self::panel( $by, $o ); // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped.

		if ( 'clean' === $tab ) {
			CE::card_open( 'What can be removed', 'Counts are live. Check the items to clean, then run the cleanup.' );
			echo '<div class="ce-bulk"><label class="ce-inline"><input type="checkbox" id="ce-clean-all"> Select all safe items</label><span class="ce-muted">Keep revisions newer than</span> <input type="number" id="ce-rev-days" aria-label="Keep revisions newer than, in days" min="0" value="' . (int) $o['rev_days'] . '" style="width:80px"> <span class="ce-muted">days (0 removes all)</span></div>';
			echo '<table class="ce-table ce-clean"><thead><tr><th class="ce-check"><span class="screen-reader-text">Select</span></th><th>Item</th><th>Found</th><th>Risk</th></tr></thead><tbody>';
			$total = 0;
			foreach ( self::items() as $k => $i ) {
				$n      = $counts[ $k ];
				$total += 'caution' === $i[2] ? 0 : $n;
				echo '<tr' . ( $n ? '' : ' class="is-zero"' ) . ' data-key="' . esc_attr( $k ) . '" data-risk="' . esc_attr( $i[2] ) . '"><td class="ce-check"><input type="checkbox" class="ce-clean-item" value="' . esc_attr( $k ) . '" aria-label="' . esc_attr( $i[0] ) . '"></td><td><span class="ce-strong">' . esc_html( $i[0] ) . '</span><div class="ce-help">' . esc_html( $i[1] ) . '</div></td><td class="ce-count"><span class="ce-count__n">' . number_format_i18n( (int) $n ) . '</span></td><td>' . CE::badge( 'safe' === $i[2] ? 'Safe' : ( 'low' === $i[2] ? 'Review' : 'Caution' ), 'safe' === $i[2] ? 'ok' : ( 'low' === $i[2] ? 'blue' : 'warn' ) ) . '</td></tr>'; // phpcs:ignore
			}
			echo '</tbody></table><div class="ce-savebar ce-savebar--inline"><button type="button" class="ce-btn" id="ce-clean-run">Clean selected items</button><span id="ce-clean-msg" class="ce-muted"></span></div>';
			CE::card_close();
		}

		if ( 'tables' === $tab ) {
			global $wpdb;
			$tables = self::tables();
			$data = $idx = $free = 0;
			CE::card_open( 'Database tables', 'Optimizing defragments tables and reclaims unused space.' );
			echo '<table class="ce-table"><thead><tr><th>Table</th><th>Rows</th><th>Data</th><th>Index</th><th>Overhead</th></tr></thead><tbody>';
			foreach ( $tables as $t ) {
				$data += $t->Data_length;
				$idx  += $t->Index_length;
				$free += (int) $t->Data_free;
				echo '<tr><td class="ce-mono">' . esc_html( $t->Name ) . '</td><td>' . esc_html( number_format_i18n( (int) $t->Rows ) ) . '</td><td>' . esc_html( CE::bytes( $t->Data_length ) ) . '</td><td>' . esc_html( CE::bytes( $t->Index_length ) ) . '</td><td>' . ( $t->Data_free > 0 ? esc_html( CE::bytes( $t->Data_free ) ) : '–' ) . '</td></tr>';
			}
			echo '</tbody><tfoot><tr><th>' . count( $tables ) . ' tables</th><td></td><th>' . esc_html( CE::bytes( $data ) ) . '</th><th>' . esc_html( CE::bytes( $idx ) ) . '</th><th>' . esc_html( CE::bytes( $free ) ) . '</th></tr></tfoot></table>';
			echo '<div class="ce-savebar ce-savebar--inline"><button type="button" class="ce-btn" id="ce-optimize">Optimize all tables</button><span id="ce-opt-msg" class="ce-muted"></span></div>';
			CE::card_close();

			$auto = $wpdb->get_results( "SELECT option_name, LENGTH(option_value) AS len FROM {$wpdb->options} WHERE autoload IN ('yes','on','auto-on','auto') ORDER BY len DESC LIMIT 12" ); // phpcs:ignore
			$sum  = (int) $wpdb->get_var( "SELECT SUM(LENGTH(option_value)) FROM {$wpdb->options} WHERE autoload IN ('yes','on','auto-on','auto')" ); // phpcs:ignore
			CE::card_open( 'Autoloaded options', 'Loaded on every request. ' . esc_html( CE::bytes( $sum ) ) . ' in total. Under 1 MB is healthy.' );
			echo '<table class="ce-table"><thead><tr><th>Option</th><th>Size</th></tr></thead><tbody>';
			foreach ( $auto as $a ) {
				echo '<tr><td class="ce-mono">' . esc_html( $a->option_name ) . '</td><td>' . esc_html( CE::bytes( $a->len ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
			CE::card_close();
		}

		if ( 'schedule' === $tab ) {
			CE::form_start( 'cleanup', 'schedule' );
			CE::card_open( 'Automatic cleanup', 'Runs in the background through WP-Cron.' );
			CE::row( 'Run', CE::sel( 'schedule', $o['schedule'], [ 'off' => 'Never', 'daily' => 'Every day', 'weekly' => 'Every week', 'ce_monthly' => 'Every month' ] ) );
			$h = '';
			foreach ( self::items() as $k => $i ) {
				if ( 'caution' === $i[2] ) {
					continue;
				}
				$h .= '<label class="ce-inline"><input type="checkbox" name="ce[items][]" value="' . esc_attr( $k ) . '"' . checked( in_array( $k, (array) $o['items'], true ), true, false ) . '> ' . esc_html( $i[0] ) . '</label>';
			}
			CE::row( 'Clean these', $h );
			CE::row( 'Keep revisions newer than', CE::in( 'rev_days', $o['rev_days'], 'number', 'min="0" style="width:100px"' ) . ' <span class="ce-muted">days</span>' );
			$next = wp_next_scheduled( 'ce_cleanup_cron' );
			if ( $next ) {
				CE::row( 'Next run', esc_html( wp_date( 'M j, Y g:i a', $next ) ) );
			}
			CE::card_close();
			CE::form_end();
		}
		CE::foot();
	}

	/** The scan readout above every tab: what is there to clean, by risk, and the state of the tables. */
	private static function panel( $by, $o ) {
		global $wpdb;
		$free = 0;
		foreach ( self::tables() as $t ) {
			$free += (int) $t->Data_free;
		}
		$auto  = (int) $wpdb->get_var( "SELECT SUM(LENGTH(option_value)) FROM {$wpdb->options} WHERE autoload IN ('yes','on','auto-on','auto')" ); // phpcs:ignore
		$found = $by['safe'] + $by['low'];
		$all   = max( 1, $found + $by['caution'] );
		$next  = wp_next_scheduled( 'ce_cleanup_cron' );
		$sched = [ 'off' => 'Never', 'daily' => 'Daily', 'weekly' => 'Weekly', 'ce_monthly' => 'Monthly' ][ $o['schedule'] ] ?? 'Never';
		$bar   = '<div class="ce-inst__bar" role="img" aria-label="' . esc_attr( sprintf( '%d safe, %d to review, %d caution', $by['safe'], $by['low'], $by['caution'] ) ) . '">';
		foreach ( [ 'safe' => 'var(--i-ok)', 'low' => '#72aee6', 'caution' => 'var(--i-warn)' ] as $k => $col ) {
			$bar .= $by[ $k ] ? '<span style="width:' . round( 100 * $by[ $k ] / $all, 2 ) . '%;background:' . $col . '"></span>' : '';
		}
		$bar  .= '</div><div class="ce-inst__legend"><span><i style="background:var(--i-ok)"></i>Safe ' . (int) $by['safe'] . '</span><span><i style="background:#72aee6"></i>Review ' . (int) $by['low'] . '</span><span><i style="background:var(--i-warn)"></i>Caution ' . (int) $by['caution'] . '</span></div>';
		$reads = [
			[ 'Safe to remove', number_format_i18n( $by['safe'] ), 'Drafts, spam, orphans, expired caches', $by['safe'] ? 'warn' : 'ok', CE::url( 'ce-cleanup' ) ],
			[ 'Worth a look', number_format_i18n( $by['low'] ), 'Revisions and trashed posts', $by['low'] ? 'warn' : 'ok', CE::url( 'ce-cleanup' ) ],
			[ 'Table overhead', $free ? CE::bytes( $free ) : '0 B', $free ? 'Reclaimed by optimizing' : 'Tables are compact', $free > 5 * MB_IN_BYTES ? 'warn' : 'ok', CE::url( 'ce-cleanup', [ 'tab' => 'tables' ] ) ],
			[ 'Autoloaded options', CE::bytes( $auto ), $auto < MB_IN_BYTES ? 'Loaded on every page, healthy' : 'Loaded on every page, heavy', $auto < MB_IN_BYTES ? 'ok' : ( $auto < 3 * MB_IN_BYTES ? 'warn' : 'bad' ), CE::url( 'ce-cleanup', [ 'tab' => 'tables' ] ) ],
			[ 'Automatic cleanup', $sched, $next ? 'Next run ' . wp_date( 'M j, g:i a', $next ) : 'Runs only when you start it', 'off' === $o['schedule'] ? '' : 'ok', CE::url( 'ce-cleanup', [ 'tab' => 'schedule' ] ) ],
			[ 'Database server', ( false !== stripos( (string) $wpdb->db_server_info(), 'mariadb' ) ? 'MariaDB ' : 'MySQL ' ) . preg_replace( '/^5\.5\.5-|-.*$/', '', (string) $wpdb->db_version() ), DB_NAME, 'mono', '' ],
		];
		return CE_UI::inst( [ 'big' => $found ? number_format_i18n( $found ) . ' items' : 'All clean', 'small' => $found ? 'can be removed' : 'Nothing worth removing', 'say' => 'Deletions can’t be undone. <b>Take a backup first</b> if this site matters to you.', 'tone' => $found ? 'warn' : 'ok' ], $reads, $bar, 'Cleanup scan' );
	}

	static function save( $d, $tab ) {
		$o = self::o();
		$o['schedule'] = in_array( $d['schedule'] ?? '', [ 'off', 'daily', 'weekly', 'ce_monthly' ], true ) ? $d['schedule'] : 'off';
		$o['items']    = array_values( array_intersect( array_map( 'sanitize_key', (array) ( $d['items'] ?? [] ) ), array_keys( self::items() ) ) );
		$o['rev_days'] = max( 0, (int) ( $d['rev_days'] ?? 0 ) );
		update_option( 'ce_cleanup', $o );
		wp_clear_scheduled_hook( 'ce_cleanup_cron' );
		if ( 'off' !== $o['schedule'] ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, $o['schedule'], 'ce_cleanup_cron' );
		}
		return 'saved';
	}
}
