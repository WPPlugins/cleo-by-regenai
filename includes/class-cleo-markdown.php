<?php
/**
 * A Markdown copy of each published post and page, for AI agents.
 *
 * The copy lives at its own address, the page URL with ".md" on the end
 * (/about/ becomes /about.md, the static front page /index.md), the form the
 * llms.txt proposal and Elementor's Agent Ready use. It is never served on the
 * page's own address in answer to an Accept header: a page cache that ignores
 * Vary would then store the Markdown and show it to people (Elementor 4.4.2,
 * #37853). Each HTML page that has a copy names it in a
 * <link rel="alternate" type="text/markdown"> in its head.
 *
 * Built on request from the post's content, on the site, with no network call
 * and nothing stored, so turning the switch off removes every copy at once.
 *
 * Whether a page gets a copy is read from what its HTML page already tells
 * search engines: a robots noindex or a canonical pointing at another address
 * in its <head>, whichever SEO plugin printed it. One rule then covers Yoast,
 * Rank Math, All in One SEO, SEOPress, The SEO Framework and WordPress's own
 * "discourage search engines" setting.
 *
 * Everything in the first half is pure and unit tested without WordPress.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_Markdown {

	/** Feature key in cleo_wp_features and the capabilities report. */
	const FEATURE = 'markdown_pages';

	/** The post types that get a copy. */
	const POST_TYPES = array( 'post', 'page' );

	/**
	 * Why the plugin is not serving copies, in the order the first true fact
	 * wins, or 'none' when it may serve.
	 */
	const STATES = array( 'none', 'plain_permalinks', 'elementor' );

	/** Elementor's Agent Ready settings option. */
	const ELEMENTOR_OPTION = 'elementor_agent_ready_settings';

	/**
	 * Query variables WordPress's own rewrite rules produce. A request for
	 * /about.md that matched only these was not claimed by another plugin's
	 * rule, so it is ours to answer.
	 */
	const CORE_QUERY_VARS = array(
		'attachment', 'attachment_id', 'author_name', 'category_name', 'cpage', 'day', 'embed', 'error',
		'feed', 'hour', 'm', 'minute', 'monthnum', 'name', 'p', 'page', 'page_id', 'paged', 'pagename',
		'post_type', 'second', 'subpost', 'subpost_id', 'tag', 'w', 'year',
	);

	/**
	 * Why copies are not served, from facts gathered by detect_env().
	 *
	 * @param array $env plain_permalinks, elementor => bool. Only a strict true counts.
	 * @return string One of STATES.
	 */
	public static function state( array $env ): string {
		foreach ( array( 'plain_permalinks', 'elementor' ) as $fact ) {
			if ( isset( $env[ $fact ] ) && true === $env[ $fact ] ) {
				return $fact;
			}
		}
		return 'none';
	}

	/** The facts state() reads. Reads WordPress. */
	public static function detect_env(): array {
		return array(
			// Plain permalinks: the web server answers /about.md itself, before WordPress runs.
			'plain_permalinks' => self::unroutable_permalinks( (string) get_option( 'permalink_structure', '' ) ),
			'elementor'        => defined( 'ELEMENTOR_VERSION' ) && self::elementor_serves( get_option( self::ELEMENTOR_OPTION, array() ) ),
		);
	}

	/**
	 * Whether a .md address never reaches WordPress: Plain permalinks, or the
	 * /index.php/ form used where the server has no URL rewriting.
	 */
	public static function unroutable_permalinks( string $structure ): bool {
		return '' === $structure || 0 === strpos( ltrim( $structure, '/' ), 'index.php' );
	}

	/**
	 * Whether Elementor's Agent Ready serves Markdown copies on this site, read
	 * the way Elementor reads its own option: Agent Ready activated (a stored
	 * option without the flag predates it and counts as activated) and its
	 * Markdown module on. Elementor's older "Generate website markdown"
	 * experiment answers only on the page's own address, never at .md, so it
	 * does not clash and is not checked.
	 *
	 * @param mixed $stored The elementor_agent_ready_settings option.
	 */
	public static function elementor_serves( $stored ): bool {
		if ( ! is_array( $stored ) || array() === $stored ) {
			return false;
		}
		$activated = array_key_exists( 'activated', $stored ) ? (bool) $stored['activated'] : true;
		return $activated
			&& isset( $stored['markdown_content'] ) && is_array( $stored['markdown_content'] )
			&& ! empty( $stored['markdown_content']['enabled'] );
	}

	/**
	 * The path a request asks a copy for, without ".md", or null when it is not
	 * a request for a copy. '' is the front page (/index.md).
	 *
	 * @param string $request WP::$request: the path below the home URL, no surrounding slashes.
	 */
	public static function requested_path( string $request ): ?string {
		$request = trim( $request, '/' );
		if ( strlen( $request ) < 4 || '.md' !== substr( $request, -3 ) ) {
			return null;
		}
		$plain = substr( $request, 0, -3 );
		if ( 'index' === $plain ) {
			return '';
		}
		// "/.md", "a/.md" and paths with empty segments are no page's address.
		if ( '' === $plain || '/' === substr( $plain, -1 ) || false !== strpos( $plain, '//' ) ) {
			return null;
		}
		return $plain;
	}

	/**
	 * Whether the rewrite rule WordPress matched is one of its own, so no other
	 * plugin claimed the address.
	 *
	 * @param string $matched_query WP::$matched_query, e.g. "pagename=about.md&page=".
	 */
	public static function core_matched( string $matched_query ): bool {
		parse_str( $matched_query, $vars );
		foreach ( array_keys( $vars ) as $var ) {
			if ( ! in_array( (string) $var, self::CORE_QUERY_VARS, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether another plugin already resolved the request, on the request
	 * filter or parse_request. Core alone leaves the name ending in ".md" (or
	 * an error); a post id, or a name without it, is someone's claim. Added
	 * variables are not: a language plugin sets one on every request.
	 *
	 * @param array $query_vars WP::$query_vars.
	 */
	public static function claimed( array $query_vars ): bool {
		foreach ( array( 'p', 'page_id', 'attachment_id' ) as $id ) {
			if ( ! empty( $query_vars[ $id ] ) ) {
				return true;
			}
		}
		foreach ( array( 'name', 'pagename', 'attachment' ) as $name ) {
			if ( ! empty( $query_vars[ $name ] ) && is_string( $query_vars[ $name ] )
				&& '.md' !== substr( rtrim( $query_vars[ $name ], '/' ), -3 ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a page has a copy address of its own. A top-level page whose slug
	 * is "index" does not: /index.md is the front page's.
	 */
	public static function has_address( string $permalink, string $home ): bool {
		return rtrim( (string) strtok( $permalink, '?#' ), '/' ) !== rtrim( $home, '/' ) . '/index';
	}

	/**
	 * A page's copy address: the permalink with ".md" in place of its trailing
	 * slash, or the home URL plus /index.md for the front page.
	 *
	 * @param string $permalink The page's permalink.
	 * @param string $home      home_url('/').
	 */
	public static function md_url( string $permalink, string $home ): string {
		$permalink = strtok( $permalink, '?#' );
		if ( rtrim( (string) $permalink, '/' ) === rtrim( $home, '/' ) ) {
			return rtrim( $home, '/' ) . '/index.md';
		}
		return rtrim( (string) $permalink, '/' ) . '.md';
	}

	/**
	 * Whether a request path is exactly this page's copy address, so each page
	 * has one copy address and a loose match (another page's path, a query
	 * string id) is turned away.
	 *
	 * @param string $request   WP::$request.
	 * @param string $permalink The resolved page's permalink.
	 * @param string $home      home_url('/').
	 */
	public static function is_copy_address( string $request, string $permalink, string $home ): bool {
		$want      = wp_parse_url( self::md_url( $permalink, $home ), PHP_URL_PATH );
		$home_path = (string) wp_parse_url( $home, PHP_URL_PATH );
		$got       = rtrim( $home_path, '/' ) . '/' . trim( $request, '/' );
		return is_string( $want ) && rawurldecode( $want ) === rawurldecode( $got );
	}

	/**
	 * Whether a post may have a copy at all, before its head is read: published,
	 * a post or page, public, not password protected and not the posts page.
	 *
	 * @param array $post status, type, has_password, viewable, is_posts_page.
	 */
	public static function eligible( array $post ): bool {
		return isset( $post['status'], $post['type'] )
			&& 'publish' === $post['status']
			&& in_array( $post['type'], self::POST_TYPES, true )
			&& empty( $post['has_password'] )
			&& ! empty( $post['viewable'] )
			&& empty( $post['is_posts_page'] );
	}

	/**
	 * Whether the page's own head lets it have a copy: no robots noindex (or
	 * "none") and no canonical pointing at another address.
	 *
	 * @param string   $head      The HTML printed in the page's <head>.
	 * @param string   $permalink The page's permalink.
	 * @param string[] $headers   Response headers already set, "Name: value".
	 */
	public static function head_allows( string $head, string $permalink, array $headers = array() ): bool {
		foreach ( $headers as $line ) {
			if ( 1 === preg_match( '/^x-robots-tag\s*:(.*)$/i', (string) $line, $m ) && self::says_noindex( $m[1] ) ) {
				return false;
			}
		}
		foreach ( self::tags( $head, 'meta' ) as $attrs ) {
			$name = isset( $attrs['name'] ) ? strtolower( trim( $attrs['name'] ) ) : '';
			if ( 'robots' === $name && isset( $attrs['content'] ) && self::says_noindex( $attrs['content'] ) ) {
				return false;
			}
		}
		foreach ( self::tags( $head, 'link' ) as $attrs ) {
			$rel = isset( $attrs['rel'] ) ? preg_split( '/\s+/', strtolower( trim( $attrs['rel'] ) ) ) : array();
			if ( in_array( 'canonical', $rel, true ) && isset( $attrs['href'] )
				&& self::normal_url( $attrs['href'] ) !== self::normal_url( $permalink ) ) {
				return false;
			}
		}
		return true;
	}

	/** Whether the head already names a Markdown copy, so a second link is not added. */
	public static function names_copy( string $head ): bool {
		foreach ( self::tags( $head, 'link' ) as $attrs ) {
			$rel = isset( $attrs['rel'] ) ? preg_split( '/\s+/', strtolower( trim( $attrs['rel'] ) ) ) : array();
			if ( in_array( 'alternate', $rel, true ) && isset( $attrs['type'] )
				&& 'text/markdown' === strtolower( trim( $attrs['type'] ) ) ) {
				return true;
			}
		}
		return false;
	}

	private static function says_noindex( string $directives ): bool {
		$parts = array_map( 'trim', explode( ',', strtolower( $directives ) ) );
		return in_array( 'noindex', $parts, true ) || in_array( 'none', $parts, true );
	}

	/**
	 * Attributes of every <$tag> in a fragment of HTML, names lower-cased and
	 * values entity-decoded.
	 *
	 * @return array[]
	 */
	private static function tags( string $html, string $tag ): array {
		$out = array();
		if ( ! preg_match_all( '/<' . $tag . '\b([^>]*)>/i', $html, $found ) ) {
			return $out;
		}
		foreach ( $found[1] as $raw ) {
			$attrs = array();
			preg_match_all( '/([a-zA-Z_:][-a-zA-Z0-9_:.]*)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/', $raw, $pairs, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL );
			foreach ( $pairs as $pair ) {
				$value                            = $pair[2] ?? $pair[3] ?? $pair[4] ?? '';
				$attrs[ strtolower( $pair[1] ) ] = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}
			$out[] = $attrs;
		}
		return $out;
	}

	/** A URL compared loosely: scheme and host lower-cased, percent-escapes decoded, default port and trailing slash dropped. */
	private static function normal_url( string $url ): string {
		$parts = wp_parse_url( trim( $url ) );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return trim( $url );
		}
		$scheme = isset( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : 'https';
		$port   = isset( $parts['port'] ) && ! in_array( (int) $parts['port'], array( 80, 443 ), true ) ? ':' . $parts['port'] : '';
		$path   = isset( $parts['path'] ) ? rtrim( rawurldecode( $parts['path'] ), '/' ) : '';
		$query  = isset( $parts['query'] ) ? '?' . $parts['query'] : '';
		return $scheme . '://' . strtolower( $parts['host'] ) . $port . $path . $query;
	}

	/**
	 * The served document: a short front matter block (title, address, last
	 * change), the title as a heading, then the content.
	 *
	 * @param string $title    The post title, plain text.
	 * @param string $url      The page's permalink.
	 * @param string $modified Last change, ISO 8601 in UTC.
	 * @param string $body     Markdown from Cleo_Html_To_Markdown.
	 */
	public static function document( string $title, string $url, string $modified, string $body ): string {
		$title = trim( preg_replace( '/\s+/u', ' ', $title ) );
		// JSON strings are valid YAML double-quoted strings, so the title cannot break the block.
		$front = "---\n"
			. 'title: ' . wp_json_encode( $title, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n"
			. 'url: ' . wp_json_encode( $url, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n"
			. 'last_modified: ' . wp_json_encode( $modified ) . "\n"
			. "---\n\n";
		$heading = '' === $title ? '' : '# ' . $title . "\n\n";
		return $front . $heading . $body;
	}

	/**
	 * Headers for a served copy. The canonical header points search engines at
	 * the HTML page and noindex keeps the copy out of search results, so the
	 * copy never competes with the page it was made from. A signed-in visitor's
	 * copy may hold content only they may see, so no cache may keep it.
	 */
	public static function headers( string $permalink, bool $signed_in = false ): array {
		return array(
			'Content-Type'           => 'text/markdown; charset=utf-8',
			'X-Content-Type-Options' => 'nosniff',
			'Link'                   => '<' . $permalink . '>; rel="canonical"',
			'X-Robots-Tag'           => 'noindex',
			'Cache-Control'          => $signed_in ? 'private, no-store' : 'public, max-age=300',
		);
	}

	/** The <link> printed in an HTML page's head. */
	public static function link_tag( string $md_url ): string {
		return '<link rel="alternate" type="text/markdown" href="' . esc_url( $md_url ) . '" />' . "\n";
	}

	/** The settings page's status line. */
	public static function status_line( bool $switch_on, string $state ): string {
		if ( ! $switch_on ) {
			return __( 'Off', 'cleo-by-regenai' );
		}
		switch ( $state ) {
			case 'plain_permalinks':
				return __( 'Not available: your permalinks are set to Plain or start with index.php. Choose another setting under Settings, Permalinks.', 'cleo-by-regenai' );
			case 'elementor':
				return __( "Not serving: Elementor's Agent Ready already serves Markdown copies of your pages", 'cleo-by-regenai' );
			default:
				return __( 'Serving a Markdown copy of each published post and page', 'cleo-by-regenai' );
		}
	}
}
