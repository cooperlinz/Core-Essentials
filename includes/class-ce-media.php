<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Media Studio: a faster media library and a full image editor.
 * The library talks to the WordPress REST API; edited images are rendered in the browser and saved here.
 */
class CE_Media {

	const MIMES = [ 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp' ];

	/** The library's type filters: key => [ label, lucide icon, what WP_Query's post_mime_type gets ]. */
	const KINDS = [
		'image'       => [ 'Photos', 'image', 'image' ],
		'video'       => [ 'Videos', 'film', 'video' ],
		'audio'       => [ 'Audio', 'music', 'audio' ],
		'documents'   => [ 'Documents', 'file-text', [ 'application/pdf', 'application/msword', 'application/vnd.openxmlformats-officedocument.*', 'application/vnd.ms-*', 'application/vnd.oasis.opendocument.*', 'application/vnd.apple.*', 'application/rtf', 'text/plain', 'text/csv', 'text/rtf' ] ],
		'archives'    => [ 'Archives', 'file-archive', [ 'application/zip', 'application/x-zip-compressed', 'application/x-rar-compressed', 'application/rar', 'application/x-7z-compressed', 'application/gzip', 'application/x-gzip', 'application/x-tar' ] ],
	];

	static function defaults() {
		return [ 'library' => 1, 'replace' => 1, 'modal' => 1, 'editor' => 1, 'links' => 1, 'save_mode' => 'copy', 'quality' => 88, 'per_page' => 60 ];
	}

	static function o() {
		return CE::opt( 'media', self::defaults() );
	}

	static function init() {
		$o = self::o();
		add_action( 'ce_admin_assets', [ __CLASS__, 'assets' ] );
		foreach ( [ 'add_attachment', 'delete_attachment' ] as $h ) {
			add_action( $h, function () {
				delete_transient( 'ce_media_storage' );
			} );
		}
		if ( $o['editor'] ) {
			add_action( 'wp_ajax_ce_media_file', [ __CLASS__, 'ajax_file' ] );
			add_action( 'wp_ajax_ce_media_save', [ __CLASS__, 'ajax_save' ] );
			add_action( 'wp_ajax_ce_media_restore', [ __CLASS__, 'ajax_restore' ] );
		}
		if ( $o['library'] && $o['replace'] ) {
			add_action( 'load-upload.php', [ __CLASS__, 'redirect_library' ] );
			add_filter( 'submenu_file', [ __CLASS__, 'submenu_file' ], 10, 2 );
			add_action( 'admin_head', function () {
				echo '<style>#adminmenu .wp-submenu a[href$="page=ce-media"]{display:none}</style>';
			} );
		}
		if ( $o['library'] && $o['modal'] ) {
			add_action( 'wp_enqueue_media', [ __CLASS__, 'modal_assets' ] );
		}
		// The Studio's type filters and deeper search (file name and alt text, not only title and caption).
		add_filter( 'rest_attachment_query', [ __CLASS__, 'rest_query' ], 10, 2 );
		add_filter( 'ajax_query_attachments_args', [ __CLASS__, 'modal_query' ] );
		add_action( 'rest_api_init', function () {
			register_rest_field( 'attachment', 'ce_edited', [
				'get_callback' => function ( $p ) {
					return (bool) get_post_meta( $p['id'], '_ce_original', true );
				},
				'schema'       => [ 'type' => 'boolean', 'context' => [ 'edit' ], 'readonly' => true ],
			] );
		} );
		if ( $o['editor'] && $o['links'] ) {
			add_filter( 'media_row_actions', [ __CLASS__, 'row_action' ], 10, 2 );
			add_filter( 'attachment_fields_to_edit', [ __CLASS__, 'modal_button' ], 20, 2 );
		}
	}

	/** REST: ce_kind=documents|archives narrows by MIME type; ce_deep=1 searches file names and alt text too. */
	static function rest_query( $args, $request ) {
		$kind = (string) $request->get_param( 'ce_kind' );
		if ( isset( self::KINDS[ $kind ] ) ) {
			$args['post_mime_type'] = self::KINDS[ $kind ][2];
		}
		if ( $request->get_param( 'ce_deep' ) && ! empty( $args['s'] ) ) {
			$args['ce_ms_search'] = (string) $args['s'];
			unset( $args['s'] );
			add_filter( 'posts_where', [ __CLASS__, 'deep_where' ], 10, 2 );
		}
		return $args;
	}

	/** The media picker gets the same deeper search, and the Studio's document and archive filters. */
	static function modal_query( $q ) {
		$kind = sanitize_key( wp_unslash( $_REQUEST['query']['ce_kind'] ?? '' ) ); // phpcs:ignore
		if ( isset( self::KINDS[ $kind ] ) ) {
			$q['post_mime_type'] = self::KINDS[ $kind ][2];
		}
		if ( ! empty( $q['s'] ) ) {
			$q['ce_ms_search'] = (string) $q['s'];
			unset( $q['s'] );
			add_filter( 'posts_where', [ __CLASS__, 'deep_where' ], 10, 2 );
		}
		return $q;
	}

	/** Every word must appear in the title, caption, description, file name or alt text. */
	static function deep_where( $where, $query ) {
		$term = (string) $query->get( 'ce_ms_search' );
		if ( '' === $term ) {
			return $where;
		}
		global $wpdb;
		foreach ( array_slice( array_filter( preg_split( '/\s+/', trim( $term ) ) ), 0, 6 ) as $w ) {
			$like   = '%' . $wpdb->esc_like( $w ) . '%';
			$where .= $wpdb->prepare(
				" AND ( {$wpdb->posts}.post_title LIKE %s OR {$wpdb->posts}.post_excerpt LIKE %s OR {$wpdb->posts}.post_content LIKE %s OR {$wpdb->posts}.ID IN ( SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key IN ( '_wp_attached_file', '_wp_attachment_image_alt' ) AND meta_value LIKE %s ) )",
				$like, $like, $like, $like
			);
		}
		return $where;
	}

	/** How many files of each kind the library holds. */
	static function kind_counts() {
		global $wpdb;
		$out = array_fill_keys( array_keys( self::KINDS ), 0 );
		$all = 0;
		foreach ( (array) $wpdb->get_results( "SELECT post_mime_type m, COUNT(*) n FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status != 'trash' GROUP BY post_mime_type", ARRAY_A ) as $r ) { // phpcs:ignore
			$all += (int) $r['n'];
			foreach ( self::KINDS as $k => $d ) {
				foreach ( (array) $d[2] as $pat ) {
					if ( false === strpos( $pat, '/' ) ? 0 === strpos( $r['m'], $pat . '/' ) : ( false !== strpos( $pat, '*' ) ? 0 === strpos( $r['m'], rtrim( $pat, '*' ) ) : $r['m'] === $pat ) ) {
						$out[ $k ] += (int) $r['n'];
						continue 3;
					}
				}
			}
		}
		$out['all'] = $all;
		return $out;
	}

	static function url( $args = [] ) {
		return CE::url( 'ce-media', $args );
	}

	static function is_image( $id ) {
		return isset( self::MIMES[ get_post_mime_type( $id ) ] ) || 'image/gif' === get_post_mime_type( $id );
	}

	/** Media › Library opens the Studio. Anything with a query (list view, an item, a filter) stays in the classic library. */
	static function redirect_library() {
		if ( empty( $_GET ) && current_user_can( 'upload_files' ) ) { // phpcs:ignore
			wp_safe_redirect( self::url() );
			exit;
		}
	}

	static function submenu_file( $file, $parent ) {
		return ( 'upload.php' === $parent && 'ce-media' === CE::page_slug() ) ? 'upload.php' : $file;
	}

	static function row_action( $a, $post ) {
		if ( self::is_image( $post->ID ) && current_user_can( 'edit_post', $post->ID ) ) {
			$a['ce_edit'] = '<a href="' . esc_url( self::url( [ 'edit' => $post->ID ] ) ) . '">Edit in Studio</a>';
		}
		return $a;
	}

	static function modal_button( $fields, $post ) {
		if ( wp_doing_ajax() || ! CE::in_library() || ! self::is_image( $post->ID ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return $fields;
		}
		$fields['ce_studio'] = [
			'label' => 'Studio',
			'input' => 'html',
			'html'  => '<a class="button" href="' . esc_url( self::url( [ 'edit' => $post->ID ] ) ) . '">Edit image in Studio</a>',
		];
		return $fields;
	}

	/* ------------------------------------------------------------------ assets */

	/** Media Studio mini: the Studio look for WordPress's media picker, wherever it opens in the admin (posts, pages, blocks, settings). */
	static function modal_assets() {
		if ( ! current_user_can( 'upload_files' ) || wp_style_is( 'ce-media-modal' ) ) { // admin screens and front-end builders alike
			return;
		}
		wp_enqueue_style( 'ce-media-modal', CE::asset( 'css/media-modal.css' ), [], CE_VERSION );
		wp_enqueue_script( 'ce-media-modal', CE::asset( 'js/media-modal.js' ), [ 'media-views' ], CE_VERSION, true );
		$kinds = [];
		foreach ( self::KINDS as $k => $d ) {
			$kinds[] = [ 'k' => $k, 'l' => $d[0], 'i' => CE::icon( $d[1] ) ];
		}
		$o   = self::o();
		$cfg = [ 'studio' => self::url(), 'kinds' => $kinds, 'icons' => CE::icons_for_js( [ 'search', 'layout-grid', 'upload', 'external-link', 'x', 'wand-sparkles' ] ) ];
		if ( $o['editor'] ) { // photo editing inside the picker: the editor itself loads only when someone opens it
			$cfg['editJs']  = CE::asset( 'js/media-editor.js' ) . '?ver=' . CE_VERSION;
			$cfg['editCss'] = CE::asset( 'css/media.css' ) . '?ver=' . CE_VERSION;
			$cfg['pick']    = self::editor_config( $o );
		}
		wp_add_inline_script( 'ce-media-modal', 'window.CE_MSM=' . wp_json_encode( $cfg ) . ';', 'before' );
	}

	/** The icons the Studio and its image editor draw. */
	static function editor_icons() {
		return [ 'upload', 'search', 'x', 'check', 'trash-2', 'copy', 'pencil', 'link', 'external-link', 'file', 'file-video-camera', 'file-music', 'file-archive', 'image', 'crop', 'rotate-ccw', 'rotate-cw', 'flip-horizontal-2', 'flip-vertical-2', 'undo-2', 'redo-2', 'sliders-horizontal', 'wand-sparkles', 'scaling', 'columns-2', 'zoom-in', 'zoom-out', 'maximize', 'download', 'history', 'loader-circle', 'info', 'arrow-left', 'layout-grid', 'square-dashed', 'film', 'music', 'file-text', 'rotate-cw', 'circle-alert', 'chevron-down', 'images' ];
	}

	/** What the image editor needs to talk to WordPress, for the Studio and for the media picker. */
	static function editor_config( $o ) {
		return [
			'rest'      => esc_url_raw( rest_url( 'wp/v2/' ) ),
			'restNonce' => wp_create_nonce( 'wp_rest' ),
			'ajax'      => admin_url( 'admin-ajax.php' ),
			'nonce'     => wp_create_nonce( 'ce_media' ),
			'editor'    => (bool) $o['editor'],
			'quality'   => (int) $o['quality'],
			'saveMode'  => $o['save_mode'],
			'icons'     => CE::icons_for_js( self::editor_icons() ),
		];
	}

	static function assets() {
		if ( 'ce-media' !== CE::page_slug() || 'settings' === CE::tab( 'library', [ 'library', 'settings' ] ) || ! CE::enabled( 'media' ) ) {
			return;
		}
		$o = self::o();
		wp_enqueue_style( 'ce-media', CE::asset( 'css/media.css' ), [ 'ce-admin' ], CE_VERSION );
		wp_enqueue_script( 'ce-media-editor', CE::asset( 'js/media-editor.js' ), [], CE_VERSION, true );
		wp_enqueue_script( 'ce-media', CE::asset( 'js/media.js' ), [ 'ce-media-editor' ], CE_VERSION, true );
		$months = [];
		global $wpdb;
		foreach ( (array) $wpdb->get_results( "SELECT DISTINCT YEAR(post_date) y, MONTH(post_date) m FROM {$wpdb->posts} WHERE post_type='attachment' ORDER BY post_date DESC LIMIT 120" ) as $r ) { // phpcs:ignore
			$months[] = [ 'v' => sprintf( '%04d-%02d', $r->y, $r->m ), 'l' => date_i18n( 'F Y', mktime( 0, 0, 0, (int) $r->m, 1, (int) $r->y ) ) ];
		}
		$dup = CE::enabled( 'duplicate' ) && ! empty( CE_Duplicate::o()['media'] );
		// Inline JSON rather than wp_localize_script(), which would turn every number and boolean into a string.
		wp_add_inline_script( 'ce-media-editor', 'window.CE_MEDIA=' . wp_json_encode( [
			'rest'      => esc_url_raw( rest_url( 'wp/v2/' ) ),
			'restNonce' => wp_create_nonce( 'wp_rest' ),
			'ajax'      => admin_url( 'admin-ajax.php' ),
			'nonce'     => wp_create_nonce( 'ce_media' ),
			'dupNonce'  => wp_create_nonce( 'ce_admin' ),
			'editor'    => (bool) $o['editor'],
			'duplicate' => $dup,
			'quality'   => (int) $o['quality'],
			'saveMode'  => $o['save_mode'],
			'perPage'   => max( 20, min( 100, (int) $o['per_page'] ) ),
			'months'    => $months,
			'counts'    => self::kind_counts(),
			'edit'      => isset( $_GET['edit'] ) ? (int) $_GET['edit'] : 0, // phpcs:ignore
			'classic'   => admin_url( 'upload.php?mode=list' ),
			'postEdit'  => admin_url( 'post.php?action=edit&post=' ),
			'library'   => (bool) $o['library'],
			'maxUpload' => wp_max_upload_size(),
			'canDelete' => current_user_can( 'delete_posts' ),
			'icons'     => CE::icons_for_js( self::editor_icons() ),
		] ) . ';', 'before' );
	}

	/* -------------------------------------------------------------------- ajax */

	static function check( $id ) {
		check_ajax_referer( 'ce_media', 'nonce' );
		$p = get_post( $id );
		if ( ! $p || 'attachment' !== $p->post_type || ! current_user_can( 'upload_files' ) || ! current_user_can( 'edit_post', $id ) ) {
			wp_send_json_error( [ 'message' => 'You are not allowed to edit this file.' ], 403 );
		}
		return $p;
	}

	/** Stream the file from disk so the editor's canvas is never blocked by a CDN or another domain. */
	static function ajax_file() {
		$id = (int) ( $_GET['id'] ?? 0 ); // phpcs:ignore
		self::check( $id );
		$f = get_attached_file( $id );
		if ( ! $f || ! is_readable( $f ) ) {
			wp_safe_redirect( wp_get_attachment_url( $id ) );
			exit;
		}
		$type = wp_check_filetype( $f )['type'] ?: 'application/octet-stream';
		nocache_headers();
		header( 'Content-Type: ' . $type );
		header( 'Content-Length: ' . filesize( $f ) );
		readfile( $f ); // phpcs:ignore
		exit;
	}

	static function ajax_save() {
		$id   = (int) ( $_POST['id'] ?? 0 ); // phpcs:ignore
		$src  = self::check( $id );
		$mode = ( 'replace' === ( $_POST['mode'] ?? '' ) ) ? 'replace' : 'copy'; // phpcs:ignore
		$up   = $_FILES['image'] ?? null; // phpcs:ignore
		if ( ! $up || UPLOAD_ERR_OK !== $up['error'] || ! is_uploaded_file( $up['tmp_name'] ) ) {
			wp_send_json_error( [ 'message' => 'The edited image did not arrive. It may be larger than the server allows (' . size_format( wp_max_upload_size() ) . ').' ] );
		}
		$info = @getimagesize( $up['tmp_name'] ); // phpcs:ignore
		$mime = $info['mime'] ?? '';
		if ( ! isset( self::MIMES[ $mime ] ) ) {
			wp_send_json_error( [ 'message' => 'Only JPEG, PNG and WebP images can be saved.' ] );
		}
		$ext  = self::MIMES[ $mime ];
		$orig = get_attached_file( $id );
		$base = preg_replace( '/(-scaled|-rotated|-e\d{10,}|-edited(-\d+)?)+$/', '', pathinfo( (string) $orig, PATHINFO_FILENAME ) );
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';

		if ( 'copy' === $mode ) {
			$file = [ 'name' => sanitize_file_name( $base . '-edited.' . $ext ), 'tmp_name' => $up['tmp_name'], 'type' => $mime, 'size' => $up['size'], 'error' => 0 ];
			$new  = media_handle_sideload( $file, (int) $src->post_parent, $src->post_title . ' (edited)', [ 'post_excerpt' => $src->post_excerpt, 'post_content' => $src->post_content ] );
			if ( is_wp_error( $new ) ) {
				wp_send_json_error( [ 'message' => $new->get_error_message() ] );
			}
			$alt = get_post_meta( $id, '_wp_attachment_image_alt', true );
			if ( $alt ) {
				update_post_meta( $new, '_wp_attachment_image_alt', $alt );
			}
			do_action( 'ce_media_edited', $new, $id, 'copy' );
			wp_send_json_success( [ 'id' => $new, 'mode' => 'copy' ] );
		}

		// Replace: write the new file next to the old one, keep the original so it can be restored.
		$dir  = dirname( $orig );
		$name = wp_unique_filename( $dir, $base . '-e' . time() . '.' . $ext );
		$dest = trailingslashit( $dir ) . $name;
		if ( ! @move_uploaded_file( $up['tmp_name'], $dest ) ) { // phpcs:ignore
			wp_send_json_error( [ 'message' => 'Could not write the image into the uploads folder.' ] );
		}
		$stat = stat( dirname( $dest ) );
		@chmod( $dest, $stat['mode'] & 0000666 ); // phpcs:ignore
		$saved = get_post_meta( $id, '_ce_original', true );
		if ( ! $saved ) {
			add_post_meta( $id, '_ce_original', [ 'file' => get_post_meta( $id, '_wp_attached_file', true ), 'meta' => wp_get_attachment_metadata( $id ), 'mime' => $src->post_mime_type ], true );
		} else {
			self::delete_edit_files( $id ); // a previous Studio edit: its files are no longer needed
		}
		update_attached_file( $id, $dest );
		if ( $mime !== $src->post_mime_type ) {
			wp_update_post( [ 'ID' => $id, 'post_mime_type' => $mime ] );
		}
		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $dest ) );
		clean_post_cache( $id );
		do_action( 'ce_media_edited', $id, $id, 'replace' );
		wp_send_json_success( [ 'id' => $id, 'mode' => 'replace' ] );
	}

