<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Content restrictions ("Who can view this"), enforced in one place for every way WordPress delivers a post.
 *
 * The rule lives in the _ce_access post meta: [ mode => logged_in|roles, roles => [ slugs ] ]. Anyone who can
 * edit the post can always view it. Attachments and revisions follow the post they belong to, but only where
 * WordPress itself renders them (attachment pages, REST, search, feeds). The files under wp-content/uploads are
 * served directly by the web server and are NOT protected by a restriction on their parent post.
 *
 * Enforced on: the_content (single views, archives, feeds, REST, block themes), excerpts (manual and automatic,
 * including RSS descriptions and oEmbed cards), comments and comment feeds, search results (restricted items are
 * left out for people who may not view them, so search cannot be used to probe their text), REST post and media
 * responses, oEmbed thumbnails, feed enclosures, SEO descriptions and share images, and both sitemaps.
 * Responses that involve a restricted item send Cache-Control: private, no-store and are never page-cached.
 *
 * This runs whether or not the User Permissions module is switched on, so switching the module off can never
 * publish members-only content by accident.
 */
final class CE_Access {

	const META = '_ce_access';

	/** True once this response has involved a restricted item, for any visitor. The page cache checks it. */
	static $touched = false;

	/** True once something was withheld from this visitor. */
	static $denied = false;

	static $memo = [];

	static function init() {
		// Early, so restricted blocks and shortcodes are never rendered for the wrong person; late, as the final word.
		add_filter( 'the_content', [ __CLASS__, 'filter_content' ], 1 );
		add_filter( 'the_content', [ __CLASS__, 'filter_content' ], PHP_INT_MAX );
		add_filter( 'get_the_excerpt', [ __CLASS__, 'filter_excerpt' ], 1, 2 );
		add_filter( 'get_the_excerpt', [ __CLASS__, 'filter_excerpt' ], PHP_INT_MAX, 2 );
		add_filter( 'wp_get_attachment_caption', [ __CLASS__, 'filter_caption' ], PHP_INT_MAX, 2 );
		add_filter( 'rss_enclosure', [ __CLASS__, 'filter_enclosure' ], PHP_INT_MAX );
		add_filter( 'atom_enclosure', [ __CLASS__, 'filter_enclosure' ], PHP_INT_MAX );

		// Comments belong to their post.
		add_filter( 'comments_array', [ __CLASS__, 'filter_comments_array' ], PHP_INT_MAX, 2 );
		add_filter( 'the_comments', [ __CLASS__, 'filter_comment_query' ], PHP_INT_MAX );
		add_filter( 'get_comment_text', [ __CLASS__, 'filter_comment_text' ], PHP_INT_MAX, 2 );
		add_filter( 'comment_text', [ __CLASS__, 'filter_comment_text' ], PHP_INT_MAX, 2 );
		add_filter( 'get_comment_excerpt', [ __CLASS__, 'filter_comment_excerpt' ], PHP_INT_MAX, 3 );
		add_filter( 'comments_open', [ __CLASS__, 'filter_open' ], PHP_INT_MAX, 2 );
		add_filter( 'pings_open', [ __CLASS__, 'filter_open' ], PHP_INT_MAX, 2 );

		// Search (front end, REST search and ?search=, admin-ajax link search): leave out what this person may not view.
		add_filter( 'posts_where', [ __CLASS__, 'filter_search_where' ], 10, 2 );

		// REST: every post type shown in the API, media included.
		add_action( 'rest_api_init', [ __CLASS__, 'rest_hooks' ], 99 );
		add_filter( 'rest_post_dispatch', [ __CLASS__, 'rest_headers' ], 10, 3 );

		// oEmbed: the card shows the gated excerpt; drop the featured image.
		add_filter( 'oembed_response_data', [ __CLASS__, 'filter_oembed' ], PHP_INT_MAX, 2 );
		add_filter( 'embed_thumbnail_id', [ __CLASS__, 'filter_embed_thumb' ], PHP_INT_MAX );

		// WordPress's own sitemap (Core Essentials' sitemap filters itself).
		add_filter( 'wp_sitemaps_posts_query_args', [ __CLASS__, 'filter_sitemap_args' ] );

		// Tell browsers and shared caches not to keep responses that involve restricted items.
		add_action( 'template_redirect', [ __CLASS__, 'front_headers' ], 1 );

		// Invalidate memoised lists and cached pages when a restriction changes.
		foreach ( [ 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ] as $h ) {
			add_action( $h, [ __CLASS__, 'meta_changed' ], 10, 3 );
		}
		foreach ( [ 'set_user_role', 'add_user_role', 'remove_user_role' ] as $h ) {
			add_action( $h, [ __CLASS__, 'reset_memo' ] );
		}
	}

