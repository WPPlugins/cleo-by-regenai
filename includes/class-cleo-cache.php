<?php
/**
 * Full-page cache detection, AI crawler cache exclusion, and honest coverage.
 *
 * The capture hook only fires if PHP runs, and a full-page cache serves HTML
 * without running PHP. Crawler traffic is the ideal cache-hit profile
 * (anonymous, cookie-less GETs), so on a cached site most AI crawler visits
 * never reach this plugin. What each cache allows:
 *
 * - **WP Rocket** decides from its own config file and .htaccess rules, which
 *   it rebuilds from the `rocket_cache_reject_ua` filter. Adding the filter is
 *   not enough: WP Rocket must be asked to rebuild, which is what its own
 *   helper plugins do (flush_rocket_htaccess() and rocket_generate_config_file()).
 *   We call those public functions; we never write its files or settings. Each
 *   name is sent as `.*(?i:Name)` because its .htaccess rule is anchored at the
 *   start of the user agent, and AI crawlers' user agents start "Mozilla/5.0".
 * - **LiteSpeed Cache and W3 Total Cache** serve a cached page from the web
 *   server or from their own early drop-in, before any plugin loads. Nothing a
 *   plugin does at runtime changes that. Each has its own "do not cache these
 *   user agents" setting that also stops serving cached pages to them (a
 *   server-level no-cache rule in LiteSpeed; the read check and rewrite rules
 *   in W3 Total Cache). Only the site's admin may change it, so we read it,
 *   and whether page caching is on, and report full coverage only when it
 *   already skips every crawler on our list.
 * - **WP Super Cache** checks its "Rejected User Agents" only before saving a
 *   page, never before serving one, so no setting lets a crawler past a cached
 *   page. We read whether page caching is on, nothing more.
 * - **WP Engine and Kinsta** cache above WordPress entirely.
 *
 * Coverage is reported to CLEO as "partial" whenever cached crawler visits
 * cannot be counted, so the dashboard never presents a lower bound as complete.
 *
 * Named AI crawlers only. Plain search crawlers would multiply the client's
 * uncached render load for traffic the AI panel does not report on.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_Cache {

	/**
	 * What WP Rocket holds of ours: `held` (fingerprint of the list its files
	 * were last seen to carry), `checked` (when that was confirmed), and
	 * `failed` / `failed_at` (a list a rebuild did not get into its files).
	 * Absent when it holds nothing of ours.
	 */
	const OPTION_ROCKET = 'cleo_cache_rocket';

	/** How often WP Rocket's files are re-read to confirm they still hold the list. */
	const ROCKET_CHECK_EVERY = HOUR_IN_SECONDS;

	/** How long to wait before retrying a rebuild that did not take. */
	const ROCKET_RETRY_AFTER = HOUR_IN_SECONDS;

	/**
	 * Caches whose own user-agent setting, which we read, also stops them
	 * serving cached pages to those agents.
	 */
	const SELF_EXCLUDING = array( 'litespeed', 'w3-total-cache' );

	/** Most names CLEO may send. A list this long is a bug, not a crawler roster. */
	const MAX_AGENTS = 64;

	/**
	 * Real browser user agents. A name found in any of them is refused, so a
	 * bad server list can never switch caching off for real visitors.
	 */
	const BROWSER_SAMPLES = array(
		'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
		'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0',
		'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15',
		'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1',
		'Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0',
		'Mozilla/5.0 (Linux; Android 14; SM-S918B) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/26.0 Chrome/122.0.0.0 Mobile Safari/537.36',
		'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36 OPR/86.0.0.0',
	);

	/** Whether our WP Rocket filter adds names on this request. */
	private static $rocket_on = false;

	/** The names in force on this request. */
	private static $agents = array();

	/**
	 * The built-in list, used when CLEO has not sent one.
	 *
	 * The same list as CACHE_BYPASS_AGENTS in SEO/backend/collector/agentclass.py
	 * (test_bot_ingest_endpoint.py fails when they differ). CLEO sends its
	 * current list on each check-in, so a new crawler needs no plugin release.
	 */
	public static function builtin_user_agents() {
		return array(
			'ChatGPT-User',
			'Claude-User',
			'Perplexity-User',
			'Gemini-User',
			'Google-Agent',
			'DuckAssistBot',
			'MistralAI-User',
			'Grok-DeepSearch',
			'DeepSeekBot',
			'Deepseek',
			'Claude-SearchBot',
			'OAI-SearchBot',
			'PerplexityBot',
			'YouBot',
			'Google-CloudVertexBot',
			'GrokBot',
			'xAI-Grok',
			'xAI-Bot',
			'Amazonbot',
			'GPTBot',
			'ClaudeBot',
			'anthropic-ai',
			'CCBot',
			'Bytespider',
			'Meta-ExternalAgent',
			'FacebookBot',
			'cohere-ai',
			'Timpibot',
			'omgili',
			'Diffbot',
			'img2dataset',
		);
	}

	/**
	 * The well-formed names from CLEO's list, or an empty array.
	 *
	 * Names end up inside WP Rocket's regex and .htaccess, where one stray
	 * character could break the site, so only letters, digits and hyphens are
	 * kept, and nothing a real browser sends.
	 *
	 * @param mixed $raw The `cache_bypass_agents` field of the polled config.
	 */
	public static function parse_agents( $raw ) {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out  = array();
		$seen = array();
		foreach ( array_slice( array_values( $raw ), 0, self::MAX_AGENTS ) as $name ) {
			// \z, not $: $ also matches before a final newline, and a newline in
			// .htaccess would split the rule and could take the site down.
			if ( ! is_string( $name ) || ! preg_match( '/^[A-Za-z][A-Za-z0-9-]{3,39}\z/', $name ) ) {
				continue;
			}
			$key = strtolower( $name );
			if ( isset( $seen[ $key ] ) || self::in_browser_agent( $key ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$out[]        = $name;
		}
		return $out;
	}

	private static function in_browser_agent( $lower_name ) {
		foreach ( self::BROWSER_SAMPLES as $sample ) {
			if ( false !== strpos( strtolower( $sample ), $lower_name ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Which caching layer is active, if any.
	 *
	 * @param array $flags Injected detection facts, so this is testable without
	 *                     WordPress: keys are constant/class/function names.
	 */
	public static function detect( array $flags ) {
		if ( ! empty( $flags['WP_ROCKET_VERSION'] ) ) {
			return 'wp-rocket';
		}
		if ( ! empty( $flags['LSCWP_V'] ) ) {
			return 'litespeed';
		}
		if ( ! empty( $flags['W3TC'] ) ) {
			return 'w3-total-cache';
		}
		if ( ! empty( $flags['WPCACHEHOME'] ) ) {
			return 'wp-super-cache';
		}
		if ( ! empty( $flags['WPE_APIKEY'] ) ) {
			return 'wp-engine';
		}
		if ( ! empty( $flags['KINSTAMU_VERSION'] ) ) {
			return 'kinsta';
		}
		return '';
	}

	/**
	 * Coverage state reported back to CLEO and shown in the dashboard.
	 *
	 * full     no page cache in play, page caching is off, or the cache already
	 *          skips every crawler on the list
	 * partial  a cache can serve crawlers pages we therefore cannot see
	 *
	 * @param string $layer  What detect() returned.
	 * @param array  $state  `page_cache` (true, false, or null for unknown) and
	 *                       `rejects` (the user-agent fragments the cache skips
	 *                       for cached hits), from layer_state().
	 * @param array  $agents The crawler names in force.
	 */
	public static function coverage( $layer, array $state, array $agents ) {
		if ( '' === $layer ) {
			return 'full';
		}
		if ( isset( $state['page_cache'] ) && false === $state['page_cache'] ) {
			return 'full';
		}
		$rejects = isset( $state['rejects'] ) && is_array( $state['rejects'] ) ? $state['rejects'] : array();
		return self::covers( $rejects, $agents ) ? 'full' : 'partial';
	}

	/**
	 * True when every name is skipped by some rule: a rule that is part of the
	 * name matches every user agent containing the name. Case-insensitive, as
	 * all four caches match.
	 */
	public static function covers( array $rejects, array $agents ) {
		if ( empty( $agents ) ) {
			return false;
		}
		foreach ( $agents as $agent ) {
			$hit = false;
			foreach ( $rejects as $rule ) {
				$rule = is_string( $rule ) ? trim( $rule ) : '';
				if ( '' !== $rule && false !== stripos( (string) $agent, $rule ) ) {
					$hit = true;
					break;
				}
			}
			if ( ! $hit ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Merge our entries into an existing exclusion list. Additive and
	 * idempotent: a client's own rules are never clobbered.
	 */
	public static function merge_exclusions( array $existing, array $ours ) {
		$merged = $existing;
		foreach ( $ours as $agent ) {
			if ( ! in_array( $agent, $merged, true ) ) {
				$merged[] = $agent;
			}
		}
		return $merged;
	}

	/** The form WP Rocket needs: unanchored and case-insensitive. */
	public static function rocket_entries( array $agents ) {
		return array_map(
			function ( $agent ) {
				return '.*(?i:' . $agent . ')';
			},
			$agents
		);
	}

	/** Identifies a list WP Rocket was rebuilt with; '' for no list. */
	public static function fingerprint( array $agents ) {
		return empty( $agents ) ? '' : md5( implode( '|', self::rocket_entries( $agents ) ) );
	}

	/**
	 * Register the runtime part on this request: the names in force, and our
	 * WP Rocket filter so any rebuild (ours, a settings save, an update)
	 * includes them.
	 *
	 * @param array $agents  The crawler names in force.
	 * @param bool  $exclude Whether CLEO asks caches to skip them.
	 */
	public static function register( array $agents, $exclude ) {
		self::$agents    = $agents;
		self::$rocket_on = (bool) $exclude;
		add_filter( 'rocket_cache_reject_ua', array( __CLASS__, 'filter_rocket' ) );
	}

	/** The `rocket_cache_reject_ua` callback. */
	public static function filter_rocket( $uas ) {
		if ( ! self::$rocket_on || empty( self::$agents ) ) {
			return $uas;
		}
		return self::merge_exclusions( (array) $uas, self::rocket_entries( self::$agents ) );
	}

	/** The stored WP Rocket state, normalised. */
	public static function rocket_state( $store ) {
		$raw = $store->get( self::OPTION_ROCKET, array() );
		$raw = is_array( $raw ) ? $raw : array();
		return array(
			'held'      => isset( $raw['held'] ) ? (string) $raw['held'] : '',
			'checked'   => isset( $raw['checked'] ) ? (int) $raw['checked'] : 0,
			'failed'    => isset( $raw['failed'] ) ? (string) $raw['failed'] : '',
			'failed_at' => isset( $raw['failed_at'] ) ? (int) $raw['failed_at'] : 0,
		);
	}

	/**
	 * Make WP Rocket's files carry the wanted list, and record only what they
	 * are seen to carry. Run by an administrator's wp-admin request and by the
	 * scheduled task, never on a visitor's request.
	 *
	 * The files are read back rather than trusted: .htaccess may not be
	 * writable, WP Rocket rebuilds them itself (its own updates run before our
	 * filter is registered), and on multisite one .htaccess is shared by every
	 * blog. A held list is re-read hourly; a rebuild that did not take is
	 * retried hourly, so a broken site is not rewritten every minute.
	 *
	 * Not from WP-CLI: WP Rocket skips its .htaccess there ($is_apache is
	 * false). The next web request does it.
	 *
	 * @param object   $store Cleo_Store.
	 * @param array    $want  The names WP Rocket should hold; empty for none.
	 * @param int|null $now   Current time, for tests.
	 */
	public static function sync_rocket( $store, array $want, $now = null ) {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return;
		}
		$now    = null === $now ? time() : (int) $now;
		$state  = self::rocket_state( $store );
		$wanted = self::fingerprint( $want );
		// Nothing of ours anywhere: most sites, on every scheduled tick. Stop
		// without a delete, so the read above is the only query.
		$nothing_held = '' === $state['held'] && '' === $state['failed'];

		if ( ! self::rocket_loaded() ) {
			// WP Rocket rebuilds on its own activation with our filter in
			// place, so forget what it held and look again then.
			if ( ! $nothing_held ) {
				$store->delete( self::OPTION_ROCKET );
			}
			return;
		}
		if ( '' === $wanted ) {
			if ( ! $nothing_held ) {
				self::rocket_rebuild();
				$store->delete( self::OPTION_ROCKET );
			}
			return;
		}
		if ( $state['held'] === $wanted && $now - $state['checked'] < self::ROCKET_CHECK_EVERY ) {
			return;
		}
		if ( $state['failed'] === $wanted && $now - $state['failed_at'] < self::ROCKET_RETRY_AFTER ) {
			return;
		}
		if ( $state['held'] !== $wanted || ! self::rocket_files_hold( $want ) ) {
			self::rocket_rebuild();
			if ( ! self::rocket_files_hold( $want ) ) {
				$store->set(
					self::OPTION_ROCKET,
					array(
						'failed'    => $wanted,
						'failed_at' => $now,
					),
					true
				);
				return;
			}
		}
		$store->set(
			self::OPTION_ROCKET,
			array(
				'held'    => $wanted,
				'checked' => $now,
			),
			true
		);
	}

	/**
	 * Deactivation: take our names out of WP Rocket's files on this blog.
	 *
	 * From WP-CLI only the config file is rebuilt (see sync_rocket()), and a
	 * leftover .htaccess line then only sends AI crawlers to WP Rocket's PHP
	 * cache instead of the static file; WP Rocket drops it at its next rebuild.
	 * Deleting the plugin's files without deactivating it leaves the names in
	 * place the same way.
	 *
	 * @param object $store Cleo_Store.
	 */
	public static function release_rocket( $store ) {
		self::$rocket_on = false;
		$state           = self::rocket_state( $store );
		if ( ( '' !== $state['held'] || '' !== $state['failed'] ) && self::rocket_loaded() ) {
			self::rocket_rebuild();
		}
		$store->delete( self::OPTION_ROCKET );
	}

	private static function rocket_loaded() {
		return function_exists( 'flush_rocket_htaccess' ) && function_exists( 'rocket_generate_config_file' ) && function_exists( 'get_rocket_config_file' );
	}

	/** WP Rocket's documented rebuild, as its own helper plugins call it. */
	private static function rocket_rebuild() {
		flush_rocket_htaccess();
		rocket_generate_config_file();
	}

	/**
	 * Whether WP Rocket's files for this site carry every entry: each config
	 * file, and .htaccess when WP Rocket serves from it (Apache, its block
	 * present).
	 *
	 * @param array $agents The crawler names wanted.
	 */
	private static function rocket_files_hold( array $agents ) {
		$entries = self::rocket_entries( $agents );
		$config  = get_rocket_config_file();
		$paths   = is_array( $config ) && isset( $config[0] ) && is_array( $config[0] ) ? $config[0] : array();
		if ( empty( $paths ) ) {
			return false;
		}
		foreach ( $paths as $path ) {
			$text = is_string( $path ) && is_readable( $path ) ? (string) file_get_contents( $path ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file WP Rocket wrote.
			if ( ! self::has_all( $text, $entries ) ) {
				return false;
			}
		}
		if ( empty( $GLOBALS['is_apache'] ) ) {
			return true;
		}
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$htaccess = get_home_path() . '.htaccess';
		$text     = is_readable( $htaccess ) ? (string) file_get_contents( $htaccess ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the site's own .htaccess, read only.
		return false === strpos( $text, '# BEGIN WP Rocket' ) || self::has_all( $text, $entries );
	}

	private static function has_all( $text, array $entries ) {
		foreach ( $entries as $entry ) {
			if ( false === strpos( $text, $entry ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * What the active cache does with crawlers, read without changing it.
	 *
	 * @param string $layer       What detect() returned.
	 * @param array  $agents      The crawler names in force.
	 * @param bool   $exclude     Whether CLEO asks caches to skip them.
	 * @param string $rocket_held The fingerprint WP Rocket's files were seen to carry.
	 */
	public static function layer_state( $layer, array $agents, $exclude, $rocket_held ) {
		$state = array(
			'page_cache' => null,
			'rejects'    => array(),
		);
		try {
			switch ( $layer ) {
				case 'wp-rocket':
					if ( $exclude && '' !== (string) $rocket_held && self::fingerprint( $agents ) === $rocket_held ) {
						$state['rejects'] = $agents;
					}
					break;

				case 'litespeed':
					// Its page cache lives in a LiteSpeed web server or the
					// QUIC.cloud CDN; LiteSpeed Cache's own check found neither.
					if ( defined( 'LITESPEED_SERVER_TYPE' ) && 'NONE' === LITESPEED_SERVER_TYPE && ! defined( 'LITESPEED_ALLOWED' ) ) {
						$state['page_cache'] = false;
						break;
					}
					// LiteSpeed Cache's public read API. An unanswered filter
					// returns the id itself, which reads as unknown.
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own read API, answered by that plugin.
					$on = apply_filters( 'litespeed_conf', 'cache' );
					if ( 'cache' !== $on ) {
						$state['page_cache'] = (bool) $on;
					}
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- as above.
					$state['rejects'] = self::lines( apply_filters( 'litespeed_conf', 'cache-exc_useragents' ), 'cache-exc_useragents' );
					break;

				case 'w3-total-cache':
					if ( class_exists( '\W3TC\Dispatcher' ) && method_exists( '\W3TC\Dispatcher', 'config' ) ) {
						$w3tc = \W3TC\Dispatcher::config();
						if ( is_object( $w3tc ) && method_exists( $w3tc, 'get_boolean' ) ) {
							$state['page_cache'] = (bool) $w3tc->get_boolean( 'pgcache.enabled' );
							$state['rejects']    = self::lines( $w3tc->get_array( 'pgcache.reject.ua' ), '' );
						}
					}
					break;

				case 'wp-super-cache':
					// A global from WP Super Cache's own wp-cache-config.php. Its
					// rejected user agents are not read: they only stop saving.
					if ( isset( $GLOBALS['cache_enabled'] ) ) {
						$state['page_cache'] = (bool) $GLOBALS['cache_enabled'];
					}
					break;
			}
		} catch ( \Throwable $e ) {
			// Reading another plugin's settings must never break the site; an
			// unreadable cache counts as caching with no exclusions.
			return array(
				'page_cache' => null,
				'rejects'    => array(),
			);
		}
		return $state;
	}

	/** A list setting as an array of strings; `$unanswered` reads as empty. */
	private static function lines( $value, $unanswered ) {
		if ( is_string( $value ) ) {
			if ( '' !== $unanswered && $unanswered === $value ) {
				return array();
			}
			$value = preg_split( '/[\r\n]+/', $value );
		}
		return is_array( $value ) ? array_values( array_filter( $value, 'is_string' ) ) : array();
	}
}
