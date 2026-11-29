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

	/** Every adapter id. detected() sorts by id, so plugins are asked in id order. */
	const ADAPTERS = array(
		'litespeed_cache',
		'wp_rocket',
		'w3_total_cache',
		'wp_super_cache',
		'wp_fastest_cache',
		'sg_optimizer',
		'cloudflare',
		'hostinger_tools',
		'breeze',
		'cache_enabler',
		'flyingpress',
		'hummingbird',
		'nginx_helper',
		'wp_optimize',
	);

	/*
	 * Cloudflare's loader applies cloudflare_purge_url_actions and
	 * cloudflare_purge_everything_actions once, while its file loads, and hooks
	 * each action name in them to its purge: a post's URLs for the first, the
	 * zone for the second. CLEO adds these two from its own file load, which
	 * reaches Cloudflare only when CLEO loaded first (WordPress keeps
	 * active_plugins sorted, so usually it does). When Cloudflare loaded first
	 * (network-activated, or an unsorted list), CLEO calls the same two methods
	 * on the Hooks object Cloudflare's loader leaves in $cloudflareHooks.
	 * Cloudflare does not purge on meta changes, so SEO field writes need this.
	 */
	const CLOUDFLARE_POSTS_ACTION = 'cleo_cloudflare_purge_posts';
	const CLOUDFLARE_ALL_ACTION   = 'cleo_cloudflare_purge_everything';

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
			$found[] = self::entry( 'cloudflare', null, self::hooked( self::CLOUDFLARE_POSTS_ACTION ) || null !== self::cloudflare_hooks() );
		}
		if ( defined( 'HOSTINGER_WORDPRESS_PLUGIN_VERSION' ) ) {
			$found[] = self::entry( 'hostinger_tools', constant( 'HOSTINGER_WORDPRESS_PLUGIN_VERSION' ), false );
		}
		if ( defined( 'BREEZE_VERSION' ) ) {
			// Breeze registers its purge action only while its page cache is on.
			$found[] = self::entry( 'breeze', constant( 'BREEZE_VERSION' ), self::hooked( 'purge_post_cache' ) );
		}
		if ( defined( 'CACHE_ENABLER_VERSION' ) ) {
			$found[] = self::entry( 'cache_enabler', constant( 'CACHE_ENABLER_VERSION' ), true );
		}
		if ( class_exists( 'FlyingPress\\Purge' ) ) {
			$found[] = self::entry( 'flyingpress', defined( 'FLYING_PRESS_VERSION' ) ? constant( 'FLYING_PRESS_VERSION' ) : null, true );
		}
		if ( defined( 'WPHB_VERSION' ) ) {
			// Hummingbird registers its purge action only while its page cache module is on.
			$found[] = self::entry( 'hummingbird', constant( 'WPHB_VERSION' ), self::hooked( 'wphb_clear_page_cache' ) );
		}
		if ( class_exists( 'Nginx_Helper', false ) ) {
			$found[] = self::entry( 'nginx_helper', defined( 'NGINX_HELPER_VERSION' ) ? constant( 'NGINX_HELPER_VERSION' ) : null, true );
		}
		if ( class_exists( 'WPO_Page_Cache', false ) ) {
			// Most WP-Optimize installs have its page cache off: then there is nothing to purge.
			$found[] = self::entry( 'wp_optimize', defined( 'WPO_VERSION' ) ? constant( 'WPO_VERSION' ) : null, self::wp_optimize_cache_on() );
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

			case 'cloudflare':
				if ( 'site' === $scope ) {
					return self::fire( self::CLOUDFLARE_ALL_ACTION ) || self::cloudflare_call( 'purgeCacheEverything', array() );
				}
				$id = 'post' === $scope ? (int) $item : self::post_for_url( (string) $item );
				return $id > 0 && ( self::fire( self::CLOUDFLARE_POSTS_ACTION, $id ) || self::cloudflare_call( 'purgeCacheByRelevantURLs', array( $id ) ) );

			case 'breeze':
				if ( 'site' === $scope ) {
					return self::fire( 'breeze_clear_all_cache' );
				}
				// Breeze has no public purge by URL, so a URL goes by the post behind it.
				$id = 'post' === $scope ? (int) $item : self::post_for_url( (string) $item );
				return $id > 0 && self::fire( 'purge_post_cache', $id );

			case 'cache_enabler':
				if ( 'post' === $scope ) {
					return self::fire( 'cache_enabler_clear_page_cache_by_post', $item );
				}
				if ( 'url' === $scope ) {
					return self::fire( 'cache_enabler_clear_page_cache_by_url', $item );
				}
				return self::fire( 'cache_enabler_clear_complete_cache' );

			case 'flyingpress':
				if ( 'site' === $scope ) {
					// HTML pages only: purge_everything() would also drop its CSS, JS and fonts.
					return self::invoke_static( 'FlyingPress\\Purge', 'purge_pages', array() );
				}
				$url = 'post' === $scope ? self::permalink( (int) $item ) : (string) $item;
				return '' !== $url && self::invoke_static( 'FlyingPress\\Purge', 'purge_urls', array( array( $url ) ) );

			case 'hummingbird':
				if ( 'site' === $scope ) {
					return self::fire( 'wphb_clear_page_cache' );
				}
				$id = 'post' === $scope ? (int) $item : self::post_for_url( (string) $item );
				return $id > 0 && self::fire( 'wphb_clear_page_cache', $id );

			case 'nginx_helper':
				// Only its purge-everything action is public.
				return 'site' === $scope && self::fire( 'rt_nginx_helper_purge_all' );

			case 'wp_optimize':
				if ( 'post' === $scope ) {
					return self::invoke_static( 'WPO_Page_Cache', 'delete_single_post_cache', array( $item ) );
				}
				if ( 'url' === $scope ) {
					return self::invoke_static( 'WPO_Page_Cache', 'delete_cache_by_url', array( $item ) );
				}
				// Never wpo_cache_flush(): it also empties the whole object cache.
				if ( ! function_exists( 'WP_Optimize' ) ) {
					return false;
				}
				$cache = WP_Optimize()->get_page_cache();
				if ( ! is_object( $cache ) || ! method_exists( $cache, 'purge' ) ) {
					return false;
				}
				$cache->purge();
				return true;
		}
		// Hostinger Tools documents no purge call a third party may use.
		return false;
	}

	/** WP-Optimize's page cache is switched on and able to serve pages. */
	private static function wp_optimize_cache_on(): bool {
		try {
			if ( ! function_exists( 'WP_Optimize' ) ) {
				return false;
			}
			$cache = WP_Optimize()->get_page_cache();
			return is_object( $cache ) && method_exists( $cache, 'is_enabled' ) && true === (bool) $cache->is_enabled();
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/** Whether something is hooked to $hook. False before WordPress's hook API exists. */
	private static function hooked( string $hook ): bool {
		return function_exists( 'has_action' ) && false !== has_action( $hook );
	}

	/** Fire a vendor's public action, only when the vendor hooked it. */
	private static function fire( string $hook, ...$args ): bool {
		if ( ! self::hooked( $hook ) ) {
			return false;
		}
		do_action( $hook, ...$args );
		return true;
	}

	/** Call a vendor's public static method when this version of the plugin has it. */
	private static function invoke_static( string $class, string $method, array $args ): bool {
		if ( ! class_exists( $class ) || ! method_exists( $class, $method ) ) {
			return false;
		}
		call_user_func_array( array( $class, $method ), $args );
		return true;
	}

	/** The Hooks object Cloudflare's loader leaves in a global, or null. */
	private static function cloudflare_hooks() {
		$hooks = isset( $GLOBALS['cloudflareHooks'] ) ? $GLOBALS['cloudflareHooks'] : null;
		return $hooks instanceof \Cloudflare\APO\WordPress\Hooks ? $hooks : null;
	}

	/** Call one of Cloudflare's public purge methods on its Hooks object. */
	private static function cloudflare_call( string $method, array $args ): bool {
		$hooks = self::cloudflare_hooks();
		if ( null === $hooks || ! method_exists( $hooks, $method ) ) {
			return false;
		}
		call_user_func_array( array( $hooks, $method ), $args );
		return true;
	}

	/** The post behind a same-site URL, or 0 (a home, archive or category page). */
	private static function post_for_url( string $url ): int {
		return function_exists( 'url_to_postid' ) ? (int) url_to_postid( $url ) : 0;
	}

	/**
	 * The Cloudflare filters' value with CLEO's action name added once.
	 *
	 * @param mixed $actions Action names so far.
	 */
	public static function cloudflare_actions( $actions, string $name ): array {
		$actions = is_array( $actions ) ? array_values( $actions ) : array();
		if ( ! in_array( $name, $actions, true ) ) {
			$actions[] = $name;
		}
		return $actions;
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
