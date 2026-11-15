<?php
/**
 * Resolves an ID to something CLEO may write SEO fields on.
 *
 * Only published, public, unprotected content qualifies. Errors carry fixed
 * text and a reason code, never the content's title or any other detail.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_SEO_Targets {

	/** @return array|WP_Error */
	public static function post( int $id ) {
		$post = $id >= 1 ? get_post( $id ) : null;
		if ( ! $post ) {
			return Cleo_REST::error( 'cleo_not_found', 404 );
		}
		$type = get_post_type_object( $post->post_type );
		if (
			! $type
			|| 'attachment' === $post->post_type
			|| ! is_post_type_viewable( $type )
			|| 'publish' !== $post->post_status
			|| '' !== (string) $post->post_password
			|| self::is_archive_page( $id )
		) {
			return self::unsupported();
		}
		return array( 'kind' => 'post', 'id' => $id, 'subtype' => (string) $post->post_type );
	}

	/** @return array|WP_Error */
	public static function term( string $taxonomy, int $id ) {
		if ( ! get_taxonomy( $taxonomy ) || ! is_taxonomy_viewable( $taxonomy ) ) {
			return self::unsupported();
		}
		$term = $id >= 1 ? get_term( $id, $taxonomy ) : null;
		if ( ! $term || is_wp_error( $term ) || ( isset( $term->taxonomy ) && $term->taxonomy !== $taxonomy ) ) {
			return Cleo_REST::error( 'cleo_not_found', 404 );
		}
		return array( 'kind' => 'term', 'id' => $id, 'subtype' => $taxonomy );
	}

	/** The front page: a static page's own post target, else the latest-posts home. */
	public static function home(): array {
		$front = self::static_front_page_id();
		if ( $front > 0 ) {
			return array( 'kind' => 'post', 'id' => $front, 'subtype' => 'page' );
		}
		return array( 'kind' => 'home', 'id' => null, 'subtype' => null );
	}

	public static function permalink( array $target ): string {
		if ( 'post' === $target['kind'] ) {
			$url = get_permalink( (int) $target['id'] );
		} elseif ( 'term' === $target['kind'] ) {
			$url = get_term_link( (int) $target['id'], (string) $target['subtype'] );
		} else {
			$url = home_url( '/' );
		}
		return is_string( $url ) ? $url : '';
	}

	/** Scheme and host ignore case; the path and query must match exactly, and no path means '/'. */
	public static function same_permalink( string $a, string $b ): bool {
		$left  = self::normalise( $a );
		$right = self::normalise( $b );
		// An address with no host (relative, empty, unparseable) is never the page's own address.
		return null !== $left && null !== $right && $left === $right;
	}

	/** URLs whose rendered head changes with this target. */
	public static function affected_urls( array $target ): array {
		$urls = array( self::permalink( $target ) );
		if ( 'post' === $target['kind'] && (int) $target['id'] === self::static_front_page_id() ) {
			$urls[] = home_url( '/' );
		}
		$out = array();
		foreach ( $urls as $url ) {
			if ( '' === $url ) {
				continue;
			}
			foreach ( $out as $seen ) {
				if ( self::same_permalink( $seen, $url ) ) {
					continue 2;
				}
			}
			$out[] = $url;
		}
		return $out;
	}

	/**
	 * The posts page and the WooCommerce Shop page show an archive, not the
	 * page itself, so no owner is proven to print the page's own fields there.
	 */
	private static function is_archive_page( int $id ): bool {
		$posts_page = (int) get_option( 'page_for_posts' );
		if ( $posts_page > 0 && $posts_page === $id ) {
			return true;
		}
		return function_exists( 'wc_get_page_id' ) && (int) wc_get_page_id( 'shop' ) === $id;
	}

	/** The static front page's post ID, or 0 when the front page shows the latest posts. */
	public static function static_front_page_id(): int {
		return 'page' === get_option( 'show_on_front' ) ? max( 0, (int) get_option( 'page_on_front' ) ) : 0;
	}

	private static function normalise( string $url ): ?string {
		$p = wp_parse_url( $url );
		if ( ! is_array( $p ) || empty( $p['host'] ) ) {
			return null;
		}
		$path = isset( $p['path'] ) && '' !== $p['path'] ? $p['path'] : '/';
		return strtolower( isset( $p['scheme'] ) ? $p['scheme'] : '' ) . '://' . strtolower( $p['host'] )
			. ( isset( $p['port'] ) ? ':' . $p['port'] : '' ) . $path
			. ( isset( $p['query'] ) ? '?' . $p['query'] : '' );
	}

	private static function unsupported(): WP_Error {
		return Cleo_REST::error( 'cleo_unsupported', 422, array( 'reason' => 'target' ) );
	}
}
