<?php
/**
 * CLEO's checks on WordPress's own Site Health screen (Tools → Site Health),
 * and a CLEO section on its Info tab.
 *
 * Every check reads what the plugin already stores or works out on the site
 * itself: no request to CLEO, and none to the site. WordPress also runs these
 * checks from its weekly scheduled task, where nobody is signed in, so nothing
 * here may depend on a current user being present.
 *
 * The first half of the class turns facts into results and is unit tested
 * without WordPress. The second half gathers the facts.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_Site_Health {

	/** Failed check-ins in a row before a site that once connected counts as unable to reach CLEO (about 35 minutes on the backoff). */
	const UNREACHABLE_AFTER = 3;

	/** The AI crawlers the robots.txt check reads rules for, crawler token => engine. */
	const ROBOTS_AGENTS = array(
		'GPTBot'           => 'ChatGPT',
		'OAI-SearchBot'    => 'ChatGPT',
		'ChatGPT-User'     => 'ChatGPT',
		'ClaudeBot'        => 'Claude',
		'Claude-SearchBot' => 'Claude',
		'Claude-User'      => 'Claude',
		'PerplexityBot'    => 'Perplexity',
		'Perplexity-User'  => 'Perplexity',
		'Google-Extended'  => 'Gemini',
	);

	/** Crawlers stop reading robots.txt after this many bytes (RFC 9309 asks for at least 500 KiB). */
	const ROBOTS_MAX_BYTES = 512000;

	/** Display names for Cleo_Cache::detect() layers. */
	const CACHE_NAMES = array(
		'wp-rocket'      => 'WP Rocket',
		'litespeed'      => 'LiteSpeed Cache',
		'w3-total-cache' => 'W3 Total Cache',
		'wp-super-cache' => 'WP Super Cache',
		'wp-engine'      => 'WP Engine',
		'kinsta'         => 'Kinsta',
	);

	/** Product names for the cache and security plugin ids; SEO plugins are Cleo_Settings::owner_name(). */
	const PLUGIN_NAMES = array(
		'litespeed_cache'  => 'LiteSpeed Cache',
		'wp_rocket'        => 'WP Rocket',
		'w3_total_cache'   => 'W3 Total Cache',
		'wp_super_cache'   => 'WP Super Cache',
		'wp_fastest_cache' => 'WP Fastest Cache',
		'sg_optimizer'     => 'Speed Optimizer',
		'cloudflare'       => 'Cloudflare',
		'hostinger_tools'  => 'Hostinger Tools',
		'breeze'           => 'Breeze',
		'cache_enabler'    => 'Cache Enabler',
		'flyingpress'      => 'FlyingPress',
		'hummingbird'      => 'Hummingbird',
		'nginx_helper'     => 'Nginx Helper',
		'wp_optimize'      => 'WP-Optimize',
		'wordfence'        => 'Wordfence',
		'solid_security'   => 'Kadence Security (Solid Security)',
		'hostinger'        => 'Hostinger Tools',
	);

	public static function register(): void {
		add_filter( 'site_status_tests', array( __CLASS__, 'add_tests' ) );
		add_filter( 'debug_information', array( __CLASS__, 'add_info' ) );
	}

	// -------------------------------------------------------------------------
	// Decisions
	// -------------------------------------------------------------------------

	/**
	 * Where the site key stands, from what Cleo_Config stores.
	 *
	 * @return string missing, rejected, unreachable, pending or connected.
	 */
	public static function connection_state( bool $has_key, bool $rejected, int $fetched_at, int $failures ): string {
		if ( ! $has_key ) {
			return 'missing';
		}
		if ( $rejected ) {
			return 'rejected';
		}
		if ( $failures >= self::UNREACHABLE_AFTER || ( $failures > 0 && 0 === $fetched_at ) ) {
			return 'unreachable';
		}
		return 0 === $fetched_at ? 'pending' : 'connected';
	}

	/**
	 * The CLEO connection result.
	 *
	 * @param string   $state      connection_state().
	 * @param int      $fetched_at Last successful check-in, 0 for never.
	 * @param string   $host       Where the plugin checks in.
	 * @param callable $format     Formats a unix time for display.
	 */
	public static function connection_result( string $state, int $fetched_at, string $host, callable $format ): array {
		$settings = self::settings_action( __( 'Open the CLEO settings', 'cleo-by-regenai' ) );
		switch ( $state ) {
			case 'missing':
				return self::result(
					'cleo_connection',
					'recommended',
					__( 'CLEO is not connected yet', 'cleo-by-regenai' ),
					array( __( 'No site key is saved, so CLEO cannot count AI crawler visits to this site. Copy the site key from your CLEO dashboard and paste it under Settings → Cleo.', 'cleo-by-regenai' ) ),
					$settings
				);
			case 'rejected':
				return self::result(
					'cleo_connection',
					'critical',
					__( 'CLEO rejected this site\'s key', 'cleo-by-regenai' ),
					array( __( 'AI crawler visits are not being counted. The key may have been replaced or removed in your CLEO dashboard. Copy the current site key from CLEO and paste it under Settings → Cleo.', 'cleo-by-regenai' ) ),
					$settings
				);
			case 'unreachable':
				$lines   = array(
					/* translators: %s: the host the plugin sends to, for example collect.regenai.digital */
					sprintf( __( 'The plugin\'s recent check-ins with CLEO did not complete. A firewall, a security plugin or your host may be blocking outgoing requests to %s, or CLEO may be answering with an error.', 'cleo-by-regenai' ), $host ),
				);
				$lines[] = 0 === $fetched_at
					? __( 'CLEO starts counting AI crawler visits after the first check-in that works.', 'cleo-by-regenai' )
					: __( 'Visits are still recorded on this site and are sent once it reaches CLEO again.', 'cleo-by-regenai' );
				return self::result( 'cleo_connection', 'recommended', __( 'This site cannot reach CLEO', 'cleo-by-regenai' ), $lines, '' );
			case 'pending':
				return self::result(
					'cleo_connection',
					'recommended',
					__( 'CLEO has not checked the site key yet', 'cleo-by-regenai' ),
					array( __( 'The key is saved. The plugin checks it with CLEO on WordPress\'s next scheduled task, usually within a few minutes. If this stays here, WordPress\'s scheduled tasks may not be running.', 'cleo-by-regenai' ) ),
					''
				);
		}
		return self::result(
			'cleo_connection',
			'good',
			__( 'CLEO is connected', 'cleo-by-regenai' ),
			/* translators: %s: date and time of the last successful check-in */
			array( sprintf( __( 'CLEO accepts this site\'s key. Last check-in: %s.', 'cleo-by-regenai' ), call_user_func( $format, $fetched_at ) ) ),
			''
		);
	}

	/** A Cleo_Cache::detect() layer as people know it. */
	public static function cache_name( string $layer ): string {
		return isset( self::CACHE_NAMES[ $layer ] ) ? self::CACHE_NAMES[ $layer ] : $layer;
	}

	/**
	 * What is known about the page cache right now.
	 *
	 * Since 1.7.3 the plugin measures coverage on every page view and stores
	 * `page_cache` with it, and that result stands. Before, it measured only
	 * while CLEO's cache exclusion was on, so an older stored result says
	 * nothing once it is off: a page cache then hides crawler visits.
	 *
	 * @param mixed  $stored       The cleo_coverage option.
	 * @param bool   $exclusion_on Cleo_Config::cache_exclusion_enabled().
	 * @param string $layer        The cache layer present now, '' for none.
	 * @return array coverage (full, partial or unknown), layer, and exclusion_off when that is why.
	 */
	public static function known_coverage( $stored, bool $exclusion_on, string $layer ): array {
		$usable = is_array( $stored ) && isset( $stored['coverage'] ) && in_array( $stored['coverage'], array( 'full', 'partial' ), true );
		if ( $usable && ( $exclusion_on || array_key_exists( 'page_cache', $stored ) ) ) {
			return $stored;
		}
		if ( ! $exclusion_on ) {
			return array(
				'layer'         => $layer,
				'coverage'      => '' === $layer ? 'full' : 'partial',
				'exclusion_off' => '' !== $layer,
			);
		}
		return array(
			'layer'    => $layer,
			'coverage' => 'unknown',
		);
	}

	/**
	 * The hidden crawler visits result.
	 *
	 * @param array    $coverage known_coverage().
	 * @param string[] $agents   The crawler names CLEO asks caches to let through.
	 */
	public static function coverage_result( array $coverage, array $agents ): array {
		$state = isset( $coverage['coverage'] ) ? (string) $coverage['coverage'] : '';
		$layer = isset( $coverage['layer'] ) ? (string) $coverage['layer'] : '';
		if ( 'full' === $state ) {
			return self::result( 'cleo_cache_coverage', 'good', __( 'No page cache hides AI crawler visits from CLEO', 'cleo-by-regenai' ), array( __( 'CLEO found no page cache that answers AI crawlers before WordPress runs. A cache outside WordPress, such as a CDN, cannot be seen from here.', 'cleo-by-regenai' ) ), '' );
		}
		if ( 'partial' !== $state ) {
			return self::result( 'cleo_cache_coverage', 'good', __( 'CLEO has not checked your page cache yet', 'cleo-by-regenai' ), array( __( 'The plugin checks it the next time a page of this site loads, so nothing is known yet.', 'cleo-by-regenai' ) ), '' );
		}
		if ( ! empty( $coverage['exclusion_off'] ) ) {
			return self::result(
				'cleo_cache_coverage',
				'recommended',
				__( 'A page cache hides some AI crawler visits from CLEO', 'cleo-by-regenai' ),
				array(
					/* translators: %s: the page cache, for example "WP Rocket" */
					sprintf( __( '%s may serve cached pages before WordPress runs, and CLEO\'s setting that lets AI crawlers past the cache is switched off for this site. Visits to cached pages are not counted.', 'cleo-by-regenai' ), self::cache_name( $layer ) ),
					__( 'Contact CLEO support to have it switched back on.', 'cleo-by-regenai' ),
				),
				''
			);
		}
		$name  = '' === $layer ? __( 'Your page cache', 'cleo-by-regenai' ) : self::cache_name( $layer );
		$lines = array(
			/* translators: %s: the page cache, for example "WP Rocket" */
			sprintf( __( '%s serves cached pages before WordPress runs, so CLEO cannot count AI crawler visits to those pages. CLEO\'s figures for this site are lower than the real number.', 'cleo-by-regenai' ), $name ),
			self::cache_advice( $layer ),
		);
		if ( 'wp-rocket' !== $layer && 'wp-super-cache' !== $layer ) {
			/* translators: %s: comma-separated crawler names */
			$lines[] = sprintf( __( 'The names: %s.', 'cleo-by-regenai' ), implode( ', ', $agents ) );
		}
		return self::result( 'cleo_cache_coverage', 'recommended', __( 'A page cache hides some AI crawler visits from CLEO', 'cleo-by-regenai' ), $lines, self::settings_action( __( 'See coverage in the CLEO settings', 'cleo-by-regenai' ) ) );
	}

	/** What the site owner can do about a cache that hides crawler visits. */
	private static function cache_advice( string $layer ): string {
		switch ( $layer ) {
			case 'wp-rocket':
				return __( 'CLEO asks WP Rocket to let AI crawlers skip its cache unless that has been switched off under Settings → Cleo or for your site by CLEO. Check the Coverage row there.', 'cleo-by-regenai' );
			case 'litespeed':
				return __( 'Add the AI crawler names below, one per line, under LiteSpeed Cache → Cache → Excludes → Do Not Cache User Agents, so those visits reach WordPress.', 'cleo-by-regenai' );
			case 'w3-total-cache':
				return __( 'Add the AI crawler names below, one per line, under Performance → Page Cache → Advanced → Rejected user agents, so those visits reach WordPress.', 'cleo-by-regenai' );
			case 'wp-super-cache':
				return __( 'WP Super Cache serves its cached pages to AI crawlers too. Its Rejected User Agents setting only stops new pages being saved, not saved pages being served. WP Rocket, LiteSpeed Cache and W3 Total Cache can let AI crawlers through.', 'cleo-by-regenai' );
			case 'wp-engine':
			case 'kinsta':
				return __( 'Your host caches pages before WordPress runs, so only your host can change this. Ask their support to bypass the page cache for the AI crawler names below.', 'cleo-by-regenai' );
		}
		return __( 'If your cache has a setting for user agents that must not be served from cache, add the AI crawler names below to it.', 'cleo-by-regenai' );
	}

	/**
	 * robots.txt as groups of user agents and their rules (RFC 9309). A
	 * user-agent line after a rule starts a new group; lines other than
	 * user-agent, allow and disallow neither join nor end a group.
	 *
	 * @return array[] Each: agents (lower-case product tokens), rules (list of [allow bool, pattern]).
	 */
	public static function robots_groups( string $txt ): array {
		$groups  = array();
		$current = -1;
		$ruled   = true;
		// A UTF-8 byte order mark would hide the first line (RFC 9309 asks crawlers to accept one).
		$txt = (string) preg_replace( '/^\xEF\xBB\xBF/', '', $txt );
		foreach ( preg_split( '/\r\n|\r|\n/', $txt ) as $line ) {
			$hash = strpos( $line, '#' );
			if ( false !== $hash ) {
				$line = substr( $line, 0, $hash );
			}
			$colon = strpos( $line, ':' );
			if ( false === $colon ) {
				continue;
			}
			$key   = strtolower( trim( substr( $line, 0, $colon ) ) );
			$value = trim( substr( $line, $colon + 1 ) );
			if ( 'user-agent' === $key ) {
				if ( $ruled ) {
					$groups[] = array(
						'agents' => array(),
						'rules'  => array(),
					);
					$current  = count( $groups ) - 1;
					$ruled    = false;
				}
				// Crawlers match on the product token: "GPTBot/1.1" is "gptbot".
				$token = '*' === $value ? '*' : ( preg_match( '/^[A-Za-z_-]+/', $value, $m ) ? strtolower( $m[0] ) : '' );
				if ( '' !== $token ) {
					$groups[ $current ]['agents'][] = $token;
				}
			} elseif ( ( 'allow' === $key || 'disallow' === $key ) && $current >= 0 ) {
				$ruled = true;
				if ( '' !== $value ) {
					$groups[ $current ]['rules'][] = array( 'allow' === $key, $value );
				}
			}
		}
		return $groups;
	}

	/** Whether a robots.txt path pattern (with * and a closing $) matches a path. */
	public static function robots_pattern_matches( string $pattern, string $path ): bool {
		$anchored = '$' === substr( $pattern, -1 );
		$body     = $anchored ? substr( $pattern, 0, -1 ) : $pattern;
		$regex    = str_replace( '\\*', '.*', preg_quote( $body, '#' ) );
		return 1 === preg_match( '#^' . $regex . ( $anchored ? '$' : '' ) . '#', $path );
	}

	/**
	 * Whether robots.txt lets a crawler read a path: the groups naming its
	 * token apply, or the * groups when none does; the longest matching rule
	 * wins and Allow wins a tie.
	 */
	public static function robots_allows( array $groups, string $agent, string $path ): bool {
		$token = strtolower( $agent );
		$named = array_filter(
			$groups,
			function ( $group ) use ( $token ) {
				return in_array( $token, $group['agents'], true );
			}
		);
		// A group naming the crawler claims it even with no rules.
		$apply = array() !== $named ? $named : array_filter(
			$groups,
			function ( $group ) {
				return in_array( '*', $group['agents'], true );
			}
		);
		$rules = array();
		foreach ( $apply as $group ) {
			$rules = array_merge( $rules, $group['rules'] );
		}
		$best_len = -1;
		$allowed  = true;
		foreach ( $rules as $rule ) {
			list( $allow, $pattern ) = $rule;
			if ( ! self::robots_pattern_matches( $pattern, $path ) ) {
				continue;
			}
			$len = strlen( $pattern );
			if ( $len > $best_len || ( $len === $best_len && $allow ) ) {
				$best_len = $len;
				$allowed  = $allow;
			}
		}
		return $allowed;
	}

	/**
	 * The crawlers in ROBOTS_AGENTS that robots.txt keeps away from any of
	 * the given paths.
	 *
	 * @param string[] $paths Paths to test, for example the home page and a recent post.
	 * @return string[] Crawler tokens, in ROBOTS_AGENTS order.
	 */
	public static function robots_blocked( string $txt, array $paths ): array {
		$groups  = self::robots_groups( $txt );
		$blocked = array();
		foreach ( array_keys( self::ROBOTS_AGENTS ) as $agent ) {
			foreach ( $paths as $path ) {
				if ( ! self::robots_allows( $groups, $agent, $path ) ) {
					$blocked[] = $agent;
					break;
				}
			}
		}
		return $blocked;
	}

	/**
	 * The robots.txt result.
	 *
	 * @param string[] $blocked     robots_blocked().
	 * @param bool     $from_file   Whether a real robots.txt file answers, not WordPress.
	 * @param bool     $discouraged Whether "Discourage search engines" is ticked.
	 */
	public static function robots_result( array $blocked, bool $from_file, bool $discouraged ): array {
		if ( array() === $blocked && ! $discouraged ) {
			return self::result( 'cleo_robots', 'good', __( 'robots.txt lets AI crawlers read your site', 'cleo-by-regenai' ), array( __( 'ChatGPT, Claude, Perplexity and Gemini\'s crawlers may read your home page and posts.', 'cleo-by-regenai' ) ), '' );
		}
		$lines   = array();
		$actions = '';
		if ( array() !== $blocked ) {
			$names = array();
			foreach ( $blocked as $agent ) {
				/* translators: 1: crawler name, for example GPTBot, 2: AI engine, for example ChatGPT */
				$names[] = sprintf( __( '%1$s (%2$s)', 'cleo-by-regenai' ), $agent, self::ROBOTS_AGENTS[ $agent ] );
			}
			/* translators: %s: comma-separated crawler names with their engines */
			$lines[] = sprintf( __( 'Your robots.txt stops these AI crawlers from reading your site: %s.', 'cleo-by-regenai' ), implode( ', ', $names ) );
			$lines[] = $from_file
				? __( 'The rules come from a robots.txt file in your site\'s root folder. Edit or remove that file to change them.', 'cleo-by-regenai' )
				: __( 'WordPress builds your robots.txt, and a plugin or your theme adds these rules, often an SEO or security plugin\'s robots.txt editor.', 'cleo-by-regenai' );
			$lines[] = __( 'Each crawler does a different job. For example GPTBot gathers AI training data while OAI-SearchBot lets ChatGPT search show your pages, so blocking only training crawlers still leaves you in AI search. If you blocked these on purpose, you can ignore this.', 'cleo-by-regenai' );
			$actions = self::link_action( home_url( '/robots.txt' ), __( 'View your robots.txt', 'cleo-by-regenai' ) );
		}
		if ( $discouraged ) {
			$lines[]  = __( 'Settings → Reading → "Discourage search engines from indexing this site" is ticked. That asks every search engine, AI search included, to leave your pages out.', 'cleo-by-regenai' );
			$actions .= self::link_action( admin_url( 'options-reading.php' ), __( 'Open Reading settings', 'cleo-by-regenai' ) );
		}
		$label = array() !== $blocked
			? __( 'robots.txt stops some AI crawlers from reading your site', 'cleo-by-regenai' )
			: __( 'WordPress asks search engines not to index this site', 'cleo-by-regenai' );
		return self::result( 'cleo_robots', 'recommended', $label, $lines, $actions );
	}

	/**
	 * The Application Passwords result.
	 *
	 * @param string[] $blockers    Cleo_Connection::blockers().
	 * @param string[] $hints       Plain words naming the plugin that blocks them, if known.
	 * @param int      $connections CLEO's Application Passwords on this site.
	 * @param bool     $read_only   Whether one of them is read-only.
	 */
	public static function app_passwords_result( array $blockers, array $hints, int $connections, bool $read_only ): array {
		$action = self::settings_action( __( 'Open the CLEO connection panel', 'cleo-by-regenai' ), '#cleo-connection' );
		if ( array() !== $blockers ) {
			$code = $blockers[0];
			if ( 'not_for_user' === $code ) {
				$status = 'recommended';
				$label  = __( 'Application Passwords are turned off for your account, so you cannot connect CLEO', 'cleo-by-regenai' );
			} elseif ( $connections > 0 ) {
				// Core refuses every Application Password while they are off, CLEO's too.
				$status = 'critical';
				$label  = __( 'Application Passwords are off, so CLEO\'s connection has stopped working', 'cleo-by-regenai' );
			} else {
				$status = 'recommended';
				$label  = __( 'Application Passwords are off, so CLEO cannot connect', 'cleo-by-regenai' );
			}
			$lines = array_merge(
				array(
					__( 'CLEO connects to WordPress with an Application Password to make the changes you approve in CLEO.', 'cleo-by-regenai' ),
					Cleo_Settings::blocker_text( $code ),
				),
				$hints
			);
			return self::result( 'cleo_application_passwords', $status, $label, $lines, $action );
		}
		if ( $read_only ) {
			return self::result(
				'cleo_application_passwords',
				'recommended',
				__( 'CLEO\'s Application Password is read-only', 'cleo-by-regenai' ),
				array( __( 'Kadence Security has made CLEO\'s Application Password read-only, so CLEO can read your site but every change it makes will fail. Disconnect, then connect CLEO again and leave "Read Only" unticked.', 'cleo-by-regenai' ) ),
				$action
			);
		}
		return self::result( 'cleo_application_passwords', 'good', __( 'Application Passwords are available for CLEO', 'cleo-by-regenai' ), array( __( 'CLEO can connect to WordPress with an Application Password.', 'cleo-by-regenai' ) ), '' );
	}

	/**
	 * The llms.txt result.
	 *
	 * @param bool   $switch_on Whether CLEO's llms.txt switch is on.
	 * @param string $owner     Cleo_Llms::owner().
	 * @param string $status    Cleo_Llms::status_line() for that owner.
	 */
	public static function llms_result( bool $switch_on, string $owner, string $status ): array {
		if ( ! $switch_on ) {
			return self::result( 'cleo_llms_owner', 'good', __( 'CLEO\'s llms.txt serving is off', 'cleo-by-regenai' ), array( __( 'CLEO does not answer /llms.txt on this site, so it competes with nothing. Turn it on under Settings → Cleo to serve the llms.txt you publish in CLEO.', 'cleo-by-regenai' ) ), '' );
		}
		if ( 'none' === $owner ) {
			return self::result( 'cleo_llms_owner', 'good', __( 'Only CLEO answers /llms.txt', 'cleo-by-regenai' ), array( __( 'No other plugin or file claims /llms.txt on this site.', 'cleo-by-regenai' ) ), '' );
		}
		$action = self::settings_action( __( 'Open the CLEO settings', 'cleo-by-regenai' ) );
		if ( 'subfolder' === $owner ) {
			return self::result( 'cleo_llms_owner', 'recommended', __( 'WordPress cannot serve CLEO\'s llms.txt here', 'cleo-by-regenai' ), array( $status . '.', __( 'llms.txt must sit at the root of your domain. Turn off CLEO\'s llms.txt switch under Settings → Cleo, or upload the file there yourself.', 'cleo-by-regenai' ) ), $action );
		}
		switch ( $owner ) {
			case 'file':
				$fix = __( 'To serve the llms.txt you publish in CLEO, delete or rename that file.', 'cleo-by-regenai' );
				break;
			case 'hostinger':
				$fix = __( 'To serve the llms.txt you publish in CLEO, turn off llms.txt in Hostinger Tools, then delete the file.', 'cleo-by-regenai' );
				break;
			default:
				$fix = __( 'To serve the llms.txt you publish in CLEO, turn that setting off.', 'cleo-by-regenai' );
		}
		return self::result(
			'cleo_llms_owner',
			'recommended',
			__( 'Something else answers /llms.txt instead of CLEO', 'cleo-by-regenai' ),
			array( $status . '.', $fix, __( 'To keep the other one, turn off CLEO\'s llms.txt switch under Settings → Cleo.', 'cleo-by-regenai' ) ),
			$action
		);
	}

	/**
	 * One Site Health result. $lines are plain text, escaped here; $actions
	 * is HTML built by link_action().
	 */
	private static function result( string $test, string $status, string $label, array $lines, string $actions ): array {
		$description = '';
		foreach ( $lines as $line ) {
			if ( '' !== $line ) {
				$description .= '<p>' . esc_html( $line ) . '</p>';
			}
		}
		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => 'CLEO',
				'color' => 'blue',
			),
			'description' => $description,
			'actions'     => $actions,
			'test'        => $test,
		);
	}

	private static function link_action( string $url, string $text ): string {
		return '<p><a href="' . esc_url( $url ) . '">' . esc_html( $text ) . '</a></p>';
	}

	private static function settings_action( string $text, string $anchor = '' ): string {
		return self::link_action( admin_url( 'options-general.php?page=' . Cleo_Settings::PAGE_SLUG ) . $anchor, $text );
	}

	// -------------------------------------------------------------------------
	// Site Health hooks
	// -------------------------------------------------------------------------

	/**
	 * site_status_tests: CLEO's checks, all direct because each only reads
	 * stored options or works on the site itself.
	 *
	 * @param mixed $tests Core's tests.
	 * @return mixed
	 */
	public static function add_tests( $tests ) {
		if ( ! is_array( $tests ) ) {
			return $tests;
		}
		$ours  = array(
			'cleo_connection'            => array( __( 'CLEO connection', 'cleo-by-regenai' ), 'test_connection' ),
			'cleo_application_passwords' => array( __( 'CLEO and Application Passwords', 'cleo-by-regenai' ), 'test_app_passwords' ),
			'cleo_llms_owner'            => array( __( 'CLEO llms.txt', 'cleo-by-regenai' ), 'test_llms' ),
		);
		$extra = cleo_safely(
			function () {
				$out = array();
				// Coverage is worked out only once a key is saved.
				if ( cleo_config()->is_ready() ) {
					$out['cleo_cache_coverage'] = array( __( 'CLEO and your page cache', 'cleo-by-regenai' ), 'test_cache' );
				}
				// robots.txt is read at the domain root, which WordPress answers only when it runs there.
				if ( ! Cleo_Site_Settings::home_in_subfolder() ) {
					$out['cleo_robots'] = array( __( 'AI crawlers and robots.txt', 'cleo-by-regenai' ), 'test_robots' );
				}
				return $out;
			}
		);
		if ( is_array( $extra ) ) {
			$ours = array_merge( $ours, $extra );
		}
		if ( ! isset( $tests['direct'] ) || ! is_array( $tests['direct'] ) ) {
			$tests['direct'] = array();
		}
		foreach ( $ours as $id => $test ) {
			$method                 = $test[1];
			$tests['direct'][ $id ] = array(
				'label' => $test[0],
				'test'  => function () use ( $method, $id ) {
					return self::run( $id, array( __CLASS__, $method ) );
				},
			);
		}
		return $tests;
	}

	/** Run one check; a check that throws reports itself instead of breaking the screen. */
	private static function run( string $id, callable $check ): array {
		$out = cleo_safely( $check );
		if ( is_array( $out ) ) {
			return $out;
		}
		return self::result( $id, 'recommended', __( 'CLEO could not run this check', 'cleo-by-regenai' ), array( __( 'Something on this site stopped the check from finishing, so its result is not known. Nothing was changed. If this stays here, send CLEO support the CLEO section of the Info tab.', 'cleo-by-regenai' ) ), '' );
	}

	/** Format a unix time in the site's date and time format. */
	public static function format_time( int $time ): string {
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time );
	}

	private static function connection_facts(): array {
		$config  = cleo_config();
		$attempt = $config->last_attempt();
		$fetched = (int) $config->fetched_at();
		return array(
			'state'   => self::connection_state(
				$config->is_ready(),
				(bool) cleo_store()->get( 'cleo_auth_failed', 0 ),
				$fetched,
				(int) $attempt['failures']
			),
			'fetched' => $fetched,
			'host'    => (string) wp_parse_url( $config->api_base(), PHP_URL_HOST ),
		);
	}

	public static function test_connection(): array {
		$facts = self::connection_facts();
		return self::connection_result( $facts['state'], $facts['fetched'], $facts['host'], array( __CLASS__, 'format_time' ) );
	}

	private static function coverage_facts(): array {
		return self::known_coverage( cleo_store()->get( 'cleo_coverage', array() ), cleo_config()->cache_exclusion_enabled(), cleo_cache_layer() );
	}

	public static function test_cache(): array {
		return self::coverage_result( self::coverage_facts(), cleo_config()->cache_bypass_agents() );
	}

	/**
	 * The robots.txt crawlers get: a real file in the web root wins, since the
	 * web server answers before WordPress; otherwise what core's do_robots()
	 * prints, built the same way and passed through the same filter.
	 *
	 * @return array{text:string,from_file:bool}
	 */
	public static function robots_source(): array {
		$file = self::robots_file();
		if ( '' !== $file ) {
			$text = file_get_contents( $file, false, null, 0, self::ROBOTS_MAX_BYTES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file, read once.
			return array(
				'text'      => is_string( $text ) ? $text : '',
				'from_file' => true,
			);
		}
		$output  = "User-agent: *\n";
		$output .= 'Disallow: ' . wp_parse_url( admin_url(), PHP_URL_PATH ) . "\n";
		$output .= 'Allow: ' . wp_parse_url( admin_url( 'admin-ajax.php' ), PHP_URL_PATH ) . "\n";
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's robots.txt filter, applied as do_robots() does.
		$text = apply_filters( 'robots_txt', $output, (bool) get_option( 'blog_public' ) );
		return array(
			'text'      => is_string( $text ) ? $text : '',
			'from_file' => false,
		);
	}

	/** The robots.txt file in the home path or document root, or ''. */
	private static function robots_file(): string {
		if ( ! Cleo_Site_Settings::root_file_present( 'robots.txt' ) ) {
			return '';
		}
		$dirs = array( get_home_path() );
		if ( ! empty( $_SERVER['DOCUMENT_ROOT'] ) && is_string( $_SERVER['DOCUMENT_ROOT'] ) ) {
			$dirs[] = sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) );
		}
		foreach ( $dirs as $dir ) {
			$path = trailingslashit( $dir ) . 'robots.txt';
			if ( is_file( $path ) && is_readable( $path ) ) {
				return $path;
			}
		}
		return '';
	}

	/** The home page and the newest published post or page, as paths. */
	private static function robots_paths(): array {
		$paths  = array( '/' );
		$latest = get_posts(
			array(
				'post_type'   => array( 'post', 'page' ),
				'post_status' => 'publish',
				'numberposts' => 1,
				'fields'      => 'ids',
			)
		);
		if ( ! empty( $latest ) ) {
			$path = wp_parse_url( (string) get_permalink( (int) $latest[0] ), PHP_URL_PATH );
			if ( is_string( $path ) && '' !== $path && '/' !== $path ) {
				$paths[] = $path;
			}
		}
		return $paths;
	}

	public static function test_robots(): array {
		$source = self::robots_source();
		$public = (string) get_option( 'blog_public', '1' );
		return self::robots_result(
			self::robots_blocked( $source['text'], self::robots_paths() ),
			$source['from_file'],
			'0' === $public
		);
	}

	/**
	 * Core's three checks. With nobody signed in (WordPress's weekly scheduled
	 * check) there is no account to ask about, so the per-account check passes.
	 */
	private static function blockers(): array {
		$user = wp_get_current_user();
		return Cleo_Connection::blockers(
			wp_is_application_passwords_supported(),
			wp_is_application_passwords_available(),
			! $user->exists() || wp_is_application_passwords_available_for_user( $user )
		);
	}

	public static function test_app_passwords(): array {
		$blockers = self::blockers();
		$items    = Cleo_Connection::find();
		$hints    = array();
		if ( array() !== $blockers ) {
			foreach ( Cleo_Connection::detect_responsible() as $plugin ) {
				$hints[] = Cleo_Settings::security_hint( $plugin );
			}
		}
		return self::app_passwords_result( $blockers, $hints, count( $items ), in_array( true, array_column( $items, 'read_only' ), true ) );
	}

	private static function llms_facts(): array {
		$on    = cleo_llms_switch_on();
		$owner = Cleo_Llms::owner( Cleo_Llms::detect_env() );
		$copy  = cleo_store()->get( Cleo_Llms::OPTION_COPY, null );
		return array(
			'on'     => $on,
			'owner'  => $owner,
			'status' => Cleo_Llms::status_line( $on, is_array( $copy ) ? $copy : null, $owner, array( __CLASS__, 'format_time' ) ),
		);
	}

	public static function test_llms(): array {
		$facts = self::llms_facts();
		return self::llms_result( $facts['on'], $facts['owner'], $facts['status'] );
	}

	// -------------------------------------------------------------------------
	// Info tab
	// -------------------------------------------------------------------------

	/** Words for a connection_state() on the Info tab. */
	public static function connection_text( string $state ): string {
		$words = array(
			'missing'     => __( 'No site key saved', 'cleo-by-regenai' ),
			'rejected'    => __( 'Site key rejected by CLEO', 'cleo-by-regenai' ),
			'unreachable' => __( 'Cannot reach CLEO', 'cleo-by-regenai' ),
			'pending'     => __( 'Key saved, not checked yet', 'cleo-by-regenai' ),
			'connected'   => __( 'Connected', 'cleo-by-regenai' ),
		);
		return isset( $words[ $state ] ) ? $words[ $state ] : $state;
	}

	/**
	 * "Name version (note)" for each detected plugin, or the given word when
	 * there are none. $names false gives ids, for a debug value.
	 *
	 * @param array[] $found [{id, version, supported}].
	 */
	public static function plugin_list( array $found, string $supported, string $unsupported, string $none, bool $names = true ): string {
		$out = array();
		foreach ( $found as $plugin ) {
			$label = $names ? self::plugin_name( $plugin['id'] ) : $plugin['id'];
			$name  = trim( $label . ' ' . ( isset( $plugin['version'] ) ? (string) $plugin['version'] : '' ) );
			$out[] = $name . ' (' . ( ! empty( $plugin['supported'] ) ? $supported : $unsupported ) . ')';
		}
		return array() === $out ? $none : implode( ', ', $out );
	}

	/** One Info tab field; debug is the untranslated value copied for support. */
	private static function field( string $label, string $value, ?string $debug = null ): array {
		$field = array(
			'label' => $label,
			'value' => $value,
		);
		if ( null !== $debug ) {
			$field['debug'] = $debug;
		}
		return $field;
	}

	/**
	 * debug_information: the CLEO section of the Info tab. Never shows the
	 * site key or anyone's name.
	 *
	 * @param mixed $info Core's sections.
	 * @return mixed
	 */
	public static function add_info( $info ) {
		if ( ! is_array( $info ) ) {
			return $info;
		}
		$fields                  = cleo_safely( array( __CLASS__, 'info_fields' ) );
		$info['cleo-by-regenai'] = array(
			'label'       => 'CLEO',
			'description' => __( 'What the CLEO plugin sees on this site. Copy this when you ask CLEO support for help; it never includes your site key.', 'cleo-by-regenai' ),
			'fields'      => is_array( $fields ) ? $fields : array(
				'error' => self::field( __( 'Details', 'cleo-by-regenai' ), __( 'Could not be read on this site', 'cleo-by-regenai' ), 'unavailable' ),
			),
		);
		return $info;
	}

	/** Each field reads on its own, so one that fails leaves the rest. */
	public static function info_fields(): array {
		$readers = array(
			'version'               => array( __CLASS__, 'info_version' ),
			'connection'            => array( __CLASS__, 'info_connection' ),
			'crawler_reporting'     => array( __CLASS__, 'info_reporting' ),
			'page_cache'            => array( __CLASS__, 'info_cache' ),
			'cache_plugins'         => array( __CLASS__, 'info_cache_plugins' ),
			'seo_plugins'           => array( __CLASS__, 'info_seo' ),
			'llms_txt'              => array( __CLASS__, 'info_llms' ),
			'application_passwords' => array( __CLASS__, 'info_app_passwords' ),
			'helpers'               => array( __CLASS__, 'info_helpers' ),
		);
		$out     = array();
		foreach ( $readers as $name => $reader ) {
			$part = cleo_safely( $reader );
			if ( is_array( $part ) ) {
				$out = array_merge( $out, $part );
			} else {
				$out[ $name ] = self::field( ucfirst( str_replace( '_', ' ', $name ) ), __( 'Could not be read on this site', 'cleo-by-regenai' ), 'unavailable' );
			}
		}
		return $out;
	}

	public static function info_version(): array {
		return array( 'version' => self::field( __( 'Plugin version', 'cleo-by-regenai' ), CLEO_WP_VERSION ) );
	}

	public static function info_connection(): array {
		$config = cleo_config();
		$facts  = self::connection_facts();
		$never  = __( 'Never', 'cleo-by-regenai' );
		return array(
			'site_key'      => self::field( __( 'Site key', 'cleo-by-regenai' ), $config->is_ready() ? __( 'Saved', 'cleo-by-regenai' ) : __( 'Not saved', 'cleo-by-regenai' ), $config->is_ready() ? 'saved' : 'missing' ),
			'connection'    => self::field( __( 'Connection', 'cleo-by-regenai' ), self::connection_text( $facts['state'] ), $facts['state'] ),
			'last_check_in' => self::field( __( 'Last check-in', 'cleo-by-regenai' ), $facts['fetched'] > 0 ? self::format_time( $facts['fetched'] ) : $never, $facts['fetched'] > 0 ? gmdate( 'c', $facts['fetched'] ) : 'never' ),
			'endpoint'      => self::field( __( 'CLEO endpoint', 'cleo-by-regenai' ), $config->api_base() ),
		);
	}

	public static function info_reporting(): array {
		$config = cleo_config();
		$state  = cleo_store()->get( Cleo_Sender::STATE_OPTION, array() );
		$last   = is_array( $state ) && ! empty( $state['last_ok'] ) ? (int) $state['last_ok'] : 0;
		$rows   = cleo_queue()->count();
		return array(
			'crawler_reporting' => self::field( __( 'AI crawler reporting', 'cleo-by-regenai' ), $config->tracking_enabled() ? __( 'On', 'cleo-by-regenai' ) : __( 'Off', 'cleo-by-regenai' ), $config->tracking_enabled() ? 'on' : 'off' ),
			'last_sent'         => self::field( __( 'Last visits sent', 'cleo-by-regenai' ), $last > 0 ? self::format_time( $last ) : __( 'Never', 'cleo-by-regenai' ), $last > 0 ? gmdate( 'c', $last ) : 'never' ),
			'queue_rows'        => self::field( __( 'Visits waiting to send', 'cleo-by-regenai' ), (string) (int) $rows ),
		);
	}

	public static function info_cache(): array {
		if ( cleo_config()->is_ready() ) {
			$coverage = self::coverage_facts();
		} else {
			// Nothing is measured without a key.
			$coverage = array();
		}
		$layer = ! empty( $coverage['layer'] ) ? (string) $coverage['layer'] : '';
		$state = ! empty( $coverage['coverage'] ) ? (string) $coverage['coverage'] : 'unknown';
		$words = array(
			'full'    => __( 'Full', 'cleo-by-regenai' ),
			'partial' => __( 'Partial: a page cache hides some AI crawler visits', 'cleo-by-regenai' ),
		);
		return array(
			'page_cache' => self::field( __( 'Page cache', 'cleo-by-regenai' ), '' === $layer ? __( 'None detected', 'cleo-by-regenai' ) : self::cache_name( $layer ), '' === $layer ? 'none' : $layer ),
			'coverage'   => self::field( __( 'AI crawler coverage', 'cleo-by-regenai' ), isset( $words[ $state ] ) ? $words[ $state ] : __( 'Not yet determined', 'cleo-by-regenai' ), $state ),
		);
	}

	public static function info_cache_plugins(): array {
		$found = Cleo_Cache_Purge::detected();
		$value = self::plugin_list( $found, __( 'CLEO can clear it', 'cleo-by-regenai' ), __( 'CLEO cannot clear it', 'cleo-by-regenai' ), __( 'None detected', 'cleo-by-regenai' ) );
		$debug = self::plugin_list( $found, 'purge', 'no purge', 'none', false );
		return array( 'cache_plugins' => self::field( __( 'Cache plugins', 'cleo-by-regenai' ), $value, $debug ) );
	}

	public static function info_seo(): array {
		$found   = Cleo_SEO_Owners::detected();
		$owner   = Cleo_SEO_Owners::owner();
		$printed = array();
		$ids     = array();
		foreach ( Cleo_SEO_Neighbours::printed() as $id => $fields ) {
			$printed[] = self::plugin_name( $id ) . ' (' . implode( ', ', $fields ) . ')';
			$ids[]     = $id . ' (' . implode( ', ', $fields ) . ')';
		}
		$none = __( 'None detected', 'cleo-by-regenai' );
		return array(
			'seo_plugins'    => self::field( __( 'SEO plugins', 'cleo-by-regenai' ), self::plugin_list( $found, __( 'supported', 'cleo-by-regenai' ), __( 'not supported at this version', 'cleo-by-regenai' ), $none ), self::plugin_list( $found, 'supported', 'unsupported', 'none', false ) ),
			'seo_owner'      => self::field( __( 'SEO tags written through', 'cleo-by-regenai' ), self::seo_owner_text( $owner ), $owner ),
			'seo_neighbours' => self::field( __( 'Other plugins or themes printing SEO tags', 'cleo-by-regenai' ), array() === $printed ? $none : implode( '; ', $printed ), array() === $ids ? 'none' : implode( '; ', $ids ) ),
		);
	}

	/** Words for Cleo_SEO_Owners::owner(). */
	public static function seo_owner_text( string $owner ): string {
		if ( 'none' === $owner ) {
			return __( 'WordPress itself (no SEO plugin)', 'cleo-by-regenai' );
		}
		if ( 'conflict' === $owner ) {
			return __( 'Nothing: more than one SEO plugin is active', 'cleo-by-regenai' );
		}
		return self::plugin_name( $owner );
	}

	/** A cache, security or SEO plugin id's product name. */
	public static function plugin_name( string $id ): string {
		return isset( self::PLUGIN_NAMES[ $id ] ) ? self::PLUGIN_NAMES[ $id ] : Cleo_Settings::owner_name( $id );
	}

	/** Words for Cleo_Llms::owner(). */
	public static function llms_owner_text( string $owner ): string {
		$words = array(
			'none'             => __( 'Nothing else', 'cleo-by-regenai' ),
			'subfolder'        => __( 'Not this WordPress: it runs in a subfolder', 'cleo-by-regenai' ),
			'file'             => __( 'A file in the site\'s root folder', 'cleo-by-regenai' ),
			'hostinger'        => __( 'A file written by Hostinger Tools', 'cleo-by-regenai' ),
			'elementor'        => 'Elementor',
			'website_llms_txt' => 'Website LLMs.txt',
			'other_rule'       => __( 'Another plugin', 'cleo-by-regenai' ),
		);
		return isset( $words[ $owner ] ) ? $words[ $owner ] : Cleo_Settings::owner_name( $owner );
	}

	/** Words for a Cleo_Capabilities key. */
	public static function switch_name( string $key ): string {
		$words = array(
			'cache_purge'           => __( 'Clear page caches', 'cleo-by-regenai' ),
			'elementor_document'    => __( 'Elementor pages', 'cleo-by-regenai' ),
			'duplicate_draft'       => __( 'Draft copies', 'cleo-by-regenai' ),
			'faq_items'             => __( 'FAQ items', 'cleo-by-regenai' ),
			'resolve_url'           => __( 'URL lookup', 'cleo-by-regenai' ),
			'smartslider_alt'       => __( 'Slider image descriptions', 'cleo-by-regenai' ),
			'term_description_html' => __( 'Category and tag descriptions', 'cleo-by-regenai' ),
			'swiper_compat'         => __( 'Swiper compatibility', 'cleo-by-regenai' ),
			'seo_fields'            => __( 'SEO titles, descriptions and canonical links', 'cleo-by-regenai' ),
			'llms_txt'              => 'llms.txt',
			'markdown_pages'        => __( 'Markdown copies of pages', 'cleo-by-regenai' ),
			'robots_sitemap'        => __( 'Sitemap line in robots.txt', 'cleo-by-regenai' ),
			'xml_sitemap'           => __( 'XML sitemap', 'cleo-by-regenai' ),
			'canonical_link'        => __( 'Canonical link', 'cleo-by-regenai' ),
			'favicon'               => __( 'Site icon', 'cleo-by-regenai' ),
		);
		return isset( $words[ $key ] ) ? $words[ $key ] : $key;
	}

	public static function info_llms(): array {
		$facts = self::llms_facts();
		return array(
			'llms_txt'       => self::field( __( 'llms.txt', 'cleo-by-regenai' ), $facts['status'], $facts['on'] ? 'on' : 'off' ),
			'llms_txt_owner' => self::field( __( 'llms.txt answered by', 'cleo-by-regenai' ), self::llms_owner_text( $facts['owner'] ), $facts['owner'] ),
		);
	}

	public static function info_app_passwords(): array {
		$blockers = self::blockers();
		$items    = Cleo_Connection::find();
		$value    = array() === $blockers ? __( 'Available', 'cleo-by-regenai' ) : Cleo_Settings::blocker_text( $blockers[0] );
		$blocking = array() === $blockers ? array() : Cleo_Connection::detect_responsible();
		if ( array() !== $blocking ) {
			/* translators: %s: plugin names, for example "Wordfence" */
			$value .= ' ' . sprintf( __( 'Blocked by: %s.', 'cleo-by-regenai' ), implode( ', ', array_map( array( __CLASS__, 'plugin_name' ), $blocking ) ) );
		}
		return array(
			'application_passwords' => self::field( __( 'Application Passwords', 'cleo-by-regenai' ), $value, array() === $blockers ? 'available' : $blockers[0] . ( array() === $blocking ? '' : ' (' . implode( ', ', $blocking ) . ')' ) ),
			'cleo_connections'      => self::field( __( 'CLEO connections', 'cleo-by-regenai' ), (string) count( $items ) ),
		);
	}

	public static function info_helpers(): array {
		$on = array_keys( array_filter( Cleo_Capabilities::read_switches( cleo_store() ) ) );
		return array( 'helpers' => self::field( __( 'Switches turned on', 'cleo-by-regenai' ), array() === $on ? __( 'None', 'cleo-by-regenai' ) : implode( ', ', array_map( array( __CLASS__, 'switch_name' ), $on ) ), array() === $on ? 'none' : implode( ', ', $on ) ) );
	}
}
