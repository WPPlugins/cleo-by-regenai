<?php
/**
 * Server-pushed configuration.
 *
 * The client pastes ONE secret key. Everything else — the LEADS snippet tag, the
 * excluded paths, the sampling rate, the on/off switch — is fetched from
 * /c/provision and cached locally.
 *
 * That is what makes the custom-domain switch automatic. The server returns the
 * FINISHED script tag rather than its parts, so when a client activates their
 * CNAME the tag changes at the source and this plugin picks it up on its next
 * poll with no action from them. The plugin never learns that custom domains
 * exist, which means it can never disagree with the dashboard about one.
 *
 * Failure policy: a failed poll KEEPS the previous config. Losing config on a
 * transient error would silently stop capture on a working site, which is a far
 * worse failure than running one day on slightly stale settings.
 *
 * The server never has the last word on what runs in a visitor's browser. The
 * site admin's three switches on the settings screen (visitor tag, form
 * capture, Leadpipe) are local options the server cannot change, and each one
 * only ever narrows what the server allows. See tag_src().
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_Config {

	const OPTION_KEY     = 'cleo_secret_key';

	/** Every CLEO site key starts with this (site_integration_key_service.py). */
	const KEY_PREFIX = 'cleo_sk_';
	const OPTION_BASE    = 'cleo_api_base';
	const OPTION_CONFIG  = 'cleo_config';
	const OPTION_FETCHED = 'cleo_config_fetched_at';

	// The last settings check, successful or not: array( 'at' => unix time,
	// 'failures' => consecutive failed checks ). Written on every attempt, so a
	// failing site waits before it asks again instead of asking every minute.
	const OPTION_ATTEMPT = 'cleo_config_attempt';

	// The wait after the first failed check. Each further failure doubles it,
	// up to the normal check-in interval.
	const RETRY_FIRST = 300;

	// The site admin's switches, one array of 1/0 keyed visitor_tag,
	// form_capture and leadpipe. One option, autoloaded once saved, because the
	// tag reads it on every front-end page view. A key not yet saved reads as
	// its default.
	const OPTION_SWITCHES = 'cleo_switches';

	const DEFAULT_BASE  = 'https://collect.regenai.digital';
	const DEFAULT_POLL  = 86400;
	const DEFAULT_BATCH = 1000;

	/** The only path the CLEO visitor tag is served from, on any host. */
	const TAG_PATH = '/c/v1.js';

	/**
	 * CLEO's own domains. The tag may load from one of these or a subdomain of
	 * one, and otherwise only from a subdomain of the site itself.
	 */
	const TAG_DOMAINS = array( 'regenai.digital', 'regencleo.ai' );

	private $store;
	private $http;

	/** Builds the X-Cleo-Llms-State value for each check-in, or null. */
	private $state_header_provider = null;

	public function __construct( $store, callable $http ) {
		$this->store = $store;
		$this->http  = $http;
	}

	public function set_state_header_provider( callable $provider ) {
		$this->state_header_provider = $provider;
	}

	/**
	 * What CLEO publishes as llms.txt for this site: hashes and sizes only,
	 * never the text.
	 *
	 * @return array|null|false The descriptor; null when CLEO says nothing is
	 *                          published (clear the copy); false when the field
	 *                          is missing or malformed (keep the copy as it is:
	 *                          the collector omits it when it cannot read it,
	 *                          and an older cached config never had it).
	 */
	public function llms_descriptor() {
		$config = $this->cached();
		if ( ! is_array( $config ) || ! array_key_exists( 'llms', $config ) ) {
			return false;
		}
		$llms = $config['llms'];
		if ( null === $llms ) {
			return null;
		}
		return Cleo_Llms::valid_descriptor( $llms ) ? array(
			'txt'  => $llms['txt'],
			'full' => isset( $llms['full'] ) ? $llms['full'] : null,
		) : false;
	}

	/**
	 * CLEO's numbers for this site, for the read-only abilities (CLEO-966):
	 * array( 'through' => 'Y-m-d', 'crawlers' => array( '7d' => ..., '28d' => ... ),
	 * 'ai_search' => array|null ). Delivered with the settings check, so reading
	 * them costs no request. Null when never received or malformed.
	 */
	public function insights(): ?array {
		$config = $this->cached();
		$raw    = isset( $config['insights'] ) ? $config['insights'] : null;
		if ( ! is_array( $raw )
			|| ! isset( $raw['through'] ) || ! is_string( $raw['through'] )
			|| ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $raw['through'] )
			|| ! isset( $raw['crawlers'] ) || ! is_array( $raw['crawlers'] )
		) {
			return null;
		}
		return array(
			'through'   => $raw['through'],
			'crawlers'  => $raw['crawlers'],
			'ai_search' => isset( $raw['ai_search'] ) && is_array( $raw['ai_search'] ) ? $raw['ai_search'] : null,
		);
	}

	/**
	 * Vendor versions CLEO asks this site to refuse, as id => list of
	 * [from, below|null] (Cleo_Vendor_Gate). Missing or malformed means none.
	 */
	public function refused_versions(): array {
		$config = $this->cached();
		return isset( $config['refused_versions'] ) ? self::parse_refusals( $config['refused_versions'] ) : array();
	}

	/**
	 * Keep only well-formed entries: `{id: [{from, below?}]}` with lower_snake
	 * ids and dotted numeric versions, `below` above `from` when given. A
	 * dropped entry refuses nothing, and nothing here can allow what the
	 * plugin's own checks refuse.
	 *
	 * @param mixed $raw The `refused_versions` field of the polled config.
	 */
	public static function parse_refusals( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( array_slice( $raw, 0, 32, true ) as $id => $ranges ) {
			if ( ! is_string( $id ) || ! preg_match( '/^[a-z][a-z0-9_]{0,39}$/', $id ) || ! is_array( $ranges ) ) {
				continue;
			}
			foreach ( array_slice( array_values( $ranges ), 0, 50 ) as $range ) {
				$from  = is_array( $range ) && isset( $range['from'] ) ? $range['from'] : null;
				$below = is_array( $range ) && isset( $range['below'] ) ? $range['below'] : null;
				if ( ! self::is_version( $from ) || ( null !== $below && ! self::is_version( $below ) ) ) {
					continue;
				}
				if ( null !== $below && version_compare( $below, $from, '<=' ) ) {
					continue;
				}
				$out[ $id ][] = array( $from, $below );
			}
		}
		return $out;
	}

	private static function is_version( $value ): bool {
		return is_string( $value ) && strlen( $value ) <= 32 && (bool) preg_match( '/^[0-9]+(\.[0-9]+){0,4}$/', $value );
	}

	/**
	 * The llms.txt state header, if one can be built. A failure here must not
	 * stop the check-in, which also carries the visitor tag.
	 */
	private function llms_state_headers() {
		if ( null === $this->state_header_provider ) {
			return array();
		}
		try {
			$value = call_user_func( $this->state_header_provider );
		} catch ( \Throwable $e ) {
			return array();
		}
		return is_string( $value ) && '' !== $value ? array( 'X-Cleo-Llms-State' => $value ) : array();
	}

	public function secret_key() {
		return (string) $this->store->get( self::OPTION_KEY, '' );
	}

	/**
	 * Where this site talks to Cleo. Always over TLS.
	 *
	 * The secret key travels as a request header on every send, so an http base
	 * — a typo, or a stale support instruction — would put a live write
	 * credential on the wire in clear text on every cron tick. A non-https value
	 * is rejected at the settings screen; this is the second line, because the
	 * option can also be set by wp-cli or by a migration from another install.
	 */
	public function api_base() {
		$base = (string) $this->store->get( self::OPTION_BASE, '' );
		$base = '' !== trim( $base ) ? trim( $base ) : self::DEFAULT_BASE;
		$base = rtrim( $base, '/' );

		if ( 0 === stripos( $base, 'http://' ) ) {
			$base = 'https://' . substr( $base, 7 );
		} elseif ( '' !== $base && 0 !== stripos( $base, 'https://' ) ) {
			return self::DEFAULT_BASE;
		}

		return '' !== $base ? $base : self::DEFAULT_BASE;
	}

	public function is_ready() {
		return '' !== $this->secret_key();
	}

	public function logs_endpoint() {
		return $this->api_base() . '/c/logs';
	}

	public function provision_endpoint() {
		return $this->api_base() . '/c/provision';
	}

	private function cached() {
		$config = $this->store->get( self::OPTION_CONFIG, array() );
		return is_array( $config ) ? $config : array();
	}

	// --- what the rest of the plugin asks for -------------------------------

	public function tracking_enabled() {
		$config = $this->cached();
		if ( ! isset( $config['bot_tracking']['enabled'] ) ) {
			// Before the first successful poll, do nothing. Capturing against a
			// server that has never confirmed the key would fill the client's
			// queue with rows that can only ever be rejected.
			return false;
		}
		return (bool) $config['bot_tracking']['enabled'];
	}

	public function batch_max() {
		$config = $this->cached();
		$value  = isset( $config['bot_tracking']['batch_max'] )
			? (int) $config['bot_tracking']['batch_max']
			: self::DEFAULT_BATCH;
		return max( 1, min( self::DEFAULT_BATCH, $value ) );
	}

	public function sample_rate() {
		$config = $this->cached();
		$value  = isset( $config['bot_tracking']['sample_rate'] )
			? (float) $config['bot_tracking']['sample_rate']
			: 1.0;
		return max( 0.0, min( 1.0, $value ) );
	}

	/**
	 * The built-in exclusions plus whatever the server adds.
	 *
	 * Merged rather than replaced, so the server can widen the list but never
	 * narrow it: /wp-admin, /wp-login.php and the rest stay excluded even if a
	 * provisioning response leaves them out.
	 */
	public function exclude_paths() {
		$config = $this->cached();
		$extra  = isset( $config['bot_tracking']['exclude_paths'] )
			? (array) $config['bot_tracking']['exclude_paths']
			: array();
		$paths  = Cleo_Record::default_excludes();
		foreach ( $extra as $path ) {
			if ( is_string( $path ) && 0 === strpos( $path, '/' ) && ! in_array( $path, $paths, true ) ) {
				$paths[] = $path;
			}
		}
		return $paths;
	}

	/**
	 * Whether caches are asked to let AI crawlers through: CLEO's per-site
	 * switch AND the site admin's own (cache_bypass_on()). Either one off is off.
	 */
	public function cache_exclusion_enabled() {
		if ( ! $this->cache_bypass_on() ) {
			return false;
		}
		$config = $this->cached();
		if ( ! isset( $config['bot_tracking']['cache_exclusion'] ) ) {
			return true;
		}
		return (bool) $config['bot_tracking']['cache_exclusion'];
	}

	/**
	 * The AI crawlers caches are asked to skip: CLEO's list when it sent a
	 * usable one (Cleo_Cache::parse_agents), otherwise the built-in list.
	 */
	public function cache_bypass_agents() {
		$config = $this->cached();
		$raw    = isset( $config['bot_tracking']['cache_bypass_agents'] ) ? $config['bot_tracking']['cache_bypass_agents'] : null;
		$agents = Cleo_Cache::parse_agents( $raw );
		return empty( $agents ) ? Cleo_Cache::builtin_user_agents() : $agents;
	}

	public function snippet() {
		$config = $this->cached();
		return isset( $config['snippet'] ) && is_string( $config['snippet'] )
			? $config['snippet']
			: '';
	}

	/**
	 * The script URL out of the provisioned snippet, or '' if there isn't a
	 * usable one.
	 *
	 * The tag is NOT printed as the server sent it. That would make every
	 * client's page trust whatever HTML came back over the wire: a compromised
	 * response, or a successful interception, could put arbitrary JavaScript on
	 * every page of every site running this plugin. Taking only the URL and
	 * rebuilding the tag locally means the worst a bad response can do is point
	 * the script somewhere else, which is a far smaller blast radius — and it is
	 * also what WordPress's output-escaping rule exists to enforce.
	 *
	 * Only https is accepted: the snippet loads on pages we do not control, and
	 * an http src would be a mixed-content warning on a secure site.
	 *
	 * And only the CLEO tag: the path must be /c/v1.js, on a CLEO domain or a
	 * subdomain of this site (the client's own custom domain, for example
	 * go.example.com). So even a tampered response cannot point visitors at a
	 * script on anybody else's server.
	 *
	 * @param string|null $site_host This site's host; read from home_url() when
	 *                               null, and injectable for the tests.
	 */
	public function snippet_src( $site_host = null ) {
		$snippet = $this->snippet();
		if ( '' === $snippet ) {
			return '';
		}
		if ( ! preg_match( '/\ssrc=["\']([^"\']+)["\']/i', $snippet, $matches ) ) {
			return '';
		}

		// Plain URL characters only (RFC 3986), and esc_url_raw() must hand the
		// URL back unchanged. WordPress rewrites or drops backslashes, whitespace,
		// control and non-ASCII bytes, and PHP's parser and a browser can read
		// such a URL as different hosts, so the string checked below has to be
		// byte for byte the string WordPress enqueues.
		$raw = trim( $matches[1] );
		if ( preg_match( '/[^A-Za-z0-9\-._~:\/?#\[\]@!$&\'()*+,;=%]/', $raw ) ) {
			return '';
		}
		$url = esc_url_raw( $raw );
		if ( '' === $url || $raw !== $url || 0 !== stripos( $url, 'https://' ) ) {
			return '';
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || isset( $parts['port'] ) || isset( $parts['user'] ) || isset( $parts['fragment'] )
			|| ! isset( $parts['path'] ) || self::TAG_PATH !== $parts['path'] ) {
			return '';
		}
		if ( null === $site_host ) {
			$site_host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		}
		if ( ! self::tag_host_allowed( isset( $parts['host'] ) ? $parts['host'] : '', $site_host ) ) {
			return '';
		}
		return $url;
	}

	/**
	 * May the visitor tag load from $host on the site at $site_host?
	 *
	 * A CLEO domain or anything beneath one, or a strict subdomain of the site
	 * with any leading www. removed, so www.example.com accepts go.example.com.
	 * Matched on a dot boundary, so notregenai.digital is not regenai.digital.
	 */
	public static function tag_host_allowed( $host, $site_host ) {
		$host = strtolower( rtrim( (string) $host, '.' ) );
		// Letters, digits, dots and hyphens only (punycode included). Anything
		// else, a percent-escape above all, is a host PHP and a browser can
		// read differently.
		if ( '' === $host || ! preg_match( '/^[a-z0-9.-]+$/', $host ) ) {
			return false;
		}
		foreach ( self::TAG_DOMAINS as $domain ) {
			if ( $host === $domain || self::ends_with( $host, '.' . $domain ) ) {
				return true;
			}
		}
		$site = strtolower( rtrim( (string) $site_host, '.' ) );
		if ( 0 === strpos( $site, 'www.' ) ) {
			$site = substr( $site, 4 );
		}
		return '' !== $site && false !== strpos( $site, '.' ) && self::ends_with( $host, '.' . $site );
	}

	private static function ends_with( $haystack, $needle ) {
		$length = strlen( $needle );
		return strlen( $haystack ) > $length && substr( $haystack, -$length ) === $needle;
	}

	// --- the site admin's switches -------------------------------------------

	/** Load the CLEO visitor tag at all. On unless the admin turned it off. */
	public function visitor_tag_on() {
		return $this->local_switch( 'visitor_tag', 1 );
	}

	/** Let the tag capture the site's own forms. On unless turned off. */
	public function form_capture_on() {
		return $this->local_switch( 'form_capture', 1 );
	}

	/**
	 * Let AI crawlers skip WP Rocket's cache. On unless the admin turned it
	 * off: anyone can send a crawler's name, so a site under load can stop
	 * those requests reaching WordPress at the cost of counting them.
	 */
	public function cache_bypass_on() {
		return $this->local_switch( 'cache_bypass', 1 );
	}

	/** Let the tag load Leadpipe. OFF until the admin turns it on. */
	public function leadpipe_on() {
		return $this->local_switch( 'leadpipe', 0 );
	}

	private function local_switch( $name, $default ) {
		$switches = $this->store->get( self::OPTION_SWITCHES, array() );
		return is_array( $switches ) && isset( $switches[ $name ] )
			? (bool) (int) $switches[ $name ]
			: (bool) $default;
	}

	/**
	 * What the CLEO account has switched on for this site, as last reported:
	 * true, false, or null when the server has not said (an older server, or no
	 * successful poll yet). Shown on the settings screen and nowhere else; the
	 * tag asks the server again on every page view.
	 *
	 * @param string $feature 'form_capture' or 'lead_profile'.
	 */
	public function account_has( $feature ) {
		$config = $this->cached();
		if ( ! isset( $config['leads'] ) || ! is_array( $config['leads'] ) || ! isset( $config['leads'][ $feature ] ) ) {
			return null;
		}
		return (bool) $config['leads'][ $feature ];
	}

	/**
	 * What the settings screen says about one of the three switches.
	 *
	 * 'off_here'       the admin switched it off on this site
	 * 'not_in_account' visitor tag only: the CLEO account has no tag for this site
	 * 'blocked'        visitor tag only: the address CLEO sent is not allowed
	 * 'needs_tag'      form capture or Leadpipe while the tag is not loading
	 * 'off_in_account' allowed here, not active for this site in the CLEO account
	 * 'unknown'        allowed here, and the server has not said yet
	 * 'on'             running
	 *
	 * @param string      $feature   'visitor_tag', 'form_capture' or 'lead_profile'.
	 * @param string|null $site_host See snippet_src().
	 */
	public function switch_status( $feature, $site_host = null ) {
		if ( 'visitor_tag' === $feature ) {
			if ( ! $this->visitor_tag_on() ) {
				return 'off_here';
			}
			if ( '' === $this->snippet() ) {
				return 'not_in_account';
			}
			return '' === $this->snippet_src( $site_host ) ? 'blocked' : 'on';
		}

		$local = 'form_capture' === $feature ? $this->form_capture_on() : $this->leadpipe_on();
		if ( ! $local ) {
			return 'off_here';
		}
		if ( '' === $this->tag_src( $site_host ) ) {
			return 'needs_tag';
		}
		$account = $this->account_has( $feature );
		if ( null === $account ) {
			return 'unknown';
		}
		return $account ? 'on' : 'off_in_account';
	}

	/**
	 * The script URL to enqueue, or '' for no tag at all.
	 *
	 * The admin's form-capture and Leadpipe switches travel on the URL as fc and
	 * lp, which the tag reads from its own src: 0 means never, whatever the
	 * server says; 1 leaves the decision to the CLEO account. Both are always
	 * written, so Leadpipe stays off on a plugin-installed tag unless the admin
	 * said yes here.
	 *
	 * @param string|null $site_host See snippet_src().
	 */
	public function tag_src( $site_host = null ) {
		if ( ! $this->visitor_tag_on() ) {
			return '';
		}
		$src = $this->snippet_src( $site_host );
		if ( '' === $src ) {
			return '';
		}
		$separator = false === strpos( $src, '?' ) ? '?' : '&';
		return $src . $separator . 'fc=' . ( $this->form_capture_on() ? '1' : '0' )
			. '&lp=' . ( $this->leadpipe_on() ? '1' : '0' );
	}

	public function poll_after() {
		$config = $this->cached();
		$value  = isset( $config['poll_after_seconds'] )
			? (int) $config['poll_after_seconds']
			: self::DEFAULT_POLL;
		// While llms.txt serving is on, check in at least every 15 minutes, as the
		// settings screen and readme promise, whatever an older server says.
		$switches = Cleo_Capabilities::read_switches( $this->store );
		if ( ! empty( $switches[ Cleo_Llms::FEATURE ] ) ) {
			$value = min( $value, Cleo_Llms::RETRY_AFTER );
		}
		// Floor of 5 minutes so a bad server value cannot turn every page load
		// into a provisioning request.
		return max( 300, $value );
	}

	public function fetched_at() {
		return (int) $this->store->get( self::OPTION_FETCHED, 0 );
	}

	/** The last check-in attempt: array( 'at' => int, 'failures' => int ). */
	public function last_attempt() {
		$attempt = $this->store->get( self::OPTION_ATTEMPT, array() );
		return array(
			'at'       => is_array( $attempt ) && isset( $attempt['at'] ) ? (int) $attempt['at'] : 0,
			'failures' => is_array( $attempt ) && isset( $attempt['failures'] ) ? max( 0, (int) $attempt['failures'] ) : 0,
		);
	}

	/**
	 * How long to wait after $failures failed check-ins in a row: 5 minutes,
	 * then doubling, never longer than the normal interval. A revoked key
	 * settles at one check a day instead of 1,440.
	 */
	public function retry_after( $failures ) {
		$doublings = min( 20, max( 0, (int) $failures - 1 ) );
		return (int) min( $this->poll_after(), self::RETRY_FIRST * ( 2 ** $doublings ) );
	}

	/**
	 * Is a check-in due? Measured from the last success while the last check
	 * worked, and from the last attempt with a growing wait after a failure.
	 */
	public function is_stale( $now = null ) {
		$now     = null === $now ? time() : (int) $now;
		$attempt = $this->last_attempt();
		if ( $attempt['failures'] > 0 ) {
			// A clock set backwards must not postpone the next check for ever.
			return $now < $attempt['at'] || ( $now - $attempt['at'] ) >= $this->retry_after( $attempt['failures'] );
		}
		return ( $now - $this->fetched_at() ) >= $this->poll_after();
	}

	/**
	 * The key was rejected, by a check-in or by a send. Stop capture, since
	 * every row captured now could only be rejected too, and make a check-in
	 * due on the backoff schedule so a key that works again is noticed. The
	 * next successful check-in turns capture back on.
	 */
	public function key_rejected( $now = null ) {
		$now = null === $now ? time() : (int) $now;
		$this->store->set( 'cleo_auth_failed', 1 );
		$this->force_disable();
		$attempt = $this->last_attempt();
		if ( 0 === $attempt['failures'] ) {
			$this->store->set(
				self::OPTION_ATTEMPT,
				array(
					'at'       => $now,
					'failures' => 1,
				)
			);
		}
	}

	/**
	 * Immediately stop capture, in response to a control directive.
	 *
	 * Writes through the cached config rather than a separate flag so there is
	 * one place that answers "are we capturing", and so the next successful poll
	 * naturally restores service once the incident is over.
	 */
	public function force_disable() {
		$config = $this->cached();
		if ( ! isset( $config['bot_tracking'] ) || ! is_array( $config['bot_tracking'] ) ) {
			$config['bot_tracking'] = array();
		}
		$config['bot_tracking']['enabled'] = false;
		$this->store->set( self::OPTION_CONFIG, $config );
	}

	/**
	 * What this install can actually see, reported to cleo on each poll.
	 *
	 * Only code running inside this WordPress install can tell which caching
	 * layer is active, so the plugin is the only thing that can answer this —
	 * and the dashboard needs the answer, or it would present a cached site's
	 * partial counts as if they were complete.
	 */
	private function coverage_headers() {
		$coverage = $this->store->get( 'cleo_coverage', array() );
		if ( ! is_array( $coverage ) || empty( $coverage['coverage'] ) ) {
			return array();
		}
		$headers = array( 'X-Cleo-Coverage' => (string) $coverage['coverage'] );
		if ( ! empty( $coverage['layer'] ) ) {
			$headers['X-Cleo-Cache-Layer'] = (string) $coverage['layer'];
		}
		return $headers;
	}

	/**
	 * Poll the server. Returns true only if fresh config was stored. Every
	 * attempt is recorded, so is_stale() backs off after a failure.
	 */
	public function refresh( $now = null ) {
		$now = null === $now ? time() : (int) $now;

		if ( ! $this->is_ready() ) {
			return false;
		}

		// Read before fetching: a 401 inside fetch() records an attempt of its
		// own through key_rejected(), and this one replaces it.
		$attempt = $this->last_attempt();
		$ok      = $this->fetch( $now );
		$this->store->set(
			self::OPTION_ATTEMPT,
			array(
				'at'       => $now,
				'failures' => $ok ? 0 : $attempt['failures'] + 1,
			)
		);
		return $ok;
	}

	private function fetch( $now ) {
		try {
			$response = call_user_func(
				$this->http,
				$this->provision_endpoint(),
				array(
					'method'   => 'GET',
					'timeout'  => 15,
					'blocking' => true,
					'headers'  => array_merge(
						array( 'X-Cleo-Key' => $this->secret_key() ),
						$this->coverage_headers(),
						$this->llms_state_headers()
					),
				)
			);

			if ( is_wp_error( $response ) ) {
				return false;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( 401 === $code ) {
				// refresh() records this attempt as a failure right after.
				$this->key_rejected( $now );
				return false;
			}
			if ( 200 !== $code ) {
				return false;
			}

			$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			if ( ! is_array( $body ) ) {
				return false;
			}

			// The collector leaves `insights` out when it could not read them
			// (CLEO-966): keep the copy we had rather than lose it for a day.
			$previous = $this->cached();
			if ( ! array_key_exists( 'insights', $body ) && isset( $previous['insights'] ) ) {
				$body['insights'] = $previous['insights'];
			}

			$this->store->set( self::OPTION_CONFIG, $body );
			$this->store->set( self::OPTION_FETCHED, $now );
			$this->store->set( 'cleo_auth_failed', 0 );
			return true;
		} catch ( \Throwable $e ) {
			// Keep whatever we had. See the failure policy in the class docblock.
			return false;
		}
	}
}
