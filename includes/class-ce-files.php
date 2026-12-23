<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Private storage for files people attach to forms.
 *
 * Where files go, in order of preference:
 *  1. CE_FORMS_UPLOAD_DIR, if defined in wp-config.php (an absolute path, ideally outside the web root).
 *  2. A folder next to the WordPress folder, when that is outside the web server's document root and writable.
 *  3. A folder with a random name inside wp-content/uploads, with deny rules for Apache (.htaccess) and IIS
 *     (web.config). Nginx ignores those files: add the rule shown in Forms › Entry settings.
 * The choice is made once and remembered, so files never move between requests.
 *
 * Files are stored under random names with no executable extension, encrypted with a random key of their own
 * (CE_Vault::seal_file). The key, original name, type and size are kept only in the entry, which is itself sealed. Files are only ever read back through CE_Forms::download(), which checks the visitor
 * is logged in and allowed to read form entries, on every request.
 */
final class CE_Files {

	/** key => [ label, ext regex for wp_check_filetype, mime ] — the only types a form can accept. */
	const TYPES = [
		'jpg'  => [ 'JPEG image', 'jpg|jpeg|jpe', 'image/jpeg' ],
		'png'  => [ 'PNG image', 'png', 'image/png' ],
		'gif'  => [ 'GIF image', 'gif', 'image/gif' ],
		'webp' => [ 'WebP image', 'webp', 'image/webp' ],
		'pdf'  => [ 'PDF', 'pdf', 'application/pdf' ],
		'txt'  => [ 'Plain text', 'txt', 'text/plain' ],
		'doc'  => [ 'Word 97–2003 (.doc)', 'doc', 'application/msword' ],
		'docx' => [ 'Word (.docx)', 'docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' ],
		'zip'  => [ 'ZIP archive', 'zip', 'application/zip' ],
	];

	/** 1.8.2 accepted all of these except WebP. ZIP is now off unless switched on (archives hide their contents from scanners). */
	const DEFAULT_TYPES = [ 'jpg', 'png', 'gif', 'pdf', 'txt', 'doc', 'docx' ];

	const USAGE_KEY = 'usage:forms_bytes';

	static function settings() {
		$o = CE_Forms::opts();
		$types = array_values( array_intersect( (array) $o['file_types'], array_keys( self::TYPES ) ) );
		return [
			'types'       => $types,
			'max_file'    => max( 1, (int) $o['max_file_mb'] ) * MB_IN_BYTES,
			'max_request' => max( 1, (int) $o['max_request_mb'] ) * MB_IN_BYTES,
			'quota'       => max( 0, (int) $o['quota_mb'] ) * MB_IN_BYTES,
			'ip_hour'     => max( 0, (int) $o['upload_ip_mb'] ) * MB_IN_BYTES,
		];
	}

	/** ext regex => mime, for wp_check_filetype_and_ext(). */
	static function mimes( $types = null ) {
		$out = [];
		foreach ( null === $types ? self::settings()['types'] : $types as $k ) {
			if ( isset( self::TYPES[ $k ] ) ) {
				$out[ self::TYPES[ $k ][1] ] = self::TYPES[ $k ][2];
			}
		}
		return $out;
	}

	static function accept_attr() {
		$ext = [];
		foreach ( self::settings()['types'] as $k ) {
			foreach ( explode( '|', self::TYPES[ $k ][1] ) as $e ) {
				$ext[] = '.' . $e;
			}
		}
		return implode( ',', $ext );
	}

	/* ---------------------------------------------------------------- where */

