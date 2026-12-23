<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Personal data requests (Tools › Export Personal Data and Tools › Erase Personal Data) and the suggested text for
 * the privacy policy page.
 *
 * Form entries and the email log are encrypted at rest, so they can't be searched in the database: each request
 * page opens a batch of rows and checks them here. An entry belongs to a person when any answer equals their email
 * address, or when it was sent while they were signed in to their account.
 *
 * Always loaded, whether or not the Forms and SMTP modules are switched on, so data kept from when they were on can
 * still be exported and erased.
 */
final class CE_Privacy {

	const BATCH = 200;

	static function init() {
		add_filter( 'wp_privacy_personal_data_exporters', [ __CLASS__, 'exporters' ] );
		add_filter( 'wp_privacy_personal_data_erasers', [ __CLASS__, 'erasers' ] );
		add_action( 'admin_init', [ __CLASS__, 'policy' ] );
	}

	static function exporters( $e ) {
		$e['ce-form-entries'] = [ 'exporter_friendly_name' => 'Core Essentials form entries', 'callback' => [ __CLASS__, 'export_entries' ] ];
		$e['ce-mail-log']     = [ 'exporter_friendly_name' => 'Core Essentials email log', 'callback' => [ __CLASS__, 'export_mail' ] ];
		$e['ce-signins']      = [ 'exporter_friendly_name' => 'Core Essentials sign-in log', 'callback' => 'CE_Lockouts::export_person' ];
		return $e;
	}

	static function erasers( $e ) {
		$e['ce-form-entries'] = [ 'eraser_friendly_name' => 'Core Essentials form entries', 'callback' => [ __CLASS__, 'erase_entries' ] ];
		$e['ce-mail-log']     = [ 'eraser_friendly_name' => 'Core Essentials email log', 'callback' => [ __CLASS__, 'erase_mail' ] ];
		$e['ce-signins']      = [ 'eraser_friendly_name' => 'Core Essentials sign-in log', 'callback' => 'CE_Lockouts::erase_person' ];
		return $e;
	}

	/* --------------------------------------------------------------- helpers */

	private static function table_exists( $t ) {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table
	}

	/** One batch of rows by id, so every page of a request moves forward through the table. */
	private static function batch( $table, $page, $cols = '*' ) {
		global $wpdb;
		$page = max( 1, (int) $page );
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT {$cols} FROM {$table} ORDER BY id ASC LIMIT %d OFFSET %d", self::BATCH, ( $page - 1 ) * self::BATCH ) ); // phpcs:ignore
	}

	/** Does this decrypted entry belong to the person? */
	private static function entry_matches( $row, $email, $uid ) {
		if ( $uid && (int) $row->user_id === $uid ) {
			return true;
		}
		foreach ( (array) json_decode( (string) $row->data, true ) as $f ) {
			$vals = is_array( $f['value'] ?? null ) ? $f['value'] : [ $f['value'] ?? '' ];
			foreach ( $vals as $v ) {
				if ( is_scalar( $v ) && 0 === strcasecmp( trim( (string) $v ), $email ) ) {
					return true;
				}
			}
		}
		return false;
	}

	private static function uid_for( $email ) {
		$u = get_user_by( 'email', $email );
		return $u ? (int) $u->ID : 0;
	}

	/* ---------------------------------------------------------- form entries */

