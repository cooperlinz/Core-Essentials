<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Database Workspace (Advanced, beta, off by default).
 *
 * Browse this site's tables with instant insights, and run SQL with guard rails:
 * - Read-only unless you unlock changes with your password (10 minutes), and never when CE_DB_READONLY is true.
 * - One statement at a time; no file access, no server or user administration, no other databases.
 * - SELECTs get a LIMIT if they don't have one; results are capped.
 * - UPDATE and DELETE must have a WHERE, show how many rows they will change and ask first; the rows they change
 *   are kept (encrypted) so you can download them afterwards.
 * - WordPress's own tables can't be dropped, emptied, renamed or altered here.
 * - Every change is logged.
 *
 * Nothing of this class loads while the module is off: no hooks, no menu, no assets.
 */
final class CE_DB {

	const ROWS_CAP   = 1000;  // rows a console query returns at most
	const AUTO_LIMIT = 200;   // LIMIT added to a SELECT without one
	const CELL_CAP   = 4000;  // characters of one value sent to the browser
	const UNLOCK     = 600;   // seconds a password unlock lasts
	const SNAP_ROWS  = 5000;  // a change touching more rows than this keeps no copy
	/** Password hashes, whatever the column is called (a SELECT can rename user_pass to anything). */
	const HASHLIKE   = '/^\$(P|H|wp\$2[aby]|2[abxy]|argon2(id|i|d)|scrypt|pbkdf2[^$]*)\$/';
	const SENSITIVE  = '/^(user_pass|user_activation_key|session_tokens|.*(secret|password|passwd|api_?key|private_?key|access_?token|refresh_?token|auth_?token|license_?key).*)$/i';