	/** @return array [ dir => absolute path with trailing slash, mode => constant|outside|uploads ] or WP_Error */
	static function root() {
		if ( defined( 'CE_FORMS_UPLOAD_DIR' ) && CE_FORMS_UPLOAD_DIR ) {
			$dir = trailingslashit( wp_normalize_path( (string) CE_FORMS_UPLOAD_DIR ) );
			if ( ! path_is_absolute( $dir ) ) {
				return new WP_Error( 'ce_files_dir', 'CE_FORMS_UPLOAD_DIR must be an absolute path.' );
			}
			$r = self::prepare( $dir, 'constant' );
			if ( ! is_wp_error( $r ) ) {
				self::remember_root( $r['dir'] );
			}
			return $r;
		}
		$saved = get_option( 'ce_forms_store' );
		if ( is_array( $saved ) && ! empty( $saved['dir'] ) ) {
			$dir = is_dir( $saved['dir'] ) ? $saved['dir'] : self::relocated( $saved['dir'] ); // the site may have moved servers
			$r   = self::prepare( $dir ?: $saved['dir'], $saved['mode'] ?? 'uploads' );
			if ( ! is_wp_error( $r ) ) {
				if ( $r['dir'] !== $saved['dir'] ) {
					update_option( 'ce_forms_store', $r, false );
					self::remember_root( $r['dir'] );
				}
				return $r;
			}
			// That place can't be used here: pick a new one below.
		}
		$pick = self::choose();
		if ( is_wp_error( $pick ) ) {
			return $pick;
		}
		$r = self::prepare( $pick['dir'], $pick['mode'] );
		if ( ! is_wp_error( $r ) ) {
			update_option( 'ce_forms_store', $r, false );
			self::remember_root( $r['dir'] );
		}
		return $r;
	}

	/** Pick a location the first time one is needed. */
	static function choose() {
		$suffix = get_current_blog_id() . '-' . substr( hash( 'sha256', ABSPATH . wp_salt( 'auth' ) ), 0, 12 ); // one folder per site on multisite
		$parent = dirname( untrailingslashit( wp_normalize_path( ABSPATH ) ) );
		$out    = trailingslashit( $parent ) . 'ce-form-uploads-' . $suffix . '/';
		if ( apply_filters( 'ce_forms_store_outside_webroot', true ) && self::outside_docroot( $parent ) && self::open_basedir_allows( $parent ) && ( is_dir( $out ) || wp_is_writable( $parent ) ) ) {
			return [ 'dir' => $out, 'mode' => 'outside' ];
		}
		$up = wp_upload_dir( null, false );
		if ( ! empty( $up['error'] ) ) {
			return new WP_Error( 'ce_files_dir', $up['error'] );
		}
		return [ 'dir' => trailingslashit( wp_normalize_path( $up['basedir'] ) ) . 'ce-private-' . bin2hex( random_bytes( 12 ) ) . '/', 'mode' => 'uploads' ];
	}

	/** True only when we can tell the folder is not under the document root. Unknown counts as inside. */
	static function outside_docroot( $path ) {
		$doc = isset( $_SERVER['DOCUMENT_ROOT'] ) ? realpath( (string) $_SERVER['DOCUMENT_ROOT'] ) : false; // phpcs:ignore
		$p   = realpath( $path );
		if ( ! $doc || ! $p ) {
			return false;
		}
		$doc = trailingslashit( wp_normalize_path( $doc ) );
		$p   = trailingslashit( wp_normalize_path( $p ) );
		return 0 !== strpos( $p, $doc ); // the folder is not the document root or anything beneath it
	}

	static function open_basedir_allows( $path ) {
		$ob = (string) ini_get( 'open_basedir' );
		if ( '' === $ob ) {
			return true;
		}
		$path = trailingslashit( wp_normalize_path( $path ) );
		foreach ( explode( PATH_SEPARATOR, $ob ) as $base ) {
			$base = trailingslashit( wp_normalize_path( $base ) );
			if ( '/' !== $base && 0 === strpos( $path, $base ) ) {
				return true;
			}
		}
		return false;
	}