	static function export_entries( $email, $page = 1 ) {
		$t = CE::t( 'entries' );
		if ( ! self::table_exists( $t ) || ! class_exists( 'CE_Forms' ) ) {
			return [ 'data' => [], 'done' => true ];
		}
		$email = trim( (string) $email );
		$uid   = self::uid_for( $email );
		$rows  = self::batch( $t, $page );
		$out   = [];
		$forms = [];
		foreach ( $rows as $r ) {
			$r = CE_Forms::row( $r );
			if ( ! empty( $r->unreadable ) || ! self::entry_matches( $r, $email, $uid ) ) {
				continue;
			}
			if ( ! isset( $forms[ $r->form_id ] ) ) {
				$f                    = CE_Forms::get( (int) $r->form_id );
				$forms[ $r->form_id ] = $f ? $f->title : 'Form #' . (int) $r->form_id;
			}
			$data = [
				[ 'name' => 'Form', 'value' => $forms[ $r->form_id ] ],
				[ 'name' => 'Sent', 'value' => $r->created ],
			];
			foreach ( (array) json_decode( (string) $r->data, true ) as $f ) {
				$v = $f['value'] ?? '';
				if ( 'file' === ( $f['type'] ?? '' ) ) {
					$v = $f['file'] ?? 'Attached file';
				}
				$data[] = [ 'name' => (string) ( $f['label'] ?? $f['name'] ?? '' ), 'value' => is_array( $v ) ? implode( ', ', $v ) : (string) $v ];
			}
			foreach ( [ 'ip' => 'IP address', 'user_agent' => 'Browser', 'page_url' => 'Page' ] as $k => $label ) {
				if ( ! empty( $r->$k ) ) {
					$data[] = [ 'name' => $label, 'value' => (string) $r->$k ];
				}
			}
			$out[] = [ 'group_id' => 'ce-form-entries', 'group_label' => 'Form entries', 'item_id' => 'ce-entry-' . (int) $r->id, 'data' => $data ];
		}
		return [ 'data' => $out, 'done' => count( $rows ) < self::BATCH ];
	}

	/**
	 * Erasing removes the whole entry and its files: an entry is the person's own message, and keeping it with
	 * the answers blanked would leave nothing useful.
	 */
	static function erase_entries( $email, $page = 1 ) {
		global $wpdb;
		$t = CE::t( 'entries' );
		if ( ! self::table_exists( $t ) || ! class_exists( 'CE_Forms' ) ) {
			return [ 'items_removed' => false, 'items_retained' => false, 'messages' => [], 'done' => true ];
		}
		$email = trim( (string) $email );
		$uid   = self::uid_for( $email );
		// Erasing shrinks the table, so always look at the first batch that has not been checked yet.
		$seen  = (int) get_transient( 'ce_priv_seen_' . md5( $email ) );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE id > %d ORDER BY id ASC LIMIT %d", 1 === (int) $page ? 0 : $seen, self::BATCH ) ); // phpcs:ignore
		$gone  = [];
		$kept  = false;
		$msgs  = [];
		foreach ( $rows as $raw ) {
			$seen = max( $seen, (int) $raw->id );
			$r    = CE_Forms::row( $raw );
			if ( ! empty( $r->unreadable ) ) {
				if ( ! $kept ) {
					$msgs[] = 'Some form entries could not be decrypted with this site’s key, so they could not be checked.';
				}
				$kept = true;
				continue;
			}
			if ( self::entry_matches( $r, $email, $uid ) ) {
				$gone[] = $raw;
			}
		}
		if ( $gone ) {
			CE_Files::delete_for_rows( $gone );
			$wpdb->query( "DELETE FROM {$t} WHERE id IN (" . implode( ',', array_map( 'intval', wp_list_pluck( $gone, 'id' ) ) ) . ')' ); // phpcs:ignore
			CE::bust_entries();
		}
		$done = count( $rows ) < self::BATCH;
		$done ? delete_transient( 'ce_priv_seen_' . md5( $email ) ) : set_transient( 'ce_priv_seen_' . md5( $email ), $seen, HOUR_IN_SECONDS );
		return [ 'items_removed' => (bool) $gone, 'items_retained' => $kept, 'messages' => $msgs, 'done' => $done ];
	}

	/* --------------------------------------------------------------- mail log */

	private static function mail_row( $r ) {
		$o = [];
		foreach ( [ 'to_email', 'subject', 'error' ] as $k ) {
			$o[ $k ] = (string) CE_Vault::open( (string) $r->$k, 'mail.' . $k );
		}
		return $o;
	}