	/** Remove the files of the current Studio edit (never the original upload). */
	static function delete_edit_files( $id ) {
		$saved = get_post_meta( $id, '_ce_original', true );
		$cur   = get_post_meta( $id, '_wp_attached_file', true );
		if ( ! $saved || $cur === $saved['file'] ) {
			return;
		}
		$file = get_attached_file( $id );
		$meta = wp_get_attachment_metadata( $id );
		if ( $file && $meta ) {
			wp_delete_attachment_files( $id, $meta, [], $file );
		}
	}

	static function ajax_restore() {
		$id    = (int) ( $_POST['id'] ?? 0 ); // phpcs:ignore
		self::check( $id );
		$saved = get_post_meta( $id, '_ce_original', true );
		if ( ! $saved ) {
			wp_send_json_error( [ 'message' => 'There is no original to restore.' ] );
		}
		self::delete_edit_files( $id );
		update_post_meta( $id, '_wp_attached_file', $saved['file'] );
		wp_update_attachment_metadata( $id, $saved['meta'] );
		wp_update_post( [ 'ID' => $id, 'post_mime_type' => $saved['mime'] ] );
		delete_post_meta( $id, '_ce_original' );
		clean_post_cache( $id );
		wp_send_json_success( [ 'id' => $id ] );
	}