	/* ------------------------------------------------------------- the rule */

	/** The post whose rule applies: attachments and revisions follow their parent. */
	static function source( $post ) {
		$post = get_post( $post );
		if ( ! $post ) {
			return null;
		}
		if ( in_array( $post->post_type, [ 'attachment', 'revision' ], true ) && $post->post_parent ) {
			$parent = get_post( $post->post_parent );
			if ( $parent ) {
				return $parent;
			}
		}
		return $post;
	}

	/** @return array|null [ mode, roles ] or null when everyone may view. */
	static function rule( $post ) {
		$src = self::source( $post );
		if ( ! $src ) {
			return null;
		}
		$a    = get_post_meta( $src->ID, self::META, true );
		$rule = ( is_array( $a ) && in_array( $a['mode'] ?? '', [ 'logged_in', 'roles' ], true ) )
			? [ 'mode' => $a['mode'], 'roles' => array_values( array_map( 'strval', (array) ( $a['roles'] ?? [] ) ) ) ]
			: null;
		/**
		 * The restriction for a post, or null for none. $post is the item asked about; the rule comes from $src.
		 */
		return apply_filters( 'ce_access_rule', $rule, $post, $src );
	}

	static function is_restricted( $post ) {
		return null !== self::rule( $post );
	}

	/** May this user (default: the current one) view the post? */
	static function can_view( $post, $user = null ) {
		$post = get_post( $post );
		if ( ! $post ) {
			return true;
		}
		$user = null === $user ? wp_get_current_user() : ( $user instanceof WP_User ? $user : get_userdata( (int) $user ) );
		$uid  = ( $user && $user->exists() ) ? (int) $user->ID : 0;
		$k    = $post->ID . ':' . $uid;
		if ( isset( self::$memo[ $k ] ) ) {
			return self::$memo[ $k ];
		}
		$rule = self::rule( $post );
		if ( null === $rule ) {
			$ok = true;
		} else {
			self::$touched = true;
			$src = self::source( $post );
			if ( $uid && user_can( $user, 'edit_post', $src->ID ) ) {
				$ok = true; // authors of the post, editors, administrators
			} elseif ( ! $uid ) {
				$ok = false;
			} elseif ( 'logged_in' === $rule['mode'] ) {
				$ok = true;
			} else {
				$ok = (bool) array_intersect( (array) $user->roles, $rule['roles'] );
			}
		}
		$ok = (bool) apply_filters( 'ce_access_can_view', $ok, $post, $user, $rule );
		return self::$memo[ $k ] = $ok;
	}

	/** The current post and whether it must be withheld from the current visitor. */
	static function denied_post( $post = null ) {
		$post = get_post( $post );
		if ( ! $post || self::can_view( $post ) ) {
			return null;
		}
		self::$denied = true;
		return $post;
	}

	static function message_text() {
		$o = get_option( 'ce_perms', [] );
		$m = is_array( $o ) && ! empty( $o['restrict_msg'] ) ? $o['restrict_msg'] : 'This content is for members only. Please log in to continue.';
		return (string) apply_filters( 'ce_access_message_text', $m );
	}

	static function message_html( $post ) {
		CE::inline_css( 'ce-restricted', '.ce-restricted{border:1px solid rgba(128,128,128,.35);border-radius:10px;padding:18px 20px;margin:1em 0}' );
		$msg = '<div class="ce-restricted"><p>' . esc_html( self::message_text() ) . '</p>';
		if ( ! is_user_logged_in() ) {
			$msg .= '<p><a href="' . esc_url( wp_login_url( get_permalink( $post ) ) ) . '">Log in</a></p>';
		}
		return apply_filters( 'ce_access_message_html', $msg . '</div>', $post );
	}

