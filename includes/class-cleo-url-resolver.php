<?php
/**
 * Which post a URL on this site belongs to.
 *
 * same_site() is a pure check on the text of a URL: it fetches nothing and has
 * no side effects, so any route that accepts a URL (resolve-url, the cache
 * purge `urls` scope) can share it. resolve() only asks WordPress's own
 * url_to_postid(); it never guesses from a slug.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_URL_Resolver {

	/** Path fragments that are never a public page, matched after decoding. */
	const BLOCKED_PATHS = array( '/wp-admin', '/wp-login.php', '/wp-json' );

	/** Query keys that make a URL an editor preview, a REST call or a password screen. */
	const BLOCKED_QUERY_KEYS = array( 'rest_route', 'preview', 'password-protected', 'postpass' );

	/**
	 * The URL normalised (fragment stripped, scheme and host lower-cased), or
	 * null when it is not an ordinary public URL on this site.
	 *
	 * @param string $url Candidate URL.
	 */
	public static function same_site( string $url ): ?string {
		if ( '' === $url || preg_match( '/[\x00-\x20\x7f\\\\]/', $url ) || 0 === strpos( $url, '//' ) ) {
			return null;
		}
		$parts = wp_parse_url( $url );
		$home  = wp_parse_url( home_url() );
		if ( ! is_array( $parts ) || ! is_array( $home ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return null;
		}
		$scheme = isset( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : '';
		$host   = isset( $parts['host'] ) ? self::ascii_host( $parts['host'] ) : null;
		$home_h = isset( $home['host'] ) ? self::ascii_host( $home['host'] ) : null;
		if ( null === $host || null === $home_h || $host !== $home_h ) {
			return null;
		}
		$home_scheme = isset( $home['scheme'] ) ? strtolower( $home['scheme'] ) : '';
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || $scheme !== $home_scheme ) {
			return null;
		}
		$port = isset( $parts['port'] ) ? (int) $parts['port'] : self::default_port( $scheme );
		if ( $port !== ( isset( $home['port'] ) ? (int) $home['port'] : self::default_port( $home_scheme ) ) ) {
			return null;
		}
		$path = isset( $parts['path'] ) ? $parts['path'] : '/';
		$base = isset( $home['path'] ) ? rtrim( $home['path'], '/' ) : '';
		if ( $path !== $base && 0 !== strpos( $path, $base . '/' ) ) {
			return null;
		}
		$query = isset( $parts['query'] ) ? $parts['query'] : '';
		if ( self::is_blocked( $path, $query ) ) {
			return null;
		}
		$port_text = isset( $parts['port'] ) && self::default_port( $scheme ) !== $port ? ':' . $port : '';
		return $scheme . '://' . $host . $port_text . $path . ( '' !== $query ? '?' . $query : '' );
	}

	/**
	 * The post this URL belongs to, when the caller may edit it. Anything else,
	 * including a post the caller cannot edit, is the same "not found".
	 *
	 * @param string $url Candidate URL.
	 * @return array {found, id, type, rest_base, permalink}
	 */
	public static function resolve( string $url ): array {
		$none = array(
			'found'     => false,
			'id'        => null,
			'type'      => null,
			'rest_base' => null,
			'permalink' => null,
		);
		$same = self::same_site( $url );
		if ( null === $same ) {
			return $none;
		}
		$id = (int) url_to_postid( $same );
		if ( $id < 1 || ! current_user_can( 'edit_post', $id ) ) {
			return $none;
		}
		$post = get_post( $id );
		if ( ! $post ) {
			return $none;
		}
		$object    = get_post_type_object( $post->post_type );
		$rest_base = null;
		if ( $object && ! empty( $object->show_in_rest ) ) {
			$rest_base = ! empty( $object->rest_base ) ? (string) $object->rest_base : (string) $post->post_type;
		}
		return array(
			'found'     => true,
			'id'        => $id,
			'type'      => (string) $post->post_type,
			'rest_base' => $rest_base,
			'permalink' => (string) get_permalink( $id ),
		);
	}

	private static function default_port( string $scheme ): int {
		return 'https' === $scheme ? 443 : 80;
	}

	/**
	 * Lower-cased ASCII host. A non-ASCII host is converted when intl exists
	 * and rejected (null) when it does not.
	 *
	 * @param string $host Host as written.
	 */
	private static function ascii_host( string $host ): ?string {
		$host = strtolower( $host );
		if ( preg_match( '/[^\x21-\x7e]/', $host ) ) {
			if ( ! function_exists( 'idn_to_ascii' ) ) {
				return null;
			}
			$host = idn_to_ascii( $host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTF8 );
			if ( ! is_string( $host ) || '' === $host ) {
				return null;
			}
			$host = strtolower( $host );
		}
		return '' === $host ? null : $host;
	}

	/**
	 * Whether the path or query points at an admin, REST, preview or password page.
	 *
	 * @param string $path  URL path.
	 * @param string $query URL query string.
	 */
	private static function is_blocked( string $path, string $query ): bool {
		// Dots and slashes written as %2e and %2f are read as the characters they are.
		$plain = strtolower( str_ireplace( array( '%2e', '%2f' ), array( '.', '/' ), $path ) );
		foreach ( explode( '/', $plain ) as $segment ) {
			if ( '..' === $segment || 'password-protected' === $segment || 'postpass' === $segment ) {
				return true;
			}
		}
		$decoded = strtolower( rawurldecode( $plain ) );
		foreach ( self::BLOCKED_PATHS as $blocked ) {
			if ( false !== strpos( $decoded, $blocked ) ) {
				return true;
			}
		}
		if ( '' === $query ) {
			return false;
		}
		parse_str( $query, $args );
		return (bool) array_intersect( array_map( 'strtolower', array_keys( $args ) ), self::BLOCKED_QUERY_KEYS );
	}
}
