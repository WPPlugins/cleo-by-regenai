<?php
/**
 * Clear page caches through each cache plugin's own documented function.
 *
 * Every plugin is asked the way its documentation says and in no other way: no
 * wp_cache_flush(), no cache-file deletion, no vendor settings or tables. A
 * plugin whose purge is not documented as safe for one page (or at all) reports
 * `unsupported` instead of being guessed at. Detection runs at call time, after
 * plugins_loaded, never when this file loads.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_Cache_Purge implements Cleo_Change_Adapter {

	/** Detection order; also the order the plugins are asked in. */
	const ADAPTERS = array(
		'litespeed_cache',
		'wp_rocket',
		'w3_total_cache',
		'wp_super_cache',
		'wp_fastest_cache',
		'sg_optimizer',
		'cloudflare',
		'hostinger_tools',
	);

	/** Targeted purges (posts, urls) per blog per TARGETED_WINDOW seconds. */
	const TARGETED_LIMIT  = 60;
	const TARGETED_WINDOW = 60;

	/** Site purges per blog: one per minute and ten per hour. */
	const SITE_MINUTE_LIMIT = 1;
	const SITE_MINUTE       = 60;
	const SITE_HOUR_LIMIT   = 10;
	const SITE_HOUR         = 3600;

	/** The request's scope names and the singular ones purge() reports. */
	const SCOPE_NAMES = array(
		'posts' => 'post',
		'urls'  => 'url',
	);

	/** @var string posts|urls|site */
	private $scope;

	/** @var array Post IDs (posts), normalised URLs (urls), none (site). */
	private $items;

	/** @var array|null What purge() reported, once write() has run. */
	private $results = null;

	/**
	 * @param string $scope posts|urls|site.
	 * @param array  $items Post IDs for posts, same-site URLs for urls.
	 */
	public function __construct( string $scope, array $items = array() ) {
		$this->scope = $scope;
		$this->items = array_values( $items );
	}

	// -------------------------------------------------------------------------
	// Detection
	// -------------------------------------------------------------------------

	/**
	 * The cache plugins found on this blog right now: [{id, version, supported}],
	 * sorted by id. `supported` is whether CLEO can purge through that plugin.
	 */
	public static function detected(): array {
		$found = array();
		if ( defined( 'LSCWP_V' ) ) {
			// Its purge reaches a cache only when the cache is switched on.
			$found[] = self::entry( 'litespeed_cache', constant( 'LSCWP_V' ), defined( 'LITESPEED_ON' ) );
		}
		if ( function_exists( 'rocket_clean_post' ) ) {
			$found[] = self::entry( 'wp_rocket', defined( 'WP_ROCKET_VERSION' ) ? constant( 'WP_ROCKET_VERSION' ) : null, true );
		}
		if ( function_exists( 'w3tc_flush_post' ) ) {
			$found[] = self::entry( 'w3_total_cache', defined( 'W3TC_VERSION' ) ? constant( 'W3TC_VERSION' ) : null, true );
		}
		if ( function_exists( 'wp_cache_post_change' ) ) {
			$found[] = self::entry( 'wp_super_cache', null, true );
		}
		if ( function_exists( 'wpfc_clear_cache_by_url' ) ) {
			$found[] = self::entry( 'wp_fastest_cache', null, true );
		}
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			$found[] = self::entry( 'sg_optimizer', null, true );
		}
		if ( defined( 'CLOUDFLARE_PLUGIN_DIR' ) || class_exists( 'Cloudflare\\APO\\WordPress\\Hooks', false ) ) {
			$found[] = self::entry( 'cloudflare', null, false );
		}
		if ( defined( 'HOSTINGER_WORDPRESS_PLUGIN_VERSION' ) ) {
			$found[] = self::entry( 'hostinger_tools', constant( 'HOSTINGER_WORDPRESS_PLUGIN_VERSION' ), false );
		}
		usort(
			$found,
			function ( $a, $b ) {
				return strcmp( $a['id'], $b['id'] );
			}
		);
		return $found;
	}

	private static function entry( string $id, $version, bool $supported ): array {
		return array(
			'id'        => $id,
			'version'   => is_string( $version ) && '' !== $version ? $version : null,
			'supported' => $supported,
		);
	}

	/** Whether at least one detected plugin can be purged. */
	public static function any_supported(): bool {
		foreach ( self::detected() as $adapter ) {
			if ( $adapter['supported'] ) {
				return true;
			}
		}
		return false;
	}

	/** Capability facts: the dependency is any plugin CLEO can purge through. */
	public static function facts(): array {
		return array(
			'implemented'  => true,
			'dependency'   => self::any_supported(),
			'version'      => true,
			'api'          => true,
			'owner'        => true,
			'permission'   => true,
			'integrations' => self::detected(),
		);
	}

	// -------------------------------------------------------------------------
	// Purging
	// -------------------------------------------------------------------------

	/**
	 * Ask every detected plugin to clear its cache for the scope.
	 *
	 * @param string $scope post|url|site (posts and urls are accepted too).
	 * @param array  $items Post IDs for post, URLs for url, ignored for site.
	 * @return array [{id, status: requested|unsupported|failed, scope: post|url|site}]
	 */
	public static function purge( string $scope, array $items ): array {
		$scope = array_key_exists( $scope, self::SCOPE_NAMES ) ? self::SCOPE_NAMES[ $scope ] : $scope;
		$items = 'site' === $scope ? array( null ) : array_values( $items );
		$out   = array();
		foreach ( self::detected() as $adapter ) {
			$out[] = array(
				'id'     => $adapter['id'],
				'status' => $adapter['supported'] ? self::purge_with( $adapter['id'], $scope, $items ) : 'unsupported',
				'scope'  => $scope,
			);
		}
		return $out;
	}

	/** One plugin over every item: failed if any call threw, requested if any went through. */
	private static function purge_with( string $id, string $scope, array $items ): string {
		$requested = false;
		$failed    = false;
		foreach ( $items as $item ) {
			try {
				$requested = self::call( $id, $scope, $item ) || $requested;
			} catch ( \Throwable $e ) {
				$failed = true;
			}
		}
		if ( $failed ) {
			return 'failed';
		}
		return $requested ? 'requested' : 'unsupported';
	}

	/**
	 * The one documented call for a plugin and scope.
	 *
	 * @param string          $id    Adapter id.
	 * @param string          $scope post|url|site.
	 * @param int|string|null $item  Post ID, URL, or null for the site.
	 * @return bool Whether a purge was requested; false when this plugin has no safe call for it.
	 */
	private static function call( string $id, string $scope, $item ): bool {
		switch ( $id ) {
			case 'litespeed_cache':
				$hook = array(
					'post' => 'litespeed_purge_post',
					'url'  => 'litespeed_purge_url',
					'site' => 'litespeed_purge_all',
				);
				if ( 'site' === $scope ) {
					do_action( $hook[ $scope ] );
				} else {
					do_action( $hook[ $scope ], $item );
				}
				return true;

			case 'wp_rocket':
				if ( 'post' === $scope ) {
					return self::invoke( 'rocket_clean_post', array( $item ) );
				}
				if ( 'url' === $scope ) {
					return self::invoke( 'rocket_clean_files', array( array( $item ) ) );
				}
				return self::invoke( 'rocket_clean_domain', array() );

			case 'w3_total_cache':
				if ( 'post' === $scope ) {
					return self::invoke( 'w3tc_flush_post', array( $item ) );
				}
				if ( 'url' === $scope ) {
					return self::invoke( 'w3tc_flush_url', array( $item ) );
				}
				return self::invoke( 'w3tc_flush_all', array() );

			case 'wp_super_cache':
				if ( 'post' === $scope ) {
					return self::invoke( 'wp_cache_post_change', array( $item ) );
				}
				if ( 'url' === $scope ) {
					return self::super_cache_url( (string) $item );
				}
				return self::invoke( 'wp_cache_clear_cache', array( is_multisite() ? get_current_blog_id() : 0 ) );

			case 'wp_fastest_cache':
				if ( 'site' === $scope ) {
					return self::invoke( 'wpfc_clear_all_cache', array() );
				}
				// Its post function reaches Varnish and Cloudflare, so a post goes by its URL.
				$url = 'post' === $scope ? self::permalink( (int) $item ) : (string) $item;
				return '' !== $url && self::invoke( 'wpfc_clear_cache_by_url', array( $url ) );

			case 'sg_optimizer':
				if ( 'site' === $scope ) {
					return self::invoke( 'sg_cachepress_purge_everything', array() );
				}
				// An empty argument would purge more than the page, so never pass one.
				$url = 'post' === $scope ? self::permalink( (int) $item ) : (string) $item;
				return '' !== $url && self::invoke( 'sg_cachepress_purge_cache', array( $url ) );
		}
		// Cloudflare and Hostinger Tools document no purge call a third party may use.
		return false;
	}

	/** Call a vendor function when this version of the plugin has it. */
	private static function invoke( string $function, array $args ): bool {
		if ( ! function_exists( $function ) ) {
			return false;
		}
		call_user_func_array( $function, $args );
		return true;
	}

	/** WP Super Cache cannot purge a URL with a query string. */
	private static function super_cache_url( string $url ): bool {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || isset( $parts['query'] ) || false !== strpos( $url, '?' ) ) {
			return false;
		}
		$path = isset( $parts['path'] ) ? $parts['path'] : '/';
		$home = wp_parse_url( home_url() );
		$base = is_array( $home ) && isset( $home['path'] ) ? rtrim( $home['path'], '/' ) : '';
		if ( '' !== $base && 0 === strpos( $path, $base . '/' ) ) {
			$path = substr( $path, strlen( $base ) );
		}
		return self::invoke( 'wpsc_delete_url_cache', array( home_url( $path ) ) );
	}

	private static function permalink( int $post_id ): string {
		$link = get_permalink( $post_id );
		return is_string( $link ) ? $link : '';
	}

	// -------------------------------------------------------------------------
	// Cleo_Change_Adapter
	// -------------------------------------------------------------------------

	/**
	 * The per-blog quotas. Checked here because this is the only hook after the
	 * replay lookup, so a replayed operation costs nothing.
	 *
	 * @return true|WP_Error cleo_rate_limited with data.retry_after in seconds.
	 */
	public function check_expected() {
		if ( 'site' === $this->scope ) {
			if ( Cleo_Change_Log::count_since( 'cache_purge', 'site', self::SITE_MINUTE, 'site' ) >= self::SITE_MINUTE_LIMIT ) {
				return Cleo_REST::error( 'cleo_rate_limited', 429, array( 'retry_after' => self::SITE_MINUTE ) );
			}
			if ( Cleo_Change_Log::count_since( 'cache_purge', 'site', self::SITE_HOUR, 'site' ) >= self::SITE_HOUR_LIMIT ) {
				return Cleo_REST::error( 'cleo_rate_limited', 429, array( 'retry_after' => self::SITE_HOUR ) );
			}
			return true;
		}
		$recent = Cleo_Change_Log::count_since( 'cache_purge', 'site', self::TARGETED_WINDOW, 'posts' )
			+ Cleo_Change_Log::count_since( 'cache_purge', 'site', self::TARGETED_WINDOW, 'urls' );
		if ( $recent >= self::TARGETED_LIMIT ) {
			return Cleo_REST::error( 'cleo_rate_limited', 429, array( 'retry_after' => self::TARGETED_WINDOW ) );
		}
		return true;
	}

	/** A purge changes no stored value. */
	public function before(): array {
		return array();
	}

	/**
	 * Asks every plugin. Never an error: a plugin that declines or throws is
	 * recorded in its own entry, and the receipt stays saved.
	 *
	 * @return true
	 */
	public function write() {
		$this->results = self::purge( $this->scope, $this->items );
		return true;
	}

	/**
	 * Always `saved`. A purge has nothing to undo, so a half-saved state would
	 * only block the feature; what each plugin did is in after.adapters.
	 */
	public function read_back(): array {
		return array(
			'state'         => 'saved',
			'after'         => array( 'adapters' => null === $this->results ? array() : $this->results ),
			'affected_urls' => $this->affected_urls(),
			'error'         => null,
		);
	}

	/**
	 * A purge cannot be read back, so a purge left `prepared` is never claimed
	 * as done; the backend sends a fresh one if it is still wanted.
	 */
	public function reconcile( array $receipt ): array {
		return array(
			'state'         => 'rejected',
			'after'         => array(),
			'affected_urls' => array(),
			'error'         => null,
		);
	}

	public function undoable(): bool {
		return false;
	}

	public static function for_undo( array $receipt ): Cleo_Change_Adapter {
		return new self( 'site' );
	}

	/** The permalinks or URLs purged; none for a site purge. */
	private function affected_urls(): array {
		if ( 'urls' === $this->scope ) {
			return $this->items;
		}
		if ( 'posts' !== $this->scope ) {
			return array();
		}
		$urls = array();
		foreach ( $this->items as $id ) {
			$link = self::permalink( (int) $id );
			if ( '' !== $link ) {
				$urls[] = $link;
			}
		}
		return $urls;
	}
}
