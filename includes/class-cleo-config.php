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
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_Config {

	const OPTION_KEY     = 'cleo_secret_key';
	const OPTION_BASE    = 'cleo_api_base';
	const OPTION_CONFIG  = 'cleo_config';
	const OPTION_FETCHED = 'cleo_config_fetched_at';

	const DEFAULT_BASE  = 'https://collect.regenai.digital';
	const DEFAULT_POLL  = 86400;
	const DEFAULT_BATCH = 1000;

	private $store;
	private $http;

	public function __construct( $store, callable $http ) {
		$this->store = $store;
		$this->http  = $http;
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

	public function exclude_paths() {
		$config = $this->cached();
		$paths  = isset( $config['bot_tracking']['exclude_paths'] )
			? (array) $config['bot_tracking']['exclude_paths']
			: array();
		return empty( $paths ) ? Cleo_Record::default_excludes() : $paths;
	}

	public function cache_exclusion_enabled() {
		$config = $this->cached();
		if ( ! isset( $config['bot_tracking']['cache_exclusion'] ) ) {
			return true;
		}
		return (bool) $config['bot_tracking']['cache_exclusion'];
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
	 */
	public function snippet_src() {
		$snippet = $this->snippet();
		if ( '' === $snippet ) {
			return '';
		}
		if ( ! preg_match( '/\ssrc=["\']([^"\']+)["\']/i', $snippet, $matches ) ) {
			return '';
		}

		$url = esc_url_raw( trim( $matches[1] ) );
		if ( '' === $url || 0 !== stripos( $url, 'https://' ) ) {
			return '';
		}
		return $url;
	}

	public function poll_after() {
		$config = $this->cached();
		$value  = isset( $config['poll_after_seconds'] )
			? (int) $config['poll_after_seconds']
			: self::DEFAULT_POLL;
		// Floor of 5 minutes so a bad server value cannot turn every page load
		// into a provisioning request.
		return max( 300, $value );
	}

	public function fetched_at() {
		return (int) $this->store->get( self::OPTION_FETCHED, 0 );
	}

	public function is_stale( $now = null ) {
		$now = null === $now ? time() : (int) $now;
		return ( $now - $this->fetched_at() ) >= $this->poll_after();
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
	 * Poll the server. Returns true only if fresh config was stored.
	 */
	public function refresh( $now = null ) {
		$now = null === $now ? time() : (int) $now;

		if ( ! $this->is_ready() ) {
			return false;
		}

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
						$this->coverage_headers()
					),
				)
			);

			if ( is_wp_error( $response ) ) {
				return false;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( 401 === $code ) {
				$this->store->set( 'cleo_auth_failed', 1 );
				return false;
			}
			if ( 200 !== $code ) {
				return false;
			}

			$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			if ( ! is_array( $body ) ) {
				return false;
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
