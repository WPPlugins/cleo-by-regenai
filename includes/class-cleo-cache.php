<?php
/**
 * Full-page cache detection and AI crawler cache exclusion.
 *
 * This is the single biggest correctness problem the plugin has, so it is worth
 * stating plainly: the capture hook only fires if PHP runs, and a full-page
 * cache serves HTML without running PHP. WP Rocket, LiteSpeed Cache, W3 Total
 * Cache, WP Super Cache and the built-in caches on most managed WordPress hosts
 * all do this by default. Crawler traffic is the ideal cache-hit profile —
 * anonymous, cookie-less GETs — so without this class the plugin would miss most
 * of exactly the traffic it exists to measure.
 *
 * The fix is to tell the caching layer not to serve named AI crawlers from
 * cache, so their requests reach PHP and get counted.
 *
 * Two deliberate limits:
 *
 * 1. **Named AI crawlers only.** Excluding every bot would hand the client's
 *    server a large uncached render load for traffic the product does not even
 *    report on. This is the client's CPU, not ours.
 * 2. **Server-level caches cannot be reached from here.** Nginx FastCGI cache,
 *    Varnish and host edge caches are outside WordPress entirely. Those sites
 *    get partial coverage, which is reported honestly rather than hidden.
 *
 * Nothing here is persisted into another plugin's stored settings. The exclusion
 * is registered as a runtime filter on each request, so deactivating this plugin
 * removes it with no cleanup step and no chance of a stale rule surviving. That
 * was the point of doing it this way: a leftover entry in someone's caching
 * configuration is a mystery variable for whoever debugs their cache next.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_Cache {

	/**
	 * User-agent fragments excluded from cache.
	 *
	 * Intentionally short and AI-only. Search crawlers are omitted: Googlebot
	 * alone would multiply the uncached load for a category the AI panel does
	 * not report on.
	 */
	public static function crawler_user_agents() {
		return array(
			'GPTBot',
			'ChatGPT-User',
			'OAI-SearchBot',
			'ClaudeBot',
			'Claude-User',
			'Claude-SearchBot',
			'anthropic-ai',
			'PerplexityBot',
			'Perplexity-User',
			'Google-Extended',
			'CCBot',
			'Bytespider',
			'meta-externalagent',
			'Applebot-Extended',
			'cohere-ai',
			'DuckAssistBot',
		);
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
	 * Can we actually apply an exclusion to this layer?
	 *
	 * WP Engine and Kinsta cache above WordPress, so a plugin cannot change
	 * their behaviour. Saying so is what keeps the coverage report honest.
	 */
	public static function is_controllable( $layer ) {
		return in_array(
			$layer,
			array( 'wp-rocket', 'litespeed', 'w3-total-cache', 'wp-super-cache' ),
			true
		);
	}

	/**
	 * Coverage state reported back to cleo and shown in the dashboard.
	 *
	 * full     no page cache in play, or exclusion applied successfully
	 * partial  a cache is serving pages we therefore cannot see
	 * unknown  not yet determined
	 */
	public static function coverage( $layer, $exclusion_applied ) {
		if ( '' === $layer ) {
			return 'full';
		}
		if ( self::is_controllable( $layer ) && $exclusion_applied ) {
			return 'full';
		}
		return 'partial';
	}

	/**
	 * Merge our crawler list into an existing exclusion list.
	 *
	 * Additive and idempotent. A client's own rules are never clobbered, and
	 * applying twice does not duplicate entries.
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

	/**
	 * Should this request bypass cache?
	 *
	 * The fallback path, used when no supported caching plugin was detected:
	 * several caches honour the DONOTCACHEPAGE constant, and setting it early
	 * costs nothing when nothing is listening.
	 */
	public static function should_bypass( $user_agent ) {
		$ua = strtolower( (string) $user_agent );
		if ( '' === $ua ) {
			return false;
		}
		foreach ( self::crawler_user_agents() as $agent ) {
			if ( false !== strpos( $ua, strtolower( $agent ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Apply the exclusion to whichever layer is present.
	 *
	 * Returns true if a rule was written. Never throws: failing to configure a
	 * third-party plugin must not break the site it is installed on.
	 */
	public static function apply( $layer ) {
		try {
			$ours = self::crawler_user_agents();

			switch ( $layer ) {
				case 'wp-rocket':
					add_filter(
						'rocket_cache_reject_ua',
						function ( $uas ) use ( $ours ) {
							return self::merge_exclusions( (array) $uas, $ours );
						}
					);
					return true;

				case 'litespeed':
					add_filter(
						'litespeed_control_cacheable',
						function ( $cacheable ) {
							$ua = isset( $_SERVER['HTTP_USER_AGENT'] )
								? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) )
								: '';
							return self::should_bypass( $ua ) ? false : $cacheable;
						}
					);
					return true;

				case 'w3-total-cache':
				case 'wp-super-cache':
					// Both honour DONOTCACHEPAGE; neither exposes a stable
					// UA-exclusion filter across the versions in the wild.
					self::define_do_not_cache();
					return true;
			}

			// Unknown or uncontrollable layer: still set the constant, since it
			// costs nothing and some host caches respect it.
			self::define_do_not_cache();
			return false;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	private static function define_do_not_cache() {
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] )
			? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) )
			: '';
		if ( self::should_bypass( $ua ) && ! defined( 'DONOTCACHEPAGE' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- de-facto standard read by W3TC, WP Super Cache, WP Rocket and several hosts; a prefixed name would be read by nothing.
			define( 'DONOTCACHEPAGE', true );
		}
	}
}