	static function prepare( $dir, $mode ) {
		$dir = trailingslashit( wp_normalize_path( $dir ) );
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'ce_files_dir', 'The private folder for form uploads could not be created.' );
		}
		self::protect( $dir );
		if ( ! wp_is_writable( $dir ) ) {
			return new WP_Error( 'ce_files_dir', 'The private folder for form uploads is not writable.' );
		}
		return [ 'dir' => $dir, 'mode' => $mode ];
	}

	/** Deny-all rules, written into every storage folder as defense in depth (they are harmless outside the web root). */
	static function protect( $dir ) {
		$files = [
			'.htaccess'  => "# Core Essentials: private form uploads. Never served directly.\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\nOptions -Indexes\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization><security><requestFiltering><hiddenSegments><add segment=\".\" /></hiddenSegments></requestFiltering></security></system.webServer></configuration>\n",
			'index.php'  => "<?php\nhttp_response_code( 404 );\n",
		];
		foreach ( $files as $name => $body ) {
			if ( ! file_exists( $dir . $name ) ) {
				@file_put_contents( $dir . $name, $body ); // phpcs:ignore
			}
		}
	}

	/** Every folder that has ever held files, so deletes can be checked against it even after a move. */
	static function remember_root( $dir ) {
		$roots = (array) get_option( 'ce_forms_roots', [] );
		if ( ! in_array( $dir, $roots, true ) ) {
			$roots[] = $dir;
			update_option( 'ce_forms_roots', array_values( $roots ), false );
		}
	}

	static function known_roots() {
		// Never calls root(): looking up where files are must not create a folder (for example while uninstalling).
		$roots = (array) get_option( 'ce_forms_roots', [] );
		$saved = get_option( 'ce_forms_store' );
		if ( is_array( $saved ) && ! empty( $saved['dir'] ) ) {
			$roots[] = $saved['dir'];
		}
		if ( defined( 'CE_FORMS_UPLOAD_DIR' ) && CE_FORMS_UPLOAD_DIR ) {
			$roots[] = trailingslashit( wp_normalize_path( (string) CE_FORMS_UPLOAD_DIR ) );
		}
		return array_values( array_unique( array_filter( array_map( 'strval', $roots ) ) ) );
	}

	/** Where one of our folders is now, after the site moved to another server or path: same name, same kind of place. '' if nowhere. */
	private static function relocated( $dir ) {
		$name = basename( untrailingslashit( wp_normalize_path( (string) $dir ) ) );
		if ( ! preg_match( '/^(ce-private-[a-f0-9]+|ce-form-uploads-[0-9]+-[a-f0-9]+)$/', $name ) ) {
			return '';
		}
		$up = wp_upload_dir( null, false );
		foreach ( [ $up['basedir'], dirname( untrailingslashit( wp_normalize_path( ABSPATH ) ) ) ] as $base ) {
			$try = trailingslashit( wp_normalize_path( $base ) ) . $name . '/';
			if ( trailingslashit( wp_normalize_path( (string) $dir ) ) !== $try && @is_dir( $try ) ) { // phpcs:ignore -- open_basedir can refuse the look
				return $try;
			}
		}
		return '';
	}

	/** The real path of $path if it is a file inside one of our storage folders, otherwise false. */
	static function contained( $path ) {
		$real = realpath( (string) $path );
		if ( ! $real || ! is_file( $real ) ) {
			// Entries keep the full path. After a move the same file sits under the folder's new place.
			$norm = wp_normalize_path( (string) $path );
			foreach ( self::known_roots() as $root ) {
				$now = 0 === strpos( $norm, trailingslashit( $root ) ) ? self::relocated( $root ) : '';
				$try = $now ? realpath( $now . substr( $norm, strlen( trailingslashit( $root ) ) ) ) : false;
				if ( $try && is_file( $try ) && 0 === strpos( wp_normalize_path( $try ), trailingslashit( wp_normalize_path( (string) realpath( $now ) ) ) ) ) {
					return wp_normalize_path( $try );
				}
			}
			return false;
		}
		$real = wp_normalize_path( $real );
		foreach ( self::known_roots() as $root ) {
			$rr = realpath( $root );
			if ( $rr && 0 === strpos( $real, trailingslashit( wp_normalize_path( $rr ) ) ) ) {
				return $real;
			}
		}
		return false;
	}

	/* ---------------------------------------------------------- validation */

	/**
	 * Check one uploaded file without moving it. $f is one $_FILES entry (name, tmp_name, size, error).
	 * @return array|WP_Error [ name, ext, mime, size, tmp ]
	 */
	static function validate( $f, $settings = null ) {
		$s   = $settings ?: self::settings();
		$err = (int) ( $f['error'] ?? UPLOAD_ERR_NO_FILE );
		if ( UPLOAD_ERR_INI_SIZE === $err || UPLOAD_ERR_FORM_SIZE === $err ) {
			return new WP_Error( 'size', 'File is larger than ' . size_format( $s['max_file'] ) . '.' );
		}
		if ( UPLOAD_ERR_OK !== $err ) {
			return new WP_Error( 'upload', 'The file did not upload completely. Please try again.' );
		}
		$tmp = (string) ( $f['tmp_name'] ?? '' );
		if ( '' === $tmp || ! apply_filters( 'ce_forms_is_uploaded_file', is_uploaded_file( $tmp ), $tmp ) ) {
			return new WP_Error( 'upload', 'The file did not upload completely. Please try again.' );
		}
		$size = (int) filesize( $tmp ); // the real size on disk, not what the browser said
		if ( $size <= 0 ) {
			return new WP_Error( 'empty', 'The file is empty.' );
		}
		if ( $size > $s['max_file'] ) {
			return new WP_Error( 'size', 'File is larger than ' . size_format( $s['max_file'] ) . '.' );
		}
		$name = sanitize_file_name( wp_basename( (string) ( $f['name'] ?? 'file' ) ) );
		if ( ! $s['types'] ) {
			return new WP_Error( 'type', 'This form does not accept files.' );
		}
		// The browser's Content-Type is ignored. WordPress checks the extension and, where it can, the bytes.
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$chk = wp_check_filetype_and_ext( $tmp, $name, self::mimes( $s['types'] ) );
		if ( empty( $chk['ext'] ) || empty( $chk['type'] ) ) {
			return new WP_Error( 'type', 'That file type is not allowed.' );
		}
		if ( 0 === strpos( $chk['type'], 'image/' ) && ! @getimagesize( $tmp ) ) { // phpcs:ignore
			return new WP_Error( 'type', 'That file type is not allowed.' );
		}
		if ( ! empty( $chk['proper_filename'] ) ) {
			$name = $chk['proper_filename'];
		}
		return [ 'name' => $name, 'ext' => $chk['ext'], 'mime' => $chk['type'], 'size' => $size, 'tmp' => $tmp ];
	}

	/**
	 * Optional malware scanning. Return null when no scanner is configured (the default), true when the file is
	 * clean, or false / a WP_Error to refuse it. Example: add_filter( 'ce_forms_scan_file', 'my_clamav_scan', 10, 2 ).
	 * @return array [ status => none|clean|infected, error => string ]
	 */
	static function scan( $path, $meta ) {
		$r = apply_filters( 'ce_forms_scan_file', null, $path, $meta );
		if ( null === $r ) {
			return [ 'status' => 'none', 'error' => '' ];
		}
		if ( true === $r ) {
			return [ 'status' => 'clean', 'error' => '' ];
		}
		return [ 'status' => 'infected', 'error' => is_wp_error( $r ) ? $r->get_error_message() : 'The file did not pass the security scan.' ];
	}

	static function scanner_configured() {
		return has_filter( 'ce_forms_scan_file' );
	}

	/* ------------------------------------------------------------- storage */

	/**
	 * Move a validated upload into private storage.
	 * @return array|WP_Error The record kept with the entry.
	 */
	static function store( $v, $scan = null ) {
		$root = self::root();
		if ( is_wp_error( $root ) ) {
			return $root;
		}
		$shard = bin2hex( random_bytes( 1 ) );
		$dir   = $root['dir'] . $shard . '/';
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'store', 'The file could not be saved.' );
		}
		self::protect( $dir );
		$dest  = $dir . bin2hex( random_bytes( 16 ) ) . '.upload';
		$moved = is_uploaded_file( $v['tmp'] )
			? @move_uploaded_file( $v['tmp'], $dest ) // phpcs:ignore
			: @rename( $v['tmp'], $dest ); // phpcs:ignore -- the legacy migration moves files that are already on disk
		if ( ! $moved ) {
			return new WP_Error( 'store', 'The file could not be saved.' );
		}
		@chmod( $dest, 0640 ); // phpcs:ignore
		$rec = [
			'name'    => (string) $v['name'],
			'path'    => $dest,
			'size'    => (int) $v['size'],
			'mime'    => (string) $v['mime'],
			'ext'     => (string) $v['ext'],
			'sha256'  => hash_file( 'sha256', $dest ), // of the original, before encryption
			'scan'    => $scan ? $scan['status'] : 'none',
			'created' => time(),
		];
		if ( CE_Vault::on() ) {
			$e = CE_Vault::seal_file( $dest );
			if ( is_wp_error( $e ) ) {
				@unlink( $dest ); // phpcs:ignore -- never keep a readable copy when encryption was expected
				return new WP_Error( 'store', 'The file could not be saved.' );
			}
			$rec += $e;
		}
		CE_Throttle::add( self::USAGE_KEY, (int) $v['size'] );
		return $rec;
	}

	/** Delete one stored file, only if it really lives in one of our folders. */
	static function delete( $rec ) {
		if ( ! is_array( $rec ) || empty( $rec['path'] ) ) {
			return false;
		}
		$real = self::contained( $rec['path'] );
		if ( ! $real ) {
			return false;
		}
		$size = isset( $rec['size'] ) ? (int) $rec['size'] : (int) filesize( $real );
		if ( @unlink( $real ) ) { // phpcs:ignore
			CE_Throttle::add( self::USAGE_KEY, -$size );
			return true;
		}
		return false;
	}

	/** Delete every file recorded on these entry rows (objects with a ->files JSON column). */
	static function delete_for_rows( $rows ) {
		$n = 0;
		foreach ( (array) $rows as $r ) {
			$files = json_decode( (string) CE_Vault::open( $r->files ?? '', 'entry.files' ), true );
			foreach ( is_array( $files ) ? $files : [] as $rec ) {
				$n += self::delete( $rec ) ? 1 : 0;
			}
		}
		return $n;
	}

	static function usage() {
		return CE_Throttle::get( self::USAGE_KEY );
	}

	/** Stream a stored file as a download. Never inline, never sniffed, never cached. */
	static function serve( $rec ) {
		$real = self::contained( $rec['path'] ?? '' );
		if ( ! $real ) {
			wp_die( 'This file is no longer available.', 'Not found', [ 'response' => 404 ] );
		}
		$name = (string) ( $rec['name'] ?? 'file' );
		$safe = preg_replace( '/[^A-Za-z0-9._-]/', '_', $name );
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . $safe . '"; filename*=UTF-8\'\'' . rawurlencode( $name ) );
		header( 'Content-Length: ' . ( empty( $rec['k'] ) ? filesize( $real ) : (int) $rec['size'] ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( "Content-Security-Policy: default-src 'none'; sandbox" );
		header( 'Referrer-Policy: no-referrer' );
		if ( empty( $rec['k'] ) ) {
			readfile( $real ); // phpcs:ignore -- stored before 1.13, until the background job encrypts it
		} elseif ( ! CE_Vault::stream_file( $real, $rec ) && ! headers_sent() ) {
			foreach ( [ 'Content-Disposition', 'Content-Length', 'Content-Type' ] as $h ) {
				header_remove( $h );
			}
			wp_die( 'This file could not be decrypted.', 'Unreadable', [ 'response' => 500 ] );
		}
		exit;
	}

	/* -------------------------------------------------------------- legacy */

	/** Where 1.8.2 and earlier put form uploads: publicly readable, under their original names. */
	static function legacy_dir() {
		$up = wp_upload_dir( null, false );
		return [ 'dir' => trailingslashit( wp_normalize_path( $up['basedir'] ) ) . 'cooper-forms/', 'url' => trailingslashit( $up['baseurl'] ) . 'cooper-forms/' ];
	}

	/** Files still sitting in the old public folder (the protection files we write are not counted). */
	static function legacy_files() {
		$d = self::legacy_dir()['dir'];
		if ( ! is_dir( $d ) ) {
			return [];
		}
		$out = [];
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $d, FilesystemIterator::SKIP_DOTS ) ) as $f ) {
			if ( $f->isFile() && ! in_array( $f->getFilename(), [ '.htaccess', 'index.php', 'web.config' ], true ) ) {
				$out[] = wp_normalize_path( $f->getPathname() );
			}
		}
		return $out;
	}

	/**
	 * After migration: old links lead to the permission-checked download (Apache), and nothing in the folder can be
	 * fetched directly. Nginx needs the equivalent rule in its server block.
	 */
	static function protect_legacy() {
		$d = self::legacy_dir()['dir'];
		if ( ! is_dir( $d ) ) {
			return;
		}
		$target = wp_parse_url( admin_url( 'admin-post.php' ), PHP_URL_PATH );
		$rules  = "# Core Essentials: form uploads moved to private storage. Old links go through a permission check.\n"
			. "<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteCond %{REQUEST_FILENAME} !-d\nRewriteRule ^(.+)$ " . $target . "?action=ce_entry_legacy&f=$1 [R=302,L]\n</IfModule>\n"
			. "<IfModule !mod_rewrite.c>\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n</IfModule>\nOptions -Indexes\n";
		@file_put_contents( $d . '.htaccess', $rules ); // phpcs:ignore
		if ( ! file_exists( $d . 'index.php' ) ) {
			@file_put_contents( $d . 'index.php', "<?php\nhttp_response_code( 404 );\n" ); // phpcs:ignore
		}
	}

	/** Move a file from the legacy folder into private storage. */
	static function adopt_legacy( $path, $name ) {
		$legacy = realpath( self::legacy_dir()['dir'] );
		$real   = realpath( $path );
		if ( ! $legacy || ! $real || 0 !== strpos( wp_normalize_path( $real ), trailingslashit( wp_normalize_path( $legacy ) ) ) || ! is_file( $real ) ) {
			return new WP_Error( 'missing', 'File not found in the old uploads folder.' );
		}
		$ft = wp_check_filetype( $real );
		$v  = [ 'name' => $name, 'ext' => (string) $ft['ext'], 'mime' => (string) $ft['type'], 'size' => (int) filesize( $real ), 'tmp' => $real ];
		$rec = self::store( $v );
		if ( ! is_wp_error( $rec ) ) {
			$rec['legacy'] = wp_basename( $real );
			$rec['scan']   = 'none';
		}
		return $rec;
	}

	/** Remove every storage folder (uninstall with "Delete all data" on). */
	static function remove_all() {
		foreach ( self::known_roots() as $root ) {
			$root = trailingslashit( wp_normalize_path( $root ) );
			// Only folders we created: their names are ours, and they hold our deny file.
			if ( ! is_dir( $root ) || ! file_exists( $root . '.htaccess' ) || false === strpos( (string) file_get_contents( $root . '.htaccess' ), 'Core Essentials: private form uploads' ) ) { // phpcs:ignore
				continue;
			}
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
			foreach ( $it as $f ) {
				$f->isDir() && ! $f->isLink() ? @rmdir( $f->getPathname() ) : @unlink( $f->getPathname() ); // phpcs:ignore
			}
			if ( defined( 'CE_FORMS_UPLOAD_DIR' ) && trailingslashit( wp_normalize_path( CE_FORMS_UPLOAD_DIR ) ) === $root ) {
				continue; // the owner's own folder: empty it, keep it
			}
			@rmdir( $root ); // phpcs:ignore
		}
	}
}