	/* ------------------------------------------------------------- content */

	static function filter_content( $content ) {
		$p = self::denied_post();
		return $p ? self::message_html( $p ) : $content;
	}

	static function filter_excerpt( $excerpt, $post = null ) {
		$p = self::denied_post( $post );
		return $p ? self::message_text() : $excerpt;
	}

	static function filter_caption( $caption, $id ) {
		return self::denied_post( $id ) ? '' : $caption;
	}

	static function filter_enclosure( $tag ) {
		return self::denied_post() ? '' : $tag;
	}

	/* ------------------------------------------------------------ comments */

	static function filter_comments_array( $comments, $post_id ) {
		return self::denied_post( $post_id ) ? [] : $comments;
	}

	static function filter_comment_query( $comments ) {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return $comments; // the Comments screen applies WordPress's own moderation capabilities
		}
		if ( ! is_array( $comments ) ) {
			return $comments;
		}
		return array_values( array_filter( $comments, function ( $c ) {
			$pid = is_object( $c ) ? (int) $c->comment_post_ID : ( is_numeric( $c ) && ( $cc = get_comment( $c ) ) ? (int) $cc->comment_post_ID : 0 ); // phpcs:ignore
			return ! $pid || ! self::denied_post( $pid );
		} ) );
	}

	static function filter_comment_text( $text, $comment = null ) {
		$c = $comment ? get_comment( $comment ) : get_comment();
		return ( $c && self::denied_post( (int) $c->comment_post_ID ) ) ? '' : $text;
	}

	static function filter_comment_excerpt( $excerpt, $id = 0, $comment = null ) {
		$c = $comment ?: get_comment( $id );
		return ( $c && self::denied_post( (int) $c->comment_post_ID ) ) ? '' : $excerpt;
	}

	static function filter_open( $open, $post_id ) {
		return ( $open && self::denied_post( $post_id ) ) ? false : $open;
	}

	/* -------------------------------------------------------------- search */

	/** Every restricted post id. Memoised in the object cache; cleared when any restriction changes. */
	static function restricted_ids() {
		$ids = wp_cache_get( 'restricted_ids', 'ce_access' );
		if ( false === $ids ) {
			global $wpdb;
			$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", self::META ) ) ); // phpcs:ignore
			wp_cache_set( 'restricted_ids', $ids, 'ce_access', HOUR_IN_SECONDS );
		}
		return $ids;
	}

	/** Restricted ids this visitor may not view. */
	static function denied_ids() {
		$out = [];
		foreach ( self::restricted_ids() as $id ) {
			if ( ! self::can_view( $id ) ) {
				$out[] = (int) $id;
			}
		}
		return $out;
	}

	static function filter_search_where( $where, $q ) {
		$hide = '' !== (string) $q->get( 's' );
		/** Return true to also leave restricted items out of archives and feeds (they show a members-only notice by default). */
		if ( ! $hide && ! is_admin() && apply_filters( 'ce_access_hide_from_lists', false, $q ) && ! $q->is_singular() ) {
			$hide = true;
		}
		if ( ! $hide ) {
			return $where;
		}
		$ids = self::denied_ids();
		if ( ! $ids ) {
			return $where;
		}
		global $wpdb;
		$in = implode( ',', array_map( 'intval', $ids ) );
		return $where . " AND {$wpdb->posts}.ID NOT IN ($in) AND NOT ({$wpdb->posts}.post_type IN ('attachment','revision') AND {$wpdb->posts}.post_parent IN ($in))";
	}

	/* ---------------------------------------------------------------- REST */

	static function rest_hooks() {
		foreach ( get_post_types( [ 'show_in_rest' => true ] ) as $pt ) {
			add_filter( "rest_prepare_{$pt}", [ __CLASS__, 'rest_prepare' ], PHP_INT_MAX, 2 );
		}
	}

	static function rest_prepare( $response, $post ) {
		if ( ! ( $response instanceof WP_REST_Response ) || ! self::denied_post( $post ) ) {
			return $response;
		}
		$d   = $response->get_data();
		$msg = self::message_text();
		if ( isset( $d['content'] ) && is_array( $d['content'] ) ) {
			$d['content']['rendered']  = self::message_html( $post );
			$d['content']['protected'] = true;
			unset( $d['content']['raw'], $d['content']['block_version'] );
		}
		if ( isset( $d['excerpt'] ) && is_array( $d['excerpt'] ) ) {
			$d['excerpt']['rendered']  = '<p>' . esc_html( $msg ) . '</p>';
			$d['excerpt']['protected'] = true;
			unset( $d['excerpt']['raw'] );
		}
		// Media: caption, description and alt text belong to the restricted post. The file URL itself stays public.
		if ( isset( $d['caption'] ) && is_array( $d['caption'] ) ) {
			$d['caption'] = [ 'rendered' => '' ];
		}
		if ( isset( $d['description'] ) && is_array( $d['description'] ) ) {
			$d['description'] = [ 'rendered' => '<p>' . esc_html( $msg ) . '</p>' ];
		}
		if ( isset( $d['alt_text'] ) ) {
			$d['alt_text'] = '';
		}
		if ( isset( $d['meta'] ) ) {
			$d['meta'] = new stdClass();
		}
		if ( isset( $d['featured_media'] ) ) {
			$d['featured_media'] = 0;
		}
		$response->set_data( $d );
		$response->remove_link( 'https://api.w.org/featuredmedia' );
		return $response;
	}

	static function rest_headers( $response, $server, $request ) {
		if ( self::$touched && $response instanceof WP_REST_Response ) {
			$response->header( 'Cache-Control', 'private, no-store, max-age=0' );
			$response->header( 'Vary', 'Cookie, Authorization' );
		}
		return $response;
	}

	/* ------------------------------------------------------------- oEmbed */

	static function filter_oembed( $data, $post ) {
		if ( self::denied_post( $post ) ) {
			unset( $data['thumbnail_url'], $data['thumbnail_width'], $data['thumbnail_height'] );
		}
		return $data;
	}

	static function filter_embed_thumb( $id ) {
		return self::denied_post() ? false : $id;
	}

	/* ------------------------------------------------------------ sitemaps */

	static function exclude_meta_query() {
		return [ 'key' => self::META, 'compare' => 'NOT EXISTS' ];
	}

	static function filter_sitemap_args( $args ) {
		$mq                 = isset( $args['meta_query'] ) && is_array( $args['meta_query'] ) ? $args['meta_query'] : [];
		$args['meta_query'] = $mq ? [ 'relation' => 'AND', $mq, self::exclude_meta_query() ] : [ self::exclude_meta_query() ]; // phpcs:ignore
		return $args;
	}

	/* ------------------------------------------------------------ headers */

	/** Before any output: a response that lists or shows a restricted item must not be kept by shared caches. */
	static function front_headers() {
		global $wp_query;
		if ( headers_sent() || ! $wp_query ) {
			return;
		}
		$posts = is_array( $wp_query->posts ) ? $wp_query->posts : [];
		$hit   = false;
		foreach ( $posts as $p ) {
			if ( self::is_restricted( $p ) ) {
				$hit = true;
				break;
			}
		}
		if ( ! $hit && is_singular() && self::is_restricted( get_queried_object_id() ) ) {
			$hit = true;
		}
		if ( $hit ) {
			self::$touched = true;
			header( 'Cache-Control: private, no-store, max-age=0' );
			header( 'Vary: Cookie', false );
		}
	}

	/* --------------------------------------------------------- invalidation */

	static function meta_changed( $meta_id, $post_id, $key ) {
		if ( self::META !== $key ) {
			return;
		}
		wp_cache_delete( 'restricted_ids', 'ce_access' );
		self::reset_memo();
		// A page cached while it was public must not outlive the restriction.
		if ( class_exists( 'CE_Perf' ) ) {
			CE_Perf::purge();
		}
	}

	static function reset_memo() {
		self::$memo = [];
	}
}