	static function init() {
		foreach ( [ 'tables', 'table', 'rows', 'sql', 'unlock', 'lock' ] as $a ) {
			add_action( 'wp_ajax_ce_db_' . $a, [ __CLASS__, 'ajax_' . $a ] );
		}
		add_action( 'admin_post_ce_db_snapshot', [ __CLASS__, 'download_snapshot' ] );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'assets' ] );
	}

	static function can() {
		return current_user_can( 'manage_options' ) && ( ! is_multisite() || is_super_admin() );
	}

	static function readonly() {
		return defined( 'CE_DB_READONLY' ) && CE_DB_READONLY;
	}

	/* ================================================================ tables */

	/** This site's tables: name => [ rows, data, index, free, engine, collation, updated, auto, group ]. */
	static function tables() {
		global $wpdb;
		$like = $wpdb->esc_like( $wpdb->prefix ) . '%';
		$st   = $wpdb->get_results( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $like ), ARRAY_A ); // phpcs:ignore
		$core = array_flip( $wpdb->tables( 'all', true ) );
		$out  = [];
		$n    = 0;
		foreach ( (array) $st as $t ) {
			$name = (string) $t['Name'];
			if ( is_multisite() && 1 === get_current_blog_id() && preg_match( '/^' . preg_quote( $wpdb->base_prefix, '/' ) . '\d+_/', $name ) ) {
				continue; // other sites' tables
			}
			$rows = (int) $t['Rows'];
			if ( 0 === $rows && 0 === (int) $t['Data_length'] && $n++ < 80 ) {
				$rows = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::q( $name ) ); // phpcs:ignore -- no statistics (SQLite, empty InnoDB stats)
			}
			$short = substr( $name, strlen( $wpdb->prefix ) );
			$group = isset( $core[ $name ] ) ? 'wp' : ( 0 === strpos( $short, 'ce_' ) || 0 === strpos( $short, 'me_' ) ? 'ce' : 'plugin' );
			$out[ $name ] = [
				'name'    => $name,
				'short'   => $short,
				'rows'    => $rows,
				'data'    => (int) $t['Data_length'],
				'index'   => (int) $t['Index_length'],
				'free'    => (int) $t['Data_free'],
				'engine'  => (string) $t['Engine'],
				'coll'    => (string) $t['Collation'],
				'updated' => (string) ( $t['Update_time'] ?: '' ),
				'auto'    => (int) $t['Auto_increment'],
				'group'   => $group,
				'owner'   => 'plugin' === $group ? self::owner( $short ) : '',
			];
		}
		uasort( $out, function ( $a, $b ) {
			$o = [ 'wp' => 0, 'ce' => 1, 'plugin' => 2 ];
			return ( $o[ $a['group'] ] <=> $o[ $b['group'] ] ) ?: strcmp( $a['short'], $b['short'] );
		} );
		return $out;
	}

	/** A guess at which plugin made a table, from its name. */
	static function owner( $short ) {
		$map = [ 'wc_' => 'WooCommerce', 'woocommerce_' => 'WooCommerce', 'actionscheduler_' => 'Action Scheduler', 'yoast_' => 'Yoast SEO', 'rank_math' => 'Rank Math', 'wpforms' => 'WPForms', 'gf_' => 'Gravity Forms', 'e_' => 'Elementor', 'litespeed' => 'LiteSpeed Cache', 'wfls' => 'Wordfence', 'wf' => 'Wordfence', 'redirection_' => 'Redirection', 'aioseo' => 'All in One SEO', 'icl_' => 'WPML', 'mailpoet' => 'MailPoet', 'jetpack' => 'Jetpack', 'frm_' => 'Formidable', 'edd_' => 'Easy Digital Downloads', 'learnpress' => 'LearnPress', 'tribe' => 'The Events Calendar', 'statistics' => 'WP Statistics' ];
		foreach ( $map as $p => $who ) {
			if ( 0 === strpos( $short, $p ) ) {
				return $who;
			}
		}
		return '';
	}

	static function table_ok( $name ) {
		return '' !== $name && isset( self::tables_light()[ $name ] );
	}

	private static function tables_light() {
		static $t = null;
		if ( null === $t ) {
			global $wpdb;
			$t = array_flip( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) ) ); // phpcs:ignore
		}
		return $t;
	}

	static function q( $ident ) {
		return '`' . str_replace( '`', '``', $ident ) . '`';
	}

	/** Site-wide numbers for the page header. */
	static function overview( $tables ) {
		global $wpdb;
		$auto = (int) $wpdb->get_var( "SELECT SUM(LENGTH(option_value)) FROM {$wpdb->options} WHERE autoload IN ('yes','on','auto-on','auto')" ); // phpcs:ignore
		$size = array_sum( array_column( $tables, 'data' ) ) + array_sum( array_column( $tables, 'index' ) );
		if ( ! $size && 'SQLite' === self::server() && defined( 'FQDB' ) && is_file( FQDB ) ) {
			$size = (int) filesize( FQDB ); // SQLite reports no table sizes: the database file's size instead
		}
		return [
			'size'     => $size,
			'tables'   => count( $tables ),
			'rows'     => array_sum( array_column( $tables, 'rows' ) ),
			'free'     => array_sum( array_column( $tables, 'free' ) ),
			'autoload' => $auto,
			'server'   => self::server(),
		];
	}

	static function server() {
		global $wpdb;
		if ( defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE || 'WP_SQLite_DB' === get_class( $wpdb ) ) {
			return 'SQLite';
		}
		$v = (string) $wpdb->db_server_info();
		return ( false !== stripos( $v, 'mariadb' ) ? 'MariaDB ' : 'MySQL ' ) . preg_replace( '/^5\.5\.5-|-.*$/', '', (string) $wpdb->db_version() );
	}

	/* ================================================================== page */

	static function assets() {
		if ( 'ce-database' !== ( $_GET['page'] ?? '' ) || ! self::can() ) { // phpcs:ignore
			return;
		}
		wp_enqueue_style( 'ce-db', CE::asset( 'css/db.css' ), [ 'ce-admin' ], CE_VERSION );
		wp_enqueue_script( 'ce-db', CE::asset( 'js/db.js' ), [], CE_VERSION, true );
		$tables = self::tables();
		wp_localize_script( 'ce-db', 'CE_DB', [
			'ajax'     => admin_url( 'admin-ajax.php' ),
			'nonce'    => wp_create_nonce( 'ce_db' ),
			'tables'   => array_values( $tables ),
			'overview' => self::overview( $tables ),
			'unlocked' => self::unlocked(),
			'readonly' => self::readonly(),
			'cleanup'  => CE::enabled( 'cleanup' ) && current_user_can( 'ce_cleanup' ) ? CE::url( 'ce-cleanup' ) : '',
			'dbname'   => DB_NAME,
			'history'  => array_values( array_filter( (array) get_user_meta( get_current_user_id(), 'ce_db_history', true ), 'is_string' ) ),
			'log'      => array_slice( array_reverse( (array) get_option( 'ce_db_log', [] ) ), 0, 20 ),
			'icons'    => CE::icons_for_js( [ 'database', 'table', 'search', 'rows-3', 'columns-3', 'terminal', 'play', 'lock', 'lock-open', 'shield-alert', 'shield-check', 'key-round', 'x', 'copy', 'download', 'chevron-left', 'chevron-right', 'arrow-up-down', 'circle-alert', 'check', 'history', 'eraser', 'triangle-alert', 'info', 'wordpress', 'puzzle', 'refresh-cw' ] ),
		] );
	}

	static function page() {
		if ( ! self::can() ) {
			wp_die( 'You are not allowed to do that.', 403 );
		}
		CE::head( 'Database', 'Browse your tables, see what’s in them and query them safely.' );
		echo '<div class="ce-db" data-ce-db><noscript>The Database Workspace needs JavaScript.</noscript></div>';
		CE::foot();
	}

	/* ================================================================== ajax */

	private static function check() {
		check_ajax_referer( 'ce_db', 'nonce' );
		if ( ! self::can() ) {
			wp_send_json_error( [ 'message' => 'You are not allowed to do that.' ], 403 );
		}
	}

	private static function table_arg() {
		$t = (string) wp_unslash( $_POST['table'] ?? '' ); // phpcs:ignore
		if ( ! self::table_ok( $t ) ) {
			wp_send_json_error( [ 'message' => 'That table isn’t part of this site.' ] );
		}
		return $t;
	}

	static function ajax_tables() {
		self::check();
		$t = self::tables();
		wp_send_json_success( [ 'tables' => array_values( $t ), 'overview' => self::overview( $t ) ] );
	}

	/** Structure and insights for one table. */
	static function ajax_table() {
		self::check();
		global $wpdb;
		$t    = self::table_arg();
		$all  = self::tables();
		$info = $all[ $t ];
		$cols = [];
		foreach ( (array) $wpdb->get_results( 'SHOW FULL COLUMNS FROM ' . self::q( $t ), ARRAY_A ) as $c ) { // phpcs:ignore
			$cols[] = [ 'name' => $c['Field'], 'type' => $c['Type'], 'null' => 'YES' === $c['Null'], 'key' => $c['Key'], 'default' => $c['Default'], 'extra' => $c['Extra'] ];
		}
		$idx = [];
		foreach ( (array) $wpdb->get_results( 'SHOW INDEX FROM ' . self::q( $t ), ARRAY_A ) as $i ) { // phpcs:ignore
			$k = $i['Key_name'];
			$idx[ $k ] = $idx[ $k ] ?? [ 'name' => $k, 'unique' => ! (int) $i['Non_unique'], 'cols' => [] ];
			$idx[ $k ]['cols'][] = $i['Column_name'] . ( $i['Sub_part'] ? '(' . $i['Sub_part'] . ')' : '' );
		}
		wp_send_json_success( [ 'table' => $info, 'columns' => $cols, 'indexes' => array_values( $idx ), 'notes' => self::notes( $t, $info ) ] );
	}

	/** Plain-language facts about the tables WordPress knows best. */
	static function notes( $t, $info ) {
		global $wpdb;
		$n   = [];
		$add = function ( $kind, $text, $fix = '' ) use ( &$n ) {
			$n[] = [ 'kind' => $kind, 'text' => $text, 'fix' => $fix ];
		};
		$size = $info['data'] + $info['index'];
		if ( $info['free'] > 1 * MB_IN_BYTES && $info['free'] > $size * 0.2 ) {
			$add( 'warn', size_format( $info['free'], 1 ) . ' could be reclaimed by optimizing this table.', 'optimize' );
		}
		if ( $t === $wpdb->options ) {
			$auto = (int) $wpdb->get_var( "SELECT SUM(LENGTH(option_value)) FROM {$wpdb->options} WHERE autoload IN ('yes','on','auto-on','auto')" ); // phpcs:ignore
			$add( $auto > 800 * KB_IN_BYTES ? 'warn' : 'ok', size_format( $auto, 1 ) . ' of options load on every page' . ( $auto > 800 * KB_IN_BYTES ? ', which is more than WordPress recommends (800 KB).' : '.' ) );
			$big = $wpdb->get_results( "SELECT option_name, LENGTH(option_value) AS l FROM {$wpdb->options} WHERE autoload IN ('yes','on','auto-on','auto') ORDER BY l DESC LIMIT 3", ARRAY_A ); // phpcs:ignore
			if ( $big ) {
				$add( 'info', 'Largest autoloaded: ' . implode( ', ', array_map( function ( $b ) {
					return $b['option_name'] . ' (' . size_format( $b['l'], 0 ) . ')';
				}, $big ) ) . '.' );
			}
			$tr = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_timeout\_%' AND option_value < " . time() ); // phpcs:ignore
			if ( $tr ) {
				$add( 'warn', $tr . ' expired transient' . ( 1 === $tr ? '' : 's' ) . ' still stored.', 'cleanup' );
			}
		} elseif ( $t === $wpdb->posts ) {
			$r = $wpdb->get_results( "SELECT post_type, post_status, COUNT(*) AS n FROM {$wpdb->posts} WHERE post_type IN ('revision') OR post_status IN ('auto-draft','trash') GROUP BY post_type, post_status", ARRAY_A ); // phpcs:ignore
			$rev = 0;
			$ad  = 0;
			$tr  = 0;
			foreach ( (array) $r as $x ) {
				if ( 'revision' === $x['post_type'] ) {
					$rev += (int) $x['n'];
				} elseif ( 'auto-draft' === $x['post_status'] ) {
					$ad += (int) $x['n'];
				} elseif ( 'trash' === $x['post_status'] ) {
					$tr += (int) $x['n'];
				}
			}
			$types = $wpdb->get_results( "SELECT post_type, COUNT(*) AS n FROM {$wpdb->posts} GROUP BY post_type ORDER BY n DESC LIMIT 5", ARRAY_A ); // phpcs:ignore
			$add( 'info', 'Most rows are ' . implode( ', ', array_map( function ( $x ) {
				return number_format_i18n( $x['n'] ) . ' ' . $x['post_type'];
			}, (array) $types ) ) . '.' );
			if ( $rev + $ad + $tr ) {
				$add( 'warn', trim( ( $rev ? number_format_i18n( $rev ) . ' revisions, ' : '' ) . ( $ad ? number_format_i18n( $ad ) . ' auto-drafts, ' : '' ) . ( $tr ? number_format_i18n( $tr ) . ' in the trash' : '' ), ', ' ) . '.', 'cleanup' );
			}
		} elseif ( in_array( $t, [ $wpdb->postmeta, $wpdb->commentmeta, $wpdb->termmeta, $wpdb->usermeta ], true ) ) {
			$parent = [ $wpdb->postmeta => [ $wpdb->posts, 'post_id', 'ID' ], $wpdb->commentmeta => [ $wpdb->comments, 'comment_id', 'comment_ID' ], $wpdb->termmeta => [ $wpdb->terms, 'term_id', 'term_id' ], $wpdb->usermeta => [ $wpdb->users, 'user_id', 'ID' ] ][ $t ];
			$orph   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} m LEFT JOIN {$parent[0]} p ON p.{$parent[2]} = m.{$parent[1]} WHERE p.{$parent[2]} IS NULL" ); // phpcs:ignore
			$add( $orph ? 'warn' : 'ok', $orph ? number_format_i18n( $orph ) . ' rows belong to something that no longer exists.' : 'Every row belongs to something that still exists.', $orph ? 'cleanup' : '' );
			$top = $wpdb->get_results( "SELECT meta_key, COUNT(*) AS n FROM {$t} GROUP BY meta_key ORDER BY n DESC LIMIT 3", ARRAY_A ); // phpcs:ignore
			if ( $top ) {
				$add( 'info', 'Most common keys: ' . implode( ', ', array_map( function ( $x ) {
					return $x['meta_key'] . ' (' . number_format_i18n( $x['n'] ) . ')';
				}, $top ) ) . '.' );
			}
		} elseif ( $t === $wpdb->comments ) {
			$r = $wpdb->get_results( "SELECT comment_approved, COUNT(*) AS n FROM {$wpdb->comments} GROUP BY comment_approved", ARRAY_A ); // phpcs:ignore
			$m = [];
			foreach ( (array) $r as $x ) {
				$m[ $x['comment_approved'] ] = (int) $x['n'];
			}
			$add( 'info', number_format_i18n( $m['1'] ?? 0 ) . ' approved, ' . number_format_i18n( $m['0'] ?? 0 ) . ' waiting, ' . number_format_i18n( $m['spam'] ?? 0 ) . ' spam, ' . number_format_i18n( $m['trash'] ?? 0 ) . ' in the trash.', ( ( $m['spam'] ?? 0 ) + ( $m['trash'] ?? 0 ) ) ? 'cleanup' : '' );
		}
		if ( 'wp' === $info['group'] ) {
			$add( 'lock', 'A WordPress table: it can be read and its rows changed, but it can’t be dropped, emptied or altered here.' );
		} elseif ( $info['owner'] ) {
			$add( 'info', 'Probably made by ' . $info['owner'] . '.' );
		}
		return $n;
	}

	/** One page of rows, with sorting and a search across text columns. */
	static function ajax_rows() {
		self::check();
		global $wpdb;
		$t    = self::table_arg();
		$cols = (array) $wpdb->get_results( 'SHOW COLUMNS FROM ' . self::q( $t ), ARRAY_A ); // phpcs:ignore
		$names = array_column( $cols, 'Field' );
		$per  = min( 200, max( 10, (int) ( $_POST['per'] ?? 50 ) ) ); // phpcs:ignore
		$page = max( 1, (int) ( $_POST['page'] ?? 1 ) ); // phpcs:ignore
		$sort = (string) wp_unslash( $_POST['sort'] ?? '' ); // phpcs:ignore
		$dir  = 'desc' === ( $_POST['dir'] ?? '' ) ? 'DESC' : 'ASC'; // phpcs:ignore
		$q    = trim( (string) wp_unslash( $_POST['q'] ?? '' ) ); // phpcs:ignore
		$where = '';
		if ( '' !== $q ) {
			$like  = '%' . $wpdb->esc_like( $q ) . '%';
			$parts = [];
			foreach ( $cols as $c ) {
				if ( preg_match( '/char|text|enum|set|int|decimal|date|time/i', $c['Type'] ) && count( $parts ) < 16 && ! preg_match( self::SENSITIVE, $c['Field'] ) ) {
					$parts[] = $wpdb->prepare( self::q( $c['Field'] ) . ' LIKE %s', $like ); // phpcs:ignore
				}
			}
			$where = $parts ? ' WHERE ' . implode( ' OR ', $parts ) : ' WHERE 0';
		}
		$order = in_array( $sort, $names, true ) ? ' ORDER BY ' . self::q( $sort ) . ' ' . $dir : '';
		$total = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::q( $t ) . $where ); // phpcs:ignore
		$rows  = $wpdb->get_results( 'SELECT * FROM ' . self::q( $t ) . $where . $order . ' LIMIT ' . (int) $per . ' OFFSET ' . (int) ( ( $page - 1 ) * $per ), ARRAY_A ); // phpcs:ignore
		if ( $wpdb->last_error ) {
			wp_send_json_error( [ 'message' => $wpdb->last_error ] );
		}
		wp_send_json_success( [
			'columns' => array_map( function ( $c ) {
				return [ 'name' => $c['Field'], 'type' => $c['Type'], 'key' => $c['Key'] ];
			}, $cols ),
			'rows'    => self::clean_rows( (array) $rows, $t ),
			'total'   => $total,
			'page'    => $page,
			'per'     => $per,
		] );
	}

	/** Values ready for the browser: sensitive ones masked, long ones shortened, binary shown as a size. */
	static function clean_rows( $rows, $table = '' ) {
		global $wpdb;
		$out = [];
		foreach ( $rows as $r ) {
			$o = [];
			$opt = $table === $wpdb->options && isset( $r['option_name'] ) && preg_match( self::SENSITIVE, (string) $r['option_name'] );
			foreach ( $r as $k => $v ) {
				if ( null === $v ) {
					$o[] = null;
					continue;
				}
				$v = (string) $v;
				if ( preg_match( self::SENSITIVE, (string) $k ) || ( $opt && 'option_value' === $k ) || ( 'meta_value' === $k && isset( $r['meta_key'] ) && preg_match( self::SENSITIVE, (string) $r['meta_key'] ) ) || preg_match( self::HASHLIKE, $v ) ) {
					$o[] = [ 'm' => 1 ];
				} elseif ( '' !== $v && ! mb_check_encoding( $v, 'UTF-8' ) ) {
					$o[] = [ 'b' => strlen( $v ) ];
				} elseif ( mb_strlen( $v ) > self::CELL_CAP ) {
					$o[] = [ 'v' => mb_substr( $v, 0, self::CELL_CAP ), 'cut' => mb_strlen( $v ) ];
				} else {
					$o[] = $v;
				}
			}
			$out[] = $o;
		}
		return $out;
	}

	/* =================================================================== sql */

	/**
	 * The statement with comments removed and every quoted string blanked (same length, so positions still line
	 * up with the original). Backticked names are kept. Returns null when quotes or comments aren't closed.
	 */
	static function skeleton( $sql ) {
		$out = '';
		$len = strlen( $sql );
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $sql[ $i ];
			$n = $i + 1 < $len ? $sql[ $i + 1 ] : '';
			if ( "'" === $c || '"' === $c ) {
				$out .= $c;
				for ( $i++; $i < $len; $i++ ) {
					if ( '\\' === $sql[ $i ] ) {
						$out .= '  ';
						$i++;
						continue;
					}
					if ( $sql[ $i ] === $c ) {
						if ( $i + 1 < $len && $sql[ $i + 1 ] === $c ) {
							$out .= '  ';
							$i++;
							continue;
						}
						break;
					}
					$out .= ' ';
				}
				if ( $i >= $len ) {
					return null;
				}
				$out .= $c;
			} elseif ( '`' === $c ) {
				$j = strpos( $sql, '`', $i + 1 );
				if ( false === $j ) {
					return null;
				}
				$out .= substr( $sql, $i, $j - $i + 1 );
				$i = $j;
			} elseif ( '#' === $c || ( '-' === $c && '-' === $n && ( $i + 2 >= $len || ctype_space( $sql[ $i + 2 ] ) ) ) ) {
				$j    = strpos( $sql, "\n", $i );
				$j    = false === $j ? $len : $j;
				$out .= str_repeat( ' ', $j - $i );
				$i    = $j - 1;
			} elseif ( '/' === $c && '*' === $n ) {
				if ( $i + 2 < $len && '!' === $sql[ $i + 2 ] ) {
					return false; // executable comment
				}
				$j = strpos( $sql, '*/', $i + 2 );
				if ( false === $j ) {
					return null;
				}
				$out .= str_repeat( ' ', $j + 2 - $i );
				$i    = $j + 1;
			} else {
				$out .= $c;
			}
		}
		return $out;
	}

	/**
	 * Decide what a statement is and whether it may run. Returns [ kind, verb, sql, note ] or WP_Error.
	 * kind: read | write | ddl.
	 */
	static function classify( $sql ) {
		global $wpdb;
		$sql = trim( (string) $sql );
		$sk  = self::skeleton( $sql );
		if ( false === $sk ) {
			return new WP_Error( 'sql', 'Executable comments (/*! … */) aren’t allowed.' );
		}
		if ( null === $sk ) {
			return new WP_Error( 'sql', 'A quote or comment isn’t closed.' );
		}
		// drop trailing semicolons
		while ( '' !== $sk && ';' === substr( rtrim( $sk ), -1 ) ) {
			$cut = strlen( rtrim( $sk ) ) - 1;
			$sk  = substr( $sk, 0, $cut );
			$sql = substr( $sql, 0, $cut );
		}
		$sql = rtrim( $sql );
		$sk  = rtrim( $sk );
		if ( '' === trim( $sk ) ) {
			return new WP_Error( 'sql', 'Write a statement to run.' );
		}
		if ( false !== strpos( $sk, ';' ) ) {
			return new WP_Error( 'sql', 'Run one statement at a time.' );
		}
		$u    = strtoupper( $sk );
		$verb = strtok( ltrim( $u ), " \t\r\n(" );
		$deny = '/\b(INTO\s+(OUTFILE|DUMPFILE)|LOAD_FILE|LOAD\s+DATA|LOAD\s+XML|SLEEP\s*\(|BENCHMARK\s*\(|GET_LOCK\s*\(|SYS_EXEC|SYS_EVAL)\b|\b(MYSQL|PERFORMANCE_SCHEMA|SYS|INFORMATION_SCHEMA)\s*\.|`(MYSQL|PERFORMANCE_SCHEMA|SYS|INFORMATION_SCHEMA)`\s*\./';
		if ( preg_match( $deny, $u, $m ) ) {
			return new WP_Error( 'sql', ! empty( $m[3] ) || ! empty( $m[4] ) ? 'Server schemas and other databases aren’t available here.' : 'That isn’t allowed here (' . trim( $m[0], ' (.' ) . ').' );
		}
		if ( in_array( $verb, [ 'SELECT', 'SHOW', 'DESCRIBE', 'DESC', 'EXPLAIN', 'WITH', 'CHECKSUM' ], true ) ) {
			if ( preg_match( '/\b(INSERT|UPDATE|DELETE|REPLACE|DROP|ALTER|CREATE|TRUNCATE|GRANT)\b/', $u ) && 'EXPLAIN' !== $verb && 'SHOW' !== $verb ) {
				if ( 'WITH' === $verb || 'SELECT' === $verb ) {
					if ( preg_match( '/\bFOR\s+UPDATE\b/', $u ) ) {
						return new WP_Error( 'sql', 'Locking reads (FOR UPDATE) aren’t allowed.' );
					}
					if ( 'WITH' === $verb && preg_match( '/\)\s*(INSERT|UPDATE|DELETE|REPLACE)\b/', $u ) ) {
						return new WP_Error( 'sql', 'A WITH that changes rows counts as a change; run the change on its own.' );
					}
				}
			}
			if ( preg_match( '/\bFOR\s+UPDATE\b|\bLOCK\s+IN\s+SHARE\s+MODE\b/', $u ) ) {
				return new WP_Error( 'sql', 'Locking reads aren’t allowed.' );
			}
			if ( preg_match( '/^\s*SHOW\s+(GRANTS|PROCESSLIST|FULL\s+PROCESSLIST|MASTER|SLAVE|REPLICA|BINARY|BINLOG|ENGINE|PRIVILEGES|DATABASES|SCHEMAS)\b/', $u ) ) {
				return new WP_Error( 'sql', 'Server information isn’t available here.' );
			}
			$note = '';
			if ( in_array( $verb, [ 'SELECT', 'WITH' ], true ) && preg_match( '/\bLIMIT\s+(\d+)(?:\s*,\s*(\d+))?(?:\s+OFFSET\s+\d+)?\s*$/', $u, $lm, PREG_OFFSET_CAPTURE ) ) {
				// a LIMIT larger than the cap is brought down to it (one more, to tell there were more)
				$grp = isset( $lm[2] ) && '' !== $lm[2][0] ? 2 : 1;
				if ( (int) $lm[ $grp ][0] > self::ROWS_CAP ) {
					$sql = substr( $sql, 0, $lm[ $grp ][1] ) . ( self::ROWS_CAP + 1 ) . substr( $sql, $lm[ $grp ][1] + strlen( $lm[ $grp ][0] ) );
				}
			} elseif ( in_array( $verb, [ 'SELECT', 'WITH' ], true ) && ! preg_match( '/\bLIMIT\s+\d/', $u ) ) {
				$sql .= "\nLIMIT " . self::AUTO_LIMIT;
				$note = 'Showing the first ' . self::AUTO_LIMIT . ' rows. Add your own LIMIT to see more (up to ' . self::ROWS_CAP . ').';
			}
			return [ 'read', $verb, $sql, $note ];
		}
		$writes = [ 'INSERT', 'UPDATE', 'DELETE', 'REPLACE' ];
		$ddl    = [ 'ALTER', 'CREATE', 'DROP', 'TRUNCATE', 'RENAME', 'OPTIMIZE', 'ANALYZE', 'REPAIR', 'CHECK' ];
		if ( ! in_array( $verb, array_merge( $writes, $ddl ), true ) ) {
			return new WP_Error( 'sql', ucfirst( strtolower( (string) $verb ) ) . ' statements aren’t allowed here. Reads, row changes and table changes on this site’s tables are.' );
		}
		if ( 'CREATE' === $verb && ! preg_match( '/^\s*CREATE\s+(TEMPORARY\s+)?(TABLE|(UNIQUE\s+|FULLTEXT\s+)?INDEX)\b/', $u ) ) {
			return new WP_Error( 'sql', 'Only CREATE TABLE and CREATE INDEX are allowed.' );
		}
		if ( 'DROP' === $verb && ! preg_match( '/^\s*DROP\s+(TEMPORARY\s+)?(TABLE|INDEX)\b/', $u ) ) {
			return new WP_Error( 'sql', 'Only DROP TABLE and DROP INDEX are allowed.' );
		}
		// Every table it names must be one of this site's, and WordPress's own can't be restructured.
		$targets = self::targets( $sk, $verb );
		if ( ! $targets && ! in_array( $verb, [ 'CREATE' ], true ) ) {
			return new WP_Error( 'sql', 'Couldn’t tell which table this changes. Name the table plainly.' );
		}
		$core = $wpdb->tables( 'all', true );
		foreach ( $targets as $tbl ) {
			if ( 0 !== strpos( $tbl, $wpdb->prefix ) ) {
				return new WP_Error( 'sql', 'Only this site’s tables (starting ' . $wpdb->prefix . ') can be changed.' );
			}
			if ( in_array( $verb, [ 'ALTER', 'DROP', 'TRUNCATE', 'RENAME' ], true ) && in_array( $tbl, $core, true ) ) {
				return new WP_Error( 'sql', $tbl . ' is one of WordPress’s own tables, so it can’t be ' . [ 'ALTER' => 'altered', 'DROP' => 'dropped', 'TRUNCATE' => 'emptied', 'RENAME' => 'renamed' ][ $verb ] . ' here.' );
			}
		}
		if ( in_array( $verb, [ 'UPDATE', 'DELETE' ], true ) && ! preg_match( '/\bWHERE\b/', $u ) ) {
			return new WP_Error( 'sql', ucfirst( strtolower( $verb ) ) . ' needs a WHERE. To change every row on purpose, write WHERE 1=1.' );
		}
		return [ in_array( $verb, $writes, true ) ? 'write' : 'ddl', $verb, $sql, '' ];
	}

	/** Tables a change names (lowercase names as written, backticks removed). */
	static function targets( $sk, $verb ) {
		$id = '(`[^`]+`|[A-Za-z0-9_$]+)(?:\s*\.\s*(`[^`]+`|[A-Za-z0-9_$]+))?';
		$re = [
			'INSERT'   => '/^\s*INSERT\s+(?:LOW_PRIORITY\s+|DELAYED\s+|HIGH_PRIORITY\s+|IGNORE\s+)*(?:INTO\s+)?' . $id . '/i',
			'REPLACE'  => '/^\s*REPLACE\s+(?:LOW_PRIORITY\s+|DELAYED\s+)*(?:INTO\s+)?' . $id . '/i',
			'UPDATE'   => '/^\s*UPDATE\s+(?:LOW_PRIORITY\s+|IGNORE\s+)*' . $id . '/i',
			'DELETE'   => '/^\s*DELETE\s+(?:LOW_PRIORITY\s+|QUICK\s+|IGNORE\s+)*FROM\s+' . $id . '/i',
			'ALTER'    => '/^\s*ALTER\s+(?:ONLINE\s+|IGNORE\s+)*TABLE\s+' . $id . '/i',
			'CREATE'   => '/^\s*CREATE\s+(?:TEMPORARY\s+)?TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?' . $id . '|^\s*CREATE\s+(?:UNIQUE\s+|FULLTEXT\s+)?INDEX\s+\S+\s+ON\s+' . $id . '/i',
			'DROP'     => '/^\s*DROP\s+(?:TEMPORARY\s+)?TABLE\s+(?:IF\s+EXISTS\s+)?(.+)$|^\s*DROP\s+INDEX\s+\S+\s+ON\s+' . $id . '/is',
			'TRUNCATE' => '/^\s*TRUNCATE\s+(?:TABLE\s+)?' . $id . '/i',
			'RENAME'   => '/^\s*RENAME\s+TABLE\s+(.+)$/is',
			'OPTIMIZE' => '/^\s*OPTIMIZE\s+(?:NO_WRITE_TO_BINLOG\s+|LOCAL\s+)?TABLE\s+(.+)$/is',
			'ANALYZE'  => '/^\s*ANALYZE\s+(?:NO_WRITE_TO_BINLOG\s+|LOCAL\s+)?TABLE\s+(.+)$/is',
			'REPAIR'   => '/^\s*REPAIR\s+(?:NO_WRITE_TO_BINLOG\s+|LOCAL\s+)?TABLE\s+(.+)$/is',
			'CHECK'    => '/^\s*CHECK\s+TABLE\s+(.+)$/is',
		];
		if ( ! isset( $re[ $verb ] ) || ! preg_match( $re[ $verb ], $sk, $m ) ) {
			return [];
		}
		$m   = array_values( array_filter( array_slice( $m, 1 ), 'strlen' ) );
		$out = [];
		if ( in_array( $verb, [ 'DROP', 'RENAME', 'OPTIMIZE', 'ANALYZE', 'REPAIR', 'CHECK' ], true ) && ! preg_match( '/^\s*DROP\s+INDEX/i', $sk ) ) {
			foreach ( preg_split( '/\s*,\s*|\s+TO\s+/i', trim( $m[0] ) ) as $p ) {
				$p = trim( preg_replace( '/\s+(QUICK|FAST|MEDIUM|EXTENDED|CHANGED|FOR\s+UPGRADE|USE_FRM|CASCADE|RESTRICT)\b.*$/i', '', $p ) );
				if ( '' !== $p ) {
					if ( false !== strpos( $p, '.' ) ) {
						return [ '.' ];
					}
					$out[] = trim( $p, '`' );
				}
			}
		} elseif ( isset( $m[1] ) && 2 === count( $m ) && ! preg_match( '/^\s*CREATE\s+(UNIQUE\s+|FULLTEXT\s+)?INDEX|^\s*DROP\s+INDEX/i', $sk ) ) {
			return [ '.' ]; // db.table: another database
		} else {
			$out[] = trim( end( $m ), '`' );
		}
		// UPDATE with joins / multi-table: any other table named after JOIN must also be ours
		if ( preg_match_all( '/\bJOIN\s+' . $id . '/i', $sk, $j ) ) {
			foreach ( $j[1] as $k => $a ) {
				$out[] = '' !== $j[2][ $k ] ? '.' : trim( $a, '`' );
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** For an UPDATE or DELETE on one table: [ table, "WHERE …" ] from the original text, or null. */
	static function scope( $sql, $verb ) {
		$sk = self::skeleton( $sql );
		$re = 'UPDATE' === $verb ? '/^\s*UPDATE\s+(?:LOW_PRIORITY\s+|IGNORE\s+)*(`[^`]+`|[A-Za-z0-9_$]+)\s+(?:AS\s+\w+\s+|\w+\s+)?SET\b/i' : '/^\s*DELETE\s+(?:LOW_PRIORITY\s+|QUICK\s+|IGNORE\s+)*FROM\s+(`[^`]+`|[A-Za-z0-9_$]+)\s+(?:AS\s+\w+\s+)?WHERE\b/i';
		if ( ! $sk || ! preg_match( $re, $sk, $m ) || preg_match( '/\bJOIN\b|,\s*(`[^`]+`|[A-Za-z0-9_$]+)\s+SET\b/i', $sk ) ) {
			return null;
		}
		if ( ! preg_match( '/\bWHERE\b/i', $sk, $w, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		$from = $w[0][1];
		$end  = strlen( $sk );
		if ( preg_match( '/\b(ORDER\s+BY|LIMIT)\b/i', $sk, $e, PREG_OFFSET_CAPTURE, $from ) ) {
			$end = $e[0][1];
		}
		$limit = preg_match( '/\bLIMIT\s+(\d+)\s*$/i', $sk, $lm ) ? (int) $lm[1] : 0;
		return [ trim( $m[1], '`' ), trim( substr( $sql, $from, $end - $from ) ), $limit ];
	}

	static function ajax_sql() {
		self::check();
		global $wpdb;
		$raw = (string) wp_unslash( $_POST['sql'] ?? '' ); // phpcs:ignore
		if ( strlen( $raw ) > 20000 ) {
			wp_send_json_error( [ 'message' => 'That statement is too long.' ] );
		}
		$c = self::classify( $raw );
		if ( is_wp_error( $c ) ) {
			wp_send_json_error( [ 'message' => $c->get_error_message(), 'blocked' => true ] );
		}
		list( $kind, $verb, $sql, $note ) = $c;
		self::remember( $raw );

		if ( 'read' === $kind ) {
			$mysql = $wpdb->dbh instanceof mysqli;
			if ( $mysql ) {
				$wpdb->query( 'SET SESSION MAX_EXECUTION_TIME=15000' ); // MySQL: stop long SELECTs // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table
				$wpdb->query( 'SET SESSION max_statement_time=15' ); // MariaDB // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table
				$wpdb->last_error = '';
				$ro = false !== $wpdb->query( 'START TRANSACTION READ ONLY' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table
			}
			$wpdb->suppress_errors( true );
			$t0   = microtime( true );
			$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore -- checked by classify()
			$ms   = ( microtime( true ) - $t0 ) * 1000;
			$err  = $wpdb->last_error;
			$cols = $rows ? array_keys( $rows[0] ) : array_values( array_filter( (array) $wpdb->get_col_info( 'name' ) ) );
			if ( $mysql && ! empty( $ro ) ) {
				$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table
			}
			$wpdb->suppress_errors( false );
			if ( $err ) {
				wp_send_json_error( [ 'message' => $err ] );
			}
			$rows = (array) $rows;
			$more = count( $rows ) > self::ROWS_CAP;
			return wp_send_json_success( [ 'kind' => 'read', 'columns' => $cols, 'rows' => self::clean_rows( array_slice( $rows, 0, self::ROWS_CAP ) ), 'count' => min( count( $rows ), self::ROWS_CAP ), 'ms' => round( $ms, 1 ), 'note' => $more ? 'Showing the first ' . self::ROWS_CAP . ' rows.' : $note ] );
		}

		// Changes
		if ( self::readonly() ) {
			wp_send_json_error( [ 'message' => 'This site is set to read-only (CE_DB_READONLY), so changes can’t be made here.', 'blocked' => true ] );
		}
		if ( ! self::unlocked() ) {
			wp_send_json_error( [ 'message' => 'Changes are locked. Unlock them with your password first.', 'locked' => true ] );
		}
		$scope = in_array( $verb, [ 'UPDATE', 'DELETE' ], true ) ? self::scope( $sql, $verb ) : null;
		$count = null;
		if ( $scope ) {
			$wpdb->suppress_errors( true );
			$count = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::q( $scope[0] ) . ' ' . $scope[1] ); // phpcs:ignore -- WHERE taken from a classified statement
			$err   = $wpdb->last_error;
			$wpdb->suppress_errors( false );
			if ( $err ) {
				wp_send_json_error( [ 'message' => $err ] );
			}
			if ( $scope[2] ) {
				$count = min( $count, $scope[2] );
			}
		}
		$token = hash_hmac( 'sha256', $sql . '|' . get_current_user_id() . '|' . (string) $count, wp_salt( 'nonce' ) );
		if ( ! hash_equals( $token, (string) wp_unslash( $_POST['confirm'] ?? '' ) ) ) { // phpcs:ignore
			$what = $scope ? ( 0 === $count ? 'This matches no rows, so nothing will change.' : 'This will ' . ( 'DELETE' === $verb ? 'delete ' : 'change ' ) . number_format_i18n( $count ) . ' row' . ( 1 === $count ? '' : 's' ) . ' in ' . $scope[0] . '.' . ( $count <= self::SNAP_ROWS ? ' A copy of them is kept first, so you can download it later.' : ' That’s too many to keep a copy of: back up first.' ) )
				: ( 'write' === $kind ? 'This adds or replaces rows.' : 'This changes a table’s structure. It can’t be undone from here.' );
			wp_send_json_success( [ 'kind' => 'confirm', 'verb' => $verb, 'count' => $count, 'text' => $what, 'token' => $token, 'danger' => 'ddl' === $kind || ( 'DELETE' === $verb ) || ( $count && $count > 100 ) ] );
		}
		$snap = '';
		if ( $scope && $count && $count <= self::SNAP_ROWS ) {
			$snap = self::snapshot( $scope[0], $scope[1], $verb, $sql );
		}
		$wpdb->suppress_errors( true );
		$t0  = microtime( true );
		$r   = $wpdb->query( $sql ); // phpcs:ignore -- classified, unlocked and confirmed
		$ms  = ( microtime( true ) - $t0 ) * 1000;
		$err = $wpdb->last_error;
		$wpdb->suppress_errors( false );
		if ( false === $r || $err ) {
			self::log( $sql, 'error', $err );
			wp_send_json_error( [ 'message' => $err ?: 'The statement failed.' ] );
		}
		$n = (int) $wpdb->rows_affected;
		self::log( $sql, $n, '', $snap );
		wp_send_json_success( [ 'kind' => 'done', 'verb' => $verb, 'affected' => $n, 'ms' => round( $ms, 1 ), 'snapshot' => $snap ? add_query_arg( [ 'action' => 'ce_db_snapshot', 'id' => rawurlencode( $snap ), '_wpnonce' => wp_create_nonce( 'ce_db_snap' ) ], admin_url( 'admin-post.php' ) ) : '', 'log' => array_slice( array_reverse( (array) get_option( 'ce_db_log', [] ) ), 0, 20 ) ] );
	}

	private static function remember( $sql ) {
		$uid = get_current_user_id();
		$h   = (array) get_user_meta( $uid, 'ce_db_history', true );
		$h   = array_values( array_filter( $h, function ( $x ) use ( $sql ) {
			return is_string( $x ) && '' !== $x && $x !== $sql;
		} ) );
		array_unshift( $h, mb_substr( $sql, 0, 4000 ) );
		update_user_meta( $uid, 'ce_db_history', array_slice( $h, 0, 15 ) );
	}

	private static function log( $sql, $rows, $err = '', $snap = '' ) {
		$l   = (array) get_option( 'ce_db_log', [] );
		$u   = wp_get_current_user();
		$l[] = [ 'time' => time(), 'user' => $u->user_login, 'sql' => mb_substr( $sql, 0, 1000 ), 'rows' => $rows, 'error' => $err, 'snap' => $snap ];
		update_option( 'ce_db_log', array_slice( $l, -50 ), false );
	}

	/** Keep the rows a change is about to touch, sealed, in Core's private folder. */
	private static function snapshot( $table, $where, $verb, $sql ) {
		global $wpdb;
		$root = CE_Files::root();
		if ( is_wp_error( $root ) ) {
			return '';
		}
		$dir = $root['dir'] . 'db-snapshots/';
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return '';
		}
		CE_Files::protect( $dir );
		$rows = $wpdb->get_results( 'SELECT * FROM ' . self::q( $table ) . ' ' . $where . ' LIMIT ' . ( self::SNAP_ROWS + 1 ), ARRAY_A ); // phpcs:ignore
		$id   = gmdate( 'Ymd-His' ) . '-' . sanitize_key( $table ) . '-' . wp_generate_password( 6, false ) . '.json';
		$json = wp_json_encode( [ 'table' => $table, 'before' => $verb, 'sql' => $sql, 'time' => gmdate( 'c' ), 'rows' => $rows ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );
		if ( false === @file_put_contents( $dir . $id, CE_Vault::seal( $json, 'db.snapshot' ), LOCK_EX ) ) { // phpcs:ignore
			return '';
		}
		$files = glob( $dir . '*.json' ) ?: [];
		rsort( $files );
		foreach ( array_slice( $files, 20 ) as $old ) {
			@unlink( $old ); // phpcs:ignore
		}
		return $id;
	}

	static function download_snapshot() {
		if ( ! self::can() || ! wp_verify_nonce( sanitize_key( $_GET['_wpnonce'] ?? '' ), 'ce_db_snap' ) ) { // phpcs:ignore
			wp_die( 'You are not allowed to do that.', 403 );
		}
		$id   = sanitize_file_name( wp_unslash( $_GET['id'] ?? '' ) ); // phpcs:ignore
		$root = CE_Files::root();
		$f    = is_wp_error( $root ) ? '' : $root['dir'] . 'db-snapshots/' . $id;
		if ( ! $id || ! preg_match( '/^[\w.-]+\.json$/', $id ) || ! is_file( $f ) ) {
			wp_die( 'That copy is no longer kept.', 404 );
		}
		$json = CE_Vault::open( (string) file_get_contents( $f ), 'db.snapshot' ); // phpcs:ignore
		if ( null === $json ) {
			wp_die( 'That copy can’t be opened with this site’s encryption key.', 500 );
		}
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $id . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $json; // phpcs:ignore
		exit;
	}

	/* ================================================================ unlock */

	private static function session() {
		return hash( 'sha256', (string) wp_get_session_token() );
	}

	static function unlocked() {
		if ( self::readonly() ) {
			return 0;
		}
		$u = get_user_meta( get_current_user_id(), 'ce_db_unlock', true );
		return is_array( $u ) && ( $u['s'] ?? '' ) === self::session() && (int) ( $u['until'] ?? 0 ) > time() ? (int) $u['until'] - time() : 0;
	}

	static function ajax_unlock() {
		self::check();
		if ( self::readonly() ) {
			wp_send_json_error( [ 'message' => 'This site is set to read-only (CE_DB_READONLY).' ] );
		}
		$uid  = get_current_user_id();
		$key  = 'ce_db_tries_' . $uid;
		$left = (int) get_transient( $key );
		if ( $left >= 5 ) {
			wp_send_json_error( [ 'message' => 'Too many tries. Wait 15 minutes and try again.' ] );
		}
		$u = wp_get_current_user();
		if ( ! wp_check_password( (string) wp_unslash( $_POST['password'] ?? '' ), $u->user_pass, $u->ID ) ) { // phpcs:ignore
			set_transient( $key, $left + 1, 15 * MINUTE_IN_SECONDS );
			wp_send_json_error( [ 'message' => 'That password isn’t right.' ] );
		}
		delete_transient( $key );
		update_user_meta( $uid, 'ce_db_unlock', [ 's' => self::session(), 'until' => time() + self::UNLOCK ] );
		wp_send_json_success( [ 'unlocked' => self::UNLOCK ] );
	}

	static function ajax_lock() {
		self::check();
		delete_user_meta( get_current_user_id(), 'ce_db_unlock' );
		wp_send_json_success( [ 'unlocked' => 0 ] );
	}
}
