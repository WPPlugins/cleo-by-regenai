<?php
/**
 * Builds one log record from raw request state.
 *
 * Deliberately contains NO WordPress calls. That is what lets the whole class be
 * unit-tested without a WordPress runtime, and it is the reason this plugin is
 * multi-file rather than following the single-file wp-backup-rest-api precedent:
 * the brief asked for a well-tested plugin, and logic tangled with WordPress
 * globals cannot be tested without booting WordPress.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_Record {

	const MAX_PATH = 2048;
	const MAX_UA   = 1024;
	const MAX_HOST = 255;

	/**
	 * Paths never reported, whatever the server sends.
	 *
	 * /c/provision can add paths to this list without a plugin update, but it
	 * can never remove one: the readme promises these never leave the site, and
	 * a promise the server could withdraw would not be one. See
	 * Cleo_Config::exclude_paths().
	 */
	public static function default_excludes() {
		return array(
			'/wp-admin',
			'/wp-login.php',
			'/wp-json',
			'/wp-cron.php',
			'/xmlrpc.php',
		);
	}

	/** File extensions served as assets rather than pages. */
	private static $asset_extensions = array(
		'css', 'js', 'map', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'svg',
		'ico', 'woff', 'woff2', 'ttf', 'eot', 'mp4', 'webm', 'pdf', 'zip',
	);

	/**
	 * Should this request be skipped entirely?
	 *
	 * @param string $uri      Raw REQUEST_URI.
	 * @param array  $excludes Path prefixes to skip.
	 */
	public static function should_skip( $uri, $excludes, $base_path = null ) {
		$path = self::path_of( $uri );

		if ( '' === $path ) {
			return true;
		}

		// Match against the path RELATIVE to the WordPress install.
		//
		// On a subdirectory install the request path is "/blog/wp-login.php",
		// which does not begin with "/wp-login.php", so every login, REST and
		// XML-RPC request was captured and shipped — on a plugin whose readme
		// promises those paths "are excluded entirely and never leave your
		// server". The exclusions are the privacy guarantee, so they have to
		// hold on every install layout, not just the common one.
		$relative = self::relative_path( $path, $base_path );

		// The REST API has two more addresses besides /wp-json: ?rest_route= on
		// plain permalinks, where the block editor's autosaves would otherwise
		// count as visits to the home page, and /index.php/wp-json/ on
		// "almost pretty" permalinks. The other excluded areas can carry the
		// same /index.php prefix.
		if ( self::has_rest_route( $uri ) ) {
			return true;
		}
		$routed = self::path_matches( $relative, '/index.php' ) ? substr( $relative, strlen( '/index.php' ) ) : $relative;

		foreach ( (array) $excludes as $prefix ) {
			if ( self::path_matches( $path, $prefix ) || self::path_matches( $relative, $prefix )
				|| ( '' !== $routed && self::path_matches( $routed, $prefix ) ) ) {
				return true;
			}
		}

		$extension = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );
		if ( '' !== $extension && in_array( $extension, self::$asset_extensions, true ) ) {
			return true;
		}

		return false;
	}

	/** Does the query string carry rest_route, WordPress's REST address without pretty permalinks? */
	private static function has_rest_route( $uri ) {
		$uri      = (string) $uri;
		$question = strpos( $uri, '?' );
		if ( false === $question ) {
			return false;
		}
		$query = substr( $uri, $question + 1 );
		$query = substr( $query, 0, strcspn( $query, '#' ) );
		if ( '' === $query || false === $query ) {
			return false;
		}
		parse_str( $query, $params );
		return array_key_exists( 'rest_route', $params );
	}

	/**
	 * Does $path fall under $prefix?
	 *
	 * A plain strpos() would also exclude "/wp-admin-tips", which is an ordinary
	 * article, because it happens to start with "/wp-admin". The prefix has to be
	 * followed by a boundary — end of path, a slash, or a query/extension dot —
	 * for the match to mean "inside that area" rather than "starts with those
	 * letters".
	 */
	private static function path_matches( $path, $prefix ) {
		$prefix = rtrim( (string) $prefix, '/' );
		if ( '' === $prefix || 0 !== strpos( $path, $prefix ) ) {
			return false;
		}
		$next = substr( $path, strlen( $prefix ), 1 );
		return '' === $next || false === $next || '/' === $next;
	}

	/**
	 * The request path with the WordPress install's own subdirectory removed.
	 *
	 * @param string      $path      Already query-stripped request path.
	 * @param string|null $base_path Install path; resolved from home_url() when
	 *                               null, and injectable so this stays testable
	 *                               without a WordPress runtime.
	 */
	public static function relative_path( $path, $base_path = null ) {
		if ( null === $base_path ) {
			$base_path = function_exists( 'home_url' ) && function_exists( 'wp_parse_url' )
				? (string) wp_parse_url( home_url(), PHP_URL_PATH )
				: '';
		}

		$base_path = rtrim( (string) $base_path, '/' );
		if ( '' === $base_path || 0 !== strpos( $path, $base_path . '/' ) ) {
			return $path;
		}

		$relative = substr( $path, strlen( $base_path ) );
		return '' === $relative ? '/' : $relative;
	}

	/** Strip the query string and normalise. */
	public static function path_of( $uri ) {
		return self::without_query( $uri );
	}

	/**
	 * The Referer with its query string and fragment removed, or null if none.
	 *
	 * Stripped for the same reason as the path: a referring URL's query can
	 * carry a search term, a session token or an email address from the page
	 * the visitor came from, and none of that is needed to tell where they
	 * came from.
	 */
	public static function referer_of( $referer ) {
		$referer = self::without_query( $referer );
		return '' === $referer ? null : $referer;
	}

	/**
	 * Everything before the first ? or #, trimmed and capped; '' when nothing
	 * is left. The explicit '' return matters on PHP 7.4, where substr() of an
	 * empty string is false rather than ''.
	 */
	private static function without_query( $value ) {
		$value = (string) $value;
		$value = trim( substr( $value, 0, strcspn( $value, '?#' ) ) );
		if ( '' === $value ) {
			return '';
		}
		return substr( $value, 0, self::MAX_PATH );
	}

	/**
	 * The address this request was actually received from.
	 *
	 * REMOTE_ADDR only. It is set by PHP from the TCP peer, so the visitor
	 * cannot choose it; on a site behind a CDN it is the CDN, which is still a
	 * real address rather than a claim.
	 */
	public static function client_ip( array $server ) {
		return isset( $server['REMOTE_ADDR'] ) ? self::valid_ip( $server['REMOTE_ADDR'] ) : '';
	}

	/** The address if it parses as IPv4 or IPv6, otherwise an empty string. */
	public static function valid_ip( $value ) {
		$value = trim( (string) $value );
		return false !== filter_var( $value, FILTER_VALIDATE_IP ) ? $value : '';
	}

	/** Methods reported as themselves; anything else is reported as OTHER. */
	private static $methods = array( 'GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'CONNECT', 'TRACE' );

	/**
	 * The request method, checked against the standard list.
	 *
	 * A missing method is reported as GET, the PHP CLI and test default. An
	 * unrecognised one is reported as OTHER rather than passed through, so a
	 * forged method string never reaches the server.
	 */
	public static function method_of( array $server ) {
		if ( ! isset( $server['REQUEST_METHOD'] ) || '' === $server['REQUEST_METHOD'] ) {
			return 'GET';
		}
		$method = strtoupper( trim( (string) $server['REQUEST_METHOD'] ) );
		return in_array( $method, self::$methods, true ) ? $method : 'OTHER';
	}

	/**
	 * What a forwarding header claims the client address is — UNTRUSTED.
	 *
	 * Any visitor can send X-Forwarded-For on a site that is not behind a
	 * header-stripping proxy, so this value is a self-declaration exactly like
	 * the user-agent. It is reported separately, never as the address, because
	 * the whole point of the feature is that a claim is not evidence: verifying
	 * against this would let an anonymous visitor manufacture a "verified
	 * GPTBot" count — or a fabricated impostor accusation — on any client's
	 * dashboard, with no key and no account.
	 *
	 * The server uses it only to tell "this hit came through a proxy" (so a
	 * range miss means "cannot tell" rather than "forgery") and to count
	 * distinct crawlers behind a shared CDN address.
	 */
	public static function client_ip_claim( array $server ) {
		foreach ( array( 'HTTP_X_FORWARDED_FOR', 'HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP' ) as $key ) {
			if ( empty( $server[ $key ] ) ) {
				continue;
			}
			// The first hop that parses: a malformed client-supplied hop must
			// not hide the address a proxy appended, or the hit stops counting
			// as proxied and a range miss reads as forgery.
			foreach ( explode( ',', (string) $server[ $key ] ) as $part ) {
				$ip = self::valid_ip( $part );
				if ( '' !== $ip ) {
					return $ip;
				}
			}
		}
		return '';
	}

	/**
	 * Does this user-agent look like an ordinary browser?
	 *
	 * Used ONLY by the local auto-degrade sampler, never to decide what to send.
	 * Filtering browser-shaped traffic out at the plugin would discard AI
	 * crawlers that disguise themselves as browsers — the exact behaviour
	 * Cloudflare documented Perplexity using in August 2025 — and that is the
	 * most valuable category the product reports on. All real classification
	 * happens on the server.
	 */
	public static function looks_like_browser( $user_agent ) {
		$ua = strtolower( (string) $user_agent );
		if ( '' === $ua ) {
			return false;
		}
		foreach ( array( 'bot', 'crawler', 'spider', 'curl/', 'wget', 'python', 'http-client' ) as $marker ) {
			if ( false !== strpos( $ua, $marker ) ) {
				return false;
			}
		}
		return ( false !== strpos( $ua, 'mozilla/' ) ) || ( false !== strpos( $ua, 'applewebkit' ) );
	}

	/**
	 * Build the record the server expects.
	 *
	 * @param array $server      $_SERVER, injected rather than read, so this is testable.
	 * @param int   $status_code Final HTTP status.
	 * @param float $elapsed     Seconds spent handling the request.
	 */
	public static function from_server( array $server, $status_code, $elapsed ) {
		return array(
			// Integer seconds. The server accepts a unix timestamp or ISO 8601,
			// and an integer avoids every timezone and locale question a
			// formatted string on unknown hosting would raise.
			'timestamp'   => time(),
			'method'      => self::method_of( $server ),
			'host'        => substr( (string) ( isset( $server['HTTP_HOST'] ) ? $server['HTTP_HOST'] : '' ), 0, self::MAX_HOST ),
			'path'        => self::path_of( isset( $server['REQUEST_URI'] ) ? $server['REQUEST_URI'] : '/' ),
			'status_code' => (int) $status_code,
			'ip'          => self::client_ip( $server ),
			'ip_claim'    => self::client_ip_claim( $server ),
			'user_agent'  => substr( (string) ( isset( $server['HTTP_USER_AGENT'] ) ? $server['HTTP_USER_AGENT'] : '' ), 0, self::MAX_UA ),
			'referer'     => isset( $server['HTTP_REFERER'] ) ? self::referer_of( $server['HTTP_REFERER'] ) : null,
			'duration_ms' => (int) round( max( 0, (float) $elapsed ) * 1000 ),
		);
	}
}