	private static function mail_matches( $to, $email ) {
		foreach ( explode( ',', $to ) as $a ) {
			if ( 0 === strcasecmp( trim( $a ), $email ) ) {
				return true;
			}
		}
		return false;
	}

	static function export_mail( $email, $page = 1 ) {
		$t = CE::t( 'mail_log' );
		if ( ! self::table_exists( $t ) ) {
			return [ 'data' => [], 'done' => true ];
		}
		$email = trim( (string) $email );
		$rows  = self::batch( $t, $page );
		$out   = [];
		foreach ( $rows as $r ) {
			$m = self::mail_row( $r );
			if ( ! self::mail_matches( $m['to_email'], $email ) ) {
				continue;
			}
			$out[] = [ 'group_id' => 'ce-mail-log', 'group_label' => 'Emails sent to you', 'item_id' => 'ce-mail-' . (int) $r->id, 'data' => [
				[ 'name' => 'Sent', 'value' => $r->created ],
				[ 'name' => 'Subject', 'value' => $m['subject'] ],
				[ 'name' => 'Delivered', 'value' => 'sent' === $r->status ? 'Yes' : 'No' ],
			] ];
		}
		return [ 'data' => $out, 'done' => count( $rows ) < self::BATCH ];
	}

	static function erase_mail( $email, $page = 1 ) {
		global $wpdb;
		$t = CE::t( 'mail_log' );
		if ( ! self::table_exists( $t ) ) {
			return [ 'items_removed' => false, 'items_retained' => false, 'messages' => [], 'done' => true ];
		}
		$email = trim( (string) $email );
		$seen  = 1 === (int) $page ? 0 : (int) get_transient( 'ce_priv_mseen_' . md5( $email ) );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE id > %d ORDER BY id ASC LIMIT %d", $seen, self::BATCH ) ); // phpcs:ignore
		$ids   = [];
		foreach ( $rows as $r ) {
			$seen = max( $seen, (int) $r->id );
			if ( self::mail_matches( self::mail_row( $r )['to_email'], $email ) ) {
				$ids[] = (int) $r->id;
			}
		}
		if ( $ids ) {
			$wpdb->query( "DELETE FROM {$t} WHERE id IN (" . implode( ',', $ids ) . ')' ); // phpcs:ignore
		}
		$done = count( $rows ) < self::BATCH;
		$done ? delete_transient( 'ce_priv_mseen_' . md5( $email ) ) : set_transient( 'ce_priv_mseen_' . md5( $email ), $seen, HOUR_IN_SECONDS );
		return [ 'items_removed' => (bool) $ids, 'items_retained' => false, 'messages' => [], 'done' => $done ];
	}

	/* --------------------------------------------------------- privacy policy */

	static function policy() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$p   = [];
		$p[] = '<p class="privacy-policy-tutorial">Suggested text from Core Essentials. Keep the parts for features you use.</p>';
		$p[] = '<h3>Forms</h3><p>When you send a form on this site, we keep your answers and any files you attach so we can reply. They are stored encrypted. We only store your IP address with a message if we have chosen to. We may send you an email to confirm we received your message.</p>';
		$p[] = '<h3>Signing in</h3><p>To protect accounts, we count failed sign-ins from each connection and for each account for a short time, and keep a log of sign-ins and wrong passwords with the username, IP address and time. The log is encrypted and deleted automatically after a set number of days. If you use a passkey, we keep its public key, which can’t be used to sign in anywhere else. If two-step sign-in is on for your account, we email you a one-time code; the code itself is never kept.</p>';
		$p[] = '<h3>Cookies</h3><p>If we ask for your consent to cookies, we remember your choice in a cookie on your device so we don’t ask again.</p>';
		$p[] = '<h3>Emails we send</h3><p>We keep a short log of emails this site sends (who to, the subject and whether it was delivered) to fix delivery problems. The log is encrypted and entries are deleted automatically after a set number of days.</p>';
		wp_add_privacy_policy_content( 'Core Essentials', implode( '', $p ) );
	}
}