	/* -------------------------------------------------------------------- page */

	static function page() {
		if ( ! CE::guard( 'media', 'Media Studio' ) ) {
			return;
		}
		$o    = self::o();
		// Settings live in Settings › Media Studio; the Studio itself is just the library.
		$tabs = [];
		$tab  = 'library';
		if ( ! $o['library'] && ! isset( $_GET['edit'] ) ) { // phpcs:ignore
			CE::head( 'Media Studio', '', $tabs, $tab );
			echo '<div class="ce-card ce-empty"><h3>The Studio library is switched off</h3><p>The image editor still works from the classic library.</p><a class="ce-btn" href="' . esc_url( admin_url( 'upload.php?mode=list' ) ) . '">Open the media library</a></div>';
			CE::foot();
			return;
		}
		$counts = self::kind_counts();
		$store  = self::storage();
		CE::head( 'Media Studio', 'Your library and image editor. Drop files anywhere here to upload them.', $tabs, $tab, [
		] );
		?>
		<div class="ms ms--ws" id="ce-ms">
			<div class="ms-ws">
			<aside class="ms-rail" aria-label="Library">
				<p class="ms-rail__h">Library</p>
				<div class="ms-kinds" role="radiogroup" aria-label="Type">
				<?php
				echo '<button type="button" role="radio" aria-checked="true" data-kind="">' . CE::icon( 'layout-grid' ) . '<span>All media</span> <em>' . esc_html( number_format_i18n( $counts['all'] ) ) . '</em></button>'; // phpcs:ignore
				foreach ( self::KINDS as $k => $d ) {
					echo '<button type="button" role="radio" aria-checked="false" data-kind="' . esc_attr( $k ) . '"' . ( $counts[ $k ] ? '' : ' class="is-empty"' ) . '>' . CE::icon( $d[1] ) . '<span>' . esc_html( $d[0] ) . '</span> <em>' . esc_html( number_format_i18n( $counts[ $k ] ) ) . '</em></button>'; // phpcs:ignore
				}
				?>
				</div>
				<div class="ms-rail__store">
					<p class="ms-rail__h">Storage</p>
					<strong><?php echo esc_html( size_format( $store, 1 ) ?: '0 B' ); ?></strong>
					<span><?php echo esc_html( sprintf( 'in %s files on this server', number_format_i18n( $counts['all'] ) ) ); ?></span>
				</div>
				<div class="ms-rail__links">
					<a href="<?php echo esc_url( admin_url( 'upload.php?mode=list' ) ); ?>"><?php echo CE::icon( 'list' ); // phpcs:ignore ?>Classic library</a>
					<?php if ( current_user_can( 'manage_options' ) ) : ?><a href="<?php echo esc_url( CE::url( 'ce-media-settings' ) ); ?>"><?php echo CE::icon( 'settings' ); // phpcs:ignore ?>Studio settings</a><?php endif; ?>
				</div>
			</aside>
			<div class="ms-stage">
			<div class="ms-bar">
				<label class="ms-search"><?php echo CE::icon( 'search' ); // phpcs:ignore ?><input type="search" placeholder="Search media" title="Searches names, file names, alt text and captions" aria-label="Search media by name, file name, alt text or caption" data-f="search"></label>
				<select data-f="month" aria-label="Uploaded"><option value="">Any date</option></select>
				<select data-f="sort" aria-label="Sort"><option value="date:desc">Newest uploads</option><option value="date:asc">Oldest uploads</option><option value="modified:desc">Recently edited</option><option value="title:asc">Name A–Z</option><option value="title:desc">Name Z–A</option></select>
				<select data-f="group" aria-label="Group"><option value="month">Group by month</option><option value="day">Group by day</option><option value="">No groups</option></select>
				<span class="ms-spacer"></span>
				<label class="ms-zoomw" title="Thumbnail size"><?php echo CE::icon( 'zoom-out' ); // phpcs:ignore ?><input type="range" min="110" max="260" value="170" class="ms-zoom" aria-label="Thumbnail size"><?php echo CE::icon( 'zoom-in' ); // phpcs:ignore ?></label>
				<label class="ce-btn ms-upload"><?php echo CE::icon( 'upload' ); // phpcs:ignore ?>Upload<input type="file" multiple hidden></label>
			</div>
			<div class="ms-uploads" hidden></div>
			<div class="ms-sel" hidden><strong class="ms-sel__n"></strong><span class="ms-spacer"></span></div>
			<div class="ms-main"><div class="ms-grid" role="list" aria-label="Media"></div><aside class="ms-side" hidden aria-label="Details"></aside></div>
			<div class="ms-more"></div>
			</div>
			</div>
			<div class="ms-drop" hidden><div><?php echo CE::icon( 'upload' ); // phpcs:ignore ?><strong>Drop to upload</strong></div></div>
		</div>
		<?php
		CE::foot();
	}

