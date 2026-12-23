<?php
/**
 * Background paintings for the sign-in page and the setup assistant.
 *
 * Three museums publish their public-domain collections through free APIs that need no key:
 * the Art Institute of Chicago, The Metropolitan Museum of Art and the Cleveland Museum of Art.
 * Each refill asks one or two of them for a random page of paintings on a random theme, so the
 * pool keeps changing. Paintings shown recently are skipped until many others have been shown.
 *
 * Requests go from this server only, in the background (WP-Cron), never from a visitor's browser.
 *
 * Unsplash is the other photo source (a free Access Key is needed). Its terms ask for its images to be
 * shown from its own servers, so with Unsplash the sign-in page loads the photo from images.unsplash.com.
 */
defined( 'ABSPATH' ) || exit;

class CE_Art {

	const POOL      = 'ce_art_pool';   // [ 'items' => [...], 'time' => int, 'turn' => int ]
	const RECENT    = 'ce_art_recent'; // links of the last paintings shown, newest first
	const HOOK      = 'ce_art_refill';
	const KEEP      = 240;             // paintings kept in the pool
	const NO_REPEAT = 60;            // a painting is not shown again until this many others have been
	const FRESH     = 3 * HOUR_IN_SECONDS;
	const SOURCES   = [ 'aic', 'met', 'cma' ];

	/** Themes searched at random. Wide on purpose: landscapes, water, cities, gardens and abstraction. */
	const THEMES = [ 'landscape', 'sea', 'seascape', 'coast', 'harbor', 'river', 'lake', 'waterfall', 'mountain', 'valley', 'forest', 'trees', 'garden', 'flowers', 'field', 'meadow', 'hay', 'snow', 'winter', 'autumn', 'spring', 'sunset', 'sunrise', 'moonlight', 'sky', 'clouds', 'storm', 'city', 'street', 'bridge', 'village', 'boats', 'beach', 'cliffs', 'impressionism', 'abstract', 'composition', 'color', 'pond', 'park' ];

	/** One painting, never one of the recent ones while there are others; null when there is nothing yet. */
	static function pick() {
		$pool  = self::pool();
		$items = $pool['items'];
		if ( ! $items || count( $items ) < self::KEEP / 2 || (int) $pool['time'] < time() - self::FRESH ) {
			self::schedule();
		}
		if ( ! $items ) {
			// First ever request: one quick search now, so there is something to show; the rest comes from WP-Cron.
			self::refill( 1 );
			$items = self::pool()['items'];
		}
		if ( ! $items ) {
			return null;
		}
		$recent = get_option( self::RECENT, [] );
		$recent = is_array( $recent ) ? $recent : [];
		$fresh  = array_values( array_filter( $items, function ( $a ) use ( $recent ) {
			return ! in_array( $a['link'], $recent, true );
		} ) );
		$from = $fresh ?: $items;
		$a    = $from[ wp_rand( 0, count( $from ) - 1 ) ];
		array_unshift( $recent, $a['link'] );
		update_option( self::RECENT, array_slice( array_values( array_unique( $recent ) ), 0, self::NO_REPEAT ), false );
		return $a;
	}

