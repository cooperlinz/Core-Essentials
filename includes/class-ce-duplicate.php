<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CE_Duplicate {

	static function defaults() {
		return [
			'types' => [ 'post', 'page' ], 'status' => 'draft', 'prefix' => '', 'suffix' => ' (Copy)',
			'taxonomies' => 1, 'meta' => 1, 'comments' => 0, 'author' => 'current', 'date' => 'now', 'redirect' => 'edit',
			'row' => 1, 'bulk' => 1, 'bar' => 1, 'editor' => 1, 'media' => 1, 'skip_meta' => "_edit_lock\n_edit_last\n_wp_old_slug\n_ce_seo_kw",
		];
	}

	static function o() {
		return CE::opt( 'duplicate', self::defaults() );
	}

	static function init() {
		$o = self::o();
		add_action( 'admin_action_ce_duplicate', [ __CLASS__, 'single' ] );
		if ( $o['row'] ) {
			add_filter( 'post_row_actions', [ __CLASS__, 'row_action' ], 10, 2 );
			add_filter( 'page_row_actions', [ __CLASS__, 'row_action' ], 10, 2 );
		}
		foreach ( (array) $o['types'] as $t ) {
			if ( $o['bulk'] ) {
				add_filter( "bulk_actions-edit-{$t}", function ( $a ) {
					$a['ce_duplicate'] = 'Duplicate';
					return $a;
				} );
				add_filter( "handle_bulk_actions-edit-{$t}", [ __CLASS__, 'bulk' ], 10, 3 );
			}
		}
		if ( $o['bar'] ) {
			add_action( 'admin_bar_menu', [ __CLASS__, 'bar' ], 90 );
		}
		if ( $o['editor'] ) {
			add_action( 'post_submitbox_misc_actions', [ __CLASS__, 'submitbox' ] );
			add_action( 'enqueue_block_editor_assets', [ __CLASS__, 'block_editor' ] );
		}
		if ( $o['media'] ) {
			add_action( 'admin_action_ce_duplicate_media', [ __CLASS__, 'single_media' ] );
			add_action( 'wp_ajax_ce_dup_media', [ __CLASS__, 'ajax_media' ] );
			add_filter( 'media_row_actions', [ __CLASS__, 'media_row_action' ], 10, 2 );
			add_filter( 'bulk_actions-upload', function ( $a ) {
				$a['ce_duplicate'] = 'Duplicate';
				return $a;
			} );
			add_filter( 'handle_bulk_actions-upload', [ __CLASS__, 'bulk_media' ], 10, 3 );
			add_filter( 'attachment_fields_to_edit', [ __CLASS__, 'media_modal' ], 30, 2 );
		}
		add_action( 'admin_notices', function () {
			if ( ! empty( $_GET['ce_duplicated'] ) ) { // phpcs:ignore
				echo '<div class="notice notice-success is-dismissible"><p>' . (int) $_GET['ce_duplicated'] . ' item(s) duplicated.</p></div>'; // phpcs:ignore
			}
		} );
	}

	/**
	 * Copying puts the original's full text, password and custom fields into a draft the copier owns, so anything
	 * not plainly public (a password, a members-only restriction, a non-public status) needs edit rights on the original.
	 */
	static function allowed( $post ) {
		$o  = self::o();
		$pt = get_post_type_object( $post->post_type );
		if ( ! $pt || ! in_array( $post->post_type, (array) $o['types'], true ) || ! current_user_can( $pt->cap->create_posts ) ) {
			return false;
		}
		if ( current_user_can( 'edit_post', $post->ID ) ) {
			return true;
		}
		$public = 'publish' === $post->post_status && '' === (string) $post->post_password && ! CE_Access::is_restricted( $post );
		return $public && current_user_can( 'read_post', $post->ID );
	}

	static function link( $id ) {
		return wp_nonce_url( admin_url( 'admin.php?action=ce_duplicate&post=' . (int) $id ), 'ce_duplicate_' . (int) $id );
	}

	static function row_action( $a, $post ) {
		if ( self::allowed( $post ) ) {
			$a['ce_duplicate'] = '<a href="' . esc_url( self::link( $post->ID ) ) . '" title="Create a copy of this item">Duplicate</a>';
		}
		return $a;
	}

	static function bar( $bar ) {
		$post = null;
		if ( is_admin() ) {
			global $pagenow;
			if ( 'post.php' === $pagenow && ! empty( $_GET['post'] ) ) { // phpcs:ignore
				$post = get_post( (int) $_GET['post'] ); // phpcs:ignore
			}
		} elseif ( is_singular() ) {
			$post = get_queried_object();
		}
		if ( $post instanceof WP_Post && self::allowed( $post ) ) {
			$bar->add_node( [ 'id' => 'ce-duplicate', 'title' => 'Duplicate', 'href' => self::link( $post->ID ) ] );
		}
	}

	static function submitbox( $post ) {
		if ( self::allowed( $post ) && 'auto-draft' !== $post->post_status ) {
			echo '<div class="misc-pub-section"><span class="dashicons dashicons-admin-page" style="color:#1f6bff"></span> <a href="' . esc_url( self::link( $post->ID ) ) . '">Duplicate this item</a></div>';
		}
	}

	static function block_editor() {
		$id = isset( $_GET['post'] ) ? (int) $_GET['post'] : 0; // phpcs:ignore
		$p  = $id ? get_post( $id ) : null;
		if ( ! $p || ! self::allowed( $p ) ) {
			return;
		}
		wp_enqueue_script( 'ce-duplicate', CE::asset( 'js/duplicate.js' ), [ 'wp-plugins', 'wp-element', 'wp-edit-post' ], CE_VERSION, true );
		wp_localize_script( 'ce-duplicate', 'CE_DUP', [ 'url' => html_entity_decode( self::link( $id ) ) ] );
	}

	static function single() {
		$id = (int) ( $_GET['post'] ?? 0 ); // phpcs:ignore
		check_admin_referer( 'ce_duplicate_' . $id );
		$p = get_post( $id );
		if ( ! $p || ! self::allowed( $p ) ) {
			wp_die( 'You are not allowed to duplicate this item.', 403 );
		}
		$new = self::copy( $p );
		$o   = self::o();
		if ( is_wp_error( $new ) ) {
			wp_die( esc_html( $new->get_error_message() ) );
		}
		if ( 'edit' === $o['redirect'] ) {
			wp_safe_redirect( admin_url( 'post.php?action=edit&post=' . $new ) );
		} else {
			wp_safe_redirect( add_query_arg( [ 'post_type' => $p->post_type, 'ce_duplicated' => 1 ], admin_url( 'edit.php' ) ) );
		}
		exit;
	}

	static function bulk( $redirect, $action, $ids ) {
		if ( 'ce_duplicate' !== $action ) {
			return $redirect;
		}
		$n = 0;
		foreach ( $ids as $id ) {
			$p = get_post( $id );
			if ( $p && self::allowed( $p ) && ! is_wp_error( self::copy( $p ) ) ) {
				$n++;
			}
		}
		return add_query_arg( 'ce_duplicated', $n, $redirect );
	}

	static function copy( WP_Post $p, $parent = null ) {
		$o      = self::o();
		$status = 'same' === $o['status'] ? $p->post_status : $o['status'];
		if ( ! in_array( $status, [ 'draft', 'pending', 'private', 'publish', 'future' ], true ) || ( 'publish' === $status && ! current_user_can( get_post_type_object( $p->post_type )->cap->publish_posts ) ) ) {
			$status = 'draft';
		}
		if ( 'future' === $status && 'future' !== $p->post_status ) {
			$status = 'draft';
		}
		$args = [
			'post_type'      => $p->post_type,
			'post_status'    => $status,
			'post_title'     => $o['prefix'] . $p->post_title . $o['suffix'],
			'post_content'   => $p->post_content,
			'post_excerpt'   => $p->post_excerpt,
			'post_parent'    => null !== $parent ? $parent : $p->post_parent,
			'menu_order'     => $p->menu_order,
			'comment_status' => $p->comment_status,
			'ping_status'    => $p->ping_status,
			'post_password'  => $p->post_password,
			'to_ping'        => $p->to_ping,
			'post_author'    => 'original' === $o['author'] ? $p->post_author : get_current_user_id(),
		];
		if ( 'original' === $o['date'] ) {
			$args['post_date']     = $p->post_date;
			$args['post_date_gmt'] = $p->post_date_gmt;
		}
		$new = wp_insert_post( wp_slash( $args ), true );
		if ( is_wp_error( $new ) ) {
			return $new;
		}
		if ( $o['taxonomies'] ) {
			foreach ( get_object_taxonomies( $p->post_type ) as $tax ) {
				$terms = wp_get_object_terms( $p->ID, $tax, [ 'fields' => 'ids' ] );
				if ( ! is_wp_error( $terms ) ) {
					wp_set_object_terms( $new, $terms, $tax );
				}
			}
			if ( post_type_supports( $p->post_type, 'post-formats' ) && $f = get_post_format( $p->ID ) ) { // phpcs:ignore
				set_post_format( $new, $f );
			}
		}
		if ( $o['meta'] ) {
			$skip = array_filter( array_map( 'trim', preg_split( '/\R/', (string) $o['skip_meta'] ) ) );
			foreach ( get_post_custom( $p->ID ) as $key => $vals ) {
				if ( in_array( $key, $skip, true ) ) {
					continue;
				}
				foreach ( $vals as $v ) {
					add_post_meta( $new, $key, wp_slash( maybe_unserialize( $v ) ) );
				}
			}
		}
		if ( $o['comments'] ) {
			foreach ( get_comments( [ 'post_id' => $p->ID, 'status' => 'approve', 'parent' => 0 ] ) as $c ) {
				$arr = (array) $c;
				unset( $arr['comment_ID'] );
				$arr['comment_post_ID'] = $new;
				wp_insert_comment( wp_slash( $arr ) );
			}
		}
		if ( is_post_type_hierarchical( $p->post_type ) && null === $parent ) {
			foreach ( get_children( [ 'post_parent' => $p->ID, 'post_type' => $p->post_type, 'post_status' => 'any' ] ) as $child ) {
				if ( self::allowed( $child ) ) { // each child is checked on its own
					self::copy( $child, $new );
				}
			}
		}
		do_action( 'ce_post_duplicated', $new, $p );
		return $new;
	}

	/* ------------------------------------------------------------ media files */

	static function media_allowed( $post ) {
		return $post instanceof WP_Post && 'attachment' === $post->post_type && current_user_can( 'upload_files' ) && current_user_can( 'edit_post', $post->ID );
	}

	static function media_link( $id ) {
		return wp_nonce_url( admin_url( 'admin.php?action=ce_duplicate_media&post=' . (int) $id ), 'ce_duplicate_media_' . (int) $id );
	}

	static function media_row_action( $a, $post ) {
		if ( self::media_allowed( $post ) ) {
			$a['ce_duplicate'] = '<a href="' . esc_url( self::media_link( $post->ID ) ) . '" title="Create a copy of this file">Duplicate</a>';
		}
		return $a;
	}

	/** A Duplicate button in the attachment details window of the grid library and the media picker. */
	static function media_modal( $fields, $post ) {
		if ( CE::in_library() && self::media_allowed( $post ) ) {
			$fields['ce_duplicate'] = [
				'label' => 'Duplicate',
				'input' => 'html',
				'html'  => '<a class="button" href="' . esc_url( self::media_link( $post->ID ) ) . '">Duplicate this file</a>',
			];
		}
		return $fields;
	}

	static function single_media() {
		$id = (int) ( $_GET['post'] ?? 0 ); // phpcs:ignore
		check_admin_referer( 'ce_duplicate_media_' . $id );
		$p = get_post( $id );
		if ( ! self::media_allowed( $p ) ) {
			wp_die( 'You are not allowed to duplicate this file.', 403 );
		}
		$new = self::copy_media( $p );
		if ( is_wp_error( $new ) ) {
			wp_die( esc_html( $new->get_error_message() ) );
		}
		$back = wp_get_referer();
		if ( $back && false !== strpos( $back, 'upload.php' ) ) {
			wp_safe_redirect( add_query_arg( 'ce_duplicated', 1, remove_query_arg( [ 'ce_duplicated', 'item' ], $back ) ) );
		} else {
			wp_safe_redirect( admin_url( 'post.php?action=edit&post=' . $new ) );
		}
		exit;
	}

	static function bulk_media( $redirect, $action, $ids ) {
		if ( 'ce_duplicate' !== $action ) {
			return $redirect;
		}
		$n = 0;
		foreach ( $ids as $id ) {
			$p = get_post( $id );
			if ( self::media_allowed( $p ) && ! is_wp_error( self::copy_media( $p ) ) ) {
				$n++;
			}
		}
		return add_query_arg( 'ce_duplicated', $n, $redirect );
	}

	static function ajax_media() {
		check_ajax_referer( 'ce_admin', 'nonce' );
		$p = get_post( (int) ( $_POST['id'] ?? 0 ) ); // phpcs:ignore
		if ( ! self::media_allowed( $p ) ) {
			wp_send_json_error( [ 'message' => 'You are not allowed to duplicate this file.' ], 403 );
		}
		$new = self::copy_media( $p );
		if ( is_wp_error( $new ) ) {
			wp_send_json_error( [ 'message' => $new->get_error_message() ] );
		}
		wp_send_json_success( [ 'id' => $new ] );
	}

	/**
	 * Copy a media file: a new physical file in this month's uploads folder, freshly generated
	 * image sizes, and the same title, caption, description, alt text and custom fields.
	 */
	static function copy_media( WP_Post $p ) {
		$o    = self::o();
		$file = get_attached_file( $p->ID );
		if ( function_exists( 'wp_get_original_image_path' ) && wp_attachment_is_image( $p->ID ) ) {
			$full = wp_get_original_image_path( $p->ID ); // the full-size upload, before WordPress scaled it down
			if ( $full && file_exists( $full ) ) {
				$file = $full;
			}
		}
		if ( ! $file || ! file_exists( $file ) ) {
			return new WP_Error( 'ce_missing', 'The file is not on this server, so it cannot be copied.' );
		}
		$up = wp_upload_dir();
		if ( ! empty( $up['error'] ) ) {
			return new WP_Error( 'ce_uploads', $up['error'] );
		}
		$info = pathinfo( $file );
		$name = wp_unique_filename( $up['path'], preg_replace( '/-(scaled|rotated)$/', '', $info['filename'] ) . '-copy' . ( isset( $info['extension'] ) ? '.' . $info['extension'] : '' ) );
		$dest = trailingslashit( $up['path'] ) . $name;
		if ( ! @copy( $file, $dest ) ) { // phpcs:ignore
			return new WP_Error( 'ce_copy', 'Could not copy the file into the uploads folder.' );
		}
		$new = wp_insert_attachment( wp_slash( [
			'post_mime_type' => $p->post_mime_type,
			'post_title'     => $o['prefix'] . $p->post_title . $o['suffix'],
			'post_content'   => $p->post_content,
			'post_excerpt'   => $p->post_excerpt,
			'post_status'    => 'inherit',
			'post_author'    => 'original' === $o['author'] ? $p->post_author : get_current_user_id(),
			'menu_order'     => $p->menu_order,
			'comment_status' => $p->comment_status,
		] ), $dest, $p->post_parent, true );
		if ( is_wp_error( $new ) ) {
			@unlink( $dest ); // phpcs:ignore
			return $new;
		}
		require_once ABSPATH . 'wp-admin/includes/image.php';
		wp_update_attachment_metadata( $new, wp_generate_attachment_metadata( $new, $dest ) );
		$skip = array_merge( [ '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes', '_ce_original', '_edit_lock', '_edit_last' ], array_filter( array_map( 'trim', preg_split( '/\R/', (string) $o['skip_meta'] ) ) ) );
		foreach ( get_post_custom( $p->ID ) as $key => $vals ) {
			if ( in_array( $key, $skip, true ) || ( ! $o['meta'] && '_wp_attachment_image_alt' !== $key ) ) {
				continue;
			}
			foreach ( $vals as $v ) {
				add_post_meta( $new, $key, wp_slash( maybe_unserialize( $v ) ) );
			}
		}
		if ( $o['taxonomies'] ) {
			foreach ( get_object_taxonomies( 'attachment' ) as $tax ) {
				$terms = wp_get_object_terms( $p->ID, $tax, [ 'fields' => 'ids' ] );
				if ( ! is_wp_error( $terms ) && $terms ) {
					wp_set_object_terms( $new, $terms, $tax );
				}
			}
		}
		do_action( 'ce_attachment_duplicated', $new, $p );
		return $new;
	}

	/* ------------------------------------------------------------------ page */

	static function page() {
		if ( ! CE::guard( 'duplicate', 'Duplicator' ) ) {
			return;
		}
		$o = self::o();
		CE::head( 'Duplicator', 'Copy any post, page, custom post type or media file, including its settings, taxonomies and custom fields.' );
		CE::form_start( 'duplicate' );
		CE::card_open( 'What can be duplicated' );
		$h = '';
		foreach ( get_post_types( [ 'show_ui' => true ], 'objects' ) as $pt ) {
			if ( in_array( $pt->name, [ 'attachment', 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_global_styles', 'wp_font_family', 'wp_font_face' ], true ) ) {
				continue;
			}
			$h .= '<label class="ce-inline"><input type="checkbox" name="ce[types][]" value="' . esc_attr( $pt->name ) . '"' . checked( in_array( $pt->name, (array) $o['types'], true ), true, false ) . '> ' . esc_html( $pt->labels->name ) . '</label>';
		}
		CE::row( 'Post types', $h );
		CE::row( 'Media library', CE::sw( 'media', $o['media'], 'Images and other files: Duplicate in the library, the attachment window, bulk actions and Media Studio' ), 'The copy gets its own file and freshly generated image sizes, with the same title, alt text, caption and description.' );
		CE::card_close();
		CE::card_open( 'The copy' );
		CE::row( 'Status of the copy', CE::sel( 'status', $o['status'], [ 'draft' => 'Draft', 'pending' => 'Pending review', 'private' => 'Private', 'same' => 'Same as the original' ] ) );
		CE::row( 'Title prefix', CE::in( 'prefix', $o['prefix'], 'text', 'placeholder="Copy of "' ) );
		CE::row( 'Title suffix', CE::in( 'suffix', $o['suffix'] ) );
		CE::row( 'Author', CE::sel( 'author', $o['author'], [ 'current' => 'The person duplicating', 'original' => 'The original author' ] ) );
		CE::row( 'Publish date', CE::sel( 'date', $o['date'], [ 'now' => 'Now', 'original' => 'Same as the original' ] ) );
		CE::row( 'Taxonomies', CE::sw( 'taxonomies', $o['taxonomies'], 'Copy categories, tags and other terms' ) );
		CE::row( 'Custom fields', CE::sw( 'meta', $o['meta'], 'Copy post meta, including featured image' ) );
		CE::row( 'Skip these meta keys', CE::ta( 'skip_meta', $o['skip_meta'], 4, 'class="ce-mono"' ), 'One key per line.' );
		CE::row( 'Comments', CE::sw( 'comments', $o['comments'], 'Copy approved top-level comments' ) );
		CE::card_close();
		CE::card_open( 'Where the Duplicate link appears' );
		CE::row( 'After duplicating', CE::sel( 'redirect', $o['redirect'], [ 'edit' => 'Open the copy in the editor', 'list' => 'Return to the list' ] ) );
		CE::row( 'List row link', CE::sw( 'row', $o['row'], 'Show under each title in the posts list' ) );
		CE::row( 'Bulk action', CE::sw( 'bulk', $o['bulk'], 'Add "Duplicate" to bulk actions' ) );
		CE::row( 'Admin bar', CE::sw( 'bar', $o['bar'], 'Show on the front end and in the editor' ) );
		CE::row( 'Editor', CE::sw( 'editor', $o['editor'], 'Add to the editor sidebar and options menu' ) );
		CE::card_close();
		CE::form_end();
		CE::foot();
	}

	static function save( $d, $tab ) {
		$o = self::o();
		foreach ( [ 'prefix', 'suffix' ] as $k ) {
			$o[ $k ] = isset( $d[ $k ] ) ? wp_strip_all_tags( $d[ $k ], false ) : $o[ $k ];
		}
		foreach ( [ 'taxonomies', 'meta', 'comments', 'row', 'bulk', 'bar', 'editor', 'media' ] as $k ) {
			$o[ $k ] = CE::b( $d[ $k ] ?? 0 );
		}
		$o['types']     = array_values( array_filter( array_map( 'sanitize_key', (array) ( $d['types'] ?? [] ) ), 'post_type_exists' ) );
		$o['status']    = in_array( $d['status'] ?? '', [ 'draft', 'pending', 'private', 'same' ], true ) ? $d['status'] : 'draft';
		$o['author']    = in_array( $d['author'] ?? '', [ 'current', 'original' ], true ) ? $d['author'] : 'current';
		$o['date']      = in_array( $d['date'] ?? '', [ 'now', 'original' ], true ) ? $d['date'] : 'now';
		$o['redirect']  = in_array( $d['redirect'] ?? '', [ 'edit', 'list' ], true ) ? $d['redirect'] : 'edit';
		$o['skip_meta'] = sanitize_textarea_field( $d['skip_meta'] ?? '' );
		update_option( 'ce_duplicate', $o );
		return 'saved';
	}
}