	/** Bytes in the uploads folder. Measured at most twice a day, so opening the Studio stays fast on big libraries. */
	static function storage() {
		$b = get_transient( 'ce_media_storage' );
		if ( false === $b ) {
			$up = wp_get_upload_dir();
			$r  = function_exists( 'get_dirsize' ) ? get_dirsize( $up['basedir'], 2 ) : false;
			$b  = (int) $r;
			set_transient( 'ce_media_storage', $b, false === $r ? HOUR_IN_SECONDS : 12 * HOUR_IN_SECONDS ); // gave up after 2 s: try again in an hour
		}
		return (int) $b;
	}

	/** Settings › Media Studio. Same options and form as before, stored in the same ce_media option. */
	static function settings_page() {
		if ( ! CE::guard( 'media', 'Media Studio' ) ) {
			return;
		}
		CE::head( 'Media Studio', 'How the Studio library and image editor behave. Open the Studio from Media › Library.' );
		self::settings( self::o() );
		CE::foot();
	}

	static function settings( $o ) {
		CE::form_start( 'media', 'settings' );
		CE::card_open( 'Library' );
		CE::row( 'Studio library', CE::sw( 'library', $o['library'], 'Use the Studio media library' ), 'A fast grid with search, filters, drag-and-drop uploads, inline editing of titles and alt text, and bulk actions.' );
		CE::row( 'Open by default', CE::sw( 'replace', $o['replace'], 'Media › Library opens the Studio' ), 'The classic library is always one click away.' );
		CE::row( 'Media picker', CE::sw( 'modal', $o['modal'], 'Use the Studio look when choosing media in posts, pages and blocks' ), 'Featured images, Add Media and the Image, Gallery and Cover blocks open a compact Media Studio with a thumbnail size slider. Everything you pick works exactly as before.' );
		CE::row( 'Items per load', CE::in( 'per_page', $o['per_page'], 'number', 'min="20" max="100" step="10"' ) );
		CE::card_close();
		CE::card_open( 'Image editor', 'Crop, straighten, rotate, flip, adjust light and color, apply looks, resize and export, all in the browser.' );
		CE::row( 'Image editor', CE::sw( 'editor', $o['editor'], 'Turn on the Studio image editor' ) );
		CE::row( 'Shortcuts', CE::sw( 'links', $o['links'], 'Add "Edit in Studio" to the classic library and the attachment details window' ) );
		CE::row( 'When saving', CE::sel( 'save_mode', $o['save_mode'], [ 'copy' => 'Save as a new image (keep the original untouched)', 'replace' => 'Replace the image (the original can be restored)' ] ), 'You can choose each time in the editor; this is the default.' );
		CE::row( 'JPEG and WebP quality', CE::in( 'quality', $o['quality'], 'number', 'min="40" max="100"' ) );
		CE::card_close();
		CE::form_end();
	}

	static function save( $d, $tab ) {
		$o = self::o();
		foreach ( [ 'library', 'replace', 'modal', 'editor', 'links' ] as $k ) {
			$o[ $k ] = CE::b( $d[ $k ] ?? 0 );
		}
		$o['save_mode'] = 'replace' === ( $d['save_mode'] ?? '' ) ? 'replace' : 'copy';
		$o['quality']   = max( 40, min( 100, (int) ( $d['quality'] ?? 88 ) ) );
		$o['per_page']  = max( 20, min( 100, (int) ( $d['per_page'] ?? 60 ) ) );
		update_option( 'ce_media', $o );
		return 'saved';
	}
}