	static function schedule() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time(), self::HOOK );
		}
	}

	static function pool() {
		$p = get_option( self::POOL );
		$p = is_array( $p ) ? $p : [];
		return [ 'items' => array_values( (array) ( $p['items'] ?? [] ) ), 'time' => (int) ( $p['time'] ?? 0 ), 'turn' => (int) ( $p['turn'] ?? 0 ) ];
	}

	/** Ask the next museums in turn for new paintings and mix them into the pool. */
	static function refill( $sources = 2 ) {
		$pool  = self::pool();
		$turn  = $pool['turn'];
		$found = [];
		for ( $i = 0; $i < max( 1, (int) $sources ); $i++ ) {
			$src   = self::SOURCES[ ( $turn + $i ) % count( self::SOURCES ) ];
			$found = array_merge( $found, (array) call_user_func( [ __CLASS__, $src ], self::THEMES[ array_rand( self::THEMES ) ] ) );
		}
		$have = [];
		$all  = [];
		foreach ( array_merge( $found, $pool['items'] ) as $a ) { // new ones first, so the oldest fall off the end
			if ( empty( $a['link'] ) || empty( $a['url'] ) || isset( $have[ $a['link'] ] ) ) {
				continue;
			}
			$have[ $a['link'] ] = 1;
			$all[]              = $a;
		}
		update_option( self::POOL, [
			'items' => array_slice( $all, 0, self::KEEP ),
			'time'  => $found ? time() : time() - self::FRESH + 20 * MINUTE_IN_SECONDS, // nothing came back: try again in 20 minutes
			'turn'  => ( $turn + max( 1, (int) $sources ) ) % count( self::SOURCES ),
		], false );
		return count( $found );
	}

	/** A painting is used only if it is wider than tall, so it fills a screen without heavy cropping. */
	private static function wide( $w, $h ) {
		$w = (float) $w;
		$h = (float) $h;
		return $w > 0 && $h > 0 && $w >= $h * 1.1;
	}

	private static function get( $url, $headers = [] ) {
		$r = wp_remote_get( $url, [ 'timeout' => 8, 'headers' => $headers + [ 'Accept' => 'application/json' ], 'user-agent' => 'Core Essentials WordPress plugin; ' . home_url( '/' ) ] );
		if ( is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) ) {
			return null;
		}
		$d = json_decode( wp_remote_retrieve_body( $r ), true );
		return is_array( $d ) ? $d : null;
	}

	/* ------------------------------------------------------------ museums */

	/** Art Institute of Chicago: about 120,000 works; public-domain paintings with IIIF images. */
	static function aic( $theme ) {
		$fetch = function ( $page ) use ( $theme ) {
			return self::get( 'https://api.artic.edu/api/v1/artworks/search?' . http_build_query( [
				'q'      => $theme,
				'query'  => [ 'bool' => [ 'must' => [ [ 'term' => [ 'is_public_domain' => 'true' ] ], [ 'match' => [ 'artwork_type_title' => 'Painting' ] ] ] ] ],
				'fields' => 'id,title,artist_title,image_id,thumbnail,artwork_type_title',
				'limit'  => 60,
				'page'   => $page,
			] ), [ 'AIC-User-Agent' => 'Core Essentials WordPress plugin (' . home_url() . ')' ] );
		};
		$d = $fetch( wp_rand( 1, 6 ) );
		if ( $d && empty( $d['data'] ) && ! empty( $d['pagination']['total_pages'] ) ) {
			$d = $fetch( wp_rand( 1, max( 1, (int) $d['pagination']['total_pages'] ) ) ); // asked past the end: try a page that exists
		}
		$out = [];
		foreach ( (array) ( $d['data'] ?? [] ) as $a ) {
			if ( 'Painting' !== ( $a['artwork_type_title'] ?? '' ) || empty( $a['image_id'] ) || ! self::wide( $a['thumbnail']['width'] ?? 0, $a['thumbnail']['height'] ?? 0 ) ) {
				continue;
			}
			$base  = 'https://www.artic.edu/iiif/2/' . rawurlencode( $a['image_id'] ) . '/full/';
			$out[] = [
				'url'      => $base . '1686,/0/default.jpg',
				'fallback' => $base . '843,/0/default.jpg',
				'title'    => (string) ( $a['title'] ?? '' ),
				'artist'   => (string) ( $a['artist_title'] ?? '' ),
				'link'     => 'https://www.artic.edu/artworks/' . (int) $a['id'],
				'source'   => 'Art Institute of Chicago',
			];
		}
		return $out;
	}

	/** The Met: European, modern and American paintings. Search returns ids; each object is then read on its own. */
	static function met( $theme ) {
		$dept = [ 11, 11, 21, 1 ][ wp_rand( 0, 3 ) ]; // European Paintings most often
		$d    = self::get( 'https://collectionapi.metmuseum.org/public/collection/v1/search?' . http_build_query( [ 'hasImages' => 'true', 'departmentId' => $dept, 'q' => $theme ] ) );
		$ids  = array_values( array_filter( array_map( 'intval', (array) ( $d['objectIDs'] ?? [] ) ) ) );
		if ( ! $ids ) {
			return [];
		}
		shuffle( $ids );
		$out   = [];
		$tries = 0;
		$until = microtime( true ) + 15; // stays well inside a 30-second limit
		foreach ( $ids as $id ) {
			if ( count( $out ) >= 8 || ++$tries > 16 || microtime( true ) > $until ) {
				break;
			}
			$o = self::get( 'https://collectionapi.metmuseum.org/public/collection/v1/objects/' . $id );
			if ( ! $o || empty( $o['isPublicDomain'] ) || empty( $o['primaryImage'] ) ) {
				continue;
			}
			$kind = strtolower( ( $o['classification'] ?? '' ) . ' ' . ( $o['objectName'] ?? '' ) );
			if ( false === strpos( $kind, 'painting' ) ) {
				continue;
			}
			$size = null;
			foreach ( (array) ( $o['measurements'] ?? [] ) as $m ) {
				$e = (array) ( $m['elementMeasurements'] ?? [] );
				if ( isset( $e['Height'], $e['Width'] ) ) {
					$size = [ $e['Width'], $e['Height'] ];
					if ( 'Overall' === ( $m['elementName'] ?? '' ) ) {
						break;
					}
				}
			}
			if ( ! $size || ! self::wide( $size[0], $size[1] ) ) {
				continue;
			}
			$out[] = [
				'url'      => (string) $o['primaryImage'],
				'fallback' => (string) ( $o['primaryImageSmall'] ?? '' ),
				'title'    => (string) ( $o['title'] ?? '' ),
				'artist'   => (string) ( $o['artistDisplayName'] ?? '' ),
				'link'     => (string) ( $o['objectURL'] ?? ( 'https://www.metmuseum.org/art/collection/search/' . $id ) ),
				'source'   => 'The Metropolitan Museum of Art',
			];
		}
		return $out;
	}

	/** Cleveland Museum of Art: CC0 paintings with image sizes in the search result. */
	static function cma( $theme ) {
		$fetch = function ( $skip ) use ( $theme ) {
			return self::get( 'https://openaccess-api.clevelandart.org/api/artworks/?' . http_build_query( [
				'q'         => $theme,
				'type'      => 'Painting',
				'cc0'       => 1,
				'has_image' => 1,
				'limit'     => 60,
				'skip'      => $skip,
				'fields'    => 'id,title,creators,url,images,type,share_license_status',
			] ) );
		};
		$d     = $fetch( wp_rand( 0, 3 ) * 60 );
		$total = (int) ( $d['info']['total'] ?? 0 );
		if ( $d && empty( $d['data'] ) && $total > 0 ) {
			$d = $fetch( wp_rand( 0, max( 0, $total - 60 ) ) );
		}
		$out = [];
		foreach ( (array) ( $d['data'] ?? [] ) as $a ) {
			$web   = (array) ( $a['images']['web'] ?? [] );
			$print = (array) ( $a['images']['print'] ?? [] );
			if ( 'CC0' !== ( $a['share_license_status'] ?? 'CC0' ) || empty( $web['url'] ) || ! self::wide( $web['width'] ?? 0, $web['height'] ?? 0 ) ) {
				continue;
			}
			$artist = (string) ( $a['creators'][0]['description'] ?? '' );
			$out[]  = [
				'url'      => (string) ( $print['url'] ?? $web['url'] ),
				'fallback' => (string) $web['url'],
				'title'    => (string) ( $a['title'] ?? '' ),
				'artist'   => trim( preg_replace( '/\s*\(.*$/', '', $artist ) ), // "Claude Monet (French, 1840–1926)" → "Claude Monet"
				'link'     => (string) ( $a['url'] ?? '' ),
				'source'   => 'Cleveland Museum of Art',
			];
		}
		return $out;
	}

	/* ------------------------------------------------------------ Unsplash */

	/** Default searches when no words are given: calm, wide photographs that sit well behind a window. */
	const UNSPLASH_THEMES = [ 'landscape', 'mountains', 'ocean', 'coast', 'forest', 'lake', 'desert', 'aerial nature', 'clouds', 'fog', 'minimal architecture', 'abstract texture', 'gradient', 'night sky', 'snow', 'autumn' ];

	/** The application name sent with every link back to Unsplash (their guidelines ask for utm_source). */
	static function unsplash_app( $name = '' ) {
		$name = sanitize_title( $name ?: wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
		return str_replace( '-', '_', $name ?: 'core_essentials' );
	}

	static function unsplash_link( $url, $app ) {
		return $url ? add_query_arg( [ 'utm_source' => $app, 'utm_medium' => 'referral' ], $url ) : '';
	}

	/**
	 * One page of landscape photos from the Unsplash API, or a WP_Error saying why not.
	 * Unsplash requires its image addresses to be used as they are (hotlinked, keeping the ixid
	 * parameter), the photographer and Unsplash to be credited with links, and a download to be
	 * reported when a photo is put to use. All three are followed: see track() and the credits.
	 */
	static function unsplash( $key, $words = '', $app = '' ) {
		$key = trim( (string) $key );
		if ( '' === $key ) {
			return new WP_Error( 'ce_unsplash_key', 'Add your Unsplash Access Key.' );
		}
		$list  = array_values( array_filter( array_map( 'trim', explode( ',', (string) $words ) ) ) );
		$query = $list ? $list[ array_rand( $list ) ] : self::UNSPLASH_THEMES[ array_rand( self::UNSPLASH_THEMES ) ];
		$r     = wp_remote_get( 'https://api.unsplash.com/search/photos?' . http_build_query( [
			'query'          => $query,
			'orientation'    => 'landscape',
			'content_filter' => 'high',
			'per_page'       => 30,
			'page'           => $list ? wp_rand( 1, 3 ) : wp_rand( 1, 5 ),
		] ), [
			'timeout' => 8,
			'headers' => [ 'Authorization' => 'Client-ID ' . $key, 'Accept-Version' => 'v1', 'Accept' => 'application/json' ],
		] );
		if ( is_wp_error( $r ) ) {
			return new WP_Error( 'ce_unsplash_net', 'Unsplash could not be reached: ' . $r->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $r );
		if ( 401 === $code ) {
			return new WP_Error( 'ce_unsplash_key', 'Unsplash did not accept the Access Key. Copy the Access Key (not the Secret key) from your application on unsplash.com/oauth/applications.' );
		}
		if ( 403 === $code || 429 === $code ) {
			return new WP_Error( 'ce_unsplash_limit', 'Unsplash’s hourly limit for this key was reached. New photos will be fetched again later.' );
		}
		if ( 200 !== $code ) {
			return new WP_Error( 'ce_unsplash_http', sprintf( 'Unsplash answered with an error (%d).', $code ) );
		}
		$d   = json_decode( wp_remote_retrieve_body( $r ), true );
		$app = self::unsplash_app( $app );
		$out = [];
		foreach ( (array) ( $d['results'] ?? [] ) as $p ) {
			$raw = (string) ( $p['urls']['raw'] ?? '' );
			if ( ! $raw || ! empty( $p['premium'] ) || ! empty( $p['plus'] ) || ! self::wide( $p['width'] ?? 0, $p['height'] ?? 0 ) ) {
				continue;
			}
			$title = (string) ( $p['description'] ?: ( $p['alt_description'] ?? '' ) );
			$out[] = [
				'id'          => (string) ( $p['id'] ?? '' ),
				'url'         => add_query_arg( [ 'w' => 2400, 'q' => 80, 'fm' => 'jpg', 'fit' => 'max' ], $raw ), // keeps ixid
				'fallback'    => (string) ( $p['urls']['regular'] ?? '' ),
				'title'       => wp_strip_all_tags( mb_substr( $title, 0, 120 ) ),
				'artist'      => (string) ( $p['user']['name'] ?? '' ),
				'artist_link' => self::unsplash_link( (string) ( $p['user']['links']['html'] ?? '' ), $app ),
				'link'        => self::unsplash_link( (string) ( $p['links']['html'] ?? '' ), $app ),
				'source'      => 'Unsplash',
				'source_link' => self::unsplash_link( 'https://unsplash.com/', $app ),
				'download'    => (string) ( $p['links']['download_location'] ?? '' ),
				'color'       => (string) ( $p['color'] ?? '' ),
				'hotlink'     => 1,
			];
		}
		return $out;
	}

	/**
	 * Tell Unsplash a photo was put to use as a background, as its guidelines require.
	 * Once a day per photo is enough: it counts uses, not page views. Sent in the background.
	 */
	static function track( $a, $key ) {
		if ( empty( $a['download'] ) || empty( $a['id'] ) || 0 !== strpos( (string) $a['download'], 'https://api.unsplash.com/' ) || '' === trim( (string) $key ) ) {
			return;
		}
		$sent = get_option( 'ce_unsplash_sent' );
		$sent = is_array( $sent ) ? $sent : [];
		$sent = array_filter( $sent, function ( $t ) {
			return $t > time() - DAY_IN_SECONDS;
		} );
		if ( isset( $sent[ $a['id'] ] ) ) {
			return;
		}
		$sent[ $a['id'] ] = time();
		update_option( 'ce_unsplash_sent', array_slice( $sent, -200, null, true ), false );
		wp_remote_get( $a['download'], [
			'timeout'  => 3,
			'blocking' => false,
			'headers'  => [ 'Authorization' => 'Client-ID ' . trim( (string) $key ), 'Accept-Version' => 'v1' ],
		] );
	}
}
