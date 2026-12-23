<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CE_Perms {

	static function o() {
		return CE::opt( 'perms', [
			'hide_bar'       => [],
			'lock_admin'     => [],
			'login_redirect' => [],
			'restrict_msg'   => 'This content is for members only. Please log in to continue.',
			'custom_roles'   => [],
		] );
	}

	static function init() {
		add_action( 'admin_post_ce_role_create', [ __CLASS__, 'role_create' ] );
		add_action( 'admin_post_ce_role_delete', [ __CLASS__, 'role_delete' ] );
		add_action( 'admin_post_ce_role_caps', [ __CLASS__, 'role_caps' ] );
		self::content_hooks();
		add_filter( 'show_admin_bar', [ __CLASS__, 'admin_bar' ], 99 );
		add_action( 'admin_init', [ __CLASS__, 'lockout' ] );
		add_filter( 'login_redirect', [ __CLASS__, 'login_redirect' ], 20, 3 );
	}

	static function user_roles( $user = null ) {
		$user = $user ?: wp_get_current_user();
		return $user && $user->exists() ? (array) $user->roles : [];
	}

	/* ------------------------------------------------------- front behavior */

	static function admin_bar( $show ) {
		return array_intersect( self::user_roles(), (array) self::o()['hide_bar'] ) ? false : $show;
	}

	static function lockout() {
		if ( wp_doing_ajax() || defined( 'DOING_CRON' ) || current_user_can( 'manage_options' ) ) {
			return;
		}
		$f = basename( $_SERVER['PHP_SELF'] ?? '' ); // phpcs:ignore
		if ( in_array( $f, [ 'admin-post.php', 'async-upload.php', 'admin-ajax.php' ], true ) ) {
			return;
		}
		if ( array_intersect( self::user_roles(), (array) self::o()['lock_admin'] ) ) {
			wp_safe_redirect( home_url( '/' ) );
			exit;
		}
	}

	static function login_redirect( $to, $requested, $user ) {
		if ( is_wp_error( $user ) || empty( $user->roles ) ) {
			return $to;
		}
		if ( $requested && $requested !== admin_url() ) {
			return $to;
		}
		$map = (array) self::o()['login_redirect'];
		foreach ( $user->roles as $r ) {
			if ( ! empty( $map[ $r ] ) ) {
				return $map[ $r ];
			}
		}
		return $to;
	}

	/* ---------------------------------------------------- content restriction */

	/**
	 * The "Who can view this" box and its save handler. Enforcement itself lives in CE_Access and always runs.
	 * While the module is switched off, the box still appears on items that are restricted, so a restriction
	 * can always be lifted.
	 */
	static function content_hooks() {
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;
		add_action( 'add_meta_boxes', [ __CLASS__, 'metabox' ], 10, 2 );
		add_action( 'save_post', [ __CLASS__, 'save_meta' ] );
	}

	static function metabox( $type = '', $post = null ) {
		if ( ! CE::enabled( 'perms' ) && ! ( $post instanceof WP_Post && CE_Access::is_restricted( $post ) ) ) {
			return;
		}
		foreach ( get_post_types( [ 'public' => true ] ) as $pt ) {
			if ( 'attachment' !== $pt ) {
				add_meta_box( 'ce-access', 'Who can view this', [ __CLASS__, 'metabox_render' ], $pt, 'side', 'default' );
			}
		}
	}

	static function metabox_render( $post ) {
		wp_nonce_field( 'ce_access', 'ce_access_nonce' );
		$a = get_post_meta( $post->ID, '_ce_access', true );
		$a = wp_parse_args( is_array( $a ) ? $a : [], [ 'mode' => 'all', 'roles' => [] ] );
		echo '<p><label><input type="radio" name="ce_access[mode]" value="all"' . checked( $a['mode'], 'all', false ) . '> Everyone</label><br><label><input type="radio" name="ce_access[mode]" value="logged_in"' . checked( $a['mode'], 'logged_in', false ) . '> Logged-in users</label><br><label><input type="radio" name="ce_access[mode]" value="roles"' . checked( $a['mode'], 'roles', false ) . '> Selected roles</label></p><p>';
		foreach ( wp_roles()->get_names() as $slug => $name ) {
			echo '<label style="display:block"><input type="checkbox" name="ce_access[roles][]" value="' . esc_attr( $slug ) . '"' . checked( in_array( $slug, (array) $a['roles'], true ), true, false ) . '> ' . esc_html( translate_user_role( $name ) ) . '</label>';
		}
		echo '</p><p class="description">Applies to this page, its excerpt, feeds, search, the REST API and embeds. Images and files in the media library keep their public address: anyone with a file\'s URL can still open it.</p>';
	}

	static function save_meta( $id ) {
		if ( ! isset( $_POST['ce_access_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['ce_access_nonce'] ) ), 'ce_access' ) || wp_is_post_revision( $id ) || ! current_user_can( 'edit_post', $id ) ) {
			return;
		}
		$d    = wp_unslash( (array) ( $_POST['ce_access'] ?? [] ) ); // phpcs:ignore
		$mode = in_array( $d['mode'] ?? '', [ 'logged_in', 'roles' ], true ) ? $d['mode'] : 'all';
		if ( 'all' === $mode ) {
			delete_post_meta( $id, '_ce_access' );
			return;
		}
		update_post_meta( $id, '_ce_access', [ 'mode' => $mode, 'roles' => array_values( array_intersect( array_map( 'sanitize_key', (array) ( $d['roles'] ?? [] ) ), array_keys( wp_roles()->roles ) ) ) ] );
	}

	/** Kept for code that called it directly in 1.8.x. Enforcement is CE_Access, on every delivery route. */
	static function gate( $content ) {
		return CE_Access::filter_content( $content );
	}

	/* ----------------------------------------------------------- role admin */

	static function protected_role( $r ) {
		return 'administrator' === $r;
	}

	/** Core capabilities that let a role take over the site. Nobody can hand out one of these they do not hold. */
	const SENSITIVE = [ 'unfiltered_html', 'unfiltered_upload', 'install_plugins', 'activate_plugins', 'edit_plugins', 'update_plugins', 'delete_plugins', 'install_themes', 'edit_themes', 'update_themes', 'delete_themes', 'switch_themes', 'edit_files', 'update_core', 'manage_options', 'promote_users', 'create_users', 'edit_users', 'delete_users', 'list_users', 'remove_users', 'import', 'export', 'manage_network', 'manage_sites', 'manage_network_users', 'manage_network_plugins', 'manage_network_themes', 'manage_network_options', 'upgrade_network', 'setup_network', 'create_sites', 'delete_sites' ];

	/**
	 * Whether the current user may give $cap to a role. A capability you do not hold yourself can only be granted
	 * if it is a new custom one (not a core capability and not held by any role), so the editor cannot be used
	 * to climb above your own permissions (for example by a site administrator on multisite).
	 */
	static function may_grant( $cap ) {
		if ( is_super_admin() || current_user_can( $cap ) ) {
			return true;
		}
		return ! in_array( $cap, self::SENSITIVE, true ) && ! in_array( $cap, self::all_caps(), true );
	}

	static function role_create() {
		check_admin_referer( 'ce_role_create' );
		if ( ! current_user_can( 'promote_users' ) || ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed', 403 );
		}
		$name = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ); // phpcs:ignore
		$slug = sanitize_key( str_replace( ' ', '_', strtolower( $name ) ) );
		$from = sanitize_key( $_POST['clone'] ?? '' ); // phpcs:ignore
		$back = CE::url( 'ce-permissions', [ 'tab' => 'roles' ] );
		if ( ! $slug || get_role( $slug ) ) {
			wp_safe_redirect( add_query_arg( 'ce_err', 'err:A role with that name already exists', $back ) );
			exit;
		}
		$caps = [ 'read' => true ];
		if ( $from && ! self::protected_role( $from ) && get_role( $from ) ) {
			$caps = array_filter( get_role( $from )->capabilities, function ( $on, $cap ) {
				return ! $on || self::may_grant( $cap );
			}, ARRAY_FILTER_USE_BOTH );
		}
		add_role( $slug, $name, $caps );
		$o                   = self::o();
		$o['custom_roles'][] = $slug;
		update_option( 'ce_perms', $o );
		wp_safe_redirect( add_query_arg( [ 'ce_msg' => 'created', 'role' => $slug ], $back ) );
		exit;
	}

	static function role_delete() {
		check_admin_referer( 'ce_role_delete' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed', 403 );
		}
		$r = sanitize_key( $_GET['role'] ?? '' ); // phpcs:ignore
		$o = self::o();
		if ( in_array( $r, (array) $o['custom_roles'], true ) ) {
			remove_role( $r );
			$o['custom_roles'] = array_values( array_diff( $o['custom_roles'], [ $r ] ) );
			update_option( 'ce_perms', $o );
		}
		wp_safe_redirect( CE::url( 'ce-permissions', [ 'tab' => 'roles', 'ce_msg' => 'deleted' ] ) );
		exit;
	}

	static function role_caps() {
		check_admin_referer( 'ce_role_caps' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed', 403 );
		}
		$slug = sanitize_key( $_POST['role'] ?? '' ); // phpcs:ignore
		$role = get_role( $slug );
		if ( $role && ! self::protected_role( $slug ) ) {
			$on      = array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['caps'] ?? [] ) ); // phpcs:ignore
			$refused = 0;
			foreach ( self::all_caps() as $cap ) {
				if ( 0 === strpos( $cap, 'ce_' ) ) {
					continue;
				}
				$want = in_array( $cap, $on, true );
				if ( $want && empty( $role->capabilities[ $cap ] ) && ! self::may_grant( $cap ) ) {
					$refused++;
					continue;
				}
				$want ? $role->add_cap( $cap ) : $role->remove_cap( $cap );
			}
			$extra = sanitize_key( $_POST['new_cap'] ?? '' ); // phpcs:ignore
			if ( $extra && 0 !== strpos( $extra, 'ce_' ) ) {
				self::may_grant( $extra ) ? $role->add_cap( $extra ) : $refused++;
			}
			CE_Access::reset_memo();
			if ( CE::enabled( 'perf' ) ) {
				CE_Perf::purge();
			}
			if ( $refused ) {
				wp_safe_redirect( CE::url( 'ce-permissions', [ 'tab' => 'roles', 'role' => $slug, 'ce_err' => 'Saved, except capabilities you do not hold yourself' ] ) );
				exit;
			}
		}
		wp_safe_redirect( CE::url( 'ce-permissions', [ 'tab' => 'roles', 'role' => $slug, 'ce_msg' => 'saved' ] ) );
		exit;
	}

	static function all_caps() {
		$caps = [];
		foreach ( wp_roles()->roles as $r ) {
			foreach ( array_keys( $r['capabilities'] ) as $c ) {
				$caps[ $c ] = $c;
			}
		}
		ksort( $caps );
		return array_values( $caps );
	}

	/* ------------------------------------------------------------------ page */

	static function page() {
		if ( ! CE::guard( 'perms', 'User Permissions' ) ) {
			return;
		}
		$tab = CE::tab( 'access', [ 'access', 'roles', 'restrict', 'content' ] );
		CE::head( 'User Permissions', 'Decide who can use Core Essentials, shape roles and limit what visitors can see.', [ 'access' => 'Module access', 'roles' => 'Roles and capabilities', 'restrict' => 'Login and admin', 'content' => 'Content access' ], $tab );
		$roles = wp_roles()->roles;
		$o     = self::o();

		if ( 'access' === $tab ) {
			CE::form_start( 'perms', 'access' );
			CE::card_open( 'Who can use what', 'Administrators always have full access. Check a box to let a role open that part of Core Essentials.' );
			echo '<div class="ce-scroll"><table class="ce-table ce-matrix"><thead><tr><th>Role</th><th>Users</th>';
			foreach ( CE::ACCESS as $l ) {
				echo '<th>' . esc_html( $l ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			$counts = count_users()['avail_roles'];
			foreach ( $roles as $slug => $r ) {
				echo '<tr><td class="ce-strong">' . esc_html( translate_user_role( $r['name'] ) ) . '</td><td>' . (int) ( $counts[ $slug ] ?? 0 ) . '</td>';
				foreach ( array_keys( CE::ACCESS ) as $k ) {
					if ( 'administrator' === $slug ) {
						echo '<td><input type="checkbox" checked disabled aria-label="' . esc_attr( sprintf( 'Administrators always have %s', CE::ACCESS[ $k ] ) ) . '"></td>';
					} else {
						echo '<td><input type="checkbox" name="ce[access][' . esc_attr( $slug ) . '][]" value="' . esc_attr( $k ) . '"' . checked( ! empty( $r['capabilities'][ 'ce_' . $k ] ), true, false ) . ' aria-label="' . esc_attr( translate_user_role( $r['name'] ) . ': ' . CE::ACCESS[ $k ] ) . '"></td>';
					}
				}
				echo '</tr>';
			}
			echo '</tbody></table></div><p class="ce-help">Giving a role access to a module does not give it any WordPress permission it lacks. Editors can open the Form Entries screen, for example, but still cannot install plugins.</p>';
			CE::card_close();
			CE::form_end();
		}

		if ( 'roles' === $tab ) {
			$cur = sanitize_key( $_GET['role'] ?? 'editor' ); // phpcs:ignore
			$cur = isset( $roles[ $cur ] ) ? $cur : 'editor';
			echo '<div class="ce-grid ce-grid--2 ce-grid--wide-left">';
			CE::card_open( 'Capability editor', 'Fine-tune exactly what a role may do. The administrator role is locked for your safety.' );
			echo '<div class="ce-rolepick">';
			foreach ( $roles as $slug => $r ) {
				echo '<a class="' . ( $slug === $cur ? 'is-active' : '' ) . '" href="' . esc_url( CE::url( 'ce-permissions', [ 'tab' => 'roles', 'role' => $slug ] ) ) . '">' . esc_html( translate_user_role( $r['name'] ) ) . '</a>';
			}
			echo '</div>';
			if ( self::protected_role( $cur ) ) {
				echo '<p class="ce-notice ce-notice--warn">Administrator capabilities cannot be edited here.</p>';
			} else {
				$has = $roles[ $cur ]['capabilities'];
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="ce_role_caps"><input type="hidden" name="role" value="' . esc_attr( $cur ) . '">';
				wp_nonce_field( 'ce_role_caps' );
				echo '<input type="search" class="ce-capfilter" placeholder="Filter capabilities"><div class="ce-caps">';
				foreach ( self::all_caps() as $cap ) {
					if ( 0 === strpos( $cap, 'ce_' ) ) {
						continue;
					}
					echo '<label><input type="checkbox" name="caps[]" value="' . esc_attr( $cap ) . '"' . checked( ! empty( $has[ $cap ] ), true, false ) . '> <span>' . esc_html( $cap ) . '</span></label>';
				}
				echo '</div><div class="ce-row ce-row--flat"><input type="text" name="new_cap" placeholder="Add a custom capability, e.g. manage_events"></div><div class="ce-savebar"><button class="ce-btn">Save capabilities</button></div></form>';
			}
			CE::card_close();

			echo '<div>';
			CE::card_open( 'Create a role', 'Start from an existing role and adjust it afterwards.' );
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="ce_role_create">';
			wp_nonce_field( 'ce_role_create' );
			echo '<p><input type="text" name="name" required aria-label="Role name" placeholder="Role name, e.g. Shop manager"></p><p><select name="clone" aria-label="Start from"><option value="">Start with read-only access</option>';
			foreach ( $roles as $slug => $r ) {
				if ( ! self::protected_role( $slug ) ) {
					echo '<option value="' . esc_attr( $slug ) . '">Copy of ' . esc_html( translate_user_role( $r['name'] ) ) . '</option>';
				}
			}
			echo '</select></p><button class="ce-btn">Create role</button></form>';
			CE::card_close();
			if ( $o['custom_roles'] ) {
				CE::card_open( 'Roles you created' );
				foreach ( $o['custom_roles'] as $slug ) {
					if ( isset( $roles[ $slug ] ) ) {
						echo '<p class="ce-listrow"><span>' . esc_html( $roles[ $slug ]['name'] ) . '</span><a class="ce-danger" data-confirm="Delete this role? Users with it lose its permissions." href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=ce_role_delete&role=' . $slug ), 'ce_role_delete' ) ) . '">Delete</a></p>';
					}
				}
				CE::card_close();
			}
			echo '</div></div>';
		}

		if ( 'restrict' === $tab ) {
			CE::form_start( 'perms', 'restrict' );
			CE::card_open( 'Admin bar and dashboard access', 'Keep members out of the WordPress admin when they have no reason to be there.' );
			$bar = $lock = '';
			foreach ( $roles as $slug => $r ) {
				if ( self::protected_role( $slug ) ) {
					continue;
				}
				$bar  .= '<label class="ce-inline"><input type="checkbox" name="ce[hide_bar][]" value="' . esc_attr( $slug ) . '"' . checked( in_array( $slug, (array) $o['hide_bar'], true ), true, false ) . '> ' . esc_html( $r['name'] ) . '</label>';
				$lock .= '<label class="ce-inline"><input type="checkbox" name="ce[lock_admin][]" value="' . esc_attr( $slug ) . '"' . checked( in_array( $slug, (array) $o['lock_admin'], true ), true, false ) . '> ' . esc_html( $r['name'] ) . '</label>';
			}
			CE::row( 'Hide the admin bar for', $bar );
			CE::row( 'Send away from wp-admin', $lock, 'These roles are redirected to the home page if they open the dashboard.' );
			CE::card_close();
			CE::card_open( 'After login', 'Where each role lands after logging in. Leave empty for the WordPress default.' );
			foreach ( $roles as $slug => $r ) {
				CE::row( $r['name'], CE::in( 'login_redirect][' . $slug, $o['login_redirect'][ $slug ] ?? '', 'url', 'placeholder="https://"' ) );
			}
			CE::card_close();
			CE::form_end();
		}

		if ( 'content' === $tab ) {
			CE::form_start( 'perms', 'content' );
			CE::card_open( 'Restricted content', 'Every post and page now has a "Who can view this" box in its sidebar. Choose the message visitors see.' );
			CE::row( 'Message', CE::ta( 'restrict_msg', $o['restrict_msg'], 3 ) );
			CE::card_close();
			CE::form_end();
		}
		CE::foot();
	}

	static function save( $d, $tab ) {
		$o = self::o();
		if ( 'access' === $tab ) {
			foreach ( wp_roles()->roles as $slug => $r ) {
				if ( self::protected_role( $slug ) ) {
					continue;
				}
				$role   = get_role( $slug );
				$wanted = array_map( 'sanitize_key', (array) ( $d['access'][ $slug ] ?? [] ) );
				foreach ( array_keys( CE::ACCESS ) as $k ) {
					in_array( $k, $wanted, true ) ? $role->add_cap( 'ce_' . $k ) : $role->remove_cap( 'ce_' . $k );
				}
			}
			return 'saved';
		}
		if ( 'restrict' === $tab ) {
			$valid           = array_keys( wp_roles()->roles );
			$o['hide_bar']   = array_values( array_intersect( array_map( 'sanitize_key', (array) ( $d['hide_bar'] ?? [] ) ), $valid ) );
			$o['lock_admin'] = array_values( array_diff( array_intersect( array_map( 'sanitize_key', (array) ( $d['lock_admin'] ?? [] ) ), $valid ), [ 'administrator' ] ) );
			$o['login_redirect'] = [];
			foreach ( (array) ( $d['login_redirect'] ?? [] ) as $r => $u ) {
				if ( in_array( $r, $valid, true ) && $u ) {
					$o['login_redirect'][ $r ] = esc_url_raw( $u );
				}
			}
		}
		if ( 'content' === $tab ) {
			$o['restrict_msg'] = sanitize_textarea_field( $d['restrict_msg'] ?? '' );
		}
		update_option( 'ce_perms', $o );
		if ( CE::enabled( 'perf' ) ) {
			CE_Perf::purge(); // cached pages carry the old message
		}
		return 'saved';
	}
}
